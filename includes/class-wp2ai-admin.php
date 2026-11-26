<?php
/**
 * Renders the admin UI and handles actions.
 */
class WP2AI_Admin
{
    /**
     * Query parameter carrying the single-use pairing token back from app.wp2ai.io.
     *
     * Cross-repo contract: the token is minted into the return_url the app is
     * handed at build_connect_url() time, so the app never has to know this name —
     * it only has to redirect to the return_url it was given without dropping its
     * query string. The name is fixed here because handle_callback() reads it back
     * out of the incoming request.
     */
    const PAIRING_TOKEN_PARAM = 'wp2ai_pairing_token';

    /**
     * Prefix of the option holding the pending pairing token, with its expiry
     * ({token, expires_at}). An option, not a transient: a transient can be
     * evicted early by an external object cache, and the callback was then
     * refused on every attempt.
     *
     * The current user's ID is appended, so two admins pairing at the same time
     * each get their own slot and cannot consume each other's token.
     */
    const PAIRING_TOKEN_OPTION_PREFIX = 'wp2ai_pairing_token_';

    /**
     * Lifetime of the pairing token, in seconds.
     *
     * Aligned on how long a pairing session stays usable on the wp2ai side: long
     * enough to sign in and approve, short enough that a token scraped from a
     * browser history or a proxy log is already dead.
     */
    const PAIRING_TOKEN_TTL = 900; // 15 minutes

    /**
     * Prefix of the option holding the report of a failed pairing, with its
     * expiry ({report, expires_at}), until the plugin page that shows the
     * error sends it from the admin's browser. The current user's ID is
     * appended, as for the pairing token. An option for the same reason.
     */
    const PAIRING_FAILURE_OPTION_PREFIX = 'wp2ai_pairing_failure_';

    /**
     * Seconds a failure report waits for the plugin page to be shown: the
     * redirect that follows the failure loads it straight away.
     */
    const PAIRING_FAILURE_TTL = 300;

    /**
     * Acknowledgements of a pending pairing exchange sent within the
     * callback request, 1 then 2 s apart, before the poll takes over.
     */
    const ACK_ATTEMPTS_IN_REQUEST = 3;

    /**
     * API client.
     *
     * @var WP2AI_API
     */
    private $api;

    /**
     * Constructor.
     *
     * @param WP2AI_API $api API client.
     */
    public function __construct($api)
    {
        $this->api = $api;
    }

    /**
     * Registers hooks.
     *
     * @return void
     */
    public function hooks()
    {
        add_action('admin_menu', array($this, 'register_menu'));
        add_action('admin_init', array($this, 'handle_callback'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_icon_css'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_assets'));
        add_filter('allowed_redirect_hosts', array($this, 'allow_wp2ai_redirect_host'));
        add_action('admin_post_wp2ai_connect', array($this, 'handle_connect'));
        add_action('admin_post_wp2ai_disconnect', array($this, 'handle_disconnect'));
    }

    /**
     * Adds the wp2ai app host to the list wp_safe_redirect() accepts.
     *
     * The two outbound redirects in this class (handle_connect() and
     * redirect_to_dashboard()) go to app.wp2ai.io by design. Both build their URL
     * solely from the trusted WP2AI_APP_URL constant, never from the request, so
     * they were already safe with wp_redirect(). Allowing the host here lets them
     * use wp_safe_redirect() instead, which makes that guarantee enforced rather
     * than merely documented, and removes the open-redirect question for a reader.
     *
     * @param string[] $hosts Hosts wp_safe_redirect() is allowed to send users to.
     *
     * @return string[]
     */
    public function allow_wp2ai_redirect_host($hosts)
    {
        // Same derivation the two redirects use, so the allow list can never drift
        // from the destination: the constant, through the same wp2ai_app_url filter.
        $app_url = untrailingslashit((string) apply_filters('wp2ai_app_url', WP2AI_APP_URL));
        $host    = wp_parse_url($app_url, PHP_URL_HOST);

        if (! empty($host) && ! in_array($host, (array) $hosts, true)) {
            $hosts[] = $host;
        }

        return $hosts;
    }

    /**
     * Loads the admin stylesheet on the wp2ai screen only.
     *
     * Bailing on any other $hook_suffix keeps the file off every other admin page.
     *
     * @param string $hook_suffix Current admin page hook suffix.
     *
     * @return void
     */
    public function enqueue_admin_assets($hook_suffix)
    {
        if ('toplevel_page_wp2ai-connector' !== $hook_suffix) {
            return;
        }

        wp_enqueue_style(
            'wp2ai-admin',
            WP2AI_CONNECTOR_URL . 'assets/css/admin.css',
            array(),
            WP2AI_CONNECTOR_VERSION
        );

        // The "Copy" button next to the MCP address.
        wp_enqueue_script(
            'wp2ai-admin',
            WP2AI_CONNECTOR_URL . 'assets/js/admin.js',
            array(),
            WP2AI_CONNECTOR_VERSION,
            true
        );

        $this->enqueue_pairing_failure_report();
    }

    /**
     * Registers the plugin menu.
     *
     * @return void
     */
    public function register_menu()
    {
        add_menu_page(
            __('wp2ai', 'mcp-connector-for-wp2ai'),
            __('wp2ai', 'mcp-connector-for-wp2ai'),
            'manage_options',
            'wp2ai-connector',
            array($this, 'render_page'),
            WP2AI_CONNECTOR_URL . 'assets/wp2ai-logo.png',
            58
        );
    }


    /**
     * Forces a stable size for the admin menu icon on every admin screen.
     *
     * The rule used to be echoed as a <style> block straight into admin_head.
     * It goes through wp_add_inline_style() instead, so the CSS travels in the
     * stylesheet queue like every other asset this plugin loads and nothing is
     * printed into the page markup by hand.
     *
     * wp_add_inline_style() needs a handle that is enqueued, hence the srcless
     * registration: WP_Styles prints the attached inline CSS for a handle whose
     * src is false without ever requesting a file, which is the core pattern for
     * inline-only styles.
     *
     * Separate from enqueue_admin_assets() on purpose: that callback bails on
     * every $hook_suffix but the wp2ai screen, while the menu icon it sizes is
     * rendered on all of them, so this one must stay unconditional.
     *
     * @return void
     */
    public function enqueue_admin_icon_css()
    {
        wp_register_style('wp2ai-admin-icon', false, array(), WP2AI_CONNECTOR_VERSION);
        wp_enqueue_style('wp2ai-admin-icon');
        wp_add_inline_style(
            'wp2ai-admin-icon',
            '#toplevel_page_wp2ai-connector .wp-menu-image img{width:20px !important;height:20px !important;max-width:20px !important;max-height:20px !important;padding:7px 0 0 !important;object-fit:contain;display:block;margin:0 auto;}'
        );
    }

    /**
     * Starts the pairing flow and sends the admin over to app.wp2ai.io.
     *
     * The "Connect my site" button used to link straight to the external pairing
     * page, so the flow could be started by any link an admin happened to click,
     * from anywhere. Going through admin-post.php puts the initiation behind
     * authorize_action() — capability plus check_admin_referer() on the nonce
     * carried by the button — so a third-party page can no longer trigger it.
     *
     * wp_safe_redirect() is safe here even though the destination is external:
     * the URL is built solely from build_connect_url(), which derives it from the
     * trusted WP2AI_APP_URL constant and never from the request, and that host is
     * added to the allow list by allow_wp2ai_redirect_host().
     *
     * @return void
     */
    public function handle_connect()
    {
        $this->authorize_action('wp2ai_connect');

        wp_safe_redirect($this->build_connect_url());
        exit;
    }

    /**
     * Handles the redirect callback coming back from app.wp2ai.io.
     *
     * @return void
     */
    public function handle_callback()
    {
        if (! is_admin() || ! current_user_can('manage_options')) {
            return;
        }

        // No nonce on this callback: the request is a return redirect written by
        // app.wp2ai.io, not a form this site rendered, so there is no nonce to carry.
        // Authentication is the single-use pairing token consumed below by
        // consume_pairing_token(), on top of the is_admin() + manage_options check
        // above. The two routing reads below only decide whether this is our
        // callback at all; nothing is read, stored or sent before the token check.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Routing check only; request authenticated by consume_pairing_token() below.
        if (! isset($_GET['page']) || 'wp2ai-connector' !== sanitize_key(wp_unslash($_GET['page']))) {
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Routing check only; request authenticated by consume_pairing_token() below.
        if (! isset($_GET['wp2ai_callback']) || '1' !== sanitize_text_field(wp_unslash($_GET['wp2ai_callback']))) {
            return;
        }

        // First thing after routing, before anything is read, stored or sent: this
        // callback has to prove it belongs to a flow this installation started.
        // The capability check above only says an admin's browser made the request
        // — it says nothing about who wrote the URL, which is exactly the gap a
        // forged link walks through. A request that cannot present the token this
        // site issued at build_connect_url() time is dropped here, so nothing is
        // written to the options and the Supabase exchange is never called.
        // The check also covers the remote error path below: the token lives
        // inside return_url, so it comes back on every redirect the app makes,
        // successful or not, and a failed pairing must consume it all the same.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This read IS the authentication check; the token is verified by consume_pairing_token().
        $provided_token = isset($_GET[self::PAIRING_TOKEN_PARAM])
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Second half of the same read; the token IS the authentication, verified by consume_pairing_token().
            ? sanitize_text_field(wp_unslash($_GET[self::PAIRING_TOKEN_PARAM]))
            : '';

        $token_check = $this->consume_pairing_token($provided_token);
        if (true !== $token_check) {
            // Same handling as the missing-data case below: a notice and back to
            // the plugin page. Nothing is persisted to last_error, so a stream of
            // forged callbacks cannot keep rewriting the stored options. The
            // refusal is reported to wp2ai (token_rejected) with its reason and
            // the state the request carried: never the token itself. The state is
            // not authenticated here; the report only describes the attempt.
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read for the failure report only; nothing is stored or acted on from it.
            $rejected_state = isset($_GET['state']) ? sanitize_text_field(wp_unslash($_GET['state'])) : '';
            $this->queue_pairing_failure_report(array('category' => 'token_rejected', 'reason' => $token_check), $rejected_state);
            $this->set_notice('error', __('This connection request is invalid or has expired. Please start again from the “Connect my site” button.', 'mcp-connector-for-wp2ai'));
            $this->redirect_to_page();
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reached only after consume_pairing_token() validated this site's single-use pairing token.
        $pairing_code = isset($_GET['pairing_code']) ? sanitize_text_field(wp_unslash($_GET['pairing_code'])) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reached only after consume_pairing_token() validated this site's single-use pairing token.
        $state = isset($_GET['state']) ? sanitize_text_field(wp_unslash($_GET['state'])) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reached only after consume_pairing_token() validated this site's single-use pairing token.
        $expires_at = isset($_GET['expires_at']) ? sanitize_text_field(wp_unslash($_GET['expires_at'])) : '';
        // Boolean flag only: whether to send the user to the wp2ai dashboard after
        // a successful connection. It is NOT a URL — the destination is derived
        // plugin-side from the trusted WP2AI_APP_URL constant (see redirect_to_dashboard()).
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reached only after consume_pairing_token() validated this site's single-use pairing token.
        $go_dashboard = isset($_GET['go_dashboard']) && '1' === sanitize_text_field(wp_unslash($_GET['go_dashboard']));
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reached only after consume_pairing_token() validated this site's single-use pairing token.
        $remote_error = isset($_GET['error']) ? sanitize_text_field(wp_unslash($_GET['error'])) : '';

        if (! empty($remote_error)) {
            // Reported to wp2ai (return_error): its reason is the error the app
            // put in the URL when it is a code (^[a-z0-9_]{1,48}$), null when it
            // is free text, which is never sent.
            $this->queue_pairing_failure_report(array(
                'category' => 'return_error',
                'reason'   => preg_match('/^[a-z0-9_]{1,48}\z/', $remote_error) ? $remote_error : null,
            ), $state);
            WP2AI_Storage::set_error($remote_error);
            $this->set_notice(
                'error',
                sprintf(
                    /* translators: %s: error message returned by the wp2ai API. */
                    __('wp2ai returned an error: %s', 'mcp-connector-for-wp2ai'),
                    $remote_error
                )
            );
            $this->redirect_to_page();
        }

        if (empty($pairing_code) || empty($state)) {
            $this->set_notice('error', __('The connection could not be completed because the required data is missing.', 'mcp-connector-for-wp2ai'));
            $this->queue_pairing_failure_report(array('category' => 'return_error', 'reason' => empty($pairing_code) ? 'pairing_code_missing' : 'state_missing'), $state);
            $this->redirect_to_page();
        }

        WP2AI_Storage::save_pairing($pairing_code, $state, $expires_at);

        $response = $this->api->exchange_pairing_code($pairing_code, $state);

        if (is_wp_error($response)) {
            $message = $this->pairing_error_message($response);

            WP2AI_Storage::set_error($message);
            $this->set_notice('error', $message);
            $this->queue_pairing_failure_report($this->describe_pairing_failure($response), $state);
            $this->redirect_to_page();
        }

        if (empty($response['connector_id']) || empty($response['connector_secret'])) {
            $message = __('wp2ai did not return valid connector credentials.', 'mcp-connector-for-wp2ai');
            WP2AI_Storage::set_error($message);
            $this->set_notice('error', $message);
            $this->queue_pairing_failure_report(array('category' => 'missing_credentials'), $state);
            $this->redirect_to_page();
        }

        // Post-pairing handoff token. Cross-repo contract: 'pairing_handoff_token'
        // is the exact key wp2ai answers with (its HANDOFF_TOKEN_FIELD constant).
        // It is a single-use, 5-minute bearer value that stands in for the
        // connection_id in the dashboard redirect; the app trades it back through
        // redeem_pairing_handoff. It is deliberately never persisted here — it is
        // read once, put in the redirect, and forgotten. wp2ai mints it
        // best-effort, so the field can legitimately be absent; the redirect then
        // simply falls back to the plain dashboard URL.
        if (! empty($response['pending_ack'])) {
            // Plugin >= 0.6.143: wp2ai activates the connection only once this
            // site acknowledges the exchange. The new credentials are kept as
            // pending, the acknowledgement is sent (and sent again on an error
            // worth retrying), and they become the connection only on its 200.
            // Until then the connection the site had, if any, stays in use: wp2ai
            // keeps it active too.
            $handoff_token = '';
            if (! $this->acknowledge_pairing_exchange($response, $state, $handoff_token)) {
                $this->redirect_to_page();
            }
        } else {
            // A wp2ai that activates the connection at the exchange: the answer
            // carries the connection.
            $handoff_token = isset($response['pairing_handoff_token']) ? (string) $response['pairing_handoff_token'] : '';

            // A new connection: a revocation given up earlier is no longer the
            // state of this site (a pending one keeps being retried).
            delete_option(WP2AI_Storage::UNCONFIRMED_REVOCATION_OPTION);

            WP2AI_Storage::save_connection(array(
                'connection_id'    => isset($response['connection_id']) ? (string) $response['connection_id'] : '',
                'connector_id'     => (string) $response['connector_id'],
                'connector_secret' => (string) $response['connector_secret'],
                'status'           => isset($response['status']) ? (string) $response['status'] : 'active',
            ));
        }

        $this->set_notice('success', __('Your site is now connected to wp2ai.', 'mcp-connector-for-wp2ai'));

        // Optionally send the user straight to the wp2ai dashboard once connected;
        // otherwise keep the default behavior and stay on the WordPress admin page.
        if ($go_dashboard) {
            $this->redirect_to_dashboard($handoff_token);
        }

        $this->redirect_to_page();
    }

    /**
     * The message shown to the admin for a failed exchange or acknowledgement.
     *
     * @param WP_Error $error What the API call returned.
     *
     * @return string
     */
    private function pairing_error_message($error)
    {
        $error_data     = $error->get_error_data();
        $api_error_code = is_array($error_data) && isset($error_data['api_error_code'])
            ? (string) $error_data['api_error_code']
            : '';

        if ('sites_limit_reached' === $api_error_code) {
            // Plan site limit exceeded: show a clear, action-oriented message
            // instead of the generic API error text.
            return __('You have reached the site limit of your current plan. To connect this site, please <a href="https://wp2ai.io/#pricing" target="_blank" rel="noopener">upgrade to a higher plan</a>.', 'mcp-connector-for-wp2ai');
        }
        if ('site_already_connected_elsewhere' === $api_error_code) {
            // Site already paired with a different wp2ai account: show a clear
            // message instead of the raw API text.
            return __('This site is already connected to another wp2ai account. Please disconnect it from that account first before connecting it here.', 'mcp-connector-for-wp2ai');
        }
        if ('pairing_exchange_expired' === $api_error_code) {
            return __('The connection to wp2ai could not be confirmed in time. Please connect again.', 'mcp-connector-for-wp2ai');
        }
        return $error->get_error_message();
    }

    /**
     * Acknowledges an exchange wp2ai answered with pending_ack, from the
     * callback: the new credentials are kept as pending
     * (WP2AI_Storage::PENDING_PAIRING_OPTION, the secret encrypted), then
     * the acknowledgement is sent, up to ACK_ATTEMPTS_IN_REQUEST times while
     * its error is worth retrying. Still unanswered, it is left to the poll
     * (WP2AI_REST_API::retry_pending_pairing_ack()) until ack_deadline, and
     * the admin is told the connection is being confirmed.
     *
     * @param array<string, mixed> $response      Answer of exchange_wp_pairing_code.
     * @param string               $state         Pairing state, for a failure report.
     * @param string               $handoff_token Set to the handoff token on success.
     *
     * @return bool True when the site is now connected.
     */
    private function acknowledge_pairing_exchange(array $response, $state, &$handoff_token)
    {
        $exchange_id = isset($response['exchange_id']) && is_string($response['exchange_id']) ? $response['exchange_id'] : '';
        if ('' === $exchange_id) {
            $message = __('wp2ai did not return valid connector credentials.', 'mcp-connector-for-wp2ai');
            WP2AI_Storage::set_error($message);
            $this->set_notice('error', $message);
            $this->queue_pairing_failure_report(array('category' => 'missing_credentials', 'reason' => 'exchange_id_missing'), $state);
            return false;
        }

        // ack_deadline is wp2ai's (ISO 8601). Unreadable: the 15 minutes the
        // contract gives; an acknowledgement sent after the real deadline is
        // answered 410 and ends the attempt all the same.
        $deadline = isset($response['ack_deadline']) && is_string($response['ack_deadline']) ? strtotime($response['ack_deadline']) : false;
        if (false === $deadline || $deadline <= 0) {
            $deadline = time() + self::PAIRING_TOKEN_TTL;
        }

        update_option(WP2AI_Storage::PENDING_PAIRING_OPTION, array(
            'exchange_id'      => $exchange_id,
            'connector_id'     => (string) $response['connector_id'],
            'connector_secret' => WP2AI_Storage::encrypt((string) $response['connector_secret']),
            'ack_deadline'     => (int) $deadline,
            'attempts'         => 0,
            'last_error'       => '',
            'user_id'          => get_current_user_id(),
        ), false);

        for ($attempt = 1; $attempt <= self::ACK_ATTEMPTS_IN_REQUEST; $attempt++) {
            $result = $this->api->settle_pending_pairing();
            if ('connected' === $result['outcome']) {
                $handoff_token = $result['handoff_token'];
                return true;
            }
            if ('failed' === $result['outcome']) {
                $this->set_notice('error', $this->pairing_error_message($result['error']));
                $this->queue_pairing_failure_report(array_merge($this->describe_pairing_failure($result['error']), array('reason' => 'ack_refused')), $state);
                return false;
            }
            if ('none' === $result['outcome']) {
                // Settled meanwhile by another request (the poll): connected
                // when the pending credentials are now the connection's.
                return (string) WP2AI_Storage::get('connector_id') === (string) $response['connector_id'];
            }
            if ($attempt < self::ACK_ATTEMPTS_IN_REQUEST) {
                sleep($attempt);
            }
        }

        $this->set_notice('warning', __('wp2ai has not confirmed the connection yet. It is retried automatically for a few minutes: reload this page to see the result.', 'mcp-connector-for-wp2ai'));
        return false;
    }

    /**
     * Disconnects the site, as the admin who pressed the button asked, and makes
     * sure wp2ai ends the connection on its side too.
     *
     * @return void
     */
    public function handle_disconnect()
    {
        $this->authorize_action('wp2ai_disconnect');

        if ($this->disconnect_site()) {
            $this->set_notice('success', __('Your site has been disconnected from wp2ai.', 'mcp-connector-for-wp2ai'));
        } else {
            $this->set_notice('warning', __('Your site has been disconnected. wp2ai could not be reached to end the connection on its side; this will be finalized automatically.', 'mcp-connector-for-wp2ai'));
        }
        $this->redirect_to_page();
    }

    /**
     * Disconnects the site locally, always, and asks wp2ai to revoke the
     * connector.
     *
     * The local disconnection never waits on wp2ai: reset_connection() wipes the
     * credentials whatever the answer, so nothing on this site can use them again
     * — no sync, no poll, no incoming request authenticates with them. When wp2ai
     * does not confirm the revocation (5xx, 503 while its database is down,
     * timeout...), only what the revocation needs — connector id and secret hash
     * — is kept in PENDING_REVOCATION_OPTION, and every poll retries it
     * (WP2AI_REST_API::retry_pending_revocation()) until wp2ai confirms it or
     * REVOCATION_MAX_ATTEMPTS is reached. Both outcomes are logged, and the
     * plugin page shows the state meanwhile.
     *
     * @return bool Whether wp2ai confirmed the revocation (true as well when
     *              there was no connection to revoke).
     */
    public function disconnect_site()
    {
        $options          = WP2AI_Storage::get_all();
        $connector_id     = isset($options['connector_id']) ? (string) $options['connector_id'] : '';
        $connector_secret = isset($options['connector_secret']) ? (string) $options['connector_secret'] : '';

        if ('' === $connector_id || '' === $connector_secret) {
            WP2AI_Storage::reset_connection();
            return true;
        }

        $secret_hash = hash('sha256', $connector_secret);
        $result      = $this->api->notify_disconnect($connector_id, $secret_hash);

        WP2AI_Storage::reset_connection();

        if (true === $result) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf('wp2ai: site disconnected; wp2ai confirmed the revocation of connector %s.', $connector_id));
            return true;
        }

        $error = $result->get_error_message();
        update_option(WP2AI_Storage::PENDING_REVOCATION_OPTION, array(
            'connector_id'          => $connector_id,
            'connector_secret_hash' => $secret_hash,
            'attempts'              => 1,
            'next_at'               => time() + 300,
            'last_error'            => $error,
            'requested_at'          => time(),
        ), false);
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
        error_log(sprintf(
            'wp2ai: site disconnected locally; wp2ai did not confirm the revocation of connector %s — %s. Credentials wiped; id and secret hash kept only to retry the revocation automatically.',
            $connector_id,
            $error
        ));
        return false;
    }

    /**
     * Renders the admin page.
     *
     * @return void
     */
    public function render_page()
    {
        if (! current_user_can('manage_options')) {
            return;
        }

        $this->render_pending_pairing_state();

        $options = WP2AI_Storage::get_all();
        $is_connected = ! empty($options['connector_id']);
        $connect_url = $this->build_connect_start_url();
        $dashboard_url = $this->get_dashboard_url();
        $last_sync = WP2AI_REST_API::last_sync_walk();
        ?>
        <div class="wrap wp2ai-wrap">
            <h1 class="screen-reader-text"><?php echo esc_html__('wp2ai', 'mcp-connector-for-wp2ai'); ?></h1>
            <hr class="wp-header-end">
            <?php $this->render_notices(); ?>
            <?php $this->render_revocation_state(); ?>

            <div class="wp2ai-shell">
                <div class="wp2ai-card wp2ai-hero">
                    <img class="wp2ai-hero-logo" src="<?php echo esc_url(WP2AI_CONNECTOR_URL . 'assets/wp2ai-logo-name.png'); ?>" alt="wp2ai" />
                    <div>
                        <div class="wp2ai-hero-title"><?php echo esc_html__('Edit, audit and publish safely with your AI', 'mcp-connector-for-wp2ai'); ?></div>
                        <p class="wp2ai-muted wp2ai-subheadline"><?php echo esc_html__('The WordPress MCP server that protects your sites from AI mistakes. Nothing is published without your approval. Undo anything in one click.', 'mcp-connector-for-wp2ai'); ?></p>
                        <p class="wp2ai-muted"><?php echo esc_html__('Up to 30 checks on every piece of content: incomplete pages, missing SEO, broken links, poorly structured posts. wp2ai flags, your AI fixes, you approve.', 'mcp-connector-for-wp2ai'); ?></p>
                        <p class="wp2ai-muted wp2ai-microcopy"><?php echo esc_html__('Works with ChatGPT, Claude and any MCP-compatible assistant. Up and running in 2 minutes, no technical setup.', 'mcp-connector-for-wp2ai'); ?></p>
                    </div>
                </div>

                <div class="wp2ai-card">
                    <div class="wp2ai-status-row">
                        <div>
                            <h2 style="margin:0 0 10px;"><?php echo esc_html__('Connection', 'mcp-connector-for-wp2ai'); ?></h2>
                            <div class="wp2ai-status-chip <?php echo $is_connected ? 'is-connected' : 'is-disconnected'; ?>">
                                <span><?php echo esc_html($is_connected ? __('Connected', 'mcp-connector-for-wp2ai') : __('Not connected', 'mcp-connector-for-wp2ai')); ?></span>
                            </div>
                            <p class="wp2ai-help">
                                <?php echo esc_html($is_connected ? __('Your site is linked to wp2ai. Manage all your publications, track AI actions, and control what gets published from the wp2ai dashboard.', 'mcp-connector-for-wp2ai') : __('Connect your site in seconds. Then access wp2ai to track, control, and fix your WordPress content across all your sites.', 'mcp-connector-for-wp2ai')); ?>
                            </p>
                        </div>

                        <div class="wp2ai-actions">
                            <?php if (! $is_connected) : ?>
                                <a class="button button-primary button-large wp2ai-button-link" href="<?php echo esc_url($connect_url); ?>">
                                    <?php echo esc_html__('Connect my site', 'mcp-connector-for-wp2ai'); ?>
                                </a>
                            <?php endif; ?>

                            <?php if ($is_connected) : ?>
                                <a class="button button-primary button-large wp2ai-button-link" href="<?php echo esc_url($dashboard_url); ?>" target="_blank" rel="noopener">
                                    <?php echo esc_html__('Open wp2ai', 'mcp-connector-for-wp2ai'); ?>
                                </a>
                                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                                    <?php wp_nonce_field('wp2ai_disconnect'); ?>
                                    <input type="hidden" name="action" value="wp2ai_disconnect" />
                                    <button type="submit" class="button button-secondary button-large">
                                        <?php echo esc_html__('Disconnect', 'mcp-connector-for-wp2ai'); ?>
                                    </button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <?php if ($is_connected) : ?>
                    <?php
                    // Shown on every visit once connected: the plugin cannot tell
                    // whether an assistant is already connected, so the block stays,
                    // lighter than the connection card.
                    ?>
                    <div class="wp2ai-card wp2ai-card-secondary wp2ai-assistants">
                        <h2><?php echo esc_html__('Connect your AI assistant', 'mcp-connector-for-wp2ai'); ?></h2>
                        <p class="wp2ai-muted"><?php echo esc_html__('Connect ChatGPT or Claude in one click, then allow access to your wp2ai account.', 'mcp-connector-for-wp2ai'); ?></p>
                        <div class="wp2ai-actions">
                            <a class="button button-secondary wp2ai-assistant-link" href="<?php echo esc_url('https://chatgpt.com/plugins/plugin_asdk_app_6adf212ad99c81918565435d6cdb8684'); ?>" target="_blank" rel="noopener noreferrer">
                                <?php echo esc_html__('Connect ChatGPT', 'mcp-connector-for-wp2ai'); ?>
                            </a>
                            <a class="button button-secondary wp2ai-assistant-link" href="<?php echo esc_url('https://claude.ai/directory/wp2ai'); ?>" target="_blank" rel="noopener noreferrer">
                                <?php echo esc_html__('Connect Claude', 'mcp-connector-for-wp2ai'); ?>
                            </a>
                        </div>
                        <p class="wp2ai-help">
                            <?php echo esc_html__('Using another assistant? Add this address to its MCP configuration:', 'mcp-connector-for-wp2ai'); ?>
                            <span class="wp2ai-mcp-address">
                                <code class="wp2ai-mcp-url">https://mcp.wp2ai.io/mcp</code>
                                <?php
                                // Hidden until assets/js/admin.js shows it: without the
                                // script, the address stays selectable in one click.
                                ?>
                                <button type="button" class="button button-small wp2ai-copy" data-copy="https://mcp.wp2ai.io/mcp" data-copied-label="<?php echo esc_attr__('Copied', 'mcp-connector-for-wp2ai'); ?>" aria-live="polite" hidden><?php echo esc_html__('Copy', 'mcp-connector-for-wp2ai'); ?></button>
                            </span>
                        </p>
                    </div>

                    <div class="wp2ai-card">
                        <h2 style="margin:0 0 10px;"><?php echo esc_html__('Last full sync', 'mcp-connector-for-wp2ai'); ?></h2>
                        <?php if (! is_array($last_sync) || empty($last_sync['finished_at'])) : ?>
                            <p class="wp2ai-muted"><?php echo esc_html__('No full sync has finished on this site yet.', 'mcp-connector-for-wp2ai'); ?></p>
                        <?php else : ?>
                            <?php
                            // Posts left out — their content could not be read — are
                            // counted whether the sync completed or stopped. Completed
                            // with posts left out: neither a clean success nor a failure.
                            $unsynced = ! empty($last_sync['unsynced']) ? (int) $last_sync['unsynced'] : 0;
                            if ($unsynced > 0 && ! empty($last_sync['success'])) {
                                $chip_class = 'is-partial';
                                $chip_label = __('Completed, with content not synced', 'mcp-connector-for-wp2ai');
                            } elseif (! empty($last_sync['success'])) {
                                $chip_class = 'is-connected';
                                $chip_label = __('Completed', 'mcp-connector-for-wp2ai');
                            } else {
                                $chip_class = 'is-failed';
                                $chip_label = __('Failed', 'mcp-connector-for-wp2ai');
                            }
                            $finished_on = wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) $last_sync['finished_at']);
                            $read_total  = isset($last_sync['total']) ? (int) $last_sync['total'] : 0;
                            ?>
                            <div class="wp2ai-status-chip <?php echo esc_attr($chip_class); ?>">
                                <span><?php echo esc_html($chip_label); ?></span>
                            </div>
                            <p class="wp2ai-help">
                                <?php
                                if ($unsynced > 0) {
                                    echo esc_html(sprintf(
                                        /* translators: 1: date and time the sync finished, 2: number of posts synced, 3: number of posts whose content could not be read */
                                        __('Finished on %1$s — %2$d posts synced, %3$d not synced: their content could not be read.', 'mcp-connector-for-wp2ai'),
                                        $finished_on,
                                        max(0, $read_total - $unsynced),
                                        $unsynced
                                    ));
                                } else {
                                    echo esc_html(sprintf(
                                        /* translators: 1: date and time the sync finished, 2: number of posts synced */
                                        __('Finished on %1$s — %2$d posts synced.', 'mcp-connector-for-wp2ai'),
                                        $finished_on,
                                        $read_total
                                    ));
                                }
                                ?>
                            </p>
                            <?php if ((empty($last_sync['success']) || $unsynced > 0) && ! empty($last_sync['error'])) : ?>
                                <pre class="wp2ai-diagnostic"><?php echo esc_html((string) $last_sync['error']); ?></pre>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <div class="wp2ai-card">
                    <h2><?php echo esc_html__('How it works', 'mcp-connector-for-wp2ai'); ?></h2>
                    <div class="wp2ai-grid">
                        <div class="wp2ai-step">
                            <h3><?php echo esc_html__('1. One-click connection', 'mcp-connector-for-wp2ai'); ?></h3>
                            <p><?php echo esc_html__('Click “Connect my site”. A wp2ai page opens to sign in then redirects you back here. No key to copy, no technical setup.', 'mcp-connector-for-wp2ai'); ?></p>
                        </div>
                        <div class="wp2ai-step">
                            <h3><?php echo esc_html__('2. Your AI works on your site', 'mcp-connector-for-wp2ai'); ?></h3>
                            <p><?php echo esc_html__('Your AI assistant reads, updates and publishes content on WordPress via MCP. From the Solo plan, any change to published content waits for your approval.', 'mcp-connector-for-wp2ai'); ?></p>
                        </div>
                        <div class="wp2ai-step">
                            <h3><?php echo esc_html__('3. You stay in control', 'mcp-connector-for-wp2ai'); ?></h3>
                            <p><?php echo esc_html__('From the Solo plan, follow every AI action in the wp2ai dashboard, detect issues, apply corrections and set protection rules per site.', 'mcp-connector-for-wp2ai'); ?></p>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <?php
    }

    /**
     * Renders a transient admin notice.
     *
     * @return void
     */
    /**
     * While a pairing exchange waits for its acknowledgement, sends it once
     * more and tells the admin where it stands: connected, still being
     * confirmed, or refused.
     *
     * @return void
     */
    public function render_pending_pairing_state()
    {
        if (false === get_option(WP2AI_Storage::PENDING_PAIRING_OPTION)) {
            return;
        }
        // One more acknowledgement, the admin has just come back to the page.
        $result = $this->api->settle_pending_pairing();
        if ('connected' === $result['outcome']) {
            echo '<div class="notice notice-success"><p>' . esc_html__('Your site is now connected to wp2ai.', 'mcp-connector-for-wp2ai') . '</p></div>';
        } elseif ('pending' === $result['outcome']) {
            echo '<div class="notice notice-warning"><p>' . esc_html__('wp2ai has not confirmed the connection yet. It is retried automatically for a few minutes: reload this page to see the result.', 'mcp-connector-for-wp2ai') . '</p></div>';
        } elseif ('failed' === $result['outcome']) {
            echo '<div class="notice notice-error"><p>' . wp_kses($this->pairing_error_message($result['error']), array('a' => array('href' => array(), 'target' => array(), 'rel' => array()))) . '</p></div>';
        }
    }

    /**
     * Tells the admin where the end of the connection stands on the wp2ai side,
     * while it is not confirmed: being finalized, or given up.
     *
     * @return void
     */
    public function render_revocation_state()
    {
        $pending = get_option(WP2AI_Storage::PENDING_REVOCATION_OPTION);
        if (is_array($pending) && ! empty($pending['connector_id'])) {
            echo '<div class="notice notice-warning"><p>' . esc_html(sprintf(
                /* translators: 1: attempts made so far, 2: maximum attempts. */
                __('Your site is disconnected. wp2ai has not yet confirmed that the connection is ended on its side; this is retried automatically (attempt %1$d of %2$d).', 'mcp-connector-for-wp2ai'),
                (int) $pending['attempts'],
                WP2AI_Storage::REVOCATION_MAX_ATTEMPTS
            )) . '</p></div>';
        }

        $unconfirmed = get_option(WP2AI_Storage::UNCONFIRMED_REVOCATION_OPTION);
        if (is_array($unconfirmed) && ! empty($unconfirmed['connector_id'])) {
            echo '<div class="notice notice-error"><p>' . esc_html__('wp2ai never confirmed that the previous connection of this site was ended. To be sure it is, remove this site from your wp2ai account.', 'mcp-connector-for-wp2ai') . '</p></div>';
        }
    }

    public function render_notices()
    {
        if (! current_user_can('manage_options')) {
            return;
        }

        $notice = get_transient('wp2ai_admin_notice');

        if (empty($notice) || ! is_array($notice)) {
            return;
        }

        delete_transient('wp2ai_admin_notice');

        $class = 'notice notice-info is-dismissible';

        if (! empty($notice['type']) && 'success' === $notice['type']) {
            $class = 'notice notice-success is-dismissible';
        } elseif (! empty($notice['type']) && 'error' === $notice['type']) {
            $class = 'notice notice-error is-dismissible';
        } elseif (! empty($notice['type']) && 'warning' === $notice['type']) {
            $class = 'notice notice-warning is-dismissible';
        }

        // Allow only anchor tags so notice messages can carry a clickable link
        // (e.g. the pricing page) without opening an XSS surface.
        $allowed_html = array(
            'a' => array(
                'href'   => array(),
                'target' => array(),
                'rel'    => array(),
            ),
        );

        echo '<div class="' . esc_attr($class) . '"><p>' . wp_kses($notice['message'], $allowed_html) . '</p></div>';
    }

    /**
     * Builds the local URL behind the "Connect my site" button.
     *
     * Points at admin-post.php rather than at app.wp2ai.io: the button no longer
     * leaves WordPress directly, it hits handle_connect(), which validates the
     * nonce added here before building the external URL and redirecting. The
     * nonce is what makes the initiation unreachable from an off-site link.
     *
     * @return string
     */
    private function build_connect_start_url()
    {
        return wp_nonce_url(
            add_query_arg('action', 'wp2ai_connect', admin_url('admin-post.php')),
            'wp2ai_connect'
        );
    }

    /**
     * Builds the wp2ai connection URL.
     *
     * @return string
     */
    private function build_connect_url()
    {
        $app_url = untrailingslashit((string) apply_filters('wp2ai_app_url', WP2AI_APP_URL));
        $pairing_url = trailingslashit($app_url) . 'pairing';
        $return_url = add_query_arg(
            array(
                'page' => 'wp2ai-connector',
                'wp2ai_callback' => '1',
                // Proof, on the way back, that this callback belongs to a flow this
                // installation started. Carried inside return_url rather than as a
                // parameter of its own so the app has nothing to implement: it
                // redirects to the URL it was handed, and the token rides along.
                self::PAIRING_TOKEN_PARAM => $this->issue_pairing_token(),
            ),
            admin_url('admin.php')
        );

        // add_query_arg() does not encode the values it is given, so every value
        // is rawurlencode()d here, exactly once: the app reads each one back
        // through a single decode (Uri.queryParameters). Left raw, a site title
        // such as "Dupont & Fils #1" — or any title with an apostrophe, which
        // WordPress stores as "&#039;" — cut site_name at the '&' and turned the
        // rest of the URL into a fragment at the '#', silently dropping admin_url
        // and return_url, so the pairing could never come back to this site.
        $params = array(
            'source'    => 'wordpress',
            'site_url'  => home_url(),
            'site_name' => WP2AI_API::read_site_title('pairing URL'),
            // Base URL of the WordPress admin, sent for one purpose only: it
            // lets the app check that return_url points at the same origin as
            // the one where admin.php is actually reachable. That origin is not
            // necessarily site_url's — WP_HOME and WP_SITEURL differ whenever
            // WordPress lives in its own subdirectory, or on a headless setup
            // where the public front end is served from somewhere else
            // entirely. site_url stays home_url(): it is the site's public
            // identity, displayed and stored product-side, which is a different
            // question from where the admin answers.
            'admin_url' => admin_url(),
        );

        // An unreadable site title is left out rather than replaced by a
        // stand-in: the app then falls back to its own display of the site.
        $params = array_map('rawurlencode', array_filter($params, 'is_string'));

        // return_url keeps its single rawurlencode(), unchanged: the app reads it
        // through queryParameters and then a second Uri.decodeFull, and that
        // contract predates this encoding of the other values.
        $params['return_url'] = rawurlencode($return_url);

        return add_query_arg($params, $pairing_url);
    }

    /**
     * Mints the single-use token for the pairing round trip and stores it.
     *
     * random_bytes() is the CSPRNG, so the value is unguessable: an attacker who
     * knows the site URL still cannot forge a callback this site will accept.
     * Hex-encoded because the value has to survive a URL round trip through a
     * third party untouched.
     *
     * Stored in an option keyed by the current user so two admins can be mid-
     * pairing at the same time without overwriting each other. The same admin
     * starting twice does overwrite their own slot — the older attempt is then
     * refused on return, which is the intended read of "one pending pairing per
     * admin". An option rather than a transient: an external object cache can
     * evict a transient early, and the callback was then refused on every
     * attempt. The expiry is kept with the token and checked on return.
     *
     * @return string Token to embed in the return URL.
     */
    private function issue_pairing_token()
    {
        $token = bin2hex(random_bytes(32));

        update_option(
            self::PAIRING_TOKEN_OPTION_PREFIX . get_current_user_id(),
            array('token' => $token, 'expires_at' => time() + self::PAIRING_TOKEN_TTL),
            false
        );

        return $token;
    }

    /**
     * Consumes the pending pairing token and tells whether it matches.
     *
     * The stored value is deleted before the comparison and whatever its outcome,
     * so a token is worth exactly one callback: replaying a URL captured from a
     * browser history, a Referer header or a proxy log finds nothing left to
     * match against. A failed attempt burns the token too — that is deliberate,
     * it removes any way to probe the stored value one guess at a time.
     *
     * hash_equals() rather than ===: the comparison runs on a value supplied by
     * the request, so it is done in constant time. The empty checks are not
     * cosmetic — hash_equals('', '') is true, so a missing token facing an
     * expired, already-consumed or lost one would otherwise validate.
     *
     * @param string $provided Token read from the incoming request.
     *
     * @return true|string True when the token matches a live token this site
     *                     issued; otherwise why not, without any secret:
     *                     token_absent_from_request, token_missing (none
     *                     stored), token_expired or token_mismatch.
     */
    private function consume_pairing_token($provided)
    {
        $option = self::PAIRING_TOKEN_OPTION_PREFIX . get_current_user_id();
        $stored = get_option($option);

        delete_option($option);

        if ('' === $provided) {
            return 'token_absent_from_request';
        }
        $expected = is_array($stored) && isset($stored['token']) ? (string) $stored['token'] : '';
        if ('' === $expected) {
            return 'token_missing';
        }
        if (! isset($stored['expires_at']) || time() > (int) $stored['expires_at']) {
            return 'token_expired';
        }

        return hash_equals($expected, $provided) ? true : 'token_mismatch';
    }

    /**
     * The facts of a failed pairing exchange, as WP2AI_API::exchange_pairing_code()
     * returned them: at which stage it failed, and the codes that came with it.
     * No message: a transport message can name hosts or proxies of the site.
     *
     * Categories:
     * - not_configured: no API base URL, nothing was attempted;
     * - blocked: WordPress itself did not send the request
     *   (http_request_not_executed, WP_HTTP_BLOCK_EXTERNAL);
     * - transport: the request got no HTTP answer (DNS, connection, timeout,
     *   TLS...), with the WP_Error code and, when cURL gave one, its errno;
     * - http_status: an answer outside 2xx, with its status and the API's
     *   error code when the body carried one;
     * - invalid_response: a 2xx answer that is not JSON.
     * missing_credentials, a 2xx answer without connector credentials, is
     * reported by handle_callback() itself.
     *
     * @param WP_Error $error What the exchange returned.
     *
     * @return array<string, mixed>
     */
    private function describe_pairing_failure($error)
    {
        $code = (string) $error->get_error_code();
        $data = $error->get_error_data();
        $data = is_array($data) ? $data : array();

        if ('wp2ai_not_configured' === $code) {
            return array('category' => 'not_configured');
        }

        if ('wp2ai_invalid_response' === $code) {
            return array('category' => 'invalid_response');
        }

        if ('wp2ai_api_error' === $code) {
            $api_error_code = isset($data['api_error_code']) ? (string) $data['api_error_code'] : '';
            return array(
                'category'       => 'http_status',
                'http_status'    => isset($data['status_code']) ? (int) $data['status_code'] : null,
                'api_error_code' => preg_match('/^[A-Za-z0-9_.-]{1,64}\z/', $api_error_code) ? $api_error_code : null,
            );
        }

        // Anything else came from the HTTP API itself: no answer was received.
        $errno = preg_match('/cURL error (\d+)/', (string) $error->get_error_message(), $matches) ? (int) $matches[1] : null;

        return array(
            'category'      => 'http_request_not_executed' === $code ? 'blocked' : 'transport',
            'wp_error_code' => preg_match('/^[A-Za-z0-9_.-]{1,64}\z/', $code) ? $code : null,
            'curl_errno'    => $errno,
        );
    }

    /**
     * Keeps the report of a failed pairing exchange for the plugin page the
     * admin is sent back to, which sends it (enqueue_pairing_failure_report()).
     *
     * The server cannot be told from here: the likely cause of the failure is
     * that this server cannot reach wp2ai. The admin's browser can, it has just
     * come from app.wp2ai.io.
     *
     * Only facts and versions, never a secret: the pairing session is named by
     * its state (a UUID that already travels in the callback URL), never by the
     * pairing code, which is a credential.
     *
     * @param array<string, mixed> $failure What describe_pairing_failure() gave.
     * @param string               $state   The pairing state of the callback.
     *
     * @return void
     */
    private function queue_pairing_failure_report(array $failure, $state)
    {
        global $wp_version;

        $report = array_merge(
            array(
                'state'          => wp_is_uuid($state) ? strtolower($state) : null,
                'category'       => '',
                'wp_error_code'  => null,
                'curl_errno'     => null,
                'http_status'    => null,
                'api_error_code' => null,
                'reason'         => null,
            ),
            $failure,
            array(
                'plugin_version' => WP2AI_CONNECTOR_VERSION,
                'wp_version'     => is_string($wp_version) ? $wp_version : null,
                'php_version'    => PHP_VERSION,
            )
        );

        update_option(self::PAIRING_FAILURE_OPTION_PREFIX . get_current_user_id(), array('report' => $report, 'expires_at' => time() + self::PAIRING_FAILURE_TTL), false);
    }

    /**
     * Sends the pending pairing failure report, once, from the admin's browser
     * to wp2ai's report_pairing_failure endpoint.
     *
     * Fire and forget: a no-cors request with a text/plain body, so it needs
     * no CORS answer and no preflight, and its outcome is never read. Whatever
     * happens to it — endpoint not deployed yet, network, a content security
     * policy — the admin sees the same error message as without it, and
     * nothing else.
     *
     * @return void
     */
    private function enqueue_pairing_failure_report()
    {
        $key  = self::PAIRING_FAILURE_OPTION_PREFIX . get_current_user_id();
        $kept = get_option($key);

        if (false === $kept) {
            return;
        }

        delete_option($key);

        if (! is_array($kept) || ! isset($kept['report']) || ! is_array($kept['report']) || time() > (int) ($kept['expires_at'] ?? 0)) {
            return;
        }
        $report = $kept['report'];

        // No API base URL: there is nowhere to report to.
        if (! $this->api->is_configured()) {
            return;
        }

        $flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES;
        $url   = wp_json_encode(esc_url_raw($this->api->pairing_failure_report_url()), $flags);
        $body  = wp_json_encode((string) wp_json_encode($report), $flags);

        if (false === $url || false === $body) {
            return;
        }

        wp_register_script('wp2ai-pairing-report', false, array(), WP2AI_CONNECTOR_VERSION, true);
        wp_enqueue_script('wp2ai-pairing-report');
        wp_add_inline_script(
            'wp2ai-pairing-report',
            '(function(){try{if(window.fetch){window.fetch(' . $url . ',{method:"POST",mode:"no-cors",credentials:"omit",keepalive:true,body:' . $body . '}).catch(function(){});}}catch(e){}})();'
        );
    }

    /**
     * Stores a short-lived admin notice.
     *
     * @param string $type Notice type.
     * @param string $message Notice message.
     *
     * @return void
     */
    private function set_notice($type, $message)
    {
        // Sanitize with the same anchor-only allowlist used at render time so a
        // notice can carry a clickable link without the tag being stripped here.
        $allowed_html = array(
            'a' => array(
                'href'   => array(),
                'target' => array(),
                'rel'    => array(),
            ),
        );

        set_transient(
            'wp2ai_admin_notice',
            array(
                'type' => sanitize_key($type),
                'message' => wp_kses($message, $allowed_html),
            ),
            30
        );
    }

    /**
     * Redirects back to the plugin page.
     *
     * @return void
     */
    private function redirect_to_page()
    {
        wp_safe_redirect(admin_url('admin.php?page=wp2ai-connector'));
        exit;
    }

    /**
     * Returns the trusted wp2ai dashboard URL.
     *
     * Derived solely from the WP2AI_APP_URL constant (filterable via
     * wp2ai_app_url), never from a user-supplied value. The URL is
     * language-agnostic: the dashboard localizes itself based on the account.
     *
     * @return string
     */
    private function get_dashboard_url()
    {
        return untrailingslashit((string) apply_filters('wp2ai_app_url', WP2AI_APP_URL));
    }

    /**
     * Redirects to the trusted wp2ai dashboard after a successful connection.
     *
     * The destination comes solely from get_dashboard_url() (the trusted
     * WP2AI_APP_URL constant), so this cannot be turned into an open redirect.
     * The host is external by design and is added to the wp_safe_redirect()
     * allow list by allow_wp2ai_redirect_host(), so the redirect is both
     * external and validated.
     *
     * The post-pairing handoff token travels along as a query parameter so the app
     * can pre-select the site that was just connected instead of opening on the
     * "all sites" view. It replaces the raw connection_id that used to be sent
     * here: a URL survives in browser history, in a Referer header, in a proxy
     * log, so what it carries is an opaque, single-use, 5-minute value bound to
     * the account that paired — useless to anyone else, and dead by the time it
     * could be scraped from a history entry. The connection_id itself never
     * leaves the site.
     *
     * The token is the only part of the URL that is not hard-derived from the
     * constant: it comes from the wp2ai API response, never from the incoming
     * request, and it is only ever appended to an already trusted URL. It is
     * matched against the exact shape the Edge Function mints — 64 lowercase hex
     * characters — and anything else is dropped rather than encoded, because
     * add_query_arg() does not escape its values. A dropped or absent token is a
     * normal outcome, not an error: the user then lands on the default dashboard
     * view, which is where they landed before this parameter existed.
     *
     * @param string $handoff_token Handoff token returned by the pairing exchange.
     *                              Optional.
     *
     * @return void
     */
    private function redirect_to_dashboard($handoff_token = '')
    {
        $url = $this->get_dashboard_url();

        // \z, not $: in PCRE '$' also matches just before a trailing newline, which
        // would let "<64 hex>\n" through and put a raw newline in the Location header.
        if (is_string($handoff_token) && preg_match('/^[0-9a-f]{64}\z/', $handoff_token)) {
            $url = add_query_arg('handoff_token', $handoff_token, trailingslashit($url));
        }

        wp_safe_redirect($url);
        exit;
    }

    /**
     * Ensures the current user can perform the action.
     *
     * @param string $nonce_action Nonce action.
     *
     * @return void
     */
    private function authorize_action($nonce_action)
    {
        if (! current_user_can('manage_options')) {
            wp_die(esc_html__('You are not allowed to perform this action.', 'mcp-connector-for-wp2ai'));
        }

        check_admin_referer($nonce_action);
    }
}

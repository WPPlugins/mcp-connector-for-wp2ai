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
     * Prefix of the transient holding the pending pairing token.
     *
     * The current user's ID is appended, so two admins pairing at the same time
     * each get their own slot and cannot consume each other's token.
     */
    const PAIRING_TOKEN_TRANSIENT_PREFIX = 'wp2ai_pairing_token_';

    /**
     * Lifetime of the pairing token, in seconds.
     *
     * Aligned on how long a pairing session stays usable on the wp2ai side: long
     * enough to sign in and approve, short enough that a token scraped from a
     * browser history or a proxy log is already dead.
     */
    const PAIRING_TOKEN_TTL = 900; // 15 minutes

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

        if (! $this->consume_pairing_token($provided_token)) {
            // Same handling as the missing-data case below: a notice and back to
            // the plugin page. Nothing is persisted to last_error, so a stream of
            // forged callbacks cannot keep rewriting the stored options.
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
            $this->redirect_to_page();
        }

        WP2AI_Storage::save_pairing($pairing_code, $state, $expires_at);

        $response = $this->api->exchange_pairing_code($pairing_code, $state);

        if (is_wp_error($response)) {
            $error_data = $response->get_error_data();
            $api_error_code = is_array($error_data) && isset($error_data['api_error_code'])
                ? (string) $error_data['api_error_code']
                : '';

            if ('sites_limit_reached' === $api_error_code) {
                // Plan site limit exceeded: show a clear, action-oriented message
                // instead of the generic API error text.
                $message = __('You have reached the site limit of your current plan. To connect this site, please <a href="https://wp2ai.io/#pricing" target="_blank" rel="noopener">upgrade to a higher plan</a>.', 'mcp-connector-for-wp2ai');
            } elseif ('site_already_connected_elsewhere' === $api_error_code) {
                // Site already paired with a different wp2ai account: show a clear
                // message instead of the raw API text.
                $message = __('This site is already connected to another wp2ai account. Please disconnect it from that account first before connecting it here.', 'mcp-connector-for-wp2ai');
            } else {
                $message = $response->get_error_message();
            }

            WP2AI_Storage::set_error($message);
            $this->set_notice('error', $message);
            $this->redirect_to_page();
        }

        if (empty($response['connector_id']) || empty($response['connector_secret'])) {
            $message = __('wp2ai did not return valid connector credentials.', 'mcp-connector-for-wp2ai');
            WP2AI_Storage::set_error($message);
            $this->set_notice('error', $message);
            $this->redirect_to_page();
        }

        $connection_id = isset($response['connection_id']) ? (string) $response['connection_id'] : '';

        // Post-pairing handoff token, minted by exchange_wp_pairing_code. Cross-repo
        // contract: 'pairing_handoff_token' is the exact key the Edge Function answers
        // with (its HANDOFF_TOKEN_FIELD constant). It is a single-use, 5-minute bearer
        // value that stands in for the connection_id in the dashboard redirect; the app
        // trades it back through redeem_pairing_handoff. It is deliberately never
        // persisted here — it is read once, put in the redirect, and forgotten.
        // The Edge Function mints it best-effort, so the field can legitimately be
        // absent; the redirect then simply falls back to the plain dashboard URL.
        $handoff_token = isset($response['pairing_handoff_token']) ? (string) $response['pairing_handoff_token'] : '';

        WP2AI_Storage::save_connection(array(
            'connection_id'    => $connection_id,
            'connector_id'     => (string) $response['connector_id'],
            'connector_secret' => (string) $response['connector_secret'],
            'status'           => isset($response['status']) ? (string) $response['status'] : 'active',
        ));

        $this->set_notice('success', __('Your site is now connected to wp2ai.', 'mcp-connector-for-wp2ai'));

        // Optionally send the user straight to the wp2ai dashboard once connected;
        // otherwise keep the default behavior and stay on the WordPress admin page.
        if ($go_dashboard) {
            $this->redirect_to_dashboard($handoff_token);
        }

        $this->redirect_to_page();
    }

    /**
     * Disconnects the site locally, telling wp2ai about it first.
     *
     * The credentials have to be read before reset_connection() runs — it wipes
     * them, and they are exactly what the notification has to carry. Hence
     * notify-then-reset rather than the other way round.
     *
     * The notification is advisory: it is sent fire-and-forget, its outcome is never
     * inspected, and it cannot stop or delay the local disconnection, which is the
     * one thing the admin who pressed the button asked for. A site whose network is
     * down, or whose credentials are already stale on the wp2ai side, still
     * disconnects here, at the same speed.
     *
     * @return void
     */
    public function handle_disconnect()
    {
        $this->authorize_action('wp2ai_disconnect');

        $options          = WP2AI_Storage::get_all();
        $connector_id     = isset($options['connector_id']) ? (string) $options['connector_id'] : '';
        $connector_secret = isset($options['connector_secret']) ? (string) $options['connector_secret'] : '';

        if ('' !== $connector_id && '' !== $connector_secret) {
            $this->notify_supabase_disconnect($connector_id, $connector_secret);
        }

        WP2AI_Storage::reset_connection();
        $this->set_notice('success', __('Your site has been disconnected locally.', 'mcp-connector-for-wp2ai'));
        $this->redirect_to_page();
    }

    /**
     * Calls the Supabase notify_disconnect Edge Function.
     *
     * Same call as notify_post_change in WP2AI_REST_API, in both payload and
     * posture: the connector id and the SHA-256 of the plain secret rather than the
     * secret itself, which is what the Edge Function matches against
     * connector_secret_hash, sent fire-and-forget on a 1s fail-fast timeout.
     *
     * Nothing is read back. The admin who pressed Disconnect is not held for the
     * round trip, and the notification cannot delay the redirect however slow or
     * unreachable the Edge Function is — see handle_disconnect() on why nothing
     * here may block the local disconnection.
     *
     * @param string $connector_id Connector UUID.
     * @param string $secret       Plain connector secret.
     *
     * @return void
     */
    private function notify_supabase_disconnect($connector_id, $secret)
    {
        // Deliberately not checked with is_wp_error(): this call is fire-and-forget.
        // 'blocking' => false means wp_remote_post() returns before the response
        // exists, so the return value carries no delivery information to test, and
        // the 1-second timeout is there to make sure a slow or dead endpoint cannot
        // hold up the disconnect. The local disconnect must succeed whether or not
        // the service is reachable, so there is nothing to do on failure.
        wp_remote_post(
            trailingslashit(WP2AI_API_BASE_URL) . 'notify_disconnect',
            array(
                'timeout'  => 1,   // non-blocking — fail fast
                'blocking' => false,
                'headers'  => array('Content-Type' => 'application/json'),
                'body'     => wp_json_encode(array(
                    'connector_id'          => $connector_id,
                    'connector_secret_hash' => hash('sha256', $secret),
                )),
            )
        );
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

        $options = WP2AI_Storage::get_all();
        $is_connected = ! empty($options['connector_id']);
        $connect_url = $this->build_connect_start_url();
        $dashboard_url = $this->get_dashboard_url();
        $last_sync = get_option(WP2AI_REST_API::LAST_SYNC_WALK_OPTION);
        ?>
        <div class="wrap wp2ai-wrap">
            <h1 class="screen-reader-text"><?php echo esc_html__('wp2ai', 'mcp-connector-for-wp2ai'); ?></h1>
            <hr class="wp-header-end">
            <?php $this->render_notices(); ?>

            <div class="wp2ai-shell">
                <div class="wp2ai-card wp2ai-hero">
                    <img class="wp2ai-hero-logo" src="<?php echo esc_url(WP2AI_CONNECTOR_URL . 'assets/wp2ai-logo-name.png'); ?>" alt="wp2ai" />
                    <div>
                        <div class="wp2ai-hero-title"><?php echo esc_html__('The WordPress control center for the age of AI', 'mcp-connector-for-wp2ai'); ?></div>
                        <p class="wp2ai-muted wp2ai-subheadline"><?php echo esc_html__('All your WordPress sites. One AI conversation. Everything under control.', 'mcp-connector-for-wp2ai'); ?></p>
                        <p class="wp2ai-muted"><?php echo esc_html__('wp2ai synthesises all your WordPress data and gives your AI superpowers. Connect via the MCP protocol. Works with ChatGPT, Claude, Gemini, and any MCP-compatible tool.', 'mcp-connector-for-wp2ai'); ?></p>
                        <p class="wp2ai-muted wp2ai-microcopy"><?php echo esc_html__('Up and running in 2 minutes. No technical setup required.', 'mcp-connector-for-wp2ai'); ?></p>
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

                <?php if ($is_connected || is_array($last_sync)) : ?>
                    <div class="wp2ai-card">
                        <h2 style="margin:0 0 10px;"><?php echo esc_html__('Last full sync', 'mcp-connector-for-wp2ai'); ?></h2>
                        <?php if (! is_array($last_sync) || empty($last_sync['finished_at'])) : ?>
                            <p class="wp2ai-muted"><?php echo esc_html__('No full sync has finished on this site yet.', 'mcp-connector-for-wp2ai'); ?></p>
                        <?php else : ?>
                            <div class="wp2ai-status-chip <?php echo ! empty($last_sync['success']) ? 'is-connected' : 'is-failed'; ?>">
                                <span><?php echo esc_html(! empty($last_sync['success']) ? __('Completed', 'mcp-connector-for-wp2ai') : __('Failed', 'mcp-connector-for-wp2ai')); ?></span>
                            </div>
                            <p class="wp2ai-help">
                                <?php
                                echo esc_html(sprintf(
                                    /* translators: 1: date and time the sync finished, 2: number of posts synced */
                                    __('Finished on %1$s — %2$d posts synced.', 'mcp-connector-for-wp2ai'),
                                    wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) $last_sync['finished_at']),
                                    isset($last_sync['total']) ? (int) $last_sync['total'] : 0
                                ));
                                ?>
                            </p>
                            <?php if (empty($last_sync['success']) && ! empty($last_sync['error'])) : ?>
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
                            <h3><?php echo esc_html__('2. Your AI gets superpowers', 'mcp-connector-for-wp2ai'); ?></h3>
                            <p><?php echo esc_html__('Your AI assistants can read, update, and publish content directly on WordPress via MCP, with full verification before anything goes live.', 'mcp-connector-for-wp2ai'); ?></p>
                        </div>
                        <div class="wp2ai-step">
                            <h3><?php echo esc_html__('3. You stay in control', 'mcp-connector-for-wp2ai'); ?></h3>
                            <p><?php echo esc_html__('Access the wp2ai dashboard to monitor all AI actions, detect issues, apply corrections, and set protection rules per site.', 'mcp-connector-for-wp2ai'); ?></p>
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

        // rawurlencode() ensures the return_url (which contains '?' and '&') is
        // treated as a single parameter value and not mangled by URL parsers.
        return add_query_arg(
            array(
                'source'     => 'wordpress',
                'site_url'   => home_url(),
                'site_name'  => get_bloginfo('name'),
                // Base URL of the WordPress admin, sent for one purpose only: it
                // lets the app check that return_url points at the same origin as
                // the one where admin.php is actually reachable. That origin is not
                // necessarily site_url's — WP_HOME and WP_SITEURL differ whenever
                // WordPress lives in its own subdirectory, or on a headless setup
                // where the public front end is served from somewhere else
                // entirely. site_url stays home_url(): it is the site's public
                // identity, displayed and stored product-side, which is a different
                // question from where the admin answers.
                'admin_url'  => admin_url(),
                'return_url' => rawurlencode($return_url),
            ),
            $pairing_url
        );
    }

    /**
     * Mints the single-use token for the pairing round trip and stores it.
     *
     * random_bytes() is the CSPRNG, so the value is unguessable: an attacker who
     * knows the site URL still cannot forge a callback this site will accept.
     * Hex-encoded because the value has to survive a URL round trip through a
     * third party untouched.
     *
     * Stored in a transient keyed by the current user so two admins can be mid-
     * pairing at the same time without overwriting each other. The same admin
     * starting twice does overwrite their own slot — the older attempt is then
     * refused on return, which is the intended read of "one pending pairing per
     * admin". A transient can also be lost early on a site with an external
     * object cache that evicts it; the callback is then refused and the admin
     * simply clicks Connect again.
     *
     * @return string Token to embed in the return URL.
     */
    private function issue_pairing_token()
    {
        $token = bin2hex(random_bytes(32));

        set_transient(
            self::PAIRING_TOKEN_TRANSIENT_PREFIX . get_current_user_id(),
            $token,
            self::PAIRING_TOKEN_TTL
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
     * expired, already-consumed or evicted transient would otherwise validate.
     *
     * @param string $provided Token read from the incoming request.
     *
     * @return bool True when the token matches a token this site issued.
     */
    private function consume_pairing_token($provided)
    {
        $transient_key = self::PAIRING_TOKEN_TRANSIENT_PREFIX . get_current_user_id();
        $expected      = (string) get_transient($transient_key);

        delete_transient($transient_key);

        if ('' === $provided || '' === $expected) {
            return false;
        }

        return hash_equals($expected, $provided);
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

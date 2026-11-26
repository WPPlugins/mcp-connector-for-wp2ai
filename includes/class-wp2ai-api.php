<?php
/**
 * Handles HTTP calls to wp2ai Edge Functions.
 */
class WP2AI_API
{
    /**
     * The site's timezone as WordPress names it: an IANA zone ("Europe/Paris")
     * or a fixed offset ("+02:00"), from wp_timezone_string(). Read for every
     * sync (site_timezone) and for the pairing exchange, so both send the
     * same value. Its options run filters any plugin can hook: guarded, null
     * and logged when it throws or is empty.
     *
     * @return string|null
     */
    public static function read_site_timezone()
    {
        try {
            $tz = (string) wp_timezone_string();
            return '' === $tz ? null : $tz;
        } catch (\Throwable $e) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf('wp2ai: the site timezone could not be read — %s: %s in %s:%d. Sent as unknown.', get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()));
            return null;
        }
    }

    /**
     * Returns the site title as the admin typed it, for the name wp2ai shows.
     *
     * WordPress stores blogname HTML-escaped (sanitize_option() runs esc_html(),
     * and may store emoji as numeric entities), so get_bloginfo('name') returns
     * "Auto-école de l&#039;Obélisque" for "Auto-école de l'Obélisque". wp2ai
     * stores and displays this name as text, so it is decoded here: what leaves
     * the site is the real title, never an entity. Every place that sends the
     * site's display name reads it through here.
     *
     * Not for seo_settings.site_name: that one is the stored form on purpose,
     * the input the SEO projection feeds to each plugin's renderer (see
     * docs/seo-settings-contract.md).
     *
     * get_bloginfo() runs the option_blogname and bloginfo filters, which any
     * plugin can hook, so the read is guarded: a throwing filter must not turn
     * the caller into a critical error.
     *
     * @param string $context What the name is read for, for the log line.
     *
     * @return string|null Decoded site title, '' when none is set, null when it
     *                     could not be read.
     */
    public static function read_site_title($context)
    {
        try {
            $name = get_bloginfo('name');
        } catch (\Throwable $e) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf(
                'wp2ai: site title unreadable for the %s, sent without it; get_bloginfo(\'name\') threw %s: %s (%s:%d).',
                $context,
                get_class($e),
                wp_strip_all_tags($e->getMessage()),
                $e->getFile(),
                $e->getLine()
            ));

            return null;
        }

        if (! is_string($name)) {
            return null;
        }

        return html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Returns true when the API base URL is available.
     *
     * @return bool
     */
    public function is_configured()
    {
        return ! empty($this->get_base_url());
    }

    /**
     * Finalizes pairing with wp2ai.
     *
     * @param string $pairing_code Pairing code.
     * @param string $state Pairing state.
     *
     * @return array<string, mixed>|WP_Error
     */
    public function exchange_pairing_code($pairing_code, $state)
    {
        global $wp_version;

        $payload = array(
            'pairing_code'   => $pairing_code,
            'state'          => $state,
            'site_name'      => self::read_site_title('pairing exchange'),
            'wp_version'     => $wp_version,
            'plugin_version' => WP2AI_CONNECTOR_VERSION,
        );

        // The site's timezone, as every sync sends it, so that wp2ai can
        // schedule a publication right after pairing, before the first sync.
        // Left out when it cannot be read: exchange_wp_pairing_code takes it
        // as optional.
        $site_timezone = self::read_site_timezone();
        if (null !== $site_timezone) {
            $payload['site_timezone'] = $site_timezone;
        }

        return $this->post('exchange_wp_pairing_code', $payload);
    }

    /**
     * Acknowledges a pairing exchange (ack_wp_pairing_exchange): wp2ai
     * activates the connection only on this call. The same body can be sent
     * again after a lost answer; wp2ai then answers replay: true and does
     * nothing twice.
     *
     * @param string $exchange_id           Exchange id from exchange_wp_pairing_code.
     * @param string $connector_id          New connector id.
     * @param string $connector_secret_hash SHA-256 of the new connector secret.
     *
     * @return array<string, mixed>|WP_Error
     */
    public function ack_pairing_exchange($exchange_id, $connector_id, $connector_secret_hash)
    {
        return $this->post('ack_wp_pairing_exchange', array(
            'exchange_id'           => (string) $exchange_id,
            'connector_id'          => (string) $connector_id,
            'connector_secret_hash' => (string) $connector_secret_hash,
        ), 10);
    }

    /**
     * Whether a failed acknowledgement is sent again: no answer at all, a
     * 2xx that is not JSON, 409 ack_in_progress, 500 activation_failed,
     * 503 ack_unavailable, and the gateway errors 502 / 504, which mean the
     * answer was lost on the way. Everything else (400, 401, 403, 410...)
     * is final.
     *
     * @param WP_Error $error What ack_pairing_exchange() returned.
     *
     * @return bool
     */
    public static function is_retryable_ack_error($error)
    {
        $code = (string) $error->get_error_code();
        if ('wp2ai_not_configured' === $code) {
            return false;
        }
        if ('wp2ai_api_error' !== $code) {
            return true;
        }
        $data   = $error->get_error_data();
        $status = is_array($data) && isset($data['status_code']) ? (int) $data['status_code'] : 0;
        return in_array($status, array(409, 500, 502, 503, 504), true);
    }

    /**
     * Sends the acknowledgement of the pending pairing exchange
     * (WP2AI_Storage::PENDING_PAIRING_OPTION), if there is one, once.
     *
     * - 200: the new credentials become the connection, the pending
     *   exchange is deleted; outcome 'connected', with the handoff token
     *   when wp2ai gave one.
     * - A retryable failure before ack_deadline: kept for the next attempt;
     *   outcome 'pending'.
     * - A final failure, or ack_deadline passed: the pending exchange is
     *   deleted and the error stored; outcome 'failed'. The connection the
     *   site had before, if any, is left as it was: wp2ai kept it active too.
     *
     * @return array{outcome: string, handoff_token: string, error: WP_Error|null}
     */
    public function settle_pending_pairing()
    {
        $result  = array('outcome' => 'none', 'handoff_token' => '', 'error' => null);
        $pending = get_option(WP2AI_Storage::PENDING_PAIRING_OPTION);
        if (! is_array($pending) || empty($pending['exchange_id']) || empty($pending['connector_id']) || empty($pending['connector_secret'])) {
            return $result;
        }
        $secret = WP2AI_Storage::decrypt((string) $pending['connector_secret']);

        if ('' === $secret || time() > (int) $pending['ack_deadline']) {
            delete_option(WP2AI_Storage::PENDING_PAIRING_OPTION);
            $error = new WP_Error(
                'wp2ai_api_error',
                __('The connection to wp2ai could not be confirmed in time. Please connect again.', 'mcp-connector-for-wp2ai'),
                array('status_code' => 410, 'api_error_code' => 'pairing_exchange_expired')
            );
            WP2AI_Storage::set_error($error->get_error_message());
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf('wp2ai: pairing exchange %s was not acknowledged before its deadline (%d attempts, last: %s); the site has to be connected again.', (string) $pending['exchange_id'], (int) ($pending['attempts'] ?? 0), (string) ($pending['last_error'] ?? 'none')));
            $result['outcome'] = 'failed';
            $result['error']   = $error;
            return $result;
        }

        $response = $this->ack_pairing_exchange((string) $pending['exchange_id'], (string) $pending['connector_id'], hash('sha256', $secret));

        if (! is_wp_error($response) && ! empty($response['connection_id'])) {
            delete_option(WP2AI_Storage::PENDING_PAIRING_OPTION);
            // A new connection: a revocation given up earlier is no longer the
            // state of this site (a pending one keeps being retried).
            delete_option(WP2AI_Storage::UNCONFIRMED_REVOCATION_OPTION);
            WP2AI_Storage::save_connection(array(
                'connection_id'    => (string) $response['connection_id'],
                'connector_id'     => (string) $pending['connector_id'],
                'connector_secret' => $secret,
                'status'           => 'active',
            ));
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf('wp2ai: pairing exchange %s acknowledged at attempt %d%s; connector %s is now the connection.', (string) $pending['exchange_id'], (int) ($pending['attempts'] ?? 0) + 1, ! empty($response['replay']) ? ' (replay)' : '', (string) $pending['connector_id']));
            $result['outcome']       = 'connected';
            $result['handoff_token'] = isset($response['pairing_handoff_token']) ? (string) $response['pairing_handoff_token'] : '';
            return $result;
        }

        if (! is_wp_error($response)) {
            // A 2xx without connection_id: not what the contract answers.
            $response = new WP_Error('wp2ai_invalid_response', __('Invalid JSON response from wp2ai.', 'mcp-connector-for-wp2ai'));
        }

        $pending['attempts']   = (int) ($pending['attempts'] ?? 0) + 1;
        $pending['last_error'] = $response->get_error_code() . ': ' . $response->get_error_message();

        if (self::is_retryable_ack_error($response)) {
            update_option(WP2AI_Storage::PENDING_PAIRING_OPTION, $pending, false);
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf('wp2ai: acknowledgement of pairing exchange %s not answered (attempt %d: %s); it is sent again until %s.', (string) $pending['exchange_id'], $pending['attempts'], $pending['last_error'], gmdate('c', (int) $pending['ack_deadline'])));
            $result['outcome'] = 'pending';
            $result['error']   = $response;
            return $result;
        }

        delete_option(WP2AI_Storage::PENDING_PAIRING_OPTION);
        WP2AI_Storage::set_error($response->get_error_message());
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
        error_log(sprintf('wp2ai: acknowledgement of pairing exchange %s refused (%s); the site has to be connected again.', (string) $pending['exchange_id'], $pending['last_error']));
        $result['outcome'] = 'failed';
        $result['error']   = $response;
        return $result;
    }

    /**
     * URL of the endpoint a failed pairing is reported to, from the admin's
     * browser (WP2AI_Admin::enqueue_pairing_failure_report()).
     *
     * @return string
     */
    public function pairing_failure_report_url()
    {
        return trailingslashit($this->get_base_url()) . 'report_pairing_failure';
    }

    /**
     * Asks wp2ai to revoke a connector, and waits for its answer.
     *
     * Blocking, 5 s at most: the revocation only counts as done on a 2xx. The
     * connector is identified as by every call of the plugin, id and SHA-256 of
     * the secret; the plain secret is not needed, so it need not be kept.
     *
     * @param string $connector_id          Connector UUID.
     * @param string $connector_secret_hash SHA-256 of the connector secret.
     *
     * @return true|WP_Error WP_Error with the status code in its data when refused.
     */
    public function notify_disconnect($connector_id, $connector_secret_hash)
    {
        $response = wp_remote_post(
            trailingslashit($this->get_base_url()) . 'notify_disconnect',
            array(
                'timeout'  => 5,
                'blocking' => true,
                'headers'  => array('Content-Type' => 'application/json'),
                'body'     => wp_json_encode(array(
                    'connector_id'          => $connector_id,
                    'connector_secret_hash' => $connector_secret_hash,
                )),
            )
        );

        if (is_wp_error($response)) {
            return $response;
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        if ($status >= 200 && $status < 300) {
            return true;
        }

        $body    = json_decode((string) wp_remote_retrieve_body($response), true);
        $message = is_array($body) && isset($body['error']['message']) ? (string) $body['error']['message'] : '';
        return new WP_Error('wp2ai_disconnect_refused', sprintf('HTTP %d%s', $status, '' !== $message ? ': ' . $message : ''), array('status_code' => $status));
    }

    /**
     * Performs a POST request to an Edge Function.
     *
     * @param string               $function_name Edge function name.
     * @param array<string, mixed> $payload Request payload.
     * @param int                  $timeout       Seconds to wait for the answer.
     *
     * @return array<string, mixed>|WP_Error
     */
    private function post($function_name, $payload, $timeout = 20)
    {
        if (! $this->is_configured()) {
            return new WP_Error('wp2ai_not_configured', __('wp2ai API is not configured yet.', 'mcp-connector-for-wp2ai'));
        }

        $headers = array(
            'Content-Type' => 'application/json',
        );

        $anon_key = $this->get_anon_key();

        if (! empty($anon_key)) {
            $headers['apikey'] = $anon_key;
        }

        $response = wp_remote_post(
            trailingslashit($this->get_base_url()) . ltrim($function_name, '/'),
            array(
                'timeout' => (int) $timeout,
                'headers' => $headers,
                'body'    => wp_json_encode($payload),
            )
        );

        if (is_wp_error($response)) {
            return $response;
        }

        $status_code = (int) wp_remote_retrieve_response_code($response);
        $raw_body = wp_remote_retrieve_body($response);
        $body = json_decode($raw_body, true);

        if ($status_code < 200 || $status_code >= 300) {
            $message = __('Unknown API error.', 'mcp-connector-for-wp2ai');
            $error_data = array('status_code' => $status_code);

            if (is_array($body) && ! empty($body['error'])) {
                // EF error envelope: { error: { code: '...', message: '...' } }
                if (is_array($body['error']) && ! empty($body['error']['message'])) {
                    $message = (string) $body['error']['message'];
                } elseif (is_string($body['error'])) {
                    $message = $body['error'];
                }

                // Propagate the business error code (e.g. 'sites_limit_reached')
                // so callers can special-case it beyond the generic message.
                if (is_array($body['error']) && ! empty($body['error']['code'])) {
                    $error_data['api_error_code'] = (string) $body['error']['code'];
                }
            } elseif (! empty($raw_body)) {
                $message = (string) $raw_body;
            }

            return new WP_Error('wp2ai_api_error', $message, $error_data);
        }

        if (! is_array($body)) {
            return new WP_Error('wp2ai_invalid_response', __('Invalid JSON response from wp2ai.', 'mcp-connector-for-wp2ai'));
        }

        // Edge Functions return a { data: {...}, error: null } envelope.
        // Unwrap the data key so callers can access fields directly (e.g. $response['connector_id']).
        if (array_key_exists('data', $body) && is_array($body['data'])) {
            return $body['data'];
        }

        return $body;
    }

    /**
     * Returns the configured Functions base URL.
     *
     * @return string
     */
    private function get_base_url()
    {
        return untrailingslashit((string) apply_filters('wp2ai_api_base_url', WP2AI_API_BASE_URL));
    }

    /**
     * Returns the optional public anon key.
     *
     * @return string
     */
    private function get_anon_key()
    {
        $value = apply_filters('wp2ai_anon_key', defined('WP2AI_ANON_KEY') ? WP2AI_ANON_KEY : '');

        return is_string($value) ? $value : '';
    }
}

<?php
/**
 * Handles HTTP calls to wp2ai Edge Functions.
 */
class WP2AI_API
{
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
            'site_name'      => get_bloginfo('name'),
            'wp_version'     => $wp_version,
            'plugin_version' => WP2AI_CONNECTOR_VERSION,
        );

        return $this->post('exchange_wp_pairing_code', $payload);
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
     *
     * @return array<string, mixed>|WP_Error
     */
    private function post($function_name, $payload)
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
                'timeout' => 20,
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

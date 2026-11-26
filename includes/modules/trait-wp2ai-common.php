<?php
/**
 * Shared helpers: error responses and the reading of a failed wp2ai API call.
 *
 * Part of WP2AI_REST_API (includes/class-wp2ai-rest-api.php), which holds
 * the constants and the state this code uses.
 */

if (! defined('ABSPATH')) {
    exit;
}

trait WP2AI_Common_Module
{
    /**
     * Returns why a response of the wp2ai API is a failure, or null for a 2xx.
     *
     * Every non-2xx status is a failure — 401 and 403 included. None of them is
     * ever read as lost or revoked credentials: the connection is only dropped
     * by an administrator (WP2AI_Admin::handle_disconnect()) or by the service
     * itself through the authenticated revoke-connection route
     * (handle_revoke_connection()). 'transient' marks what is worth retrying
     * soon: a transport error, 429, and 5xx — 503 included, which the Edge
     * Functions answer when their database is down while authenticating.
     *
     * @param array|WP_Error $response Return of wp_remote_post().
     * @return array{status:int, code:string, message:string, transient:bool}|null
     */
    private function api_response_failure( $response )
    {
        if ( is_wp_error( $response ) ) {
            return array(
                'status'    => 0,
                'code'      => (string) $response->get_error_code(),
                'message'   => (string) $response->get_error_message(),
                'transient' => true,
            );
        }

        $status = (int) wp_remote_retrieve_response_code( $response );
        if ( $status >= 200 && $status < 300 ) {
            return null;
        }

        $body    = json_decode( (string) wp_remote_retrieve_body( $response ), true );
        $code    = '';
        $message = '';
        if ( is_array( $body ) && isset( $body['error'] ) ) {
            if ( is_array( $body['error'] ) ) {
                $code    = isset( $body['error']['code'] ) ? (string) $body['error']['code'] : '';
                $message = isset( $body['error']['message'] ) ? (string) $body['error']['message'] : '';
            } elseif ( is_string( $body['error'] ) ) {
                $message = $body['error'];
            }
        }

        return array(
            'status'    => $status,
            'code'      => $code,
            'message'   => $message,
            'transient' => 429 === $status || $status >= 500,
        );
    }

    /**
     * One line for the PHP error log out of api_response_failure().
     *
     * @param array $failure Return of api_response_failure().
     * @return string E.g. "HTTP 500 stored_rows_read_failed: …" or "transport error http_request_failed: …".
     */
    private function describe_api_failure( array $failure )
    {
        $head = $failure['status'] > 0 ? 'HTTP ' . $failure['status'] : 'transport error';
        $code = '' !== $failure['code'] ? ' ' . $failure['code'] : '';
        $msg  = '' !== $failure['message'] ? ': ' . substr( $failure['message'], 0, 300 ) : '';
        return $head . $code . $msg;
    }

    /**
     * Delay before the next attempt after $attempts failures in a row: 5 min,
     * doubling, capped at 1 h — well above the 5-min cron, so a refusing server
     * is never hit in a loop.
     *
     * @param int $attempts Failures so far, 1 or more.
     * @return int Seconds.
     */
    private function api_retry_delay( $attempts )
    {
        return (int) min( self::API_RETRY_MAX_DELAY, self::API_RETRY_BASE_DELAY * pow( 2, max( 0, (int) $attempts - 1 ) ) );
    }

    // ─── Helpers ─────────────────────────────────────────────────────────────

    /**
     * Returns a standardized error REST response.
     *
     * @param string $code    Error code.
     * @param string $message Human-readable message.
     * @param int    $status  HTTP status code.
     * @param array  $extra   Extra keys merged into the 'error' object, for codes
     *                        that carry machine-readable detail alongside the
     *                        message. Never overrides 'code' or 'message'.
     *
     * @return WP_REST_Response
     */
    /**
     * A WP_Error seo_plugin_not_writable (seo_write_targets_or_error()) as a
     * REST error, its data (seo_plugins, refused, unmanaged) included.
     *
     * @param WP_Error $error The refusal.
     * @return WP_REST_Response
     */
    private function seo_not_writable_response(WP_Error $error)
    {
        $data = (array) $error->get_error_data();
        $status = isset($data['status']) ? (int) $data['status'] : 409;
        unset($data['status']);
        return $this->error_response($error->get_error_code(), $error->get_error_message(), $status, $data);
    }

    /**
     * A REST error response.
     *
     * @param string $code    Error code.
     * @param string $message Message.
     * @param int    $status  HTTP status.
     * @param array  $extra   More keys of the error object.
     * @return WP_REST_Response
     */
    private function error_response($code, $message, $status = 400, array $extra = array())
    {
        return new WP_REST_Response(array(
            'success' => false,
            'error'   => array_merge(array(
                'code'    => $code,
                'message' => $message,
            ), array_diff_key($extra, array('code' => 1, 'message' => 1))),
        ), $status);
    }
}

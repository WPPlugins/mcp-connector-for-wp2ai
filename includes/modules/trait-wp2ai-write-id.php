<?php
/**
 * Write id: the routes a second send would write twice (a second variation,
 * draft, upload, revision...) take a write_id from wp2ai. The plugin keeps,
 * for at least WRITE_ID_TTL seconds, the id, a fingerprint of the request
 * without it, and the first answer:
 *   - the same id with the same request answers the first answer again,
 *     with write_replayed: true, and writes nothing;
 *   - the same id with another request is refused (write_id_reused, 409);
 *   - while the first pass is still running: write_in_progress, 409.
 * A request without write_id runs as before.
 *
 * Part of WP2AI_REST_API (includes/class-wp2ai-rest-api.php), which holds
 * the constants and the state this code uses.
 */

if (! defined('ABSPATH')) {
    exit;
}

trait WP2AI_Write_Id_Module
{
    /**
     * Runs a route through its write id when it is one of WRITE_ID_ROUTES
     * and the request carries one; otherwise runs it as is.
     *
     * @param WP_REST_Request $request Request.
     * @param callable        $run     Runs the route, returns its answer.
     * @return mixed
     */
    private function run_with_write_id($request, callable $run)
    {
        if (! $request instanceof WP_REST_Request || ! $this->is_write_id_route($request)) {
            return $run();
        }
        $write_id = $request->get_param('write_id');
        if (null === $write_id || '' === $write_id) {
            return $run();
        }
        if (! is_string($write_id) || ! preg_match('/^[0-9A-Fa-f]{8}-?[0-9A-Fa-f]{4}-?[0-9A-Fa-f]{4}-?[0-9A-Fa-f]{4}-?[0-9A-Fa-f]{12}$/', $write_id)) {
            return $this->error_response('invalid_write_id', 'write_id is a UUID. Nothing was written.', 400);
        }

        $option      = self::WRITE_ID_OPTION_PREFIX . md5(strtolower($write_id));
        $fingerprint = $this->write_fingerprint($request);
        $record      = array('fingerprint' => $fingerprint, 'state' => 'running', 'started_at' => time());

        if (! add_option($option, $record, '', 'no')) {
            wp_cache_delete($option, 'options');
            $kept = get_option($option);
            if (is_array($kept) && 'running' === $kept['state'] && time() - (int) $kept['started_at'] > self::WRITE_ID_STALE_AFTER) {
                // The first pass died without an answer: run it again.
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
                error_log(sprintf('wp2ai: write_id %s on %s: its first pass started %d s ago and never answered; it is run again.', $write_id, $request->get_route(), time() - (int) $kept['started_at']));
                update_option($option, $record, 'no');
            } elseif (is_array($kept) && isset($kept['fingerprint'])) {
                if (! hash_equals((string) $kept['fingerprint'], $fingerprint)) {
                    return $this->error_response('write_id_reused', 'This write_id was already used for a different request. Nothing was written.', 409, array('details' => array('write_id' => $write_id)));
                }
                if ('running' === $kept['state']) {
                    return $this->error_response('write_in_progress', 'The first send of this write is still running. Nothing was written again.', 409, array('details' => array('write_id' => $write_id)));
                }
                $response = new WP_REST_Response(is_array($kept['data']) ? array_merge($kept['data'], array('write_replayed' => true)) : $kept['data'], (int) $kept['status']);
                return $response;
            } else {
                update_option($option, $record, 'no');
            }
        }

        try {
            $response = $run();
        } catch (\Throwable $e) {
            delete_option($option);
            throw $e;
        }

        $response = $response instanceof WP_Error ? rest_convert_error_to_response($response) : rest_ensure_response($response);
        $status   = (int) $response->get_status();
        if ($status >= 500) {
            // Nothing final to replay: a new send runs again.
            delete_option($option);
            return $response;
        }
        $data = $response->get_data();
        if (is_array($data)) {
            $data['write_replayed'] = false;
            $response->set_data($data);
        }
        update_option($option, array(
            'fingerprint' => $fingerprint,
            'state'       => 'done',
            'started_at'  => $record['started_at'],
            'expires_at'  => time() + self::WRITE_ID_TTL,
            'status'      => $status,
            'data'        => $data,
        ), 'no');
        $this->prune_write_ids();
        return $response;
    }

    /**
     * Whether a request is one of the writes a write_id protects.
     *
     * @param WP_REST_Request $request Request.
     * @return bool
     */
    private function is_write_id_route($request)
    {
        if ('POST' !== strtoupper((string) $request->get_method())) {
            return false;
        }
        $route  = rtrim((string) $request->get_route(), '/');
        $prefix = '#^' . preg_quote('/' . self::NAMESPACE . '/', '#');
        return (bool) preg_match($prefix . '(product/\d+(/variations|/stock)?|create-revision/\d+|create-draft(/\d+)?|patch-content/\d+|blocks/\d+|media/upload|media/upload-from-url|manage-term)$#', $route);
    }

    /**
     * The fingerprint of a request without its write_id: method, route,
     * body (JSON, form fields) and the content of any file sent.
     *
     * @param WP_REST_Request $request Request.
     * @return string
     */
    private function write_fingerprint($request)
    {
        $json = $request->get_json_params();
        $body = is_array($json) ? $json : (array) $request->get_body_params();
        unset($body['write_id']);
        $files = array();
        foreach ((array) $request->get_file_params() as $field => $file) {
            if (is_array($file) && isset($file['tmp_name']) && is_string($file['tmp_name']) && is_readable($file['tmp_name'])) {
                $files[$field] = array(isset($file['name']) ? (string) $file['name'] : '', (string) hash_file('sha256', $file['tmp_name']));
            }
        }
        return hash('sha256', wp_json_encode(array(
            strtoupper((string) $request->get_method()),
            rtrim((string) $request->get_route(), '/'),
            $this->write_canonical($body),
            $files,
        )));
    }

    /**
     * An array with its object keys sorted, recursively: the same request
     * written with its keys in another order has the same fingerprint.
     *
     * @param mixed $value Value.
     * @return mixed
     */
    private function write_canonical($value)
    {
        if (! is_array($value)) {
            return $value;
        }
        $is_list = array() === $value || array_keys($value) === range(0, count($value) - 1);
        if (! $is_list) {
            ksort($value);
        }
        foreach ($value as $k => $v) {
            $value[$k] = $this->write_canonical($v);
        }
        return $value;
    }

    /**
     * Removes the write ids past their TTL, at most once an hour.
     *
     * @return void
     */
    private function prune_write_ids()
    {
        if (false !== get_transient('wp2ai_write_ids_pruned')) {
            return;
        }
        set_transient('wp2ai_write_ids_pruned', 1, HOUR_IN_SECONDS);
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Expiry scan of wp2ai's own options; nothing to cache.
        $names = $wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 2000", $wpdb->esc_like(self::WRITE_ID_OPTION_PREFIX) . '%'));
        foreach ((array) $names as $name) {
            $kept = get_option($name);
            $done_expired    = is_array($kept) && isset($kept['expires_at']) && (int) $kept['expires_at'] < time();
            $running_expired = is_array($kept) && 'running' === ($kept['state'] ?? '') && time() - (int) ($kept['started_at'] ?? 0) > self::WRITE_ID_TTL;
            if (! is_array($kept) || $done_expired || $running_expired) {
                delete_option($name);
            }
        }
    }
}

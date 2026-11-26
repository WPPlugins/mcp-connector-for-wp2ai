<?php
/**
 * Connection lifecycle: revoking the connection from wp2ai, and retrying a revocation wp2ai has not confirmed yet.
 *
 * Part of WP2AI_REST_API (includes/class-wp2ai-rest-api.php), which holds
 * the constants and the state this code uses.
 */

if (! defined('ABSPATH')) {
    exit;
}

trait WP2AI_Pairing_Module
{
    // ─── Endpoint: revoke-connection ────────────────────────────────────────

    /**
     * Drops this site's stored connection: status, pairing fields, connection_id,
     * connector_id and connector_secret.
     *
     * Authenticated like every other write route, with the connector secret the
     * call is about to destroy — verify_connector_secret() runs as the
     * permission_callback and has already matched by the time this is entered.
     * That is what makes the route safe to expose: only a holder of the current
     * secret can revoke it, and doing so costs them the ability to call again.
     *
     * The operation is idempotent in effect but not in authentication: a second
     * call presents a secret this site no longer stores, so verify_connector_secret()
     * answers 403 wp2ai_not_paired before reaching this handler. A caller that
     * retries after a lost response should read that 403 as success.
     *
     * Local-only by design. Nothing is reported back to Supabase from here — the
     * revocation is assumed to have originated there, and calling back would only
     * echo to the caller what it already knows. The opposite direction, a
     * disconnection started from the WordPress admin, is what
     * WP2AI_Admin::handle_disconnect() notifies.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function handle_revoke_connection($request)
    {
        WP2AI_Storage::reset_connection();

        return new WP_REST_Response(array(
            'success' => true,
            'revoked' => true,
        ), 200);
    }

    /**
     * Sends again the acknowledgement of a pairing exchange left pending
     * by the callback (WP2AI_Storage::PENDING_PAIRING_OPTION), once per
     * poll, until wp2ai answers it or its ack_deadline passes
     * (WP2AI_API::settle_pending_pairing(), which logs each outcome).
     *
     * @return void
     */
    private function retry_pending_pairing_ack()
    {
        // Whatever happens here, the rest of the poll runs.
        try {
            if (! is_array(get_option(WP2AI_Storage::PENDING_PAIRING_OPTION))) {
                return;
            }
            $api = new WP2AI_API();
            $api->settle_pending_pairing();
        } catch (\Throwable $e) {
            $this->log_entry_point_failure('pairing acknowledgement', $e);
        }
    }

    /**
     * Retries a revocation wp2ai did not confirm at disconnection
     * (WP2AI_Storage::PENDING_REVOCATION_OPTION), once its delay is over —
     * never faster than the 5-min poll.
     *
     * Confirmed: the kept id and secret hash are deleted, and it is logged.
     * Refused: the attempt is counted, logged, and the next one waits
     * api_retry_delay() (5 min, doubling, at most 1 h). At
     * REVOCATION_MAX_ATTEMPTS they are deleted too, logged, and the plugin page
     * tells the admin to remove the site from their wp2ai account
     * (UNCONFIRMED_REVOCATION_OPTION).
     *
     * @return void
     */
    private function retry_pending_revocation()
    {
        $pending = get_option(WP2AI_Storage::PENDING_REVOCATION_OPTION);
        if (!is_array($pending) || empty($pending['connector_id']) || empty($pending['connector_secret_hash'])) {
            return;
        }
        if (!empty($pending['next_at']) && time() < (int) $pending['next_at']) {
            return;
        }

        $api    = new WP2AI_API();
        $result = $api->notify_disconnect((string) $pending['connector_id'], (string) $pending['connector_secret_hash']);

        if (true === $result) {
            delete_option(WP2AI_Storage::PENDING_REVOCATION_OPTION);
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf(
                'wp2ai: wp2ai confirmed the revocation of connector %s at attempt %d; its id and secret hash are deleted.',
                $pending['connector_id'],
                (int) $pending['attempts'] + 1
            ));
            return;
        }

        $attempts = (int) $pending['attempts'] + 1;
        $error    = $result->get_error_message();

        if ($attempts >= WP2AI_Storage::REVOCATION_MAX_ATTEMPTS) {
            delete_option(WP2AI_Storage::PENDING_REVOCATION_OPTION);
            update_option(WP2AI_Storage::UNCONFIRMED_REVOCATION_OPTION, array(
                'connector_id' => (string) $pending['connector_id'],
                'given_up_at'  => time(),
                'last_error'   => $error,
            ), false);
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf(
                'wp2ai: revocation of connector %s never confirmed by wp2ai after %d attempts, last: %s. Its id and secret hash are deleted; the plugin page asks the admin to remove the site from their wp2ai account.',
                $pending['connector_id'],
                $attempts,
                $error
            ));
            return;
        }

        $delay               = $this->api_retry_delay($attempts);
        $pending['attempts']   = $attempts;
        $pending['next_at']    = time() + $delay;
        $pending['last_error'] = $error;
        update_option(WP2AI_Storage::PENDING_REVOCATION_OPTION, $pending, false);
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
        error_log(sprintf(
            'wp2ai: revocation of connector %s refused again — %s. Attempt %d of %d, next in %ds.',
            $pending['connector_id'],
            $error,
            $attempts,
            WP2AI_Storage::REVOCATION_MAX_ATTEMPTS,
            $delay
        ));
    }
}

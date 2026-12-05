<?php
/**
 * The 5-minute scheduled task: polls wp2ai for pending events, runs them and reports their outcome.
 *
 * Part of WP2AI_REST_API (includes/class-wp2ai-rest-api.php), which holds
 * the constants and the state this code uses.
 */

if (! defined('ABSPATH')) {
    exit;
}

trait WP2AI_Events_Module
{
    /**
     * Polls Supabase for pending events and executes them.
     *
     * Calls the get_pending_events Edge Function which:
     *   1. Verifies connector_id + connector_secret_hash
     *   2. Returns up to 10 pending wp_connector_events rows
     *   3. Marks them as 'processing' atomically to prevent double-execution
     *
     * @return void
     */
    public function poll_and_execute_events()
    {
        // The events are wp2ai's own work: what they change is not queued back.
        $suppressed = self::$post_processing_suppressed;
        self::$post_processing_suppressed = true;
        try {
            $this->poll_and_execute_events_guarded_body();
        } catch (\Throwable $e) {
            // An event not marked done yet stays pending on wp2ai: the next poll
            // fetches it again.
            $this->log_entry_point_failure('poll', $e);
        } finally {
            self::$post_processing_suppressed = $suppressed;
        }
    }

    /**
     * The work of poll_and_execute_events(), which guards it.
     *
     * Cron and shutdown entry point: everything it runs reads options and
     * other state through filters any plugin can hook. A throw that nothing
     * below turned into an error is logged here, never left uncaught.
     *
     * @return void
     */
    private function poll_and_execute_events_guarded_body()
    {
        // First, and whatever the connection: a revocation still to confirm
        // belongs to a connection this site no longer has.
        $this->retry_pending_revocation();
        // Then a pairing exchange still to acknowledge: its credentials are
        // not the connection yet, so it runs whatever the connection too.
        $this->retry_pending_pairing_ack();

        $connector_id     = (string) WP2AI_Storage::get('connector_id');
        $connector_secret = (string) WP2AI_Storage::get('connector_secret');

        if (empty($connector_id) || empty($connector_secret)) {
            return;
        }

        // A full sync in progress advances by one batch per execution and normally
        // schedules its own next step. This is the safety net for a step that was
        // never scheduled or never fired: the poll is the one thing on this site
        // guaranteed to come back. Nothing happens here when a step is already queued.
        $this->resume_stalled_sync_walk();
        $this->flush_event_reports($connector_id, $connector_secret);
        $this->flush_post_change_notifications($connector_id, $connector_secret);
        $this->retry_failed_post_pushes($connector_id, $connector_secret);
        $this->run_post_processing_flush();
        $this->run_template_changes_flush();
        // At most every BLOCKING_DIAGNOSTIC_TTL: what may keep wp2ai from
        // reaching this site, sent with this poll. A throw never stops it.
        try {
            $this->refresh_blocking_diagnostic();
        } catch (\Throwable $e) {
            $this->log_entry_point_failure('blocking diagnostic', $e);
        }

        // Call the get_pending_events Edge Function
        $response = wp_remote_post(
            trailingslashit(WP2AI_API_BASE_URL) . 'get_pending_events',
            array(
                'timeout' => 15,
                'headers' => array('Content-Type' => 'application/json'),
                'body'    => wp_json_encode(array_merge(array(
                    'connector_id'          => $connector_id,
                    'connector_secret_hash' => hash('sha256', $connector_secret),
                    'limit'                 => 10,
                    // Send versions on every poll so wp_connections stays current
                    // even without a full sync — version badge always reflects reality.
                ), $this->get_version_payload(), $this->blocking_diagnostic_envelope())),
            )
        );

        // A refusal — 503 while the server's database is down included — only
        // skips this poll: the events stay pending on the server and the next
        // cron tick asks again. It never touches the connection.
        $failure = $this->api_response_failure($response);
        if (null !== $failure) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf(
                'wp2ai: get_pending_events failed — %s. Pending work is left on the server for the next poll.',
                $this->describe_api_failure($failure)
            ));
            return;
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);

        // The landmark list wp2ai keeps for the page reads, when it sends one:
        // taken before the events, so this poll's reads already use it.
        $this->accept_rendered_landmarks($body);

        if (! is_array($body) || empty($body['events'])) {
            // No pending events — still process the SEO scrape queue.
            $this->scrape_seo_batch();
            return;
        }

        // Execute each pending event
        foreach ((array) $body['events'] as $event) {
            $event_id    = isset($event['id']) ? (string) $event['id'] : '';
            $action_type = isset($event['event_type']) ? (string) $event['event_type'] : '';
            $payload     = isset($event['event_payload']) && is_array($event['event_payload'])
                ? $event['event_payload']
                : array();

            $success      = false;
            $error_message = '';
            // Cleared by an action that completes its event itself, later and from
            // somewhere else. Everything else reports its outcome below.
            $owns_event   = true;

            switch ($action_type) {
                case 'update_post':
                    $result = $this->execute_update_post($payload);
                    if (is_wp_error($result)) {
                        $error_message = $result->get_error_message();
                    } else {
                        $success = true;
                    }
                    break;

                case 'sync_started':
                    // Full sync. Still dispatched to /trigger-sync over a loopback,
                    // batch by batch: the projection must not execute under
                    // DOING_CRON. See dispatch_loopback_sync().
                    //
                    // The walk spans several executions, so it — not this loop —
                    // closes the event, whenever it reaches the end of the site or
                    // gives up. Only a refusal to start is reported from here.
                    $result = $this->start_sync_walk($event_id, $connector_id, $connector_secret);
                    if (is_wp_error($result)) {
                        $error_message = $result->get_error_message();
                    } else {
                        $owns_event = false;
                    }
                    break;

                case 'sync_post':
                    // Single post sync triggered by save_post hook or manual request.
                    // Same loopback dispatch as the full sync above, with an explicit
                    // id instead of a page window.
                    $wp_post_id = isset($payload['wp_post_id']) ? (int) $payload['wp_post_id'] : 0;
                    if ($wp_post_id > 0) {
                        $result = $this->dispatch_loopback_sync(
                            array('post_ids' => array($wp_post_id)),
                            $connector_secret,
                            60
                        );
                        if (is_wp_error($result)) {
                            $error_message = $result->get_error_message();
                        } elseif (!empty($result['unreadable_ids'])) {
                            // The cause, cleaned as seo_read_warnings are, when
                            // trigger-sync gave one (describe_unsent_post()).
                            $cause = isset($result['unreadable'][0]['error']) ? (string) $result['unreadable'][0]['error'] : '';
                            $error_message = sprintf(
                                'Post %d could not be read for the sync (a filter or another plugin failed)%s',
                                $wp_post_id,
                                '' !== $cause ? ': ' . $cause : '.'
                            );
                        } elseif (!empty($result['missing_ids'])) {
                            // Preserves what sync_single_post's WP_Error used to say:
                            // the id exists in the payload but names nothing this
                            // index accepts — a revision, an unsupported post type,
                            // or a post that is simply gone.
                            $error_message = sprintf(
                                'Post %d not found, or not an indexable post/page.',
                                $wp_post_id
                            );
                        } else {
                            $success = true;
                        }
                    } else {
                        $error_message = 'Missing wp_post_id in payload';
                    }
                    break;

                default:
                    $error_message = "Unsupported action_type: {$action_type}";
            }

            // Report result back to Supabase, unless the action took the event over.
            if ($owns_event) {
                $this->mark_event_done($event_id, $success, $error_message, $connector_id, $connector_secret);
            }
        }

        // Read as many queued pages as fit in SEO_SCRAPE_READ_BUDGET seconds.
        // Runs after events to avoid competing for the cron execution window.
        $this->scrape_seo_batch();
    }

    private function mark_event_done($event_id, $success, $error_message, $connector_id, $connector_secret)
    {
        if (empty($event_id)) {
            return;
        }

        // $success: true (done), false (error), or 'partial' — a full sync that
        // reached the end but left posts out.
        $report = array(
            'event_id'      => (string) $event_id,
            'status'        => 'partial' === $success ? 'partial' : ($success ? 'done' : 'error'),
            'error_message' => $error_message,
        );
        if (!$this->send_event_report($report, $connector_id, $connector_secret)) {
            // Kept, not lost: the event's outcome is sent again by the next poll
            // (flush_event_reports()). Left unreported, the server would reap it
            // as an error whatever the action did.
            // Each outcome names the connection its event belongs to:
            // flush_event_reports() never sends it under another one.
            $pending   = (array) get_option(self::EVENT_REPORTS_OPTION, array());
            $pending[] = array_merge($report, array('attempts' => 1, 'connector_id' => (string) $connector_id));
            update_option(self::EVENT_REPORTS_OPTION, $pending, false);
        }
    }

    /**
     * Sends one event outcome to mark_event_done and waits for the answer.
     *
     * Blocking, 10 s at most: an outcome is only taken as recorded on a 2xx.
     * A refusal is logged, with status, error code and message.
     *
     * 'partial' is only known to servers from 0.6.137 on: an older one answers
     * 400 to it. The same outcome is then sent again as 'error', same message,
     * and the fallback logged; $report is updated, so that a report kept for
     * a retry is kept as what the server accepts.
     *
     * @param array  $report           event_id, status ('done' | 'error' | 'partial'), error_message.
     * @param string $connector_id     Connector UUID.
     * @param string $connector_secret Plain connector secret.
     * @return bool Whether the server confirmed it.
     */
    private function send_event_report(array &$report, $connector_id, $connector_secret)
    {
        $failure = $this->post_event_report($report, $connector_id, $connector_secret);
        if (null !== $failure && 'partial' === $report['status'] && 400 === (int) $failure['status']) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf(
                'wp2ai: mark_event_done refused status partial for event %s (%s); sent again as error, same message.',
                $report['event_id'],
                $this->describe_api_failure($failure)
            ));
            $report['status'] = 'error';
            $failure = $this->post_event_report($report, $connector_id, $connector_secret);
        }
        return null === $failure;
    }

    /**
     * One mark_event_done request. A refusal is logged.
     *
     * @param array  $report           event_id, status, error_message.
     * @param string $connector_id     Connector UUID.
     * @param string $connector_secret Plain connector secret.
     * @return array|null The failure (api_response_failure()), null when confirmed.
     */
    private function post_event_report(array $report, $connector_id, $connector_secret)
    {
        $response = wp_remote_post(
            trailingslashit(WP2AI_API_BASE_URL) . 'mark_event_done',
            array(
                'timeout'  => 10,
                'blocking' => true,
                'headers'  => array('Content-Type' => 'application/json'),
                'body'     => wp_json_encode(array(
                    'event_id'              => $report['event_id'],
                    'connector_id'          => $connector_id,
                    'connector_secret_hash' => hash('sha256', $connector_secret),
                    'status'                => $report['status'],
                    'error_message'         => $report['error_message'],
                )),
            )
        );

        $failure = $this->api_response_failure($response);
        if (null === $failure) {
            return null;
        }
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
        error_log(sprintf(
            'wp2ai: mark_event_done for event %s (%s) refused — %s.',
            $report['event_id'],
            $report['status'],
            $this->describe_api_failure($failure)
        ));
        return $failure;
    }

    /**
     * Sends again the event outcomes mark_event_done refused
     * (EVENT_REPORTS_OPTION), once per poll — the 5-min cron, never in a loop.
     * An outcome leaves the list when confirmed, or after
     * SEO_SCRAPE_MAX_ATTEMPTS refusals, logged: the server then reaps the
     * event as an error.
     *
     * @param string $connector_id     Connector UUID.
     * @param string $connector_secret Plain connector secret.
     * @return void
     */
    private function flush_event_reports($connector_id, $connector_secret)
    {
        $pending = (array) get_option(self::EVENT_REPORTS_OPTION, array());
        if (empty($pending)) {
            return;
        }

        $kept = array();
        foreach ($pending as $report) {
            // An outcome kept under another connection — written by an
            // execution still running when the site was disconnected — is
            // dropped unsent. One kept before outcomes named their connection
            // is the current one's.
            if (isset($report['connector_id']) && (string) $report['connector_id'] !== (string) $connector_id) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
                error_log(sprintf('wp2ai: outcome of event %s was kept under another connection; dropped unsent.', $report['event_id']));
                continue;
            }
            // By reference: a 'partial' an older server refused is kept, if
            // still unsent, as the 'error' it was sent as.
            if ($this->send_event_report($report, $connector_id, $connector_secret)) {
                continue;
            }
            $report['attempts'] = (int) $report['attempts'] + 1;
            if ($report['attempts'] >= self::SEO_SCRAPE_MAX_ATTEMPTS) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
                error_log(sprintf(
                    'wp2ai: outcome of event %s (%s) refused %d times, given up; the server will reap the event as an error.',
                    $report['event_id'],
                    $report['status'],
                    $report['attempts']
                ));
                continue;
            }
            $kept[] = $report;
        }

        if (empty($kept)) {
            delete_option(self::EVENT_REPORTS_OPTION);
        } else {
            update_option(self::EVENT_REPORTS_OPTION, $kept, false);
        }
    }
}

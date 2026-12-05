<?php
/**
 * Synchronisation: content sync endpoints, the full-site sync walk, the post payload pushed to wp2ai and its helpers.
 *
 * Part of WP2AI_REST_API (includes/class-wp2ai-rest-api.php), which holds
 * the constants and the state this code uses.
 */

if (! defined('ABSPATH')) {
    exit;
}

trait WP2AI_Sync_Module
{
    // ─── Endpoint: sync-content ──────────────────────────────────────────────

    /**
     * Receives posts pushed from Supabase and updates them in WordPress.
     *
     * This is the reverse sync direction: Supabase → WordPress.
     * Used to apply bulk corrections or content refreshes initiated from the dashboard.
     *
     * Expected payload:
     *   { "posts": [ { "wp_post_id": 42, "fields": { ... } }, ... ] }
     *
     * @param WP_REST_Request $request Incoming request.
     *
     * @return WP_REST_Response
     */
    public function handle_sync_content($request)
    {
        $body  = $request->get_json_params();
        $posts = isset($body['posts']) && is_array($body['posts']) ? $body['posts'] : array();

        if (empty($posts)) {
            return $this->error_response('missing_posts', 'posts array is missing or empty.', 400);
        }

        $results  = array();
        $success  = 0;
        $failures = 0;

        foreach ($posts as $post_data) {
            if (! is_array($post_data)) {
                continue;
            }

            $result = $this->execute_update_post($post_data);

            if (is_wp_error($result)) {
                $results[] = array(
                    'wp_post_id' => isset($post_data['wp_post_id']) ? (int) $post_data['wp_post_id'] : null,
                    'success'    => false,
                    'error'      => $result->get_error_message(),
                    'error_code' => $result->get_error_code(),
                    'code'       => $result->get_error_code(),
                ) + $this->error_element($result);
                $failures++;
            } else {
                $results[] = array_merge($result, array('success' => true));
                $success++;
            }
        }

        return new WP_REST_Response($this->with_removed_elements(array(
            'success'  => $failures === 0,
            'code'     => $failures === 0 ? null : 'posts_failed',
            'synced'   => $success,
            'failed'   => $failures,
            'results'  => $results,
        )), 200);
    }

    /**
     * REST handler: paginated sync — the caller walks the site by calling this
     * repeatedly with an increasing offset. Returns count=0 when no more posts at
     * the given offset (sync complete). Each batch stays small so this returns
     * quickly; the callers below all ask for 50, the ceiling this endpoint allows.
     *
     * Three clients call it today:
     *   - wp2ai-app, for the client-driven sync it walks itself;
     *   - the WP-Cron dispatcher, over an authenticated loopback (since v0.6.96);
     *   - wp2ai-mcp's sync_site tool, which calls this endpoint directly.
     *
     * The loopback exists because poll_and_execute_events() no longer runs
     * sync_all_posts() / sync_single_post() in its own process: routing through
     * this endpoint makes the projection run in a plain REST request instead of
     * under DOING_CRON, which is the only context in which Elementor exposes the
     * heading tag control. Two request shapes, one body:
     *
     *   {"offset": 0, "limit": 50}   — the page walk. limit is capped at 50 and
     *                                  falls back to 25 only when omitted.
     *   {"post_ids": [123, 456]}     — an explicit set, used for sync_post events.
     *
     * Starting a fresh run — no post_ids, offset 0 — is rate limited to one per
     * SYNC_COOLDOWN_TTL seconds and answered with sync_cooldown_active otherwise.
     * The limit sits on that shape rather than on the endpoint because all three
     * clients above walk the site by calling this repeatedly: a per-request limit
     * would refuse every batch after the first and break the walk it is meant to
     * protect.
     *
     * post_ids takes precedence when present. The post_type / post_status filter is
     * the same in both shapes, which is what keeps revisions and unsupported types
     * out of wp_posts_index: an id that does not match comes back in missing_ids
     * rather than being silently dropped, so the caller can report it the way
     * sync_single_post's WP_Error used to.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function handle_trigger_sync( $request )
    {
        $this->arm_loopback_fatal_capture((string) $request->get_header(self::LOOPBACK_ID_HEADER));

        $connector_id     = (string) WP2AI_Storage::get('connector_id');
        $connector_secret = (string) WP2AI_Storage::get('connector_secret');

        if (empty($connector_id) || empty($connector_secret)) {
            return new WP_REST_Response(array(
                'triggered' => false,
                'count'     => 0,
                'error'     => 'Site not connected.',
                'code'      => 'not_configured',
            ), 200);
        }

        $body = $request->get_json_params() ?? array();

        $requested_ids = array();
        if (!empty($body['post_ids']) && is_array($body['post_ids'])) {
            foreach ($body['post_ids'] as $raw_id) {
                $id = (int) $raw_id;
                if ($id > 0) {
                    $requested_ids[$id] = $id;
                }
            }
            // Same ceiling as the page walk below — one request stays one batch.
            $requested_ids = array_slice(array_values($requested_ids), 0, 50);
        }

        // Cooldown, applied to the start of a full-site run only.
        //
        // A run start is the first page of the page walk: no post_ids, offset 0.
        // That is the shape all three entry points open a run with — wp2ai-mcp's
        // sync_site tool, the app's "Refresh" button coming in over wp_relay, and
        // the WP-Cron dispatcher's loopback for a 'sync_started' event, which
        // reaches this endpoint like any other client (see dispatch_loopback_sync).
        // One guard here therefore covers all three. The cron walk, refused,
        // waits the cooldown out instead of ending (run_sync_walk_step()).
        //
        // Continuation batches (offset > 0) and targeted post_ids requests are
        // deliberately exempt: they are not new runs, and refusing them would
        // strand an in-flight walk halfway through the site and break the
        // sync_post path that the editor's save depends on.
        if (empty($requested_ids) && 0 === (isset($body['offset']) ? max(0, (int) $body['offset']) : 0)) {
            $cooldown_until = (int) get_transient(self::SYNC_COOLDOWN_TRANSIENT);
            $remaining      = $cooldown_until - time();

            if ($remaining > 0) {
                return $this->error_response(
                    'sync_cooldown_active',
                    sprintf(
                        'A sync was started less than %d seconds ago. The next one is accepted in %d seconds.',
                        self::SYNC_COOLDOWN_TTL,
                        $remaining
                    ),
                    429,
                    array('retry_after_seconds' => $remaining)
                );
            }

            // Set before any work starts, so two runs arriving together cannot both
            // get through — the same posture as the per-post push debounce.
            set_transient(
                self::SYNC_COOLDOWN_TRANSIENT,
                time() + self::SYNC_COOLDOWN_TTL,
                self::SYNC_COOLDOWN_TTL
            );
        }

        if (!empty($requested_ids)) {
            // WP_Query runs filters any plugin can hook (pre_get_posts,
            // posts_clauses...): a query that throws reads none of the posts,
            // each reported unreadable.
            try {
                $posts = get_posts(array(
                    'post_type'   => self::synced_post_types(),
                    'post_status' => array('publish', 'draft', 'trash', 'future', 'private', 'pending'),
                    'post__in'    => $requested_ids,
                    'numberposts' => count($requested_ids),
                    'orderby'     => 'post__in',
                ));
            } catch (\Throwable $e) {
                return new WP_REST_Response(array(
                    'triggered'      => true,
                    'count'          => 0,
                    'error'          => $this->describe_post_query_failure($e),
                    'code'           => 'post_query_failed',
                    'synced_ids'     => array(),
                    'missing_ids'    => array(),
                    'unreadable_ids' => $requested_ids,
                    'unreadable'     => array(),
                ), 200);
            }

            $found   = array();
            foreach ($posts as $post) {
                $found[] = (int) $post->ID;
            }
            $missing = array_values(array_diff($requested_ids, $found));

            if (empty($posts)) {
                // Nothing indexable in the request. Not an error in itself — the
                // caller decides, from missing_ids, whether that is a failure.
                return new WP_REST_Response(array(
                    'triggered'     => true,
                    'count'         => 0,
                    'synced_ids'    => array(),
                    'missing_ids'   => $missing,
                ), 200);
            }

            // A targeted set, not a walk: the cron sync_post event lands here.
            $result = $this->push_posts($posts, $connector_id, $connector_secret, 'post');
            // Posts push_posts() had to leave out: their content could not be read.
            // Posts of the chunks pushed before a failing one stay counted.
            $unsent     = $this->unsent_posts;
            $unreadable = array_keys($unsent);
            $synced     = is_wp_error($result) ? array() : array_values(array_diff($found, $unreadable));

            return new WP_REST_Response(array_merge(array(
                'triggered'      => true,
                'count'          => count($synced),
                'error'          => is_wp_error($result) ? $result->get_error_message() : null,
                'code'           => is_wp_error($result) ? $result->get_error_code() : null,
                'synced_ids'     => $synced,
                'missing_ids'    => $missing,
                'unreadable_ids' => $unreadable,
                // With each one's cause, for the sync_post event.
                'unreadable'     => $this->unsent_posts_list($unsent),
            ), $this->push_answer_fields($result)), 200);
        }

        $offset = isset($body['offset']) ? max(0, (int) $body['offset']) : 0;
        $limit  = isset($body['limit'])  ? min(50, max(1, (int) $body['limit'])) : 25;

        // The last page of a walk reports the walk (sync_walk_end) in its
        // push: that push must happen even when the caller stopped waiting —
        // the relay's or pluginFetch's timeout, a loopback cut off by its own.
        // Same posture as WordPress core's wp-cron.php.
        if (function_exists('ignore_user_abort')) {
            ignore_user_abort(true);
        }

        $walk = $this->open_site_walk_page($offset, $limit);

        // A walk carries site_environment once: from its first page on, every
        // site-scope request offers it until one that held it is confirmed.
        // A page with nothing to push (every post unreadable) passes it on to
        // the next page in the walk's record, the walk end report included.
        $this->site_environment_due = !empty($walk['site_environment_pending']);

        // Fetch the requested page of posts ordered by ID for stable pagination.
        // A query that throws (a WP_Query filter) cannot be walked past: the
        // batch answers an error, which ends the walk with it recorded.
        try {
            $posts = get_posts(array(
                'post_type'   => self::synced_post_types(),
                'post_status' => array('publish', 'draft', 'trash', 'future', 'private', 'pending'),
                'numberposts' => $limit,
                'offset'      => $offset,
                'orderby'     => 'ID',
                'order'       => 'ASC',
            ));
        } catch (\Throwable $e) {
            $this->close_site_walk_page($walk, $offset, $limit, null);
            return new WP_REST_Response(array(
                'triggered'       => true,
                'count'           => 0,
                'error'           => $this->describe_post_query_failure($e),
                'code'            => 'post_query_failed',
                'error_transient' => false,
            ), 200);
        }

        // A page shorter than the limit, the empty probe included, is the
        // walk's last: its push carries the walk's report. The posts it leaves
        // out are added to unsent_count by push_posts().
        $walk_end = null;
        if (count($posts) < $limit) {
            $walk_end = array(
                'contiguous'   => true === $walk['contiguous'],
                'total'        => (int) $walk['total'] + count($posts),
                'unsent_count' => (int) $walk['unsent_count'],
            );
        }

        if (empty($posts)) {
            // No more posts at this offset — Flutter knows sync is complete.
            // Nothing to upsert: the report goes on its own.
            $this->push_posts(array(), $connector_id, $connector_secret, 'site', null, true, $walk_end);
            $this->close_site_walk_page($walk, $offset, $limit, 0);
            $this->note_site_walk_batch($offset, $limit, 0);

            return new WP_REST_Response(array(
                'triggered' => true,
                'count'     => 0,
            ), 200);
        }

        // Every page of the walk, first and continuation alike, is part of a
        // full-site sync — sync_site, the app's refresh and the cron walk.
        $result = $this->push_posts($posts, $connector_id, $connector_secret, 'site', null, true, $walk_end);
        // Left-out posts of the chunks pushed before a failing one stay
        // counted: the walk keeps them even when this batch fails.
        $unsent = $this->unsent_posts;

        $this->close_site_walk_page($walk, $offset, $limit, is_wp_error($result) ? null : count($posts), count($unsent));

        if (!is_wp_error($result)) {
            $this->note_site_walk_batch($offset, $limit, count($posts), $unsent);
        }

        $error_data = is_wp_error($result) ? $result->get_error_data() : null;

        $answer = array_merge(array(
            'triggered'       => true,
            // Posts read, left-out ones included: the walk paginates on it (a
            // short batch is the last one), and subtracts 'unreadable'.
            'count'           => is_wp_error($result) ? 0 : count($posts),
            'error'           => is_wp_error($result) ? $result->get_error_message() : null,
            'code'            => is_wp_error($result) ? $result->get_error_code() : null,
            // Posts of this batch left out, with their cause: the cron walk
            // reports its sync as partial with them (finish_sync_walk()).
            'unreadable'      => $this->unsent_posts_list($unsent),
            // true when the wp2ai API refused the batch in a way worth retrying
            // later (transport error, 429, 5xx): see run_sync_walk_step().
            'error_transient' => is_array($error_data) && !empty($error_data['api_transient']),
        ), $this->push_answer_fields($result));

        $this->keep_late_loopback_answer($request, $answer);

        return new WP_REST_Response($answer, 200);
    }

    /**
     * Keeps the answer of a cron walk's page that outlasted the walk's wait
     * (LOOPBACK_WAIT_HEADER), for the walk to collect at its next step
     * (take_awaited_loopback_page()). A page answered in time, or a request
     * that is not the walk's loopback, keeps nothing.
     *
     * @param WP_REST_Request $request The trigger-sync request.
     * @param array           $answer  Its answer.
     * @return void
     */
    private function keep_late_loopback_answer($request, array $answer)
    {
        $loopback_id = (string) $request->get_header(self::LOOPBACK_ID_HEADER);
        $wait        = (int) $request->get_header(self::LOOPBACK_WAIT_HEADER);

        if ($wait <= 0 || !wp_is_uuid($loopback_id, 4)) {
            return;
        }
        if (microtime(true) - $this->push_request_start() < $wait - self::LOOPBACK_LATE_MARGIN) {
            return;
        }

        // set_transient() runs filters any plugin can hook.
        try {
            set_transient(self::LOOPBACK_ANSWER_TRANSIENT_PREFIX . md5($loopback_id), $answer, HOUR_IN_SECONDS);
        } catch (\Throwable $e) {
            // The walk then gives the page up after SYNC_WALK_AWAIT_MAX, as
            // when its loopback timed out before this change.
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf('wp2ai: the answer of a sync page that outlasted the walk\'s wait could not be kept — %s: %s in %s:%d.', get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()));
        }
    }

    /**
     * The fields trigger-sync adds to its answer about the push, a contract
     * for wp2ai-mcp (new fields only):
     *
     *   split_resends, split_min_piece_posts  whenever the push resent posts
     *       in smaller pieces after a transport failure (push_split_chunk()),
     *       success or failure alike: the upsert_wp_posts requests sent as
     *       pieces, and the fewest posts of a piece that passed (null when
     *       none did).
     *   the facts of transport_failure_facts() (documented there)  when the
     *       push failed in transport: those of the last request that failed.
     *
     * Nothing otherwise: the answer is then exactly what it was.
     *
     * @param true|WP_Error $result What push_posts() returned.
     * @return array
     */
    private function push_answer_fields($result)
    {
        $fields = array();
        if ($this->push_split['resends'] > 0) {
            $fields['split_resends']         = (int) $this->push_split['resends'];
            $fields['split_min_piece_posts'] = $this->push_split['min_piece_posts'];
        }

        if (!is_wp_error($result)) {
            return $fields;
        }
        $data = $result->get_error_data();
        if (!is_array($data) || !isset($data['api_status']) || 0 !== (int) $data['api_status'] || !array_key_exists('transport_code', $data)) {
            return $fields;
        }
        foreach (array('transport_code', 'transport_errno', 'failed_chunk_bytes', 'failed_chunk_posts', 'failed_upload_bytes', 'failed_elapsed_ms', 'failed_started_ms', 'failed_timeout_s', 'failed_connect_ms', 'failed_tls_ms', 'http_transport', 'http_version', 'curl_version', 'proxy_constant', 'proxy_env', 'http_hook_plugins') as $key) {
            $fields[$key] = array_key_exists($key, $data) ? $data[$key] : null;
        }
        return $fields;
    }

    /**
     * The error handle_trigger_sync() answers, and logs, when its post query
     * throws.
     *
     * @param \Throwable $e What the query threw.
     * @return string
     */
    private function describe_post_query_failure($e)
    {
        $message = sprintf('The post query failed (a filter or another plugin): %s: %s', get_class($e), $e->getMessage());
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
        error_log(sprintf('wp2ai: %s in %s:%d.', $message, $e->getFile(), $e->getLine()));
        return $message;
    }

    /**
     * Sends one batch of sync work to /trigger-sync over an authenticated loopback.
     *
     * This is the whole point of the v0.6.96 change: the request it makes is an
     * ordinary REST request, so the work inside it runs with DOING_CRON absent and
     * REST_REQUEST set — the same context handle_sync_and_scrape and the Flutter
     * page walk have always run in, and the only one in which
     * el_heading_tag_control() has ever resolved. The 2026-07-29 captures showed
     * h1h2_control=none on every cron capture including those where the widget
     * registry was fully loaded, and never once on the REST path.
     *
     * Every failure is returned as a WP_Error and none is swallowed: the caller
     * turns it into a mark_event_done() 'error' so an event can never be left
     * pending because a loopback did not come back.
     *
     * @param array  $body             JSON body for /trigger-sync.
     * @param string $connector_secret Plain connector secret, for the Bearer token.
     * @param int    $timeout          Seconds to wait for the response.
     * @return array|WP_Error Decoded response body, or the reason it failed.
     */
    private function dispatch_loopback_sync(array $body, $connector_secret, $timeout)
    {
        $loopback_id = wp_generate_uuid4();

        // rest_url, https_local_ssl_verify and the HTTP API all run filters any
        // plugin can hook: a throw is a failed loopback, returned as below.
        try {
            $response = wp_remote_post(
                rest_url(self::NAMESPACE . '/trigger-sync'),
                array(
                    'timeout'   => (int) $timeout,
                    'blocking'  => true,
                    // Same posture WordPress core uses for its own loopbacks: a site
                    // with a self-signed or mismatched certificate must still be able
                    // to call itself.
                    'sslverify' => apply_filters('https_local_ssl_verify', false),
                    'headers'   => array(
                        'Content-Type'  => 'application/json',
                        // The endpoint's own permission_callback, verify_connector_secret().
                        'Authorization' => 'Bearer ' . hash('sha256', $connector_secret),
                        self::LOOPBACK_ID_HEADER => $loopback_id,
                        // How long this walk waits: a page still running
                        // past it keeps its answer (keep_late_loopback_answer()).
                        self::LOOPBACK_WAIT_HEADER => (string) (int) $timeout,
                    ),
                    'body'      => wp_json_encode($body),
                )
            );
        } catch (\Throwable $e) {
            $response = new WP_Error('http_request_failed', sprintf('the request threw %s: %s', get_class($e), $e->getMessage()));
        }

        if (is_wp_error($response)) {
            // A timeout can still have been ended by a fatal on the other side.
            $fatal = $this->take_loopback_fatal($loopback_id);
            // A plain timeout: the page may still be running, and keeps its
            // answer for the walk (keep_late_loopback_answer()).
            $data = null === $fatal && false !== stripos($response->get_error_message(), 'timed out')
                ? array('loopback_timed_out' => true, 'loopback_id' => $loopback_id)
                : '';
            return new WP_Error(
                'loopback_failed',
                'Loopback to trigger-sync failed: ' . $response->get_error_message()
                    . (null !== $fatal ? '; ' . $this->format_loopback_fatal($fatal) : ''),
                $data
            );
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        $raw    = (string) wp_remote_retrieve_body($response);

        if ($status < 200 || $status >= 300) {
            // The sync cooldown refused the batch (another run started less
            // than SYNC_COOLDOWN_TTL ago): the seconds it still runs, for the
            // walk to wait it out. See run_sync_walk_step().
            $refusal = json_decode($raw, true);
            $data    = array();
            if (429 === $status && is_array($refusal) && isset($refusal['error']['code']) && 'sync_cooldown_active' === $refusal['error']['code']) {
                $data['sync_cooldown_retry_after'] = isset($refusal['error']['retry_after_seconds'])
                    ? min(self::SYNC_COOLDOWN_TTL, max(1, (int) $refusal['error']['retry_after_seconds']))
                    : self::SYNC_COOLDOWN_TTL;
            }
            return new WP_Error(
                'loopback_http_error',
                sprintf('Loopback to trigger-sync returned HTTP %d: %s', $status, $this->describe_loopback_failure($raw, $loopback_id)),
                $data
            );
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            // Typically a fatal raised after a 200 was already sent: WordPress's
            // handler stays silent once headers are out, so only the loopback's own
            // record can name it.
            return new WP_Error(
                'loopback_unreadable',
                'Loopback to trigger-sync returned an unreadable body: ' . $this->describe_loopback_failure($raw, $loopback_id)
            );
        }

        return $this->loopback_page_result($decoded);
    }

    /**
     * Turns the decoded answer of a trigger-sync page, received or kept by a
     * late page (take_awaited_loopback_page()), into the walk's result.
     *
     * @param array $decoded The page's answer.
     * @return array|WP_Error The answer, or the error it reports.
     */
    private function loopback_page_result(array $decoded)
    {
        if (!empty($decoded['error'])) {
            return new WP_Error('loopback_sync_error', (string) $decoded['error'], array(
                'api_transient' => !empty($decoded['error_transient']),
                // Posts the failing batch had already left out: the walk keeps them.
                'unreadable'    => isset($decoded['unreadable']) ? (array) $decoded['unreadable'] : array(),
            ));
        }

        return $decoded;
    }

    /**
     * Describes why a loopback failed, naming the PHP fatal error whenever one is
     * known so its file and line are always part of the message.
     *
     * Sources, most reliable first: the loopback's own record (see
     * arm_loopback_fatal_capture()), then the data.error that WordPress's JSON
     * fatal-error body carries while WP_DEBUG_DISPLAY is on. Only when neither
     * names a fatal does the raw body stand in, cut to LOOPBACK_ERROR_BODY_MAX.
     *
     * @param string $raw         Response body of the loopback.
     * @param string $loopback_id Id the loopback was dispatched with.
     * @return string
     */
    private function describe_loopback_failure($raw, $loopback_id)
    {
        $fatal = $this->take_loopback_fatal($loopback_id);

        if (null === $fatal) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded) && isset($decoded['data']['error']) && is_array($decoded['data']['error'])) {
                $fatal = $decoded['data']['error'];
            }
        }

        if (null !== $fatal && !empty($fatal['file'])) {
            return $this->format_loopback_fatal($fatal);
        }

        return substr($raw, 0, self::LOOPBACK_ERROR_BODY_MAX);
    }

    /**
     * Formats an error_get_last()-shaped array. File and line come before the
     * message, and only the message is cut, so they survive any message length.
     *
     * @param array $fatal Keys type, message, file, line.
     * @return string
     */
    private function format_loopback_fatal(array $fatal)
    {
        return sprintf(
            'PHP fatal error (type %d) in %s:%d: %s',
            isset($fatal['type']) ? (int) $fatal['type'] : 0,
            isset($fatal['file']) ? (string) $fatal['file'] : '',
            isset($fatal['line']) ? (int) $fatal['line'] : 0,
            substr(isset($fatal['message']) ? (string) $fatal['message'] : '', 0, self::LOOPBACK_ERROR_BODY_MAX)
        );
    }

    /**
     * Returns and clears the fatal error recorded by the loopback with this id,
     * or null when that loopback recorded none.
     *
     * The option was written by another PHP process, so this request's runtime
     * cache — including a 'notoptions' entry left by an earlier miss in the same
     * cron run — is dropped for it before reading.
     *
     * @param string $loopback_id
     * @return array|null
     */
    private function take_loopback_fatal($loopback_id)
    {
        $this->forget_cached_option(self::LOOPBACK_FATAL_OPTION);

        $stored = get_option(self::LOOPBACK_FATAL_OPTION);

        if (!is_array($stored) || !isset($stored['loopback_id']) || !hash_equals((string) $stored['loopback_id'], (string) $loopback_id)) {
            return null;
        }

        delete_option(self::LOOPBACK_FATAL_OPTION);

        return $stored;
    }

    /**
     * Drops this request's runtime cache of an option written by another PHP
     * process — a 'notoptions' entry left by an earlier miss in the same cron
     * run included — so the next read goes to the database.
     *
     * @param string $option Option name.
     * @return void
     */
    private function forget_cached_option($option)
    {
        wp_cache_delete($option, 'options');
        $notoptions = wp_cache_get('notoptions', 'options');
        if (is_array($notoptions) && isset($notoptions[$option])) {
            unset($notoptions[$option]);
            wp_cache_set('notoptions', $notoptions, 'options');
        }
    }

    /**
     * Collects the answer of the page a walk is awaiting: one whose loopback
     * timed out while the page kept running (keep_late_loopback_answer()).
     *
     * @param array $awaiting The walk's awaiting_page: loopback_id, offset, since.
     * @return array|WP_Error|null The page's result as dispatch_loopback_sync()
     *                             gives it; null while it has not answered.
     */
    private function take_awaited_loopback_page(array $awaiting)
    {
        $loopback_id = isset($awaiting['loopback_id']) ? (string) $awaiting['loopback_id'] : '';

        $fatal = $this->take_loopback_fatal($loopback_id);
        if (null !== $fatal) {
            return new WP_Error('loopback_failed', 'Loopback to trigger-sync failed after the walk stopped waiting: ' . $this->format_loopback_fatal($fatal));
        }

        $name = self::LOOPBACK_ANSWER_TRANSIENT_PREFIX . md5($loopback_id);
        $this->forget_cached_option('_transient_' . $name);
        $this->forget_cached_option('_transient_timeout_' . $name);
        $answer = get_transient($name);
        if (!is_array($answer)) {
            return null;
        }
        delete_transient($name);

        return $this->loopback_page_result($answer);
    }

    /**
     * Arms fatal-error capture for this /trigger-sync request, when it is one of
     * dispatch_loopback_sync()'s loopbacks. Other callers send no id and are left
     * untouched.
     *
     * Two hooks, because WordPress's own shutdown handler is registered before any
     * plugin loads and ends in wp_die(), whose exit stops every shutdown function
     * registered after it:
     * - wp_php_error_args fires inside that handler, before wp_die(), with the
     *   error_get_last() array — the path taken whenever WordPress renders its
     *   error page.
     * - A shutdown function of our own covers the cases where that handler does
     *   not render and therefore does not exit: headers already sent, a
     *   php-error.php drop-in, maintenance mode.
     *
     * @param string $loopback_id Value of the LOOPBACK_ID_HEADER request header.
     * @return void
     */
    private function arm_loopback_fatal_capture($loopback_id)
    {
        if (!wp_is_uuid($loopback_id, 4)) {
            return;
        }

        $this->loopback_fatal_id = $loopback_id;

        add_filter('wp_php_error_args', array($this, 'capture_loopback_fatal_from_handler'), 10, 2);
        register_shutdown_function(array($this, 'capture_loopback_fatal_on_shutdown'));
    }

    /**
     * wp_php_error_args callback: records the fatal, leaves the arguments as they are.
     *
     * @param array $args  wp_die() arguments.
     * @param array $error error_get_last() array.
     * @return array
     */
    public function capture_loopback_fatal_from_handler($args, $error)
    {
        $this->store_loopback_fatal($error);
        return $args;
    }

    /**
     * Shutdown callback: records the last error when it is one of the fatal types
     * WordPress's own handler reacts to.
     *
     * @return void
     */
    public function capture_loopback_fatal_on_shutdown()
    {
        $error = error_get_last();
        $fatal_types = array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR);

        if (is_array($error) && isset($error['type']) && in_array((int) $error['type'], $fatal_types, true)) {
            $this->store_loopback_fatal($error);
        }
    }

    /**
     * Writes the fatal under the armed loopback id, once per request.
     *
     * @param mixed $error error_get_last() array.
     * @return void
     */
    private function store_loopback_fatal($error)
    {
        if ('' === $this->loopback_fatal_id || !is_array($error)) {
            return;
        }

        update_option(
            self::LOOPBACK_FATAL_OPTION,
            array(
                'loopback_id' => $this->loopback_fatal_id,
                'type'        => isset($error['type']) ? (int) $error['type'] : 0,
                'message'     => isset($error['message']) ? (string) $error['message'] : '',
                'file'        => isset($error['file']) ? (string) $error['file'] : '',
                'line'        => isset($error['line']) ? (int) $error['line'] : 0,
            ),
            false
        );

        $this->loopback_fatal_id = '';
    }

    // ─── Full-site sync walk ─────────────────────────────────────────────────

    /**
     * Starts a full-site sync walk for a 'sync_started' event.
     *
     * Replaces dispatch_sync_all_via_rest(), which walked the entire site inside a
     * single PHP execution: batch after batch, up to 200 of them, against a 240s
     * wall-clock budget. That budget was never reachable. Nothing in this plugin
     * raises the execution cap, and the one the code itself documents for our
     * hosting is ~30s (see scrape_seo_batch). Past the first couple of batches PHP
     * killed the run before the budget check could ever fire, so the event stayed
     * 'processing' with nothing left running to close it — exactly the two stuck
     * events the 30/07 audit found in the database.
     *
     * The walk now chains batches only while a wall-clock budget holds, and starts
     * one only when the budget also covers that batch's own timeout. The cost of an
     * execution is therefore bounded by the budget rather than by the size of the
     * site — SYNC_WALK_EXECUTION_BUDGET seconds, whether the site holds 50 posts or
     * 50 000 — and what is left is resumed by a scheduled step.
     *
     * Refuses to start when a walk is already in progress, so repeated sync_started
     * events cannot interleave two walks over the same site.
     *
     * @param string $event_id         UUID of the sync_started event.
     * @param string $connector_id     Connector UUID.
     * @param string $connector_secret Plain connector secret.
     * @return true|WP_Error True when the walk owns the event from here on.
     */
    private function start_sync_walk($event_id, $connector_id, $connector_secret)
    {
        $state = $this->get_sync_walk_state();

        if (null !== $state) {
            $age = time() - (int) $state['started_at'];

            if ($age <= self::SYNC_WALK_MAX_AGE) {
                return new WP_Error(
                    'sync_walk_already_running',
                    sprintf(
                        'A full sync is already in progress (%d posts synced so far, started %ds ago). This request was ignored.',
                        (int) $state['total'],
                        $age
                    )
                );
            }

            // Past the backstop. Close the old event before taking its place —
            // abandoning it silently is the failure mode this whole change exists
            // to remove.
            $this->finish_sync_walk(
                $state,
                false,
                sprintf(
                    'Full sync abandoned after %ds (%d posts synced in %d batches): superseded by a new sync request.',
                    $age,
                    (int) $state['total'],
                    (int) $state['batches']
                ),
                $connector_id,
                $connector_secret
            );
        }

        update_option(
            self::SYNC_WALK_OPTION,
            array(
                'event_id'     => (string) $event_id,
                // The connection the walk belongs to: a step under another
                // one drops it (run_sync_walk_step_guarded_body()).
                'connector_id' => (string) $connector_id,
                'offset'       => 0,
                'total'        => 0,
                'batches'      => 0,
                'started_at'   => time(),
                'updated_at'   => time(),
            ),
            false
        );

        // Walk straight away rather than waiting for a step: a site that fits in the
        // execution budget — a few hundred posts at the measured batch cost — is
        // fully synced, and its event closed, within this same run.
        $this->run_sync_walk_step();

        return true;
    }

    /**
     * Advances the current walk by exactly one batch.
     *
     * Hooked on SYNC_WALK_STEP_HOOK and also called directly by start_sync_walk()
     * and the poll's stall check, all three of which mean the same thing here.
     *
     * Batches are chained for as long as the execution budget holds, and the budget
     * is read from the clock before every one of them — never accumulated from
     * per-batch estimates, which is what made the previous 240s budget fiction.
     * A batch is started only when what is left also covers the timeout that batch
     * is given, so the execution cannot run past the budget whatever happens inside
     * it: a hung batch is cut off by its own timeout at the deadline, not after it.
     *
     * Every exit closes the event or leaves a successor scheduled. There is no path
     * that returns with the walk neither advanced, finished, nor queued.
     *
     * @return void
     */
    public function run_sync_walk_step()
    {
        try {
            $this->run_sync_walk_step_guarded_body();
        } catch (\Throwable $e) {
            // The walk state stays as it was: resume_stalled_sync_walk() takes a
            // walk that stopped moving back up from the poll.
            $this->log_entry_point_failure('sync walk step', $e);
        }
    }

    /**
     * The work of run_sync_walk_step(), which guards it.
     *
     * Cron and shutdown entry point: everything it runs reads options and
     * other state through filters any plugin can hook. A throw that nothing
     * below turned into an error is logged here, never left uncaught.
     *
     * @return void
     */
    private function run_sync_walk_step_guarded_body()
    {
        $deadline = $this->sync_walk_deadline();

        $state = $this->get_sync_walk_state();

        if (null === $state) {
            return; // No walk in progress.
        }

        $connector_id     = (string) WP2AI_Storage::get('connector_id');
        $connector_secret = (string) WP2AI_Storage::get('connector_secret');

        // Disconnected mid-walk, or the walk was started under a connection
        // this site no longer has (an execution still walking when the site
        // was disconnected saves its state again after clear_sync_state()).
        // There is nobody left to report to — dropping the state is all that
        // can be done, and it keeps the site clean.
        $walk_connector = isset($state['connector_id']) ? (string) $state['connector_id'] : '';
        if (empty($connector_id) || empty($connector_secret) || ('' !== $walk_connector && $walk_connector !== $connector_id)) {
            delete_option(self::SYNC_WALK_OPTION);
            wp_clear_scheduled_hook(self::SYNC_WALK_STEP_HOOK);
            return;
        }

        while (true) {
            $age = time() - (int) $state['started_at'];

            if ($age > self::SYNC_WALK_MAX_AGE) {
                $this->finish_sync_walk(
                    $state,
                    false,
                    sprintf(
                        'Full sync abandoned after %ds (%d posts synced in %d batches): the walk did not reach the end of the site in time.',
                        $age,
                        (int) $state['total'],
                        (int) $state['batches']
                    ),
                    $connector_id,
                    $connector_secret
                );
                return;
            }

            if ((int) $state['batches'] >= self::SYNC_WALK_MAX_BATCHES) {
                $this->finish_sync_walk(
                    $state,
                    false,
                    sprintf(
                        'Stopped after %d batches (%d posts synced): batch cap reached.',
                        (int) $state['batches'],
                        (int) $state['total']
                    ),
                    $connector_id,
                    $connector_secret
                );
                return;
            }

            if (!empty($state['awaiting_page']) && is_array($state['awaiting_page'])) {
                // The page at this position outlasted the loopback's wait (see
                // below): its answer, once it gave one, stands for the batch,
                // which is never dispatched a second time. Serving it again
                // would walk the same page twice.
                $awaiting = $state['awaiting_page'];
                $page     = $this->take_awaited_loopback_page($awaiting);
                if (null === $page) {
                    $since = isset($awaiting['since']) ? (int) $awaiting['since'] : 0;
                    if (time() < $since + self::SYNC_WALK_AWAIT_MAX) {
                        $state['updated_at'] = time();
                        update_option(self::SYNC_WALK_OPTION, $state, false);
                        wp_clear_scheduled_hook(self::SYNC_WALK_STEP_HOOK);
                        wp_schedule_single_event(time() + self::SYNC_WALK_AWAIT_RECHECK, self::SYNC_WALK_STEP_HOOK);
                        return;
                    }
                    $page = new WP_Error(
                        'loopback_failed',
                        sprintf(
                            'Loopback to trigger-sync gave no answer within %ds: %s',
                            self::SYNC_WALK_AWAIT_MAX,
                            isset($state['last_error']) ? (string) $state['last_error'] : ''
                        )
                    );
                }
                unset($state['awaiting_page']);
            } else {
                // Read the clock, every time. Whole seconds, rounded down, so the
                // arithmetic below can never hand out a fraction of a second more than
                // the budget actually has left.
                $left = (int) floor($deadline - microtime(true));

                if ($left < self::SYNC_WALK_MIN_BATCH_BUDGET) {
                    // Not enough budget left to start another batch and still be certain
                    // of returning before the deadline. Save the position and let a step
                    // take over — mid-site is a perfectly good place to stop.
                    $this->hand_off_sync_walk($state);
                    return;
                }

                $dispatched_at = time();
                $page          = $this->dispatch_loopback_sync(
                    array('offset' => (int) $state['offset'], 'limit' => self::SYNC_WALK_BATCH),
                    $connector_secret,
                    min(self::SYNC_WALK_TIMEOUT, $left)
                );

                $timed_out = is_wp_error($page) ? $page->get_error_data() : null;
                if (is_array($timed_out) && !empty($timed_out['loopback_timed_out'])) {
                    // The page outlasted this execution's wait, and may still
                    // be pushing: a host whose pushes are split
                    // (push_split_chunk()) takes up to PUSH_SPLIT_DEADLINE
                    // seconds. A late page keeps its answer
                    // (keep_late_loopback_answer()), collected by a step once
                    // the page is due, then every SYNC_WALK_AWAIT_RECHECK
                    // seconds until SYNC_WALK_AWAIT_MAX.
                    $state['awaiting_page'] = array(
                        'loopback_id' => (string) $timed_out['loopback_id'],
                        'offset'      => (int) $state['offset'],
                        'since'       => $dispatched_at,
                    );
                    $state['last_error']    = $page->get_error_message();
                    $state['updated_at']    = time();
                    update_option(self::SYNC_WALK_OPTION, $state, false);
                    wp_clear_scheduled_hook(self::SYNC_WALK_STEP_HOOK);
                    wp_schedule_single_event(max(time() + self::SYNC_WALK_AWAIT_RECHECK, $dispatched_at + self::PUSH_SPLIT_DEADLINE + 5), self::SYNC_WALK_STEP_HOOK);
                    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
                    error_log(sprintf(
                        'wp2ai: full sync batch at offset %d outlasted the walk\'s wait — %s. Its answer is awaited, up to %ds.',
                        (int) $state['offset'],
                        $page->get_error_message(),
                        self::SYNC_WALK_AWAIT_MAX
                    ));
                    return;
                }
            }

            $error_data = is_wp_error($page) ? $page->get_error_data() : null;

            // The sync cooldown refused the walk's first batch: another run
            // (typically the app's refresh, whose own walk failed and queued
            // this sync_started as its fallback) started less than
            // SYNC_COOLDOWN_TTL ago. That refusal is the cooldown doing its
            // job — two runs never overlap — not a reason to drop the sync:
            // nothing was walked yet, so the walk keeps its position and starts
            // once the cooldown has lapsed. After SYNC_WALK_COOLDOWN_MAX_WAITS
            // refusals in a row, other runs keep starting: the walk ends as
            // any other failure below.
            $waits = isset($state['cooldown_waits']) ? (int) $state['cooldown_waits'] : 0;
            if (is_array($error_data) && !empty($error_data['sync_cooldown_retry_after']) && $waits < self::SYNC_WALK_COOLDOWN_MAX_WAITS) {
                $delay                   = (int) $error_data['sync_cooldown_retry_after'] + 1;
                $state['cooldown_waits'] = $waits + 1;
                $state['last_error']     = $page->get_error_message();
                $state['updated_at']     = time();
                update_option(self::SYNC_WALK_OPTION, $state, false);
                wp_clear_scheduled_hook(self::SYNC_WALK_STEP_HOOK);
                wp_schedule_single_event(time() + $delay, self::SYNC_WALK_STEP_HOOK);
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
                error_log(sprintf(
                    'wp2ai: full sync batch at offset %d refused by the sync cooldown — another sync started less than %ds ago. Position kept, wait %d of %d, starting in %ds.',
                    (int) $state['offset'],
                    self::SYNC_COOLDOWN_TTL,
                    $state['cooldown_waits'],
                    self::SYNC_WALK_COOLDOWN_MAX_WAITS,
                    $delay
                ));
                return;
            }

            $failures   = isset($state['api_failures']) ? (int) $state['api_failures'] : 0;
            if (is_array($error_data) && !empty($error_data['api_transient']) && $failures < self::SYNC_WALK_API_MAX_RETRIES) {
                // The wp2ai API refused the batch in a way worth retrying (5xx,
                // 429, transport): keep the position and every batch already done,
                // and let a step retry this one later, never within this execution.
                // After SYNC_WALK_API_MAX_RETRIES refusals in a row, the walk ends
                // as any other failure below.
                $delay                 = $this->api_retry_delay($failures + 1);
                $state['api_failures'] = $failures + 1;
                $state['last_error']   = $page->get_error_message();
                $state['updated_at']   = time();
                update_option(self::SYNC_WALK_OPTION, $state, false);
                wp_clear_scheduled_hook(self::SYNC_WALK_STEP_HOOK);
                wp_schedule_single_event(time() + $delay, self::SYNC_WALK_STEP_HOOK);
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
                error_log(sprintf(
                    'wp2ai: full sync batch at offset %d refused by the wp2ai API — %s. Position kept, retry %d of %d in %ds.',
                    (int) $state['offset'],
                    $page->get_error_message(),
                    $state['api_failures'],
                    self::SYNC_WALK_API_MAX_RETRIES,
                    $delay
                ));
                return;
            }

            if (is_wp_error($page)) {
                // A failed batch ends the walk, with the progress it did make in the
                // message. Retrying here is what would put us back inside a long
                // execution; the caller can start a new sync. Only a refusal of the
                // wp2ai API worth retrying is given a later step, above: a loopback
                // that dies or times out is this site's own failure. The posts this
                // batch had left out join the walk's count before it ends.
                $failed_data = $page->get_error_data();
                if (is_array($failed_data) && !empty($failed_data['unreadable'])) {
                    $state = $this->add_unsent_to_walk($state, (array) $failed_data['unreadable']);
                }
                $this->finish_sync_walk(
                    $state,
                    false,
                    sprintf(
                        'Stopped after %d batches (%d posts synced): %s',
                        (int) $state['batches'],
                        (int) $state['total'],
                        $page->get_error_message()
                    ),
                    $connector_id,
                    $connector_secret
                );
                return;
            }

            $count = isset($page['count']) ? (int) $page['count'] : 0;

            // Posts of this batch left out: kept with their cause for the
            // final report, which is then partial.
            $state = $this->add_unsent_to_walk($state, isset($page['unreadable']) ? (array) $page['unreadable'] : array());

            $state['total']        = (int) $state['total'] + $count;
            $state['offset']       = (int) $state['offset'] + self::SYNC_WALK_BATCH;
            $state['batches']      = (int) $state['batches'] + 1;
            $state['updated_at']   = time();
            $state['api_failures'] = 0;

            // A short batch is the last one — no need to spend a round trip
            // discovering that the next offset is empty.
            if ($count < self::SYNC_WALK_BATCH) {
                $this->finish_sync_walk($state, true, '', $connector_id, $connector_secret);
                return;
            }

            // Persist after every batch, not just when handing over: if this
            // execution dies anyway — a fatal, an OOM, a deploy mid-walk — the
            // batches already done must not be walked again.
            update_option(self::SYNC_WALK_OPTION, $state, false);
        }
    }

    /**
     * Saves the position and leaves the next batch to a scheduled step.
     *
     * On a site with traffic the next page view fires it within seconds; with a real
     * crontab it waits for the next tick. Either way this execution ends here.
     *
     * @param array $state Walk state to persist.
     * @return void
     */
    private function hand_off_sync_walk($state)
    {
        update_option(self::SYNC_WALK_OPTION, $state, false);

        if (! wp_next_scheduled(self::SYNC_WALK_STEP_HOOK)) {
            wp_schedule_single_event(time(), self::SYNC_WALK_STEP_HOOK);
        }
    }

    /**
     * Returns the wall-clock instant this execution must have stopped walking by.
     *
     * The cap being defended against belongs to the request, not to this function:
     * whatever the poll, the events before this one, or anything else in the same
     * request already spent, it counts. So the budget runs from the moment the
     * request started, and a walk reached late in a busy request simply gets less of
     * it — down to none, in which case it hands over to a step immediately.
     *
     * Two cases where REQUEST_TIME_FLOAT is not the start of a normal web request:
     *
     *  - WP-CLI. A CLI process has no front-end server to cut it off and no
     *    max_execution_time by default; its start may be minutes old and means
     *    nothing here. The budget is per call.
     *  - A value missing, in the future, or older than SYNC_WALK_REQUEST_SANITY_AGE.
     *    Also not a request this cap applies to — and treating it as one would leave
     *    every execution with a deadline in the past, so the walk would hand over to
     *    itself forever without ever advancing. The budget is per call there too,
     *    which is the only bound left to apply. That fallback can only be reached on
     *    a request that has already run far longer than the cap it protects against.
     *
     * @return float Unix timestamp with microseconds.
     */
    private function sync_walk_deadline()
    {
        $now = microtime(true);

        if (defined('WP_CLI') && WP_CLI) {
            return $now + self::SYNC_WALK_EXECUTION_BUDGET;
        }

        $started = isset($_SERVER['REQUEST_TIME_FLOAT']) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : 0.0;

        if ($started <= 0.0 || $started > $now || ($now - $started) > self::SYNC_WALK_REQUEST_SANITY_AGE) {
            $started = $now;
        }

        return $started + self::SYNC_WALK_EXECUTION_BUDGET;
    }

    /**
     * Resumes a walk whose scheduled step never fired.
     *
     * Called from the poll, which is the one thing guaranteed to run periodically.
     * A walk is only taken over when no step is queued for it and it has made no
     * progress for SYNC_WALK_STALL_AFTER, so this never races a step that is simply
     * waiting its turn.
     *
     * @return void
     */
    private function resume_stalled_sync_walk()
    {
        $state = $this->get_sync_walk_state();

        if (null === $state) {
            return;
        }

        if (wp_next_scheduled(self::SYNC_WALK_STEP_HOOK)) {
            return; // A step is already queued — leave it alone.
        }

        if (time() - (int) $state['updated_at'] < self::SYNC_WALK_STALL_AFTER) {
            return; // Recent progress: a step is probably mid-flight elsewhere.
        }

        $this->run_sync_walk_step();
    }

    /**
     * Ends the current walk: clears the local state, then closes its event.
     *
     * The state is dropped before the event is reported, deliberately. If reporting
     * were to fail or hang, a walk whose state is already gone stops for good,
     * whereas one still holding its state would be resumed and could report twice.
     *
     * @param array  $state            Walk state as last known.
     * @param bool   $success          Whether the site was fully walked.
     * @param string $error_message    Reason, when it was not.
     * @param string $connector_id     Connector UUID.
     * @param string $connector_secret Plain connector secret.
     * @return void
     */
    private function finish_sync_walk($state, $success, $error_message, $connector_id, $connector_secret)
    {
        delete_option(self::SYNC_WALK_OPTION);
        wp_clear_scheduled_hook(self::SYNC_WALK_STEP_HOOK);

        // A walk that reached the end but left posts out is partial, never a
        // plain success: closed 'partial', with a message naming each post and
        // its cause (the report falls back to 'error' on a server that
        // does not know 'partial'). What it did sync is still scraped below.
        $unsent_count = !empty($state['unsent_count']) ? (int) $state['unsent_count'] : 0;
        $partial      = $success && $unsent_count > 0;
        if ($unsent_count > 0) {
            $report = $this->describe_partial_sync(
                isset($state['total']) ? (int) $state['total'] : 0,
                isset($state['unsent']) ? (array) $state['unsent'] : array(),
                $unsent_count
            );
            // A failed walk keeps the posts it had left out before stopping:
            // its error says so too, after why it stopped.
            $error_message = $partial ? $report : trim((string) $error_message) . "\n" . $report;
        }

        $this->record_last_sync_walk(
            $success,
            $error_message,
            isset($state['total']) ? (int) $state['total'] : 0,
            isset($state['batches']) ? (int) $state['batches'] : 0,
            isset($state['started_at']) ? (int) $state['started_at'] : 0,
            $unsent_count
        );

        $this->mark_event_done(
            (string) $state['event_id'],
            $partial ? 'partial' : $success,
            $error_message,
            $connector_id,
            $connector_secret
        );

        if (! $success) {
            return;
        }

        // SEO scraping used to run inline right after a full sync. It is a further
        // ~15s of HTTP on its own admission, which is precisely the kind of thing
        // this change stops stacking onto one execution — so it gets its own.
        if (! wp_next_scheduled('wp2ai_scrape_seo_immediate')) {
            wp_schedule_single_event(time(), 'wp2ai_scrape_seo_immediate');
        }
    }

    /**
     * Writes the outcome shown by the admin page's "Last full sync" panel.
     *
     * Two writers: finish_sync_walk(), for every walk the cron path concludes, and
     * note_site_walk_batch(), for the last batch of a walk a client drives itself.
     *
     * A walk that reached the end but left posts out is a success with
     * 'unsynced' above 0: the admin page shows it as completed with content
     * not synced, with the partial report as 'error'.
     *
     * @param bool   $success       Whether the site was walked to its end.
     * @param string $error_message Reason when it was not; the partial report
     *                              when posts were left out.
     * @param int    $total         Posts read, the ones left out included.
     * @param int    $batches       Batches requested, the end-of-site probe included.
     * @param int    $started_at    Unix time the walk started, 0 when unknown.
     * @param int    $unsynced      Posts left out: their content could not be read.
     * @return void
     */
    private function record_last_sync_walk($success, $error_message, $total, $batches, $started_at, $unsynced = 0)
    {
        update_option(
            self::LAST_SYNC_WALK_OPTION,
            array(
                // The connection the walk ran under: the admin page shows the
                // record only while that connection is the site's.
                'connector_id' => (string) WP2AI_Storage::get('connector_id'),
                'success'      => (bool) $success,
                'error'        => (string) $error_message,
                'total'        => (int) $total,
                'unsynced'     => max(0, (int) $unsynced),
                'batches'      => (int) $batches,
                'started_at'   => (int) $started_at,
                'finished_at'  => time(),
            ),
            false
        );
    }

    /**
     * Records a site walk as completed when the batch just served is its last one.
     *
     * Covers the walks a client drives itself — the app's refresh, wp2ai-mcp's
     * sync_site — which never reach finish_sync_walk(). The end-of-walk signal is
     * the one run_sync_walk_step() uses: a batch shorter than the limit asked for,
     * the empty end-of-site probe included. Only called once the batch was pushed
     * without error.
     *
     * Success only, deliberately. A client that stops mid-site simply stops calling,
     * and nothing here can tell that apart from a walk still in progress, so failure
     * is reported by the cron path alone.
     *
     * Totals assume the client walked from offset 0 with a constant limit, which is
     * what every caller does. The start time is not known on this path.
     *
     * @param int $offset Offset of the batch served.
     * @param int $limit  Limit the batch was asked for.
     * @param int $count  Posts in the batch.
     * @return void
     */
    private function note_site_walk_batch($offset, $limit, $count, array $unsent = array())
    {
        // Posts left out along the way: kept from the first batch (offset 0)
        // to the last, so the walk's outcome is partial, not a success.
        $walk = 0 === (int) $offset ? array() : (array) get_option(self::CLIENT_WALK_UNSENT_OPTION, array());
        $walk = $this->add_unsent_to_walk($walk, $this->unsent_posts_list($unsent));
        if ($count >= $limit) {
            if (empty($walk['unsent_count'])) {
                delete_option(self::CLIENT_WALK_UNSENT_OPTION);
            } else {
                update_option(self::CLIENT_WALK_UNSENT_OPTION, $walk, false);
            }
            return;
        }
        delete_option(self::CLIENT_WALK_UNSENT_OPTION);

        $total = $offset + $count;
        if (!empty($walk['unsent_count'])) {
            $this->record_last_sync_walk(true, $this->describe_partial_sync($total, (array) $walk['unsent'], (int) $walk['unsent_count']), $total, intdiv($offset, $limit) + 1, 0, (int) $walk['unsent_count']);
            return;
        }
        $this->record_last_sync_walk(true, '', $total, intdiv($offset, $limit) + 1, 0);
    }

    /**
     * Returns the record of the walk the page about to be served belongs to,
     * as it stood before that page: what its sync_walk_end report is built on.
     *
     * The offset-0 page opens a new walk, contiguous. Any other page follows on
     * only when it is exactly the page the record expects next — same limit,
     * offset where the previous page ended — and the walk is less than
     * SYNC_WALK_MAX_AGE old. Otherwise the walk is not contiguous, and stays
     * so to its end: a walk started elsewhere than at 0, a page skipped,
     * served again after it succeeded, or out of order, a limit that changed,
     * a second walk interleaved with this one. A page that failed is expected
     * again (close_site_walk_page()): its exact retry follows on. Facts only;
     * upsert_wp_posts decides what they are worth.
     *
     * @param int $offset Offset of the page about to be served.
     * @param int $limit  Limit it was asked with.
     * @return array {next_offset, limit, total, unsent_count, contiguous, started_at}
     */
    private function open_site_walk_page($offset, $limit)
    {
        $connector_id = (string) WP2AI_Storage::get('connector_id');

        if (0 === (int) $offset) {
            return array(
                'next_offset'  => 0,
                'limit'        => (int) $limit,
                'total'        => 0,
                'unsent_count' => 0,
                'contiguous'   => true,
                'started_at'   => time(),
                'connector_id' => $connector_id,
                // Not sent yet this walk (handle_trigger_sync()).
                'site_environment_pending' => true,
            );
        }

        $walk = get_option(self::SITE_WALK_REPORT_OPTION);
        if (!is_array($walk) || !isset($walk['next_offset'], $walk['limit'], $walk['total'], $walk['unsent_count'], $walk['contiguous'], $walk['started_at'])) {
            // No walk on record: this one did not start at 0 here.
            return array(
                'next_offset'  => (int) $offset,
                'limit'        => (int) $limit,
                'total'        => 0,
                'unsent_count' => 0,
                'contiguous'   => false,
                'started_at'   => time(),
            );
        }

        // A walk opened under another connection never follows on: a page
        // served while the site was being disconnected can write the record
        // again after clear_sync_state().
        $follows_on = true === $walk['contiguous']
            && (!isset($walk['connector_id']) || (string) $walk['connector_id'] === $connector_id)
            && (int) $walk['next_offset'] === (int) $offset
            && (int) $walk['limit'] === (int) $limit
            && time() - (int) $walk['started_at'] <= self::SYNC_WALK_MAX_AGE;

        $walk['contiguous'] = $follows_on;
        // site_environment still owed belongs to this connection's walk only.
        if (isset($walk['connector_id']) && (string) $walk['connector_id'] !== $connector_id) {
            unset($walk['site_environment_pending']);
        }

        return $walk;
    }

    /**
     * Records the page just served in the walk's record (see
     * open_site_walk_page()).
     *
     * A failed page — its query threw, or its push did not go through — adds
     * nothing and leaves the record expecting that same page again: a retry
     * of it, same offset and same limit within SYNC_WALK_MAX_AGE, follows on
     * and serves the page in full, its earlier partial push included. Any
     * other next page, skipped or shifted, breaks the walk
     * (open_site_walk_page()). The walk's last page, a page shorter than its
     * limit, clears the record: its push carried the report.
     *
     * @param array    $walk   Record returned by open_site_walk_page().
     * @param int      $offset Offset of the page served.
     * @param int      $limit  Limit it was asked with.
     * @param int|null $count  Posts it read, null when the page failed.
     * @param int      $unsent Posts of it left out.
     * @return void
     */
    private function close_site_walk_page(array $walk, $offset, $limit, $count, $unsent = 0)
    {
        // Still owed when no request of the page carrying it was confirmed.
        $walk['site_environment_pending'] = $this->site_environment_due;

        if (null !== $count && $count < $limit) {
            delete_option(self::SITE_WALK_REPORT_OPTION);
            return;
        }

        if (null === $count) {
            $walk['next_offset'] = (int) $offset;
        } else {
            $walk['total']        = (int) $walk['total'] + (int) $count;
            $walk['unsent_count'] = (int) $walk['unsent_count'] + (int) $unsent;
            $walk['next_offset']  = (int) $offset + (int) $limit;
        }
        $walk['limit'] = (int) $limit;

        update_option(self::SITE_WALK_REPORT_OPTION, $walk, false);
    }

    /**
     * Adds the posts a batch left out to a walk's record: 'unsent'
     * (wp_post_id => cause, the first SYNC_UNSENT_KEEP) and 'unsent_count'
     * (all of them).
     *
     * @param array $walk       Walk state or record.
     * @param array $unreadable [{wp_post_id, error}], as trigger-sync answers.
     * @return array
     */
    private function add_unsent_to_walk(array $walk, array $unreadable)
    {
        $unsent = isset($walk['unsent']) ? (array) $walk['unsent'] : array();
        $count  = isset($walk['unsent_count']) ? (int) $walk['unsent_count'] : 0;
        foreach ($unreadable as $item) {
            $id = is_array($item) && isset($item['wp_post_id']) ? (int) $item['wp_post_id'] : 0;
            if ($id <= 0 || isset($unsent[$id])) {
                continue;
            }
            $count++;
            if (count($unsent) < self::SYNC_UNSENT_KEEP) {
                $unsent[$id] = isset($item['error']) ? (string) $item['error'] : '';
            }
        }
        if ($count > 0) {
            $walk['unsent']       = $unsent;
            $walk['unsent_count'] = $count;
        }
        return $walk;
    }

    /**
     * Drops the sync state of the connection being ended: the walk in
     * progress and its scheduled step, the last full sync shown on the admin
     * page, the records of the walk being served, and the sync cooldown.
     *
     * Called by WP2AI_Storage::reset_connection(), on every disconnection.
     *
     * @return void
     */
    public static function clear_sync_state()
    {
        delete_option(self::SYNC_WALK_OPTION);
        wp_clear_scheduled_hook(self::SYNC_WALK_STEP_HOOK);
        delete_option(self::LAST_SYNC_WALK_OPTION);
        delete_option(self::CLIENT_WALK_UNSENT_OPTION);
        delete_option(self::SITE_WALK_REPORT_OPTION);
        delete_transient(self::SYNC_COOLDOWN_TRANSIENT);
    }

    /**
     * Drops the work queued for the connection being ended, which the poll
     * would otherwise send under the next one: event outcomes, refused
     * pushes, post change notifications, post-processing requests and their
     * given-up reports, template changes, the SEO scrape queue with its
     * retry and read-failure state, and the one-shot hooks that send them.
     *
     * Nothing of it is needed by a later connection: its first full sync
     * pushes every post again and queues their SEO reads anew.
     *
     * Called by WP2AI_Storage::reset_connection(), on every disconnection.
     *
     * @return void
     */
    public static function clear_connection_queues()
    {
        delete_option(self::EVENT_REPORTS_OPTION);
        delete_option(self::POST_PUSH_RETRY_OPTION);
        delete_option(self::POST_CHANGE_QUEUE_OPTION);
        delete_option(self::POST_PROCESSING_QUEUE_OPTION);
        delete_option(self::POST_PROCESSING_ABANDONS_OPTION);
        delete_option(self::TEMPLATE_CHANGES_OPTION);
        delete_option(self::SEO_SCRAPE_QUEUE_OPTION);
        delete_option(self::SEO_SCRAPE_RETRY_OPTION);
        delete_option(self::PAGE_READ_FAILURES_OPTION);
        delete_option(self::SEO_SCRAPE_OWNER_OPTION);
        wp_clear_scheduled_hook(self::POST_PROCESSING_FLUSH_HOOK);
        wp_clear_scheduled_hook(self::TEMPLATE_FLUSH_HOOK);
        wp_clear_scheduled_hook('wp2ai_scrape_seo_immediate');
    }

    /**
     * Reads a queue option written by write_connection_queue(), for the
     * site's current connection only.
     *
     * A queue written under another connection — by an execution still
     * running when the site was disconnected, after clear_connection_queues()
     * — is deleted unsent, logged, and read as empty. A queue written before
     * queues carried their connection is read as the current one's.
     *
     * @param string $option  Option name.
     * @param mixed  $default Returned when the option is absent or foreign.
     * @return mixed The option without its connector_id key.
     */
    private function read_connection_queue($option, $default = array())
    {
        $raw = get_option($option, $default);
        if (!is_array($raw) || !array_key_exists('connector_id', $raw)) {
            return $raw;
        }
        if ((string) $raw['connector_id'] !== (string) WP2AI_Storage::get('connector_id')) {
            delete_option($option);
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf('wp2ai: %s was queued under another connection (%s); dropped unsent.', $option, '' === (string) $raw['connector_id'] ? 'none' : (string) $raw['connector_id']));
            return $default;
        }
        unset($raw['connector_id']);
        return $raw;
    }

    /**
     * Writes a queue option with the connector it belongs to, in the same
     * write, so read_connection_queue() never hands it to another connection.
     *
     * @param string $option Option name.
     * @param array  $value  Queue, without connector_id.
     * @return void
     */
    private function write_connection_queue($option, array $value)
    {
        $value['connector_id'] = (string) WP2AI_Storage::get('connector_id');
        update_option($option, $value, false);
    }

    /**
     * The last full sync of the site's current connection, as the admin page
     * shows it, or null when there is none.
     *
     * A record written under another connection is not returned: an
     * execution still walking when the site was disconnected can write it
     * after clear_sync_state(). A record written before records carried
     * their connection counts as the current one's when it finished after
     * that connection was made.
     *
     * @return array|null
     */
    public static function last_sync_walk()
    {
        $connector_id = (string) WP2AI_Storage::get('connector_id');
        $record       = get_option(self::LAST_SYNC_WALK_OPTION);

        if ('' === $connector_id || ! is_array($record)) {
            return null;
        }

        if (isset($record['connector_id'])) {
            return (string) $record['connector_id'] === $connector_id ? $record : null;
        }

        $connected_at = strtotime((string) WP2AI_Storage::get('last_connected_at') . ' UTC');
        $finished_at  = isset($record['finished_at']) ? (int) $record['finished_at'] : 0;

        return false !== $connected_at && $finished_at >= $connected_at ? $record : null;
    }

    /**
     * Returns the current walk state, or null when there is no usable one.
     *
     * @return array|null
     */
    private function get_sync_walk_state()
    {
        $state = get_option(self::SYNC_WALK_OPTION);

        if (! is_array($state) || empty($state['event_id'])) {
            return null;
        }

        // Normalise: every reader treats these as ints, and an option written by an
        // older version — or half-written — must not turn into a silent offset of 0.
        return array_merge(
            array('offset' => 0, 'total' => 0, 'batches' => 0, 'started_at' => time(), 'updated_at' => time()),
            $state
        );
    }

    /**
     * Plugin and WordPress versions, in the shape every Edge Function expects
     * them in its request body. Single place that builds the pair, so the poll
     * and the sync push can never drift apart on key names or casting.
     *
     * @return array
     */
    private function get_version_payload()
    {
        return array(
            'plugin_version' => WP2AI_CONNECTOR_VERSION,
            'wp_version'     => (string) get_bloginfo('version'),
            // The site's timezone, as WordPress names it: an IANA zone
            // ("Europe/Paris") or a fixed offset ("+02:00"). The dates of a
            // schedule without an offset are in it. Null when it cannot be read.
            'site_timezone'  => $this->read_site_timezone(),
        );
    }

    /**
     * The site's timezone, read by WP2AI_API::read_site_timezone(), the one
     * reader the pairing exchange shares, so both send the same value.
     *
     * @return string|null
     */
    private function read_site_timezone()
    {
        return WP2AI_API::read_site_timezone();
    }

    // ─── Sync helpers ────────────────────────────────────────────────────────

    /**
     * Fetches a single WordPress post and pushes it to Supabase.
     *
     * @param int    $wp_post_id       WordPress post ID.
     * @param string $connector_id     Connector UUID.
     * @param string $connector_secret Plain connector secret.
     * @param bool   $enqueue_seo_scrape Passed straight to push_posts(). See there.
     * @return true|WP_Error
     */
    private function sync_single_post($wp_post_id, $connector_id, $connector_secret, $enqueue_seo_scrape = true)
    {
        $post = get_post((int) $wp_post_id);

        if (! $post) {
            return new WP_Error('post_not_found', "Post {$wp_post_id} not found.");
        }

        // Guard: never sync a revision or unsupported post type into wp_posts_index.
        $allowed_types = self::synced_post_types();
        if (! in_array($post->post_type, $allowed_types, true) || $post->post_status === 'inherit') {
            return new WP_Error(
                'unsupported_post_type',
                "Post {$wp_post_id} has type '{$post->post_type}' and status '{$post->post_status}' — only posts, pages and (WooCommerce active) products are indexable."
            );
        }

        $result = $this->push_posts(array($post), $connector_id, $connector_secret, 'post', null, $enqueue_seo_scrape);
        if (true === $result && isset($this->unsent_posts[(int) $post->ID])) {
            return new WP_Error(
                'post_unreadable',
                sprintf('Post %d could not be read for the sync (a filter or another plugin failed): %s', (int) $post->ID, $this->unsent_posts[(int) $post->ID]),
                array('status' => 500)
            );
        }
        return $result;
    }

    /**
     * Why push_posts() left a post out, as sent to wp2ai: the exception class,
     * its message and, when it is inside WordPress, the file and line, all
     * cleaned as seo_read_warnings are (scrub_seo_warning_text(),
     * scrub_seo_warning_file()): no post title or slug, no e-mail address, no
     * absolute path. At most 300 characters.
     *
     * @param \Throwable $e    What the serialisation threw.
     * @param WP_Post    $post The post left out.
     * @return string
     */
    private function describe_unsent_post($e, $post)
    {
        $cause = get_class($e) . ': ' . $this->scrub_seo_warning_text($e->getMessage(), $post);
        $file  = $this->scrub_seo_warning_file($e->getFile());
        if (null !== $file) {
            $cause .= sprintf(' (%s:%d)', $file, (int) $e->getLine());
        }
        return function_exists('mb_substr') ? mb_substr($cause, 0, 300) : substr($cause, 0, 300);
    }

    /**
     * The posts left out, in the shape trigger-sync answers them:
     * [{wp_post_id, error}], in the order they were met.
     *
     * @param array<int, string> $unsent wp_post_id => cause.
     * @return array
     */
    private function unsent_posts_list(array $unsent)
    {
        $list = array();
        foreach ($unsent as $id => $cause) {
            $list[] = array('wp_post_id' => (int) $id, 'code' => 'post_unreadable', 'error' => (string) $cause);
        }
        return $list;
    }

    /**
     * The report of a full sync that left posts out, naming each post and its
     * cause: the message of an event closed 'partial' (or 'error' on a server
     * that does not know 'partial', see post_event_report()), or appended to
     * the error of a walk that stopped. Fits the 4000 characters
     * mark_event_done keeps.
     *
     * @param int                $total  Posts the walk read.
     * @param array<int, string> $unsent wp_post_id => cause (at most
     *                                   SYNC_UNSENT_KEEP of them).
     * @param int                $count  Posts left out in all, $unsent included.
     * @return string
     */
    private function describe_partial_sync($total, array $unsent, $count)
    {
        $message = sprintf(
            'Partial sync: %d of %d posts synced; %d left out because their content could not be read (a filter or another plugin failed), each sent again on its next sync:',
            max(0, $total - $count),
            $total,
            $count
        );
        $named = 0;
        foreach ($unsent as $id => $cause) {
            $item = sprintf(' post %d: %s;', (int) $id, $cause);
            if (strlen($message) + strlen($item) > 3900) {
                break;
            }
            $message .= $item;
            $named++;
        }
        if ($named < $count) {
            $message .= sprintf(' and %d more.', $count - $named);
        }
        return rtrim($message, ';') . ($named === $count ? '.' : '');
    }

    /**
     * Reads a site-level value sent with every upsert_wp_posts batch. It runs
     * WordPress filters (locale, rest_url, options) any plugin can hook: a read
     * that throws gives '', which upsert_wp_posts ignores, keeping the value it
     * stored, and a line in the PHP error log; the batch is sent.
     *
     * @param string   $label What is read, for the log line.
     * @param callable $read  Returns the value.
     * @return string
     */
    private function read_sync_site_value($label, callable $read)
    {
        static $logged = array();
        try {
            return (string) $read();
        } catch (\Throwable $e) {
            // Once per request and error: the post language fallback reads the
            // same value for every post of the batch.
            $key = md5($label . get_class($e) . $e->getMessage() . $e->getFile() . $e->getLine());
            if (!isset($logged[$key])) {
                $logged[$key] = true;
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
                error_log(sprintf('wp2ai: %s read failed — %s: %s in %s:%d. Sent empty; wp2ai keeps the stored value.', $label, get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()));
            }
            return '';
        }
    }

    /**
     * Returns the content language of a single post as a short two-letter code.
     *
     * Strict priority order:
     *   1. WPML     — 'wpml_post_language_details' filter, when ICL_SITEPRESS_VERSION is defined.
     *   2. Polylang — pll_get_post_language($post_id, 'slug'), when the function exists.
     *   3. Site     — detect_site_language(), when no multilingual plugin is active;
     *                 null when it cannot be read (the server then uses the site
     *                 language it stored).
     *
     * The value is always normalised to its base subtag in lowercase:
     * 'fr_FR', 'fr-CA' and 'fr' all return 'fr'. Never returns a full locale.
     *
     * @param int $post_id WordPress post ID.
     * @return string|null Two-letter lowercase language code (e.g. 'fr', 'en').
     */
    private function detect_post_language($post_id)
    {
        // 1. WPML — the filter returns an array containing 'language_code'.
        if (defined('ICL_SITEPRESS_VERSION')) {
            $details = apply_filters('wpml_post_language_details', null, (int) $post_id);
            if (is_array($details) && ! empty($details['language_code'])) {
                $code = strtolower(substr((string) $details['language_code'], 0, 2));
                if (strlen($code) === 2) {
                    return $code;
                }
            }
        }

        // 2. Polylang — 'slug' returns the language slug (e.g. 'fr'), not the full locale.
        if (function_exists('pll_get_post_language')) {
            $slug = pll_get_post_language((int) $post_id, 'slug');
            if (is_string($slug) && $slug !== '') {
                $code = strtolower(substr($slug, 0, 2));
                if (strlen($code) === 2) {
                    return $code;
                }
            }
        }

        // 3. No multilingual plugin active — the post inherits the site language.
        // Unreadable (a locale filter that throws): null, which the server
        // resolves to the site language it stored — the same source. A WPML or
        // Polylang failure above has no such stand-in: it throws.
        $site_language = $this->read_sync_site_value('site_language', function () {
            return $this->detect_site_language();
        });
        return '' === $site_language ? null : $site_language;
    }

    /**
     * Returns the site language as a short two-letter code.
     *
     * Reuses the same locale resolution pattern as the admin UI helper
     * (determine_locale() when available, get_locale() otherwise), then
     * normalises the result to its base subtag: 'fr_FR' becomes 'fr'.
     *
     * @return string Two-letter lowercase language code (e.g. 'fr', 'en').
     */
    private function detect_site_language()
    {
        $locale = function_exists('determine_locale') ? determine_locale() : get_locale();
        $code   = strtolower(substr((string) $locale, 0, 2));

        // Guard against an empty or malformed locale — English is the WP default.
        return strlen($code) === 2 ? $code : 'en';
    }

    /**
     * WooCommerce's role for a page: the page its settings name as the shop,
     * cart, checkout or My Account page, read from the woocommerce_*_page_id
     * options — never guessed from a slug or a title.
     *
     * Null for anything else, and whenever WooCommerce is not active: the
     * options outlive its deactivation, but the page then plays no such role.
     * An option that cannot be read gives null too, never a post left out.
     *
     * @param WP_Post $post Post being serialised.
     * @return string|null 'shop' | 'cart' | 'checkout' | 'myaccount' | null.
     */
    private function detect_woocommerce_page_role($post)
    {
        if ('page' !== $post->post_type || !class_exists('WooCommerce')) {
            return null;
        }
        try {
            foreach (array('shop', 'cart', 'checkout', 'myaccount') as $role) {
                if ((int) get_option('woocommerce_' . $role . '_page_id') === (int) $post->ID) {
                    return $role;
                }
            }
        } catch (\Throwable $e) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf('wp2ai: WooCommerce page role of post %d not read — %s: %s. Sent as none.', (int) $post->ID, get_class($e), $e->getMessage()));
        }
        return null;
    }

    /**
     * Serialises WordPress posts and sends them to the upsert_wp_posts EF.
     *
     * @param WP_Post[] $posts            Array of WP_Post objects.
     * @param string    $connector_id     Connector UUID.
     * @param string    $connector_secret Plain connector secret.
     * @param string    $sync_scope       'site' for a batch of a full-site walk, 'post'
     *                                    for a targeted push of one or a few posts.
     *                                    Sent as-is: upsert_wp_posts stamps the site's
     *                                    wp_connections.last_sync_at — its freshness
     *                                    label and the 120s sync cooldown — only for
     *                                    'site'. The per-post freshness is stamped
     *                                    whatever the scope. No default on purpose:
     *                                    every caller has to state which one it is.
     * @param int|null  $timeout          HTTP timeout in seconds. Null keeps the 25s
     *                                    default, sized for 25-post sync batches. The
     *                                    save_post path passes a much shorter value:
     *                                    it sends a single post and runs at the end of
     *                                    an interactive request.
     * @param bool      $enqueue_seo_scrape Whether posts the EF reports as needing an
     *                                    SEO scrape go into the local queue. True for
     *                                    every caller that only pushes — the batch walk
     *                                    included, which must keep filling the queue.
     *                                    False only for a caller that scrapes the same
     *                                    post itself before its request ends.
     * @param array|null $walk_end        Only for the last page of a site walk
     *                                    (handle_trigger_sync()): {contiguous, total,
     *                                    unsent_count}, the posts this page leaves out
     *                                    not yet counted. Sent as sync_walk_end with
     *                                    the last chunk, those posts added, or on its
     *                                    own when that chunk has nothing to send.
     *                                    Null everywhere else: a single-post save
     *                                    never sends it.
     * @param int|null  $split_budget     Scope 'post' only: seconds from now the
     *                                    transport split (push_split_chunk()) may
     *                                    take, a single post that fails not stopping
     *                                    the others. Null: no split. A site-scope
     *                                    push always splits, by PUSH_SPLIT_DEADLINE
     *                                    from the request's start, and stops at the
     *                                    first post that fails alone.
     * @return true|WP_Error             true on success, WP_Error on failure. Which
     *                                    posts were confirmed or failed is in
     *                                    push_sent_ids / push_failed_ids.
     */
    private function push_posts($posts, $connector_id, $connector_secret, $sync_scope, $timeout = null, $enqueue_seo_scrape = true, $walk_end = null, $split_budget = null)
    {
        $this->unsent_posts       = array();
        $this->push_split         = array('resends' => 0, 'min_piece_posts' => null);
        $this->push_split_tier    = null;
        $this->push_split_failure = null;
        $this->push_sent_ids      = array();
        $this->push_failed_ids    = array();
        if ('site' === $sync_scope) {
            $this->push_split_deadline       = $this->push_request_start() + self::PUSH_SPLIT_DEADLINE;
            $this->push_split_stop_on_single = true;
        } elseif (null !== $split_budget) {
            $this->push_split_deadline       = microtime(true) + (int) $split_budget;
            $this->push_split_stop_on_single = false;
        } else {
            $this->push_split_deadline       = null;
            $this->push_split_stop_on_single = true;
        }

        if (empty($posts) && null === $walk_end) {
            return true;
        }

        $secret_hash   = hash('sha256', $connector_secret);
        $chunk_failure = null;

        // Send posts in chunks of 25 (WP Cron path) or 15 (Flutter trigger path)
        $chunks     = array_chunk($posts, 25);
        $last_chunk = count($chunks) - 1;

        foreach ($chunks as $chunk_index => $chunk) {
            $posts_data = array();
            $sent_posts = array();
            // SEO read warnings are per upsert_wp_posts request: one per chunk.
            $this->seo_read_warnings = array();

            foreach ($chunk as $post) {
                // Everything below reads through WordPress filters, the page
                // builders and the other plugins: a throw there leaves this post
                // out of the batch, logged, never the batch or the sync. Its SEO
                // warnings go with it: they must only name posts that are sent.
                $warnings_before = $this->seo_read_warnings;
                try {
                    // ─── Detect builder, resolve content source, extract text ────────────────
                    // detect_builder() identifies which builder was used.
                    // resolve_content_source() determines the actual source for content:
                    //   - For most posts: the post itself (source_id = null).
                    //   - For the WP Posts page with Elementor: the Posts Archive template.
                    // All downstream fields (content_raw, content_clean, location_map,
                    // has_media, has_cta, content_hash) use the resolved source for consistency,
                    // ensuring location_map widget_ids are valid MCP edit targets.
                    $editor_type    = $this->detect_builder($post->ID, (string) $post->post_content);
                    $content_source = $this->resolve_content_source($post->ID, $editor_type);
                    $content_text   = $this->extract_content_text(
                        $post->ID,
                        (string) $post->post_content,
                        $editor_type,
                        $content_source['json'] ?: null
                    );
                    // Rated immediately: it reads what the projection just recorded.
                    $builder_version       = $this->builder_content_version($post->ID, $editor_type, $content_source['source_id']);
                    $extraction_confidence = $this->extraction_confidence($editor_type, $builder_version);
                    // ─────────────────────────────────────────────────────────────────────────

                    // --- SEO metadata ---
                    // Title and meta description as rendered in this post's page, each
                    // with its own source; a field the SEO plugin could not be read for
                    // is sent null as 'unavailable' — see resolve_post_seo().
                    $seo = $this->resolve_post_seo($post);
                    $this->resolved_seo[(int) $post->ID] = $seo;

                    // Send null when post_excerpt is empty so evaluate_content can correctly
                    // fire excerpt_missing. A content-based fallback would mask the alert and
                    // produce a low-quality meta description on sites using excerpt as seo_desc source.
                    $excerpt = trim((string) $post->post_excerpt);
                    $excerpt = empty($excerpt) ? null : $excerpt;

                    // featured_image_alt: alt text of the featured image (_wp_attachment_image_alt meta).
                    // Null when no featured image or when alt text has not been set.
                    // Used by evaluate_content to trigger the featured_image_alt_missing rule.
                    $featured_image_id  = (int) get_post_thumbnail_id($post->ID);
                    $featured_image_alt = null;
                    if ($featured_image_id) {
                        $alt = get_post_meta($featured_image_id, '_wp_attachment_image_alt', true);
                        $featured_image_alt = ($alt !== '' && $alt !== false) ? (string) $alt : null;
                    }

                    $item = array(
                        'wp_post_id'        => $post->ID,
                        'title'             => (string) $post->post_title,
                        // Use post_name when set; fall back to sanitize_title(post_title) for
                        // drafts where WordPress has not yet committed post_name to the DB
                        // (WP only auto-generates post_name at publication time). The derived
                        // slug matches what Gutenberg displays locally in the editor sidebar.
                        // Overwritten by the real post_name on the next sync after publication.
                        'slug'              => !empty($post->post_name)
                                                ? (string) $post->post_name
                                                : sanitize_title((string) $post->post_title),
                        'excerpt'           => $excerpt,
                        // content_raw: for Elementor/Bricks posts, the pseudo-HTML projected
                        // from the builder tree; for Gutenberg/Classic posts, the standard
                        // post_content field. Either way it carries heading tags, which is
                        // what the structural rules in evaluate_content match on.
                        'content_raw'       => $content_text,
                        'content_clean'     => wp_strip_all_tags($content_text),
                        'status'            => (string) $post->post_status,
                        // post_type distinguishes WordPress articles ('post') from pages ('page')
                        'post_type'         => (string) $post->post_type,
                        // editor_type: 'elementor' | 'gutenberg' | 'classic'
                        'editor_type'       => $editor_type,
                        // post_language: content language of this post as a two-letter code
                        // ('fr', 'en'...). Resolved from WPML, then Polylang, then the site
                        // locale — never a full locale like 'fr_FR'.
                        'post_language'     => $this->detect_post_language($post->ID),
                        // seo_title / seo_description: null when the source is 'none'
                        // (nothing rendered) or 'unavailable' (plugin not readable).
                        'seo_title'         => $seo['seo_title'],
                        'seo_description'   => $seo['seo_description'],
                        'seo_title_source'  => $seo['seo_title_source'],
                        'seo_desc_source'   => $seo['seo_desc_source'],
                        // Exclude WP zero-dates ('0000-00-00 00:00:00') — truthy in PHP but produce
                        // invalid timestamps (negative Unix epoch → e.g. '-001-11-30T00:00:00+00:00')
                        // that Supabase rejects. Drafts with no publish date should store null.
                        // A scheduled post is not published yet: its date is a plan, not a
                        // publication (it reaches published_at once WordPress publishes it).
                        'published_at'      => ('future' !== $post->post_status && $post->post_date_gmt && $post->post_date_gmt !== '0000-00-00 00:00:00') ? gmdate('c', (int) strtotime($post->post_date_gmt)) : null,
                        // post_date = creation date in UTC. post_date_gmt when WordPress set
                        // it; a draft or pending post never dated has it '0000-00-00 00:00:00'
                        // (floating date), so post_date — the site's local time — is converted
                        // to UTC by WordPress (get_gmt_from_date(), the site's timezone).
                        // Used by the app for "Créé il y a X".
                        'post_date'         => ($post->post_date_gmt && $post->post_date_gmt !== '0000-00-00 00:00:00')
                            ? gmdate('c', (int) strtotime($post->post_date_gmt))
                            : (($post->post_date && $post->post_date !== '0000-00-00 00:00:00')
                                ? get_gmt_from_date($post->post_date, 'c')
                                : null),
                        'wp_updated_at'     => ($post->post_modified_gmt && $post->post_modified_gmt !== '0000-00-00 00:00:00') ? gmdate('c', (int) strtotime($post->post_modified_gmt)) : null,
                        // "v2:<sha256>" over every field the analysis reads — see
                        // content_hash_v2().
                        'content_hash'      => $this->content_hash_v2(
                            $content_text,
                            (string) $post->post_title,
                            $excerpt,
                            $seo['seo_title'],
                            $seo['seo_description'],
                            $this->post_category_keys($post->ID),
                            $featured_image_id,
                            $featured_image_alt
                        ),
                        'featured_image_id'  => $featured_image_id ?: null,
                        'featured_image_alt' => $featured_image_alt,
                        // has_media: true when at least one image or video element is found
                        // in the body content using builder-aware detection. Sent to Supabase
                        // so evaluate_content can skip the unreliable <img>/<figure> scan.
                        // Both take the raw post_content (block comment markers and shortcodes
                        // must survive) and the builder slug returned by detect_builder().
                        'has_media'         => $this->detect_has_media($post->ID, (string) $post->post_content, $editor_type, $content_source['source_id']),
                        'has_cta'           => $this->detect_has_cta($post->ID, (string) $post->post_content, $editor_type, $content_source['source_id']),
                        // location_map: GPS mapping of normalized heading text / field names
                        // to their precise source reference (block_id, widget_id, anchor, field).
                        // Built from raw content at sync time so content_issues can store
                        // location without re-scanning the source at application time.
                        // Use post->post_content (raw Gutenberg block markup) not $content_text
                        // (which is builder-extracted and lacks block comment markers).
                        'location_map'      => $this->build_location_map($post->ID, (string) $post->post_content, $editor_type, $content_source['json'] ?: null),
                        // content_source_id: ID of the Elementor template that provides the actual
                        // content for this post, when different from the post itself.
                        // Null for direct content (post is its own source).
                        // Set when e.g. the WP Posts page renders via a Posts Archive template.
                        // MCP edit operations must target this ID, not the post ID.
                        'content_source_id' => $content_source['source_id'],
                        // extraction_confidence: how faithfully content_raw reflects the
                        // page for this builder and the builder version that saved it —
                        // 'high' | 'partial' | 'low' (see extraction_confidence()). Lets
                        // the server suspend content-derived rules instead of raising
                        // false alerts when the extraction is not trustworthy.
                        'extraction_confidence'      => $extraction_confidence,
                        // extraction_builder_version: version of the builder that saved
                        // the content (Elementor: _elementor_version; Bricks: running
                        // theme version). Null for editors without one.
                        'extraction_builder_version' => $builder_version,
                        // has_default_category_only: true when the post has no editorial category
                        // (only assigned to the default "Uncategorized" / "Non classé" category).
                        // Used by evaluate_content to trigger the category_not_set rule.
                        'has_default_category_only' => $this->detect_has_default_category_only($post->ID),
                        // categories_count: number of non-default categories assigned to this post.
                        'categories_count'  => $this->get_editorial_categories_count($post->ID),
                        // links_cache_partial: statuses of the internal links of content_raw,
                        // resolved from the database (get_page_by_path()) — no HTTP request.
                        // status 200 = published, status 1 = draft/pending/private/future (not
                        // broken). Internal links and cache keys as wp2ai-supabase defines them;
                        // the others are checked by evaluate_content over HTTP.
                        'links_cache_partial' => $this->extract_internal_link_statuses( $content_text ),
                        // woocommerce_page_role: 'shop' | 'cart' | 'checkout' | 'myaccount'
                        // when this page is one of WooCommerce's own pages, null otherwise.
                        // See detect_woocommerce_page_role().
                        'woocommerce_page_role' => $this->detect_woocommerce_page_role($post),
                    );
                    // A product adds its woocommerce block and reads its
                    // categories on product_cat; one WooCommerce cannot load
                    // throws here and is left out, as any unreadable post.
                    if ('product' === $post->post_type) {
                        $item = $this->product_sync_item($item, $post);
                    }
                    $posts_data[] = $item;
                    $sent_posts[] = $post;
                } catch (\Throwable $e) {
                    $this->seo_read_warnings = $warnings_before;
                    unset($this->resolved_seo[(int) $post->ID]);
                    $this->unsent_posts[(int) $post->ID] = $this->describe_unsent_post($e, $post);
                    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
                    error_log(sprintf('wp2ai: post %d left out of this sync, its content could not be read — %s: %s in %s:%d. The other posts are sent; it is sent again on its next sync.', (int) $post->ID, get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()));
                }
            }

            // Every post of the chunk left out: nothing to send.
            if (empty($sent_posts)) {
                continue;
            }

            // Read once: sent as seo_settings, and hashed into seo_template_hash.
            // Its warnings go on the first post actually sent.
            $seo_settings = $this->get_seo_settings($sent_posts[0]);

            $body = array_merge(array(
                'connector_id'          => $connector_id,
                'connector_secret_hash' => $secret_hash,
                'posts'                 => $posts_data,
                // 'site' | 'post' — see $sync_scope above.
                'sync_scope'            => $sync_scope,
                // Default site language as a two-letter code, derived from the
                // WordPress locale. Used as the reference language for the site
                // when posts carry no per-post language of their own.
                // '' when unreadable: upsert_wp_posts then keeps the stored value.
                'site_language'         => $this->read_sync_site_value('site_language', function () {
                    return $this->detect_site_language();
                }),
                // Hash of the active SEO plugin template options.
                // Detected change triggers full re-scrape of all posts for this connection.
                'seo_template_hash'     => $this->get_seo_template_hash($seo_settings),
                // Structured SEO plugin settings for server-side title/description projection
                // in submit_for_review dry-run (used when seo_title or seo_description are deleted).
                'seo_settings'          => $seo_settings,
                // Current Site Icon URL, served through our public image proxy so the
                // app can render the favicon without a Bearer token. We resolve the
                // attachment ID from the native `site_icon` option (an int, or an empty
                // string when no Site Icon is configured) and build the same proxy URL
                // shape as format_media_item(), pointing at the /image/public route.
                // No Site Icon configured -> empty string (edge function ignores it).
                // Same: '' is ignored, the stored icon stays.
                'site_icon_url'         => $this->read_sync_site_value('site_icon_url', function () {
                    return $this->get_site_icon_proxy_url();
                }),
                // Send plugin and WP versions so wp_connections stays up to date on every sync
            ), $this->get_version_payload(), $this->woocommerce_envelope(), $this->blocking_diagnostic_envelope());

            // The default categories, against which category_not_set reads
            // a post's (and a product's) categories.
            // What the site runs, on the first request of a full sync.
            if ('site' === $sync_scope) {
                $body = $this->with_site_environment($body);
            }

            $default_category = $this->default_category_facts();
            if (!empty($default_category)) {
                $body['default_category'] = $default_category;
            }

            // SEO plugin read failures of this batch, deduplicated, at most
            // SEO_READ_WARNINGS_MAX — see record_seo_read_failure(). The key is
            // optional and only sent when there is something to report.
            $seo_read_warnings = $this->take_seo_read_warnings();
            if (!empty($seo_read_warnings)) {
                $body['seo_read_warnings'] = $seo_read_warnings;
            }

            // The walk's report, on the push that serves its last posts. Every
            // post of the page has been read by now: the ones left out are known.
            if (null !== $walk_end && $chunk_index === $last_chunk) {
                $body['sync_walk_end'] = $this->sync_walk_end_payload($walk_end);
                $walk_end              = null;
            }

            // Timeout defaults to 25s — sufficient for 25-post batches on shared hosting.
            $request_timeout = null === $timeout ? 25 : (int) $timeout;

            if (null === $this->push_split_deadline) {
                $result = $this->send_upsert_piece($body, wp_json_encode($body), $request_timeout, $enqueue_seo_scrape);
            } else {
                // A chunk after the first does not outlast the deadline the
                // caller is waiting on (a fast push is not affected: it only
                // binds once the request is near its deadline).
                if ($chunk_index > 0) {
                    $left            = (int) floor($this->push_split_deadline - microtime(true));
                    $request_timeout = max(self::PUSH_SPLIT_MIN_BUDGET, min($request_timeout, $left));
                }
                $result = $this->push_split_chunk($body, $request_timeout, $enqueue_seo_scrape);
            }
            if (is_wp_error($result)) {
                // Independent posts (the retry queue): the next chunk
                // is still sent; the call answers the failure at its end.
                if (!$this->push_split_stop_on_single && null !== $this->push_split_deadline) {
                    $chunk_failure = $result;
                    continue;
                }
                return $result;
            }
        }

        // Still to send: the page was the empty probe past the last post, or
        // every post of its last chunk was left out. upsert_wp_posts takes a
        // report with no posts and only records the walk's end. Its failure
        // is logged there and does not fail the page, which was served.
        if (null !== $walk_end) {
            $this->push_sync_walk_end($connector_id, $secret_hash, $walk_end);
        }

        return null !== $chunk_failure ? $chunk_failure : true;
    }

    /**
     * Sends the seo_only push of a cron SEO pass (run_seo_scrape_batch()) with
     * the transport split of push_posts(): one request as before, and only
     * when it fails in transport (no HTTP answer), its pages again in pieces
     * of PUSH_SPLIT_TIERS, resent as raw UTF-8, within
     * SEO_SCRAPE_PUSH_BUDGET seconds from now. Pages are independent: a page
     * that fails alone does not stop the others. An HTTP refusal is never
     * split. Which pages wp2ai confirmed is in push_sent_ids.
     *
     * @param array $body    {connector_id, connector_secret_hash, seo_only, seo_data}.
     * @param int   $timeout HTTP timeout of the first request.
     * @return true|WP_Error The transport failure carries transport_failure_facts().
     */
    private function push_seo_data(array $body, $timeout)
    {
        $this->push_split                = array('resends' => 0, 'min_piece_posts' => null);
        $this->push_split_tier           = null;
        $this->push_split_failure        = null;
        $this->push_sent_ids             = array();
        $this->push_failed_ids           = array();
        $this->push_split_deadline       = microtime(true) + self::SEO_SCRAPE_PUSH_BUDGET;
        $this->push_split_stop_on_single = false;
        $this->push_items_key            = 'seo_data';
        try {
            return $this->push_split_chunk($body, (int) $timeout, false);
        } finally {
            $this->push_items_key = 'posts';
        }
    }

    /**
     * The transport facts of a failed push (transport_failure_facts()), for a
     * PHP log line: " (transport curl_28, errno 28, …)", or '' when the error
     * is not a transport failure.
     *
     * @param mixed $result What a push returned.
     * @return string
     */
    private function describe_push_transport_facts($result)
    {
        $data = is_wp_error($result) ? $result->get_error_data() : null;
        if (!is_array($data) || !isset($data['transport_code'])) {
            return '';
        }
        return sprintf(
            ' (transport %s, errno %s, %d bytes, %d items, uploaded %s, %d ms of %d s, started at %d ms, plugins hooked on HTTP: %s)',
            $data['transport_code'],
            null === $data['transport_errno'] ? '-' : (int) $data['transport_errno'],
            (int) $data['failed_chunk_bytes'],
            (int) $data['failed_chunk_posts'],
            null === $data['failed_upload_bytes'] ? '-' : (int) $data['failed_upload_bytes'],
            (int) $data['failed_elapsed_ms'],
            (int) $data['failed_timeout_s'],
            (int) $data['failed_started_ms'],
            empty($data['http_hook_plugins']) ? 'none' : implode(', ', (array) $data['http_hook_plugins'])
        );
    }

    /**
     * Sends one chunk of push_posts() and, when it fails in transport, sends
     * its posts again in smaller pieces (PUSH_SPLIT_TIERS), in order, each
     * piece that fails in transport split again, down to one post.
     *
     * Observed on two sites hosted in Iran: every chunk of 25 posts failed in
     * transport and never reached wp2ai, while pushes of one post arrived. A
     * push whose chunk passes sends exactly the request it always sent.
     *
     * - An HTTP refusal (a status from upsert_wp_posts) is never split nor
     *   resent: it is returned as it always was.
     * - No resend starts past push_split_deadline: the call then answers the
     *   last transport failure, before its caller gives up.
     * - sync_walk_end goes only on the piece that serves the chunk's last
     *   post (split_piece_body()), so a walk is reported once its last posts
     *   are confirmed. Resending a piece upsert_wp_posts already received is
     *   harmless: it upserts.
     * - Once a split has served a chunk, the next chunks of the same call
     *   start at the size that passed.
     *
     * @param array $body               The chunk's request body.
     * @param int   $timeout            Its HTTP timeout.
     * @param bool  $enqueue_seo_scrape See push_posts().
     * @return true|WP_Error
     */
    private function push_split_chunk(array $body, $timeout, $enqueue_seo_scrape)
    {
        $items = array_keys((array) $body[$this->push_items_key]);

        if (null === $this->push_split_tier) {
            $result = $this->send_upsert_piece($body, wp_json_encode($body), $timeout, $enqueue_seo_scrape);
            if (!$this->is_push_transport_failure($result)) {
                return $result;
            }
            $this->push_split_failure = $result;
            $tier = $this->next_split_tier(count($items), 1);
            if (null === $tier) {
                return $result;
            }
            return $this->push_split_pieces($body, $items, $tier, $enqueue_seo_scrape);
        }

        // A split served an earlier chunk of this call: start at its size
        // (a chunk no bigger than that goes as one piece).
        return $this->push_split_pieces($body, $items, $this->push_split_tier, $enqueue_seo_scrape);
    }

    /**
     * Sends the posts $items of $body in pieces of PUSH_SPLIT_TIERS[$tier]
     * posts, in order: see push_split_chunk().
     *
     * @param array $body               The chunk's request body.
     * @param int[] $items              Indexes in $body['posts'] to send.
     * @param int   $tier               Index in PUSH_SPLIT_TIERS.
     * @param bool  $enqueue_seo_scrape See push_posts().
     * @return true|WP_Error
     */
    private function push_split_pieces(array $body, array $items, $tier, $enqueue_seo_scrape)
    {
        $failure = null;
        $passed  = false;

        foreach (array_chunk($items, self::PUSH_SPLIT_TIERS[$tier]) as $piece) {
            $left = (int) floor($this->push_split_deadline - microtime(true));
            if ($left < self::PUSH_SPLIT_MIN_BUDGET) {
                // Out of time: the last transport failure is the answer.
                return $this->push_split_failure;
            }

            $piece_body = $this->split_piece_body($body, $piece);
            $this->push_split['resends']++;
            // A resent piece carries non-ASCII text as raw UTF-8 rather than
            // \u escapes: up to three times fewer bytes for Persian or Arabic
            // text, on a host already known to fail on large requests.
            // upsert_wp_posts reads the body with req.json() only (UTF-8
            // decode, JSON.parse), so both forms give the same data. The first
            // try of a chunk keeps the escaped form, byte for byte as before.
            $result = $this->send_upsert_piece(
                $piece_body,
                wp_json_encode($piece_body, JSON_UNESCAPED_UNICODE),
                min(self::PUSH_SPLIT_TIMEOUTS[$tier], $left),
                $enqueue_seo_scrape
            );

            if (true === $result) {
                $this->push_split['min_piece_posts'] = null === $this->push_split['min_piece_posts']
                    ? count($piece)
                    : min($this->push_split['min_piece_posts'], count($piece));
                $passed = true;
                continue;
            }
            if (!$this->is_push_transport_failure($result)) {
                return $result;
            }
            $this->push_split_failure = $result;

            $next = $this->next_split_tier(count($piece), $tier + 1);
            if (null !== $next) {
                $result = $this->push_split_pieces($body, $piece, $next, $enqueue_seo_scrape);
                if (true === $result) {
                    continue;
                }
            }
            // A post that fails alone: a walk's page stops on it; independent
            // posts go on with the next piece.
            if ($this->push_split_stop_on_single || !$this->is_push_transport_failure($result)) {
                return $result;
            }
            $failure = $result;
        }

        if (null !== $failure) {
            return $failure;
        }

        // Every post passed: the next chunks of this call start at the
        // largest size that passed as is (a smaller one set by the pieces
        // split further, when none of this size did).
        if ($passed && (null === $this->push_split_tier || $tier < $this->push_split_tier)) {
            $this->push_split_tier = $tier;
        }
        return true;
    }

    /**
     * The first index of PUSH_SPLIT_TIERS, from $from on, whose pieces are
     * smaller than $count posts; null when there is none.
     *
     * @param int $count Posts to split.
     * @param int $from  First index to consider.
     * @return int|null
     */
    private function next_split_tier($count, $from)
    {
        for ($i = max(0, (int) $from), $n = count(self::PUSH_SPLIT_TIERS); $i < $n; $i++) {
            if (self::PUSH_SPLIT_TIERS[$i] < (int) $count) {
                return $i;
            }
        }
        return null;
    }

    /**
     * The request body of a piece of a chunk: the chunk's own body with only
     * the posts $items; its SEO read warnings on the piece holding the post
     * each one names (one naming no post of the chunk on the first piece);
     * sync_walk_end only on the piece holding the chunk's last post;
     * site_environment only on the piece holding its first post.
     *
     * @param array $body  The chunk's request body.
     * @param int[] $items Indexes in $body['posts'], in order.
     * @return array
     */
    private function split_piece_body(array $body, array $items)
    {
        $piece          = $body;
        $key            = $this->push_items_key;
        $piece[$key]    = array();
        $ids            = array();
        foreach ($items as $i) {
            $piece[$key][] = $body[$key][$i];
            $ids[(int) $body[$key][$i]['wp_post_id']] = true;
        }

        if (isset($body['seo_read_warnings'])) {
            $chunk_ids = array();
            foreach ((array) $body['posts'] as $post) {
                $chunk_ids[(int) $post['wp_post_id']] = true;
            }
            $first    = in_array(0, $items, true);
            $warnings = array();
            foreach ((array) $body['seo_read_warnings'] as $warning) {
                $id = isset($warning['wp_post_id']) ? (int) $warning['wp_post_id'] : 0;
                if (isset($ids[$id]) || ($first && !isset($chunk_ids[$id]))) {
                    $warnings[] = $warning;
                }
            }
            unset($piece['seo_read_warnings']);
            if (!empty($warnings)) {
                $piece['seo_read_warnings'] = $warnings;
            }
        }

        if (isset($piece['sync_walk_end']) && !in_array(count((array) $body['posts']) - 1, $items, true)) {
            unset($piece['sync_walk_end']);
        }

        // site_environment only on the piece holding the chunk's first post.
        if (isset($piece['site_environment']) && !in_array(0, $items, true)) {
            unset($piece['site_environment']);
        }

        return $piece;
    }

    /**
     * send_upsert_request(), keeping which posts it confirmed or failed
     * (push_sent_ids, push_failed_ids).
     *
     * @param array  $body               The request body.
     * @param string $encoded            Its JSON, as sent.
     * @param int    $timeout            HTTP timeout in seconds.
     * @param bool   $enqueue_seo_scrape See push_posts().
     * @return true|WP_Error
     */
    private function send_upsert_piece(array $body, $encoded, $timeout, $enqueue_seo_scrape)
    {
        $result = $this->send_upsert_request($body, $encoded, $timeout, $enqueue_seo_scrape);

        $ids = array();
        foreach ((array) $body[$this->push_items_key] as $post) {
            $ids[] = (int) $post['wp_post_id'];
        }
        if (true === $result) {
            $this->site_environment_confirmed($body);
            foreach ($ids as $id) {
                $this->push_sent_ids[$id] = true;
            }
        } elseif (!$this->is_push_transport_failure($result) || 1 === count($ids)) {
            foreach ($ids as $id) {
                $this->push_failed_ids[$id] = true;
            }
        }

        return $result;
    }

    /**
     * Whether a push result is a transport failure (no HTTP answer).
     *
     * @param mixed $result What send_upsert_request() returned.
     * @return bool
     */
    private function is_push_transport_failure($result)
    {
        if (!is_wp_error($result)) {
            return false;
        }
        $data = $result->get_error_data();
        return is_array($data) && isset($data['api_status']) && 0 === (int) $data['api_status'];
    }

    /**
     * Sends one upsert_wp_posts request of push_posts() and handles its answer.
     *
     * $encoded is sent as is: the caller encodes $body, so the bytes on the
     * wire are exactly the ones it chose.
     *
     * A transport failure — no HTTP answer at all — is returned with
     * api_status 0, api_transient true and the facts transport_failure_facts()
     * gathers about the failed request. An HTTP refusal is returned with its
     * status, as it always was.
     *
     * @param array  $body               The request body.
     * @param string $encoded            Its JSON, as sent.
     * @param int    $timeout            HTTP timeout in seconds.
     * @param bool   $enqueue_seo_scrape See push_posts().
     * @return true|WP_Error
     */
    private function send_upsert_request(array $body, $encoded, $timeout, $enqueue_seo_scrape)
    {
        $url     = trailingslashit(WP2AI_API_BASE_URL) . 'upsert_wp_posts';
        $probe   = $this->open_http_probe($url);
        $started = microtime(true);
        $threw   = false;

        // The HTTP API runs filters of its own (pre_http_request,
        // http_request_args...): a throw there is a transport failure,
        // retried as one, never an exception out of the sync.
        try {
            $response = wp_remote_post(
                $url,
                array(
                    // Blocking push: waits for Supabase confirmation.
                    'timeout'  => (int) $timeout,
                    'blocking' => true,
                    'headers'  => array('Content-Type' => 'application/json'),
                    'body'     => $encoded,
                )
            );
        } catch (\Throwable $e) {
            $threw    = true;
            $response = new WP_Error('http_request_failed', sprintf('The HTTP request to upsert_wp_posts threw %s: %s', get_class($e), $e->getMessage()));
        }

        $elapsed = microtime(true) - $started;
        $this->close_http_probe($probe);

        // api_status / api_transient in the error data let a caller that can
        // wait — the sync walk — retry a refusal worth retrying.
        if (is_wp_error($response)) {
            return new WP_Error($response->get_error_code(), $response->get_error_message(), array_merge(
                array(
                    'api_status'    => 0,
                    'api_transient' => true,
                ),
                $this->transport_failure_facts($response, $probe, $threw, $started, $elapsed, (string) $encoded, isset($body[$this->push_items_key]) ? count((array) $body[$this->push_items_key]) : 0, $timeout)
            ));
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        if ($status < 200 || $status >= 300) {
            $failure = $this->api_response_failure($response);
            $msg     = '' !== $failure['message'] ? $failure['message'] : 'upsert_wp_posts API error';
            return new WP_Error('supabase_upsert_error', $msg, array(
                'api_status'    => $status,
                'api_transient' => $failure['transient'],
                'api_code'      => $failure['code'],
            ));
        }

        $response_body     = json_decode(wp_remote_retrieve_body($response), true);
        $seo_read_warnings = isset($body['seo_read_warnings']) ? (array) $body['seo_read_warnings'] : array();

        // The server answers seo_warnings: {stored, rejected, dropped} when
        // seo_read_warnings was sent. Anything not stored is lost for the app,
        // so it is at least kept in the local log.
        if (!empty($seo_read_warnings) && isset($response_body['data']['seo_warnings']) && is_array($response_body['data']['seo_warnings'])) {
            $seo_warnings_result = $response_body['data']['seo_warnings'];
            $rejected            = isset($seo_warnings_result['rejected']) ? (int) $seo_warnings_result['rejected'] : 0;
            $dropped             = isset($seo_warnings_result['dropped']) ? (int) $seo_warnings_result['dropped'] : 0;
            if ($rejected > 0 || $dropped > 0) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
                error_log(sprintf(
                    'wp2ai: upsert_wp_posts kept %d of %d SEO read warnings (rejected %d, dropped %d).',
                    isset($seo_warnings_result['stored']) ? (int) $seo_warnings_result['stored'] : 0,
                    count($seo_read_warnings),
                    $rejected,
                    $dropped
                ));
            }
        }

        // Enqueue only posts that actually need SEO scraping (seo_scraped = false).
        // The EF returns seo_post_ids — the wp_post_ids it reset to false.
        // This avoids sweeping all 108 posts into the queue when only 3 changed.
        //
        // Skipped when the caller scrapes what it just pushed, in this same
        // execution. The EF's answer is not wrong there — seo_scraped really is
        // false at this instant, because the scrape has not run yet — it is
        // simply about to stop being true, so acting on it only buys the next
        // cron tick a wasted round trip. See handle_sync_and_scrape().
        if ($enqueue_seo_scrape) {
            $seo_post_ids  = isset($response_body['data']['seo_post_ids'])
                ? array_map('intval', (array) $response_body['data']['seo_post_ids'])
                : array();
            if (!empty($seo_post_ids)) {
                // The push is confirmed: a queue that cannot be written
                // leaves these posts to the next template or sync change.
                try {
                    $this->enqueue_seo_scrape($seo_post_ids);
                } catch (\Throwable $e) {
                    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
                    error_log(sprintf('wp2ai: SEO scrape queue not updated for %d posts after a confirmed sync — %s: %s in %s:%d.', count($seo_post_ids), get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()));
                }
            }
        }

        return true;
    }

    /**
     * Watches one request of the WordPress HTTP API, without changing it, for
     * transport_failure_facts(): the timeout it was finally sent with and
     * whether a pre_http_request filter answered in its place (read by a
     * filter at the last priority), which transport carried it, and cURL's
     * own figures for it (read on the handle right after curl_exec(), before
     * Requests turns a cURL error into an exception).
     *
     * The hooks are added for this request only and removed by
     * close_http_probe().
     *
     * @param string $url The request's URL.
     * @return object The probe, filled while the request runs.
     */
    private function open_http_probe($url)
    {
        $probe = (object) array(
            'url'           => (string) $url,
            'timeout'       => null,
            'short_circuit' => false,
            'transport'     => null,
            'handle'        => null,
            'info'          => null,
            'errno'         => 0,
            'hooks'         => array(),
        );

        $probe->hooks['pre_http_request'] = function ($pre, $args, $url) use ($probe) {
            if ((string) $url === $probe->url) {
                $probe->timeout       = isset($args['timeout']) ? (float) $args['timeout'] : null;
                $probe->short_circuit = false !== $pre;
            }
            return $pre;
        };
        $probe->hooks['http_api_curl'] = function ($handle, $args = array(), $url = '') use ($probe) {
            if ((string) $url === $probe->url && null === $probe->handle) {
                $probe->transport = 'curl';
                $probe->handle    = $handle;
            }
        };
        $probe->hooks['requests-curl.after_send'] = function () use ($probe) {
            if (null !== $probe->handle && null === $probe->info && function_exists('curl_getinfo')) {
                // Read-only, on the handle WordPress opened for this request.
                $info         = curl_getinfo($probe->handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_getinfo
                $probe->info  = is_array($info) ? $info : array();
                $probe->errno = (int) curl_errno($probe->handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_errno
            }
        };
        $probe->hooks['requests-fsockopen.before_send'] = function () use ($probe) {
            if (null === $probe->transport) {
                $probe->transport = 'fsockopen';
            }
        };

        add_filter('pre_http_request', $probe->hooks['pre_http_request'], PHP_INT_MAX, 3);
        add_action('http_api_curl', $probe->hooks['http_api_curl'], PHP_INT_MAX, 3);
        add_action('requests-curl.after_send', $probe->hooks['requests-curl.after_send'], PHP_INT_MAX, 0);
        add_action('requests-fsockopen.before_send', $probe->hooks['requests-fsockopen.before_send'], PHP_INT_MAX, 0);

        return $probe;
    }

    /**
     * Removes the hooks of open_http_probe() and lets go of the cURL handle.
     *
     * @param object $probe The probe.
     * @return void
     */
    private function close_http_probe($probe)
    {
        remove_filter('pre_http_request', $probe->hooks['pre_http_request'], PHP_INT_MAX);
        remove_action('http_api_curl', $probe->hooks['http_api_curl'], PHP_INT_MAX);
        remove_action('requests-curl.after_send', $probe->hooks['requests-curl.after_send'], PHP_INT_MAX);
        remove_action('requests-fsockopen.before_send', $probe->hooks['requests-fsockopen.before_send'], PHP_INT_MAX);
        $probe->handle = null;
        $probe->hooks  = array();
    }

    /**
     * What is known of a push request that failed in transport, for wp2ai to
     * tell the causes apart from the first failure: identifiers and numbers
     * only, never a message, an address or a secret. Contract for wp2ai-mcp
     * (trigger-sync's error answer, see push_answer_fields()):
     *
     *   transport_code      'curl_<errno>' | 'short_circuit' (a
     *                       pre_http_request filter answered instead of
     *                       the transport) | 'threw' (a filter of the HTTP
     *                       API threw) | 'other'
     *   transport_errno     cURL errno, from the handle or from the
     *                       "cURL error N" of the message; null if none
     *   failed_chunk_bytes  bytes of the request body
     *   failed_chunk_posts  posts in it
     *   failed_upload_bytes bytes cURL actually sent; null without cURL
     *   failed_elapsed_ms   duration of the failed call
     *   failed_started_ms   time spent in this PHP request before it started
     *   failed_timeout_s    timeout it was sent with, after every filter
     *   failed_connect_ms   cURL connect time (0: never connected); null
     *                       without cURL
     *   failed_tls_ms       cURL TLS handshake end (0: never reached); null
     *                       without cURL
     *   http_transport      'curl' | 'fsockopen' | 'none' (short-circuited)
     *                       | null (unknown)
     *   http_version        '1.0' | '1.1' | '2' | '3' as cURL reports it;
     *                       null when no answer started
     *   curl_version        "<libcurl>/<TLS library>", null without cURL
     *   proxy_constant      a WP_PROXY_* proxy applies to the wp2ai API
     *   proxy_env           an https_proxy / all_proxy environment variable,
     *                       which libcurl follows, is set
     *   http_hook_plugins   slugs (at most 10) of the plugins, mu-plugins
     *                       ('mu:<name>') and themes ('theme:<name>') hooked
     *                       on pre_http_request, http_request_args or
     *                       http_api_curl, WordPress and this plugin left out
     *
     * @param WP_Error $error     The transport's error.
     * @param object   $probe     open_http_probe()'s probe.
     * @param bool     $threw     Whether the HTTP API threw.
     * @param float    $started   microtime() the call started at.
     * @param float    $elapsed   Its duration, in seconds.
     * @param string   $encoded   The body sent.
     * @param int      $posts     Posts in it.
     * @param int      $timeout   Timeout the call was given.
     * @return array
     */
    private function transport_failure_facts($error, $probe, $threw, $started, $elapsed, $encoded, $posts, $timeout)
    {
        $info  = is_array($probe->info) ? $probe->info : null;
        $errno = $probe->errno > 0 ? (int) $probe->errno : null;
        if (null === $errno && preg_match('/cURL error (\d+)/i', (string) $error->get_error_message(), $m)) {
            $errno = (int) $m[1];
        }

        if ($probe->short_circuit) {
            $code = 'short_circuit';
        } elseif ($threw) {
            $code = 'threw';
        } elseif (null !== $errno) {
            $code = 'curl_' . $errno;
        } else {
            $code = 'other';
        }

        $http_versions = array(1 => '1.0', 2 => '1.1', 3 => '2', 4 => '2', 5 => '2', 30 => '3', 31 => '3');
        $http_version  = null !== $info && isset($info['http_version']) && isset($http_versions[(int) $info['http_version']]) ? $http_versions[(int) $info['http_version']] : null;

        $curl_version = null;
        if (function_exists('curl_version')) {
            $v = curl_version(); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_version
            if (is_array($v) && isset($v['version'])) {
                $curl_version = (string) $v['version'] . (isset($v['ssl_version']) && '' !== (string) $v['ssl_version'] ? '/' . (string) $v['ssl_version'] : '');
            }
        }

        $proxy_constant = false;
        try {
            if (class_exists('WP_HTTP_Proxy')) {
                $proxy          = new WP_HTTP_Proxy();
                $proxy_constant = $proxy->is_enabled() && $proxy->send_through_proxy($probe->url);
            }
        } catch (\Throwable $e) {
            $proxy_constant = false;
        }

        $proxy_env = false;
        foreach (array('https_proxy', 'HTTPS_PROXY', 'all_proxy', 'ALL_PROXY') as $name) {
            $value = getenv($name);
            if (false !== $value && '' !== trim((string) $value)) {
                $proxy_env = true;
                break;
            }
        }

        return array(
            'transport_code'      => $code,
            'transport_errno'     => $errno,
            'failed_chunk_bytes'  => strlen($encoded),
            'failed_chunk_posts'  => (int) $posts,
            'failed_upload_bytes' => null !== $info && isset($info['size_upload']) ? (int) $info['size_upload'] : null,
            'failed_elapsed_ms'   => (int) round($elapsed * 1000),
            'failed_started_ms'   => (int) max(0, round(($started - $this->push_request_start()) * 1000)),
            'failed_timeout_s'    => null !== $probe->timeout ? (int) ceil($probe->timeout) : (int) $timeout,
            'failed_connect_ms'   => null !== $info && isset($info['connect_time']) ? (int) round((float) $info['connect_time'] * 1000) : null,
            'failed_tls_ms'       => null !== $info && isset($info['appconnect_time_us']) ? (int) round((float) $info['appconnect_time_us'] / 1000) : null,
            'http_transport'      => $probe->short_circuit ? 'none' : $probe->transport,
            'http_version'        => $http_version,
            'curl_version'        => $curl_version,
            'proxy_constant'      => (bool) $proxy_constant,
            'proxy_env'           => $proxy_env,
            'http_hook_plugins'   => $this->http_hook_plugins(),
        );
    }

    /**
     * Slugs of the plugins, mu-plugins and themes hooked on the filters of
     * the HTTP API that can change or replace an outgoing request
     * (pre_http_request, http_request_args, http_api_curl), WordPress and
     * this plugin left out: 'some-plugin', 'mu:some-file', 'theme:some-theme'.
     * At most 10. Read from the file each callback is declared in.
     *
     * @return string[]
     */
    private function http_hook_plugins()
    {
        global $wp_filter;

        $slugs = array();
        try {
            $own     = wp_normalize_path(WP2AI_CONNECTOR_PATH);
            $plugins = trailingslashit(wp_normalize_path(WP_PLUGIN_DIR));
            $mu      = trailingslashit(wp_normalize_path(WPMU_PLUGIN_DIR));
            $themes  = trailingslashit(wp_normalize_path(get_theme_root()));

            foreach (array('pre_http_request', 'http_request_args', 'http_api_curl') as $hook) {
                if (!isset($wp_filter[$hook]) || !is_object($wp_filter[$hook]) || !isset($wp_filter[$hook]->callbacks)) {
                    continue;
                }
                foreach ((array) $wp_filter[$hook]->callbacks as $callbacks) {
                    foreach ((array) $callbacks as $callback) {
                        $file = $this->callback_file(isset($callback['function']) ? $callback['function'] : null);
                        if (null === $file || 0 === strpos($file, $own)) {
                            continue;
                        }
                        $slug = null;
                        if (0 === strpos($file, $plugins)) {
                            $parts = explode('/', substr($file, strlen($plugins)));
                            $slug  = preg_replace('/\.php$/', '', $parts[0]);
                        } elseif (0 === strpos($file, $mu)) {
                            $parts = explode('/', substr($file, strlen($mu)));
                            $slug  = 'mu:' . preg_replace('/\.php$/', '', $parts[0]);
                        } elseif (0 === strpos($file, $themes)) {
                            $parts = explode('/', substr($file, strlen($themes)));
                            $slug  = 'theme:' . $parts[0];
                        }
                        if (null !== $slug && '' !== $slug && !in_array($slug, $slugs, true)) {
                            $slugs[] = substr($slug, 0, 100);
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            // A partial list is still a list: what was found is kept.
            unset($e);
        }

        return array_slice($slugs, 0, 10);
    }

    /**
     * The file a hook callback is declared in, path normalised, or null when
     * it cannot be told (a PHP built-in, an unknown shape).
     *
     * @param mixed $callback The callback, as registered.
     * @return string|null
     */
    private function callback_file($callback)
    {
        try {
            if ($callback instanceof \Closure || (is_string($callback) && false === strpos($callback, '::') && function_exists($callback))) {
                $reflection = new \ReflectionFunction($callback);
            } elseif (is_string($callback) && false !== strpos($callback, '::')) {
                $reflection = new \ReflectionMethod($callback);
            } elseif (is_array($callback) && 2 === count($callback) && isset($callback[0], $callback[1])) {
                $reflection = new \ReflectionMethod($callback[0], (string) $callback[1]);
            } elseif (is_object($callback) && method_exists($callback, '__invoke')) {
                $reflection = new \ReflectionMethod($callback, '__invoke');
            } else {
                return null;
            }
            $file = $reflection->getFileName();
        } catch (\Throwable $e) {
            return null;
        }
        return false === $file ? null : wp_normalize_path($file);
    }

    /**
     * When the current PHP request started: $_SERVER['REQUEST_TIME_FLOAT']
     * when it is a plausible start (same check as sync_walk_deadline()),
     * else now. WP-CLI runs are long-lived: now.
     *
     * @return float
     */
    private function push_request_start()
    {
        $now = microtime(true);

        if (defined('WP_CLI') && WP_CLI) {
            return $now;
        }

        $started = isset($_SERVER['REQUEST_TIME_FLOAT']) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : 0.0;
        if ($started <= 0.0 || $started > $now || ($now - $started) > self::SYNC_WALK_REQUEST_SANITY_AGE) {
            return $now;
        }

        return $started;
    }

    /**
     * The sync_walk_end field, as upsert_wp_posts reads it
     * (wp2ai-supabase, upsert_wp_posts/sync_walk_end.ts): contiguous a real
     * boolean, both counts non-negative integers. The posts left out by the
     * page being pushed are added here, once they are all known.
     *
     * @param array $walk_end {contiguous, total, unsent_count}.
     * @return array
     */
    private function sync_walk_end_payload(array $walk_end)
    {
        return array(
            'contiguous'   => true === $walk_end['contiguous'],
            'total'        => max(0, (int) $walk_end['total']),
            'unsent_count' => max(0, (int) $walk_end['unsent_count'] + count($this->unsent_posts)),
        );
    }

    /**
     * The site_environment field, sent once per full sync (see
     * site_environment_due): what the site runs, for wp2ai to tell which
     * builder or SEO plugin it uses from its own lists. Identifiers only:
     *   theme    {stylesheet, template}: the active theme's directory slug
     *            and its parent's (the same when it has none), each null when
     *            it cannot be read;
     *   plugins  [{slug, version, source}], sorted by source then slug; null
     *            when the plugin list cannot be read. slug: the plugin's
     *            directory, or its main file without .php for a single-file
     *            plugin; version: its Version header, null when it declares
     *            none; source: "site" (active on the site), "network"
     *            (network-activated) or "mu" (must-use);
     *   plugins_total  how many active plugins were found, before the
     *            SITE_ENVIRONMENT_* bounds left any out; null with plugins.
     * At most SITE_ENVIRONMENT_MAX_PLUGINS plugins. A slug longer than
     * SITE_ENVIRONMENT_SLUG_MAX bytes or outside
     * SITE_ENVIRONMENT_SLUG_PATTERN leaves its entry out (a theme slug: null),
     * a version longer than SITE_ENVIRONMENT_VERSION_MAX bytes is sent null:
     * never cut. Each read is guarded on its own (option and theme filters
     * any plugin can hook), a failure logged.
     *
     * @return array{theme: array{stylesheet: string|null, template: string|null}, plugins: array[]|null, plugins_total: int|null}
     */
    private function site_environment_payload()
    {
        $slug_ok = function ($slug) {
            $slug = trim((string) $slug);
            return ('' !== $slug && strlen($slug) <= self::SITE_ENVIRONMENT_SLUG_MAX && preg_match(self::SITE_ENVIRONMENT_SLUG_PATTERN, $slug)) ? $slug : null;
        };

        $theme = array('stylesheet' => null, 'template' => null);
        foreach (array('stylesheet' => 'get_stylesheet', 'template' => 'get_template') as $key => $read) {
            try {
                $theme[$key] = $slug_ok(call_user_func($read));
            } catch (\Throwable $e) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
                error_log(sprintf('wp2ai: site environment: the active theme (%s) could not be read — %s: %s in %s:%d. Sent null.', $read, get_class($e), substr((string) $e->getMessage(), 0, 500), $e->getFile(), $e->getLine()));
            }
        }

        $found = null;
        try {
            if (!function_exists('get_plugins') || !function_exists('get_mu_plugins')) {
                // A require of a missing file is a fatal error no catch can
                // stop: checked first, like the blocking diagnostic.
                $file = ABSPATH . 'wp-admin/includes/plugin.php';
                if (!file_exists($file)) {
                    throw new \RuntimeException('wp-admin/includes/plugin.php not found');
                }
                require_once $file;
            }
            $by_source = array(
                'site'    => array_fill_keys(array_filter((array) get_option('active_plugins', array()), 'is_string'), true),
                'network' => is_multisite() ? (array) get_site_option('active_sitewide_plugins', array()) : array(),
            );
            $installed = (array) get_plugins();
            $mu        = (array) get_mu_plugins();
            $found     = array();
            foreach (array('site' => $installed, 'network' => $installed, 'mu' => $mu) as $source => $headers) {
                $files = 'mu' === $source ? array_keys($mu) : array_keys($by_source[$source]);
                foreach ($files as $file) {
                    $file = (string) $file;
                    $slug = false !== strpos($file, '/') ? strstr($file, '/', true) : preg_replace('/\.php$/', '', $file);
                    $data = isset($headers[$file]) && is_array($headers[$file]) ? $headers[$file] : array();
                    $ver  = isset($data['Version']) ? trim((string) $data['Version']) : '';
                    $found[$source . '/' . $slug] = array(
                        'slug'    => $slug,
                        'version' => '' === $ver || strlen($ver) > self::SITE_ENVIRONMENT_VERSION_MAX || !preg_match('/^[\x20-\x7E]+$/', $ver) ? null : $ver,
                        'source'  => $source,
                    );
                }
            }
        } catch (\Throwable $e) {
            $found = null;
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf('wp2ai: site environment: the plugin list could not be read — %s: %s in %s:%d. plugins sent null.', get_class($e), substr((string) $e->getMessage(), 0, 500), $e->getFile(), $e->getLine()));
        }

        $plugins = null;
        if (null !== $found) {
            $order   = array('site' => 0, 'network' => 1, 'mu' => 2);
            uasort($found, function ($a, $b) use ($order) {
                return $order[$a['source']] === $order[$b['source']] ? strcmp($a['slug'], $b['slug']) : $order[$a['source']] - $order[$b['source']];
            });
            $plugins = array();
            foreach ($found as $entry) {
                if (null === $slug_ok($entry['slug'])) {
                    continue;
                }
                $plugins[] = $entry;
                if (count($plugins) >= self::SITE_ENVIRONMENT_MAX_PLUGINS) {
                    break;
                }
            }
        }

        return array(
            'theme'         => $theme,
            'plugins'       => $plugins,
            'plugins_total' => null === $found ? null : count($found),
        );
    }

    /**
     * Adds site_environment to a site-scope request body while it is due
     * (site_environment_due): until a request that held it is confirmed
     * (site_environment_confirmed()).
     *
     * @param array $body upsert_wp_posts request body.
     * @return array
     */
    private function with_site_environment(array $body)
    {
        if ($this->site_environment_due) {
            $body['site_environment'] = $this->site_environment_payload();
        }
        return $body;
    }

    /**
     * Records that a request carrying site_environment was confirmed by
     * upsert_wp_posts: the walk owes it no more.
     *
     * @param array $body The request body sent.
     * @return void
     */
    private function site_environment_confirmed(array $body)
    {
        if (isset($body['site_environment'])) {
            $this->site_environment_due = false;
        }
    }

    /**
     * Sends a walk's report on its own, with no posts: the last page had
     * nothing to push. Same request as a chunk of push_posts(); a failure is
     * logged, the walk's end then simply not recorded by wp2ai.
     *
     * @param string $connector_id Connector UUID.
     * @param string $secret_hash  SHA-256 of the connector secret.
     * @param array  $walk_end     {contiguous, total, unsent_count}.
     * @return true|WP_Error
     */
    private function push_sync_walk_end($connector_id, $secret_hash, array $walk_end)
    {
        $body = array_merge(array(
            'connector_id'          => $connector_id,
            'connector_secret_hash' => $secret_hash,
            'posts'                 => array(),
            'sync_scope'            => 'site',
            'sync_walk_end'         => $this->sync_walk_end_payload($walk_end),
        ), $this->get_version_payload(), $this->woocommerce_envelope(), $this->blocking_diagnostic_envelope());
        $body = $this->with_site_environment($body);

        try {
            $response = wp_remote_post(
                trailingslashit(WP2AI_API_BASE_URL) . 'upsert_wp_posts',
                array(
                    'timeout'  => 25,
                    'blocking' => true,
                    'headers'  => array('Content-Type' => 'application/json'),
                    'body'     => wp_json_encode($body),
                )
            );
        } catch (\Throwable $e) {
            $response = new WP_Error('http_request_failed', sprintf('The HTTP request to upsert_wp_posts threw %s: %s', get_class($e), $e->getMessage()));
        }

        if (is_wp_error($response)) {
            $error = new WP_Error($response->get_error_code(), $response->get_error_message(), array(
                'api_status'    => 0,
                'api_transient' => true,
            ));
        } else {
            $status = (int) wp_remote_retrieve_response_code($response);
            if ($status >= 200 && $status < 300) {
                $this->site_environment_confirmed($body);
                return true;
            }
            $failure = $this->api_response_failure($response);
            $error   = new WP_Error('supabase_upsert_error', '' !== $failure['message'] ? $failure['message'] : 'upsert_wp_posts API error', array(
                'api_status'    => $status,
                'api_transient' => $failure['transient'],
            ));
        }

        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
        error_log(sprintf('wp2ai: the end of the full sync (%d posts read) could not be reported to wp2ai — %s.', (int) $body['sync_walk_end']['total'], $error->get_error_message()));

        return $error;
    }

    // ─── Content hash ────────────────────────────────────────────────────────

    /**
     * content_hash in format 2: "v2:" followed by the SHA-256 of every field
     * the analysis reads — text, title, excerpt, SEO title and description,
     * categories, featured image (ID and alt text) — so a change to any of
     * them alone is seen as a change. Format 1 (plugins up to 0.6.138) hashed
     * the text only. The format is a contract with wp2ai-supabase
     * (upsert_wp_posts/content_hash.ts) and wp2ai-mcp (sync_site), which treat
     * a switch of format alone as no change.
     *
     * Stable by construction: the fields go in a fixed order, each cast to
     * one type (string or null; categories as a sorted list), and are
     * serialized, not JSON-encoded, so no encoding option or invalid UTF-8
     * can change or empty the input. Two syncs of an unchanged post give the
     * same value.
     *
     * @param string      $content_text    Text the analysis reads (content_raw).
     * @param string      $title           Post title.
     * @param string|null $excerpt         Trimmed excerpt, null when empty.
     * @param string|null $seo_title       SEO title as sent (resolve_post_seo()).
     * @param string|null $seo_description SEO description as sent.
     * @param string[]    $categories      post_category_keys().
     * @param int         $featured_id     Featured image attachment ID, 0 for none.
     * @param string|null $featured_alt    Its alt text, null when none.
     * @return string "v2:<64 hex chars>".
     */
    private function content_hash_v2($content_text, $title, $excerpt, $seo_title, $seo_description, array $categories, $featured_id, $featured_alt)
    {
        $nullable = function ($v) {
            return null === $v ? null : (string) $v;
        };
        sort($categories, SORT_STRING);
        $fields = array(
            (string) $content_text,
            (string) $title,
            $nullable($excerpt),
            $nullable($seo_title),
            $nullable($seo_description),
            array_values(array_map('strval', $categories)),
            (string) (int) $featured_id,
            $nullable($featured_alt),
        );
        return 'v2:' . hash('sha256', serialize($fields));
    }

    /**
     * The post's categories for content_hash_v2(): "id:slug:name" of each,
     * since the analysis reads which categories are set (categories_count)
     * and their slug and name (has_default_category_only). Empty for a post
     * type without categories.
     *
     * @param int $post_id WordPress post ID.
     * @return string[]
     */
    private function post_category_keys($post_id)
    {
        $categories = wp_get_post_categories($post_id, array('fields' => 'all'));
        if (!is_array($categories)) {
            return array();
        }
        $keys = array();
        foreach ($categories as $cat) {
            if (is_object($cat)) {
                $keys[] = (int) $cat->term_id . ':' . (string) $cat->slug . ':' . (string) $cat->name;
            }
        }
        return $keys;
    }

    // ─── Taxonomy helpers ────────────────────────────────────────────────────

    /**
     * The site's default categories for upsert_wp_posts (default_category):
     * post = default_category, and product = default_product_cat while
     * WooCommerce is active, each {name, slug, generic_name}. generic_name is
     * the generic name a fresh install gives it, in the site's language
     * ("Uncategorized", "Non classé"): wp2ai's category_not_set fires only
     * while the category still bears it. A category that cannot be read is
     * left out, and so is the field when none can: the stored value stays.
     *
     * @return array<string, array{name: string, slug: string, generic_name: string|null}>
     */
    private function default_category_facts()
    {
        $facts  = array();
        $switch = function_exists('switch_to_locale') && switch_to_locale(get_locale());
        try {
            $post_default = get_term((int) get_option('default_category', 0), 'category');
            if ($post_default instanceof WP_Term) {
                $facts['post'] = array(
                    'name'         => (string) $post_default->name,
                    'slug'         => (string) $post_default->slug,
                    // phpcs:ignore WordPress.WP.I18n.LowLevelTranslationFunction, WordPress.WP.I18n.TextDomainMismatch -- WordPress's own string, in WordPress's own text domain.
                    'generic_name' => (string) translate('Uncategorized', 'default'),
                );
            }
            if ($this->woocommerce_active() && taxonomy_exists('product_cat')) {
                $product_default = get_term((int) get_option('default_product_cat', 0), 'product_cat');
                if ($product_default instanceof WP_Term) {
                    $facts['product'] = array(
                        'name'         => (string) $product_default->name,
                        'slug'         => (string) $product_default->slug,
                        // The name WooCommerce gives the category it creates.
                        // phpcs:ignore WordPress.WP.I18n.LowLevelTranslationFunction, WordPress.WP.I18n.TextDomainMismatch -- WooCommerce's own string, in WooCommerce's text domain.
                        'generic_name' => (string) translate_with_gettext_context('Uncategorized', 'Default category slug', 'woocommerce'),
                    );
                }
            }
        } catch (\Throwable $e) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf('wp2ai: the default categories could not be read for the sync — %s: %s in %s:%d. The stored ones are kept.', get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()));
        } finally {
            if ($switch) {
                restore_previous_locale();
            }
        }
        return $facts;
    }

    /**
     * Returns true when a post has no editorial category — only assigned to the
     * default "Uncategorized" / "Non classé" category.
     *
     * A category is considered non-editorial only when its slug or name matches
     * the known Uncategorized patterns. If the site owner has configured a custom
     * category as the WordPress default (e.g. "IA & automatisation"), posts using
     * it have a deliberate editorial assignment and must not trigger this rule.
     *
     * @param int $post_id WordPress post ID.
     * @return bool
     */
    private function detect_has_default_category_only($post_id)
    {
        $categories = wp_get_post_categories($post_id, array('fields' => 'all'));
        if (empty($categories) || !is_array($categories)) {
            return true; // No categories at all
        }

        $uncategorized_patterns = array('uncategorized', 'non classé', 'non-classe', 'uncategorised');

        foreach ($categories as $cat) {
            // A category is only skipped when its slug or name matches the known
            // "Uncategorized" patterns — not simply because it is the WP default.
            // Rationale: the site owner may have set a meaningful editorial category
            // as the WP default; flagging those posts would produce false positives.
            if (in_array(strtolower($cat->slug), $uncategorized_patterns, true)) continue;
            if (in_array(strtolower($cat->name), $uncategorized_patterns, true)) continue;
            return false; // Found at least one editorial category
        }
        return true;
    }

    /**
     * Resolves the publication status of the internal links of a post's
     * content from the WordPress database — no HTTP request — for wp2ai's
     * links_cache (links_cache_partial).
     *
     * Follows wp2ai-supabase exactly, so both sides agree on which links are
     * internal and on the cache key of each:
     *   - links are the href values of the content the analysis reads
     *     (content_raw), found as evaluate_content finds them
     *     (link_health.ts, extractAllLinks()): the ampersand entities
     *     (&amp; &#038; &#x26;) decoded, empty values, fragments (#...),
     *     mailto: and tel: skipped;
     *   - the cache key is the href as written when it starts with "http",
     *     otherwise the href resolved against home_url() — the site_url wp2ai
     *     stores — as new URL(href, site_url) serializes it
     *     (resolve_url_like_whatwg()); query string and fragment are kept;
     *   - a link is internal when its host is home_url()'s, compared without
     *     case and without a leading "www.", port included
     *     (_shared/link_scope.ts): //other-domain is external, a subdomain is
     *     external, javascript:, data: and any non-http(s) scheme are not
     *     links to the site.
     *
     * Entries: status 200 for a published post or page, 1 for a draft,
     * pending, private or scheduled one (not broken, not public yet). A link
     * matching no post or page (archive, taxonomy, trashed post, missing
     * page) gets no entry: wp2ai checks it over HTTP — a HEAD, confirmed by a
     * GET when it answers 404 or 410.
     *
     * @param  string $content_raw Content the analysis reads (content_raw).
     * @return array[] Array of { url, status, checked_at } entries.
     */
    private function extract_internal_link_statuses( $content_raw ) {
        $base     = (string) home_url();
        $site_key = $this->link_host_key( $this->resolve_url_like_whatwg( $base, $base ) );
        if ( null === $site_key || '' === (string) $content_raw ) {
            return array();
        }

        if ( ! preg_match_all( '/href=["\']([^"\']+)["\']/i', (string) $content_raw, $matches ) ) {
            return array();
        }

        $home_path = (string) wp_parse_url( $base, PHP_URL_PATH );
        $now       = gmdate( 'c' );
        $result    = array();
        $seen      = array();

        foreach ( $matches[1] as $raw_href ) {
            $href = trim( (string) preg_replace( '/&(?:amp|#0*38|#x0*26);/i', '&', $raw_href ) );
            if ( '' === $href || 0 === strpos( $href, '#' ) || 0 === strpos( $href, 'mailto:' ) || 0 === strpos( $href, 'tel:' ) ) {
                continue;
            }

            $resolved = $this->resolve_url_like_whatwg( $href, $base );
            if ( null === $resolved || $this->link_host_key( $resolved ) !== $site_key ) {
                continue;
            }
            // The cache key, as evaluate_content builds it.
            $key = ( 0 === strpos( $href, 'http' ) ) ? $href : $resolved['url'];
            if ( isset( $seen[ $key ] ) ) {
                continue;
            }
            $seen[ $key ] = true;

            // The post or page at this path, below the site's own path.
            $path = rawurldecode( $resolved['path'] );
            if ( '' !== trim( $home_path, '/' ) && 0 === strpos( $path, rtrim( $home_path, '/' ) . '/' ) ) {
                $path = substr( $path, strlen( rtrim( $home_path, '/' ) ) );
            }
            $path = trim( $path, '/' );
            if ( '' === $path ) {
                continue; // The home page: checked over HTTP.
            }

            // get_page_by_path() covers every status (draft, pending,
            // private, future) and hierarchical slugs (/parent/child/).
            $matched = get_page_by_path( $path, OBJECT, array( 'post', 'page' ) );
            if ( ! $matched ) {
                continue;
            }
            if ( 'publish' === $matched->post_status ) {
                $result[] = array( 'url' => $key, 'status' => 200, 'checked_at' => $now );
            } elseif ( in_array( $matched->post_status, array( 'draft', 'pending', 'private', 'future' ), true ) ) {
                $result[] = array( 'url' => $key, 'status' => 1, 'checked_at' => $now );
            }
            // Trash and other statuses: no entry, so the HTTP check reports them.
        }

        return $result;
    }

    /**
     * The host of a resolved URL as link_scope.ts compares it: lowercase,
     * without a leading "www.", with its port when it is not the scheme's
     * default. Null for no URL or a scheme other than http and https.
     *
     * @param array|null $url resolve_url_like_whatwg() result.
     * @return string|null
     */
    private function link_host_key( $url ) {
        if ( ! is_array( $url ) || ! in_array( $url['scheme'], array( 'http', 'https' ), true ) || '' === $url['host'] ) {
            return null;
        }
        return (string) preg_replace( '/^www\./', '', $url['host'] ) . ( null !== $url['port'] ? ':' . $url['port'] : '' );
    }

    /**
     * Resolves an href against a base URL and serializes the result as the
     * WHATWG URL parser does — new URL(href, base).toString() in
     * wp2ai-supabase — for http and https: tabs and newlines dropped, "\"
     * read as "/", scheme and host lowercased (a non-ASCII host converted to
     * punycode when WordPress' IDNA encoder or ext-intl is there), default
     * port dropped, dot segments resolved, the characters the standard
     * percent-encodes in path, query and fragment encoded, an empty path
     * written "/".
     *
     * @param string $href Link as written (ampersands already decoded).
     * @param string $base Base URL (home_url()).
     * @return array{url: string, scheme: string, host: string, port: string|null, path: string}|null
     *         Null when the href cannot be resolved; for a scheme other than
     *         http(s) only 'scheme' is meaningful (url and host empty).
     */
    private function resolve_url_like_whatwg( $href, $base ) {
        $href = trim( (string) preg_replace( "/[\t\n\r]/", '', (string) $href ), " \x00..\x1F" );
        $base = $this->split_url_like_whatwg( trim( (string) $base ) );
        if ( null !== $base && '' === $base['path'] ) {
            $base['path'] = '/';
        }
        if ( null === $base || ! in_array( $base['scheme'], array( 'http', 'https' ), true ) ) {
            return null;
        }

        $scheme = $base['scheme'];
        if ( preg_match( '/^([a-zA-Z][a-zA-Z0-9+.-]*):(.*)$/s', $href, $m ) ) {
            $scheme = strtolower( $m[1] );
            if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
                return array( 'url' => '', 'scheme' => $scheme, 'host' => '', 'port' => null, 'path' => '' );
            }
            $rest = str_replace( '\\', '/', $m[2] );
            // "http:path" with the base's own scheme is relative; any other
            // http(s) href names its authority, slashes or not.
            if ( $scheme === $base['scheme'] && 0 !== strpos( $rest, '/' ) ) {
                $href = $rest;
            } else {
                $href = '//' . ltrim( $rest, '/' );
            }
        }

        $href = str_replace( '\\', '/', $href );
        if ( 0 === strpos( $href, '//' ) ) {
            $target = $this->split_url_like_whatwg( $scheme . ':' . $href );
            if ( null === $target ) {
                return null;
            }
        } else {
            $target           = $base;
            $target['scheme'] = $scheme;
            $parts            = array();
            preg_match( '/^([^?#]*)(\?[^#]*)?(#.*)?$/s', $href, $parts );
            $path     = isset( $parts[1] ) ? $parts[1] : '';
            $query    = isset( $parts[2] ) && '' !== $parts[2] ? substr( $parts[2], 1 ) : null;
            $fragment = isset( $parts[3] ) && '' !== $parts[3] ? substr( $parts[3], 1 ) : null;
            if ( '' === $path ) {
                // Same document: base path, the href's query when it has one.
                $target['query'] = ( null !== $query ) ? $query : $base['query'];
            } else {
                $target['path']  = ( 0 === strpos( $path, '/' ) ) ? $path : substr( $base['path'], 0, (int) strrpos( $base['path'], '/' ) + 1 ) . $path;
                $target['query'] = $query;
            }
            $target['fragment'] = $fragment;
        }

        $host = strtolower( $target['host'] );
        if ( preg_match( '/[^\x00-\x7F]/', $host ) ) {
            $host = $this->punycode_host( $host );
        }
        $port = $target['port'];
        if ( null !== $port && ( ( 'http' === $target['scheme'] && '80' === $port ) || ( 'https' === $target['scheme'] && '443' === $port ) ) ) {
            $port = null;
        }
        $path = $this->remove_dot_segments( '' === $target['path'] ? '/' : $target['path'] );

        $url = $target['scheme'] . '://' . ( '' !== $target['userinfo'] ? $target['userinfo'] . '@' : '' ) . $host . ( null !== $port ? ':' . $port : '' )
            . $this->percent_encode_like_whatwg( $path, '" #<>?`{}' )
            . ( null !== $target['query'] ? '?' . $this->percent_encode_like_whatwg( $target['query'], "\" #<>'" ) : '' )
            . ( null !== $target['fragment'] ? '#' . $this->percent_encode_like_whatwg( $target['fragment'], ' "<>`' ) : '' );

        return array( 'url' => $url, 'scheme' => $target['scheme'], 'host' => $host, 'port' => $port, 'path' => $path );
    }

    /**
     * Splits an absolute URL into its parts, for resolve_url_like_whatwg().
     *
     * @param string $url Absolute URL.
     * @return array{scheme: string, userinfo: string, host: string, port: string|null, path: string, query: string|null, fragment: string|null}|null
     */
    private function split_url_like_whatwg( $url ) {
        if ( ! preg_match( '#^([a-zA-Z][a-zA-Z0-9+.-]*):/*([^/?\#]*)([^?\#]*)(\?[^\#]*)?(\#.*)?$#s', str_replace( '\\', '/', $url ), $m ) ) {
            return null;
        }
        $authority = $m[2];
        $userinfo  = '';
        if ( false !== ( $at = strrpos( $authority, '@' ) ) ) {
            $userinfo  = substr( $authority, 0, $at );
            $authority = substr( $authority, $at + 1 );
        }
        $port = null;
        if ( preg_match( '/^(.*):(\d*)$/', $authority, $hp ) && false === strpos( $hp[1], ']' ) ) {
            $authority = $hp[1];
            $port      = '' === $hp[2] ? null : (string) (int) $hp[2];
        }
        if ( '' === $authority ) {
            return null;
        }
        return array(
            'scheme'   => strtolower( $m[1] ),
            'userinfo' => $userinfo,
            'host'     => $authority,
            'port'     => $port,
            'path'     => $m[3],
            'query'    => isset( $m[4] ) && '' !== $m[4] ? substr( $m[4], 1 ) : null,
            'fragment' => isset( $m[5] ) && '' !== $m[5] ? substr( $m[5], 1 ) : null,
        );
    }

    /**
     * RFC 3986 / WHATWG dot-segment removal on a path starting with "/".
     *
     * @param string $path Path.
     * @return string
     */
    private function remove_dot_segments( $path ) {
        $out = array();
        $segments = explode( '/', substr( $path, 1 ) );
        $last     = count( $segments ) - 1;
        foreach ( $segments as $i => $segment ) {
            $dot = strtolower( $segment );
            if ( '..' === $dot || '.%2e' === $dot || '%2e.' === $dot || '%2e%2e' === $dot ) {
                array_pop( $out );
                if ( $i === $last ) {
                    $out[] = '';
                }
            } elseif ( '.' === $dot || '%2e' === $dot ) {
                if ( $i === $last ) {
                    $out[] = '';
                }
            } else {
                $out[] = $segment;
            }
        }
        return '/' . implode( '/', $out );
    }

    /**
     * Percent-encodes, as the WHATWG URL parser does, the C0 controls, the
     * bytes above 0x7E and the characters of $set; an existing %XX is kept.
     *
     * @param string $value Path, query or fragment.
     * @param string $set   Characters the component's encode set adds.
     * @return string
     */
    private function percent_encode_like_whatwg( $value, $set ) {
        $out = '';
        $len = strlen( $value );
        for ( $i = 0; $i < $len; $i++ ) {
            $c   = $value[ $i ];
            $ord = ord( $c );
            $out .= ( $ord < 0x20 || $ord > 0x7E || false !== strpos( $set, $c ) ) ? '%' . strtoupper( bin2hex( $c ) ) : $c;
        }
        return $out;
    }

    /**
     * A non-ASCII host in punycode (xn--), as the URL parser writes it:
     * WordPress' bundled IDNA encoder, or ext-intl, or the host unchanged.
     *
     * @param string $host Lowercased host.
     * @return string
     */
    private function punycode_host( $host ) {
        try {
            if ( class_exists( '\WpOrg\Requests\IdnaEncoder' ) ) {
                return \WpOrg\Requests\IdnaEncoder::encode( $host );
            }
            if ( class_exists( 'Requests_IDNAEncoder' ) ) {
                return Requests_IDNAEncoder::encode( $host );
            }
            if ( function_exists( 'idn_to_ascii' ) ) {
                $ascii = idn_to_ascii( $host, 0, defined( 'INTL_IDNA_VARIANT_UTS46' ) ? INTL_IDNA_VARIANT_UTS46 : 0 );
                return is_string( $ascii ) ? $ascii : $host;
            }
        } catch ( \Throwable $e ) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log( sprintf( 'wp2ai: host %s could not be converted to punycode for the link check — %s: %s.', $host, get_class( $e ), $e->getMessage() ) );
        }
        return $host;
    }

    /**
     * Returns the count of non-default categories assigned to a post.
     *
     * @param int $post_id WordPress post ID.
     * @return int
     */
    private function get_editorial_categories_count($post_id)
    {
        $categories = wp_get_post_categories($post_id, array('fields' => 'all'));
        if (empty($categories) || !is_array($categories)) return 0;

        $uncategorized_patterns = array('uncategorized', 'non classé', 'non-classe', 'uncategorised');
        $count = 0;

        foreach ($categories as $cat) {
            if (in_array(strtolower($cat->slug), $uncategorized_patterns, true)) continue;
            if (in_array(strtolower($cat->name), $uncategorized_patterns, true)) continue;
            $count++;
        }
        return $count;
    }

    // ─── Endpoint: sync-and-scrape ────────────────────────────────────────────

    /**
     * Synchronises a single post to Supabase AND immediately scrapes its live
     * rendered SEO tags in one synchronous HTTP round-trip.
     *
     * Called by the MCP analyze_post tool before running evaluate_content to
     * guarantee wp_posts_index always reflects the current post content and the
     * real <title> / <meta description> / <link canonical> / <meta robots>
     * values as rendered by the active SEO plugin (RankMath, Yoast, etc.).
     *
     * Flow:
     *   1. sync_single_post()  — upserts fresh content + meta into wp_posts_index
     *   2. scrape_rendered_page() — wp_remote_get on front-end URL, parses HTML head
     *   3. upsert_wp_posts()   — seo_only update: stores scraped values, seo_scraped=true
     *
     * Step 1 pushes with the SEO scrape queue turned off, because steps 2 and 3
     * are that scrape and they run before this request ends. The local queue is
     * only ever fed from here when the scrape did not happen after all, so that
     * the cron retry stays available to the one case that still needs it.
     *
     * Returns:
     *   200 { synced: true, scraped: true,  seo_title: "...", canonical: "..." }
     *   200 { synced: true, scraped: false, reason: "scrape_failed" }
     *   404 if post not found
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error
     */
    public function handle_sync_and_scrape($request)
    {
        $post_id          = (int) $request->get_param('post_id');
        $connector_id     = (string) WP2AI_Storage::get('connector_id');
        $connector_secret = (string) WP2AI_Storage::get('connector_secret');

        if (empty($connector_id) || empty($connector_secret)) {
            return new WP_Error('not_configured', 'Connector not configured.', array('status' => 500));
        }

        // Guard: never sync a revision into wp_posts_index.
        // WP revisions have post_status='inherit' and post_type='revision'.
        // Calling sync-and-scrape with a revision ID would pollute the index
        // with stale data and break the app (status 'inherit', slug 'N-revision-v1').
        if (wp_is_post_revision($post_id)) {
            $parent_id = wp_is_post_revision($post_id); // returns parent post ID when true
            return new WP_Error(
                'revision_not_syncable',
                "Post {$post_id} is a WP revision (parent: {$parent_id}). Its parent post is the one that syncs.",
                array('status' => 400)
            );
        }

        // ── Step 1: sync post content + meta to Supabase ─────────────────────
        // Pushed without queueing an SEO scrape: steps 2 and 3 below are that
        // scrape, in this same request. The EF answers this push with seo_scraped
        // still false — it is, until step 3 lands — and taking it at face value is
        // what used to hand the next cron tick a post that no longer needed it.
        $sync_result = $this->sync_single_post($post_id, $connector_id, $connector_secret, false);
        if (is_wp_error($sync_result)) {
            return $sync_result;
        }

        // ── Step 2: scrape live rendered SEO tags ─────────────────────────────
        // Only a published post has a public page to read. For any other
        // status — draft, pending, private, trash, and future (scheduled),
        // whose permalink answers a 404 until it goes live — the page is not
        // read and the post is never queued for the cron read: the values are
        // those step 1 just resolved and sent — resolve_post_seo(), the same
        // reader, the same sources —
        // taken from $this->resolved_seo rather than read a second time.
        // Sources are not part of a seo_only push: upsert_wp_posts ignores
        // them there, and step 1 has already stored them for this post.
        $post        = get_post($post_id);
        $is_draft    = !$post || 'publish' !== $post->post_status;

        if ($is_draft) {
            $seo = isset($this->resolved_seo[$post_id]) ? $this->resolved_seo[$post_id] : null;

            if (null !== $seo && (null !== $seo['seo_title'] || null !== $seo['seo_description'])) {
                // No page was read: its rendered signals are unknown, null.
                // canonical and robots exist only on a read page: left out, so
                // upsert_wp_posts keeps what it stored (a null would erase it).
                $seo_data = array_merge(array(
                    'wp_post_id'      => $post_id,
                    'seo_title'       => $seo['seo_title'],
                    'seo_description' => $seo['seo_description'],
                ), $this->rendered_page_signals_unknown());
            } else {
                // No SEO value to restate (nothing rendered, or the SEO plugin
                // could not be read) — skip seo_only push, sync already done.
                // Not queued for the cron either: a draft has nothing the scraper
                // can read. Fetching its permalink logged out returns a 404 page,
                // not the post, so the queued retry could only ever spend a request
                // to fail — or worse, scrape the 404 template as if it were SEO.
                return new WP_REST_Response(array(
                    'synced'  => true,
                    'scraped' => false,
                    'code'    => 'draft_no_seo_meta',
                    'reason'  => 'draft_no_seo_meta',
                ), 200);
            }
        } else {
            $seo_data = $this->scrape_rendered_page_guarded($post_id);
        }

        if (empty($seo_data)) {
            // Sync succeeded but scraping failed — not a hard error.
            // The batch cron will retry, after the page's backoff.
            //
            // Queued here rather than at step 1, which is the only reason this
            // request may leave the post in the queue at all: nothing scraped it,
            // so the retry this comment promises still has to happen. Every path
            // that does scrape the post leaves the queue untouched. Logged with
            // its cause and counted (note_page_read_failure()); once the page
            // has failed PAGE_READ_MAX_ATTEMPTS times in a row it is not queued.
            //
            // The caller (wp2ai's processing, or the MCP) is told why in
            // page_read: reason stays 'scrape_failed', which both already read.
            $failure = null !== $this->page_read_failure
                ? $this->page_read_failure
                : array('cause' => 'unknown', 'http_status' => null, 'detail' => 'no cause recorded', 'url' => '');
            if ($this->note_page_read_failure($post_id, $failure, 'sync-and-scrape')) {
                $this->enqueue_seo_scrape(array($post_id));
            }

            return new WP_REST_Response(array(
                'synced'    => true,
                'scraped'   => false,
                'code'      => 'scrape_failed',
                'reason'    => 'scrape_failed',
                'page_read' => array_merge(array(
                    'cause'       => $failure['cause'],
                    'http_status' => $failure['http_status'],
                    'detail'      => $failure['detail'],
                ), isset($failure['maintenance']) ? array('maintenance' => $failure['maintenance']) : array(),
                    isset($failure['redirect']) ? array('redirect' => $failure['redirect']) : array()),
            ), 200);
        }
        if (!$is_draft) {
            $this->clear_page_read_failures(array($post_id));
        }

        // ── Step 3: push scraped SEO data to Supabase (seo_only mode) ────────
        $secret_hash = hash('sha256', $connector_secret);

        $response = wp_remote_post(
            trailingslashit(WP2AI_API_BASE_URL) . 'upsert_wp_posts',
            array(
                'timeout'  => 10,
                'blocking' => true,
                'headers'  => array('Content-Type' => 'application/json'),
                'body'     => wp_json_encode(array(
                    'connector_id'          => $connector_id,
                    'connector_secret_hash' => $secret_hash,
                    'seo_only'              => true,
                    'seo_data'              => array($seo_data),
                )),
            )
        );

        // Only a 2xx means the scraped values are stored. Otherwise the post is
        // left for the cron scrape queue to retry — a published one: a draft has
        // no page the scraper could fetch, and step 1 already stored its values.
        $failure = $this->api_response_failure($response);
        if (null !== $failure) {
            if (!$is_draft) {
                $this->enqueue_seo_scrape(array($post_id));
            }
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf(
                'wp2ai: sync-and-scrape seo_only push for post %d refused by upsert_wp_posts — %s. %s',
                $post_id,
                $this->describe_api_failure($failure),
                $is_draft ? 'Draft: its values were already stored by the sync.' : 'Queued for the cron SEO scrape.'
            ));

            return new WP_REST_Response(array(
                'synced'  => true,
                'scraped' => false,
                'code'    => 'seo_push_failed',
                'reason'  => 'seo_push_failed',
            ), 200);
        }

        // page_read on a read made while a maintenance or coming-soon page was
        // active: { maintenance } only, no cause (the page was read).
        return new WP_REST_Response(array_merge(array(
            'synced'          => true,
            'scraped'         => true,
            'wp_post_id'      => $post_id,
            'seo_title'       => $seo_data['seo_title'],
            'seo_description' => $seo_data['seo_description'],
            'canonical'       => isset($seo_data['canonical']) ? $seo_data['canonical'] : null,
            'robots'          => isset($seo_data['robots']) ? $seo_data['robots'] : null,
        ), isset($seo_data['page_read']) ? array('page_read' => $seo_data['page_read']) : array()), 200);
    }
}

<?php
/**
 * Change tracking: posts changed in WordPress (post-processing queue, end-of-request pushes and their retries, change notifications) and templates rendered on other pages.
 *
 * Part of WP2AI_REST_API (includes/class-wp2ai-rest-api.php), which holds
 * the constants and the state this code uses.
 */

if (! defined('ABSPATH')) {
    exit;
}

trait WP2AI_Tracking_Module
{
    /**
     * Queues a post whose AIOSEO values were saved: AIOSEO stores them in its
     * own aioseo_posts table.
     *
     * @param int $post_id Post ID.
     * @return void
     */
    public function on_aioseo_insert_post($post_id)
    {
        $this->queue_post_processing($post_id, 'plugin_seo_meta');
    }

    /**
     * Marks a request to a wp2ai/v1 route as wp2ai's own work: nothing it
     * changes is queued from here (see $post_processing_suppressed).
     *
     * @param mixed           $response Response so far, returned unchanged.
     * @param array           $handler  Route handler.
     * @param WP_REST_Request $request  Request.
     * @return mixed
     */
    public function suppress_post_processing_for_own_routes($response, $handler, $request)
    {
        if ($request instanceof WP_REST_Request && 0 === strpos((string) $request->get_route(), '/' . self::NAMESPACE . '/')) {
            self::$post_processing_suppressed = true;
            // Each request reports only what it removed itself
            // (with_removed_elements()), even within a batch of requests.
            $this->removed_elements = array();
        }
        return $response;
    }

    /**
     * Queues a post changed in WordPress for wp2ai's post-processing queue
     * (enqueue_post_processing), sent once for the request on 'shutdown'.
     *
     * Only posts and pages, in any status but auto-drafts and revisions —
     * the trash included, so that wp2ai replicates the status; never during
     * an autosave, nor during wp2ai's own work. Called from save, term and
     * meta hooks: it never throws into them.
     *
     * @param int    $post_id Post ID.
     * @param string $reason  snake_case reason; one of POST_PROCESSING_LEADING_REASONS
     *                        takes over any other.
     * @return void
     */
    protected function queue_post_processing($post_id, $reason)
    {
        try {
            if (self::$post_processing_suppressed || (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE)) {
                return;
            }
            $post_id = (int) $post_id;
            if ($post_id <= 0 || (isset(self::$pending_processing[$post_id]) && !in_array($reason, self::POST_PROCESSING_LEADING_REASONS, true))) {
                return;
            }
            $post = get_post($post_id);
            if (!$this->is_post_processing_eligible($post)) {
                return;
            }
            if ('' === (string) WP2AI_Storage::get('connector_id') || '' === (string) WP2AI_Storage::get('connector_secret')) {
                return;
            }
            self::$pending_processing[$post_id] = $reason;
            $this->arm_post_shutdown_flush();
        } catch (\Throwable $e) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf('wp2ai: post %d not queued for wp2ai processing — %s: %s in %s:%d.', (int) $post_id, get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()));
        }
    }

    /**
     * Whether wp2ai is told about this post: a post or page, not a revision or
     * an autosave, in any status but auto-drafts.
     *
     * The trash used to be left out here, as on_after_delete_post() still
     * explains: up to 0.5.60 a trashed post was sent to notify_post_change as
     * 'deleted', which deletes it from wp_posts_index with its analyses, for
     * an action WordPress can undo. Sent to the post-processing queue instead,
     * a trashed post is only resynced — its status replicated, nothing
     * deleted — and never analysed (evaluate_content: skipped_trash, its last
     * analysis kept for a restore), while active_content_issues already
     * leaves trashed posts out. Left out, the trash kept the post active on
     * wp2ai, with its alerts.
     *
     * @param WP_Post|null $post Post.
     * @return bool
     */
    private function is_post_processing_eligible($post)
    {
        return $post instanceof WP_Post
            && in_array($post->post_type, self::synced_post_types(), true)
            && !in_array($post->post_status, array('auto-draft', 'inherit'), true);
    }

    /**
     * Queues a post ID for the end-of-request push and arms the flusher.
     *
     * @param int $post_id Post ID.
     *
     * @return void
     */
    protected function queue_post_push($post_id)
    {
        self::$pending_push_ids[(int) $post_id] = true;
        $this->arm_post_shutdown_flush();
    }

    /**
     * Registers flush_pending_post_pushes() on 'shutdown', once per request.
     *
     * @return void
     */
    private function arm_post_shutdown_flush()
    {
        if (self::$push_shutdown_hooked) {
            return;
        }

        self::$push_shutdown_hooked = true;

        // PHP_INT_MAX: this callback may close the connection (see the flusher), so
        // it must run after every other shutdown callback that still wants to write
        // to the response.
        add_action('shutdown', array($this, 'flush_pending_post_pushes'), PHP_INT_MAX);
    }

    /**
     * Pushes every post queued during this request to Supabase, once, on 'shutdown'.
     *
     * Replaces the previous notify_supabase_post_change() call in on_save_post. That
     * one only told Supabase "post N changed" and the content itself did not travel
     * until the next cron tick, so an edit took up to a full poll interval to become
     * visible. This sends the post content itself, immediately.
     *
     * Three constraints shape it:
     *
     *  - Blocking, with a short timeout (POST_PUSH_TIMEOUT). 'blocking' => false is
     *    what caused the PHP-FPM 503 incident fixed in 113bb09 and is never used here.
     *  - Deferred to 'shutdown', and preceded by finish_response_to_visitor() (PHP-FPM,
     *    LiteSpeed), so the editor gets its response before the push starts. Without
     *    it the user absorbs the wait — bounded by POST_PUSH_TIMEOUT, and accepted.
     *  - Debounced per post (POST_PUSH_DEBOUNCE_TTL), because a single Gutenberg edit
     *    fires save_post across several consecutive requests.
     *
     * @return void
     */
    public function flush_pending_post_pushes()
    {
        $pushed = array();
        if (!empty(self::$pending_push_ids)) {
            $pushed = $this->flush_pending_post_pushes_now();
        }

        // After the push, which tells it which posts wp2ai already holds fresh.
        $this->flush_pending_post_processing($pushed);
    }

    /**
     * Pushes the queued posts; the part of flush_pending_post_pushes() that
     * existed before the post-processing queue.
     *
     * @return int[] IDs of the posts upsert_wp_posts confirmed.
     */
    private function flush_pending_post_pushes_now()
    {
        $post_ids = array_keys(self::$pending_push_ids);
        self::$pending_push_ids = array();

        try {
            return $this->flush_post_pushes($post_ids);
        } catch (\Throwable $e) {
            $this->log_entry_point_failure('save_post push', $e);
            // The in-memory list is already empty: keep the posts for the
            // next poll's retry, as for a refused push, if that can be written.
            try {
                $this->keep_failed_post_pushes($post_ids);
            } catch (\Throwable $e2) {
                $this->log_entry_point_failure('save_post push retry list', $e2);
            }
        }
        return array();
    }

    /**
     * The work of flush_pending_post_pushes(), which guards it.
     *
     * Cron and shutdown entry point: everything it runs reads options and
     * other state through filters any plugin can hook. A throw that nothing
     * below turned into an error is logged here, never left uncaught.
     *
     * @param int[] $post_ids Posts saved during this request.
     * @return int[] IDs of the posts upsert_wp_posts confirmed.
     */
    private function flush_post_pushes(array $post_ids)
    {
        $connector_id     = (string) WP2AI_Storage::get('connector_id');
        $connector_secret = (string) WP2AI_Storage::get('connector_secret');

        if (empty($connector_id) || empty($connector_secret)) {
            return array();
        }

        $posts = array();

        foreach ($post_ids as $post_id) {
            $transient = 'wp2ai_pushed_' . $post_id;

            if (get_transient($transient)) {
                continue;
            }

            // Re-read the post: the request may have changed its status after
            // on_save_post ran, and this push only sends published content. The
            // full sync indexes the other statuses too.
            $post = get_post($post_id);

            if (! $post || 'publish' !== $post->post_status) {
                continue;
            }

            // Set before the push, not after: two requests racing on the same post
            // must not both send it, and a failed push is picked up by the next full
            // sync anyway.
            set_transient($transient, 1, self::POST_PUSH_DEBOUNCE_TTL);

            $posts[] = $post;
        }

        if (empty($posts)) {
            return array();
        }

        // Hand the response back to the browser before the blocking call, when the
        // server API allows it (PHP-FPM, LiteSpeed). Under mod_php it cannot, and
        // the push simply happens before the request ends.
        $this->finish_response_to_visitor();

        // One attempt, with the short timeout, as always: under mod_php the
        // visitor's response waits for this push. A push that fails in
        // transport is not split here; the retry queue, which runs in the
        // background (retry_failed_post_pushes()), splits it.
        $result = $this->push_posts($posts, $connector_id, $connector_secret, 'post', self::POST_PUSH_TIMEOUT);

        if (is_wp_error($result)) {
            // Only the posts wp2ai did not confirm: those of a chunk that
            // passed before the failing one are not sent again.
            $sent = array_map('intval', array_keys($this->push_sent_ids));
            $kept = array_values(array_diff(array_map('intval', wp_list_pluck($posts, 'ID')), $sent));
            $data = $result->get_error_data();
            // Records why a push that fails silently by design actually failed,
            // and keeps the posts for retry_failed_post_pushes(): the in-memory
            // list above is already empty, and the next full sync may be far.
            // A transport failure is described with the same facts trigger-sync
            // answers (transport_failure_facts()), identifiers and numbers only.
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic, not debug code; see the comment above.
            error_log(sprintf(
                'wp2ai: save_post push failed for post IDs %s — %s%s. Kept for a retry by the next poll.',
                implode(', ', $kept),
                $result->get_error_message(),
                is_array($data) && isset($data['transport_code'])
                    ? sprintf(
                        ' (transport %s, errno %s, %d bytes, %d posts, uploaded %s, %d ms of %d s, started at %d ms, plugins hooked on HTTP: %s)',
                        $data['transport_code'],
                        null === $data['transport_errno'] ? '-' : (int) $data['transport_errno'],
                        (int) $data['failed_chunk_bytes'],
                        (int) $data['failed_chunk_posts'],
                        null === $data['failed_upload_bytes'] ? '-' : (int) $data['failed_upload_bytes'],
                        (int) $data['failed_elapsed_ms'],
                        (int) $data['failed_timeout_s'],
                        (int) $data['failed_started_ms'],
                        empty($data['http_hook_plugins']) ? 'none' : implode(', ', (array) $data['http_hook_plugins'])
                    )
                    : ''
            ));
            $this->keep_failed_post_pushes($kept);
            return array_values(array_diff($sent, array_map('intval', array_keys($this->unsent_posts))));
        }

        // A post left out of the batch (unreadable content) was not sent.
        return array_values(array_diff(array_map('intval', wp_list_pluck($posts, 'ID')), array_map('intval', array_keys($this->unsent_posts))));
    }

    /**
     * Sends the posts changed in WordPress during this request to wp2ai's
     * post-processing queue (enqueue_post_processing), in deferred mode.
     *
     * needs_resync is false only for a post the push above just delivered to
     * upsert_wp_posts: wp2ai already holds its current content, and a resync
     * would fetch it a second time. Any other post — a draft, a post the
     * debounce kept from being pushed again, a refused push — asks for one.
     * On wp2ai's side a later request for the same post only moves its due
     * time, and a resync once asked for stays asked for, so several saves in a
     * row end up in one processing, with a resync if any of them needed it.
     *
     * Nothing is lost on the way. The posts are first written to the local
     * queue (POST_PROCESSING_QUEUE_OPTION), one entry per post, and an entry
     * leaves it only once enqueue_post_processing confirmed it with a 2xx,
     * whichever run sends it: this request, the one-shot
     * POST_PROCESSING_FLUSH_HOOK event, or the 5-min poll. Where the response
     * can be handed back first (finish_response_to_visitor(): PHP-FPM,
     * LiteSpeed), this request sends its posts at once, blocking, within
     * POST_PROCESSING_BUDGET; what the budget does not reach stays queued.
     * Otherwise (mod_php, CGI) the visitor is still waiting on this request:
     * nothing is sent from here, and the one-shot event sends the queue from a
     * request of its own, with its answers read. No call is ever made whose
     * answer is not read.
     *
     * @param int[] $pushed IDs upsert_wp_posts just confirmed in this request.
     * @return void
     */
    private function flush_pending_post_processing(array $pushed)
    {
        if (empty(self::$pending_processing)) {
            return;
        }

        $changed = self::$pending_processing;
        self::$pending_processing = array();

        try {
            $connector_id     = (string) WP2AI_Storage::get('connector_id');
            $connector_secret = (string) WP2AI_Storage::get('connector_secret');
            if ('' === $connector_id || '' === $connector_secret) {
                return;
            }

            $this->queue_post_processing_requests($changed, $pushed);

            if ($this->finish_response_to_visitor()) {
                $this->send_queued_post_processing(
                    $connector_id,
                    $connector_secret,
                    array_keys($changed),
                    microtime(true) + self::POST_PROCESSING_BUDGET,
                    self::POST_PROCESSING_TIMEOUT
                );
            } elseif (!wp_next_scheduled(self::POST_PROCESSING_FLUSH_HOOK)) {
                wp_schedule_single_event(time(), self::POST_PROCESSING_FLUSH_HOOK);
            }
        } catch (\Throwable $e) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf('wp2ai: posts %s: queueing for wp2ai processing stopped — %s: %s in %s:%d. Those already in the local queue are sent by the next poll; the others are not queued.', implode(', ', array_keys($changed)), get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()));
        }
    }

    /**
     * Writes the posts changed during this request to the local queue, merged
     * with what it already holds for them: one entry per post, so a post saved
     * twice before its request went through is sent once. A merged entry
     * keeps the latest of POST_PROCESSING_LEADING_REASONS over any other
     * reason, and a resync once asked for,
     * and starts afresh (attempts 0, new request_id): it now stands for the
     * latest change, which wp2ai has to process whatever happened to the
     * earlier one.
     *
     * A post the full queue cannot take (POST_PROCESSING_QUEUE_MAX) is given
     * up at once and reported (local_queue_full).
     *
     * @param array<int, string> $changed Post ID => reason.
     * @param int[]              $pushed  IDs upsert_wp_posts just confirmed.
     * @return void
     */
    private function queue_post_processing_requests(array $changed, array $pushed)
    {
        $queue = $this->read_post_processing_queue();
        $items = $queue['items'];
        foreach ($changed as $post_id => $reason) {
            $post_id = (int) $post_id;
            $resync  = !in_array($post_id, array_map('intval', $pushed), true);
            if (isset($items[$post_id])) {
                $old = $items[$post_id];
                $items[$post_id] = array(
                    'reason'       => in_array($reason, self::POST_PROCESSING_LEADING_REASONS, true) ? $reason : $old['reason'],
                    'needs_resync' => $old['needs_resync'] || $resync,
                    'attempts'     => 0,
                    'queued_at'    => $old['queued_at'],
                    'request_id'   => wp_generate_uuid4(),
                    'last_error'   => $old['last_error'],
                );
                continue;
            }
            $item = array(
                'reason'       => (string) $reason,
                'needs_resync' => $resync,
                'attempts'     => 0,
                'queued_at'    => time(),
                'request_id'   => wp_generate_uuid4(),
                'last_error'   => null,
            );
            if (count($items) >= self::POST_PROCESSING_QUEUE_MAX) {
                $this->record_post_processing_abandon($post_id, $item, 'local_queue_full');
                continue;
            }
            $items[$post_id] = $item;
        }
        $this->save_post_processing_queue($items, $queue['next_at']);
    }

    /**
     * Reads the local queue, whatever the option holds: anything that is not
     * a well-formed entry is left out and logged, never thrown, so a corrupted
     * option costs at most the entries it no longer describes.
     *
     * @return array{items: array<int, array>, next_at: int}
     */
    private function read_post_processing_queue()
    {
        $raw = $this->read_connection_queue(self::POST_PROCESSING_QUEUE_OPTION);
        if (!is_array($raw) || (isset($raw['items']) && !is_array($raw['items']))) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf('wp2ai: the local post-processing queue was unreadable (%s) and is started afresh.', is_array($raw) ? 'items of type ' . gettype($raw['items']) : gettype($raw)));
            return array('items' => array(), 'next_at' => 0);
        }

        $items   = array();
        $invalid = 0;
        foreach (isset($raw['items']) ? $raw['items'] : array() as $post_id => $item) {
            if ((int) $post_id <= 0 || !is_array($item)) {
                $invalid++;
                continue;
            }
            $reason    = isset($item['reason']) && is_string($item['reason']) && preg_match('/^[a-z][a-z0-9_]{0,39}$/', $item['reason']) ? $item['reason'] : 'plugin_edit';
            $requestid = isset($item['request_id']) && is_string($item['request_id']) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $item['request_id']) ? $item['request_id'] : wp_generate_uuid4();
            $items[(int) $post_id] = array(
                'reason'       => $reason,
                'needs_resync' => !isset($item['needs_resync']) || (bool) $item['needs_resync'],
                'attempts'     => isset($item['attempts']) ? max(0, (int) $item['attempts']) : 0,
                'queued_at'    => isset($item['queued_at']) ? (int) $item['queued_at'] : time(),
                'request_id'   => $requestid,
                'last_error'   => isset($item['last_error']) && is_array($item['last_error']) ? $item['last_error'] : null,
            );
        }
        if ($invalid > 0) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf('wp2ai: %d unreadable entries left out of the local post-processing queue.', $invalid));
        }
        if (count($items) > self::POST_PROCESSING_QUEUE_MAX) {
            // Only an option written by something else can get here.
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf('wp2ai: the local post-processing queue held %d entries, cut to %d.', count($items), self::POST_PROCESSING_QUEUE_MAX));
            $items = array_slice($items, 0, self::POST_PROCESSING_QUEUE_MAX, true);
        }

        return array(
            'items'   => $items,
            'next_at' => isset($raw['next_at']) && is_numeric($raw['next_at']) ? (int) $raw['next_at'] : 0,
        );
    }

    /**
     * Writes the local queue, or deletes the option once it is empty.
     *
     * @param array $items   Post ID => entry.
     * @param int   $next_at Unix time before which nothing is sent.
     * @return void
     */
    private function save_post_processing_queue(array $items, $next_at)
    {
        if (empty($items)) {
            delete_option(self::POST_PROCESSING_QUEUE_OPTION);
            return;
        }
        $this->write_connection_queue(self::POST_PROCESSING_QUEUE_OPTION, array('items' => $items, 'next_at' => (int) $next_at));
    }

    /**
     * Sends entries of the local queue to enqueue_post_processing, blocking,
     * one by one, up to 25 per run, while $deadline leaves a full second for
     * the next call (WordPress never waits less on a blocking call). What the
     * deadline does not reach stays queued for a later run.
     *
     * An entry leaves the queue on a 2xx only, or when its post can no longer
     * be processed (deleted for good: after_delete_post tells wp2ai). The first
     * failure stops the run — the server is down or refusing, the rest would
     * fail too —, counts one attempt for that entry, is logged, and holds the
     * queue back for api_retry_delay(). After POST_PROCESSING_MAX_ATTEMPTS
     * the entry is given up and reported (record_post_processing_abandon()).
     * Nothing is sent while the queue is held back.
     *
     * request_id stays the same across the retries of one entry, so wp2ai can
     * tell a retry from a new change (it ignores the field until it uses it).
     *
     * The outcome is merged into the queue as read again after the calls: a
     * change queued meanwhile by another request is kept, and an entry it
     * replaced (another request_id) is left alone.
     *
     * @param string     $connector_id     Connector UUID.
     * @param string     $connector_secret Plain connector secret.
     * @param int[]|null $only             Post IDs to send, or null for the whole queue.
     * @param float      $deadline         microtime(true) after which no call ends.
     * @param int        $timeout          Longest timeout of one call, in seconds.
     * @return void
     */
    private function send_queued_post_processing($connector_id, $connector_secret, $only, $deadline, $timeout)
    {
        $queue = $this->read_post_processing_queue();
        if (empty($queue['items']) || ($queue['next_at'] > 0 && time() < $queue['next_at'])) {
            return;
        }

        $ids = array_keys($queue['items']);
        if (null !== $only) {
            $ids = array_values(array_intersect($ids, array_map('intval', $only)));
        }

        $secret_hash = hash('sha256', $connector_secret);
        $done        = array(); // post ID => request_id: confirmed, or nothing left to process
        $failed      = null;    // post ID, entry: the failure that stopped the run
        foreach (array_slice($ids, 0, 25) as $post_id) {
            $item = $queue['items'][$post_id];
            if (!$this->is_post_processing_eligible(get_post($post_id))) {
                $done[$post_id] = $item['request_id'];
                continue;
            }
            $remaining = $deadline - microtime(true);
            if ($remaining < 1) {
                break;
            }
            try {
                $response = wp_remote_post(
                    trailingslashit(WP2AI_API_BASE_URL) . 'enqueue_post_processing',
                    array(
                        'timeout'  => min($timeout, $remaining),
                        'blocking' => true,
                        'headers'  => array('Content-Type' => 'application/json'),
                        'body'     => wp_json_encode(array(
                            'connector_id'          => $connector_id,
                            'connector_secret_hash' => $secret_hash,
                            'wp_post_id'            => (int) $post_id,
                            'mode'                  => 'deferred',
                            'needs_resync'          => $item['needs_resync'],
                            'reason'                => $item['reason'],
                            'request_id'            => $item['request_id'],
                        )),
                    )
                );
            } catch (\Throwable $e) {
                $response = new WP_Error('http_request_failed', sprintf('The HTTP request to enqueue_post_processing threw %s: %s', get_class($e), $e->getMessage()));
            }

            $failure = $this->api_response_failure($response);
            if (null === $failure) {
                $done[$post_id] = $item['request_id'];
                continue;
            }
            $item['attempts']  += 1;
            $item['last_error'] = array(
                'http_status' => $failure['status'] > 0 ? $failure['status'] : null,
                'code'        => '' !== $failure['code'] ? $failure['code'] : null,
                'message'     => '' !== $failure['message'] ? substr($failure['message'], 0, 300) : null,
            );
            $failed = array($post_id, $item, $this->describe_api_failure($failure));
            break;
        }

        // Merged into the queue as it is now.
        $queue   = $this->read_post_processing_queue();
        $items   = $queue['items'];
        $next_at = 0;
        foreach ($done as $post_id => $request_id) {
            if (isset($items[$post_id]) && $items[$post_id]['request_id'] === $request_id) {
                unset($items[$post_id]);
            }
        }
        if (null !== $failed) {
            list($post_id, $item, $why) = $failed;
            if (isset($items[$post_id]) && $items[$post_id]['request_id'] === $item['request_id']) {
                if ($item['attempts'] >= self::POST_PROCESSING_MAX_ATTEMPTS) {
                    unset($items[$post_id]);
                    $this->record_post_processing_abandon($post_id, $item, 'enqueue_failed');
                    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
                    error_log(sprintf('wp2ai: post %d not queued for wp2ai processing — %s. Refused %d times: given up, reported to wp2ai.', (int) $post_id, $why, $item['attempts']));
                } else {
                    $items[$post_id] = $item;
                    $delay   = $this->api_retry_delay($item['attempts']);
                    $next_at = time() + $delay;
                    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
                    error_log(sprintf('wp2ai: post %d not queued for wp2ai processing — %s. Kept, attempt %d of %d, next try in %ds.', (int) $post_id, $why, $item['attempts'], self::POST_PROCESSING_MAX_ATTEMPTS, $delay));
                }
            }
        }
        $this->save_post_processing_queue($items, $next_at);
    }

    /**
     * Keeps a given-up request for flush_post_processing_abandons(), which
     * reports it to wp2ai. Bounded: past POST_PROCESSING_ABANDONS_MAX the
     * oldest report is dropped and counted.
     *
     * @param int    $post_id Post ID.
     * @param array  $item    Its queue entry.
     * @param string $cause   'enqueue_failed' | 'local_queue_full'.
     * @return void
     */
    private function record_post_processing_abandon($post_id, array $item, $cause)
    {
        $state   = $this->read_post_processing_abandons();
        $reports = $state['reports'];
        $reports[] = array(
            'wp_post_id'   => (int) $post_id,
            'request_id'   => (string) $item['request_id'],
            'reason'       => (string) $item['reason'],
            'needs_resync' => (bool) $item['needs_resync'],
            'cause'        => (string) $cause,
            'attempts'     => (int) $item['attempts'],
            'queued_at'    => gmdate('Y-m-d\TH:i:s\Z', (int) $item['queued_at']),
            'abandoned_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'last_error'   => $item['last_error'],
        );
        $dropped = $state['dropped'];
        while (count($reports) > self::POST_PROCESSING_ABANDONS_MAX) {
            array_shift($reports);
            $dropped++;
        }
        $this->write_connection_queue(self::POST_PROCESSING_ABANDONS_OPTION, array('reports' => $reports, 'dropped' => $dropped, 'next_at' => $state['next_at']));
        if ('local_queue_full' === $cause) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf('wp2ai: post %d not queued for wp2ai processing — the local queue already holds %d posts. Given up, reported to wp2ai.', (int) $post_id, self::POST_PROCESSING_QUEUE_MAX));
        }
    }

    /**
     * Reads the given-up requests not yet reported, whatever the option holds.
     *
     * @return array{reports: array, dropped: int, next_at: int}
     */
    private function read_post_processing_abandons()
    {
        $raw = $this->read_connection_queue(self::POST_PROCESSING_ABANDONS_OPTION);
        if (!is_array($raw) || (isset($raw['reports']) && !is_array($raw['reports']))) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log('wp2ai: the given-up post-processing requests waiting to be reported were unreadable and are started afresh.');
            return array('reports' => array(), 'dropped' => 0, 'next_at' => 0);
        }
        $reports = array_values(array_filter(isset($raw['reports']) ? $raw['reports'] : array(), function ($r) {
            return is_array($r) && isset($r['wp_post_id']) && (int) $r['wp_post_id'] > 0;
        }));
        return array(
            'reports' => array_slice($reports, -self::POST_PROCESSING_ABANDONS_MAX),
            'dropped' => isset($raw['dropped']) ? max(0, (int) $raw['dropped']) : 0,
            'next_at' => isset($raw['next_at']) && is_numeric($raw['next_at']) ? (int) $raw['next_at'] : 0,
        );
    }

    /**
     * Reports the given-up requests to wp2ai (report_post_processing_abandons),
     * all at once, once per poll at most.
     *
     * Delivered (2xx): forgotten. A 400 means wp2ai will never take them as
     * they are: dropped, logged. Anything else — 404 while the endpoint is not
     * deployed yet, 401, 5xx, transport — keeps them, bounded by
     * POST_PROCESSING_ABANDONS_MAX, and waits API_RETRY_MAX_DELAY (1 h).
     *
     * @param string $connector_id     Connector UUID.
     * @param string $connector_secret Plain connector secret.
     * @return void
     */
    private function flush_post_processing_abandons($connector_id, $connector_secret)
    {
        $state = $this->read_post_processing_abandons();
        if ((empty($state['reports']) && 0 === $state['dropped']) || ($state['next_at'] > 0 && time() < $state['next_at'])) {
            return;
        }

        try {
            $response = wp_remote_post(
                trailingslashit(WP2AI_API_BASE_URL) . 'report_post_processing_abandons',
                array(
                    'timeout'  => self::POST_PROCESSING_CRON_TIMEOUT,
                    'blocking' => true,
                    'headers'  => array('Content-Type' => 'application/json'),
                    'body'     => wp_json_encode(array(
                        'connector_id'          => $connector_id,
                        'connector_secret_hash' => hash('sha256', $connector_secret),
                        'plugin_version'        => WP2AI_CONNECTOR_VERSION,
                        'abandons'              => $state['reports'],
                        'dropped_count'         => $state['dropped'],
                    )),
                )
            );
        } catch (\Throwable $e) {
            $response = new WP_Error('http_request_failed', sprintf('The HTTP request to report_post_processing_abandons threw %s: %s', get_class($e), $e->getMessage()));
        }

        $failure = $this->api_response_failure($response);
        if (null === $failure || 400 === $failure['status']) {
            delete_option(self::POST_PROCESSING_ABANDONS_OPTION);
            if (null !== $failure) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
                error_log(sprintf('wp2ai: %d given-up post-processing requests refused by wp2ai as invalid — %s. Dropped.', count($state['reports']), $this->describe_api_failure($failure)));
            }
            return;
        }
        $this->write_connection_queue(self::POST_PROCESSING_ABANDONS_OPTION, array(
            'reports' => $state['reports'],
            'dropped' => $state['dropped'],
            'next_at' => time() + self::API_RETRY_MAX_DELAY,
        ));
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
        error_log(sprintf(
            'wp2ai: %d given-up post-processing requests not reported to wp2ai — %s%s. Kept, next try in %ds.',
            count($state['reports']),
            $this->describe_api_failure($failure),
            404 === $failure['status'] ? ' (report_post_processing_abandons not available on wp2ai yet)' : '',
            self::API_RETRY_MAX_DELAY
        ));
    }

    /**
     * POST_PROCESSING_FLUSH_HOOK and the 5-min poll: sends the local queue,
     * then reports what was given up. Cron entry point: never throws.
     *
     * @return void
     */
    public function run_post_processing_flush()
    {
        try {
            $connector_id     = (string) WP2AI_Storage::get('connector_id');
            $connector_secret = (string) WP2AI_Storage::get('connector_secret');
            if ('' === $connector_id || '' === $connector_secret) {
                return;
            }
            $this->send_queued_post_processing(
                $connector_id,
                $connector_secret,
                null,
                microtime(true) + self::POST_PROCESSING_CRON_BUDGET,
                self::POST_PROCESSING_CRON_TIMEOUT
            );
        } catch (\Throwable $e) {
            $this->log_entry_point_failure('post-processing queue', $e);
        }
        try {
            $connector_id     = (string) WP2AI_Storage::get('connector_id');
            $connector_secret = (string) WP2AI_Storage::get('connector_secret');
            if ('' !== $connector_id && '' !== $connector_secret) {
                $this->flush_post_processing_abandons($connector_id, $connector_secret);
            }
        } catch (\Throwable $e) {
            $this->log_entry_point_failure('post-processing abandon reports', $e);
        }
    }

    /**
     * A template deleted for good, read while its meta still exists.
     *
     * @param int     $post_id Post ID.
     * @param WP_Post $post    Post (WordPress 5.5+), or null.
     * @return void
     */
    public function on_template_delete($post_id, $post = null)
    {
        if (!is_object($post)) {
            $post = get_post($post_id);
        }
        if (!is_object($post) || !isset($post->post_type) || !isset(self::TEMPLATE_POST_TYPES[$post->post_type])) {
            return;
        }
        $this->record_template_post_change($post, 'deleted');
        // wp_delete_post() then deletes its meta, one deleted_post_meta each:
        // part of the deletion, not changes of their own.
        self::$template_deleting[(int) $post->ID] = true;
    }

    /**
     * A meta of TEMPLATE_META_KEYS changed: counts only on a template.
     *
     * @param int    $post_id  Post ID.
     * @param string $meta_key Meta key, one of TEMPLATE_META_KEYS.
     * @return void
     */
    protected function on_template_meta_change($post_id, $meta_key)
    {
        if (isset(self::$template_deleting[(int) $post_id])) {
            return;
        }
        try {
            $post = get_post((int) $post_id);
            if (!is_object($post) || !isset(self::TEMPLATE_POST_TYPES[$post->post_type])) {
                return;
            }
        } catch (\Throwable $e) {
            $this->log_template_change_failure(sprintf('meta %s of post %d', $meta_key, (int) $post_id), $e);
            return;
        }
        $this->record_template_post_change($post, self::TEMPLATE_META_KEYS[$meta_key]);
    }

    /**
     * switch_theme: the active theme changed.
     *
     * @param string        $new_name  New theme name.
     * @param WP_Theme|null $new_theme New theme.
     * @param WP_Theme|null $old_theme Previous theme.
     * @return void
     */
    public function on_theme_switch($new_name, $new_theme = null, $old_theme = null)
    {
        $stylesheet = function ($theme) {
            return is_object($theme) && method_exists($theme, 'get_stylesheet') ? (string) $theme->get_stylesheet() : null;
        };
        $template = function ($theme) {
            return is_object($theme) && method_exists($theme, 'get_template') ? (string) $theme->get_template() : null;
        };
        try {
            $details = array(
                'previous_stylesheet' => $stylesheet($old_theme),
                'previous_template'   => $template($old_theme),
                'stylesheet'          => $stylesheet($new_theme),
                'template'            => $template($new_theme),
            );
        } catch (\Throwable $e) {
            $this->log_template_change_failure('theme switch details', $e);
            $details = null;
        }
        $this->record_template_change(array(
            'key'         => 'theme:active',
            'source'      => 'theme',
            'object'      => 'theme',
            'object_type' => 'theme',
            'slug'        => is_array($details) ? $details['stylesheet'] : null,
            'action'      => 'switched',
            'details'     => $details,
        ));
    }

    /**
     * upgrader_process_complete: themes updated or installed, their template
     * files replaced. Each theme is reported with whether it is the active
     * theme or its parent; plugin and core upgrades are not template changes.
     *
     * @param object $upgrader   Upgrader.
     * @param array  $hook_extra type, action, themes (bulk) or theme.
     * @return void
     */
    public function on_theme_upgrade($upgrader, $hook_extra = array())
    {
        if (!is_array($hook_extra) || !isset($hook_extra['type']) || 'theme' !== $hook_extra['type']) {
            return;
        }
        $slugs = array();
        if (!empty($hook_extra['themes']) && is_array($hook_extra['themes'])) {
            $slugs = $hook_extra['themes'];
        } elseif (!empty($hook_extra['theme'])) {
            $slugs = array($hook_extra['theme']);
        }
        try {
            $active = array((string) get_stylesheet(), (string) get_template());
        } catch (\Throwable $e) {
            $this->log_template_change_failure('active theme read', $e);
            $active = null;
        }
        foreach ($slugs as $slug) {
            $slug = (string) $slug;
            $this->record_template_change(array(
                'key'         => 'theme:files:' . $slug,
                'source'      => 'theme',
                'object'      => 'theme',
                'object_type' => 'theme',
                'slug'        => $slug,
                'action'      => isset($hook_extra['action']) && is_string($hook_extra['action']) ? $hook_extra['action'] : 'update',
                'details'     => array('active' => null === $active ? null : in_array($slug, $active, true)),
            ));
        }
    }

    /**
     * customize_save_after: Customizer settings published (header and
     * footer layouts, menus, widgets of classic themes).
     *
     * @return void
     */
    public function on_customizer_save()
    {
        $this->record_template_change(array(
            'key'         => 'customizer',
            'source'      => 'theme',
            'object'      => 'customizer',
            'object_type' => 'customizer',
            'action'      => 'updated',
        ));
    }

    /**
     * wp_update_nav_menu / wp_delete_nav_menu: a classic menu saved or deleted.
     *
     * @param int $menu_id Menu term ID.
     * @return void
     */
    public function on_nav_menu_change($menu_id)
    {
        $this->record_template_change(array(
            'key'         => 'menu:' . (int) $menu_id,
            'source'      => 'wordpress',
            'object'      => 'menu',
            'object_type' => 'nav_menu',
            'object_id'   => (int) $menu_id,
            'action'      => doing_action('wp_delete_nav_menu') ? 'deleted' : 'updated',
        ));
    }

    /**
     * A template post changed: its identity and, read now while it exists,
     * its template type and display conditions as stored. A value that cannot
     * be read is sent null, never guessed.
     *
     * @param WP_Post $post   Template post.
     * @param string  $action created | updated | trashed | deleted | conditions_changed.
     * @return void
     */
    protected function record_template_post_change($post, $action)
    {
        $type = (string) $post->post_type;
        $template_type = null;
        $conditions    = null;
        try {
            switch ($type) {
                case 'elementor_library':
                    $template_type = (string) get_post_meta($post->ID, '_elementor_template_type', true);
                    $conditions    = get_post_meta($post->ID, '_elementor_conditions', true);
                    break;
                case 'bricks_template':
                    $template_type = (string) get_post_meta($post->ID, '_bricks_template_type', true);
                    $settings      = get_post_meta($post->ID, '_bricks_template_settings', true);
                    $conditions    = is_array($settings) && isset($settings['templateConditions']) ? $settings['templateConditions'] : null;
                    break;
                case 'wp_template':
                    // Its slug is its place in the template hierarchy (single, page, archive-product…).
                    $template_type = (string) $post->post_name;
                    break;
                case 'wp_template_part':
                    $areas = function_exists('get_the_terms') ? get_the_terms($post->ID, 'wp_template_part_area') : null;
                    $template_type = is_array($areas) && isset($areas[0]->name) ? (string) $areas[0]->name : null;
                    break;
            }
        } catch (\Throwable $e) {
            $this->log_template_change_failure(sprintf('details of %s %d', $type, (int) $post->ID), $e);
        }
        if ('' === $template_type) {
            $template_type = null;
        }
        if (null !== $conditions && (!is_array($conditions) || strlen((string) wp_json_encode($conditions)) > self::TEMPLATE_CONDITIONS_MAX_BYTES)) {
            $conditions = null;
        }
        $this->record_template_change(array(
            'key'           => 'post:' . (int) $post->ID,
            'source'        => self::TEMPLATE_POST_TYPES[$type],
            'object'        => 'post',
            'object_type'   => $type,
            'object_id'     => (int) $post->ID,
            'slug'          => (string) $post->post_name,
            'status'        => (string) $post->post_status,
            'template_type' => $template_type,
            'conditions'    => $conditions,
            'action'        => (string) $action,
        ));
    }

    /**
     * Keeps a template change in the local queue (TEMPLATE_CHANGES_OPTION),
     * merged with what it already holds for the same thing: a burst of saves
     * is one entry, its actions listed once each, counted, with the time of
     * its first and last change. The entry is sent once it has stayed
     * unchanged for TEMPLATE_CHANGE_QUIET seconds, by the one-shot
     * TEMPLATE_FLUSH_HOOK event scheduled for then, or by the 5-min poll.
     *
     * Only while the site is connected. Never throws: called from save,
     * meta, option and theme hooks.
     *
     * @param array $change key, source, object, object_type, action, and
     *                      optionally object_id, slug, status, template_type,
     *                      conditions, details.
     * @return void
     */
    protected function record_template_change(array $change)
    {
        try {
            if ('' === (string) WP2AI_Storage::get('connector_id') || '' === (string) WP2AI_Storage::get('connector_secret')) {
                return;
            }
            $now   = time();
            $state = $this->read_template_changes();
            $items = $state['items'];
            $key   = (string) $change['key'];
            $fresh = array(
                'source'        => (string) $change['source'],
                'object'        => (string) $change['object'],
                'object_type'   => (string) $change['object_type'],
                'object_id'     => isset($change['object_id']) ? (int) $change['object_id'] : null,
                'slug'          => isset($change['slug']) ? (string) $change['slug'] : null,
                'status'        => isset($change['status']) ? (string) $change['status'] : null,
                'template_type' => isset($change['template_type']) ? (string) $change['template_type'] : null,
                'conditions'    => isset($change['conditions']) && is_array($change['conditions']) ? $change['conditions'] : null,
                'details'       => isset($change['details']) && is_array($change['details']) ? $change['details'] : null,
            );
            if (isset($items[$key])) {
                $item = array_merge($items[$key], $fresh);
                if (!in_array($change['action'], $item['actions'], true)) {
                    $item['actions'][] = (string) $change['action'];
                }
                $item['change_count']    += 1;
                $item['last_changed_at']  = $now;
                $item['rev']             += 1;
                $items[$key] = $item;
            } elseif (count($items) >= self::TEMPLATE_CHANGES_MAX) {
                $state['overflow'] = array(
                    'count'            => (int) $state['overflow']['count'] + 1,
                    'first_changed_at' => $state['overflow']['count'] > 0 ? (int) $state['overflow']['first_changed_at'] : $now,
                    'last_changed_at'  => $now,
                );
            } else {
                $items[$key] = array_merge($fresh, array(
                    'actions'          => array((string) $change['action']),
                    'change_count'     => 1,
                    'first_changed_at' => $now,
                    'last_changed_at'  => $now,
                    'change_id'        => wp_generate_uuid4(),
                    'rev'              => 1,
                ));
            }
            $state['items'] = $items;
            $this->save_template_changes($state);

            if (!wp_next_scheduled(self::TEMPLATE_FLUSH_HOOK)) {
                wp_schedule_single_event($now + self::TEMPLATE_CHANGE_QUIET + 1, self::TEMPLATE_FLUSH_HOOK);
            }
        } catch (\Throwable $e) {
            $this->log_template_change_failure('change ' . (isset($change['key']) ? (string) $change['key'] : '?'), $e);
        }
    }

    /**
     * Reads the template change queue, whatever the option holds: malformed
     * entries are left out and logged, never thrown on.
     *
     * @return array{items: array, overflow: array, attempts: int, next_at: int}
     */
    private function read_template_changes()
    {
        $empty_overflow = array('count' => 0, 'first_changed_at' => 0, 'last_changed_at' => 0);
        $raw = $this->read_connection_queue(self::TEMPLATE_CHANGES_OPTION);
        if (!is_array($raw) || (isset($raw['items']) && !is_array($raw['items']))) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log('wp2ai: the local queue of template changes was unreadable and is started afresh.');
            return array('items' => array(), 'overflow' => $empty_overflow, 'attempts' => 0, 'next_at' => 0);
        }
        $items   = array();
        $invalid = 0;
        foreach (isset($raw['items']) ? $raw['items'] : array() as $key => $item) {
            if (!is_string($key) || '' === $key || !is_array($item) || !isset($item['source'], $item['object'], $item['object_type'], $item['actions'], $item['change_id'])
                || !is_array($item['actions']) || !is_string($item['change_id'])) {
                $invalid++;
                continue;
            }
            $items[$key] = array(
                'source'           => (string) $item['source'],
                'object'           => (string) $item['object'],
                'object_type'      => (string) $item['object_type'],
                'object_id'        => isset($item['object_id']) ? (int) $item['object_id'] : null,
                'slug'             => isset($item['slug']) ? (string) $item['slug'] : null,
                'status'           => isset($item['status']) ? (string) $item['status'] : null,
                'template_type'    => isset($item['template_type']) ? (string) $item['template_type'] : null,
                'conditions'       => isset($item['conditions']) && is_array($item['conditions']) ? $item['conditions'] : null,
                'details'          => isset($item['details']) && is_array($item['details']) ? $item['details'] : null,
                'actions'          => array_values(array_unique(array_map('strval', $item['actions']))),
                'change_count'     => isset($item['change_count']) ? max(1, (int) $item['change_count']) : 1,
                'first_changed_at' => isset($item['first_changed_at']) ? (int) $item['first_changed_at'] : time(),
                'last_changed_at'  => isset($item['last_changed_at']) ? (int) $item['last_changed_at'] : time(),
                'change_id'        => $item['change_id'],
                'rev'              => isset($item['rev']) ? max(1, (int) $item['rev']) : 1,
            );
        }
        if ($invalid > 0) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf('wp2ai: %d unreadable entries left out of the local queue of template changes.', $invalid));
        }
        $overflow = isset($raw['overflow']) && is_array($raw['overflow']) ? array(
            'count'            => isset($raw['overflow']['count']) ? max(0, (int) $raw['overflow']['count']) : 0,
            'first_changed_at' => isset($raw['overflow']['first_changed_at']) ? (int) $raw['overflow']['first_changed_at'] : 0,
            'last_changed_at'  => isset($raw['overflow']['last_changed_at']) ? (int) $raw['overflow']['last_changed_at'] : 0,
        ) : $empty_overflow;
        if (count($items) > self::TEMPLATE_CHANGES_MAX) {
            $overflow['count'] += count($items) - self::TEMPLATE_CHANGES_MAX;
            $items = array_slice($items, 0, self::TEMPLATE_CHANGES_MAX, true);
        }
        return array(
            'items'    => $items,
            'overflow' => $overflow,
            'attempts' => isset($raw['attempts']) ? max(0, (int) $raw['attempts']) : 0,
            'next_at'  => isset($raw['next_at']) && is_numeric($raw['next_at']) ? (int) $raw['next_at'] : 0,
        );
    }

    /**
     * Writes the template change queue, or deletes the option once empty.
     *
     * @param array $state Return of read_template_changes(), changed.
     * @return void
     */
    private function save_template_changes(array $state)
    {
        if (empty($state['items']) && 0 === (int) $state['overflow']['count']) {
            delete_option(self::TEMPLATE_CHANGES_OPTION);
            return;
        }
        $this->write_connection_queue(self::TEMPLATE_CHANGES_OPTION, $state);
    }

    /**
     * TEMPLATE_FLUSH_HOOK and the 5-min poll: sends the quiet template
     * changes. Cron entry point: never throws.
     *
     * @return void
     */
    public function run_template_changes_flush()
    {
        try {
            $connector_id     = (string) WP2AI_Storage::get('connector_id');
            $connector_secret = (string) WP2AI_Storage::get('connector_secret');
            if ('' === $connector_id || '' === $connector_secret) {
                return;
            }
            $this->send_template_changes($connector_id, $connector_secret);
        } catch (\Throwable $e) {
            $this->log_entry_point_failure('template changes', $e);
        }
    }

    /**
     * Sends to report_template_changes, blocking, the changes quiet for
     * TEMPLATE_CHANGE_QUIET seconds, TEMPLATE_CHANGES_BATCH per request, the
     * overflow count with the first request. Changes still in a burst wait,
     * and the one-shot event is scheduled again for when they are quiet.
     *
     * Confirmed (2xx): each sent change leaves the queue, unless it changed
     * again meanwhile (rev): it then stays, with a new change_id, as the
     * change wp2ai has not heard of yet. A 400 means wp2ai will never take
     * them as they are: dropped, logged with what they were. Anything else —
     * 404 while wp2ai does not serve the endpoint yet, 401, 5xx, transport —
     * keeps them: the queue waits 1 h after a 404, api_retry_delay() after
     * anything else, and is bounded meanwhile (TEMPLATE_CHANGES_MAX, then
     * counted). Nothing is given up.
     *
     * @param string $connector_id     Connector UUID.
     * @param string $connector_secret Plain connector secret.
     * @return void
     */
    private function send_template_changes($connector_id, $connector_secret)
    {
        $state = $this->read_template_changes();
        if ((empty($state['items']) && 0 === $state['overflow']['count']) || ($state['next_at'] > 0 && time() < $state['next_at'])) {
            return;
        }

        $now   = time();
        $quiet = array();
        $wait  = 0;
        foreach ($state['items'] as $key => $item) {
            if ($now - $item['last_changed_at'] >= self::TEMPLATE_CHANGE_QUIET) {
                $quiet[$key] = $item;
            } else {
                $wait = max($wait, $item['last_changed_at'] + self::TEMPLATE_CHANGE_QUIET - $now);
            }
        }
        if ($wait > 0 && !wp_next_scheduled(self::TEMPLATE_FLUSH_HOOK)) {
            wp_schedule_single_event($now + $wait + 1, self::TEMPLATE_FLUSH_HOOK);
        }
        $overflow = $state['overflow'];
        if (empty($quiet) && 0 === $overflow['count']) {
            return;
        }

        $iso = function ($t) {
            return gmdate('Y-m-d\TH:i:s\Z', (int) $t);
        };
        $batches = array_chunk($quiet, self::TEMPLATE_CHANGES_BATCH, true);
        if (empty($batches)) {
            $batches = array(array());
        }
        foreach (array_slice($batches, 0, 4) as $i => $batch) {
            $changes = array();
            foreach ($batch as $key => $item) {
                $changes[] = array(
                    'change_id'        => $item['change_id'],
                    'key'              => $key,
                    'source'           => $item['source'],
                    'object'           => $item['object'],
                    'object_type'      => $item['object_type'],
                    'object_id'        => $item['object_id'],
                    'slug'             => $item['slug'],
                    'status'           => $item['status'],
                    'template_type'    => $item['template_type'],
                    'conditions'       => $item['conditions'],
                    'details'          => $item['details'],
                    'actions'          => $item['actions'],
                    'change_count'     => $item['change_count'],
                    'first_changed_at' => $iso($item['first_changed_at']),
                    'last_changed_at'  => $iso($item['last_changed_at']),
                );
            }
            $sent_overflow = 0 === $i && $overflow['count'] > 0;
            try {
                $response = wp_remote_post(
                    trailingslashit(WP2AI_API_BASE_URL) . 'report_template_changes',
                    array(
                        'timeout'  => self::POST_PROCESSING_CRON_TIMEOUT,
                        'blocking' => true,
                        'headers'  => array('Content-Type' => 'application/json'),
                        'body'     => wp_json_encode(array(
                            'connector_id'          => $connector_id,
                            'connector_secret_hash' => hash('sha256', $connector_secret),
                            'plugin_version'        => WP2AI_CONNECTOR_VERSION,
                            'changes'               => $changes,
                            'overflow'              => $sent_overflow ? array(
                                'count'            => $overflow['count'],
                                'first_changed_at' => $iso($overflow['first_changed_at']),
                                'last_changed_at'  => $iso($overflow['last_changed_at']),
                            ) : null,
                        )),
                    )
                );
            } catch (\Throwable $e) {
                $response = new WP_Error('http_request_failed', sprintf('The HTTP request to report_template_changes threw %s: %s', get_class($e), $e->getMessage()));
            }
            $failure = $this->api_response_failure($response);

            // Merged into the queue as it is now: changes recorded meanwhile stay.
            $now_state = $this->read_template_changes();
            if (null === $failure || 400 === $failure['status']) {
                foreach ($batch as $key => $item) {
                    if (!isset($now_state['items'][$key])) {
                        continue;
                    }
                    if ($now_state['items'][$key]['rev'] === $item['rev']) {
                        unset($now_state['items'][$key]);
                    } else {
                        // Changed again while being sent: a change wp2ai has not heard of.
                        $now_state['items'][$key]['change_id'] = wp_generate_uuid4();
                    }
                }
                if ($sent_overflow) {
                    $now_state['overflow']['count'] = max(0, $now_state['overflow']['count'] - $overflow['count']);
                }
                $now_state['attempts'] = 0;
                $now_state['next_at']  = 0;
                $this->save_template_changes($now_state);
                if (null !== $failure) {
                    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
                    error_log(sprintf('wp2ai: template changes %s refused by wp2ai as invalid — %s. Dropped.', implode(', ', array_keys($batch)), $this->describe_api_failure($failure)));
                }
                continue;
            }

            $now_state['attempts'] = $state['attempts'] + 1;
            $delay = 404 === $failure['status'] ? self::API_RETRY_MAX_DELAY : $this->api_retry_delay($now_state['attempts']);
            $now_state['next_at'] = time() + $delay;
            $this->save_template_changes($now_state);
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf(
                'wp2ai: %d template changes not reported to wp2ai — %s%s. Kept, next try in %ds.',
                count($now_state['items']) + $now_state['overflow']['count'],
                $this->describe_api_failure($failure),
                404 === $failure['status'] ? ' (report_template_changes not available on wp2ai yet)' : '',
                $delay
            ));
            return;
        }
    }

    /**
     * Logs a template change that could not be recorded or read in full.
     *
     * @param string     $what What was being done.
     * @param \Throwable $e    What was thrown.
     * @return void
     */
    private function log_template_change_failure($what, $e)
    {
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
        error_log(sprintf('wp2ai: template change, %s — %s: %s in %s:%d.', $what, get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()));
    }

    /**
     * Hands the response back to the visitor before the end-of-request work,
     * when the server API allows it: fastcgi_finish_request() under PHP-FPM,
     * litespeed_finish_request() under LiteSpeed's LSAPI (LiteSpeed Enterprise
     * and OpenLiteSpeed, e.g. o2switch). Anything after it no longer delays
     * the visitor.
     *
     * Called by each end-of-request task in turn (push, post-processing
     * enqueue, change notifications): once the response is handed back, later
     * calls say so without finishing it again.
     *
     * @return bool Whether the visitor has its response: false under mod_php,
     *              CGI or the CLI, and when LiteSpeed could not finish it.
     */
    private function finish_response_to_visitor()
    {
        if (self::$response_finished) {
            return true;
        }
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
            self::$response_finished = true;
        } elseif (function_exists('litespeed_finish_request')) {
            self::$response_finished = false !== litespeed_finish_request();
        }
        return self::$response_finished;
    }

    /**
     * Logs a throw that reached a cron or shutdown entry point.
     *
     * @param string     $what Which entry point.
     * @param \Throwable $e    What was thrown.
     * @return void
     */
    private function log_entry_point_failure($what, $e)
    {
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
        error_log(sprintf('wp2ai: %s stopped — %s: %s in %s:%d. Its state is kept for the next run.', $what, get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()));
    }

    /**
     * Adds post IDs whose push was refused to the retry list, with no attempt
     * counted yet: a first retry happens on the next poll.
     *
     * @param int[] $post_ids Post IDs.
     * @return void
     */
    private function keep_failed_post_pushes(array $post_ids)
    {
        $state = (array) $this->read_connection_queue(self::POST_PUSH_RETRY_OPTION);
        $ids   = isset($state['ids']) ? (array) $state['ids'] : array();
        foreach ($post_ids as $id) {
            if (!isset($ids[(int) $id])) {
                $ids[(int) $id] = 0;
            }
        }
        $state['ids'] = $ids;
        if (!isset($state['next_at'])) {
            $state['next_at'] = 0;
        }
        $this->write_connection_queue(self::POST_PUSH_RETRY_OPTION, $state);
    }

    /**
     * Pushes again the posts whose save_post push was refused (POST_PUSH_RETRY_OPTION),
     * up to 25 per poll.
     *
     * A post leaves the list only when upsert_wp_posts confirmed it with a 2xx,
     * or when it no longer is published content, which this push does not send
     * (the full sync indexes the other statuses).
     * A push that fails in transport is resent in smaller pieces; the posts of
     * a piece that passed leave the list. A refusal counts one attempt for
     * each post of the refused request, a transport failure only for a post
     * that failed alone, and holds the list back for api_retry_delay() — 5 min, doubling, at most 1 h; a post
     * refused SEO_SCRAPE_MAX_ATTEMPTS times is dropped, logged: the next full
     * sync, or its next edit, pushes it again.
     *
     * @param string $connector_id     Connector UUID.
     * @param string $connector_secret Plain connector secret.
     * @return void
     */
    private function retry_failed_post_pushes($connector_id, $connector_secret)
    {
        $state = (array) $this->read_connection_queue(self::POST_PUSH_RETRY_OPTION);
        if (empty($state['ids']) || (!empty($state['next_at']) && time() < (int) $state['next_at'])) {
            return;
        }

        $ids   = (array) $state['ids'];
        $posts = array();
        foreach (array_slice(array_keys($ids), 0, 25) as $id) {
            $post = get_post((int) $id);
            if (!$post || 'publish' !== $post->post_status) {
                unset($ids[$id]);
                continue;
            }
            $posts[] = $post;
        }

        if (empty($posts)) {
            $this->save_post_push_retry_state($ids, 0);
            return;
        }

        // A push that fails in transport is resent in smaller pieces
        // (push_split_chunk()), within PUSH_SPLIT_POST_BUDGET: this runs in
        // the poll, no caller waits for it.
        $result = $this->push_posts($posts, $connector_id, $connector_secret, 'post', self::POST_PUSH_TIMEOUT, true, null, self::PUSH_SPLIT_POST_BUDGET);
        if (!is_wp_error($result)) {
            foreach ($posts as $post) {
                unset($ids[(int) $post->ID]);
            }
            $this->save_post_push_retry_state($ids, 0);
            return;
        }

        // A post wp2ai confirmed leaves the list, even when another failed.
        foreach (array_keys($this->push_sent_ids) as $id) {
            unset($ids[(int) $id]);
        }

        // An attempt counts only for a post that was refused (HTTP) or that
        // failed in transport alone, in a piece of one post: a post whose
        // larger piece failed and that the budget left untried is never
        // dropped for it. An error raised before any request (nothing marked
        // either way, not a transport failure) counts for every post, as
        // before the split.
        $count_all = empty($this->push_sent_ids) && empty($this->push_failed_ids) && !$this->is_push_transport_failure($result);
        $dropped   = array();
        $max       = 0;
        foreach ($posts as $post) {
            $id = (int) $post->ID;
            if (!isset($ids[$id])) {
                continue;
            }
            if ($count_all || isset($this->push_failed_ids[$id])) {
                $ids[$id] = (int) $ids[$id] + 1;
            }
            if ($ids[$id] >= self::SEO_SCRAPE_MAX_ATTEMPTS) {
                $dropped[] = $id;
                unset($ids[$id]);
            } else {
                $max = max($max, $ids[$id]);
            }
        }
        $delay = $this->api_retry_delay(max(1, $max));
        $this->save_post_push_retry_state($ids, empty($ids) ? 0 : time() + $delay);

        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
        error_log(sprintf(
            'wp2ai: retried push of post IDs %s refused again — %s.%s%s',
            implode(', ', array_diff(array_map('intval', wp_list_pluck($posts, 'ID')), array_map('intval', array_keys($this->push_sent_ids)))),
            $result->get_error_message(),
            empty($ids) ? '' : sprintf(' Next try in %ds.', $delay),
            empty($dropped) ? '' : sprintf(' Dropped after %d attempts: %s; the next full sync pushes them again.', self::SEO_SCRAPE_MAX_ATTEMPTS, implode(', ', $dropped))
        ));
    }

    /**
     * Writes the retry list, or deletes the option once it is empty.
     *
     * @param array $ids     Post ID => failed attempts.
     * @param int   $next_at Unix time before which no retry is made.
     * @return void
     */
    private function save_post_push_retry_state(array $ids, $next_at)
    {
        if (empty($ids)) {
            delete_option(self::POST_PUSH_RETRY_OPTION);
            return;
        }
        $this->write_connection_queue(self::POST_PUSH_RETRY_OPTION, array('ids' => $ids, 'next_at' => (int) $next_at));
    }

    /**
     * Fired when a post is permanently deleted (after emptying trash).
     * Notifies Supabase to DELETE the post from wp_posts_index.
     * The trash is never notified as a deletion here — the post can still be
     * restored: it goes to the post-processing queue as a status change
     * (on_save_post(), reason plugin_trash), which keeps the post and its
     * analyses on wp2ai.
     */
    public function on_after_delete_post($post_id, $post)
    {
        // Only handle public post types
        $public_types = self::synced_post_types();
        if (! in_array($post->post_type, $public_types, true)) {
            return;
        }

        $connector_id     = (string) WP2AI_Storage::get('connector_id');
        $connector_secret = (string) WP2AI_Storage::get('connector_secret');

        if (empty($connector_id) || empty($connector_secret)) {
            return;
        }

        $this->queue_post_change_notification($post_id, 'deleted');
    }

    /**
     * Queues a post change for notify_post_change, and sends the queue at the end
     * of the request (flush_post_change_notifications()).
     *
     * Persistent (POST_CHANGE_QUEUE_OPTION): a notification leaves the queue only
     * when the server confirmed it, whichever request sends it — this one, at
     * shutdown, or a later poll.
     *
     * @param int    $post_id    WordPress post ID.
     * @param string $event_type 'created' | 'updated' | 'deleted'.
     * @return void
     */
    private function queue_post_change_notification($post_id, $event_type)
    {
        $queue = (array) $this->read_connection_queue(self::POST_CHANGE_QUEUE_OPTION);
        $items = isset($queue['items']) ? (array) $queue['items'] : array();
        $key   = (int) $post_id . ':' . $event_type;
        if (!isset($items[$key])) {
            $items[$key] = array('post_id' => (int) $post_id, 'event_type' => $event_type, 'attempts' => 0);
        }
        $this->write_connection_queue(self::POST_CHANGE_QUEUE_OPTION, array(
            'items'   => $items,
            'next_at' => isset($queue['next_at']) ? (int) $queue['next_at'] : 0,
        ));

        if (!self::$post_change_shutdown_hooked) {
            self::$post_change_shutdown_hooked = true;
            add_action('shutdown', array($this, 'flush_post_change_notifications_at_shutdown'), PHP_INT_MAX);
        }
    }

    /**
     * Shutdown flush of the post change queue: hands the response back to the
     * browser first when the server API allows it (PHP-FPM, LiteSpeed), as the
     * post push does.
     *
     * @return void
     */
    public function flush_post_change_notifications_at_shutdown()
    {
        $connector_id     = (string) WP2AI_Storage::get('connector_id');
        $connector_secret = (string) WP2AI_Storage::get('connector_secret');
        if (empty($connector_id) || empty($connector_secret)) {
            return;
        }
        $this->finish_response_to_visitor();
        $this->flush_post_change_notifications($connector_id, $connector_secret);
    }

    /**
     * Sends queued post changes to notify_post_change, up to 25 per run.
     *
     * Blocking, 5 s each: a notification leaves the queue on a 2xx only. The
     * first refusal of a run stops it — the server is down, the rest would fail
     * too — counts an attempt for that notification, is logged, and holds the
     * queue back for api_retry_delay() (5 min, doubling, at most 1 h); every
     * poll tries again. After SEO_SCRAPE_MAX_ATTEMPTS refusals a notification
     * is dropped, logged: the next full sync removes the post from wp2ai.
     *
     * @param string $connector_id     Connector UUID.
     * @param string $connector_secret Plain connector secret.
     * @return void
     */
    private function flush_post_change_notifications($connector_id, $connector_secret)
    {
        $queue = (array) $this->read_connection_queue(self::POST_CHANGE_QUEUE_OPTION);
        $items = isset($queue['items']) ? (array) $queue['items'] : array();
        if (empty($items) || (!empty($queue['next_at']) && time() < (int) $queue['next_at'])) {
            return;
        }

        $next_at = 0;
        foreach (array_slice($items, 0, 25, true) as $key => $item) {
            $response = wp_remote_post(
                trailingslashit(WP2AI_API_BASE_URL) . 'notify_post_change',
                array(
                    'timeout'  => 5,
                    'blocking' => true,
                    'headers'  => array('Content-Type' => 'application/json'),
                    'body'     => wp_json_encode(array(
                        'connector_id'          => $connector_id,
                        'connector_secret_hash' => hash('sha256', $connector_secret),
                        'post_id'               => (int) $item['post_id'],
                        'event_type'            => $item['event_type'],
                    )),
                )
            );

            $failure = $this->api_response_failure($response);
            if (null === $failure) {
                unset($items[$key]);
                continue;
            }

            $items[$key]['attempts'] = (int) $item['attempts'] + 1;
            if ($items[$key]['attempts'] >= self::SEO_SCRAPE_MAX_ATTEMPTS) {
                unset($items[$key]);
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
                error_log(sprintf(
                    'wp2ai: notify_post_change (%s, post %d) refused %d times — %s. Given up; the next full sync reconciles the post.',
                    $item['event_type'],
                    (int) $item['post_id'],
                    self::SEO_SCRAPE_MAX_ATTEMPTS,
                    $this->describe_api_failure($failure)
                ));
            } else {
                $delay   = $this->api_retry_delay($items[$key]['attempts']);
                $next_at = time() + $delay;
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
                error_log(sprintf(
                    'wp2ai: notify_post_change (%s, post %d) refused — %s. Kept, attempt %d of %d, next try in %ds.',
                    $item['event_type'],
                    (int) $item['post_id'],
                    $this->describe_api_failure($failure),
                    $items[$key]['attempts'],
                    self::SEO_SCRAPE_MAX_ATTEMPTS,
                    $delay
                ));
            }
            break;
        }

        if (empty($items)) {
            delete_option(self::POST_CHANGE_QUEUE_OPTION);
            return;
        }
        $this->write_connection_queue(self::POST_CHANGE_QUEUE_OPTION, array('items' => $items, 'next_at' => $next_at));
    }
}

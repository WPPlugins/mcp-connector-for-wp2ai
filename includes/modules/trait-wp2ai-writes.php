<?php
/**
 * Writes: actions executed for wp2ai, atomic post updates, revisions, drafts, and the cleaning of written markup.
 *
 * Part of WP2AI_REST_API (includes/class-wp2ai-rest-api.php), which holds
 * the constants and the state this code uses.
 */

if (! defined('ABSPATH')) {
    exit;
}

trait WP2AI_Writes_Module
{
    /**
     * wp_insert_post_data hook at priority 99.
     * Runs AFTER other plugins (e.g. RankMath @ priority 10) but BEFORE
     * wp_unslash(). Some plugins re-serialise Gutenberg block attrs using
     * JSON_HEX_TAG ( < → \u003c ). WordPress then calls wp_unslash() which
     * strips the backslash, storing literal u003c in MySQL block comments.
     * This filter reverses that: it replaces \u003c / u003c back to < inside
     * Gutenberg block comments before wp_unslash() runs.
     * Gated by $wp2ai_saving — zero effect on normal WordPress saves.
     */
    public static function fix_block_json_escapes( array $data ): array {
        if ( ! self::$wp2ai_saving || empty( $data['post_content'] ) ) {
            return $data;
        }
        $data['post_content'] = preg_replace_callback(
            '/<!--\s+wp:[^>]*?-->/s',
            static function ( $m ) {
                return str_replace(
                    [ '\u003c', '\u003e', '\u003C', '\u003E',
                      'u003c',   'u003e',   'u003C',   'u003E'  ],
                    [ '<',        '>',        '<',        '>',
                      '<',        '>',        '<',        '>'     ],
                    $m[0]
                );
            },
            $data['post_content']
        );
        return $data;
    }

    // ─── Endpoint: update-post (atomic) ─────────────────────────────────────

    /**
     * Atomically updates a WordPress post and returns the result synchronously.
     *
     * Replaces the async wp_connector_events queue path for the MCP update_post
     * tool. The MCP server calls this endpoint directly and receives an immediate
     * success or error response — no WP Cron dependency, no polling delay.
     *
     * Expected payload:
     *   {
     *     "fields": {
     *       "title":               "...",   // optional
     *       "content":             "...",   // optional — HTML
     *       "slug":                "...",   // optional
     *       "status":              "...",   // optional — publish|draft|private|trash
     *       "excerpt":             "...",   // optional
     *       "featured_image_id":   7,       // optional — 0 to remove
     *       "featured_image_alt":  "...",   // optional
     *       "seo_title":           "...",   // optional — Yoast + RankMath
     *       "seo_description":     "..."    // optional — Yoast + RankMath
     *     }
     *   }
     *
     * @param WP_REST_Request $request REST request with post_id route param and JSON body.
     * @return WP_REST_Response
     */
    public function handle_atomic_update_post($request)
    {
        $post_id = (int) $request->get_param('post_id');
        $body    = $request->get_json_params() ?? array();
        $fields  = isset($body['fields']) && is_array($body['fields']) ? $body['fields'] : array();

        if (empty($fields)) {
            return $this->error_response('missing_fields', 'fields object is missing or empty.', 400);
        }

        // Reuse the existing execute_update_post() logic — same field support,
        // same sanitization, same SEO meta handling. Only the transport changes:
        // direct HTTP instead of async event queue.
        $result = $this->execute_update_post(array(
            'wp_post_id' => $post_id,
            'fields'     => $fields,
        ));

        if (is_wp_error($result)) {
            if ('seo_plugin_not_writable' === $result->get_error_code()) {
                return $this->seo_not_writable_response($result);
            }
            if ($this->is_refusal($result)) {
                return $this->refusal_response($result);
            }
            return $this->error_response($result->get_error_code(), $result->get_error_message(), 422, $this->error_element($result));
        }

        return new WP_REST_Response($this->with_removed_elements(array(
            'success'    => true,
            'wp_post_id' => $post_id,
            'result'     => $result,
        )), 200);
    }

    // ─── Endpoint: set-status (atomic bulk) ──────────────────────────────────

    /**
     * Atomically sets the status of one or more WordPress posts.
     *
     * Replaces the async wp_connector_events queue path for the MCP
     * set_post_status and trash_post tools. Processes each post synchronously
     * and returns per-post results so the AI knows exactly which succeeded
     * or failed — no WP Cron dependency, no polling delay.
     *
     * Expected payload:
     *   {
     *     "post_ids": [42, 57, 99],
     *     "status":   "publish" | "draft" | "private" | "trash",
     *     "date":     "2026-01-31 09:00:00"   // optional, scheduling date
     *   }
     *
     * Returns:
     *   {
     *     "success":   true,          // true when all posts succeeded
     *     "processed": 3,
     *     "failed":    0,
     *     "results":   [
     *       { "wp_post_id": 42, "success": true,  "fields_updated": ["status"] },
     *       { "wp_post_id": 57, "success": false, "error": "Post 57 not found..." }
     *     ]
     *   }
     *
     * @param WP_REST_Request $request Incoming request.
     * @return WP_REST_Response
     */
    public function handle_atomic_set_status($request)
    {
        $body     = $request->get_json_params() ?? array();
        $post_ids = isset($body['post_ids']) && is_array($body['post_ids']) ? $body['post_ids'] : array();
        $status   = isset($body['status']) ? sanitize_key((string) $body['status']) : '';

        if (empty($post_ids)) {
            return $this->error_response('missing_post_ids', 'post_ids array is missing or empty.', 400);
        }

        $allowed_statuses = array('publish', 'draft', 'private', 'trash');
        if (! in_array($status, $allowed_statuses, true)) {
            return $this->error_response(
                'invalid_status',
                'Accepted status values: ' . implode(', ', $allowed_statuses) . '.',
                400
            );
        }

        // Optional scheduling date, forwarded verbatim to execute_update_post().
        // The status stays 'publish' even for a future date: WordPress promotes
        // the post to the 'future' status itself, so 'future' is never accepted
        // as an input status here.
        $date = null;
        if (isset($body['date'])) {
            // Checked here, before any post is touched, with the same rules
            // execute_update_post() applies (parse_schedule_date()).
            $parsed = $this->parse_schedule_date($body['date']);
            if (is_wp_error($parsed)) {
                return $this->error_response($parsed->get_error_code(), $parsed->get_error_message(), 400);
            }
            $date = trim($body['date']);
        }

        // Cap at 100 posts per call — mirrors the MCP tool's own limit.
        $post_ids = array_slice(array_map('absint', $post_ids), 0, 100);
        // Remove any zeroed values that sneaked through absint on invalid input.
        $post_ids = array_values(array_filter($post_ids));

        if (empty($post_ids)) {
            return $this->error_response('invalid_post_ids', 'post_ids holds a value that is not a positive integer.', 400);
        }

        $results   = array();
        $succeeded = 0;
        $failed    = 0;

        $update_fields = array('status' => $status);
        if (null !== $date) {
            $update_fields['date'] = $date;
        }

        foreach ($post_ids as $post_id) {
            // Delegate to the same execute_update_post() used by the Cron path
            // and handle_atomic_update_post() — single source of truth for
            // status changes including the wp_trash_post() branch for 'trash'.
            $result = $this->execute_update_post(array(
                'wp_post_id' => $post_id,
                'fields'     => $update_fields,
            ));

            if (is_wp_error($result)) {
                $results[] = array(
                    'wp_post_id' => $post_id,
                    'success'    => false,
                    'error'      => $result->get_error_message(),
                    'code'       => $result->get_error_code(),
                );
                $failed++;
            } else {
                $results[] = array_merge(
                    array('wp_post_id' => $post_id, 'success' => true),
                    $result
                );
                $succeeded++;
            }
        }

        return new WP_REST_Response(array(
            'success'   => $failed === 0,
            'code'      => $failed === 0 ? null : 'posts_failed',
            'processed' => $succeeded,
            'failed'    => $failed,
            'results'   => $results,
        ), 200);
    }

    // ─── Endpoint: execute-action ────────────────────────────────────────────

    /**
     * Executes a queued action from Supabase (update_post, publish, etc.).
     *
     * Expected payload:
     *   {
     *     "event_id":    "uuid",
     *     "action_type": "update_post",
     *     "payload": {
     *       "wp_post_id": 42,
     *       "fields": { "title": "...", "content": "...", "status": "...", "slug": "...", "featured_image_id": 7 }
     *     }
     *   }
     *
     * @param WP_REST_Request $request Incoming request.
     *
     * @return WP_REST_Response
     */
    public function handle_execute_action($request)
    {
        $body = $request->get_json_params();

        $event_id    = isset($body['event_id']) ? sanitize_text_field((string) $body['event_id']) : '';
        $action_type = isset($body['action_type']) ? sanitize_text_field((string) $body['action_type']) : '';
        $payload     = isset($body['payload']) && is_array($body['payload']) ? $body['payload'] : array();

        if (empty($action_type)) {
            return $this->error_response('missing_action_type', 'action_type is required.', 400);
        }

        switch ($action_type) {
            case 'update_post':
                $result = $this->execute_update_post($payload);
                break;
            default:
                return $this->error_response('unknown_action', "Unsupported action_type: {$action_type}", 400);
        }

        if (is_wp_error($result)) {
            if ($this->is_refusal($result)) {
                return $this->refusal_response($result);
            }
            return $this->error_response($result->get_error_code(), $result->get_error_message(), 422, $this->error_element($result));
        }

        return new WP_REST_Response($this->with_removed_elements(array(
            'success'    => true,
            'event_id'   => $event_id,
            'action_type'=> $action_type,
            'result'     => $result,
        )), 200);
    }

    /**
     * Validates a publication date sent by wp2ai and returns it as WordPress
     * stores it — the one rule of every path that sets a date (set-status,
     * update-post, execute-action, sync-content, update_post events):
     *
     *   - "2026-10-05 08:00:00" (the format the MCP server sends today), or
     *     the same with "T" and/or without seconds: the site's local time, as
     *     before;
     *   - the same with an explicit offset — "2026-10-05T06:00:00Z",
     *     "2026-10-05T08:00:00+02:00", "+0200" — converted by WordPress to the
     *     site's timezone (wp_timezone()).
     * Relative forms ("tomorrow", "+3 days"), impossible days and times are
     * refused.
     *
     * @param mixed $value Date as received.
     * @return array{local: string, gmt: string}|WP_Error post_date and
     *         post_date_gmt (Y-m-d H:i:s), or invalid_date.
     */
    private function parse_schedule_date($value)
    {
        $invalid = new WP_Error(
            'invalid_date',
            'Accepted date: "Y-m-d H:i:s" in the site\'s local time (e.g. "2026-01-31 09:00:00"), or an ISO 8601 date with an explicit offset (e.g. "2026-01-31T08:00:00Z" or "2026-01-31T09:00:00+01:00"), and a real calendar date and time.'
        );
        if (!is_string($value)) {
            return $invalid;
        }
        $m = array();
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})(?::(\d{2}))?(Z|[+-]\d{2}:?\d{2})?$/i', trim($value), $m)) {
            return $invalid;
        }
        $seconds = isset($m[6]) && '' !== $m[6] ? (int) $m[6] : 0;
        if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || (int) $m[4] > 23 || (int) $m[5] > 59 || $seconds > 59) {
            return $invalid;
        }
        $wall = sprintf('%04d-%02d-%02d %02d:%02d:%02d', (int) $m[1], (int) $m[2], (int) $m[3], (int) $m[4], (int) $m[5], $seconds);

        if (!isset($m[7]) || '' === $m[7]) {
            // No offset: the site's local time, as the MCP server sends it.
            return array('local' => $wall, 'gmt' => get_gmt_from_date($wall));
        }

        $offset = strtoupper($m[7]);
        $offset = ('Z' === $offset) ? '+00:00' : substr($offset, 0, 3) . ':' . substr(str_replace(':', '', $offset), 3, 2);
        try {
            $moment = new DateTimeImmutable($wall, new DateTimeZone($offset));
            return array(
                'local' => $moment->setTimezone(wp_timezone())->format('Y-m-d H:i:s'),
                'gmt'   => $moment->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            );
        } catch (\Throwable $e) {
            return $invalid;
        }
    }

    /**
     * Executes an update_post action using wp_update_post().
     *
     * Supported fields: title, content, slug, status, date, excerpt, featured_image_id,
     *                   featured_image_alt, seo_title, seo_description.
     *
     * @param array<string, mixed> $payload Action payload.
     *
     * @return array<string, mixed>|WP_Error
     */
    private function execute_update_post($payload)
    {
        $wp_post_id = isset($payload['wp_post_id']) ? (int) $payload['wp_post_id'] : 0;
        $fields     = isset($payload['fields']) && is_array($payload['fields']) ? $payload['fields'] : array();

        if (! $wp_post_id) {
            return new WP_Error('missing_post_id', 'wp_post_id is required in payload.fields');
        }

        // Verify the post exists
        $existing = get_post($wp_post_id);
        if (! $existing) {
            return new WP_Error('post_not_found', "Post {$wp_post_id} not found on this site.");
        }

        // A variation, a product while WooCommerce is inactive, a product of
        // another extension's type: refused before anything is written, on
        // every path that writes through here.
        $refusal = $this->write_target_refusal($existing);
        if (null !== $refusal) {
            return $refusal;
        }

        // An element never closed in a written text refuses the whole update,
        // before any field is written. Also the only trace on the cron path,
        // which has no response to carry it: logged.
        try {
            $this->preflight_written_markup(function () use ($fields) {
                foreach (array('title', 'content', 'excerpt') as $key) {
                    if (isset($fields[$key])) {
                        $this->remove_undisplayed_elements((string) $fields[$key]);
                    }
                }
            });
        } catch (WP2AI_Unclosed_Element_Exception $e) {
            return new WP_Error('unclosed_element', $this->unclosed_element_message($e, 'update_post of post ' . $wp_post_id), array('element' => $e->get_tag()));
        }

        // An invalid date refuses the update before any field is written.
        $schedule = null;
        if (isset($fields['date']) && !(is_string($fields['date']) && '' === trim($fields['date']))) {
            $schedule = $this->parse_schedule_date($fields['date']);
            if (is_wp_error($schedule)) {
                return $schedule;
            }
        }

        // Capture the current values of every field that will be modified.
        // Returned as snapshot_before so the MCP can persist it in action_logs
        // and restore individual fields without a full WP revision.
        $snapshot_before = array();
        if (isset($fields['slug']))            $snapshot_before['post_name']   = $existing->post_name;
        if (isset($fields['status']))          $snapshot_before['post_status'] = $existing->post_status;
        // A status or date change moves the dates (WordPress sets post_date on
        // publication, and a schedule sets both): both are kept, so an undo
        // puts them back, a floating draft date included ('0000-00-00 00:00:00').
        if (isset($fields['status']) || isset($fields['date'])) {
            $snapshot_before['post_date']     = $existing->post_date;
            $snapshot_before['post_date_gmt'] = $existing->post_date_gmt;
        }
        if (isset($fields['title']))           $snapshot_before['post_title']  = $existing->post_title;
        if (isset($fields['excerpt']))         $snapshot_before['post_excerpt'] = $existing->post_excerpt;
        // The SEO title and description go to the active SEO plugin(s): refused
        // here, before anything is changed, when none can take them.
        if (isset($fields['seo_title']) || isset($fields['seo_description'])) {
            $seo_targets = $this->seo_write_targets_or_error();
            if (is_wp_error($seo_targets)) {
                return $seo_targets;
            }
        }
        foreach (array('seo_title', 'seo_description') as $field) {
            if (isset($fields[$field])) {
                $snapshot_before[$field] = $this->read_seo_own_field($wp_post_id, $field);
            }
        }

        // A product: its whole backup before anything is written (revisions
        // cover nothing on a product), its id in the answer.
        $product_backup_id = null;
        if ('product' === $existing->post_type) {
            $product_backup_id = $this->take_product_backup($wp_post_id);
            if (is_wp_error($product_backup_id)) {
                return $product_backup_id;
            }
        }

        // Build wp_update_post args — only pass fields that are provided
        $update_args = array('ID' => $wp_post_id);
        $updated     = array();

        if (isset($fields['title'])) {
            $update_args['post_title'] = wp_strip_all_tags($this->remove_undisplayed_elements((string) $fields['title']));
            $updated[] = 'title';
        }

        if (isset($fields['content'])) {
            // Allow basic HTML in content
            $update_args['post_content'] = $this->kses_written_content((string) $fields['content']);
            $updated[] = 'content';
        }

        if (isset($fields['slug'])) {
            $update_args['post_name'] = sanitize_title((string) $fields['slug']);
            $updated[] = 'slug';
        }

        if (isset($fields['status'])) {
            $status = sanitize_key((string) $fields['status']);

            // Trash is handled separately via wp_trash_post() which sets the
            // correct _wp_trash_meta_status / _wp_trash_meta_time meta and
            // fires the expected hooks. Never pass 'trash' to wp_update_post.
            if ('trash' === $status) {
                $trash_result = wp_trash_post($wp_post_id);
                if (false === $trash_result) {
                    return new WP_Error('trash_failed', "Failed to trash post {$wp_post_id}.");
                }
                $updated[] = 'status:trash';
            } else {
                $allowed_statuses = array('publish', 'draft', 'private', 'pending');
                if (in_array($status, $allowed_statuses, true)) {
                    $update_args['post_status'] = $status;
                    $updated[] = 'status';
                }
            }
        }

        // Optional publication date, the same rules on every path
        // (parse_schedule_date()): with an explicit offset it is converted by
        // WordPress, without one it is the site's local time. edit_date must
        // be true or WordPress silently ignores a post_date change on an
        // existing post.
        if (null !== $schedule) {
            $update_args['post_date']     = $schedule['local'];
            $update_args['post_date_gmt'] = $schedule['gmt'];
            $update_args['edit_date']     = true;
            $updated[] = 'date';
        }

        // Excerpt — plain text only, feeds SEO description when seo_desc_source = template
        if (isset($fields['excerpt'])) {
            $update_args['post_excerpt'] = wp_strip_all_tags($this->remove_undisplayed_elements((string) $fields['excerpt']));
            $updated[] = 'excerpt';
        }

        // Execute core post update if there are core fields
        if (count($update_args) > 1) {
            $result = wp_update_post($update_args, true);

            if (is_wp_error($result)) {
                return $result;
            }
        }

        // Featured image: set_post_thumbnail expects an attachment ID
        $featured_before = null;
        if (isset($fields['featured_image_id'])) {
            // Read on the site before the write, 0 for none: the undo puts it
            // back (snapshot_before), as long as the image is still the one
            // this write left (featured_image_set, read after it).
            $featured_before = (int) get_post_thumbnail_id($wp_post_id);
            $attachment_id   = (int) $fields['featured_image_id'];
            if ($attachment_id > 0) {
                set_post_thumbnail($wp_post_id, $attachment_id);
                $updated[] = 'featured_image_id';
            } elseif (0 === $attachment_id) {
                // 0 means remove featured image
                delete_post_thumbnail($wp_post_id);
                $updated[] = 'featured_image_id_removed';
            }
            $snapshot_before['featured_image_id']  = $featured_before;
            $snapshot_before['featured_image_set'] = (int) get_post_thumbnail_id($wp_post_id);
        }

        // Featured image alt text — stored as _wp_attachment_image_alt on the attachment post.
        // Resolves the featured_image_alt_missing content rule. The post's featured image
        // attachment ID is fetched at runtime so the caller only needs to know the post ID.
        if (isset($fields['featured_image_alt'])) {
            $thumbnail_id = (int) get_post_thumbnail_id($wp_post_id);
            if ($thumbnail_id > 0) {
                update_post_meta($thumbnail_id, '_wp_attachment_image_alt', sanitize_text_field((string) $fields['featured_image_alt']));
                $updated[] = 'featured_image_alt';
            }
        }

        // SEO title and description — into the active SEO plugin(s), '' clearing
        // the post's own value. A write a plugin refused is listed in
        // fields_failed, never in fields_updated.
        $failed = array();
        foreach (array('seo_title', 'seo_description') as $field) {
            if (!isset($fields[$field])) {
                continue;
            }
            $failures = $this->write_seo_field($wp_post_id, $field, sanitize_text_field((string) $fields[$field]));
            if (empty($failures)) {
                $updated[] = $field;
            } else {
                $failed[$field] = $failures;
            }
        }

        $result = array(
            'wp_post_id'      => $wp_post_id,
            'fields_updated'  => $updated,
            'post_url'        => get_permalink($wp_post_id),
            // Pre-action field values for non-revision-tracked fields (slug, status,
            // SEO meta). Stored by MCP in action_logs.snapshot_before for rollback.
            'snapshot_before' => ! empty($snapshot_before) ? $snapshot_before : null,
        );
        if (null !== $featured_before) {
            $result['before'] = array('featured_image_id' => $featured_before);
        }
        if (null !== $product_backup_id) {
            $result['product_backup_id'] = $product_backup_id;
            $this->clear_product_caches($wp_post_id);
        }
        if (isset($seo_targets)) {
            $result['seo_plugins'] = $seo_targets;
        }
        if (!empty($failed)) {
            $result['fields_failed'] = $failed;
        }
        return $result;
    }

    // ─── Endpoint: create-revision ───────────────────────────────────────────

    /**
     * Creates a WordPress revision from AI-proposed fields without touching the live post.
     *
     * The revision stores the proposed content (title, content) as a standard WP revision
     * and SEO fields as post meta on the revision post itself. The live post is NOT modified.
     *
     * Called by the MCP submit_for_review tool. The returned wp_revision_id is stored
     * in pending_publications so apply-revision or delete-revision can act on it later.
     *
     * Expected payload:
     *   {
     *     "proposed_fields": {
     *       "title":           "New title",          // optional
     *       "content":         "<p>New content</p>", // optional — HTML
     *       "seo_title":       "SEO title",          // optional
     *       "seo_description": "SEO description"     // optional
     *     }
     *   }
     *
     * Forbidden fields (silently ignored): slug, status, featured_image_id.
     *
     * @param WP_REST_Request $request REST request with post_id route param and JSON body.
     * @return WP_REST_Response
     */
    public function handle_create_revision($request)
    {
        $post_id = (int) $request->get_param('post_id');
        $post    = get_post($post_id);

        if (!$post) {
            return $this->error_response('post_not_found', "Post {$post_id} not found.", 404);
        }

        $body            = $request->get_json_params() ?? array();
        $proposed_fields = isset($body['proposed_fields']) && is_array($body['proposed_fields'])
            ? $body['proposed_fields']
            : array();

        // Fields the AI wants to DELETE entirely (e.g. seo_description → revert to template).
        // Only keys in the allowlist are accepted — prevents accidental deletion of
        // critical WP internals or third-party plugin metas.
        $allowed_delete = array('seo_title', 'seo_description', 'excerpt');
        $fields_to_delete = isset($body['fields_to_delete']) && is_array($body['fields_to_delete'])
            ? array_values(array_intersect($body['fields_to_delete'], $allowed_delete))
            : array();

        // A proposal touching the SEO title or description is refused before any
        // revision is created when no active SEO plugin can take it: applying it
        // would change nothing on the page.
        if (!empty($proposed_fields['seo_title']) || !empty($proposed_fields['seo_description'])
            || array_intersect(array('seo_title', 'seo_description'), $fields_to_delete)) {
            $seo_targets = $this->seo_write_targets_or_error();
            if (is_wp_error($seo_targets)) {
                return $this->seo_not_writable_response($seo_targets);
            }
        }

        // The revision is created before its builder data is cleaned: an
        // element never closed anywhere in what it would write is refused
        // first (dispatch_refusing_unclosed_elements()), so no revision is left.
        $this->preflight_written_markup(function () use ($proposed_fields, $post_id) {
            foreach (array('title', 'content', 'excerpt') as $key) {
                if (!empty($proposed_fields[$key])) {
                    $this->remove_undisplayed_elements((string) $proposed_fields[$key]);
                }
            }
            if (!empty($proposed_fields['elementor_data'])) {
                $el_decoded = json_decode((string) $proposed_fields['elementor_data'], true);
                if (is_array($el_decoded)) {
                    $live_el = json_decode($this->get_elementor_json($post_id), true);
                    $this->sanitize_changed_markup($el_decoded, is_array($live_el) ? $live_el : array());
                }
            }
            if (!empty($proposed_fields['bricks_data'])) {
                $bricks_decoded = is_array($proposed_fields['bricks_data'])
                    ? $proposed_fields['bricks_data']
                    : json_decode((string) $proposed_fields['bricks_data'], true);
                if (is_array($bricks_decoded)) {
                    $this->sanitize_changed_markup($bricks_decoded, $this->get_bricks_elements($post_id, 'content'));
                }
            }
        });

        // Start from current post data — the revision inherits everything not explicitly changed
        $revision_data = get_post($post_id, ARRAY_A);
        if (!is_array($revision_data)) {
            return $this->error_response('post_data_error', 'Could not read post data.', 500);
        }

        // _wp_put_post_revision() uses $revision_data['post_modified'] as the revision's
        // post_date. Without this override, the revision inherits the live post's last
        // modification date (which can be weeks or months old), causing the revision to
        // appear with the wrong date in WP Admin → Articles → Révisions.
        $revision_data['post_modified']     = current_time('mysql');
        $revision_data['post_modified_gmt'] = current_time('mysql', true);

        // Apply allowed fields only — slug, status, featured_image_id are explicitly forbidden
        if (!empty($proposed_fields['title'])) {
            $revision_data['post_title'] = wp_strip_all_tags($this->remove_undisplayed_elements((string) $proposed_fields['title']));
        }
        if (!empty($proposed_fields['content'])) {
            $revision_data['post_content'] = $this->kses_written_content((string) $proposed_fields['content']);
        }
        // Store the proposed excerpt on the revision so handle_apply_revision can apply it.
        // Without this, $revision->post_excerpt returns the current live excerpt (unchanged)
        // and the targeted update path in handle_apply_revision produces no diff.
        if (!empty($proposed_fields['excerpt'])) {
            $revision_data['post_excerpt'] = wp_strip_all_tags($this->remove_undisplayed_elements((string) $proposed_fields['excerpt']));
        }

        // _wp_put_post_revision() creates a real WP revision without altering the live post.
        // It sets post_type='revision', post_status='inherit', and post_parent=$post_id internally.
        $revision_id = _wp_put_post_revision($revision_data);

        if (is_wp_error($revision_id) || !$revision_id) {
            $msg = is_wp_error($revision_id) ? $revision_id->get_error_message() : 'Unknown error';
            return $this->error_response('revision_create_failed', "Failed to create revision: {$msg}", 500);
        }

        // Store SEO fields on the revision post itself, under wp2ai's own keys,
        // whatever the SEO plugin: handle_apply_revision() writes them to the
        // active one(s) at validation time.
        // Each revision meta that does not land is reported in not_written.
        $not_written = array();
        foreach (self::REVISION_SEO_META_KEYS as $field => $meta_key) {
            if (!empty($proposed_fields[$field])) {
                $this->put_revision_meta($revision_id, $meta_key, sanitize_text_field((string) $proposed_fields[$field]), $not_written);
            }
        }

        // Decoded patched builder trees, kept for the projection block at the end of
        // this method. Set only when the caller proposed valid builder data.
        $projected_el_data     = null;
        $projected_bricks_data = null;

        // Builder metas: if patched data was passed via proposed_fields, store it on the revision.
        // This enables preview of patched Elementor/Bricks content before the user validates.
        // _wp_put_post_revision() only captures post_title/content — builder metas must be saved manually.
        //
        // Every write below is wp_slash()ed: update_metadata() calls wp_unslash() on
        // the value internally, so an unslashed JSON string loses one backslash level
        // — é becomes literal u00e9 (méthode → mu00e9thode) and an escaped \" becomes
        // a bare " that breaks the JSON structure. Same convention as handle_post_blocks.
        if (!empty($proposed_fields['elementor_data'])) {
            // Validate JSON before saving — reject malformed data.
            // Decode → re-encode normalises whatever escaping the caller used into
            // JSON_UNESCAPED_UNICODE form, so the stored revision is byte-identical
            // to what the other write paths produce.
            $el_json    = (string) $proposed_fields['elementor_data'];
            $el_decoded = json_decode($el_json, true);
            if (is_array($el_decoded)) {
                // The strings this proposal changes are cleaned before they are
                // stored; the rest of the page stays exactly as the user built it.
                $live_el           = json_decode($this->get_elementor_json($post_id), true);
                $el_decoded        = $this->sanitize_changed_markup($el_decoded, is_array($live_el) ? $live_el : array());
                $projected_el_data = $el_decoded;
                $el_encoded = wp_json_encode($el_decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if ($el_encoded !== false) {
                    $this->put_revision_meta($revision_id, '_elementor_data', $el_encoded, $not_written);
                } else {
                    $not_written[] = array('meta' => '_elementor_data', 'code' => 'elementor_data_invalid');
                }
            } else {
                // Not a JSON tree: nothing is stored.
                $not_written[] = array('meta' => '_elementor_data', 'code' => 'elementor_data_invalid');
            }
        } elseif (!empty($revision_data)) {
            // No patched Elementor data provided: snapshot current live data on the revision
            // so the preview renders correctly using the existing builder content.
            // Copied verbatim (no re-encoding) — only the slashing is corrected.
            $current_el = get_post_meta($post_id, '_elementor_data', true);
            if (!empty($current_el)) {
                $this->put_revision_meta($revision_id, '_elementor_data', $current_el, $not_written);
            }
        }

        if (!empty($proposed_fields['bricks_data'])) {
            // JSON on the wire (the MCP sends a string), the PHP array Bricks
            // reads in storage — see put_bricks_elements().
            $bricks_decoded = is_array($proposed_fields['bricks_data'])
                ? $proposed_fields['bricks_data']
                : json_decode((string) $proposed_fields['bricks_data'], true);
            if (is_array($bricks_decoded)) {
                $bricks_decoded        = $this->sanitize_changed_markup($bricks_decoded, $this->get_bricks_elements($post_id, 'content'));
                $projected_bricks_data = $bricks_decoded;
                $outcome = $this->put_bricks_elements($revision_id, $bricks_decoded, 'content');
                if ($outcome !== 'stored') {
                    wp_delete_post_revision($revision_id);
                    return $this->bricks_write_error($outcome, 'revision');
                }
            }
        } elseif (!empty($revision_data)) {
            $current_bricks = get_post_meta($post_id, '_bricks_page_content_2', true);
            if (!empty($current_bricks)) {
                $this->put_revision_meta($revision_id, '_bricks_page_content_2', $current_bricks, $not_written);
            }
        }

        // Store which fields were actually changed so handle_apply_revision can
        // apply a targeted update instead of wp_restore_post_revision (which
        // restores ALL fields and causes multiple corrections to stomp each other
        // when validated in sequence on the same post).
        $changed_keys = array_keys(array_filter($proposed_fields, function($v) { return !empty($v); }));

        // Store fields_to_delete on the revision so handle_apply_revision can call
        // delete_post_meta at validation time. Merged into _wp2ai_fields_changed so
        // the targeted update path is triggered even when only deletions are requested.
        if (!empty($fields_to_delete)) {
            $delete_raw = implode(',', $fields_to_delete);
            $this->note_revision_meta(update_metadata('post', $revision_id, '_wp2ai_fields_to_delete', $delete_raw), $revision_id, '_wp2ai_fields_to_delete', wp_unslash($delete_raw), $not_written);
            $changed_keys = array_values(array_unique(array_merge($changed_keys, $fields_to_delete)));
        }

        if (!empty($changed_keys)) {
            $fields_raw = implode(',', $changed_keys);
            $this->note_revision_meta(update_metadata('post', $revision_id, '_wp2ai_fields_changed', $fields_raw), $revision_id, '_wp2ai_fields_changed', wp_unslash($fields_raw), $not_written);
        }

        // Fingerprint the live state this proposal was computed from. The live post
        // is untouched by _wp_put_post_revision(), so reading it here still yields
        // the base state. handle_apply_revision() compares it before writing.
        if (!$this->store_revision_base_fingerprint($revision_id, $post_id, $changed_keys)) {
            $not_written[] = array('meta' => '_wp2ai_base_fingerprint', 'code' => 'revision_meta_not_written');
        }

        // projected_content_raw — sanitized proposed content, returned only when
        // content was part of the proposal. Used by MCP for EF dry_run simulation.
        $create_revision_response = array(
            'success'         => true,
            'wp_revision_id'  => (int) $revision_id,
            'wp_post_id'      => $post_id,
            'fields_proposed' => $changed_keys,
            // fields_changed — the exact set persisted in _wp2ai_fields_changed and
            // replayed by handle_apply_revision(). Same key name on all three
            // revision-creation endpoints so the caller never has to guess which
            // fields a revision will actually write.
            'fields_changed'  => $changed_keys,
        );
        // The revision exists but lacks what its preview or apply reads.
        if (!empty($not_written)) {
            $create_revision_response['success']     = false;
            $create_revision_response['code']        = 'revision_incomplete';
            $create_revision_response['not_written'] = $not_written;
        }
        if (!empty($proposed_fields['content'])) {
            $create_revision_response['projected_content_raw'] = $revision_data['post_content'];
        } elseif ($projected_el_data !== null || $projected_bricks_data !== null) {
            // Elementor / Bricks dry-run parity: no post_content was proposed, so
            // project the patched builder tree to the pseudo-HTML the
            // evaluate_content dry_run derives its structural verdicts from — see
            // the section above build_builder_projected_html().
            $projected_html = ($projected_el_data !== null)
                ? $this->build_builder_projected_html($projected_el_data, 'elementor', $post_id)
                : $this->build_builder_projected_html($projected_bricks_data, 'bricks');

            if ($projected_html !== null) {
                $create_revision_response['projected_content_raw'] = $projected_html;
            }
        }

        $create_revision_response = $this->with_removed_elements($create_revision_response);
        return new WP_REST_Response($create_revision_response, 200);
    }

    // ─── Revision staleness fingerprint ──────────────────────────────────────

    /**
     * Hashes the live values of the fields a revision is about to change.
     *
     * Deliberately field-scoped rather than a post_modified timestamp: post_modified
     * moves on any write to the post (a status change, a taxonomy save, an SEO plugin
     * touching its own metas), none of which conflicts with a pending revision. Only
     * a change to the very fields the revision computed its proposal from can make it
     * stale, so only those are hashed.
     *
     * Field keys are the ones stored in _wp2ai_fields_changed. Unknown keys are
     * skipped rather than hashed to an empty value, which would otherwise make a
     * revision look permanently fresh (or permanently stale) for no reason.
     *
     * @param int   $post_id Live post ID.
     * @param array $fields  Field keys as stored in _wp2ai_fields_changed.
     * @return array Map of field key => md5 of the live value.
     */
    private function build_revision_base_fingerprint($post_id, array $fields)
    {
        $post_id = (int) $post_id;
        $post    = get_post($post_id);

        if (!$post) {
            return array();
        }

        $fingerprint = array();

        foreach (array_unique($fields) as $field) {
            switch ($field) {
                case 'title':
                    $value = (string) $post->post_title;
                    break;
                case 'content':
                    $value = (string) $post->post_content;
                    break;
                case 'excerpt':
                    $value = (string) $post->post_excerpt;
                    break;
                case 'elementor_data':
                    $value = $this->stringify_for_fingerprint(get_post_meta($post_id, '_elementor_data', true));
                    break;
                case 'bricks_data':
                    $value = $this->stringify_for_fingerprint(get_post_meta($post_id, '_bricks_page_content_2', true));
                    break;
                case 'seo_title':
                case 'seo_description':
                    // The Yoast and Rank Math metas in one hash, as before 0.6.140
                    // (a revision created then still compares equal), followed by
                    // the post's own value in every other active SEO plugin wp2ai
                    // writes: a change on any of them is a change to the field the
                    // revision based its proposal on.
                    $legacy = 'seo_title' === $field
                        ? array('_yoast_wpseo_title', 'rank_math_title')
                        : array('_yoast_wpseo_metadesc', 'rank_math_description');
                    $value = $this->stringify_for_fingerprint(get_post_meta($post_id, $legacy[0], true))
                           . "\0" . $this->stringify_for_fingerprint(get_post_meta($post_id, $legacy[1], true));
                    foreach ($this->active_seo_write_targets() as $plugin) {
                        if ('yoast' === $plugin || 'rankmath' === $plugin) {
                            continue;
                        }
                        $own = $this->read_seo_own_value($plugin, (int) $post_id, $field);
                        $value .= "\0" . $plugin . '=' . (is_wp_error($own) ? '#unreadable' : $own);
                    }
                    break;
                default:
                    // Not a field this guard knows how to read — skip it.
                    continue 2;
            }

            $fingerprint[$field] = md5($value);
        }

        return $fingerprint;
    }

    /**
     * Normalises a meta value to a stable string for hashing.
     *
     * @param mixed $value Raw meta value.
     * @return string
     */
    private function stringify_for_fingerprint($value)
    {
        if (is_scalar($value)) {
            return (string) $value;
        }
        if (empty($value)) {
            return '';
        }

        $encoded = wp_json_encode($value);

        return $encoded === false ? '' : $encoded;
    }

    /**
     * Stores the base fingerprint on a freshly created revision.
     *
     * Must be called while the live post still holds the state the revision was
     * computed from — i.e. before any write to the parent post.
     *
     * @param int   $revision_id  Revision post ID.
     * @param int   $post_id      Live post ID.
     * @param array $changed_keys Field keys the revision changes.
     * @return bool False when a fingerprint was due and is not stored.
     */
    private function store_revision_base_fingerprint($revision_id, $post_id, array $changed_keys)
    {
        if (empty($changed_keys)) {
            return true;
        }

        $fingerprint = $this->build_revision_base_fingerprint($post_id, $changed_keys);
        if (empty($fingerprint)) {
            return true;
        }

        $encoded = wp_json_encode($fingerprint);
        if ($encoded === false) {
            return false;
        }

        // wp_slash() compensates the wp_unslash() update_metadata() applies internally,
        // same convention as every other meta write in this class.
        $result = update_metadata('post', (int) $revision_id, '_wp2ai_base_fingerprint', wp_slash($encoded));
        return $this->meta_write_landed($result, 'post', $revision_id, '_wp2ai_base_fingerprint', $encoded);
    }

    // ─── Endpoint: apply-revision ────────────────────────────────────────────

    /**
     * Applies a WordPress revision to the live post and publishes it.
     *
     * Steps:
     *   0. Refuses the apply (409 revision_stale) when the live post has changed on
     *      the fields this revision proposes to write — see the staleness guard below.
     *   1. Reads SEO meta stored on the revision (set by handle_create_revision).
     *   2. Calls wp_restore_post_revision() — applies title + content to the live post.
     *   3. Sets post_status = 'publish' (user explicitly approved).
     *   4. Applies SEO meta to the live post (Yoast + RankMath).
     *
     * Called by Flutter when the user taps "Valider" on a pending_publications item.
     *
     * @param WP_REST_Request $request REST request with revision_id route param.
     * @return WP_REST_Response
     */
    public function handle_apply_revision($request)
    {
        $revision_id = (int) $request->get_param('revision_id');
        $revision    = wp_get_post_revision($revision_id);

        if (!$revision) {
            return $this->error_response('revision_not_found', "Revision {$revision_id} not found.", 404);
        }

        $parent_id = (int) $revision->post_parent;
        $parent    = get_post($parent_id);

        if (!$parent) {
            return $this->error_response('post_not_found', "Parent post {$parent_id} not found.", 404);
        }

        // ── Staleness guard ──────────────────────────────────────────────────
        // The fingerprint stored at creation describes the live values of the very
        // fields this revision proposes to write. If any of them has moved since —
        // a human edit in the editor, another revision applied in the meantime — the
        // proposal was computed on content that no longer exists and applying it
        // would silently discard that change. Refuse instead, and ask for a fresh
        // proposal computed on the current content.
        //
        // Runs before wp_save_post_revision() below so a refused apply leaves no
        // trace at all on the post. Revisions created before this meta existed carry
        // no fingerprint and keep their previous behaviour (no guard).
        $fingerprint_raw  = (string) get_metadata('post', $revision_id, '_wp2ai_base_fingerprint', true);
        $base_fingerprint = $fingerprint_raw !== '' ? json_decode($fingerprint_raw, true) : null;

        if (is_array($base_fingerprint) && !empty($base_fingerprint)) {
            $current_fingerprint = $this->build_revision_base_fingerprint($parent_id, array_keys($base_fingerprint));
            $stale_fields        = array();

            foreach ($base_fingerprint as $field => $base_hash) {
                if (!isset($current_fingerprint[$field]) || $current_fingerprint[$field] !== $base_hash) {
                    $stale_fields[] = $field;
                }
            }

            if (!empty($stale_fields)) {
                $stale_list = implode(', ', $stale_fields);

                return $this->error_response(
                    'revision_stale',
                    "Revision {$revision_id} was computed from an earlier version of post {$parent_id}: "
                        . "the live value of {$stale_list} has changed since the revision was created. "
                        . 'Applying it would overwrite that change; a correction computed from the '
                        . 'current content is accepted as a new revision.',
                    409,
                    array(
                        'wp_revision_id' => $revision_id,
                        'wp_post_id'     => $parent_id,
                        'stale_fields'   => $stale_fields,
                    )
                );
            }
        }

        // The post fields are written before the builder data is cleaned: an
        // element never closed in what the revision changes in that data is
        // refused first (dispatch_refusing_unclosed_elements()), before the
        // rollback revision below, so a refused apply leaves no trace.
        $this->preflight_written_markup(function () use ($revision_id, $parent_id) {
            $el_data = get_metadata('post', $revision_id, '_elementor_data', true);
            if (!empty($el_data)) {
                $el_decoded = json_decode($el_data, true);
                if (!is_array($el_decoded)) {
                    $el_decoded = json_decode($this->repair_elementor_json($el_data), true);
                }
                if (is_array($el_decoded)) {
                    $live_el = json_decode($this->get_elementor_json($parent_id), true);
                    $live_el = is_array($live_el) ? $live_el : array();
                    $this->sanitize_changed_markup($this->keep_live_over_lost_escapes($el_decoded, $live_el), $live_el);
                }
            }
            $bricks_data = get_metadata('post', $revision_id, '_bricks_page_content_2', true);
            if (!empty($bricks_data)) {
                $bricks_decoded = is_array($bricks_data) ? $bricks_data : json_decode((string) $bricks_data, true);
                if (is_array($bricks_decoded)) {
                    $live_bricks = $this->get_bricks_elements($parent_id, 'content');
                    $this->sanitize_changed_markup($this->keep_live_over_lost_escapes($bricks_decoded, $live_bricks), $live_bricks);
                }
            }
        });

        // A revision carrying an SEO title or description, or its deletion, is
        // refused before anything is written when no active SEO plugin can take
        // it now (a plugin deactivated since the proposal, say).
        $seo_keys = array_merge(array_values(self::REVISION_SEO_META_KEYS), array('_yoast_wpseo_title', 'rank_math_title', '_yoast_wpseo_metadesc', 'rank_math_description'));
        $seo_pending = (bool) array_intersect(array('seo_title', 'seo_description'), array_map('trim', explode(',', (string) get_metadata('post', $revision_id, '_wp2ai_fields_to_delete', true))));
        foreach ($seo_keys as $seo_key) {
            $seo_pending = $seo_pending || '' !== (string) get_metadata('post', $revision_id, $seo_key, true);
        }
        if ($seo_pending) {
            $seo_targets = $this->seo_write_targets_or_error();
            if (is_wp_error($seo_targets)) {
                return $this->seo_not_writable_response($seo_targets);
            }
        }

        // Capture the current live state as a WP revision BEFORE applying the
        // proposed revision. The MCP stores this ID in action_logs so the
        // apply action can be rolled back via wp_restore_post_revision().
        $rollback_not_written  = array();
        $pre_apply_revision_id = $this->save_rollback_revision($parent_id, $rollback_not_written);
        self::$unmarked_write_revisions = array();

        // Read SEO values from the revision BEFORE restoring: wp2ai's own keys,
        // or, on a revision created before 0.6.140, the Yoast and Rank Math keys
        // it then wrote. wp_restore_post_revision() only restores core fields;
        // the SEO values are written separately, to the active SEO plugin(s).
        $seo_title = (string) get_metadata('post', $revision_id, self::REVISION_SEO_META_KEYS['seo_title'], true)
                  ?: (string) get_metadata('post', $revision_id, '_yoast_wpseo_title', true)
                  ?: (string) get_metadata('post', $revision_id, 'rank_math_title', true);
        $seo_desc  = (string) get_metadata('post', $revision_id, self::REVISION_SEO_META_KEYS['seo_description'], true)
                  ?: (string) get_metadata('post', $revision_id, '_yoast_wpseo_metadesc', true)
                  ?: (string) get_metadata('post', $revision_id, 'rank_math_description', true);

        // Read which fields were explicitly changed in this revision.
        // Stored by handle_create_revision() so we can apply only what changed,
        // preventing multiple corrections on the same post from overwriting each
        // other when validated in sequence (e.g. a title fix and a content fix
        // are each stored as full post snapshots — wp_restore_post_revision()
        // would restore both title AND content from each, causing the second
        // validation to revert whatever the first one changed).
        $fields_raw     = (string) get_metadata('post', $revision_id, '_wp2ai_fields_changed', true);
        $fields_changed = !empty($fields_raw)
            ? array_filter(array_map('trim', explode(',', $fields_raw)))
            : [];

        // Each write below that does not land: {field, code}.
        $not_applied = array();

        // Build a targeted update — only touch fields that were actually proposed.
        // Falls back to wp_restore_post_revision() for legacy revisions that
        // pre-date the _wp2ai_fields_changed meta (fields_changed will be empty).
        if (!empty($fields_changed)) {
            // Preserve the post's current status — do not force 'publish'.
            // A draft post validated from the Actions tab must stay a draft;
            // only the proposed field changes (title, content, excerpt) are applied.
            $update_args = array('ID' => $parent_id);

            if (in_array('title', $fields_changed, true)) {
                $update_args['post_title'] = $revision->post_title;
            }
            if (in_array('content', $fields_changed, true)) {
                // Normalize Gutenberg block separators: the JS editor requires \n\n between
                // blocks. Patched content stored in revisions may be minified (--><!--)
                // because older plugins concatenated strings directly. Normalizing
                // here ensures the live post is correctly parsed by the Gutenberg editor.
                $normalized = preg_replace('/-->(\s*)<!--/', "-->\n\n<!--", $revision->post_content);
                $update_args['post_content'] = $normalized;
            }
            if (in_array('excerpt', $fields_changed, true)) {
                $update_args['post_excerpt'] = $revision->post_excerpt;
            }

            // Bypass wp_kses_post inside wp_update_post → content_save_pre filter.
            // Running kses on serialized Gutenberg HTML (which embeds JSON attrs with HTML
            // values in block comments, e.g. RankMath FAQ content:"<p>...</p>") corrupts
            // the JSON structure. Content originates from a trusted AI assistant via an
            // authenticated endpoint (connector_secret). The user has explicitly approved
            // the revision before this apply step runs.
            if (isset($update_args['post_content'])) {
                self::$wp2ai_saving = true;
                add_filter( 'wp_insert_post_data', array( 'WP2AI_REST_API', 'fix_block_json_escapes' ), 99 );

                kses_remove_filters();
                $updated = wp_update_post($update_args);
                kses_init_filters();

                remove_filter( 'wp_insert_post_data', array( 'WP2AI_REST_API', 'fix_block_json_escapes' ), 99 );
                self::$wp2ai_saving = false;
            } else {
                // Title or excerpt only: the revision WordPress creates is
                // wp2ai's too (mark_own_write_revision()), or the undo guard
                // would take it for a human edit and block the undo.
                self::$wp2ai_saving = true;
                try {
                    $updated = wp_update_post($update_args);
                } finally {
                    self::$wp2ai_saving = false;
                }
            }
            // wp_update_post() returns 0 when nothing was written.
            if (count($update_args) > 1 && (is_wp_error($updated) || 0 === (int) $updated)) {
                $not_applied[] = array(
                    'field'  => 'post_fields',
                    'code'   => 'post_fields_not_applied',
                    'fields' => array_values(array_intersect(array('title', 'content', 'excerpt'), $fields_changed)),
                );
            }
        } else {
            // Legacy path: no _wp2ai_fields_changed meta — fall back to full restore.
            // Restores title + content from the revision to the live post.
            // wp_restore_post_revision() triggers WP revision hooks and preserves existing status.
            $restored_post = wp_restore_post_revision($revision_id);
            if (empty($restored_post) || is_wp_error($restored_post)) {
                $not_applied[] = array('field' => 'post_fields', 'code' => 'post_fields_not_applied', 'fields' => array('title', 'content', 'excerpt'));
            }

            // Publish the post — the user has explicitly validated the AI correction.
            $published = wp_update_post(array(
                'ID'          => $parent_id,
                'post_status' => 'publish',
            ));
            if (is_wp_error($published) || 0 === (int) $published) {
                $not_applied[] = array('field' => 'post_status', 'code' => 'post_status_not_applied');
            }
        }

        // Apply the SEO values to the active SEO plugin(s) — not handled by
        // wp_restore_post_revision(). A write a plugin refused is reported in
        // seo_failed, and seo_applied is then false.
        $seo_failed = array();
        foreach (array('seo_title' => $seo_title, 'seo_description' => $seo_desc) as $field => $value) {
            if ('' === $value) {
                continue;
            }
            $failures = $this->write_seo_field($parent_id, $field, $value);
            if (!empty($failures)) {
                $seo_failed[$field] = $failures;
            }
        }

        // Apply field deletions — stored by handle_create_revision() when the AI
        // passed fields_to_delete. delete_post_meta removes the custom value entirely,
        // causing Rank Math / Yoast to revert to their template fallback (e.g. excerpt
        // as source for meta description). update_post_meta('', ...) does NOT achieve
        // this — it writes an empty string which plugins treat as "custom value = empty".
        $delete_raw      = (string) get_metadata('post', $revision_id, '_wp2ai_fields_to_delete', true);
        $fields_to_delete = !empty($delete_raw)
            ? array_filter(array_map('trim', explode(',', $delete_raw)))
            : array();

        foreach ($fields_to_delete as $field) {
            switch ($field) {
                case 'seo_title':
                case 'seo_description':
                    // '' clears the post's own value: the SEO plugin falls back
                    // to its template.
                    $failures = $this->write_seo_field($parent_id, $field, '');
                    if (!empty($failures)) {
                        $seo_failed[$field] = $failures;
                    }
                    break;
                case 'excerpt':
                    // excerpt is a post field, not a meta — clear via wp_update_post,
                    // as wp2ai's own write (mark_own_write_revision()).
                    self::$wp2ai_saving = true;
                    try {
                        $cleared = wp_update_post(array('ID' => $parent_id, 'post_excerpt' => ''));
                    } finally {
                        self::$wp2ai_saving = false;
                    }
                    if (is_wp_error($cleared) || 0 === (int) $cleared) {
                        $not_applied[] = array('field' => 'excerpt', 'code' => 'excerpt_not_cleared');
                    }
                    break;
            }
        }

        // Restore builder metas from the revision to the live post.
        // wp_restore_post_revision() only restores core post fields; builder JSON metas
        // must be applied manually. Only apply if the revision has patched data — if absent,
        // the live post already has the correct builder data.
        $el_data = get_metadata('post', $revision_id, '_elementor_data', true);
        if (!empty($el_data)) {
            // Decode → re-encode → wp_slash: mirrors Elementor's own save convention
            // update_post_meta($id, '_elementor_data', wp_slash(wp_json_encode($elements))).
            // The revision snapshot may carry extra or missing slashes depending on
            // how it was created. Decode + re-encode normalises to clean JSON before
            // writing, guaranteeing a format Elementor can parse. Same pattern as
            // handle_post_blocks. Falls back to repair_elementor_json if decode fails.
            $el_decoded = json_decode( $el_data, true );
            if ( ! is_array( $el_decoded ) ) {
                // Try to repair a corrupted snapshot before giving up.
                $repaired = $this->repair_elementor_json( $el_data );
                $el_decoded = json_decode( $repaired, true );
            }
            if ( is_array( $el_decoded ) ) {
                // What the revision changes is cleaned before the live write —
                // covering revisions created before this cleaning existed — while the
                // untouched rest of the page is left exactly as the user built it.
                $live_el    = json_decode( $this->get_elementor_json( $parent_id ), true );
                $live_el    = is_array( $live_el ) ? $live_el : array();
                // Strings a pre-0.6.67 revision stored with lost escapes keep their
                // live value instead of re-corrupting the page.
                $el_decoded = $this->keep_live_over_lost_escapes( $el_decoded, $live_el );
                $el_decoded = $this->sanitize_changed_markup( $el_decoded, $live_el );

                // Stored exactly as built, so Elementor's REST sanitizer does not
                // rewrite the untouched rest of the page, and read back — see
                // put_elementor_data(). An encode failure writes nothing, as before.
                $el_outcome = $this->put_elementor_data( $parent_id, $el_decoded );
                if ( $el_outcome === 'blocked' ) {
                    $error = $this->elementor_write_error( $el_outcome )->get_data();
                    return new WP_REST_Response( array_merge( is_array( $error ) ? $error : array(), array(
                        'wp_revision_id' => $revision_id,
                        'wp_post_id'     => $parent_id,
                        'fields_applied' => $fields_changed,
                        'seo_applied'    => !empty($seo_title) || !empty($seo_desc),
                    ) ), 409 );
                }
                if ( $el_outcome === 'stored' || $el_outcome === 'altered' ) {
                    // Elementor caches the rendered HTML of every element in
                    // _elementor_element_cache and only invalidates it inside
                    // Document::save() — a method this plugin bypasses by writing
                    // _elementor_data directly. Without this deletion the front-end
                    // keeps serving the HTML from before the correction until the
                    // cache TTL expires, so a validated revision looks applied
                    // everywhere except on the page the visitor actually sees.
                    // Unlike _elementor_css this deletion carries no risk: it only
                    // forces a re-render from the existing _elementor_data and changes
                    // no stylesheet filename, so no cached HTML can end up pointing at
                    // a CSS file that no longer exists.
                    delete_post_meta( $parent_id, '_elementor_element_cache' );
                }
                // Rewritten by something else on save: the render cache is already
                // invalidated above, and the caller is told the edit did not land
                // as built.
                if ( $el_outcome === 'altered' ) {
                    $error = $this->elementor_write_error( $el_outcome )->get_data();
                    return new WP_REST_Response( array_merge( is_array( $error ) ? $error : array(), array(
                        'wp_revision_id' => $revision_id,
                        'wp_post_id'     => $parent_id,
                        'fields_applied' => $fields_changed,
                        'seo_applied'    => !empty($seo_title) || !empty($seo_desc),
                    ) ), 409 );
                }
                // If wp_json_encode fails: leave live _elementor_data untouched,
                // and say so.
                if ( $el_outcome === 'encode_failed' ) {
                    $not_applied[] = array('field' => 'elementor_data', 'code' => 'elementor_encode_failed');
                }
            } elseif ( empty( $fields_changed ) || in_array( 'elementor_data', $fields_changed, true ) ) {
                // Both decode attempts failed: leave live _elementor_data untouched
                // rather than writing garbage that would silently break the page,
                // and say so when the revision changes it.
                $not_applied[] = array('field' => 'elementor_data', 'code' => 'elementor_data_undecodable');
            }
        }

        $bricks_data = get_metadata('post', $revision_id, '_bricks_page_content_2', true);
        if (!empty($bricks_data)) {
            // Revisions written from 0.6.133 on hold the PHP array Bricks reads;
            // revisions still pending from earlier versions hold a JSON string.
            $bricks_decoded = is_array( $bricks_data ) ? $bricks_data : json_decode( (string) $bricks_data, true );
            if ( ! is_array( $bricks_decoded ) ) {
                // No repair fallback for Bricks yet, unlike Elementor above.
                // repair_elementor_json()'s transformation is textual and would
                // technically apply to any JSON carrying HTML, but it has only ever
                // been exercised against Elementor payloads: a repair that yields
                // syntactically valid yet semantically wrong JSON would be written
                // straight to the live Bricks page. TODO: add repair_bricks_json()
                // once the corruption patterns seen on real Bricks data are known.
                //
                // Until then, fail loudly. Silently skipping the write made the user
                // believe their validated correction had been applied while the live
                // page still held the old content.
                //
                // The post fields (title / content / excerpt) and the SEO metas have
                // already been applied at this point, so they are reported back —
                // only the Bricks payload was rejected.
                return new WP_REST_Response($this->with_removed_elements(array(
                    'success'        => false,
                    'error'          => array(
                        'code'    => 'bricks_data_undecodable',
                        'message' => "The Bricks payload stored on revision {$revision_id} is not valid JSON. "
                                   . 'The live page content was left untouched to avoid writing corrupt data. '
                                   . 'Once the page is saved again in the Bricks editor, the write is accepted.',
                    ),
                    'wp_revision_id' => $revision_id,
                    'wp_post_id'     => $parent_id,
                    'fields_applied' => $fields_changed,
                    'seo_applied'    => !empty($seo_title) || !empty($seo_desc),
                )), 422);
            }

            // Same as Elementor above: only what the revision changes is cleaned.
            $live_bricks    = $this->get_bricks_elements( $parent_id, 'content' );
            $bricks_decoded = $this->keep_live_over_lost_escapes( $bricks_decoded, $live_bricks );
            $bricks_decoded = $this->sanitize_changed_markup( $bricks_decoded, $live_bricks );

            // Nothing to apply when the revision only carries a snapshot of the
            // live elements; otherwise write the array and fail loudly if Bricks
            // did not store it as sent. The post fields and SEO metas above are
            // already applied and are reported back.
            if ( serialize( $bricks_decoded ) !== serialize( $this->get_bricks_elements( $parent_id, 'content' ) ) ) {
                $outcome = $this->put_bricks_elements( $parent_id, $bricks_decoded, 'content' );
                if ( $outcome !== 'stored' ) {
                    $error = $this->bricks_write_error( $outcome, 'live post' )->get_data();
                    return new WP_REST_Response( array_merge( is_array( $error ) ? $error : array(), array(
                        'success'        => false,
                        'wp_revision_id' => $revision_id,
                        'wp_post_id'     => $parent_id,
                        'fields_applied' => $fields_changed,
                        'seo_applied'    => !empty($seo_title) || !empty($seo_desc),
                    ) ), 409 );
                }
            }
        }

        $this->take_unmarked_write_revisions($rollback_not_written);
        $code = null;
        if (!empty($not_applied)) {
            $code = 'apply_incomplete';
        } elseif (!empty($rollback_not_written)) {
            $code = 'rollback_state_not_written';
        } elseif (!empty($seo_failed)) {
            $code = 'seo_write_failed';
        }
        $apply_response = array(
            'success'              => empty($not_applied) && empty($seo_failed) && empty($rollback_not_written),
            'wp_revision_id'       => $revision_id,
            'wp_post_id'           => $parent_id,
            'post_url'             => get_permalink($parent_id),
            'seo_applied'          => (!empty($seo_title) || !empty($seo_desc)) && empty($seo_failed),
            'seo_failed'           => !empty($seo_failed) ? $seo_failed : null,
            // What the revision holds that did not reach the live post.
            'not_applied'          => !empty($not_applied) ? $not_applied : null,
            'code'                 => $code,
            // Revision ID of the pre-apply live state — stored by MCP in action_logs
            // so this apply action can be rolled back via wp_restore_post_revision().
            'pre_action_revision_id' => $pre_apply_revision_id,
        );
        // The undo state the rollback revision lacks, or a missing mark: its
        // undo will not put back the SEO and Bricks state, or will be refused.
        if (!empty($rollback_not_written)) {
            $apply_response['not_written'] = $rollback_not_written;
        }
        return new WP_REST_Response($this->with_removed_elements($apply_response), 200);
    }

    /**
     * Deletes a WordPress revision without touching the live post.
     *
     * Called by Flutter when the user taps "Rejeter" on a pending_publications item.
     * The live post remains completely unchanged.
     *
     * @param WP_REST_Request $request REST request with revision_id route param.
     * @return WP_REST_Response
     */
    public function handle_delete_revision($request)
    {
        $revision_id = (int) $request->get_param('revision_id');
        $revision    = wp_get_post_revision($revision_id);

        if (!$revision) {
            // Already deleted or never existed — treat as success (idempotent)
            return new WP_REST_Response(array(
                'success'        => true,
                'wp_revision_id' => $revision_id,
                'message'        => 'Revision not found (may have already been deleted).',
            ), 200);
        }

        $parent_id = (int) $revision->post_parent;

        // wp_delete_post_revision() removes the revision post and its meta.
        // The parent post is NOT touched.
        $result = wp_delete_post_revision($revision_id);

        if (is_wp_error($result)) {
            return $this->error_response(
                'revision_delete_failed',
                'Failed to delete revision: ' . $result->get_error_message(),
                500
            );
        }

        return new WP_REST_Response(array(
            'success'        => true,
            'wp_revision_id' => $revision_id,
            'wp_post_id'     => $parent_id,
        ), 200);
    }

    /**
     * Removes UNDISPLAYED_ELEMENTS with their content, UNDISPLAYED_VOID_ELEMENTS
     * and any leftover closing tag of these, from markup wp2ai is about to
     * write. Each element removed is counted in $removed_elements.
     *
     * An element left open (<style> with no </style>) would hide, in a
     * browser, everything after it, and cutting the content there would lose
     * text the AI meant to write: it is not cleaned but refused, by a
     * WP2AI_Unclosed_Element_Exception, before anything is written.
     *
     * @param string $value Markup.
     * @return string
     * @throws WP2AI_Unclosed_Element_Exception When an element of
     *         UNDISPLAYED_ELEMENTS is opened and never closed.
     */
    private function remove_undisplayed_elements($value)
    {
        $paired = implode('|', self::UNDISPLAYED_ELEMENTS);
        $single = implode('|', self::UNDISPLAYED_VOID_ELEMENTS);
        $any    = $paired . '|' . $single;
        $count  = function ($m) {
            $tag = strtolower($m[1]);
            $this->removed_elements[$tag] = (isset($this->removed_elements[$tag]) ? $this->removed_elements[$tag] : 0) + 1;
            return '';
        };

        // Repeat until stable, so a tag rebuilt by a removal (<scr<script></script>ipt>)
        // is caught on the next pass.
        do {
            $before = $value;
            $value  = (string) preg_replace_callback('#<(' . $paired . ')\b[^>]*>.*?</\1\s*>#is', $count, $value);
            $value  = (string) preg_replace_callback('#<(' . $single . ')\b[^>]*>#i', $count, $value);
        } while ($value !== $before);

        // Opened and never closed: refused, not cut.
        if (preg_match('#<(' . $paired . ')\b[^>]*>#i', $value, $open)) {
            throw new WP2AI_Unclosed_Element_Exception(esc_html(strtolower($open[1])));
        }
        // A closing tag with nothing to close is only a stray tag.
        return (string) preg_replace('#</(' . $any . ')\s*>#i', '', $value);
    }

    /**
     * wp_kses_post() for content written by wp2ai: the elements of
     * remove_undisplayed_elements() and the rest of sanitize_written_markup()
     * go first, with their content, then kses as before.
     *
     * @param string $content Markup.
     * @return string
     */
    private function kses_written_content($content)
    {
        return wp_kses_post((string) $this->sanitize_written_markup((string) $content));
    }

    /**
     * The elements removed from the content written during this request, and
     * resets the count: a list of {"tag": lowercase element name, "count":
     * occurrences removed}, one entry per element type, empty when nothing
     * was removed.
     *
     * @return array<int, array{tag: string, count: int}>
     */
    private function take_removed_elements()
    {
        $list = array();
        foreach ($this->removed_elements as $tag => $n) {
            $list[] = array('tag' => strtolower((string) $tag), 'count' => (int) $n);
        }
        $this->removed_elements = array();
        return $list;
    }

    /**
     * Adds removed_elements (take_removed_elements()) at the top level of a
     * write endpoint's response, only when something was removed — the
     * contract with wp2ai-mcp, which tells the AI what did not reach the page:
     * the field is absent otherwise.
     *
     * @param array $response Response data.
     * @return array
     */
    private function with_removed_elements(array $response)
    {
        $removed = $this->take_removed_elements();
        if (!empty($removed)) {
            $response['removed_elements'] = $removed;
        }
        return $response;
    }

    /**
     * The message of a write refused for an element never closed, written for
     * the AI to act on, and logged: on the cron path it is the only trace.
     *
     * @param WP2AI_Unclosed_Element_Exception $e     Refusal.
     * @param string                          $where Route or path, for the log.
     * @return string
     */
    private function unclosed_element_message(WP2AI_Unclosed_Element_Exception $e, $where)
    {
        $tag     = $e->get_tag();
        $message = "The content holds a <{$tag}> element that is never closed (no </{$tag}>). Nothing was written and the page is unchanged. "
            . "The write is accepted once the element is closed with </{$tag}> or removed — a <{$tag}> is never displayed and is removed from written content anyway.";
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
        error_log(sprintf('wp2ai: write refused (%s) — unclosed <%s> element in the content written by the AI. Nothing was written.', $where, $tag));
        return $message;
    }

    /**
     * The element named by an unclosed_element WP_Error, for the error of a
     * response: array('element' => name), or an empty array for any other
     * error.
     *
     * @param WP_Error $error Error returned by execute_update_post().
     * @return array
     */
    private function error_element(WP_Error $error)
    {
        $data = $error->get_error_data();
        return ('unclosed_element' === $error->get_error_code() && is_array($data) && isset($data['element']))
            ? array('element' => (string) $data['element'])
            : array();
    }

    /**
     * Turns a WP2AI_Unclosed_Element_Exception thrown while a wp2ai route ran
     * into its refusal: HTTP 422, error code unclosed_element and the element
     * name, logged. Hooked to rest_dispatch_request, where it runs the route's
     * own callback (permissions were checked already): the exception is thrown
     * while the write is prepared, before any write, so nothing has been
     * written and the site is unchanged.
     *
     * @param mixed           $result  Null, or a result another filter set.
     * @param WP_REST_Request $request Request.
     * @param string          $route   Matched route.
     * @param array           $handler Route handler.
     * @return mixed
     */
    public function dispatch_refusing_unclosed_elements($result, $request, $route, $handler)
    {
        if (null !== $result || 0 !== strpos((string) $route, '/' . self::NAMESPACE . '/') || empty($handler['callback']) || !is_callable($handler['callback'])) {
            return $result;
        }
        try {
            return $this->run_with_write_id($request, function () use ($request, $handler) {
                return $this->run_write_route($request, $handler);
            });
        } catch (WP2AI_Unclosed_Element_Exception $e) {
            $this->removed_elements = array();
            return $this->error_response('unclosed_element', $this->unclosed_element_message($e, (string) $route), 422, array('element' => $e->get_tag()));
        }
    }

    /**
     * Runs the cleaning a write will apply, before the write, only to find an
     * element never closed: a WP2AI_Unclosed_Element_Exception goes up to the
     * caller. For handlers that write something (a rollback revision, the
     * post fields) before they clean the rest. The removal count is left as
     * it was, so the real cleaning counts each removal once.
     *
     * @param callable $clean Calls the same cleaning on the same input.
     * @return void
     * @throws WP2AI_Unclosed_Element_Exception
     */
    private function preflight_written_markup(callable $clean)
    {
        $counted = $this->removed_elements;
        try {
            $clean();
        } finally {
            $this->removed_elements = $counted;
        }
    }

    /**
     * Removes dangerous markup from content wp2ai is about to write — a string,
     * or every string of a builder tree.
     *
     * Applied where wp2ai builds what it writes (patch-content, create-revision,
     * apply-revision), for revisions and live posts alike. It does not rely on
     * the builders' own sanitizers: Elementor's runs only on REST writes to the
     * live post of an Elementor-enabled post type — not on revisions, not from
     * wp-cli or cron (register_meta sanitize_callback on rest_api_init,
     * modules/wp-rest/classes/elementor-post-meta.php) — and Bricks' only for
     * users without unfiltered_html.
     *
     * Deliberately targeted rather than wp_kses_post(): kses rewrites HTML
     * comments and everything it does not know, which corrupts Gutenberg block
     * delimiters and the HTML carried in their JSON attributes. Only what can run
     * code, load foreign content or was never meant to be shown is removed:
     *   - the elements of remove_undisplayed_elements() — script, style,
     *     noscript, template, title, iframe, frameset, noframes, object,
     *     noembed, applet with their content; the void embed, frame, base,
     *     meta and link tags; each removal is counted for the response
     *     (take_removed_elements());
     *   - on* event-handler and srcdoc attributes;
     *   - javascript:, vbscript: and non-image data: URLs in href / src /
     *     action / formaction / xlink:href.
     * Everything else — comments, block delimiters, ordinary markup — is kept
     * byte for byte.
     *
     * @param mixed $value String, or array walked recursively; other types are
     *                     returned unchanged.
     * @return mixed
     */
    private function sanitize_written_markup($value)
    {
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = $this->sanitize_written_markup($item);
            }
            return $value;
        }

        if (!is_string($value) || strpos($value, '<') === false) {
            return $value;
        }

        $value = $this->remove_undisplayed_elements($value);

        return (string) preg_replace_callback(
            '#<[a-z][^>]*>#i',
            function ($m) {
                $tag = $m[0];

                // Event handlers and srcdoc, whatever their quoting (including the
                // backslash-escaped quotes of HTML carried inside block JSON).
                $tag = (string) preg_replace(
                    '#\s(?:on[a-z]+|srcdoc)\s*=\s*(?:\\\\?"[^"]*\\\\?"|\'[^\']*\'|[^\s>]+)#i',
                    '',
                    $tag
                );

                // Script-bearing URL schemes, checked on the entity-decoded,
                // whitespace-stripped value so encoded variants are caught too.
                return (string) preg_replace_callback(
                    '#(\s(?:href|src|action|formaction|xlink:href)\s*=\s*)(\\\\?"[^"]*\\\\?"|\'[^\']*\'|[^\s>]+)#i',
                    function ($a) {
                        $url = html_entity_decode(trim($a[2], "\"'\\"), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                        $url = strtolower((string) preg_replace('#[\s\x00-\x1f]+#', '', $url));
                        if (preg_match('#^(?:javascript|vbscript):#', $url)
                            || (strpos($url, 'data:') === 0 && strpos($url, 'data:image/') !== 0)) {
                            return '';
                        }
                        return $a[0];
                    },
                    $tag
                );
            },
            $value
        );
    }

    /**
     * Restores the \uXXXX escapes a string lost when its JSON went through
     * update_metadata() without wp_slash() — "passionnu00e9s" for
     * "passionnés". Surrogate pairs (emoji) are restored too. Returns the
     * string unchanged when it holds no such sequence.
     *
     * @param string $value String from builder data.
     * @return string
     */
    private function restore_lost_unicode_escapes($value)
    {
        if (!is_string($value) || !preg_match('/u[0-9a-fA-F]{4}/', $value)) {
            return $value;
        }

        // Re-escape as a JSON string literal, give the bare uXXXX sequences their
        // backslash back — a sequence already escaped (\uXXXX, \\uXXXX) is left
        // alone by the lookbehind — and let json_decode() rebuild the text.
        $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            return $value;
        }
        $json    = (string) preg_replace('/(?<!\\\\)u([0-9a-fA-F]{4})/', '\\\\u$1', $json);
        $decoded = json_decode($json);

        return is_string($decoded) ? $decoded : $value;
    }

    /**
     * Flags, for get_blocks, a stored text that most likely lost its \uXXXX
     * escapes to the unslashed writes of earlier versions: a letter directly
     * followed by uXXXX in the ranges wp_json_encode() escapes accented letters
     * and typographic punctuation into (u0080-u00ff, u2000-u20ff).
     * Only a flag with the restored text for the caller to confirm and write
     * back — never corrected silently, a heuristic has no live value to prove it.
     *
     * @param string $value Stored text.
     * @return string|null Restored text when the pattern is found, else null.
     */
    private function suspected_lost_escapes($value)
    {
        if (!is_string($value) || !preg_match('/\p{L}u(?:00[89a-fA-F][0-9a-fA-F]|20[0-9a-fA-F]{2})/u', $value)) {
            return null;
        }
        $restored = $this->restore_lost_unicode_escapes($value);
        return ($restored !== $value) ? $restored : null;
    }

    /**
     * Keeps the live value of every string of a builder tree that differs from
     * it only by escapes lost to the unslashed revision writes of earlier
     * versions.
     *
     * Before 0.6.67 / 0.6.68, patch-content and create-revision stored the
     * revision's builder JSON — including the snapshot of the untouched live
     * data — through update_metadata() without wp_slash(), which unslashes:
     * every é became u00e9, and validating the revision wrote that onto the
     * live page. A revision created then and applied now would do the same, as
     * the corrupted string differs from the live one and reads as a change.
     * A string whose restored form equals the live value is that corruption,
     * not an edit, so the live value is kept. A string the revision really
     * changed carries the same damage; since 0.6.67 revisions are written with
     * literal UTF-8 (JSON_UNESCAPED_UNICODE), so a letter followed by
     * u00XX / u20XX in revision data can only be a lost escape, and it is
     * restored (suspected_lost_escapes()). Anything else is left as it is.
     *
     * @param mixed $new  Tree from the revision.
     * @param mixed $live Live tree at the same position.
     * @return mixed
     */
    private function keep_live_over_lost_escapes($new, $live)
    {
        if (is_string($new)) {
            if (is_string($live) && $new !== $live && $this->restore_lost_unicode_escapes($new) === $live) {
                return $live;
            }
            $restored = $this->suspected_lost_escapes($new);
            return ($restored !== null) ? $restored : $new;
        }
        if (!is_array($new)) {
            return $new;
        }

        $live       = is_array($live) ? $live : array();
        $live_by_id = array();
        foreach ($live as $item) {
            if (is_array($item) && isset($item['id']) && is_scalar($item['id'])) {
                $live_by_id[(string) $item['id']] = $item;
            }
        }

        foreach ($new as $key => $item) {
            if (is_array($item) && isset($item['id']) && is_scalar($item['id']) && !empty($live_by_id)) {
                $counterpart = isset($live_by_id[(string) $item['id']]) ? $live_by_id[(string) $item['id']] : null;
            } else {
                $counterpart = array_key_exists($key, $live) ? $live[$key] : null;
            }
            $new[$key] = $this->keep_live_over_lost_escapes($item, $counterpart);
        }

        return $new;
    }

    /**
     * Applies sanitize_written_markup() to the strings of a builder tree that
     * differ from the live tree — the part wp2ai is writing — and to nothing else.
     *
     * Builder payloads are whole trees: next to the widget a patch changes they
     * carry every untouched widget of the page, including markup the site owner
     * placed deliberately (an HTML widget's tracking script, a video iframe in a
     * rich text). Cleaning those would silently rewrite content wp2ai never
     * touched, so they are compared to the live value and kept when identical.
     *
     * Element lists are aligned on their 'id' (Elementor widgets, Bricks
     * elements), so an insertion or deletion does not shift the comparison;
     * other arrays are aligned on their keys. A string with no live counterpart
     * is new, and is cleaned.
     *
     * @param mixed $new  Tree about to be written.
     * @param mixed $live Live tree at the same position (null when none).
     * @return mixed
     */
    private function sanitize_changed_markup($new, $live)
    {
        if (is_string($new)) {
            return ($new === $live) ? $new : $this->sanitize_written_markup($new);
        }
        if (!is_array($new)) {
            return $new;
        }

        $live      = is_array($live) ? $live : array();
        $live_by_id = array();
        foreach ($live as $item) {
            if (is_array($item) && isset($item['id']) && is_scalar($item['id'])) {
                $live_by_id[(string) $item['id']] = $item;
            }
        }

        foreach ($new as $key => $item) {
            if (is_array($item) && isset($item['id']) && is_scalar($item['id']) && !empty($live_by_id)) {
                $counterpart = isset($live_by_id[(string) $item['id']]) ? $live_by_id[(string) $item['id']] : null;
            } else {
                $counterpart = array_key_exists($key, $live) ? $live[$key] : null;
            }
            $new[$key] = $this->sanitize_changed_markup($item, $counterpart);
        }

        return $new;
    }

    // ─── Endpoint: create-draft ──────────────────────────────────────────────

    /**
     * Creates a new draft post, or copies an existing post as a new draft.
     *
     * When route param post_id is provided, the existing post's title, content,
     * and post_type are copied as a starting point. Builder metas (Elementor, Bricks)
     * are NOT copied — the draft starts with blank content for full rewrites.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function handle_create_draft($request)
    {
        $source_post_id = (int) ($request->get_param('post_id') ?? 0);
        $body           = $request->get_json_params() ?? array();
        $title          = isset($body['title'])     ? sanitize_text_field($this->remove_undisplayed_elements((string) $body['title'])) : '';
        $post_type      = isset($body['post_type']) ? sanitize_key((string) $body['post_type'])    : 'post';

        // A product draft is created by WooCommerce's CRUD, never by
        // wp_insert_post(): requested as post_type product, or from a source
        // that is a product (or a variation, refused there).
        $source_type = $source_post_id > 0 ? get_post_type($source_post_id) : false;
        if ('product' === $post_type || array_key_exists('product_type', $body) || in_array($source_type, array('product', 'product_variation'), true)) {
            return $this->create_product_draft($source_post_id, $body, $title);
        }

        // Allowed post types for safety
        $allowed_types = array('post', 'page');
        if (!in_array($post_type, $allowed_types, true)) {
            $post_type = 'post';
        }

        $new_post = array(
            'post_status' => 'draft',
            'post_type'   => $post_type,
        );

        if ($source_post_id > 0) {
            $source = get_post($source_post_id);
            if (!$source) {
                return $this->error_response('post_not_found', "Source post {$source_post_id} not found.", 404);
            }
            // Copy basic fields from source post as starting point
            $new_post['post_title']   = !empty($title) ? $title : (string) $source->post_title . ' (copie)';
            // Set post_name immediately so wp_posts_index never stores an empty slug.
            // WordPress only auto-generates post_name on publication; programmatic drafts
            // created without post_name get post_name='' in the DB, which causes the
            // evaluate_content slug_not_optimized rule to fire a false positive alert.
            $new_post['post_name']    = sanitize_title($new_post['post_title']);
            $new_post['post_type']    = $source->post_type;
            // Deliberate: on a block-editor site the draft holds a single empty
            // paragraph, so get_blocks detects editor_type=gutenberg on the new
            // post; without block markers it would read as a Classic Editor post.
            // That exact content is the blank draft is_blank_gutenberg_draft()
            // recognises: the one block-editor post on which edit_blocks accepts
            // replace_all, which writes the draft's full content in one call.
            // Once the draft has content, replace_all is refused there. Keep the
            // placeholder and that test in step.
            // Only injected when Gutenberg is the active editor for this post type —
            // use_block_editor_for_post_type() returns false when the Classic Editor
            // plugin is installed and forces Classic mode.
            $use_gutenberg       = function_exists('use_block_editor_for_post_type')
                && use_block_editor_for_post_type($new_post['post_type']);
            $gutenberg_placeholder = $use_gutenberg
                ? '<!-- wp:paragraph --><p></p><!-- /wp:paragraph -->'
                : '';
            $new_post['post_content'] = $gutenberg_placeholder;
        } else {
            $new_post['post_title']   = !empty($title) ? $title : 'Nouveau brouillon';
            // Set post_name immediately — same rationale as the source branch above.
            $new_post['post_name']    = sanitize_title($new_post['post_title']);
            // Same deliberate empty-paragraph placeholder as the source branch above.
            $use_gutenberg       = function_exists('use_block_editor_for_post_type')
                && use_block_editor_for_post_type($post_type);
            $new_post['post_content'] = $use_gutenberg
                ? '<!-- wp:paragraph --><p></p><!-- /wp:paragraph -->'
                : '';
        }

        $new_post_id = wp_insert_post($new_post, true);

        if (is_wp_error($new_post_id)) {
            return $this->error_response('draft_create_failed', $new_post_id->get_error_message(), 500);
        }

        return new WP_REST_Response($this->with_removed_elements(array(
            'success'        => true,
            'wp_post_id'     => (int) $new_post_id,
            'post_title'     => $new_post['post_title'],
            'post_type'      => $new_post['post_type'],
            'source_post_id' => $source_post_id ?: null,
            'preview_url'    => get_preview_post_link($new_post_id),
        )), 201);
    }
}

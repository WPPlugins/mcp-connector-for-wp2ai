<?php
/**
 * Rollback: rollback points and states, the rollback endpoint and the undo of term operations.
 *
 * Part of WP2AI_REST_API (includes/class-wp2ai-rest-api.php), which holds
 * the constants and the state this code uses.
 */

if (! defined('ABSPATH')) {
    exit;
}

trait WP2AI_Rollback_Module
{
    /**
     * Saves the revision wp2ai rolls a post back to before changing it, and
     * returns its ID.
     *
     * wp_save_post_revision() creates no revision when the latest one already
     * holds the post's current title, content and excerpt: it returns null.
     * That latest revision is then the post's state before the change, and is
     * returned instead — once checked against the post, builder data included,
     * since restoring a revision that differs would lose work. When it does
     * differ, a new revision is forced, as Bricks does for its own saves.
     *
     * The state stored with it (store_rollback_state()) and the mark of a
     * revision it creates (mark_rollback_point()) that do not land are
     * recorded in $not_written as {meta, code}: the revision is kept, but its
     * undo will not put back the SEO and Bricks state, or the undo of an
     * earlier action will be refused.
     *
     * @param int   $post_id     Post ID.
     * @param array $not_written Receives the undo state not stored.
     * @return int|null Revision ID, or null when revisions are disabled for the post.
     */
    private function save_rollback_revision($post_id, array &$not_written = array())
    {
        $state       = $this->rollback_state($post_id);
        $revision_id = wp_save_post_revision($post_id);
        if (!is_wp_error($revision_id) && $revision_id) {
            $this->store_rollback_state((int) $revision_id, $state, $not_written);
            $this->mark_rollback_point((int) $revision_id, $not_written);
            return (int) $revision_id;
        }

        $post = get_post($post_id);
        if (!$post || !wp_revisions_enabled($post)) {
            return null;
        }

        $latest = wp_get_post_revisions($post_id, array(
            'numberposts' => 1,
            'orderby'     => 'ID',
            'order'       => 'DESC',
        ));
        $latest = !empty($latest) ? reset($latest) : null;
        // Reused only when it also holds the same SEO and Bricks state: an
        // earlier action that changed only those has its own state on it.
        if ($latest && $this->revision_matches_post($latest, $post)) {
            $stored = get_metadata('post', (int) $latest->ID, self::ROLLBACK_STATE_META, true);
            if (!is_array($stored) || $stored === $state) {
                $this->store_rollback_state((int) $latest->ID, $state, $not_written);
                return (int) $latest->ID;
            }
        }

        add_filter('wp_save_post_revision_check_for_changes', '__return_false');
        try {
            $revision_id = wp_save_post_revision($post_id);
        } finally {
            remove_filter('wp_save_post_revision_check_for_changes', '__return_false');
        }
        if (is_wp_error($revision_id) || !$revision_id) {
            return null;
        }
        $this->store_rollback_state((int) $revision_id, $state, $not_written);
        $this->mark_rollback_point((int) $revision_id, $not_written);
        return (int) $revision_id;
    }

    /**
     * Marks a revision save_rollback_revision() created itself: a copy of the
     * post as it was just before a wp2ai write, never an edit. The undo guard
     * counts it as wp2ai's, so a later wp2ai write does not block the undo of
     * an earlier one. A revision it reuses is not marked: it may be the one a
     * person's edit created. A mark that did not land is recorded in
     * $not_written: the guard would take the revision for a human edit.
     *
     * @param int   $revision_id Revision just created.
     * @param array $not_written Receives {meta, code}.
     * @return void
     */
    private function mark_rollback_point($revision_id, array &$not_written = array())
    {
        $this->note_revision_meta(update_metadata('post', (int) $revision_id, '_wp2ai_rollback_point', '1'), (int) $revision_id, '_wp2ai_rollback_point', '1', $not_written);
    }

    /**
     * The SEO title and description wp2ai writes and the Bricks data (content,
     * header, footer, editor mode), as stored on the post: meta key => value,
     * null when absent. Restored by the revision undo
     * (restore_rollback_state()).
     *
     * The Yoast and Rank Math keys are always kept, as before 0.6.140. The SEO
     * plugins wp2ai writes now that keep their values elsewhere than in their
     * own post meta (All in One SEO, Squirrly) are kept under
     * ROLLBACK_SEO_STATE_KEY: plugin => {seo_title, seo_description}, each
     * the post's own value ('' when none), read by read_seo_own_value(). An
     * active plugin whose value cannot be read is left out, logged: its undo
     * then leaves it as it is rather than writing a guess.
     *
     * @param int $post_id Post ID.
     * @return array<string, mixed>
     */
    private function rollback_state($post_id)
    {
        $keys = array('_yoast_wpseo_title', '_yoast_wpseo_metadesc', 'rank_math_title', 'rank_math_description');
        foreach ($this->active_seo_write_targets() as $plugin) {
            if (isset(self::SEO_META_KEYS[$plugin])) {
                $keys[] = self::SEO_META_KEYS[$plugin]['seo_title'];
                $keys[] = self::SEO_META_KEYS[$plugin]['seo_description'];
            }
        }
        foreach (self::BRICKS_AREA_META_KEYS as $key) {
            $keys[] = $key;
        }
        $keys[] = '_bricks_editor_mode';

        $state = array();
        foreach (array_unique($keys) as $key) {
            $state[$key] = metadata_exists('post', (int) $post_id, $key) ? get_post_meta((int) $post_id, $key, true) : null;
        }

        $stores = array();
        foreach ($this->active_seo_write_targets() as $plugin) {
            if (isset(self::SEO_META_KEYS[$plugin])) {
                continue;
            }
            $values = array();
            foreach (array('seo_title', 'seo_description') as $field) {
                $value = $this->read_seo_own_value($plugin, (int) $post_id, $field);
                if (is_wp_error($value)) {
                    continue 2;
                }
                $values[$field] = $value;
            }
            $stores[$plugin] = $values;
        }
        if (!empty($stores)) {
            $state[self::ROLLBACK_SEO_STATE_KEY] = $stores;
        }
        return $state;
    }

    /**
     * Stores rollback_state() on the rollback revision, slashed as
     * update_metadata() unslashes it, and records it in $not_written when it
     * did not land.
     *
     * @param int   $revision_id Rollback revision.
     * @param array $state       rollback_state().
     * @param array $not_written Receives {meta, code}.
     * @return void
     */
    private function store_rollback_state($revision_id, array $state, array &$not_written = array())
    {
        $this->put_revision_meta((int) $revision_id, self::ROLLBACK_STATE_META, $state, $not_written);
    }

    /**
     * Whether a meta write left the value it was given. update_metadata()
     * returns false both when the write failed and when the value stored was
     * already that one: the second is told apart by reading the value back,
     * so an unchanged value never counts as a failure.
     *
     * @param mixed  $result    What update_metadata() or update_post_meta() returned.
     * @param string $meta_type Meta type ('post').
     * @param int    $object_id Object ID.
     * @param string $key       Meta key.
     * @param mixed  $expected  The value meant to be stored, unslashed.
     * @return bool
     */
    private function meta_write_landed($result, $meta_type, $object_id, $key, $expected)
    {
        if (false !== $result) {
            return true;
        }
        if (!metadata_exists($meta_type, (int) $object_id, $key)) {
            return false;
        }
        $stored = get_metadata($meta_type, (int) $object_id, $key, true);
        if (is_scalar($expected)) {
            return is_scalar($stored) && (string) $stored === (string) $expected;
        }
        return maybe_serialize($stored) === maybe_serialize($expected);
    }

    /**
     * Whether a post now holds exactly the terms it was given. WordPress does
     * not report a relationship it failed to insert or delete:
     * wp_set_object_terms() returns the term IDs either way, so the terms are
     * read back. IDs that are not terms of the taxonomy are skipped, as
     * WordPress skips them; an empty category list leaves the default
     * category or none.
     *
     * @param int    $post_id  Post.
     * @param string $taxonomy Taxonomy slug.
     * @param int[]  $term_ids Term IDs written.
     * @return bool
     */
    private function terms_landed($post_id, $taxonomy, array $term_ids)
    {
        $expected = array();
        foreach ($term_ids as $id) {
            if ((int) $id > 0 && term_exists((int) $id, $taxonomy)) {
                $expected[] = (int) $id;
            }
        }
        $expected = array_values(array_unique($expected));
        sort($expected);
        $now = $this->object_term_ids($post_id, $taxonomy);
        if (null === $now) {
            return false;
        }
        if (empty($expected) && 'category' === $taxonomy) {
            return array() === array_diff($now, array((int) get_option('default_category')));
        }
        return $now === $expected;
    }

    /**
     * Whether a meta delete left the key absent. delete_metadata() returns
     * false both when the delete failed and when there was nothing to delete.
     *
     * @param mixed  $result    What delete_metadata() or delete_post_meta() returned.
     * @param string $meta_type Meta type ('post').
     * @param int    $object_id Object ID.
     * @param string $key       Meta key.
     * @return bool
     */
    private function meta_delete_landed($result, $meta_type, $object_id, $key)
    {
        return false !== $result || !metadata_exists($meta_type, (int) $object_id, $key);
    }

    /**
     * Records in $not_written a revision meta write that did not leave its
     * value (meta_write_landed()).
     *
     * @param mixed  $result      What update_metadata() returned.
     * @param int    $revision_id Revision.
     * @param string $key         Meta key.
     * @param mixed  $expected    The value meant to be stored, unslashed.
     * @param array  $not_written Receives {meta, code}.
     * @return void
     */
    private function note_revision_meta($result, $revision_id, $key, $expected, array &$not_written)
    {
        if (!$this->meta_write_landed($result, 'post', $revision_id, $key, $expected)) {
            $not_written[] = array('meta' => $key, 'code' => 'revision_meta_not_written');
        }
    }

    /**
     * Writes a revision meta the way every revision write does — the value
     * wp_slash()ed, as update_metadata() unslashes it — and records it in
     * $not_written when it did not land.
     *
     * @param int    $revision_id Revision.
     * @param string $key         Meta key.
     * @param mixed  $value       Value, unslashed.
     * @param array  $not_written Receives {meta, code}.
     * @return void
     */
    private function put_revision_meta($revision_id, $key, $value, array &$not_written)
    {
        $this->note_revision_meta(update_metadata('post', $revision_id, $key, wp_slash($value)), $revision_id, $key, $value, $not_written);
    }

    /**
     * Puts back, after a revision undo, the state rollback_state() kept on the
     * revision: each SEO meta restored or deleted as it was, the Bricks areas
     * through put_bricks_elements() (Bricks' own storage, read back), the
     * editor mode. A revision without it (created before 0.6.139) restores
     * nothing more, as before.
     *
     * The SEO title or description the undo had to give back (rollback_seo_
     * to_restore()) and could not is reported in $seo_not_restored, in the
     * snapshot undo's shape: field => {plugin => why}, '*' when no SEO plugin
     * can be written now (seo_write_targets_or_error()'s message) or when the
     * value was kept only for SEO plugins no longer active. Empty when every
     * SEO value was given back.
     *
     * A meta or Bricks area that could not be put back is reported in
     * $not_restored as {meta, code}, never counted among the keys put back.
     *
     * @param int   $post_id          Post.
     * @param int   $revision_id      Rollback revision.
     * @param array $seo_not_restored Set to the SEO fields not given back.
     * @param array $seo_restored     Set to the SEO fields given back.
     * @param array $not_restored     Set to the metas not put back.
     * @return string[] The meta keys put back.
     */
    private function restore_rollback_state($post_id, $revision_id, &$seo_not_restored = array(), &$seo_restored = array(), &$not_restored = array())
    {
        $seo_not_restored = array();
        $seo_restored     = array();
        $not_restored     = array();
        $state = get_metadata('post', (int) $revision_id, self::ROLLBACK_STATE_META, true);
        if (!is_array($state)) {
            return array();
        }
        return $this->apply_rollback_state($post_id, $state, $seo_not_restored, $seo_restored, $not_restored);
    }

    /**
     * Puts a rollback_state() back on a post: restore_rollback_state() with
     * the state given rather than read from a revision (a product backup
     * keeps its own).
     *
     * @param int   $post_id          Post.
     * @param array $state            rollback_state().
     * @param array $seo_not_restored Set to the SEO fields not given back.
     * @param array $seo_restored     Set to the SEO fields given back.
     * @param array $not_restored     Set to the metas not put back.
     * @return string[] The meta keys put back.
     */
    private function apply_rollback_state($post_id, array $state, &$seo_not_restored = array(), &$seo_restored = array(), &$not_restored = array())
    {
        $seo_not_restored = array();
        $seo_restored     = array();
        $not_restored     = array();
        $areas    = array_flip(self::BRICKS_AREA_META_KEYS);
        $restored = array();
        $active   = $this->active_seo_write_targets();
        $stores   = isset($state[self::ROLLBACK_SEO_STATE_KEY]) && is_array($state[self::ROLLBACK_SEO_STATE_KEY]) ? $state[self::ROLLBACK_SEO_STATE_KEY] : array();
        unset($state[self::ROLLBACK_SEO_STATE_KEY]);
        // Read before anything is put back: what differs is what the undo owes.
        $pending = $this->rollback_seo_to_restore((int) $post_id, $state, $stores, $active);
        $failed  = array();
        foreach ($stores as $plugin => $values) {
            // Only into a plugin still active: never into the fields of an
            // inactive one.
            if (!in_array($plugin, $active, true) || !is_array($values)) {
                continue;
            }
            foreach (array('seo_title', 'seo_description') as $field) {
                if (!array_key_exists($field, $values)) {
                    continue;
                }
                $current = $this->read_seo_own_value($plugin, (int) $post_id, $field);
                if ($current === (string) $values[$field]) {
                    continue;
                }
                $written = $this->write_seo_own_value($plugin, (int) $post_id, $field, (string) $values[$field]);
                if (true === $written) {
                    $restored[] = $plugin . ':' . $field;
                } elseif (is_wp_error($written)) {
                    $failed[$field][$plugin] = $written->get_error_message();
                }
            }
        }
        foreach ($state as $key => $value) {
            $current = metadata_exists('post', (int) $post_id, $key) ? get_post_meta((int) $post_id, $key, true) : null;
            if ($current === $value) {
                continue;
            }
            if (null === $value) {
                if (!$this->meta_delete_landed(delete_post_meta((int) $post_id, $key), 'post', $post_id, $key)) {
                    $not_restored[] = array('meta' => (string) $key, 'code' => 'meta_not_deleted');
                    continue;
                }
            } elseif (isset($areas[$key]) && is_array($value)) {
                if ('stored' !== $this->put_bricks_elements((int) $post_id, $value, $areas[$key])) {
                    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
                    error_log(sprintf('wp2ai: undo of post %d — Bricks %s could not be put back as it was.', (int) $post_id, $areas[$key]));
                    $not_restored[] = array('meta' => (string) $key, 'code' => 'bricks_not_restored');
                    continue;
                }
            } elseif (!$this->meta_write_landed(update_post_meta((int) $post_id, $key, wp_slash($value)), 'post', $post_id, $key, $value)) {
                $not_restored[] = array('meta' => (string) $key, 'code' => 'meta_not_restored');
                continue;
            }
            $restored[] = $key;
        }

        $targets = $this->seo_write_targets_or_error();
        foreach ($pending as $field => $plugins) {
            if (is_wp_error($targets)) {
                $seo_not_restored[$field] = array('*' => $targets->get_error_message());
            } elseif (isset($failed[$field])) {
                $seo_not_restored[$field] = $failed[$field];
            } elseif (array() === array_intersect($plugins, $targets)) {
                $seo_not_restored[$field] = array('*' => sprintf(
                    'The SEO %s kept for %s cannot be put back: no longer an active SEO plugin wp2ai writes to.',
                    'seo_title' === $field ? 'title' : 'description',
                    implode(', ', $plugins)
                ));
            } else {
                $seo_restored[] = $field;
            }
        }
        return $restored;
    }

    /**
     * The SEO fields a revision undo has to give back: field => the SEO
     * plugins whose kept value differs from the post's now. A meta value is
     * compared as stored, active or not; a value kept outside post meta is
     * read through its plugin, and one whose plugin is no longer active cannot
     * be read, so it is counted as owed.
     *
     * @param int      $post_id Post.
     * @param array    $state   rollback_state(), without ROLLBACK_SEO_STATE_KEY.
     * @param array    $stores  Its ROLLBACK_SEO_STATE_KEY part.
     * @param string[] $active  active_seo_write_targets().
     * @return array<string, string[]>
     */
    private function rollback_seo_to_restore($post_id, array $state, array $stores, array $active)
    {
        $pending = array();
        foreach (self::SEO_META_KEYS as $plugin => $keys) {
            foreach (array('seo_title', 'seo_description') as $field) {
                if (!array_key_exists($keys[$field], $state)) {
                    continue;
                }
                $current = metadata_exists('post', (int) $post_id, $keys[$field]) ? get_post_meta((int) $post_id, $keys[$field], true) : null;
                if ($current !== $state[$keys[$field]]) {
                    $pending[$field][] = $plugin;
                }
            }
        }
        foreach ($stores as $plugin => $values) {
            if (!is_array($values)) {
                continue;
            }
            foreach (array('seo_title', 'seo_description') as $field) {
                if (!array_key_exists($field, $values)) {
                    continue;
                }
                if (in_array($plugin, $active, true) && $this->read_seo_own_value($plugin, (int) $post_id, $field) === (string) $values[$field]) {
                    continue;
                }
                $pending[$field][] = (string) $plugin;
            }
        }
        return $pending;
    }

    /**
     * Drops what Elementor keeps of a page's render after a revision undo:
     * the element cache (_elementor_element_cache, rendered from the data
     * the undo replaced, kept up to 24 h) and the page's CSS file, rebuilt by
     * Elementor on the next view. Never throws: logged.
     *
     * @param int $post_id Post.
     * @return bool Whether there was Elementor data to purge for.
     */
    private function purge_elementor_caches($post_id)
    {
        if ('' === (string) get_post_meta((int) $post_id, '_elementor_data', true)) {
            return false;
        }
        delete_post_meta((int) $post_id, '_elementor_element_cache');
        try {
            if (class_exists('\Elementor\Core\Files\CSS\Post')) {
                \Elementor\Core\Files\CSS\Post::create((int) $post_id)->delete();
            } else {
                delete_post_meta((int) $post_id, '_elementor_css');
            }
        } catch (\Throwable $e) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf('wp2ai: Elementor CSS of post %d not purged after the undo — %s: %s in %s:%d.', (int) $post_id, get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()));
        }
        return true;
    }

    /**
     * Whether restoring a revision would give the post back exactly as it is:
     * same revisioned fields, and the same builder data when the post has any.
     *
     * @param WP_Post $revision Revision.
     * @param WP_Post $post     Its post.
     * @return bool
     */
    private function revision_matches_post($revision, $post)
    {
        // The fields WordPress revisions by default and compares before creating one.
        foreach (array('post_title', 'post_content', 'post_excerpt') as $field) {
            if (normalize_whitespace($post->$field) !== normalize_whitespace($revision->$field)) {
                return false;
            }
        }
        foreach (array('_elementor_data', '_bricks_page_content_2') as $key) {
            $current = get_post_meta($post->ID, $key, true);
            if ('' !== $current && null !== $current && $current !== get_metadata('post', $revision->ID, $key, true)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Marks the revision WordPress creates while wp2ai itself writes a post
     * ($wp2ai_saving): the rollback guard tells it apart from a human edit.
     * A mark that did not land is kept in $unmarked_write_revisions for the
     * write to report it.
     *
     * @param int $revision_id Revision just inserted.
     * @return void
     */
    public function mark_own_write_revision($revision_id)
    {
        if (self::$wp2ai_saving) {
            $result = add_metadata('post', (int) $revision_id, '_wp2ai_write', '1', true);
            if (!$this->meta_write_landed($result, 'post', (int) $revision_id, '_wp2ai_write', '1')) {
                self::$unmarked_write_revisions[] = (int) $revision_id;
            }
        }
    }

    /**
     * Records in $not_written, as {meta, code}, that the write which just ran
     * left a revision without its _wp2ai_write mark, and empties the list.
     * The undo guard takes such a revision for a human edit: the undo of this
     * write and of earlier ones will be refused.
     *
     * @param array $not_written Receives {meta, code}.
     * @return void
     */
    private function take_unmarked_write_revisions(array &$not_written)
    {
        if (!empty(self::$unmarked_write_revisions)) {
            $not_written[] = array('meta' => '_wp2ai_write', 'code' => 'revision_meta_not_written');
        }
        self::$unmarked_write_revisions = array();
    }

    // ─── Endpoint: POST /rollback ────────────────────────────────────────────

    /**
     * Restores a WordPress post to its pre-action state.
     *
     * Strategies selected by action_type:
     *   "revision"     — wp_restore_post_revision(revision_id)
     *   "snapshot"     — re-apply individual field values from snapshot_before
     *   "trash_post"   — wp_untrash_post(wp_post_id), back to the status it had
     *   "manage_term"  — undoes a manage-term operation from its `before`
     *   "create_draft" — wp_trash_post(wp_post_id) — draft only
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function handle_rollback($request)
    {
        $body        = $request->get_json_params() ?? array();
        $action_type = isset($body['action_type']) ? sanitize_key((string) $body['action_type']) : '';

        if (empty($action_type)) {
            return $this->error_response('missing_action_type', 'action_type is required.', 400);
        }

        switch ($action_type) {

            // ── A product: its backup, the only undo of a product write ─────
            case 'product_snapshot':
                return $this->rollback_product_snapshot($body);

            // ── Strategy 1: content restore via WP revision ──────────────────
            case 'revision': {
                $revision_id = isset($body['revision_id']) ? (int) $body['revision_id'] : 0;

                if (! $revision_id) {
                    return $this->error_response('missing_revision_id', 'revision_id is required.', 400);
                }

                // Verify revision still exists (WP_POST_REVISIONS may have purged it).
                $revision = wp_get_post_revision($revision_id);
                if (! $revision) {
                    return $this->error_response(
                        'revision_not_found',
                        "Revision {$revision_id} no longer exists — may have been purged by WordPress revision limit. Rollback not available.",
                        404
                    );
                }

                $post_id = (int) $revision->post_parent;
                $post    = get_post($post_id);
                if (! $post) {
                    return $this->error_response('post_not_found', "Post {$post_id} not found.", 404);
                }

                // Guard: every revision made since the one we roll back to must
                // be wp2ai's own — a proposal (_wp2ai_fields_changed), the
                // revision one of its writes created (_wp2ai_write), or a
                // rollback point it saved before a write (_wp2ai_rollback_point).
                // Any other is a human edit made in between, even when a later
                // wp2ai write sits on top of it: restoring would silently
                // overwrite it.
                $since = wp_get_post_revisions($post_id, array(
                    'numberposts' => -1,
                    'orderby'     => 'ID',
                    'order'       => 'DESC',
                ));
                foreach ($since as $later) {
                    if ((int) $later->ID <= $revision_id) {
                        break;
                    }
                    $is_wp2ai = ! empty(get_metadata('post', (int) $later->ID, '_wp2ai_fields_changed', true))
                        || ! empty(get_metadata('post', (int) $later->ID, '_wp2ai_write', true))
                        || ! empty(get_metadata('post', (int) $later->ID, '_wp2ai_rollback_point', true));
                    if (! $is_wp2ai) {
                        return $this->error_response(
                            'foreign_revision_intercalated',
                            'A manual edit was made in WordPress after this wp2ai action (revision ' . (int) $later->ID . '). Rollback blocked to protect that human edit.',
                            409,
                            array('foreign_revision_id' => (int) $later->ID)
                        );
                    }
                }

                // Restore content — bypass kses to preserve Gutenberg block markup.
                self::$unmarked_write_revisions = array();
                self::$wp2ai_saving = true;
                add_filter('wp_insert_post_data', array('WP2AI_REST_API', 'fix_block_json_escapes'), 99);
                kses_remove_filters();

                $restored = wp_restore_post_revision($revision_id);

                kses_init_filters();
                remove_filter('wp_insert_post_data', array('WP2AI_REST_API', 'fix_block_json_escapes'), 99);
                self::$wp2ai_saving = false;
                $not_written = array();
                $this->take_unmarked_write_revisions($not_written);

                if (is_wp_error($restored) || false === $restored) {
                    $msg = is_wp_error($restored) ? $restored->get_error_message() : 'Unknown error';
                    return $this->error_response('restore_failed', "wp_restore_post_revision failed: {$msg}", 500);
                }

                // What a revision does not carry: the SEO metas and Bricks data
                // kept when the revision was saved, then Elementor's render caches.
                $seo_not_restored = array();
                $seo_restored     = array();
                $not_restored     = array();
                $restored_meta    = $this->restore_rollback_state($post_id, $revision_id, $seo_not_restored, $seo_restored, $not_restored);
                $purged           = $this->purge_elementor_caches($post_id);

                $response = array(
                    'success'          => empty($not_restored) && empty($seo_not_restored) && empty($not_written),
                    'strategy'         => 'revision',
                    'revision_id'      => $revision_id,
                    'wp_post_id'       => $post_id,
                    'post_url'         => get_permalink($post_id),
                    'restored_meta'    => $restored_meta,
                    'elementor_purged' => $purged,
                );
                // An SEO title or description the undo could not give back,
                // as the snapshot undo reports it. Its readers take
                // seo_not_restored with an empty restored_fields as "nothing
                // was undone": the fields the revision did restore go with it.
                if (!empty($seo_not_restored)) {
                    $response['seo_not_restored'] = $seo_not_restored;
                    // The fields WordPress revisions by default (as in
                    // revision_matches_post()).
                    $response['restored_fields']  = array_merge(array('post_title', 'post_content', 'post_excerpt'), $seo_restored);
                    $response['code']             = 'seo_not_restored';
                }
                // A meta or Bricks area kept with the revision that is not
                // back as it was.
                if (!empty($not_restored)) {
                    $response['code']         = 'rollback_partial';
                    $response['not_restored'] = $not_restored;
                }
                // The undo is made, but the revision it created is unmarked:
                // the undo of an earlier action will be refused.
                if (!empty($not_written)) {
                    if (!isset($response['code'])) {
                        $response['code'] = 'rollback_state_not_written';
                    }
                    $response['not_written'] = $not_written;
                }
                return new WP_REST_Response($response, 200);
            }

            // ── Strategy 2: field-level restore from snapshot_before ─────────
            case 'snapshot': {
                $wp_post_id      = isset($body['wp_post_id'])      ? (int) $body['wp_post_id']                                : 0;
                $snapshot_before = isset($body['snapshot_before']) && is_array($body['snapshot_before'])
                    ? $body['snapshot_before']
                    : array();

                if (! $wp_post_id) {
                    return $this->error_response('missing_post_id', 'wp_post_id is required.', 400);
                }
                if (empty($snapshot_before)) {
                    return $this->error_response('missing_snapshot', 'snapshot_before is missing or empty.', 400);
                }
                $seo_not_restored = array();
                // Each field written but not back as it was: {field, code}.
                $not_restored = array();

                $post = get_post($wp_post_id);
                if (! $post) {
                    return $this->error_response('post_not_found', "Post {$wp_post_id} not found.", 404);
                }

                // The featured image is put back only when it is still the one
                // the undone action left; any other change since would be
                // lost: refused before anything is written.
                if (array_key_exists('featured_image_id', $snapshot_before)) {
                    if (!array_key_exists('featured_image_set', $snapshot_before)) {
                        return $this->error_response('missing_snapshot', 'snapshot_before holds featured_image_id without featured_image_set, the image the action left: whether it changed since cannot be checked. Nothing was changed.', 400);
                    }
                    $featured_now = (int) get_post_thumbnail_id($wp_post_id);
                    if ($featured_now !== (int) $snapshot_before['featured_image_set']) {
                        return $this->error_response('featured_image_changed_since', "The featured image of post {$wp_post_id} changed after this action (now " . ($featured_now ?: 'none') . '). Undoing it would lose that change. Nothing was changed.', 409, array('featured_image_id' => $featured_now));
                    }
                }

                $restored_fields = array();
                $update_args     = array('ID' => $wp_post_id);

                // Core post fields
                if (array_key_exists('post_name', $snapshot_before)) {
                    $update_args['post_name'] = sanitize_title((string) $snapshot_before['post_name']);
                    $restored_fields[] = 'post_name';
                }
                if (array_key_exists('post_title', $snapshot_before)) {
                    $update_args['post_title'] = wp_strip_all_tags((string) $snapshot_before['post_title']);
                    $restored_fields[] = 'post_title';
                }
                if (array_key_exists('post_excerpt', $snapshot_before)) {
                    $update_args['post_excerpt'] = wp_strip_all_tags((string) $snapshot_before['post_excerpt']);
                    $restored_fields[] = 'post_excerpt';
                }
                if (array_key_exists('post_status', $snapshot_before)) {
                    $status = sanitize_key((string) $snapshot_before['post_status']);
                    if ('trash' === $status) {
                        // Already in the trash counts as put back.
                        if (wp_trash_post($wp_post_id) || 'trash' === get_post_status($wp_post_id)) {
                            $restored_fields[] = 'post_status:trash';
                        } else {
                            $not_restored[] = array('field' => 'post_status', 'code' => 'post_not_trashed');
                        }
                    } else {
                        $update_args['post_status'] = $status;
                        $restored_fields[] = 'post_status';
                    }
                }
                // The dates a status or date change moved, put back with the
                // status (edit_date, or WordPress keeps the current ones). A
                // floating draft date ('0000-00-00 00:00:00' GMT) stays floating:
                // WordPress keeps it zero for a draft.
                if (array_key_exists('post_date', $snapshot_before) && isset($update_args['post_status'])) {
                    $update_args['post_date'] = (string) $snapshot_before['post_date'];
                    if (array_key_exists('post_date_gmt', $snapshot_before)) {
                        $update_args['post_date_gmt'] = (string) $snapshot_before['post_date_gmt'];
                    }
                    $update_args['edit_date'] = true;
                    $restored_fields[]        = 'post_date';
                } elseif (array_key_exists('post_date', $snapshot_before) && !array_key_exists('post_status', $snapshot_before)) {
                    $update_args['post_date']     = (string) $snapshot_before['post_date'];
                    $update_args['post_date_gmt'] = array_key_exists('post_date_gmt', $snapshot_before) ? (string) $snapshot_before['post_date_gmt'] : get_gmt_from_date((string) $snapshot_before['post_date']);
                    $update_args['edit_date']     = true;
                    $restored_fields[]            = 'post_date';
                }

                if (count($update_args) > 1) {
                    $result = wp_update_post($update_args, true);
                    if (is_wp_error($result)) {
                        return $this->error_response('update_failed', $result->get_error_message(), 500);
                    }
                }

                // SEO title and description, into the active SEO plugin(s) —
                // empty string means delete the custom value. One that cannot be
                // written is reported in seo_not_restored, never claimed restored.
                foreach (array('seo_title', 'seo_description') as $field) {
                    if (!array_key_exists($field, $snapshot_before)) {
                        continue;
                    }
                    $failures = $this->write_seo_field($wp_post_id, $field, sanitize_text_field((string) $snapshot_before[$field]));
                    if (empty($failures)) {
                        $restored_fields[] = $field;
                    } else {
                        $seo_not_restored[$field] = $failures;
                    }
                }

                // Taxonomies — flat format from handle_set_taxonomies snapshot_before
                // Keys that are taxonomy slugs contain arrays of term IDs.
                // Featured image: the attachment back, or none for 0.
                if (array_key_exists('featured_image_id', $snapshot_before)) {
                    $featured = (int) $snapshot_before['featured_image_id'];
                    if ($featured > 0) {
                        set_post_thumbnail($wp_post_id, $featured);
                    } else {
                        delete_post_thumbnail($wp_post_id);
                    }
                    if ($featured === (int) get_post_thumbnail_id($wp_post_id)) {
                        $restored_fields[] = 'featured_image_id';
                    } else {
                        $not_restored[] = array('field' => 'featured_image_id', 'code' => 'meta_not_restored');
                    }
                }

                $non_tax_keys = array('post_name','post_status','post_title','post_excerpt','seo_title','seo_description','alt_text','title','caption','description','created_terms','featured_image_id','featured_image_set');
                foreach ($snapshot_before as $key => $value) {
                    if (in_array($key, $non_tax_keys, true)) continue;
                    $tax_slug = sanitize_key((string) $key);
                    if (! taxonomy_exists($tax_slug))         continue;
                    $term_ids = array_map('absint', (array) $value);
                    if ('category' === $tax_slug) {
                        $set = wp_set_post_categories($wp_post_id, $term_ids);
                    } else {
                        $set = wp_set_post_terms($wp_post_id, $term_ids, $tax_slug);
                    }
                    if (false === $set || is_wp_error($set) || !$this->terms_landed($wp_post_id, $tax_slug, $term_ids)) {
                        $entry = array('field' => "taxonomy:{$tax_slug}", 'code' => 'terms_not_restored');
                        if (is_wp_error($set)) {
                            $entry['error'] = $set->get_error_message();
                        }
                        $not_restored[] = $entry;
                        continue;
                    }
                    $restored_fields[] = "taxonomy:{$tax_slug}";
                }

                // Terms the undone taxonomy change created: from its
                // snapshot_before (set-taxonomies puts them there), or from
                // the request when the caller kept them apart. Checked once the
                // post holds its terms of before again.
                $created_terms = array_key_exists('created_terms', $snapshot_before)
                    ? (array) $snapshot_before['created_terms']
                    : (isset($body['created_terms']) ? (array) $body['created_terms'] : array());
                $created_terms = $this->remove_created_terms($created_terms);

                // Media attachment fields
                if (array_key_exists('alt_text', $snapshot_before)) {
                    $alt = sanitize_text_field((string) $snapshot_before['alt_text']);
                    // update_post_meta() stores the value unslashed.
                    if ($this->meta_write_landed(update_post_meta($wp_post_id, '_wp_attachment_image_alt', $alt), 'post', $wp_post_id, '_wp_attachment_image_alt', wp_unslash($alt))) {
                        $restored_fields[] = 'alt_text';
                    } else {
                        $not_restored[] = array('field' => 'alt_text', 'code' => 'meta_not_restored');
                    }
                }
                $media_args   = array('ID' => $wp_post_id);
                $media_fields = array();
                if (array_key_exists('title', $snapshot_before))       { $media_args['post_title']   = sanitize_text_field((string) $snapshot_before['title']);   $media_fields[] = 'media_title'; }
                if (array_key_exists('caption', $snapshot_before))     { $media_args['post_excerpt']  = wp_kses_post((string) $snapshot_before['caption']);        $media_fields[] = 'caption'; }
                if (array_key_exists('description', $snapshot_before)) { $media_args['post_content']  = wp_kses_post((string) $snapshot_before['description']);    $media_fields[] = 'media_description'; }
                if (count($media_args) > 1) {
                    // wp_update_post() returns 0 when nothing was written.
                    $media_result = wp_update_post($media_args);
                    if (is_wp_error($media_result) || 0 === (int) $media_result) {
                        foreach ($media_fields as $media_field) {
                            $not_restored[] = array('field' => $media_field, 'code' => 'media_fields_not_restored');
                        }
                    } else {
                        $restored_fields = array_merge($restored_fields, $media_fields);
                    }
                }

                $code = null;
                if (!empty($not_restored)) {
                    $code = 'rollback_partial';
                } elseif (!empty($seo_not_restored)) {
                    $code = 'seo_not_restored';
                }
                return new WP_REST_Response(array(
                    'success'         => empty($not_restored) && empty($seo_not_restored),
                    'strategy'        => 'snapshot',
                    'wp_post_id'      => $wp_post_id,
                    'restored_fields' => $restored_fields,
                    // Fields the snapshot held that are not back as they were.
                    'not_restored'    => !empty($not_restored) ? $not_restored : null,
                    // SEO fields the snapshot held but no active SEO plugin took.
                    'seo_not_restored' => !empty($seo_not_restored) ? $seo_not_restored : null,
                    // Terms the change created: deleted, kept (with a code) or
                    // already gone.
                    'created_terms'   => !empty($created_terms) ? $created_terms : null,
                    'code'            => $code,
                    'post_url'        => get_permalink($wp_post_id),
                ), 200);
            }

            // ── Strategy 3: untrash a post ───────────────────────────────────
            case 'trash_post': {
                $wp_post_id = isset($body['wp_post_id']) ? (int) $body['wp_post_id'] : 0;
                if (! $wp_post_id) {
                    return $this->error_response('missing_post_id', 'wp_post_id is required.', 400);
                }
                // Since WordPress 5.6, wp_untrash_post() restores a post as a
                // draft. Undoing a trash puts it back in the status it had,
                // which WordPress kept in _wp_trash_meta_status: its own
                // wp_untrash_post_set_previous_status() does that, hooked for
                // this one call only, so every other restore from the trash on
                // the site keeps WordPress's behaviour.
                $previous_status = (string) get_post_meta($wp_post_id, '_wp_trash_meta_status', true);
                add_filter('wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10, 3);
                try {
                    $result = wp_untrash_post($wp_post_id);
                } finally {
                    remove_filter('wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10);
                }
                if (! $result) {
                    return $this->error_response('untrash_failed', "Failed to restore post {$wp_post_id} from trash.", 500);
                }
                clean_post_cache($wp_post_id);
                return new WP_REST_Response(array(
                    'success'         => true,
                    'strategy'        => 'trash_post',
                    'wp_post_id'      => $wp_post_id,
                    'post_url'        => get_permalink($wp_post_id),
                    // The status the post is back in, and the one it had
                    // before the trash ('' when WordPress kept none).
                    'post_status'     => (string) get_post_status($wp_post_id),
                    'previous_status' => $previous_status,
                ), 200);
            }

            // ── Strategy 4: trash a draft created by the AI ──────────────────
            case 'create_draft': {
                $wp_post_id = isset($body['wp_post_id']) ? (int) $body['wp_post_id'] : 0;
                if (! $wp_post_id) {
                    return $this->error_response('missing_post_id', 'wp_post_id is required.', 400);
                }
                $post = get_post($wp_post_id);
                if (! $post) {
                    return $this->error_response('post_not_found', "Post {$wp_post_id} not found.", 404);
                }
                if (! in_array($post->post_status, array('draft', 'auto-draft'), true)) {
                    return $this->error_response(
                        'not_a_draft',
                        "Post {$wp_post_id} is not a draft (status: {$post->post_status}). Only AI-created drafts can be rolled back via this strategy.",
                        409
                    );
                }
                $result = wp_trash_post($wp_post_id);
                if (! $result) {
                    return $this->error_response('trash_failed', "Failed to trash draft {$wp_post_id}.", 500);
                }
                return new WP_REST_Response(array(
                    'success'    => true,
                    'strategy'   => 'create_draft',
                    'wp_post_id' => $wp_post_id,
                    'message'    => "Draft {$wp_post_id} moved to trash.",
                ), 200);
            }

            // ── Strategy 5: undo a manage-term operation ─────────────────────
            case 'manage_term': {
                $before = isset($body['before']) && is_array($body['before']) ? $body['before'] : array();
                return $this->undo_term_operation($before);
            }

            default:
                return $this->error_response(
                    'unknown_action_type',
                    "Unknown action_type: {$action_type}. Supported: revision, snapshot, trash_post, create_draft, manage_term.",
                    400
                );
        }
    }

    /**
     * Term IDs an object holds in a taxonomy, sorted: the form the term undo
     * compares and records.
     *
     * @param int    $object_id Object (post) ID.
     * @param string $taxonomy  Taxonomy slug.
     * @return int[]|null Null when WordPress could not read them.
     */
    private function object_term_ids($object_id, $taxonomy)
    {
        $ids = wp_get_object_terms((int) $object_id, $taxonomy, array('fields' => 'ids', 'orderby' => 'none'));
        if (is_wp_error($ids)) {
            return null;
        }
        $ids = array_map('intval', (array) $ids);
        sort($ids);
        return $ids;
    }

    /**
     * A term name or description as plain text. WordPress stores them
     * HTML-encoded (pre_term_name runs _wp_specialchars: "&" is kept as
     * "&amp;"); every route that returns a term returns this instead. Writing
     * it back through wp_insert_term() / wp_update_term() goes through the same
     * filters and stores exactly what was there.
     *
     * @param string $value Name or description as stored.
     * @return string
     */
    private function term_text($value)
    {
        return html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Deletes the terms an undone taxonomy change created, each only when
     * nothing uses it any more and it is still as the change left it: no
     * object holds it, no child term, same name (and slug when given). A term
     * that fails a check is kept, with the code saying why; that is the undo
     * working as meant, not a failure of it.
     *
     * @param array $entries {taxonomy, id, name, slug?} per term.
     * @return array {taxonomy, id, outcome: deleted|kept|gone, code?, object_ids?} per term.
     */
    private function remove_created_terms(array $entries)
    {
        $outcomes = array();
        foreach ($entries as $entry) {
            $entry    = is_array($entry) ? $entry : array();
            $taxonomy = isset($entry['taxonomy']) ? sanitize_key((string) $entry['taxonomy']) : '';
            $term_id  = isset($entry['id']) ? (int) $entry['id'] : 0;
            $outcome  = array('taxonomy' => $taxonomy, 'id' => $term_id);
            if (!$term_id || '' === $taxonomy || !taxonomy_exists($taxonomy) || !isset($entry['name'])) {
                $outcomes[] = $outcome + array('outcome' => 'kept', 'code' => 'missing_term_before');
                continue;
            }
            $term = get_term($term_id, $taxonomy);
            if (!$term || is_wp_error($term)) {
                $outcomes[] = $outcome + array('outcome' => 'gone');
                continue;
            }
            if ($this->term_text($term->name) !== $this->term_text($entry['name'])
                || (isset($entry['slug']) && $term->slug !== (string) $entry['slug'])) {
                $outcomes[] = $outcome + array('outcome' => 'kept', 'code' => 'term_changed_since');
                continue;
            }
            $objects = get_objects_in_term($term_id, $taxonomy);
            if (is_wp_error($objects) || !empty($objects)) {
                $outcomes[] = $outcome + array('outcome' => 'kept', 'code' => 'term_in_use', 'object_ids' => is_wp_error($objects) ? array() : array_map('intval', $objects));
                continue;
            }
            $children = get_terms(array('taxonomy' => $taxonomy, 'parent' => $term_id, 'hide_empty' => false, 'fields' => 'ids'));
            if (is_wp_error($children) || !empty($children)) {
                $outcomes[] = $outcome + array('outcome' => 'kept', 'code' => 'term_has_children');
                continue;
            }
            // false: the taxonomy's default term, which WordPress never deletes.
            $deleted    = wp_delete_term($term_id, $taxonomy);
            $outcomes[] = true === $deleted
                ? $outcome + array('outcome' => 'deleted')
                : $outcome + array('outcome' => 'kept', 'code' => 'term_not_deleted');
        }
        return $outcomes;
    }

    /**
     * What a term delete changes beyond the term row, read before
     * wp_delete_term(): the term itself, its meta, the term IDs each of its
     * objects holds in the taxonomy, its child terms (WordPress moves them to
     * the term's parent) and the menu items pointing to it (WordPress deletes
     * them). The `before` of a delete, completed by term_delete_after().
     *
     * @param WP_Term $term Term about to be deleted.
     * @return array
     */
    private function term_delete_before($term)
    {
        $taxonomy    = $term->taxonomy;
        $assignments = array();
        $object_ids  = get_objects_in_term((int) $term->term_id, $taxonomy);
        foreach (is_wp_error($object_ids) ? array() : (array) $object_ids as $object_id) {
            $assignments[(string) (int) $object_id] = $this->object_term_ids($object_id, $taxonomy);
        }

        $children = get_terms(array(
            'taxonomy'   => $taxonomy,
            'parent'     => (int) $term->term_id,
            'hide_empty' => false,
            'fields'     => 'ids',
        ));

        $menu_items = get_posts(array(
            'post_type'   => 'nav_menu_item',
            'post_status' => 'any',
            'numberposts' => -1,
            'fields'      => 'ids',
            'meta_query'  => array(
                array('key' => '_menu_item_type', 'value' => 'taxonomy'),
                array('key' => '_menu_item_object', 'value' => $taxonomy),
                array('key' => '_menu_item_object_id', 'value' => (string) (int) $term->term_id),
            ),
        ));

        return array(
            'operation'   => 'delete',
            'taxonomy'    => $taxonomy,
            'term'        => array(
                'id'          => (int) $term->term_id,
                'name'        => $this->term_text($term->name),
                'slug'        => $term->slug,
                'parent'      => (int) $term->parent,
                'description' => $this->term_text($term->description),
                'taxonomy'    => $taxonomy,
            ),
            'meta'        => get_term_meta((int) $term->term_id),
            'assignments' => $assignments,
            'children'    => is_wp_error($children) ? array() : array_map('intval', (array) $children),
            'menu_items'  => count($menu_items),
            'seo'         => $this->term_seo_outside_meta($term),
        );
    }

    /**
     * The term's SEO data that SEO plugins keep outside wp_termmeta, which
     * wp_delete_term() leaves behind or loses with the term ID:
     *   - yoast: its entry in the wpseo_taxonomy_meta option;
     *   - aioseo: its rows in All in One SEO's aioseo_terms table, when the
     *     site has one (AIOSEO Pro).
     * A key is present only when the site holds data for the term. A source
     * that could not be read is null and listed in not_read: the undo then
     * reports it, never takes it for "nothing to restore".
     *
     * @param WP_Term $term Term about to be deleted.
     * @return array
     */
    private function term_seo_outside_meta($term)
    {
        $term_id = (int) $term->term_id;
        $seo     = array();

        try {
            $option = get_option('wpseo_taxonomy_meta');
            if (is_array($option) && isset($option[$term->taxonomy][$term_id]) && is_array($option[$term->taxonomy][$term_id])) {
                $seo['yoast'] = $option[$term->taxonomy][$term_id];
            }
        } catch (\Throwable $e) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf('wp2ai: Yoast SEO data of term %d not read before its delete — %s: %s in %s:%d.', $term_id, get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()));
            $seo['yoast']      = null;
            $seo['not_read'][] = 'yoast';
        }

        $table = $this->aioseo_terms_table();
        if (null !== $table) {
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- AIOSEO's own table, which has no WordPress API; $table is the site prefix plus a fixed name, checked to exist; read once per term delete, so the undo can give the rows back.
            $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM `{$table}` WHERE term_id = %d", $term_id), ARRAY_A);
            if (!is_array($rows) || '' !== (string) $wpdb->last_error) {
                $seo['aioseo']     = null;
                $seo['not_read'][] = 'aioseo';
            } elseif (!empty($rows)) {
                $seo['aioseo'] = $rows;
            }
        }

        return $seo;
    }

    /**
     * All in One SEO's term table when the site has one (AIOSEO Pro creates
     * it, AIOSEO Lite does not), else null.
     *
     * @return string|null
     */
    private function aioseo_terms_table()
    {
        global $wpdb;
        $table = $wpdb->prefix . 'aioseo_terms';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- existence check of a third-party table, once per term delete or undo.
        $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
        return $found === $table ? $table : null;
    }

    /**
     * Gives the recreated term the SEO data term_seo_outside_meta() read
     * before the delete. Runs on created_term, before Yoast builds the term's
     * indexable (it does at PHP_INT_MAX), so Yoast builds it from the restored
     * values.
     *
     * @param array  $seo      The `seo` of the delete's `before`.
     * @param string $taxonomy Taxonomy.
     * @param int    $old_id   Term ID before the delete.
     * @param int    $new_id   Term ID of the recreated term.
     * @return array not_restored entries, each with a source and a code.
     */
    private function restore_term_seo(array $seo, $taxonomy, $old_id, $new_id)
    {
        $not_restored = array();
        foreach ((array) ($seo['not_read'] ?? array()) as $source) {
            $not_restored[] = array('source' => (string) $source, 'code' => 'term_seo_not_read');
        }

        if (isset($seo['yoast']) && is_array($seo['yoast'])) {
            $restored = false;
            try {
                $option = get_option('wpseo_taxonomy_meta');
                $option = is_array($option) ? $option : array();
                unset($option[$taxonomy][$old_id]);
                $option[$taxonomy][$new_id] = $seo['yoast'];
                update_option('wpseo_taxonomy_meta', $option);
                $check    = get_option('wpseo_taxonomy_meta');
                $restored = is_array($check) && isset($check[$taxonomy][$new_id]) && $check[$taxonomy][$new_id] == $seo['yoast'];
            } catch (\Throwable $e) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
                error_log(sprintf('wp2ai: Yoast SEO data of term %d not restored on term %d — %s: %s in %s:%d.', (int) $old_id, (int) $new_id, get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()));
            }
            if (!$restored) {
                $not_restored[] = array('source' => 'yoast', 'code' => 'term_seo_not_restored');
            }
        }

        if (isset($seo['aioseo']) && is_array($seo['aioseo'])) {
            $table = $this->aioseo_terms_table();
            foreach ($seo['aioseo'] as $row) {
                $row = (array) $row;
                unset($row['id']);
                $row['term_id'] = (int) $new_id;
                $written        = false;
                if (null !== $table) {
                    global $wpdb;
                    // A row the delete left behind (no AIOSEO Pro to remove it)
                    // or one made for the new term is updated, never doubled.
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- AIOSEO's own table, which has no WordPress API; $table is the site prefix plus a fixed name, checked to exist.
                    $at = $wpdb->get_var($wpdb->prepare("SELECT term_id FROM `{$table}` WHERE term_id IN (%d, %d) ORDER BY term_id = %d DESC LIMIT 1", (int) $new_id, (int) $old_id, (int) $new_id));
                    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- write to AIOSEO's own table, which has no WordPress API, once per term undo.
                    $written = null !== $at
                        ? false !== $wpdb->update($table, $row, array('term_id' => (int) $at))
                        : false !== $wpdb->insert($table, $row);
                    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
                }
                if (!$written) {
                    $not_restored[] = array('source' => 'aioseo', 'code' => 'term_seo_not_restored');
                }
            }
        }

        return $not_restored;
    }

    /**
     * Adds to the `before` of a delete what each object holds once the term is
     * gone (WordPress may have given it the taxonomy's default term): the
     * state the undo checks is still there before touching anything.
     *
     * @param array $before term_delete_before() result.
     * @return array
     */
    private function term_delete_after(array $before)
    {
        $after = array();
        foreach (array_keys($before['assignments']) as $object_id) {
            clean_object_term_cache((int) $object_id, get_post_type((int) $object_id) ?: 'post');
            $after[(string) $object_id] = $this->object_term_ids((int) $object_id, $before['taxonomy']);
        }
        $before['assignments_after'] = $after;
        return $before;
    }

    /**
     * Undoes a manage-term operation from the `before` its response carried:
     *   - create: deletes the term it created;
     *   - rename: gives the term back its name and slug;
     *   - delete: creates the term again (name, slug, parent, description,
     *     meta), gives each object back the terms it held, and puts its child
     *     terms back under it. The term gets a new ID: WordPress cannot reuse
     *     the old one.
     * Every condition is checked before anything is written. When the state is
     * no longer the one the operation left (the term edited, assigned or
     * deleted since, objects whose terms changed, a slug now taken, menu items
     * WordPress deleted with the term), the undo is refused with a code:
     * written anyway, it would not give back what the operation took.
     *
     * @param array $before The `before` of the manage-term response.
     * @return WP_REST_Response
     */
    private function undo_term_operation(array $before)
    {
        $operation = isset($before['operation']) ? (string) $before['operation'] : '';
        $taxonomy  = isset($before['taxonomy']) ? sanitize_key((string) $before['taxonomy']) : '';

        if (!in_array($operation, array('create', 'rename', 'delete'), true) || '' === $taxonomy) {
            return $this->error_response('missing_term_before', 'before is not the `before` object of a manage-term response (operation create, rename or delete, and its taxonomy).', 400);
        }
        if (!taxonomy_exists($taxonomy)) {
            return $this->error_response('invalid_taxonomy', "Taxonomy '{$taxonomy}' does not exist.", 400);
        }

        if ('create' === $operation || 'rename' === $operation) {
            $term_id = isset($before['term_id']) ? (int) $before['term_id'] : 0;
            $term    = $term_id ? get_term($term_id, $taxonomy) : null;
            if (!$term || is_wp_error($term)) {
                return $this->error_response('term_not_found', "Term {$term_id} no longer exists in taxonomy '{$taxonomy}'. Nothing was changed.", 404);
            }
            // The term as the operation left it: created or renamed to.
            $left = 'create' === $operation ? $before : (isset($before['renamed_to']) && is_array($before['renamed_to']) ? $before['renamed_to'] : array());
            // Compared as plain text: a `before` returned before term names
            // were decoded still carries the stored, encoded form.
            if (!isset($left['name'], $left['slug']) || $this->term_text($term->name) !== $this->term_text($left['name']) || $term->slug !== (string) $left['slug']) {
                return $this->error_response('term_changed_since', "Term {$term_id} was edited after this operation (now '" . $this->term_text($term->name) . "', slug '{$term->slug}'). Undoing it would lose that edit. Nothing was changed.", 409);
            }

            if ('create' === $operation) {
                $children = get_terms(array('taxonomy' => $taxonomy, 'parent' => $term_id, 'hide_empty' => false, 'fields' => 'ids'));
                $objects  = get_objects_in_term($term_id, $taxonomy);
                if (!is_wp_error($objects) && !empty($objects)) {
                    return $this->error_response('term_in_use', "Term {$term_id} was assigned to " . count($objects) . ' content(s) after it was created. Deleting it would remove it from them. Nothing was changed.', 409, array('object_ids' => array_map('intval', $objects)));
                }
                if (!is_wp_error($children) && !empty($children)) {
                    return $this->error_response('term_has_children', "Term {$term_id} has child terms created after it. Deleting it would move them. Nothing was changed.", 409, array('child_ids' => array_map('intval', $children)));
                }
                $deleted = wp_delete_term($term_id, $taxonomy);
                if (is_wp_error($deleted) || true !== $deleted) {
                    return $this->error_response('term_error', is_wp_error($deleted) ? $deleted->get_error_message() : "Term {$term_id} could not be deleted.", 400);
                }
                return new WP_REST_Response(array(
                    'success'   => true,
                    'strategy'  => 'manage_term',
                    'operation' => 'create',
                    'taxonomy'  => $taxonomy,
                    'term_id'   => $term_id,
                    'undone'    => 'deleted',
                ), 200);
            }

            if (!isset($before['name'], $before['slug'])) {
                return $this->error_response('missing_term_before', 'before of a rename does not hold the name and slug the term had.', 400);
            }
            $result = wp_update_term($term_id, $taxonomy, array(
                'name' => sanitize_text_field((string) $before['name']),
                'slug' => sanitize_title((string) $before['slug']),
            ));
            if (is_wp_error($result)) {
                return $this->error_response('term_error', $result->get_error_message(), 400);
            }
            $term = get_term($term_id, $taxonomy);
            return new WP_REST_Response(array(
                'success'   => true,
                'strategy'  => 'manage_term',
                'operation' => 'rename',
                'taxonomy'  => $taxonomy,
                'term_id'   => $term_id,
                'undone'    => 'renamed_back',
                'term'      => array('id' => $term_id, 'name' => $this->term_text($term->name), 'slug' => $term->slug),
            ), 200);
        }

        // ── delete ──────────────────────────────────────────────────────────
        $old  = isset($before['term']) && is_array($before['term']) ? $before['term'] : array();
        $name = isset($old['name']) ? sanitize_text_field((string) $old['name']) : '';
        $slug = isset($old['slug']) ? sanitize_title((string) $old['slug']) : '';
        if ('' === $name || '' === $slug || !isset($old['id'], $before['assignments'], $before['assignments_after']) || !is_array($before['assignments']) || !is_array($before['assignments_after'])) {
            return $this->error_response('missing_term_before', 'before of a delete does not hold the term and the assignments before and after the delete.', 400);
        }
        $old_id   = (int) $old['id'];
        $parent   = isset($old['parent']) ? (int) $old['parent'] : 0;
        $children = isset($before['children']) ? array_map('intval', (array) $before['children']) : array();

        if (!empty($before['menu_items'])) {
            return $this->error_response('term_menu_items_lost', 'WordPress deleted the ' . (int) $before['menu_items'] . ' menu item(s) pointing to this term with it; they cannot be given back. Nothing was changed.', 409);
        }
        if ($parent) {
            $parent_term = get_term($parent, $taxonomy);
            if (!$parent_term || is_wp_error($parent_term)) {
                return $this->error_response('term_parent_missing', "The parent term {$parent} no longer exists. Nothing was changed.", 409);
            }
        }
        $taken = get_term_by('slug', $slug, $taxonomy);
        if ($taken && !is_wp_error($taken)) {
            return $this->error_response('term_slug_taken', "A term with the slug '{$slug}' exists again in taxonomy '{$taxonomy}' (term " . (int) $taken->term_id . '). Nothing was changed.', 409, array('term_id' => (int) $taken->term_id));
        }
        $changed = array();
        foreach ($before['assignments_after'] as $object_id => $ids_after) {
            $now  = $this->object_term_ids((int) $object_id, $taxonomy);
            $want = array_map('intval', (array) $ids_after);
            sort($want);
            if (null === $now || $now !== $want) {
                $changed[] = (int) $object_id;
            }
        }
        if (!empty($changed)) {
            return $this->error_response('term_assignments_changed', 'The terms of ' . count($changed) . ' content(s) in this taxonomy changed after the delete. Giving back the terms they held would overwrite those changes. Nothing was changed.', 409, array('object_ids' => $changed));
        }
        foreach ($children as $child_id) {
            $child = get_term($child_id, $taxonomy);
            if (!$child || is_wp_error($child) || (int) $child->parent !== $parent) {
                return $this->error_response('term_children_changed', "Child term {$child_id} was deleted or moved after the delete. Nothing was changed.", 409, array('term_id' => $child_id));
            }
        }

        // SEO data kept outside wp_termmeta goes back on created_term, before
        // Yoast builds the new term's indexable from it.
        $seo         = isset($before['seo']) && is_array($before['seo']) ? $before['seo'] : array();
        $seo_missing = null;
        $seo_hook    = function ($term_id, $tt_id, $tax) use ($seo, $taxonomy, $old_id, &$seo_missing) {
            if (null === $seo_missing && $tax === $taxonomy) {
                $seo_missing = $this->restore_term_seo($seo, $taxonomy, $old_id, (int) $term_id);
            }
        };
        add_action('created_term', $seo_hook, 10, 3);
        $created = wp_insert_term($name, $taxonomy, array(
            'slug'        => $slug,
            'parent'      => $parent,
            'description' => isset($old['description']) ? sanitize_textarea_field((string) $old['description']) : '',
        ));
        remove_action('created_term', $seo_hook, 10);
        if (is_wp_error($created)) {
            return $this->error_response('term_error', $created->get_error_message(), 400);
        }
        $new_id = (int) $created['term_id'];

        // From here the term exists again: whatever cannot be written is
        // reported, never claimed restored.
        $not_restored = null !== $seo_missing ? $seo_missing : $this->restore_term_seo($seo, $taxonomy, $old_id, $new_id);
        foreach (isset($before['meta']) && is_array($before['meta']) ? $before['meta'] : array() as $key => $values) {
            foreach ((array) $values as $value) {
                if (false === add_term_meta($new_id, (string) $key, maybe_unserialize($value))) {
                    $not_restored[] = array('meta' => (string) $key, 'code' => 'term_meta_not_restored');
                }
            }
        }
        foreach ($before['assignments'] as $object_id => $ids_before) {
            $ids = array();
            foreach ((array) $ids_before as $id) {
                $ids[] = (int) $id === $old_id ? $new_id : (int) $id;
            }
            $set = wp_set_object_terms((int) $object_id, $ids, $taxonomy);
            if (is_wp_error($set)) {
                $not_restored[] = array('object_id' => (int) $object_id, 'code' => 'object_terms_not_restored', 'error' => $set->get_error_message());
            }
        }
        foreach ($children as $child_id) {
            $moved = wp_update_term($child_id, $taxonomy, array('parent' => $new_id));
            if (is_wp_error($moved)) {
                $not_restored[] = array('child_id' => $child_id, 'code' => 'child_term_not_restored', 'error' => $moved->get_error_message());
            }
        }

        $response = array(
            'success'     => empty($not_restored),
            'strategy'    => 'manage_term',
            'operation'   => 'delete',
            'taxonomy'    => $taxonomy,
            'undone'      => 'recreated',
            'term_id'     => $new_id,
            'old_term_id' => $old_id,
            'objects'     => count($before['assignments']),
            'children'    => count($children),
        );
        if (!empty($not_restored)) {
            $response['code']         = 'term_undo_partial';
            $response['not_restored'] = $not_restored;
        }
        return new WP_REST_Response($response, 200);
    }
}

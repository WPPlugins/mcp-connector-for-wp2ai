<?php
/**
 * Blocks: the get-blocks and post-blocks endpoints, block enumeration per editor and block operations (Gutenberg path map, Elementor, Bricks, Classic).
 *
 * Part of WP2AI_REST_API (includes/class-wp2ai-rest-api.php), which holds
 * the constants and the state this code uses.
 */

if (! defined('ABSPATH')) {
    exit;
}

trait WP2AI_Blocks_Module
{
    // ─── Endpoint: GET /blocks/{post_id} ─────────────────────────────────────

    /**
     * Returns an indexed list of content blocks for a post, normalised across
     * all supported builders (Gutenberg, Elementor, Bricks, Classic).
     *
     * Each entry carries:
     *   index       — sequential position (0-based)
     *   id          — stable identifier to use in POST /blocks ops:
     *                   • Gutenberg: attr anchor/id/uniqueID if present, else 'gb-{index}'
     *                   • Elementor: widget_id from _elementor_data
     *                   • Bricks:    element_id from _bricks_page_content_2
     *                   • Classic:   'cl-{index}' positional
     *   type        — block type ('heading','paragraph','image','list','text-editor', etc.)
     *   level       — heading level (only for heading blocks, 1-6)
     *   preview     — first 120 chars of plain text content (no HTML)
     *   top_level   — true for top-level blocks; false for innerBlocks nested in
     *                 groups/columns. insert_before, insert_after, move are only
     *                 supported for top-level blocks in Gutenberg.
     *
     * Also returns:
     *   editor_type         — detected builder
     *   supported_ops       — array of op names allowed for this builder
     *   builder_constraints — plain-text notes on what is NOT allowed and why
     *
     * A read that throws — a third-party plugin hooked on the post's meta, a
     * builder, a page-builder widget — is answered with the plugin's own code,
     * blocks_unreadable, and the cause, cleaned: never with WordPress's fatal
     * error handler, which wp2ai reports to the user as a crash of their site.
     * The answer is the whole list or that error, never part of the list:
     * Gutenberg IDs are positional (gb-N), and a list missing an entry would
     * hand out IDs edit_blocks resolves to other blocks.
     *
     * @param WP_REST_Request $request REST request with post_id route param.
     * @return WP_REST_Response
     */
    public function handle_get_blocks($request)
    {
        try {
            return $this->get_blocks_response($request);
        } catch (\Throwable $e) {
            $post_id = (int) $request->get_param('post_id');
            $cause   = $this->describe_unreadable_blocks($e, $post_id);
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf('wp2ai: get_blocks could not read the blocks of post %d, nothing was listed — %s', $post_id, $cause));
            return $this->error_response(
                'blocks_unreadable',
                "The blocks of post {$post_id} could not be read: reading them failed inside WordPress ({$cause}). Nothing is listed, since a partial list would give IDs that do not match the content. Nothing was changed on the site.",
                500,
                array('cause' => $cause)
            );
        }
    }

    /**
     * What made GET /blocks fail, as logged and answered: the exception class,
     * its message and, when it is inside WordPress, the file and line, cleaned
     * as the sync cleans a post it leaves out (scrub_seo_warning_text(),
     * scrub_seo_warning_file()): no post title or slug, no e-mail address, no
     * absolute path. At most 300 characters.
     *
     * @param \Throwable $e       What the read threw.
     * @param int        $post_id Post read.
     * @return string
     */
    private function describe_unreadable_blocks($e, $post_id)
    {
        // The title and slug to scrub. Reading the post may be what threw in
        // the first place: then there is nothing of it to scrub.
        try {
            $read = get_post((int) $post_id);
        } catch (\Throwable $ignored) {
            $read = null;
        }
        $post = (object) array(
            'post_title' => $read ? (string) $read->post_title : '',
            'post_name'  => $read ? (string) $read->post_name : '',
        );

        $cause = get_class($e) . ': ' . $this->scrub_seo_warning_text($e->getMessage(), $post);
        $file  = $this->scrub_seo_warning_file($e->getFile());
        if (null !== $file) {
            $cause .= sprintf(' (%s:%d)', $file, (int) $e->getLine());
        }
        return function_exists('mb_substr') ? mb_substr($cause, 0, 300) : substr($cause, 0, 300);
    }

    /**
     * Builds the GET /blocks answer; see handle_get_blocks().
     *
     * @param WP_REST_Request $request REST request with post_id route param.
     * @return WP_REST_Response
     */
    private function get_blocks_response($request)
    {
        $post_id = (int) $request->get_param('post_id');
        $post    = get_post($post_id);

        if (!$post) {
            return $this->error_response('post_not_found', "Post {$post_id} not found.", 404);
        }

        $editor_type = $this->detect_builder($post_id, $post->post_content);
        $blocks      = $this->enumerate_blocks($post_id, $post->post_content, $editor_type);

        // Supported ops and constraints per builder — shown to the AI in the response
        // so it never has to guess what is allowed on this specific post.
        // replace_all on a block-editor post: only on the blank create_draft draft.
        $blank_draft    = ($editor_type === 'gutenberg') && $this->is_blank_gutenberg_draft($post->post_content);
        $gutenberg_info = array(
            'supported_ops'       => array('replace', 'insert_before', 'insert_after', 'delete', 'move'),
            'builder_constraints' => array(
                'insert_before'  => 'Supported for top-level blocks only (top_level=true). innerBlocks inside columns or groups cannot be used as insertion anchors.',
                'insert_after'   => 'Supported for top-level blocks only (top_level=true).',
                'move'           => 'Supported for top-level blocks only (top_level=true). The op takes "from" and "to" IDs.',
                'content_format' => 'Content uses Gutenberg block markup (<!-- wp:paragraph --><p>...</p><!-- /wp:paragraph -->); Elementor and Bricks JSON is not accepted.',
            ),
        );
        if ($blank_draft) {
            $gutenberg_info['supported_ops'][] = 'replace_all';
        } else {
            $gutenberg_info['builder_constraints']['replace_all'] = 'NOT SUPPORTED on this block-editor post. replace_all is accepted on Classic Editor posts and on the blank draft create_draft makes (a single empty paragraph).';
        }

        $ops_by_builder = array(
            'gutenberg' => $gutenberg_info,
            'elementor' => array(
                'supported_ops'       => array('replace', 'delete'),
                'builder_constraints' => array(
                    'insert_before'  => 'NOT SUPPORTED for Elementor. Inserting new widgets requires the Elementor editor; replace updates the content of existing widgets.',
                    'insert_after'   => 'NOT SUPPORTED for Elementor. Same reason as insert_before.',
                    'move'           => 'NOT SUPPORTED for Elementor. Widget reordering requires the Elementor editor.',
                    'replace_all'    => 'NOT SUPPORTED for Elementor. The page content lives in _elementor_data, not in post_content.',
                    'replace'        => 'Replaces the text content of a widget (heading title, text-editor HTML, button text). The widget structure and styling are preserved — only the text field changes.',
                    'content_format' => 'For heading widgets: plain text or inline HTML (<strong>, <em>, <a>). For text-editor widgets: HTML paragraphs. Gutenberg block markup is not accepted.',
                ),
            ),
            'bricks' => array(
                'supported_ops'       => array('replace', 'delete'),
                'builder_constraints' => array(
                    'insert_before'  => 'NOT SUPPORTED for Bricks Builder. Element insertion requires the Bricks editor.',
                    'insert_after'   => 'NOT SUPPORTED for Bricks Builder.',
                    'move'           => 'NOT SUPPORTED for Bricks Builder.',
                    'replace_all'    => 'NOT SUPPORTED for Bricks Builder.',
                    'content_format' => 'Plain text or inline HTML only; Gutenberg block markup and Elementor JSON are not accepted.',
                ),
            ),
            'classic' => array(
                'supported_ops'       => array('replace', 'insert_before', 'insert_after', 'delete', 'replace_all'),
                'builder_constraints' => array(
                    'move'           => 'NOT SUPPORTED for Classic Editor.',
                    'content_format' => 'Standard HTML paragraphs and headings.',
                ),
            ),
        );

        $builder_info = isset($ops_by_builder[$editor_type])
            ? $ops_by_builder[$editor_type]
            : array(
                'supported_ops'       => array('replace'),
                'builder_constraints' => array(
                    'note'        => "Builder '{$editor_type}' has limited block-level support. Only replace is available.",
                    'replace_all' => "NOT SUPPORTED for {$editor_type}. replace_all is accepted on Classic Editor posts and on the blank draft create_draft makes.",
                ),
              );

        // Composite Elementor IDs are only explained when the page actually
        // contains some — pages made of single-field widgets keep the short,
        // noise-free constraint list they had before.
        if ($editor_type === 'elementor') {
            $has_field_ids    = false;
            $has_repeater_ids = false;

            foreach ($blocks as $block) {
                if (empty($block['id']) || strpos($block['id'], '::') === false) continue;
                $has_field_ids = true;
                if (isset($block['field']) && strpos($block['field'], '.') !== false) {
                    $has_repeater_ids = true;
                    break;
                }
            }

            if ($has_field_ids) {
                $builder_info['builder_constraints']['field_ids'] =
                    'Widgets carrying several editable texts expose one entry per field, with a composite ID '
                    . '"<widget id>::<field>" (e.g. 040aa79::description_text). A replace op on exactly that ID '
                    . 'targets that one field and leaves the rest of the widget untouched. Widgets with a single '
                    . 'editable field keep their bare widget ID.';
            }

            if ($has_repeater_ids) {
                $builder_info['builder_constraints']['repeater_ids'] =
                    'IDs of the form "<widget id>::<repeater>.<row>.<field>" (e.g. 040aa79::tabs.0.tab_title) address one row '
                    . 'of a repeating list (accordion, tabs, toggle, icon-list). THE ROW INDEX IS POSITIONAL, exactly like gb-N: '
                    . 'it is only valid for the current state of the post, and any write that adds or removes rows invalidates '
                    . 'every row index on that widget. One edit_blocks batch holding all the ops of a post keeps them valid; '
                    . 'after a write, GET /blocks returns the current IDs.';
            }
        }

        // Builders that store their content in dedicated meta keys (not in post_content).
        // If post_content is also non-empty for these builders, it contains residual data
        // (e.g. leftover Gutenberg blocks from before the page was converted) that is
        // never rendered on the front-end and must NOT be edited.
        $meta_builders = array('elementor', 'bricks');
        $residual_content_warning = null;

        if (
            in_array($editor_type, $meta_builders, true) &&
            !empty(trim($post->post_content))
        ) {
            $residual_content_warning =
                "post_content is non-empty but this page is managed by {$editor_type}. " .
                "The content in post_content is residual: it is not rendered on the front-end, and editing or analysing it changes nothing visitors see. " .
                "All editable content has been loaded from the builder's meta and is reflected in the blocks array above.";
        }

        $response = array(
            'success'             => true,
            'post_id'             => $post_id,
            'editor_type'         => $editor_type,
            'block_count'         => count($blocks),
            'blocks'              => $blocks,
            'supported_ops'       => $builder_info['supported_ops'],
            'builder_constraints' => $builder_info['builder_constraints'],
        );

        // Only add the warning key when relevant — keeps clean responses noise-free.
        if ($residual_content_warning !== null) {
            $response['residual_content_warning'] = $residual_content_warning;
        }

        $content_source_warning = $this->content_source_warning($post_id, $editor_type);
        if ($content_source_warning !== null) {
            $response['content_source_warning'] = $content_source_warning['message'];
            if ($content_source_warning['source_id'] !== null) {
                $response['content_source_id'] = $content_source_warning['source_id'];
            }
        }

        return new WP_REST_Response($response, 200);
    }

    /**
     * Explains, for get_blocks, when the blocks of a page are not what its URL
     * displays.
     *
     * Two cases, same principle as residual_content_warning:
     *   - the page is WordPress' "Posts page" (Settings > Reading,
     *     page_for_posts): WordPress renders the blog archive at its URL, never
     *     the page's own content;
     *   - its displayed content comes from another document — the Elementor
     *     archive template resolve_content_source() finds, which is also what
     *     the sync analyses (content_source_id).
     * Editing the page's own blocks then changes nothing a visitor sees; the
     * caller is told which post to edit instead, when there is one.
     *
     * @param int    $post_id     Post ID.
     * @param string $editor_type Builder slug.
     * @return array{message: string, source_id: int|null}|null
     */
    private function content_source_warning($post_id, $editor_type)
    {
        $is_posts_page = ((int) get_option('page_for_posts') === (int) $post_id) && (int) $post_id > 0;
        $source        = $this->resolve_content_source((int) $post_id, $editor_type);
        $source_id     = isset($source['source_id']) ? $source['source_id'] : null;

        if (!$is_posts_page && $source_id === null) {
            return null;
        }

        $message = $is_posts_page
            ? 'This page is the WordPress "Posts page" (Settings > Reading): its URL displays the blog archive, not the blocks listed above. '
            : '';

        if ($source_id !== null) {
            $title    = (string) get_the_title($source_id);
            $message .= "What visitors see at this page's URL comes from the Elementor archive template {$source_id}"
                      . ($title !== '' ? " (\"{$title}\")" : '')
                      . ", which is also what wp2ai analyses for this page. Editing the blocks above has no visible effect: "
                      . "the displayed content is edited through get_blocks and edit_blocks with wp_post_id {$source_id} — "
                      . 'a template edit applies everywhere that template is used.';
        } else {
            $message .= "Editing them has no visible effect: the listing is rendered by the theme's archive template.";
        }

        return array('message' => $message, 'source_id' => $source_id);
    }

    // ─── Endpoint: POST /blocks/{post_id} ────────────────────────────────────

    /**
     * Applies an ordered array of operations to a post's content.
     *
     * Supported ops:
     *   replace       — replace the content of the block identified by 'id'
     *   insert_before — insert new content before the block identified by 'id'
     *   insert_after  — insert new content after the block identified by 'id'
     *   delete        — remove the block identified by 'id'
     *   move          — move the block 'from' to just before the block 'to'
     *   replace_all   — replace the entire post content: Classic Editor posts, and the
     *                   blank draft handle_create_draft() writes on a block-editor site
     *                   (is_blank_gutenberg_draft()). Refused on any other post with
     *                   replace_all_not_supported_on_gutenberg / replace_all_not_supported.
     *
     * Builder constraints are enforced and returned as op-level errors — the
     * response always includes per-op results so the AI knows exactly what worked.
     *
     * Expected payload:
     *   {
     *     "ops": [
     *       { "op": "replace",       "id": "gb-2",        "content": "..." },
     *       { "op": "insert_after",  "id": "gb-0",        "content": "..." },
     *       { "op": "delete",        "id": "aa48626" },
     *       { "op": "move",          "from": "gb-1",      "to": "gb-3" },
     *       { "op": "replace_all",   "content": "..." }
     *     ]
     *   }
     *
     * @param WP_REST_Request $request REST request with post_id route param and JSON body.
     * @return WP_REST_Response
     */
    public function handle_post_blocks($request)
    {
        $post_id = (int) $request->get_param('post_id');
        $post    = get_post($post_id);

        if (!$post) {
            return $this->error_response('post_not_found', "Post {$post_id} not found.", 404);
        }

        $body = $request->get_json_params() ?? array();
        $ops  = isset($body['ops']) && is_array($body['ops']) ? $body['ops'] : array();

        if (empty($ops)) {
            return $this->error_response('missing_ops', 'ops array is missing or empty.', 400);
        }

        $editor_type = $this->detect_builder($post_id, $post->post_content);

        // Load builder-specific data once before processing ops
        $post_content   = $post->post_content;
        $elementor_data = null;
        $bricks_data    = null;

        if ($editor_type === 'elementor') {
            $raw = $this->get_elementor_json($post_id);
            $elementor_data = json_decode($raw, true);
        }
        if ($editor_type === 'bricks') {
            // Bricks stores a PHP array, not JSON — see get_bricks_elements().
            $bricks_data = $this->get_bricks_elements($post_id, 'content');
        }

        $applied = array();
        $failed  = array();
        $dirty   = false; // true when content has been modified

        // ── Gutenberg path-map batch path ────────────────────────────────────
        // Parse the block tree ONCE. Build a path map using the same
        // collect_gb_block_entries() traversal that GET /blocks uses — so every
        // gb-N in the map corresponds exactly to the gb-N the AI received.
        //
        // Each map entry stores the precise path to the block inside the parsed
        // tree (e.g. [3, 'innerBlocks', 1, 'innerBlocks', 0]) along with its
        // parent path, local index within that parent, and stable attr ID if any.
        //
        // Ops mutate the parsed $gb_blocks array in-memory via these paths:
        //   replace  → mutate innerHTML/innerContent via path reference
        //   delete   → collect (parent_path, local_idx) pairs, then apply all in
        //              a single pass sorted by (depth desc, local_idx desc) so
        //              inner deletions run before outer ones, and sibling
        //              deletions run from highest to lowest index — preventing
        //              any index drift within the same parent array.
        //   insert   → resolve anchor path, splice new blocks into parent array
        //   move     → remove from source, insert at target (top-level only)
        //   replace_all → replace entire block tree
        //
        // serialize_blocks() is called exactly ONCE at the end.
        if ($editor_type === 'gutenberg' && function_exists('parse_blocks') && function_exists('serialize_blocks')) {

            // Parse once — all ops will mutate this array.
            $gb_blocks = parse_blocks($post_content);

            // Build path map from the same traversal as GET /blocks.
            // Result: 'gb-N' => ['path', 'parent_path', 'local_idx', 'id', 'top_level']
            $gb_path_map = array();
            $this->gb_build_path_map($gb_blocks, array(), true, $gb_path_map);

            // Collect delete ops for deferred sorted application.
            // We store only the original block ID and re-resolve parent_path/local_idx
            // from the path map at apply time. This guarantees the index is current
            // even if preceding insert_before/insert_after/move ops shifted positions
            // via gb_map_sync_after_splice after the delete op was already registered.
            // Each entry: ['original_id' => string]
            $pending_deletes = array();

            foreach ($ops as $i => $op_raw) {
                if (!is_array($op_raw)) {
                    $failed[] = array('index' => $i, 'code' => 'invalid_op', 'reason' => 'This op is not an object.');
                    continue;
                }

                $op      = isset($op_raw['op'])     ? sanitize_key((string) $op_raw['op'])       : '';
                $id      = isset($op_raw['id'])      ? sanitize_text_field((string) $op_raw['id'])  : '';
                $from    = isset($op_raw['from'])    ? sanitize_text_field((string) $op_raw['from']) : '';
                $to      = isset($op_raw['to'])      ? sanitize_text_field((string) $op_raw['to'])   : '';
                $content = isset($op_raw['content']) ? (string) $op_raw['content']                   : '';

                switch ($op) {

                    // ── replace ──────────────────────────────────────────────
                    case 'replace':
                        if (empty($id)) { $failed[] = array('op' => $op, 'code' => 'missing_id', 'reason' => '"id" is required for replace.'); break; }

                        $result = $this->gb_path_replace($gb_blocks, $gb_path_map, $id, $content);
                        if ($result['success']) {
                            $applied[] = array('op' => 'replace', 'id' => $id);
                            $dirty = true;
                        } else {
                            $failed[] = $this->blocks_failure('replace', $id, $result);
                        }
                        break;

                    // ── insert_before / insert_after ─────────────────────────
                    case 'insert_before':
                    case 'insert_after':
                        if (empty($id))      { $failed[] = array('op' => $op, 'code' => 'missing_id', 'reason' => '"id" is required.');      break; }
                        if (empty($content)) { $failed[] = array('op' => $op, 'code' => 'missing_content', 'reason' => '"content" is required.'); break; }

                        $before = ($op === 'insert_before');
                        $result = $this->gb_path_insert($gb_blocks, $gb_path_map, $id, $content, $before);
                        if ($result['success']) {
                            $applied[] = array('op' => $op, 'id' => $id);
                            $dirty = true;
                        } else {
                            $failed[] = array('op' => $op, 'id' => $id, 'code' => isset($result['code']) ? $result['code'] : 'op_failed', 'reason' => $result['reason']);
                        }
                        break;

                    // ── delete ───────────────────────────────────────────────
                    case 'delete':
                        if (empty($id)) { $failed[] = array('op' => $op, 'code' => 'missing_id', 'reason' => '"id" is required for delete.'); break; }

                        $entry = $this->gb_path_resolve($gb_path_map, $id);
                        if ($entry === null) {
                            $failed[] = array('op' => 'delete', 'id' => $id, 'code' => 'block_not_found', 'reason' => "Block '{$id}' not found. GET /blocks returns the current block list.");
                            break;
                        }
                        // Defer deletion — local_idx/parent_path resolved at apply
                        // time so any inserts or moves in this batch don't stale them.
                        $pending_deletes[] = array('original_id' => $id);
                        break;

                    // ── move ─────────────────────────────────────────────────
                    case 'move':
                        if (empty($from) || empty($to)) { $failed[] = array('op' => $op, 'code' => 'missing_move_ids', 'reason' => '"from" and "to" are required for move.'); break; }

                        $result = $this->gb_path_move($gb_blocks, $gb_path_map, $from, $to);
                        if ($result['success']) {
                            $applied[] = array('op' => 'move', 'from' => $from, 'to' => $to);
                            $dirty = true;
                        } else {
                            $failed[] = array('op' => 'move', 'from' => $from, 'to' => $to, 'code' => isset($result['code']) ? $result['code'] : 'op_failed', 'reason' => $result['reason']);
                        }
                        break;

                    // ── replace_all ──────────────────────────────────────────
                    // Only on the blank draft handle_create_draft() writes, as
                    // the block tree stands at this op: on any other block-editor
                    // post it would discard every existing block at once.
                    case 'replace_all':
                        if (empty($content)) { $failed[] = array('op' => $op, 'code' => 'missing_content', 'reason' => '"content" is required for replace_all.'); break; }
                        if (!$this->is_blank_gutenberg_draft(serialize_blocks($gb_blocks))) {
                            $failed[] = $this->replace_all_refusal('gutenberg');
                            break;
                        }

                        $gb_blocks   = parse_blocks($this->kses_written_content($content));
                        $gb_path_map = array();
                        $this->gb_build_path_map($gb_blocks, array(), true, $gb_path_map);
                        $pending_deletes = array();
                        $applied[] = array('op' => 'replace_all');
                        $dirty = true;
                        break;

                    default:
                        $failed[] = array('op' => $op ?: '(empty)', 'code' => 'unknown_op', 'reason' => "Unknown op '{$op}'. Supported: replace, insert_before, insert_after, delete, move"
                            . ($this->is_blank_gutenberg_draft(serialize_blocks($gb_blocks)) ? ', replace_all.' : '. replace_all is accepted on Classic Editor posts and on the blank draft create_draft makes.'));
                }
            }

            // Apply all pending deletes in a single sorted pass.
            // Re-resolve each block's position from the current path map — which
            // has been updated by any preceding insert/move ops via
            // gb_map_sync_after_splice. This prevents stale local_idx values
            // when inserts or moves ran after the delete op was registered.
            // Sort: deeper blocks first (prevents parent removal before child),
            // then by descending local_idx within the same parent (prevents
            // sibling index shift — removing index 8 before index 5 keeps index
            // 5 stable regardless of what happened at index 8).
            if (!empty($pending_deletes)) {
                $resolved_deletes = array();
                foreach ($pending_deletes as $del) {
                    $r_entry = $this->gb_path_resolve($gb_path_map, $del['original_id']);
                    if ($r_entry === null) {
                        $failed[] = array('op' => 'delete', 'id' => $del['original_id'], 'code' => 'block_not_found', 'reason' => "Block '{$del['original_id']}' could not be located for deletion — it may have been removed by a preceding op in this batch.");
                        continue;
                    }
                    $resolved_deletes[] = array(
                        'parent_path' => $r_entry['parent_path'],
                        'local_idx'   => $r_entry['local_idx'],
                        'depth'       => count($r_entry['parent_path']),
                        'original_id' => $del['original_id'],
                    );
                }
                usort($resolved_deletes, function($a, $b) {
                    if ($a['depth'] !== $b['depth']) return $b['depth'] - $a['depth']; // deeper first
                    return $b['local_idx'] - $a['local_idx'];                          // higher idx first
                });
                foreach ($resolved_deletes as $del) {
                    $parent = &$this->gb_get_by_path($gb_blocks, $del['parent_path']);
                    if (isset($parent[$del['local_idx']])) {
                        array_splice($parent, $del['local_idx'], 1);
                        $applied[] = array('op' => 'delete', 'id' => $del['original_id']);
                        $dirty = true;
                    } else {
                        $failed[] = array('op' => 'delete', 'id' => $del['original_id'], 'code' => 'block_not_found', 'reason' => "Block '{$del['original_id']}' could not be deleted — index out of range after prior ops.");
                    }
                    unset($parent);
                }
                $this->gb_cleanup_orphan_spacers($gb_blocks);
            }

            // Serialize once — only if something changed.
            if ($dirty) {
                $post_content = serialize_blocks($gb_blocks);
            }

        } else {
        // ── Non-Gutenberg path (Elementor, Bricks, Classic) ──────────────────
        // Also used as fallback when parse_blocks is unavailable.
        // Each op re-parses/re-serializes independently (no snapshot needed since
        // these builders use stable IDs or independent meta structures).

        foreach ($ops as $i => $op_raw) {
            if (!is_array($op_raw)) {
                $failed[] = array('index' => $i, 'code' => 'invalid_op', 'reason' => 'This op is not an object.');
                continue;
            }

            $op      = isset($op_raw['op'])      ? sanitize_key((string) $op_raw['op'])      : '';
            $id      = isset($op_raw['id'])       ? sanitize_text_field((string) $op_raw['id']) : '';
            $from    = isset($op_raw['from'])     ? sanitize_text_field((string) $op_raw['from']) : '';
            $to      = isset($op_raw['to'])       ? sanitize_text_field((string) $op_raw['to'])   : '';
            $content = isset($op_raw['content'])  ? (string) $op_raw['content']              : '';

            switch ($op) {

                // ── replace ──────────────────────────────────────────────────
                case 'replace':
                    if (empty($id)) { $failed[] = array('op' => $op, 'code' => 'missing_id', 'reason' => '"id" is required for replace.'); break; }

                    $result = $this->blocks_op_replace($editor_type, $post_content, $elementor_data, $bricks_data, $id, $content);
                    if ($result['success']) {
                        $this->blocks_apply_result($result, $post_content, $elementor_data, $bricks_data);
                        $applied[] = array('op' => 'replace', 'id' => $id);
                        $dirty = true;
                    } else {
                        $failed[] = $this->blocks_failure('replace', $id, $result);
                    }
                    break;

                // ── insert_before / insert_after ─────────────────────────────
                case 'insert_before':
                case 'insert_after':
                    if (empty($id)) { $failed[] = array('op' => $op, 'code' => 'missing_id', 'reason' => '"id" is required.'); break; }
                    if (empty($content)) { $failed[] = array('op' => $op, 'code' => 'missing_content', 'reason' => '"content" is required.'); break; }

                    $before = ($op === 'insert_before');
                    $result = $this->blocks_op_insert($editor_type, $post_content, $id, $content, $before);
                    if ($result['success']) {
                        $post_content = $result['content'];
                        $applied[] = array('op' => $op, 'id' => $id);
                        $dirty = true;
                    } else {
                        $failed[] = array('op' => $op, 'id' => $id, 'code' => isset($result['code']) ? $result['code'] : 'op_failed', 'reason' => $result['reason']);
                    }
                    break;

                // ── delete ───────────────────────────────────────────────────
                case 'delete':
                    if (empty($id)) { $failed[] = array('op' => $op, 'code' => 'missing_id', 'reason' => '"id" is required for delete.'); break; }

                    $result = $this->blocks_op_delete($editor_type, $post_content, $elementor_data, $bricks_data, $id);
                    if ($result['success']) {
                        $this->blocks_apply_result($result, $post_content, $elementor_data, $bricks_data);
                        $applied[] = array('op' => 'delete', 'id' => $id);
                        $dirty = true;
                    } else {
                        $failed[] = array('op' => 'delete', 'id' => $id, 'code' => isset($result['code']) ? $result['code'] : 'op_failed', 'reason' => $result['reason']);
                    }
                    break;

                // ── move ─────────────────────────────────────────────────────
                case 'move':
                    if (empty($from) || empty($to)) { $failed[] = array('op' => $op, 'code' => 'missing_move_ids', 'reason' => '"from" and "to" are required for move.'); break; }

                    $result = $this->blocks_op_move($editor_type, $post_content, $from, $to);
                    if ($result['success']) {
                        $post_content = $result['content'];
                        $applied[] = array('op' => 'move', 'from' => $from, 'to' => $to);
                        $dirty = true;
                    } else {
                        $failed[] = array('op' => 'move', 'from' => $from, 'to' => $to, 'code' => isset($result['code']) ? $result['code'] : 'op_failed', 'reason' => $result['reason']);
                    }
                    break;

                // ── replace_all ──────────────────────────────────────────────
                case 'replace_all':
                    if (empty($content)) { $failed[] = array('op' => $op, 'code' => 'missing_content', 'reason' => '"content" is required for replace_all.'); break; }

                    if ($editor_type === 'elementor' || $editor_type === 'bricks') {
                        $failed[] = array(
                            'op'     => 'replace_all',
                            'code'   => 'replace_all_not_supported',
                            'reason' => "replace_all is not supported for {$editor_type}. The page content lives in the builder's meta, not in post_content. replace ops on individual block IDs edit it.",
                        );
                        break;
                    }
                    // Classic Editor only. A block-editor post reaches this branch
                    // only without parse_blocks, which leaves its blank draft
                    // unrecognisable: refused too.
                    if ($editor_type !== 'classic') {
                        $failed[] = $this->replace_all_refusal($editor_type);
                        break;
                    }

                    $post_content = $this->kses_written_content($content);
                    $applied[] = array('op' => 'replace_all');
                    $dirty = true;
                    break;

                default:
                    $failed[] = array('op' => $op ?: '(empty)', 'code' => 'unknown_op', 'reason' => "Unknown op '{$op}'. Supported: replace, insert_before, insert_after, delete, move"
                        . ($editor_type === 'classic' ? ', replace_all.' : '.'));
            }
        }
        } // end non-Gutenberg path

        // Persist only if something changed
        $create_revision = !empty($body['create_revision']) && $body['create_revision'] === true;

        if ($dirty) {
            // ── create_revision path — create a WP revision instead of writing live ──
            // When create_revision:true is passed (e.g. when require_approval is active
            // on the MCP side), apply ops to a revision rather than the live post.
            // The MCP tool then queues a pending_publications entry for human validation.
            // This mirrors the B2 unified path used by apply_content_patch / patch-content.
            if ($create_revision) {
                // Normalize Gutenberg block separators: --><!-- becomes -->\n\n<!--
                // Required so the Gutenberg JS editor correctly tokenizes blocks.
                if ($editor_type !== 'elementor' && $editor_type !== 'bricks') {
                    $post_content = preg_replace('/-->(\s*)<!--/', "-->\n\n<!--", $post_content);
                }

                $revision_data = get_post($post_id, ARRAY_A);
                if (!is_array($revision_data)) {
                    return $this->error_response('post_data_error', 'Could not read post data.', 500);
                }

                // Set current timestamp so the revision date is accurate in WP Admin.
                $revision_data['post_modified']     = current_time('mysql');
                $revision_data['post_modified_gmt'] = current_time('mysql', true);

                // Apply patched content — builder metas are saved separately below.
                if ($editor_type !== 'elementor' && $editor_type !== 'bricks') {
                    $revision_data['post_content'] = $post_content;
                }

                // Bypass wp_kses_post so Gutenberg block comment attrs (JSON with HTML
                // values) are not corrupted. Content originates from a trusted AI assistant
                // via an authenticated endpoint. Revisions are not published without
                // explicit user validation.
                self::$wp2ai_saving = true;
                add_filter('wp_insert_post_data', array('WP2AI_REST_API', 'fix_block_json_escapes'), 99);

                kses_remove_filters();
                $revision_id = _wp_put_post_revision($revision_data);
                kses_init_filters();

                remove_filter('wp_insert_post_data', array('WP2AI_REST_API', 'fix_block_json_escapes'), 99);
                self::$wp2ai_saving = false;

                if (is_wp_error($revision_id) || !$revision_id) {
                    $msg = is_wp_error($revision_id) ? $revision_id->get_error_message() : 'Unknown error';
                    return $this->error_response('revision_create_failed', "Failed to create revision: {$msg}", 500);
                }

                // Persist builder metas on the revision.
                // _wp_put_post_revision() only captures post_title and post_content —
                // custom metas must be saved manually for Elementor and Bricks previews.
                // Each one that does not land is reported in not_written.
                $not_written = array();
                if ($editor_type === 'elementor' && is_array($elementor_data)) {
                    // JSON_UNESCAPED_UNICODE preserves UTF-8 chars (é,è,ê…) instead of
                    // encoding them as \uXXXX. Without it, wp's DB layer strips the
                    // backslash → \u00e9 becomes literal u00e9, breaking Elementor rendering.
                    // wp_slash() mirrors Elementor's own storage convention.
                    $el_json = wp_json_encode($elementor_data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    if ($el_json !== false) {
                        $this->put_revision_meta($revision_id, '_elementor_data', $el_json, $not_written);
                    } else {
                        $not_written[] = array('meta' => '_elementor_data', 'code' => 'elementor_data_invalid');
                    }
                } else {
                    // Snapshot current live Elementor data for accurate preview rendering.
                    $current_el = get_post_meta($post_id, '_elementor_data', true);
                    if (!empty($current_el)) {
                        $this->put_revision_meta($revision_id, '_elementor_data', $current_el, $not_written);
                    }
                }

                if ($editor_type === 'bricks' && is_array($bricks_data)) {
                    // Stored as the array Bricks reads. A refused or altered write
                    // leaves a revision without the edit: drop it and say so.
                    $outcome = $this->put_bricks_elements($revision_id, $bricks_data, 'content');
                    if ($outcome !== 'stored') {
                        wp_delete_post_revision($revision_id);
                        return $this->bricks_write_error($outcome, 'revision');
                    }
                } else {
                    $current_bricks = get_post_meta($post_id, '_bricks_page_content_2', true);
                    if (!empty($current_bricks)) {
                        $this->put_revision_meta($revision_id, '_bricks_page_content_2', $current_bricks, $not_written);
                    }
                }

                // Record changed fields so handle_apply_revision() can do a targeted update
                // instead of restoring all fields (prevents concurrent corrections from stomping).
                $changed_keys = array('content');
                if ($editor_type === 'elementor') $changed_keys = array('elementor_data');
                if ($editor_type === 'bricks')    $changed_keys = array('bricks_data');
                $fields_raw = implode(',', $changed_keys);
                $this->note_revision_meta(update_metadata('post', $revision_id, '_wp2ai_fields_changed', $fields_raw), $revision_id, '_wp2ai_fields_changed', wp_unslash($fields_raw), $not_written);

                // Fingerprint the live state the ops were computed against. Nothing
                // in this branch writes to the live post, so it still holds the base
                // state. handle_apply_revision() compares it before writing.
                if (!$this->store_revision_base_fingerprint($revision_id, $post_id, $changed_keys)) {
                    $not_written[] = array('meta' => '_wp2ai_base_fingerprint', 'code' => 'revision_meta_not_written');
                }

                // projected_content_raw — the full patched Gutenberg HTML after applying
                // all ops, returned so the MCP can pass it to EF dry_run simulation.
                // For Elementor and Bricks there is no HTML to return, so the patched
                // builder tree is projected to plain text instead (see below).
                $edit_blocks_response = array(
                    'success'        => count($applied) > 0,
                    'post_id'        => $post_id,
                    'editor_type'    => $editor_type,
                    'applied'        => $applied,
                    'failed'         => $failed,
                    'code'           => empty($failed) ? null : 'ops_failed',
                    'persisted'      => false,
                    'wp_revision_id' => (int) $revision_id,
                    // fields_changed — see handle_create_revision(): the exact set
                    // persisted in _wp2ai_fields_changed and replayed on apply.
                    'fields_changed' => $changed_keys,
                );
                // The revision exists but lacks what its preview or apply reads.
                if (!empty($not_written)) {
                    $edit_blocks_response['success']     = false;
                    $edit_blocks_response['code']        = 'revision_incomplete';
                    $edit_blocks_response['not_written'] = $not_written;
                }
                if ($editor_type !== 'elementor' && $editor_type !== 'bricks') {
                    $edit_blocks_response['projected_content_raw'] = $post_content;
                } else {
                    // Elementor / Bricks dry-run parity: there is no post_content to
                    // return, so project the patched builder tree to the pseudo-HTML
                    // the evaluate_content dry_run derives its structural verdicts
                    // from — see the section above build_builder_projected_html().
                    $projected_html = null;
                    if ($editor_type === 'elementor' && is_array($elementor_data)) {
                        $projected_html = $this->build_builder_projected_html($elementor_data, 'elementor', $post_id);
                    } elseif ($editor_type === 'bricks' && is_array($bricks_data)) {
                        $projected_html = $this->build_builder_projected_html($bricks_data, 'bricks');
                    }
                    if ($projected_html !== null) {
                        $edit_blocks_response['projected_content_raw'] = $projected_html;
                    }
                }

                $edit_blocks_response = $this->with_removed_elements($edit_blocks_response);
                return new WP_REST_Response($edit_blocks_response, 200);
            }

            // ── Direct write path — apply ops to the live post immediately ────────
            // Default behavior when create_revision is not requested.
            // Use kses bypass so Gutenberg block markup (JSON attrs in comments) is not corrupted.
            // Content originates from an authenticated MCP endpoint, not public user input.

            // Capture the pre-action state as a WP revision so the MCP can store a
            // revision_id in action_logs and offer rollback via wp_restore_post_revision().
            $rollback_not_written = array();
            $rollback_revision_id = $this->save_rollback_revision($post_id, $rollback_not_written);

            self::$unmarked_write_revisions = array();
            self::$wp2ai_saving = true;
            add_filter('wp_insert_post_data', array('WP2AI_REST_API', 'fix_block_json_escapes'), 99);
            kses_remove_filters();

            $update_args = array('ID' => $post_id);
            if ($editor_type !== 'elementor' && $editor_type !== 'bricks') {
                $update_args['post_content'] = $post_content;
            }
            wp_update_post($update_args);

            kses_init_filters();
            remove_filter('wp_insert_post_data', array('WP2AI_REST_API', 'fix_block_json_escapes'), 99);
            self::$wp2ai_saving = false;
            $this->take_unmarked_write_revisions($rollback_not_written);

            // Persist builder meta
            if ($editor_type === 'elementor' && is_array($elementor_data)) {
                // Stored exactly as built — the untouched rest of the page is not
                // re-sanitized by Elementor's REST callback — and read back; see
                // put_elementor_data(). An encode failure writes nothing.
                $el_outcome = $this->put_elementor_data($post_id, $elementor_data);
                if ($el_outcome === 'encode_failed' || $el_outcome === 'blocked') {
                    return $this->elementor_write_error($el_outcome);
                }

                // Elementor caches the rendered HTML of every element in
                // _elementor_element_cache and only invalidates it inside
                // Document::save() — a method this plugin bypasses by writing
                // _elementor_data directly. Without this deletion the front-end
                // keeps serving the HTML from before the correction until the
                // cache TTL expires, while _elementor_data already holds the new
                // content: get_blocks and the Elementor canvas show the edit, the
                // rendered page does not.
                // Unlike _elementor_css this deletion carries no risk: it only
                // forces a re-render from the existing _elementor_data and changes
                // no stylesheet filename, so no cached HTML can end up pointing at
                // a CSS file that no longer exists.
                delete_post_meta($post_id, '_elementor_element_cache');

                // Something rewrote the value on save: the cache above is already
                // invalidated so the page renders what was stored, and the caller
                // is told the edit did not land as built.
                if ($el_outcome === 'altered') {
                    return $this->elementor_write_error($el_outcome);
                }
                // _elementor_css is deliberately NOT deleted here: edit_blocks only
                // changes widget text, styles are unaffected. Deleting it forces
                // Elementor to regenerate a CSS file under a new hash, and any page
                // cache still serving HTML that references the old filename renders
                // the page unstyled. External page caches (WP Rocket, LiteSpeed…) are
                // the user's responsibility — same rationale as the apply-revision path.
            }
            if ($editor_type === 'bricks' && is_array($bricks_data)) {
                $outcome = $this->put_bricks_elements($post_id, $bricks_data, 'content');
                if ($outcome !== 'stored') {
                    return $this->bricks_write_error($outcome, 'live post');
                }
            }
        }

        $direct_response = array(
            'success'        => count($applied) > 0 && count($failed) === 0,
            'post_id'        => $post_id,
            'editor_type'    => $editor_type,
            'applied'        => $applied,
            'failed'         => $failed,
            'code'           => empty($failed) ? null : 'ops_failed',
            'persisted'      => $dirty,
            // Revision ID of the pre-action state — present only for direct-write
            // paths (create_revision=false). The MCP stores this in action_logs
            // so the action can be rolled back via wp_restore_post_revision().
            'wp_revision_id' => $rollback_revision_id ?? null,
        );
        // The write is made, but its undo will not put back what the
        // rollback revision lacks, or will be refused for want of a mark.
        if (!empty($rollback_not_written)) {
            $direct_response['success']     = false;
            $direct_response['code']        = 'rollback_state_not_written';
            $direct_response['not_written'] = $rollback_not_written;
        }
        return new WP_REST_Response($this->with_removed_elements($direct_response), 200);
    }


    // ─── Block enumeration helpers ────────────────────────────────────────────

    /**
     * Returns a flat indexed list of content blocks for a post, normalised
     * across all supported builders.
     *
     * @param int    $post_id      WordPress post ID.
     * @param string $post_content Post content string.
     * @param string $editor_type  Detected builder type.
     * @return array Indexed block entries.
     */
    private function enumerate_blocks($post_id, $post_content, $editor_type)
    {
        switch ($editor_type) {
            case 'gutenberg':
                return $this->enumerate_gutenberg_blocks($post_content);
            case 'elementor':
                return $this->enumerate_elementor_blocks($this->get_elementor_json($post_id));
            case 'bricks':
                // Bricks stores a PHP array, not JSON — see get_bricks_elements().
                return $this->enumerate_bricks_blocks($this->get_bricks_elements($post_id, 'content'));
            default:
                return $this->enumerate_classic_blocks($post_content);
        }
    }

    /**
     * Enumerates Gutenberg blocks as a flat indexed list.
     *
     * Top-level blocks are enumerated directly (top_level=true).
     * Blocks nested inside innerBlocks of groups/columns/etc. are also
     * enumerated (top_level=false) — they can be replaced by stable attr ID
     * but cannot be used as anchors for insert_before/insert_after/move.
     *
     * ID resolution order: anchor → id → uniqueID → uniqueId → blockID → uid.
     * Falls back to positional 'gb-{index}' for blocks with no stable attr ID.
     *
     * @param string $post_content Gutenberg post_content.
     * @return array
     */
    private function enumerate_gutenberg_blocks($post_content)
    {
        if (!function_exists('parse_blocks')) {
            return array();
        }

        $blocks = parse_blocks($post_content);
        $result = array();
        $this->collect_gb_block_entries($blocks, $result, true);
        return $result;
    }

    /**
     * Recursively collects Gutenberg block entries for the flat enumeration.
     *
     * @param array  $blocks    Parsed blocks array.
     * @param array &$result    Flat result list (passed by reference).
     * @param bool   $top_level Whether these blocks are at the top level.
     */
    private function collect_gb_block_entries($blocks, &$result, $top_level)
    {
        // Attr keys to probe for a stable block ID (priority order).
        $id_attr_keys = array('anchor', 'id', 'uniqueID', 'uniqueId', 'blockID', 'uid');

        // Content-less structural blocks that we recurse into but do not list.
        $structural_types = array(
            'core/columns', 'core/column', 'core/group', 'core/cover',
            'core/media-text', 'core/details', 'core/template-part',
        );

        foreach ($blocks as $block) {
            if (empty($block['blockName'])) {
                continue; // freeform / raw HTML fragment — skip
            }

            $block_name = (string) $block['blockName'];
            $attrs      = (isset($block['attrs']) && is_array($block['attrs'])) ? $block['attrs'] : array();
            $inner_html = isset($block['innerHTML']) ? (string) $block['innerHTML'] : '';

            // Resolve a stable block ID from attrs
            $stable_id = '';
            foreach ($id_attr_keys as $key) {
                if (!empty($attrs[$key]) && is_string($attrs[$key])) {
                    $stable_id = (string) $attrs[$key];
                    break;
                }
            }

            $is_structural = in_array($block_name, $structural_types, true);

            if (!$is_structural) {
                $index       = count($result);
                $positional  = 'gb-' . $index;
                $block_type  = $this->gb_block_name_to_type($block_name);
                $preview     = $this->gb_block_preview($block_name, $attrs, $inner_html);

                $entry = array(
                    'index'       => $index,
                    'id'          => !empty($stable_id) ? $stable_id : $positional,
                    'type'        => $block_type,
                    'preview'     => $preview,
                    'content_raw' => function_exists('serialize_block') ? serialize_block($block) : $inner_html,
                    'top_level'      => $top_level,
                    // True when this block wraps inner blocks (buttons, columns, group…).
                    // op:replace is unsafe on such blocks — use insert_before + delete instead.
                    'has_inner_blocks' => !empty($block['innerBlocks']),
                );

                // Expose positional ID separately when a stable ID exists,
                // so the AI always knows what 'gb-N' refers to.
                if (!empty($stable_id)) {
                    $entry['positional_id'] = $positional;
                }

                // Heading level
                if ($block_name === 'core/heading' && isset($attrs['level'])) {
                    $entry['level'] = (int) $attrs['level'];
                }

                $result[] = $entry;
            }

            // Recurse into innerBlocks (columns, groups, etc.)
            if (!empty($block['innerBlocks'])) {
                $this->collect_gb_block_entries($block['innerBlocks'], $result, false);
            }
        }
    }

    /**
     * Maps a Gutenberg block name to a human-readable type string.
     *
     * @param string $block_name Full block name (e.g. 'core/paragraph').
     * @return string
     */
    private function gb_block_name_to_type($block_name)
    {
        $map = array(
            'core/paragraph'    => 'paragraph',
            'core/heading'      => 'heading',
            'core/image'        => 'image',
            'core/list'         => 'list',
            'core/list-item'    => 'list-item',
            'core/quote'        => 'quote',
            'core/pullquote'    => 'pullquote',
            'core/code'         => 'code',
            'core/preformatted' => 'preformatted',
            'core/html'         => 'html',
            'core/table'        => 'table',
            'core/embed'        => 'embed',
            'core/video'        => 'video',
            'core/audio'        => 'audio',
            'core/separator'    => 'separator',
            'core/spacer'       => 'spacer',
            'core/buttons'      => 'buttons',
            'core/button'       => 'button',
            'core/gallery'      => 'gallery',
            'core/file'         => 'file',
        );

        if (isset($map[$block_name])) {
            return $map[$block_name];
        }

        // For third-party blocks, use the suffix after the last '/'
        $parts = explode('/', $block_name);
        return end($parts) ?: $block_name;
    }

    /**
     * Extracts a short plain-text preview from a Gutenberg block.
     *
     * @param string $block_name Block name.
     * @param array  $attrs      Block attributes.
     * @param string $inner_html Block innerHTML.
     * @return string Plain-text preview, max 120 chars.
     */
    private function gb_block_preview($block_name, $attrs, $inner_html)
    {
        // For blocks with no displayable text, return a descriptive tag that
        // includes the most useful identifying attribute so the AI can distinguish
        // between multiple instances of the same block type (e.g. two spacers with
        // different heights, two images with different alt texts).
        switch ($block_name) {
            case 'core/spacer':
                // height stored as integer (px value) or string (e.g. '60px').
                $h = isset($attrs['height']) ? (string) $attrs['height'] : '';
                $h = rtrim($h, 'px');
                return '[spacer' . (is_numeric($h) ? ' ' . $h . 'px' : '') . ']';

            case 'core/separator':
                $hint = '';
                if (!empty($attrs['style']) && is_string($attrs['style'])) $hint = $attrs['style'];
                elseif (!empty($attrs['className']) && is_string($attrs['className'])) $hint = $attrs['className'];
                return '[separator' . (!empty($hint) ? ' ' . $hint : '') . ']';

            case 'core/image':
                $alt = isset($attrs['alt']) ? trim((string) $attrs['alt']) : '';
                if (!empty($alt)) return '[image: ' . $this->block_preview_cut($alt, 80) . ']';
                $url = isset($attrs['url']) ? (string) $attrs['url'] : '';
                return '[image' . (!empty($url) ? ': ' . basename($url) : '') . ']';

            case 'core/embed':
                $url      = isset($attrs['url']) ? (string) $attrs['url'] : '';
                $provider = isset($attrs['providerNameSlug']) ? (string) $attrs['providerNameSlug'] : '';
                $hint     = $provider ?: (!empty($url) ? (string) wp_parse_url($url, PHP_URL_HOST) : '');
                return '[embed' . (!empty($hint) ? ': ' . $hint : '') . ']';

            case 'core/video':
                $src = isset($attrs['src']) ? (string) $attrs['src'] : '';
                return '[video' . (!empty($src) ? ': ' . basename($src) : '') . ']';

            case 'core/audio':
                $src = isset($attrs['src']) ? (string) $attrs['src'] : '';
                return '[audio' . (!empty($src) ? ': ' . basename($src) : '') . ']';

            case 'core/gallery':
                $count = (!empty($attrs['ids']) && is_array($attrs['ids'])) ? count($attrs['ids']) : 0;
                return '[gallery' . ($count > 0 ? ' ' . $count . ' images' : '') . ']';

            case 'core/buttons':
            case 'core/button':
                $text = trim((string) preg_replace('/\s+/', ' ', wp_strip_all_tags(html_entity_decode($inner_html, ENT_QUOTES | ENT_HTML5, 'UTF-8'))));
                return '[button' . (!empty($text) ? ': ' . $this->block_preview_cut($text, 60) : '') . ']';
        }

        // Try text attr keys used by FAQ/accordion/card blocks
        $text_attr_keys = array('question', 'title', 'label', 'heading', 'name', 'text', 'content');
        foreach ($text_attr_keys as $key) {
            if (!empty($attrs[$key]) && is_string($attrs[$key])) {
                $text = wp_strip_all_tags(html_entity_decode($attrs[$key], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                if (strlen(trim($text)) >= 3) {
                    return $this->block_preview_cut(trim($text), 120);
                }
            }
        }

        // Fall back to innerHTML
        $text = wp_strip_all_tags(html_entity_decode($inner_html, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $text = (string) preg_replace('/\s+/', ' ', trim($text));
        return $this->block_preview_cut($text, 120);
    }

    /**
     * Cuts a block preview to a display width, '...' included.
     *
     * mb_strimwidth() whenever PHP has mbstring, so the previews stay exactly
     * what they were. Without mbstring — a PHP setting some hosts leave
     * unchecked, on which WordPress runs normally — mb_strimwidth() does not
     * exist and WordPress does not polyfill it: calling it was a fatal error on
     * every GET /blocks. The cut then counts characters with mb_strlen() and
     * mb_substr(), which WordPress does polyfill (wp-includes/compat.php).
     *
     * @param string $text  Plain text.
     * @param int    $width Maximum width, the trailing '...' included.
     * @return string
     */
    private function block_preview_cut($text, $width)
    {
        $text = (string) $text;
        if (function_exists('mb_strimwidth')) {
            return mb_strimwidth($text, 0, $width, '...');
        }
        if (mb_strlen($text, 'UTF-8') <= $width) {
            return $text;
        }
        return mb_substr($text, 0, max(0, $width - 3), 'UTF-8') . '...';
    }

    /**
     * Enumerates Elementor content widgets as a flat indexed list.
     *
     * Only text-bearing widget types are included (heading, text-editor, text,
     * button, icon-box, image-box, call-to-action). Sections and containers are
     * traversed but not listed.
     *
     * @param string $json Raw _elementor_data JSON.
     * @return array
     */
    private function enumerate_elementor_blocks($json)
    {
        $elements = json_decode($json, true);
        if (!is_array($elements)) {
            return array();
        }

        $result = array();
        $this->collect_el_block_entries($elements, $result);
        return $result;
    }

    /**
     * Maps Elementor widget types to their primary text-bearing settings field.
     *
     * Single source of truth for the three surfaces that address an Elementor
     * widget by ID:
     *   - collect_el_block_entries()   → GET /blocks enumeration
     *   - el_resolve_field()           → field to patch on edit_blocks replace
     *   - collect_elementor_locations() → location map for apply_content_patch
     *
     * These three used to carry their own copy of the same array. Keeping them
     * in sync matters: a type present in one but missing from another is either
     * enumerated without being writable, or writable without ever being listed.
     *
     * Only the PRIMARY field of each widget is listed here. Widgets carrying
     * several editable fields (icon-box description_text, alert_description,
     * call-to-action btn_text, ...) expose only their main one on this surface.
     * Full text extraction for analysis is a separate concern handled by
     * collect_elementor_text(), which intentionally covers more fields.
     *
     * Every entry must correspond to a control that actually exists on the
     * widget. A key pointing at a non-existent widget type is dead weight; a
     * field name pointing at a non-existent control makes replace write a key
     * Elementor never reads.
     *
     * @return array<string,string> widgetType => settings field name.
     */
    private function el_widget_text_fields()
    {
        return array(
            'heading'        => 'title',
            'text-editor'    => 'editor',
            'button'         => 'text',
            'icon-box'       => 'title_text',
            'image-box'      => 'title_text',
            'call-to-action' => 'title',
            'alert'          => 'alert_title',
        );
    }

    /**
     * Dedicated repeater entries for widgets whose repeater text the generic
     * introspection does not reliably reach — the repeater counterpart of
     * el_widget_text_fields(). Confirmed against Elementor 4.3.1:
     *
     *   nested-accordion  items[].item_title (TEXT). The repeater control's
     *                     type is 'nested-elements-repeater', not 'repeater'
     *                     (modules/nested-accordion/widgets/nested-accordion.php:
     *                     121-157), so el_introspect_widget_schema() never
     *                     collects it. Item content is not here: it lives in
     *                     the widget's child containers, which every walk
     *                     already descends into.
     *   nested-tabs       tabs[].tab_title (TEXT). Same 'nested-elements-repeater'
     *                     control type, same miss (modules/nested-tabs/widgets/
     *                     nested-tabs.php:117-173); tab content lives in child
     *                     containers like the accordion's.
     *   icon-list         icon_list[].text (TEXT) (includes/widgets/icon-list.php:
     *                     139-182). A plain 'repeater' that introspection does
     *                     read — but only when introspection runs at all; the
     *                     flat fallback map carries no repeater, so the list
     *                     text vanished whenever it did not.
     *
     * @return array<string, array<string, string[]>> widgetType => [repeater => sub fields].
     */
    private function el_widget_repeater_fields()
    {
        return array(
            'nested-accordion' => array('items' => array('item_title')),
            'nested-tabs'      => array('tabs' => array('tab_title')),
            'icon-list'      => array('icon_list' => array('text')),
        );
    }

    /**
     * Resolves the editorial text schema of an Elementor widget type.
     *
     * Introspects Elementor's own control definitions instead of relying on a
     * hardcoded list of fields, so widgets carrying several editable texts
     * (icon-box description_text, alert_description, ...) and third-party or
     * Pro widgets are covered without maintaining a map by hand.
     *
     * Returned shape:
     *   [
     *     'fields'    => ['title_text', 'description_text'],   // flat settings keys
     *     'repeaters' => ['tabs' => ['tab_title', 'tab_content']],
     *   ]
     *
     * Flat fields and repeaters are kept apart on purpose: a flat field is
     * addressed by name, a repeater sub-field needs a row index on top of it.
     *
     * Result is cached per widget TYPE for the lifetime of the request — never
     * per widget instance. A page with 70 icon-box widgets resolves the schema
     * once, then answers 69 times from the cache. Elementor caches the control
     * stack itself the same way (Controls_Manager::$stacks), so the expensive
     * part — register_controls() — also runs only once per type.
     *
     * @param string $widget_type Elementor widgetType (e.g. 'icon-box').
     * @return array{fields: array, repeaters: array} Never null; empty arrays
     *                                                when nothing is editable.
     */
    private function el_widget_schema($widget_type)
    {
        static $cache = array();

        if (isset($cache[$widget_type])) {
            return $cache[$widget_type];
        }

        $schema = $this->el_introspect_widget_schema($widget_type);

        // Fall back to the hardcoded map when introspection is unavailable
        // (Elementor not loaded), the type is not registered, an exception was
        // thrown, or the introspection came back empty for a type we know
        // carries text. The last case is the safety net that matters: losing a
        // widget that is editable today would be a silent regression.
        if ($schema === null || (empty($schema['fields']) && empty($schema['repeaters']))) {
            $map    = $this->el_widget_text_fields();
            $schema = array(
                'fields'    => isset($map[$widget_type]) ? array($map[$widget_type]) : array(),
                'repeaters' => array(),
            );
        }

        // Dedicated repeater entries fill what introspection misses, whatever
        // path produced the schema above. Never replaces a repeater that
        // introspection did describe.
        $dedicated = $this->el_widget_repeater_fields();
        if (isset($dedicated[$widget_type])) {
            foreach ($dedicated[$widget_type] as $repeater_key => $sub_fields) {
                if (!isset($schema['repeaters'][$repeater_key])) {
                    $schema['repeaters'][$repeater_key] = $sub_fields;
                }
            }
        }

        $cache[$widget_type] = $schema;
        return $schema;
    }

    /**
     * Queries Elementor's widget manager for a type's controls and filters them
     * down to the editorial text ones.
     *
     * Availability is checked before every hop: the 'elementor/loaded' action
     * must have fired, Plugin::$instance->widgets_manager must exist, and
     * get_widget_types() must return an object for this type (it returns null
     * for widgets that are not registered — Pro inactive, addon disabled).
     *
     * @param string $widget_type Elementor widgetType.
     * @return array|null Schema array, or null when introspection is not possible.
     */
    private function el_introspect_widget_schema($widget_type)
    {
        if ($widget_type === '' || !did_action('elementor/loaded') || !class_exists('\Elementor\Plugin')) {
            return null;
        }

        try {
            $elementor = \Elementor\Plugin::$instance;
            if (empty($elementor) || empty($elementor->widgets_manager)) {
                return null;
            }

            $widget = $elementor->widgets_manager->get_widget_types($widget_type);
            if (empty($widget) || !method_exists($widget, 'get_controls')) {
                return null;
            }

            $controls = $widget->get_controls();
            if (!is_array($controls)) {
                return null;
            }
        } catch (\Throwable $e) {
            // Third-party widgets can fatal inside register_controls(). Never let
            // that take down a REST response — fall back to the hardcoded map.
            return null;
        }

        $fields    = array();
        $repeaters = array();

        foreach ($controls as $key => $control) {
            if (!is_array($control)) continue;

            $name = isset($control['name']) ? (string) $control['name'] : (string) $key;
            $type = isset($control['type']) ? (string) $control['type'] : '';

            // Repeaters carry their sub-controls in a 'fields' array. Their text
            // lives one level down, in settings[<repeater>][<row>][<sub field>],
            // so they are collected separately rather than flattened here.
            if ($type === 'repeater') {
                $sub_fields = array();

                if (!empty($control['fields']) && is_array($control['fields'])) {
                    foreach ($control['fields'] as $sub_key => $sub_control) {
                        if (!is_array($sub_control)) continue;
                        $sub_name = isset($sub_control['name']) ? (string) $sub_control['name'] : (string) $sub_key;
                        if ($this->el_control_is_editorial($sub_name, $sub_control)) {
                            $sub_fields[] = $sub_name;
                        }
                    }
                }

                if (!empty($sub_fields)) {
                    $repeaters[$name] = $sub_fields;
                }
                continue;
            }

            if ($this->el_control_is_editorial($name, $control)) {
                $fields[] = $name;
            }
        }

        return array('fields' => $fields, 'repeaters' => $repeaters);
    }

    /**
     * Decides whether a single Elementor control holds editorial text.
     *
     * Retained only when ALL of the following hold:
     *   - type is text, textarea or wysiwyg (colour, slider, select, switcher,
     *     media, url, icons, dimensions and every other control type are out);
     *   - the name does not start with an underscore (Elementor's convention for
     *     the internal controls merged in from the common widget);
     *   - the control is not on the 'advanced' tab (layout, motion, custom CSS);
     *   - the control does not carry 'ai' => ['active' => false], Elementor's own
     *     marker for fields an AI must not rewrite — it flags exactly the
     *     technical text inputs such as youtube_url or button_css_id.
     *
     * @param string $name    Control name.
     * @param array  $control Control definition as returned by get_controls().
     * @return bool
     */
    private function el_control_is_editorial($name, $control)
    {
        if (!is_array($control) || $name === '') {
            return false;
        }

        $type = isset($control['type']) ? (string) $control['type'] : '';
        if (!in_array($type, array('text', 'textarea', 'wysiwyg'), true)) {
            return false;
        }

        if (strpos($name, '_') === 0) {
            return false;
        }

        if (isset($control['tab']) && (string) $control['tab'] === 'advanced') {
            return false;
        }

        if (
            isset($control['ai']) && is_array($control['ai'])
            && array_key_exists('active', $control['ai']) && $control['ai']['active'] === false
        ) {
            return false;
        }

        // Safety net for control definitions that reach us stripped.
        //
        // Elementor removes 'ai' (and 'tab', which it then re-defaults to
        // 'content') from every control when Performance::should_optimize_controls()
        // is true — that is, on any request which is neither wp-admin, nor an
        // Elementor preview, nor a REST request. WP Cron is exactly that case,
        // and collect_elementor_text() runs there during scheduled syncs. With
        // 'ai' gone the structural filter alone would let Elementor's technical
        // text inputs through, and 'tab' can no longer be trusted to exclude
        // them either.
        //
        // So when a control carries no 'ai' key at all, fall back to naming the
        // known technical fields explicitly. In a REST or admin context this
        // changes nothing: those same fields are already excluded above by
        // their own 'ai' => ['active' => false].
        if (!isset($control['ai']) && in_array($name, self::EL_NON_EDITORIAL_FIELDS, true)) {
            return false;
        }

        return true;
    }

    /**
     * Lists every addressable text field of a single Elementor widget.
     *
     * Turns the schema returned by el_widget_schema() into concrete (id, field,
     * value) triples, applying the ID convention shared by GET /blocks and the
     * apply_content_patch location map so both surfaces always agree:
     *
     *   - widget with exactly one flat field and no repeater
     *       → bare widget ID, e.g. '040aa79' (unchanged from before)
     *   - widget with several addressable fields
     *       → '<widget id>::<field>',        e.g. '040aa79::description_text'
     *   - repeater sub-field
     *       → '<widget id>::<repeater>.<row>.<sub field>'
     *                                        e.g. '040aa79::tabs.0.tab_title'
     *
     * The 'field' returned is the path relative to the widget's settings array,
     * so it can be handed straight to patch_elementor_widget().
     *
     * @param string $widget_id   Elementor widget ID.
     * @param string $widget_type Elementor widgetType.
     * @param array  $settings    The widget's settings array.
     * @return array List of ['id' => string, 'field' => string, 'value' => string].
     */
    private function el_widget_addressable_fields($widget_id, $widget_type, $settings)
    {
        $schema = $this->el_widget_schema($widget_type);
        $out    = array();

        if (!is_array($settings)) {
            return $out;
        }

        // A widget whose whole editable surface is a single flat field keeps the
        // bare ID: every op already in flight targeting it stays valid.
        $single = (count($schema['fields']) === 1 && empty($schema['repeaters']));

        foreach ($schema['fields'] as $field) {
            $out[] = array(
                'id'    => $single ? $widget_id : $widget_id . '::' . $field,
                'field' => $field,
                'value' => isset($settings[$field]) && is_scalar($settings[$field]) ? (string) $settings[$field] : '',
            );
        }

        foreach ($schema['repeaters'] as $repeater_key => $sub_fields) {
            if (empty($settings[$repeater_key]) || !is_array($settings[$repeater_key])) continue;

            foreach ($settings[$repeater_key] as $row_index => $row) {
                if (!is_array($row)) continue;

                foreach ($sub_fields as $sub_field) {
                    $path  = $repeater_key . '.' . $row_index . '.' . $sub_field;
                    $out[] = array(
                        'id'    => $widget_id . '::' . $path,
                        'field' => $path,
                        'value' => isset($row[$sub_field]) && is_scalar($row[$sub_field]) ? (string) $row[$sub_field] : '',
                    );
                }
            }
        }

        return $out;
    }

    /**
     * Recursively collects Elementor widget entries for the flat enumeration.
     *
     * Emits one entry per addressable text field, so a widget carrying several
     * editable texts is no longer reduced to its primary one.
     *
     * @param array  $elements Elementor elements array.
     * @param array &$result   Flat result list (passed by reference).
     */
    private function collect_el_block_entries($elements, &$result)
    {
        if (!is_array($elements)) return;

        // The widgets the page renders, from the same collector as the text
        // projection and the CTA / media detection: V3 global widgets through
        // their library post, V4 components through their component post.
        foreach ($this->el_rendered_widgets($elements) as $rendered) {
            $el = $rendered['element'];
            if (empty($el['id']) || empty($el['settings'])) continue;

            $widget_type = isset($el['widgetType']) ? (string) $el['widgetType'] : '';

            // 'a-' prefixed widgets stay skipped. V4 atomic widgets ('e-') expose
            // their primary text field, written as a typed prop — see
            // el_atomic_prepare_write().
            if (strpos($widget_type, 'a-') === 0) continue;

            $entries = (strpos($widget_type, 'e-') === 0)
                ? $this->el_atomic_addressable_fields((string) $el['id'], $widget_type, $el['settings'])
                : $this->el_widget_addressable_fields((string) $el['id'], $widget_type, $el['settings']);

            foreach ($entries as $entry) {
                $preview = $this->block_preview_cut(
                    (string) preg_replace('/\s+/', ' ', trim(wp_strip_all_tags(html_entity_decode($entry['value'], ENT_QUOTES | ENT_HTML5, 'UTF-8')))),
                    120
                );

                $block = array(
                    'index'     => count($result),
                    'id'        => $entry['id'],
                    'type'      => $widget_type,
                    'field'     => $entry['field'],
                    'preview'   => $preview,
                    'top_level' => true, // Elementor: all widgets are equally addressable
                );
                // Rendered here, stored in another post: edit it there.
                if ($rendered['source'] !== 'page') {
                    $block['editable_here'] = false;
                    $block['edit_post_id']  = (int) $rendered['source_id'];
                    $block['edit_note']     = ($rendered['source'] === 'global')
                        ? 'Global widget: stored in its library post, shared by every page that uses it.'
                        : 'V4 component: stored in its component post, shared by every instance.';
                }
                $restored = $this->suspected_lost_escapes($entry['value']);
                if ($restored !== null) {
                    $block['lost_escape_suspected'] = true;
                    $block['restored_text']         = $restored;
                }
                $result[] = $block;
            }
        }
    }

    /**
     * Maps Bricks element names to their primary text-bearing settings field.
     *
     * Single source of truth for the three surfaces that address a Bricks
     * element by ID — enumerate_bricks_blocks() (GET /blocks),
     * bricks_resolve_field() (field written by edit_blocks replace) and
     * build_bricks_location_map() (apply_content_patch) — which used to carry
     * three copies of one wrong map. Confirmed against Bricks 2.4.1:
     *   heading     text   (heading.php:30-35)
     *   text-basic  text   (text-basic.php:17-22)
     *   text        text   — "Rich text" keeps its HTML in 'text', not
     *                        'content' (text.php:33-36); an edit written to
     *                        'content' was stored and never rendered
     *   text-link   text   (text-link.php:28-31)
     *   button      text   (button.php:18-22)
     *   icon-box    content — an editor control; the element has no
     *                        'heading' setting (icon-box.php:256-262)
     * There is no 'rich-text' element in Bricks (elements.php:34-130).
     *
     * @return array<string,string> element name => settings field.
     */
    private function bricks_element_text_fields()
    {
        return array(
            'heading'    => 'text',
            'text-basic' => 'text',
            'text'       => 'text',
            'text-link'  => 'text',
            'button'     => 'text',
            'icon-box'   => 'content',
        );
    }

    /**
     * Bricks element types described by the hardcoded map.
     *
     * Used solely as an exclusion list by bricks_introspect_field(): a type named
     * here is resolved from bricks_element_text_fields() and introspection never
     * looks at it, even if it would return something different.
     *
     * @return array List of element names.
     */
    private function bricks_hardcoded_types()
    {
        return array_keys($this->bricks_element_text_fields());
    }


    /**
     * Discovers the primary text field of a Bricks element type at runtime.
     *
     * ─── SCOPE, DELIBERATELY NARROWER THAN THE ELEMENTOR ENGINE ───────────────
     * This is ADDITIVE ONLY. It never overrides, shadows or alters the behaviour
     * of a type present in the hardcoded maps: such types return null here before
     * any introspection is attempted. Its only job is to make types that are
     * invisible today — absent from all three maps — become addressable.
     *
     * The only accepted failure mode is DISCOVERING NOTHING. On any failure at
     * all — Bricks absent, registry missing, class not found, constructor
     * throwing, set_controls() unavailable, empty controls, no editorial control
     * — this returns null and the element type stays exactly as invisible as it
     * is today. It never guesses a field name.
     *
     * ─── UNVERIFIED ───────────────────────────────────────────────────────────
     * Bricks is a commercial theme with no public source, and neither connected
     * site uses it, so this code has never run against a real Bricks install. The
     * API shape used here — \Bricks\Elements::$elements as a public static array
     * keyed by element name with a 'class' entry, elements exposing controls via
     * set_controls() / $this->controls, and controls carrying 'type' and 'tab' —
     * comes from Bricks' own documentation and from third-party integrations, not
     * from reading Bricks itself. That is precisely why the failure mode is
     * "discover nothing": a wrong assumption here costs a missing feature, never
     * a wrong write.
     *
     * Widening this beyond pure discovery — letting it correct or replace a
     * hardcoded entry — must wait until it has been verified on a real Bricks
     * site.
     *
     * @param string $element_name Bricks element name (the 'name' key in the JSON).
     * @return string|null Settings field name, or null when nothing was discovered.
     */
    private function bricks_introspect_field($element_name)
    {
        // Per-request cache keyed by element TYPE, never by element instance.
        static $cache = array();

        if (array_key_exists($element_name, $cache)) {
            return $cache[$element_name];
        }

        $cache[$element_name] = $this->bricks_discover_field($element_name);
        return $cache[$element_name];
    }

    /**
     * Uncached body of bricks_introspect_field(). See that method for the rules.
     *
     * @param string $element_name Bricks element name.
     * @return string|null
     */
    private function bricks_discover_field($element_name)
    {
        if (!is_string($element_name) || $element_name === '') {
            return null;
        }

        // Hardcoded types are off-limits: never shadow a known mapping.
        if (in_array($element_name, $this->bricks_hardcoded_types(), true)) {
            return null;
        }

        if (!class_exists('\Bricks\Elements') || !property_exists('\Bricks\Elements', 'elements')) {
            return null;
        }

        try {
            $registry = \Bricks\Elements::$elements;
            if (!is_array($registry) || !isset($registry[$element_name])) {
                return null;
            }

            $entry = $registry[$element_name];
            $class = is_array($entry) ? (isset($entry['class']) ? $entry['class'] : null) : $entry;
            if (!is_string($class) || !class_exists($class)) {
                return null;
            }

            // Bricks' Element constructor signature has varied across versions.
            // Try the no-argument form, then the single-argument form; if neither
            // instantiates, discover nothing.
            try {
                $element = new $class();
            } catch (\Throwable $e) {
                try {
                    $element = new $class(null);
                } catch (\Throwable $e2) {
                    return null;
                }
            }

            // Controls are populated by set_controls() on most versions; on some
            // they are already present after construction.
            if (method_exists($element, 'set_controls')) {
                $element->set_controls();
            }

            $controls = (isset($element->controls) && is_array($element->controls))
                ? $element->controls
                : array();

            if (empty($controls)) {
                return null;
            }

            foreach ($controls as $key => $control) {
                if (!is_array($control) || !is_string($key) || $key === '') continue;

                $type = isset($control['type']) ? (string) $control['type'] : '';
                if (!in_array($type, array('text', 'textarea', 'editor'), true)) continue;

                // Bricks splits controls between a 'content' and a 'style' tab.
                // Anything not explicitly on the content tab is not editorial.
                if (!isset($control['tab']) || (string) $control['tab'] !== 'content') continue;

                // First editorial control wins — Bricks declares them in panel
                // order, so the primary text field comes first.
                return $key;
            }
        } catch (\Throwable $e) {
            return null;
        }

        return null;
    }

    /**
     * Resolves a Bricks element's text field: hardcoded map first, introspection
     * only for types the map does not know.
     *
     * @param array  $element_fields Hardcoded map for the calling surface.
     * @param string $type           Bricks element name.
     * @return string|null Field name, or null when the type stays invisible.
     */
    private function bricks_field_for_type($element_fields, $type)
    {
        if (isset($element_fields[$type])) {
            return $element_fields[$type];
        }
        return $this->bricks_introspect_field($type);
    }

    /**
     * Enumerates Bricks Builder elements as a flat indexed list.
     *
     * @param array $elements Stored Bricks element list (get_bricks_elements()).
     * @return array
     */
    private function enumerate_bricks_blocks($elements)
    {
        if (!is_array($elements)) {
            return array();
        }

        $element_fields = $this->bricks_element_text_fields();

        // What the page renders, from the same collector as the text
        // projection and the CTA / media detection: render order (orphan
        // elements, never rendered, are not listed), component definitions
        // with their slots, inlined 'template' elements.
        $result = array();
        foreach ($this->bricks_rendered_elements($elements) as $rendered) {
            $el = $rendered['element'];
            if (!is_array($el) || empty($el['id']) || empty($el['name'])) continue;

            $type = (string) $el['name'];

            // Hardcoded map first; introspection only for types it does not know.
            // A type that neither resolves stays skipped, exactly as before.
            $field = $this->bricks_field_for_type($element_fields, $type);
            if ($field === null) continue;

            $raw_value = isset($el['settings'][$field]) && is_scalar($el['settings'][$field]) ? (string) $el['settings'][$field] : '';
            $preview   = $this->block_preview_cut(
                (string) preg_replace('/\s+/', ' ', trim(wp_strip_all_tags(html_entity_decode($raw_value, ENT_QUOTES | ENT_HTML5, 'UTF-8')))),
                120
            );

            $block = array(
                'index'     => count($result),
                'id'        => (string) $el['id'],
                'type'      => $type,
                'field'     => $field,
                'preview'   => $preview,
                'top_level' => true,
            );
            // Rendered here, stored elsewhere: say where it must be edited.
            if ($rendered['source'] === 'template') {
                $block['editable_here'] = false;
                $block['edit_post_id']  = (int) $rendered['source_id'];
                $block['edit_note']     = "Bricks template element: stored in template post {$rendered['source_id']}, shared by every page that includes it.";
            } elseif ($rendered['source'] === 'component') {
                $block['editable_here'] = false;
                $block['edit_target']   = 'bricks_component:' . $rendered['source_id'];
                $block['edit_note']     = 'Bricks component: stored in the site-wide components list, not in a post — it is editable in the Bricks builder only.';
            }
            $restored = $this->suspected_lost_escapes($raw_value);
            if ($restored !== null) {
                $block['lost_escape_suspected'] = true;
                $block['restored_text']         = $restored;
            }
            $result[] = $block;
        }
        return $result;
    }

    /**
     * Enumerates Classic Editor content as positional paragraph entries.
     *
     * Splits on block-level HTML boundaries and returns each heading and
     * paragraph as a separate entry with a 'cl-{index}' positional ID.
     *
     * @param string $post_content Raw HTML post_content.
     * @return array
     */
    private function enumerate_classic_blocks($post_content)
    {
        if (empty($post_content)) {
            return array();
        }

        $result = array();

        // Extract headings and paragraphs as separate entries
        preg_match_all(
            '/(<h([1-6])[^>]*>.*?<\/h\2>|<p[^>]*>.*?<\/p>)/is',
            $post_content,
            $matches,
            PREG_SET_ORDER
        );

        foreach ($matches as $m) {
            $html    = $m[0];
            $is_h    = !empty($m[2]); // heading match group
            $type    = $is_h ? 'heading' : 'paragraph';
            $preview = $this->block_preview_cut(
                (string) preg_replace('/\s+/', ' ', trim(wp_strip_all_tags(html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8')))),
                120
            );

            $entry = array(
                'index'     => count($result),
                'id'        => 'cl-' . count($result),
                'type'      => $type,
                'preview'   => $preview,
                'top_level' => true,
            );
            if ($is_h) {
                $entry['level'] = (int) $m[2];
            }
            $result[] = $entry;
        }

        return $result;
    }

    // ─── Block op helpers ─────────────────────────────────────────────────────

    /**
     * The edit_blocks 'failed' entry of a refused op, carrying the stable
     * 'code' of the refusal when it has one.
     *
     * @param string $op     Op name.
     * @param string $id     Target ID.
     * @param array  $result Refusal: ['reason' => string, 'code' => string (optional)].
     * @return array
     */
    private function blocks_failure($op, $id, $result)
    {
        $entry = array('op' => $op, 'id' => $id, 'reason' => $result['reason']);
        if (!empty($result['code'])) {
            $entry['code'] = $result['code'];
        }
        return $entry;
    }

    /**
     * True when post_content is the blank draft handle_create_draft() writes on
     * a block-editor site: a single core/paragraph block with no attrs and an
     * empty <p>, nothing else but whitespace. The one block-editor post on
     * which replace_all is accepted — it has no block to lose. Same test as the
     * MCP server's isBlankGutenbergDraft() (replace_all_guard.ts), which reads
     * it from get_blocks.
     *
     * @param string $post_content Post content.
     * @return bool
     */
    private function is_blank_gutenberg_draft($post_content)
    {
        if (!function_exists('parse_blocks')) {
            return false;
        }
        $named = 0;
        $blank = false;
        foreach (parse_blocks((string) $post_content) as $block) {
            if (empty($block['blockName'])) {
                if ('' !== trim((string) ($block['innerHTML'] ?? ''))) {
                    return false;
                }
                continue;
            }
            $named++;
            $blank = $block['blockName'] === 'core/paragraph'
                && empty($block['attrs'])
                && empty($block['innerBlocks'])
                && preg_match('#^\s*<p>\s*</p>\s*$#', (string) $block['innerHTML']);
        }
        return $named === 1 && $blank;
    }

    /**
     * The edit_blocks refusal of replace_all outside Classic Editor posts and
     * the blank create_draft draft. Codes match the MCP server's own refusals.
     *
     * @param string $editor_type Detected editor.
     * @return array 'failed' entry.
     */
    private function replace_all_refusal($editor_type)
    {
        $gutenberg = ($editor_type === 'gutenberg');
        return array(
            'op'     => 'replace_all',
            'code'   => $gutenberg ? 'replace_all_not_supported_on_gutenberg' : 'replace_all_not_supported',
            'reason' => ($gutenberg
                    ? 'replace_all replaces every block of the post at once, and this block-editor post has content.'
                    : "replace_all is not supported for {$editor_type}.")
                . ' It is accepted on Classic Editor posts and on the blank draft create_draft makes (a single empty paragraph). Nothing was written.',
        );
    }

    /**
     * Applies a replace op to the appropriate builder's data.
     *
     * For Gutenberg: resolves positional 'gb-N' IDs to block index, then
     *   delegates to the existing patch_gutenberg_block() method which handles
     *   both block-level IDs and array-item IDs (RankMath FAQ, Kadence, etc.).
     * For Elementor: delegates to patch_elementor_widget().
     * For Bricks: delegates to patch_bricks_element().
     * For Classic: replaces the cl-N paragraph by index.
     *
     * @param string      $editor_type
     * @param string      $post_content    Current post_content (may be modified by prior ops).
     * @param array|null  $elementor_data  Current _elementor_data tree (may be modified).
     * @param array|null  $bricks_data     Current _bricks_page_content_2 tree (may be modified).
     * @param string      $id              Block/widget/element ID to target.
     * @param string      $content         Replacement content.
     * @return array ['success' => bool, 'field' => string (which data was updated), ...]
     */
    private function blocks_op_replace($editor_type, $post_content, $elementor_data, $bricks_data, $id, $content)
    {
        switch ($editor_type) {

            case 'gutenberg':
                // Guardrail: reject op:replace on non-native (third-party) blocks.
                // Third-party blocks (rank-math, acf, woocommerce, etc.) embed JSON inside
                // their opening block comment delimiter (<!-- wp:vendor/block {JSON} -->).
                // String substitution on innerHTML corrupts that boundary — the new content
                // is injected after the JSON but before the closing -->, breaking the block.
                // The only safe pattern for third-party blocks is insert_before + delete.
                $target_block_name = $this->gb_get_block_name_by_id($post_content, $id);
                if ($target_block_name !== null && strpos($target_block_name, 'core/') !== 0) {
                    return array(
                        'success' => false,
                        'code'    => 'replace_non_core_block',
                        'reason'  => sprintf(
                            'op:replace is not allowed on block "%s" (type: %s). '
                            . 'Non-native blocks store JSON in their opening delimiter — '
                            . 'innerHTML substitution corrupts the block boundary and produces malformed content. '
                            . 'Accepted pattern (single batched call): '
                            . '[ { "op": "insert_before", "id": "%s", "content": "<native gutenberg blocks>" }, '
                            . '{ "op": "delete", "id": "%s" } ]. '
                            . 'op:replace applies only to blocks whose type starts with "core/".',
                            $id,
                            $target_block_name,
                            $id,
                            $id
                        ),
                    );
                }

                // Guardrail: reject op:replace on blocks that contain inner blocks
                // (core/buttons, core/columns, core/group, core/cover, etc.).
                // op:replace targets innerHTML — on a wrapper block this overwrites only
                // the inner content slot, leaving the outer block comment intact, which
                // produces a doubly-nested structure and breaks the page layout.
                // The safe pattern is always insert_before + delete (single batched call).
                if ($this->gb_has_inner_blocks_by_id($post_content, $id)) {
                    return array(
                        'success' => false,
                        'code'    => 'replace_wrapper_block',
                        'reason'  => sprintf(
                            'op:replace is not allowed on block "%s" because it contains inner blocks. '
                            . 'op:replace on a wrapper block injects content inside the existing outer delimiter, '
                            . 'producing a doubly-nested structure that breaks the page layout. '
                            . 'Accepted pattern (single batched call): '
                            . '[ { "op": "insert_before", "id": "%s", "content": "<complete replacement as native gutenberg blocks>" }, '
                            . '{ "op": "delete", "id": "%s" } ].',
                            $id,
                            $id,
                            $id
                        ),
                    );
                }

                // Resolve positional 'gb-N' → stable block attr ID for patch_gutenberg_block().
                // If the block has no stable ID, we patch by position using parse_blocks directly.
                $resolved_id = $this->gb_resolve_id($post_content, $id);
                if ($resolved_id === null) {
                    return array('success' => false, 'code' => 'block_not_found', 'reason' => "Block '{$id}' not found. GET /blocks returns the current block list.");
                }

                // Block markup in the content is handled by gb_block_replacement(),
                // reached through both calls below: one block replaces the target
                // whole, several are refused.
                $safe_content = $this->kses_written_content($content);

                if (!empty($resolved_id)) {
                    $result = $this->patch_gutenberg_block($post_content, $resolved_id, $safe_content);
                } else {
                    // No stable ID: patch by positional index
                    $index  = (int) substr($id, 3); // strip 'gb-'
                    $result = $this->gb_replace_by_index($post_content, $index, $safe_content);
                }
                if (!$result['success']) {
                    return array_intersect_key($result, array('success' => 1, 'reason' => 1, 'code' => 1));
                }
                return array('success' => true, 'field' => 'post_content', 'content' => $result['content']);

            case 'elementor':
                if (!is_array($elementor_data)) {
                    return array('success' => false, 'code' => 'elementor_data_unreadable', 'reason' => 'Elementor data not found or could not be parsed.');
                }
                // Determine which settings path to patch. No fallback: patching
                // an arbitrary key would corrupt _elementor_data while reporting
                // a success. A composite ID carries its own path.
                $el_target = $this->el_split_block_id($id);

                // V4 atomic widget: typed prop validated by Elementor, or refusal.
                $atomic = $this->el_atomic_prepare_write(
                    $elementor_data,
                    $el_target['widget_id'],
                    $el_target['composite'] ? $el_target['path'] : null,
                    $content
                );
                if ($atomic !== null) {
                    if (isset($atomic['error'])) {
                        return array('success' => false, 'code' => isset($atomic['code']) ? $atomic['code'] : 'atomic_write_refused', 'reason' => $atomic['error']);
                    }
                    $result = $this->patch_elementor_widget($elementor_data, $el_target['widget_id'], $atomic['field'], $atomic['prop']);
                    return $result
                        ? array('success' => true, 'field' => 'elementor_data', 'data' => $result)
                        : array('success' => false, 'code' => 'widget_not_found', 'reason' => "Widget '{$el_target['widget_id']}' was not found in _elementor_data.");
                }

                $field     = $this->el_resolve_field($elementor_data, $id);
                if ($field === null) {
                    $elsewhere = $this->rendered_elsewhere_hint($editor_type, $elementor_data, $el_target['widget_id'], $elsewhere_code);
                    return array(
                        'success' => false,
                        'code'    => ($elsewhere !== null) ? $elsewhere_code : 'no_editable_field',
                        'reason'  => ($elsewhere !== null)
                            ? $elsewhere
                            : "Cannot determine the text field for block '{$id}': either the widget does not exist in _elementor_data, or its widget type carries no editable text field. GET /blocks returns the current list of editable fields and their IDs.",
                    );
                }
                // Sanitise before writing, exactly as the gutenberg case above does.
                // Elementor and Bricks were the only two branches of this replace op
                // passing $content through raw while Gutenberg and Classic already
                // ran wp_kses_post() on it — an inconsistency, not a deliberate
                // policy. (The separate non-sanitising policy of apply_content_patch
                // is deliberate and documented there; it does not apply here.)
                $result = $this->patch_elementor_widget($elementor_data, $el_target['widget_id'], $field, $this->kses_written_content($content));
                if (!$result) {
                    return array(
                        'success' => false,
                        'code'    => 'widget_not_found',
                        'reason'  => "Could not apply replace on block '{$id}': widget '{$el_target['widget_id']}' was not found in _elementor_data, or the path '{$field}' points at a repeater row that no longer exists. Repeater row indexes are positional; GET /blocks returns the current IDs.",
                    );
                }
                return array('success' => true, 'field' => 'elementor_data', 'data' => $result);

            case 'bricks':
                if (!is_array($bricks_data)) {
                    return array('success' => false, 'code' => 'bricks_data_unreadable', 'reason' => 'Bricks data not found or could not be parsed.');
                }
                $field  = $this->bricks_resolve_field($bricks_data, $id);
                // Sanitise before writing, exactly as the gutenberg case above does.
                // Elementor and Bricks were the only two branches of this replace op
                // passing $content through raw while Gutenberg and Classic already
                // ran wp_kses_post() on it — an inconsistency, not a deliberate
                // policy. (The separate non-sanitising policy of apply_content_patch
                // is deliberate and documented there; it does not apply here.)
                $result = $this->patch_bricks_element($bricks_data, $id, $field, $this->kses_written_content($content));
                if (!$result) {
                    $elsewhere = $this->rendered_elsewhere_hint($editor_type, $bricks_data, $id, $elsewhere_code);
                    return array('success' => false, 'code' => ($elsewhere !== null) ? $elsewhere_code : 'element_not_found', 'reason' => ($elsewhere !== null) ? $elsewhere : "Element '{$id}' not found in _bricks_page_content_2.");
                }
                return array('success' => true, 'field' => 'bricks_data', 'data' => $result);

            default:
                // Classic: replace cl-N paragraph
                if (strpos($id, 'cl-') === 0) {
                    $index  = (int) substr($id, 3);
                    $result = $this->classic_replace_by_index($post_content, $index, $this->kses_written_content($content));
                    if (!$result['success']) {
                        return array('success' => false, 'code' => isset($result['code']) ? $result['code'] : 'block_not_found', 'reason' => $result['reason']);
                    }
                    return array('success' => true, 'field' => 'post_content', 'content' => $result['content']);
                }
                return array('success' => false, 'code' => 'invalid_block_id', 'reason' => "Classic editor only supports 'cl-N' positional IDs.");
        }
    }

    /**
     * Applies an insert_before or insert_after op (Gutenberg and Classic only).
     *
     * For Gutenberg: parses new content as blocks, finds the target block at
     *   the top level, and inserts before or after it. Returns an error with
     *   a clear message when the target is a nested block (top_level=false).
     * For Classic: inserts raw HTML before/after the target paragraph.
     * For Elementor/Bricks: returns NOT SUPPORTED with a clear explanation.
     *
     * @param string $editor_type
     * @param string $post_content Current post_content.
     * @param string $id           Target block ID.
     * @param string $content      Content to insert.
     * @param bool   $before       True = insert_before, false = insert_after.
     * @return array ['success' => bool, 'content' => string, 'reason' => string]
     */
    private function blocks_op_insert($editor_type, $post_content, $id, $content, $before)
    {
        $dir = $before ? 'insert_before' : 'insert_after';

        if ($editor_type === 'elementor' || $editor_type === 'bricks') {
            return array(
                'success' => false,
                'code'    => 'insert_not_supported',
                'reason'  => "{$dir} is not supported for {$editor_type}. Widget insertion requires the {$editor_type} editor; 'replace' updates the content of existing widgets.",
            );
        }

        if ($editor_type === 'gutenberg') {
            if (!function_exists('parse_blocks') || !function_exists('serialize_blocks')) {
                return array('success' => false, 'code' => 'parser_unavailable', 'reason' => 'parse_blocks / serialize_blocks not available.');
            }

            // Resolve positional or stable ID to a top-level index
            $top_index = $this->gb_resolve_top_level_index($post_content, $id);
            if ($top_index === null) {
                return array(
                    'success' => false,
                    'code'    => 'block_not_top_level',
                    'reason'  => "Block '{$id}' not found at top level. insert_before/insert_after only work on top-level blocks (top_level=true in GET /blocks). Nested blocks accept replace.",
                );
            }

            $blocks      = parse_blocks($post_content);
            $new_blocks  = parse_blocks($this->kses_written_content($content));
            // Filter out empty freeform fragments that parse_blocks adds at the boundaries
            $new_blocks  = array_values(array_filter($new_blocks, function($b) { return !empty($b['blockName']); }));

            $insert_at = $before ? $top_index : $top_index + 1;
            array_splice($blocks, $insert_at, 0, $new_blocks);

            return array('success' => true, 'content' => serialize_blocks($blocks));
        }

        // Classic Editor
        if (strpos($id, 'cl-') === 0) {
            $index  = (int) substr($id, 3);
            $result = $this->classic_insert_by_index($post_content, $index, $this->kses_written_content($content), $before);
            return $result;
        }

        return array('success' => false, 'code' => 'block_not_found', 'reason' => "Cannot resolve block '{$id}' for {$dir} in {$editor_type} editor.");
    }

    /**
     * Applies a delete op to the appropriate builder's data.
     *
     * @param string     $editor_type
     * @param string     $post_content    Current post_content.
     * @param array|null $elementor_data  Current _elementor_data tree.
     * @param array|null $bricks_data     Current _bricks_page_content_2 tree.
     * @param string     $id              Block/widget/element ID to delete.
     * @return array ['success' => bool, 'field' => string, ...]
     */
    private function blocks_op_delete($editor_type, $post_content, $elementor_data, $bricks_data, $id)
    {
        switch ($editor_type) {

            case 'gutenberg':
                if (!function_exists('parse_blocks') || !function_exists('serialize_blocks')) {
                    return array('success' => false, 'code' => 'parser_unavailable', 'reason' => 'parse_blocks not available.');
                }
                $resolved_id = $this->gb_resolve_id($post_content, $id);
                if ($resolved_id === null) {
                    return array('success' => false, 'code' => 'block_not_found', 'reason' => "Block '{$id}' not found.");
                }
                $blocks = parse_blocks($post_content);
                $found  = false;
                $this->gb_delete_block_recursive($blocks, !empty($resolved_id) ? $resolved_id : null, empty($resolved_id) ? (int) substr($id, 3) : null, $found);
                if (!$found) {
                    return array('success' => false, 'code' => 'block_not_found', 'reason' => "Block '{$id}' could not be deleted — not found in block tree.");
                }
                // Remove orphan spacer: when a block is deleted, any core/spacer immediately
                // preceding it at the top level is also removed. This prevents a spacer that
                // was between the deleted section and the previous one from being left floating
                // against the next block (e.g. two consecutive spacers before the FAQ section
                // after deleting "Pour aller plus loin").
                $this->gb_cleanup_orphan_spacers($blocks);
                return array('success' => true, 'field' => 'post_content', 'content' => serialize_blocks($blocks));

            case 'elementor':
                if (!is_array($elementor_data)) {
                    return array('success' => false, 'code' => 'elementor_data_unreadable', 'reason' => 'Elementor data not available.');
                }
                // delete removes a whole widget, so a field-level ID makes no
                // sense here — refuse rather than guess which one was meant.
                if (strpos($id, '::') !== false) {
                    $el_widget = $this->el_split_block_id($id);
                    return array(
                        'success' => false,
                        'code'    => 'delete_needs_widget_id',
                        'reason'  => "delete targets a whole widget, not a single field. '{$id}' addresses one field of a widget. delete on the bare widget ID '{$el_widget['widget_id']}' removes the widget; replace on '{$id}' clears or rewrites just that field.",
                    );
                }
                $found = false;
                $this->el_delete_widget_recursive($elementor_data, $id, $found);
                if (!$found) {
                    return array('success' => false, 'code' => 'widget_not_found', 'reason' => "Widget '{$id}' not found in _elementor_data.");
                }
                return array('success' => true, 'field' => 'elementor_data', 'data' => $elementor_data);

            case 'bricks':
                if (!is_array($bricks_data)) {
                    return array('success' => false, 'code' => 'bricks_data_unreadable', 'reason' => 'Bricks data not available.');
                }
                $result_data = array_values(array_filter($bricks_data, function($el) use ($id) {
                    return !is_array($el) || ($el['id'] ?? '') !== $id;
                }));
                if (count($result_data) === count($bricks_data)) {
                    return array('success' => false, 'code' => 'element_not_found', 'reason' => "Element '{$id}' not found in _bricks_page_content_2.");
                }
                return array('success' => true, 'field' => 'bricks_data', 'data' => $result_data);

            default:
                if (strpos($id, 'cl-') === 0) {
                    $index  = (int) substr($id, 3);
                    $result = $this->classic_delete_by_index($post_content, $index);
                    return $result;
                }
                return array('success' => false, 'code' => 'delete_not_supported', 'reason' => "Cannot delete block '{$id}' in {$editor_type} editor.");
        }
    }

    /**
     * Applies a move op (Gutenberg top-level only).
     *
     * Moves the block at 'from' to just before the block at 'to'.
     * Both IDs must resolve to top-level blocks.
     *
     * @param string $editor_type
     * @param string $post_content Current post_content.
     * @param string $from         Source block ID.
     * @param string $to           Target block ID (the moved block lands before this).
     * @return array ['success' => bool, 'content' => string, 'reason' => string]
     */
    private function blocks_op_move($editor_type, $post_content, $from, $to)
    {
        if ($editor_type !== 'gutenberg' && $editor_type !== 'classic') {
            return array(
                'success' => false,
                'code'    => 'move_not_supported',
                'reason'  => "move is not supported for {$editor_type}. Block reordering requires the {$editor_type} editor.",
            );
        }

        if ($editor_type !== 'gutenberg') {
            return array('success' => false, 'code' => 'move_not_supported', 'reason' => 'move is only supported for Gutenberg in this version.');
        }

        if (!function_exists('parse_blocks') || !function_exists('serialize_blocks')) {
            return array('success' => false, 'code' => 'parser_unavailable', 'reason' => 'parse_blocks not available.');
        }

        $from_index = $this->gb_resolve_top_level_index($post_content, $from);
        $to_index   = $this->gb_resolve_top_level_index($post_content, $to);

        if ($from_index === null) {
            return array('success' => false, 'code' => 'block_not_top_level', 'reason' => "Source block '{$from}' not found at top level. move only works on top-level blocks (top_level=true in GET /blocks).");
        }
        if ($to_index === null) {
            return array('success' => false, 'code' => 'block_not_top_level', 'reason' => "Target block '{$to}' not found at top level.");
        }
        if ($from_index === $to_index) {
            return array('success' => false, 'code' => 'move_same_block', 'reason' => "Source and target blocks are the same — nothing to move.");
        }

        $blocks      = parse_blocks($post_content);
        $moved_block = $blocks[$from_index];

        // Remove from current position
        array_splice($blocks, $from_index, 1);

        // Recalculate target index after removal
        $insert_at = $to_index > $from_index ? $to_index - 1 : $to_index;
        array_splice($blocks, $insert_at, 0, array($moved_block));

        return array('success' => true, 'content' => serialize_blocks($blocks));
    }

    /**
     * Applies the result of a blocks op back to the mutable variables.
     *
     * Called after each successful op to keep post_content / elementor_data /
     * bricks_data in sync across multiple ops in one request.
     *
     * @param array      $result         Op result array.
     * @param string    &$post_content   Post content variable.
     * @param array|null &$elementor_data Elementor data variable.
     * @param array|null &$bricks_data    Bricks data variable.
     */
    private function blocks_apply_result($result, &$post_content, &$elementor_data, &$bricks_data)
    {
        $field = $result['field'] ?? '';
        switch ($field) {
            case 'post_content':
                $post_content = $result['content'];
                break;
            case 'elementor_data':
                $elementor_data = $result['data'];
                break;
            case 'bricks_data':
                $bricks_data = $result['data'];
                break;
        }
    }

    // ─── Gutenberg path-map batch helpers ────────────────────────────────────
    //
    // These methods implement the single-parse / in-memory-mutate / single-
    // serialize batch path for Gutenberg posts in handle_post_blocks().
    //
    // gb_build_path_map() mirrors collect_gb_block_entries() exactly so that
    // every gb-N in the map corresponds precisely to the gb-N the AI received
    // from GET /blocks — regardless of nesting depth.
    //
    // Each map entry stores the full path to the block inside the parsed tree,
    // its parent path, and its local index within the parent array. This allows
    // any op to navigate to the exact block by reference without re-parsing.

    /**
     * Builds a path map from a parsed Gutenberg block tree.
     *
     * Mirrors collect_gb_block_entries() — same traversal order, same
     * structural-type skip list, same gb-N counter logic. The resulting map
     * is keyed by positional ID ('gb-0', 'gb-1', …) and by stable attr ID
     * when one exists, so callers can look up either form.
     *
     * Each entry:
     *   'path'        — full int/string key path from root to the block
     *   'parent_path' — path to the array that contains the block
     *   'local_idx'   — index of the block within its parent array
     *   'id'          — stable attr ID, or 'gb-N' if none exists
     *   'top_level'   — true when the block is at the document top level
     *
     * @param array  $blocks       Parsed blocks array (may be nested).
     * @param array  $parent_path  Path to $blocks from the root ([] for top level).
     * @param bool   $top_level    Whether $blocks is at the document top level.
     * @param array &$map          Result map (passed by reference).
     * @param int   &$counter      gb-N counter shared across recursive calls.
     */
    private function gb_build_path_map($blocks, $parent_path, $top_level, &$map, &$counter = null)
    {
        // Initialise counter to 0 on the first (top-level) call.
        // Subsequent recursive calls receive it by reference and increment it.
        if ($counter === null) {
            $counter = 0;
        }

        $id_attr_keys     = array('anchor', 'id', 'uniqueID', 'uniqueId', 'blockID', 'uid');
        $structural_types = array('core/columns','core/column','core/group','core/cover','core/media-text','core/details','core/template-part');

        foreach ($blocks as $raw_idx => $block) {
            if (empty($block['blockName'])) continue;

            $attrs     = $block['attrs'] ?? array();
            $stable_id = '';
            foreach ($id_attr_keys as $k) {
                if (!empty($attrs[$k]) && is_string($attrs[$k])) { $stable_id = $attrs[$k]; break; }
            }

            $is_structural = in_array($block['blockName'], $structural_types, true);
            $block_path    = array_merge($parent_path, array($raw_idx));

            if (!$is_structural) {
                $gb_key = 'gb-' . $counter;
                $entry  = array(
                    'path'        => $block_path,
                    'parent_path' => $parent_path,
                    'local_idx'   => $raw_idx,
                    'id'          => !empty($stable_id) ? $stable_id : $gb_key,
                    'top_level'      => $top_level,
                    // True when this block wraps inner blocks (buttons, columns, group…).
                    // op:replace is unsafe on such blocks — use insert_before + delete instead.
                    'has_inner_blocks' => !empty($block['innerBlocks']),
                );
                $map[$gb_key] = $entry;
                // Also index by stable ID for direct lookup.
                if (!empty($stable_id)) {
                    $map[$stable_id] = $entry;
                }
                $counter++;
            }

            if (!empty($block['innerBlocks'])) {
                $inner_path = array_merge($block_path, array('innerBlocks'));
                $this->gb_build_path_map($block['innerBlocks'], $inner_path, false, $map, $counter);
            }
        }
    }

    /**
     * Returns a reference to a node inside the $blocks tree by path.
     *
     * Path is an array of integer and string keys, e.g.:
     *   [3, 'innerBlocks', 1, 'innerBlocks', 0]
     *
     * @param array &$blocks Root parsed blocks array.
     * @param array  $path   Key path to the target node.
     * @return mixed Reference to the node.
     */
    private function &gb_get_by_path(&$blocks, $path)
    {
        $cur = &$blocks;
        foreach ($path as $key) {
            $cur = &$cur[$key];
        }
        return $cur;
    }

    /**
     * Resolves a block ID (gb-N or stable attr ID) to its path map entry.
     *
     * Returns the entry array, or null when the ID is not found.
     *
     * @param array  $map Path map from gb_build_path_map().
     * @param string $id  Block ID to look up.
     * @return array|null
     */
    private function gb_path_resolve($map, $id)
    {
        return isset($map[$id]) ? $map[$id] : null;
    }

    /**
     * Applies a replace op directly on the in-memory $blocks tree.
     *
     * For blocks with a stable attr ID that may be an array-item ID (RankMath
     * FAQ, Kadence accordion, etc.), delegates to replace_gutenberg_block()
     * which handles the attrs JSON update. For all other blocks (positional or
     * block-level stable ID), writes what gb_block_replacement() decides via
     * path: the whole block, or its innerHTML / innerContent.
     *
     * @param array  &$gb_blocks Parsed blocks tree (modified in-place).
     * @param array  &$map       Path map from gb_build_path_map() (entries nested
     *                           under a block replaced whole are dropped).
     * @param string  $id        Target block ID (gb-N or stable attr ID).
     * @param string  $content   Replacement content.
     * @return array ['success' => bool, 'reason' => string, 'code' => string on a refusal]
     */
    private function gb_path_replace(&$gb_blocks, &$map, $id, $content)
    {
        $entry = $this->gb_path_resolve($map, $id);
        if ($entry === null) {
            return array('success' => false, 'code' => 'block_not_found', 'reason' => "Block '{$id}' not found. GET /blocks returns the current block list.");
        }

        $safe_content = $this->kses_written_content($content);

        // For array-item IDs (e.g. RankMath FAQ items, Kadence accordion panels):
        // replace_gutenberg_block() updates attrs JSON only — innerHTML is left
        // stale intentionally (WordPress regenerates it on next save_post hook).
        // We detect array-item IDs by checking whether the ID matches the block's
        // own block-level attr (anchor/id/…); if not, it must be a child item.
        $is_block_level_id = ($entry['id'] === $id) || (strpos($id, 'gb-') === 0);

        if (!$is_block_level_id) {
            // Delegate to replace_gutenberg_block() which walks the full tree
            // to find and patch the array-item attrs.
            $found = false;
            $error = null;
            $this->replace_gutenberg_block($gb_blocks, $id, $safe_content, $found, $error);
            if ($error !== null) {
                return array('success' => false) + $error;
            }
            if (!$found) {
                return array('success' => false, 'code' => 'block_not_found', 'reason' => "Block '{$id}' not found. GET /blocks returns the current block list.");
            }
            return array('success' => true);
        }

        $block       = &$this->gb_get_by_path($gb_blocks, $entry['path']);
        $replacement = $this->gb_block_replacement($block, $safe_content, $id);

        if (isset($replacement['code'])) {
            unset($block);
            return array('success' => false) + $replacement;
        }

        if (isset($replacement['block'])) {
            // The whole block is replaced in place, one block for one: every
            // other entry of the map keeps its path. The old block's inner
            // blocks are gone, so their entries are dropped — a later op of
            // this batch on one of them finds nothing rather than a block of
            // the replacement.
            $block = $replacement['block'];
            unset($block);
            $this->gb_map_forget_descendants($map, $entry['path'], !empty($replacement['block']['innerBlocks']));
            return array('success' => true);
        }

        $block['innerHTML'] = $replacement['html'];
        $block['attrs']     = $replacement['attrs'];
        if (!empty($block['innerContent'])) {
            $block['innerContent'][0] = $replacement['html'];
        }
        unset($block);
        return array('success' => true);
    }

    /**
     * Works out what a replace writes in place of one Gutenberg block. Every
     * path that rewrites a block applies these rules — edit_blocks replace
     * (gb_path_replace(), gb_replace_by_index()) and apply_content_patch with
     * a block_id (replace_gutenberg_block()):
     *
     *   - Only a core block is replaced (replace_non_core_block otherwise): a
     *     third-party block keeps its data in its own attrs and markup, which a
     *     replace cannot rewrite faithfully. An item inside a third-party
     *     block's attrs (RankMath FAQ question, accordion pane) is not a block
     *     replace: replace_gutenberg_block() rewrites that one entry, through
     *     gb_item_replacement(), and never reaches this method.
     *   - Block markup (<!-- wp:... -->) holding exactly one block replaces the
     *     whole block: name, attrs, inner blocks and HTML. A paragraph replaced
     *     by a heading becomes a valid heading block, never an <h2> inside a
     *     paragraph block.
     *   - Block markup holding several blocks is refused (replace_multiple_blocks).
     *     A replace keeps one block in place of one block, so the paths of the
     *     edit_blocks path map, built by gb_build_path_map() in step with the
     *     IDs get_blocks returned, stay valid for the rest of the batch; writing
     *     several blocks there would shift its siblings under IDs already
     *     handed out. insert_before / insert_after plus delete add blocks.
     *   - Raw HTML is written as the block's innerHTML when its root element is
     *     the block's own; core/html takes any markup. Another root element is
     *     refused (replace_type_mismatch): it would put one block type's markup
     *     inside another. So is raw HTML on a block holding inner blocks
     *     (replace_inner_blocks_html): written in its first HTML slot, it would
     *     sit beside those inner blocks rather than in their place.
     *   - Raw HTML for a block whose HTML is one element must be one element
     *     too: text with no element (replace_html_no_element), or several
     *     top-level elements or text beside the element
     *     (replace_html_multiple_elements), would make a block the editor
     *     reads as invalid. core/html takes any markup; a block whose HTML is
     *     not an element (core/shortcode) takes text.
     *   - A block that supports an anchor keeps it when the replacement
     *     declares none: the existing id goes on the new root element, and
     *     the anchor attr too when the block had it. A replacement with its
     *     own id replaces the anchor.
     *
     * @param array  $block   Parsed target block.
     * @param string $content Sanitized replacement content.
     * @param string $id      Target block ID, quoted in the refusals.
     * @return array ['block' => array] to replace the whole block,
     *               ['html' => string, 'attrs' => array] to write as
     *               innerHTML with those block attrs,
     *               or ['code' => string, 'reason' => string] when refused.
     */
    private function gb_block_replacement($block, $content, $id)
    {
        $type   = isset($block['blockName']) ? (string) $block['blockName'] : '';

        if (strpos($type, 'core/') !== 0) {
            return array(
                'code'   => 'replace_non_core_block',
                'reason' => sprintf(
                    "Block '%s' is a %s block, not a core block: a replace rewrites core blocks only. Nothing was written.",
                    $id,
                    $type
                ),
            );
        }

        $pieces = $this->gb_replacement_pieces($content);

        if ($pieces !== null && count($pieces) > 1) {
            return $this->gb_multiple_blocks_refusal(count($pieces), $id);
        }
        if ($pieces !== null && count($pieces) === 1) {
            if (!empty($pieces[0]['blockName'])) {
                return array('block' => $this->gb_keep_anchor_on_block($block, $pieces[0]));
            }
            // Freeform HTML around stray delimiters: handled as raw HTML.
            $content = (string) $pieces[0]['innerHTML'];
        }

        if (!empty($block['innerBlocks'])) {
            return array(
                'code'   => 'replace_inner_blocks_html',
                'reason' => sprintf(
                    "Block '%s' (%s) holds inner blocks. Replacement HTML without block markup would be written beside them, not in their place. Nothing was written.",
                    $id,
                    $type
                ),
            );
        }

        $current_tag = $this->gb_root_tag(isset($block['innerHTML']) ? $block['innerHTML'] : '');
        $new_tag     = $this->gb_root_tag($content);
        if ($type !== 'core/html' && $current_tag !== '' && $new_tag !== '' && $current_tag !== $new_tag) {
            return array(
                'code'   => 'replace_type_mismatch',
                'reason' => sprintf(
                    "The replacement HTML is a <%s> element and block '%s' (%s) a <%s> element: written into this block, it would put one block type's markup inside another. Nothing was written. "
                    . 'Block markup (<!-- wp:... -->) replaces the block with a block of the type it declares.',
                    $new_tag,
                    $id,
                    $type,
                    $current_tag
                ),
            );
        }

        if ($type !== 'core/html' && $current_tag !== '') {
            $top = $this->gb_html_top_level($content);
            if ($top['elements'] === 0 && $top['text'] === 0) {
                return array(
                    'code'   => 'replace_html_no_element',
                    'reason' => sprintf(
                        "Block '%s' (%s) is a <%s> element, and the replacement HTML holds no element. Nothing was written.",
                        $id,
                        $type,
                        $current_tag
                    ),
                );
            }
            if ($top['elements'] === 0) {
                return array(
                    'code'   => 'replace_html_no_element',
                    'reason' => sprintf(
                        "Block '%s' (%s) is a <%s> element, and the replacement is text with no element around it. Nothing was written.",
                        $id,
                        $type,
                        $current_tag
                    ),
                );
            }
            if ($top['elements'] + $top['text'] > 1) {
                return array(
                    'code'   => 'replace_html_multiple_elements',
                    'reason' => sprintf(
                        "Block '%s' (%s) is one <%s> element, and the replacement HTML holds %d top-level elements%s. Nothing was written.",
                        $id,
                        $type,
                        $current_tag,
                        $top['elements'],
                        $top['text'] > 0 ? ' and text beside them' : ''
                    ),
                );
            }
        }

        $html  = $this->gb_keep_anchor_on_html($block, $content, $type);
        $attrs = isset($block['attrs']) && is_array($block['attrs']) ? $block['attrs'] : array();
        // The anchor attr follows the id the new HTML carries.
        $root_id = $this->gb_root_id($html);
        if (isset($attrs['anchor']) && '' !== $root_id) {
            $attrs['anchor'] = $root_id;
        }
        return array('html' => $html, 'attrs' => $attrs);
    }

    /**
     * The anchor of a block: the id of its root element, or the anchor attr
     * an older save kept in its delimiter. '' when it has none.
     *
     * @param array  Parsed block.
     * @return string
     */
    private function gb_block_anchor($block)
    {
        $id = $this->gb_root_id(isset($block['innerHTML']) ? $block['innerHTML'] : '');
        if ('' === $id && isset($block['attrs']['anchor']) && is_string($block['attrs']['anchor'])) {
            $id = $block['attrs']['anchor'];
        }
        return $id;
    }

    /**
     * Whether a block type declares anchor support (supports.anchor in its
     * block.json): the blocks whose root element id is their anchor.
     *
     * @param string $type Block name.
     * @return bool
     */
    private function gb_supports_anchor($type)
    {
        if ('' === $type || !class_exists('WP_Block_Type_Registry')) {
            return false;
        }
        $block_type = WP_Block_Type_Registry::get_instance()->get_registered($type);
        return $block_type && function_exists('block_has_support') && block_has_support($block_type, array('anchor'));
    }

    /**
     * The id attribute of an HTML fragment's root element, '' when it has
     * none (same root as gb_root_tag()).
     *
     * @param string $html HTML fragment.
     * @return string
     */
    private function gb_root_id($html)
    {
        if (!preg_match('/^\s*<[a-zA-Z][a-zA-Z0-9-]*\b([^>]*)>/', (string) $html, $m)) {
            return '';
        }
        if (!preg_match('/\sid\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>"\']+))/i', ' ' . $m[1], $id)) {
            return '';
        }
        $value = isset($id[3]) && '' !== $id[3] ? $id[3] : (isset($id[2]) && '' !== $id[2] ? $id[2] : $id[1]);
        return html_entity_decode($value, ENT_QUOTES);
    }

    /**
     * Writes an id on the root element of an HTML fragment.
     *
     * @param string $html HTML fragment whose root element has no id.
     * @param string $id   Anchor.
     * @return string
     */
    private function gb_with_root_id($html, $id)
    {
        return (string) preg_replace_callback(
            '/^(\s*<[a-zA-Z][a-zA-Z0-9-]*)\b/',
            function ($m) use ($id) {
                return $m[1] . ' id="' . esc_attr($id) . '"';
            },
            (string) $html,
            1
        );
    }

    /**
     * Keeps a block's anchor through a replace by raw HTML: when the block
     * type supports an anchor, the block has one and the new HTML's root
     * element carries no id, the existing id goes on that root element. A new
     * HTML with its own id replaces the anchor.
     *
     * @param array  $block   Parsed target block.
     * @param string $content Replacement HTML (same root element).
     * @param string $type    Block name.
     * @return string
     */
    private function gb_keep_anchor_on_html($block, $content, $type)
    {
        $anchor = $this->gb_block_anchor($block);
        if ('' === $anchor || '' !== $this->gb_root_id($content) || '' === $this->gb_root_tag($content) || !$this->gb_supports_anchor($type)) {
            return $content;
        }
        return $this->gb_with_root_id($content, $anchor);
    }

    /**
     * Keeps a block's anchor through a replace by block markup: when both the
     * target and the new block support an anchor, the target has one and the
     * new block declares none (no id on its root element, no anchor attr),
     * the existing id goes on the new root element, and the anchor attr too
     * when the target had it. A new block with its own id replaces the anchor.
     *
     * @param array $block Parsed target block.
     * @param array $new   Parsed replacement block.
     * @return array The replacement block.
     */
    private function gb_keep_anchor_on_block($block, $new)
    {
        $anchor   = $this->gb_block_anchor($block);
        $new_type = isset($new['blockName']) ? (string) $new['blockName'] : '';
        $type     = isset($block['blockName']) ? (string) $block['blockName'] : '';
        if ('' === $anchor || '' !== $this->gb_block_anchor($new) || !$this->gb_supports_anchor($type) || !$this->gb_supports_anchor($new_type)) {
            return $new;
        }

        if ('' !== $this->gb_root_tag(isset($new['innerHTML']) ? $new['innerHTML'] : '')) {
            $new['innerHTML'] = $this->gb_with_root_id($new['innerHTML'], $anchor);
            // The root element opens in the first HTML chunk of innerContent.
            foreach ($new['innerContent'] as $i => $chunk) {
                if (is_string($chunk)) {
                    if ('' !== $this->gb_root_tag($chunk)) {
                        $new['innerContent'][$i] = $this->gb_with_root_id($chunk, $anchor);
                    }
                    break;
                }
            }
        }
        if (isset($block['attrs']['anchor'])) {
            $new['attrs']['anchor'] = $anchor;
        }
        return $new;
    }

    /**
     * Counts what sits at the top level of an HTML fragment: elements, and
     * runs of text that are not blank. Comments are skipped; void and
     * self-closing elements count as elements; a closing tag with no matching
     * open element is ignored.
     *
     * @param string $html HTML fragment.
     * @return array{elements: int, text: int}
     */
    private function gb_html_top_level($html)
    {
        $void  = array('area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr');
        $stack = array();
        $count = array('elements' => 0, 'text' => 0);

        preg_match_all('/<!--.*?-->|<(\/?)([a-zA-Z][a-zA-Z0-9-]*)\b[^>]*?(\/?)>|[^<]+|</s', (string) $html, $tokens, PREG_SET_ORDER);
        foreach ($tokens as $t) {
            if (strpos($t[0], '<!--') === 0) {
                continue;
            }
            if (!isset($t[2]) || $t[2] === '') {
                // Text, or a lone '<'.
                if (empty($stack) && trim($t[0]) !== '') {
                    $count['text']++;
                }
                continue;
            }
            $name = strtolower($t[2]);
            if ($t[1] === '/') {
                // Closes the innermost open element of that name.
                for ($at = count($stack) - 1; $at >= 0; $at--) {
                    if ($stack[$at] === $name) {
                        $stack = array_slice($stack, 0, $at);
                        break;
                    }
                }
                continue;
            }
            if (empty($stack)) {
                $count['elements']++;
            }
            if (!in_array($name, $void, true) && $t[3] !== '/') {
                $stack[] = $name;
            }
        }
        return $count;
    }

    /**
     * What an array item (RankMath FAQ question, Kadence accordion pane…)
     * receives from replacement content: its HTML. Block markup holding one
     * block gives that block's full HTML, inner blocks included, without the
     * delimiters; several blocks are refused like a block replace.
     *
     * @param string $content Sanitized replacement content.
     * @param string $id      Target item ID, quoted in the refusal.
     * @return array ['html' => string] or ['code' => string, 'reason' => string]
     */
    private function gb_item_replacement($content, $id)
    {
        $pieces = $this->gb_replacement_pieces($content);
        if ($pieces !== null && count($pieces) > 1) {
            return $this->gb_multiple_blocks_refusal(count($pieces), $id);
        }
        if ($pieces !== null && count($pieces) === 1) {
            return array('html' => $this->gb_block_html($pieces[0]));
        }
        return array('html' => $content);
    }

    /**
     * Splits replacement content holding block markup into its pieces: each
     * block, and each run of freeform HTML between blocks that is not blank.
     *
     * @param string $content Replacement content.
     * @return array|null Parsed pieces, or null when the content holds no block delimiter.
     */
    private function gb_replacement_pieces($content)
    {
        if (!preg_match('/<!--\s+\/?wp:/', (string) $content) || !function_exists('parse_blocks')) {
            return null;
        }
        $pieces = array();
        foreach (parse_blocks((string) $content) as $parsed) {
            if (!empty($parsed['blockName']) || '' !== trim((string) ($parsed['innerHTML'] ?? ''))) {
                $pieces[] = $parsed;
            }
        }
        return $pieces;
    }

    /**
     * The replace_multiple_blocks refusal.
     *
     * @param int    $count Number of blocks in the replacement content.
     * @param string $id    Target block ID.
     * @return array ['code' => string, 'reason' => string]
     */
    private function gb_multiple_blocks_refusal($count, $id)
    {
        return array(
            'code'   => 'replace_multiple_blocks',
            'reason' => sprintf(
                "The replacement content holds %d blocks, and a replace writes one block in place of block '%s'. Nothing was written. "
                . 'insert_before / insert_after add blocks next to it.',
                $count,
                $id
            ),
        );
    }

    /**
     * A parsed block's HTML without its delimiters, inner blocks included in
     * their place.
     *
     * @param array $block Parsed block.
     * @return string
     */
    private function gb_block_html($block)
    {
        if (empty($block['innerContent']) || !is_array($block['innerContent'])) {
            return isset($block['innerHTML']) ? (string) $block['innerHTML'] : '';
        }
        $html  = '';
        $child = 0;
        foreach ($block['innerContent'] as $chunk) {
            if (is_string($chunk)) {
                $html .= $chunk;
            } elseif (isset($block['innerBlocks'][$child])) {
                $html .= $this->gb_block_html($block['innerBlocks'][$child++]);
            }
        }
        return $html;
    }

    /**
     * Lower-case name of the first element of an HTML fragment, '' when it does
     * not start with an element.
     *
     * @param string $html HTML fragment.
     * @return string
     */
    private function gb_root_tag($html)
    {
        return preg_match('/^\s*<([a-zA-Z][a-zA-Z0-9-]*)/', (string) $html, $m) ? strtolower($m[1]) : '';
    }

    /**
     * After the block at $path was replaced whole: drops the path map entries
     * of the blocks that were nested under it, and records whether the block
     * now at $path holds inner blocks.
     *
     * @param array &$map              Path map (modified in-place).
     * @param array  $path             Path of the replaced block.
     * @param bool   $has_inner_blocks Whether the replacement holds inner blocks.
     */
    private function gb_map_forget_descendants(&$map, $path, $has_inner_blocks)
    {
        $depth = count($path);
        foreach ($map as $key => $e) {
            if (count($e['path']) > $depth && array_slice($e['path'], 0, $depth) === $path) {
                unset($map[$key]);
            } elseif ($e['path'] === $path) {
                $map[$key]['has_inner_blocks'] = $has_inner_blocks;
            }
        }
    }

    /**
     * Applies an insert_before or insert_after op on the in-memory $blocks tree.
     *
     * Only top-level blocks may be used as insertion anchors (same constraint as
     * the existing blocks_op_insert()). Resolves the anchor via the path map,
     * then splices the new blocks into the parent array.
     *
     * @param array  &$gb_blocks Parsed blocks tree (modified in-place).
     * @param array   $map       Path map.
     * @param string  $id        Anchor block ID.
     * @param string  $content   Block markup to insert.
     * @param bool    $before    True = insert_before, false = insert_after.
     * @return array ['success' => bool, 'reason' => string]
     */
    private function gb_path_insert(&$gb_blocks, &$map, $id, $content, $before)
    {
        $entry = $this->gb_path_resolve($map, $id);
        if ($entry === null) {
            $dir = $before ? 'insert_before' : 'insert_after';
            return array('success' => false, 'code' => 'block_not_found', 'reason' => "Block '{$id}' not found. GET /blocks returns the current block list.");
        }
        if (!$entry['top_level']) {
            $dir = $before ? 'insert_before' : 'insert_after';
            return array('success' => false, 'code' => 'block_not_top_level', 'reason' => "Block '{$id}' is nested inside a structural container. {$dir} only works on top-level blocks (top_level=true in GET /blocks). Nested blocks accept replace.");
        }

        $new_blocks = parse_blocks($this->kses_written_content($content));
        $new_blocks = array_values(array_filter($new_blocks, function($b) { return !empty($b['blockName']); }));
        if (empty($new_blocks)) {
            return array('success' => false, 'code' => 'no_valid_blocks', 'reason' => 'No valid blocks found in the provided content.');
        }

        // Insert at the correct position.
        $insert_at    = $before ? $entry['local_idx'] : $entry['local_idx'] + 1;
        $num_inserted = count($new_blocks);
        array_splice($gb_blocks, $insert_at, 0, $new_blocks);

        // Sync the map: shift all top-level local_idx values that were displaced
        // by the splice. Centralised in gb_map_sync_after_splice() so that
        // gb_path_move() can reuse the same logic after each of its two splices.
        $this->gb_map_sync_after_splice($map, $insert_at, $num_inserted);

        return array('success' => true);
    }

    /**
     * Applies a move op on the in-memory $blocks tree (top-level only).
     *
     * Moves the block at 'from' to just before the block at 'to'. Both IDs
     * must resolve to top-level blocks.
     *
     * @param array  &$gb_blocks Parsed blocks tree (modified in-place).
     * @param array   $map       Path map.
     * @param string  $from      Source block ID.
     * @param string  $to        Target block ID.
     * @return array ['success' => bool, 'reason' => string]
     */
    private function gb_path_move(&$gb_blocks, &$map, $from, $to)
    {
        $from_entry = $this->gb_path_resolve($map, $from);
        $to_entry   = $this->gb_path_resolve($map, $to);

        if ($from_entry === null) {
            return array('success' => false, 'code' => 'block_not_top_level', 'reason' => "Source block '{$from}' not found at top level. move only works on top-level blocks (top_level=true in GET /blocks).");
        }
        if ($to_entry === null) {
            return array('success' => false, 'code' => 'block_not_top_level', 'reason' => "Target block '{$to}' not found at top level.");
        }
        if (!$from_entry['top_level']) {
            return array('success' => false, 'code' => 'block_not_top_level', 'reason' => "Source block '{$from}' is nested — move only works on top-level blocks.");
        }
        if (!$to_entry['top_level']) {
            return array('success' => false, 'code' => 'block_not_top_level', 'reason' => "Target block '{$to}' is nested — move only works on top-level blocks.");
        }

        $from_idx = $from_entry['local_idx'];
        $to_idx   = $to_entry['local_idx'];

        if ($from_idx === $to_idx) {
            return array('success' => false, 'code' => 'move_same_block', 'reason' => 'Source and target blocks are the same — nothing to move.');
        }

        $moved = $gb_blocks[$from_idx];

        // First splice: remove the block from its current position.
        array_splice($gb_blocks, $from_idx, 1);
        $this->gb_map_sync_after_splice($map, $from_idx, -1);

        // Recalculate $to_idx from the (now updated) map entry after the removal.
        $to_entry_updated = $this->gb_path_resolve($map, $to);
        $insert_at = $to_entry_updated !== null ? $to_entry_updated['local_idx'] : ($to_idx > $from_idx ? $to_idx - 1 : $to_idx);

        // Second splice: insert the block at its new position.
        array_splice($gb_blocks, $insert_at, 0, array($moved));
        $this->gb_map_sync_after_splice($map, $insert_at, 1);

        // Update the moved block's own map entry to its new local_idx.
        $moved_entry = $this->gb_path_resolve($map, $from);
        if ($moved_entry !== null) {
            foreach ($map as $key => &$e) {
                if ($e['top_level'] && $e['id'] === $moved_entry['id']) {
                    $e['local_idx'] = $insert_at;
                    if (!empty($e['path'])) {
                        $e['path'][count($e['path']) - 1] = $insert_at;
                    }
                }
            }
            unset($e);
        }

        return array('success' => true);
    }

    /**
     * Syncs top-level local_idx values in the path map after a splice on $gb_blocks.
     *
     * Called after every array_splice() that shifts top-level block positions so
     * that subsequent ops in the same batch resolve the correct local_idx.
     *
     * @param array &$map      Path map (modified in-place).
     * @param int    $at       The index at which the splice occurred.
     * @param int    $delta    +N for insertions, -N for removals.
     */
    private function gb_map_sync_after_splice(&$map, $at, $delta)
    {
        foreach ($map as $key => &$e) {
            if (!$e['top_level']) continue;
            if ($e['local_idx'] >= $at) {
                $e['local_idx'] += $delta;
                if (!empty($e['path'])) {
                    $e['path'][count($e['path']) - 1] = $e['local_idx'];
                }
            }
        }
        unset($e);
    }

    // ─── Gutenberg positional resolution helpers ──────────────────────────────

    /**
     * Removes consecutive duplicate spacers at the top level of a block array.
     *
     * Called after a delete op to prevent orphan spacers. When a section (e.g.
     * "Pour aller plus loin") is deleted, its preceding spacer can end up
     * adjacent to the spacer that precedes the next section, leaving two
     * consecutive spacers. This pass collapses them to one.
     *
     * Only removes core/spacer blocks — never removes non-spacer blocks.
     * Only operates at the top level; nested spacers (inside columns etc.) are
     * left untouched.
     *
     * @param array &$blocks Top-level blocks array (passed by reference).
     */
    private function gb_cleanup_orphan_spacers(&$blocks)
    {
        $prev_was_spacer = false;
        $to_remove       = array();

        foreach ($blocks as $i => $block) {
            if (empty($block['blockName'])) {
                $prev_was_spacer = false;
                continue;
            }
            $is_spacer = ($block['blockName'] === 'core/spacer');
            if ($is_spacer && $prev_was_spacer) {
                // Two consecutive spacers — mark the second one for removal
                $to_remove[] = $i;
            }
            $prev_was_spacer = $is_spacer;
        }

        // Remove in reverse order to preserve indices
        foreach (array_reverse($to_remove) as $i) {
            array_splice($blocks, $i, 1);
        }
    }

    /**
     * Returns the blockName (e.g. 'core/paragraph', 'rank-math/faq-block') of the block
     * identified by $id. Mirrors collect_gb_block_entries() traversal exactly — same
     * structural_types skip list, same counter increments — so positional gb-N IDs resolve
     * to the same block in both functions.
     *
     * Used by the op:replace guardrail to detect non-native (third-party) blocks before
     * any string substitution is attempted.
     *
     * @param string $post_content Raw post_content.
     * @param string $id           Block ID (positional 'gb-N' or stable attr ID).
     * @return string|null blockName, or null if not found / parse_blocks unavailable.
     */
    private function gb_get_block_name_by_id($post_content, $id)
    {
        if (!function_exists('parse_blocks')) return null;

        $blocks  = parse_blocks($post_content);
        $counter = 0;
        return $this->gb_find_block_name($blocks, $id, $counter);
    }

    /**
     * Returns true when the block identified by $id has inner blocks (wrappers like
     * core/buttons, core/columns, core/group, core/cover, etc.).
     * op:replace on such blocks corrupts structure — the guardrail in blocks_op_replace()
     * uses this to reject the op and suggest insert_before + delete instead.
     *
     * @param string $post_content Raw post_content.
     * @param string $id           Block ID (positional 'gb-N' or stable attr ID).
     * @return bool
     */
    private function gb_has_inner_blocks_by_id($post_content, $id)
    {
        if (!function_exists('parse_blocks')) return false;
        $blocks  = parse_blocks($post_content);
        $counter = 0;
        $result  = $this->gb_find_block_has_inner_blocks($blocks, $id, $counter);
        return $result === true;
    }

    /**
     * Recursive helper for gb_has_inner_blocks_by_id.
     * Mirrors gb_find_block_name() exactly — same structural_types, same id_attr_keys,
     * same counter increments — so gb-N IDs resolve to the same block in both functions.
     *
     * @return bool|null  true = found + has inner blocks, false = found + no inner blocks,
     *                    null = not found in this subtree.
     */
    private function gb_find_block_has_inner_blocks($blocks, $id, &$counter)
    {
        $structural_types = array(
            'core/columns', 'core/column', 'core/group', 'core/cover',
            'core/media-text', 'core/details', 'core/template-part',
        );
        $id_attr_keys = array('anchor', 'id', 'uniqueID', 'uniqueId', 'blockID', 'uid');

        foreach ($blocks as $block) {
            if (empty($block['blockName'])) continue;

            $block_name    = (string) $block['blockName'];
            $attrs         = isset($block['attrs']) ? (array) $block['attrs'] : array();
            $is_structural = in_array($block_name, $structural_types, true);

            if (!$is_structural) {
                if ($id === 'gb-' . $counter) return !empty($block['innerBlocks']);
                foreach ($id_attr_keys as $key) {
                    if (!empty($attrs[$key]) && (string) $attrs[$key] === $id) {
                        return !empty($block['innerBlocks']);
                    }
                }
                $counter++;
            }

            if (!empty($block['innerBlocks'])) {
                $found = $this->gb_find_block_has_inner_blocks($block['innerBlocks'], $id, $counter);
                if ($found !== null) return $found;
            }
        }
        return null;
    }

    /**
     * Recursive helper for gb_get_block_name_by_id.
     * Traversal must stay in sync with collect_gb_block_entries() — same structural_types,
     * same id_attr_keys priority order, same counter increment per non-structural block.
     *
     * @param array  $blocks  Parsed block array.
     * @param string $id      Block ID to find.
     * @param int   &$counter Flat position counter (passed by reference).
     * @return string|null
     */
    private function gb_find_block_name($blocks, $id, &$counter)
    {
        $structural_types = array(
            'core/columns', 'core/column', 'core/group', 'core/cover',
            'core/media-text', 'core/details', 'core/template-part',
        );
        $id_attr_keys = array('anchor', 'id', 'uniqueID', 'uniqueId', 'blockID', 'uid');

        foreach ($blocks as $block) {
            if (empty($block['blockName'])) continue;

            $block_name    = (string) $block['blockName'];
            $attrs         = isset($block['attrs']) ? (array) $block['attrs'] : array();
            $is_structural = in_array($block_name, $structural_types, true);

            if (!$is_structural) {
                // Positional match
                if ($id === 'gb-' . $counter) return $block_name;

                // Stable attr ID match
                foreach ($id_attr_keys as $key) {
                    if (!empty($attrs[$key]) && (string) $attrs[$key] === $id) {
                        return $block_name;
                    }
                }

                $counter++;
            }

            // Recurse into innerBlocks regardless of structural status
            if (!empty($block['innerBlocks'])) {
                $found = $this->gb_find_block_name($block['innerBlocks'], $id, $counter);
                if ($found !== null) return $found;
            }
        }

        return null;
    }

    /**
     * Resolves a block ID (positional 'gb-N' or stable attr ID) to the
     * stable attr ID string used by patch_gutenberg_block().
     *
     * Returns:
     *   string   — stable attr ID (non-empty) → use with patch_gutenberg_block()
     *   ''       — positional block with NO stable attr ID → use gb_replace_by_index()
     *   null     — block not found at all
     *
     * @param string $post_content Current post_content.
     * @param string $id           Block ID to resolve.
     * @return string|null
     */
    private function gb_resolve_id($post_content, $id)
    {
        if (!function_exists('parse_blocks')) return null;

        // Stable attr ID — just verify it exists in the block tree
        if (strpos($id, 'gb-') !== 0) {
            $blocks = parse_blocks($post_content);
            $exists = false;
            $this->gb_id_exists_recursive($blocks, $id, $exists);
            return $exists ? $id : null;
        }

        // Positional 'gb-N' — enumerate flat list, get entry at index N
        $index  = (int) substr($id, 3);
        $blocks = parse_blocks($post_content);
        $flat   = array();
        $this->collect_gb_block_entries($blocks, $flat, true);

        if (!isset($flat[$index])) {
            return null; // Position out of range
        }

        // Return stable ID if present, empty string if positional-only
        $entry = $flat[$index];
        if (!empty($entry['id']) && strpos($entry['id'], 'gb-') !== 0) {
            return $entry['id']; // stable ID → delegate to patch_gutenberg_block()
        }
        return ''; // positional-only → caller uses gb_replace_by_index()
    }

    /**
     * Checks recursively whether a stable block attr ID exists in the block tree.
     *
     * @param array  $blocks  Parsed blocks.
     * @param string $id      ID to look for.
     * @param bool  &$found   Set to true when found.
     */
    private function gb_id_exists_recursive($blocks, $id, &$found)
    {
        $id_attr_keys = array('anchor', 'id', 'uniqueID', 'uniqueId', 'blockID', 'uid');
        foreach ($blocks as $block) {
            if ($found) return;
            $attrs = $block['attrs'] ?? array();
            foreach ($id_attr_keys as $key) {
                if (!empty($attrs[$key]) && $attrs[$key] === $id) {
                    $found = true;
                    return;
                }
            }
            if (!empty($block['innerBlocks'])) {
                $this->gb_id_exists_recursive($block['innerBlocks'], $id, $found);
            }
        }
    }

    /**
     * Resolves a block ID to its top-level index in the $blocks array.
     *
     * Returns null when the block doesn't exist at top level (nested block or
     * invalid ID). Used by insert and move ops which require top-level blocks.
     *
     * @param string $post_content Current post_content.
     * @param string $id           Block ID to resolve.
     * @return int|null
     */
    private function gb_resolve_top_level_index($post_content, $id)
    {
        if (!function_exists('parse_blocks')) return null;

        $blocks = parse_blocks($post_content);
        $flat   = array();
        $this->collect_gb_block_entries($blocks, $flat, true);

        // Find the flat entry matching the ID
        foreach ($flat as $entry) {
            if (!$entry['top_level']) continue;
            $matches = ($entry['id'] === $id)
                || (isset($entry['positional_id']) && $entry['positional_id'] === $id);
            if ($matches) {
                // The flat index N for top-level blocks equals the top-level $blocks array index
                // only when there are no non-structural innerBlocks before this entry.
                // Walk $blocks to find the actual array index.
                $id_attr_keys = array('anchor', 'id', 'uniqueID', 'uniqueId', 'blockID', 'uid');
                $structural   = array('core/columns','core/column','core/group','core/cover','core/media-text','core/details','core/template-part');
                $top_counter  = 0;

                foreach ($blocks as $top_idx => $block) {
                    if (empty($block['blockName'])) continue;
                    if (in_array($block['blockName'], $structural, true)) continue;

                    // Stable ID match
                    $attrs = $block['attrs'] ?? array();
                    $stable = '';
                    foreach ($id_attr_keys as $k) {
                        if (!empty($attrs[$k]) && is_string($attrs[$k])) { $stable = $attrs[$k]; break; }
                    }

                    if (!empty($stable) && $stable === $id) return $top_idx;
                    if ('gb-' . $top_counter === $id) return $top_idx;

                    $top_counter++;
                }
            }
        }
        return null;
    }

    /**
     * Replaces the content of the N-th block (0-based flat enumeration) in
     * a Gutenberg post where that block has no stable attr ID.
     *
     * Uses parse_blocks / serialize_blocks — walks the flat enumeration
     * simultaneously with the block tree to find and update the right block.
     *
     * @param string $post_content Current post_content.
     * @param int    $index        Flat block index from the GET /blocks enumeration.
     * @param string $new_content  Replacement content, written as gb_block_replacement() decides.
     * @return array ['success' => bool, 'content' => string, 'reason' => string, 'code' => string on a refusal]
     */
    private function gb_replace_by_index($post_content, $index, $new_content)
    {
        if (!function_exists('parse_blocks') || !function_exists('serialize_blocks')) {
            return array('success' => false, 'code' => 'parser_unavailable', 'reason' => 'parse_blocks not available.');
        }

        $blocks        = parse_blocks($post_content);
        $current_index = 0;
        $found         = false;
        $error         = null;

        $this->gb_replace_recursive_by_index($blocks, $index, $new_content, $current_index, $found, $error);

        if ($error !== null) {
            return array('success' => false) + $error;
        }
        if (!$found) {
            return array('success' => false, 'code' => 'block_not_found', 'reason' => "Block at index {$index} not found.");
        }
        return array('success' => true, 'content' => serialize_blocks($blocks));
    }

    /**
     * Recursively replaces the block at flat index $target in the block tree.
     *
     * @param array  &$blocks       Blocks array (passed by reference).
     * @param int     $target       Target flat index.
     * @param string  $new_content  Replacement content.
     * @param int    &$current      Running flat index counter.
     * @param bool   &$found        Set to true when target is reached.
     * @param array|null &$error    Set to the refusal of gb_block_replacement(), nothing written.
     */
    private function gb_replace_recursive_by_index(&$blocks, $target, $new_content, &$current, &$found, &$error = null)
    {
        $structural = array('core/columns','core/column','core/group','core/cover','core/media-text','core/details','core/template-part');

        foreach ($blocks as &$block) {
            if ($found) break;
            if (empty($block['blockName'])) continue;

            $is_structural = in_array($block['blockName'], $structural, true);

            if (!$is_structural) {
                if ($current === $target) {
                    $replacement = $this->gb_block_replacement($block, $new_content, 'gb-' . $target);
                    if (isset($replacement['code'])) {
                        $error = $replacement;
                    } elseif (isset($replacement['block'])) {
                        $block = $replacement['block'];
                    } else {
                        $block['innerHTML'] = $replacement['html'];
                        $block['attrs']     = $replacement['attrs'];
                        if (!empty($block['innerContent'])) {
                            $block['innerContent'][0] = $replacement['html'];
                        }
                    }
                    $found = true;
                    return;
                }
                $current++;
            }

            if (!empty($block['innerBlocks'])) {
                $this->gb_replace_recursive_by_index($block['innerBlocks'], $target, $new_content, $current, $found, $error);
            }
        }
        unset($block);
    }

    /**
     * Recursively deletes a block from the tree by stable ID or flat index.
     *
     * @param array  &$blocks    Blocks array (passed by reference).
     * @param string|null $id    Stable attr ID to delete (or null if using index).
     * @param int|null $index    Flat index to delete (or null if using ID).
     * @param bool   &$found     Set to true when deletion occurs.
     */
    private function gb_delete_block_recursive(&$blocks, $id, $index, &$found)
    {
        $id_attr_keys = array('anchor', 'id', 'uniqueID', 'uniqueId', 'blockID', 'uid');

        // Positional counter aligned with collect_gb_block_entries:
        // only blocks with a non-empty blockName are counted, matching
        // how get_blocks assigns gb-N IDs.
        $pos = 0;

        foreach ($blocks as $i => &$block) {
            if ($found) break;
            if (empty($block['blockName'])) continue;

            // Match by positional index (gb-N blocks without a stable attr ID).
            // Uses $pos (skips freeform/whitespace blocks) not $i (raw array index).
            // Index is only checked at the top level — recursive calls always pass null.
            if ($index !== null && $pos === $index) {
                array_splice($blocks, $i, 1);
                $found = true;
                return;
            }

            // Match by stable ID
            if ($id !== null) {
                $attrs = $block['attrs'] ?? array();
                foreach ($id_attr_keys as $k) {
                    if (!empty($attrs[$k]) && $attrs[$k] === $id) {
                        array_splice($blocks, $i, 1);
                        $found = true;
                        return;
                    }
                }
            }

            if (!empty($block['innerBlocks'])) {
                $this->gb_delete_block_recursive($block['innerBlocks'], $id, null, $found);
            }

            $pos++;
        }
        unset($block);
    }

    // ─── Elementor op helpers ─────────────────────────────────────────────────

    /**
     * Splits a block ID into its widget ID and its optional field path.
     *
     * '040aa79'                   → widget 040aa79, no path (composite = false)
     * '040aa79::description_text' → widget 040aa79, path 'description_text'
     * '040aa79::tabs.0.tab_title' → widget 040aa79, path 'tabs.0.tab_title'
     *
     * @param string $id Block ID as returned by GET /blocks.
     * @return array{widget_id: string, path: string, composite: bool}
     */
    private function el_split_block_id($id)
    {
        $pos = strpos($id, '::');

        if ($pos === false) {
            return array('widget_id' => $id, 'path' => '', 'composite' => false);
        }

        return array(
            'widget_id' => substr($id, 0, $pos),
            'path'      => substr($id, $pos + 2),
            'composite' => true,
        );
    }

    /**
     * Resolves the settings path to write for a given Elementor block ID.
     *
     * Composite IDs carry the path already — it is taken verbatim, which is what
     * makes a replace hit one field of a multi-field widget, or one row of a
     * repeater, without touching anything else.
     *
     * Bare IDs are resolved from the widget's introspected schema: when the
     * widget has exactly one editable field, that is the target. When it has
     * several, the bare ID is ambiguous, but failing would break ops composed
     * before composite IDs existed — so it resolves to the primary field from
     * the hardcoded map, which is precisely what those ops used to target.
     *
     * Returns null when nothing can be determined. Callers MUST treat that as a
     * failed op: there is no safe fallback field. Writing to an arbitrary key
     * leaves the page unchanged while reporting a success.
     *
     * @param array  $elements Elementor elements tree.
     * @param string $id       Block ID (bare widget ID or composite).
     * @return string|null Settings path, or null when it cannot be determined.
     */
    private function el_resolve_field($elements, $id)
    {
        $parts = $this->el_split_block_id($id);

        if ($parts['composite']) {
            return $parts['path'] !== '' ? $parts['path'] : null;
        }

        $widget_type = null;
        $this->el_find_widget_type($elements, $parts['widget_id'], $widget_type);
        if ($widget_type === null) {
            return null;
        }

        $schema = $this->el_widget_schema($widget_type);
        if (count($schema['fields']) === 1 && empty($schema['repeaters'])) {
            return $schema['fields'][0];
        }

        // Multi-field widget reached through a bare ID — backward compatibility.
        $map = $this->el_widget_text_fields();
        return isset($map[$widget_type]) ? $map[$widget_type] : null;
    }

    /**
     * Writable fields of Elementor V4 atomic widgets, by kind.
     *
     * Confirmed against Elementor 4.3.1 (modules/atomic-widgets/elements/*):
     *   e-heading   title (escaped-html), tag (string, enum h1-h6), link (link)
     *   e-paragraph paragraph (escaped-html), link (link)
     *   e-button    text (escaped-html), link (link)
     * The three widgets declare the same Link_Prop_Type bound to the same
     * Link_Control (atomic-heading.php:74, atomic-paragraph.php:75,
     * atomic-button.php:62), so one link write serves all three.
     * The first 'text' field of a widget is its primary text: the one GET /blocks
     * and the location map expose, and the one a bare widget ID addresses.
     * Any other atomic widget (e-image, e-svg, e-divider, e-youtube, containers…)
     * or field stays refused: there is no plain-text write to map onto it.
     *
     * @return array<string, array<string, string>> widgetType => field => kind.
     */
    private function el_atomic_write_fields()
    {
        return array(
            'e-heading'   => array('title' => 'text', 'tag' => 'heading_tag', 'link' => 'link'),
            'e-paragraph' => array('paragraph' => 'text', 'link' => 'link'),
            'e-button'    => array('text' => 'text', 'link' => 'link'),
        );
    }

    /**
     * Text an Elementor V3 dynamic tag renders, for the one tag resolvable
     * from the analysed post alone: Elementor Pro's post-title, whose render
     * is wp_kses_post(get_the_title()) (elementor-pro 4.3.0
     * modules/dynamic-tags/tags/post-title.php). Its before / after / fallback
     * settings are applied as Tag::get_content() does (Elementor 4.3.1
     * core/dynamic-tags/tag.php:30-57). The tag text is parsed the way
     * Manager::tag_text_to_tag_data() does (core/dynamic-tags/manager.php:113-127).
     *
     * Every other tag, or this one when the analysed post is unknown, returns
     * null: the field stays unresolved.
     *
     * @param mixed $tag_text Stored __dynamic__ value, e.g.
     *                        [elementor-tag id="…" name="post-title" settings="%7B%7D"].
     * @return string|null
     */
    private function el_v3_dynamic_text($tag_text)
    {
        if (!is_string($tag_text) || $this->projection_post_id === null || !function_exists('get_the_title')) {
            return null;
        }
        if (!preg_match('/name="(.*?(?="))"/', $tag_text, $name) || $name[1] !== 'post-title') {
            return null;
        }

        $settings = array();
        if (preg_match('/settings="(.*?(?="]))/', $tag_text, $raw)) {
            $decoded  = json_decode(urldecode($raw[1]), true);
            $settings = is_array($decoded) ? $decoded : array();
        }
        $setting = function ($key) use ($settings) {
            return (isset($settings[$key]) && is_string($settings[$key])) ? $settings[$key] : '';
        };

        $value = wp_kses_post((string) get_the_title($this->projection_post_id));
        if ($value !== '') {
            if ($setting('before') !== '') $value = wp_kses_post($setting('before')) . $value;
            if ($setting('after') !== '')  $value .= wp_kses_post($setting('after'));
        } elseif ($setting('fallback') !== '') {
            $value = wp_kses_post($setting('fallback'));
        }
        return $value;
    }

    /**
     * Visible text of an Elementor Pro V3 form widget.
     *
     * Read from Elementor Pro 4.3.0 modules/forms, in render order:
     *   - each row of 'form_fields' (a form-fields-repeater control,
     *     widgets/form.php:565-598) prints field_label, except for the hidden,
     *     html and step types (widgets/form.php:2458-2467);
     *   - select, radio and checkbox rows list field_options, one option per
     *     line, "label|value" showing only the label
     *     (classes/form-base.php:100-146, 153-165);
     *   - an acceptance row prints acceptance_text (fields/acceptance.php:64-66),
     *     an html row its field_html (widgets/form.php:2472-2473);
     *   - the submit button prints button_text when it is not empty
     *     (widgets/form.php:2534-2535).
     * Placeholders and values are attributes, not text. Elementor omits a
     * setting equal to its control default, so an absent form_fields or
     * button_text renders the default (the Name / Email / Message fields,
     * "Send"): that default is read from the live control, and counted as
     * assumed when Elementor cannot be introspected. A field bound to a
     * dynamic tag is left out and counted as unresolved.
     *
     * Shared by the projection and the flat fallback so both read the same.
     *
     * @param array $settings Widget settings.
     * @return array{texts: string[], unresolved: int, assumed: bool}
     */
    private function el_v3_form_texts($settings)
    {
        $out     = array('texts' => array(), 'unresolved' => 0, 'assumed' => false);
        $dynamic = (isset($settings['__dynamic__']) && is_array($settings['__dynamic__'])) ? $settings['__dynamic__'] : array();

        $rows = $this->el_v3_setting_or_default('form', $settings, 'form_fields', $out['assumed']);
        foreach (is_array($rows) ? $rows : array() as $row) {
            if (!is_array($row)) continue;
            $field_type = (isset($row['field_type']) && is_string($row['field_type']) && $row['field_type'] !== '') ? $row['field_type'] : 'text';
            $row_dyn    = (isset($row['__dynamic__']) && is_array($row['__dynamic__'])) ? $row['__dynamic__'] : array();

            $candidates = array();
            if (!in_array($field_type, array('hidden', 'html', 'step'), true)) {
                $candidates[] = 'field_label';
            }
            if ($field_type === 'acceptance') {
                $candidates[] = 'acceptance_text';
            }
            if ($field_type === 'html') {
                $candidates[] = 'field_html';
            }
            foreach ($candidates as $key) {
                if (!empty($row_dyn[$key])) {
                    $out['unresolved']++;
                    continue;
                }
                if (isset($row[$key]) && is_string($row[$key]) && trim($row[$key]) !== '') {
                    $out['texts'][] = $row[$key];
                }
            }

            if (in_array($field_type, array('select', 'radio', 'checkbox'), true)
                && isset($row['field_options']) && is_string($row['field_options'])) {
                $labels = array();
                foreach (preg_split('/\r\n|\r|\n/', $row['field_options']) as $option) {
                    $pipe  = strpos($option, '|');
                    $label = trim($pipe !== false ? substr($option, 0, $pipe) : $option);
                    if ($label !== '') $labels[] = $label;
                }
                if (!empty($labels)) {
                    $out['texts'][] = implode(', ', $labels);
                }
            }
        }

        if (!empty($dynamic['button_text'])) {
            $out['unresolved']++;
        } else {
            $button = $this->el_v3_setting_or_default('form', $settings, 'button_text', $out['assumed']);
            if (is_string($button) && trim($button) !== '') {
                $out['texts'][] = $button;
            }
        }

        return $out;
    }

    /**
     * A V3 widget setting, or the control default Elementor renders when the
     * key is absent (it omits a setting equal to its default). Sets $assumed
     * when the default cannot be read from the live control.
     *
     * @param string $widget_type Elementor widgetType.
     * @param array  $settings    Widget settings.
     * @param string $key         Setting / control name.
     * @param bool  &$assumed     Set to true when the default is unknowable.
     * @return mixed|null
     */
    private function el_v3_setting_or_default($widget_type, $settings, $key, &$assumed)
    {
        if (array_key_exists($key, $settings)) {
            return $settings[$key];
        }
        $default = $this->el_widget_control_default($widget_type, $key);
        if ($default === null) {
            $assumed = true;
        }
        return $default;
    }

    /**
     * Default value of one control of an Elementor widget type, read from the
     * live control stack. Null when Elementor cannot be introspected or the
     * control does not exist. Only real answers are cached.
     *
     * @param string $widget_type Elementor widgetType.
     * @param string $name        Control name.
     * @return mixed|null
     */
    private function el_widget_control_default($widget_type, $name)
    {
        static $cache = array();

        if (isset($cache[$widget_type]) && array_key_exists($name, $cache[$widget_type])) {
            return $cache[$widget_type][$name];
        }
        if (!$this->el_introspection_available()) {
            return null;
        }

        try {
            $widget = \Elementor\Plugin::$instance->widgets_manager->get_widget_types($widget_type);
            if (empty($widget) || !method_exists($widget, 'get_controls')) {
                return null;
            }
            $controls = $widget->get_controls();
        } catch (\Throwable $e) {
            return null;
        }
        if (!is_array($controls) || !isset($controls[$name]) || !is_array($controls[$name])
            || !array_key_exists('default', $controls[$name])) {
            return null;
        }

        $cache[$widget_type][$name] = $controls[$name]['default'];
        return $controls[$name]['default'];
    }

    /**
     * Visible text of an Elementor Pro V4 atomic form widget.
     *
     * Shapes read from Elementor Pro 4.3.0 (modules/atomic-form):
     *   - e-form-label, e-form-submit-button: 'text' is an escaped-html prop
     *     (label/label.php:52-71, submit-button/submit-button.php:58-75),
     *     rendered as the element's content (label.html.twig,
     *     submit-button.html.twig);
     *   - e-form-select: 'options' is a list of key-value props
     *     (select/select.php:65-71); the template shows option.key and
     *     submits option.value (select.html.twig).
     * Input, textarea and checkbox carry no text of their own: placeholder,
     * name and value are attributes.
     *
     * Shared by the projection and the flat fallback so both read the same.
     *
     * @param string $type      Atomic widget type.
     * @param array  $settings  Widget settings.
     * @param array  $overrides V4 component overrides in scope.
     * @return array{texts: string[], unresolved: bool}
     */
    private function el_atomic_form_texts($type, $settings, $overrides = array())
    {
        $out = array('texts' => array(), 'unresolved' => false);

        if ($type === 'e-form-label' || $type === 'e-form-submit-button') {
            if (!isset($settings['text'])) {
                return $out;
            }
            $text = $this->el_atomic_value($settings['text'], $overrides);
            if (is_string($text)) {
                if ($text !== '') $out['texts'][] = $text;
            } else {
                $out['unresolved'] = true; // dynamic tag
            }
            return $out;
        }

        if ($type === 'e-form-select' && isset($settings['options'])) {
            $options = $this->el_atomic_value($settings['options'], $overrides);
            $labels  = array();
            foreach (is_array($options) ? $options : array() as $option) {
                if (is_array($option) && isset($option['key']) && is_string($option['key']) && trim($option['key']) !== '') {
                    $labels[] = trim($option['key']);
                }
            }
            if (!empty($labels)) {
                $out['texts'][] = implode(', ', $labels);
            }
        }

        return $out;
    }

    /**
     * Finds a widget element by ID anywhere in an Elementor tree.
     *
     * @param array  $elements  Elementor elements.
     * @param string $widget_id Widget ID.
     * @return array|null
     */
    private function el_find_widget($elements, $widget_id)
    {
        foreach ((array) $elements as $el) {
            if (!is_array($el)) continue;
            if (($el['elType'] ?? '') === 'widget' && (string) ($el['id'] ?? '') === (string) $widget_id) {
                return $el;
            }
            if (!empty($el['elements']) && is_array($el['elements'])) {
                $found = $this->el_find_widget($el['elements'], $widget_id);
                if ($found !== null) return $found;
            }
        }
        return null;
    }

    /**
     * Prepares a write to an Elementor V4 atomic widget: the typed prop to store
     * for the addressed field, or the reason it is refused.
     *
     * Atomic settings are typed {"$$type", "value"} props; writing a plain string
     * in their place broke the field in the Elementor editor and made the page
     * unsaveable there (verified on Elementor 4.3.1). The value built here is
     * never trusted on its own: it goes through Elementor's own
     * Props_Parser::parse() against the widget's live props schema — the check
     * the editor's save runs — and what that returns is what gets stored. When
     * Elementor's schema is not reachable, or rejects every candidate, the write
     * is refused rather than guessed.
     *
     * Text is filtered to the inline tags Elementor declares for that very prop
     * (Escaped_Html_Prop_Type::get_allowed_html_tags_for_prop()), then wrapped
     * in the first text type the schema accepts (escaped-html in 4.3.1; html and
     * string for older 4.x). A heading tag must be h1-h6. A link to a post of
     * this site becomes a 'query' destination — how the editor stores a picked
     * post — any other URL a 'url' destination; isTargetBlank and tag are kept
     * from the existing link. A field bound to a dynamic tag or exposed as a
     * component override is refused: replacing it would silently drop the binding.
     *
     * @param array       $elements  Decoded _elementor_data tree.
     * @param string      $widget_id Target widget ID.
     * @param string|null $field     Addressed field, null for the primary text.
     * @param string      $raw       Value to write.
     * @return array|null null when the widget is not atomic (V3 path applies);
     *                    ['field' => string, 'prop' => array] to write, or
     *                    ['error' => string] when refused.
     */
    private function el_atomic_prepare_write($elements, $widget_id, $field, $raw)
    {
        $widget = $this->el_find_widget($elements, $widget_id);
        $type   = $widget !== null ? (string) ($widget['widgetType'] ?? '') : '';
        if (strpos($type, 'e-') !== 0) {
            return null;
        }

        $map = $this->el_atomic_write_fields();
        if (!isset($map[$type])) {
            return array('code' => 'atomic_widget_not_writable', 'error' => "Widget '{$widget_id}' is an Elementor V4 atomic widget ('{$type}') with no writable text field supported yet: it is editable in the Elementor editor only.");
        }

        if ($field === null || $field === '') {
            $field = (string) array_search('text', $map[$type], true);
        }
        if (!isset($map[$type][$field])) {
            return array('code' => 'atomic_field_not_writable', 'error' => "Field '{$field}' of atomic widget '{$widget_id}' ('{$type}') is not writable. Writable fields: " . implode(', ', array_keys($map[$type])) . '.');
        }

        $existing = (isset($widget['settings'][$field]) && is_array($widget['settings'][$field])) ? $widget['settings'][$field] : null;
        if ($existing !== null && isset($existing['$$type']) && in_array($existing['$$type'], array('dynamic', 'overridable'), true)) {
            return array('code' => 'atomic_field_bound', 'error' => "Field '{$field}' of atomic widget '{$widget_id}' is bound to a " . ($existing['$$type'] === 'dynamic' ? 'dynamic tag' : 'component override') . ': it is editable in the Elementor editor only.');
        }

        $raw        = (string) $raw;
        $candidates = array();

        switch ($map[$type][$field]) {
            case 'text':
                $allowed = null;
                if (class_exists('\Elementor\Modules\AtomicWidgets\PropTypes\Escaped_Html_Prop_Type')) {
                    $allowed = \Elementor\Modules\AtomicWidgets\PropTypes\Escaped_Html_Prop_Type::get_allowed_html_tags_for_prop($type, $field);
                }
                $kses = array();
                foreach ((array) $allowed as $tag) {
                    $kses[$tag] = ($tag === 'a') ? array('href' => true, 'target' => true) : array();
                }
                // Script-capable elements go with their content first, so wp_kses
                // does not leave their code behind as visible text.
                $clean = trim(wp_kses($this->sanitize_written_markup($raw), $kses));
                if (trim(wp_strip_all_tags($clean)) === '') {
                    return array('code' => 'atomic_empty_text', 'error' => "Refusing to write an empty text to atomic widget '{$widget_id}'.");
                }
                foreach (array('escaped-html', 'html', 'string') as $text_type) {
                    $candidates[] = array('$$type' => $text_type, 'value' => $clean);
                }
                break;

            case 'heading_tag':
                $tag = strtolower(trim(wp_strip_all_tags($raw)));
                if (!preg_match('/^h[1-6]$/', $tag)) {
                    return array('code' => 'atomic_invalid_heading_tag', 'error' => "Heading tag '{$tag}' is not one of h1-h6.");
                }
                $candidates[] = array('$$type' => 'string', 'value' => $tag);
                break;

            case 'link':
                $url   = trim(wp_strip_all_tags($raw));
                $probe = strtolower((string) preg_replace('#[\s\x00-\x1f]+#', '', html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
                if ($url === '' || preg_match('#^(?:javascript|vbscript|data):#', $probe)) {
                    return array('code' => 'atomic_unsafe_link', 'error' => "Refusing link '{$url}' for atomic widget '{$widget_id}': empty or script-bearing URL.");
                }
                $kept = ($existing !== null && ($existing['$$type'] ?? '') === 'link' && isset($existing['value']) && is_array($existing['value']))
                    ? $existing['value']
                    : array();
                unset($kept['destination']);

                $post_id = function_exists('url_to_postid') ? (int) url_to_postid($url) : 0;
                if ($post_id > 0) {
                    $candidates[] = array('$$type' => 'link', 'value' => array_merge($kept, array(
                        'destination' => array('$$type' => 'query', 'value' => array(
                            'id'    => array('$$type' => 'number', 'value' => $post_id),
                            'label' => array('$$type' => 'string', 'value' => (string) get_the_title($post_id)),
                        )),
                    )));
                }
                $candidates[] = array('$$type' => 'link', 'value' => array_merge($kept, array(
                    'destination' => array('$$type' => 'url', 'value' => $url),
                )));
                break;
        }

        foreach ($candidates as $candidate) {
            $parsed = $this->el_atomic_parse_prop($type, $field, $candidate);
            if ($parsed !== null) {
                return array('field' => $field, 'prop' => $parsed);
            }
        }

        return array('code' => 'atomic_value_rejected', 'error' => "Elementor's own validation did not accept the value for '{$field}' of atomic widget '{$widget_id}' ('{$type}'), or its widget schema is not available in this request: nothing was written.");
    }

    /**
     * Runs one prop through Elementor's own Props_Parser (validate + sanitize)
     * against the live schema of an atomic widget type.
     *
     * @param string $widget_type Atomic widget type.
     * @param string $field       Prop key.
     * @param array  $prop        Typed prop.
     * @return array|null The prop exactly as Elementor would store it, or null
     *                    when invalid or when Elementor cannot be consulted.
     */
    private function el_atomic_parse_prop($widget_type, $field, array $prop)
    {
        if (!$this->el_introspection_available()
            || !class_exists('\Elementor\Modules\AtomicWidgets\Parsers\Props_Parser')) {
            return null;
        }

        try {
            $widget = \Elementor\Plugin::$instance->widgets_manager->get_widget_types($widget_type);
            if (empty($widget) || !method_exists($widget, 'get_props_schema')) {
                return null;
            }
            $schema = $widget::get_props_schema();
            if (!is_array($schema) || !isset($schema[$field])) {
                return null;
            }

            $result = \Elementor\Modules\AtomicWidgets\Parsers\Props_Parser::make(array($field => $schema[$field]))
                ->parse(array($field => $prop));
            if (!$result->is_valid()) {
                return null;
            }
            $value = $result->unwrap();
            return (is_array($value) && isset($value[$field]) && is_array($value[$field])) ? $value[$field] : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Lists the exposed text field of an Elementor V4 atomic widget, in the
     * shape el_widget_addressable_fields() uses for V3 widgets. Each mapped
     * widget exposes one field, so it keeps the bare widget ID. A field bound to
     * a dynamic tag or an override is not listed: it cannot be written.
     *
     * @param string $widget_id   Widget ID.
     * @param string $widget_type Atomic widgetType.
     * @param array  $settings    Widget settings.
     * @return array List of ['id', 'field', 'value'].
     */
    private function el_atomic_addressable_fields($widget_id, $widget_type, $settings)
    {
        $map = $this->el_atomic_write_fields();
        if (!isset($map[$widget_type])) {
            return array();
        }

        $field = (string) array_search('text', $map[$widget_type], true);
        $prop  = (is_array($settings) && isset($settings[$field])) ? $settings[$field] : null;
        if (is_array($prop) && isset($prop['$$type']) && in_array($prop['$$type'], array('dynamic', 'overridable'), true)) {
            return array();
        }
        $value = $this->el_atomic_value($prop);

        return array(array(
            'id'    => (string) $widget_id,
            'field' => $field,
            'value' => is_string($value) ? $value : '',
        ));
    }

    /**
     * Recursively walks Elementor elements to find a widget's type by ID.
     *
     * @param array       $elements    Elementor elements.
     * @param string      $widget_id   Target widget ID.
     * @param string|null &$found_type Resolved widgetType (passed by reference),
     *                                 left null when the widget is not found.
     */
    private function el_find_widget_type($elements, $widget_id, &$found_type)
    {
        foreach ($elements as $el) {
            if (!is_array($el)) continue;

            if (!empty($el['elements'])) {
                $this->el_find_widget_type($el['elements'], $widget_id, $found_type);
                if ($found_type !== null) return;
            }

            if (($el['elType'] ?? '') !== 'widget') continue;
            if (($el['id'] ?? '') !== $widget_id) continue;

            $found_type = (string) ($el['widgetType'] ?? '');
            return;
        }
    }

    /**
     * Recursively deletes an Elementor widget by ID from the elements tree.
     *
     * @param array  &$elements Elements array (passed by reference).
     * @param string  $id       Widget ID to delete.
     * @param bool   &$found    Set to true when deletion occurs.
     */
    private function el_delete_widget_recursive(&$elements, $id, &$found)
    {
        foreach ($elements as $i => &$el) {
            if ($found) break;
            if (!is_array($el)) continue;
            if (!empty($el['elements'])) {
                $this->el_delete_widget_recursive($el['elements'], $id, $found);
            }
            if (($el['elType'] ?? '') === 'widget' && ($el['id'] ?? '') === $id) {
                array_splice($elements, $i, 1);
                $found = true;
                return;
            }
        }
        unset($el);
    }

    // ─── Bricks op helpers ────────────────────────────────────────────────────

    /**
     * Resolves the primary text-bearing field name for a Bricks element.
     *
     * @param array  $elements   Bricks elements array.
     * @param string $element_id Target element ID.
     * @return string Field name.
     */
    private function bricks_resolve_field($elements, $element_id)
    {
        $element_fields = $this->bricks_element_text_fields();
        foreach ($elements as $el) {
            if (!is_array($el) || ($el['id'] ?? '') !== $element_id) continue;
            $type = (string) ($el['name'] ?? '');

            // Hardcoded map first; introspection only for types it does not know.
            // When neither resolves, keep the pre-existing 'text' default rather
            // than failing: behaviour for unknown types is unchanged.
            $field = $this->bricks_field_for_type($element_fields, $type);
            return $field !== null ? $field : 'text';
        }
        return 'text';
    }

    // ─── Classic Editor op helpers ────────────────────────────────────────────

    /**
     * Replaces the N-th paragraph/heading in Classic Editor content by index.
     *
     * @param string $post_content Current HTML content.
     * @param int    $index        0-based index from GET /blocks enumeration.
     * @param string $new_content  Replacement HTML.
     * @return array ['success' => bool, 'content' => string, 'reason' => string]
     */
    private function classic_replace_by_index($post_content, $index, $new_content)
    {
        preg_match_all('/(<h[1-6][^>]*>.*?<\/h[1-6]>|<p[^>]*>.*?<\/p>)/is', $post_content, $matches, PREG_OFFSET_CAPTURE);
        if (!isset($matches[0][$index])) {
            return array('success' => false, 'code' => 'block_not_found', 'reason' => "Classic block at index {$index} not found.");
        }
        $offset = $matches[0][$index][1];
        $length = strlen($matches[0][$index][0]);
        return array('success' => true, 'content' => substr_replace($post_content, $new_content, $offset, $length));
    }

    /**
     * Inserts HTML content before or after the N-th element in Classic content.
     *
     * @param string $post_content Current HTML content.
     * @param int    $index        0-based element index.
     * @param string $new_content  HTML to insert.
     * @param bool   $before       True = before, false = after.
     * @return array ['success' => bool, 'content' => string, 'reason' => string]
     */
    private function classic_insert_by_index($post_content, $index, $new_content, $before)
    {
        preg_match_all('/(<h[1-6][^>]*>.*?<\/h[1-6]>|<p[^>]*>.*?<\/p>)/is', $post_content, $matches, PREG_OFFSET_CAPTURE);
        if (!isset($matches[0][$index])) {
            return array('success' => false, 'code' => 'block_not_found', 'reason' => "Classic block at index {$index} not found.");
        }
        $match  = $matches[0][$index];
        $offset = $before ? $match[1] : $match[1] + strlen($match[0]);
        return array('success' => true, 'content' => substr_replace($post_content, "\n" . $new_content . "\n", $offset, 0));
    }

    /**
     * Deletes the N-th paragraph/heading from Classic Editor content.
     *
     * @param string $post_content Current HTML content.
     * @param int    $index        0-based element index.
     * @return array ['success' => bool, 'content' => string, 'reason' => string]
     */
    private function classic_delete_by_index($post_content, $index)
    {
        preg_match_all('/(<h[1-6][^>]*>.*?<\/h[1-6]>|<p[^>]*>.*?<\/p>)/is', $post_content, $matches, PREG_OFFSET_CAPTURE);
        if (!isset($matches[0][$index])) {
            return array('success' => false, 'code' => 'block_not_found', 'reason' => "Classic block at index {$index} not found.");
        }
        $offset = $matches[0][$index][1];
        $length = strlen($matches[0][$index][0]);
        return array('success' => true, 'content' => substr_replace($post_content, '', $offset, $length));
    }
}

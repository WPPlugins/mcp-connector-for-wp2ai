<?php
/**
 * Content patches: the patch-content endpoint, its anchor and section helpers, location maps and per-editor patch helpers.
 *
 * Part of WP2AI_REST_API (includes/class-wp2ai-rest-api.php), which holds
 * the constants and the state this code uses.
 */

if (! defined('ABSPATH')) {
    exit;
}

trait WP2AI_Patch_Module
{
    // ─── Endpoint: patch-content ─────────────────────────────────────────────

    /**
     * Applies location-aware content patches to a post without touching the live post.
     *
     * Each patch targets a specific element via its location descriptor (block_id for
     * Gutenberg, widget_id for Elementor, element_id for Bricks, anchor for Classic).
     * The patched content is returned so the caller can pass it to create-revision.
     *
     * Includes drift detection: if the post was modified after the analysis timestamp,
     * returns content_changed so the MCP can trigger a fresh analysis before applying.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function handle_patch_content($request)
    {
        $post_id = (int) $request->get_param('post_id');
        $post    = get_post($post_id);

        if (!$post) {
            return $this->error_response('post_not_found', "Post {$post_id} not found.", 404);
        }

        $body               = $request->get_json_params() ?? array();
        $patches            = isset($body['patches']) && is_array($body['patches']) ? $body['patches'] : array();
        $analysis_timestamp = isset($body['analysis_timestamp']) ? (string) $body['analysis_timestamp'] : '';

        if (empty($patches)) {
            return $this->error_response('no_patches', 'No patches provided.', 400);
        }

        // Drift detection: if the post was modified after analysis, the location map
        // may be stale. Signal the MCP to trigger a fresh analysis before applying.
        if (!empty($analysis_timestamp)) {
            $analysis_ts  = strtotime($analysis_timestamp);
            $post_modified = strtotime($post->post_modified_gmt . ' UTC');
            if ($analysis_ts !== false && $post_modified > $analysis_ts) {
                return new WP_REST_Response(array(
                    'success'          => false,
                    'error'            => 'content_changed',
                    'code'             => 'content_changed',
                    'message'          => 'Post was modified after the last analysis; patches apply to the content of a new analysis.',
                    'post_modified_at' => gmdate('c', $post_modified),
                ), 409);
            }
        }

        $editor_type    = $this->detect_builder($post_id, $post->post_content);
        $patched_content = null; // for Gutenberg / Classic
        $patched_el      = null; // for Elementor
        $patched_bricks  = null; // for Bricks
        $applied         = array();
        $failed          = array();

        // Load raw builder data once
        $elementor_data = ($editor_type === 'elementor')
            ? $this->get_elementor_json($post_id)
            : null;
        // Bricks stores a PHP array, not JSON — see get_bricks_elements().
        $bricks_array = ($editor_type === 'bricks')
            ? $this->get_bricks_elements($post_id, 'content')
            : null;
        $post_content = $post->post_content;

        foreach ($patches as $patch) {
            // delete:true allows omitting new_content — the section is removed instead of replaced.
            $delete = !empty($patch['delete']) && $patch['delete'] === true;

            if (!isset($patch['location']) || (!isset($patch['new_content']) && !$delete)) {
                $failed[] = array('patch' => $patch, 'code' => 'missing_patch_fields', 'reason' => 'missing location or new_content (delete:true removes a section)');
                continue;
            }

            $location    = $patch['location'];
            // Do NOT run wp_kses_post() here — it rewrites HTML comments, which
            // destroys Gutenberg block comments (<!-- wp:* -->) embedded in
            // new_content, and kses is bypassed anyway when creating the revision
            // (kses_remove_filters() below). The targeted sanitize_written_markup()
            // runs instead: it removes script-capable markup and leaves comments
            // and block delimiters untouched.
            $new_content = $delete ? '' : $this->sanitize_written_markup((string) ($patch['new_content'] ?? ''));
            $type        = isset($location['type']) ? (string) $location['type'] : '';

            // 'anchor' and 'structural' patches rewrite post_content. Only the
            // block editor and the classic editor render post_content; Elementor
            // and Bricks render their own builder data, so on those pages such a
            // patch used to "succeed" while the visitor saw no change. Refused
            // explicitly instead, on the editor detected server-side — never on
            // the editor_type a location claims.
            if (($type === 'anchor' || $type === 'structural')
                && !in_array($editor_type, array('gutenberg', 'classic'), true)) {
                $failed[] = array(
                    'location' => $location,
                    'code'     => 'unsupported_editor',
                    'reason'   => "'{$type}' patches edit post_content, which this page does not render: it is built with '{$editor_type}'. "
                                . 'Patches on builder elements apply here (element_id for Bricks, widget_id for Elementor).',
                );
                continue;
            }

            // Content rendered on this page but stored in another post (an
            // Elementor library / component post, a Bricks template post): the
            // location map says so with source_post_id. Patching it would mean
            // editing a document shared by other pages, so it is never done
            // silently from here — the caller is told which post to target.
            if (isset($location['source_post_id']) && (int) $location['source_post_id'] !== $post_id) {
                $failed[] = array(
                    'location' => $location,
                    'code'     => 'stored_in_other_post',
                    'reason'   => "This content is stored in post {$location['source_post_id']} (a template, global widget or component shared by other pages), "
                                . "not in post {$post_id}. A patch on post {$location['source_post_id']} edits it, and the change applies everywhere it is used.",
                );
                continue;
            }
            if ($type === 'bricks_component') {
                $failed[] = array(
                    'location' => $location,
                    'code'     => 'stored_in_component',
                    'reason'   => 'This content belongs to a Bricks component, stored in the site-wide components list rather than in a post: it is editable in the Bricks builder only.',
                );
                continue;
            }

            switch ($type) {

                case 'field':
                    // Field patches are not handled here — they go through proposed_fields
                    // directly in submit_for_review / create-revision.
                    $failed[] = array('location' => $location, 'code' => 'field_patch_not_supported', 'reason' => 'field patches use proposed_fields, not patch-content');
                    break;

                case 'block_id':
                    // Gutenberg: replace the content of a specific block by its ID
                    $block_id = isset($location['block_id']) ? (string) $location['block_id'] : '';
                    if (empty($block_id)) {
                        $failed[] = array('location' => $location, 'code' => 'missing_block_id', 'reason' => 'block_id missing');
                        break;
                    }
                    $result = $this->patch_gutenberg_block($post_content, $block_id, $new_content);
                    if ($result['success']) {
                        $post_content    = $result['content'];
                        $patched_content = $post_content;
                        $applied[]       = array('type' => 'block_id', 'block_id' => $block_id);
                    } elseif (!empty($result['code'])) {
                        $failed[] = array('location' => $location, 'code' => $result['code'], 'reason' => $result['reason']);
                    } else {
                        $failed[] = array('location' => $location, 'code' => isset($result['code']) ? $result['code'] : 'patch_failed', 'reason' => $result['reason']);
                    }
                    break;

                case 'widget_id':
                    // Elementor: replace a widget's content field by widget_id
                    $widget_id = isset($location['widget_id']) ? (string) $location['widget_id'] : '';
                    $field     = isset($location['field'])     ? (string) $location['field']     : 'editor';
                    if (empty($widget_id) || empty($elementor_data)) {
                        $failed[] = array('location' => $location, 'code' => 'missing_widget_id', 'reason' => 'widget_id missing or not an Elementor post');
                        break;
                    }
                    $el_array = json_decode($elementor_data, true);
                    if (!is_array($el_array)) {
                        $failed[] = array('location' => $location, 'code' => 'elementor_data_unreadable', 'reason' => 'invalid Elementor JSON');
                        break;
                    }
                    // V4 atomic widget: the typed prop Elementor validated replaces
                    // the raw value; an unmapped widget or field is refused.
                    $write_value = $new_content;
                    $atomic      = $this->el_atomic_prepare_write(
                        $el_array,
                        $widget_id,
                        isset($location['field']) ? (string) $location['field'] : null,
                        $new_content
                    );
                    if ($atomic !== null) {
                        if (isset($atomic['error'])) {
                            $failed[] = array('location' => $location, 'code' => 'unsupported_widget', 'reason' => $atomic['error']);
                            break;
                        }
                        $field       = $atomic['field'];
                        $write_value = $atomic['prop'];
                    }
                    $patched = $this->patch_elementor_widget($el_array, $widget_id, $field, $write_value);
                    if ($patched !== null) {
                        $el_array       = $patched;
                        // JSON_UNESCAPED_UNICODE keeps é/è/ê literal instead of \uXXXX,
                        // whose backslash would be stripped by the wp_unslash() that
                        // update_metadata() applies internally when this value is stored
                        // on the revision below. Same convention as handle_post_blocks.
                        $encoded        = wp_json_encode($el_array, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                        if ($encoded === false) {
                            $failed[] = array('location' => $location, 'code' => 'elementor_encode_failed', 'reason' => 'failed to re-encode Elementor JSON');
                            break;
                        }
                        $elementor_data = $encoded;
                        $patched_el     = $elementor_data;
                        $applied[]      = array('type' => 'widget_id', 'widget_id' => $widget_id, 'field' => $field);
                    } else {
                        $failed[] = array('location' => $location, 'code' => 'widget_not_found', 'reason' => "widget_id {$widget_id} not found");
                    }
                    break;

                case 'element_id':
                    // Bricks: replace an element's content field by element_id
                    $element_id = isset($location['element_id']) ? (string) $location['element_id'] : '';
                    $field      = isset($location['field'])      ? (string) $location['field']      : 'content';
                    if (empty($element_id) || empty($bricks_array)) {
                        $failed[] = array('location' => $location, 'code' => 'missing_element_id', 'reason' => 'element_id missing or not a Bricks post');
                        break;
                    }
                    $patched = $this->patch_bricks_element($bricks_array, $element_id, $field, $new_content);
                    if ($patched !== null) {
                        // Kept as the array Bricks stores; encoded only for the
                        // HTTP response below.
                        $bricks_array   = $patched;
                        $patched_bricks = $bricks_array;
                        $applied[]      = array('type' => 'element_id', 'element_id' => $element_id, 'field' => $field);
                    } else {
                        $failed[] = array('location' => $location, 'code' => 'element_not_found', 'reason' => "element_id {$element_id} not found");
                    }
                    break;

                case 'anchor':
                    // Inserts new content before the block holding the anchor, or
                    // with delete:true removes the section the anchor heading opens.
                    // Both work on the parsed block list (content_units()) and write
                    // it back with serialize_blocks(); an anchor found in no block,
                    // or in several, is refused with a code, never applied elsewhere.
                    $anchor = isset($location['anchor']) ? (string) $location['anchor'] : '';
                    if (empty($anchor)) {
                        $failed[] = array('location' => $location, 'code' => 'missing_anchor', 'reason' => 'anchor missing');
                        break;
                    }
                    $result = $delete
                        ? $this->delete_section_by_anchor($post_content, $anchor)
                        : $this->insert_before_anchor($post_content, $anchor, $new_content);
                    if ($result['success']) {
                        $post_content    = $result['content'];
                        $patched_content = $post_content;
                        $applied[]       = array(
                            'type'            => 'anchor',
                            'anchor'          => substr($anchor, 0, 60),
                            'action'          => $delete ? 'deleted' : 'patched',
                            'deleted_content' => $delete ? ($result['deleted_content'] ?? null) : null,
                        );
                    } else {
                        $failed[] = array('location' => $location, 'code' => $result['code'], 'reason' => $result['reason']);
                    }
                    break;

                case 'structural':
                    // Structural hints, on the parsed block list like anchors:
                    //   conclusion: replaces the section of the last heading holding a
                    //     conclusion keyword, or appends when there is none;
                    //   conclusion with delete:true: removes the orphan conclusion
                    //     section right before the keyword-bearing one;
                    //   intro: prepends.
                    $hint = isset($location['hint']) ? (string) $location['hint'] : '';
                    if ($hint === 'conclusion') {
                        $result = $delete
                            ? $this->delete_orphan_conclusion($post_content)
                            : $this->replace_conclusion($post_content, $new_content);
                    } elseif ($hint === 'intro') {
                        $result = $delete
                            ? array('success' => false, 'code' => 'intro_delete_not_supported', 'reason' => 'intro deletion via structural hint not yet supported')
                            : $this->prepend_intro($post_content, $new_content);
                    } else {
                        $result = array('success' => false, 'code' => 'unknown_structural_hint', 'reason' => 'unknown structural hint');
                    }
                    if ($result['success']) {
                        $post_content    = $result['content'];
                        $patched_content = $post_content;
                        $entry           = array('type' => 'structural', 'hint' => $hint, 'action' => $result['action']);
                        if (array_key_exists('deleted_content', $result)) {
                            $entry['deleted_content'] = $result['deleted_content'];
                        }
                        $applied[] = $entry;
                    } else {
                        $failed[] = array('location' => $location, 'code' => $result['code'], 'reason' => $result['reason']);
                    }
                    break;

                default:
                    $failed[] = array('location' => $location, 'code' => 'unknown_location_type', 'reason' => "unknown location type: {$type}");
                    break;
            }
        }

        $response = array(
            'success'      => count($applied) > 0,
            'applied'      => $applied,
            'failed'       => $failed,
            'code'         => empty($failed) ? null : 'patches_failed',
            'editor_type'  => $editor_type,
        );

        // ── create_revision: true — unified path (Option B2) ─────────────────
        // When create_revision is requested, apply the patches and create the WP
        // revision entirely in PHP without transiting the serialized Gutenberg HTML
        // through HTTP JSON. This eliminates the double-encoding bug (P1a) where
        // JSON attrs containing HTML (e.g. RankMath FAQ content:"<p>...</p>") were
        // corrupted by passing through WordPress REST API JSON encoding + MCP
        // JSON.stringify + wp_kses_post on re-entry, producing literal \< artefacts
        // stored in the block comment and rendered as-is by dynamic blocks.
        //
        // kses_remove_filters() is safe here because:
        //   1. Each patch's new_content was already cleaned by sanitize_written_markup() above.
        //   2. The endpoint is authenticated via connector_secret.
        //   3. A revision is not published until explicitly validated by the user.
        // This mirrors how the WordPress Block Editor REST API handles trusted content.
        if (!empty($body['create_revision']) && $body['create_revision'] === true
            && count($applied) > 0) {

            // Normalize Gutenberg block separators in the patched content.
            // The PHP block parser accepts minified content (no newlines between blocks),
            // but the Gutenberg JavaScript editor requires \n\n between top-level blocks
            // to correctly tokenize and render them in the visual editor.
            // Without this, patched sections are silently swallowed by the JS parser
            // and don't appear in the Gutenberg block editor (even though the front-end
            // renders correctly via PHP).
            if ($patched_content !== null) {
                // Insert \n\n between adjacent block boundaries: --><!-- becomes -->\n\n<!--
                $patched_content = preg_replace('/-->(\s*)<!--/', "-->\n\n<!--", $patched_content);
            }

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

            // Apply patched fields directly — no JSON re-encoding
            if ($patched_content !== null) {
                $revision_data['post_content'] = $patched_content;
            }

            // Bypass wp_kses_post inside _wp_put_post_revision → wp_insert_post →
            // content_save_pre filter. Running kses on serialized Gutenberg HTML
            // (which embeds JSON attrs with HTML values in block comments) corrupts
            // the JSON structure. Content originates from a trusted AI assistant via an
            // authenticated endpoint (connector_secret). Revisions are not published
            // without explicit user validation.
            // Register at priority 99 — after RankMath (priority 10), before wp_unslash().
            self::$wp2ai_saving = true;
            add_filter( 'wp_insert_post_data', array( 'WP2AI_REST_API', 'fix_block_json_escapes' ), 99 );

            kses_remove_filters();
            $revision_id = _wp_put_post_revision($revision_data);
            kses_init_filters();

            remove_filter( 'wp_insert_post_data', array( 'WP2AI_REST_API', 'fix_block_json_escapes' ), 99 );
            self::$wp2ai_saving = false;

            if (is_wp_error($revision_id) || !$revision_id) {
                $msg = is_wp_error($revision_id) ? $revision_id->get_error_message() : 'Unknown error';
                return $this->error_response('revision_create_failed', "Failed to create revision: {$msg}", 500);
            }

            // Persist builder metas on the revision (Elementor / Bricks previews).
            // _wp_put_post_revision() only captures post_title and post_content —
            // custom metas must be saved manually, same as handle_create_revision().
            //
            // wp_slash() is required on every write below: update_metadata() calls
            // wp_unslash() on the value internally, so an unslashed JSON string loses
            // one backslash level — é becomes literal u00e9 (méthode → mu00e9thode)
            // and an escaped \" becomes a bare " that breaks the JSON structure.
            // Same convention as the handle_post_blocks revision path.
            //
            // Each one that does not land is reported in not_written.
            $not_written = array();
            if ($patched_el !== null) {
                if (json_decode($patched_el) !== null) {
                    $this->put_revision_meta($revision_id, '_elementor_data', $patched_el, $not_written);
                } else {
                    $not_written[] = array('meta' => '_elementor_data', 'code' => 'elementor_data_invalid');
                }
            } else {
                $current_el = get_post_meta($post_id, '_elementor_data', true);
                if (!empty($current_el)) {
                    $this->put_revision_meta($revision_id, '_elementor_data', $current_el, $not_written);
                }
            }

            if ($patched_bricks !== null) {
                // Stored as the array Bricks reads. A refused or altered write
                // leaves a revision without the edit: drop it and say so.
                $outcome = $this->put_bricks_elements($revision_id, $patched_bricks, 'content');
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

            // Record which fields changed so handle_apply_revision() can apply a
            // targeted wp_update_post() instead of restoring all fields at once
            // (prevents multiple corrections on the same post from stomping each other).
            $changed_keys = array();
            if ($patched_content !== null) $changed_keys[] = 'content';
            if ($patched_el      !== null) $changed_keys[] = 'elementor_data';
            if ($patched_bricks  !== null) $changed_keys[] = 'bricks_data';
            if (!empty($changed_keys)) {
                $fields_raw = implode(',', $changed_keys);
                $this->note_revision_meta(update_metadata('post', $revision_id, '_wp2ai_fields_changed', $fields_raw), $revision_id, '_wp2ai_fields_changed', wp_unslash($fields_raw), $not_written);
            }

            // Fingerprint the live state the patches were computed against. The live
            // post is untouched in this branch, so it still holds the base state.
            // handle_apply_revision() compares it before writing.
            if (!$this->store_revision_base_fingerprint($revision_id, $post_id, $changed_keys)) {
                $not_written[] = array('meta' => '_wp2ai_base_fingerprint', 'code' => 'revision_meta_not_written');
            }

            $response['wp_revision_id'] = (int) $revision_id;
            // fields_changed — see handle_create_revision(): the exact set persisted
            // in _wp2ai_fields_changed and replayed on apply.
            $response['fields_changed'] = $changed_keys;
            // The revision exists but lacks what its preview or apply reads.
            if (!empty($not_written)) {
                $response['success']     = false;
                $response['code']        = 'revision_incomplete';
                $response['not_written'] = $not_written;
            }

            // ── projected_metrics — content quality signals for MCP rules_check ──
            // Computed from the patched Gutenberg HTML (post_content) so the MCP
            // can evaluate content_rules against the projected state without any
            // additional round-trip. Only available when patched_content is present
            // (i.e. the patch touched post_content, not only builder meta).
            if ($patched_content !== null) {
                $plain_text   = wp_strip_all_tags($patched_content);
                $words        = preg_split('/\s+/u', trim($plain_text), -1, PREG_SPLIT_NO_EMPTY);
                $word_count   = count($words);
                $char_count   = mb_strlen($plain_text);
                $h1_count     = preg_match_all('/<h1[\s>]/i', $patched_content);
                $section_count = preg_match_all('/<h[2-4][\s>]/i', $patched_content);
                $placeholder_patterns = array('lorem ipsum', 'votre texte', '[content]', '[title]', 'insert text', 'text here', 'title here');
                $lower_text   = $this->text_to_lower($plain_text);
                $has_placeholder = false;
                foreach ($placeholder_patterns as $pattern) {
                    if (strpos($lower_text, $pattern) !== false) {
                        $has_placeholder = true;
                        break;
                    }
                }
                // Intro detection: meaningful text (>= 80 chars) appears before the
                // first heading or within the first 400 chars of the stripped content.
                $first_heading_pos = strpos($patched_content, '<h');
                $intro_zone = $first_heading_pos !== false
                    ? mb_substr($plain_text, 0, min(400, $first_heading_pos))
                    : mb_substr($plain_text, 0, 400);
                $has_intro = mb_strlen(trim($intro_zone)) >= 80;

                $response['projected_metrics'] = array(
                    'word_count'            => $word_count,
                    'char_count'            => $char_count,
                    'h1_count'              => (int) $h1_count,
                    'section_count'         => (int) $section_count,
                    'has_placeholder'       => $has_placeholder,
                    'has_intro'             => $has_intro,
                    'avg_words_per_section' => $section_count > 0 ? (int) round($word_count / $section_count) : $word_count,
                );
            }

            // projected_content_raw — the full patched Gutenberg HTML, included
            // so the MCP can pass it to EF evaluate_content dry_run simulation.
            // Only post_content is exposed here; builder metas stay server-side.
            //
            // When the patch touched builder meta only there is no HTML to send, so
            // the patched tree is projected to the pseudo-HTML the dry_run derives
            // its structural verdicts from — see build_builder_projected_html().
            if ($patched_content !== null) {
                $response['projected_content_raw'] = $patched_content;
            } elseif ($patched_el !== null || $patched_bricks !== null) {
                $builder_editor = ($patched_el !== null) ? 'elementor' : 'bricks';
                $builder_data   = ($patched_el !== null) ? json_decode($patched_el, true) : $patched_bricks;
                $projected_html = $this->build_builder_projected_html($builder_data, $builder_editor, $post_id);

                if ($projected_html !== null) {
                    $response['projected_content_raw'] = $projected_html;
                }
            }

            $response = $this->with_removed_elements($response);
            return new WP_REST_Response($response, 200);
        }

        // ── Default path: return patched data for the caller (create_revision not requested) ──
        // Kept for backward compatibility with any direct callers that still rely on
        // the two-step patch → create-revision flow (e.g. manual testing, future tools).
        if ($patched_content !== null) {
            $response['post_content'] = $patched_content;
        }
        if ($patched_el !== null) {
            $response['elementor_data'] = $patched_el;
        }
        if ($patched_bricks !== null) {
            // JSON on the wire, as before: create-revision decodes it back into
            // the array Bricks stores.
            $bricks_json = wp_json_encode($patched_bricks, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($bricks_json !== false) {
                $response['bricks_data'] = $bricks_json;
            }
        }

        $response = $this->with_removed_elements($response);
        return new WP_REST_Response($response, 200);
    }


    // ─── Conclusion section helpers ────────────────────────────────────────────

    /**
     * Returns the shared conclusion keywords list (FR + EN).
     * Must be kept in sync with the conclusionKw array in the evaluate_content EF.
     * Google expects a H2 with one of these terms for proper conclusion recognition.
     *
     * @return string[]
     */
    private function get_conclusion_keywords() {
        return array(
            // FR
            'conclusion', 'en conclusion', 'pour conclure', 'en résumé', 'en bref',
            'pour résumer', 'en somme', 'pour finir', 'pour terminer', 'bilan',
            'récapitulatif', 'les points clés', 'points clés', "l'essentiel",
            'en définitive', 'au final', "ce qu'il faut retenir", 'à retenir',
            'notre avis', 'notre verdict', 'pour aller plus loin',
            'prochaine étape', 'prochaines étapes', "passez à l'action",
            'discutons', 'parlons de votre', 'contactez', 'demandez votre', 'et maintenant',
            // EN
            'in conclusion', 'to summarize', 'to sum up', 'final thoughts', 'next steps',
            'in summary', 'in short', 'our verdict', 'our take', 'key takeaways',
            'bottom line', 'wrapping up', 'get in touch', 'contact us', 'get started', 'learn more',
        );
    }

    // ─── patch-content: anchor and structural patches on the block list ─────

    /**
     * post_content as the list of top-level blocks anchor and structural
     * patches edit: what parse_blocks() returns, with each run of classic HTML
     * (a block with no name: the whole post on the classic editor, a Classic
     * block in the block editor) split into its headings and paragraphs, as
     * GET /blocks enumerates them (enumerate_classic_blocks()), and the HTML
     * between them. serialize_blocks() gives the same content back, byte for
     * byte, so only the blocks a patch touches change.
     *
     * @param string $post_content post_content.
     * @return array[] Blocks.
     */
    private function content_units($post_content)
    {
        $units = array();
        foreach (parse_blocks((string) $post_content) as $block) {
            if (null !== $block['blockName']) {
                $units[] = $block;
                continue;
            }
            $html = (string) $block['innerHTML'];
            $at   = 0;
            if (preg_match_all('/<h([1-6])[^>]*>.*?<\/h\1>|<p[^>]*>.*?<\/p>/is', $html, $m, PREG_OFFSET_CAPTURE)) {
                foreach ($m[0] as $match) {
                    if ($match[1] > $at) {
                        $units[] = $this->html_unit(substr($html, $at, $match[1] - $at));
                    }
                    $units[] = $this->html_unit($match[0]);
                    $at      = $match[1] + strlen($match[0]);
                }
            }
            if ($at < strlen($html)) {
                $units[] = $this->html_unit(substr($html, $at));
            }
        }
        return $units;
    }

    /**
     * A block with no name holding raw HTML: serialize_block() returns the
     * HTML as is, with no block comment.
     *
     * @param string $html HTML.
     * @return array Block.
     */
    private function html_unit($html)
    {
        return array('blockName' => null, 'attrs' => array(), 'innerBlocks' => array(), 'innerHTML' => (string) $html, 'innerContent' => array((string) $html));
    }

    /**
     * Whether a unit is only the whitespace between two blocks.
     *
     * @param array $unit Block.
     * @return bool
     */
    private function unit_is_blank($unit)
    {
        return null === $unit['blockName'] && '' === trim((string) $unit['innerHTML']);
    }

    /**
     * A unit's text, as anchors are compared: entities decoded, tags and
     * block comments removed, whitespace collapsed, lower case.
     *
     * @param array $unit Block.
     * @return string
     */
    private function unit_text($unit)
    {
        return $this->text_to_lower($this->normalize_for_matching(serialize_block($unit)), 'UTF-8');
    }

    /**
     * Lower case, as mb_strtolower() gives it.
     *
     * mb_strtolower() whenever PHP has mbstring, called exactly as before —
     * with the encoding when one is given, without it otherwise — so the
     * result is byte for byte what it was. Without mbstring, a PHP setting
     * some hosts leave unchecked and on which WordPress runs normally,
     * mb_strtolower() does not exist and WordPress does not polyfill it:
     * every patch-content was a fatal error. The text is then lowered without
     * depending on the locale: ASCII, Latin-1, Latin Extended-A, Greek and
     * Cyrillic capitals, the scripts site content is written in; any other
     * character is kept as it is.
     *
     * @param string      $text     Text.
     * @param string|null $encoding Encoding passed to mb_strtolower(), if any.
     * @return string
     */
    private function text_to_lower($text, $encoding = null)
    {
        $text = (string) $text;
        if (function_exists('mb_strtolower')) {
            return null === $encoding ? mb_strtolower($text) : mb_strtolower($text, $encoding);
        }

        // ASCII first, independently of setlocale() (strtolower() follows it
        // before PHP 8.2 and can break UTF-8 bytes under a single-byte locale).
        $text = strtr($text, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');

        // Every capital handled below is a two-byte UTF-8 sequence.
        $lowered = preg_replace_callback('/[\x{00C0}-\x{042F}]/u', function ($m) {
            $cp = ((ord($m[0][0]) & 0x1F) << 6) | (ord($m[0][1]) & 0x3F);
            if (($cp >= 0xC0 && $cp <= 0xDE && 0xD7 !== $cp)          // À-Þ, × excepted
                || ($cp >= 0x391 && $cp <= 0x3A9 && 0x3A2 !== $cp)    // Α-Ω
                || ($cp >= 0x410 && $cp <= 0x42F)) {                  // А-Я
                $cp += 0x20;
            } elseif ($cp >= 0x400 && $cp <= 0x40F) {                 // Ѐ-Џ
                $cp += 0x50;
            } elseif (0x130 === $cp) {                                // İ
                $cp = 0x69;
            } elseif (0x178 === $cp) {                                // Ÿ
                $cp = 0xFF;
            } elseif (($cp >= 0x100 && $cp <= 0x137) || ($cp >= 0x14A && $cp <= 0x177)) {
                $cp += (0 === $cp % 2) ? 1 : 0;                       // Ā-ķ, Ŋ-ŷ: capital even
            } elseif (($cp >= 0x139 && $cp <= 0x148) || ($cp >= 0x179 && $cp <= 0x17E)) {
                $cp += (1 === $cp % 2) ? 1 : 0;                       // Ĺ-ň, Ź-ž: capital odd
            } elseif (0x386 === $cp) {                                // Ά
                $cp = 0x3AC;
            } elseif ($cp >= 0x388 && $cp <= 0x38A) {                 // Έ-Ί
                $cp += 0x25;
            } elseif (0x38C === $cp) {                                // Ό
                $cp = 0x3CC;
            } elseif (0x38E === $cp || 0x38F === $cp) {               // Ύ, Ώ
                $cp += 0x3F;
            }
            return $cp < 0x80 ? chr($cp) : chr(0xC0 | ($cp >> 6)) . chr(0x80 | ($cp & 0x3F));
        }, $text);

        // Not valid UTF-8: the ASCII lowering is what can be done.
        return is_string($lowered) ? $lowered : $text;
    }

    /**
     * The heading level of a unit: a core/heading block or a classic <hN>,
     * 0 for anything else.
     *
     * @param array $unit Block.
     * @return int
     */
    private function unit_heading_level($unit)
    {
        $html = (string) $unit['innerHTML'];
        if ('core/heading' === $unit['blockName']) {
            if (isset($unit['attrs']['level'])) {
                return (int) $unit['attrs']['level'];
            }
            return preg_match('/<h([1-6])/i', $html, $m) ? (int) $m[1] : 2;
        }
        if (null === $unit['blockName'] && preg_match('/^\s*<h([1-6])[^>]*>.*<\/h\1>\s*$/is', $html, $m)) {
            return (int) $m[1];
        }
        return 0;
    }

    /**
     * The one unit holding the anchor's text. A unit whose whole text is the
     * anchor's wins over units that only contain it; otherwise the anchor
     * must be in exactly one unit. Never a guess: no unit, or several, is a
     * refusal with a code.
     *
     * @param array[] $units      content_units().
     * @param string  $anchor     Anchor HTML or text.
     * @param int     $min_length Shortest anchor text accepted.
     * @return array ['index' => int] or ['code' => string, 'reason' => string].
     */
    private function find_anchor_unit(array $units, $anchor, $min_length)
    {
        $needle = $this->text_to_lower($this->normalize_for_matching((string) $anchor), 'UTF-8');
        if (mb_strlen($needle, 'UTF-8') < $min_length) {
            return array('code' => 'anchor_too_short', 'reason' => 'anchor text too short — ambiguity risk');
        }
        $exact    = array();
        $contains = array();
        foreach ($units as $i => $unit) {
            if ($this->unit_is_blank($unit)) {
                continue;
            }
            $text = $this->unit_text($unit);
            if ($text === $needle) {
                $exact[] = $i;
            }
            if (false !== strpos($text, $needle)) {
                $contains[] = $i;
            }
        }
        $found = 1 === count($exact) ? $exact : $contains;
        if (empty($found)) {
            return array('code' => 'anchor_not_found', 'reason' => 'anchor not found in post_content');
        }
        if (count($found) > 1) {
            return array('code' => 'anchor_ambiguous', 'reason' => 'anchor appears in ' . count($found) . ' blocks — ambiguous; a more specific anchor matches once');
        }
        return array('index' => $found[0]);
    }

    /**
     * Index of the unit after the section a heading opens: the next heading
     * of the same or a higher level, or the end of the content.
     *
     * @param array[] $units content_units().
     * @param int     $index Index of the heading.
     * @return int
     */
    private function section_end(array $units, $index)
    {
        $level = $this->unit_heading_level($units[$index]);
        $count = count($units);
        for ($i = $index + 1; $i < $count; $i++) {
            $l = $this->unit_heading_level($units[$i]);
            if ($l > 0 && $l <= $level) {
                return $i;
            }
        }
        return $count;
    }

    /**
     * Index a section's removal starts at: its heading, or the spacer block
     * right before it, so no empty gap is left where the section was.
     *
     * @param array[] $units content_units().
     * @param int     $index Index of the heading.
     * @return int
     */
    private function section_start_with_spacer(array $units, $index)
    {
        for ($i = $index - 1; $i >= 0; $i--) {
            if ($this->unit_is_blank($units[$i])) {
                continue;
            }
            return 'core/spacer' === $units[$i]['blockName'] ? $i : $index;
        }
        return $index;
    }

    /**
     * new_content as blocks to put in the list, followed by a blank line.
     *
     * @param string $new_content HTML or serialized blocks.
     * @return array[]
     */
    private function new_content_units($new_content)
    {
        $units   = parse_blocks((string) $new_content);
        $units[] = $this->html_unit("\n\n");
        return $units;
    }

    /**
     * Index of the last heading whose text holds a conclusion keyword
     * (get_conclusion_keywords()), or null.
     *
     * @param array[] $units content_units().
     * @return int|null
     */
    private function conclusion_heading_index(array $units)
    {
        $keywords = $this->get_conclusion_keywords();
        for ($i = count($units) - 1; $i >= 0; $i--) {
            if (0 === $this->unit_heading_level($units[$i])) {
                continue;
            }
            $text = $this->unit_text($units[$i]);
            foreach ($keywords as $kw) {
                if (false !== strpos($text, $this->text_to_lower($kw, 'UTF-8'))) {
                    return $i;
                }
            }
        }
        return null;
    }

    /**
     * Anchor patch: inserts new_content before the block holding the anchor.
     * The anchor is a reference point; it and everything after it are kept.
     *
     * @param string $post_content post_content.
     * @param string $anchor       Anchor HTML or text.
     * @param string $new_content  HTML to insert.
     * @return array ['success', 'content'] or ['success' => false, 'code', 'reason'].
     */
    private function insert_before_anchor($post_content, $anchor, $new_content)
    {
        $units = $this->content_units($post_content);
        $found = $this->find_anchor_unit($units, $anchor, 5);
        if (isset($found['code'])) {
            return array('success' => false, 'code' => $found['code'], 'reason' => $found['reason']);
        }
        array_splice($units, $found['index'], 0, $this->new_content_units($new_content));
        return array('success' => true, 'content' => serialize_blocks($units));
    }

    /**
     * Anchor patch with delete:true: removes the section the anchor heading
     * opens — the heading and what follows it up to the next heading of the
     * same or a higher level — and the spacer block right before it.
     *
     * @param string $post_content post_content.
     * @param string $anchor       The section's heading, HTML or text.
     * @return array ['success', 'content', 'deleted_content'] or ['success' => false, 'code', 'reason'].
     */
    private function delete_section_by_anchor($post_content, $anchor)
    {
        $units = $this->content_units($post_content);
        $found = $this->find_anchor_unit($units, $anchor, 3);
        if (isset($found['code'])) {
            return array('success' => false, 'code' => $found['code'], 'reason' => $found['reason'], 'deleted_content' => null);
        }
        $index = $found['index'];
        if (0 === $this->unit_heading_level($units[$index])) {
            return array('success' => false, 'code' => 'heading_bounds_not_found', 'reason' => 'the anchor is not a heading: there is no section to delete', 'deleted_content' => null);
        }
        $end     = $this->section_end($units, $index);
        $deleted = $this->normalize_for_matching(serialize_blocks(array_slice($units, $index, $end - $index)));
        $from    = $this->section_start_with_spacer($units, $index);
        array_splice($units, $from, $end - $from);
        return array('success' => true, 'content' => serialize_blocks($units), 'deleted_content' => $deleted);
    }

    /**
     * Structural conclusion patch: replaces the section of the last heading
     * holding a conclusion keyword, or appends new_content when there is none.
     *
     * @param string $post_content post_content.
     * @param string $new_content  The conclusion, heading included.
     * @return array ['success', 'content', 'action' => 'replaced'|'appended'].
     */
    private function replace_conclusion($post_content, $new_content)
    {
        $units = $this->content_units($post_content);
        $index = $this->conclusion_heading_index($units);
        if (null === $index) {
            if (!empty($units) && !$this->unit_is_blank($units[count($units) - 1])) {
                $units[] = $this->html_unit("\n\n");
            }
            $units = array_merge($units, parse_blocks((string) $new_content));
            return array('success' => true, 'content' => serialize_blocks($units), 'action' => 'appended');
        }
        $end = $this->section_end($units, $index);
        array_splice($units, $index, $end - $index, $this->new_content_units($new_content));
        return array('success' => true, 'content' => serialize_blocks($units), 'action' => 'replaced');
    }

    /**
     * Structural conclusion patch with delete:true: removes the orphan
     * conclusion, the heading section right before the last keyword-bearing
     * conclusion when its own heading holds no conclusion keyword (one added
     * without the SEO keyword). The proper conclusion and the spacer before
     * it are kept; the orphan's heading, its content and the spacer before it
     * go.
     *
     * @param string $post_content post_content.
     * @return array ['success', 'content', 'action', 'deleted_content'] or ['success' => false, 'code', 'reason'].
     */
    private function delete_orphan_conclusion($post_content)
    {
        $units      = $this->content_units($post_content);
        $conclusion = $this->conclusion_heading_index($units);
        $orphan     = null;
        if (null !== $conclusion) {
            // The section before it at its level: a sub-heading of that
            // section belongs to it, it does not start it.
            $level = $this->unit_heading_level($units[$conclusion]);
            for ($i = $conclusion - 1; $i >= 0; $i--) {
                $l = $this->unit_heading_level($units[$i]);
                if ($l > 0 && $l <= $level) {
                    $orphan = $i;
                    break;
                }
            }
        }
        if (null === $orphan || null !== $this->conclusion_heading_index(array($units[$orphan]))) {
            return array('success' => false, 'code' => 'no_orphan_conclusion', 'reason' => 'no orphan conclusion section found (post may only have the proper keyword-bearing section)');
        }
        // The spacer right before the proper conclusion stays: the removal
        // ends at the first spacer of the run of spacers and blank lines
        // before it.
        $end = $conclusion;
        for ($i = $conclusion - 1; $i > $orphan && ($this->unit_is_blank($units[$i]) || 'core/spacer' === $units[$i]['blockName']); $i--) {
            if ('core/spacer' === $units[$i]['blockName']) {
                $end = $i;
            }
        }
        $deleted = $this->normalize_for_matching(serialize_blocks(array_slice($units, $orphan, $end - $orphan)));
        if (mb_strlen($deleted, 'UTF-8') > 300) {
            $deleted = mb_substr($deleted, 0, 300, 'UTF-8') . '...';
        }
        $from = $this->section_start_with_spacer($units, $orphan);
        array_splice($units, $from, $end - $from);
        return array('success' => true, 'content' => serialize_blocks($units), 'action' => 'deleted_orphan', 'deleted_content' => $deleted);
    }

    /**
     * Structural intro patch: puts new_content before the first block.
     *
     * @param string $post_content post_content.
     * @param string $new_content  The intro.
     * @return array ['success', 'content', 'action' => 'prepended'].
     */
    private function prepend_intro($post_content, $new_content)
    {
        $units = array_merge($this->new_content_units($new_content), $this->content_units($post_content));
        return array('success' => true, 'content' => serialize_blocks($units), 'action' => 'prepended');
    }

    // ─── Location map builders ────────────────────────────────────────────────

    /**
     * Builds the location_map for a post — maps normalized text content to source references.
     *
     * The map is sent to Supabase at sync time so content_issues can store precise
     * location descriptors without re-scanning raw content at patch application time.
     *
     * Keys:
     *   __field__*     — static field locations (SEO title, SEO description, post title)
     *   __structural__ — structural positions (intro, conclusion)
     *   <text>         — normalized heading text → block_id / widget_id / anchor
     *
     * @param int    $post_id      WordPress post ID.
     * @param string $post_content post_content field value.
     * @param string $editor_type  Detected editor type.
     * @return array Location map: [text_key => location_object]
     */
    private function build_location_map($post_id, $post_content, $editor_type, $source_json = null)
    {
        // Static locations — always present regardless of editor type
        $map = array(
            '__field__seo_title'       => array('type' => 'field', 'name' => 'seo_title'),
            '__field__seo_description' => array('type' => 'field', 'name' => 'seo_description'),
            '__field__title'           => array('type' => 'field', 'name' => 'title'),
            '__structural__intro'      => array('type' => 'structural', 'hint' => 'intro'),
            '__structural__conclusion' => array('type' => 'structural', 'hint' => 'conclusion'),
        );

        switch ($editor_type) {
            case 'gutenberg':
                $content_map = $this->build_gutenberg_location_map($post_content);
                break;
            case 'elementor':
                // Use pre-resolved source JSON when provided (e.g. Posts Archive template)
                // so that widget_ids in the map point to the correct editable source.
                $json        = ($source_json !== null)
                    ? $source_json
                    : $this->get_elementor_json($post_id);
                $content_map = $this->build_elementor_location_map($json);
                break;
            case 'bricks':
                // Bricks stores a PHP array, not JSON — see get_bricks_elements().
                $content_map = $this->build_bricks_location_map($this->get_bricks_elements($post_id, 'content'));
                break;
            default:
                $content_map = $this->build_classic_location_map($post_content);
                break;
        }

        return array_merge($map, $content_map);
    }

    /**
     * Builds location map for Gutenberg posts.
     *
     * Walks parsed blocks and maps heading/paragraph text to block IDs.
     * Blocks with an explicit anchor attribute get type 'block_id'; others fall back
     * to type 'anchor' using the raw HTML as the lookup key.
     *
     * @param string $post_content Gutenberg post_content with block comment markers.
     * @return array
     */
    private function build_gutenberg_location_map($post_content)
    {
        if (!function_exists('parse_blocks')) {
            return array();
        }

        $blocks = parse_blocks($post_content);
        $map    = array();
        $this->collect_gutenberg_locations($blocks, $map);
        return $map;
    }

    /**
     * Recursively walks ALL Gutenberg blocks (core + custom) and collects
     * text → location entries without a block-type whitelist.
     *
     * Strategy (generic, builder-agnostic):
     *   1. Resolve a stable block ID from known attrs keys (priority order).
     *   2. Map heading text found in innerHTML → block_id or anchor fallback.
     *   3. Map FAQ-style text attrs (question, title, label, heading, name)
     *      found directly in attrs → block_id (covers RankMath, Kadence, etc.).
     *   4. Always recurse into innerBlocks regardless of block type.
     *
     * Known ID attr keys (checked in priority order):
     *   anchor, id, uniqueID, uniqueId, blockID, uid
     *
     * @param array  $blocks Parsed blocks array.
     * @param array &$map    Location map (passed by reference).
     */
    private function collect_gutenberg_locations($blocks, &$map)
    {
        // Stable ID attribute candidates — checked left to right, first non-empty wins.
        $id_attr_keys   = array('anchor', 'id', 'uniqueID', 'uniqueId', 'blockID', 'uid');
        // Text attribute candidates for FAQ/accordion/card-style blocks.
        $text_attr_keys = array('question', 'title', 'label', 'heading', 'name');

        foreach ($blocks as $block) {
            if (empty($block['blockName'])) {
                // Raw HTML / freeform — skip, no stable block reference available.
                continue;
            }

            // ── 1. Always recurse into innerBlocks first (depth-first) ──────
            if (!empty($block['innerBlocks'])) {
                $this->collect_gutenberg_locations($block['innerBlocks'], $map);
            }

            $attrs      = (isset($block['attrs']) && is_array($block['attrs'])) ? $block['attrs'] : array();
            $inner_html = isset($block['innerHTML']) ? (string) $block['innerHTML'] : '';

            // ── 2. Resolve stable block ID from attrs ────────────────────────
            $block_id = '';
            foreach ($id_attr_keys as $key) {
                if (!empty($attrs[$key]) && is_string($attrs[$key])) {
                    $block_id = (string) $attrs[$key];
                    break;
                }
            }

            // ── 3. Map headings found in innerHTML ───────────────────────────
            // Covers core/heading, custom blocks that render headings in their HTML,
            // and any block embedding an H2-H6 (e.g. Stackable, GenerateBlocks).
            if (preg_match_all('/<h([2-6])[^>]*>(.*?)<\/h\1>/is', $inner_html, $headings, PREG_SET_ORDER)) {
                foreach ($headings as $heading_match) {
                    $heading_text = wp_strip_all_tags($heading_match[2]);
                    $text_key     = $this->normalize_location_key($heading_text);
                    if (strlen($text_key) < 5 || isset($map[$text_key])) {
                        continue;
                    }
                    if (!empty($block_id)) {
                        $map[$text_key] = array(
                            'type'        => 'block_id',
                            'block_id'    => $block_id,
                            'editor_type' => 'gutenberg',
                        );
                    } else {
                        // No stable ID — use the raw heading tag as anchor fallback.
                        $map[$text_key] = array(
                            'type'        => 'anchor',
                            'anchor'      => $heading_match[0],
                            'editor_type' => 'gutenberg',
                        );
                    }
                }
            }

            // ── 4. Map text attrs for FAQ / accordion / card-style blocks ────
            // RankMath FAQ (rank-math/faq-item): attrs.question + attrs.id
            // Kadence accordion pane: attrs.title + attrs.uniqueID
            // Stackable accordion: attrs.heading + attrs.uniqueId
            // Ultimate Blocks toggle: attrs.label + attrs.blockID
            if (!empty($block_id)) {
                foreach ($text_attr_keys as $text_key_attr) {
                    if (empty($attrs[$text_key_attr]) || !is_string($attrs[$text_key_attr])) {
                        continue;
                    }
                    $attr_text = wp_strip_all_tags((string) $attrs[$text_key_attr]);
                    $text_key  = $this->normalize_location_key($attr_text);
                    if (strlen($text_key) < 5 || isset($map[$text_key])) {
                        continue;
                    }
                    $map[$text_key] = array(
                        'type'        => 'block_id',
                        'block_id'    => $block_id,
                        'editor_type' => 'gutenberg',
                    );
                    // Only map the first matching text attr per block to avoid duplicates.
                    break;
                }
            }

            // ── 5. Map array-of-items attrs ──────────────────────────────────
            // RankMath FAQ block (rank-math/faq-block) stores all questions in
            // attrs.questions as a flat array rather than innerBlocks. Each item
            // carries its own 'id' (stable block ID) and 'title' (question text).
            // This pattern may also appear in other FAQ/accordion plugins that
            // prefer a single block with all items in attrs over innerBlocks.
            //
            // Supported array attr keys: questions, items, faqs, slides, tabs, panels
            $array_attr_keys = array('questions', 'items', 'faqs', 'slides', 'tabs', 'panels');
            foreach ($array_attr_keys as $arr_key) {
                if (empty($attrs[$arr_key]) || !is_array($attrs[$arr_key])) {
                    continue;
                }
                foreach ($attrs[$arr_key] as $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    // Resolve item-level block ID (RankMath uses 'id', others may use 'uid' etc.)
                    $item_block_id = '';
                    foreach ($id_attr_keys as $id_key) {
                        if (!empty($item[$id_key]) && is_string($item[$id_key])) {
                            $item_block_id = (string) $item[$id_key];
                            break;
                        }
                    }
                    if (empty($item_block_id)) {
                        continue; // No stable ID → skip, cannot safely locate this item
                    }
                    // Resolve item-level display text (RankMath uses 'title', others may use 'question' etc.)
                    $item_text = '';
                    foreach (array_merge($text_attr_keys, array('text', 'label')) as $txt_key) {
                        if (!empty($item[$txt_key]) && is_string($item[$txt_key])) {
                            $item_text = wp_strip_all_tags((string) $item[$txt_key]);
                            break;
                        }
                    }
                    if (empty($item_text)) {
                        continue;
                    }
                    $text_key = $this->normalize_location_key($item_text);
                    if (strlen($text_key) < 5) {
                        continue;
                    }
                    // Override an existing 'anchor' fallback (set by step 3 from innerHTML)
                    // with the stable item-level block_id from attrs. The anchor fallback is
                    // unreliable for array-based blocks because the h3 may not exist as raw
                    // HTML in post_content — it is generated dynamically from attrs.questions.
                    // A stable item_block_id is always preferred.
                    if (isset($map[$text_key]) && $map[$text_key]['type'] !== 'anchor') {
                        continue;
                    }
                    $map[$text_key] = array(
                        'type'        => 'block_id',
                        'block_id'    => $item_block_id,
                        'item_key'    => $arr_key,  // 'questions'|'items'|etc. — used by patch_array_item_in_html
                        'editor_type' => 'gutenberg',
                    );
                }
                break; // Only process the first matching array attr per block
            }
        }
    }

    /**
     * Builds location map for Elementor posts.
     *
     * Walks the widget tree and maps each text-bearing widget's content to its
     * widget_id + field reference. Only widget types carrying editable text are indexed.
     *
     * @param string $json _elementor_data JSON string.
     * @return array
     */
    private function build_elementor_location_map($json)
    {
        $elements = json_decode($json, true);
        if (!is_array($elements)) {
            return array();
        }
        $map = array();
        $this->collect_elementor_locations($elements, $map);
        return $map;
    }

    /**
     * Recursively walks Elementor elements and collects widget text → location entries.
     *
     * Uses the very same el_widget_addressable_fields() as GET /blocks, so a
     * text located here carries exactly the ID and the field path that GET
     * /blocks would have returned for it. The two surfaces cannot drift: a
     * secondary field such as an icon-box description is located under the same
     * composite ID it is edited with.
     *
     * 'widget_id' stays the bare widget ID and 'field' the settings path, which
     * is what patch_elementor_widget() consumes; 'block_id' carries the
     * composite ID for callers that need to line up with GET /blocks.
     *
     * @param array  $elements Elementor elements array.
     * @param array &$map      Location map (passed by reference).
     */
    private function collect_elementor_locations($elements, &$map)
    {
        if (!is_array($elements)) return;

        // Same widgets as GET /blocks, from the shared collector.
        foreach ($this->el_rendered_widgets($elements) as $rendered) {
            $el = $rendered['element'];
            if (empty($el['id']) || empty($el['settings'])) continue;

            $widget_type = isset($el['widgetType']) ? (string) $el['widgetType'] : '';
            $widget_id   = (string) $el['id'];

            // Same rule as the GET /blocks enumeration: 'a-' skipped, V4 atomic
            // widgets expose their primary text field.
            if (strpos($widget_type, 'a-') === 0) continue;

            $entries = (strpos($widget_type, 'e-') === 0)
                ? $this->el_atomic_addressable_fields($widget_id, $widget_type, $el['settings'])
                : $this->el_widget_addressable_fields($widget_id, $widget_type, $el['settings']);

            foreach ($entries as $entry) {
                // A location is keyed by its text: an empty field cannot be one.
                if (empty($entry['value'])) continue;

                $text_key = $this->normalize_location_key($entry['value']);
                if (strlen($text_key) < 5) continue;

                $location = array(
                    'type'        => 'widget_id',
                    'block_id'    => $entry['id'],
                    'widget_id'   => $widget_id,
                    'field'       => $entry['field'],
                    'editor_type' => 'elementor',
                );
                // Stored in a library / component post: patch-content refuses it
                // on this page and names that post instead.
                if ($rendered['source'] !== 'page') {
                    $location['source_post_id'] = (int) $rendered['source_id'];
                }
                $map[$text_key] = $location;
            }
        }
    }

    /**
     * Builds location map for Bricks posts.
     *
     * @param array $elements Stored Bricks element list (get_bricks_elements()).
     * @return array
     */
    private function build_bricks_location_map($elements)
    {
        if (!is_array($elements)) {
            return array();
        }

        // Map of Bricks element names to their primary text field
        $element_fields = $this->bricks_element_text_fields();

        // Same elements as GET /blocks, from the shared collector.
        $map = array();
        foreach ($this->bricks_rendered_elements($elements) as $rendered) {
            $el = $rendered['element'];
            if (!is_array($el) || empty($el['id']) || empty($el['name']) || empty($el['settings'])) continue;

            $type       = (string) $el['name'];
            $element_id = (string) $el['id'];
            $s          = $el['settings'];

            // Hardcoded map first; introspection only for types it does not know.
            // A type that neither resolves stays skipped, exactly as before.
            $field = $this->bricks_field_for_type($element_fields, $type);
            if ($field === null) continue;

            $raw_value = isset($s[$field]) && is_scalar($s[$field]) ? (string) $s[$field] : '';
            if (empty($raw_value)) continue;

            $text_key = $this->normalize_location_key($raw_value);
            if (strlen($text_key) < 5) continue;

            if ($rendered['source'] === 'component') {
                // Stored in the site-wide components list, not in a post: no
                // patch can reach it, and patch-content refuses this type.
                $map[$text_key] = array(
                    'type'         => 'bricks_component',
                    'component_id' => (string) $rendered['source_id'],
                    'element_id'   => $element_id,
                    'field'        => $field,
                    'editor_type'  => 'bricks',
                );
                continue;
            }

            $location = array(
                'type'        => 'element_id',
                'element_id'  => $element_id,
                'field'       => $field,
                'editor_type' => 'bricks',
            );
            // Stored in a template post: patch-content refuses it on this page
            // and names that post instead.
            if ($rendered['source'] === 'template') {
                $location['source_post_id'] = (int) $rendered['source_id'];
            }
            $map[$text_key] = $location;
        }
        return $map;
    }

    /**
     * Builds location map for Classic Editor posts using raw HTML anchors.
     *
     * Extracts heading tags from post_content as anchor references.
     * Raw-to-raw matching at application time ensures no entity/whitespace drift.
     *
     * @param string $post_content Raw post_content HTML.
     * @return array
     */
    private function build_classic_location_map($post_content)
    {
        if (empty($post_content)) return array();

        $map = array();
        // Extract all heading tags as anchors
        if (preg_match_all('/<h[1-6][^>]*>.*?<\/h[1-6]>/is', $post_content, $matches)) {
            foreach ($matches[0] as $heading_html) {
                $text_key = $this->normalize_location_key($heading_html);
                if (strlen($text_key) < 5) continue;
                $map[$text_key] = array(
                    'type'        => 'anchor',
                    'anchor'      => $heading_html,
                    'editor_type' => 'classic',
                );
            }
        }
        return $map;
    }

    /**
     * Normalizes HTML content to a short lowercase text key for location_map indexing.
     *
     * Strips HTML tags, decodes entities, collapses whitespace, lowercases, and
     * truncates to 120 characters. Used as the map key that ties issue section text
     * (from content_clean analysis) to its raw source reference.
     *
     * @param string $html Raw HTML string.
     * @return string Normalized key.
     */
    private function normalize_location_key($html)
    {
        $text = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = wp_strip_all_tags($text);
        $text = (string) preg_replace('/\s+/', ' ', $text);
        $text = strtolower(trim($text));
        return substr($text, 0, 120);
    }

    // ─── Content patch helpers ────────────────────────────────────────────────

    /**
     * Replaces the content of a specific Gutenberg block by its ID attribute.
     *
     * Searches post_content for a block comment that references the given ID in
     * its anchor attribute and replaces the block's innerHTML with the new content.
     *
     * @param string $post_content Current post_content.
     * @param string $block_id     Target block anchor/id attribute value.
     * @param string $new_content  Replacement content: HTML, or block markup (see gb_block_replacement()).
     * @return array ['success' => bool, 'content' => string, 'reason' => string, 'code' => string on a refusal]
     */
    private function patch_gutenberg_block($post_content, $block_id, $new_content)
    {
        if (!function_exists('parse_blocks')) {
            return array('success' => false, 'code' => 'parser_unavailable', 'reason' => 'parse_blocks not available');
        }

        $blocks = parse_blocks($post_content);
        $found  = false;
        $error  = null;
        $this->replace_gutenberg_block($blocks, $block_id, $new_content, $found, $error);

        if ($error !== null) {
            return array('success' => false) + $error;
        }
        if (!$found) {
            return array('success' => false, 'code' => 'block_not_found', 'reason' => "block_id '{$block_id}' not found in post_content");
        }

        // Serialize blocks back to post_content HTML
        $serialized = serialize_blocks($blocks);
        return array('success' => true, 'content' => $serialized);
    }

    /**
     * Recursively searches blocks for the target ID and replaces its innerHTML.
     *
     * Handles two cases:
     *   1. Block-level ID: block['attrs']['anchor'] or block['attrs']['id'] matches block_id
     *      → writes new_content as gb_block_replacement() decides: the whole block
     *        for block markup holding one block, block['innerHTML'] for matching
     *        HTML, or a refusal in $error
     *   2. Array-item ID: block['attrs']['questions'][i]['id'] (or similar) matches block_id
     *      → updates ONLY the item's content field in attrs JSON, with the HTML
     *        gb_item_replacement() gives (block markup holding several blocks is
     *        refused in $error)
     *      → innerHTML is intentionally left untouched: WordPress/RankMath re-serialize it
     *        on the next save_post hook, which is more reliable than manual HTML patching
     *        and avoids artefacts from concurrent wp_update_post calls.
     *      → covers RankMath FAQ (attrs.questions), Kadence accordion (attrs.items), etc.
     *
     * @param array  &$blocks      Blocks array (passed by reference).
     * @param string  $block_id    Target block ID/anchor or item ID.
     * @param string  $new_content Replacement content.
     * @param bool   &$found       Set to true when a match is found.
     * @param array|null &$error   Set to the refusal ['code', 'reason'] when the match
     *                             cannot take new_content; nothing is written then.
     */
    private function replace_gutenberg_block(&$blocks, $block_id, $new_content, &$found, &$error = null)
    {
        // Shared constants for array-item support
        $item_attr_keys  = array('questions', 'items', 'faqs', 'slides', 'tabs', 'panels');
        $item_id_keys    = array('anchor', 'id', 'uniqueID', 'uniqueId', 'blockID', 'uid');
        $item_body_keys  = array('content', 'answer', 'text', 'description');

        foreach ($blocks as &$block) {
            if ($found) break;

            // ── Case 1: block-level ID match ─────────────────────────────────
            $anchor = isset($block['attrs']['anchor']) ? (string) $block['attrs']['anchor'] : '';
            $id     = isset($block['attrs']['id'])     ? (string) $block['attrs']['id']     : '';

            if ($anchor === $block_id || $id === $block_id) {
                $replacement = $this->gb_block_replacement($block, $new_content, $block_id);
                if (isset($replacement['code'])) {
                    $error = $replacement;
                } elseif (isset($replacement['block'])) {
                    $block = $replacement['block'];
                } else {
                    $block['innerHTML'] = $replacement['html'];
                    $block['attrs']     = $replacement['attrs'];
                    // Also update innerContent (first text node carries the HTML in WP parser)
                    if (!empty($block['innerContent'])) {
                        $block['innerContent'][0] = $replacement['html'];
                    }
                }
                $found = true;
                return;
            }

            // ── Case 2: array-item ID match ───────────────────────────────────
            // Update attrs JSON only — do NOT touch innerHTML.
            // Rationale: manually patching the innerHTML of array-based blocks (RankMath
            // FAQ, Kadence accordion, etc.) with regex is fragile and produces artefacts
            // when a concurrent wp_update_post triggers the block's save_post hook, which
            // re-serializes innerHTML from its own attrs. Leaving innerHTML stale is safe
            // because WordPress/the block plugin will regenerate it on next save.
            if (!empty($block['attrs']) && is_array($block['attrs'])) {
                foreach ($item_attr_keys as $arr_key) {
                    if (empty($block['attrs'][$arr_key]) || !is_array($block['attrs'][$arr_key])) {
                        continue;
                    }
                    foreach ($block['attrs'][$arr_key] as $i => $item) {
                        if (!is_array($item)) continue;

                        // Resolve item ID
                        $item_id = '';
                        foreach ($item_id_keys as $k) {
                            if (!empty($item[$k]) && is_string($item[$k])) {
                                $item_id = $item[$k];
                                break;
                            }
                        }
                        if ($item_id !== $block_id) continue;

                        // The item takes HTML: block markup gives its single
                        // block's HTML, several blocks are refused.
                        $item_replacement = $this->gb_item_replacement($new_content, $block_id);
                        if (isset($item_replacement['code'])) {
                            $error = $item_replacement;
                            $found = true;
                            return;
                        }
                        $new_content = $item_replacement['html'];

                        // Normalise new_content format to match sibling items in this array.
                        // If sibling items store plain text (no block-level HTML like <p>/<div>),
                        // strip wrapping block-level tags from new_content before storing it in
                        // attrs. This prevents wp_insert_post from corrupting <p> tags that end
                        // up inside a JSON string: a plugin filter (e.g. RankMath updating its
                        // FAQ schema) re-serialises block attrs using JSON_HEX_TAG (<→\u003c),
                        // then wp_unslash() strips the backslash, leaving the literal text u003c.
                        // Inline formatting (<strong>,<em>,<a>,<code>,<br>,<span>) is preserved.
                        $siblings_use_html = false;
                        foreach ($block['attrs'][$arr_key] as $j => $sibling) {
                            if ($j === $i || !is_array($sibling)) continue;
                            foreach ($item_body_keys as $ck_check) {
                                if (isset($sibling[$ck_check])
                                    && preg_match('/<(p|div|ul|ol|h[1-6])\b/', (string) $sibling[$ck_check])) {
                                    $siblings_use_html = true;
                                    break 2;
                                }
                            }
                        }
                        if (!$siblings_use_html) {
                            $new_content = trim(strip_tags($new_content, '<strong><em><a><code><br><span>'));
                        }

                        // Update attrs JSON: replace the content/answer field
                        $body_updated = false;
                        foreach ($item_body_keys as $ck) {
                            if (array_key_exists($ck, $item)) {
                                $block['attrs'][$arr_key][$i][$ck] = $new_content;
                                $body_updated = true;
                                break;
                            }
                        }
                        if (!$body_updated) {
                            // No known content key — default to 'content'
                            $block['attrs'][$arr_key][$i]['content'] = $new_content;
                        }

                        // ── innerHTML sync (P1b) ─────────────────────────────────────
                        // Keep static innerHTML in sync with attrs to prevent the WordPress
                        // block editor from showing "invalid block" due to attrs/innerHTML
                        // divergence. Locates the item by its heading text in the HTML.
                        // Best-effort: if the title cannot be found, the attrs-only update
                        // is kept (non-destructive fallback, matches previous behaviour).
                        $item_title_keys = array('title', 'question', 'label', 'heading', 'name');
                        $item_title = '';
                        foreach ($item_title_keys as $tk) {
                            if (!empty($item[$tk]) && is_string($item[$tk])) {
                                $item_title = wp_strip_all_tags((string) $item[$tk]);
                                break;
                            }
                        }

                        if (!empty($item_title) && !empty($block['innerHTML'])) {
                            $synced_html = $this->patch_array_item_in_html(
                                $block['innerHTML'],
                                $item_title,
                                $new_content
                            );
                            $block['innerHTML'] = $synced_html;
                            if (!empty($block['innerContent'])) {
                                $block['innerContent'][0] = $synced_html;
                            }
                        }

                        $found = true;
                        return;
                    }
                }
            }

            // ── Recurse into inner blocks ────────────────────────────────────
            if (!empty($block['innerBlocks'])) {
                $this->replace_gutenberg_block($block['innerBlocks'], $block_id, $new_content, $found);
            }
        }
        unset($block);
    }

    /**
     * Replaces the body content of an FAQ/accordion item inside a block's innerHTML.
     *
     * Locates the heading that matches $item_title, then finds the first wrapper div
     * after it and replaces its inner content with $new_content. Handles nested divs
     * using depth counting so inner div tags do not break the match.
     *
     * Used to keep the static innerHTML in sync with the attrs JSON update performed
     * by replace_gutenberg_block(). Dynamic blocks (e.g. RankMath FAQ) re-render from
     * attrs anyway, so this is a best-effort HTML sync for static fallback rendering.
     *
     * @param string $html        Block innerHTML.
     * @param string $item_title  Plain text of the item heading to locate.
     * @param string $new_content Replacement HTML for the item's body content.
     * @return string Modified innerHTML, or original if the item could not be located.
     */
    private function patch_array_item_in_html($html, $item_title, $new_content)
    {
        $title_esc = preg_quote($item_title, '/');

        // Locate the heading tag that contains the item title (h2-h6, any attrs)
        if (!preg_match('/<h[2-6][^>]*>' . $title_esc . '<\/h[2-6]>/isu', $html, $h_match, PREG_OFFSET_CAPTURE)) {
            return $html; // Heading not found — return unchanged
        }

        $after_h_pos = (int) $h_match[0][1] + strlen($h_match[0][0]);

        // Find the opening <div tag immediately after the heading (skip whitespace)
        if (!preg_match('/<div([^>]*)>/isu', $html, $open_match, PREG_OFFSET_CAPTURE, $after_h_pos)) {
            return $html; // No div after heading
        }

        $div_open_pos  = (int) $open_match[0][1];
        $div_open_end  = $div_open_pos + strlen($open_match[0][0]);
        $div_open_tag  = '<div' . $open_match[1][0] . '>'; // preserve original class/attrs

        // Walk from after the opening tag to find the matching closing </div>
        // using depth counting to handle nested divs correctly.
        $depth = 1;
        $pos   = $div_open_end;
        $len   = strlen($html);

        while ($pos < $len && $depth > 0) {
            $next_open  = strpos($html, '<div',  $pos);
            $next_close = strpos($html, '</div', $pos);

            // No more tags — bail out
            if ($next_close === false) break;

            if ($next_open !== false && $next_open < $next_close) {
                // An inner <div opens before the next </div>
                $open_end = strpos($html, '>', $next_open);
                if ($open_end === false) break;
                $tag = substr($html, $next_open, $open_end - $next_open + 1);
                // Only count real opening tags, not self-closing <div ... />
                if (substr(rtrim($tag), -2) !== '/>') {
                    $depth++;
                }
                $pos = $open_end + 1;
            } else {
                // Closing </div> comes next
                $close_end = strpos($html, '>', $next_close + 5);
                if ($close_end === false) break;
                $depth--;
                $pos = $close_end + 1;

                if ($depth === 0) {
                    // Found the matching closing tag — replace div contents
                    return substr($html, 0, $div_open_pos)
                         . $div_open_tag . $new_content . '</div>'
                         . substr($html, $pos);
                }
            }
        }

        return $html; // Could not find matching closing tag — return unchanged
    }

    /**
     * Replaces a specific field value in an Elementor widget by widget_id.
     *
     * Recursively walks the Elementor element tree and returns the modified array,
     * or null if the widget_id was not found.
     *
     * @param array  $elements   Elementor elements array.
     * @param string $widget_id  Target widget ID (bare — never composite).
     * @param string $field      Settings path to update: a plain field name
     *                           ('editor', 'title_text') or a repeater path
     *                           ('tabs.0.tab_title').
     * @param string $new_value  New field value.
     * @return array|null Modified elements array, or null if the widget or the
     *                    repeater row targeted by the path was not found.
     */
    private function patch_elementor_widget($elements, $widget_id, $field, $new_value)
    {
        foreach ($elements as &$el) {
            if (!is_array($el)) continue;

            // Check if this is the target widget
            if (isset($el['id']) && (string) $el['id'] === $widget_id && isset($el['elType']) && $el['elType'] === 'widget') {
                if (!isset($el['settings']) || !is_array($el['settings'])) {
                    $el['settings'] = array();
                }
                if (!$this->el_set_settings_path($el['settings'], $field, $new_value)) {
                    unset($el);
                    return null;
                }
                return $elements;
            }

            // Recurse into children
            if (!empty($el['elements']) && is_array($el['elements'])) {
                $patched = $this->patch_elementor_widget($el['elements'], $widget_id, $field, $new_value);
                if ($patched !== null) {
                    $el['elements'] = $patched;
                    return $elements;
                }
            }
        }
        unset($el);
        return null; // Widget not found in this branch
    }

    /**
     * Writes a value into a widget's settings at a dot-separated path.
     *
     * 'title_text'       → $settings['title_text']
     * 'tabs.0.tab_title' → $settings['tabs'][0]['tab_title']
     *
     * Every parent segment must already exist and be an array: a repeater row
     * is never created here, so a stale row index fails the op instead of
     * appending a phantom row. The leaf key may be missing — Elementor omits
     * empty settings from _elementor_data, so writing a field that was never
     * filled in is legitimate and matches how flat fields already behaved.
     *
     * Only the targeted leaf is written. Sibling rows and sibling fields keep
     * their value and their order.
     *
     * @param array  &$settings  Widget settings array (by reference).
     * @param string  $path      Field name or dot-separated repeater path.
     * @param string  $new_value Value to write.
     * @return bool True on success, false when a parent segment is missing.
     */
    private function el_set_settings_path(&$settings, $path, $new_value)
    {
        $segments = explode('.', $path);
        $leaf     = array_pop($segments);

        if ($leaf === null || $leaf === '') {
            return false;
        }

        $cursor = &$settings;

        foreach ($segments as $segment) {
            if (!is_array($cursor) || !array_key_exists($segment, $cursor) || !is_array($cursor[$segment])) {
                unset($cursor);
                return false;
            }
            $cursor = &$cursor[$segment];
        }

        $cursor[$leaf] = $new_value;
        unset($cursor);

        return true;
    }

    /**
     * Replaces a specific field value in a Bricks element by element_id.
     *
     * Bricks uses a flat array of elements (not deeply nested), so a single-pass
     * walk is sufficient.
     *
     * @param array  $elements   Bricks elements array.
     * @param string $element_id Target element ID.
     * @param string $field      Settings field to update.
     * @param string $new_value  New field value.
     * @return array|null Modified elements array, or null if not found.
     */
    private function patch_bricks_element($elements, $element_id, $field, $new_value)
    {
        $found = false;
        foreach ($elements as &$el) {
            if (!is_array($el)) continue;
            if (isset($el['id']) && (string) $el['id'] === $element_id) {
                $el['settings'][$field] = $new_value;
                $found = true;
                break;
            }
        }
        unset($el);
        return $found ? $elements : null;
    }

    /**
     * Normalizes an HTML string for anchor matching.
     *
     * Decodes HTML entities, strips tags, collapses whitespace.
     * Used on both sides of the match (anchor and raw content) for consistent comparison.
     *
     * @param string $html Raw HTML string.
     * @return string Normalized plain text.
     */
    private function normalize_for_matching($html)
    {
        $text = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = wp_strip_all_tags($text);
        return (string) preg_replace('/\s+/', ' ', trim($text));
    }
}

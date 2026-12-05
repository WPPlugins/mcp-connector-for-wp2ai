<?php
/**
 * Page builders: builder detection, builder data read and write, text extraction and projected HTML for Elementor and Bricks.
 *
 * Part of WP2AI_REST_API (includes/class-wp2ai-rest-api.php), which holds
 * the constants and the state this code uses.
 */

if (! defined('ABSPATH')) {
    exit;
}

trait WP2AI_Builders_Module
{
    // ─── Builder detection ────────────────────────────────────────────────────────

    /**
     * Identifies which page builder was used to create a post.
     *
     * Detection order matters: JSON-meta builders are checked first (most reliable),
     * then block-based detection, then shortcode pattern matching for classic builders.
     * Falls back to 'classic' (standard WordPress editor) when no builder is detected.
     *
     * Supported builders and their editor_type values:
     *   elementor      – Elementor (meta: _elementor_data, gated on _elementor_edit_mode)
     *   bricks         – Bricks Builder (meta: _bricks_page_content_2)
     *   gutenberg      – WordPress Block Editor (has_blocks check on post_content)
     *   divi           – Divi Builder (shortcode pattern [et_pb_ in post_content)
     *   wpbakery       – WPBakery Page Builder (shortcode pattern [vc_ in post_content)
     *   beaver_builder – Beaver Builder (meta: _fl_builder_data — renders to post_content)
     *   classic        – Classic Editor or unrecognised builder
     *
     * @param int    $post_id      WordPress post ID.
     * @param string $post_content Value of post_content field.
     * @return string Builder identifier (see list above).
     */
    protected function detect_builder($post_id, $post_content)
    {
        // ── JSON-meta builders — checked via post meta key presence ──────────────
        // These builders do NOT write usable text to post_content; their content
        // lives entirely in dedicated meta keys as JSON.

        // Elementor: stores full page data in '_elementor_data'
        if (!empty(get_post_meta($post_id, '_elementor_data', true))) {
            // _elementor_data alone is not proof that Elementor renders the page.
            // When a page is switched back to the default editor, Elementor clears
            // _elementor_edit_mode but leaves _elementor_data in place — the page
            // then renders from post_content while we would still classify it as
            // Elementor and write to a meta nobody reads.
            //
            // The truthiness test mirrors Elementor's own is_built_with_elementor(),
            // which is `! ! get_post_meta( $id, '_elementor_edit_mode', true )` — it
            // does not compare against 'builder'. Matching that semantics exactly
            // means we classify a page as Elementor if and only if Elementor itself
            // considers it built with Elementor, so any future value it may write
            // there is handled without us having to track it.
            //
            // Deliberately conservative: only demote when the meta EXISTS and is
            // empty. metadata_exists() distinguishes "absent" from "present but
            // empty", so posts that never carried the meta — old content, imports,
            // programmatically created pages — keep the historical behaviour and
            // stay classified as Elementor.
            if (metadata_exists('post', $post_id, '_elementor_edit_mode')) {
                $edit_mode = get_post_meta($post_id, '_elementor_edit_mode', true);
                if (!empty($edit_mode)) {
                    return 'elementor';
                }
                // Present but empty → fall through to the other detectors.
            } else {
                return 'elementor';
            }
        }

        // Bricks Builder: stores page data in '_bricks_page_content_2'
        if (!empty(get_post_meta($post_id, '_bricks_page_content_2', true))) {
            // Same caveat as Elementor above: switching a page back to the
            // WordPress editor sets _bricks_editor_mode to 'wordpress' and leaves
            // the Bricks data in place. Helpers::render_with_bricks() returns
            // false on exactly that value and renders post_content instead
            // (Bricks 2.4.1 helpers.php:2925-2929); an absent or any other value
            // still renders with Bricks. Mirrored exactly, so the page falls
            // through to the post_content detectors below.
            if (get_post_meta($post_id, '_bricks_editor_mode', true) !== 'wordpress') {
                return 'bricks';
            }
        }

        // Beaver Builder: detected by meta key but renders its content into
        // post_content at save time — standard extraction works correctly.
        if (!empty(get_post_meta($post_id, '_fl_builder_data', true))) {
            return 'beaver_builder';
        }

        // ── Block editor (Gutenberg) ──────────────────────────────────────────────
        // has_blocks() checks for the presence of block comment delimiters.
        if (function_exists('has_blocks') && has_blocks($post_content)) {
            return 'gutenberg';
        }

        // ── Shortcode-based builders — detected by pattern in post_content ────────
        // These builders store content as nested shortcodes inside post_content.

        // Divi Builder: all elements wrapped in [et_pb_*] shortcodes
        if (strpos($post_content, '[et_pb_') !== false) {
            return 'divi';
        }

        // WPBakery Page Builder (Visual Composer): elements use [vc_*] shortcodes
        if (strpos($post_content, '[vc_') !== false) {
            return 'wpbakery';
        }

        // ── Fallback ──────────────────────────────────────────────────────────────
        return 'classic';
    }

    /**
     * Extracts and normalises the human-readable content for a post.
     *
     * Delegates to the appropriate extraction strategy based on the detected builder.
     * Gutenberg and Classic return HTML because post_content already is HTML;
     * Elementor and Bricks return the projected pseudo-HTML built from their
     * stored tree, so that every builder feeds the analysis a string carrying
     * heading structure. Only Divi and WPBakery still return flat text, their
     * shortcode content having no structure to project.
     *
     * @param int    $post_id      WordPress post ID.
     * @param string $post_content Value of post_content field.
     * @param string $builder      Builder identifier returned by detect_builder().
     * @return string Content ready for analysis.
     */
    private function extract_content_text($post_id, $post_content, $builder, $source_json = null)
    {
        $this->last_extraction_path = null;
        $this->render_report        = null;

        switch ($builder) {
            case 'elementor':
                // Use pre-resolved source JSON when provided (e.g. Posts Archive template);
                // otherwise fall back to reading the post's own _elementor_data.
                $json = (string) (($source_json !== null)
                    ? $source_json
                    : $this->get_elementor_json($post_id));

                // Projected pseudo-HTML rather than flat text: content_clean is
                // derived from this by wp_strip_all_tags, so whatever structure
                // content_raw carries is the structure the analysis sees. The
                // projection is the same one the edit_blocks dry run sends.
                $elements  = json_decode($json, true);
                $projected = is_array($elements)
                    ? $this->build_elementor_projected_html($elements, $post_id)
                    : '';

                // Unparseable JSON, or a tree the projection found nothing in:
                // fall back to the flat extraction rather than sync an empty
                // content_raw over a page that has content.
                $this->last_extraction_path = ($projected !== '') ? 'projection' : 'fallback';
                return ($projected !== '')
                    ? $projected
                    : $this->extract_elementor_text($json);

            case 'bricks':
                // post_content is empty or minimal HTML: the content lives in
                // the element list, read as the array Bricks stores.
                $elements = $this->get_bricks_elements($post_id, 'content');

                // Same projection-first rule as Elementor above, same fallback.
                $projected = !empty($elements)
                    ? $this->build_bricks_projected_html($elements)
                    : '';

                $this->last_extraction_path = ($projected !== '') ? 'projection' : 'fallback';
                return ($projected !== '')
                    ? $projected
                    : $this->extract_bricks_text((string) wp_json_encode($elements));

            case 'gutenberg':
                // Third-party blocks keep their text in attributes and render it
                // (Spectra's spectra/content): the text is taken from their
                // render, core blocks from their saved HTML, then shortcodes are
                // rendered as the_content does. See render_blocks_for_text().
                $this->last_extraction_path = 'rendered';
                return $this->render_shortcodes_for_text($post_id, $this->render_blocks_for_text($post_id, $post_content));

            case 'beaver_builder':
                // post_content contains valid HTML — standard extraction works correctly.
                return $post_content;

            case 'divi':
            case 'wpbakery':
                // post_content contains shortcode tags wrapping the actual text.
                // Strip shortcode tags (e.g. [et_pb_section ...]) while preserving the
                // text content between enclosing shortcodes.
                return $this->strip_builder_shortcodes($post_content);

            case 'classic':
            default:
                // A page made of a shortcode (listings, newsletter, auctions)
                // has its text in the shortcode's output, not in post_content.
                $this->last_extraction_path = 'rendered';
                $this->reset_render_report($post_content);
                return $this->render_shortcodes_for_text($post_id, $post_content);
        }
    }

    /**
     * Starts a fresh render report for a post.
     *
     * @param string $post_content Stored content of the post.
     * @return void
     */
    private function reset_render_report($post_content)
    {
        $this->render_report = array('units' => 0, 'failed' => 0, 'failed_bytes' => 0, 'total_bytes' => strlen((string) $post_content), 'ms' => 0.0);
    }

    /**
     * The HTML a Gutenberg post shows, for the text analysis: core blocks as
     * saved (their text is in their HTML; a dynamic core block — latest
     * posts, query loop, navigation — would only bring other content), each
     * third-party block from its own render, where blocks such as Spectra's
     * keep their text in attributes. Nested blocks are walked, so a
     * third-party block inside a core group is rendered too.
     *
     * A render that throws or comes out empty falls back to the block's saved
     * HTML, is logged and counted (render_report), and lowers the extraction
     * confidence.
     *
     * @param int    $post_id      Post being extracted.
     * @param string $post_content Stored block markup.
     * @return string
     */
    private function render_blocks_for_text($post_id, $post_content)
    {
        $this->reset_render_report($post_content);
        if (!function_exists('parse_blocks') || !function_exists('render_block') || false === strpos($post_content, '<!-- wp:')) {
            return $post_content;
        }
        return $this->render_block_list_for_text($post_id, parse_blocks($post_content));
    }

    /**
     * render_blocks_for_text() over a list of parsed blocks.
     *
     * @param int   $post_id Post being extracted.
     * @param array $blocks  Parsed blocks.
     * @return string
     */
    private function render_block_list_for_text($post_id, array $blocks)
    {
        $html = '';
        foreach ($blocks as $block) {
            $html .= $this->render_one_block_for_text($post_id, $block);
        }
        return $html;
    }

    /**
     * One block for render_blocks_for_text().
     *
     * @param int   $post_id Post being extracted.
     * @param array $block   Parsed block.
     * @return string
     */
    private function render_one_block_for_text($post_id, array $block)
    {
        $name = isset($block['blockName']) ? (string) $block['blockName'] : '';
        if ('' === $name || 0 === strpos($name, 'core/')) {
            return $this->saved_block_html_for_text($post_id, $block);
        }

        $this->render_report['units']++;
        $rendered = $this->isolated_render($post_id, function () use ($block) {
            return render_block($block);
        }, 'block ' . $name);
        if (null !== $rendered && '' !== trim($rendered)) {
            return $rendered;
        }
        $this->render_report['failed']++;
        $this->render_report['failed_bytes'] += function_exists('serialize_block') ? strlen(serialize_block($block)) : strlen((string) ($block['innerHTML'] ?? ''));
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
        error_log(sprintf('wp2ai: block %s of post %d %s; its saved HTML is used for the analysis and the extraction confidence is lowered.', $name, (int) $post_id, null === $rendered ? 'could not be rendered' : 'rendered nothing'));
        return $this->saved_block_html_for_text($post_id, $block);
    }

    /**
     * A block's saved HTML with its inner blocks in place, each inner block
     * through render_one_block_for_text().
     *
     * @param int   $post_id Post being extracted.
     * @param array $block   Parsed block.
     * @return string
     */
    private function saved_block_html_for_text($post_id, array $block)
    {
        $inner = isset($block['innerBlocks']) && is_array($block['innerBlocks']) ? array_values($block['innerBlocks']) : array();
        if (empty($block['innerContent']) || !is_array($block['innerContent'])) {
            return (string) ($block['innerHTML'] ?? '') . $this->render_block_list_for_text($post_id, $inner);
        }
        $html  = '';
        $index = 0;
        foreach ($block['innerContent'] as $piece) {
            if (is_string($piece)) {
                $html .= $piece;
            } elseif (isset($inner[$index])) {
                $html .= $this->render_one_block_for_text($post_id, $inner[$index++]);
            }
        }
        return $html;
    }

    /**
     * Content with each registered shortcode replaced by its render, as
     * the_content shows it — one render per shortcode, isolated
     * (isolated_render()). A shortcode whose render throws or comes out
     * empty stays as written, is logged and counted (render_report).
     * Escaped shortcodes ([[tag]]) are unescaped, as WordPress does.
     *
     * @param int    $post_id Post being extracted.
     * @param string $content HTML possibly holding shortcodes.
     * @return string
     */
    private function render_shortcodes_for_text($post_id, $content)
    {
        if (null === $this->render_report) {
            $this->reset_render_report($content);
        }
        if (false === strpos($content, '[') || empty($GLOBALS['shortcode_tags']) || !function_exists('get_shortcode_regex') || !function_exists('do_shortcode')) {
            return $content;
        }
        $result = preg_replace_callback('/' . get_shortcode_regex() . '/s', function ($m) use ($post_id) {
            if ('[' === $m[1] && ']' === $m[6]) {
                return substr($m[0], 1, -1);
            }
            $this->render_report['units']++;
            $rendered = $this->isolated_render($post_id, function () use ($m) {
                return do_shortcode($m[0]);
            }, 'shortcode [' . $m[2] . ']');
            if (null !== $rendered && '' !== trim($rendered)) {
                return $rendered;
            }
            $this->render_report['failed']++;
            $this->render_report['failed_bytes'] += strlen($m[0]);
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf('wp2ai: shortcode [%s] of post %d %s; it is kept as written for the analysis and the extraction confidence is lowered.', $m[2], (int) $post_id, null === $rendered ? 'could not be rendered' : 'rendered nothing'));
            return $m[0];
        }, $content);
        return is_string($result) ? $result : $content;
    }

    /**
     * Runs one render (a block, a shortcode) for the text analysis, in
     * isolation, so third-party code cannot disturb the sync:
     * - the post is the global post while it renders, then the previous one
     *   is put back;
     * - nothing it prints reaches the response (output buffered; printed
     *   output is kept as part of its render, as on the page);
     * - it writes nothing: database writes (INSERT, UPDATE, DELETE, REPLACE,
     *   ALTER, CREATE, DROP, TRUNCATE) and outgoing HTTP requests are refused
     *   while it runs;
     * - it sends no e-mail: wp_mail() is short-circuited (pre_wp_mail, WP
     *   5.7+) while it runs, and only then;
     * - any Throwable (an Exception, or an Error such as a call to a missing
     *   function) is caught and logged: null.
     *
     * @param int      $post_id Post being extracted.
     * @param callable $render  Returns the HTML.
     * @param string   $what    What is rendered, for the log.
     * @return string|null Null when the render threw.
     */
    private function isolated_render($post_id, callable $render, $what)
    {
        $refuse_write = function ($query) {
            return preg_match('/^\s*(?:INSERT|UPDATE|DELETE|REPLACE|ALTER|CREATE|DROP|TRUNCATE)\b/i', (string) $query) ? '' : $query;
        };
        $refuse_http = function () {
            return new WP_Error('wp2ai_render_isolated', 'Outgoing requests are refused while wp2ai renders content for its analysis.');
        };
        // false short-circuits wp_mail(): nothing is sent, the caller sees a failed send.
        $refuse_mail   = '__return_false';
        $previous_post = isset($GLOBALS['post']) ? $GLOBALS['post'] : null;
        $level         = ob_get_level();
        $started       = microtime(true);
        $html          = null;

        add_filter('query', $refuse_write, PHP_INT_MAX);
        add_filter('pre_http_request', $refuse_http, PHP_INT_MAX);
        add_filter('pre_wp_mail', $refuse_mail, PHP_INT_MAX);
        ob_start();
        try {
            $GLOBALS['post'] = get_post((int) $post_id);
            $returned = $render();
            $printed  = (string) ob_get_contents();
            $html     = (is_string($returned) ? $returned : '') . $printed;
        } catch (\Throwable $e) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf('wp2ai: %s of post %d threw while rendered for the analysis — %s: %s in %s:%d.', $what, (int) $post_id, get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()));
            $html = null;
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            remove_filter('query', $refuse_write, PHP_INT_MAX);
            remove_filter('pre_http_request', $refuse_http, PHP_INT_MAX);
            remove_filter('pre_wp_mail', $refuse_mail, PHP_INT_MAX);
            $GLOBALS['post'] = $previous_post;
            if (null !== $this->render_report) {
                $this->render_report['ms'] += (microtime(true) - $started) * 1000;
            }
        }
        return $html;
    }

    // ─── Per-builder text extraction ──────────────────────────────────────────────

    /**
     * Strips page builder shortcode tags from post_content, preserving enclosed text.
     *
     * Used for Divi ([et_pb_*]) and WPBakery ([vc_*]) which store real text content
     * between enclosing shortcode tags inside post_content. We remove only the
     * [tag ...] and [/tag] markers; text nodes between them are preserved.
     *
     * Result is then HTML-stripped and whitespace-collapsed to produce clean text.
     *
     * @param string $content Raw post_content containing builder shortcodes.
     * @return string Clean plain text with shortcode tags removed.
     */
    private function strip_builder_shortcodes($content)
    {
        // Remove shortcode tags ([tag attr="val"] and [/tag]) but keep enclosed text.
        // This regex targets [word ...] and [/word] patterns (standard WP shortcode syntax).
        $stripped = (string) preg_replace('/\[\/?[\w-]+[^\]]*\]/', '', $content);
        $stripped = wp_strip_all_tags($stripped);
        return (string) preg_replace('/\s+/', ' ', trim($stripped));
    }

    /**
     * Extracts human-readable plain text from Elementor page data JSON.
     *
     * Elementor stores page content as a nested JSON array of sections, columns,
     * and widgets in the '_elementor_data' post meta key. Each widget type stores
     * its text in different settings keys.
     *
     * @param string $json Raw value of the '_elementor_data' post meta key.
     * @return string Concatenated, HTML-stripped plain text from all text widgets.
     */
    private function extract_elementor_text($json)
    {
        $elements = json_decode($json, true);
        if (!is_array($elements)) {
            return '';
        }
        $parts    = array();
        $visited  = array(); // Guard against infinite recursion through circular references

        // Extract text from the post's own Elementor elements only.
        // Theme Builder templates (single, archive, 404, etc.) are intentionally
        // excluded: they are global chrome applied across many pages and their
        // content has nothing to do with the page being analysed. Including them
        // inflates word count, pollutes keyword detection, breaks duplicate
        // analysis, and causes content_clean to diverge from what get_blocks
        // returns — which is also page-only. CTA and media detection in
        // detect_has_cta() / detect_has_media() scan templates independently
        // when needed, so nothing is lost by excluding them here.
        $this->collect_elementor_text($elements, $parts, $visited);

        $text = wp_strip_all_tags(implode(' ', $parts));
        return (string) preg_replace('/\s+/', ' ', trim($text));
    }

    /**
     * Returns the library post ID an Elementor global widget points at.
     *
     * Global widgets are an Elementor Pro feature: Elementor core 4.3.1 has
     * neither the 'global' widget type nor any 'templateID' key, so the stored
     * shape cannot be confirmed from core. Pro's Global_Widget::get_raw_data()
     * drops 'settings' and writes 'templateID' at the element's top level;
     * 'settings.templateID', the location this plugin historically read, is
     * accepted as well.
     *
     * @param array $element Stored element.
     * @return int Template post ID, 0 when none.
     */
    private function el_global_template_id($element)
    {
        if (!is_array($element)) {
            return 0;
        }
        if (!empty($element['templateID']) && is_numeric($element['templateID'])) {
            return (int) $element['templateID'];
        }
        if (!empty($element['settings']['templateID']) && is_numeric($element['settings']['templateID'])) {
            return (int) $element['settings']['templateID'];
        }
        return 0;
    }

    /**
     * Collects the text values of an Elementor tree, flattened.
     *
     * The safety net behind build_elementor_projected_html(), used only when the
     * projection comes out empty. It reads the same widgets as the projection —
     * el_rendered_widgets() in text mode: V3 global widgets through their
     * library post, V4 components through their component post with the
     * instance's overrides, V4 collection-loop cards left out — and applies the
     * same rules: V4 atomic text read from its typed props, fields bound to a
     * dynamic tag (V3 __dynamic__, V4 dynamic props) left out.
     *
     * @param array  $elements Elementor elements array.
     * @param array &$parts    Collected text fragments (passed by reference).
     * @param array &$visited  Kept for signature compatibility; the collector
     *                         guards its own references.
     */
    private function collect_elementor_text($elements, &$parts, &$visited = array())
    {
        if (!is_array($elements)) {
            return;
        }

        $atomic_fields = $this->el_atomic_write_fields();

        foreach ($this->el_rendered_widgets($elements, true) as $entry) {
            $element = $entry['element'];
            $type    = isset($element['widgetType']) ? (string) $element['widgetType'] : '';
            $s       = (isset($element['settings']) && is_array($element['settings'])) ? $element['settings'] : array();
            if (empty($s)) continue;

            // V4 atomic widget: text fields are typed props.
            if (strpos($type, 'e-') === 0) {
                foreach ((isset($atomic_fields[$type]) ? $atomic_fields[$type] : array()) as $field => $kind) {
                    if ($kind !== 'text' || !isset($s[$field])) continue;
                    $value = $this->el_atomic_value($s[$field], $entry['overrides']);
                    if (is_string($value) && $value !== '') {
                        $parts[] = $value;
                    }
                }
                $form = $this->el_atomic_form_texts($type, $s, $entry['overrides']);
                foreach ($form['texts'] as $text) {
                    $parts[] = $text;
                }
                continue;
            }

            if ($type === 'form') {
                $form = $this->el_v3_form_texts($s);
                foreach ($form['texts'] as $text) {
                    $parts[] = $text;
                }
                continue;
            }

            $dynamic = (isset($s['__dynamic__']) && is_array($s['__dynamic__'])) ? $s['__dynamic__'] : array();
            $schema  = $this->el_widget_schema($type);

            // This function only concatenates text for analysis, so flat fields
            // and every row of every repeater are flattened together: neither
            // the field name nor the row index carries meaning here.
            foreach ($schema['fields'] as $field) {
                $value = !empty($dynamic[$field]) ? $this->el_v3_dynamic_text($dynamic[$field]) : (isset($s[$field]) ? $s[$field] : null);
                if (!empty($value) && is_string($value)) {
                    $parts[] = $value;
                }
            }

            foreach ($schema['repeaters'] as $repeater_key => $sub_fields) {
                if (empty($s[$repeater_key]) || !is_array($s[$repeater_key])) continue;

                foreach ($s[$repeater_key] as $row) {
                    if (!is_array($row)) continue;
                    foreach ($sub_fields as $sub_field) {
                        $value = !empty($row['__dynamic__'][$sub_field])
                            ? $this->el_v3_dynamic_text($row['__dynamic__'][$sub_field])
                            : (isset($row[$sub_field]) ? $row[$sub_field] : null);
                        if (!empty($value) && is_string($value)) {
                            $parts[] = $value;
                        }
                    }
                }
            }

            // Generic fallback for widgets the engine could not describe at all:
            // third-party widgets whose controls introspection could not reach,
            // or any widget when Elementor itself is unavailable.
            if (empty($schema['fields']) && empty($schema['repeaters'])) {
                foreach (array('title', 'description', 'content', 'text', 'editor', 'caption') as $key) {
                    $value = !empty($dynamic[$key]) ? $this->el_v3_dynamic_text($dynamic[$key]) : (isset($s[$key]) ? $s[$key] : null);
                    if (!empty($value) && is_string($value)) {
                        $parts[] = $value;
                    }
                }
            }
        }
    }

    /**
     * How many characters of text a post's stored content holds, read as the
     * sync reads it for content_clean (detect_builder(),
     * resolve_content_source(), extract_content_text(), tags stripped),
     * entities decoded and whitespace collapsed. Null when it cannot be read:
     * the extraction renders blocks and shortcodes and reads builder data,
     * third-party code; a throw is logged, never a 0 taken for an empty page.
     *
     * @param int $post_id Post ID.
     * @return int|null
     */
    private function stored_content_chars_guarded($post_id)
    {
        $post_id = (int) $post_id;
        try {
            $post = get_post($post_id);
            if (!$post instanceof WP_Post) {
                return null;
            }
            $editor = $this->detect_builder($post_id, (string) $post->post_content);
            $source = $this->resolve_content_source($post_id, $editor);
            $text   = $this->extract_content_text($post_id, (string) $post->post_content, $editor, $source['json'] ?: null);
            return $this->text_chars(wp_strip_all_tags((string) $text));
        } catch (\Throwable $e) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf('wp2ai: the stored text of post %d could not be measured — %s: %s in %s:%d. Its zone HTML is sent only for its other reasons.', $post_id, get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()));
            return null;
        }
    }

    /**
     * Characters of a text once its entities are decoded and its whitespace
     * collapsed (mb_strlen, which WordPress provides when mbstring is
     * missing).
     *
     * @param string $text Text, without tags.
     * @return int
     */
    private function text_chars($text)
    {
        $text = html_entity_decode((string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $one  = preg_replace('/\s+/u', ' ', $text);
        // Invalid UTF-8: preg_replace() gives null; the text is counted as is.
        $text = trim(null === $one ? $text : $one);
        return mb_strlen($text, 'UTF-8');
    }

    /**
     * display_lists: the lists a post's stored content builds when the page
     * is displayed, so its text alone does not show what the visitor sees.
     * Read from what the post's builder renders (detect_builder()):
     *   elementor  its _elementor_data: widget types in
     *              DISPLAY_LIST_ELEMENTOR_WIDGETS, elements in
     *              DISPLAY_LIST_ELEMENTOR_ELEMENTS ("elementor:<type>");
     *   bricks     its content elements: names in
     *              DISPLAY_LIST_BRICKS_ELEMENTS ("bricks:<name>"), and any
     *              element with a query loop ("bricks:query-loop");
     *   otherwise  post_content's blocks, nested ones and synced patterns
     *              (core/block) included: names in DISPLAY_LIST_BLOCKS
     *              ("block:<name>");
     * and, in each, the shortcodes of DISPLAY_LIST_SHORTCODES it holds
     * ("shortcode:<tag>"). Identifiers only, sorted, without duplicates; an
     * empty array when there is none. What is stored is reported, whether
     * or not the plugin that renders it is active.
     *
     * Third-party reads (post meta and block filters any plugin can hook)
     * are guarded one by one: one that throws makes the whole fact unknown,
     * null, logged — never a partial list taken for complete.
     *
     * @param int $post_id Post ID.
     * @return string[]|null
     */
    private function display_time_lists_guarded($post_id)
    {
        $post_id = (int) $post_id;
        $failed  = false;
        $read    = function ($what, callable $fn) use ($post_id, &$failed) {
            if ($failed) {
                return null;
            }
            try {
                return $fn();
            } catch (\Throwable $e) {
                $failed = true;
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
                error_log(sprintf('wp2ai: display lists of post %d not read — %s threw %s: %s in %s:%d. display_lists is sent null.', $post_id, $what, get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()));
                return null;
            }
        };

        $post = $read('get_post', function () use ($post_id) { return get_post($post_id); });
        if (!$post instanceof WP_Post) {
            return null;
        }
        $content = (string) $post->post_content;
        $builder = $read('detect_builder (post meta)', function () use ($post_id, $content) { return $this->detect_builder($post_id, $content); });
        if ($failed) {
            return null;
        }

        $found = array();
        if ('elementor' === $builder) {
            $json = (string) $read('get_elementor_json (_elementor_data)', function () use ($post_id) { return $this->get_elementor_json($post_id); });
            $data = json_decode($json, true);
            if (is_array($data)) {
                $this->display_lists_elementor($data, $found, 0);
            }
            $this->display_lists_shortcodes($json, $found);
        } elseif ('bricks' === $builder) {
            $elements = $read('get_bricks_elements (_bricks_page_content_2)', function () use ($post_id) { return $this->get_bricks_elements($post_id, 'content'); });
            foreach ((array) $elements as $element) {
                if (!is_array($element)) {
                    continue;
                }
                $name = isset($element['name']) ? (string) $element['name'] : '';
                if (in_array($name, self::DISPLAY_LIST_BRICKS_ELEMENTS, true)) {
                    $found['bricks:' . $name] = true;
                }
                if (!empty($element['settings']['hasLoop'])) {
                    $found['bricks:query-loop'] = true;
                }
            }
            $encoded = wp_json_encode((array) $elements, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $this->display_lists_shortcodes(is_string($encoded) ? $encoded : '', $found);
        } else {
            $this->display_lists_shortcodes($content, $found);
            if (false !== strpos($content, '<!-- wp:')) {
                $blocks = $read('parse_blocks', function () use ($content) { return parse_blocks($content); });
                $refs   = array();
                $this->display_lists_blocks((array) $blocks, $found, $refs, 0, $read);
            }
        }
        if ($failed) {
            return null;
        }
        $lists = array_keys($found);
        sort($lists, SORT_STRING);
        return array_values(array_map('strval', $lists));
    }

    /**
     * display_time_lists_guarded() over Elementor elements.
     *
     * @param array $elements Elements.
     * @param array $found    Identifier => true.
     * @param int   $depth    Nesting depth.
     * @return void
     */
    private function display_lists_elementor(array $elements, array &$found, $depth)
    {
        if ($depth > self::DISPLAY_LIST_MAX_DEPTH) {
            return;
        }
        foreach ($elements as $element) {
            if (!is_array($element)) {
                continue;
            }
            $el_type = isset($element['elType']) ? (string) $element['elType'] : '';
            $widget  = isset($element['widgetType']) ? (string) $element['widgetType'] : '';
            if ('widget' === $el_type && in_array($widget, self::DISPLAY_LIST_ELEMENTOR_WIDGETS, true)) {
                $found['elementor:' . $widget] = true;
            }
            if (in_array($el_type, self::DISPLAY_LIST_ELEMENTOR_ELEMENTS, true)) {
                $found['elementor:' . $el_type] = true;
            }
            if (!empty($element['elements']) && is_array($element['elements'])) {
                $this->display_lists_elementor($element['elements'], $found, $depth + 1);
            }
        }
    }

    /**
     * display_time_lists_guarded() over parsed blocks, following synced
     * patterns (core/block) at most DISPLAY_LIST_MAX_REFS times.
     *
     * @param array    $blocks Parsed blocks.
     * @param array    $found  Identifier => true.
     * @param array    $refs   Synced patterns followed, ID => true.
     * @param int      $depth  Nesting depth.
     * @param callable $read   Guard of display_time_lists_guarded().
     * @return void
     */
    private function display_lists_blocks(array $blocks, array &$found, array &$refs, $depth, callable $read)
    {
        if ($depth > self::DISPLAY_LIST_MAX_DEPTH) {
            return;
        }
        foreach ($blocks as $block) {
            if (!is_array($block)) {
                continue;
            }
            $name = isset($block['blockName']) ? (string) $block['blockName'] : '';
            if (in_array($name, self::DISPLAY_LIST_BLOCKS, true)) {
                $found['block:' . $name] = true;
            }
            if ('core/block' === $name && !empty($block['attrs']['ref']) && count($refs) < self::DISPLAY_LIST_MAX_REFS) {
                $ref = (int) $block['attrs']['ref'];
                if ($ref > 0 && !isset($refs[$ref])) {
                    $refs[$ref] = true;
                    $pattern = $read('get_post (synced pattern ' . $ref . ')', function () use ($ref) { return get_post($ref); });
                    if ($pattern instanceof WP_Post && 'wp_block' === $pattern->post_type) {
                        $inner = (string) $pattern->post_content;
                        $this->display_lists_shortcodes($inner, $found);
                        $parsed = $read('parse_blocks (synced pattern ' . $ref . ')', function () use ($inner) { return parse_blocks($inner); });
                        $this->display_lists_blocks((array) $parsed, $found, $refs, $depth + 1, $read);
                    }
                }
            }
            if (!empty($block['innerBlocks']) && is_array($block['innerBlocks'])) {
                $this->display_lists_blocks($block['innerBlocks'], $found, $refs, $depth + 1, $read);
            }
        }
    }

    /**
     * The DISPLAY_LIST_SHORTCODES a text holds, as "shortcode:<tag>"; an
     * escaped one ([[tag]]) does not count.
     *
     * @param string $text  Stored content, or a builder's data as JSON.
     * @param array  $found Identifier => true.
     * @return void
     */
    private function display_lists_shortcodes($text, array &$found)
    {
        if ('' === (string) $text || false === strpos((string) $text, '[')) {
            return;
        }
        $tags = implode('|', array_map(function ($t) { return preg_quote($t, '/'); }, self::DISPLAY_LIST_SHORTCODES));
        if (preg_match_all('/(?<!\[)\[(' . $tags . ')(?=[\s\]\/\\\\])/', (string) $text, $m)) {
            foreach ($m[1] as $tag) {
                $found['shortcode:' . $tag] = true;
            }
        }
    }

    /**
     * Resolves the actual content source for a post.
     *
     * For most posts the content source is the post itself (source_id = null).
     * Exception: when a post is the WordPress "Posts page" (page_for_posts), its
     * own _elementor_data is a stub; the real editorial content lives in the
     * Elementor Pro Posts Archive Theme Builder template.
     *
     * Returns an array:
     *   'source_id'  => int|null  — ID of the template post if resolved, null otherwise
     *   'json'       => string    — Raw _elementor_data JSON from the resolved source
     *
     * All downstream functions (extract_content_text, build_location_map,
     * detect_has_media, detect_has_cta) must use the returned 'source_id' and
     * 'json' so that content extraction, GPS mapping, and feature detection all
     * point to the same source. This ensures location_map widget_ids are valid
     * targets when the MCP later calls edit_blocks on the source post.
     *
     * @param int    $post_id     Post ID being synced.
     * @param string $editor_type Builder detected by detect_builder().
     * @return array { source_id: int|null, json: string }
     */
    private function resolve_content_source($post_id, $editor_type)
    {
        // Only Elementor posts can have an external template source.
        if ($editor_type === 'elementor') {
            // Check if this post is the WordPress designated "Posts page".
            // When it is, Elementor Pro renders it via its Posts Archive template
            // instead of the page's own _elementor_data (which is a stub).
            $posts_page_id = (int) get_option('page_for_posts');
            if ($posts_page_id > 0 && $posts_page_id === $post_id) {
                $template = $this->find_elementor_archive_template('post_archive');
                if ($template) {
                    $json = $this->get_elementor_json($template->ID);
                    return array('source_id' => (int) $template->ID, 'json' => $json);
                }
            }
        }

        // Default: source is the post itself.
        // For Elementor, provide the raw JSON directly so callers don't re-read meta.
        $json = ($editor_type === 'elementor')
            ? $this->get_elementor_json($post_id)
            : '';

        return array('source_id' => null, 'json' => $json);
    }

    /**
     * Finds the Elementor Pro Theme Builder archive template for a given archive type.
     *
     * Queries elementor_library posts of type 'archive' and checks their
     * _elementor_conditions meta for a condition matching the given archive_type
     * slug (e.g. 'post_archive', 'category', 'post_tag').
     *
     * @param string $archive_type Elementor archive condition slug.
     * @return WP_Post|null The matching template post, or null if not found.
     */
    private function find_elementor_archive_template($archive_type)
    {
        $templates = get_posts(array(
            'post_type'      => 'elementor_library',
            'post_status'    => 'publish',
            'numberposts'    => 20,
            'meta_query'     => array(
                array(
                    'key'   => '_elementor_template_type',
                    'value' => 'archive',
                ),
            ),
        ));

        foreach ($templates as $tmpl) {
            $conditions = get_post_meta($tmpl->ID, '_elementor_conditions', true);
            if (!is_array($conditions)) continue;
            foreach ($conditions as $condition) {
                if (strpos((string) $condition, $archive_type) !== false) {
                    return $tmpl;
                }
            }
        }

        return null;
    }

    /**
     * Reads and returns the repaired _elementor_data JSON for a post.
     *
     * Single point of entry for all Elementor JSON reads that will be parsed.
     * Centralises repair logic so callers never need to call repair_elementor_json
     * explicitly — any json_decode on Elementor data must go through this method.
     *
     * Raw reads (revision copies, empty checks) bypass this and use
     * get_post_meta directly, which is intentional.
     *
     * @param int $post_id WordPress post ID (page or elementor_library template).
     * @return string Repaired JSON string, ready for json_decode.
     */
    private function get_elementor_json($post_id)
    {
        $json = (string) get_post_meta((int) $post_id, '_elementor_data', true);
        return $this->repair_elementor_json($json);
    }

    /**
     * Attempts to repair common Elementor JSON corruption before decoding.
     *
     * The most frequent corruption pattern is unescaped double quotes inside
     * HTML attribute values within JSON string values — e.g. a heading title
     * containing <span style="color:red;">text</span> where the style attribute
     * quotes are not JSON-escaped, causing json_decode to fail.
     *
     * Strategy: if the JSON is already valid, return it unchanged. If not,
     * apply a targeted regex that escapes double quotes inside HTML attribute
     * values (attr="value" patterns within angle brackets) and retry.
     *
     * This is a defensive measure — the correct fix is always to re-save the
     * post in Elementor so it regenerates properly escaped JSON.
     *
     * @param string $json Raw _elementor_data JSON string.
     * @return string Repaired JSON string (or original if repair fails/not needed).
     */
    private function repair_elementor_json($json)
    {
        // Fast path: JSON is valid, no repair needed.
        if (is_array(json_decode($json, true))) {
            return $json;
        }

        // Repair: escape unescaped double quotes inside HTML attribute values.
        // Matches HTML opening tags and escapes attr="value" quote pairs within them.
        // Only targets quotes that are not already escaped (no preceding backslash).
        $repaired = preg_replace_callback(
            // Match an HTML tag: opening < , tag name, then everything up to closing >
            // Ungreedy (U modifier) to avoid crossing tag boundaries.
            '/<[a-zA-Z][^>]*>/U',
            function ($tag_match) {
                $tag = $tag_match[0];
                // Within the tag, find attr="value" pairs and escape the inner quotes.
                // Only replace " that are not already preceded by a backslash.
                return preg_replace_callback(
                    '/(?<!\\\\)="([^"]*)"/',
                    function ($attr_match) {
                        // Escape any unescaped double quotes found in the attribute value.
                        $value   = $attr_match[1];
                        $escaped = str_replace('"', '\\"', $value);
                        return '=\\"' . $escaped . '\\"';
                    },
                    $tag
                );
            },
            $json
        );

        // Verify the repair produced valid JSON; if not, return the original
        // so callers receive '' / [] rather than silently corrupt data.
        if ($repaired !== null && is_array(json_decode($repaired, true))) {
            return $repaired;
        }

        return $json;
    }

    /**
     * Reads a Bricks element list for one template area.
     *
     * Bricks does NOT store JSON. Its builder posts JSON, Ajax::decode() turns
     * it into a PHP array, and that array goes straight into update_post_meta()
     * (ajax.php:367-373, 3165, 3226) — WordPress serialises it, so get_post_meta()
     * hands back an array. Bricks' own reader, Database::get_data(), accepts
     * nothing else (database.php:1289-1291). Casting that value to string, as
     * the extraction used to, yields the literal "Array" and an empty projection
     * for every Bricks page.
     *
     * A JSON string is still accepted as a fallback, for data written by an
     * import tool or by an older version of this plugin.
     *
     * @param int    $post_id Post ID (page or bricks_template).
     * @param string $area    'content', 'header' or 'footer'.
     * @return array Element list, empty when absent or unreadable.
     */
    private function get_bricks_elements($post_id, $area = 'content')
    {
        $keys = self::BRICKS_AREA_META_KEYS;
        if (!isset($keys[$area])) {
            return array();
        }

        $raw = get_post_meta((int) $post_id, $keys[$area], true);

        if (is_array($raw)) {
            return $raw;
        }

        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return array();
    }

    /**
     * Writes a Bricks element list the way Bricks itself does, then checks
     * that the write actually landed.
     *
     * Stored as the PHP array, wp_slash()ed first because update_metadata()
     * unslashes the value (Bricks does the same: ajax.php:370,
     * helpers.php:3873). Works on a post or a revision ID.
     *
     * Bricks guards these keys on every write, and a connector request runs
     * with no logged-in user. The write therefore runs as the site's first
     * administrator for its duration only, with the value pinned against
     * Bricks' sanitize callback and Bricks' code protections re-applied to
     * wp2ai's own changes — the reasons are detailed in the body below. The
     * value is read back and compared, so a caller can never report a Bricks
     * edit as saved when it was not.
     *
     * @param int    $object_id Post or revision ID.
     * @param array  $elements  Element list to store.
     * @param string $area      'content', 'header' or 'footer'.
     * @return string 'stored' | 'blocked' (nothing written) | 'altered' (the
     *                site stored something else than what was built).
     */
    private function put_bricks_elements($object_id, array $elements, $area = 'content')
    {
        $keys = self::BRICKS_AREA_META_KEYS;
        $key  = isset($keys[$area]) ? $keys[$area] : $keys['content'];

        $before = get_metadata('post', (int) $object_id, $key, true);

        // Bricks' own code protections, applied to what wp2ai changes (see
        // bricks_guard_changed_elements()): Bricks' sanitizer is bypassed below.
        $reference_id = function_exists('wp_is_post_revision') ? (int) wp_is_post_revision((int) $object_id) : 0;
        $elements     = $this->bricks_guard_changed_elements(
            $elements,
            $this->get_bricks_elements($reference_id > 0 ? $reference_id : (int) $object_id, $area)
        );

        // IDENTITY — Bricks only lets a user with builder access write its area
        // keys (Ajax::update_bricks_postmeta, ajax.php:3969-3995), and connector
        // requests have no user: the write runs as the site's first
        // administrator, switched in right before it and restored right after,
        // even when the write throws.
        //
        // VALUE — as that administrator, Bricks' sanitize_post_meta callback
        // (Ajax::sanitize_bricks_postmeta → Helpers::security_check_elements_before_save)
        // re-inserts the site owner's code, SVG-code and query-editor elements
        // from get_post_meta() after wp_slash()ing them, once update_metadata()
        // has already unslashed the value: an untouched owner code element
        // `echo "a \ b";` was stored as `echo \"a \\ b\";` (verified on Bricks
        // 2.4.1 with code execution disabled, its default). Whether it runs at
        // all depends on get_the_ID() — inert in a plain REST request, active as
        // soon as a global post is set. So, as for Elementor
        // (put_elementor_data()), a one-shot callback at the last priority on
        // both sanitize_meta hooks returns exactly the value built here, for this
        // single write; every other write of Bricks data keeps Bricks' checks.
        $admin = $this->first_administrator_id();
        if ($admin === 0) {
            return 'blocked';
        }

        $pending = true;
        $pin = function ($value, $meta_key = '') use (&$pending, $elements, $key) {
            if (!$pending || $meta_key !== $key) {
                return $value;
            }
            $pending = false;
            return $elements;
        };
        $subtype = function_exists('get_object_subtype') ? (string) get_object_subtype('post', (int) $object_id) : '';
        $hooks   = array('sanitize_post_meta_' . $key);
        if ($subtype !== '') {
            $hooks[] = 'sanitize_post_meta_' . $key . '_for_' . $subtype;
        }

        $previous_user = get_current_user_id();
        wp_set_current_user($admin);
        foreach ($hooks as $hook) {
            add_filter($hook, $pin, PHP_INT_MAX, 2);
        }
        try {
            update_metadata('post', (int) $object_id, $key, wp_slash($elements));
        } finally {
            foreach ($hooks as $hook) {
                remove_filter($hook, $pin, PHP_INT_MAX);
            }
            wp_set_current_user($previous_user);
        }

        $after = get_metadata('post', (int) $object_id, $key, true);

        if (serialize($after) === serialize($elements)) {
            return 'stored';
        }
        return (serialize($after) === serialize($before)) ? 'blocked' : 'altered';
    }

    /**
     * Writes an Elementor tree on a post exactly as wp2ai built it, and checks
     * that it landed.
     *
     * WHY THE VALUE IS PINNED
     * update_metadata() runs every value through sanitize_meta() before
     * storing it. During a REST request — which every connector call is —
     * Elementor registers _elementor_data with a sanitize_callback
     * (Elementor_Post_Meta::sanitize_elementor_data, hooked on
     * sanitize_post_meta__elementor_data_for_{post type}) that, for a user
     * without unfiltered_html, runs kses over the WHOLE page tree
     * (modules/wp-rest/classes/elementor-post-meta.php:68-99). Connector calls
     * have no user, so every wp2ai write stripped the site owner's untouched
     * scripts and iframes — a tracking snippet in an HTML widget came back as
     * bare text.
     *
     * The tree handed to this method is already the one to store: the live
     * tree with only wp2ai's own changes, which were cleaned by
     * sanitize_written_markup() / sanitize_changed_markup() when wp2ai built
     * them. So for this single write, a callback at the last priority on both
     * sanitize_meta hooks returns that exact value, whichever callbacks ran
     * before it — Elementor's, or any other plugin's. It is a one-shot filter,
     * added right before the write and removed right after it: every other
     * write of _elementor_data, on any path that is not this one, keeps the
     * full protection of whatever sanitizer the site runs.
     *
     * The value is then read back. Anything else that altered or refused the
     * write is reported instead of silently accepted, as for Bricks.
     *
     * @param int   $object_id Post (or revision) ID.
     * @param array $tree      Elementor element tree to store.
     * @return string 'stored' | 'blocked' | 'altered' | 'encode_failed'
     */
    private function put_elementor_data($object_id, array $tree)
    {
        $json = wp_json_encode($tree, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return 'encode_failed';
        }

        $object_id = (int) $object_id;
        $before    = get_metadata('post', $object_id, '_elementor_data', true);
        $subtype   = function_exists('get_object_subtype') ? (string) get_object_subtype('post', $object_id) : '';

        $pending = true;
        $pin = function ($value, $meta_key = '') use (&$pending, $json) {
            if (!$pending || $meta_key !== '_elementor_data') {
                return $value;
            }
            $pending = false;
            return $json;
        };

        $hooks = array('sanitize_post_meta__elementor_data');
        if ($subtype !== '') {
            $hooks[] = 'sanitize_post_meta__elementor_data_for_' . $subtype;
        }

        foreach ($hooks as $hook) {
            add_filter($hook, $pin, PHP_INT_MAX, 2);
        }
        try {
            update_metadata('post', $object_id, '_elementor_data', wp_slash($json));
        } finally {
            foreach ($hooks as $hook) {
                remove_filter($hook, $pin, PHP_INT_MAX);
            }
        }

        $after = get_metadata('post', $object_id, '_elementor_data', true);
        if ($after === $json) {
            return 'stored';
        }
        return ($after === $before) ? 'blocked' : 'altered';
    }

    /**
     * Error response for an Elementor write that did not land as built.
     *
     * @param string $outcome Outcome from put_elementor_data().
     * @return WP_REST_Response
     */
    private function elementor_write_error($outcome)
    {
        return $this->error_response(
            'elementor_write_failed',
            ($outcome === 'blocked')
                ? 'Elementor data was not saved on the live post: another plugin refused the write. The live page is unchanged.'
                : "Elementor data was not saved as built on the live post ({$outcome}): another plugin rewrote the value on save.",
            409
        );
    }

    /**
     * Applies Bricks' own code protections to the elements wp2ai changes.
     *
     * put_bricks_elements() keeps Bricks' sanitize callback from rewriting the
     * value, so the protections that callback applies to a user without code
     * execution (Helpers::security_check_elements_before_save, Bricks 2.4.1
     * helpers.php:3857-3990) are reproduced here — on wp2ai's changes only:
     *   - code-bearing settings (code / executeCode / signature on 'code' and
     *     'svg' elements, the query editor on any element) keep their live value
     *     — or are dropped on an element that has no live counterpart;
     *   - an {echo:…} dynamic-data tag that the live value does not already carry
     *     is removed.
     * Elements identical to their live version — the site owner's content — are
     * returned untouched. Markup is cleaned separately by sanitize_written_markup().
     *
     * @param array $new  Element list about to be written.
     * @param array $live Live element list of the same post and area.
     * @return array
     */
    private function bricks_guard_changed_elements(array $new, array $live)
    {
        $live_by_id = array();
        foreach ($live as $el) {
            if (is_array($el) && isset($el['id']) && is_scalar($el['id'])) {
                $live_by_id[(string) $el['id']] = $el;
            }
        }

        foreach ($new as $i => $el) {
            if (!is_array($el)) continue;
            $old = (isset($el['id']) && is_scalar($el['id']) && isset($live_by_id[(string) $el['id']]))
                ? $live_by_id[(string) $el['id']]
                : null;
            if ($old === $el) continue;

            $name         = isset($el['name']) ? (string) $el['name'] : '';
            $settings     = (isset($el['settings']) && is_array($el['settings'])) ? $el['settings'] : array();
            $old_settings = ($old !== null && isset($old['settings']) && is_array($old['settings'])) ? $old['settings'] : array();

            $code_keys = array();
            if ($name === 'code') $code_keys = array('code', 'executeCode', 'signature');
            if ($name === 'svg')  $code_keys = array('code', 'signature');
            foreach ($code_keys as $k) {
                if (array_key_exists($k, $old_settings)) {
                    $settings[$k] = $old_settings[$k];
                } else {
                    unset($settings[$k]);
                }
            }
            foreach (array('useQueryEditor', 'queryEditor') as $k) {
                if (isset($settings['query']) && is_array($settings['query'])) {
                    if (isset($old_settings['query']) && is_array($old_settings['query']) && array_key_exists($k, $old_settings['query'])) {
                        $settings['query'][$k] = $old_settings['query'][$k];
                    } else {
                        unset($settings['query'][$k]);
                    }
                }
            }

            $new[$i]['settings'] = $this->strip_new_echo_tags($settings, $old_settings);
        }

        return $new;
    }

    /**
     * Removes {echo:…} dynamic-data tags from strings that differ from their
     * live counterpart, unless that counterpart already carries the same tag.
     *
     * @param mixed $value Value about to be written.
     * @param mixed $live  Live value at the same position.
     * @return mixed
     */
    private function strip_new_echo_tags($value, $live)
    {
        if (is_array($value)) {
            foreach ($value as $k => $v) {
                $value[$k] = $this->strip_new_echo_tags($v, (is_array($live) && array_key_exists($k, $live)) ? $live[$k] : null);
            }
            return $value;
        }
        if (!is_string($value) || $value === $live || strpos($value, '{echo:') === false) {
            return $value;
        }
        return (string) preg_replace_callback('/\{echo:[^}]*\}/', function ($m) use ($live) {
            return (is_string($live) && strpos($live, $m[0]) !== false) ? $m[0] : '';
        }, $value);
    }

    /**
     * For an ID that GET /blocks lists on this page but that is stored in
     * another document, the refusal message naming where to edit it.
     *
     * @param string $editor_type 'elementor' or 'bricks'.
     * @param array  $data        Page builder tree.
     * @param string $id          Widget / element ID.
     * @param string $code        Set to the refusal code: stored_in_component
     *                            or stored_in_other_post.
     * @return string|null
     */
    private function rendered_elsewhere_hint($editor_type, $data, $id, &$code = null)
    {
        $entries = ($editor_type === 'elementor') ? $this->el_rendered_widgets($data) : $this->bricks_rendered_elements($data);
        foreach ($entries as $entry) {
            if ((string) ($entry['element']['id'] ?? '') !== (string) $id || $entry['source'] === 'page') continue;
            if ($entry['source'] === 'component' && $editor_type === 'bricks') {
                $code = 'stored_in_component';
                return "'{$id}' is rendered on this page but belongs to Bricks component '{$entry['source_id']}', stored in the site-wide components list: it is editable in the Bricks builder only.";
            }
            $code = 'stored_in_other_post';
            return "'{$id}' is rendered on this page but stored in post {$entry['source_id']} (a template, global widget or component shared by other pages): "
                 . "edit_blocks on post {$entry['source_id']} edits it, and the change applies everywhere it is used.";
        }
        return null;
    }

    /**
     * Returns the ID of the site's first administrator (lowest ID), or 0.
     *
     * @return int
     */
    private function first_administrator_id()
    {
        $ids = get_users(array(
            'role'    => 'administrator',
            'number'  => 1,
            'orderby' => 'ID',
            'order'   => 'ASC',
            'fields'  => 'ID',
        ));
        return !empty($ids) ? (int) $ids[0] : 0;
    }

    /**
     * Error response for a Bricks write that did not land as sent.
     *
     * @param string $outcome 'blocked' or 'altered', from put_bricks_elements().
     * @param string $target  What was being written ('live post', 'revision').
     * @return WP_REST_Response
     */
    private function bricks_write_error($outcome, $target)
    {
        $reason = ($outcome === 'blocked')
            ? 'The write was refused even as the site administrator (or the site has no administrator): another plugin, or Bricks itself, blocked it. The page is unchanged.'
            : 'Another plugin rewrote the value on save, so the page does not hold the edit as built.';

        return $this->error_response(
            'bricks_write_blocked',
            "Bricks data was not saved on the {$target}. {$reason}",
            409
        );
    }

    /**
     *
     * Bricks stores page content in '_bricks_page_content_2' as a flat-ish JSON array
     * of elements. Each element has a 'name' (element type) and a 'settings' object.
     * Children are referenced by IDs rather than nested — we walk all elements and
     * collect text by element type regardless of hierarchy.
     *
     * @param string $json Raw value of the '_bricks_page_content_2' post meta key.
     * @return string Concatenated, HTML-stripped plain text.
     */
    private function extract_bricks_text($json)
    {
        $elements = json_decode($json, true);
        if (!is_array($elements)) {
            return '';
        }
        $parts = array();
        foreach ($elements as $element) {
            if (!is_array($element) || empty($element['name']) || empty($element['settings'])) {
                continue;
            }
            $s    = $element['settings'];
            $type = (string) $element['name'];

            // Map Bricks element names to their text-bearing settings keys
            switch ($type) {
                case 'heading':
                case 'text-basic':
                    $this->collect_text_keys($s, array('text'), $parts); break;
                case 'text':
                case 'rich-text':
                    // Bricks rich-text stores HTML in 'content'
                    $this->collect_text_keys($s, array('content', 'text'), $parts); break;
                case 'button':
                    $this->collect_text_keys($s, array('text'), $parts); break;
                case 'image':
                    $this->collect_text_keys($s, array('caption'), $parts); break;
                case 'icon-box':
                    $this->collect_text_keys($s, array('heading', 'text'), $parts); break;
                case 'testimonial':
                    $this->collect_text_keys($s, array('content', 'name', 'title'), $parts); break;
                case 'accordion':
                    // Bricks accordion items are in 'items' repeater array
                    if (!empty($s['items']) && is_array($s['items'])) {
                        foreach ($s['items'] as $item) {
                            if (!empty($item['title'])   && is_string($item['title']))   $parts[] = (string) $item['title'];
                            if (!empty($item['content']) && is_string($item['content'])) $parts[] = (string) $item['content'];
                        }
                    }
                    break;
                default:
                    // Generic fallback for unknown Bricks elements
                    foreach (array('text', 'content', 'heading', 'title', 'description', 'caption') as $key) {
                        if (!empty($s[$key]) && is_string($s[$key])) {
                            $parts[] = $s[$key];
                        }
                    }
                    break;
            }
        }
        $text = wp_strip_all_tags(implode(' ', $parts));
        return (string) preg_replace('/\s+/', ' ', trim($text));
    }

    /**
     * Appends non-empty string values for the given settings keys to $parts.
     *
     * @param array  $settings Widget/element settings associative array.
     * @param array  $keys     Settings keys to read.
     * @param array &$parts    Collector array (passed by reference).
     */
    private function collect_text_keys($settings, $keys, &$parts)
    {
        foreach ($keys as $key) {
            if (!empty($settings[$key]) && is_string($settings[$key])) {
                $parts[] = $settings[$key];
            }
        }
    }

    // ─── Projected HTML for builder content (Elementor / Bricks) ──────────────
    //
    // WHY PSEUDO-HTML AND NOT FLAT TEXT
    // The only consumer of projected_content_raw is the evaluate_content edge
    // function in dry_run mode. It receives override_fields.content_raw and
    // derives every structural verdict itself, by regex, over REAL HTML TAGS in
    // that string:
    //   h1_in_content            /<h1[\s>]/i
    //   too_many_short_sections  counts /<h2[\s>]/g
    //   orphan_section_detected  /<h([2-6])[^>]*>(.*?)<\/h\1>/gs, then measures
    //                            the words between one heading and the next
    // Gutenberg satisfies this for free: post_content already IS HTML. The text
    // produced by extract_elementor_text() / extract_bricks_text() is flattened
    // and carries no tag at all, so feeding it here would report "no H1" on a
    // perfectly structured Elementor or Bricks page — a false negative, worse
    // than sending nothing.
    //
    // So this section rebuilds a minimal HTML skeleton instead: every detected
    // heading fragment wrapped in a real opening AND closing tag at its resolved
    // level, every other text fragment wrapped in a paragraph tag, all in
    // document order. Matched pairs and document order are both load-bearing —
    // orphan_section_detected slices the string between consecutive headings.
    // No Gutenberg block comments are emitted: the rules match HTML tags only,
    // never comment syntax.
    //
    // FAIL-SAFE
    // A heading whose level cannot be resolved reliably is wrapped as an ordinary
    // paragraph rather than guessed at. The loss is bounded to that one fragment
    // no longer being seen as structure; nothing else in the projection degrades.
    //
    // ─── UNVERIFIED ───────────────────────────────────────────────────────────
    // The heading-level discovery below has NEVER been confronted with a real
    // site. It was written against Elementor's and Bricks' documented control
    // shapes, not against stored page data observed on a live install, and no
    // connected site uses Bricks at all. It must be verified on a real Elementor
    // connection AND a real Bricks connection before its output is considered
    // reliable.
    //
    // WHO ELSE USES THIS
    // extract_content_text() now projects Elementor and Bricks through here too,
    // so the same string shape reaches content_raw on a normal sync as reaches
    // projected_content_raw on a dry run — the simulation and the stored content
    // agree by construction instead of by coincidence. The flat extractors stay
    // as its fallback for unparseable JSON, and collect_elementor_text(),
    // collect_el_block_entries() and enumerate_bricks_blocks() are untouched:
    // the indexing paths that depend on flat text still get it.

    /**
     * Collects the selectable values of a control's options list, whether the
     * options are declared as a value => label map or as a plain list.
     *
     * @param array $options Raw 'options' entry of a control definition.
     * @return array Lowercased candidate values.
     */
    private function heading_tag_option_values($options)
    {
        $values = array();
        foreach ($options as $key => $label) {
            if (is_string($key))   $values[] = strtolower($key);
            if (is_string($label)) $values[] = strtolower($label);
        }
        return $values;
    }

    /**
     * Discovers the Elementor heading widget's tag control at runtime: the name
     * of the control carrying h1…h6, and its default value.
     *
     * The control is recognised by its OPTION VALUES, never by its name: it must
     * offer at least 'h1' and 'h2' as selectable values. That is what makes this
     * a discovery rather than an assumption that the field is called
     * 'header_size' — a name that is nowhere hardcoded in this method.
     *
     * Uses the same availability chain as el_introspect_widget_schema()
     * ('elementor/loaded' fired → Plugin::$instance → widgets_manager →
     * get_widget_types() → get_controls()), and the same failure mode: on any
     * failure at all this returns null and every heading widget is then reported
     * as unresolved. It never guesses a control name.
     *
     * Only a real answer is cached, never an unavailability. The static holds
     * false until the control is actually discovered; every failure path
     * returns null and leaves it untouched, so a later call in the same PHP
     * script retries instead of inheriting the first failure. That distinction
     * is load-bearing since v0.6.89: sync_site and the WP-Cron run project one
     * post after another inside a single continuous script, and a failure
     * frozen on the first Elementor post used to report every following post's
     * headings as unresolved — observed on two production sites. Why a first
     * introspection fails at all is a separate, still-open question; this only
     * keeps that failure from spreading.
     *
     * @return array{field: string, default: string|null}|null
     */
    private function el_heading_tag_control()
    {
        static $cache = false;

        if ($cache !== false) {
            return $cache;
        }

        if (!did_action('elementor/loaded') || !class_exists('\Elementor\Plugin')) {
            return null;
        }

        try {
            $elementor = \Elementor\Plugin::$instance;
            if (empty($elementor) || empty($elementor->widgets_manager)) {
                return null;
            }

            $widget = $elementor->widgets_manager->get_widget_types('heading');
            if (empty($widget) || !method_exists($widget, 'get_controls')) {
                return null;
            }

            $controls = $widget->get_controls();
            if (!is_array($controls)) {
                return null;
            }

            foreach ($controls as $key => $control) {
                if (!is_array($control)) continue;

                $name = isset($control['name']) ? (string) $control['name'] : (string) $key;
                // Underscore-prefixed controls are Elementor's internal ones merged
                // in from the common widget — same exclusion as el_control_is_editorial().
                if ($name === '' || strpos($name, '_') === 0) continue;

                if (empty($control['options']) || !is_array($control['options'])) continue;

                $option_values = $this->heading_tag_option_values($control['options']);
                if (!in_array('h1', $option_values, true) || !in_array('h2', $option_values, true)) continue;

                $cache = array(
                    'field'   => $name,
                    'default' => (isset($control['default']) && is_string($control['default']))
                        ? $control['default']
                        : null,
                );
                return $cache;
            }
        } catch (\Throwable $e) {
            // Third-party overrides can fatal inside register_controls(). Never let
            // that take down a REST response — report nothing instead.
            return null;
        }

        return null;
    }

    /**
     * Discovers the Bricks heading element's tag control at runtime: the name of
     * the settings field carrying h1…h6, and its default value.
     *
     * Deliberately separate from bricks_introspect_field() / bricks_discover_field():
     * those resolve an element's primary TEXT field and refuse the hardcoded types
     * (heading among them) by design. This one resolves a different control on that
     * very type, so it reuses their introspection pattern — registry lookup, class
     * resolution, both constructor signatures, set_controls(), $this->controls —
     * without touching or widening them.
     *
     * Same fail-safe contract as bricks_discover_field(): the only accepted failure
     * mode is discovering nothing. Bricks is a commercial theme with no public
     * source and the API shape used here comes from its documentation, not from
     * reading Bricks itself, so on any failure this returns null and every heading
     * element is reported as unresolved rather than counted at a guess.
     *
     * Caches the answer only, never the unavailability — same rule and same
     * reason as el_heading_tag_control(): a failure on the first post of a
     * multi-post run must not decide the outcome for the posts after it.
     *
     * @return array{field: string, default: string|null}|null
     */
    private function bricks_heading_tag_control()
    {
        static $cache = false;

        if ($cache !== false) {
            return $cache;
        }

        if (!class_exists('\Bricks\Elements') || !property_exists('\Bricks\Elements', 'elements')) {
            return null;
        }

        try {
            $registry = \Bricks\Elements::$elements;
            if (!is_array($registry) || !isset($registry['heading'])) {
                return null;
            }

            $entry = $registry['heading'];
            $class = is_array($entry) ? (isset($entry['class']) ? $entry['class'] : null) : $entry;
            if (!is_string($class) || !class_exists($class)) {
                return null;
            }

            // Bricks' Element constructor signature has varied across versions.
            // Try the no-argument form, then the single-argument form.
            try {
                $element = new $class();
            } catch (\Throwable $e) {
                try {
                    $element = new $class(null);
                } catch (\Throwable $e2) {
                    return null;
                }
            }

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
                if (empty($control['options']) || !is_array($control['options'])) continue;

                // Recognised by its option values, not by the name 'tag'.
                $option_values = $this->heading_tag_option_values($control['options']);
                if (!in_array('h1', $option_values, true) || !in_array('h2', $option_values, true)) continue;

                // Bricks 2.4.1 declares no 'default' on this control: the
                // effective default is the 'placeholder' (theme style tag, else
                // 'h3') and the element's own $tag property (heading.php:11,
                // 36-54), which the renderer falls back to.
                $default = null;
                foreach (array('default', 'placeholder') as $default_key) {
                    if (isset($control[$default_key]) && is_string($control[$default_key]) && $control[$default_key] !== '') {
                        $default = $control[$default_key];
                        break;
                    }
                }
                if ($default === null && isset($element->tag) && is_string($element->tag)) {
                    $default = $element->tag;
                }

                $cache = array(
                    'field'   => $key,
                    'default' => $default,
                );
                return $cache;
            }
        } catch (\Throwable $e) {
            return null;
        }

        return null;
    }

    /**
     * Normalises a raw tag value into a heading level.
     *
     * Tri-state, so the caller can log the two non-heading outcomes apart even
     * though both currently degrade the same way — to a paragraph:
     *   int 1-6 : resolved heading level.
     *   null    : resolved as a tag that carries no heading semantics (div, span,
     *             p, …). The widget really is not a heading.
     *   false   : NOT resolvable (Bricks' 'custom' tag, a dynamic-data token, an
     *             empty or non-string value). Never guessed at.
     *
     * @param mixed $raw Stored control value.
     * @return int|null|false
     */
    private function normalize_heading_tag($raw)
    {
        if (!is_string($raw)) {
            return false;
        }

        $tag = strtolower(trim($raw));
        if ($tag === '') {
            return false;
        }

        if (preg_match('/^h([1-6])$/', $tag, $m)) {
            return (int) $m[1];
        }

        // Non-heading tags both builders offer in the very same control.
        if (in_array($tag, array('div', 'span', 'p', 'header', 'footer', 'section', 'article', 'aside'), true)) {
            return null;
        }

        return false;
    }

    /**
     * Discovers which of an Elementor widget's editorial controls hold a rich
     * HTML fragment rather than plain text.
     *
     * Reuses the very distinction el_control_is_editorial() already draws when it
     * accepts a control: 'text' and 'textarea' carry plain text that must be
     * escaped before being wrapped in a tag, 'wysiwyg' already carries markup
     * that must be passed through untouched — re-escaping it would turn a real
     * <h2> inside a text editor into visible &lt;h2&gt; and hide it from the
     * rules that consume this projection.
     *
     * Cached per widget TYPE, never per instance, like el_widget_schema().
     *
     * @param string $widget_type Elementor widgetType.
     * @return array<string,string> field name => 'rich'|'plain'. Empty when
     *                              introspection is unavailable.
     */
    private function el_widget_field_kinds($widget_type)
    {
        static $cache = array();

        if (isset($cache[$widget_type])) {
            return $cache[$widget_type];
        }

        $kinds = array();

        if ($widget_type !== '' && did_action('elementor/loaded') && class_exists('\Elementor\Plugin')) {
            try {
                $elementor = \Elementor\Plugin::$instance;
                if (!empty($elementor) && !empty($elementor->widgets_manager)) {
                    $widget = $elementor->widgets_manager->get_widget_types($widget_type);
                    if (!empty($widget) && method_exists($widget, 'get_controls')) {
                        $controls = $widget->get_controls();
                        if (is_array($controls)) {
                            foreach ($controls as $key => $control) {
                                if (!is_array($control)) continue;
                                $name = isset($control['name']) ? (string) $control['name'] : (string) $key;
                                $type = isset($control['type']) ? (string) $control['type'] : '';
                                if ($name === '') continue;
                                if ($type === 'wysiwyg') {
                                    $kinds[$name] = 'rich';
                                } elseif ($type === 'text' || $type === 'textarea') {
                                    $kinds[$name] = 'plain';
                                }
                            }
                        }
                    }
                }
            } catch (\Throwable $e) {
                // Third-party widgets can fatal inside register_controls(). Fall
                // through with an empty map — the caller then uses its heuristic.
                $kinds = array();
            }
        }

        $cache[$widget_type] = $kinds;
        return $kinds;
    }

    /**
     * Same discovery for a Bricks element: which settings fields carry markup.
     *
     * Mirrors the control types bricks_discover_field() already recognises —
     * 'text' and 'textarea' are plain, 'editor' is Bricks' rich control — while
     * staying entirely separate from it: that method resolves an element's
     * primary text field and refuses the hardcoded types by design, so it cannot
     * answer this question for 'heading', 'text' or 'rich-text'.
     *
     * Same fail-safe contract: on any failure it discovers nothing.
     *
     * @param string $element_name Bricks element name.
     * @return array<string,string> field name => 'rich'|'plain'.
     */
    private function bricks_element_field_kinds($element_name)
    {
        static $cache = array();

        if (isset($cache[$element_name])) {
            return $cache[$element_name];
        }

        $kinds = array();

        if (is_string($element_name) && $element_name !== ''
            && class_exists('\Bricks\Elements') && property_exists('\Bricks\Elements', 'elements')) {
            try {
                $registry = \Bricks\Elements::$elements;
                if (is_array($registry) && isset($registry[$element_name])) {
                    $entry = $registry[$element_name];
                    $class = is_array($entry) ? (isset($entry['class']) ? $entry['class'] : null) : $entry;

                    if (is_string($class) && class_exists($class)) {
                        $element = null;
                        try {
                            $element = new $class();
                        } catch (\Throwable $e) {
                            try {
                                $element = new $class(null);
                            } catch (\Throwable $e2) {
                                $element = null;
                            }
                        }

                        if ($element !== null) {
                            if (method_exists($element, 'set_controls')) {
                                $element->set_controls();
                            }
                            $controls = (isset($element->controls) && is_array($element->controls))
                                ? $element->controls
                                : array();

                            foreach ($controls as $key => $control) {
                                if (!is_array($control) || !is_string($key) || $key === '') continue;
                                $type = isset($control['type']) ? (string) $control['type'] : '';
                                if ($type === 'editor') {
                                    $kinds[$key] = 'rich';
                                } elseif ($type === 'text' || $type === 'textarea') {
                                    $kinds[$key] = 'plain';
                                }
                            }
                        }
                    }
                }
            } catch (\Throwable $e) {
                $kinds = array();
            }
        }

        $cache[$element_name] = $kinds;
        return $kinds;
    }

    /**
     * Decides whether a field's value must be passed through as markup or
     * escaped before being wrapped.
     *
     * The introspected kind map answers this outright when it is available. When
     * it is not — builder absent, widget unregistered, introspection thrown —
     * the value itself is the only evidence left: a value that already contains
     * a tag is treated as markup. That degraded rule only ever fires where the
     * escaped alternative would be wrong anyway, since escaping a real fragment
     * would leak &lt;p&gt; into the word counts the edge function derives.
     *
     * @param array  $kinds Field kind map for this widget/element type.
     * @param string $field Field name.
     * @param string $value Field value.
     * @return bool
     */
    private function projected_field_is_rich($kinds, $field, $value)
    {
        if (isset($kinds[$field])) {
            return $kinds[$field] === 'rich';
        }
        return (bool) preg_match('/<[a-z][^>]*>/i', $value);
    }

    /**
     * Wraps one projected fragment in a real opening and closing tag.
     *
     * Empty and whitespace-only fragments produce nothing: an empty <p></p> would
     * add a tag the edge function has to slice around for no content.
     *
     * @param string $value   Fragment value.
     * @param string $tag     Tag name ('h1'…'h6' or 'p').
     * @param bool   $is_rich Whether the value already carries markup.
     * @return string Wrapped fragment, or '' when there is nothing to wrap.
     */
    private function wrap_projected_fragment($value, $tag, $is_rich)
    {
        $value = (string) $value;

        // Emptiness is judged on the text once tags are gone, so a fragment that
        // is nothing but an empty <p> wrapper contributes nothing either.
        if (trim(wp_strip_all_tags($value)) === '') {
            return '';
        }

        $inner = $is_rich ? $value : $this->projected_escape_html($value);
        return '<' . $tag . '>' . $inner . '</' . $tag . '>';
    }

    /**
     * Escapes a plain-text fragment for the projection — and nothing more.
     *
     * Deliberately NOT esc_html(). The only hazard this projection has to
     * neutralise is a literal < or > typed into a field being mistaken for a
     * real tag by the edge function's structural regexes, plus & so the result
     * stays valid HTML. esc_html() additionally encodes quotes and apostrophes,
     * which matters when a browser renders the string — and this string is never
     * rendered. It is fed to evaluate_content, whose orphan_section_detected
     * captures the text between two heading tags verbatim and echoes it back
     * into the message shown on the validation card. An ordinary French
     * apostrophe therefore reached a real user as "Contrats d&#039;entretien"
     * instead of "Contrats d'entretien" (observed on Mémoria Services, fixed in
     * 0.6.88).
     *
     * strtr() over a single map, not chained str_replace() calls: strtr makes one
     * simultaneous pass, so no replacement can be re-processed by a later one.
     * Sequential replacements would only be safe if & were handled strictly
     * first — otherwise a < already turned into &lt; gets corrupted into &amp;lt;
     * when & comes around. strtr removes that ordering trap by construction.
     *
     * @param string $value Raw field value.
     * @return string Value with the three structural characters escaped.
     */
    private function projected_escape_html($value)
    {
        return strtr((string) $value, array(
            '&' => '&amp;',
            '<' => '&lt;',
            '>' => '&gt;',
        ));
    }

    /**
     * Starts a fresh projection report.
     */
    private function projection_report_reset()
    {
        $this->projection_report = array(
            'elements'          => 0,       // widgets / elements examined
            'unknown'           => 0,       // elements of a type the extraction does not know
            'unknown_types'     => array(),
            'headings'          => 0,       // heading elements met
            'headings_resolved' => 0,       // ... whose level was resolved
            'unresolved'        => 0,       // values or references left unresolved
            'assumed'           => false,   // a builder default had to be assumed
        );
    }

    /**
     * Records one observation in the current projection report.
     *
     * @param string $key  'element', 'unknown', 'heading', 'heading_resolved',
     *                     'unresolved' or 'assumed'.
     * @param string $type Element type, for 'unknown'.
     */
    private function note_projection($key, $type = '')
    {
        if ($this->projection_report === null) {
            return;
        }

        switch ($key) {
            case 'element':          $this->projection_report['elements']++; break;
            case 'heading':          $this->projection_report['headings']++; break;
            case 'heading_resolved': $this->projection_report['headings_resolved']++; break;
            case 'unresolved':       $this->projection_report['unresolved']++; break;
            case 'assumed':          $this->projection_report['assumed'] = true; break;
            case 'unknown':
                $this->projection_report['unknown']++;
                if ($type !== '') $this->projection_report['unknown_types'][$type] = true;
                break;
        }
    }

    /**
     * Whether Elementor's widget registry can be introspected in this request.
     *
     * @return bool
     */
    private function el_introspection_available()
    {
        return did_action('elementor/loaded')
            && class_exists('\Elementor\Plugin')
            && !empty(\Elementor\Plugin::$instance)
            && !empty(\Elementor\Plugin::$instance->widgets_manager);
    }

    /**
     * Rates how faithfully the content sent for a post reflects the page, for
     * this builder and the builder version that saved it.
     *
     *   high    — every element was understood: the structural rules can be
     *             trusted on this content.
     *   partial — the page is projected, but something was not: an unknown
     *             element type, a dynamic value or reference left unresolved,
     *             an assumed builder default, or data saved by a builder
     *             release newer than the one the extraction was verified on.
     *   low     — the content does not represent the page: nothing could be
     *             projected from builder data that exists, most elements are
     *             unknown, headings exist but none could be resolved, or the
     *             builder stores its content as shortcodes whose structure is
     *             not extracted at all (Divi, WPBakery).
     *
     * Must be called right after extract_content_text() for the same post.
     *
     * @param string      $editor_type     Builder slug from detect_builder().
     * @param string|null $builder_version Version that saved the data, when known.
     * @return string 'high' | 'partial' | 'low'
     */
    private function extraction_confidence($editor_type, $builder_version)
    {
        if ($editor_type === 'divi' || $editor_type === 'wpbakery') {
            return 'low';
        }
        if ($editor_type !== 'elementor' && $editor_type !== 'bricks') {
            // Gutenberg and classic: the text comes from the renders of
            // third-party blocks and shortcodes (extract_content_text()). Where
            // renders failed or came out empty, their stored markup stands in,
            // and it can hold no text at all: the share of the content it
            // weighs sets the confidence — from a tenth partial, from half low.
            $report = $this->render_report;
            if ($this->last_extraction_path === 'rendered' && is_array($report) && $report['failed'] > 0) {
                $share = $report['total_bytes'] > 0 ? $report['failed_bytes'] / $report['total_bytes'] : 1.0;
                if ($share >= 0.5) {
                    return 'low';
                }
                if ($share >= 0.1) {
                    return 'partial';
                }
            }
            // Beaver Builder, and what rendered: post_content or its render is
            // the HTML the rules read.
            return 'high';
        }

        $report = $this->projection_report;

        if ($this->last_extraction_path !== 'projection' || $report === null) {
            return 'low';
        }

        if ($report['elements'] > 0 && $report['unknown'] * 2 > $report['elements']) {
            return 'low';
        }
        if ($report['headings'] > 0 && $report['headings_resolved'] === 0) {
            return 'low';
        }

        $partial = $report['unknown'] > 0
            || $report['unresolved'] > 0
            || $report['assumed']
            || $report['headings_resolved'] < $report['headings'];

        $verified = self::EXTRACTION_VERIFIED_VERSIONS;
        if (is_string($builder_version) && preg_match('/^(\d+)\.(\d+)/', $builder_version, $m)
            && version_compare($m[1] . '.' . $m[2], $verified[$editor_type], '>')) {
            $partial = true;
        }

        return $partial ? 'partial' : 'high';
    }

    /**
     * Returns the version of the builder that saved a post's content, when it
     * can be known.
     *
     * Elementor stamps every saved document with _elementor_version
     * (core/base/document.php:1443-1446). Bricks 2.4.1 writes no per-post
     * version, so the running theme version is the best available answer.
     *
     * @param int      $post_id        Post ID.
     * @param string   $editor_type    Builder slug.
     * @param int|null $source_post_id Content source, when not the post itself.
     * @return string|null
     */
    private function builder_content_version($post_id, $editor_type, $source_post_id = null)
    {
        if ($editor_type === 'elementor') {
            $version = (string) get_post_meta($source_post_id !== null ? (int) $source_post_id : (int) $post_id, '_elementor_version', true);
            if ($version === '' && defined('ELEMENTOR_VERSION')) {
                $version = (string) ELEMENTOR_VERSION;
            }
            return $version !== '' ? $version : null;
        }

        if ($editor_type === 'bricks') {
            return defined('BRICKS_VERSION') ? (string) BRICKS_VERSION : null;
        }

        return null;
    }

    /**
     * Builds the projected pseudo-HTML for an Elementor tree.
     *
     * Walks in document order: a widget contributes its own fragments before the
     * walk descends into any nested elements, which is what keeps a heading
     * ahead of the body text the edge function attributes to it.
     *
     * Handles both generations of Elementor data found in _elementor_data:
     *   - V3 widgets (elType 'widget', settings as plain values), described by
     *     the introspected control schema;
     *   - V4 atomic widgets (widgetType prefixed 'e-', settings stored as
     *     {"$$type", "value"} props), read by append_el_atomic_fragments().
     *     Atomic containers (elType 'e-div-block', 'e-flexbox', ...) carry
     *     their children in 'elements' like V3 containers and are walked
     *     through.
     *
     * Theme Builder templates are not followed — this projects the page, not
     * the chrome around it. Same page-only scope extract_elementor_text()
     * applies for its own reasons.
     *
     * @param array    $elements Decoded _elementor_data tree.
     * @param int|null $post_id  The post analysed, for the V3 post-title
     *                           dynamic tag; null leaves it unresolved.
     * @return string Pseudo-HTML.
     */
    private function build_elementor_projected_html($elements, $post_id = null)
    {
        $this->projection_report_reset();
        $this->projection_post_id = ($post_id !== null && (int) $post_id > 0) ? (int) $post_id : null;

        $control = $this->el_heading_tag_control();
        $parts   = array();
        $visited = array();

        $this->walk_elementor_projected_html($elements, $control, $parts, 0, $visited, array());

        return implode("\n", array_filter($parts, 'strlen'));
    }

    /**
     * Recursive helper for build_elementor_projected_html().
     *
     * @param array      $elements  Element list at the current level.
     * @param array|null $control   Discovered heading tag control, or null.
     * @param array     &$parts     Collected fragments (by reference).
     * @param int        $depth     Recursion depth (capped, malformed trees).
     * @param array     &$visited   Referenced document IDs being expanded.
     * @param array      $overrides V4 component overrides in scope, by key.
     */
    private function walk_elementor_projected_html($elements, $control, &$parts, $depth, &$visited = array(), $overrides = array())
    {
        if (!is_array($elements) || $depth > 32) {
            return;
        }

        foreach ($elements as $element) {
            if (!is_array($element)) continue;

            $el_type     = isset($element['elType']) ? (string) $element['elType'] : '';
            $widget_type = isset($element['widgetType']) ? (string) $element['widgetType'] : '';

            // A V4 collection loop (e-collection-loop) keeps its card template
            // inline: the e-collection-loop-item subtree is rendered once per
            // queried post, its headings and excerpts bound to that post through
            // dynamic tags. It is other posts' content, indexed on its own, so it
            // is not this page's text — and projecting it counted every dynamic
            // prop as unresolved. The empty-state block is shown only when the
            // query returns nothing (display:none otherwise). Both are left out,
            // which matches V3, where loop-grid renders a separate loop-item
            // document this walk never reads. Verified on memoriaservices.com/
            // conseils/ (archive template 1138: 6 rendered items, hidden empty state).
            // The same rule leaves out the other blocks the page holds but does
            // not show: see el_type_is_not_page_text().
            if ($this->el_type_is_not_page_text($el_type)) {
                continue;
            }

            if ($el_type === 'widget' && $widget_type === 'global') {
                // A global widget is a reference to the widget saved in its
                // elementor_library post. Project that widget in place, so a
                // global heading keeps its level instead of disappearing.
                $tmpl_id = $this->el_global_template_id($element);
                $data    = null;
                if ($tmpl_id > 0 && !isset($visited[$tmpl_id])) {
                    $data = json_decode($this->get_elementor_json($tmpl_id), true);
                    if (is_array($data)) {
                        $visited[$tmpl_id] = true;
                        $this->walk_elementor_projected_html($data, $control, $parts, $depth + 1, $visited, $overrides);
                        unset($visited[$tmpl_id]);
                    }
                }
                if (!is_array($data)) {
                    $this->note_projection('unresolved');
                }
            } elseif ($el_type === 'widget' && strpos($widget_type, 'e-') === 0) {
                $this->append_el_atomic_fragments($element, $control, $parts, $depth, $visited, $overrides);
            } elseif ($el_type === 'widget') {
                $this->append_el_widget_fragments($element, $control, $parts);
            }

            if (!empty($element['elements']) && is_array($element['elements'])) {
                $this->walk_elementor_projected_html($element['elements'], $control, $parts, $depth + 1, $visited, $overrides);
            }
        }
    }

    /**
     * Unwraps an Elementor V4 atomic prop into a plain PHP value.
     *
     * Every atomic setting is stored as {"$$type": <type>, "value": <value>}
     * (atomic-widgets/prop-types/concerns/has-generate.php), object props
     * nesting further wrapped props inside 'value' (object-prop-type.php).
     * Unwrapping is recursive, so an image comes out as
     * ['src' => ['id' => 12, 'alt' => '...'], 'size' => 'full'].
     *
     * Text has had five stored shapes over the 4.x releases, and raw postmeta
     * can still hold any of them — Elementor migrates a document only when it
     * is loaded (prop-type-migrations/migrations-orchestrator.php):
     *   string / html / escaped-html -> the string itself
     *   html-v2 -> {content: string|null, children: []}
     *   html-v3 -> {content: {"$$type":"string",...}|null, children: [...]}
     *
     * Returns null for what only resolves at render time: a 'dynamic' value
     * (a dynamic tag).
     *
     * @param mixed $prop      Stored prop.
     * @param array $overrides Component overrides in scope (override_key => prop).
     * @param int   $depth     Nesting guard.
     * @return mixed
     */
    private function el_atomic_value($prop, $overrides = array(), $depth = 0)
    {
        if (!is_array($prop) || $depth > 16) {
            return $prop;
        }

        if (!array_key_exists('$$type', $prop)) {
            // A plain list or map (e.g. the 'classes' id list): unwrap members.
            $out = array();
            foreach ($prop as $k => $v) {
                $out[$k] = $this->el_atomic_value($v, $overrides, $depth + 1);
            }
            return $out;
        }

        $type  = (string) $prop['$$type'];
        $value = array_key_exists('value', $prop) ? $prop['value'] : null;

        switch ($type) {
            case 'dynamic':
                return null;

            case 'overridable':
                // {override_key, origin_value} (overridable-prop-type.php:50-63):
                // a component instance may replace it by key.
                $key = (is_array($value) && isset($value['override_key']))
                    ? $this->el_atomic_value($value['override_key'], array(), $depth + 1)
                    : null;
                if (is_scalar($key) && array_key_exists((string) $key, $overrides)) {
                    return $this->el_atomic_value($overrides[(string) $key], $overrides, $depth + 1);
                }
                return $this->el_atomic_value(
                    (is_array($value) && isset($value['origin_value'])) ? $value['origin_value'] : null,
                    $overrides,
                    $depth + 1
                );

            case 'html-v2':
                return (is_array($value) && isset($value['content']) && is_string($value['content'])) ? $value['content'] : null;

            case 'html-v3':
                if (!is_array($value) || !isset($value['content'])) return null;
                $content = $this->el_atomic_value($value['content'], $overrides, $depth + 1);
                return is_string($content) ? $content : null;
        }

        return $this->el_atomic_value($value, $overrides, $depth + 1);
    }

    /**
     * Resolves an atomic 'link' prop to the href Elementor renders.
     *
     * link.destination is a union of 'url' (a string: external, or internal
     * when it points at the site) and 'query' ({id, label}: an internal post)
     * (link-prop-type.php:38-48, query-prop-type.php:18-24). Link_Transformer
     * turns a numeric destination into get_permalink()
     * (props-resolver/transformers/settings/link-transformer.php:25-29).
     *
     * @param mixed $link      Stored link prop.
     * @param array $overrides Component overrides in scope.
     * @return string|null
     */
    private function el_atomic_link_href($link, $overrides = array())
    {
        $link = $this->el_atomic_value($link, $overrides);
        if (!is_array($link) || !isset($link['destination'])) {
            return null;
        }

        $destination = $link['destination'];
        if (is_array($destination) && isset($destination['id'])) {
            $destination = $destination['id'];
        }

        if (is_numeric($destination)) {
            $permalink = function_exists('get_permalink') ? get_permalink((int) $destination) : false;
            return (is_string($permalink) && $permalink !== '') ? $permalink : null;
        }

        if (is_string($destination)) {
            $destination = trim($destination);
            return ($destination !== '' && strpos($destination, '{') === false) ? $destination : null;
        }

        return null;
    }

    /**
     * Appends one Elementor V4 atomic widget's fragments.
     *
     * Settings keys confirmed against Elementor 4.3.1
     * (modules/atomic-widgets/elements/*):
     *   e-heading   title (escaped-html), tag h1-h6 default 'h2', link
     *   e-paragraph paragraph (escaped-html), link
     *   e-button    text (escaped-html), link
     *   e-image     image {src: {id | url, alt}, size}, link
     *   e-svg       svg: svg-src {id | url} or icon {value, library}
     *   e-component component_instance {component_id, overrides}
     * escaped-html is sanitised against a per-widget inline-tag allowlist
     * (escaped-html-prop-type.php:10-33), so it is passed through as markup.
     *
     * Tabs, accordion items and list items keep no text of their own: they
     * hold child e-paragraph widgets (atomic-tab.php:159-167,
     * atomic-accordion.php:206-216), which the walk reaches as it descends.
     *
     * @param array      $element   Widget element.
     * @param array|null $control   V3 heading control, passed down to components.
     * @param array     &$parts     Collected fragments (by reference).
     * @param int        $depth     Current walk depth.
     * @param array     &$visited   Referenced document IDs being expanded.
     * @param array      $overrides Component overrides in scope.
     */
    private function append_el_atomic_fragments($element, $control, &$parts, $depth, &$visited, $overrides)
    {
        $type     = (string) $element['widgetType'];
        $settings = (isset($element['settings']) && is_array($element['settings'])) ? $element['settings'] : array();
        $href     = isset($settings['link']) ? $this->el_atomic_link_href($settings['link'], $overrides) : null;

        $this->note_projection('element');

        switch ($type) {
            case 'e-heading':
                // atomic-heading.php:64-67: enum h1-h6, default h2 when the key
                // is absent. Only a dynamic tag stays unresolved.
                $raw   = array_key_exists('tag', $settings) ? $this->el_atomic_value($settings['tag'], $overrides) : 'h2';
                $level = $this->normalize_heading_tag($raw);
                $title = isset($settings['title']) ? $this->el_atomic_value($settings['title'], $overrides) : null;
                $this->note_projection('heading');
                $this->note_projection(is_int($level) ? 'heading_resolved' : 'unresolved');
                if (is_string($title)) {
                    $this->append_projected_linked($parts, is_int($level) ? 'h' . $level : 'p', $title, true, $href);
                } elseif (isset($settings['title'])) {
                    $this->note_projection('unresolved'); // dynamic title
                }
                return;

            case 'e-paragraph':
                $text = isset($settings['paragraph']) ? $this->el_atomic_value($settings['paragraph'], $overrides) : null;
                if (is_string($text)) {
                    $this->append_projected_linked($parts, 'p', $text, true, $href);
                } elseif (isset($settings['paragraph'])) {
                    $this->note_projection('unresolved');
                }
                return;

            case 'e-button':
                $text = isset($settings['text']) ? $this->el_atomic_value($settings['text'], $overrides) : null;
                if (is_string($text)) {
                    $this->append_projected_linked($parts, 'p', $text, true, $href);
                } elseif (isset($settings['text'])) {
                    $this->note_projection('unresolved');
                }
                return;

            case 'e-image':
                $image = isset($settings['image']) ? $this->el_atomic_value($settings['image'], $overrides) : null;
                $src   = (is_array($image) && isset($image['src']) && is_array($image['src'])) ? $image['src'] : array();
                $id    = (!empty($src['id']) && is_numeric($src['id'])) ? (int) $src['id'] : 0;
                $url   = ($id > 0 && function_exists('wp_get_attachment_url')) ? (string) wp_get_attachment_url($id) : '';
                if ($url === '' && !empty($src['url']) && is_string($src['url'])) {
                    $url = $src['url'];
                }
                if ($url === '') {
                    return;
                }
                $alt = (isset($src['alt']) && is_string($src['alt']) && $src['alt'] !== '')
                    ? $src['alt']
                    : ($id > 0 ? (string) get_post_meta($id, '_wp_attachment_image_alt', true) : '');
                $img = $this->projected_img_tag($url, $alt);
                if ($href !== null) {
                    $img = '<a href="' . $this->projected_escape_attr($href) . '">' . $img . '</a>';
                }
                $parts[] = '<figure>' . $img . '</figure>';
                return;

            case 'e-svg':
                // Only an svg-src (a file) has something to point at; an icon
                // from a library is decorative markup (svg-src-prop-type.php,
                // icon-prop-type.php).
                if (!isset($settings['svg']) || !is_array($settings['svg'])
                    || !isset($settings['svg']['$$type']) || $settings['svg']['$$type'] !== 'svg-src') {
                    return;
                }
                $svg = $this->el_atomic_value($settings['svg'], $overrides);
                $id  = (is_array($svg) && !empty($svg['id']) && is_numeric($svg['id'])) ? (int) $svg['id'] : 0;
                $url = ($id > 0 && function_exists('wp_get_attachment_url')) ? (string) wp_get_attachment_url($id) : '';
                if ($url === '' && is_array($svg) && !empty($svg['url']) && is_string($svg['url'])) {
                    $url = $svg['url'];
                }
                if ($url !== '') {
                    $parts[] = '<figure>' . $this->projected_img_tag($url, '') . '</figure>';
                }
                return;

            case 'e-component':
                $this->append_el_component_fragments($settings, $control, $parts, $depth, $visited, $overrides);
                return;

            case 'e-form-label':
            case 'e-form-submit-button':
            case 'e-form-select':
                $form = $this->el_atomic_form_texts($type, $settings, $overrides);
                foreach ($form['texts'] as $text) {
                    $this->append_projected_linked($parts, 'p', $text, true, null);
                }
                if ($form['unresolved']) {
                    $this->note_projection('unresolved');
                }
                return;
        }

        // Atomic widgets with no text of their own (atomic-widgets/module.php
        // registrations, and the Elementor Pro 4.3.0 form fields whose only
        // strings are attributes: placeholder, name, value); anything else is
        // a type this extraction has never seen — third-party, Pro, or newer
        // than 4.3.1.
        if (!in_array($type, array('e-divider', 'e-youtube', 'e-self-hosted-video', 'e-form', 'e-collection-loop',
                                   'e-form-input', 'e-form-textarea', 'e-form-checkbox'), true)) {
            $this->note_projection('unknown', $type);
        }
    }

    /**
     * Resolves an e-component instance: the component post it renders and the
     * overrides in scope inside it (the enclosing ones plus the instance's own,
     * keyed by override_key). Overrides stay wrapped: el_atomic_value()
     * unwraps them where the overridable prop is read, in the definition's own
     * context. Shared by the projection and el_rendered_widgets().
     *
     * @param array $settings  e-component widget settings.
     * @param array $overrides Overrides already in scope.
     * @return array{0: int, 1: array} [component post ID or 0, scoped overrides].
     */
    private function el_component_scope($settings, array $overrides)
    {
        $instance = isset($settings['component_instance']) ? $settings['component_instance'] : null;
        $value    = (is_array($instance) && isset($instance['value']) && is_array($instance['value'])) ? $instance['value'] : array();

        $component_id = isset($value['component_id']) ? $this->el_atomic_value($value['component_id']) : null;
        if (!is_numeric($component_id) || (int) $component_id <= 0) {
            return array(0, $overrides);
        }

        $scoped = $overrides;
        $list   = isset($value['overrides']) ? $value['overrides'] : array();
        if (is_array($list) && isset($list['$$type']) && isset($list['value'])) {
            $list = $list['value'];
        }
        foreach ((is_array($list) ? $list : array()) as $item) {
            if (is_array($item) && isset($item['$$type']) && $item['$$type'] === 'override' && isset($item['value'])) {
                $item = $item['value'];
            }
            if (!is_array($item) || !isset($item['override_key']) || !array_key_exists('override_value', $item)) continue;
            $key = $this->el_atomic_value($item['override_key']);
            if (is_scalar($key)) {
                $scoped[(string) $key] = $item['override_value'];
            }
        }

        return array((int) $component_id, $scoped);
    }

    /**
     * Lists the Elementor widgets a document actually renders, following the
     * same references as the text projection: a V3 global widget renders the
     * widget saved in its library post (el_global_template_id()), a V4
     * e-component renders its component post with the instance's overrides
     * (el_component_scope()). Every other element is walked through its
     * 'elements', whatever its elType.
     *
     * Unlike the text projection, collection-loop cards are kept: their
     * buttons and images are rendered on the page, which is what CTA and media
     * detection ask about.
     *
     * Each entry is ['element' => widget, 'overrides' => V4 overrides in scope,
     * 'source' => 'page'|'global'|'component', 'source_id' => library /
     * component post ID or null] — the post an edit to that widget must target.
     *
     * @param array $elements  Decoded _elementor_data tree.
     * @param bool  $text_only Leave out V4 collection-loop card templates, as
     *                         the text projection does.
     * @return array List of entries.
     */
    private function el_rendered_widgets($elements, $text_only = false)
    {
        $out     = array();
        $visited = array();
        $this->el_collect_widgets($elements, array('source' => 'page', 'source_id' => null, 'text_only' => (bool) $text_only), array(), $out, $visited, 0);
        return $out;
    }

    /**
     * Whether an Elementor V4 element subtree is left out of the page text.
     *
     *   - e-collection-loop-item: the loop's card template, rendered once per
     *     queried post with that post's content — other posts' text;
     *   - e-collection-loop-empty-state: shown only when the query returns
     *     nothing (display:none otherwise);
     *   - e-form-success-message, e-form-error-message: shown only after a
     *     form submission; their base style is display:none (Elementor 4.3.1
     *     atomic-form/form-message/form-message.php:92, "Hidden by default").
     *
     * Shared by the projection walk and el_rendered_widgets() in text mode.
     *
     * @param string $el_type Element elType.
     * @return bool
     */
    private function el_type_is_not_page_text($el_type)
    {
        return in_array($el_type, array(
            'e-collection-loop-item', 'e-collection-loop-empty-state',
            'e-form-success-message', 'e-form-error-message',
        ), true);
    }

    /**
     * Recursive helper for el_rendered_widgets().
     */
    private function el_collect_widgets($elements, array $ctx, array $overrides, array &$out, array &$visited, $depth)
    {
        if (!is_array($elements) || $depth > 32) {
            return;
        }

        foreach ($elements as $el) {
            if (!is_array($el)) continue;

            $el_type     = isset($el['elType']) ? (string) $el['elType'] : '';
            $widget_type = isset($el['widgetType']) ? (string) $el['widgetType'] : '';

            // Text mode: what the projection leaves out as not page text (loop
            // card templates, blocks hidden by default) is left out here too.
            if (!empty($ctx['text_only']) && $this->el_type_is_not_page_text($el_type)) {
                continue;
            }

            if ($el_type === 'widget' && $widget_type === 'global') {
                $tmpl_id = $this->el_global_template_id($el);
                if ($tmpl_id > 0 && !isset($visited['g' . $tmpl_id])) {
                    $data = json_decode($this->get_elementor_json($tmpl_id), true);
                    if (is_array($data)) {
                        $visited['g' . $tmpl_id] = true;
                        $this->el_collect_widgets($data, array('source' => 'global', 'source_id' => $tmpl_id) + $ctx, $overrides, $out, $visited, $depth + 1);
                        unset($visited['g' . $tmpl_id]);
                    }
                }
                continue;
            }

            if ($el_type === 'widget' && $widget_type === 'e-component') {
                list($component_id, $scoped) = $this->el_component_scope(isset($el['settings']) ? $el['settings'] : array(), $overrides);
                if ($component_id > 0 && !isset($visited['c' . $component_id])) {
                    $data = json_decode($this->get_elementor_json($component_id), true);
                    if (is_array($data)) {
                        $visited['c' . $component_id] = true;
                        $this->el_collect_widgets($data, array('source' => 'component', 'source_id' => $component_id) + $ctx, $scoped, $out, $visited, $depth + 1);
                        unset($visited['c' . $component_id]);
                    }
                }
                continue;
            }

            if ($el_type === 'widget') {
                $out[] = array('element' => $el, 'overrides' => $overrides, 'source' => $ctx['source'], 'source_id' => $ctx['source_id']);
            }

            if (!empty($el['elements']) && is_array($el['elements'])) {
                $this->el_collect_widgets($el['elements'], $ctx, $overrides, $out, $visited, $depth + 1);
            }
        }
    }

    /**
     * Expands an Elementor V4 component instance.
     *
     * The instance stores component_instance = {component_id, overrides?}
     * (modules/components/prop-types/component-instance-prop-type.php:14-38).
     * The definition is an 'elementor_component' post (documents/component.php)
     * whose _elementor_data is read like any other document. Each override
     * {override_key, override_value} replaces the 'overridable' prop carrying
     * the same key (override-prop-type.php:47-49, overridable-prop-type.php).
     */
    private function append_el_component_fragments($settings, $control, &$parts, $depth, &$visited, $overrides)
    {
        list($component_id, $scoped) = $this->el_component_scope($settings, $overrides);
        if ($component_id === 0) {
            $this->note_projection('unresolved');
            return;
        }
        if (isset($visited[$component_id])) {
            return;
        }

        $data = json_decode($this->get_elementor_json($component_id), true);
        if (!is_array($data)) {
            $this->note_projection('unresolved'); // definition unreadable
            return;
        }

        $visited[$component_id] = true;
        $this->walk_elementor_projected_html($data, $control, $parts, $depth + 1, $visited, $scoped);
        unset($visited[$component_id]);
    }

    /**
     * Appends one Elementor widget's fragments to the projection.
     *
     * A heading widget whose level resolves to h1…h6 contributes a single
     * fragment under that tag. Everything else — including a heading whose level
     * could not be resolved — contributes paragraphs, one per editorial value,
     * repeater rows included, so the projected word counts cover the same fields
     * the analysis path already covers.
     *
     * @param array      $element Widget element.
     * @param array|null $control Discovered heading tag control, or null.
     * @param array     &$parts   Collected fragments (by reference).
     */
    private function append_el_widget_fragments($element, $control, &$parts)
    {
        $type = isset($element['widgetType']) ? (string) $element['widgetType'] : '';
        if ($type === '' || $type === 'global') {
            return;
        }

        $settings = (isset($element['settings']) && is_array($element['settings']))
            ? $element['settings']
            : array();

        $schema = $this->el_widget_schema($type);
        $kinds  = $this->el_widget_field_kinds($type);

        $this->note_projection('element');

        // The Elementor Pro form keeps its fields in a 'form-fields-repeater'
        // control the generic introspection does not walk, and its flat text
        // controls are the form's internal name and post-submit messages, not
        // page text. Read by its own reader instead.
        if ($type === 'form') {
            $form = $this->el_v3_form_texts($settings);
            foreach ($form['texts'] as $text) {
                $this->append_projected_linked($parts, 'p', $text, $this->projected_field_is_rich(array(), '', $text), null);
            }
            for ($i = 0; $i < $form['unresolved']; $i++) {
                $this->note_projection('unresolved');
            }
            if ($form['assumed']) {
                $this->note_projection('assumed');
            }
            return;
        }

        // An empty schema is a real answer ("no editorial text") only when
        // introspection could run. Without it, a type absent from the
        // hardcoded maps is simply unknown, unless it is a core widget known
        // to carry no text.
        if (empty($schema['fields']) && empty($schema['repeaters']) && !$this->el_introspection_available()
            && !in_array($type, array('image', 'spacer', 'divider', 'video', 'google_maps', 'icon', 'social-icons',
                                      'menu-anchor', 'html', 'shortcode', 'image-gallery', 'image-carousel',
                                      'sidebar', 'read-more', 'audio'), true)) {
            $this->note_projection('unknown', $type);
        }

        // Heading widgets: resolve the level once, then wrap the widget's text
        // under it. Elementor omits a setting whose value equals the control
        // default, so the introspected default IS the effective value when the
        // key is absent from settings.
        $heading_tag = null;
        if ($type === 'heading') {
            $level = false;
            if ($control !== null) {
                $raw   = array_key_exists($control['field'], $settings)
                    ? $settings[$control['field']]
                    : $control['default'];
                $level = $this->normalize_heading_tag($raw);
            }
            if (is_int($level)) {
                $heading_tag = 'h' . $level;
                $this->note_projection('heading');
                $this->note_projection('heading_resolved');
            } elseif ($level === false) {
                // Control undiscoverable or tag unresolvable: a heading whose
                // level is lost. A tag resolved to div/span/p is no heading.
                $this->note_projection('heading');
                $this->note_projection('unresolved');
            }
        }

        $emitted_heading = false;

        // Image first: image and image-box render it above their text.
        $this->append_el_v3_image($settings, $parts);

        // The widget's own link (heading, button, icon-box, image-box, ...)
        // wraps its first text fragment, which is the element Elementor
        // renders inside the <a>.
        // On the image widget that link belongs to the image (link_to), already
        // emitted above — linking the caption too would count it twice.
        $href        = ($type === 'image') ? null : $this->el_v3_link_href(isset($settings['link']) ? $settings['link'] : null);
        $parts_count = count($parts);

        // A V3 field bound to a dynamic tag keeps a stale static value in its
        // own key, while the tag lives under __dynamic__[field] and replaces
        // it at render time (Controls_Stack::parse_dynamic_settings). The stale
        // value is never projected: the post-title tag is resolved to the
        // analysed post's title, any other tag counts as unresolved — the same
        // as a dynamic V4 prop.
        $dynamic = (isset($settings['__dynamic__']) && is_array($settings['__dynamic__'])) ? $settings['__dynamic__'] : array();

        foreach ($schema['fields'] as $field) {
            $value = isset($settings[$field]) ? $settings[$field] : null;
            if (!empty($dynamic[$field])) {
                $value = $this->el_v3_dynamic_text($dynamic[$field]);
                if ($value === null) {
                    $this->note_projection('unresolved');
                    continue;
                }
            }
            if (empty($value) || !is_string($value)) continue;

            $is_rich = $this->projected_field_is_rich($kinds, $field, $value);

            // Only the first text field of a heading widget becomes the heading
            // itself; any secondary field stays a paragraph.
            $tag = ($heading_tag !== null && !$emitted_heading) ? $heading_tag : 'p';

            // A rich value that already carries its own anchor is not wrapped
            // again: nested anchors would count the same link twice.
            $link = (count($parts) === $parts_count && stripos($value, '<a ') === false) ? $href : null;
            $this->append_projected_linked($parts, $tag, $value, $is_rich, $link);

            if (count($parts) > $parts_count && $tag === $heading_tag) $emitted_heading = true;
        }

        foreach ($schema['repeaters'] as $repeater_key => $sub_fields) {
            if (empty($settings[$repeater_key]) || !is_array($settings[$repeater_key])) continue;

            foreach ($settings[$repeater_key] as $row) {
                if (!is_array($row)) continue;

                // Row-level link (icon-list items): wraps the row's first text.
                $row_href  = $this->el_v3_link_href(isset($row['link']) ? $row['link'] : null);
                $row_start = count($parts);

                foreach ($sub_fields as $sub_field) {
                    // Repeater rows carry their own __dynamic__ map.
                    $value = isset($row[$sub_field]) ? $row[$sub_field] : null;
                    if (!empty($row['__dynamic__'][$sub_field])) {
                        $value = $this->el_v3_dynamic_text($row['__dynamic__'][$sub_field]);
                        if ($value === null) {
                            $this->note_projection('unresolved');
                            continue;
                        }
                    }
                    if (empty($value) || !is_string($value)) continue;
                    $link = (count($parts) === $row_start && stripos($value, '<a ') === false) ? $row_href : null;
                    $this->append_projected_linked(
                        $parts,
                        'p',
                        $value,
                        $this->projected_field_is_rich($kinds, $sub_field, $value),
                        $link
                    );
                }
            }
        }
    }

    /**
     * Resolves an Elementor V3 URL control to the href it renders.
     *
     * Stored shape: {url, is_external, nofollow, custom_attributes}
     * (includes/controls/url.php:45-51). The url is kept as typed — absolute or
     * relative, internal or external — which is how evaluate_content already
     * reads Gutenberg hrefs. A dynamic link lives under __dynamic__ and leaves
     * 'url' empty; a value still carrying a {token} is not a real URL.
     * Shared with V4 and Bricks through append_projected_linked().
     *
     * @param mixed $link Stored URL control.
     * @return string|null
     */
    private function el_v3_link_href($link)
    {
        if (!is_array($link) || !isset($link['url']) || !is_string($link['url'])) {
            return null;
        }
        $url = trim($link['url']);
        return ($url !== '' && strpos($url, '{') === false) ? $url : null;
    }

    /**
     * Projects an Elementor V3 image setting as <figure><img></figure>.
     *
     * Covers every widget whose 'image' is a MEDIA control {id, url, alt?}
     * (includes/controls/media.php:46-51): image, image-box, testimonial ....
     * The alt comes from the value for "insert from URL" images, else from the
     * attachment (media.php:478-495). On the image widget, link_to 'custom'
     * links to 'link', 'file' to the image itself (widgets/image.php:131-222).
     *
     * @param array  $settings Widget settings.
     * @param array &$parts    Collected fragments (by reference).
     */
    private function append_el_v3_image($settings, &$parts)
    {
        $image = (isset($settings['image']) && is_array($settings['image'])) ? $settings['image'] : array();
        $id    = (!empty($image['id']) && is_numeric($image['id'])) ? (int) $image['id'] : 0;

        $src = '';
        if (!empty($image['url']) && is_string($image['url'])) {
            $src = $image['url'];
        } elseif ($id > 0 && function_exists('wp_get_attachment_url')) {
            $src = (string) wp_get_attachment_url($id);
        }
        if ($src === '' || strpos($src, '{') !== false) {
            return;
        }

        if (isset($image['alt']) && is_string($image['alt']) && $image['alt'] !== '') {
            $alt = $image['alt'];
        } else {
            $alt = $id > 0 ? (string) get_post_meta($id, '_wp_attachment_image_alt', true) : '';
        }

        $img     = $this->projected_img_tag($src, $alt);
        $link_to = isset($settings['link_to']) ? (string) $settings['link_to'] : '';
        $href    = null;
        if ($link_to === 'custom') {
            $href = $this->el_v3_link_href(isset($settings['link']) ? $settings['link'] : null);
        } elseif ($link_to === 'file') {
            $href = $src;
        }
        if ($href !== null) {
            $img = '<a href="' . $this->projected_escape_attr($href) . '">' . $img . '</a>';
        }

        $parts[] = '<figure>' . $img . '</figure>';
    }

    /**
     * Builds the projected pseudo-HTML for a Bricks tree.
     *
     * STORED SHAPE (confirmed against Bricks 2.4.1)
     * A flat list of {id, name, parent, children, settings} entries. Bricks does
     * NOT render that list in array order: Frontend::render_data() renders only
     * the root elements (empty 'parent') in list order, and each element then
     * renders its 'children' ID list in that order (frontend.php:934-973,
     * 807-841). The projection walks the same way, so its document order is the
     * rendered order, not the storage order.
     *
     * Headings, rich text, buttons, links, images, SVG files, the repeater-based
     * elements (list, accordion, tabs, testimonials, pricing tables), component
     * instances and 'template' references are all projected. Links resolve the
     * way Element::set_link_attributes() resolves them (base.php:2433-2665): an
     * internal postId becomes its permalink, an external url is kept as typed,
     * so evaluate_content can tell internal from external by domain as it does
     * for Gutenberg.
     *
     * @param array $elements Decoded Bricks element list.
     * @return string Pseudo-HTML.
     */
    private function build_bricks_projected_html($elements)
    {
        if (!is_array($elements)) {
            return '';
        }

        $this->projection_report_reset();

        $control = $this->bricks_heading_tag_control();
        if ($control === null) {
            // Bricks classes unavailable (theme inactive in this request). The
            // heading control is confirmed from the Bricks 2.4.1 source: key
            // 'tag', element default 'h3' (heading.php:11, 39-54). A theme style
            // can change that default, which only introspection can see.
            $control = array('field' => 'tag', 'default' => 'h3', 'assumed' => true);
        }

        $parts = array();

        // Render order, components (with overrides and slots) and inlined
        // templates all come from the shared collector.
        foreach ($this->bricks_rendered_elements($elements) as $entry) {
            $this->append_bricks_element_fragments($entry['element'], $control, $parts);
        }

        return implode("\n", array_filter($parts, 'strlen'));
    }

    /**
     * Lists the Bricks elements a page actually renders, in render order, each
     * with the document it really lives in.
     *
     * Single source of truth for everything that needs "what does this page
     * show": the text projection, CTA and media detection, get_blocks and the
     * location map. It follows the same rules as Bricks' renderer:
     *   - root elements (empty 'parent') in list order, then each element's
     *     'children' list (Frontend::render_data / render_children,
     *     frontend.php:934-973, 807-841) — an element whose parent is missing is
     *     never rendered and never listed;
     *   - a component instance ('cid') renders its definition from the
     *     'bricks_components' option, with the instance's property values —
     *     or their defaults — written into the connected settings
     *     (Helpers::get_component_instance, helpers.php:2213-2260);
     *   - a 'slot' element inside that definition renders the page elements the
     *     instance lists under slotChildren[slot id] (elements/slot.php:37-54);
     *   - a 'template' element renders another template post's elements inline
     *     (template.php:17-40).
     *
     * Each entry is ['element' => array, 'source' => 'page'|'template'|'component',
     * 'source_id' => int|string|null]: 'template' carries the template post ID,
     * 'component' the component id — where that element must be edited.
     *
     * @param array $elements Flat Bricks element list of the page (or area).
     * @return array List of entries.
     */
    private function bricks_rendered_elements($elements)
    {
        $out     = array();
        $visited = array();
        $this->bricks_collect_list($elements, array('source' => 'page', 'source_id' => null), $out, $visited, 0, '', null);
        return $out;
    }

    /**
     * Walks one Bricks element list (page, template or component definition).
     *
     * @param array      $elements  Flat element list.
     * @param array      $ctx       ['source', 'source_id'] of this list.
     * @param array     &$out       Collected entries.
     * @param array     &$visited   Templates / components being expanded (cycle guard).
     * @param int        $ref_depth Depth of template / component references.
     * @param string     $root_id   When set, walk only the subtree under this ID.
     * @param array|null $slot      For a component definition: the instance, and
     *                              the page list its slot children live in.
     */
    private function bricks_collect_list($elements, array $ctx, array &$out, array &$visited, $ref_depth, $root_id, $slot)
    {
        if (!is_array($elements) || $ref_depth > 8) {
            return;
        }

        $by_id = array();
        foreach ($elements as $el) {
            if (is_array($el) && isset($el['id']) && is_scalar($el['id'])) {
                $by_id[(string) $el['id']] = $el;
            }
        }

        $roots = array();
        if ($root_id !== '') {
            if (isset($by_id[$root_id])) {
                $roots[] = $by_id[$root_id];
            }
        } else {
            // Same root test as Bricks itself: ! empty( $element['parent'] ),
            // so 0, "0" and '' all mark a root element.
            foreach ($elements as $el) {
                if (is_array($el) && empty($el['parent'])) {
                    $roots[] = $el;
                }
            }
        }

        $seen = array();
        foreach ($roots as $root) {
            $this->bricks_collect_element($root, $by_id, $ctx, $out, $visited, $seen, $ref_depth, 0, $slot);
        }
    }

    /**
     * Collects one Bricks element and what it renders.
     */
    private function bricks_collect_element($el, array $by_id, array $ctx, array &$out, array &$visited, array &$seen, $ref_depth, $tree_depth, $slot)
    {
        if (!is_array($el) || $tree_depth > 64) {
            return;
        }

        $id = (isset($el['id']) && is_scalar($el['id'])) ? (string) $el['id'] : '';
        if ($id !== '') {
            if (isset($seen[$id])) return; // malformed parent/children cycle
            $seen[$id] = true;
        }

        // Component instance: its content lives in the component definition.
        if (!empty($el['cid']) && is_scalar($el['cid'])) {
            $this->bricks_collect_component($el, $by_id, $ctx, $out, $visited, $ref_depth);
            return;
        }

        $name = isset($el['name']) ? (string) $el['name'] : '';

        // Slot inside a component definition: renders the instance's slot
        // children, which live in the page (or area) list.
        if ($name === 'slot' && is_array($slot)) {
            $children = (isset($slot['instance']['slotChildren'][$id]) && is_array($slot['instance']['slotChildren'][$id]))
                ? $slot['instance']['slotChildren'][$id]
                : array();
            $slot_seen = array();
            foreach ($children as $child_id) {
                if (is_scalar($child_id) && isset($slot['by_id'][(string) $child_id])) {
                    $this->bricks_collect_element($slot['by_id'][(string) $child_id], $slot['by_id'], $slot['ctx'], $out, $visited, $slot_seen, $ref_depth, $tree_depth + 1, $slot['outer']);
                }
            }
            return;
        }

        // 'template' element: the referenced template post renders inline.
        if ($name === 'template') {
            $tmpl_id = isset($el['settings']['template']) ? (int) $el['settings']['template'] : 0;
            if ($tmpl_id > 0 && !isset($visited['tpl:' . $tmpl_id])) {
                $tmpl = $this->get_bricks_elements($tmpl_id, 'content');
                if (empty($tmpl)) $tmpl = $this->get_bricks_elements($tmpl_id, 'header');
                if (empty($tmpl)) $tmpl = $this->get_bricks_elements($tmpl_id, 'footer');
                $visited['tpl:' . $tmpl_id] = true;
                $this->bricks_collect_list($tmpl, array('source' => 'template', 'source_id' => $tmpl_id), $out, $visited, $ref_depth + 1, '', null);
                unset($visited['tpl:' . $tmpl_id]);
            }
            return;
        }

        $out[] = array('element' => $el, 'source' => $ctx['source'], 'source_id' => $ctx['source_id']);

        if (!empty($el['children']) && is_array($el['children'])) {
            foreach ($el['children'] as $child_id) {
                if (is_scalar($child_id) && isset($by_id[(string) $child_id])) {
                    $this->bricks_collect_element($by_id[(string) $child_id], $by_id, $ctx, $out, $visited, $seen, $ref_depth, $tree_depth + 1, $slot);
                }
            }
        }
    }

    /**
     * Expands a Bricks component instance.
     *
     * Definitions live in the 'bricks_components' option as
     * {id, elements, properties} (database.php:1414; converter.php:61-78), and
     * the definition's root element carries the component id. An instance
     * stores its property values in 'properties' keyed by property id; each
     * property writes its instance value — or its default — into the settings
     * keys listed under 'connections' (Helpers::get_component_instance,
     * helpers.php:2213-2260). The same substitution is applied here before the
     * definition is walked.
     */
    private function bricks_collect_component($el, array $page_by_id, array $page_ctx, array &$out, array &$visited, $ref_depth)
    {
        $cid = (string) $el['cid'];
        if (isset($visited['cid:' . $cid])) {
            return;
        }

        $component = null;
        $all       = get_option('bricks_components', array());
        if (is_array($all)) {
            foreach ($all as $candidate) {
                if (is_array($candidate) && isset($candidate['id']) && (string) $candidate['id'] === $cid) {
                    $component = $candidate;
                    break;
                }
            }
        }

        // Bricks skips an instance whose component no longer exists
        // (frontend.php:963-965) — nothing is rendered, nothing is collected.
        if ($component === null || empty($component['elements']) || !is_array($component['elements'])) {
            return;
        }

        $elements       = $component['elements'];
        $instance_props = (isset($el['properties']) && is_array($el['properties'])) ? $el['properties'] : array();
        $props          = (isset($component['properties']) && is_array($component['properties'])) ? $component['properties'] : array();

        foreach ($props as $prop) {
            if (!is_array($prop) || !isset($prop['id']) || !is_scalar($prop['id'])) continue;

            $value = (isset($instance_props[$prop['id']]) && $instance_props[$prop['id']] !== '')
                ? $instance_props[$prop['id']]
                : (isset($prop['default']) ? $prop['default'] : '');

            // A 'parent:' reference resolves against an enclosing instance at
            // render time only — leave the definition's own value in place.
            if (is_string($value) && strpos($value, 'parent:') === 0) continue;
            if ($value === '') continue;

            $connections = (isset($prop['connections']) && is_array($prop['connections'])) ? $prop['connections'] : array();
            foreach ($connections as $target_id => $setting_keys) {
                if (!is_array($setting_keys)) continue;
                foreach ($elements as $i => $child) {
                    if (!is_array($child) || !isset($child['id']) || (string) $child['id'] !== (string) $target_id) continue;
                    foreach ($setting_keys as $setting_key) {
                        if (is_string($setting_key) && $setting_key !== '') {
                            $elements[$i]['settings'][$setting_key] = $value;
                        }
                    }
                }
            }
        }

        $slot = array('instance' => $el, 'by_id' => $page_by_id, 'ctx' => $page_ctx, 'outer' => null);

        $visited['cid:' . $cid] = true;
        $this->bricks_collect_list($elements, array('source' => 'component', 'source_id' => $cid), $out, $visited, $ref_depth + 1, $cid, $slot);
        unset($visited['cid:' . $cid]);
    }

    /**
     * Bricks elements that carry no editorial text of their own: layout
     * wrappers, decorative or technical elements, and nestable parents whose
     * text lives in child elements. Recognised, so they are not mistaken for
     * unknown elements, but contribute no fragment.
     *
     * @return string[]
     */
    private function bricks_textless_elements()
    {
        return array(
            'section', 'container', 'block', 'div', 'slot',
            'accordion-nested', 'tabs-nested', 'slider-nested', 'nav-nested',
            'dropdown', 'offcanvas', 'toggle', 'toggle-mode',
            'icon', 'divider', 'video', 'audio', 'map', 'map-leaflet', 'map-connector',
            'code', 'html', 'shortcode', 'logo', 'social-icons', 'back-to-top',
            'image-gallery', 'carousel', 'slider', 'file', 'facebook-page', 'instagram-feed',
            'nav-menu', 'search', 'sidebar', 'wordpress', 'pagination', 'breadcrumbs',
            'query-results-summary', 'posts', 'related-posts', 'post-content',
            'post-title', 'post-excerpt', 'post-meta', 'post-sharing', 'post-author',
            'post-comments', 'post-taxonomy', 'post-navigation', 'post-reading-time',
            'post-reading-progress-bar', 'post-toc', 'rating', 'countdown', 'counter',
            'progress-bar', 'pie-chart', 'animated-typing', 'team-members',
            'form', 'form-checkbox',
        );
    }

    /**
     * Repeater-based Bricks elements: repeater key => sub-fields, each flagged
     * rich (editor control, HTML) or plain. Confirmed against Bricks 2.4.1:
     * list.php:46-90, accordion.php:30-67, tabs.php:29-75,
     * testimonials.php:56-91, pricing-tables.php:24 and its render keys.
     *
     * @return array<string, array{key: string, fields: array<string,bool>, link: string|null}>
     */
    private function bricks_repeater_elements()
    {
        return array(
            'list'           => array('key' => 'items', 'link' => 'link',
                                      'fields' => array('title' => false, 'meta' => false, 'description' => false)),
            'accordion'      => array('key' => 'accordions', 'link' => null,
                                      'fields' => array('title' => false, 'subtitle' => false, 'content' => true)),
            'tabs'           => array('key' => 'tabs', 'link' => null,
                                      'fields' => array('title' => false, 'content' => true)),
            'testimonials'   => array('key' => 'items', 'link' => null,
                                      'fields' => array('content' => false, 'name' => false, 'title' => false)),
            'pricing-tables' => array('key' => 'pricingTables', 'link' => 'buttonLink',
                                      'fields' => array('title' => false, 'subtitle' => false, 'features' => false,
                                                        'buttonText' => false, 'additionalInfo' => false)),
        );
    }

    /**
     * Appends one Bricks element's own fragments (children are walked by the
     * caller).
     */
    private function append_bricks_element_fragments($el, $control, &$parts)
    {
        $type     = isset($el['name']) ? (string) $el['name'] : '';
        $settings = (isset($el['settings']) && is_array($el['settings'])) ? $el['settings'] : array();

        if ($type === '') {
            return;
        }

        $this->note_projection('element');

        switch ($type) {
            case 'heading':
                $raw = array_key_exists($control['field'], $settings) ? $settings[$control['field']] : $control['default'];
                if (!array_key_exists($control['field'], $settings) && !empty($control['assumed'])) {
                    $this->note_projection('assumed');
                }
                if (is_string($raw) && strtolower(trim($raw)) === 'custom') {
                    $raw = isset($settings['customTag']) ? $settings['customTag'] : null;
                }
                $level = $this->normalize_heading_tag($raw);
                $tag   = is_int($level) ? 'h' . $level : 'p';
                if ($level !== null) {
                    $this->note_projection('heading');
                    $this->note_projection(is_int($level) ? 'heading_resolved' : 'unresolved');
                }
                $text  = (isset($settings['text']) && is_string($settings['text'])) ? $settings['text'] : '';
                $this->append_projected_linked($parts, $tag, $text, false, $this->resolve_bricks_link(isset($settings['link']) ? $settings['link'] : null));
                return;

            case 'text-basic':
                // Tag options are div/p/span/figcaption/address/figure/custom
                // (text-basic.php:24-41); only a custom h1-h6 carries structure.
                $level = null;
                if (isset($settings['tag']) && $settings['tag'] === 'custom' && isset($settings['customTag'])) {
                    $level = $this->normalize_heading_tag($settings['customTag']);
                }
                $tag  = is_int($level) ? 'h' . $level : 'p';
                $text = (isset($settings['text']) && is_string($settings['text'])) ? $settings['text'] : '';
                $this->append_projected_linked($parts, $tag, $text, false, $this->resolve_bricks_link(isset($settings['link']) ? $settings['link'] : null));
                return;

            case 'text':
                // "Rich text": HTML in 'text' (text.php:33-36).
                if (isset($settings['text']) && is_string($settings['text'])) {
                    $fragment = $this->wrap_projected_fragment($settings['text'], 'p', true);
                    if ($fragment !== '') $parts[] = $fragment;
                }
                return;

            case 'button':
            case 'text-link':
                $text = (isset($settings['text']) && is_string($settings['text'])) ? $settings['text'] : '';
                $this->append_projected_linked($parts, 'p', $text, false, $this->resolve_bricks_link(isset($settings['link']) ? $settings['link'] : null));
                return;

            case 'icon-box':
            case 'alert':
                // 'content' is an editor control on both (icon-box.php:256-262, alert.php:16-37).
                if (isset($settings['content']) && is_string($settings['content'])) {
                    $fragment = $this->wrap_projected_fragment($settings['content'], 'p', true);
                    if ($fragment !== '') $parts[] = $fragment;
                }
                return;

            case 'image':
                $this->append_bricks_image($settings, $parts);
                return;

            case 'svg':
                $this->append_bricks_svg($settings, $parts);
                return;

        }

        $repeaters = $this->bricks_repeater_elements();
        if (isset($repeaters[$type])) {
            $spec = $repeaters[$type];
            $rows = (isset($settings[$spec['key']]) && is_array($settings[$spec['key']])) ? $settings[$spec['key']] : array();
            foreach ($rows as $row) {
                if (!is_array($row)) continue;
                $link = ($spec['link'] !== null && isset($row[$spec['link']])) ? $this->resolve_bricks_link($row[$spec['link']]) : null;
                $linked = false;
                foreach ($spec['fields'] as $field => $is_rich) {
                    if (!isset($row[$field]) || !is_string($row[$field])) continue;
                    // A row's link wraps its first plain text, as rendered.
                    if ($link !== null && !$linked && !$is_rich) {
                        $this->append_projected_linked($parts, 'p', $row[$field], false, $link);
                        $linked = true;
                        continue;
                    }
                    $fragment = $this->wrap_projected_fragment($row[$field], 'p', $is_rich);
                    if ($fragment !== '') $parts[] = $fragment;
                }
            }
            return;
        }

        if (in_array($type, $this->bricks_textless_elements(), true)) {
            return;
        }

        $this->note_projection('unknown', $type);

        // Unknown element (third-party or newer than 2.4.1): the historical
        // generic keys, kind decided by introspection when available.
        $kinds = $this->bricks_element_field_kinds($type);
        foreach (array('text', 'content', 'heading', 'title', 'description', 'caption') as $field) {
            if (empty($settings[$field]) || !is_string($settings[$field])) continue;
            $fragment = $this->wrap_projected_fragment(
                $settings[$field],
                'p',
                $this->projected_field_is_rich($kinds, $field, $settings[$field])
            );
            if ($fragment !== '') $parts[] = $fragment;
        }
    }

    /**
     * Projects a Bricks image element as <figure><img></figure>.
     *
     * Stored shape: image = {id, filename, size, url} or {external, url, ...}
     * (image.php:70-72, 1428-1444). With an id, Bricks renders through
     * wp_get_attachment_image(), so the attachment's own alt applies unless
     * 'altText' overrides it (image.php:188-194, 878-879). Caption: 'caption'
     * none/attachment/custom with 'captionCustom' (image.php:206-219).
     */
    private function append_bricks_image($settings, &$parts)
    {
        $image = (isset($settings['image']) && is_array($settings['image'])) ? $settings['image'] : array();
        $id    = !empty($image['id']) ? (int) $image['id'] : 0;

        $src = '';
        if ($id > 0 && function_exists('wp_get_attachment_url')) {
            $src = (string) wp_get_attachment_url($id);
        }
        if ($src === '' && !empty($image['url']) && is_string($image['url'])) {
            $src = $image['url'];
        }
        if ($src === '' || strpos($src, '{') !== false) {
            return; // no image, or a dynamic-data source unresolvable here
        }

        if (isset($settings['altText']) && is_string($settings['altText'])) {
            $alt = $settings['altText'];
        } else {
            $alt = $id > 0 ? (string) get_post_meta($id, '_wp_attachment_image_alt', true) : '';
        }

        $caption = '';
        $source  = isset($settings['caption']) ? $settings['caption'] : 'none';
        if ($source === 'custom' && isset($settings['captionCustom']) && is_string($settings['captionCustom'])) {
            $caption = $settings['captionCustom'];
        } elseif ($source === 'attachment' && $id > 0 && function_exists('wp_get_attachment_caption')) {
            $caption = (string) wp_get_attachment_caption($id);
        }

        $img = $this->projected_img_tag($src, $alt);
        if (isset($settings['link']) && $settings['link'] === 'url' && isset($settings['url'])) {
            $href = $this->resolve_bricks_link($settings['url']);
            if ($href !== null) {
                $img = '<a href="' . $this->projected_escape_attr($href) . '">' . $img . '</a>';
            }
        }

        $parts[] = '<figure>' . $img
            . (trim($caption) !== '' ? '<figcaption>' . $this->projected_escape_html($caption) . '</figcaption>' : '')
            . '</figure>';
    }

    /**
     * Projects a Bricks SVG element when it points at a file.
     *
     * 'source' is '' / 'file' (default), 'dynamicData', 'code' or 'iconSet'
     * (svg.php:21-32, 153); a file is {id, url} (svg.php:158-160). Inline code
     * and icon sets are decorative markup with no file and contribute nothing.
     */
    private function append_bricks_svg($settings, &$parts)
    {
        $source = isset($settings['source']) ? (string) $settings['source'] : '';
        if ($source !== '' && $source !== 'file') {
            return;
        }

        $file = (isset($settings['file']) && is_array($settings['file'])) ? $settings['file'] : array();
        $src  = '';
        if (!empty($file['id']) && function_exists('wp_get_attachment_url')) {
            $src = (string) wp_get_attachment_url((int) $file['id']);
        }
        if ($src === '' && !empty($file['url']) && is_string($file['url'])) {
            $src = $file['url'];
        }
        if ($src === '') {
            return;
        }

        $alt = !empty($file['id']) ? (string) get_post_meta((int) $file['id'], '_wp_attachment_image_alt', true) : '';
        $parts[] = '<figure>' . $this->projected_img_tag($src, $alt) . '</figure>';
    }

    /**
     * Resolves a Bricks link control to the href Bricks would render.
     *
     * Mirrors Element::set_link_attributes() (base.php:2433-2665):
     *   internal + postId      → permalink (internal destination)
     *   external + url         → the url as typed (external, or internal when
     *                            it points at the site itself)
     *   taxonomy + "tax::id"   → term link
     *   media + mediaData.id   → attachment URL
     * Dynamic-data URLs ({post_url}…), meta links and lightboxes resolve only at
     * render time and return null: no href is better than a wrong one.
     *
     * @param mixed $link Stored link control value.
     * @return string|null
     */
    private function resolve_bricks_link($link)
    {
        if (!is_array($link) || empty($link['type'])) {
            return null;
        }

        $url = null;
        switch ((string) $link['type']) {
            case 'internal':
                if (!empty($link['postId']) && function_exists('get_permalink')) {
                    $permalink = get_permalink((int) $link['postId']);
                    $url = is_string($permalink) ? $permalink : null;
                }
                break;

            case 'external':
                if (isset($link['url']) && is_string($link['url'])) {
                    $url = trim($link['url']);
                }
                break;

            case 'taxonomy':
                if (!empty($link['term']) && is_string($link['term']) && strpos($link['term'], '::') !== false
                    && function_exists('get_term_link')) {
                    list($taxonomy, $term_id) = explode('::', $link['term'], 2);
                    $term_link = get_term_link((int) $term_id, $taxonomy);
                    $url = is_string($term_link) ? $term_link : null;
                }
                break;

            case 'media':
                if (!empty($link['mediaData']['id']) && function_exists('wp_get_attachment_url')) {
                    $media = wp_get_attachment_url((int) $link['mediaData']['id']);
                    $url = is_string($media) ? $media : null;
                }
                break;
        }

        if ($url === null || $url === '' || strpos($url, '{') !== false) {
            return null;
        }
        return $url;
    }

    /**
     * Appends a fragment, wrapping its content in an anchor when a link
     * resolved: <tag><a href="…">text</a></tag>, the shape Gutenberg produces
     * and the one evaluate_content's href scan reads links from.
     *
     * @param array      &$parts  Collected fragments (by reference).
     * @param string      $tag    'h1'…'h6' or 'p'.
     * @param string      $value  Fragment text.
     * @param bool        $is_rich Whether $value already carries markup.
     * @param string|null $href   Resolved link, or null.
     */
    private function append_projected_linked(&$parts, $tag, $value, $is_rich, $href)
    {
        $fragment = $this->wrap_projected_fragment($value, $tag, $is_rich);
        if ($fragment === '') {
            return;
        }

        if ($href !== null) {
            $open     = '<' . $tag . '>';
            $inner    = substr($fragment, strlen($open), -strlen('</' . $tag . '>'));
            $fragment = $open . '<a href="' . $this->projected_escape_attr($href) . '">' . $inner . '</a></' . $tag . '>';
        }

        $parts[] = $fragment;
    }

    /**
     * Builds a projected <img> tag.
     */
    private function projected_img_tag($src, $alt)
    {
        return '<img src="' . $this->projected_escape_attr($src) . '" alt="' . $this->projected_escape_attr((string) $alt) . '">';
    }

    /**
     * Escapes a value placed inside a double-quoted attribute of the
     * projection: the three structural characters of projected_escape_html()
     * plus the double quote that would close the attribute. Apostrophes stay
     * untouched for the same reason as there.
     *
     * @param string $value Raw value.
     * @return string
     */
    private function projected_escape_attr($value)
    {
        return strtr((string) $value, array(
            '&' => '&amp;',
            '<' => '&lt;',
            '>' => '&gt;',
            '"' => '&quot;',
        ));
    }

    /**
     * Projects patched builder data to the pseudo-HTML the evaluate_content edge
     * function needs for its dry_run simulation.
     *
     * @param array    $data    Decoded patched builder tree.
     * @param string   $editor  'elementor' or 'bricks'.
     * @param int|null $post_id The post the tree belongs to (Elementor V3
     *                          post-title dynamic tag).
     * @return string|null Pseudo-HTML, or null when the editor is unknown, the
     *                     data is not a tree, or the projection came out empty.
     */
    private function build_builder_projected_html($data, $editor, $post_id = null)
    {
        if (!is_array($data)) {
            return null;
        }

        if ($editor === 'elementor') {
            $html = $this->build_elementor_projected_html($data, $post_id);
        } elseif ($editor === 'bricks') {
            $html = $this->build_bricks_projected_html($data);
        } else {
            return null;
        }

        return $html === '' ? null : $html;
    }

    /**
     * Detects whether a post's body content contains at least one image or video,
     * using builder-aware inspection rather than a naive HTML tag scan.
     *
     * Each builder stores media differently:
     *   - Elementor / Bricks : JSON meta — walk the element tree for media widget types.
     *   - Gutenberg           : block comment markers in post_content.
     *   - Divi / WPBakery    : shortcode patterns in post_content.
     *   - Beaver Builder      : renders to post_content HTML — scan for <img>/<figure>.
     *   - Classic / default   : scan post_content for <img>/<figure>.
     *
     * Note: featured_image_id is intentionally excluded — this method only covers
     * media embedded in the body content, not the thumbnail field.
     *
     * @param int    $post_id      WordPress post ID.
     * @param string $post_content Raw post_content field value.
     * @param string $builder      Builder identifier from detect_builder().
     * @return bool True if at least one image or video element is found.
     */
    private function detect_has_media($post_id, $post_content, $builder, $source_post_id = null)
    {
        // The post's own content only. Theme Builder and header/footer
        // templates are not read: what they add to the published page is
        // read on the page itself (rendered_has_media, scrape_rendered_page()),
        // where a header logo no longer counts as media of every post.
        switch ($builder) {

            case 'elementor':
                // Scan the post's own _elementor_data JSON first.
                // When a source override is set (e.g. Posts Archive template),
                // read from the template instead so detection matches the real content.
                $el_post_id = ($source_post_id !== null) ? $source_post_id : $post_id;
                $json = $this->get_elementor_json($el_post_id);
                if ($this->json_has_media_url($json)) {
                    return true;
                }
                // What the page renders, through global widgets and V4 components
                // too: an image they carry lives in another post the URL scan above
                // never reads, and a V4 e-image picked from the library stores an
                // attachment id and no URL (image-src-prop-type.php: id XOR url).
                $decoded = json_decode($json, true);
                if (is_array($decoded) && $this->elementor_has_atomic_media($decoded)) {
                    return true;
                }
                return false;

            case 'bricks':
                // The page's own elements.
                $lists = array($this->get_bricks_elements($post_id, 'content'));
                foreach ($lists as $elements) {
                    // What the page renders — components with their overrides and
                    // slots, inlined templates, no orphan — from the same
                    // collector as the text projection. Per element: a URL scan of
                    // its settings, plus the media elements themselves, since an
                    // image picked from the library can carry an id without a URL.
                    foreach ($this->bricks_rendered_elements($elements) as $entry) {
                        $el = $entry['element'];
                        if ($this->json_has_media_url((string) wp_json_encode(isset($el['settings']) ? $el['settings'] : array()))) {
                            return true;
                        }
                        if (!is_array($el) || empty($el['name'])) continue;
                        $name     = (string) $el['name'];
                        $settings = (isset($el['settings']) && is_array($el['settings'])) ? $el['settings'] : array();
                        if (in_array($name, array('video', 'image-gallery', 'carousel', 'slider', 'audio'), true)) {
                            return true;
                        }
                        if ($name === 'image' && !empty($settings['image']) && is_array($settings['image'])
                            && (!empty($settings['image']['id']) || !empty($settings['image']['url']))) {
                            return true;
                        }
                        if ($name === 'svg' && !empty($settings['file']['id'])) {
                            return true;
                        }
                    }
                }
                return false;

            case 'gutenberg':
                // Block comment markers cover explicit image/video blocks.
                // Background images on Cover blocks render as inline styles —
                // check for common URL patterns inside wp:cover attributes.
                return strpos($post_content, '<!-- wp:image') !== false
                    || strpos($post_content, '<!-- wp:video') !== false
                    || strpos($post_content, '<!-- wp:gallery') !== false
                    || strpos($post_content, '<!-- wp:cover') !== false
                    || strpos($post_content, '<!-- wp:media-text') !== false
                    || strpos($post_content, '<img') !== false
                    || strpos($post_content, '<figure') !== false;

            case 'divi':
                // Named media shortcodes.
                $divi_media = array(
                    '[et_pb_image', '[et_pb_video', '[et_pb_gallery',
                    '[et_pb_slider', '[et_pb_fullwidth_slider', '[et_pb_blurb',
                    '[et_pb_testimonial',
                );
                foreach ($divi_media as $tag) {
                    if (strpos($post_content, $tag) !== false) {
                        return true;
                    }
                }
                // Background images set on sections/rows/columns via attribute.
                // Divi encodes them as: background_image="https://..."
                if (strpos($post_content, 'background_image="http') !== false) {
                    return true;
                }
                return false;

            case 'wpbakery':
                // Named media shortcodes.
                $vc_media = array(
                    '[vc_single_image', '[vc_video', '[vc_gallery',
                    '[vc_media_grid', '[vc_images_carousel', '[vc_gmaps',
                );
                foreach ($vc_media as $tag) {
                    if (strpos($post_content, $tag) !== false) {
                        return true;
                    }
                }
                // Background images on rows/columns: el_bg_image="..." attribute.
                if (strpos($post_content, 'el_bg_image="http') !== false) {
                    return true;
                }
                // Also catch <img> tags WPBakery may render inline.
                return strpos($post_content, '<img') !== false;

            case 'beaver_builder':
            case 'classic':
            default:
                return strpos($post_content, '<img') !== false
                    || strpos($post_content, '<figure') !== false;
        }
    }

    /**
     * Recursively walks an Elementor element tree and returns true as soon as
     * a media widget is found.
     *
     * Media widget types: image, image-box, image-carousel, media-carousel,
     * gallery, video, background-slideshow, slides.
     *
     * @param array $elements Elementor elements array.
     * @return bool
     */
    private function elementor_has_media($elements)
    {
        // Widget types that explicitly carry image or video content.
        $media_widget_types = array(
            'image', 'image-box', 'image-carousel', 'media-carousel',
            'gallery', 'video', 'background-slideshow', 'slides',
            'call-to-action',  // Elementor Pro CTA widget carries an image
        );

        // Settings keys that hold an Elementor image object {id, url}.
        // These appear on widgets AND on sections/columns/containers
        // (background images, overlay images, etc.).
        $image_setting_keys = array(
            'image', 'background_image', 'background_overlay_image',
            'graphic_image',  // call-to-action widget
        );

        // Section/column/container element types that can carry background images.
        $container_types = array('section', 'column', 'container', 'inner-section');

        foreach ($elements as $element) {
            if (!is_array($element)) {
                continue;
            }
            // Recurse into children first.
            if (!empty($element['elements']) && is_array($element['elements'])) {
                if ($this->elementor_has_media($element['elements'])) {
                    return true;
                }
            }

            $el_type  = isset($element['elType']) ? (string) $element['elType'] : '';
            $settings = (!empty($element['settings']) && is_array($element['settings']))
                ? $element['settings'] : array();

            // ── Sections / columns / containers ──────────────────────────────
            // These elements do not have a widgetType but can carry background
            // images in their settings (e.g. hero section with a photo background).
            if (in_array($el_type, $container_types, true)) {
                foreach ($image_setting_keys as $key) {
                    if (!empty($settings[$key]) && is_array($settings[$key])) {
                        if (!empty($settings[$key]['id']) || !empty($settings[$key]['url'])) {
                            return true;
                        }
                    }
                }
                continue; // sections/columns carry no widgetType — skip widget checks
            }

            // ── Widgets ───────────────────────────────────────────────────────
            if ($el_type !== 'widget') {
                continue;
            }
            $type = isset($element['widgetType']) ? (string) $element['widgetType'] : '';

            // Named media widget types.
            if (in_array($type, $media_widget_types, true)) {
                return true;
            }

            // Generic fallback: any widget whose settings contain an image object.
            foreach ($image_setting_keys as $key) {
                if (!empty($settings[$key]) && is_array($settings[$key])) {
                    if (!empty($settings[$key]['id']) || !empty($settings[$key]['url'])) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    /**
     * Tells whether the widgets a document renders include media, following
     * the same resolution as the text projection (el_rendered_widgets()): V3
     * global widgets through their library post, V4 components through their
     * component post with the instance's overrides.
     *
     * Per widget:
     *   - V4 atomic media (modules/atomic-widgets/elements/*): e-image with a
     *     source — an image picked from the library stores an attachment id and
     *     no URL (image-src-prop-type.php: id XOR url) — e-svg pointing at a
     *     file, e-youtube, e-self-hosted-video;
     *   - V3 media widgets and image settings, as elementor_has_media() lists
     *     them;
     *   - any image or video file URL in the widget's settings.
     *
     * @param array $elements Decoded _elementor_data tree.
     * @return bool
     */
    private function elementor_has_atomic_media($elements)
    {
        $v3_media = array(
            'image', 'image-box', 'image-carousel', 'media-carousel',
            'gallery', 'video', 'background-slideshow', 'slides', 'call-to-action',
        );

        foreach ($this->el_rendered_widgets($elements) as $entry) {
            $el       = $entry['element'];
            $type     = isset($el['widgetType']) ? (string) $el['widgetType'] : '';
            $settings = (isset($el['settings']) && is_array($el['settings'])) ? $el['settings'] : array();

            if ($type === 'e-youtube' || $type === 'e-self-hosted-video' || in_array($type, $v3_media, true)) {
                return true;
            }
            if ($type === 'e-image') {
                $image = isset($settings['image']) ? $this->el_atomic_value($settings['image'], $entry['overrides']) : null;
                if (is_array($image) && !empty($image['src']) && is_array($image['src'])
                    && (!empty($image['src']['id']) || !empty($image['src']['url']))) {
                    return true;
                }
            }
            if ($type === 'e-svg' && isset($settings['svg']['$$type']) && $settings['svg']['$$type'] === 'svg-src') {
                return true;
            }
            foreach (array('image', 'background_image', 'background_overlay_image', 'graphic_image') as $key) {
                if (!empty($settings[$key]) && is_array($settings[$key]) && strpos($type, 'e-') !== 0
                    && (!empty($settings[$key]['id']) || !empty($settings[$key]['url']))) {
                    return true;
                }
            }
            if ($this->json_has_media_url((string) wp_json_encode($settings))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Detects whether a post has a call-to-action element.
     *
     * Scans builder-specific data for button widgets, CTA blocks, and common
     * action link patterns. Builder-aware detection avoids false positives
     * from keyword matching on arbitrary page text.
     *
     * Supported builders:
     *   elementor  — widgetType "button", "icon-box", "call-to-action", "lottie"
     *   bricks     — element name "button"
     *   gutenberg  — wp-block-button, wp-block-cover (with link)
     *   divi       — et_pb_button shortcode
     *   wpbakery   — vc_btn shortcode
     *   classic    — <a class="button">, <button>, common anchor CTA classes
     *
     * @param int    $post_id      WordPress post ID.
     * @param string $post_content Raw post_content field.
     * @param string $builder      Builder slug from detect_builder().
     * @return bool
     */
    private function detect_has_cta($post_id, $post_content, $builder, $source_post_id = null)
    {
        // Action-oriented STEMS for button text matching.
        // Roots cover all conjugations without exhaustive lists.
        // Safe in short button text context (3-10 words).
        // normalize_cta_text() strips accents before matching, so no accented variants.
        //
        //   discut  -> discuter, discutons, discutez
        //   rejoin  -> rejoins, rejoindre, rejoignez, rejoignons
        //   commenc -> commencer, commencez, commençons
        //   reserv  -> reserver, reservez (accent-stripped)
        //   demar   -> demarrer, demarrez, demarrons
        $cta_keywords = array(
            // French stems
            'contact', 'discut', 'parl', 'rejoin', 'rdv', 'rendez-vous',
            'devis', 'essai', 'commenc', 'decouv', 'obten', 'inscri',
            'reserv', 'demand', 'achet', 'command', 'telech', 'acced',
            'lanc', 'demar', 'profit', 'cliq', 'abonne',
            // English stems
            'contact', 'get start', 'sign up', 'download', 'book',
            'schedul', 'request', 'learn more', 'get in touch',
            'subscri', 'buy', 'order', 'join', 'try free', 'try now',
        );

        // Widget types that are always CTAs regardless of button text
        // (forms, pricing tables — their purpose is inherently conversion-oriented).
        $always_cta_widgets = array(
            'call-to-action', 'price-table', 'price-list',
            'form', 'login', 'flip-box',
        );

        // Widget types that are CTAs only when their button text is action-oriented.
        // 'e-button' is the Elementor V4 atomic button (atomic-button.php);
        // 'e-form-submit-button' the Elementor Pro V4 form's submit button
        // (atomic-form/submit-button/submit-button.php), text in the same 'text' prop.
        $conditional_cta_widgets = array(
            'button', 'icon-box', 'countdown', 'animated-headline', 'e-button', 'e-form-submit-button',
        );

        switch ($builder) {

            case 'elementor':
                $visited = array();
                // When a source override is set (e.g. Posts Archive template),
                // read from the template so CTA detection matches the real content.
                $el_post_id = ($source_post_id !== null) ? $source_post_id : $post_id;
                $json    = $this->get_elementor_json($el_post_id);
                // The post's own content only: a CTA in the header or footer
                // is on every page and says nothing about this content's own
                // call to action. What the published page shows around the
                // content is read on the page itself (rendered_action_elements).
                return $this->elementor_has_cta($json, $always_cta_widgets, $conditional_cta_widgets, $cta_keywords, $visited);

            case 'bricks':
                // Same rule as Elementor: the page's own elements only.
                $lists = array($this->get_bricks_elements($post_id, 'content'));
                foreach ($lists as $elements) {
                    if ($this->bricks_has_cta($elements, $cta_keywords)) {
                        return true;
                    }
                }
                return false;

            case 'gutenberg':
                // Gutenberg button block and cover block (which often contains a CTA link).
                return strpos($post_content, 'wp-block-button') !== false
                    || strpos($post_content, 'wp-block-cover') !== false;

            case 'divi':
                return strpos($post_content, 'et_pb_button') !== false;

            case 'wpbakery':
                return strpos($post_content, 'vc_btn') !== false
                    || strpos($post_content, 'vc_cta') !== false;

            case 'classic':
                $lr = strtolower($post_content);
                return strpos($lr, '<button') !== false
                    || strpos($lr, 'class="button') !== false
                    || strpos($lr, "class='button") !== false;

            default:
                return false;
        }
    }

    /**
     * Walks an Elementor element tree and returns true if a genuine CTA is found.
     *
     * "Always CTA" widget types (forms, pricing, call-to-action) are accepted
     * unconditionally — their purpose is inherently conversion-oriented.
     *
     * "Conditional CTA" widget types (button, icon-box) are accepted only when
     * their button text contains at least one action-oriented keyword. This
     * prevents navigation and pagination buttons from being flagged as CTAs.
     *
     * Global widgets are followed via templateID. The $visited set prevents
     * infinite recursion through circular references.
     *
     * @param string   $json                  Raw _elementor_data JSON string.
     * @param string[] $always_cta_widgets     Widget types always considered CTAs.
     * @param string[] $conditional_cta_widgets Widget types requiring keyword match.
     * @param string[] $cta_keywords           Keywords that confirm action intent.
     * @param array    $visited                Already-processed template IDs (by ref).
     * @return bool
     */
    private function elementor_has_cta($json, array $always_cta_widgets, array $conditional_cta_widgets, array $cta_keywords, array &$visited)
    {
        if (empty($json)) {
            return false;
        }
        $elements = json_decode($json, true);
        if (!is_array($elements)) {
            return false;
        }
        return $this->walk_elementor_for_cta($elements, $always_cta_widgets, $conditional_cta_widgets, $cta_keywords, $visited);
    }

    /**
     * Lowercases a button text and strips its accents so action stems match
     * every accented variant ('Réservez' → 'reservez' matches 'reserv').
     *
     * Not iconv('ASCII//TRANSLIT'): its transliteration depends on the process
     * LC_CTYPE locale, and under the plain "C" locale many PHP builds run with
     * it replaces every accented letter with '?' — 'Réservez' became
     * 'r?servez' and matched no stem, so French CTAs went undetected on those
     * servers. remove_accents() is WordPress' table-based transliteration and
     * does not depend on the locale. The strtr() map is only a fallback for
     * contexts where WordPress' formatting functions are not loaded.
     *
     * @param string $text Plain text.
     * @return string
     */
    private function normalize_cta_text($text)
    {
        $text = (string) $text;

        if (function_exists('remove_accents')) {
            $text = remove_accents($text);
        } else {
            $text = strtr($text, array(
                'à' => 'a', 'â' => 'a', 'ä' => 'a', 'á' => 'a', 'ã' => 'a', 'å' => 'a',
                'ç' => 'c', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
                'î' => 'i', 'ï' => 'i', 'í' => 'i', 'ì' => 'i', 'ñ' => 'n',
                'ô' => 'o', 'ö' => 'o', 'ó' => 'o', 'ò' => 'o', 'õ' => 'o',
                'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ú' => 'u', 'ÿ' => 'y',
                'À' => 'A', 'Â' => 'A', 'Ä' => 'A', 'Á' => 'A', 'Ç' => 'C',
                'É' => 'E', 'È' => 'E', 'Ê' => 'E', 'Ë' => 'E', 'Î' => 'I', 'Ï' => 'I',
                'Ô' => 'O', 'Ö' => 'O', 'Ù' => 'U', 'Û' => 'U', 'Ü' => 'U',
                'œ' => 'oe', 'Œ' => 'OE', 'æ' => 'ae', 'Æ' => 'AE',
                '’' => "'",
            ));
        }

        return strtolower($text);
    }

    /**
     * Scans a Bricks element list for a genuine CTA.
     *
     * Mirrors the Elementor split:
     *   always      — 'form' (submit button), 'pricing-tables' (buttonText per
     *                 table): conversion elements by purpose.
     *   conditional — 'button': a CTA when its text carries an action stem, or
     *                 when it has no text at all (icon-only button), exactly
     *                 as walk_elementor_for_cta() treats Elementor's button.
     * Scans what bricks_rendered_elements() says the page renders: component
     * definitions (overrides, slots) and inlined templates included.
     *
     * @param array    $elements Flat Bricks element list.
     * @param string[] $keywords Action stems, accent-stripped.
     * @return bool
     */
    private function bricks_has_cta($elements, array $keywords)
    {
        if (!is_array($elements)) {
            return false;
        }

        // What the page renders, from the same collector as the text
        // projection: components with their property overrides and slot
        // children, inlined 'template' elements, no orphan element.
        foreach ($this->bricks_rendered_elements($elements) as $entry) {
            $el = $entry['element'];
            if (!is_array($el)) continue;

            $name     = isset($el['name']) ? (string) $el['name'] : '';
            $settings = (isset($el['settings']) && is_array($el['settings'])) ? $el['settings'] : array();

            if ($name === 'form' || $name === 'pricing-tables') {
                return true;
            }

            if ($name === 'button') {
                $raw  = (isset($settings['text']) && is_string($settings['text'])) ? $settings['text'] : '';
                $text = $this->normalize_cta_text(wp_strip_all_tags($raw));
                if (trim($text) === '') {
                    return true;
                }
                foreach ($keywords as $kw) {
                    if (strpos($text, $kw) !== false) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Scans the widgets a document renders for a genuine CTA.
     *
     * The widgets come from el_rendered_widgets(), the same resolution as the
     * text projection: V3 global widgets are read from their library post, V4
     * components from their component post with the instance's overrides —
     * so a button inside either is seen, with the text it actually shows.
     */
    private function walk_elementor_for_cta(array $elements, array $always_cta, array $conditional_cta, array $keywords, array &$visited)
    {
        foreach ($this->el_rendered_widgets($elements) as $entry) {
            $el    = $entry['element'];
            $wtype = (string) ($el['widgetType'] ?? '');
            // Strip skin suffix, e.g. "button.default" → "button"
            $wtype_base = strpos($wtype, '.') !== false ? explode('.', $wtype)[0] : $wtype;

            if (in_array($wtype_base, $always_cta, true)) {
                return true; // These widget types are always CTAs
            }

            if (!in_array($wtype_base, $conditional_cta, true)) {
                continue;
            }

            // Must have action-oriented text to qualify as a CTA
            $s       = $el['settings'] ?? array();
            $btn_raw = $s['text'] ?? $s['button_text'] ?? $s['title'] ?? '';
            // Atomic widgets store {"$$type", "value"} props, not strings, and
            // may take their value from a component override.
            if (strpos($wtype_base, 'e-') === 0) {
                $btn_raw = $this->el_atomic_value($btn_raw, $entry['overrides']);
            }
            $btn_raw = wp_strip_all_tags(is_string($btn_raw) ? $btn_raw : '');
            // Normalize: lowercase + strip accents so stems match all variants
            // ('décou' matches 'decouv', 'réserv' matches 'reserv', etc.)
            $btn_text = $this->normalize_cta_text($btn_raw);
            if (empty($btn_text)) {
                // No text extractable — accept the widget (e.g. icon-only button)
                return true;
            }
            foreach ($keywords as $kw) {
                if (strpos($btn_text, $kw) !== false) {
                    return true;
                }
            }
            // Text present but no keyword match — not a CTA button
        }
        return false;
    }

    /**
     * Returns true if a raw JSON string contains at least one URL pointing
     * to an image or video file. Scans the entire blob in one pass —
     * independent of widget type, settings key, or nesting level.
     *
     * Covers: background images, widget images, sliders, videos, overlays,
     * and any other media stored anywhere in a page builder JSON meta value.
     *
     * @param string $json Raw JSON string from a page builder meta key.
     * @return bool
     */
    private function json_has_media_url($json)
    {
        if (empty($json)) {
            return false;
        }
        // Match file extensions commonly used for images and videos,
        // followed by a quote, space, or closing bracket (not mid-word).
        return (bool) preg_match(
            '/\.(?:jpe?g|png|gif|webp|svg|avif|bmp|mp4|webm|ogv|mov|avi)["\s\]]/i',
            $json
        );
    }
}

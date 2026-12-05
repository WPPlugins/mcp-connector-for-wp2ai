<?php
/**
 * Taxonomies: taxonomy and term endpoints, post categories and tags, term management.
 *
 * Part of WP2AI_REST_API (includes/class-wp2ai-rest-api.php), which holds
 * the constants and the state this code uses.
 */

if (! defined('ABSPATH')) {
    exit;
}

trait WP2AI_Taxonomies_Module
{
    // ─── Endpoint: taxonomies ────────────────────────────────────────────────

    /**
     * Returns the current categories and tags for a post, plus all available terms
     * for autocomplete in the Flutter UI and MCP.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    // ─── Endpoint: taxonomies-list ───────────────────────────────────────────

    /**
     * Lists all registered taxonomies on the site.
     *
     * Uses PHP get_taxonomies() which returns ALL taxonomies regardless of
     * show_in_rest flag — more exhaustive than /wp/v2/taxonomies which silently
     * skips custom taxonomies registered with show_in_rest=false.
     * Excludes internal WordPress-only taxonomies (nav_menu, link_category, etc).
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function handle_list_taxonomies($request)
    {
        // Internal WP taxonomies with no user-facing content value
        $exclude = array('nav_menu', 'link_category', 'post_format', 'wp_theme',
                         'wp_template_part_area', 'wp_pattern_category', 'wp_navigation');

        $tax_objects = get_taxonomies(array(), 'objects');
        $result      = array();

        foreach ($tax_objects as $slug => $tax) {
            if (in_array($slug, $exclude, true)) continue;

            $result[] = array(
                'slug'         => $slug,
                'label'        => $tax->label,
                'hierarchical' => (bool) $tax->hierarchical,
                'public'       => (bool) $tax->public,
                'show_in_rest' => (bool) $tax->show_in_rest,
                'object_types' => array_values($tax->object_type),
            );
        }

        // Sort: public first, then alphabetically by slug
        usort($result, function($a, $b) {
            if ($a['public'] !== $b['public']) return $b['public'] <=> $a['public'];
            return strcmp($a['slug'], $b['slug']);
        });

        return new WP_REST_Response(array(
            'success'    => true,
            'taxonomies' => $result,
            'count'      => count($result),
        ), 200);
    }

    // ─── Endpoint: taxonomy-terms ────────────────────────────────────────────

    /**
     * Lists all terms for a given taxonomy slug.
     *
     * Accepts query params:
     *   taxonomy  — required, taxonomy slug (e.g. 'category', 'post_tag', 'project_category')
     *   per_page  — optional, default 100, max 200
     *   page      — optional, default 1 (1-indexed)
     *   search    — optional, filter by name
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function handle_get_taxonomy_terms($request)
    {
        $taxonomy = sanitize_key((string) ($request->get_param('taxonomy') ?? ''));
        $per_page = min(200, max(1, (int) ($request->get_param('per_page') ?? 100)));
        $page     = max(1, (int) ($request->get_param('page') ?? 1));
        $search   = sanitize_text_field((string) ($request->get_param('search') ?? ''));

        if (empty($taxonomy)) {
            return $this->error_response('missing_taxonomy', 'taxonomy query param is required.', 400);
        }

        if (!taxonomy_exists($taxonomy)) {
            return $this->error_response('invalid_taxonomy', "Taxonomy '{$taxonomy}' does not exist.", 400);
        }

        // Ordered by name, ties broken by term id (order_term_ties_by_id()):
        // two terms may share a name, and without a total order a walk of the
        // pages could give one of them twice and skip the other.
        $args = array(
            'taxonomy'   => $taxonomy,
            'hide_empty' => false,
            'number'     => $per_page,
            'offset'     => ($page - 1) * $per_page,
            'orderby'    => 'name',
            'order'      => 'ASC',
            'wp2ai_order_ties_by_id' => true,
            // On a hierarchical taxonomy WordPress would otherwise fetch every
            // term and slice the page in PHP. With hide_empty false, no
            // child_of, no parent and no pad_counts, hierarchical only decides
            // where the page is cut: the terms, their order and the total are
            // the same, and the page is limited in SQL.
            'hierarchical'           => false,
        );

        if (!empty($search)) {
            $args['search'] = $search;
        }

        // The total counts the same terms as the page: with a search, only
        // the matching ones, so has_more stops at the last match. A count
        // query is never hierarchical in WordPress: nothing to pass here.
        $count_args = array('taxonomy' => $taxonomy, 'hide_empty' => false);
        if (!empty($search)) {
            $count_args['search'] = $search;
        }

        // Both calls run the term query filters of other plugins: what they
        // throw is answered as an error, never as a partial list.
        $tie_break = array($this, 'order_term_ties_by_id');
        add_filter('terms_clauses', $tie_break, PHP_INT_MAX, 3);
        try {
            $terms = get_terms($args);
            $total = wp_count_terms($count_args);
        } catch (\Throwable $e) {
            $cause = $this->describe_term_list_failure($e);
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf('wp2ai: get_taxonomy_terms could not list the terms of taxonomy %s, page %d, nothing was listed — %s', $taxonomy, $page, $cause));
            return $this->error_response(
                'terms_unreadable',
                "The terms of taxonomy '{$taxonomy}' could not be listed: the query failed inside WordPress ({$cause}). Nothing is listed. Nothing was changed on the site.",
                500,
                array('cause' => $cause)
            );
        } finally {
            remove_filter('terms_clauses', $tie_break, PHP_INT_MAX);
        }

        if (is_wp_error($terms)) {
            return $this->error_response('query_error', $terms->get_error_message(), 500);
        }

        $tax_obj = get_taxonomy($taxonomy);

        return new WP_REST_Response(array(
            'success'      => true,
            'taxonomy'     => $taxonomy,
            'label'        => $tax_obj ? $tax_obj->label : $taxonomy,
            'hierarchical' => $tax_obj ? (bool) $tax_obj->hierarchical : false,
            'terms'        => array_map(function($t) {
                return array(
                    'id'          => (int) $t->term_id,
                    'name'        => $this->term_text($t->name),
                    'slug'        => $t->slug,
                    'count'       => (int) $t->count,
                    'parent_id'   => $t->parent ? (int) $t->parent : null,
                    'description' => $this->term_text($t->description) ?: null,
                );
            }, $terms),
            'count'        => count($terms),
            'total'        => (int) $total,
            'page'         => $page,
            'per_page'     => $per_page,
            'has_more'     => (($page - 1) * $per_page + count($terms)) < (int) $total,
        ), 200);
    }

    /**
     * terms_clauses filter, added around the get_terms() of
     * handle_get_taxonomy_terms() only, and acting only on a query carrying
     * the wp2ai_order_ties_by_id argument: appends the term id to the ORDER
     * BY, in the same direction, so terms sharing a name come in one fixed
     * order and the pages never overlap or leave a gap.
     *
     * Runs last (PHP_INT_MAX), so it keeps whatever order another plugin set
     * and only adds the tie-break after it. A query left with no ORDER BY is
     * not touched.
     *
     * @param array $clauses    Query clauses.
     * @param array $taxonomies Taxonomies queried.
     * @param array $args       Query vars.
     * @return array
     */
    public function order_term_ties_by_id($clauses, $taxonomies, $args)
    {
        if (empty($args['wp2ai_order_ties_by_id']) || !is_array($clauses)) {
            return $clauses;
        }
        $orderby = isset($clauses['orderby']) && is_string($clauses['orderby']) ? trim($clauses['orderby']) : '';
        if ('' === $orderby) {
            return $clauses;
        }
        $order = isset($clauses['order']) && is_string($clauses['order']) && 'DESC' === strtoupper(trim($clauses['order'])) ? 'DESC' : 'ASC';

        // WordPress joins them as "$orderby $order": the direction moves into
        // the first key, the tie-break takes the order slot.
        $clauses['orderby'] = $orderby . ' ' . $order . ', t.term_id';
        $clauses['order']   = $order;
        return $clauses;
    }

    /**
     * What made a term listing fail, as logged and answered: the exception
     * class, its message and, when it is inside WordPress, the file and line,
     * cleaned as describe_unreadable_blocks() cleans it. At most 300
     * characters.
     *
     * @param \Throwable $e What the query threw.
     * @return string
     */
    private function describe_term_list_failure($e)
    {
        $none  = (object) array('post_title' => '', 'post_name' => '');
        $cause = get_class($e) . ': ' . $this->scrub_seo_warning_text($e->getMessage(), $none);
        $file  = $this->scrub_seo_warning_file($e->getFile());
        if (null !== $file) {
            $cause .= sprintf(' (%s:%d)', $file, (int) $e->getLine());
        }
        return function_exists('mb_substr') ? mb_substr($cause, 0, 300) : substr($cause, 0, 300);
    }

    /**
     * Proxy: returns a paginated list of media library items.
     *
     * Accepts query params:
     *   search    — optional, filter by title / alt text (WP_Query s param)
     *   per_page  — optional, default 20, max 100
     *   page      — optional, default 1 (1-indexed)
     *   mime_type — optional, e.g. 'image', 'image/jpeg', 'image/webp'
     *
     * Returns items sorted by date descending (most recent first).
     * Includes total and has_more for pagination.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    /**
     * POST /wp2ai/v1/manage-term
     * Structural taxonomy management: create, rename, or delete a term.
     *
     * Body params:
     *   operation  string  'create' | 'rename' | 'delete'
     *   taxonomy   string  Taxonomy slug (e.g. 'category', 'post_tag')
     *   term_id    int     Required for rename and delete
     *   name       string  Required for create; new term name for rename
     *   new_name   string  Alias for name in rename context
     *   description string Optional description (create/rename)
     *   parent     int     Optional parent term ID (create)
     *
     * Returns for delete: term name + post_count (posts that were using it)
     * Returns for create/rename: created/updated term data
     * Every operation also returns `before`, what POST /rollback with
     * action_type manage_term undoes it from (undo_term_operation()).
     */
    public function handle_manage_term($request)
    {
        $body      = $request->get_json_params() ?? array();
        $operation = isset($body['operation']) ? sanitize_text_field($body['operation']) : '';
        $taxonomy  = isset($body['taxonomy'])  ? sanitize_key($body['taxonomy'])         : '';

        if (!in_array($operation, array('create', 'rename', 'delete'), true)) {
            return $this->error_response('invalid_operation', "Accepted operation values: 'create', 'rename', 'delete'.", 400);
        }
        if (empty($taxonomy)) {
            return $this->error_response('missing_taxonomy', 'taxonomy is required.', 400);
        }
        if (!taxonomy_exists($taxonomy)) {
            return $this->error_response('invalid_taxonomy', "Taxonomy '{$taxonomy}' does not exist.", 400);
        }

        if ($operation === 'create') {
            // ── CREATE ────────────────────────────────────────────────────
            $name        = isset($body['name'])        ? sanitize_text_field($body['name'])        : '';
            $description = isset($body['description']) ? sanitize_text_field($body['description']) : '';
            $parent      = isset($body['parent'])      ? (int) $body['parent']                     : 0;

            if (empty($name)) {
                return $this->error_response('missing_name', 'name is required for create.', 400);
            }

            $result = wp_insert_term($name, $taxonomy, array(
                'description' => $description,
                'parent'      => $parent,
            ));

            if (is_wp_error($result)) {
                return $this->error_response('term_error', $result->get_error_message(), 400);
            }

            $term = get_term($result['term_id'], $taxonomy);
            return new WP_REST_Response(array(
                'success'   => true,
                'operation' => 'create',
                'taxonomy'  => $taxonomy,
                'term'      => array(
                    'id'          => (int) $term->term_id,
                    'name'        => $this->term_text($term->name),
                    'slug'        => $term->slug,
                    'description' => $this->term_text($term->description),
                    'parent'      => (int) $term->parent,
                    'count'       => (int) $term->count,
                ),
                // What POST /rollback (action_type manage_term) undoes from.
                'before'    => array(
                    'operation' => 'create',
                    'taxonomy'  => $taxonomy,
                    'term_id'   => (int) $term->term_id,
                    'name'      => $this->term_text($term->name),
                    'slug'      => $term->slug,
                ),
            ), 200);
        }

        if ($operation === 'rename') {
            // ── RENAME ────────────────────────────────────────────────────
            $term_id  = isset($body['term_id']) ? (int) $body['term_id'] : 0;
            $new_name = isset($body['new_name']) ? sanitize_text_field($body['new_name'])
                      : (isset($body['name'])    ? sanitize_text_field($body['name']) : '');

            if (!$term_id) {
                return $this->error_response('missing_term_id', 'term_id is required for rename.', 400);
            }
            if (empty($new_name)) {
                return $this->error_response('missing_name', 'new_name (or name) is required for rename.', 400);
            }

            $term = get_term($term_id, $taxonomy);
            if (!$term || is_wp_error($term)) {
                return $this->error_response('term_not_found', "Term {$term_id} not found in taxonomy '{$taxonomy}'.", 404);
            }

            $old_name = $this->term_text($term->name);
            $old_slug = $term->slug;
            $result   = wp_update_term($term_id, $taxonomy, array('name' => $new_name));

            if (is_wp_error($result)) {
                return $this->error_response('term_error', $result->get_error_message(), 400);
            }

            $renamed = get_term($term_id, $taxonomy);
            return new WP_REST_Response(array(
                'success'   => true,
                'operation' => 'rename',
                'taxonomy'  => $taxonomy,
                'term'      => array(
                    'id'       => $term_id,
                    'old_name' => $old_name,
                    'new_name' => $new_name,
                    'slug'     => $renamed->slug,
                    'count'    => (int) $term->count,
                ),
                // What POST /rollback (action_type manage_term) undoes from:
                // the name and slug before, and the term as the rename left it.
                'before'    => array(
                    'operation'  => 'rename',
                    'taxonomy'   => $taxonomy,
                    'term_id'    => $term_id,
                    'name'       => $old_name,
                    'slug'       => $old_slug,
                    'renamed_to' => array('name' => $this->term_text($renamed->name), 'slug' => $renamed->slug),
                ),
            ), 200);
        }

        if ($operation === 'delete') {
            // ── DELETE ────────────────────────────────────────────────────
            $term_id = isset($body['term_id']) ? (int) $body['term_id'] : 0;

            if (!$term_id) {
                return $this->error_response('missing_term_id', 'term_id is required for delete.', 400);
            }

            $term = get_term($term_id, $taxonomy);
            if (!$term || is_wp_error($term)) {
                return $this->error_response('term_not_found', "Term {$term_id} not found in taxonomy '{$taxonomy}'.", 404);
            }

            $term_name  = $this->term_text($term->name);
            $post_count = (int) $term->count;
            $before     = $this->term_delete_before($term);

            $result = wp_delete_term($term_id, $taxonomy);

            if (is_wp_error($result)) {
                return $this->error_response('term_error', $result->get_error_message(), 400);
            }
            // false: the taxonomy's default term, which WordPress never deletes.
            if (true !== $result) {
                return $this->error_response('term_not_deleted', "Term {$term_id} was not deleted: it is the default term of taxonomy '{$taxonomy}'.", 409);
            }

            return new WP_REST_Response(array(
                'success'    => true,
                'operation'  => 'delete',
                'taxonomy'   => $taxonomy,
                'term'       => array(
                    'id'         => $term_id,
                    'name'       => $term_name,
                    'post_count' => $post_count,
                ),
                // What POST /rollback (action_type manage_term) undoes from.
                'before'     => $this->term_delete_after($before),
            ), 200);
        }

        return $this->error_response('unknown_error', 'Unexpected error.', 500);
    }

    // ─── Endpoint: get/set taxonomies (per post) ─────────────────────────────

    public function handle_get_taxonomies($request)
    {
        $post_id  = (int) $request->get_param('post_id');
        $taxonomy = sanitize_key( (string) ( $request->get_param('taxonomy') ?? '' ) );
        $post     = get_post($post_id);

        if (!$post) {
            return $this->error_response('post_not_found', "Post {$post_id} not found.", 404);
        }

        $format_terms = function($terms) {
            if (!is_array($terms)) return array();
            return array_map(function($t) {
                return array('id' => (int) $t->term_id, 'name' => $this->term_text($t->name), 'slug' => $t->slug, 'count' => (int) $t->count);
            }, $terms);
        };

        // Generic custom taxonomy request — return current + available terms for that taxonomy only.
        if ( !empty($taxonomy) && $taxonomy !== 'category' && $taxonomy !== 'post_tag' ) {
            $tax_obj = get_taxonomy($taxonomy);
            if ( !$tax_obj ) {
                return $this->error_response('invalid_taxonomy', "Taxonomy '{$taxonomy}' does not exist.", 400);
            }
            $current_terms   = wp_get_post_terms($post_id, $taxonomy);
            $available_terms = get_terms(array('taxonomy' => $taxonomy, 'hide_empty' => false));
            return new WP_REST_Response(array(
                'success'         => true,
                'wp_post_id'      => $post_id,
                'taxonomy'        => $taxonomy,
                'terms'           => $format_terms(is_array($current_terms) ? $current_terms : array()),
                'available_terms' => $format_terms(is_array($available_terms) ? $available_terms : array()),
            ), 200);
        }

        // Default: categories + tags (original behaviour, kept for backwards compatibility).
        $current_categories = wp_get_post_categories($post_id, array('fields' => 'all'));
        $current_tags       = wp_get_post_tags($post_id, array('fields' => 'all'));

        // All available terms (for autocomplete — exclude uncategorized from display)
        $all_categories = get_categories(array('hide_empty' => false, 'exclude' => get_option('default_category')));
        $all_tags       = get_tags(array('hide_empty' => false));

        return new WP_REST_Response(array(
            'success'              => true,
            'wp_post_id'           => $post_id,
            'categories'           => $format_terms($current_categories),
            'tags'                 => $format_terms($current_tags),
            'available_categories' => $format_terms($all_categories),
            'available_tags'       => $format_terms($all_tags),
        ), 200);
    }

    /**
     * Sets categories and tags on a post directly (no revision, no guardrail).
     *
     * Accepts term IDs (integers) or term names (strings — will be created if absent).
     * Categories and tags are editorial metadata — they do not affect live content
     * directly and are fully reversible, so no pending_publications workflow is needed.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function handle_set_taxonomies($request)
    {
        $post_id  = (int) $request->get_param('post_id');
        $post     = get_post($post_id);

        if (!$post) {
            return $this->error_response('post_not_found', "Post {$post_id} not found.", 404);
        }

        $body       = $request->get_json_params() ?? array();
        $categories = isset($body['categories']) && is_array($body['categories']) ? $body['categories'] : null;
        $tags       = isset($body['tags'])       && is_array($body['tags'])       ? $body['tags']       : null;
        $taxonomy   = isset($body['taxonomy'])   ? sanitize_key((string) $body['taxonomy'])             : null;
        $terms      = isset($body['terms'])      && is_array($body['terms'])      ? $body['terms']      : null;
        // replace:true → REPLACE behaviour (full overwrite). Default is ADD (merge with existing).
        $replace    = !empty($body['replace']) && $body['replace'] === true;

        if ($categories === null && $tags === null && ($taxonomy === null || $terms === null)) {
            return $this->error_response('no_taxonomies', 'The request holds no categories, tags, or taxonomy + terms pair.', 400);
        }

        // A product: categories and tags are its product_cat and product_tag;
        // the taxonomies WooCommerce derives from the product's own data
        // (its type, its visibility, its global attributes) are written by
        // the product routes only.
        $is_product   = 'product' === $post->post_type;
        $category_tax = $is_product ? 'product_cat' : 'category';
        $tag_tax      = $is_product ? 'product_tag' : 'post_tag';
        if ($is_product && null !== $taxonomy && null !== $terms) {
            if (in_array($taxonomy, array('product_type', 'product_visibility'), true) || 0 === strpos($taxonomy, 'pa_')) {
                return $this->error_response('invalid_taxonomy', sprintf("Taxonomy '%s' is set from the product's own data: write the product's type, visibility or attributes through the product routes. Nothing was changed.", $taxonomy), 400, array('details' => array('taxonomy' => $taxonomy)));
            }
            if ('category' === $taxonomy) {
                $taxonomy = 'product_cat';
            } elseif ('post_tag' === $taxonomy) {
                $taxonomy = 'product_tag';
            }
        }
        if ($taxonomy !== null && $terms !== null && !get_taxonomy($taxonomy)) {
            return $this->error_response('invalid_taxonomy', "Taxonomy '{$taxonomy}' does not exist.", 400, array('details' => array('taxonomy' => $taxonomy)));
        }
        $product_backup_id = null;
        if ($is_product) {
            $product_backup_id = $this->take_product_backup($post_id);
            if (is_wp_error($product_backup_id)) {
                return $this->refusal_response($product_backup_id);
            }
        }

        $result = array('success' => true, 'wp_post_id' => $post_id, 'mode' => $replace ? 'replace' : 'add', 'applied' => array());

        // Capture current taxonomy state before any changes — used by MCP to
        // populate action_logs.snapshot_before for rollback.
        $snapshot_before = array();
        $snapshot_tax_slugs = array();
        if ($categories !== null) $snapshot_tax_slugs[] = $category_tax;
        if ($tags !== null)       $snapshot_tax_slugs[] = $tag_tax;
        if ($taxonomy !== null)   $snapshot_tax_slugs[] = $taxonomy;
        foreach ($snapshot_tax_slugs as $tax_slug) {
            $current = wp_get_post_terms($post_id, $tax_slug, array('fields' => 'ids'));
            $snapshot_before[$tax_slug] = is_array($current) ? array_map('intval', $current) : array();
        }

        // What was asked and not applied, one entry per term or taxonomy, each
        // with a code — the response's success is false when it is not empty,
        // as set-status reports a post it could not change.
        $not_applied = array();
        // Terms this change creates, as the undo checks them before deleting
        // them: {taxonomy, id, name, slug}.
        $created_terms = array();

        // Resolve term input → array of ['id', 'name', 'created'] objects.
        // Accepts int IDs or string names — creates new terms if a string name is not found.
        $resolve_terms = function($terms, $taxonomy) use (&$not_applied, &$created_terms) {
            $resolved = array();
            foreach ($terms as $term) {
                if (is_int($term) || (is_string($term) && ctype_digit($term))) {
                    $t = get_term((int) $term, $taxonomy);
                    if ($t && !is_wp_error($t)) {
                        $resolved[] = array('id' => (int) $t->term_id, 'name' => $this->term_text($t->name), 'created' => false);
                    } else {
                        $not_applied[] = array('taxonomy' => $taxonomy, 'term' => $term, 'code' => 'term_not_found', 'error' => 'No term ' . (int) $term . " in taxonomy '{$taxonomy}'.");
                    }
                } elseif (is_string($term) && !empty(trim($term))) {
                    $existing = get_term_by('name', trim($term), $taxonomy);
                    if ($existing && !is_wp_error($existing)) {
                        $resolved[] = array('id' => (int) $existing->term_id, 'name' => $this->term_text($existing->name), 'created' => false);
                    } else {
                        $created = wp_insert_term(sanitize_text_field(trim($term)), $taxonomy);
                        if (!is_wp_error($created)) {
                            $new_term   = get_term((int) $created['term_id'], $taxonomy);
                            $resolved[] = array('id' => (int) $created['term_id'], 'name' => $new_term ? $this->term_text($new_term->name) : trim($term), 'created' => true);
                            if ($new_term && !is_wp_error($new_term)) {
                                $created_terms[] = array('taxonomy' => $taxonomy, 'id' => (int) $new_term->term_id, 'name' => $this->term_text($new_term->name), 'slug' => $new_term->slug);
                            }
                        } else {
                            $not_applied[] = array('taxonomy' => $taxonomy, 'term' => $term, 'code' => 'term_create_failed', 'error' => $created->get_error_message());
                        }
                    }
                } else {
                    $not_applied[] = array('taxonomy' => $taxonomy, 'term' => is_scalar($term) ? $term : null, 'code' => 'term_invalid', 'error' => 'A term is a term ID or a non-empty name.');
                }
            }
            return $resolved;
        };

        // Build and apply a taxonomy assignment.
        // In ADD mode: merges incoming terms with existing ones (safe default).
        // In REPLACE mode: overwrites completely.
        // Returns a delta array: { added, kept, removed } for audit visibility.
        $apply_taxonomy = function($new_input, $tax_slug, $is_category = false) use ($replace, $resolve_terms, $post_id, &$not_applied) {
            // Read current state
            $current_terms   = wp_get_post_terms($post_id, $tax_slug, array('fields' => 'all'));
            $current_ids     = is_array($current_terms) ? array_map(function($t) { return (int) $t->term_id; }, $current_terms) : array();
            $current_names   = is_array($current_terms) ? array_column(array_map(function($t) { return array('id' => (int)$t->term_id, 'name' => $this->term_text($t->name)); }, $current_terms), 'name', 'id') : array();

            // Resolve incoming input to IDs
            $resolved       = $resolve_terms($new_input, $tax_slug);
            $incoming_ids   = array_column($resolved, 'id');
            $created_ids    = array_column(array_filter($resolved, function($r) { return $r['created']; }), 'id');

            if ($replace) {
                // REPLACE: overwrite entirely
                $final_ids = $incoming_ids;
            } else {
                // ADD: merge incoming with existing, deduplicated
                $final_ids = array_values(array_unique(array_merge($current_ids, $incoming_ids)));
            }

            // Apply
            if ($is_category) {
                $written = wp_set_post_categories($post_id, $final_ids);
            } else {
                $written = wp_set_post_terms($post_id, $final_ids, $tax_slug);
            }
            if (false === $written || is_wp_error($written)) {
                $not_applied[] = array(
                    'taxonomy' => $tax_slug,
                    'code'     => 'terms_not_written',
                    'error'    => is_wp_error($written) ? $written->get_error_message() : "WordPress did not write the terms of taxonomy '{$tax_slug}' on post {$post_id}.",
                );
                clean_object_term_cache($post_id, get_post_type($post_id));
                $current_ids  = (array) $this->object_term_ids($post_id, $tax_slug);
                $final_ids    = $current_ids;
                $incoming_ids = array_values(array_intersect($incoming_ids, $current_ids));
            }

            // Build delta for response
            $added_ids   = array_values(array_diff($incoming_ids, $current_ids));
            $removed_ids = $replace ? array_values(array_diff($current_ids, $incoming_ids)) : array();
            $kept_ids    = array_values(array_intersect($current_ids, $final_ids));

            $id_to_name = function($id) use ($tax_slug, $current_names, $resolved) {
                if (isset($current_names[$id])) return array('id' => $id, 'name' => $current_names[$id]);
                foreach ($resolved as $r) { if ($r['id'] === $id) return array('id' => $id, 'name' => $r['name']); }
                $t = get_term($id, $tax_slug);
                return array('id' => $id, 'name' => ($t && !is_wp_error($t)) ? $this->term_text($t->name) : "term_{$id}");
            };

            return array(
                'added'   => array_values(array_map($id_to_name, $added_ids)),
                'kept'    => array_values(array_map($id_to_name, $kept_ids)),
                'removed' => array_values(array_map($id_to_name, $removed_ids)),
                'created' => array_values(array_map($id_to_name, $created_ids)),
                'total'   => count($final_ids),
            );
        };

        // Generic custom taxonomy
        if ($taxonomy !== null && $terms !== null) {
            $tax_obj = get_taxonomy($taxonomy);
            if (!$tax_obj) {
                return $this->error_response('invalid_taxonomy', "Taxonomy '{$taxonomy}' does not exist.", 400);
            }
            $result['applied'][$taxonomy] = $apply_taxonomy($terms, $taxonomy, false);
        }

        if ($categories !== null) {
            $result['applied'][$category_tax] = $apply_taxonomy($categories, $category_tax, !$is_product);
        }

        if ($tags !== null) {
            $result['applied'][$tag_tax] = $apply_taxonomy($tags, $tag_tax, false);
        }

        if (null !== $product_backup_id) {
            $result['product_backup_id'] = $product_backup_id;
            $this->clear_product_caches($post_id);
        }

        // Attach snapshot_before so the MCP can persist it in action_logs.
        // created_terms rides along: the snapshot undo deletes those terms
        // again when nothing else uses them (remove_created_terms()).
        if (!empty($created_terms)) {
            $snapshot_before['created_terms'] = $created_terms;
        }
        $result['snapshot_before'] = ! empty($snapshot_before) ? $snapshot_before : null;

        $result['not_applied'] = $not_applied;
        $result['failed']      = count($not_applied);
        if (!empty($not_applied)) {
            $result['success'] = false;
        }

        return new WP_REST_Response($result, 200);
    }
}

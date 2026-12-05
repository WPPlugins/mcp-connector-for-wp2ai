<?php
/**
 * Registers the wp2ai REST API endpoints and background polling.
 *
 * Endpoints:
 *   POST /wp-json/wp2ai/v1/execute-action          — executes a queued action from Supabase
 *   POST /wp-json/wp2ai/v1/sync-content            — receives posts pushed from Supabase (reverse sync)
 *   POST /wp-json/wp2ai/v1/preview-token/{post_id} — returns a signed preview URL (no login required)
 *
 * Background:
 *   WP Cron wp2ai_poll_events (every 5 min) — polls Supabase for pending events
 *   WP Cron wp2ai_sync_walk_step (one-shot)  — resumes a full sync where it stopped
 *
 * Hooks:
 *   save_post        — queues the post; it is pushed to Supabase on 'shutdown'
 *   template_redirect — validates wp2ai preview tokens and authenticates the request
 */

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The part of the connector loaded on every request.
 *
 * Registers every hook and REST route, checks the authentication of wp2ai's
 * calls, schedules the cron and handles the preview redirect. Everything
 * else lives in WP2AI_REST_API (the engine), loaded the first time a hook or
 * a route needs it: a page seen by a visitor never loads it.
 *
 * Hooks and routes are registered on this object. Their callbacks that are
 * not defined here reach the engine through __call(), on one engine
 * instance per request (engine()). WP2AI_REST_API extends this class, so
 * its constants and methods stay reachable as WP2AI_REST_API::*.
 */
class WP2AI_Core
{
    /**
     * REST namespace for all wp2ai endpoints.
     */
    const NAMESPACE = 'wp2ai/v1';

    /**
     * WP Cron hook name for event polling.
     */
    const CRON_HOOK = 'wp2ai_poll_events';

    /**
     * Cron schedule slug the polling event must run on.
     *
     * Namespaced, so it can never collide with a WordPress core schedule or with
     * one added by another plugin. Changing this value is enough to migrate every
     * already-connected site: schedule_cron() compares the registered schedule to
     * this constant and rewrites the entry when they differ.
     *
     * Previous value: wp2ai_1min, up to 0.6.104.
     */
    const CRON_INTERVAL = 'wp2ai_5min';

    /**
     * One-shot cron event that sends the local queue from a request of its
     * own, scheduled when the request that changed the posts could not hand
     * its response back first (mod_php, CGI) and so sent nothing itself.
     */
    const POST_PROCESSING_FLUSH_HOOK = 'wp2ai_flush_post_processing';

    /**
     * Post types whose content is rendered on other pages than their own: a
     * change to one of them can change what those pages display, which the
     * post-processing queue never hears about (it follows posts and pages).
     * Surveyed in the sources (Elementor 4.3.1, Elementor Pro 4.3.0,
     * Bricks 2.4.1, WordPress 6.8+), value = source:
     *   elementor_library   every Elementor template: Theme Builder header,
     *                       footer, single, single-post, single-page, archive,
     *                       search-results, error-404, product,
     *                       product-archive, loop-item, popup, and the
     *                       section, container, page and global widget
     *                       templates embedded in other contents, the kit;
     *   elementor_component Atomic Editor components, reused across pages;
     *   e-floating-buttons  floating buttons, shown site-wide;
     *   elementor_snippet   Elementor Pro custom code, HTML printed in pages;
     *   bricks_template     every Bricks template: header, footer, content
     *                       (single), section, popup, archive, search, error,
     *                       password_protection, WooCommerce ones;
     *   wp_template, wp_template_part  block theme templates and parts;
     *   wp_block            synced patterns, reused across contents;
     *   wp_navigation       navigation menus of block themes.
     * Left out, as they only hold styles or assets, never markup: Elementor's
     * e_global_class, e_default_style, elementor_font, elementor_icons;
     * Bricks' bricks_fonts; WordPress' wp_global_styles, wp_font_family,
     * wp_font_face.
     */
    const TEMPLATE_POST_TYPES = array(
        'elementor_library'   => 'elementor',
        'elementor_component' => 'elementor',
        'e-floating-buttons'  => 'elementor',
        'elementor_snippet'   => 'elementor',
        'bricks_template'     => 'bricks',
        'wp_template'         => 'wordpress',
        'wp_template_part'    => 'wordpress',
        'wp_block'            => 'wordpress',
        'wp_navigation'       => 'wordpress',
    );

    /**
     * Post meta through which a template changes without save_post firing
     * (the Bricks builder writes its templates as meta only), value = what the
     * change is: 'conditions_changed' for the display conditions (Elementor
     * Pro's _elementor_conditions, Bricks' _bricks_template_settings, which
     * holds its templateConditions), 'updated' for the content and the type.
     * Only meta of TEMPLATE_POST_TYPES posts count.
     */
    const TEMPLATE_META_KEYS = array(
        '_elementor_conditions'     => 'conditions_changed',
        '_elementor_data'           => 'updated',
        '_elementor_template_type'  => 'updated',
        '_bricks_template_settings' => 'conditions_changed',
        '_bricks_template_type'     => 'updated',
        '_bricks_page_header_2'     => 'updated',
        '_bricks_page_content_2'    => 'updated',
        '_bricks_page_footer_2'     => 'updated',
    );

    /**
     * Options holding markup rendered on many pages, value = source: Bricks'
     * global elements, components, global settings and sidebars, and the
     * classic widget areas (sidebars_widgets; each widget_* option, matched
     * by prefix in on_template_option_change()).
     */
    const TEMPLATE_OPTIONS = array(
        'bricks_global_elements' => 'bricks',
        'bricks_components'      => 'bricks',
        'bricks_global_settings' => 'bricks',
        'bricks_sidebars'        => 'bricks',
        'sidebars_widgets'       => 'wordpress',
    );

    /**
     * One-shot cron event that sends the template changes once they are quiet.
     */
    const TEMPLATE_FLUSH_HOOK = 'wp2ai_flush_template_changes';

    /**
     * Post meta whose change, on its own, makes wp2ai process the post again:
     * the featured image, the page builders' content, and the title,
     * description, canonical and robots meta of the SEO plugins the sync reads
     * (Yoast, Rank Math, SEOPress, AIOSEO). AIOSEO keeps its values in its own
     * table and mirrors them here; its aioseo_insert_post action is hooked too.
     */
    const POST_PROCESSING_META_KEYS = array(
        '_thumbnail_id',
        '_elementor_data',
        '_bricks_page_content_2',
        '_yoast_wpseo_title',
        '_yoast_wpseo_metadesc',
        '_yoast_wpseo_canonical',
        '_yoast_wpseo_meta-robots-noindex',
        'rank_math_title',
        'rank_math_description',
        'rank_math_canonical_url',
        'rank_math_robots',
        '_seopress_titles_title',
        '_seopress_titles_desc',
        '_seopress_robots_canonical',
        '_seopress_robots_index',
        '_aioseo_title',
        '_aioseo_description',
    );

    /**
     * Cron hook that advances an in-progress sync walk by one batch.
     */
    const SYNC_WALK_STEP_HOOK = 'wp2ai_sync_walk_step';

    /**
     * Posts being restored from the trash in this request (mark_untrashing()).
     *
     * @var array<int, true>
     */
    private static $untrashing = array();

    /**
     * Products and variations whose stock changed in this request
     * (queue_stock_change()), pushed at shutdown.
     *
     * @var array<int, true>
     */
    private static $pending_stock_changes = array();

    /**
     * The engine instance every forwarded hook and route callback runs on.
     *
     * @var WP2AI_REST_API|null
     */
    private static $engine = null;

    /**
     * Returns the engine, loading and creating it on first use.
     *
     * @return WP2AI_REST_API
     */
    public static function engine()
    {
        if (null === self::$engine) {
            self::$engine = new WP2AI_REST_API();
        }

        return self::$engine;
    }

    /**
     * Forwards a hook or route callback not defined here to the engine.
     *
     * On the engine itself, which inherits this method, an undefined method
     * fails exactly as PHP would fail it.
     *
     * @param string $name      Method name.
     * @param array  $arguments Arguments.
     * @return mixed
     */
    public function __call($name, $arguments)
    {
        if ($this instanceof WP2AI_REST_API) {
            throw new Error(sprintf('Call to undefined method %s::%s()', esc_html(get_class($this)), esc_html($name)));
        }

        return self::engine()->$name(...$arguments);
    }

    /**
     * Loads the engine the first time WP2AI_REST_API or its exception is used.
     *
     * @param string $class Class name.
     * @return void
     */
    public static function autoload($class)
    {
        if ('WP2AI_REST_API' === $class || 'WP2AI_Unclosed_Element_Exception' === $class) {
            require_once __DIR__ . '/class-wp2ai-rest-api.php';
        }
    }

    /**
     * Registers all hooks. Called once, by WP2AI_Plugin::init().
     */
    public function register_hooks()
    {
        add_action('rest_api_init', array($this, 'register_routes'));

        // Bypass WordPress REST authentication restrictions for our endpoints.
        // Security plugins (e.g. Wordfence, iThemes) may block unauthenticated
        // REST requests with rest_not_logged_in before our permission_callback runs.
        // We intercept early: if the request targets our namespace and carries a
        // valid Bearer token, we tell WordPress "no auth error" so the request
        // proceeds to our own verify_connector_secret permission_callback.
        add_filter('rest_authentication_errors', array($this, 'allow_connector_auth'), 99);

        // Same structural constraint, therefore the same priority 99, deliberately.
        // Both functions can only lift an error a blocker has ALREADY put on the
        // filter, and those blockers hook at the standard priority 10 — so anything
        // earlier than that runs while $result is still null, finds nothing to lift,
        // and lets the block stand. This one is the token counterpart of
        // allow_connector_auth: same job for requests that carry a valid signed token
        // in the query string instead of a Bearer header, which an <img src> cannot
        // send. It only lifts the block — it returns null, never true, so
        // verify_media_image_access() still makes the real decision.
        //
        // Do NOT move it earlier. allow_public_favicon_route() sits at 5 because it
        // returns true, which pre-empts a later blocker; returning null at 5 would be
        // a no-op against the very blockers this exists for. Part 5 of
        // verification/verify-media-image-token.php fails if this priority regresses.
        add_filter('rest_authentication_errors', array($this, 'allow_signed_media_image_route'), 99);

        // Force the public favicon proxy route open, ahead of third-party security plugins.
        // Some security plugins (e.g. Wordfence, iThemes) block the entire WordPress REST
        // API for logged-out visitors by default, at the standard priority 10. That global
        // block would run before our permission_callback and stop the site favicon from ever
        // loading in the wp2ai app — even though the route itself is correctly declared
        // public. We hook at priority 5 (before those plugins) and, only for this one route,
        // clear any auth error unconditionally. This route serves nothing but a public
        // favicon image (public by nature), never private content, so it is safe to allow
        // for unauthenticated visitors.
        add_filter('rest_authentication_errors', array($this, 'allow_public_favicon_route'), 5);
        add_action('save_post', array($this, 'on_save_post'), 10, 2);
        add_action('after_delete_post', array($this, 'on_after_delete_post'), 10, 2);
        add_action('untrash_post', array($this, 'mark_untrashing'), 10, 1);
        // WooCommerce stock changes (sales, refunds, edits): a stock-only
        // push at shutdown. Never fired without WooCommerce.
        add_action('woocommerce_product_set_stock', array($this, 'on_product_stock_change'), 10, 1);
        add_action('woocommerce_variation_set_stock', array($this, 'on_product_stock_change'), 10, 1);
        add_action('woocommerce_product_set_stock_status', array($this, 'on_product_stock_status_change'), 10, 1);
        add_action('woocommerce_variation_set_stock_status', array($this, 'on_product_stock_status_change'), 10, 1);
        // Changes made in WordPress outside save_post: categories and tags, the
        // featured image, SEO meta. See queue_post_processing().
        add_action('set_object_terms', array($this, 'on_set_object_terms'), 10, 6);
        add_action('added_post_meta', array($this, 'on_post_meta_change'), 10, 3);
        add_action('updated_post_meta', array($this, 'on_post_meta_change'), 10, 3);
        add_action('deleted_post_meta', array($this, 'on_post_meta_change'), 10, 3);
        add_action('aioseo_insert_post', array($this, 'on_aioseo_insert_post'), 10, 1);
        add_action('_wp_put_post_revision', array($this, 'mark_own_write_revision'), 10, 1);
        add_filter('rest_request_before_callbacks', array($this, 'suppress_post_processing_for_own_routes'), 10, 3);
        // A write of the AI holding an element never closed is refused, not cut.
        add_filter('rest_dispatch_request', array($this, 'dispatch_refusing_unclosed_elements'), 10, 4);
        add_action(self::CRON_HOOK, array($this, 'poll_and_execute_events'));
        add_action(self::SYNC_WALK_STEP_HOOK, array($this, 'run_sync_walk_step'));
        add_action('wp2ai_scrape_seo_immediate', array($this, 'scrape_seo_batch'));
        add_action(self::POST_PROCESSING_FLUSH_HOOK, array($this, 'run_post_processing_flush'));
        // Templates rendered on other pages: reported to wp2ai, which decides
        // which pages to read again. See record_template_change().
        add_action('save_post', array($this, 'on_template_save'), 10, 3);
        add_action('before_delete_post', array($this, 'on_template_delete'), 10, 2);
        add_action('updated_option', array($this, 'on_template_option_change'), 10, 1);
        add_action('added_option', array($this, 'on_template_option_change'), 10, 1);
        add_action('switch_theme', array($this, 'on_theme_switch'), 10, 3);
        add_action('upgrader_process_complete', array($this, 'on_theme_upgrade'), 10, 2);
        add_action('customize_save_after', array($this, 'on_customizer_save'), 10, 0);
        add_action('wp_update_nav_menu', array($this, 'on_nav_menu_change'), 10, 1);
        add_action('wp_delete_nav_menu', array($this, 'on_nav_menu_change'), 10, 1);
        add_action(self::TEMPLATE_FLUSH_HOOK, array($this, 'run_template_changes_flush'));

        // Preview token: authenticate a short-lived tokenised preview URL without a login session.
        // Priority 1 — must run before WordPress checks post visibility (which would redirect guests).
        // Must run at 'init' (not 'template_redirect') so the user is authenticated
        // before WordPress queries posts. Drafts are 404'd at the query stage — by
        // template_redirect the 404 is already set and cannot be undone.
        add_action('init', array($this, 'handle_preview_redirect'), 1);

        // CORS: allow app.wp2ai.io (Flutter Web) to call our REST endpoints cross-origin.
        // Flutter Web runs from https://app.wp2ai.io and makes fetch() calls to the WordPress
        // REST API. Without explicit CORS headers the browser blocks these requests.
        // We hook at priority 15 (after rest_api_init at 10) so our headers are added last.
        add_action('rest_api_init', array($this, 'register_cors_headers'), 15);

        // Force Cache-Control: no-store on every response under the wp2ai/v1 namespace.
        // CDNs and host-level caches (Cloudflare, LiteSpeed, Nginx proxy) may cache REST
        // responses keyed by URL. Without this header, a 401 response on an unauthenticated
        // request can be cached and served back to subsequent authenticated requests, breaking
        // every MCP and Flutter client that issues a GET before sending credentials.
        // Hooked at priority 20 (after route callbacks) so it overrides any per-response headers.
        add_filter('rest_post_dispatch', array($this, 'force_no_store_on_namespace'), 20, 3);
    }

    // ─── Route registration ──────────────────────────────────────────────────

    /**
     * Registers REST routes.
     *
     * @return void
     */
    public function register_routes()
    {
        register_rest_route(
            self::NAMESPACE,
            '/execute-action',
            array(
                'methods'             => 'POST',
                'callback'            => array($this, 'handle_execute_action'),
                'permission_callback' => array($this, 'verify_connector_secret'),
            )
        );

        register_rest_route(
            self::NAMESPACE,
            '/sync-content',
            array(
                'methods'             => 'POST',
                'callback'            => array($this, 'handle_sync_content'),
                'permission_callback' => array($this, 'verify_connector_secret'),
            )
        );

        // Lets wp2ai drop this site's credentials from the WordPress side, so a
        // connection revoked in the app does not leave a live secret behind here.
        register_rest_route(
            self::NAMESPACE,
            '/revoke-connection',
            array(
                'methods'             => 'POST',
                'callback'            => array($this, 'handle_revoke_connection'),
                'permission_callback' => array($this, 'verify_connector_secret'),
            )
        );

        // Generate a short-lived signed URL that lets Flutter WebView preview any post
        // (including drafts) without a WordPress login session.
        register_rest_route(
            self::NAMESPACE,
            '/preview-token/(?P<post_id>\d+)',
            array(
                'methods'             => 'POST',
                'callback'            => array($this, 'handle_preview_token'),
                'permission_callback' => array($this, 'verify_connector_secret'),
                'args'                => array(
                    'post_id' => array(
                        'required'          => true,
                        'validate_callback' => function($v) { return is_numeric($v) && (int)$v > 0; },
                        'sanitize_callback' => 'absint',
                    ),
                ),
            )
        );

        // Trigger an immediate poll cycle (bypass WP Cron delay).
        // Called by the wp2ai app dashboard "Sync" button via Supabase EF.
        register_rest_route(
            self::NAMESPACE,
            '/trigger-sync',
            array(
                'methods'             => 'POST',
                'callback'            => array($this, 'handle_trigger_sync'),
                'permission_callback' => array($this, 'verify_connector_secret'),
            )
        );

        // Create a WordPress revision from AI-proposed fields — live post is NOT touched.
        // Called by the MCP submit_for_review tool when the AI submits a correction.
        // Returns the WordPress revision ID so it can be stored in pending_publications.
        register_rest_route(
            self::NAMESPACE,
            '/create-revision/(?P<post_id>\d+)',
            array(
                'methods'             => 'POST',
                'callback'            => array($this, 'handle_create_revision'),
                'permission_callback' => array($this, 'verify_connector_secret'),
                'args'                => array(
                    'post_id' => array(
                        'required'          => true,
                        'validate_callback' => function($v) { return is_numeric($v) && (int)$v > 0; },
                        'sanitize_callback' => 'absint',
                    ),
                ),
            )
        );

        // Apply a revision to the live post: restores title+content via wp_restore_post_revision()
        // and publishes the post. Also applies SEO meta stored on the revision.
        // Called by Flutter when the user taps "Publier" on a pending_publications item.
        register_rest_route(
            self::NAMESPACE,
            '/apply-revision/(?P<revision_id>\d+)',
            array(
                'methods'             => 'POST',
                'callback'            => array($this, 'handle_apply_revision'),
                'permission_callback' => array($this, 'verify_connector_secret'),
                'args'                => array(
                    'revision_id' => array(
                        'required'          => true,
                        'validate_callback' => function($v) { return is_numeric($v) && (int)$v > 0; },
                        'sanitize_callback' => 'absint',
                    ),
                ),
            )
        );

        // Delete a revision without touching the live post.
        // Called by Flutter when the user taps "Rejeter" on a pending_publications item.
        register_rest_route(
            self::NAMESPACE,
            '/delete-revision/(?P<revision_id>\d+)',
            array(
                'methods'             => 'DELETE',
                'callback'            => array($this, 'handle_delete_revision'),
                'permission_callback' => array($this, 'verify_connector_secret'),
                'args'                => array(
                    'revision_id' => array(
                        'required'          => true,
                        'validate_callback' => function($v) { return is_numeric($v) && (int)$v > 0; },
                        'sanitize_callback' => 'absint',
                    ),
                ),
            )
        );

        // Apply location-aware content patches to a post.
        // Supports all editor types: gutenberg (block_id), elementor (widget_id),
        // bricks (element_id), classic (anchor). Includes drift detection.
        // Called by the MCP apply_content_patch tool before submit_for_review.
        register_rest_route(
            self::NAMESPACE,
            '/patch-content/(?P<post_id>\d+)',
            array(
                'methods'             => 'POST',
                'callback'            => array($this, 'handle_patch_content'),
                'permission_callback' => array($this, 'verify_connector_secret'),
                'args'                => array(
                    'post_id' => array(
                        'required'          => true,
                        'validate_callback' => function($v) { return is_numeric($v) && (int)$v > 0; },
                        'sanitize_callback' => 'absint',
                    ),
                ),
            )
        );

        // Get all categories and tags for a post, plus available terms for autocomplete.
        // Set categories/tags directly on the live post — bypasses guardrails (metadata only).
        // Called by MCP get_post_taxonomies / set_post_taxonomies tools and Flutter post detail.
        register_rest_route(
            self::NAMESPACE,
            '/taxonomies/(?P<post_id>\d+)',
            array(
                array(
                    'methods'             => 'GET',
                    'callback'            => array($this, 'handle_get_taxonomies'),
                    'permission_callback' => array($this, 'verify_connector_secret'),
                    'args'                => array(
                        'post_id' => array(
                            'required'          => true,
                            'validate_callback' => function($v) { return is_numeric($v) && (int)$v > 0; },
                            'sanitize_callback' => 'absint',
                        ),
                    ),
                ),
                array(
                    'methods'             => 'POST',
                    'callback'            => array($this, 'handle_set_taxonomies'),
                    'permission_callback' => array($this, 'verify_connector_secret'),
                    'args'                => array(
                        'post_id' => array(
                            'required'          => true,
                            'validate_callback' => function($v) { return is_numeric($v) && (int)$v > 0; },
                            'sanitize_callback' => 'absint',
                        ),
                    ),
                ),
            )
        );

        // Create a new draft post, or copy an existing post as a new draft.
        // When post_id is provided, the existing post's content is copied as starting point.
        // Called by the MCP create_draft tool for long-form / full-rewrite use cases.
        register_rest_route(
            self::NAMESPACE,
            '/create-draft',
            array(
                'methods'             => 'POST',
                'callback'            => array($this, 'handle_create_draft'),
                'permission_callback' => array($this, 'verify_connector_secret'),
            )
        );
        register_rest_route(
            self::NAMESPACE,
            '/create-draft/(?P<post_id>\d+)',
            array(
                'methods'             => 'POST',
                'callback'            => array($this, 'handle_create_draft'),
                'permission_callback' => array($this, 'verify_connector_secret'),
                'args'                => array(
                    'post_id' => array(
                        'required'          => true,
                        'validate_callback' => function($v) { return is_numeric($v) && (int)$v > 0; },
                        'sanitize_callback' => 'absint',
                    ),
                ),
            )
        );

        // Synchronise a single post AND scrapes its live SEO tags in one synchronous call.
        // Called by the MCP analyze_post tool before running evaluate_content to guarantee
        // that wp_posts_index always contains fresh content + real rendered SEO values.
        register_rest_route(
            self::NAMESPACE,
            '/sync-and-scrape/(?P<post_id>\d+)',
            array(
                'methods'             => 'POST',
                'callback'            => array($this, 'handle_sync_and_scrape'),
                'permission_callback' => array($this, 'verify_connector_secret'),
                'args'                => array(
                    'post_id' => array(
                        'required'          => true,
                        'validate_callback' => function($v) { return is_numeric($v) && (int)$v > 0; },
                        'sanitize_callback' => 'absint',
                    ),
                ),
            )
        );

        // List all registered taxonomies on the site (public + non-public).
        // Returns slug, label, hierarchical flag, and associated post types.
        // More exhaustive than /wp/v2/taxonomies which only returns show_in_rest=true taxonomies.
        // Called by MCP get_taxonomies tool.
        register_rest_route(
            self::NAMESPACE,
            '/taxonomies-list',
            array(
                'methods'             => 'GET',
                'callback'            => array($this, 'handle_list_taxonomies'),
                'permission_callback' => array($this, 'verify_connector_secret'),
            )
        );

        // List all terms for a given taxonomy slug.
        // Called by MCP get_taxonomy_terms tool.
        // Accepts ?taxonomy=slug&per_page=N&page=N query params.
        register_rest_route(
            self::NAMESPACE,
            '/taxonomy-terms',
            array(
                'methods'             => 'GET',
                'callback'            => array($this, 'handle_get_taxonomy_terms'),
                'permission_callback' => array($this, 'verify_connector_secret'),
            )
        );

        // Update media attachment metadata: alt_text, title, caption.
        // Uses wp_update_post() + update_post_meta() — bypasses the WP REST media
        // endpoint which requires WP-level authentication (cookie / app password).
        // Called by MCP update_media_alt tool.
        register_rest_route(
            self::NAMESPACE,
            '/update-media/(?P<media_id>\d+)',
            array(
                'methods'             => 'POST',
                'callback'            => array($this, 'handle_update_media'),
                'permission_callback' => array($this, 'verify_connector_secret'),
                'args'                => array(
                    'media_id' => array(
                        'required'          => true,
                        'validate_callback' => function($v) { return is_numeric($v) && (int)$v > 0; },
                        'sanitize_callback' => 'absint',
                    ),
                ),
            )
        );

        // Proxy: single media item by ID.
        // Returns id, url, alt_text, title, caption, mime_type, width, height.
        // Bypasses /wp/v2/media which rejects our Bearer token (WP tries to validate
        // it as JWT/OAuth and fails with 401). Works for draft post attachments too.
        // Called by Flutter _loadFeaturedImage.
        register_rest_route(
            self::NAMESPACE,
            '/media/(?P<media_id>\d+)',
            array(
                'methods'             => 'GET',
                'callback'            => array($this, 'handle_get_media_item'),
                'permission_callback' => array($this, 'verify_connector_secret'),
                'args'                => array(
                    'media_id' => array(
                        'required'          => true,
                        'validate_callback' => function($v) { return is_numeric($v) && (int)$v > 0; },
                        'sanitize_callback' => 'absint',
                    ),
                ),
            )
        );

        // Read-only: the contents that display a media attachment, and how
        // (featured image, post_content, Elementor data, Bricks data). Same
        // scan as the delete_media usage gate (find_media_usage()).
        register_rest_route(
            self::NAMESPACE,
            '/media/(?P<media_id>\d+)/usage',
            array(
                'methods'             => 'GET',
                'callback'            => array($this, 'handle_get_media_usage'),
                'permission_callback' => array($this, 'verify_connector_secret'),
                'args'                => array(
                    'media_id' => array(
                        'required'          => true,
                        'validate_callback' => function($v) { return is_numeric($v) && (int)$v > 0; },
                        'sanitize_callback' => 'absint',
                    ),
                ),
            )
        );

        // Proxy: image binary for a media attachment.
        // Serves the raw image file with CORS headers — bypasses Apache/Nginx which
        // serve /wp-content/uploads/* as static files without CORS headers, causing
        // Image.network() to fail in Flutter web (cross-origin). PHP reads the file
        // via get_attached_file() and streams it with the correct Content-Type.
        // Flutter uses proxy_url from the media item JSON instead of the direct url.
        //
        // Auth: verify_media_image_access() rather than verify_connector_secret() —
        // it still accepts the Bearer header first (unchanged for MCP), and falls back
        // to the short-lived signed token that format_media_item() puts on proxy_url,
        // because an <img> tag cannot send an Authorization header.
        register_rest_route(
            self::NAMESPACE,
            '/media/(?P<media_id>\d+)/image',
            array(
                'methods'             => 'GET',
                'callback'            => array($this, 'handle_get_media_image'),
                'permission_callback' => array($this, 'verify_media_image_access'),
                'args'                => array(
                    'media_id' => array(
                        'required'          => true,
                        'validate_callback' => function($v) { return is_numeric($v) && (int)$v > 0; },
                        'sanitize_callback' => 'absint',
                    ),
                ),
            )
        );

        // Public proxy: image binary for a media attachment, no connector secret required.
        // Used to serve the site favicon (Site Icon), which is public by nature, so the
        // app can render it without a Bearer token. Same streaming/CORS logic as the
        // secret-protected /image endpoint via the shared stream_media_image() helper.
        //
        // The permission callback is not '__return_true': the route is open to anyone,
        // but only for the one attachment it was built for. See verify_site_icon_request()
        // for why the media_id has to be pinned to the configured Site Icon.
        register_rest_route(
            self::NAMESPACE,
            '/media/(?P<media_id>\d+)/image/public',
            array(
                'methods'             => 'GET',
                'callback'            => array($this, 'handle_get_media_image_public'),
                'permission_callback' => array($this, 'verify_site_icon_request'),
                'args'                => array(
                    'media_id' => array(
                        'required'          => true,
                        'validate_callback' => function($v) { return is_numeric($v) && (int)$v > 0; },
                        'sanitize_callback' => 'absint',
                    ),
                ),
            )
        );

        // Proxy: media library list with search + pagination.
        // Accepts ?search=, ?per_page=, ?page=, ?mime_type= query params.
        // Returns same shape as handle_get_media_item plus total/has_more.
        // Bypasses /wp/v2/media auth issues. Called by Flutter media picker.
        register_rest_route(
            self::NAMESPACE,
            '/media',
            array(
                'methods'             => 'GET',
                'callback'            => array($this, 'handle_get_media_list'),
                'permission_callback' => array($this, 'verify_connector_secret'),
            )
        );

        // Upload media from external URL — sideloads the remote file into the
        // WordPress media library using download_url() + media_handle_sideload().
        // No re-encoding: the original file is preserved bit-for-bit.
        // Called by MCP upload_media_from_url tool.
        register_rest_route(
            self::NAMESPACE,
            '/media/upload-from-url',
            array(
                'methods'             => 'POST',
                'callback'            => array($this, 'handle_upload_media_from_url'),
                'permission_callback' => array($this, 'verify_connector_secret'),
            )
        );

        // Upload media from base64-encoded data — receives image binary as base64,
        // writes to a temp file, then sideloads into the WordPress media library.
        // Use case: AI receives image directly from the user and forwards it to WP.
        // Called by MCP upload_media tool.
        register_rest_route(
            self::NAMESPACE,
            '/media/upload',
            array(
                'methods'             => 'POST',
                'callback'            => array($this, 'handle_upload_media'),
                'permission_callback' => array($this, 'verify_connector_secret'),
            )
        );

        // Delete a media attachment (wp_delete_attachment). With force=false (the
        // default) it goes to the trash when the media trash is active
        // (MEDIA_TRASH, see media_trash_enabled()) and is deleted permanently
        // otherwise; force=true always deletes permanently.
        // Called by MCP delete_media tool.
        register_rest_route(
            self::NAMESPACE,
            '/media/(?P<media_id>\\d+)',
            array(
                'methods'             => 'DELETE',
                'callback'            => array($this, 'handle_delete_media'),
                'permission_callback' => array($this, 'verify_connector_secret'),
                'args'                => array(
                    'media_id' => array(
                        'required'          => true,
                        'validate_callback' => function($v) { return is_numeric($v) && (int)$v > 0; },
                        'sanitize_callback' => 'absint',
                    ),
                ),
            )
        );

        // Media wp2ai can read, listed and counted on the same set: exactly
        // what wp/v2/media returns to wp2ai, all pages together, its read
        // check applied before the count. Accepts ?per_page=, ?page=, ?search=,
        // ?media_type=. Called by MCP get_media and count_media.
        register_rest_route(
            self::NAMESPACE,
            '/media/readable',
            array(
                'methods'             => 'GET',
                'callback'            => array($this, 'handle_get_readable_media'),
                'permission_callback' => array($this, 'verify_connector_secret'),
            )
        );

        // Count the media wp2ai can read (the set of /media/readable), grouped
        // by type (image, video, audio, etc.), trash excluded.
        // Returns total + per-type breakdown. Called by MCP count_media tool.
        register_rest_route(
            self::NAMESPACE,
            '/media/count',
            array(
                'methods'             => 'GET',
                'callback'            => array($this, 'handle_count_media'),
                'permission_callback' => array($this, 'verify_connector_secret'),
            )
        );

        // Taxonomy term management — create / rename / delete
        register_rest_route(
            self::NAMESPACE,
            '/manage-term',
            array(
                'methods'             => 'POST',
                'callback'            => array($this, 'handle_manage_term'),
                'permission_callback' => array($this, 'verify_connector_secret'),
            )
        );

        // ── Atomic endpoints (direct, synchronous — no event queue) ──────────

        // Atomic post update: replaces the async wp_connector_events path for
        // the MCP update_post tool. Called directly by the MCP server; returns
        // the result immediately so the AI gets a firm success/error response.
        // Accepts the same field set as execute_update_post().
        register_rest_route(
            self::NAMESPACE,
            '/update-post/(?P<post_id>\d+)',
            array(
                'methods'             => 'POST',
                'callback'            => array($this, 'handle_atomic_update_post'),
                'permission_callback' => array($this, 'verify_connector_secret'),
                'args'                => array(
                    'post_id' => array(
                        'required'          => true,
                        'validate_callback' => function($v) { return is_numeric($v) && (int)$v > 0; },
                        'sanitize_callback' => 'absint',
                    ),
                ),
            )
        );

        // WooCommerce product writes, through its CRUD, each preceded by a
        // product backup (product_backup_id): the fields of a product, its
        // variations, its quantity in stock against the quantity expected.
        // Answered woocommerce_inactive when WooCommerce is not active.
        foreach (array(
            ''            => 'handle_update_product',
            '/variations' => 'handle_product_variations',
            '/stock'      => 'handle_product_stock',
        ) as $suffix => $callback) {
            register_rest_route(
                self::NAMESPACE,
                '/product/(?P<post_id>\d+)' . $suffix,
                array(
                    'methods'             => 'POST',
                    'callback'            => array($this, $callback),
                    'permission_callback' => array($this, 'verify_connector_secret'),
                    'args'                => array(
                        'post_id' => array(
                            'required'          => true,
                            'validate_callback' => function($v) { return is_numeric($v) && (int)$v > 0; },
                            'sanitize_callback' => 'absint',
                        ),
                    ),
                )
            );
        }

        // Atomic bulk status change: replaces the async wp_connector_events path
        // for the MCP set_post_status and trash_post tools. Accepts an array of
        // post IDs and a target status (publish|draft|private|trash). Processes
        // each post synchronously and returns per-post success/error results.
        register_rest_route(
            self::NAMESPACE,
            '/set-status',
            array(
                'methods'             => 'POST',
                'callback'            => array($this, 'handle_atomic_set_status'),
                'permission_callback' => array($this, 'verify_connector_secret'),
            )
        );

        // GET  /blocks/{post_id} — enumerate blocks as an indexed list, builder-aware.
        // POST /blocks/{post_id} — apply an array of operations (replace, insert, delete,
        //                          move, replace_all) to the post content atomically.
        //                          replace_all: Classic Editor posts and the blank
        //                          create_draft draft only (is_blank_gutenberg_draft()).
        register_rest_route(
            self::NAMESPACE,
            '/blocks/(?P<post_id>\d+)',
            array(
                array(
                    'methods'             => 'GET',
                    'callback'            => array($this, 'handle_get_blocks'),
                    'permission_callback' => array($this, 'verify_connector_secret'),
                    'args'                => array(
                        'post_id' => array(
                            'required'          => true,
                            'validate_callback' => function($v) { return is_numeric($v) && (int)$v > 0; },
                            'sanitize_callback' => 'absint',
                        ),
                    ),
                ),
                array(
                    'methods'             => 'POST',
                    'callback'            => array($this, 'handle_post_blocks'),
                    'permission_callback' => array($this, 'verify_connector_secret'),
                    'args'                => array(
                        'post_id' => array(
                            'required'          => true,
                            'validate_callback' => function($v) { return is_numeric($v) && (int)$v > 0; },
                            'sanitize_callback' => 'absint',
                        ),
                    ),
                ),
            )
        );

        // ── /rollback — restore a post to its pre-action state ───────────────
        register_rest_route(
            self::NAMESPACE,
            '/rollback',
            array(
                'methods'             => 'POST',
                'callback'            => array($this, 'handle_rollback'),
                'permission_callback' => array($this, 'verify_connector_secret'),
            )
        );
    }

    // ─── CORS ────────────────────────────────────────────────────────────────

    /**
     * Whether an Origin header belongs to the wp2ai app.
     *
     * The one definition of that list. It was written out three times — the REST
     * filter, the media streamer, and now the cron nudge below — and three copies
     * of a security predicate drift. The test is the production app, plus
     * localhost and 127.0.0.1 on any port, because the Flutter dev server picks a
     * random one (:49488 and friends).
     *
     * @param string $origin Raw Origin header value.
     * @return bool True when the origin is one of ours.
     */
    public static function is_allowed_app_origin($origin)
    {
        $origin = (string) $origin;

        if ('' === $origin) {
            return false;
        }

        // Literal, not WP2AI_APP_URL: that constant is overridable from wp-config and
        // a redefinition (a trailing slash is enough) would silently move a security
        // boundary. The two call sites this replaces both hardcoded it too.
        return 'https://app.wp2ai.io' === $origin
            || 1 === preg_match('#^http://localhost(:\d+)?$#', $origin)
            || 1 === preg_match('#^http://127\.0\.0\.1(:\d+)?$#', $origin);
    }

    /**
     * The post types wp2ai indexes: posts and pages, and WooCommerce
     * products while WooCommerce is active. Inactive, products are neither
     * sent nor reported deleted: wp2ai marks them unavailable from the
     * woocommerce_active flag of the sync.
     *
     * @return string[]
     */
    public static function synced_post_types()
    {
        $types = array('post', 'page');
        if (class_exists('WooCommerce') && function_exists('wc_get_product')) {
            $types[] = 'product';
        }
        return $types;
    }

    /**
     * Allows the app's wp-cron.php nudge to be read cross-origin.
     *
     * The app pings /wp-cron.php?doing_wp_cron from the browser to make the site
     * process its due events without waiting for the next visitor. The request
     * itself works — HTTP 200, empty body — but the browser reports a CORS error in
     * the console because the response carries no Access-Control-Allow-Origin, and
     * nothing in WordPress adds one there: wp-cron.php boots through wp-load.php and
     * never enters the REST stack, so register_cors_headers() (scoped to our
     * namespace) is never even called.
     *
     * Called from the main plugin file at load time, so the header is set long
     * before anything can be written to the response.
     *
     * Deliberately narrow — all three conditions must hold:
     *   - DOING_CRON, which wp-cron.php defines before loading WordPress;
     *   - a doing_wp_cron query parameter, which is what the nudge sends;
     *   - an Origin on the app whitelist.
     * Any other request, cron included, is left exactly as it is today.
     *
     * Nothing is exposed by allowing the read: wp-cron.php answers with an empty
     * body. This only stops the browser from hiding a response that already
     * succeeded.
     *
     * @return void
     */
    public static function allow_cron_nudge_origin()
    {
        if (! defined('DOING_CRON') || ! DOING_CRON) {
            return;
        }

        // No nonce: this runs under DOING_CRON, on a request WordPress itself
        // issued via spawn_cron(). There is no user session and no form behind it,
        // so there is no nonce to verify. The parameter is only tested for
        // presence — its value is never read, stored or echoed.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Presence test only, on a WP-issued cron request; guarded by DOING_CRON above.
        if (! isset($_GET['doing_wp_cron'])) {
            return;
        }

        $origin = isset($_SERVER['HTTP_ORIGIN']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_ORIGIN'])) : '';

        if (! self::is_allowed_app_origin($origin)) {
            return;
        }

        if (headers_sent()) {
            return;
        }

        header('Access-Control-Allow-Origin: ' . $origin);
        // The header depends on the request's Origin, so any cache in front of the
        // site must key on it. Appended, never replacing an existing Vary.
        header('Vary: Origin', false);
    }

    /**
     * Adds CORS headers that allow the wp2ai Flutter Web app to call our REST endpoints.
     *
     * Flutter Web (https://app.wp2ai.io) makes cross-origin fetch() requests to the
     * WordPress REST API for:
     *   - POST /wp-json/wp2ai/v1/preview-token/{post_id}
     *   - POST /wp-json/wp2ai/v1/execute-action
     *
     * Without these headers the browser enforces the Same-Origin Policy and blocks
     * the requests before they reach our permission_callback.
     *
     * We only inject headers when the Origin is app.wp2ai.io or localhost (dev).
     * All other origins are unaffected — this does not open the API to the public.
     *
     * @return void
     */
    public function register_cors_headers()
    {
        // Allowed origins: production app + local development — see is_allowed_app_origin().
        $origin = isset($_SERVER['HTTP_ORIGIN']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_ORIGIN'])) : '';

        if (!self::is_allowed_app_origin($origin)) {
            return; // Not our app — do not add headers
        }

        // Only act on requests to our namespace
        $route = isset($GLOBALS['wp']->query_vars['rest_route'])
            ? (string) $GLOBALS['wp']->query_vars['rest_route']
            : '';

        if (strpos($route, '/' . self::NAMESPACE) !== 0
            && strpos($route, '/wp/v2/media') !== 0) {
            return; // Not a wp2ai or media endpoint — leave WP's own CORS handling untouched
        }

        // Respond to browser preflight (OPTIONS) immediately — no auth needed
        if (isset($_SERVER['REQUEST_METHOD']) && 'OPTIONS' === $_SERVER['REQUEST_METHOD']) {
            header('Access-Control-Allow-Origin: ' . $origin);
            header('Access-Control-Allow-Methods: GET, POST, DELETE, OPTIONS');
            header('Access-Control-Allow-Headers: Authorization, Content-Type');
            header('Access-Control-Max-Age: 3600');
            status_header(204);
            exit;
        }

        // Add CORS headers to the actual response
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Access-Control-Allow-Methods: GET, POST, DELETE, OPTIONS');
        header('Access-Control-Allow-Headers: Authorization, Content-Type');
    }

    // ─── Cache-Control ───────────────────────────────────────────────────────

    /**
     * Forces Cache-Control: no-store on every response under the wp2ai/v1 namespace.
     *
     * Hooked on rest_post_dispatch at priority 20 (after route callbacks) so it
     * overrides any per-response Cache-Control header. Prevents CDNs and host-level
     * caches (Cloudflare, LiteSpeed, Nginx proxy) from URL-keying our responses and
     * serving a stale 401 or 403 to a later authenticated request.
     *
     * @param WP_REST_Response $response The dispatch result.
     * @param WP_REST_Server   $server   The REST server instance.
     * @param WP_REST_Request  $request  The original request.
     * @return WP_REST_Response
     */
    public function force_no_store_on_namespace( $response, $server, $request ) {
        if ( ! $response instanceof WP_REST_Response ) {
            return $response;
        }
        $route = $request->get_route();
        if ( is_string( $route ) && 0 === strpos( $route, '/' . self::NAMESPACE ) ) {
            $response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, private' );
            $response->header( 'Pragma', 'no-cache' );
        }
        return $response;
    }

    // ─── REST requests to wp2ai routes only ─────────────────────────────────
    //
    // The two filters below run on every REST request of the site, the editor's
    // and other plugins' included. They only ever act on wp2ai/v1 routes, so the
    // route is checked here, with the very test the engine applies, and the
    // engine is loaded only for one of ours. The engine's own versions of these
    // methods (WP2AI_Tracking_Module, WP2AI_Writes_Module) override these ones
    // and do the work.

    /**
     * rest_request_before_callbacks: hands a request to a wp2ai/v1 route to the
     * engine, which marks it as wp2ai's own work; any other request goes on
     * untouched, without loading the engine.
     *
     * @param mixed           $response Response so far, returned unchanged.
     * @param array           $handler  Route handler.
     * @param WP_REST_Request $request  Request.
     * @return mixed
     */
    public function suppress_post_processing_for_own_routes($response, $handler, $request)
    {
        if (!($request instanceof WP_REST_Request) || 0 !== strpos((string) $request->get_route(), '/' . self::NAMESPACE . '/')) {
            return $response;
        }
        return self::engine()->suppress_post_processing_for_own_routes($response, $handler, $request);
    }

    /**
     * rest_dispatch_request: hands the dispatch of a wp2ai/v1 route to the
     * engine, which refuses a write holding an element never closed; any other
     * route, or a result another filter already set, goes on untouched, without
     * loading the engine.
     *
     * @param mixed           $result  Null, or a result another filter set.
     * @param WP_REST_Request $request Request.
     * @param string          $route   Matched route.
     * @param array           $handler Route handler.
     * @return mixed
     */
    public function dispatch_refusing_unclosed_elements($result, $request, $route, $handler)
    {
        if (null !== $result || 0 !== strpos((string) $route, '/' . self::NAMESPACE . '/')) {
            return $result;
        }
        return self::engine()->dispatch_refusing_unclosed_elements($result, $request, $route, $handler);
    }

    // ─── Authentication ──────────────────────────────────────────────────────

    /**
     * Filters rest_authentication_errors to allow our Bearer-authenticated requests
     * through WordPress-level REST API restrictions (e.g. security plugins that
     * block unauthenticated REST access before permission_callback is reached).
     *
     * If the current request targets our namespace and carries a valid connector
     * secret in the Authorization header, return null (no error) so WordPress
     * continues to our permission_callback. All other requests are unaffected.
     *
     * @param WP_Error|null|true $result Existing auth error (or null).
     * @return WP_Error|null|true
     */
    public function allow_connector_auth( $result )
    {
        // Only intervene when there is an error (i.e. something blocked the request)
        if ( ! is_wp_error( $result ) ) {
            return $result;
        }

        // Only act on requests to our namespace OR the native WP media endpoint.
        // /wp/v2/media is called by the Flutter app for the featured image picker
        // and alt text loading. Sending our Bearer token to that endpoint causes WP
        // to try JWT/OAuth validation, fail, and return 401 — even though the
        // endpoint is public. Clearing the error here lets WP serve it as public.
        $route = isset( $GLOBALS['wp']->query_vars['rest_route'] )
            ? (string) $GLOBALS['wp']->query_vars['rest_route']
            : '';

        $is_our_namespace = strpos( $route, '/' . self::NAMESPACE ) === 0;
        $is_media_route   = strpos( $route, '/wp/v2/media' ) === 0;

        if ( ! $is_our_namespace && ! $is_media_route ) {
            return $result;
        }

        // Validate our Bearer token — same logic as verify_connector_secret
        $stored_plain = (string) WP2AI_Storage::get('connector_secret');
        if ( empty( $stored_plain ) ) {
            return $result; // Not paired — let original error stand
        }

        $auth_header = isset( $_SERVER['HTTP_AUTHORIZATION'] )
            ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_AUTHORIZATION'] ) )
            : '';

        // Some server configs put it in REDIRECT_HTTP_AUTHORIZATION
        if ( empty( $auth_header ) && isset( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ) {
            $auth_header = sanitize_text_field( wp_unslash( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) );
        }

        if ( empty( $auth_header ) || strpos( $auth_header, 'Bearer ' ) !== 0 ) {
            return $result;
        }

        $provided = substr( $auth_header, 7 );
        $expected = hash( 'sha256', $stored_plain );

        if ( ! hash_equals( $expected, $provided ) ) {
            return $result; // Wrong token — let original error stand
        }

        // Valid connector token — clear the auth error so our permission_callback runs
        return null;
    }

    /**
     * Filters rest_authentication_errors to force the public favicon proxy route open,
     * regardless of any global REST API block installed by a third-party security plugin.
     *
     * Some security plugins (e.g. Wordfence, iThemes) block the entire WordPress REST API
     * for logged-out visitors by default. That block runs at the standard priority 10 and
     * would reject the request before the route's own permission_callback is ever reached
     * — so the site favicon would never load in the wp2ai app even though the route is
     * correctly declared public. This filter is hooked at priority 5 so it runs first.
     *
     * When the current request URI matches the public favicon proxy route
     * (wp2ai/v1/media/{id}/image/public), we return true unconditionally — including for
     * unauthenticated visitors — to bypass any such global block. This route serves only a
     * public favicon image (public by nature), never private content, so allowing it for
     * anyone is safe. For every other request we return the received value untouched, so we
     * never interfere with normal REST API behaviour anywhere else on the site.
     *
     * Unconditional here does not mean unconditional overall, and the distinction matters
     * now that the route no longer answers for any attachment. Clearing the authentication
     * error only lets the request reach dispatch; verify_site_icon_request() then refuses
     * it with a 404 unless the media_id is the configured Site Icon. This filter therefore
     * cannot widen what the route serves — it only makes sure the route's own check is the
     * thing that decides.
     *
     * @param WP_Error|null|true $result Existing auth error (or null/true).
     * @return WP_Error|null|true
     */
    public function allow_public_favicon_route( $result )
    {
        // Prefer the resolved REST route; fall back to the raw request URI.
        $route = isset( $GLOBALS['wp']->query_vars['rest_route'] )
            ? (string) $GLOBALS['wp']->query_vars['rest_route']
            : '';
        if ( '' === $route && isset( $_SERVER['REQUEST_URI'] ) ) {
            // sanitize_url(), not sanitize_text_field(): the latter strips %XX
            // sequences, and this value carries a percent-encoded rest_route on
            // plain permalinks, which the pattern below has to still match.
            $route = sanitize_url( wp_unslash( $_SERVER['REQUEST_URI'] ) );
        }

        // Match: wp2ai/v1/media/{numeric id}/image/public
        if ( preg_match( '#wp2ai/v1/media/\d+/image/public#', $route ) ) {
            return true;
        }

        // Not our public favicon route — leave the REST API behaviour untouched.
        return $result;
    }

    /**
     * Filters rest_authentication_errors to open the signed media image proxy route
     * for requests that carry a valid short-lived token in the query string.
     *
     * Same problem allow_connector_auth() solves, on the same hook and at the same
     * priority 99: a third-party security plugin that blocks the REST API for
     * logged-out visitors rejects the request before any permission_callback runs.
     * allow_connector_auth() lifts that block for Bearer-authenticated callers, but
     * the browser and app <img> loads that consume proxy_url cannot send a header —
     * they carry the signed token of format_media_item() instead, and would stay
     * blocked. Hence this counterpart, hooked next to it.
     *
     * The priority is load-bearing: this function only lifts an error that is already
     * there, so it has to run AFTER the blocker that sets one (they hook at the
     * standard 10). Registering it earlier would silently make it a no-op — which is
     * how it shipped first, and why the verification script now asserts the priority
     * against a simulated blocker.
     *
     * This function ONLY opens the passage. It returns null (no auth error, no
     * authenticated user), never true: the definitive check is verify_media_image_access(),
     * which re-verifies the very same token as the route's permission_callback. A
     * mistake here therefore cannot authorise anything on its own — worst case it
     * lets a request reach a callback that refuses it.
     *
     * Untouched by design: allow_connector_auth() (the Bearer path, priority 99) and
     * the public favicon route, which has its own unconditional handling in
     * allow_public_favicon_route() and must receive nothing new here.
     *
     * @param WP_Error|null|true $result Existing auth error (or null/true).
     * @return WP_Error|null|true Null when a valid signed token unblocks the request,
     *                            otherwise $result exactly as received.
     */
    public function allow_signed_media_image_route( $result )
    {
        // Only intervene when something actually blocked the request. When there is
        // no error there is nothing to lift, and returning null would downgrade a
        // positive authentication decision made by another filter.
        if ( ! is_wp_error( $result ) ) {
            return $result;
        }

        // Prefer the resolved REST route; fall back to the raw request URI.
        $route = isset( $GLOBALS['wp']->query_vars['rest_route'] )
            ? (string) $GLOBALS['wp']->query_vars['rest_route']
            : '';
        if ( '' === $route && isset( $_SERVER['REQUEST_URI'] ) ) {
            // sanitize_url(), not sanitize_text_field(): the latter strips %XX
            // sequences, and this value carries a percent-encoded rest_route on
            // plain permalinks, which the pattern below has to still match.
            $route = sanitize_url( wp_unslash( $_SERVER['REQUEST_URI'] ) );
        }

        // Match: wp2ai/v1/media/{numeric id}/image — and NOT .../image/public.
        //
        // The public favicon route contains this one as a prefix, so the pattern must
        // pin down what follows "/image": end of string, or the start of a query string
        // (?rest_route=/wp2ai/v1/media/7/image&wp2ai_token=… on plain permalinks puts an
        // "&" there), or a fragment. A "/" — the favicon route — matches nothing here.
        // The optional trailing slash mirrors WordPress, which untrailingslashit()s the
        // route before dispatching; it can never swallow "/public" because the lookahead
        // still has to succeed on the character that follows.
        if ( ! preg_match( '#wp2ai/v1/media/(\d+)/image/?(?=$|[?&\#])#', $route, $matches ) ) {
            return $result; // Not the signed media image route — untouched.
        }

        $media_id = (int) $matches[1];

        $stored_plain = (string) WP2AI_Storage::get('connector_secret');
        if ( empty( $stored_plain ) ) {
            return $result; // Not paired — let the original error stand.
        }

        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- signed token, not a form post.
        $token      = isset( $_GET['wp2ai_token'] ) ? sanitize_text_field( wp_unslash( $_GET['wp2ai_token'] ) ) : '';
        $expires_at = isset( $_GET['exp'] )         ? (int) $_GET['exp']                                        : 0;
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        if ( '' === $token || $expires_at <= 0 ) {
            return $result; // No signed token — nothing to open, original error stands.
        }

        if ( time() > $expires_at ) {
            return $result; // Expired — original error stands.
        }

        // Same signature function the generator and the permission callback use, so
        // this filter can never accept a token those two would reject.
        $expected = $this->sign_media_image_token( $media_id, $expires_at, $stored_plain );

        if ( ! hash_equals( $expected, $token ) ) {
            return $result; // Bad signature — original error stands.
        }

        // Valid signed token — clear the auth error only. verify_media_image_access()
        // runs next and makes the real decision.
        return null;
    }

    /**
     * Verifies the connector secret from the Authorization header.
     *
     * Caller sends: Authorization: Bearer {connector_secret_hash}
     * Plugin verifies: hash('sha256', stored_plain_secret) === bearer_token
     *
     * This way the plain secret never travels over the network.
     *
     * @param WP_REST_Request $request Incoming request.
     *
     * @return bool|WP_Error
     */
    public function verify_connector_secret($request)
    {
        $stored_plain = (string) WP2AI_Storage::get('connector_secret');

        if (empty($stored_plain)) {
            return new WP_Error('wp2ai_not_paired', 'Site is not connected to wp2ai.', array('status' => 403));
        }

        $auth_header = $request->get_header('Authorization');
        if (empty($auth_header) || 0 !== strpos($auth_header, 'Bearer ')) {
            return new WP_Error('wp2ai_missing_token', 'Authorization header is required.', array('status' => 401));
        }

        $provided = substr($auth_header, 7); // strip 'Bearer '

        // Timing-safe comparison: compare hash of stored plain against provided hash
        $expected = hash('sha256', $stored_plain);

        if (! hash_equals($expected, $provided)) {
            return new WP_Error('wp2ai_invalid_token', 'Invalid connector secret.', array('status' => 403));
        }

        return true;
    }

    // ─── Hook: save_post ─────────────────────────────────────────────────────

    /**
     * Fires when a post is saved — queues it for wp2ai's post-processing queue
     * and, when published, for an end-of-request push.
     *
     * Skips: autosaves, revisions, non-public post types.
     *
     * Nothing is sent from here. The post is only queued; flush_pending_post_pushes()
     * pushes it on 'shutdown', once, for the whole request. See that method for why
     * the work is deferred rather than done inline.
     *
     * @param int     $post_id Post ID.
     * @param WP_Post $post    Post object.
     *
     * @return void
     */
    public function on_save_post($post_id, $post)
    {
        // Skip autosaves and revisions
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }

        if (wp_is_post_revision($post_id)) {
            return;
        }

        // A variation is part of its product: its save is a change of the
        // product, which wp2ai indexes with its variations.
        if ('product_variation' === $post->post_type && in_array('product', self::synced_post_types(), true)) {
            $parent = get_post((int) $post->post_parent);
            if (! $parent instanceof WP_Post || 'product' !== $parent->post_type) {
                return;
            }
            $post_id = (int) $parent->ID;
            $post    = $parent;
        }

        // Only notify for the indexed post types
        if (! in_array($post->post_type, self::synced_post_types(), true)) {
            return;
        }

        // Must be connected to notify
        $connector_id     = (string) WP2AI_Storage::get('connector_id');
        $connector_secret = (string) WP2AI_Storage::get('connector_secret');

        if (empty($connector_id) || empty($connector_secret)) {
            return;
        }

        // Every status but auto-drafts: wp2ai processes drafts too. A move to
        // the trash and a restore from it are status changes of their own:
        // wp2ai resyncs the post, which replicates its status, and never
        // analyses a post in the trash (evaluate_content, skipped_trash).
        if ('trash' === $post->post_status) {
            $reason = 'plugin_trash';
        } elseif (isset(self::$untrashing[(int) $post_id])) {
            $reason = 'plugin_untrash';
        } else {
            $reason = 'plugin_edit';
        }
        $this->queue_post_processing($post_id, $reason);

        // The immediate push stays limited to published content.
        if ('publish' !== $post->post_status) {
            return;
        }

        $this->queue_post_push($post_id);
    }

    /**
     * untrash_post: the post is being restored from the trash. Fires before
     * wp_untrash_post() saves it, so on_save_post() can tell a restore from
     * an edit.
     *
     * @param int $post_id Post ID.
     * @return void
     */
    public function mark_untrashing($post_id)
    {
        self::$untrashing[(int) $post_id] = true;
    }

    /**
     * Records a product or variation whose stock quantity WooCommerce just
     * set (woocommerce_product_set_stock, woocommerce_variation_set_stock):
     * a sale, a refund, an edit. Runs on a visitor's checkout too, so it only
     * notes the ID; the stock push is sent once, at shutdown, by the engine
     * (flush_stock_pushes()).
     *
     * @param mixed $product WC_Product.
     * @return void
     */
    public function on_product_stock_change($product)
    {
        try {
            if (is_object($product) && method_exists($product, 'get_id')) {
                $this->queue_stock_change((int) $product->get_id());
            }
        } catch (\Throwable $e) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf('wp2ai: WooCommerce call WC_Product::get_id failed in a stock change — %s: %s in %s:%d. The stock reaches wp2ai with the product\'s next sync.', get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()));
        }
    }

    /**
     * Records a product or variation whose stock status WooCommerce just set
     * (woocommerce_product_set_stock_status,
     * woocommerce_variation_set_stock_status). See on_product_stock_change().
     *
     * @param int $product_id Product or variation ID.
     * @return void
     */
    public function on_product_stock_status_change($product_id)
    {
        $this->queue_stock_change((int) $product_id);
    }

    /**
     * Notes a stock change and arms its push at shutdown, once per request,
     * on a connected site only.
     *
     * @param int $product_id Product or variation ID.
     * @return void
     */
    private function queue_stock_change($product_id)
    {
        if ($product_id <= 0 || '' === (string) WP2AI_Storage::get('connector_id') || '' === (string) WP2AI_Storage::get('connector_secret')) {
            return;
        }
        if (empty(self::$pending_stock_changes)) {
            add_action('shutdown', array($this, 'flush_stock_changes'), PHP_INT_MAX - 1);
        }
        self::$pending_stock_changes[(int) $product_id] = true;
    }

    /**
     * Sends the stock changes of this request (shutdown), through the engine.
     *
     * @return void
     */
    public function flush_stock_changes()
    {
        $ids = array_keys(self::$pending_stock_changes);
        self::$pending_stock_changes = array();
        if (empty($ids)) {
            return;
        }
        try {
            self::engine()->flush_stock_pushes($ids);
        } catch (\Throwable $e) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf('wp2ai: the stock push of products %s failed — %s: %s in %s:%d. The stock reaches wp2ai with each product\'s next sync.', implode(', ', $ids), get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()));
        }
    }

    /**
     * Queues a post whose categories or tags changed.
     *
     * @param int    $object_id  Object ID.
     * @param array  $terms      Terms as passed.
     * @param array  $tt_ids     Term taxonomy IDs now set.
     * @param string $taxonomy   Taxonomy.
     * @param bool   $append     Whether terms were appended.
     * @param array  $old_tt_ids Term taxonomy IDs set before.
     * @return void
     */
    public function on_set_object_terms($object_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids)
    {
        if ('category' !== $taxonomy && 'post_tag' !== $taxonomy) {
            return;
        }
        $before = array_map('intval', (array) $old_tt_ids);
        $now    = array_map('intval', (array) $tt_ids);
        // Appended: $tt_ids only holds the terms passed, added to the others.
        if ($append) {
            $now = array_values(array_unique(array_merge($before, $now)));
        }
        sort($now);
        sort($before);
        if ($now === $before) {
            return;
        }
        $this->queue_post_processing($object_id, 'plugin_terms');
    }

    /**
     * Queues a post whose featured image, builder content or SEO meta changed
     * (POST_PROCESSING_META_KEYS). Hooked to added_, updated_ and
     * deleted_post_meta; updated_post_meta only fires for a new value.
     *
     * @param int|int[] $meta_id   Meta ID, or IDs for a deletion.
     * @param int       $object_id Post ID.
     * @param string    $meta_key  Meta key.
     * @return void
     */
    public function on_post_meta_change($meta_id, $object_id, $meta_key)
    {
        if (isset(self::TEMPLATE_META_KEYS[$meta_key])) {
            $this->on_template_meta_change($object_id, $meta_key);
        }
        if (!in_array($meta_key, self::POST_PROCESSING_META_KEYS, true)) {
            return;
        }
        if ('_thumbnail_id' === $meta_key) {
            $reason = 'plugin_featured_image';
        } elseif ('_elementor_data' === $meta_key || '_bricks_page_content_2' === $meta_key) {
            $reason = 'plugin_edit';
        } else {
            $reason = 'plugin_seo_meta';
        }
        $this->queue_post_processing($object_id, $reason);
    }

    // ─── Template changes ────────────────────────────────────────────────────
    //
    // A raw fact for wp2ai: a template rendered on other pages changed. Which
    // pages to read again is wp2ai's decision; nothing here looks for them.

    /**
     * save_post of a template (TEMPLATE_POST_TYPES): created, updated, or
     * trashed. Returns at once for any other post type, so an ordinary save
     * costs one array lookup. Revisions and autosaves have their own post
     * type and never match.
     *
     * @param int     $post_id Post ID.
     * @param WP_Post $post    Post.
     * @param bool    $update  Whether this is an update of an existing post.
     * @return void
     */
    public function on_template_save($post_id, $post, $update = true)
    {
        if (!is_object($post) || !isset($post->post_type) || !isset(self::TEMPLATE_POST_TYPES[$post->post_type])) {
            return;
        }
        $action = !$update ? 'created' : ('trash' === $post->post_status ? 'trashed' : 'updated');
        $this->record_template_post_change($post, $action);
    }

    /**
     * updated_option / added_option: an option of TEMPLATE_OPTIONS, or a
     * classic widget's widget_* option. Any other option returns after a
     * lookup and a prefix compare.
     *
     * @param string $option Option name.
     * @return void
     */
    public function on_template_option_change($option)
    {
        $option = (string) $option;
        if (isset(self::TEMPLATE_OPTIONS[$option])) {
            $source = self::TEMPLATE_OPTIONS[$option];
        } elseif (0 === strncmp($option, 'widget_', 7)) {
            $source = 'wordpress';
        } else {
            return;
        }
        // A widget area and its widgets are one thing to wp2ai: one entry.
        $is_widgets = 'sidebars_widgets' === $option || 0 === strncmp($option, 'widget_', 7);
        $this->record_template_change(array(
            'key'         => $is_widgets ? 'widgets' : 'option:' . $option,
            'source'      => $source,
            'object'      => $is_widgets ? 'widgets' : 'option',
            'object_type' => $is_widgets ? 'widgets' : $option,
            'action'      => 'updated',
        ));
    }

    // ─── WP Cron: poll pending events ────────────────────────────────────────

    /**
     * Registers the WP Cron schedule and event on plugin activation.
     * Call this from WP2AI_Plugin::activate().
     *
     * Idempotent: when the hook is already scheduled on CRON_INTERVAL this does
     * nothing at all. That matters because WP2AI_Plugin::init() calls it
     * unconditionally on plugins_loaded, so it runs on every page view, every REST
     * request and every cron tick. Unconditionally clearing and re-creating the entry
     * meant rewriting WordPress' cron option that often, and two requests racing to
     * rewrite it is what produces the 'could_not_set' failures in the debug log.
     * The track B loopback dispatcher makes that worse by construction: every
     * synchronisation is now several REST requests instead of one cron process,
     * and each one of them was another rewrite.
     *
     * The self-healing intent documented at that call site is untouched. If the
     * entry is gone — a ZIP update that bypasses register_activation_hook being
     * the case it was written for — wp_next_scheduled() returns false and the
     * original clear-and-recreate runs exactly as before, cleaning up any
     * duplicate or stale-interval entries on the way.
     *
     * The early return tests the registered schedule, not merely the presence of an
     * event. Presence alone was enough while there was only ever one interval, but a
     * site connected before 0.6.105 has a live entry on wp2ai_1min, and that entry
     * would satisfy a presence check forever — the interval change would reach new
     * installs only. Comparing against CRON_INTERVAL makes the rewrite happen exactly
     * once per site, on the first request after the update, and never again.
     *
     * @return void
     */
    public static function schedule_cron()
    {
        // Manually ensure the custom interval exists before scheduling.
        // During register_activation_hook, the cron_schedules filter has not fired yet,
        // so wp2ai_5min would not be recognised and wp_schedule_event would fail silently.
        add_filter('cron_schedules', array(__CLASS__, 'add_cron_interval'));

        // Already scheduled on the expected interval: nothing to repair, and nothing
        // worth writing. wp_get_schedule() reads the slug stored on the event itself,
        // so it still identifies wp2ai_1min although that interval is no longer
        // registered.
        if (wp_next_scheduled(self::CRON_HOOK) && self::CRON_INTERVAL === wp_get_schedule(self::CRON_HOOK)) {
            return;
        }

        // Clear ALL existing events for this hook (removes duplicates and stale intervals).
        wp_unschedule_hook(self::CRON_HOOK);

        wp_schedule_event(time(), self::CRON_INTERVAL, self::CRON_HOOK);
    }

    /**
     * Clears the cron schedule on plugin deactivation.
     *
     * Every occurrence of the polling event goes, not only the next one: two
     * requests that both find it missing can each schedule one.
     *
     * @return void
     */
    public static function unschedule_cron()
    {
        wp_unschedule_hook(self::CRON_HOOK);
    }

    /**
     * Registers the custom 5-minute cron interval.
     *
     * The previous wp2ai_1min interval is deliberately not registered any more: it
     * has no remaining user, and leaving it available would let a stale entry keep
     * rescheduling itself every minute. schedule_cron() migrates such an entry on the
     * first request after the update.
     *
     * @param array<string, array<string, mixed>> $schedules Existing schedules.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function add_cron_interval($schedules)
    {
        $schedules[self::CRON_INTERVAL] = array(
            'interval' => 300,
            'display'  => __('Every 5 minutes (wp2ai)', 'mcp-connector-for-wp2ai'),
        );

        return $schedules;
    }

    // ─── Endpoint: preview-token ─────────────────────────────────────────────

    /**
     * Generates a short-lived signed preview URL for a WordPress post.
     *
     * Allows the Flutter app to render any post — including drafts — in a WebView
     * without requiring a WordPress login session. The token is HMAC-SHA256 signed
     * with the connector_secret and valid for 30 minutes.
     *
     * The generated URL is loaded by Flutter's WebView; the template_redirect hook
     * (handle_preview_redirect) validates the token on arrival and temporarily
     * elevates the request to an admin session so WordPress serves the preview.
     *
     * @param WP_REST_Request $request  REST request containing post_id route param.
     * @return WP_REST_Response|WP_Error
     */
    public function handle_preview_token($request)
    {
        $post_id     = (int) $request->get_param('post_id');
        $body        = $request->get_json_params();
        $revision_id = isset($body['revision_id']) ? (int) $body['revision_id'] : null;

        $post = get_post($post_id);
        if (!$post) {
            return new WP_Error('post_not_found', "Post {$post_id} not found.", array('status' => 404));
        }

        // If the requested post is a WordPress revision, transparently redirect
        // the preview to the parent post. This makes the endpoint resilient to
        // callers that accidentally pass a revision ID (e.g. wp_revision_id from
        // action_logs) instead of the live post ID. Revisions have no permalink
        // of their own, so previewing them directly always produces a 404.
        if ($post->post_type === 'revision' && $post->post_parent > 0) {
            $parent = get_post($post->post_parent);
            if ($parent) {
                $post_id = (int) $parent->ID;
                $post    = $parent;
            }
        }

        $secret = (string) WP2AI_Storage::get('connector_secret');
        if (empty($secret)) {
            return new WP_Error('not_paired', 'Site is not paired.', array('status' => 503));
        }

        // Build token: HMAC-SHA256(post_id:expiry_timestamp, connector_secret)
        $expiry  = time() + 1800; // 30-minute window
        $payload = $post_id . ':' . $expiry;
        $token   = hash_hmac('sha256', $payload, $secret);

        // If a revision_id is provided and belongs to this post, use get_preview_post_link()
        // which generates the correct WordPress preview URL with nonce — no admin session needed
        // as long as the token auth in handle_preview_redirect elevates the request.
        if ($revision_id) {
            $revision = wp_get_post_revision($revision_id);
            if ($revision && (int) $revision->post_parent === $post_id) {
                // Build the preview URL manually — we do NOT use get_preview_post_link()
                // or preview_nonce here because handle_preview_redirect intercepts the
                // request at init:1 and strips preview_id from $_GET before WordPress
                // processes the query. The native WP preview mechanism (_show_post_preview)
                // is intentionally bypassed to prevent Elementor Mega Menu from entering
                // broken code paths (null term → WP_Error permalink → fatal) that only
                // trigger when preview_id is present in the WP query context.
                // Content substitution is handled entirely by our own filters in
                // handle_preview_redirect (the_content for Gutenberg, get_post_metadata
                // for Elementor/Bricks).
                // Use our own wp2ai_rid parameter (not WordPress's preview_id)
                // so WordPress never triggers its native preview mechanism.
                // preview_id is a WP-reserved var that alters WP_Query state and
                // breaks third-party plugins (e.g. Elementor Mega Menu fatal).
                $permalink   = get_permalink($post_id);
                $preview_url = add_query_arg(
                    array(
                        'wp2ai_rid'   => $revision_id,
                        'wp2ai_token' => $token,
                        'wp2ai_exp'   => $expiry,
                    ),
                    $permalink
                );
                return rest_ensure_response(array(
                    'preview_url' => $preview_url,
                    'expires_at'  => $expiry,
                    'post_id'     => $post_id,
                    'revision_id' => $revision_id,
                    'post_status' => $post->post_status,
                ));
            }

            // Same silent-failure class as the one hardened in handle_preview_redirect:
            // the caller explicitly asked to preview a revision, the revision could not
            // be tied to this post, and we fall through to a live preview URL that looks
            // exactly like a successful one. The app then shows a preview of the wrong
            // content with nothing to explain why.
            // Only reachable after legitimate validation — the post exists, the site is
            // paired, and a revision_id was explicitly supplied — so this cannot become
            // noise. Log-only: the response returned to the caller is unchanged.
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic, not debug code; see the comment above.
            error_log(sprintf(
                'wp2ai: preview token requested for a revision that could not be resolved — requested revision_id=%d, resolved revision=%s, its post_parent=%s, expected post_id=%d. Returning a live preview URL instead.',
                $revision_id,
                $revision ? (int) $revision->ID : 'not a revision',
                $revision ? (int) $revision->post_parent : 'n/a',
                $post_id
            ));
        }

        // Default: preview the post itself (no revision).
        // Use get_permalink() as the base URL so WordPress never issues a
        // canonical redirect that would strip our query params. Pass the
        // post_id via wp2ai_pid (a dedicated parameter) so handle_preview_redirect
        // can validate the token without relying on ?p= or ?page_id= —
        // both of which trigger redirects on pretty-permalink sites.
        $permalink   = get_permalink($post_id);
        $preview_url = add_query_arg(
            array(
                'wp2ai_pid'   => $post_id,
                'wp2ai_token' => $token,
                'wp2ai_exp'   => $expiry,
            ),
            $permalink
        );

        return rest_ensure_response(array(
            'preview_url' => $preview_url,
            'expires_at'  => $expiry,
            'post_id'     => $post_id,
            'post_status' => $post->post_status,
        ));
    }

    /**
     * Validates an incoming wp2ai preview token on template_redirect.
     *
     * When the Flutter WebView loads the preview URL generated by handle_preview_token,
     * WordPress processes it through template_redirect. This hook intercepts requests
     * that carry a valid wp2ai_token, authenticates them as the site administrator,
     * and lets WordPress render the preview normally (including for draft posts and
     * all page builders — Elementor, Bricks, Gutenberg, Divi, etc.).
     *
     * Security properties:
     *  - HMAC-SHA256 signed with connector_secret (never exposed to the client)
     *  - Timestamp expiry: tokens are valid for 5 minutes only
     *  - hash_equals() comparison — timing-attack resistant
     *  - Read-only: sets current user for rendering only, creates no session
     *
     * @return void
     */
    public function handle_preview_redirect()
    {
        // No nonce anywhere in this handler: it serves a preview link opened from
        // the wp2ai app, not a form this site rendered, so no nonce can travel with
        // it. Authentication is the HMAC-SHA256 signature in wp2ai_token, signed
        // with the connector secret, bound to post ID and expiry and compared with
        // hash_equals(); the request is abandoned below unless it validates. Every
        // read here is either cast to int or fed into that signature check.
        // Only act when our token parameters are present
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Authenticated by the HMAC signature in wp2ai_token, verified below.
        $token   = isset($_GET['wp2ai_token']) ? sanitize_text_field(wp_unslash($_GET['wp2ai_token'])) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Authenticated by the HMAC signature in wp2ai_token, verified below.
        $expiry  = isset($_GET['wp2ai_exp'])   ? (int) $_GET['wp2ai_exp']                  : 0;
        // wp2ai_pid is our dedicated parameter — used on permalink-based URLs
        // (get_permalink() base) where ?p= / ?page_id= would trigger a WordPress
        // canonical redirect and strip our token. Fall back to ?p= and ?page_id=
        // for legacy URLs generated before 0.6.24.
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Post ID cast to int and bound into the HMAC payload verified below.
        if (isset($_GET['wp2ai_pid'])) {
            $post_id = (int) $_GET['wp2ai_pid'];
        } elseif (isset($_GET['p'])) {
            $post_id = (int) $_GET['p'];
        } elseif (isset($_GET['page_id'])) {
            $post_id = (int) $_GET['page_id'];
        } else {
            $post_id = 0;
        }
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        // When previewing a revision via its parent permalink, there is no ?p= in
        // the URL. Resolve the parent post ID from wp2ai_rid (our custom revision ID
        // param) so the HMAC validation below can reconstruct the correct payload.
        // We use wp2ai_rid instead of WordPress's native preview_id to avoid
        // triggering WP's preview mechanism which breaks third-party plugins.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Revision ID cast to int; the request still has to pass the HMAC check below.
        if ($post_id <= 0 && isset($_GET['wp2ai_rid'])) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Revision ID cast to int; the request still has to pass the HMAC check below.
            $rid      = (int) $_GET['wp2ai_rid']; // must be a variable — wp_get_post_revision() expects &$post
            $revision = wp_get_post_revision($rid);
            if ($revision) {
                $post_id = (int) $revision->post_parent;
            }
        }

        if (empty($token) || $expiry <= 0 || $post_id <= 0) {
            return; // Not a wp2ai preview request — proceed normally
        }

        // Reject expired tokens before doing any crypto
        if (time() > $expiry) {
            wp_die(
                esc_html__('This preview link has expired. Please generate a new one from the wp2ai app.', 'mcp-connector-for-wp2ai'),
                esc_html__('Preview Expired', 'mcp-connector-for-wp2ai'),
                array('response' => 410)
            );
        }

        $secret = (string) WP2AI_Storage::get('connector_secret');
        if (empty($secret)) {
            return; // Site not paired — fall through to normal WP behaviour
        }

        // Verify HMAC signature
        $payload  = $post_id . ':' . $expiry;
        $expected = hash_hmac('sha256', $payload, $secret);

        if (!hash_equals($expected, $token)) {
            wp_die(
                esc_html__('Invalid preview token.', 'mcp-connector-for-wp2ai'),
                esc_html__('Access Denied', 'mcp-connector-for-wp2ai'),
                array('response' => 403)
            );
        }

        // Token is valid — temporarily elevate to administrator so WordPress
        // serves the preview (drafts require an authenticated user with edit_posts).
        // We use the first administrator on the site; no persistent session is created.
        $admins = get_users(array('role' => 'administrator', 'number' => 1, 'fields' => 'ids'));
        if (!empty($admins)) {
            wp_set_current_user((int) $admins[0]);
        }

        // Revision content substitution via our own wp2ai_rid parameter.
        //
        // We deliberately avoid WordPress's native preview_id mechanism because it
        // alters WP_Query state in a way that breaks third-party plugins (Elementor
        // Mega Menu calls get_term_link() on a null term → WP_Error → fatal).
        // wp2ai_rid is an unknown parameter to WordPress — it passes through query
        // parsing without triggering any native preview behaviour.
        // We substitute revision content via targeted filters below.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reached only after the HMAC signature above validated; value cast to int.
        if (isset($_GET['wp2ai_rid']) && $post_id > 0) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reached only after the HMAC signature above validated; value cast to int.
            $preview_revision_id = (int) $_GET['wp2ai_rid'];
            $revision            = wp_get_post_revision($preview_revision_id);

            if ($revision && (int) $revision->post_parent === $post_id) {

                // ── Provenance gate: only wp2ai's own revisions are previewable ───────
                // A valid token resolves any revision whose post_parent matches, so
                // without this check the preview link renders whatever sits in the
                // revision row — including rows written by another plugin, an import, or
                // a direct database write. The token proves the request came from the
                // wp2ai app; it says nothing about who authored the revision it points at.
                //
                // Provenance is the right control here rather than sanitisation on read.
                // wp2ai deliberately writes revision content with kses_remove_filters()
                // (see the create_revision path), because running wp_kses_post() over
                // serialized Gutenberg HTML corrupts the JSON attributes embedded in block
                // comments. Re-running kses at substitution time would therefore break the
                // render it is meant to protect. Bounding *which* revisions may be
                // substituted is the check that actually narrows what the preview can put
                // on screen.
                //
                // _wp2ai_fields_changed is written by every wp2ai revision-creation path
                // (handle_create_revision, submit_for_review and apply_content_patch), and
                // is already used as exactly this provenance test when deciding whether the
                // latest revision came from wp2ai or from a human edit.
                //
                // No legacy fallback: every revision predating this meta lives on two test
                // sites controlled by the maintainer, so there is no production revision to
                // stay compatible with. A revision without the meta is simply not
                // substituted and WordPress renders the live post, which is the same
                // outcome as an unresolvable revision above.
                $is_wp2ai = !empty(get_metadata('post', $preview_revision_id, '_wp2ai_fields_changed', true));

                if (!$is_wp2ai) {
                    // Same silent-failure class as the unresolved-revision branch below:
                    // the visitor gets the live page and nothing distinguishes that from a
                    // preview that worked. Record which revision was refused and why.
                    // Log-only — no change to what is rendered.
                    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic, not debug code; see the comment above.
                    error_log(sprintf(
                        'wp2ai: preview revision %d on post %d carries no _wp2ai_fields_changed meta — not created by wp2ai, refusing to substitute it. Serving live content instead.',
                        $preview_revision_id,
                        $post_id
                    ));
                    return;
                }

                // ── Gutenberg: substitute revision post_content on the queried post ───
                // For Elementor/Bricks, content lives in builder meta (handled below).
                // For Gutenberg, post_content IS the content.
                //
                // The substitution happens on the_posts, not on the_content. WordPress
                // hands the_posts the WP_Post objects the main query just fetched, and
                // WP_Query::the_post() feeds exactly those objects to setup_postdata(),
                // which rebuilds the $pages global from $post->post_content. Writing the
                // revision content there makes it the post's real content for the rest of
                // the request: the_content then applies to it exactly as it applies to any
                // post, and nothing has to return a substituted value out of an output
                // filter. Every the_content callback sees it, core's
                // apply_block_hooks_to_content_from_post_object at priority 8 included, so
                // the preview keeps the Block Hooks output that v0.6.131 was about.
                //
                // This replaces a the_content callback that discarded its own $content and
                // returned the revision string instead. That rendered correctly, but it
                // bypassed the $pages global entirely and so returned the whole revision on
                // every page of a paginated post — <!--nextpage--> was ignored in preview.
                // Going through the_posts restores pagination, because setup_postdata()
                // splits the substituted content exactly as it splits live content.
                //
                // the_posts, deliberately, and never posts_results. WP_Query calls
                // update_post_caches() between the two, which does wp_cache_add() on every
                // post object it was handed. Substituting in posts_results would therefore
                // write revision content into the object cache, and on a site running a
                // persistent backend (Redis, Memcached) it would then be served to ordinary
                // visitors. the_posts runs after that priming, so the modified object stays
                // request-scoped: WP_Post::get_instance() rebuilds a fresh instance from the
                // cached row on every later lookup.
                //
                // Restricted to post_content-based editors. Elementor and Bricks pages keep
                // residual post_content, so !empty($revision_content) is true for them too
                // and the substitution used to be attached on builder pages as well. Running
                // late, it then replaced the markup Elementor had already rendered through
                // the_content, serving the preview as raw unstyled content — fixed at
                // v0.6.72 by the editor-type guard below, which is what keeps builders out
                // and must stay. Builder previews go through the get_post_metadata filter
                // further down instead — do not attach both.
                //
                // detect_builder() is called on the live post: the metadata filter below is
                // not registered yet, so the builder metas it reads are the real ones. It
                // also runs before the main query, so the substitution registered just after
                // it cannot feed back into editor detection.
                $live_post_content = (string) get_post_field('post_content', $post_id);
                $editor_type       = $this->detect_builder($post_id, $live_post_content);

                if ($editor_type !== 'elementor' && $editor_type !== 'bricks') {
                    $revision_content = $revision->post_content;
                    if (!empty($revision_content)) {
                        add_filter(
                            'the_posts',
                            function ($posts, $query) use ($post_id, $revision_content) {
                                // Guard: the main query only, so secondary queries run by
                                // widgets, related-post blocks or shortcodes keep the live
                                // content, and inside it only the previewed post.
                                if (!$query->is_main_query()) {
                                    return $posts;
                                }
                                foreach ($posts as $queried_post) {
                                    if ((int) $queried_post->ID === $post_id) {
                                        $queried_post->post_content = $revision_content;
                                    }
                                }
                                return $posts;
                            },
                            10,
                            2
                        );
                    }
                }

                // ── Elementor / Bricks: inject builder metas from the revision ────────
                // These builders read _elementor_data / _bricks_page_content_2 from
                // get_post_meta() on the live parent post at render time. Intercept those
                // reads and return the revision's stored values instead.
                // Request-scoped only — no DB writes, no side effects.
                $revision_el_data     = get_metadata('post', $preview_revision_id, '_elementor_data', true);
                $revision_bricks_data = get_metadata('post', $preview_revision_id, '_bricks_page_content_2', true);
                // Bricks only renders an array (Database::get_data). A revision
                // created before 0.6.133 holds a JSON string: hand Bricks the
                // decoded list, or nothing, rather than a value it renders empty.
                if (is_string($revision_bricks_data) && $revision_bricks_data !== '') {
                    $decoded              = json_decode($revision_bricks_data, true);
                    $revision_bricks_data = is_array($decoded) ? $decoded : '';
                }

                if (!empty($revision_el_data) || !empty($revision_bricks_data)) {
                    add_filter(
                        'get_post_metadata',
                        function ($value, $object_id, $meta_key, $single) use ($post_id, $revision_el_data, $revision_bricks_data) {
                            if ((int) $object_id !== $post_id) {
                                return $value;
                            }
                            if ($meta_key === '_elementor_data' && !empty($revision_el_data)) {
                                return $single ? $revision_el_data : array($revision_el_data);
                            }
                            if ($meta_key === '_bricks_page_content_2' && !empty($revision_bricks_data)) {
                                return $single ? $revision_bricks_data : array($revision_bricks_data);
                            }
                            // Neutralise Elementor's element cache for this request.
                            // Elementor caches the rendered HTML of every element in
                            // _elementor_element_cache and serves it without ever
                            // reading _elementor_data. Left alone, it makes the
                            // substitution above pointless: the filter runs correctly,
                            // returns the revision's data, and Elementor never asks for
                            // it — the preview then shows the same cached HTML as the
                            // live page, which predates the revision being previewed.
                            // Returning an empty value makes Document::get_document_cache()
                            // see no valid cache and re-render from the substituted
                            // _elementor_data. Request-scoped like the rest of this
                            // filter: no DB write, the stored cache is untouched.
                            if ($meta_key === '_elementor_element_cache') {
                                return $single ? '' : array();
                            }
                            return $value;
                        },
                        10,
                        4
                    );
                }
            } else {
                // Reaching here means a wp2ai preview was genuinely requested — the
                // token, expiry and HMAC checks above all passed — but the revision
                // could not be tied to this post. Rendering deliberately continues
                // untouched: the visitor gets the live page, which is the right
                // behaviour, but it is indistinguishable from a preview that worked.
                // That silence is what makes this case expensive to diagnose after the
                // fact, so record the four values needed to tell the causes apart:
                // a bad wp2ai_rid, an ID that is not a revision, or a revision
                // belonging to another post.
                // Log-only — no change to what is rendered, nothing shown to the visitor.
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic, not debug code; see the comment above.
                error_log(sprintf(
                    'wp2ai: preview revision could not be resolved — requested wp2ai_rid=%d, resolved revision=%s, its post_parent=%s, expected post_id=%d. Serving live content instead.',
                    $preview_revision_id,
                    $revision ? (int) $revision->ID : 'not a revision',
                    $revision ? (int) $revision->post_parent : 'n/a',
                    $post_id
                ));
            }
        }

        // WordPress will now render the post normally — wp2ai_rid is unknown to WP,
        // no native preview mechanism is triggered, revision content is injected
        // via our filters above.
        // No return value — execution continues through the standard template stack.
    }
}

spl_autoload_register(array('WP2AI_Core', 'autoload'));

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
class WP2AI_REST_API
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
     * Lifetime, in seconds, of a signed /media/{id}/image proxy token.
     *
     * Long enough for a media list to be rendered and its thumbnails fetched,
     * short enough that a leaked URL (browser history, referrer, shared screenshot)
     * stops working quickly.
     *
     * Counted from the first request for a given attachment: generate_media_image_token()
     * remembers the token in force per media ID and hands the same one back until it
     * expires, so this is the real lifetime of every token, not an upper bound. It is
     * therefore also the ceiling of the Cache-Control max-age on the token path: a
     * wider value means a stable proxy_url for longer, hence fewer thumbnail refetches,
     * at the cost of a leaked URL staying live for longer. 60 minutes is the balance
     * agreed for the media grid; the 15 minutes it replaces made the app re-download
     * every thumbnail four times an hour.
     *
     * Unrelated to the preview token in handle_preview_token(), which has its own
     * 30-minute window: that one elevates a request to an admin session on the whole
     * site, this one grants one attachment's bytes. They are not two values of the
     * same thing and must not be merged into a shared constant.
     */
    const MEDIA_IMAGE_TOKEN_TTL = 3600; // 60 minutes

    /**
     * Floor, in seconds, for the max-age of a token-authenticated image response.
     *
     * A request served a few seconds before the token's window closes would otherwise
     * get max-age=0 or a negative value. This keeps the directive meaningful without
     * letting a cached copy live meaningfully past its credential.
     */
    const MEDIA_IMAGE_CACHE_MIN_MAX_AGE = 60; // 1 minute

    /**
     * max-age, in seconds, for a Bearer-authenticated image response.
     *
     * That path carries no exp to bound the response with, and its callers are
     * server-side (MCP). A short window is all it needs — the previous 24h was never
     * justified for a credentialed response.
     */
    const MEDIA_IMAGE_CACHE_BEARER_MAX_AGE = 60; // 1 minute

    /**
     * Lifetime, in seconds, of the per-post debounce transient set before an
     * end-of-request push.
     *
     * A single Gutenberg edit fires save_post several times across consecutive
     * requests (the post itself, then meta and taxonomy writes). Deduplicating
     * within one request is not enough; this window collapses the burst that
     * spans requests into a single push.
     */
    const POST_PUSH_DEBOUNCE_TTL = 10; // 10 seconds

    /**
     * Timeout, in seconds, of the end-of-request push triggered by save_post.
     *
     * Deliberately short, and deliberately blocking: 'blocking' => false is what
     * exhausted the PHP-FPM pool and produced the 503s fixed in 113bb09. A push
     * that cannot complete in this window is dropped — the next full sync picks
     * the post up — rather than held open on a request the user is waiting on.
     */
    const POST_PUSH_TIMEOUT = 5; // 5 seconds

    /**
     * Longest timeout, in seconds, of one enqueue_post_processing call made at
     * the end of a request that changed a post, where the response has already
     * been handed back (PHP-FPM, LiteSpeed: finish_response_to_visitor()). The
     * call only records the request on wp2ai's side.
     */
    const POST_PROCESSING_TIMEOUT = 3; // 3 seconds

    /**
     * Total time, in seconds, those blocking calls may spend on one request.
     * A bulk edit of many posts sends one call per post: past this budget the
     * rest are logged as not queued rather than hold the PHP worker.
     */
    const POST_PROCESSING_BUDGET = 3; // 3 seconds

    /**
     * Timeout, in seconds, of an enqueue_post_processing call where the
     * response cannot be handed back first (neither fastcgi_finish_request()
     * nor litespeed_finish_request(), e.g. mod_php): the call is non-blocking and the visitor waits at most this
     * long per post, however slow wp2ai answers. Applied to the curl handle
     * by shorten_post_processing_curl(): WordPress' own floor is 1 s.
     */
    const POST_PROCESSING_NONBLOCKING_TIMEOUT = 0.5; // 500 ms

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
     * Option holding the position of an in-progress full-site sync walk.
     *
     * Shape: event_id, offset, total, batches, started_at, updated_at.
     * Absent when no walk is running — its presence is what "a sync is in progress"
     * means. Stored locally rather than in the wp_connector_events payload the walk
     * belongs to, because the plugin has no way to write that payload back:
     * get_pending_events only ever hands out 'pending' rows and mark_event_done only
     * writes a terminal status. This side of the wire is the only place the position
     * can live.
     */
    const SYNC_WALK_OPTION = 'wp2ai_sync_walk';

    /**
     * Cron hook that advances an in-progress sync walk by one batch.
     */
    const SYNC_WALK_STEP_HOOK = 'wp2ai_sync_walk_step';

    /**
     * Option holding the outcome of the last full sync walk, written by
     * finish_sync_walk() and shown on the plugin's admin page. Kept locally so the
     * site owner sees why a sync failed without access to the wp2ai backend.
     */
    const LAST_SYNC_WALK_OPTION = 'wp2ai_last_sync_walk';

    /**
     * Posts left out, with their cause, by the walk a client drives itself
     * (note_site_walk_batch()), from its first batch to its last.
     */
    const CLIENT_WALK_UNSENT_OPTION = 'wp2ai_client_walk_unsent';

    /**
     * Posts left out a walk keeps with their cause for its report; beyond,
     * they are only counted. Their causes then fill most of the 4000
     * characters mark_event_done keeps.
     */
    const SYNC_UNSENT_KEEP = 50;

    /**
     * Characters of a failed loopback's response body kept in its error message.
     *
     * Long enough to reach the PHP exception name and message inside a WordPress
     * fatal-error payload, and well under the 4000-character cap mark_event_done
     * applies to error_message, even with the sync walk's own prefix added.
     */
    const LOOPBACK_ERROR_BODY_MAX = 2000;

    /**
     * Option where a /trigger-sync loopback records the PHP fatal error that ended
     * it, for dispatch_loopback_sync() to read once the loopback has failed.
     *
     * WordPress only puts error_get_last() in its JSON fatal-error body while
     * WP_DEBUG_DISPLAY is on (_wp_die_process_input()), which production sites
     * commonly turn off, and not at all once headers are already sent. Recording
     * it from the loopback itself is what makes type, file and line available
     * whatever the site's debug settings. See arm_loopback_fatal_capture().
     */
    const LOOPBACK_FATAL_OPTION = 'wp2ai_loopback_fatal';

    /**
     * Header carrying the id that ties a recorded fatal to the loopback that
     * dispatched it, so two overlapping loopbacks never read each other's error.
     */
    const LOOPBACK_ID_HEADER = 'X-WP2AI-Loopback-Id';

    /**
     * Loopback id armed for fatal capture in the current request, or '' when this
     * request is not one of dispatch_loopback_sync()'s loopbacks.
     *
     * @var string
     */
    private $loopback_fatal_id = '';

    /**
     * Posts per batch — the ceiling handle_trigger_sync() accepts.
     *
     * A 45-post batch was measured at 2-3s on webndev.io (2026-07-31).
     */
    const SYNC_WALK_BATCH = 50;

    /**
     * Wall-clock seconds an execution may spend walking, measured from the clock.
     *
     * This is the walk's whole safety property. Batches are chained inside one
     * execution for as long as this budget holds, and a batch is only ever started
     * when what remains of the budget also covers its own timeout — so the execution
     * cannot end past the budget however many batches it chains. At the measured 2-3s
     * per batch that is 4-5 batches, 200-250 posts, in the execution that starts the
     * walk: a few-hundred-post site syncs in one go instead of one cron tick per 50.
     *
     * Deliberately half of the ~30s cap this file documents for our hosting: what it
     * protects against is being killed mid-walk with the event still open, and half
     * leaves room for whatever else the same request has already done.
     */
    const SYNC_WALK_EXECUTION_BUDGET = 15;

    /**
     * Budget, in seconds, below which another batch is not started.
     *
     * A batch given less than this has little chance of completing, and spending the
     * tail of the budget on one that will time out is worse than handing over to a
     * step with the position saved.
     */
    const SYNC_WALK_MIN_BATCH_BUDGET = 5;

    /**
     * Absolute ceiling, in seconds, on a single batch's loopback request.
     *
     * A batch is given the smaller of this and what is left of the execution budget,
     * so today the budget is always the binding one. It stays as its own bound so
     * that raising the budget later cannot silently allow a single batch to hang for
     * the whole of it.
     */
    const SYNC_WALK_TIMEOUT = 20;

    /**
     * Age, in seconds, past which $_SERVER['REQUEST_TIME_FLOAT'] is not treated as
     * the start of a normal web request.
     *
     * See sync_walk_deadline().
     */
    const SYNC_WALK_REQUEST_SANITY_AGE = 60;

    /**
     * Hard ceiling on batches in a single walk — 20 000 posts. Runaway guard.
     */
    const SYNC_WALK_MAX_BATCHES = 400;

    /**
     * Refusals in a row of the same batch by the wp2ai API, worth retrying
     * (5xx, 429, transport), after which a walk ends as failed. Retries are
     * spaced by api_retry_delay(): 5, 10, 20 min.
     */
    const SYNC_WALK_API_MAX_RETRIES = 3;

    /**
     * Seconds without progress after which the poll takes an in-progress walk over.
     *
     * Covers the case where a scheduled step never fired: the walk is picked up on
     * the next poll instead of waiting forever for a step that is not coming.
     */
    const SYNC_WALK_STALL_AFTER = 900; // 15 minutes

    /**
     * Seconds after which a walk is abandoned and its event closed as an error.
     *
     * The absolute backstop. A walk that is still not finished this long after it
     * started is not resumed — its event is failed with the progress it did make, so
     * it can never sit in 'processing' indefinitely.
     */
    const SYNC_WALK_MAX_AGE = 21600; // 6 hours

    /**
     * Seconds during which a newly requested full-site sync run is refused.
     *
     * Guards the *start* of a run, not the endpoint: /trigger-sync is a paginated
     * batch endpoint that every one of its callers hits repeatedly to walk the
     * site, so a cooldown applied per request would refuse batch 2 onwards and
     * break the walk itself. See handle_trigger_sync() for the shape that counts
     * as a run start.
     */
    const SYNC_COOLDOWN_TTL = 120; // 2 minutes

    /**
     * Transient holding the current sync cooldown.
     *
     * Its value is the absolute UNIX timestamp at which the cooldown lapses, so
     * the remaining delay can be reported exactly — WordPress exposes no way to
     * read a transient's remaining TTL. Unscoped by connection: one site is one
     * connection, so a single key is the whole domain.
     */
    const SYNC_COOLDOWN_TRANSIENT = 'wp2ai_sync_cooldown';

    /**
     * Post IDs queued by on_save_post, pushed once on 'shutdown'.
     *
     * Keyed by post ID so a post saved several times in the same request is
     * pushed once. Static: WordPress may instantiate this class more than once
     * per request, and the queue must stay single.
     *
     * @var array<int, true>
     */
    private static $pending_push_ids = array();

    /**
     * Whether the 'shutdown' flusher has already been registered this request.
     *
     * @var bool
     */
    private static $push_shutdown_hooked = false;

    /**
     * Posts changed in WordPress during this request, sent to wp2ai's
     * post-processing queue once on 'shutdown' — see queue_post_processing().
     *
     * @var array<int, string> Post ID => reason sent with the request.
     */
    private static $pending_processing = array();

    /**
     * True while the request is wp2ai's own work — a wp2ai/v1 REST route (MCP
     * writes, validations, sync-and-scrape) or the event poll. wp2ai queues
     * those writes itself, and a resync it triggered must never queue the post
     * again.
     *
     * @var bool
     */
    private static $post_processing_suppressed = false;

    /**
     * True during a non-blocking enqueue_post_processing call: its curl handle
     * gets POST_PROCESSING_NONBLOCKING_TIMEOUT (shorten_post_processing_curl()).
     *
     * @var bool
     */
    private static $post_processing_nonblocking_call = false;

    /**
     * Whether finish_response_to_visitor() already handed the response back
     * during this request.
     *
     * @var bool
     */
    private static $response_finished = false;

    /**
     * Whether the post change queue's 'shutdown' flusher is registered this request.
     *
     * @var bool
     */
    private static $post_change_shutdown_hooked = false;

    /**
     * Elementor control names that are technical inputs, never editorial text.
     *
     * Used by el_control_is_editorial() ONLY as a fallback, when a control
     * reaches us without its 'ai' key — see the comment there for why that
     * happens outside admin and REST contexts. Every field listed here is
     * already marked 'ai' => ['active' => false] by Elementor itself, so this
     * list only restores what the stripped definition no longer tells us.
     *
     * Being a list of names, it can only cover fields that exist today. It must
     * be revisited whenever Elementor or its addons ship widgets with new
     * technical text controls — a name absent from this list passes the
     * structural filter and would be treated as editorial content.
     */
    const EL_NON_EDITORIAL_FIELDS = array(
        'button_css_id',   // Button — custom CSS id applied to the <a>
        'youtube_url',     // Video — source URLs, one per provider
        'vimeo_url',
        'dailymotion_url',
        'videopress_url',
        'shortcode',       // Shortcode — raw shortcode source
        'anchor',          // Menu Anchor — in-page anchor name
        'address',         // Google Maps — geocoded address
        'carousel_name',   // Image Carousel — technical / accessibility label
    );

    /**
     * Postmeta keys Bricks stores its element list under, one per template area.
     *
     * Confirmed against Bricks 2.4.1 (functions.php: BRICKS_DB_PAGE_HEADER,
     * BRICKS_DB_PAGE_CONTENT, BRICKS_DB_PAGE_FOOTER). A regular page only ever
     * carries 'content'; 'header' and 'footer' are written exclusively on
     * bricks_template posts whose _bricks_template_type is header or footer
     * (Ajax::save_post, ajax.php:3104-3169).
     */
    const BRICKS_AREA_META_KEYS = array(
        'header'  => '_bricks_page_header_2',
        'content' => '_bricks_page_content_2',
        'footer'  => '_bricks_page_footer_2',
    );

    /**
     * Newest builder release each builder's extraction has been verified
     * against, as major.minor. Data saved by a newer release may use shapes
     * this plugin has never seen, which caps the extraction confidence at
     * 'partial' (see extraction_confidence()).
     */
    const EXTRACTION_VERIFIED_VERSIONS = array(
        'elementor' => '4.3',
        'bricks'    => '2.4',
    );

    /**
     * What the last builder projection saw, filled while it walks and read
     * right after by extraction_confidence(). Reset by each top-level
     * build_*_projected_html() call; null before any projection ran.
     *
     * @var array|null
     */
    private $projection_report = null;

    /**
     * Which path produced the last extract_content_text() result for a
     * builder page: 'projection', or 'fallback' when the projection came out
     * empty and the flat text extractor was used instead.
     *
     * @var string|null
     */
    private $last_extraction_path = null;

    /**
     * The post the current Elementor projection is analysing, set by
     * build_elementor_projected_html(). Resolves the V3 post-title dynamic tag
     * (el_v3_dynamic_text()); null when the caller did not name the post.
     *
     * @var int|null
     */
    private $projection_post_id = null;

    /**
     * Flag set to true only during wp2ai save operations (patch-content and
     * apply-revision). Used by fix_block_json_escapes() to gate the filter.
     */
    private static bool $wp2ai_saving = false;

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

    /**
     * Constructor — registers all hooks.
     */
    public function __construct()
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
        // Changes made in WordPress outside save_post: categories and tags, the
        // featured image, SEO meta. See queue_post_processing().
        add_action('set_object_terms', array($this, 'on_set_object_terms'), 10, 6);
        add_action('added_post_meta', array($this, 'on_post_meta_change'), 10, 3);
        add_action('updated_post_meta', array($this, 'on_post_meta_change'), 10, 3);
        add_action('deleted_post_meta', array($this, 'on_post_meta_change'), 10, 3);
        add_action('aioseo_insert_post', array($this, 'on_aioseo_insert_post'), 10, 1);
        add_action('_wp_put_post_revision', array($this, 'mark_own_write_revision'), 10, 1);
        add_filter('rest_request_before_callbacks', array($this, 'suppress_post_processing_for_own_routes'), 10, 3);
        add_action(self::CRON_HOOK, array($this, 'poll_and_execute_events'));
        add_action(self::SYNC_WALK_STEP_HOOK, array($this, 'run_sync_walk_step'));
        add_action('wp2ai_scrape_seo_immediate', array($this, 'scrape_seo_batch'));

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

        // Delete a media attachment permanently (wp_delete_attachment force=true).
        // The 'force' body param (default false) controls trash vs permanent delete.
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

        // Count media attachments grouped by type (image, video, audio, etc.).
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
     * @param WP_REST_Request $request REST request with post_id route param.
     * @return WP_REST_Response
     */
    public function handle_get_blocks($request)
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
        $ops_by_builder = array(
            'gutenberg' => array(
                'supported_ops'       => array('replace', 'insert_before', 'insert_after', 'delete', 'move', 'replace_all'),
                'builder_constraints' => array(
                    'insert_before'  => 'Supported for top-level blocks only (top_level=true). innerBlocks inside columns or groups cannot be used as insertion anchors.',
                    'insert_after'   => 'Supported for top-level blocks only (top_level=true).',
                    'move'           => 'Supported for top-level blocks only (top_level=true). Use "from" and "to" IDs.',
                    'content_format' => 'Content must use Gutenberg block markup (<!-- wp:paragraph --><p>...</p><!-- /wp:paragraph -->). Do NOT generate Elementor or Bricks JSON.',
                ),
            ),
            'elementor' => array(
                'supported_ops'       => array('replace', 'delete'),
                'builder_constraints' => array(
                    'insert_before'  => 'NOT SUPPORTED for Elementor. Inserting new widgets requires the Elementor editor. Use replace to update existing widget content instead.',
                    'insert_after'   => 'NOT SUPPORTED for Elementor. Same reason as insert_before.',
                    'move'           => 'NOT SUPPORTED for Elementor. Widget reordering requires the Elementor editor.',
                    'replace_all'    => 'NOT SUPPORTED for Elementor. The page content lives in _elementor_data, not in post_content.',
                    'replace'        => 'Replaces the text content of a widget (heading title, text-editor HTML, button text). The widget structure and styling are preserved — only the text field changes.',
                    'content_format' => 'For heading widgets: plain text or inline HTML (<strong>, <em>, <a>). For text-editor widgets: HTML paragraphs. Do NOT pass Gutenberg block markup.',
                ),
            ),
            'bricks' => array(
                'supported_ops'       => array('replace', 'delete'),
                'builder_constraints' => array(
                    'insert_before'  => 'NOT SUPPORTED for Bricks Builder. Element insertion requires the Bricks editor.',
                    'insert_after'   => 'NOT SUPPORTED for Bricks Builder.',
                    'move'           => 'NOT SUPPORTED for Bricks Builder.',
                    'replace_all'    => 'NOT SUPPORTED for Bricks Builder.',
                    'content_format' => 'Plain text or inline HTML only. Do NOT pass Gutenberg block markup or Elementor JSON.',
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
                'supported_ops'       => array('replace', 'replace_all'),
                'builder_constraints' => array('note' => "Builder '{$editor_type}' has limited block-level support. Only replace and replace_all are available."),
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
                    . '"<widget id>::<field>" (e.g. 040aa79::description_text). Pass that ID back verbatim in replace ops — '
                    . 'it targets that one field and leaves the rest of the widget untouched. Widgets with a single '
                    . 'editable field keep their bare widget ID.';
            }

            if ($has_repeater_ids) {
                $builder_info['builder_constraints']['repeater_ids'] =
                    'IDs of the form "<widget id>::<repeater>.<row>.<field>" (e.g. 040aa79::tabs.0.tab_title) address one row '
                    . 'of a repeating list (accordion, tabs, toggle, icon-list). THE ROW INDEX IS POSITIONAL, exactly like gb-N: '
                    . 'it is only valid for the current state of the post, and any write that adds or removes rows invalidates '
                    . 'every row index on that widget. Compose all ops for a given post in a single edit_blocks batch, and '
                    . 'call GET /blocks again before any further edit.';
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
                "The content in post_content is residual (not rendered on the front-end) and must NOT be edited or analysed. " .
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
                      . "call get_blocks and edit_blocks with wp_post_id {$source_id} to change the displayed content — "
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
     *   replace_all   — replace the entire post content (Gutenberg / Classic only)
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
            return $this->error_response('missing_ops', 'ops array is required and must not be empty.', 400);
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
                    $failed[] = array('index' => $i, 'reason' => 'Each op must be an object.');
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
                        if (empty($id)) { $failed[] = array('op' => $op, 'reason' => '"id" is required for replace.'); break; }

                        $result = $this->gb_path_replace($gb_blocks, $gb_path_map, $id, $content);
                        if ($result['success']) {
                            $applied[] = array('op' => 'replace', 'id' => $id);
                            $dirty = true;
                        } else {
                            $failed[] = array('op' => 'replace', 'id' => $id, 'reason' => $result['reason']);
                        }
                        break;

                    // ── insert_before / insert_after ─────────────────────────
                    case 'insert_before':
                    case 'insert_after':
                        if (empty($id))      { $failed[] = array('op' => $op, 'reason' => '"id" is required.');      break; }
                        if (empty($content)) { $failed[] = array('op' => $op, 'reason' => '"content" is required.'); break; }

                        $before = ($op === 'insert_before');
                        $result = $this->gb_path_insert($gb_blocks, $gb_path_map, $id, $content, $before);
                        if ($result['success']) {
                            $applied[] = array('op' => $op, 'id' => $id);
                            $dirty = true;
                        } else {
                            $failed[] = array('op' => $op, 'id' => $id, 'reason' => $result['reason']);
                        }
                        break;

                    // ── delete ───────────────────────────────────────────────
                    case 'delete':
                        if (empty($id)) { $failed[] = array('op' => $op, 'reason' => '"id" is required for delete.'); break; }

                        $entry = $this->gb_path_resolve($gb_path_map, $id);
                        if ($entry === null) {
                            $failed[] = array('op' => 'delete', 'id' => $id, 'reason' => "Block '{$id}' not found. Re-call GET /blocks to get the current block list.");
                            break;
                        }
                        // Defer deletion — local_idx/parent_path resolved at apply
                        // time so any inserts or moves in this batch don't stale them.
                        $pending_deletes[] = array('original_id' => $id);
                        break;

                    // ── move ─────────────────────────────────────────────────
                    case 'move':
                        if (empty($from) || empty($to)) { $failed[] = array('op' => $op, 'reason' => '"from" and "to" are required for move.'); break; }

                        $result = $this->gb_path_move($gb_blocks, $gb_path_map, $from, $to);
                        if ($result['success']) {
                            $applied[] = array('op' => 'move', 'from' => $from, 'to' => $to);
                            $dirty = true;
                        } else {
                            $failed[] = array('op' => 'move', 'from' => $from, 'to' => $to, 'reason' => $result['reason']);
                        }
                        break;

                    // ── replace_all ──────────────────────────────────────────
                    case 'replace_all':
                        if (empty($content)) { $failed[] = array('op' => $op, 'reason' => '"content" is required for replace_all.'); break; }

                        $gb_blocks   = parse_blocks(wp_kses_post($content));
                        $gb_path_map = array();
                        $this->gb_build_path_map($gb_blocks, array(), true, $gb_path_map);
                        $pending_deletes = array();
                        $applied[] = array('op' => 'replace_all');
                        $dirty = true;
                        break;

                    default:
                        $failed[] = array('op' => $op ?: '(empty)', 'reason' => "Unknown op '{$op}'. Supported: replace, insert_before, insert_after, delete, move, replace_all.");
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
                        $failed[] = array('op' => 'delete', 'id' => $del['original_id'], 'reason' => "Block '{$del['original_id']}' could not be located for deletion — it may have been removed by a preceding op in this batch.");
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
                        $failed[] = array('op' => 'delete', 'id' => $del['original_id'], 'reason' => "Block '{$del['original_id']}' could not be deleted — index out of range after prior ops.");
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
                $failed[] = array('index' => $i, 'reason' => 'Each op must be an object.');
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
                    if (empty($id)) { $failed[] = array('op' => $op, 'reason' => '"id" is required for replace.'); break; }

                    $result = $this->blocks_op_replace($editor_type, $post_content, $elementor_data, $bricks_data, $id, $content);
                    if ($result['success']) {
                        $this->blocks_apply_result($result, $post_content, $elementor_data, $bricks_data);
                        $applied[] = array('op' => 'replace', 'id' => $id);
                        $dirty = true;
                    } else {
                        $failed[] = array('op' => 'replace', 'id' => $id, 'reason' => $result['reason']);
                    }
                    break;

                // ── insert_before / insert_after ─────────────────────────────
                case 'insert_before':
                case 'insert_after':
                    if (empty($id)) { $failed[] = array('op' => $op, 'reason' => '"id" is required.'); break; }
                    if (empty($content)) { $failed[] = array('op' => $op, 'reason' => '"content" is required.'); break; }

                    $before = ($op === 'insert_before');
                    $result = $this->blocks_op_insert($editor_type, $post_content, $id, $content, $before);
                    if ($result['success']) {
                        $post_content = $result['content'];
                        $applied[] = array('op' => $op, 'id' => $id);
                        $dirty = true;
                    } else {
                        $failed[] = array('op' => $op, 'id' => $id, 'reason' => $result['reason']);
                    }
                    break;

                // ── delete ───────────────────────────────────────────────────
                case 'delete':
                    if (empty($id)) { $failed[] = array('op' => $op, 'reason' => '"id" is required for delete.'); break; }

                    $result = $this->blocks_op_delete($editor_type, $post_content, $elementor_data, $bricks_data, $id);
                    if ($result['success']) {
                        $this->blocks_apply_result($result, $post_content, $elementor_data, $bricks_data);
                        $applied[] = array('op' => 'delete', 'id' => $id);
                        $dirty = true;
                    } else {
                        $failed[] = array('op' => 'delete', 'id' => $id, 'reason' => $result['reason']);
                    }
                    break;

                // ── move ─────────────────────────────────────────────────────
                case 'move':
                    if (empty($from) || empty($to)) { $failed[] = array('op' => $op, 'reason' => '"from" and "to" are required for move.'); break; }

                    $result = $this->blocks_op_move($editor_type, $post_content, $from, $to);
                    if ($result['success']) {
                        $post_content = $result['content'];
                        $applied[] = array('op' => 'move', 'from' => $from, 'to' => $to);
                        $dirty = true;
                    } else {
                        $failed[] = array('op' => 'move', 'from' => $from, 'to' => $to, 'reason' => $result['reason']);
                    }
                    break;

                // ── replace_all ──────────────────────────────────────────────
                case 'replace_all':
                    if (empty($content)) { $failed[] = array('op' => $op, 'reason' => '"content" is required for replace_all.'); break; }

                    if ($editor_type === 'elementor' || $editor_type === 'bricks') {
                        $failed[] = array(
                            'op'     => 'replace_all',
                            'reason' => "replace_all is not supported for {$editor_type}. The page content lives in the builder's meta, not in post_content. Use replace ops targeting individual block IDs instead.",
                        );
                        break;
                    }

                    $post_content = wp_kses_post($content);
                    $applied[] = array('op' => 'replace_all');
                    $dirty = true;
                    break;

                default:
                    $failed[] = array('op' => $op ?: '(empty)', 'reason' => "Unknown op '{$op}'. Supported: replace, insert_before, insert_after, delete, move, replace_all.");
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
                if ($editor_type === 'elementor' && is_array($elementor_data)) {
                    // JSON_UNESCAPED_UNICODE preserves UTF-8 chars (é,è,ê…) instead of
                    // encoding them as \uXXXX. Without it, wp's DB layer strips the
                    // backslash → \u00e9 becomes literal u00e9, breaking Elementor rendering.
                    // wp_slash() mirrors Elementor's own storage convention.
                    $el_json = wp_json_encode($elementor_data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    if ($el_json !== false) {
                        update_metadata('post', $revision_id, '_elementor_data', wp_slash($el_json));
                    }
                } else {
                    // Snapshot current live Elementor data for accurate preview rendering.
                    $current_el = get_post_meta($post_id, '_elementor_data', true);
                    if (!empty($current_el)) {
                        update_metadata('post', $revision_id, '_elementor_data', wp_slash($current_el));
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
                        update_metadata('post', $revision_id, '_bricks_page_content_2', wp_slash($current_bricks));
                    }
                }

                // Record changed fields so handle_apply_revision() can do a targeted update
                // instead of restoring all fields (prevents concurrent corrections from stomping).
                $changed_keys = array('content');
                if ($editor_type === 'elementor') $changed_keys = array('elementor_data');
                if ($editor_type === 'bricks')    $changed_keys = array('bricks_data');
                update_metadata('post', $revision_id, '_wp2ai_fields_changed', implode(',', $changed_keys));

                // Fingerprint the live state the ops were computed against. Nothing
                // in this branch writes to the live post, so it still holds the base
                // state. handle_apply_revision() compares it before writing.
                $this->store_revision_base_fingerprint($revision_id, $post_id, $changed_keys);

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
                    'persisted'      => false,
                    'wp_revision_id' => (int) $revision_id,
                    // fields_changed — see handle_create_revision(): the exact set
                    // persisted in _wp2ai_fields_changed and replayed on apply.
                    'fields_changed' => $changed_keys,
                );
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

                return new WP_REST_Response($edit_blocks_response, 200);
            }

            // ── Direct write path — apply ops to the live post immediately ────────
            // Default behavior when create_revision is not requested.
            // Use kses bypass so Gutenberg block markup (JSON attrs in comments) is not corrupted.
            // Content originates from an authenticated MCP endpoint, not public user input.

            // Capture the pre-action state as a WP revision so the MCP can store a
            // revision_id in action_logs and offer rollback via wp_restore_post_revision().
            $rollback_revision_id = $this->save_rollback_revision($post_id);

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

        return new WP_REST_Response(array(
            'success'        => count($applied) > 0 && count($failed) === 0,
            'post_id'        => $post_id,
            'editor_type'    => $editor_type,
            'applied'        => $applied,
            'failed'         => $failed,
            'persisted'      => $dirty,
            // Revision ID of the pre-action state — present only for direct-write
            // paths (create_revision=false). The MCP stores this in action_logs
            // so the action can be rolled back via wp_restore_post_revision().
            'wp_revision_id' => $rollback_revision_id ?? null,
        ), 200);
    }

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
     * @param int $post_id Post ID.
     * @return int|null Revision ID, or null when revisions are disabled for the post.
     */
    private function save_rollback_revision($post_id)
    {
        $revision_id = wp_save_post_revision($post_id);
        if (!is_wp_error($revision_id) && $revision_id) {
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
        if ($latest && $this->revision_matches_post($latest, $post)) {
            return (int) $latest->ID;
        }

        add_filter('wp_save_post_revision_check_for_changes', '__return_false');
        try {
            $revision_id = wp_save_post_revision($post_id);
        } finally {
            remove_filter('wp_save_post_revision_check_for_changes', '__return_false');
        }
        return (!is_wp_error($revision_id) && $revision_id) ? (int) $revision_id : null;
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
     *
     * @param int $revision_id Revision just inserted.
     * @return void
     */
    public function mark_own_write_revision($revision_id)
    {
        if (self::$wp2ai_saving) {
            add_metadata('post', (int) $revision_id, '_wp2ai_write', '1', true);
        }
    }

    // ─── Endpoint: POST /rollback ────────────────────────────────────────────

    /**
     * Restores a WordPress post to its pre-action state.
     *
     * Three strategies selected by action_type:
     *   "revision"     — wp_restore_post_revision(revision_id)
     *   "snapshot"     — re-apply individual field values from snapshot_before
     *   "trash_post"   — wp_untrash_post(wp_post_id)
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

                // Guard: detect foreign revisions intercalated since our snapshot.
                // If the most recent revision is newer than ours AND has no
                // _wp2ai_fields_changed meta, it was created by a human edit in
                // Gutenberg — restoring would silently overwrite that work.
                $recent = wp_get_post_revisions($post_id, array(
                    'numberposts' => 1,
                    'orderby'     => 'ID',
                    'order'       => 'DESC',
                ));
                $latest = ! empty($recent) ? reset($recent) : null;

                if ($latest && (int) $latest->ID > $revision_id) {
                    // A proposal of wp2ai's, or the revision one of its own writes created.
                    $is_wp2ai = ! empty(get_metadata('post', (int) $latest->ID, '_wp2ai_fields_changed', true))
                        || ! empty(get_metadata('post', (int) $latest->ID, '_wp2ai_write', true));
                    if (! $is_wp2ai) {
                        return $this->error_response(
                            'foreign_revision_intercalated',
                            'A manual Gutenberg edit was made after this wp2ai action. Rollback blocked to protect that human edit.',
                            409
                        );
                    }
                }

                // Restore content — bypass kses to preserve Gutenberg block markup.
                self::$wp2ai_saving = true;
                add_filter('wp_insert_post_data', array('WP2AI_REST_API', 'fix_block_json_escapes'), 99);
                kses_remove_filters();

                $restored = wp_restore_post_revision($revision_id);

                kses_init_filters();
                remove_filter('wp_insert_post_data', array('WP2AI_REST_API', 'fix_block_json_escapes'), 99);
                self::$wp2ai_saving = false;

                if (is_wp_error($restored) || false === $restored) {
                    $msg = is_wp_error($restored) ? $restored->get_error_message() : 'Unknown error';
                    return $this->error_response('restore_failed', "wp_restore_post_revision failed: {$msg}", 500);
                }

                return new WP_REST_Response(array(
                    'success'     => true,
                    'strategy'    => 'revision',
                    'revision_id' => $revision_id,
                    'wp_post_id'  => $post_id,
                    'post_url'    => get_permalink($post_id),
                ), 200);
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
                    return $this->error_response('missing_snapshot', 'snapshot_before is required and must not be empty.', 400);
                }

                $post = get_post($wp_post_id);
                if (! $post) {
                    return $this->error_response('post_not_found', "Post {$wp_post_id} not found.", 404);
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
                        wp_trash_post($wp_post_id);
                        $restored_fields[] = 'post_status:trash';
                    } else {
                        $update_args['post_status'] = $status;
                        $restored_fields[] = 'post_status';
                    }
                }

                if (count($update_args) > 1) {
                    $result = wp_update_post($update_args, true);
                    if (is_wp_error($result)) {
                        return $this->error_response('update_failed', $result->get_error_message(), 500);
                    }
                }

                // SEO meta (Yoast + RankMath) — empty string means delete custom value
                if (array_key_exists('seo_title', $snapshot_before)) {
                    $v = sanitize_text_field((string) $snapshot_before['seo_title']);
                    if ('' === $v) {
                        delete_post_meta($wp_post_id, '_yoast_wpseo_title');
                        delete_post_meta($wp_post_id, 'rank_math_title');
                    } else {
                        update_post_meta($wp_post_id, '_yoast_wpseo_title', $v);
                        update_post_meta($wp_post_id, 'rank_math_title',    $v);
                    }
                    $restored_fields[] = 'seo_title';
                }
                if (array_key_exists('seo_description', $snapshot_before)) {
                    $v = sanitize_text_field((string) $snapshot_before['seo_description']);
                    if ('' === $v) {
                        delete_post_meta($wp_post_id, '_yoast_wpseo_metadesc');
                        delete_post_meta($wp_post_id, 'rank_math_description');
                    } else {
                        update_post_meta($wp_post_id, '_yoast_wpseo_metadesc', $v);
                        update_post_meta($wp_post_id, 'rank_math_description', $v);
                    }
                    $restored_fields[] = 'seo_description';
                }

                // Taxonomies — flat format from handle_set_taxonomies snapshot_before
                // Keys that are taxonomy slugs contain arrays of term IDs.
                $non_tax_keys = array('post_name','post_status','post_title','post_excerpt','seo_title','seo_description','alt_text','title','caption','description');
                foreach ($snapshot_before as $key => $value) {
                    if (in_array($key, $non_tax_keys, true)) continue;
                    $tax_slug = sanitize_key((string) $key);
                    if (! taxonomy_exists($tax_slug))         continue;
                    $term_ids = array_map('absint', (array) $value);
                    if ('category' === $tax_slug) {
                        wp_set_post_categories($wp_post_id, $term_ids);
                    } else {
                        wp_set_post_terms($wp_post_id, $term_ids, $tax_slug);
                    }
                    $restored_fields[] = "taxonomy:{$tax_slug}";
                }

                // Media attachment fields
                if (array_key_exists('alt_text', $snapshot_before)) {
                    update_post_meta($wp_post_id, '_wp_attachment_image_alt', sanitize_text_field((string) $snapshot_before['alt_text']));
                    $restored_fields[] = 'alt_text';
                }
                $media_args = array('ID' => $wp_post_id);
                if (array_key_exists('title', $snapshot_before))       { $media_args['post_title']   = sanitize_text_field((string) $snapshot_before['title']);   $restored_fields[] = 'media_title'; }
                if (array_key_exists('caption', $snapshot_before))     { $media_args['post_excerpt']  = wp_kses_post((string) $snapshot_before['caption']);        $restored_fields[] = 'caption'; }
                if (array_key_exists('description', $snapshot_before)) { $media_args['post_content']  = wp_kses_post((string) $snapshot_before['description']);    $restored_fields[] = 'media_description'; }
                if (count($media_args) > 1) {
                    wp_update_post($media_args);
                }

                return new WP_REST_Response(array(
                    'success'         => true,
                    'strategy'        => 'snapshot',
                    'wp_post_id'      => $wp_post_id,
                    'restored_fields' => $restored_fields,
                    'post_url'        => get_permalink($wp_post_id),
                ), 200);
            }

            // ── Strategy 3: untrash a post ───────────────────────────────────
            case 'trash_post': {
                $wp_post_id = isset($body['wp_post_id']) ? (int) $body['wp_post_id'] : 0;
                if (! $wp_post_id) {
                    return $this->error_response('missing_post_id', 'wp_post_id is required.', 400);
                }
                $result = wp_untrash_post($wp_post_id);
                if (! $result) {
                    return $this->error_response('untrash_failed', "Failed to restore post {$wp_post_id} from trash.", 500);
                }
                return new WP_REST_Response(array(
                    'success'    => true,
                    'strategy'   => 'trash_post',
                    'wp_post_id' => $wp_post_id,
                    'post_url'   => get_permalink($wp_post_id),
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

            default:
                return $this->error_response(
                    'unknown_action_type',
                    "Unknown action_type: {$action_type}. Supported: revision, snapshot, trash_post, create_draft.",
                    400
                );
        }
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
                if (!empty($alt)) return '[image: ' . mb_strimwidth($alt, 0, 80, '...') . ']';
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
                return '[button' . (!empty($text) ? ': ' . mb_strimwidth($text, 0, 60, '...') : '') . ']';
        }

        // Try text attr keys used by FAQ/accordion/card blocks
        $text_attr_keys = array('question', 'title', 'label', 'heading', 'name', 'text', 'content');
        foreach ($text_attr_keys as $key) {
            if (!empty($attrs[$key]) && is_string($attrs[$key])) {
                $text = wp_strip_all_tags(html_entity_decode($attrs[$key], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                if (strlen(trim($text)) >= 3) {
                    return mb_strimwidth(trim($text), 0, 120, '...');
                }
            }
        }

        // Fall back to innerHTML
        $text = wp_strip_all_tags(html_entity_decode($inner_html, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $text = (string) preg_replace('/\s+/', ' ', trim($text));
        return mb_strimwidth($text, 0, 120, '...');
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
                $preview = mb_strimwidth(
                    (string) preg_replace('/\s+/', ' ', trim(wp_strip_all_tags(html_entity_decode($entry['value'], ENT_QUOTES | ENT_HTML5, 'UTF-8')))),
                    0, 120, '...'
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
            $preview   = mb_strimwidth(
                (string) preg_replace('/\s+/', ' ', trim(wp_strip_all_tags(html_entity_decode($raw_value, ENT_QUOTES | ENT_HTML5, 'UTF-8')))),
                0, 120, '...'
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
                $block['edit_note']     = 'Bricks component: stored in the site-wide components list, not in a post — edit it in the Bricks builder.';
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
            $preview = mb_strimwidth(
                (string) preg_replace('/\s+/', ' ', trim(wp_strip_all_tags(html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8')))),
                0, 120, '...'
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
                        'reason'  => sprintf(
                            'op:replace is not allowed on block "%s" (type: %s). '
                            . 'Non-native blocks store JSON in their opening delimiter — '
                            . 'innerHTML substitution corrupts the block boundary and produces malformed content. '
                            . 'Required pattern (single batched call): '
                            . '[ { "op": "insert_before", "id": "%s", "content": "<native gutenberg blocks>" }, '
                            . '{ "op": "delete", "id": "%s" } ]. '
                            . 'Never use op:replace on any block whose type does not start with "core/".',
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
                        'reason'  => sprintf(
                            'op:replace is not allowed on block "%s" because it contains inner blocks. '
                            . 'op:replace on a wrapper block injects content inside the existing outer delimiter, '
                            . 'producing a doubly-nested structure that breaks the page layout. '
                            . 'Required pattern (single batched call): '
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
                    return array('success' => false, 'reason' => "Block '{$id}' not found. Re-call GET /blocks to get the current block list.");
                }

                // Strip Gutenberg block comment wrappers if the AI included them in content.
                // When content starts with a block comment (<!-- wp:* -->), parse it and extract
                // the innerHTML of the first block. This prevents double-wrapping where
                // serialize_blocks() adds its own block comments on top of the ones in innerHTML,
                // which causes blocks to appear as "invalid content" in the Gutenberg editor while
                // still rendering correctly on the front-end.
                $safe_content = wp_kses_post($content);
                if (function_exists('parse_blocks') && strpos(ltrim($safe_content), '<!-- wp:') === 0) {
                    $parsed = parse_blocks($safe_content);
                    foreach ($parsed as $parsed_block) {
                        if (!empty($parsed_block['blockName']) && isset($parsed_block['innerHTML'])) {
                            $safe_content = $parsed_block['innerHTML'];
                            break;
                        }
                    }
                }

                if (!empty($resolved_id)) {
                    $result = $this->patch_gutenberg_block($post_content, $resolved_id, $safe_content);
                } else {
                    // No stable ID: patch by positional index
                    $index  = (int) substr($id, 3); // strip 'gb-'
                    $result = $this->gb_replace_by_index($post_content, $index, $safe_content);
                }
                if (!$result['success']) {
                    return array('success' => false, 'reason' => $result['reason']);
                }
                return array('success' => true, 'field' => 'post_content', 'content' => $result['content']);

            case 'elementor':
                if (!is_array($elementor_data)) {
                    return array('success' => false, 'reason' => 'Elementor data not found or could not be parsed.');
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
                        return array('success' => false, 'reason' => $atomic['error']);
                    }
                    $result = $this->patch_elementor_widget($elementor_data, $el_target['widget_id'], $atomic['field'], $atomic['prop']);
                    return $result
                        ? array('success' => true, 'field' => 'elementor_data', 'data' => $result)
                        : array('success' => false, 'reason' => "Widget '{$el_target['widget_id']}' was not found in _elementor_data.");
                }

                $field     = $this->el_resolve_field($elementor_data, $id);
                if ($field === null) {
                    $elsewhere = $this->rendered_elsewhere_hint($editor_type, $elementor_data, $el_target['widget_id']);
                    return array(
                        'success' => false,
                        'reason'  => ($elsewhere !== null)
                            ? $elsewhere
                            : "Cannot determine the text field for block '{$id}': either the widget does not exist in _elementor_data, or its widget type carries no editable text field. Call GET /blocks to get the current list of editable fields and their IDs.",
                    );
                }
                // Sanitise before writing, exactly as the gutenberg case above does.
                // Elementor and Bricks were the only two branches of this replace op
                // passing $content through raw while Gutenberg and Classic already
                // ran wp_kses_post() on it — an inconsistency, not a deliberate
                // policy. (The separate non-sanitising policy of apply_content_patch
                // is deliberate and documented there; it does not apply here.)
                $result = $this->patch_elementor_widget($elementor_data, $el_target['widget_id'], $field, wp_kses_post($content));
                if (!$result) {
                    return array(
                        'success' => false,
                        'reason'  => "Could not apply replace on block '{$id}': widget '{$el_target['widget_id']}' was not found in _elementor_data, or the path '{$field}' points at a repeater row that no longer exists. Repeater row indexes are positional — call GET /blocks again to get current IDs.",
                    );
                }
                return array('success' => true, 'field' => 'elementor_data', 'data' => $result);

            case 'bricks':
                if (!is_array($bricks_data)) {
                    return array('success' => false, 'reason' => 'Bricks data not found or could not be parsed.');
                }
                $field  = $this->bricks_resolve_field($bricks_data, $id);
                // Sanitise before writing, exactly as the gutenberg case above does.
                // Elementor and Bricks were the only two branches of this replace op
                // passing $content through raw while Gutenberg and Classic already
                // ran wp_kses_post() on it — an inconsistency, not a deliberate
                // policy. (The separate non-sanitising policy of apply_content_patch
                // is deliberate and documented there; it does not apply here.)
                $result = $this->patch_bricks_element($bricks_data, $id, $field, wp_kses_post($content));
                if (!$result) {
                    $elsewhere = $this->rendered_elsewhere_hint($editor_type, $bricks_data, $id);
                    return array('success' => false, 'reason' => ($elsewhere !== null) ? $elsewhere : "Element '{$id}' not found in _bricks_page_content_2.");
                }
                return array('success' => true, 'field' => 'bricks_data', 'data' => $result);

            default:
                // Classic: replace cl-N paragraph
                if (strpos($id, 'cl-') === 0) {
                    $index  = (int) substr($id, 3);
                    $result = $this->classic_replace_by_index($post_content, $index, wp_kses_post($content));
                    if (!$result['success']) {
                        return array('success' => false, 'reason' => $result['reason']);
                    }
                    return array('success' => true, 'field' => 'post_content', 'content' => $result['content']);
                }
                return array('success' => false, 'reason' => "Classic editor only supports 'cl-N' positional IDs.");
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
                'reason'  => "{$dir} is not supported for {$editor_type}. Widget insertion requires the {$editor_type} editor. Use 'replace' to update existing widget content instead.",
            );
        }

        if ($editor_type === 'gutenberg') {
            if (!function_exists('parse_blocks') || !function_exists('serialize_blocks')) {
                return array('success' => false, 'reason' => 'parse_blocks / serialize_blocks not available.');
            }

            // Resolve positional or stable ID to a top-level index
            $top_index = $this->gb_resolve_top_level_index($post_content, $id);
            if ($top_index === null) {
                return array(
                    'success' => false,
                    'reason'  => "Block '{$id}' not found at top level. insert_before/insert_after only work on top-level blocks (top_level=true in GET /blocks). Use replace for nested blocks.",
                );
            }

            $blocks      = parse_blocks($post_content);
            $new_blocks  = parse_blocks(wp_kses_post($content));
            // Filter out empty freeform fragments that parse_blocks adds at the boundaries
            $new_blocks  = array_values(array_filter($new_blocks, function($b) { return !empty($b['blockName']); }));

            $insert_at = $before ? $top_index : $top_index + 1;
            array_splice($blocks, $insert_at, 0, $new_blocks);

            return array('success' => true, 'content' => serialize_blocks($blocks));
        }

        // Classic Editor
        if (strpos($id, 'cl-') === 0) {
            $index  = (int) substr($id, 3);
            $result = $this->classic_insert_by_index($post_content, $index, wp_kses_post($content), $before);
            return $result;
        }

        return array('success' => false, 'reason' => "Cannot resolve block '{$id}' for {$dir} in {$editor_type} editor.");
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
                    return array('success' => false, 'reason' => 'parse_blocks not available.');
                }
                $resolved_id = $this->gb_resolve_id($post_content, $id);
                if ($resolved_id === null) {
                    return array('success' => false, 'reason' => "Block '{$id}' not found.");
                }
                $blocks = parse_blocks($post_content);
                $found  = false;
                $this->gb_delete_block_recursive($blocks, !empty($resolved_id) ? $resolved_id : null, empty($resolved_id) ? (int) substr($id, 3) : null, $found);
                if (!$found) {
                    return array('success' => false, 'reason' => "Block '{$id}' could not be deleted — not found in block tree.");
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
                    return array('success' => false, 'reason' => 'Elementor data not available.');
                }
                // delete removes a whole widget, so a field-level ID makes no
                // sense here — refuse rather than guess which one was meant.
                if (strpos($id, '::') !== false) {
                    $el_widget = $this->el_split_block_id($id);
                    return array(
                        'success' => false,
                        'reason'  => "delete targets a whole widget, not a single field. '{$id}' addresses one field of a widget. Use the bare widget ID '{$el_widget['widget_id']}' to delete the widget, or use replace on '{$id}' to clear or rewrite just that field.",
                    );
                }
                $found = false;
                $this->el_delete_widget_recursive($elementor_data, $id, $found);
                if (!$found) {
                    return array('success' => false, 'reason' => "Widget '{$id}' not found in _elementor_data.");
                }
                return array('success' => true, 'field' => 'elementor_data', 'data' => $elementor_data);

            case 'bricks':
                if (!is_array($bricks_data)) {
                    return array('success' => false, 'reason' => 'Bricks data not available.');
                }
                $result_data = array_values(array_filter($bricks_data, function($el) use ($id) {
                    return !is_array($el) || ($el['id'] ?? '') !== $id;
                }));
                if (count($result_data) === count($bricks_data)) {
                    return array('success' => false, 'reason' => "Element '{$id}' not found in _bricks_page_content_2.");
                }
                return array('success' => true, 'field' => 'bricks_data', 'data' => $result_data);

            default:
                if (strpos($id, 'cl-') === 0) {
                    $index  = (int) substr($id, 3);
                    $result = $this->classic_delete_by_index($post_content, $index);
                    return $result;
                }
                return array('success' => false, 'reason' => "Cannot delete block '{$id}' in {$editor_type} editor.");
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
                'reason'  => "move is not supported for {$editor_type}. Block reordering requires the {$editor_type} editor.",
            );
        }

        if ($editor_type !== 'gutenberg') {
            return array('success' => false, 'reason' => 'move is only supported for Gutenberg in this version.');
        }

        if (!function_exists('parse_blocks') || !function_exists('serialize_blocks')) {
            return array('success' => false, 'reason' => 'parse_blocks not available.');
        }

        $from_index = $this->gb_resolve_top_level_index($post_content, $from);
        $to_index   = $this->gb_resolve_top_level_index($post_content, $to);

        if ($from_index === null) {
            return array('success' => false, 'reason' => "Source block '{$from}' not found at top level. move only works on top-level blocks (top_level=true in GET /blocks).");
        }
        if ($to_index === null) {
            return array('success' => false, 'reason' => "Target block '{$to}' not found at top level.");
        }
        if ($from_index === $to_index) {
            return array('success' => false, 'reason' => "Source and target blocks are the same — nothing to move.");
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
     * block-level stable ID), mutates innerHTML / innerContent via path.
     *
     * @param array  &$gb_blocks Parsed blocks tree (modified in-place).
     * @param array   $map       Path map from gb_build_path_map().
     * @param string  $id        Target block ID (gb-N or stable attr ID).
     * @param string  $content   Replacement content.
     * @return array ['success' => bool, 'reason' => string]
     */
    private function gb_path_replace(&$gb_blocks, $map, $id, $content)
    {
        $entry = $this->gb_path_resolve($map, $id);
        if ($entry === null) {
            return array('success' => false, 'reason' => "Block '{$id}' not found. Re-call GET /blocks to get the current block list.");
        }

        $safe_content = wp_kses_post($content);

        // Strip Gutenberg block comment wrappers when the AI supplies full block
        // markup — prevents double-wrapping where serialize_blocks() would add
        // its own comment wrappers on top of the ones already in the content.
        if (strpos(ltrim($safe_content), '<!-- wp:') === 0) {
            $parsed_new = parse_blocks($safe_content);
            foreach ($parsed_new as $pb) {
                if (!empty($pb['blockName']) && isset($pb['innerHTML'])) {
                    $safe_content = $pb['innerHTML'];
                    break;
                }
            }
        }

        // For array-item IDs (e.g. RankMath FAQ items, Kadence accordion panels):
        // replace_gutenberg_block() updates attrs JSON only — innerHTML is left
        // stale intentionally (WordPress regenerates it on next save_post hook).
        // We detect array-item IDs by checking whether the ID matches the block's
        // own block-level attr (anchor/id/…); if not, it must be a child item.
        $block = &$this->gb_get_by_path($gb_blocks, $entry['path']);
        $is_block_level_id = ($entry['id'] === $id) || (strpos($id, 'gb-') === 0);

        if (!$is_block_level_id) {
            // Delegate to replace_gutenberg_block() which walks the full tree
            // to find and patch the array-item attrs.
            $found = false;
            $this->replace_gutenberg_block($gb_blocks, $id, $safe_content, $found);
            if (!$found) {
                return array('success' => false, 'reason' => "Block '{$id}' not found. Re-call GET /blocks to get the current block list.");
            }
            return array('success' => true);
        }

        // Block-level replace: mutate innerHTML and innerContent in-place.
        $block['innerHTML'] = $safe_content;
        if (!empty($block['innerContent'])) {
            $block['innerContent'][0] = $safe_content;
        }
        unset($block);
        return array('success' => true);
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
            return array('success' => false, 'reason' => "Block '{$id}' not found. Re-call GET /blocks to get the current block list.");
        }
        if (!$entry['top_level']) {
            $dir = $before ? 'insert_before' : 'insert_after';
            return array('success' => false, 'reason' => "Block '{$id}' is nested inside a structural container. {$dir} only works on top-level blocks (top_level=true in GET /blocks). Use replace for nested blocks.");
        }

        $new_blocks = parse_blocks(wp_kses_post($content));
        $new_blocks = array_values(array_filter($new_blocks, function($b) { return !empty($b['blockName']); }));
        if (empty($new_blocks)) {
            return array('success' => false, 'reason' => 'No valid blocks found in the provided content.');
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
            return array('success' => false, 'reason' => "Source block '{$from}' not found at top level. move only works on top-level blocks (top_level=true in GET /blocks).");
        }
        if ($to_entry === null) {
            return array('success' => false, 'reason' => "Target block '{$to}' not found at top level.");
        }
        if (!$from_entry['top_level']) {
            return array('success' => false, 'reason' => "Source block '{$from}' is nested — move only works on top-level blocks.");
        }
        if (!$to_entry['top_level']) {
            return array('success' => false, 'reason' => "Target block '{$to}' is nested — move only works on top-level blocks.");
        }

        $from_idx = $from_entry['local_idx'];
        $to_idx   = $to_entry['local_idx'];

        if ($from_idx === $to_idx) {
            return array('success' => false, 'reason' => 'Source and target blocks are the same — nothing to move.');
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
     * @param string $new_content  Replacement innerHTML.
     * @return array ['success' => bool, 'content' => string, 'reason' => string]
     */
    private function gb_replace_by_index($post_content, $index, $new_content)
    {
        if (!function_exists('parse_blocks') || !function_exists('serialize_blocks')) {
            return array('success' => false, 'reason' => 'parse_blocks not available.');
        }

        $blocks        = parse_blocks($post_content);
        $current_index = 0;
        $found         = false;

        $this->gb_replace_recursive_by_index($blocks, $index, $new_content, $current_index, $found);

        if (!$found) {
            return array('success' => false, 'reason' => "Block at index {$index} not found.");
        }
        return array('success' => true, 'content' => serialize_blocks($blocks));
    }

    /**
     * Recursively replaces the block at flat index $target in the block tree.
     *
     * @param array  &$blocks       Blocks array (passed by reference).
     * @param int     $target       Target flat index.
     * @param string  $new_content  Replacement innerHTML.
     * @param int    &$current      Running flat index counter.
     * @param bool   &$found        Set to true when target is replaced.
     */
    private function gb_replace_recursive_by_index(&$blocks, $target, $new_content, &$current, &$found)
    {
        $structural = array('core/columns','core/column','core/group','core/cover','core/media-text','core/details','core/template-part');

        foreach ($blocks as &$block) {
            if ($found) break;
            if (empty($block['blockName'])) continue;

            $is_structural = in_array($block['blockName'], $structural, true);

            if (!$is_structural) {
                if ($current === $target) {
                    $block['innerHTML']    = $new_content;
                    if (!empty($block['innerContent'])) {
                        $block['innerContent'][0] = $new_content;
                    }
                    $found = true;
                    return;
                }
                $current++;
            }

            if (!empty($block['innerBlocks'])) {
                $this->gb_replace_recursive_by_index($block['innerBlocks'], $target, $new_content, $current, $found);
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
            return array('error' => "Widget '{$widget_id}' is an Elementor V4 atomic widget ('{$type}') with no writable text field supported yet: edit it in the Elementor editor.");
        }

        if ($field === null || $field === '') {
            $field = (string) array_search('text', $map[$type], true);
        }
        if (!isset($map[$type][$field])) {
            return array('error' => "Field '{$field}' of atomic widget '{$widget_id}' ('{$type}') is not writable. Writable fields: " . implode(', ', array_keys($map[$type])) . '.');
        }

        $existing = (isset($widget['settings'][$field]) && is_array($widget['settings'][$field])) ? $widget['settings'][$field] : null;
        if ($existing !== null && isset($existing['$$type']) && in_array($existing['$$type'], array('dynamic', 'overridable'), true)) {
            return array('error' => "Field '{$field}' of atomic widget '{$widget_id}' is bound to a " . ($existing['$$type'] === 'dynamic' ? 'dynamic tag' : 'component override') . ': edit it in the Elementor editor.');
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
                    return array('error' => "Refusing to write an empty text to atomic widget '{$widget_id}'.");
                }
                foreach (array('escaped-html', 'html', 'string') as $text_type) {
                    $candidates[] = array('$$type' => $text_type, 'value' => $clean);
                }
                break;

            case 'heading_tag':
                $tag = strtolower(trim(wp_strip_all_tags($raw)));
                if (!preg_match('/^h[1-6]$/', $tag)) {
                    return array('error' => "Heading tag '{$tag}' is not one of h1-h6.");
                }
                $candidates[] = array('$$type' => 'string', 'value' => $tag);
                break;

            case 'link':
                $url   = trim(wp_strip_all_tags($raw));
                $probe = strtolower((string) preg_replace('#[\s\x00-\x1f]+#', '', html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
                if ($url === '' || preg_match('#^(?:javascript|vbscript|data):#', $probe)) {
                    return array('error' => "Refusing link '{$url}' for atomic widget '{$widget_id}': empty or script-bearing URL.");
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

        return array('error' => "Elementor's own validation did not accept the value for '{$field}' of atomic widget '{$widget_id}' ('{$type}'), or its widget schema is not available in this request: nothing was written.");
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
            return array('success' => false, 'reason' => "Classic block at index {$index} not found.");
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
            return array('success' => false, 'reason' => "Classic block at index {$index} not found.");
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
            return array('success' => false, 'reason' => "Classic block at index {$index} not found.");
        }
        $offset = $matches[0][$index][1];
        $length = strlen($matches[0][$index][0]);
        return array('success' => true, 'content' => substr_replace($post_content, '', $offset, $length));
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
            return $this->error_response('missing_fields', 'fields object is required and must not be empty.', 400);
        }

        // Reuse the existing execute_update_post() logic — same field support,
        // same sanitization, same SEO meta handling. Only the transport changes:
        // direct HTTP instead of async event queue.
        $result = $this->execute_update_post(array(
            'wp_post_id' => $post_id,
            'fields'     => $fields,
        ));

        if (is_wp_error($result)) {
            return $this->error_response($result->get_error_code(), $result->get_error_message(), 422);
        }

        return new WP_REST_Response(array(
            'success'    => true,
            'wp_post_id' => $post_id,
            'result'     => $result,
        ), 200);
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
            return $this->error_response('missing_post_ids', 'post_ids array is required and must not be empty.', 400);
        }

        $allowed_statuses = array('publish', 'draft', 'private', 'trash');
        if (! in_array($status, $allowed_statuses, true)) {
            return $this->error_response(
                'invalid_status',
                'status must be one of: ' . implode(', ', $allowed_statuses) . '.',
                400
            );
        }

        // Optional scheduling date, forwarded verbatim to execute_update_post().
        // The status stays 'publish' even for a future date: WordPress promotes
        // the post to the 'future' status itself, so 'future' is never accepted
        // as an input status here.
        $date = null;
        if (isset($body['date'])) {
            // Strict Y-m-d H:i:s only. A plain strtotime() check would let
            // relative forms such as "tomorrow" or "+3 days" through, and
            // execute_update_post() writes the value verbatim into post_date,
            // a field where WordPress expects exactly this format.
            $date_parts = array();
            if (! is_string($body['date'])
                || ! preg_match('/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/', trim($body['date']), $date_parts)
            ) {
                return $this->error_response(
                    'invalid_date',
                    'date must be a string in the exact format Y-m-d H:i:s (e.g. "2026-01-31 09:00:00").',
                    400
                );
            }

            // The regex only guarantees the shape, not the calendar: reject
            // impossible days such as 2026-13-45 before they reach post_date.
            if (! checkdate((int) $date_parts[2], (int) $date_parts[3], (int) $date_parts[1])) {
                return $this->error_response(
                    'invalid_date',
                    'date is not a valid calendar date (e.g. "2026-01-31 09:00:00").',
                    400
                );
            }

            // checkdate() covers the calendar but not the clock, and \d{2} can
            // never be negative, so only the upper bounds are worth testing:
            // without this, "2026-01-31 99:99:99" would reach post_date.
            if ((int) $date_parts[4] > 23 || (int) $date_parts[5] > 59 || (int) $date_parts[6] > 59) {
                return $this->error_response(
                    'invalid_date',
                    'date must carry a valid time between 00:00:00 and 23:59:59.',
                    400
                );
            }

            $date = trim($body['date']);
        }

        // Cap at 100 posts per call — mirrors the MCP tool's own limit.
        $post_ids = array_slice(array_map('absint', $post_ids), 0, 100);
        // Remove any zeroed values that sneaked through absint on invalid input.
        $post_ids = array_values(array_filter($post_ids));

        if (empty($post_ids)) {
            return $this->error_response('invalid_post_ids', 'post_ids must contain valid positive integers.', 400);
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
            return $this->error_response($result->get_error_code(), $result->get_error_message(), 422);
        }

        return new WP_REST_Response(array(
            'success'    => true,
            'event_id'   => $event_id,
            'action_type'=> $action_type,
            'result'     => $result,
        ), 200);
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

        // Capture the current values of every field that will be modified.
        // Returned as snapshot_before so the MCP can persist it in action_logs
        // and restore individual fields without a full WP revision.
        $snapshot_before = array();
        if (isset($fields['slug']))            $snapshot_before['post_name']   = $existing->post_name;
        if (isset($fields['status']))          $snapshot_before['post_status'] = $existing->post_status;
        if (isset($fields['title']))           $snapshot_before['post_title']  = $existing->post_title;
        if (isset($fields['excerpt']))         $snapshot_before['post_excerpt'] = $existing->post_excerpt;
        if (isset($fields['seo_title'])) {
            $snapshot_before['seo_title'] = (string) get_post_meta($wp_post_id, '_yoast_wpseo_title', true)
                                         ?: (string) get_post_meta($wp_post_id, 'rank_math_title', true);
        }
        if (isset($fields['seo_description'])) {
            $snapshot_before['seo_description'] = (string) get_post_meta($wp_post_id, '_yoast_wpseo_metadesc', true)
                                               ?: (string) get_post_meta($wp_post_id, 'rank_math_description', true);
        }

        // Build wp_update_post args — only pass fields that are provided
        $update_args = array('ID' => $wp_post_id);
        $updated     = array();

        if (isset($fields['title'])) {
            $update_args['post_title'] = wp_strip_all_tags((string) $fields['title']);
            $updated[] = 'title';
        }

        if (isset($fields['content'])) {
            // Allow basic HTML in content
            $update_args['post_content'] = wp_kses_post((string) $fields['content']);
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

        // Optional publication date. The value is passed through verbatim with
        // no conversion; post_date_gmt is derived from it. edit_date must be
        // true or WordPress silently ignores a post_date change on an existing
        // post.
        if (isset($fields['date']) && is_string($fields['date']) && '' !== trim($fields['date'])) {
            $post_date = trim($fields['date']);
            $update_args['post_date']     = $post_date;
            $update_args['post_date_gmt'] = get_gmt_from_date($post_date);
            $update_args['edit_date']     = true;
            $updated[] = 'date';
        }

        // Excerpt — plain text only, feeds SEO description when seo_desc_source = template
        if (isset($fields['excerpt'])) {
            $update_args['post_excerpt'] = wp_strip_all_tags((string) $fields['excerpt']);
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
        if (isset($fields['featured_image_id'])) {
            $attachment_id = (int) $fields['featured_image_id'];
            if ($attachment_id > 0) {
                set_post_thumbnail($wp_post_id, $attachment_id);
                $updated[] = 'featured_image_id';
            } elseif (0 === $attachment_id) {
                // 0 means remove featured image
                delete_post_thumbnail($wp_post_id);
                $updated[] = 'featured_image_id_removed';
            }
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

        // SEO meta — support Yoast SEO and RankMath
        if (isset($fields['seo_title'])) {
            $seo_title = sanitize_text_field((string) $fields['seo_title']);
            update_post_meta($wp_post_id, '_yoast_wpseo_title', $seo_title);   // Yoast
            update_post_meta($wp_post_id, 'rank_math_title', $seo_title);       // RankMath
            $updated[] = 'seo_title';
        }

        if (isset($fields['seo_description'])) {
            $seo_desc = sanitize_text_field((string) $fields['seo_description']);
            update_post_meta($wp_post_id, '_yoast_wpseo_metadesc', $seo_desc); // Yoast
            update_post_meta($wp_post_id, 'rank_math_description', $seo_desc); // RankMath
            $updated[] = 'seo_description';
        }

        return array(
            'wp_post_id'      => $wp_post_id,
            'fields_updated'  => $updated,
            'post_url'        => get_permalink($wp_post_id),
            // Pre-action field values for non-revision-tracked fields (slug, status,
            // SEO meta). Stored by MCP in action_logs.snapshot_before for rollback.
            'snapshot_before' => ! empty($snapshot_before) ? $snapshot_before : null,
        );
    }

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
            return $this->error_response('missing_posts', 'posts array is required and must not be empty.', 400);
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
                );
                $failures++;
            } else {
                $results[] = array_merge($result, array('success' => true));
                $success++;
            }
        }

        return new WP_REST_Response(array(
            'success'  => $failures === 0,
            'synced'   => $success,
            'failed'   => $failures,
            'results'  => $results,
        ), 200);
    }

    // ─── Endpoint: revoke-connection ────────────────────────────────────────

    /**
     * Drops this site's stored connection: status, pairing fields, connection_id,
     * connector_id and connector_secret.
     *
     * Authenticated like every other write route, with the connector secret the
     * call is about to destroy — verify_connector_secret() runs as the
     * permission_callback and has already matched by the time this is entered.
     * That is what makes the route safe to expose: only a holder of the current
     * secret can revoke it, and doing so costs them the ability to call again.
     *
     * The operation is idempotent in effect but not in authentication: a second
     * call presents a secret this site no longer stores, so verify_connector_secret()
     * answers 403 wp2ai_not_paired before reaching this handler. A caller that
     * retries after a lost response should read that 403 as success.
     *
     * Local-only by design. Nothing is reported back to Supabase from here — the
     * revocation is assumed to have originated there, and calling back would only
     * echo to the caller what it already knows. The opposite direction, a
     * disconnection started from the WordPress admin, is what
     * WP2AI_Admin::handle_disconnect() notifies.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function handle_revoke_connection($request)
    {
        WP2AI_Storage::reset_connection();

        return new WP_REST_Response(array(
            'success' => true,
            'revoked' => true,
        ), 200);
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

        // Only notify for public post types
        $public_types = array('post', 'page');
        if (! in_array($post->post_type, $public_types, true)) {
            return;
        }

        // Must be connected to notify
        $connector_id     = (string) WP2AI_Storage::get('connector_id');
        $connector_secret = (string) WP2AI_Storage::get('connector_secret');

        if (empty($connector_id) || empty($connector_secret)) {
            return;
        }

        // Every status but the trash and auto-drafts: wp2ai processes drafts too.
        $this->queue_post_processing($post_id, 'plugin_edit');

        // The immediate push stays limited to published content.
        if ('publish' !== $post->post_status) {
            return;
        }

        $this->queue_post_push($post_id);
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
        }
        return $response;
    }

    /**
     * Queues a post changed in WordPress for wp2ai's post-processing queue
     * (enqueue_post_processing), sent once for the request on 'shutdown'.
     *
     * Only posts and pages, in any status but the trash, auto-drafts and
     * revisions; never during an autosave, nor during wp2ai's own work.
     * Called from save, term and meta hooks: it never throws into them.
     *
     * @param int    $post_id Post ID.
     * @param string $reason  snake_case reason; 'plugin_edit' takes over any other.
     * @return void
     */
    private function queue_post_processing($post_id, $reason)
    {
        try {
            if (self::$post_processing_suppressed || (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE)) {
                return;
            }
            $post_id = (int) $post_id;
            if ($post_id <= 0 || (isset(self::$pending_processing[$post_id]) && 'plugin_edit' !== $reason)) {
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
     * Whether wp2ai processes this post: a post or page, not a revision or an
     * autosave, in any status but the trash and auto-drafts.
     *
     * @param WP_Post|null $post Post.
     * @return bool
     */
    private function is_post_processing_eligible($post)
    {
        return $post instanceof WP_Post
            && in_array($post->post_type, self::SEO_SYNCED_POST_TYPES, true)
            && !in_array($post->post_status, array('trash', 'auto-draft', 'inherit'), true);
    }

    /**
     * Queues a post ID for the end-of-request push and arms the flusher.
     *
     * @param int $post_id Post ID.
     *
     * @return void
     */
    private function queue_post_push($post_id)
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

        $result = $this->push_posts($posts, $connector_id, $connector_secret, 'post', self::POST_PUSH_TIMEOUT);

        if (is_wp_error($result)) {
            // Records why a push that fails silently by design actually failed,
            // and keeps the posts for retry_failed_post_pushes(): the in-memory
            // list above is already empty, and the next full sync may be far.
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic, not debug code; see the comment above.
            error_log(sprintf(
                'wp2ai: save_post push failed for post IDs %s — %s. Kept for a retry by the next poll.',
                implode(', ', wp_list_pluck($posts, 'ID')),
                $result->get_error_message()
            ));
            $this->keep_failed_post_pushes(wp_list_pluck($posts, 'ID'));
            return array();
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
     * Runs on 'shutdown'. Where the response can be handed back first
     * (finish_response_to_visitor(): PHP-FPM, LiteSpeed) the calls are blocking,
     * within POST_PROCESSING_BUDGET: a refusal or a transport failure is logged.
     * Otherwise the visitor is still waiting, so each call is non-blocking and gives up
     * after POST_PROCESSING_NONBLOCKING_TIMEOUT; its answer is not read. Either
     * way nothing is retried: the post's next edit queues it again.
     *
     * @param int[] $pushed IDs upsert_wp_posts just confirmed in this request.
     * @return void
     */
    private function flush_pending_post_processing(array $pushed)
    {
        if (empty(self::$pending_processing)) {
            return;
        }

        $queue = self::$pending_processing;
        self::$pending_processing = array();

        try {
            $this->send_post_processing($queue, $pushed);
        } catch (\Throwable $e) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf('wp2ai: posts %s not queued for wp2ai processing — %s: %s in %s:%d. Not retried.', implode(', ', array_keys($queue)), get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()));
        }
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
     * The work of flush_pending_post_processing(), which guards it.
     *
     * @param array<int, string> $queue  Post ID => reason.
     * @param int[]              $pushed IDs upsert_wp_posts just confirmed.
     * @return void
     */
    private function send_post_processing(array $queue, array $pushed)
    {
        $connector_id     = (string) WP2AI_Storage::get('connector_id');
        $connector_secret = (string) WP2AI_Storage::get('connector_secret');
        if ('' === $connector_id || '' === $connector_secret) {
            return;
        }

        // Response already handed back: blocking calls, answers read. Otherwise
        // the visitor waits on this request: non-blocking calls, short timeout.
        $blocking = $this->finish_response_to_visitor();

        $secret_hash = hash('sha256', $connector_secret);
        $deadline    = microtime(true) + self::POST_PROCESSING_BUDGET;
        $skipped     = array();

        foreach ($queue as $post_id => $reason) {
            // Re-read: the request may have trashed the post after queueing it.
            if (!$this->is_post_processing_eligible(get_post($post_id))) {
                continue;
            }
            // WordPress never waits less than 1 s on a blocking call: one is only
            // started with a full second left, so the budget holds.
            $remaining = $deadline - microtime(true);
            if ($remaining < ($blocking ? 1 : self::POST_PROCESSING_NONBLOCKING_TIMEOUT)) {
                $skipped[] = $post_id;
                continue;
            }

            self::$post_processing_nonblocking_call = !$blocking;
            if (!$blocking) {
                add_action('http_api_curl', array($this, 'shorten_post_processing_curl'), 10, 3);
            }
            try {
                $response = wp_remote_post(
                    trailingslashit(WP2AI_API_BASE_URL) . 'enqueue_post_processing',
                    array(
                        // 'blocking' => false only where the response cannot be
                        // handed back first: the PHP-FPM 503s of 113bb09 came from
                        // non-blocking calls under PHP-FPM, which stays blocking.
                        'timeout'  => $blocking ? min(self::POST_PROCESSING_TIMEOUT, $remaining) : self::POST_PROCESSING_NONBLOCKING_TIMEOUT,
                        'blocking' => $blocking,
                        'headers'  => array('Content-Type' => 'application/json'),
                        'body'     => wp_json_encode(array(
                            'connector_id'          => $connector_id,
                            'connector_secret_hash' => $secret_hash,
                            'wp_post_id'            => (int) $post_id,
                            'mode'                  => 'deferred',
                            'needs_resync'          => !in_array((int) $post_id, $pushed, true),
                            'reason'                => $reason,
                        )),
                    )
                );
            } catch (\Throwable $e) {
                $response = new WP_Error('http_request_failed', sprintf('The HTTP request to enqueue_post_processing threw %s: %s', get_class($e), $e->getMessage()));
            } finally {
                self::$post_processing_nonblocking_call = false;
                remove_action('http_api_curl', array($this, 'shorten_post_processing_curl'), 10);
            }

            // A non-blocking call has no answer to read: only a failure to send it shows.
            $failure = $blocking || is_wp_error($response) ? $this->api_response_failure($response) : null;
            if (null !== $failure) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
                error_log(sprintf('wp2ai: post %d not queued for wp2ai processing — %s. Not retried: its next edit queues it again.', (int) $post_id, $this->describe_api_failure($failure)));
            }
        }

        if (!empty($skipped)) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf('wp2ai: posts %s not queued for wp2ai processing — the request ran out of its %ds budget. Not retried: their next edit queues them again.', implode(', ', $skipped), self::POST_PROCESSING_BUDGET));
        }
    }

    /**
     * Gives the curl handle of a non-blocking enqueue_post_processing call its
     * POST_PROCESSING_NONBLOCKING_TIMEOUT. WordPress runs a non-blocking call
     * through curl_exec() all the same, with a 1 s floor on the timeout that
     * only exists for the signal-based DNS timer; CURLOPT_NOSIGNAL lifts it.
     * Hooked to http_api_curl only around that call.
     *
     * @param resource|\CurlHandle $handle Curl handle, by reference.
     * @param array                $args   Request arguments.
     * @param string               $url    Request URL.
     * @return void
     */
    public function shorten_post_processing_curl($handle, $args, $url)
    {
        if (!self::$post_processing_nonblocking_call || !empty($args['blocking'])) {
            return;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- Adjusts the handle WordPress' own HTTP API passes to http_api_curl for this purpose.
        curl_setopt($handle, CURLOPT_NOSIGNAL, true);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- Same handle, same reason.
        curl_setopt($handle, CURLOPT_TIMEOUT_MS, (int) round(self::POST_PROCESSING_NONBLOCKING_TIMEOUT * 1000));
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
        $state = (array) get_option(self::POST_PUSH_RETRY_OPTION, array());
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
        update_option(self::POST_PUSH_RETRY_OPTION, $state, false);
    }

    /**
     * Pushes again the posts whose save_post push was refused (POST_PUSH_RETRY_OPTION),
     * up to 25 per poll.
     *
     * A post leaves the list only when upsert_wp_posts confirmed it with a 2xx,
     * or when it no longer is published content, which this push does not send
     * (the full sync indexes the other statuses).
     * A refusal counts one attempt for each post of the request and holds the
     * list back for api_retry_delay() — 5 min, doubling, at most 1 h; a post
     * refused SEO_SCRAPE_MAX_ATTEMPTS times is dropped, logged: the next full
     * sync, or its next edit, pushes it again.
     *
     * @param string $connector_id     Connector UUID.
     * @param string $connector_secret Plain connector secret.
     * @return void
     */
    private function retry_failed_post_pushes($connector_id, $connector_secret)
    {
        $state = (array) get_option(self::POST_PUSH_RETRY_OPTION, array());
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

        $result = $this->push_posts($posts, $connector_id, $connector_secret, 'post', self::POST_PUSH_TIMEOUT);
        if (!is_wp_error($result)) {
            foreach ($posts as $post) {
                unset($ids[(int) $post->ID]);
            }
            $this->save_post_push_retry_state($ids, 0);
            return;
        }

        $dropped = array();
        $max     = 0;
        foreach ($posts as $post) {
            $id       = (int) $post->ID;
            $ids[$id] = (int) $ids[$id] + 1;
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
            implode(', ', wp_list_pluck($posts, 'ID')),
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
        update_option(self::POST_PUSH_RETRY_OPTION, array('ids' => $ids, 'next_at' => (int) $next_at), false);
    }

    /**
     * Fired when a post is permanently deleted (after emptying trash).
     * Notifies Supabase to DELETE the post from wp_posts_index.
     * Trash (save_post with status=trash) is intentionally NOT notified —
     * the post can still be restored; we let the next full sync clean up if needed.
     */
    public function on_after_delete_post($post_id, $post)
    {
        // Only handle public post types
        $public_types = array('post', 'page');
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
     * Retries a revocation wp2ai did not confirm at disconnection
     * (WP2AI_Storage::PENDING_REVOCATION_OPTION), once its delay is over —
     * never faster than the 5-min poll.
     *
     * Confirmed: the kept id and secret hash are deleted, and it is logged.
     * Refused: the attempt is counted, logged, and the next one waits
     * api_retry_delay() (5 min, doubling, at most 1 h). At
     * REVOCATION_MAX_ATTEMPTS they are deleted too, logged, and the plugin page
     * tells the admin to remove the site from their wp2ai account
     * (UNCONFIRMED_REVOCATION_OPTION).
     *
     * @return void
     */
    private function retry_pending_revocation()
    {
        $pending = get_option(WP2AI_Storage::PENDING_REVOCATION_OPTION);
        if (!is_array($pending) || empty($pending['connector_id']) || empty($pending['connector_secret_hash'])) {
            return;
        }
        if (!empty($pending['next_at']) && time() < (int) $pending['next_at']) {
            return;
        }

        $api    = new WP2AI_API();
        $result = $api->notify_disconnect((string) $pending['connector_id'], (string) $pending['connector_secret_hash']);

        if (true === $result) {
            delete_option(WP2AI_Storage::PENDING_REVOCATION_OPTION);
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf(
                'wp2ai: wp2ai confirmed the revocation of connector %s at attempt %d; its id and secret hash are deleted.',
                $pending['connector_id'],
                (int) $pending['attempts'] + 1
            ));
            return;
        }

        $attempts = (int) $pending['attempts'] + 1;
        $error    = $result->get_error_message();

        if ($attempts >= WP2AI_Storage::REVOCATION_MAX_ATTEMPTS) {
            delete_option(WP2AI_Storage::PENDING_REVOCATION_OPTION);
            update_option(WP2AI_Storage::UNCONFIRMED_REVOCATION_OPTION, array(
                'connector_id' => (string) $pending['connector_id'],
                'given_up_at'  => time(),
                'last_error'   => $error,
            ), false);
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf(
                'wp2ai: revocation of connector %s never confirmed by wp2ai after %d attempts, last: %s. Its id and secret hash are deleted; the plugin page asks the admin to remove the site from their wp2ai account.',
                $pending['connector_id'],
                $attempts,
                $error
            ));
            return;
        }

        $delay               = $this->api_retry_delay($attempts);
        $pending['attempts']   = $attempts;
        $pending['next_at']    = time() + $delay;
        $pending['last_error'] = $error;
        update_option(WP2AI_Storage::PENDING_REVOCATION_OPTION, $pending, false);
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
        error_log(sprintf(
            'wp2ai: revocation of connector %s refused again — %s. Attempt %d of %d, next in %ds.',
            $pending['connector_id'],
            $error,
            $attempts,
            WP2AI_Storage::REVOCATION_MAX_ATTEMPTS,
            $delay
        ));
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
        $queue = (array) get_option(self::POST_CHANGE_QUEUE_OPTION, array());
        $items = isset($queue['items']) ? (array) $queue['items'] : array();
        $key   = (int) $post_id . ':' . $event_type;
        if (!isset($items[$key])) {
            $items[$key] = array('post_id' => (int) $post_id, 'event_type' => $event_type, 'attempts' => 0);
        }
        update_option(self::POST_CHANGE_QUEUE_OPTION, array(
            'items'   => $items,
            'next_at' => isset($queue['next_at']) ? (int) $queue['next_at'] : 0,
        ), false);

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
        $queue = (array) get_option(self::POST_CHANGE_QUEUE_OPTION, array());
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
        update_option(self::POST_CHANGE_QUEUE_OPTION, array('items' => $items, 'next_at' => $next_at), false);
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
     * @return void
     */
    public static function unschedule_cron()
    {
        $timestamp = wp_next_scheduled(self::CRON_HOOK);

        if ($timestamp) {
            wp_unschedule_event($timestamp, self::CRON_HOOK);
        }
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
            $revision_data['post_title'] = wp_strip_all_tags((string) $proposed_fields['title']);
        }
        if (!empty($proposed_fields['content'])) {
            $revision_data['post_content'] = wp_kses_post((string) $proposed_fields['content']);
        }
        // Store the proposed excerpt on the revision so handle_apply_revision can apply it.
        // Without this, $revision->post_excerpt returns the current live excerpt (unchanged)
        // and the targeted update path in handle_apply_revision produces no diff.
        if (!empty($proposed_fields['excerpt'])) {
            $revision_data['post_excerpt'] = wp_strip_all_tags((string) $proposed_fields['excerpt']);
        }

        // _wp_put_post_revision() creates a real WP revision without altering the live post.
        // It sets post_type='revision', post_status='inherit', and post_parent=$post_id internally.
        $revision_id = _wp_put_post_revision($revision_data);

        if (is_wp_error($revision_id) || !$revision_id) {
            $msg = is_wp_error($revision_id) ? $revision_id->get_error_message() : 'Unknown error';
            return $this->error_response('revision_create_failed', "Failed to create revision: {$msg}", 500);
        }

        // Store SEO fields on the revision post itself via update_metadata().
        // These are read by handle_apply_revision() and applied to the parent post at validation time.
        if (!empty($proposed_fields['seo_title'])) {
            $seo_title = sanitize_text_field((string) $proposed_fields['seo_title']);
            update_metadata('post', $revision_id, '_yoast_wpseo_title', $seo_title); // Yoast
            update_metadata('post', $revision_id, 'rank_math_title',    $seo_title); // RankMath
        }
        if (!empty($proposed_fields['seo_description'])) {
            $seo_desc = sanitize_text_field((string) $proposed_fields['seo_description']);
            update_metadata('post', $revision_id, '_yoast_wpseo_metadesc',   $seo_desc); // Yoast
            update_metadata('post', $revision_id, 'rank_math_description',   $seo_desc); // RankMath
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
                    update_metadata('post', $revision_id, '_elementor_data', wp_slash($el_encoded));
                }
            }
        } elseif (!empty($revision_data)) {
            // No patched Elementor data provided: snapshot current live data on the revision
            // so the preview renders correctly using the existing builder content.
            // Copied verbatim (no re-encoding) — only the slashing is corrected.
            $current_el = get_post_meta($post_id, '_elementor_data', true);
            if (!empty($current_el)) {
                update_metadata('post', $revision_id, '_elementor_data', wp_slash($current_el));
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
                update_metadata('post', $revision_id, '_bricks_page_content_2', wp_slash($current_bricks));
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
            update_metadata('post', $revision_id, '_wp2ai_fields_to_delete', implode(',', $fields_to_delete));
            $changed_keys = array_values(array_unique(array_merge($changed_keys, $fields_to_delete)));
        }

        if (!empty($changed_keys)) {
            update_metadata('post', $revision_id, '_wp2ai_fields_changed', implode(',', $changed_keys));
        }

        // Fingerprint the live state this proposal was computed from. The live post
        // is untouched by _wp_put_post_revision(), so reading it here still yields
        // the base state. handle_apply_revision() compares it before writing.
        $this->store_revision_base_fingerprint($revision_id, $post_id, $changed_keys);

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
                    // Both plugin metas in one hash: whichever one the site actually
                    // uses, a change on either is a change to the field the revision
                    // based its proposal on.
                    $value = $this->stringify_for_fingerprint(get_post_meta($post_id, '_yoast_wpseo_title', true))
                           . "\0" . $this->stringify_for_fingerprint(get_post_meta($post_id, 'rank_math_title', true));
                    break;
                case 'seo_description':
                    $value = $this->stringify_for_fingerprint(get_post_meta($post_id, '_yoast_wpseo_metadesc', true))
                           . "\0" . $this->stringify_for_fingerprint(get_post_meta($post_id, 'rank_math_description', true));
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
     * @return void
     */
    private function store_revision_base_fingerprint($revision_id, $post_id, array $changed_keys)
    {
        if (empty($changed_keys)) {
            return;
        }

        $fingerprint = $this->build_revision_base_fingerprint($post_id, $changed_keys);
        if (empty($fingerprint)) {
            return;
        }

        $encoded = wp_json_encode($fingerprint);
        if ($encoded === false) {
            return;
        }

        // wp_slash() compensates the wp_unslash() update_metadata() applies internally,
        // same convention as every other meta write in this class.
        update_metadata('post', (int) $revision_id, '_wp2ai_base_fingerprint', wp_slash($encoded));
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
                        . 'Applying it would overwrite that change. Re-run the correction against the '
                        . 'current content and submit a new revision.',
                    409,
                    array(
                        'wp_revision_id' => $revision_id,
                        'wp_post_id'     => $parent_id,
                        'stale_fields'   => $stale_fields,
                    )
                );
            }
        }

        // Capture the current live state as a WP revision BEFORE applying the
        // proposed revision. The MCP stores this ID in action_logs so the
        // apply action can be rolled back via wp_restore_post_revision().
        $pre_apply_revision_id = $this->save_rollback_revision($parent_id);

        // Read SEO meta from the revision BEFORE restoring.
        // wp_restore_post_revision() only restores core fields; we handle SEO meta separately.
        $seo_title = (string) get_metadata('post', $revision_id, '_yoast_wpseo_title', true)
                  ?: (string) get_metadata('post', $revision_id, 'rank_math_title', true);
        $seo_desc  = (string) get_metadata('post', $revision_id, '_yoast_wpseo_metadesc', true)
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
                // because patch_classic_anchor concatenates strings directly. Normalizing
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
                wp_update_post($update_args);
                kses_init_filters();

                remove_filter( 'wp_insert_post_data', array( 'WP2AI_REST_API', 'fix_block_json_escapes' ), 99 );
                self::$wp2ai_saving = false;
            } else {
                wp_update_post($update_args);
            }
        } else {
            // Legacy path: no _wp2ai_fields_changed meta — fall back to full restore.
            // Restores title + content from the revision to the live post.
            // wp_restore_post_revision() triggers WP revision hooks and preserves existing status.
            wp_restore_post_revision($revision_id);

            // Publish the post — the user has explicitly validated the AI correction.
            wp_update_post(array(
                'ID'          => $parent_id,
                'post_status' => 'publish',
            ));
        }

        // Apply SEO meta to the live post — not handled by wp_restore_post_revision().
        if (!empty($seo_title)) {
            update_post_meta($parent_id, '_yoast_wpseo_title',  $seo_title); // Yoast
            update_post_meta($parent_id, 'rank_math_title',     $seo_title); // RankMath
        }
        if (!empty($seo_desc)) {
            update_post_meta($parent_id, '_yoast_wpseo_metadesc', $seo_desc); // Yoast
            update_post_meta($parent_id, 'rank_math_description', $seo_desc); // RankMath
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
                    delete_post_meta($parent_id, '_yoast_wpseo_title');   // Yoast
                    delete_post_meta($parent_id, 'rank_math_title');       // RankMath
                    break;
                case 'seo_description':
                    delete_post_meta($parent_id, '_yoast_wpseo_metadesc');  // Yoast
                    delete_post_meta($parent_id, 'rank_math_description');   // RankMath
                    break;
                case 'excerpt':
                    // excerpt is a post field, not a meta — clear via wp_update_post.
                    wp_update_post(array('ID' => $parent_id, 'post_excerpt' => ''));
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
                // If wp_json_encode fails: leave live _elementor_data untouched.
            }
            // If both decode attempts failed: leave live _elementor_data untouched
            // rather than writing garbage that would silently break the page.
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
                return new WP_REST_Response(array(
                    'success'        => false,
                    'error'          => array(
                        'code'    => 'bricks_data_undecodable',
                        'message' => "The Bricks payload stored on revision {$revision_id} is not valid JSON. "
                                   . 'The live page content was left untouched to avoid writing corrupt data. '
                                   . 'Re-save the page in the Bricks editor, then retry.',
                    ),
                    'wp_revision_id' => $revision_id,
                    'wp_post_id'     => $parent_id,
                    'fields_applied' => $fields_changed,
                    'seo_applied'    => !empty($seo_title) || !empty($seo_desc),
                ), 422);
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

        return new WP_REST_Response(array(
            'success'              => true,
            'wp_revision_id'       => $revision_id,
            'wp_post_id'           => $parent_id,
            'post_url'             => get_permalink($parent_id),
            'seo_applied'          => !empty($seo_title) || !empty($seo_desc),
            // Revision ID of the pre-apply live state — stored by MCP in action_logs
            // so this apply action can be rolled back via wp_restore_post_revision().
            'pre_action_revision_id' => $pre_apply_revision_id,
        ), 200);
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
        // One guard here therefore covers all three.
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
                        'A sync was started less than %d seconds ago. Try again in %d seconds.',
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
                    'post_type'   => array('post', 'page'),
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
            $unsent     = is_wp_error($result) ? array() : $this->unsent_posts;
            $unreadable = array_keys($unsent);
            $synced     = is_wp_error($result) ? array() : array_values(array_diff($found, $unreadable));

            return new WP_REST_Response(array(
                'triggered'      => true,
                'count'          => count($synced),
                'error'          => is_wp_error($result) ? $result->get_error_message() : null,
                'synced_ids'     => $synced,
                'missing_ids'    => $missing,
                'unreadable_ids' => $unreadable,
                // With each one's cause, for the sync_post event.
                'unreadable'     => $this->unsent_posts_list($unsent),
            ), 200);
        }

        $offset = isset($body['offset']) ? max(0, (int) $body['offset']) : 0;
        $limit  = isset($body['limit'])  ? min(50, max(1, (int) $body['limit'])) : 25;

        // Fetch the requested page of posts ordered by ID for stable pagination.
        // A query that throws (a WP_Query filter) cannot be walked past: the
        // batch answers an error, which ends the walk with it recorded.
        try {
            $posts = get_posts(array(
                'post_type'   => array('post', 'page'),
                'post_status' => array('publish', 'draft', 'trash', 'future', 'private', 'pending'),
                'numberposts' => $limit,
                'offset'      => $offset,
                'orderby'     => 'ID',
                'order'       => 'ASC',
            ));
        } catch (\Throwable $e) {
            return new WP_REST_Response(array(
                'triggered'       => true,
                'count'           => 0,
                'error'           => $this->describe_post_query_failure($e),
                'error_transient' => false,
            ), 200);
        }

        if (empty($posts)) {
            // No more posts at this offset — Flutter knows sync is complete
            $this->note_site_walk_batch($offset, $limit, 0);

            return new WP_REST_Response(array(
                'triggered' => true,
                'count'     => 0,
            ), 200);
        }

        // Every page of the walk, first and continuation alike, is part of a
        // full-site sync — sync_site, the app's refresh and the cron walk.
        $result = $this->push_posts($posts, $connector_id, $connector_secret, 'site');
        $unsent = is_wp_error($result) ? array() : $this->unsent_posts;

        if (!is_wp_error($result)) {
            $this->note_site_walk_batch($offset, $limit, count($posts), $unsent);
        }

        $error_data = is_wp_error($result) ? $result->get_error_data() : null;

        return new WP_REST_Response(array(
            'triggered'       => true,
            // Posts read, left-out ones included: the walk paginates on it (a
            // short batch is the last one), and subtracts 'unreadable'.
            'count'           => is_wp_error($result) ? 0 : count($posts),
            'error'           => is_wp_error($result) ? $result->get_error_message() : null,
            // Posts of this batch left out, with their cause: the cron walk
            // reports its sync as partial with them (finish_sync_walk()).
            'unreadable'      => $this->unsent_posts_list($unsent),
            // true when the wp2ai API refused the batch in a way worth retrying
            // later (transport error, 429, 5xx): see run_sync_walk_step().
            'error_transient' => is_array($error_data) && !empty($error_data['api_transient']),
        ), 200);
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
            return new WP_Error(
                'loopback_failed',
                'Loopback to trigger-sync failed: ' . $response->get_error_message()
                    . (null !== $fatal ? '; ' . $this->format_loopback_fatal($fatal) : '')
            );
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        $raw    = (string) wp_remote_retrieve_body($response);

        if ($status < 200 || $status >= 300) {
            return new WP_Error(
                'loopback_http_error',
                sprintf('Loopback to trigger-sync returned HTTP %d: %s', $status, $this->describe_loopback_failure($raw, $loopback_id))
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

        if (!empty($decoded['error'])) {
            return new WP_Error('loopback_sync_error', (string) $decoded['error'], array(
                'api_transient' => !empty($decoded['error_transient']),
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
        wp_cache_delete(self::LOOPBACK_FATAL_OPTION, 'options');
        $notoptions = wp_cache_get('notoptions', 'options');
        if (is_array($notoptions) && isset($notoptions[self::LOOPBACK_FATAL_OPTION])) {
            unset($notoptions[self::LOOPBACK_FATAL_OPTION]);
            wp_cache_set('notoptions', $notoptions, 'options');
        }

        $stored = get_option(self::LOOPBACK_FATAL_OPTION);

        if (!is_array($stored) || !isset($stored['loopback_id']) || !hash_equals((string) $stored['loopback_id'], (string) $loopback_id)) {
            return null;
        }

        delete_option(self::LOOPBACK_FATAL_OPTION);

        return $stored;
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
                'event_id'   => (string) $event_id,
                'offset'     => 0,
                'total'      => 0,
                'batches'    => 0,
                'started_at' => time(),
                'updated_at' => time(),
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

        if (empty($connector_id) || empty($connector_secret)) {
            // Disconnected mid-walk. There is nobody left to report to — dropping
            // the state is all that can be done, and it keeps the site clean.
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

            $page = $this->dispatch_loopback_sync(
                array('offset' => (int) $state['offset'], 'limit' => self::SYNC_WALK_BATCH),
                $connector_secret,
                min(self::SYNC_WALK_TIMEOUT, $left)
            );

            $error_data = is_wp_error($page) ? $page->get_error_data() : null;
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
                // that dies or times out is this site's own failure.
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
        $partial = $success && !empty($state['unsent_count']);
        if ($partial) {
            $error_message = $this->describe_partial_sync(
                isset($state['total']) ? (int) $state['total'] : 0,
                isset($state['unsent']) ? (array) $state['unsent'] : array(),
                (int) $state['unsent_count']
            );
        }

        $this->record_last_sync_walk(
            $success,
            $error_message,
            isset($state['total']) ? (int) $state['total'] : 0,
            isset($state['batches']) ? (int) $state['batches'] : 0,
            isset($state['started_at']) ? (int) $state['started_at'] : 0,
            $partial ? (int) $state['unsent_count'] : 0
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
                'success'     => (bool) $success,
                'error'       => (string) $error_message,
                'total'       => (int) $total,
                'unsynced'    => max(0, (int) $unsynced),
                'batches'     => (int) $batches,
                'started_at'  => (int) $started_at,
                'finished_at' => time(),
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
        );
    }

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
                ), $this->get_version_payload())),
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

        // Process up to 5 posts from the SEO scrape queue each cron cycle.
        // Runs after events to avoid competing for the cron execution window.
        $this->scrape_seo_batch();
    }

    /**
     * Calls the mark_event_done Edge Function to update event status in Supabase.
     *
     * @param string $event_id         UUID of the event.
     * @param bool   $success          Whether execution succeeded.
     * @param string $error_message    Error message if failed.
     * @param string $connector_id     Connector UUID.
     * @param string $connector_secret Plain secret for hash.
     *
     * @return void
     */
    // ─── SEO scraping helpers ─────────────────────────────────────────────────

    /**
     * Post types push_posts() syncs, and so the ones seo_settings describes.
     */
    const SEO_SYNCED_POST_TYPES = array( 'post', 'page' );

    /**
     * Computes an MD5 hash of the SEO settings that shape the rendered titles
     * and descriptions.
     *
     * Used to detect when they change between syncs so all posts can be
     * re-scraped. Two parts: the option(s) where the active plugin stores its
     * titles (RankMath, Yoast SEO, SEOPress, AIOSEO; site name and tagline
     * without one), and the seo_settings sent with the same request — so any
     * of its values that shape the rendering (seo_plugin, title_separator,
     * site_name, templates of every synced type, render_options) changes the
     * hash too. plugin_version is left out: a plugin update does not change a
     * rendered title, and would otherwise send every page of every site back
     * to the scraper.
     *
     * '' when any of it could not be read — a setting sent null because its
     * read threw (see guard_seo_setting_read()), or one of the options below:
     * a hash of unreadable settings is not the site's, and upsert_wp_posts
     * neither stores an empty hash nor treats it as a change, so nothing is
     * re-scraped for a failed read and the stored hash stays.
     *
     * @param array $settings What get_seo_settings() returned for this request.
     * @return string MD5 hash, or ''.
     */
    private function get_seo_template_hash(array $settings)
    {
        if ( $this->seo_settings_read_failed ) {
            return '';
        }
        try {
            $source = $this->seo_template_hash_source();
        } catch ( \Throwable $e ) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log( sprintf( 'wp2ai: SEO template options read failed — %s: %s in %s:%d. seo_template_hash sent empty; the stored one stays.', get_class( $e ), $e->getMessage(), $e->getFile(), $e->getLine() ) );
            return '';
        }
        unset( $settings['plugin_version'] );
        return md5( $source . '|' . wp_json_encode( $settings ) );
    }

    /**
     * The option(s) where the active plugin stores its titles, as one string,
     * for get_seo_template_hash(). Throws when a read throws (an option filter
     * of another plugin).
     *
     * @return string
     */
    private function seo_template_hash_source()
    {
        if ( class_exists( 'RankMath' ) ) {
            $source = wp_json_encode( (array) get_option( 'rank-math-options-titles', array() ) );
        } elseif ( defined( 'WPSEO_VERSION' ) ) {
            $source = wp_json_encode( (array) get_option( 'wpseo_titles', array() ) );
        } elseif ( function_exists( 'seopress_init' ) ) {
            $source = wp_json_encode( (array) get_option( 'seopress_titles_option_name', array() ) );
        } elseif ( defined( 'AIOSEO_VERSION' ) ) {
            // The separator lives in aioseo_options (app/Common/Options/Options.php:537),
            // the post-type templates in aioseo_options_dynamic
            // (app/Common/Options/DynamicOptions.php:72) — not in aioseo_options_internal.
            $source = (string) get_option( 'aioseo_options', '' ) . '|' . (string) get_option( 'aioseo_options_dynamic', '' );
        } else {
            // No known SEO plugin — blog name + tagline as fallback template signal.
            $source = get_bloginfo( 'name' ) . get_bloginfo( 'description' );
        }
        return $source;
    }

    /**
     * Returns the SEO settings of the site for server-side projection, as the
     * active SEO plugin itself uses them.
     *
     * Used by the MCP submit_for_review tool to project the rendered SEO title
     * and description of a content before it is published. Sent on every sync
     * alongside seo_template_hash — overwrites the previous value in
     * wp_connections.seo_settings so it stays current with plugin config.
     *
     * The complete contract — every key, its possible values and what each
     * means, per plugin — is docs/seo-settings-contract.md. In short:
     *
     *   seo_plugin      'rankmath' | 'yoast' | 'seopress' | 'aioseo' | 'none',
     *                   or the slug of an unsupported SEO plugin.
     *   title_separator the separator as displayed in the <title> tag, with the
     *                   single spaces the default templates put around it.
     *   site_name       the raw blogname option, as every SEO plugin reads it with
     *                   get_bloginfo( 'name' ): stored HTML-escaped by WordPress,
     *                   sent unchanged, like render_options.site_tagline.
     *   post_title_tpl  equal to templates.post.title_tpl / desc_tpl.
     *   post_desc_tpl
     *   plugin_version  the wp2ai plugin version that produced these settings.
     *   templates       one entry per synced post type: {title_tpl, desc_tpl},
     *                   as stored in the SEO plugin, in its own syntax. '' = the
     *                   plugin holds no template for it and applies its native
     *                   fallback; null = unreadable or not applicable.
     *   render_options  every other setting, of the active plugin and of
     *                   WordPress, that changes the rendered title or description
     *                   of a post or a page (see read_seo_render_options()). In
     *                   each, null only means unreadable; a page ID is 0 when
     *                   there is no such page.
     *
     * Every value comes from the plugin's own API or storage. A value that
     * cannot be read is sent null — never a default — and reported as a
     * seo_read_warnings item (field null) on the first post of the batch.
     *
     * @param WP_Post|null $post First post of the batch, for the warnings.
     * @return array
     */
    private function get_seo_settings($post = null)
    {
        $this->seo_settings_read_failed = false;
        $plugin = $this->detect_active_seo_plugin();

        if ( null === $plugin ) {
            $unmanaged = $this->detect_unmanaged_seo_plugin();
            if ( null !== $unmanaged ) {
                // Its settings are as unreadable as its values: all null, one
                // warning shared with the posts (record_unmanaged_seo_plugin()).
                if ( $post ) {
                    $this->record_unmanaged_seo_plugin( $unmanaged, $post );
                }
                $templates = array();
                foreach ( self::SEO_SYNCED_POST_TYPES as $type ) {
                    $templates[ $type ] = array( 'title_tpl' => null, 'desc_tpl' => null );
                }
                return array(
                    'seo_plugin'      => $unmanaged,
                    'title_separator' => null,
                    'site_name'       => null,
                    'post_title_tpl'  => null,
                    'post_desc_tpl'   => null,
                    'plugin_version'  => WP2AI_CONNECTOR_VERSION,
                    'templates'       => $templates,
                    'render_options'  => $this->read_seo_render_options( $unmanaged, $post ),
                );
            }

            // WordPress native behaviour: the separator and site name of
            // wp_core_document_title(), wp2ai's generic title template, and no
            // description template: WordPress renders no meta description,
            // which is why resolve_post_seo() sends the description null.
            $templates = array();
            foreach ( self::SEO_SYNCED_POST_TYPES as $type ) {
                $templates[ $type ] = array( 'title_tpl' => '%title% %sep% %sitename%', 'desc_tpl' => null );
            }
            return array(
                'seo_plugin'      => 'none',
                // document_title_separator is a filter any plugin can hook.
                'title_separator' => $this->guard_seo_setting_read( 'none', 'title_separator', $post, function () {
                    return $this->wp_core_title_separator();
                } ),
                'site_name'       => $this->guard_seo_setting_read( 'none', 'site_name', $post, function () {
                    return $this->read_raw_bloginfo( 'name' );
                } ),
                'post_title_tpl'  => $templates['post']['title_tpl'],
                'post_desc_tpl'   => $templates['post']['desc_tpl'],
                'plugin_version'  => WP2AI_CONNECTOR_VERSION,
                'templates'       => $templates,
                'render_options'  => $this->read_seo_render_options( 'none', $post ),
            );
        }

        $templates = array();
        foreach ( self::SEO_SYNCED_POST_TYPES as $type ) {
            $templates[ $type ] = array(
                'title_tpl' => $this->read_seo_template( $plugin, $type, 'title', $post ),
                'desc_tpl'  => $this->read_seo_template( $plugin, $type, 'desc', $post ),
            );
        }

        return array(
            'seo_plugin'      => $plugin,
            'title_separator' => $this->read_seo_plugin_setting( $plugin, 'title_separator', $post ),
            'site_name'       => $this->read_seo_plugin_setting( $plugin, 'site_name', $post ),
            'post_title_tpl'  => $templates['post']['title_tpl'],
            'post_desc_tpl'   => $templates['post']['desc_tpl'],
            'plugin_version'  => WP2AI_CONNECTOR_VERSION,
            'templates'       => $templates,
            'render_options'  => $this->read_seo_render_options( $plugin, $post ),
        );
    }

    /**
     * Runs one site-level SEO setting read, guarded like read_seo_field(): any
     * failure yields null, a warning with field null on the first post of the
     * batch, and a line in the PHP error log. Never a default value.
     *
     * @param string       $plugin Value returned by detect_active_seo_plugin(), or 'none'.
     * @param string       $label  What is read, for the log line.
     * @param WP_Post|null $post   First post of the batch, for the warning.
     * @param callable     $read   Returns the value; throws on failure.
     * @return mixed|null
     */
    private function guard_seo_setting_read($plugin, $label, $post, callable $read)
    {
        try {
            return $read();
        } catch ( \Throwable $e ) {
            $this->seo_settings_read_failed = true;
            if ( $post ) {
                $this->record_seo_read_failure( $plugin, null, $post, $e, $label . ' setting' );
            } else {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
                error_log( sprintf( 'wp2ai: %s %s setting read failed — %s: %s in %s:%d. Sent as null.', $plugin, $label, get_class( $e ), $e->getMessage(), $e->getFile(), $e->getLine() ) );
            }
            return null;
        }
    }

    /**
     * Reads the separator or the site name from the active plugin
     * (read_seo_plugin_settings()), as a string, guarded.
     *
     * @param string       $plugin Value returned by detect_active_seo_plugin().
     * @param string       $key    'title_separator' | 'site_name'.
     * @param WP_Post|null $post   First post of the batch, for the warning.
     * @return string|null
     */
    private function read_seo_plugin_setting($plugin, $key, $post)
    {
        return $this->guard_seo_setting_read( $plugin, $key, $post, function () use ( $plugin, $key ) {
            $value = $this->read_seo_plugin_settings( $plugin, $key );
            if ( ! is_string( $value ) ) {
                throw new \UnexpectedValueException( sprintf( 'The %s setting read returned %s instead of a string.', $key, gettype( $value ) ) );
            }
            if ( 'site_name' === $key ) {
                // Sent as stored: no decoding, no trim.
                return $value;
            }
            $value = trim( html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
            if ( '' === $value ) {
                throw new \UnexpectedValueException( 'The title separator read is empty.' );
            }
            return ' ' . $value . ' ';
        } );
    }

    /**
     * The raw read of the separator or the site name, per plugin. Throws on any
     * plugin error; the caller turns that into null plus a warning.
     *
     * Rank Math 1.0.279
     *   separator  rank_math()->variables->get_sep(): titles.title_separator
     *              through the rank_math/settings/title_separator filter, as
     *              htmlentities (includes/replace-variables/class-basic-variables.php:253-257)
     *   site name  %sitename% is get_sitename(): wp_strip_all_tags( get_bloginfo( 'name' ), true )
     *              (class-basic-variables.php:264-275)
     * Yoast SEO 28.6
     *   separator  YoastSEO()->helpers->options->get_title_separator(): the code
     *              stored in wpseo_titles['separator'] mapped to its character,
     *              as an HTML entity for the dashes (src/helpers/options-helper.php:60-85,
     *              inc/options/class-wpseo-option-titles.php:34 and :932-)
     *   site name  %%sitename%% is YoastSEO()->helpers->site->get_site_name():
     *              wp_strip_all_tags( get_bloginfo( 'name' ), true ) (src/helpers/site-helper.php:15-17,
     *              inc/class-wpseo-replace-vars.php:515-526)
     * SEOPress 10.2
     *   separator  TitleOption::getSeparator(), '-' when unset (src/Services/Options/TitleOption.php:79-86),
     *              through the seopress_get_tag_separator_value filter (src/Tags/Separator.php:34-43)
     *   site name  the %%sitetitle%% tag: get_bloginfo( 'name' ), raw (src/Tags/SiteTitle.php:34-35)
     * All in One SEO 5.0.2
     *   separator  options->searchAppearance->global->separator, entity-decoded as
     *              the #separator_sa tag does (app/Common/Utils/Tags.php:1215-1216,
     *              default app/Common/Options/Options.php:289)
     *   site name  the #site_title tag: decodeHtmlEntities( get_bloginfo( 'name' ) )
     *              (app/Common/Utils/Tags.php:1263-1265)
     *
     * Every plugin reads the site name from get_bloginfo( 'name' ): what is sent
     * is that raw value, as for render_options.site_tagline, never a plugin's
     * transformed one; each plugin's transformations are in the contract.
     * Rank Math's is still read only once Rank Math is set up: otherwise it
     * renders nothing, and the setting is sent null with the warning.
     *
     * @param string $plugin Value returned by detect_active_seo_plugin().
     * @param string $key    'title_separator' | 'site_name'.
     * @return mixed
     */
    private function read_seo_plugin_settings($plugin, $key)
    {
        switch ( $plugin ) {
            case 'rankmath':
                $this->assert_rankmath_set_up();
                return 'title_separator' === $key ? rank_math()->variables->get_sep() : $this->read_raw_bloginfo( 'name' );
            case 'yoast':
                return 'title_separator' === $key ? YoastSEO()->helpers->options->get_title_separator() : $this->read_raw_bloginfo( 'name' );
            case 'seopress':
                return 'title_separator' === $key
                    ? apply_filters( 'seopress_get_tag_separator_value', seopress_get_service( 'TitleOption' )->getSeparator(), null )
                    : $this->read_raw_bloginfo( 'name' );
            case 'aioseo':
                $aioseo = aioseo();
                return 'title_separator' === $key
                    ? $aioseo->helpers->decodeHtmlEntities( $aioseo->options->searchAppearance->global->separator )
                    : $this->read_raw_bloginfo( 'name' );
        }
        throw new \UnexpectedValueException( 'No SEO settings reader for this plugin.' );
    }

    /**
     * Returns get_bloginfo( 'name' | 'description' ) raw: the blogname or
     * blogdescription option as WordPress stores it, HTML-escaped by
     * sanitize_option() (wp-includes/formatting.php:4988-5000), which is the
     * value every supported SEO plugin reads. No wptexturize, no decoding.
     *
     * @param string $show 'name' | 'description'.
     * @return string '' when the option is absent: nothing is rendered for it.
     * @throws \UnexpectedValueException When the read gives anything but a string.
     */
    private function read_raw_bloginfo($show)
    {
        $value = get_bloginfo( $show );
        if ( false === $value ) {
            return '';
        }
        if ( ! is_string( $value ) ) {
            throw new \UnexpectedValueException( sprintf( 'The %s read returned %s instead of a string.', 'name' === $show ? 'blogname' : 'blogdescription', gettype( $value ) ) );
        }
        return $value;
    }

    /**
     * Reads the title or description template the active plugin stores for a
     * post type, as stored — never replaced by the plugin's fallback — guarded.
     *
     * '' means the plugin holds no template for that type (set empty, or never
     * set) and applies its native fallback when rendering:
     *
     * Rank Math 1.0.279  titles.pt_{type}_title / pt_{type}_description in
     *   rank-math-options-titles (includes/frontend/paper/class-singular.php:205, :241).
     *   Fallback: title '%title% %sep% %sitename%' (Paper::get_from_options(),
     *   includes/frontend/paper/class-paper.php:465-477, default given at
     *   class-singular.php:205); description none, after the post's own value
     *   and its excerpt (class-singular.php:228-241).
     * Yoast SEO 28.6  title-{type} / metadesc-{type} in wpseo_titles
     *   (src/presentations/indexable-post-type-presentation.php:154, :173).
     *   Fallback: title get_title_default('title-{type}'), Yoast's installation
     *   default (:159-160); description none.
     * SEOPress 10.2  seopress_titles_single_titles[{type}][title|description] in
     *   seopress_titles_option_name (src/Services/Options/TitleOption.php:162-180, :387-405).
     *   Fallback with the default front-end renderer (the seopress_old_* filters,
     *   inc/functions/options-titles-metas.php:420, :776 — see render_options):
     *   title none from SEOPress, so WordPress' own document title (:266-333,
     *   then pre_get_document_title returns ''); description the excerpt or
     *   content trimmed to excerpt_length words (:668-673).
     * All in One SEO 5.0.2  searchAppearance.postTypes.{type}.title / metaDescription
     *   in aioseo_options_dynamic, via Meta\Title::getPostTypeTitle() /
     *   Meta\Description::getPostTypeDescription() (app/Common/Meta/Title.php:206-219,
     *   Description.php:236-249). Fallback: title "post title - site name"
     *   (Title.php:163-166), or the site name on the static front page (:159-161);
     *   description the excerpt, else the content (Description.php:174-187).
     *
     * @param string       $plugin Value returned by detect_active_seo_plugin().
     * @param string       $type   A post type of SEO_SYNCED_POST_TYPES.
     * @param string       $kind   'title' | 'desc'.
     * @param WP_Post|null $post   First post of the batch, for the warning.
     * @return string|null
     */
    private function read_seo_template($plugin, $type, $kind, $post)
    {
        return $this->guard_seo_setting_read( $plugin, $type . '.' . $kind . '_tpl', $post, function () use ( $plugin, $type, $kind ) {
            switch ( $plugin ) {
                case 'rankmath':
                    $value = \RankMath\Helper::get_settings( 'titles.pt_' . $type . ( 'title' === $kind ? '_title' : '_description' ) );
                    break;
                case 'yoast':
                    $value = YoastSEO()->helpers->options->get( ( 'title' === $kind ? 'title-' : 'metadesc-' ) . $type );
                    break;
                case 'seopress':
                    $singles = seopress_get_service( 'TitleOption' )->searchOptionByKey( 'seopress_titles_single_titles' );
                    $field   = 'title' === $kind ? 'title' : 'description';
                    $value   = isset( $singles[ $type ][ $field ] ) ? $singles[ $type ][ $field ] : null;
                    break;
                case 'aioseo':
                    $value = 'title' === $kind
                        ? aioseo()->meta->title->getPostTypeTitle( $type )
                        : aioseo()->meta->description->getPostTypeDescription( $type );
                    break;
                default:
                    throw new \UnexpectedValueException( 'No SEO template reader for this plugin.' );
            }
            // Never set in the plugin's storage: same rendering as set empty.
            if ( null === $value || false === $value ) {
                return '';
            }
            if ( ! is_string( $value ) ) {
                throw new \UnexpectedValueException( sprintf( 'The %s %s template read returned %s instead of a string.', $type, $kind, gettype( $value ) ) );
            }
            return $value;
        } );
    }

    /**
     * Reads every setting — of the active plugin, and of WordPress — beyond the
     * separator, the site name and the templates, that changes the rendered
     * title or description of a post or a page.
     *
     * Convention, for every key: the value is the one in effect for the
     * rendering; null means only "unreadable", and comes with a seo_read_warnings
     * item (field null) and a log line. Booleans are true / false; strings are ''
     * when empty; page IDs are 0 when there is no such page. Full contract:
     * docs/seo-settings-contract.md.
     *
     * Every plugin, and none (WordPress settings)
     *   front_page_id      page_on_front when show_on_front = 'page', else 0
     *   posts_page_id      page_for_posts when show_on_front = 'page', else 0
     *   site_tagline       the raw blogdescription option, as the SEO plugins
     *                      read it with get_bloginfo( 'description' ); '' when none
     * Rank Math 1.0.279
     *   capitalize_titles  titles.capitalize_titles: every word capitalised in
     *                      the title (includes/frontend/paper/class-paper.php:167-169)
     *   set_up             false when the registration is invalid: Rank Math
     *                      renders nothing (rank-math.php:299-302,
     *                      includes/helpers/class-conditional.php:97-108)
     * Yoast SEO 28.6       nothing more: a post or a page — static front page and
     *                      posts page included, whose presentations extend
     *                      Indexable_Post_Type_Presentation — only depends on the
     *                      separator and the title-/metadesc-{type} templates.
     * SEOPress 10.2
     *   titles_module_enabled  the Titles & Metas module toggle: off, SEOPress
     *                      renders no title nor description (inc/functions/options.php:25)
     *   legacy_title_renderer / legacy_description_renderer  the
     *                      seopress_old_pre_get_document_title and
     *                      seopress_old_wp_head_description filters, true by
     *                      default: which renderer builds the page
     *                      (inc/functions/options-titles-metas.php:420, :776)
     *   home_site_title / home_site_description  used for the static front page
     *                      when it has no value of its own (:150-155, :499-503)
     *   excerpt_length     words of an excerpt-based description
     *                      (inc/functions/variables/dynamic-variables.php:54-55)
     * All in One SEO 5.0.2
     *   run_shortcodes     shortcodes executed, not stripped, in values
     *                      (app/Common/Traits/Helpers/Shortcodes.php:65)
     *   autogenerate_descriptions / use_content_for_autogenerated_descriptions /
     *   description_format  deprecated options, in effect only when listed in
     *                      internalOptions->deprecatedOptions; otherwise their
     *                      default behaviour is sent: true, false, ''
     *                      (app/Common/Meta/Description.php:158-195)
     * none (no SEO plugin) — WordPress core, wp-includes as of 7.1
     *   title_tag_support  current_theme_supports('title-tag'): WordPress prints
     *                      the <title> (general-template.php:1515-1520)...
     *   block_theme        ...or wp_is_block_theme(): a block template prints it
     *                      whatever the theme supports (block-template.php:133-135).
     *                      Both false: the theme prints its own <title>, if any.
     *
     * @param string       $plugin Value returned by detect_active_seo_plugin(), or 'none'.
     * @param WP_Post|null $post   First post of the batch, for the warnings.
     * @return object
     */
    private function read_seo_render_options($plugin, $post)
    {
        switch ( $plugin ) {
            case 'rankmath':
                $reads = array(
                    'capitalize_titles' => function () {
                        return (bool) \RankMath\Helper::get_settings( 'titles.capitalize_titles' );
                    },
                    'set_up'            => function () {
                        return ! \RankMath\Helper::is_invalid_registration();
                    },
                );
                break;
            case 'yoast':
                $reads = array();
                break;
            case 'seopress':
                $reads = array(
                    'titles_module_enabled'       => function () {
                        return '1' === (string) seopress_get_toggle_option( 'titles' );
                    },
                    'legacy_title_renderer'       => function () {
                        return (bool) apply_filters( 'seopress_old_pre_get_document_title', true );
                    },
                    'legacy_description_renderer' => function () {
                        return (bool) apply_filters( 'seopress_old_wp_head_description', true );
                    },
                    'home_site_title'             => function () {
                        return (string) seopress_get_service( 'TitleOption' )->getHomeSiteTitle();
                    },
                    'home_site_description'       => function () {
                        return (string) seopress_get_service( 'TitleOption' )->getHomeDescriptionTitle();
                    },
                    'excerpt_length'              => function () {
                        return (int) apply_filters( 'seopress_excerpt_length', 50 );
                    },
                );
                break;
            case 'aioseo':
                // The deprecated options only apply when AIOSEO lists them in
                // internalOptions->deprecatedOptions (Description.php:158-195);
                // otherwise AIOSEO behaves as with their default, which is what is
                // sent: descriptions generated, from the excerpt, no format.
                $deprecated = function ( $option, $group, $default, $cast ) {
                    return function () use ( $option, $group, $default, $cast ) {
                        if ( ! in_array( $option, (array) aioseo()->internalOptions->deprecatedOptions, true ) ) {
                            return $default;
                        }
                        $value = aioseo()->options->deprecated->searchAppearance->{ $group }->{ $option };
                        return 'bool' === $cast ? (bool) $value : (string) $value;
                    };
                };
                $reads = array(
                    'run_shortcodes'                             => function () {
                        return (bool) aioseo()->options->searchAppearance->advanced->runShortcodes;
                    },
                    'autogenerate_descriptions'                  => $deprecated( 'autogenerateDescriptions', 'advanced', true, 'bool' ),
                    'use_content_for_autogenerated_descriptions' => $deprecated( 'useContentForAutogeneratedDescriptions', 'advanced', false, 'bool' ),
                    'description_format'                         => $deprecated( 'descriptionFormat', 'global', '', 'string' ),
                );
                break;
            case 'none':
                $reads = array(
                    'title_tag_support' => function () {
                        return (bool) current_theme_supports( 'title-tag' );
                    },
                    'block_theme'       => function () {
                        return function_exists( 'wp_is_block_theme' ) && wp_is_block_theme();
                    },
                );
                break;
            default:
                // An unsupported SEO plugin: nothing of its own can be read, the
                // WordPress settings below still are.
                $reads = array();
        }

        // The WordPress settings every renderer depends on, sent whatever the
        // plugin. A page ID is 0 when there is none, as WordPress stores it in
        // page_on_front / page_for_posts: both only apply when the home page is
        // a static page (show_on_front = 'page').
        $reads['front_page_id'] = function () {
            return 'page' === get_option( 'show_on_front' ) ? max( 0, (int) get_option( 'page_on_front' ) ) : 0;
        };
        $reads['posts_page_id'] = function () {
            return 'page' === get_option( 'show_on_front' ) ? max( 0, (int) get_option( 'page_for_posts' ) ) : 0;
        };
        // The raw tagline, the value every SEO plugin reads with
        // get_bloginfo( 'description' ): no wptexturize, no escaping. Each
        // renderer applies its own transformations to it (see the contract).
        $reads['site_tagline'] = function () {
            return $this->read_raw_bloginfo( 'description' );
        };

        $options = array();
        foreach ( $reads as $name => $read ) {
            $options[ $name ] = $this->guard_seo_setting_read( $plugin, $name, $post, $read );
        }
        // An object in JSON even when empty (Yoast).
        return (object) $options;
    }

    /**
     * Scrapes the live rendered HTML of a post and extracts SEO meta tags.
     *
     * Makes a single HTTP GET request to the post's front-end URL and parses:
     *   - <title>                       → seo_title  (exact rendered value)
     *   - <meta name="description">     → seo_description
     *   - <link rel="canonical">        → canonical
     *   - <meta name="robots">          → robots
     *
     * This is the only reliable way to get the true rendered values regardless
     * of the active SEO plugin (RankMath, Yoast, SEOPress, AIOSEO, none...).
     *
     * @param  int $wp_post_id  WordPress post ID.
     * @return array|null       Associative array of SEO fields, or null on failure.
     */
    private function scrape_post_seo( $wp_post_id )
    {
        $url = get_permalink( (int) $wp_post_id );
        if ( empty( $url ) ) {
            return null;
        }

        $response = wp_remote_get( $url, array(
            'timeout'    => 10,
            'user-agent' => 'wp2ai-scraper/1.0 (+https://app.wp2ai.io)',
        ) );

        if ( is_wp_error( $response ) ) {
            return null;
        }

        $status = (int) wp_remote_retrieve_response_code( $response );
        if ( $status < 200 || $status >= 300 ) {
            return null;
        }

        $html = wp_remote_retrieve_body( $response );
        if ( empty( $html ) ) {
            return null;
        }

        // Extract <title>
        $seo_title = null;
        if ( preg_match( '/<title[^>]*>(.*?)<\/title>/si', $html, $m ) ) {
            $seo_title = html_entity_decode( trim( $m[1] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        }

        // Extract <meta name="description" content="...">
        $seo_description = null;
        if ( preg_match( '/<meta\s[^>]*name=["\']description["\']\s[^>]*content=["\'](.*?)["\']/si', $html, $m ) ||
             preg_match( '/<meta\s[^>]*content=["\'](.*?)["\']\s[^>]*name=["\']description["\']/si', $html, $m ) ) {
            $seo_description = html_entity_decode( trim( $m[1] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        }

        // Extract <link rel="canonical" href="...">
        $canonical = null;
        if ( preg_match( '/<link\s[^>]*rel=["\']canonical["\']\s[^>]*href=["\'](.*?)["\']/si', $html, $m ) ||
             preg_match( '/<link\s[^>]*href=["\'](.*?)["\']\s[^>]*rel=["\']canonical["\']/si', $html, $m ) ) {
            $canonical = trim( $m[1] );
        }

        // Extract <meta name="robots" content="...">
        $robots = null;
        if ( preg_match( '/<meta\s[^>]*name=["\']robots["\']\s[^>]*content=["\'](.*?)["\']/si', $html, $m ) ||
             preg_match( '/<meta\s[^>]*content=["\'](.*?)["\']\s[^>]*name=["\']robots["\']/si', $html, $m ) ) {
            $robots = trim( $m[1] );
        }

        return array(
            'wp_post_id'               => (int) $wp_post_id,
            'seo_title'                => $seo_title,
            'seo_description'          => $seo_description,
            'canonical'                => $canonical,
            'robots'                   => $robots,
            // Source inference — populated only when we can confirm auto-generation
            // from scraped values vs WordPress post data. Used by upsert_wp_posts
            // to upgrade 'none' sources to 'template' for sites without a SEO plugin.
            // Optional: an inference that throws (get_post, get_bloginfo filters)
            // is sent null, "not inferred", and the scraped values still go.
            'seo_title_source_inferred' => $this->guard_scrape_inference(function () use ($wp_post_id, $seo_title) {
                return $this->infer_seo_title_source($wp_post_id, $seo_title);
            }),
            'seo_desc_source_inferred'  => $this->guard_scrape_inference(function () use ($wp_post_id, $seo_description) {
                return $this->infer_seo_desc_source($wp_post_id, $seo_description);
            }),
        );
    }

    /**
     * scrape_post_seo(), for callers that must not stop on one page: its
     * permalink and HTTP reads run filters any plugin can hook. A throw is a
     * page that could not be read, null, as when the fetch fails; logged.
     *
     * @param int $wp_post_id WordPress post ID.
     * @return array|null
     */
    private function scrape_post_seo_guarded( $wp_post_id )
    {
        try {
            return $this->scrape_post_seo( $wp_post_id );
        } catch ( \Throwable $e ) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log( sprintf( 'wp2ai: published page of post %d not read — %s: %s in %s:%d. Handled as a page that could not be fetched.', (int) $wp_post_id, get_class( $e ), $e->getMessage(), $e->getFile(), $e->getLine() ) );
            return null;
        }
    }

    /**
     * Runs one source inference of scrape_post_seo(): null when it throws.
     *
     * @param callable $infer Returns the inferred source or null.
     * @return string|null
     */
    private function guard_scrape_inference( callable $infer )
    {
        try {
            return $infer();
        } catch ( \Throwable $e ) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log( sprintf( 'wp2ai: SEO source inference failed — %s: %s in %s:%d. Sent as not inferred.', get_class( $e ), $e->getMessage(), $e->getFile(), $e->getLine() ) );
            return null;
        }
    }

    /**
     * Infers whether the scraped SEO title was auto-generated from the post title.
     *
     * Returns 'template' when the scraped title starts with the WP post title and
     * also contains the site name — which is the standard WordPress/SEO plugin pattern
     * (e.g. "My Post Title | webNdev"). Returns null otherwise to leave the existing
     * source value untouched.
     *
     * Only intended to upgrade 'none' sources on sites without a SEO plugin.
     * The EF guards against overwriting 'custom' or 'template' already set at sync time.
     *
     * @param int         $wp_post_id WordPress post ID.
     * @param string|null $seo_title  Scraped SEO title.
     * @return string|null 'template' or null.
     */
    private function infer_seo_title_source($wp_post_id, $seo_title)
    {
        if (empty($seo_title)) {
            return null;
        }
        $post = get_post((int) $wp_post_id);
        if (!$post || empty($post->post_title)) {
            return null;
        }
        $post_title = trim($post->post_title);
        $blogname   = trim(get_bloginfo('name'));
        $title_norm = trim($seo_title);
        // Pattern: scraped title starts with the post title AND contains the site name.
        // This covers all common separators ( | , - , » , — ) used by SEO plugins and WP core.
        if (stripos($title_norm, $post_title) === 0 && !empty($blogname) && stripos($title_norm, $blogname) !== false) {
            return 'template';
        }
        return null;
    }

    /**
     * Infers whether the scraped SEO description was auto-generated from the excerpt.
     *
     * Returns 'template' when the scraped description exactly matches the post excerpt
     * (after trimming). Returns null otherwise.
     *
     * @param int         $wp_post_id    WordPress post ID.
     * @param string|null $seo_description Scraped SEO description.
     * @return string|null 'template' or null.
     */
    private function infer_seo_desc_source($wp_post_id, $seo_description)
    {
        if (empty($seo_description)) {
            return null;
        }
        $post = get_post((int) $wp_post_id);
        if (!$post) {
            return null;
        }
        $excerpt = trim((string) $post->post_excerpt);
        if (empty($excerpt)) {
            return null;
        }
        if (trim($seo_description) === $excerpt) {
            return 'template';
        }
        return null;
    }

    /**
     * Processes up to 10 posts from the SEO scrape queue each cron cycle.
     *
     * Reads wp_post_ids from the 'wp2ai_seo_scrape_queue' WP option, scrapes
     * each post's live HTML to extract real SEO meta values, then sends them
     * to Supabase via upsert_wp_posts (seo_only mode) — one single request for
     * the whole batch, not one per post. Sets seo_scraped = true on success so
     * the post won't be re-queued until the next sync.
     *
     * The batch leaves the queue only once upsert_wp_posts has answered 2xx.
     * A failed request — transport error or any other status, e.g. 500
     * stored_rows_read_failed when the server cannot read what it stores —
     * keeps it at the front of the queue, logs why, and holds the queue back
     * (state in SEO_SCRAPE_RETRY_OPTION): 5 min, then doubling, at most 1 h
     * between attempts (api_retry_delay()). After
     * SEO_SCRAPE_MAX_ATTEMPTS failures in a row the batch is dropped, logged:
     * its posts stay seo_scraped = false on the server, so the next sync queues
     * them again. Posts whose page could not be fetched leave with their batch,
     * as before: that is not the server's refusal.
     *
     * Called automatically by poll_and_execute_events() on every cron tick.
     *
     * @return void
     */
    private function scrape_seo_batch()
    {
        // Its option reads and writes run option filters any plugin can hook:
        // a throw ends this tick's scrape, logged; the queue is read again on
        // the next tick, and the poll that called it has already run its events.
        try {
            $this->run_seo_scrape_batch();
        } catch ( \Throwable $e ) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log( sprintf( 'wp2ai: SEO scrape batch stopped — %s: %s in %s:%d. The queue is kept for the next cron tick.', get_class( $e ), $e->getMessage(), $e->getFile(), $e->getLine() ) );
        }
    }

    /**
     * The work of scrape_seo_batch(), which guards it.
     *
     * @return void
     */
    private function run_seo_scrape_batch()
    {
        $connector_id     = (string) WP2AI_Storage::get( 'connector_id' );
        $connector_secret = (string) WP2AI_Storage::get( 'connector_secret' );

        if ( empty( $connector_id ) || empty( $connector_secret ) ) {
            return;
        }

        // Read queue — stored as a flat array of wp_post_ids
        $queue = (array) get_option( 'wp2ai_seo_scrape_queue', array() );
        if ( empty( $queue ) ) {
            return;
        }

        // A previous batch failed: wait out its delay before trying again, so a
        // server that keeps refusing is not hit on every cron tick.
        $retry = (array) get_option( self::SEO_SCRAPE_RETRY_OPTION, array() );
        if ( ! empty( $retry['next_at'] ) && time() < (int) $retry['next_at'] ) {
            return;
        }

        // Take up to 10 posts from the front of the queue.
        // 10 × ~1.5s wp_remote_get = ~15s — safe on O2Switch (30s PHP timeout).
        $batch = array_map( 'intval', array_slice( $queue, 0, 10 ) );

        $seo_data = array();
        foreach ( $batch as $wp_post_id ) {
            $result = $this->scrape_post_seo_guarded( (int) $wp_post_id );
            if ( $result !== null ) {
                $seo_data[] = $result;
            }
        }

        if ( empty( $seo_data ) ) {
            // Nothing could be read from these pages: nothing to send, nothing
            // the server could refuse.
            $this->remove_from_seo_scrape_queue( $batch );
            delete_option( self::SEO_SCRAPE_RETRY_OPTION );
            return;
        }

        // Send scraped SEO data to Supabase (seo_only mode). Blocking: the batch
        // only leaves the queue on the server's confirmation. An HTTP API filter
        // that throws is a transport failure: the batch is kept and retried.
        try {
            $response = wp_remote_post(
                trailingslashit( WP2AI_API_BASE_URL ) . 'upsert_wp_posts',
                array(
                    'timeout'  => 15,
                    'blocking' => true,
                    'headers'  => array( 'Content-Type' => 'application/json' ),
                    'body'     => wp_json_encode( array(
                        'connector_id'          => $connector_id,
                        'connector_secret_hash' => hash( 'sha256', $connector_secret ),
                        'seo_only'              => true,
                        'seo_data'              => $seo_data,
                    ) ),
                )
            );
        } catch ( \Throwable $e ) {
            $response = new WP_Error( 'http_request_failed', sprintf( 'The HTTP request to upsert_wp_posts threw %s: %s', get_class( $e ), $e->getMessage() ) );
        }

        $failure = $this->api_response_failure( $response );
        if ( null === $failure ) {
            $this->remove_from_seo_scrape_queue( $batch );
            delete_option( self::SEO_SCRAPE_RETRY_OPTION );
            return;
        }

        $attempts = ( isset( $retry['attempts'] ) ? (int) $retry['attempts'] : 0 ) + 1;
        if ( $attempts >= self::SEO_SCRAPE_MAX_ATTEMPTS ) {
            $this->remove_from_seo_scrape_queue( $batch );
            delete_option( self::SEO_SCRAPE_RETRY_OPTION );
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log( sprintf(
                'wp2ai: SEO scrape batch (post IDs %s) refused by upsert_wp_posts %d times in a row, last: %s. Dropped from the local queue; the posts stay unscraped on the server and the next sync queues them again.',
                implode( ', ', $batch ),
                $attempts,
                $this->describe_api_failure( $failure )
            ) );
            return;
        }

        $delay = $this->api_retry_delay( $attempts );
        update_option( self::SEO_SCRAPE_RETRY_OPTION, array(
            'attempts'   => $attempts,
            'next_at'    => time() + $delay,
            'last_error' => $this->describe_api_failure( $failure ),
        ), false );
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
        error_log( sprintf(
            'wp2ai: SEO scrape batch (post IDs %s) refused by upsert_wp_posts — %s. Kept in the queue, attempt %d of %d, next try in %ds.',
            implode( ', ', $batch ),
            $this->describe_api_failure( $failure ),
            $attempts,
            self::SEO_SCRAPE_MAX_ATTEMPTS,
            $delay
        ) );
    }

    /**
     * Removes post IDs from the SEO scrape queue, re-reading it first so that IDs
     * queued meanwhile — by a sync that ran during the scrape — are kept.
     *
     * @param int[] $wp_post_ids Post IDs to remove.
     * @return void
     */
    private function remove_from_seo_scrape_queue( array $wp_post_ids )
    {
        $queue = array_map( 'intval', (array) get_option( 'wp2ai_seo_scrape_queue', array() ) );
        update_option( 'wp2ai_seo_scrape_queue', array_values( array_diff( $queue, array_map( 'intval', $wp_post_ids ) ) ), false );
    }

    /**
     * Returns why a response of the wp2ai API is a failure, or null for a 2xx.
     *
     * Every non-2xx status is a failure — 401 and 403 included. None of them is
     * ever read as lost or revoked credentials: the connection is only dropped
     * by an administrator (WP2AI_Admin::handle_disconnect()) or by the service
     * itself through the authenticated revoke-connection route
     * (handle_revoke_connection()). 'transient' marks what is worth retrying
     * soon: a transport error, 429, and 5xx — 503 included, which the Edge
     * Functions answer when their database is down while authenticating.
     *
     * @param array|WP_Error $response Return of wp_remote_post().
     * @return array{status:int, code:string, message:string, transient:bool}|null
     */
    private function api_response_failure( $response )
    {
        if ( is_wp_error( $response ) ) {
            return array(
                'status'    => 0,
                'code'      => (string) $response->get_error_code(),
                'message'   => (string) $response->get_error_message(),
                'transient' => true,
            );
        }

        $status = (int) wp_remote_retrieve_response_code( $response );
        if ( $status >= 200 && $status < 300 ) {
            return null;
        }

        $body    = json_decode( (string) wp_remote_retrieve_body( $response ), true );
        $code    = '';
        $message = '';
        if ( is_array( $body ) && isset( $body['error'] ) ) {
            if ( is_array( $body['error'] ) ) {
                $code    = isset( $body['error']['code'] ) ? (string) $body['error']['code'] : '';
                $message = isset( $body['error']['message'] ) ? (string) $body['error']['message'] : '';
            } elseif ( is_string( $body['error'] ) ) {
                $message = $body['error'];
            }
        }

        return array(
            'status'    => $status,
            'code'      => $code,
            'message'   => $message,
            'transient' => 429 === $status || $status >= 500,
        );
    }

    /**
     * One line for the PHP error log out of api_response_failure().
     *
     * @param array $failure Return of api_response_failure().
     * @return string E.g. "HTTP 500 stored_rows_read_failed: …" or "transport error http_request_failed: …".
     */
    private function describe_api_failure( array $failure )
    {
        $head = $failure['status'] > 0 ? 'HTTP ' . $failure['status'] : 'transport error';
        $code = '' !== $failure['code'] ? ' ' . $failure['code'] : '';
        $msg  = '' !== $failure['message'] ? ': ' . substr( $failure['message'], 0, 300 ) : '';
        return $head . $code . $msg;
    }

    /**
     * Delay before the next attempt after $attempts failures in a row: 5 min,
     * doubling, capped at 1 h — well above the 5-min cron, so a refusing server
     * is never hit in a loop.
     *
     * @param int $attempts Failures so far, 1 or more.
     * @return int Seconds.
     */
    private function api_retry_delay( $attempts )
    {
        return (int) min( self::API_RETRY_MAX_DELAY, self::API_RETRY_BASE_DELAY * pow( 2, max( 0, (int) $attempts - 1 ) ) );
    }

    /**
     * Adds a list of WordPress post IDs to the SEO scrape queue.
     *
     * Merges new IDs with any already queued, deduplicates, and persists.
     * The queue is consumed by scrape_seo_batch() — 10 posts per cron cycle.
     *
     * @param int[] $wp_post_ids  Array of WordPress post IDs to enqueue.
     * @return void
     */
    private function enqueue_seo_scrape( array $wp_post_ids )
    {
        if ( empty( $wp_post_ids ) ) {
            return;
        }
        $existing = (array) get_option( 'wp2ai_seo_scrape_queue', array() );
        $merged   = array_values( array_unique( array_merge( $existing, $wp_post_ids ) ) );
        update_option( 'wp2ai_seo_scrape_queue', $merged, false );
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
            $pending   = (array) get_option(self::EVENT_REPORTS_OPTION, array());
            $pending[] = array_merge($report, array('attempts' => 1));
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

    // ─── Helpers ─────────────────────────────────────────────────────────────

    /**
     * Returns a standardized error REST response.
     *
     * @param string $code    Error code.
     * @param string $message Human-readable message.
     * @param int    $status  HTTP status code.
     * @param array  $extra   Extra keys merged into the 'error' object, for codes
     *                        that carry machine-readable detail alongside the
     *                        message. Never overrides 'code' or 'message'.
     *
     * @return WP_REST_Response
     */
    private function error_response($code, $message, $status = 400, array $extra = array())
    {
        return new WP_REST_Response(array(
            'success' => false,
            'error'   => array_merge(array(
                'code'    => $code,
                'message' => $message,
            ), array_diff_key($extra, array('code' => 1, 'message' => 1))),
        ), $status);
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
        $allowed_types = array('post', 'page');
        if (! in_array($post->post_type, $allowed_types, true) || $post->post_status === 'inherit') {
            return new WP_Error(
                'unsupported_post_type',
                "Post {$wp_post_id} has type '{$post->post_type}' and status '{$post->post_status}' — only posts and pages are indexable."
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
            $list[] = array('wp_post_id' => (int) $id, 'error' => (string) $cause);
        }
        return $list;
    }

    /**
     * The report of a full sync that left posts out: the event is closed as
     * an error, since mark_event_done knows only done and error, with a
     * message that says it is partial and names each post and its cause.
     * Fits the 4000 characters mark_event_done keeps.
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
     * Most SEO read warnings sent with one upsert_wp_posts request.
     *
     * The server stores at most this many per request and counts the rest as
     * dropped; sending more would only be dropped there.
     */
    const SEO_READ_WARNINGS_MAX = 20;

    /**
     * Option holding the retry state of the SEO scrape queue's front batch:
     * attempts, next_at (Unix time), last_error. See scrape_seo_batch().
     */
    const SEO_SCRAPE_RETRY_OPTION = 'wp2ai_seo_scrape_retry';

    /**
     * Failed attempts in a row after which a scrape batch is dropped.
     */
    const SEO_SCRAPE_MAX_ATTEMPTS = 5;

    /**
     * Option holding the posts whose save_post push was refused, for
     * retry_failed_post_pushes(): ids (post ID => failed attempts), next_at.
     */
    const POST_PUSH_RETRY_OPTION = 'wp2ai_post_push_retry';

    /**
     * Option holding the event outcomes mark_event_done refused, for
     * flush_event_reports(): a list of event_id, status, error_message, attempts.
     */
    const EVENT_REPORTS_OPTION = 'wp2ai_pending_event_reports';

    /**
     * Option holding the post changes not yet confirmed by notify_post_change:
     * items ("post_id:event_type" => post_id, event_type, attempts) and next_at.
     */
    const POST_CHANGE_QUEUE_OPTION = 'wp2ai_post_change_queue';

    /**
     * First delay, and cap, in seconds, between retries of a request the wp2ai
     * API refused. See api_retry_delay().
     */
    const API_RETRY_BASE_DELAY = 300;
    const API_RETRY_MAX_DELAY  = 3600;

    /**
     * SEO read failures of the request being built, keyed by failure identity.
     *
     * Reset for every upsert_wp_posts request by push_posts() and filled by
     * record_seo_read_failure(). Each entry is already in the shape of one
     * seo_read_warnings item.
     *
     * @var array<string, array>
     */
    private $seo_read_warnings = array();

    /**
     * Posts the last push_posts() call left out because their content could
     * not be read (see there): wp_post_id => cause, cleaned like a
     * seo_read_warnings message (describe_unsent_post()). Callers report them
     * to wp2ai: trigger-sync in its answer, and from it the sync_post and full
     * sync events.
     *
     * @var array<int, string>
     */
    private $unsent_posts = array();

    /**
     * Whether a read of the seo_settings being built threw (the value was sent
     * null with a warning). Reset by get_seo_settings(); read by
     * get_seo_template_hash(), which then sends no hash.
     *
     * @var bool
     */
    private $seo_settings_read_failed = false;

    /**
     * What resolve_post_seo() gave for each post pushed by push_posts() in this
     * PHP request, keyed by post ID: the values and sources actually sent.
     *
     * handle_sync_and_scrape() reuses it for a draft instead of reading the SEO
     * plugin a second time, so its seo_only push can only ever restate what the
     * sync just stored.
     *
     * @var array<int, array>
     */
    private $resolved_seo = array();

    /**
     * Returns the SEO plugin whose title and description the site renders, or
     * null when none of the four supported ones is active.
     *
     * Same checks, in the same order, as get_seo_settings(): the plugin read by
     * push_posts() is always the one reported in seo_settings.
     *
     * @return string|null 'rankmath' | 'yoast' | 'seopress' | 'aioseo' | null.
     */
    private function detect_active_seo_plugin()
    {
        if (class_exists('RankMath')) {
            return 'rankmath';
        }
        if (defined('WPSEO_VERSION')) {
            return 'yoast';
        }
        if (function_exists('seopress_init')) {
            return 'seopress';
        }
        if (defined('AIOSEO_VERSION')) {
            return 'aioseo';
        }
        return null;
    }

    /**
     * SEO plugins that render a page's <title> and meta description but whose
     * values this plugin cannot read, each recognised by a constant its main
     * file defines unconditionally at load time — checked in the plugin
     * sources on plugins.svn.wordpress.org (trunk, 2026-09-29):
     *
     *   The SEO Framework 5.1.4  autodescription.php:56    THE_SEO_FRAMEWORK_VERSION
     *   Slim SEO 4.11.0          slim-seo.php:35           SLIM_SEO_VER
     *   SmartCrawl 3.16.4        wpmu-dev-seo.php:176      SMARTCRAWL_PLUGIN_BASENAME
     *   Squirrly SEO 14.2.6      squirrly.php:23           SQ_VERSION
     *   WP Meta SEO 4.5.18       wp-meta-seo.php:199       WPMSEO_VERSION
     *
     * 'marker' is the constant tested, 'version' the one holding the version
     * (null when the plugin defines none). A site without any of them is never
     * reported: nothing here is inferred from hooks, options or leftover meta.
     */
    const UNMANAGED_SEO_PLUGINS = array(
        'the-seo-framework' => array('marker' => 'THE_SEO_FRAMEWORK_VERSION', 'version' => 'THE_SEO_FRAMEWORK_VERSION'),
        'slim-seo'          => array('marker' => 'SLIM_SEO_VER', 'version' => 'SLIM_SEO_VER'),
        'smartcrawl'        => array('marker' => 'SMARTCRAWL_PLUGIN_BASENAME', 'version' => null),
        'squirrly-seo'      => array('marker' => 'SQ_VERSION', 'version' => 'SQ_VERSION'),
        'wp-meta-seo'       => array('marker' => 'WPMSEO_VERSION', 'version' => 'WPMSEO_VERSION'),
    );

    /**
     * Returns the slug of an active SEO plugin that is not one of the four
     * supported, or null. See UNMANAGED_SEO_PLUGINS for the criteria.
     *
     * @return string|null
     */
    private function detect_unmanaged_seo_plugin()
    {
        foreach (self::UNMANAGED_SEO_PLUGINS as $slug => $markers) {
            if (defined($markers['marker'])) {
                return $slug;
            }
        }
        return null;
    }

    /**
     * Records that the title and description of a post are rendered by an
     * unsupported SEO plugin: one warning with field null (both fields), and a
     * line in the PHP error log.
     *
     * The exception is always built here, so its message, file and line are the
     * same for every post and for the site settings: record_seo_read_failure()
     * merges them into one warning whose occurrences counts the posts.
     *
     * @param string  $slug Value returned by detect_unmanaged_seo_plugin().
     * @param WP_Post $post Post being serialised.
     * @return void
     */
    private function record_unmanaged_seo_plugin($slug, $post)
    {
        $e = new \RuntimeException(sprintf(
            'The active SEO plugin (%s) is not supported: the title and meta description it renders cannot be read.',
            $slug
        ));
        $this->record_seo_read_failure($slug, null, $post, $e, 'title and description');
    }

    /**
     * The document title WordPress itself renders for a post when no SEO plugin
     * is active — the logic of wp_get_document_title() for a singular page
     * (wp-includes/general-template.php): the post title (single_post_title
     * filter) and the site name, or the site name and tagline for the static
     * front page; the document_title_separator, document_title_parts and
     * document_title filters; wptexturize, which turns ' - ' into an en dash.
     * Returned as plain text, entities decoded.
     *
     * Not applied: pre_get_document_title. It short-circuits all of the above,
     * and whoever hooks it (an SEO plugin, a theme) answers for the current
     * request, which is not this post's page here.
     *
     * @param WP_Post $post Post being serialised.
     * @return string
     */
    private function wp_core_document_title($post)
    {
        $is_front_page = 'page' === get_option('show_on_front') && (int) get_option('page_on_front') === (int) $post->ID;

        if ($is_front_page) {
            $parts = array(
                'title'   => get_bloginfo('name', 'display'),
                'tagline' => get_bloginfo('description', 'display'),
            );
        } else {
            $parts = array(
                'title' => apply_filters('single_post_title', (string) $post->post_title, $post),
                'site'  => get_bloginfo('name', 'display'),
            );
        }

        $sep   = apply_filters('document_title_separator', '-');
        $parts = apply_filters('document_title_parts', $parts);
        $title = implode(" $sep ", array_filter((array) $parts));
        $title = apply_filters('document_title', $title);
        $title = wptexturize($title);

        return trim(html_entity_decode(wp_strip_all_tags($title), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * The separator of wp_core_document_title(), as displayed: the
     * document_title_separator filter, then wptexturize on the spaced separator.
     *
     * @return string E.g. ' – ' for the default '-'.
     */
    private function wp_core_title_separator()
    {
        $sep = ' ' . apply_filters('document_title_separator', '-') . ' ';
        return html_entity_decode(wptexturize($sep), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Returns the running version of an SEO plugin, from the constant each one
     * defines at load time, or null when it is not available.
     *
     * @param string $plugin Value returned by detect_active_seo_plugin().
     * @return string|null
     */
    private function get_seo_plugin_version($plugin)
    {
        $constants = array(
            'rankmath' => 'RANK_MATH_VERSION',
            'yoast'    => 'WPSEO_VERSION',
            'seopress' => 'SEOPRESS_VERSION',
            'aioseo'   => 'AIOSEO_VERSION',
        );
        foreach (self::UNMANAGED_SEO_PLUGINS as $slug => $markers) {
            if (null !== $markers['version']) {
                $constants[$slug] = $markers['version'];
            }
        }
        if (!isset($constants[$plugin]) || !defined($constants[$plugin])) {
            return null;
        }
        $version = constant($constants[$plugin]);
        return is_scalar($version) && (string) $version !== '' ? substr((string) $version, 0, 32) : null;
    }

    /**
     * Resolves the SEO title and meta description of a post, as rendered in the
     * page of that post, with the source of each.
     *
     * With a supported SEO plugin active, each field is read from that plugin on
     * its own (see read_seo_field()):
     *   'custom'      — the plugin holds a value written for this post;
     *   'template'    — the plugin renders the value from its site template or
     *                   its own automatic fallback (e.g. the excerpt);
     *   'none'        — the plugin renders nothing for this field; value null;
     *   'unavailable' — the plugin could not be read; value null, never a guess.
     *
     * With an SEO plugin active that is not one of the four supported (see
     * detect_unmanaged_seo_plugin()), that plugin renders the page's title and
     * description and neither can be read: both are 'unavailable' with a null
     * value, and one warning with field null is recorded.
     *
     * Without any SEO plugin, WordPress renders its own document title
     * (wp_core_document_title()), so that generic title is the real one here,
     * and only here. WordPress renders no meta description at all, so the
     * description is null. Both sources are then 'none'. If a theme does print
     * a meta description, the seo_only scrape of the published page records it.
     *
     * @param WP_Post $post Post being serialised.
     * @return array{seo_title:?string, seo_description:?string, seo_title_source:string, seo_desc_source:string}
     */
    private function resolve_post_seo($post)
    {
        $plugin = $this->detect_active_seo_plugin();

        if (null === $plugin) {
            $unmanaged = $this->detect_unmanaged_seo_plugin();
            if (null !== $unmanaged) {
                $this->record_unmanaged_seo_plugin($unmanaged, $post);
                return array(
                    'seo_title'        => null,
                    'seo_description'  => null,
                    'seo_title_source' => 'unavailable',
                    'seo_desc_source'  => 'unavailable',
                );
            }

            // WordPress' own title runs get_bloginfo( 'display' ) and the title
            // filters, which any plugin or theme can hook: a filter that throws
            // makes the title unavailable, as with an SEO plugin, never the sync.
            try {
                $core_title   = $this->wp_core_document_title($post);
                $title_source = 'none';
            } catch (\Throwable $e) {
                $this->record_seo_read_failure('none', 'seo_title', $post, $e);
                $core_title   = null;
                $title_source = 'unavailable';
            }

            return array(
                'seo_title'        => $core_title,
                'seo_description'  => null,
                'seo_title_source' => $title_source,
                'seo_desc_source'  => 'none',
            );
        }

        $title = $this->read_seo_field($plugin, 'seo_title', $post);
        $desc  = $this->read_seo_field($plugin, 'seo_description', $post);

        return array(
            'seo_title'        => $title['value'],
            'seo_description'  => $desc['value'],
            'seo_title_source' => $title['source'],
            'seo_desc_source'  => $desc['source'],
        );
    }

    /**
     * Reads one SEO field of a post from the active SEO plugin, so that a failure
     * can never take the sync — or the other field — down with it.
     *
     * These APIs are not ours: a method renamed or removed in an update, or a
     * plugin that is not fully booted in a REST/loopback context, throws an
     * \Error — which a catch on \Exception does not see, and which as a fatal
     * ended the whole batch before a single post was sent (AIOSEO,
     * Meta\Title::get() on 2026-09-19). Catching \Throwable here turns any such
     * failure into 'unavailable' for this field only: the value is sent as null,
     * never replaced by a guess, and the failure is recorded as a warning for
     * wp2ai and in the PHP error log (record_seo_read_failure()).
     *
     * A reader returning anything but a string is a failure too: it means the
     * plugin API no longer behaves as the one this code was written against.
     *
     * @param string  $plugin Value returned by detect_active_seo_plugin().
     * @param string  $field  'seo_title' | 'seo_description'.
     * @param WP_Post $post   Post being serialised.
     * @return array{value:?string, source:string}
     */
    private function read_seo_field($plugin, $field, $post)
    {
        try {
            switch ($plugin) {
                case 'rankmath':
                    $read = $this->read_rankmath_seo_field($field, $post);
                    break;
                case 'yoast':
                    $read = $this->read_yoast_seo_field($field, $post);
                    break;
                case 'seopress':
                    $read = $this->read_seopress_seo_field($field, $post);
                    break;
                case 'aioseo':
                    $read = $this->read_aioseo_seo_field($field, $post);
                    break;
                default:
                    throw new \UnexpectedValueException('No SEO field reader for this plugin.');
            }

            if (!is_string($read['value'])) {
                throw new \UnexpectedValueException(sprintf(
                    'The %s API returned %s instead of a string.',
                    'seo_title' === $field ? 'title' : 'description',
                    gettype($read['value'])
                ));
            }

            // Same decoding as scrape_post_seo(), so both passes compare equal.
            $value = trim(html_entity_decode($read['value'], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($value === '') {
                return array('value' => null, 'source' => 'none');
            }
            return array('value' => $value, 'source' => $read['custom'] ? 'custom' : 'template');
        } catch (\Throwable $e) {
            $this->record_seo_read_failure($plugin, $field, $post, $e);
            return array('value' => null, 'source' => 'unavailable');
        }
    }

    /**
     * Yoast SEO: the value its front end renders for the post, through its public
     * Meta surface — the same indexable and presentation the <title> and meta
     * description presenters output (reference: Yoast SEO 28.6).
     *
     *   YoastSEO()->meta->for_post()        src/surfaces/meta-surface.php:196
     *   Meta::__get() → presenter->get()    src/surfaces/values/meta.php:163
     *   title: Title_Presenter::get()       src/presenters/title-presenter.php:38
     *   description: Meta_Description_Presenter::get()
     *                                       src/presenters/meta-description-presenter.php:50
     *
     * Storage: the post's own value is the indexable's title / description column
     * (wp_yoast_indexable, built from _yoast_wpseo_title / _yoast_wpseo_metadesc);
     * without it the presentation falls back to the title-{post_type} /
     * metadesc-{post_type} templates of the wpseo_titles option
     * (src/presentations/indexable-post-type-presentation.php:147 and :168).
     * A post value is 'custom', a template 'template'.
     *
     * @param string  $field 'seo_title' | 'seo_description'.
     * @param WP_Post $post  Post being serialised.
     * @return array{value:mixed, custom:bool}
     */
    private function read_yoast_seo_field($field, $post)
    {
        $meta = YoastSEO()->meta->for_post($post->ID);
        if (!is_object($meta)) {
            throw new \UnexpectedValueException('YoastSEO()->meta->for_post() returned no indexable for this post.');
        }

        if ('seo_title' === $field) {
            // Title_Presenter::get() goes through wp_get_document_title(), which
            // falls back to the title of the current request when the Yoast title
            // is empty. An empty raw title is therefore answered here: it would
            // otherwise come back as some other page's title.
            if (trim((string) $meta->presentation->title) === '') {
                return array('value' => '', 'custom' => false);
            }
            try {
                $value = $meta->title;
            } finally {
                $this->remove_leaked_yoast_title_filter();
            }
            return array(
                'value'  => $value,
                'custom' => trim((string) $meta->indexable->title) !== '',
            );
        }

        return array(
            'value'  => $meta->meta_description,
            'custom' => trim((string) $meta->indexable->description) !== '',
        );
    }

    /**
     * Removes a Yoast Title_Presenter left hooked on pre_get_document_title.
     *
     * Title_Presenter::get() adds [$presenter, 'get_title'] to that filter,
     * calls wp_get_document_title() and removes it afterwards, with nothing in
     * between to guarantee the removal (src/presenters/title-presenter.php:40-42).
     * When the read throws — a wpseo_title callback of another plugin, say —
     * the presenter of that post stays hooked, and every later title of the
     * batch goes through it: it fails again, or comes back as that post's
     * title. Only Title_Presenter callbacks are touched, at Yoast's priority.
     *
     * @return void
     */
    private function remove_leaked_yoast_title_filter()
    {
        global $wp_filter;
        if (!isset($wp_filter['pre_get_document_title']->callbacks[15]) || !class_exists('Yoast\WP\SEO\Presenters\Title_Presenter', false)) {
            return;
        }
        foreach ($wp_filter['pre_get_document_title']->callbacks[15] as $callback) {
            $function = isset($callback['function']) ? $callback['function'] : null;
            if (is_array($function) && $function[0] instanceof \Yoast\WP\SEO\Presenters\Title_Presenter && 'get_title' === $function[1]) {
                remove_filter('pre_get_document_title', $function, 15);
            }
        }
    }

    /**
     * Throws when Rank Math is installed but not set up, in terms a site owner
     * can act on.
     *
     * Rank Math 1.0.279 stops loading right after its registration check when
     * the registration is invalid (rank-math.php:299-302): no replacement
     * variables, no front end, nothing in the page's head. Invalid means
     * (includes/helpers/class-conditional.php:97-108): neither the
     * RANK_MATH_REGISTRATION_SKIP constant nor the rank_math_registration_skip
     * option — which "Skip" in its setup wizard sets
     * (includes/admin/class-registration.php:279-287) — and no connected Rank
     * Math account (is_site_connected(), class-conditional.php:86-90).
     *
     * The read of that post stays 'unavailable', as before: only the message of
     * the warning changes, from a bare "setup() on null" to the cause. Built in
     * one place so every read reports it with the same message, file and line,
     * and record_seo_read_failure() merges them.
     *
     * @return void
     * @throws \RuntimeException When Rank Math's registration is invalid.
     */
    private function assert_rankmath_set_up()
    {
        if (\RankMath\Helper::is_invalid_registration()) {
            throw new \RuntimeException('Rank Math is installed but not set up: its setup wizard was neither completed with a Rank Math account nor skipped, so Rank Math outputs no SEO title or meta description on the site.');
        }
    }

    /**
     * Rank Math: the value of its Singular paper — the class its front end uses
     * for a post — with the post context set up the way Rank Math's own
     * Singular::get_seo_meta() does it, then the frontend/title and
     * frontend/description filters and clean-up of Paper::get_title() /
     * get_description() (reference: Rank Math 1.0.279).
     *
     *   context set-up          includes/frontend/paper/class-singular.php:139-143
     *   Singular::title()       includes/frontend/paper/class-singular.php:38
     *   Singular::description() includes/frontend/paper/class-singular.php:47
     *   Paper::get_title()      includes/frontend/paper/class-paper.php:146
     *   Paper::get_description() includes/frontend/paper/class-paper.php:183
     *
     * Storage: the post's own value is the rank_math_title / rank_math_description
     * post meta, read through RankMath\Post::get_meta() — the exact test
     * Singular uses before any fallback (class-singular.php:199 and :228). Without
     * it: the pt_{post_type}_title template of rank-math-options-titles, and for
     * the description the excerpt, then the pt_{post_type}_description template
     * (class-singular.php:205 and :234-241). A post value is 'custom', anything
     * else 'template'.
     *
     * @param string  $field 'seo_title' | 'seo_description'.
     * @param WP_Post $post  Post being serialised.
     * @return array{value:mixed, custom:bool}
     */
    private function read_rankmath_seo_field($field, $post)
    {
        $previous_post   = isset($GLOBALS['post']) ? $GLOBALS['post'] : null;
        $GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored below, as Rank Math's get_seo_meta() does.
        setup_postdata($post);

        try {
            $this->assert_rankmath_set_up();
            rank_math()->variables->setup();

            $paper = new \RankMath\Paper\Singular();
            $paper->set_object($post);

            if ('seo_title' === $field) {
                $custom = \RankMath\Post::get_meta('title', $post->ID) !== '';
                $value  = apply_filters('rank_math/frontend/title', $paper->title());
                if (is_string($value) && $value !== '') {
                    $value = (string) preg_replace('[\s\s+]', ' ', $value);
                    if (\RankMath\Helper::get_settings('titles.capitalize_titles')) {
                        $value = \RankMath\Helpers\Str::mb_ucwords($value);
                    }
                    $value = wp_strip_all_tags(stripslashes($value), true);
                }
                return array('value' => $value, 'custom' => $custom);
            }

            $custom = \RankMath\Post::get_meta('description', $post->ID) !== '';
            $value  = apply_filters('rank_math/frontend/description', trim((string) $paper->description()));
            if (is_string($value) && $value !== '') {
                $value = wp_strip_all_tags(stripslashes($value), true);
            }
            return array('value' => $value, 'custom' => $custom);
        } finally {
            wp_reset_postdata();
            $GLOBALS['post'] = $previous_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
        }
    }

    /**
     * SEOPress: the value of its Metas services, as its own REST API resolves a
     * post (src/Actions/Api/GetPost.php:79-82), with the post context built by
     * ContextPage::buildContextWithCurrentId() (src/Services/Context/ContextPage.php:183)
     * — reference: SEOPress 10.2.
     *
     * TitleMeta::getTitleForPost() and DescriptionMeta::getDescriptionForPost()
     * (src/Services/Metas/Title/TitleMeta.php:48, src/Services/Metas/Description/DescriptionMeta.php:66)
     * are walked here step by step — same specification services, same order,
     * same filters — for one reason: they take the post from the
     * seopress_dyn_variables_fn filter first, whose result is memoized for the
     * whole request from the global $post (seopress.php:316). In a loop over a
     * batch that would hand every post the values of the first one. The post
     * here always comes from the context built for this post.
     *
     * The global $post is set to the post for the duration of the read, as on
     * its own page: some SEOPress tags read it rather than their context —
     * %%post_excerpt%% calls get_the_excerpt() without a post
     * (src/Tags/PostExcerpt.php:44) and would otherwise skip the excerpt.
     *
     * Storage: the post's own value is the _seopress_titles_title /
     * _seopress_titles_desc post meta; without it the seopress_titles_single_titles
     * template of the post type (TitleOption::getTitleFromSingle() /
     * getSingleCptDesc()), else SEOPress' built-in default
     * (MetasDefaultValues), with %%tags%% replaced by TagsToString. A post value
     * is 'custom', anything else 'template'.
     *
     * @param string  $field 'seo_title' | 'seo_description'.
     * @param WP_Post $post  Post being serialised.
     * @return array{value:mixed, custom:bool}
     */
    private function read_seopress_seo_field($field, $post)
    {
        $previous_post   = isset($GLOBALS['post']) ? $GLOBALS['post'] : null;
        $GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored below.
        setup_postdata($post);

        try {
            return $this->read_seopress_seo_field_in_context($field, $post);
        } finally {
            wp_reset_postdata();
            $GLOBALS['post'] = $previous_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
        }
    }

    /**
     * Body of read_seopress_seo_field(), run with the global $post set.
     *
     * @param string  $field 'seo_title' | 'seo_description'.
     * @param WP_Post $post  Post being serialised.
     * @return array{value:mixed, custom:bool}
     */
    private function read_seopress_seo_field_in_context($field, $post)
    {
        $context = seopress_get_service('ContextPage')->buildContextWithCurrentId($post->ID)->getContext();
        if (!isset($context['post']) || !is_object($context['post'])) {
            throw new \UnexpectedValueException('SEOPress ContextPage built no post context for this post.');
        }

        // SEOPress renders nothing for this field: the page shows WordPress' own
        // document title, and no meta description.
        if ($this->seopress_renders_nothing($field, $post, $context)) {
            return array(
                'value'  => 'seo_title' === $field ? $this->wp_core_document_title($post) : '',
                'custom' => false,
            );
        }

        if ('seo_title' === $field) {
            // Order of TitleMeta::createDefaultSpecifications() (TitleMeta.php:28-38).
            $specifications = array(
                'HomepageSpecification',
                'StaticHomepageSpecification',
                'SingularSpecification',
                'PostTypeArchiveSpecification',
                'TaxonomySpecification',
                'AuthorSpecification',
                'SearchSpecification',
                'NotFound404Specification',
                'DefaultTitleSpecification',
            );
            $param_key  = 'title';
            $meta_value = (string) get_post_meta($post->ID, '_seopress_titles_title', true);
        } else {
            // Order of DescriptionMeta::createDefaultSpecifications() (DescriptionMeta.php:39-54).
            $specifications = array(
                'StaticHomepageDescriptionSpecification',
                'HomepageDescriptionSpecification',
                'BlogPageDescriptionSpecification',
                'LatestPostsDescriptionSpecification',
                'BuddyPressDescriptionSpecification',
                'SingularDescriptionSpecification',
                'PostTypeArchiveDescriptionSpecification',
                'TaxonomyDescriptionSpecification',
                'AuthorDescriptionSpecification',
                'DateDescriptionSpecification',
                'SearchDescriptionSpecification',
                'NotFound404DescriptionSpecification',
                'DefaultDescriptionSpecification',
            );
            $param_key  = 'description';
            $meta_value = (string) get_post_meta($post->ID, '_seopress_titles_desc', true);
        }

        $value = $meta_value;
        foreach ($specifications as $service_name) {
            $specification = seopress_get_service($service_name);
            $params        = array('post' => $context['post'], $param_key => $value, 'context' => $context);
            if ($specification->isSatisfyBy($params)) {
                $value = $specification->getValue($params);
                break;
            }
        }

        if ('seo_title' === $field) {
            // TitleMeta.php:78-80, then the final replace of TitleMeta::getValue() (:151).
            if (has_filter('seopress_titles_title')) {
                $value = apply_filters('seopress_titles_title', $value, $context);
            }
            $value = seopress_get_service('TagsToString')->replace($value, $context);
        } elseif (has_filter('seopress_titles_desc')) {
            // DescriptionMeta.php:143-145.
            $value = apply_filters('seopress_titles_desc', $value, $context);
        }

        return array('value' => $value, 'custom' => trim($meta_value) !== '');
    }

    /**
     * Whether SEOPress outputs nothing for a field of this post, so that the page
     * shows WordPress' document title, or no meta description (SEOPress 10.2).
     *
     * - The Titles & Metas module is off: SEOPress does not load its title and
     *   description output at all (inc/functions/options.php:25).
     * - The default front-end renderers — seopress_titles_the_title() and
     *   seopress_titles_the_description_content(), used while the
     *   seopress_old_pre_get_document_title / seopress_old_wp_head_description
     *   filters are true (inc/functions/options-titles-metas.php:420, :776) —
     *   return '' when the post has no value of its own and:
     *     either field the post is the static posts page: not singular, so
     *                  only its own value is used (:157-163, :506-510);
     *     title        the post type has no title template ("DEFAULT GLOBAL",
     *                  :266-333), or the post is the static front page and the
     *                  home title is empty (:150-155); pre_get_document_title then
     *                  gets '' and WordPress builds its own title;
     *     description  the post is the static front page and the home
     *                  description is empty (:499-503). Elsewhere an empty
     *                  template falls back to the excerpt or content (:668-673),
     *                  which the Metas specifications render the same way.
     *   The Metas specifications read otherwise — MetasDefaultValues for an
     *   empty title template — so they only answer when this returns false.
     *
     * @param string  $field   'seo_title' | 'seo_description'.
     * @param WP_Post $post    Post being serialised.
     * @param array   $context SEOPress context built for the post.
     * @return bool
     */
    private function seopress_renders_nothing($field, $post, array $context)
    {
        if ('1' !== (string) seopress_get_toggle_option('titles')) {
            return true;
        }

        $is_title = 'seo_title' === $field;
        $legacy   = $is_title
            ? apply_filters('seopress_old_pre_get_document_title', true)
            : apply_filters('seopress_old_wp_head_description', true);
        if (!$legacy) {
            return false;
        }

        $own = get_post_meta($post->ID, $is_title ? '_seopress_titles_title' : '_seopress_titles_desc', true);
        if ('' !== (string) $own) {
            return false;
        }

        // The static posts page is not singular: only its own value is rendered
        // ("BLOG PAGE", options-titles-metas.php:157-163 and :506-510), whatever
        // the page template.
        if ($this->is_static_posts_page($post)) {
            return true;
        }

        $title_option = seopress_get_service('TitleOption');
        if (!empty($context['is_front_page'])) {
            $home = $is_title ? $title_option->getHomeSiteTitle() : $title_option->getHomeDescriptionTitle();
            return '' === (string) $home;
        }

        return $is_title && '' === (string) $title_option->getSingleCptTitle($post->ID);
    }

    /**
     * All in One SEO: Meta\Title::getPostTitle() and
     * Meta\Description::getPostDescription(), the methods its front end reaches
     * for a post (reference: AIOSEO 5.0.2).
     *
     *   Title::getPostTitle()             app/Common/Meta/Title.php:136
     *   Description::getPostDescription() app/Common/Meta/Description.php:142
     *   MetaData::getMetaData()           app/Common/Meta/MetaData.php:99
     *
     * Storage: the post's own value lives in AIOSEO's own aioseo_posts table
     * (Models\Post), read through MetaData::getMetaData() — the exact test both
     * methods use before any fallback (Title.php:150, Description.php:155).
     * Without it: the post-type template of the aioseo options, then the excerpt
     * or the content for the description, #tags replaced. A post value is
     * 'custom', anything else 'template'.
     *
     * @param string  $field 'seo_title' | 'seo_description'.
     * @param WP_Post $post  Post being serialised.
     * @return array{value:mixed, custom:bool}
     */
    private function read_aioseo_seo_field($field, $post)
    {
        $aioseo    = aioseo();
        $meta_data = $aioseo->meta->metaData->getMetaData($post);
        $column    = 'seo_title' === $field ? 'title' : 'description';
        $custom    = is_object($meta_data) && !empty($meta_data->{$column});

        $value = 'seo_title' === $field
            ? $aioseo->meta->title->getPostTitle($post)
            : $aioseo->meta->description->getPostDescription($post);

        // The static posts page is rendered through the home page branch
        // (Meta\Description::getDescription(), is_home()): an empty description
        // becomes the site tagline there (app/Common/Meta/Description.php:43-47).
        // The post it reads is this page itself, not the front page:
        // getPostDescription(page_on_front) resolves through
        // helpers->getPost(), which returns page_for_posts while is_home()
        // (app/Common/Traits/Helpers/WpContext.php:229-240). The title needs
        // nothing: getPostTitle() is never empty (Title.php:163-166).
        if ('seo_description' === $field && is_string($value) && '' === trim($value) && $this->is_static_posts_page($post)) {
            $value = $aioseo->helpers->decodeHtmlEntities(get_bloginfo('description'));
        }

        return array('value' => $value, 'custom' => $custom);
    }

    /**
     * Whether a post is the static posts page: the page WordPress serves as the
     * blog home (is_home()) when the front page is a static page.
     *
     * @param WP_Post $post Post being serialised.
     * @return bool
     */
    private function is_static_posts_page($post)
    {
        return 'page' === get_option('show_on_front') && (int) get_option('page_for_posts') === (int) $post->ID;
    }

    /**
     * Records a failed SEO field read: one seo_read_warnings item for wp2ai, and
     * one line in the PHP error log.
     *
     * Warnings are deduplicated per request on the same identity the server
     * merges on — plugin, version, field, error class, message, file, line —
     * keeping the first post it happened on and counting the distinct posts it
     * happened on in occurrences: a broken plugin API fails identically on every
     * post of a batch, and one post can hit the same failure in several reads
     * (the site settings are four of them).
     *
     * What leaves the site is scrubbed first (scrub_seo_warning_text() and
     * scrub_seo_warning_file()): no post content, no personal data, no absolute
     * server path. The local log keeps the raw exception — it stays on the site.
     * It is written once per distinct failure per PHP request.
     *
     * @param string      $plugin Value returned by detect_active_seo_plugin().
     * @param string|null $field  'seo_title' | 'seo_description', or null when the
     *                            failure is not about one field of the post.
     * @param WP_Post     $post   Post being serialised (first of the batch for a
     *                            site-level read).
     * @param \Throwable  $e      The failure.
     * @param string|null $what   What was read, for the log line; defaults to $field.
     * @return void
     */
    private function record_seo_read_failure($plugin, $field, $post, $e, $what = null)
    {
        static $logged = array();

        $warning = array(
            'seo_plugin'         => $plugin,
            'seo_plugin_version' => $this->get_seo_plugin_version($plugin),
            'wp_post_id'         => (int) $post->ID,
            'occurrences'        => 1,
            'field'              => $field,
            'error_class'        => substr(get_class($e), 0, 200),
            'error_message'      => $this->scrub_seo_warning_text($e->getMessage(), $post),
            'error_file'         => $this->scrub_seo_warning_file($e->getFile()),
            'error_line'         => max(0, (int) $e->getLine()),
        );

        $key = md5((string) wp_json_encode(array(
            $warning['seo_plugin'],
            $warning['seo_plugin_version'],
            $warning['field'],
            $warning['error_class'],
            $warning['error_message'],
            $warning['error_file'],
            $warning['error_line'],
        )));

        if (!isset($this->seo_read_warnings[$key])) {
            $warning['_post_ids']          = array((int) $post->ID => true);
            $this->seo_read_warnings[$key] = $warning;
        } elseif (!isset($this->seo_read_warnings[$key]['_post_ids'][(int) $post->ID])) {
            $this->seo_read_warnings[$key]['_post_ids'][(int) $post->ID] = true;
            $this->seo_read_warnings[$key]['occurrences']++;
        }

        if (!isset($logged[$key])) {
            $logged[$key] = true;
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic, not debug code; see the comment above.
            error_log(sprintf(
                'wp2ai: %s %s read failed while syncing post %d — %s: %s in %s:%d. The value is sent as null and reported to wp2ai; the sync continues. Logged once per request for this error.',
                $plugin,
                null !== $what ? $what : (null !== $field ? $field : 'SEO'),
                (int) $post->ID,
                get_class($e),
                $e->getMessage(),
                $e->getFile(),
                $e->getLine()
            ));
        }
    }

    /**
     * Returns the SEO read warnings of the request being built, as the
     * seo_read_warnings list, and clears them.
     *
     * Capped at SEO_READ_WARNINGS_MAX; what is left out is logged locally, since
     * the server would only have dropped it.
     *
     * @return array[]
     */
    private function take_seo_read_warnings()
    {
        $warnings = array();
        foreach ($this->seo_read_warnings as $warning) {
            unset($warning['_post_ids']);
            $warnings[] = $warning;
        }
        $this->seo_read_warnings = array();

        if (count($warnings) > self::SEO_READ_WARNINGS_MAX) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf(
                'wp2ai: %d distinct SEO read warnings in one sync request; only the first %d are sent to wp2ai. Every one of them is in this log.',
                count($warnings),
                self::SEO_READ_WARNINGS_MAX
            ));
            $warnings = array_slice($warnings, 0, self::SEO_READ_WARNINGS_MAX);
        }

        return $warnings;
    }

    /**
     * Makes an exception message safe to send to wp2ai.
     *
     * Plugin error messages are about code, but may quote what they were working
     * on. Removed, in this order:
     * - the post's title and its slug: every occurrence, as a whole word
     *   (not inside a longer word), case-insensitively, whatever their length,
     *   replaced by "[post]";
     * - e-mail addresses, replaced by "[email]";
     * - every absolute path. Under the plugins directory, wp-content or the
     *   WordPress root it becomes relative to it ("plugins/some-plugin/a.php");
     *   any other one, anywhere in the message, Unix or Windows, becomes
     *   "[path]" (it can carry an account name). A path is a "/" that starts a
     *   word, after a space, a bracket, a quote or a colon, but not one inside a
     *   web URL, a relative path or a number; or a drive letter followed by
     *   ":\" or ":/".
     * Capped at the 1000 characters the server keeps.
     *
     * @param string  $text Raw message.
     * @param WP_Post $post Post being serialised.
     * @return string Never empty: the server rejects a warning without a message.
     */
    private function scrub_seo_warning_text($text, $post)
    {
        $text = (string) $text;

        foreach (array((string) $post->post_title, (string) $post->post_name) as $own) {
            $own = trim($own);
            if ('' === $own) {
                continue;
            }
            $pattern = '/(?<![\p{L}\p{N}_])' . preg_quote($own, '/') . '(?![\p{L}\p{N}_])/iu';
            $scrubbed = preg_replace($pattern, '[post]', $text);
            if (is_string($scrubbed)) {
                $text = $scrubbed;
            }
        }

        $text = (string) preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[email]', $text);

        foreach ($this->seo_warning_path_roots() as $root => $label) {
            $text = str_replace(array($root, str_replace('/', '\\', $root)), $label, $text);
        }

        // Any absolute path left: outside every WordPress root. Web URLs are
        // kept as they are; any other "/" starting a word (after a space, a
        // bracket, a quote, a colon as in path lists, file:// or phar://)
        // starts a path, as does a drive letter.
        $scrubbed = preg_replace_callback(
            '#(?:https?|ftp)://[^\s\'"<>]*|(?<![\w./\\\\\-])/[^\s\'"()<>,;:*?|]+|(?<![\w])[A-Za-z]:[\\\\/][^\s\'"()<>,;*?|]*#u',
            function ($match) {
                return preg_match('#^(?:https?|ftp)://#i', $match[0]) ? $match[0] : '[path]';
            },
            $text
        );
        if (is_string($scrubbed)) {
            $text = $scrubbed;
        }

        $text = trim($text);
        if ($text === '') {
            $text = '(no message)';
        }

        return function_exists('mb_substr') ? mb_substr($text, 0, 1000) : substr($text, 0, 1000);
    }

    /**
     * Returns a file path relative to the plugins directory, wp-content or the
     * WordPress root, for the error_file of a warning.
     *
     * A file outside all of them — a symlinked or shared library, a PHAR,
     * eval()'d code — yields null: no segment of a path outside WordPress ever
     * leaves the site.
     *
     * @param string $file Absolute path from the exception.
     * @return string|null
     */
    private function scrub_seo_warning_file($file)
    {
        $file = str_replace('\\', '/', (string) $file);
        if ($file === '') {
            return null;
        }

        foreach ($this->seo_warning_path_roots() as $root => $label) {
            if (strpos($file, $root) === 0) {
                $file = $label . substr($file, strlen($root));
                return strlen($file) > 500 ? substr($file, -500) : $file;
            }
        }

        return null;
    }

    /**
     * Server directories replaced by a neutral label in what is sent to wp2ai,
     * most specific first, with forward slashes and a trailing slash.
     *
     * @return array<string, string> Absolute root => label.
     */
    private function seo_warning_path_roots()
    {
        $roots = array();
        $known = array(
            'WP_PLUGIN_DIR'  => 'plugins/',
            'WP_CONTENT_DIR' => 'wp-content/',
            'ABSPATH'        => '',
        );
        foreach ($known as $constant => $label) {
            if (defined($constant)) {
                $root = rtrim(str_replace('\\', '/', (string) constant($constant)), '/') . '/';
                if ($root !== '/') {
                    $roots[$root] = $label;
                }
            }
        }
        return $roots;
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
     * @return true|WP_Error             true on success, WP_Error on failure.
     */
    private function push_posts($posts, $connector_id, $connector_secret, $sync_scope, $timeout = null, $enqueue_seo_scrape = true)
    {
        if (empty($posts)) {
            return true;
        }

        $secret_hash = hash('sha256', $connector_secret);
        $this->unsent_posts = array();

        // Send posts in chunks of 25 (WP Cron path) or 15 (Flutter trigger path)
        $chunks = array_chunk($posts, 25);

        foreach ($chunks as $chunk) {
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
                        'published_at'      => ($post->post_date_gmt && $post->post_date_gmt !== '0000-00-00 00:00:00') ? gmdate('c', (int) strtotime($post->post_date_gmt)) : null,
                        // post_date = creation date in UTC. For published posts, post_date_gmt is
                        // reliable. For drafts, post_date_gmt is '0000-00-00 00:00:00' (WP never
                        // sets it until publication), so we fall back to post_date (local time)
                        // converted to UTC via get_post_time('U', true) — WordPress handles the
                        // blog timezone offset correctly. Used by the app for "Créé il y a X".
                        'post_date'         => ($post->post_date_gmt && $post->post_date_gmt !== '0000-00-00 00:00:00')
                            ? gmdate('c', (int) strtotime($post->post_date_gmt))
                            : (($post->post_date && $post->post_date !== '0000-00-00 00:00:00')
                                ? gmdate('c', (int) strtotime($post->post_date))
                                : null),
                        'wp_updated_at'     => ($post->post_modified_gmt && $post->post_modified_gmt !== '0000-00-00 00:00:00') ? gmdate('c', (int) strtotime($post->post_modified_gmt)) : null,
                        // Hash based on actual content used (Elementor-extracted or post_content)
                        'content_hash'      => hash('sha256', $content_text),
                        'featured_image_id'  => get_post_thumbnail_id($post->ID) ?: null,
                        // featured_image_alt: alt text of the featured image (_wp_attachment_image_alt meta).
                        // Null when no featured image or when alt text has not been set.
                        // Used by evaluate_content to trigger the featured_image_alt_missing rule.
                        'featured_image_alt' => (function() use ($post) {
                            $tid = (int) get_post_thumbnail_id($post->ID);
                            if (!$tid) return null;
                            $alt = get_post_meta($tid, '_wp_attachment_image_alt', true);
                            return ($alt !== '' && $alt !== false) ? (string) $alt : null;
                        })(),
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
                        // links_cache_partial: internal link statuses resolved server-side via
                        // url_to_postid() + get_post_status() — no HTTP request needed.
                        // status 200 = published, status 1 = draft/pending/private (not broken).
                        // External links are excluded — evaluate_content handles those via HTTP.
                        'links_cache_partial' => $this->extract_internal_link_statuses( (string) $post->post_content ),
                        // woocommerce_page_role: 'shop' | 'cart' | 'checkout' | 'myaccount'
                        // when this page is one of WooCommerce's own pages, null otherwise.
                        // See detect_woocommerce_page_role().
                        'woocommerce_page_role' => $this->detect_woocommerce_page_role($post),
                    );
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
            ), $this->get_version_payload());

            // SEO plugin read failures of this batch, deduplicated, at most
            // SEO_READ_WARNINGS_MAX — see record_seo_read_failure(). The key is
            // optional and only sent when there is something to report.
            $seo_read_warnings = $this->take_seo_read_warnings();
            if (!empty($seo_read_warnings)) {
                $body['seo_read_warnings'] = $seo_read_warnings;
            }

            // The HTTP API runs filters of its own (pre_http_request,
            // http_request_args...): a throw there is a transport failure,
            // retried as one, never an exception out of the sync.
            try {
                $response = wp_remote_post(
                    trailingslashit(WP2AI_API_BASE_URL) . 'upsert_wp_posts',
                    array(
                        // Blocking push: waits for Supabase confirmation.
                        // Timeout defaults to 25s — sufficient for 15-post batches on shared hosting.
                        'timeout'  => null === $timeout ? 25 : (int) $timeout,
                        'blocking' => true,
                        'headers'  => array('Content-Type' => 'application/json'),
                        'body'     => wp_json_encode($body),
                    )
                );
            } catch (\Throwable $e) {
                $response = new WP_Error('http_request_failed', sprintf('The HTTP request to upsert_wp_posts threw %s: %s', get_class($e), $e->getMessage()));
            }

            // api_status / api_transient in the error data let a caller that can
            // wait — the sync walk — retry a refusal worth retrying.
            if (is_wp_error($response)) {
                return new WP_Error($response->get_error_code(), $response->get_error_message(), array(
                    'api_status'    => 0,
                    'api_transient' => true,
                ));
            }

            $status = (int) wp_remote_retrieve_response_code($response);
            if ($status < 200 || $status >= 300) {
                $failure = $this->api_response_failure($response);
                $msg     = '' !== $failure['message'] ? $failure['message'] : 'upsert_wp_posts API error';
                return new WP_Error('supabase_upsert_error', $msg, array(
                    'api_status'    => $status,
                    'api_transient' => $failure['transient'],
                ));
            }

            $response_body = json_decode(wp_remote_retrieve_body($response), true);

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
        }

        return true;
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
    private function detect_builder($post_id, $post_content)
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
                return $post_content;
        }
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
     * @return string|null
     */
    private function rendered_elsewhere_hint($editor_type, $data, $id)
    {
        $entries = ($editor_type === 'elementor') ? $this->el_rendered_widgets($data) : $this->bricks_rendered_elements($data);
        foreach ($entries as $entry) {
            if ((string) ($entry['element']['id'] ?? '') !== (string) $id || $entry['source'] === 'page') continue;
            if ($entry['source'] === 'component' && $editor_type === 'bricks') {
                return "'{$id}' is rendered on this page but belongs to Bricks component '{$entry['source_id']}', stored in the site-wide components list: edit it in the Bricks builder.";
            }
            return "'{$id}' is rendered on this page but stored in post {$entry['source_id']} (a template, global widget or component shared by other pages): "
                 . "call edit_blocks on post {$entry['source_id']} instead, knowing the change applies everywhere it is used.";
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
     * code or load foreign content is removed:
     *   - script, style, iframe, frame, frameset, object, embed, applet, with
     *     their content, and any leftover tag of these or of base / meta / link;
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

        $paired = 'script|style|iframe|frame|frameset|object|embed|applet';
        $single = $paired . '|base|meta|link';

        // Repeat until stable, so a tag rebuilt by a removal (<scr<script></script>ipt>)
        // is caught on the next pass.
        do {
            $before = $value;
            $value  = (string) preg_replace('#<(' . $paired . ')\b[^>]*>.*?</\1\s*>#is', '', $value);
            $value  = (string) preg_replace('#</?(' . $single . ')\b[^>]*>#i', '', $value);
        } while ($value !== $before);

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
            // Gutenberg, Beaver Builder, classic: post_content already is the
            // rendered HTML the rules read.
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
        // ── Global pre-check: Elementor Theme Builder templates ───────────────
        // Regardless of the post's own builder, the site may use an Elementor
        // Single Post/Article theme template that dynamically injects the
        // featured image into the rendered page. If such a template exists and
        // this post has a featured image, the image will appear in the body.
        // We detect this by looking for Elementor's dynamic featured-image tag
        // in any active theme builder template.
        $featured_image_id = (int) get_post_thumbnail_id($post_id);
        // Scan all active Elementor Theme Builder templates for any image/video URL.
        // If a template applied to this post type contains images (article thumbnails,
        // decorative images, related posts, etc.), the rendered post will have media.
        $theme_conditions = get_option('elementor_pro_theme_builder_conditions', array());
        if (is_array($theme_conditions)) {
            foreach ($theme_conditions as $conditions) {
                if (!is_array($conditions)) continue;
                foreach (array_keys($conditions) as $tmpl_id) {
                    if (!is_numeric($tmpl_id)) continue;
                    $tmpl_json = (string) get_post_meta((int) $tmpl_id, '_elementor_data', true);
                    if ($this->json_has_media_url($tmpl_json)) {
                        return true;
                    }
                }
            }
        }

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
                // Also scan the Elementor template applied to this post, if any.
                // Templates (e.g. a global article template that injects the
                // featured image) are separate posts whose _elementor_data is
                // not stored on the post itself — only referenced by ID.
                // Meta keys used by Elementor to store the active template ID:
                //   _elementor_template_id  — Elementor Theme Builder
                //   _wp_page_template       — WP page template (may hold an Elementor template slug)
                $template_id = (int) get_post_meta($post_id, '_elementor_template_id', true);
                if ($template_id > 0) {
                    $tmpl_json = (string) get_post_meta($template_id, '_elementor_data', true);
                    if ($this->json_has_media_url($tmpl_json)) {
                        return true;
                    }
                }
                // Fallback: check Elementor's active kit / global single template
                // via the Theme Builder conditions stored in elementor_pro options.
                // If a "Single Post" or "Single" template exists, scan it too.
                $theme_builder_conditions = get_option('elementor_pro_theme_builder_conditions', array());
                if (is_array($theme_builder_conditions)) {
                    foreach ($theme_builder_conditions as $tmpl_type => $conditions) {
                        // Look for templates that apply to single posts/pages.
                        if (!is_array($conditions)) continue;
                        foreach ($conditions as $tmpl_post_id => $cond_list) {
                            if (!is_numeric($tmpl_post_id)) continue;
                            $tmpl_json = (string) get_post_meta((int) $tmpl_post_id, '_elementor_data', true);
                            if ($this->json_has_media_url($tmpl_json)) {
                                return true;
                            }
                        }
                    }
                }
                return false;

            case 'bricks':
                // The page's own elements, then the header and footer templates
                // — the same scope the Elementor branch gives its Theme Builder
                // templates.
                $lists = array($this->get_bricks_elements($post_id, 'content'));
                foreach (array('header', 'footer') as $area) {
                    foreach ($this->bricks_area_template_ids($area) as $tmpl_id) {
                        $lists[] = $this->get_bricks_elements($tmpl_id, $area);
                    }
                }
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
                if ($this->elementor_has_cta($json, $always_cta_widgets, $conditional_cta_widgets, $cta_keywords, $visited)) {
                    return true;
                }
                // Also check active Elementor Theme Builder templates (all types —
                // a CTA in the header/footer is a legitimate conversion element).
                $theme_conditions = get_option('elementor_pro_theme_builder_conditions', array());
                if (is_array($theme_conditions)) {
                    foreach ($theme_conditions as $conditions) {
                        if (!is_array($conditions)) continue;
                        foreach (array_keys($conditions) as $tmpl_id) {
                            if (!is_numeric($tmpl_id) || isset($visited[$tmpl_id])) continue;
                            $visited[$tmpl_id] = true;
                            $tmpl_json = $this->get_elementor_json((int) $tmpl_id);
                            if ($this->elementor_has_cta($tmpl_json, $always_cta_widgets, $conditional_cta_widgets, $cta_keywords, $visited)) {
                                return true;
                            }
                        }
                    }
                }
                return false;

            case 'bricks':
                // Same rules as Elementor: the page's own elements first, then
                // the header and footer templates (a CTA there is a legitimate
                // conversion element on the rendered page).
                $lists = array($this->get_bricks_elements($post_id, 'content'));
                foreach (array('header', 'footer') as $area) {
                    foreach ($this->bricks_area_template_ids($area) as $tmpl_id) {
                        $lists[] = $this->get_bricks_elements($tmpl_id, $area);
                    }
                }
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
     * Lists the published Bricks templates of one area type.
     *
     * Header and footer element lists live only on bricks_template posts whose
     * _bricks_template_type is 'header' or 'footer', under the matching area
     * key (ajax.php:3104-3148). Which template applies to a given page is
     * decided by template conditions at render time, from the main query
     * (Database::set_active_templates), which a REST or cron request does not
     * have — so every published template of the type is considered, the same
     * over-approximation the Elementor branch applies to Theme Builder
     * templates.
     *
     * @param string $area 'header' or 'footer'.
     * @return int[]
     */
    private function bricks_area_template_ids($area)
    {
        static $cache = array();

        if (isset($cache[$area])) {
            return $cache[$area];
        }

        $ids = get_posts(array(
            'post_type'   => 'bricks_template',
            'post_status' => 'publish',
            'numberposts' => 20,
            'fields'      => 'ids',
            'meta_query'  => array(
                array('key' => '_bricks_template_type', 'value' => $area),
            ),
        ));

        $cache[$area] = is_array($ids) ? array_map('intval', $ids) : array();
        return $cache[$area];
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
                    'message'          => 'Post was modified after the last analysis. Re-analyse before applying patches.',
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
                $failed[] = array('patch' => $patch, 'reason' => 'missing location or new_content (set delete:true to remove a section)');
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
                                . 'Target a builder element instead (element_id for Bricks, widget_id for Elementor).',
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
                                . "not in post {$post_id}. Patch post {$location['source_post_id']} instead, knowing the change applies everywhere it is used.",
                );
                continue;
            }
            if ($type === 'bricks_component') {
                $failed[] = array(
                    'location' => $location,
                    'code'     => 'stored_in_component',
                    'reason'   => 'This content belongs to a Bricks component, stored in the site-wide components list rather than in a post: edit it in the Bricks builder.',
                );
                continue;
            }

            switch ($type) {

                case 'field':
                    // Field patches are not handled here — they go through proposed_fields
                    // directly in submit_for_review / create-revision.
                    $failed[] = array('location' => $location, 'reason' => 'field patches use proposed_fields, not patch-content');
                    break;

                case 'block_id':
                    // Gutenberg: replace the content of a specific block by its ID
                    $block_id = isset($location['block_id']) ? (string) $location['block_id'] : '';
                    if (empty($block_id)) {
                        $failed[] = array('location' => $location, 'reason' => 'block_id missing');
                        break;
                    }
                    $result = $this->patch_gutenberg_block($post_content, $block_id, $new_content);
                    if ($result['success']) {
                        $post_content    = $result['content'];
                        $patched_content = $post_content;
                        $applied[]       = array('type' => 'block_id', 'block_id' => $block_id);
                    } else {
                        $failed[] = array('location' => $location, 'reason' => $result['reason']);
                    }
                    break;

                case 'widget_id':
                    // Elementor: replace a widget's content field by widget_id
                    $widget_id = isset($location['widget_id']) ? (string) $location['widget_id'] : '';
                    $field     = isset($location['field'])     ? (string) $location['field']     : 'editor';
                    if (empty($widget_id) || empty($elementor_data)) {
                        $failed[] = array('location' => $location, 'reason' => 'widget_id missing or not an Elementor post');
                        break;
                    }
                    $el_array = json_decode($elementor_data, true);
                    if (!is_array($el_array)) {
                        $failed[] = array('location' => $location, 'reason' => 'invalid Elementor JSON');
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
                            $failed[] = array('location' => $location, 'reason' => 'failed to re-encode Elementor JSON');
                            break;
                        }
                        $elementor_data = $encoded;
                        $patched_el     = $elementor_data;
                        $applied[]      = array('type' => 'widget_id', 'widget_id' => $widget_id, 'field' => $field);
                    } else {
                        $failed[] = array('location' => $location, 'reason' => "widget_id {$widget_id} not found");
                    }
                    break;

                case 'element_id':
                    // Bricks: replace an element's content field by element_id
                    $element_id = isset($location['element_id']) ? (string) $location['element_id'] : '';
                    $field      = isset($location['field'])      ? (string) $location['field']      : 'content';
                    if (empty($element_id) || empty($bricks_array)) {
                        $failed[] = array('location' => $location, 'reason' => 'element_id missing or not a Bricks post');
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
                        $failed[] = array('location' => $location, 'reason' => "element_id {$element_id} not found");
                    }
                    break;

                case 'anchor':
                    // Locate text by anchor and insert new content before it.
                    // Routes to a Gutenberg-aware handler when editor_type='gutenberg'
                    // (uses parse_blocks/serialize_blocks to work at block boundaries),
                    // falls back to regex-based patch_classic_anchor for Classic Editor.
                    $anchor      = isset($location['anchor']) ? (string) $location['anchor'] : '';
                    $loc_editor  = isset($location['editor_type']) ? (string) $location['editor_type'] : $editor_type;
                    if (empty($anchor)) {
                        $failed[] = array('location' => $location, 'reason' => 'anchor missing');
                        break;
                    }
                    if ($loc_editor === 'gutenberg' && function_exists('parse_blocks')) {
                        $result = $delete
                            ? $this->delete_section_by_anchor($post_content, $anchor)
                            : $this->patch_gutenberg_anchor($post_content, $anchor, $new_content);
                    } else {
                        $result = $delete
                            ? $this->delete_section_by_anchor($post_content, $anchor)
                            : $this->patch_classic_anchor($post_content, $anchor, $new_content, 'insert');
                    }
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
                        $failed[] = array('location' => $location, 'reason' => $result['reason']);
                    }
                    break;

                case 'structural':
                    // Structural hints: intro / conclusion.
                    //
                    // conclusion (replace-if-exists):
                    //   If the post already has a heading containing a conclusion keyword,
                    //   REPLACE that section instead of appending a duplicate.
                    //   If no conclusion section exists, APPEND at the end.
                    //
                    // conclusion (delete:true):
                    //   Removes the last heading section that does NOT contain a conclusion
                    //   keyword — typically an orphan conclusion added without proper SEO keyword.
                    //   The proper keyword-bearing conclusion section is preserved.
                    $hint = isset($location['hint']) ? (string) $location['hint'] : '';
                    if ($hint === 'conclusion') {
                        if ($delete) {
                            // Delete orphan conclusion block using parse_blocks() + serialize_blocks().
                            // Block-based deletion avoids regex encoding issues (apostrophe variants,
                            // HTML entities) that caused wrong matches on raw HTML content.
                            $orphan_info = $this->find_orphan_conclusion_block($post_content);
                            if ($orphan_info !== null) {
                                $deleted_text = $orphan_info['deleted_content'];
                                $anchor_html  = $orphan_info['anchor_html'] ?? '';
                                // Use strpos() for exact HTML match — avoids all regex/encoding issues.
                                // anchor_html is the raw heading tag extracted by parse_blocks()
                                // from the same $post_content, so it matches exactly.
                                $anchor_pos = !empty($anchor_html) ? strpos($post_content, $anchor_html) : false;
                                if ($anchor_pos !== false) {
                                    $before        = substr($post_content, 0, $anchor_pos);
                                    $after_heading = substr($post_content, $anchor_pos + strlen($anchor_html));
                                    // Remove the spacer block immediately before the orphan heading.
                                    // Use strrpos to target the LAST spacer only — preg_replace with $
                                    // anchor would incorrectly match from the first spacer in the document.
                                    $last_spacer_start = strrpos( $before, '<!-- wp:spacer' );
                                    if ( $last_spacer_start !== false ) {
                                        $spacer_close = strpos( $before, '<!-- /wp:spacer -->', $last_spacer_start );
                                        if ( $spacer_close !== false ) {
                                            $before = rtrim( substr( $before, 0, $last_spacer_start ) );
                                        }
                                    }
                                    // Find the start of the next section: spacer or heading block comment first,
                                    // then bare <hN> as fallback. This preserves the spacer + opening block
                                    // comment that precede the proper conclusion heading.
                                    preg_match('/<h([2-6])/', $anchor_html, $lvl_m);
                                    $lvl = isset($lvl_m[1]) ? (int) $lvl_m[1] : 2;
                                    $nxt_pat = '/<!-- wp:(?:spacer|heading)[^>]*>|<h[1-' . $lvl . '][^>]*>/i';
                                    if (preg_match($nxt_pat, $after_heading, $nxt_m, PREG_OFFSET_CAPTURE)) {
                                        $post_content = $before . substr($after_heading, (int) $nxt_m[0][1]);
                                    } else {
                                        $post_content = $before;
                                    }
                                    $patched_content = $post_content;
                                    $applied[]       = array(
                                        'type'            => 'structural',
                                        'hint'            => 'conclusion',
                                        'action'          => 'deleted_orphan',
                                        'deleted_content' => $deleted_text,
                                    );
                                } else {
                                    $failed[] = array('location' => $location, 'reason' => 'orphan heading not found in post content via strpos');
                                }
                            } else {
                                $failed[] = array('location' => $location, 'reason' => 'no orphan conclusion section found (post may only have the proper keyword-bearing section)');
                            }
                        } else {
                            // Replace existing keyword-bearing conclusion, or append if none found
                            $existing_anchor = $this->find_conclusion_anchor($post_content);
                            if ($existing_anchor !== null) {
                                $result = $this->patch_classic_anchor($post_content, $existing_anchor, $new_content);
                                if ($result['success']) {
                                    $post_content    = $result['content'];
                                    $patched_content = $post_content;
                                    $applied[]       = array('type' => 'structural', 'hint' => 'conclusion', 'action' => 'replaced');
                                } else {
                                    // Fallback to append if the anchor-based replace fails
                                    $post_content    = $post_content . "\n" . $new_content;
                                    $patched_content = $post_content;
                                    $applied[]       = array('type' => 'structural', 'hint' => 'conclusion', 'action' => 'appended_fallback');
                                }
                            } else {
                                $post_content    = $post_content . "\n" . $new_content;
                                $patched_content = $post_content;
                                $applied[]       = array('type' => 'structural', 'hint' => 'conclusion', 'action' => 'appended');
                            }
                        }
                    } elseif ($hint === 'intro') {
                        if ($delete) {
                            $failed[] = array('location' => $location, 'reason' => 'intro deletion via structural hint not yet supported');
                        } else {
                            $post_content    = $new_content . "\n\n" . $post_content;
                            $patched_content = $post_content;
                            $applied[]       = array('type' => 'structural', 'hint' => 'intro', 'action' => 'prepended');
                        }
                    } else {
                        $failed[] = array('location' => $location, 'reason' => 'unknown structural hint');
                    }
                    break;

                default:
                    $failed[] = array('location' => $location, 'reason' => "unknown location type: {$type}");
                    break;
            }
        }

        $response = array(
            'success'      => count($applied) > 0,
            'applied'      => $applied,
            'failed'       => $failed,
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
            if ($patched_el !== null) {
                if (json_decode($patched_el) !== null) {
                    update_metadata('post', $revision_id, '_elementor_data', wp_slash($patched_el));
                }
            } else {
                $current_el = get_post_meta($post_id, '_elementor_data', true);
                if (!empty($current_el)) {
                    update_metadata('post', $revision_id, '_elementor_data', wp_slash($current_el));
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
                    update_metadata('post', $revision_id, '_bricks_page_content_2', wp_slash($current_bricks));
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
                update_metadata('post', $revision_id, '_wp2ai_fields_changed', implode(',', $changed_keys));
            }

            // Fingerprint the live state the patches were computed against. The live
            // post is untouched in this branch, so it still holds the base state.
            // handle_apply_revision() compares it before writing.
            $this->store_revision_base_fingerprint($revision_id, $post_id, $changed_keys);

            $response['wp_revision_id'] = (int) $revision_id;
            // fields_changed — see handle_create_revision(): the exact set persisted
            // in _wp2ai_fields_changed and replayed on apply.
            $response['fields_changed'] = $changed_keys;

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
                $lower_text   = mb_strtolower($plain_text);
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

    /**
     * Finds the raw heading HTML of an existing conclusion section.
     *
     * Scans all H2-H6 headings (from last to first) and returns the first heading
     * whose text contains a conclusion keyword. Returns null if no conclusion
     * section exists — the post needs one added.
     *
     * @param string $post_content Raw post content HTML.
     * @return string|null Raw heading tag HTML, or null.
     */
    private function find_conclusion_anchor( $post_content ) {
        if ( ! preg_match_all( '/<h([2-6])[^>]*>(.*?)<\/h\1>/is', $post_content, $matches, PREG_SET_ORDER ) ) {
            return null;
        }
        $keywords = $this->get_conclusion_keywords();
        foreach ( array_reverse( $matches ) as $match ) {
            $heading_text = strtolower( wp_strip_all_tags( $match[2] ) );
            foreach ( $keywords as $kw ) {
                if ( strpos( $heading_text, strtolower( $kw ) ) !== false ) {
                    return $match[0]; // Raw heading HTML
                }
            }
        }
        return null;
    }

    /**
     * Finds the raw heading HTML of the last heading that does NOT contain a conclusion keyword.
     *
     * Used when delete:true is passed for a structural/conclusion patch: removes the
     * orphan section (added without a proper SEO keyword) while preserving the proper
     * keyword-bearing conclusion. Returns null when no orphan section exists, or when
     * the post has no keyword-bearing conclusion (nothing to clean up).
     *
     * @param string $post_content Raw post content HTML.
     * @return string|null Raw heading tag HTML of the orphan, or null.
     */
    /**
     * Finds the block index of the orphan (non-keyword) conclusion section.
     *
     * Scans ALL headings in document order — both core/heading blocks AND
     * headings inside core/freeform (Classic) blocks. Returns an array with
     * the block_index of the orphan block and the deleted_content plain text,
     * or null when no orphan exists or no proper conclusion is present.
     *
     * Using block indices instead of heading HTML avoids encoding mismatches
     * (apostrophe variants, HTML entities) that caused wrong regex matches.
     *
     * @param string $post_content Raw Gutenberg post content.
     * @return array|null ['block_index' => int, 'deleted_content' => string] or null.
     */
    private function find_orphan_conclusion_block( $post_content ) {
        if ( ! function_exists( 'parse_blocks' ) ) { return null; }
        $blocks   = parse_blocks( $post_content );
        $keywords = $this->get_conclusion_keywords();
        $conclusion_idx = -1;
        foreach ( $blocks as $idx => $block ) {
            if ( $block['blockName'] !== 'core/heading' ) { continue; }
            $text = strtolower( wp_strip_all_tags( $block['innerHTML'] ?? '' ) );
            foreach ( $keywords as $kw ) {
                if ( strpos( $text, strtolower( $kw ) ) !== false ) { $conclusion_idx = $idx; break; }
            }
        }
        if ( $conclusion_idx <= 0 ) { return null; }
        $spacers_between = array();
        $orphan_idx      = -1;
        for ( $i = $conclusion_idx - 1; $i >= 0; $i-- ) {
            if ( $blocks[$i]['blockName'] === 'core/spacer' ) { $spacers_between[] = $i; continue; }
            if ( $blocks[$i]['blockName'] === 'core/heading' ) {
                $text = strtolower( wp_strip_all_tags( $blocks[$i]['innerHTML'] ?? '' ) );
                foreach ( $keywords as $kw ) {
                    if ( strpos( $text, strtolower( $kw ) ) !== false ) { return null; }
                }
            }
            $orphan_idx = $i;
            break;
        }
        if ( $orphan_idx < 0 ) { return null; }
        $spacer_before = array();
        if ( $orphan_idx > 0 && $blocks[$orphan_idx - 1]['blockName'] === 'core/spacer' ) {
            $spacer_before[] = $orphan_idx - 1;
        }
        $remove_indices  = array_merge( $spacer_before, array( $orphan_idx ), $spacers_between );
        $orphan_html     = $blocks[$orphan_idx]['innerHTML'] ?? '';
        $deleted_content = trim( wp_strip_all_tags( $orphan_html ) );
        if ( strlen( $deleted_content ) > 300 ) { $deleted_content = substr( $deleted_content, 0, 300 ) . '...'; }
        // Extract just the heading tag from the orphan innerHTML for delete_section_by_anchor().
        // delete_section_by_anchor() expects a heading tag only, not the full block HTML.
        $anchor_html = '';
        if ( preg_match( '/<h([2-6])[^>]*>.*?<\/h\1>/is', $orphan_html, $h_match ) ) {
            $anchor_html = $h_match[0];
        }
        return array( 'remove_indices' => $remove_indices, 'deleted_content' => $deleted_content, 'anchor_html' => $anchor_html );
    }
    private function find_non_conclusion_heading( $post_content ) {
        $orphan = $this->find_orphan_conclusion_block( $post_content );
        return $orphan ? $orphan['deleted_content'] : null;
    }

    /**
     * Removes a section from post_content by its heading anchor.
     *
     * Deletes the heading and all content up to the next heading of the same or higher
     * level. Also removes any immediately preceding wp:spacer block so the content
     * stays visually clean after deletion.
     *
     * @param string $post_content Current post content HTML.
     * @param string $anchor       Raw heading tag HTML (e.g. '<h2 ...>Title</h2>').
     * @return array ['success' => bool, 'content' => string, 'reason' => string]
     */
    private function delete_section_by_anchor( $post_content, $anchor ) {
        $anchor_text = wp_strip_all_tags( $anchor );
        if ( strlen( trim( $anchor_text ) ) < 3 ) {
            return array( 'success' => false, 'content' => $post_content, 'reason' => 'anchor text too short', 'deleted_content' => null );
        }

        // Locate the heading in the raw content
        if ( ! preg_match(
            '/<h([1-6])[^>]*>' . preg_quote( $anchor_text, '/' ) . '<\/h\1>/is',
            $post_content, $m, PREG_OFFSET_CAPTURE
        ) ) {
            return array( 'success' => false, 'content' => $post_content, 'reason' => 'heading not found in post content', 'deleted_content' => null );
        }

        $start       = (int) $m[0][1];
        $level       = $m[1][0];
        $heading_end = $start + strlen( $m[0][0] );
        $after       = substr( $post_content, $heading_end );

        // Extend the removal backwards to include any immediately preceding wp:spacer block
        $before_heading = substr( $post_content, 0, $start );
        $trim_start     = $start;
        if ( preg_match(
            '/(\s*<!-- wp:spacer[^>]*>[\s\S]*?<!-- \/wp:spacer -->\s*)$/i',
            $before_heading, $spacer_m, PREG_OFFSET_CAPTURE
        ) ) {
            $trim_start     = (int) $spacer_m[0][1];
            $before_heading = substr( $before_heading, 0, $trim_start );
        }

        // Find the next heading of same or higher level to mark the section end
        if ( preg_match( '/<h[1-' . $level . '][^>]*>/i', $after, $next_m, PREG_OFFSET_CAPTURE ) ) {
            $section_end_offset = (int) $next_m[0][1];
            $patched            = $before_heading . substr( $after, $section_end_offset );
            // Capture the full deleted section (heading + body) as plain text for the MCP preview
            $deleted_raw = $m[0][0] . substr( $after, 0, $section_end_offset );
        } else {
            // No following heading — remove to end of content
            $patched     = $before_heading;
            $deleted_raw = $m[0][0] . $after;
        }

        // Return the deleted section as stripped plain text (used by MCP for proposed_fields preview)
        $deleted_content = trim( wp_strip_all_tags( $deleted_raw ) );

        return array( 'success' => true, 'content' => trim( $patched ), 'reason' => '', 'deleted_content' => $deleted_content );
    }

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

        $args = array(
            'taxonomy'   => $taxonomy,
            'hide_empty' => false,
            'number'     => $per_page,
            'offset'     => ($page - 1) * $per_page,
            'orderby'    => 'name',
            'order'      => 'ASC',
        );

        if (!empty($search)) {
            $args['search'] = $search;
        }

        $terms = get_terms($args);
        $total = wp_count_terms(array('taxonomy' => $taxonomy, 'hide_empty' => false));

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
                    'name'        => $t->name,
                    'slug'        => $t->slug,
                    'count'       => (int) $t->count,
                    'parent_id'   => $t->parent ? (int) $t->parent : null,
                    'description' => $t->description ?: null,
                );
            }, $terms),
            'count'        => count($terms),
            'total'        => (int) $total,
            'page'         => $page,
            'per_page'     => $per_page,
            'has_more'     => (($page - 1) * $per_page + count($terms)) < (int) $total,
        ), 200);
    }

    // ─── Endpoint: update-media ──────────────────────────────────────────────

    /**
     * Updates metadata on a media attachment: alt_text, title, caption, description.
     *
     * Uses wp_update_post() for title/caption/description and update_post_meta()
     * for alt_text (_wp_attachment_image_alt). The native WP REST PATCH /wp/v2/media
     * endpoint requires WordPress-level authentication (cookie / application password)
     * which our connector_secret does not satisfy — hence this plugin endpoint.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    // ─── Endpoint: media proxy ───────────────────────────────────────────────

    /**
     * Computes the HMAC signature of a /media/{id}/image proxy token.
     *
     * Signed payload: "media_image:{media_id}:{expires_at}", HMAC-SHA256 keyed with
     * the connector secret — the same stored value verify_connector_secret() reads
     * through WP2AI_Storage::get('connector_secret'). The "media_image:" prefix
     * namespaces this token: a preview token (payload "{post_id}:{expiry}") can
     * never be replayed as a media token for the attachment of the same ID, and
     * vice versa.
     *
     * Shared by the generator and the verifier so both sides can never drift.
     *
     * @param int    $media_id    Attachment post ID the token is bound to.
     * @param int    $expires_at  Unix timestamp after which the token is refused.
     * @param string $secret      Stored connector secret (plain).
     * @return string Hex-encoded HMAC-SHA256 signature.
     */
    private function sign_media_image_token($media_id, $expires_at, $secret)
    {
        return hash_hmac('sha256', 'media_image:' . (int) $media_id . ':' . (int) $expires_at, (string) $secret);
    }

    /**
     * Transient key holding the media token currently in force for one attachment.
     *
     * Keyed by media ID and by a fingerprint of the connector secret. The
     * fingerprint is what makes a re-pairing self-healing: a new secret invalidates
     * every token signed with the old one, and because the key changes with it, the
     * memo is missed rather than serving a signature the verifier would now refuse.
     * Without it a re-paired site would hand out dead proxy URLs for up to a full
     * TTL. It is an HMAC keyed with the secret, domain-separated from the Bearer
     * credential (a bare sha256 of the same secret), so an option name can never
     * expose a prefix of that credential.
     *
     * @param int    $media_id Attachment post ID.
     * @param string $secret   Stored connector secret (plain).
     * @return string Transient key, well under the WordPress length limit.
     */
    private function media_image_token_transient_key($media_id, $secret)
    {
        $fingerprint = substr(hash_hmac('sha256', 'media_image_token_cache', (string) $secret), 0, 12);

        return 'wp2ai_media_tok_' . (int) $media_id . '_' . $fingerprint;
    }

    /**
     * Mints — or reuses — a short-lived signed token for the /media/{id}/image proxy.
     *
     * The proxy URL is consumed by <img src> / Image.network(), which cannot carry
     * an Authorization header. This token is the credential those clients use instead:
     * it is bound to one media ID, expires MEDIA_IMAGE_TOKEN_TTL seconds after it was
     * first handed out, and is verified by verify_media_image_access().
     *
     * The token in force for a media ID is remembered server-side in a transient, so
     * every later call for that same media returns the identical token and exp until
     * it expires. Two properties matter, and this is what buys both:
     *
     *  - Stable URL. Whoever asks — the picker listing many items, or the featured
     *    image fetching one — gets a byte-identical proxy_url, which is the only
     *    reason a browser can serve the thumbnail from its cache instead of
     *    re-downloading it.
     *  - Full window. The expiry is "now + TTL" counted from the first real request
     *    for that media, so the lifetime handed out is always the whole TTL.
     *
     * REPLACES the fixed clock grid used up to 0.6.110, whose expiry was
     * (intdiv(time(), TTL) + 1) * TTL — the end of the wall-clock slot the call fell
     * in. That bought the stable URL the same way, but the lifetime it handed out was
     * whatever was left of the slot: measured in real use, anything from 1 second to a
     * full TTL. A listing rendered shortly before the hour got a cache that survived
     * minutes instead of 60. If a comment elsewhere still describes the grid, it is
     * stale — nothing snaps to a clock boundary any more.
     *
     * Note this is no longer a pure computation: it writes a transient on a miss. Every
     * caller is a REST response builder (format_media_item), which already reads and
     * writes the database, so none of them expected purity. Verified with WordPress'
     * real semantics: a transient stored with an expiration is not autoloaded, and
     * WordPress deletes it by itself on the first read past its timeout.
     *
     * Concurrency, deliberately unlocked: two requests for the same media arriving
     * close enough that both miss the transient before either has written it each mint
     * their own token — set_transient does not lock, so the second write simply wins.
     * Narrower than it sounds, and measured rather than assumed: exp has one-second
     * granularity, so racers landing inside the same second compute the identical exp,
     * hence the identical signature, and the shared cache entry is not even missed.
     * Only a pair straddling a second boundary diverges, and both tokens are then
     * individually valid (the signature covers only media_id and exp) — the cost is one
     * occurrence served from a second URL. At this product's traffic that is far cheaper
     * than a lock.
     *
     * @param int $media_id Attachment post ID.
     * @return array{token:string,exp:int} Token parts, or an empty array when the
     *                                     site is not paired (no connector secret).
     */
    private function generate_media_image_token($media_id)
    {
        $secret = (string) WP2AI_Storage::get('connector_secret');
        if ('' === $secret) {
            // Not paired — nothing to sign with. The caller leaves proxy_url bare;
            // the route then answers 403 exactly as it does today.
            return array();
        }

        $media_id      = (int) $media_id;
        $now           = time();
        $transient_key = $this->media_image_token_transient_key($media_id, $secret);

        // Reuse while it is still worth reusing. The stored exp is re-checked against
        // the clock rather than trusted from the transient's own lifetime: the two are
        // set together, but an object cache may hand back a value WordPress would have
        // considered expired, and a token expiring this very second is of no use to a
        // client anyway.
        $cached = get_transient($transient_key);
        if (is_array($cached)
            && isset($cached['token'], $cached['exp'])
            && is_string($cached['token'])
            && '' !== $cached['token']
            && (int) $cached['exp'] > $now
        ) {
            return array(
                'token' => (string) $cached['token'],
                'exp'   => (int) $cached['exp'],
            );
        }

        // First request for this media (or the previous token has run out): a full,
        // untruncated window counted from right now.
        $expires_at = $now + self::MEDIA_IMAGE_TOKEN_TTL;

        $signed = array(
            'token' => $this->sign_media_image_token($media_id, $expires_at, $secret),
            'exp'   => $expires_at,
        );

        // Transient expiry aligned on the token's own, so WordPress evicts the entry
        // exactly when the token it holds stops being accepted — no sweeper of ours.
        set_transient($transient_key, $signed, self::MEDIA_IMAGE_TOKEN_TTL);

        return $signed;
    }

    /**
     * Permission callback for GET /media/{id}/image only.
     *
     * Two accepted credentials, tried in this order:
     *
     *  1. Authorization: Bearer {sha256(connector_secret)} — delegated verbatim to
     *     verify_connector_secret(), so server-side callers (MCP) behave exactly as
     *     before this token existed, including the error codes they receive.
     *  2. Signed query params wp2ai_token + exp — used by browser/app <img> loads,
     *     which cannot set an Authorization header. The expected signature is
     *     recomputed from the media_id of the route and the exp of the request, then
     *     compared with hash_equals(); exp must still be in the future.
     *
     * Nothing else changes: verify_connector_secret() itself is untouched, every other
     * route keeps using it, and /media/{id}/image/public stays credential-free (favicon;
     * restricted to the Site Icon itself by verify_site_icon_request()).
     *
     * @param WP_REST_Request $request Incoming request.
     * @return bool|WP_Error
     */
    public function verify_media_image_access($request)
    {
        // 1. Bearer path — an Authorization header means a server-side caller.
        // Delegate so this branch stays byte-identical to the previous behaviour:
        // a present-but-invalid Bearer is rejected here, never silently downgraded
        // to the token path.
        $auth_header = $request->get_header('Authorization');
        if (!empty($auth_header) && 0 === strpos($auth_header, 'Bearer ')) {
            return $this->verify_connector_secret($request);
        }

        // 2. Signed query token path.
        $stored_plain = (string) WP2AI_Storage::get('connector_secret');
        if (empty($stored_plain)) {
            return new WP_Error('wp2ai_not_paired', 'Site is not connected to wp2ai.', array('status' => 403));
        }

        $token      = (string) $request->get_param('wp2ai_token');
        $expires_at = (int) $request->get_param('exp');
        $media_id   = (int) $request->get_param('media_id');

        if ('' === $token || $expires_at <= 0) {
            return new WP_Error('wp2ai_missing_token', 'Authorization header or signed token is required.', array('status' => 401));
        }

        // Expiry first — an expired token is refused whatever its signature.
        if (time() > $expires_at) {
            return new WP_Error('wp2ai_token_expired', 'Media token has expired.', array('status' => 403));
        }

        $expected = $this->sign_media_image_token($media_id, $expires_at, $stored_plain);

        if (!hash_equals($expected, $token)) {
            return new WP_Error('wp2ai_invalid_token', 'Invalid media token.', array('status' => 403));
        }

        return true;
    }

    /**
     * Formats a WP_Post attachment into the standard media item shape.
     * Shared by handle_get_media_item and handle_get_media_list.
     *
     * @param WP_Post $post Attachment post object.
     * @return array
     */
    private function format_media_item( $post )
    {
        $media_id  = (int) $post->ID;
        $meta      = wp_get_attachment_metadata($media_id);
        $url       = wp_get_attachment_url($media_id) ?: '';
        $alt       = get_post_meta($media_id, '_wp_attachment_image_alt', true);
        $mime      = $post->post_mime_type ?: '';
        $filename  = basename($url);

        // proxy_url: use our image proxy endpoint instead of the direct /wp-content/uploads/ URL.
        // Apache/Nginx serve static files without CORS headers — Image.network() fails in
        // Flutter web. The proxy serves the binary via PHP with proper CORS headers.
        //
        // The route is protected, and an <img src> cannot carry an Authorization header,
        // so we append a short-lived signed token. verify_media_image_access() accepts it
        // in place of the Bearer header. The token is bound to this media ID and expires
        // MEDIA_IMAGE_TOKEN_TTL seconds after it was first issued for that attachment, so
        // the URL is not a durable capability. generate_media_image_token() reuses the
        // token already in force, which is what keeps this URL stable across the picker
        // listing and the featured-image fetch — and therefore cacheable by the browser.
        $proxy_url = rest_url(self::NAMESPACE . '/media/' . $media_id . '/image');
        $signed    = $this->generate_media_image_token($media_id);
        if (!empty($signed)) {
            $proxy_url = add_query_arg(
                array(
                    'wp2ai_token' => $signed['token'],
                    'exp'         => $signed['exp'],
                ),
                $proxy_url
            );
        }

        return array(
            'id'        => $media_id,
            'title'     => $post->post_title ?: $filename,
            'alt_text'  => ($alt !== '' && $alt !== false) ? (string) $alt : '',
            'caption'   => $post->post_excerpt ?: '',
            'url'       => $url,
            'proxy_url' => $proxy_url,
            'filename'  => $filename,
            'mime_type' => $mime,
            'width'     => isset($meta['width'])  ? (int) $meta['width']  : null,
            'height'    => isset($meta['height']) ? (int) $meta['height'] : null,
            'date'      => ($post->post_date_gmt && $post->post_date_gmt !== '0000-00-00 00:00:00') ? gmdate('c', (int) strtotime($post->post_date_gmt)) : null,
        );
    }

    /**
     * Resolves the Site Icon (favicon) attachment into a public proxy URL.
     *
     * Reads the attachment ID from the native `site_icon` option (an int, or an
     * empty string when no Site Icon is configured). When a valid ID is present,
     * builds the same proxy URL shape as format_media_item() but pointing at the
     * unauthenticated /image/public route so the app never needs a Bearer token.
     * Returns an empty string when no Site Icon is configured.
     *
     * @return string Public proxy URL, or empty string when no Site Icon is set.
     */
    private function get_site_icon_proxy_url()
    {
        $site_icon_id = (int) get_option('site_icon');
        if ($site_icon_id <= 0) {
            return '';
        }

        return rest_url(self::NAMESPACE . '/media/' . $site_icon_id . '/image/public');
    }

    /**
     * Proxy: streams the raw image binary for a media attachment.
     *
     * Reads the file via get_attached_file() and outputs it with the correct
     * Content-Type and CORS headers. This bypasses the Apache/Nginx static file
     * serving layer which does not add CORS headers to /wp-content/uploads/* files,
     * causing Image.network() to fail in Flutter web (cross-origin requests blocked).
     *
     * Flutter uses the proxy_url field from handle_get_media_item instead of url.
     *
     * @param WP_REST_Request $request
     */
    public function handle_get_media_image($request)
    {
        $media_id = (int) $request->get_param('media_id');
        $this->stream_media_image($media_id, $this->build_media_image_cache_header($request));
    }

    /**
     * Builds the Cache-Control header for the protected image proxy response.
     *
     * The response is private, not public: it is served against a credential, so no
     * shared cache (CDN, reverse proxy, corporate cache) has any business storing it
     * and handing it to a second visitor. Only the requesting browser may keep it.
     *
     * The freshness window is bounded by the credential rather than fixed at 24h:
     *
     *  - Signed-token path: max-age is what is actually left of the token, so the
     *    cached copy never outlives the URL that carries it. Floored at
     *    MEDIA_IMAGE_CACHE_MIN_MAX_AGE so a request landing in the last seconds of a
     *    token cannot produce max-age=0 or a negative value. In that narrow case
     *    the floor is the one moment max-age reaches past the token — harmless, since
     *    it only lets a client reuse bytes it already legitimately received, and it
     *    grants no new access: a refetch still has to present a valid token.
     *  - Bearer path: no exp is associated with the credential, and the callers are
     *    server-side (MCP). A short fixed value is enough there; 24h never was.
     *
     * The branch order mirrors verify_media_image_access() exactly — Authorization
     * header first, signed token otherwise — so the header always describes the
     * credential that actually let the request through.
     *
     * @param WP_REST_Request $request Incoming request.
     * @return string Cache-Control header value.
     */
    private function build_media_image_cache_header( $request )
    {
        $auth_header = $request->get_header('Authorization');
        if ( ! empty( $auth_header ) && 0 === strpos( $auth_header, 'Bearer ' ) ) {
            return 'private, max-age=' . self::MEDIA_IMAGE_CACHE_BEARER_MAX_AGE . ', immutable';
        }

        $remaining = (int) $request->get_param('exp') - time();
        $max_age   = max( $remaining, self::MEDIA_IMAGE_CACHE_MIN_MAX_AGE );

        return 'private, max-age=' . $max_age . ', immutable';
    }

    /**
     * Reads and streams the raw image binary for a media attachment.
     *
     * Shared by handle_get_media_image (Bearer or signed-token protected) and
     * handle_get_media_image_public (unauthenticated favicon endpoint). Emits the
     * correct Content-Type and CORS headers (allowing app.wp2ai.io and localhost),
     * then streams the file and terminates the request.
     *
     * The Cache-Control value is a parameter because the two callers have opposite
     * needs: the protected route serves against a credential and passes a private,
     * credential-bounded value from build_media_image_cache_header(), while the
     * favicon route serves a public image and keeps the long public default it has
     * always emitted. Nothing else about the streaming differs.
     *
     * @param int    $media_id      Attachment post ID.
     * @param string $cache_control Cache-Control header value. Defaults to the
     *                              public favicon policy, unchanged.
     */
    private function stream_media_image($media_id, $cache_control = 'public, max-age=86400, immutable')
    {
        $post = get_post($media_id);

        if (!$post || $post->post_type !== 'attachment') {
            status_header(404);
            exit;
        }

        $file = get_attached_file($media_id);
        if (!$file || !file_exists($file)) {
            // Fallback: redirect to the direct URL if file not on disk (CDN, remote storage)
            $url = wp_get_attachment_url($media_id);
            if ($url) {
                // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- $url comes from wp_get_attachment_url() for a $media_id already validated as an existing attachment above, never from request input; this branch exists precisely to redirect to a legitimate external host when the file is served from a CDN or an offload service, which is the one destination wp_safe_redirect() would refuse in favour of admin_url().
                wp_redirect($url, 302);
                exit;
            }
            status_header(404);
            exit;
        }

        $mime = $post->post_mime_type ?: mime_content_type($file) ?: 'application/octet-stream';

        // Determine allowed origin for CORS — see is_allowed_app_origin().
        $origin     = isset($_SERVER['HTTP_ORIGIN']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_ORIGIN'])) : '';
        $is_allowed = self::is_allowed_app_origin($origin);

        // Stream the file directly — bypasses WP_REST_Response JSON encoding
        status_header(200);
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . filesize($file));
        header('Cache-Control: ' . $cache_control);
        if ($is_allowed && !empty($origin)) {
            header('Access-Control-Allow-Origin: ' . $origin);
        }
        // Flush WP output buffers before streaming
        if (ob_get_level()) {
            ob_end_clean();
        }
        readfile($file); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
        exit;
    }

    /**
     * Public proxy: streams the raw image binary for a media attachment without
     * requiring the connector secret.
     *
     * Used to serve the site favicon (Site Icon), which is public by nature, so
     * the app can render it without a Bearer token. Reuses stream_media_image()
     * for the identical read/stream/CORS logic.
     *
     * @param WP_REST_Request $request
     */
    public function handle_get_media_image_public($request)
    {
        $media_id = (int) $request->get_param('media_id');
        $this->stream_media_image($media_id);
    }

    /**
     * Permission callback for the public favicon proxy: allows anyone, but only for the
     * attachment that is actually configured as the Site Icon.
     *
     * The route has always been meant for exactly one image, the favicon, which is
     * public by nature — that is the whole justification for serving it without a
     * connector secret. The permission callback was '__return_true' though, and the
     * handler streamed whichever numeric media_id the URL carried, so in practice the
     * route was an unauthenticated read primitive for every attachment on the site.
     * That is a real exposure rather than a theoretical one: stream_media_image() only
     * checks that the ID resolves to an existing attachment, never that its parent post
     * is published, so an image attached to a draft or a private post was readable by
     * anyone who guessed its ID — and attachment IDs are small sequential integers.
     *
     * Pinning the ID to get_option('site_icon') closes that without touching the favicon
     * use case, which is the only caller: get_site_icon_proxy_url() builds the URL from
     * the very same option, so a legitimate request matches by construction.
     *
     * A 404 rather than a 403, deliberately: "there is no public image here" is the
     * honest answer and it reveals nothing about whether the requested ID exists as an
     * attachment. It also covers the no-favicon case for free — the option is absent or
     * 0, nothing can match it, and every request to the route is refused.
     *
     * @param WP_REST_Request $request Incoming request.
     * @return true|WP_Error True when the request targets the Site Icon, WP_Error 404 otherwise.
     */
    public function verify_site_icon_request($request)
    {
        $media_id     = (int) $request->get_param('media_id');
        $site_icon_id = (int) get_option('site_icon');

        if ($site_icon_id <= 0 || $media_id !== $site_icon_id) {
            return new WP_Error(
                'wp2ai_not_site_icon',
                'No public image is available at this endpoint.',
                array('status' => 404)
            );
        }

        return true;
    }

    /**
     * Proxy: returns a single media attachment by ID.
     *
     * Bypasses /wp/v2/media which rejects our Bearer token because WordPress
     * attempts JWT/OAuth validation and fails with 401 — even for public attachments.
     * This endpoint uses our connector_secret auth and works for any attachment
     * regardless of the parent post status (draft, publish, private).
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function handle_get_media_item($request)
    {
        $media_id = (int) $request->get_param('media_id');
        $post     = get_post($media_id);

        if (!$post || $post->post_type !== 'attachment') {
            return $this->error_response('media_not_found', "Media attachment {$media_id} not found.", 404);
        }

        return new WP_REST_Response(array(
            'success' => true,
            'media'   => $this->format_media_item($post),
        ), 200);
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
     * POST /wp2ai/v1/move-section/{post_id}
     * Moves a block or full section within a Gutenberg post.
     * Atomic: parse_blocks → extract → reinsert → serialize_blocks → wp_update_post.
     * Produces a single revision.
     *
     * Body params:
     *   from   string  Heading text of the section to move (partial match accepted)
     *   to     string  Heading text of the destination block (INSERT BEFORE)
     *   scope  string  'block' = heading only | 'section' = heading + content until next same-level heading
     */
    public function handle_move_section($request)
    {
        $post_id = (int) $request->get_param('post_id');
        $body    = $request->get_json_params() ?? array();
        $from    = isset($body['from'])  ? sanitize_text_field($body['from'])  : '';
        $to      = isset($body['to'])    ? sanitize_text_field($body['to'])    : '';
        $scope   = isset($body['scope']) ? sanitize_text_field($body['scope']) : 'section';

        if (!$from || !$to) {
            return $this->error_response('missing_params', "'from' and 'to' heading texts are required.", 400);
        }
        if (!in_array($scope, array('block', 'section'), true)) {
            return $this->error_response('invalid_scope', "scope must be 'block' or 'section'.", 400);
        }

        $post = get_post($post_id);
        if (!$post) {
            return $this->error_response('post_not_found', "Post {$post_id} not found.", 404);
        }
        if (!function_exists('parse_blocks')) {
            return $this->error_response('gutenberg_unavailable', 'parse_blocks() not available.', 500);
        }

        $blocks   = parse_blocks($post->post_content);
        $n        = count($blocks);
        $from_idx = null;
        $to_idx   = null;
        $from_level = null;

        // ── Find from and to block indices ──────────────────────────────────
        for ($i = 0; $i < $n; $i++) {
            $block = $blocks[$i];
            if ($block['blockName'] !== 'core/heading') continue;

            $text = wp_strip_all_tags(render_block($block));

            if ($from_idx === null && stripos($text, $from) !== false) {
                $from_idx   = $i;
                $from_level = isset($block['attrs']['level']) ? (int) $block['attrs']['level'] : 2;
            }
            if ($to_idx === null && stripos($text, $to) !== false) {
                $to_idx = $i;
            }
            if ($from_idx !== null && $to_idx !== null) break;
        }

        if ($from_idx === null) {
            return $this->error_response('from_not_found', "Could not find heading matching '{$from}'.", 404);
        }
        if ($to_idx === null) {
            return $this->error_response('to_not_found', "Could not find heading matching '{$to}'.", 404);
        }
        if ($from_idx === $to_idx) {
            return $this->error_response('same_block', "'from' and 'to' resolve to the same block.", 400);
        }

        // ── Determine the range of blocks to move ───────────────────────────
        $move_end = $from_idx; // inclusive end index of blocks to extract

        if ($scope === 'section') {
            // Collect all blocks after the heading until next heading of same or higher level
            for ($i = $from_idx + 1; $i < $n; $i++) {
                $b = $blocks[$i];
                if ($b['blockName'] === 'core/heading') {
                    $lvl = isset($b['attrs']['level']) ? (int) $b['attrs']['level'] : 2;
                    if ($lvl <= $from_level) break;
                }
                $move_end = $i;
            }
        }

        // ── Extract blocks to move ───────────────────────────────────────────
        $moving_blocks = array_slice($blocks, $from_idx, $move_end - $from_idx + 1);

        // ── Rebuild block list without the extracted blocks ──────────────────
        $remaining = array_values(array_merge(
            array_slice($blocks, 0, $from_idx),
            array_slice($blocks, $move_end + 1)
        ));

        // ── Find to_idx in the remaining array ───────────────────────────────
        // to_idx may have shifted if from_idx < to_idx
        $to_text      = strtolower($to);
        $new_to_idx   = null;
        foreach ($remaining as $idx => $block) {
            if ($block['blockName'] !== 'core/heading') continue;
            $text = strtolower(wp_strip_all_tags(render_block($block)));
            if (stripos($text, $to_text) !== false) {
                $new_to_idx = $idx;
                break;
            }
        }

        if ($new_to_idx === null) {
            return $this->error_response('to_not_found_after_extract', "Could not locate '{$to}' after extracting the source section.", 404);
        }

        // ── Insert extracted blocks before the to block ──────────────────────
        $final_blocks = array_values(array_merge(
            array_slice($remaining, 0, $new_to_idx),
            $moving_blocks,
            array_slice($remaining, $new_to_idx)
        ));

        $new_content = serialize_blocks($final_blocks);

        // ── Save ─────────────────────────────────────────────────────────────
        self::$wp2ai_saving = true;
        kses_remove_filters();
        wp_update_post(array(
            'ID'           => $post_id,
            'post_content' => $new_content,
        ));
        kses_init_filters();
        self::$wp2ai_saving = false;

        return new WP_REST_Response(array(
            'success'       => true,
            'post_id'       => $post_id,
            'from'          => $from,
            'to'            => $to,
            'scope'         => $scope,
            'blocks_moved'  => count($moving_blocks),
        ), 200);
    }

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
     */
    public function handle_manage_term($request)
    {
        $body      = $request->get_json_params() ?? array();
        $operation = isset($body['operation']) ? sanitize_text_field($body['operation']) : '';
        $taxonomy  = isset($body['taxonomy'])  ? sanitize_key($body['taxonomy'])         : '';

        if (!in_array($operation, array('create', 'rename', 'delete'), true)) {
            return $this->error_response('invalid_operation', "operation must be 'create', 'rename', or 'delete'.", 400);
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
                    'name'        => $term->name,
                    'slug'        => $term->slug,
                    'description' => $term->description,
                    'parent'      => (int) $term->parent,
                    'count'       => (int) $term->count,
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

            $old_name = $term->name;
            $result   = wp_update_term($term_id, $taxonomy, array('name' => $new_name));

            if (is_wp_error($result)) {
                return $this->error_response('term_error', $result->get_error_message(), 400);
            }

            return new WP_REST_Response(array(
                'success'   => true,
                'operation' => 'rename',
                'taxonomy'  => $taxonomy,
                'term'      => array(
                    'id'       => $term_id,
                    'old_name' => $old_name,
                    'new_name' => $new_name,
                    'slug'     => get_term($term_id, $taxonomy)->slug,
                    'count'    => (int) $term->count,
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

            $term_name  = $term->name;
            $post_count = (int) $term->count;

            $result = wp_delete_term($term_id, $taxonomy);

            if (is_wp_error($result)) {
                return $this->error_response('term_error', $result->get_error_message(), 400);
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
            ), 200);
        }

        return $this->error_response('unknown_error', 'Unexpected error.', 500);
    }

    public function handle_get_media_list($request)
    {
        $search    = sanitize_text_field((string) ($request->get_param('search')    ?? ''));
        $per_page  = min(100, max(1, (int) ($request->get_param('per_page')         ?? 20)));
        $page      = max(1, (int) ($request->get_param('page')                      ?? 1));
        $mime_type = sanitize_text_field((string) ($request->get_param('mime_type') ?? ''));

        $args = array(
            'post_type'      => 'attachment',
            'post_status'    => 'inherit',
            'posts_per_page' => $per_page,
            'paged'          => $page,
            'orderby'        => 'date',
            'order'          => 'DESC',
        );

        if (!empty($search)) {
            $args['s'] = $search;
        }

        // mime_type filter: accept 'image', 'image/jpeg', 'video', etc.
        if (!empty($mime_type)) {
            // If no slash, treat as a type prefix (e.g. 'image' → 'image/%')
            $args['post_mime_type'] = strpos($mime_type, '/') !== false
                ? $mime_type
                : $mime_type . '/';
        }

        $query = new WP_Query($args);
        $items = array();

        foreach ($query->posts as $post) {
            $items[] = $this->format_media_item($post);
        }

        $total      = (int) $query->found_posts;
        $total_pages = (int) $query->max_num_pages;

        return new WP_REST_Response(array(
            'success'     => true,
            'media'       => $items,
            'count'       => count($items),
            'total'       => $total,
            'page'        => $page,
            'per_page'    => $per_page,
            'total_pages' => $total_pages,
            'has_more'    => $page < $total_pages,
        ), 200);
    }

    // ─── Endpoint: update-media ──────────────────────────────────────────────

    public function handle_update_media($request)
    {
        $media_id = (int) $request->get_param('media_id');
        $post     = get_post($media_id);

        if (!$post || $post->post_type !== 'attachment') {
            return $this->error_response('media_not_found', "Media attachment {$media_id} not found.", 404);
        }

        $body        = $request->get_json_params() ?? array();
        $alt_text    = isset($body['alt_text'])    ? sanitize_text_field((string) $body['alt_text'])    : null;
        $title       = isset($body['title'])       ? sanitize_text_field((string) $body['title'])       : null;
        $caption     = isset($body['caption'])     ? wp_kses_post((string) $body['caption'])            : null;
        $description = isset($body['description']) ? wp_kses_post((string) $body['description'])        : null;

        if ($alt_text === null && $title === null && $caption === null && $description === null) {
            return $this->error_response('nothing_to_update', 'Provide at least one of: alt_text, title, caption, description.', 400);
        }

        // Capture current media field values before modification — used by MCP
        // to populate action_logs.snapshot_before for rollback.
        $snapshot_before = array();
        if ($alt_text    !== null) $snapshot_before['alt_text']    = (string) get_post_meta($media_id, '_wp_attachment_image_alt', true);
        if ($title       !== null) $snapshot_before['title']       = $post->post_title;
        if ($caption     !== null) $snapshot_before['caption']     = $post->post_excerpt;
        if ($description !== null) $snapshot_before['description'] = $post->post_content;

        $applied = array();

        // Update alt_text — stored as post meta, not post field
        if ($alt_text !== null) {
            update_post_meta($media_id, '_wp_attachment_image_alt', $alt_text);
            $applied['alt_text'] = $alt_text;
        }

        // Update post fields (title, caption, description) if provided
        $update_args = array('ID' => $media_id);
        if ($title !== null)       { $update_args['post_title']   = $title;       $applied['title']       = $title; }
        if ($caption !== null)     { $update_args['post_excerpt'] = $caption;     $applied['caption']     = $caption; }
        if ($description !== null) { $update_args['post_content'] = $description; $applied['description'] = $description; }

        if (count($update_args) > 1) {
            $result = wp_update_post($update_args, true);
            if (is_wp_error($result)) {
                return $this->error_response('update_failed', $result->get_error_message(), 500);
            }
        }

        // Return the current state of the attachment after update
        $updated_post = get_post($media_id);
        return new WP_REST_Response(array(
            'success'         => true,
            'media_id'        => $media_id,
            'applied'         => $applied,
            // Pre-action field values — stored by MCP in action_logs.snapshot_before
            // so this action can be rolled back without a WP revision.
            'snapshot_before' => ! empty($snapshot_before) ? $snapshot_before : null,
            'current'         => array(
                'alt_text'    => get_post_meta($media_id, '_wp_attachment_image_alt', true) ?: '',
                'title'       => $updated_post->post_title,
                'caption'     => $updated_post->post_excerpt,
                'description' => $updated_post->post_content,
                'url'         => wp_get_attachment_url($media_id),
            ),
        ), 200);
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
                return array('id' => (int) $t->term_id, 'name' => $t->name, 'slug' => $t->slug, 'count' => (int) $t->count);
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
            return $this->error_response('no_taxonomies', 'Provide categories, tags, or a taxonomy + terms pair.', 400);
        }

        $result = array('success' => true, 'wp_post_id' => $post_id, 'mode' => $replace ? 'replace' : 'add', 'applied' => array());

        // Capture current taxonomy state before any changes — used by MCP to
        // populate action_logs.snapshot_before for rollback.
        $snapshot_before = array();
        $snapshot_tax_slugs = array();
        if ($categories !== null) $snapshot_tax_slugs[] = 'category';
        if ($tags !== null)       $snapshot_tax_slugs[] = 'post_tag';
        if ($taxonomy !== null)   $snapshot_tax_slugs[] = $taxonomy;
        foreach ($snapshot_tax_slugs as $tax_slug) {
            $current = wp_get_post_terms($post_id, $tax_slug, array('fields' => 'ids'));
            $snapshot_before[$tax_slug] = is_array($current) ? array_map('intval', $current) : array();
        }

        // Resolve term input → array of ['id', 'name', 'created'] objects.
        // Accepts int IDs or string names — creates new terms if a string name is not found.
        $resolve_terms = function($terms, $taxonomy) {
            $resolved = array();
            foreach ($terms as $term) {
                if (is_int($term) || (is_string($term) && ctype_digit($term))) {
                    $t = get_term((int) $term, $taxonomy);
                    if ($t && !is_wp_error($t)) {
                        $resolved[] = array('id' => (int) $t->term_id, 'name' => $t->name, 'created' => false);
                    }
                } elseif (is_string($term) && !empty(trim($term))) {
                    $existing = get_term_by('name', trim($term), $taxonomy);
                    if ($existing && !is_wp_error($existing)) {
                        $resolved[] = array('id' => (int) $existing->term_id, 'name' => $existing->name, 'created' => false);
                    } else {
                        $created = wp_insert_term(sanitize_text_field(trim($term)), $taxonomy);
                        if (!is_wp_error($created)) {
                            $new_term   = get_term((int) $created['term_id'], $taxonomy);
                            $resolved[] = array('id' => (int) $created['term_id'], 'name' => $new_term ? $new_term->name : trim($term), 'created' => true);
                        }
                    }
                }
            }
            return $resolved;
        };

        // Build and apply a taxonomy assignment.
        // In ADD mode: merges incoming terms with existing ones (safe default).
        // In REPLACE mode: overwrites completely.
        // Returns a delta array: { added, kept, removed } for audit visibility.
        $apply_taxonomy = function($new_input, $tax_slug, $is_category = false) use ($replace, $resolve_terms, $post_id) {
            // Read current state
            $current_terms   = wp_get_post_terms($post_id, $tax_slug, array('fields' => 'all'));
            $current_ids     = is_array($current_terms) ? array_map(function($t) { return (int) $t->term_id; }, $current_terms) : array();
            $current_names   = is_array($current_terms) ? array_column(array_map(function($t) { return array('id' => (int)$t->term_id, 'name' => $t->name); }, $current_terms), 'name', 'id') : array();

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
                wp_set_post_categories($post_id, $final_ids);
            } else {
                wp_set_post_terms($post_id, $final_ids, $tax_slug);
            }

            // Build delta for response
            $added_ids   = array_values(array_diff($incoming_ids, $current_ids));
            $removed_ids = $replace ? array_values(array_diff($current_ids, $incoming_ids)) : array();
            $kept_ids    = array_values(array_intersect($current_ids, $final_ids));

            $id_to_name = function($id) use ($tax_slug, $current_names, $resolved) {
                if (isset($current_names[$id])) return array('id' => $id, 'name' => $current_names[$id]);
                foreach ($resolved as $r) { if ($r['id'] === $id) return array('id' => $id, 'name' => $r['name']); }
                $t = get_term($id, $tax_slug);
                return array('id' => $id, 'name' => ($t && !is_wp_error($t)) ? $t->name : "term_{$id}");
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
            $result['applied']['category'] = $apply_taxonomy($categories, 'category', true);
        }

        if ($tags !== null) {
            $result['applied']['post_tag'] = $apply_taxonomy($tags, 'post_tag', false);
        }

        // Attach snapshot_before so the MCP can persist it in action_logs.
        $result['snapshot_before'] = ! empty($snapshot_before) ? $snapshot_before : null;

        return new WP_REST_Response($result, 200);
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
        $title          = isset($body['title'])     ? sanitize_text_field((string) $body['title']) : '';
        $post_type      = isset($body['post_type']) ? sanitize_key((string) $body['post_type'])    : 'post';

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
            // Minimal Gutenberg placeholder so get_blocks detects editor_type=gutenberg
            // on the new empty post. Without this WordPress has no block markers and
            // reports Classic Editor, causing the AI to use replace_all.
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

        return new WP_REST_Response(array(
            'success'        => true,
            'wp_post_id'     => (int) $new_post_id,
            'post_title'     => $new_post['post_title'],
            'post_type'      => $new_post['post_type'],
            'source_post_id' => $source_post_id ?: null,
            'preview_url'    => get_preview_post_link($new_post_id),
        ), 201);
    }

    // ─── Endpoint: write-section ─────────────────────────────────────────────

    /**
     * Appends or inserts an HTML section into a draft post.
     *
     * Designed for progressive long-form writing: the AI calls this multiple times
     * to build a full article section by section. Only operates on draft posts
     * to prevent accidental modification of live content.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function handle_write_section($request)
    {
        $post_id = (int) $request->get_param('post_id');
        $post    = get_post($post_id);

        if (!$post) {
            return $this->error_response('post_not_found', "Post {$post_id} not found.", 404);
        }

        // Safety: only allow writes to draft posts
        if ($post->post_status !== 'draft') {
            return $this->error_response(
                'not_a_draft',
                "Post {$post_id} is not a draft (status: {$post->post_status}). Use create-draft first.",
                400
            );
        }

        $body     = $request->get_json_params() ?? array();
        $html     = isset($body['html']) ? wp_kses_post((string) $body['html']) : '';
        $position = isset($body['position']) ? $body['position'] : 'append';

        if (empty($html)) {
            return $this->error_response('no_content', 'html field is required.', 400);
        }

        $current_content = (string) $post->post_content;

        // Determine where to insert the section
        if ($position === 'prepend') {
            $new_content = $html . "\n\n" . $current_content;
        } elseif (is_int($position) && $position > 0) {
            // Insert after the Nth heading (1-indexed)
            $new_content = $this->insert_after_nth_heading($current_content, $html, (int) $position);
        } else {
            // Default: append
            $new_content = $current_content . "\n\n" . $html;
        }

        $update_result = wp_update_post(array(
            'ID'           => $post_id,
            'post_content' => $new_content,
        ), true);

        if (is_wp_error($update_result)) {
            return $this->error_response('write_failed', $update_result->get_error_message(), 500);
        }

        // Count sections (H2 headings) for progress feedback
        $section_count = substr_count($new_content, '<h2');

        return new WP_REST_Response(array(
            'success'       => true,
            'wp_post_id'    => $post_id,
            'sections'      => $section_count,
            'word_count'    => str_word_count(wp_strip_all_tags($new_content)),
            'position'      => $position,
            'preview_url'   => get_preview_post_link($post_id),
        ), 200);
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
     * @param string $new_content  Replacement HTML content.
     * @return array ['success' => bool, 'content' => string, 'reason' => string]
     */
    private function patch_gutenberg_block($post_content, $block_id, $new_content)
    {
        if (!function_exists('parse_blocks')) {
            return array('success' => false, 'reason' => 'parse_blocks not available');
        }

        $blocks = parse_blocks($post_content);
        $found  = false;
        $this->replace_gutenberg_block($blocks, $block_id, $new_content, $found);

        if (!$found) {
            return array('success' => false, 'reason' => "block_id '{$block_id}' not found in post_content");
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
     *      → replaces block['innerHTML'] with new_content
     *   2. Array-item ID: block['attrs']['questions'][i]['id'] (or similar) matches block_id
     *      → updates ONLY the item's content field in attrs JSON
     *      → innerHTML is intentionally left untouched: WordPress/RankMath re-serialize it
     *        on the next save_post hook, which is more reliable than manual HTML patching
     *        and avoids artefacts from concurrent wp_update_post calls.
     *      → covers RankMath FAQ (attrs.questions), Kadence accordion (attrs.items), etc.
     *
     * @param array  &$blocks      Blocks array (passed by reference).
     * @param string  $block_id    Target block ID/anchor or item ID.
     * @param string  $new_content Replacement content.
     * @param bool   &$found       Set to true when a match is found.
     */
    private function replace_gutenberg_block(&$blocks, $block_id, $new_content, &$found)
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
                $block['innerHTML'] = $new_content;
                // Also update innerContent (first text node carries the HTML in WP parser)
                if (!empty($block['innerContent'])) {
                    $block['innerContent'][0] = $new_content;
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
     * Replaces a content block in Classic Editor post_content using a raw anchor.
     *
     * Normalizes both the anchor and the raw content before matching to handle
     * entity encoding and whitespace differences. Refuses to apply if multiple
     * matches are found (ambiguity guard).
     *
     * Matching strategy: find the anchor text in the raw content, then replace
     * the containing block (heading + following content up to next heading).
     *
     * @param string $post_content Current post_content.
     * @param string $anchor       Raw HTML anchor string to locate.
     * @param string $new_content  Replacement HTML.
     * @return array ['success' => bool, 'content' => string, 'reason' => string]
     */
    /**
     * Gutenberg-aware anchor INSERT: inserts new_content before the block
     * containing the anchor heading, using parse_blocks() / serialize_blocks()
     * so block comment boundaries are never broken.
     *
     * The anchor is a GPS reference point — the anchor block and all content
     * after it are preserved intact. new_content is inserted before the first
     * top-level block whose serialized HTML contains the anchor text.
     *
     * @param string $post_content Gutenberg post_content.
     * @param string $anchor       Raw heading HTML to locate (e.g. <h2 class="wp-block-heading">…</h2>).
     * @param string $new_content  HTML to insert before the anchor block.
     * @return array ['success' => bool, 'content' => string, 'reason' => string]
     */
    private function patch_gutenberg_anchor($post_content, $anchor, $new_content)
    {
        $anchor_text = wp_strip_all_tags($anchor);
        if (strlen(trim($anchor_text)) < 5) {
            return array('success' => false, 'reason' => 'anchor text too short');
        }

        $blocks       = parse_blocks($post_content);
        $insert_index = null;

        foreach ($blocks as $i => $block) {
            // Check if this block's serialized HTML contains the anchor heading text.
            $serialized = serialize_block($block);
            $block_text = wp_strip_all_tags($serialized);
            if (false !== strpos(strtolower($block_text), strtolower($anchor_text))) {
                $insert_index = $i;
                break;
            }
        }

        if ($insert_index === null) {
            return array('success' => false, 'reason' => 'anchor block not found in Gutenberg block tree');
        }

        // Parse new_content as blocks so it serializes cleanly with proper separators.
        $new_blocks = parse_blocks($new_content);

        // Build the new block list: blocks before anchor, new blocks, anchor + rest.
        $before   = array_slice($blocks, 0, $insert_index);
        $after    = array_slice($blocks, $insert_index);
        $combined = array_merge($before, $new_blocks, $after);

        // serialize_blocks() adds \n\n between blocks — Gutenberg editor requirement.
        $patched = serialize_blocks($combined);

        return array('success' => true, 'content' => $patched);
    }

    private function patch_classic_anchor($post_content, $anchor, $new_content, $mode = 'replace')
    {
        // Normalize both sides for robust matching
        $norm_anchor  = $this->normalize_for_matching($anchor);
        $norm_content = $this->normalize_for_matching($post_content);

        if (strlen($norm_anchor) < 8) {
            return array('success' => false, 'reason' => 'anchor too short — ambiguity risk');
        }

        $count = substr_count($norm_content, $norm_anchor);
        if ($count === 0) {
            return array('success' => false, 'reason' => 'anchor not found in post_content');
        }
        if ($count > 1) {
            return array('success' => false, 'reason' => "anchor appears {$count} times — ambiguous, use a more specific anchor");
        }

        // Find the anchor position in the original (non-normalized) content.
        // Use a loose search: strip_tags the anchor and search for the plain text.
        $anchor_text = wp_strip_all_tags($anchor);
        $pos         = strpos($post_content, $anchor_text);

        if ($pos === false) {
            return array('success' => false, 'reason' => 'anchor text not found in raw content');
        }

        // Find the heading tag matching the anchor text
        if (preg_match('/<h([1-6])[^>]*>' . preg_quote($anchor_text, '/') . '<\/h\1>/is', $post_content, $m, PREG_OFFSET_CAPTURE)) {
            $start   = $m[0][1];
            $heading = $m[0][0];
            $level   = $m[1][0];

            // Find the Gutenberg block opening comment immediately before the <h> tag.
            // Used in both INSERT and REPLACE modes to cleanly handle block boundaries.
            $prefix_before_heading = substr($post_content, 0, $start);
            $block_comment_start   = $start;
            if (preg_match('/<!--\s+wp:[^\-]*?-->\s*$/s', $prefix_before_heading, $bm, PREG_OFFSET_CAPTURE)) {
                $block_comment_start = $bm[0][1];
            }

            if ($mode === 'insert') {
                // INSERT mode — GPS anchor: new_content is inserted BEFORE the anchor
                // block comment. The anchor heading and all content after it are
                // preserved intact. The anchor is a reference point, not a target.
                $patched = substr($post_content, 0, $block_comment_start)
                         . $new_content . "\n\n"
                         . substr($post_content, $block_comment_start);
                return array('success' => true, 'content' => $patched);
            }

            // REPLACE mode — structural conclusion: replace from the block comment
            // through the anchor section content up to the next same-level heading.
            $start = $block_comment_start;

            // $after starts after the actual heading tag end.
            $heading_tag_end = $m[0][1] + strlen($m[0][0]);
            $after   = substr($post_content, $heading_tag_end);
            if (preg_match('/<h[1-' . $level . '][^>]*>/i', $after, $next_m, PREG_OFFSET_CAPTURE)) {
                $end_offset = $next_m[0][1];
                // Step back to preserve the next heading's block opening comment.
                $after_prefix = substr($after, 0, $end_offset);
                if (preg_match('/<!--\s+wp:[^\-]*?-->\s*$/s', $after_prefix, $bc, PREG_OFFSET_CAPTURE)) {
                    $end_offset = $bc[0][1];
                }
                $patched = substr($post_content, 0, $start)
                         . $new_content
                         . substr($after, $end_offset);
            } else {
                // No following heading — replace to end of content
                $patched = substr($post_content, 0, $start) . $new_content;
            }
            return array('success' => true, 'content' => $patched);
        }

        return array('success' => false, 'reason' => 'could not locate heading boundaries in post_content');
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

    /**
     * Inserts HTML content after the Nth H2 heading in post_content.
     *
     * Used by handle_write_section when position is a positive integer.
     * Falls back to appending if fewer than N headings exist.
     *
     * @param string $content   Current post_content.
     * @param string $html      HTML to insert.
     * @param int    $after_nth Insert after the Nth H2 (1-indexed).
     * @return string Modified content.
     */
    private function insert_after_nth_heading($content, $html, $after_nth)
    {
        $count  = 0;
        $offset = 0;
        $result = $content;

        while (preg_match('/<\/h2>/i', $result, $m, PREG_OFFSET_CAPTURE, $offset)) {
            $count++;
            $end_pos = $m[0][1] + strlen($m[0][0]);
            if ($count === $after_nth) {
                $result = substr($result, 0, $end_pos) . "\n\n" . $html . substr($result, $end_pos);
                return $result;
            }
            $offset = $end_pos;
        }

        // Fewer than N headings — append
        return $result . "\n\n" . $html;
    }

    // ─── Taxonomy helpers ────────────────────────────────────────────────────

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
     * Returns the count of non-default categories assigned to a post.
     *
     * @param int $post_id WordPress post ID.
     * @return int
     */
    /**
     * Extracts internal links from post content and resolves their publication
     * status via url_to_postid() + get_post_status() — zero HTTP requests.
     *
     * Returns a partial links_cache array covering internal URLs only:
     *   status 200 → published and live
     *   status 1   → draft / pending / private / future — not broken, not public yet
     *
     * External links are NOT included — evaluate_content handles those via HTTP HEAD.
     * Trashed posts are excluded so HTTP check can flag them as broken (they 404 publicly).
     * Archives, taxonomies, and URLs not mapping to a post (url_to_postid() = 0) are
     * also excluded — evaluate_content handles them via HTTP.
     *
     * @param  string $content_raw Raw post HTML (post_content field).
     * @return array[] Array of { url, status, checked_at } entries.
     */
    private function extract_internal_link_statuses( $content_raw ) {
        $site_host = wp_parse_url( get_site_url(), PHP_URL_HOST );
        if ( empty( $site_host ) || empty( $content_raw ) ) {
            return array();
        }

        // Extract all href values from raw HTML.
        preg_match_all( '/href=[\'"][^\'">]*[\'"]/', $content_raw, $raw_matches );
        if ( empty( $raw_matches[0] ) ) {
            return array();
        }

        $now    = gmdate( 'c' );
        $result = array();
        $seen   = array();

        foreach ( $raw_matches[0] as $attr ) {
            // Strip href=" prefix and trailing quote.
            $href = preg_replace( '/^href=["\']/', '', $attr );
            $href = rtrim( $href, '"\'' );
            $href = trim( $href );

            if ( empty( $href )
                || strpos( $href, '#' ) === 0
                || strpos( $href, 'mailto:' ) === 0
                || strpos( $href, 'tel:' ) === 0
            ) {
                continue;
            }

            // Resolve relative URLs to absolute.
            if ( strpos( $href, 'http' ) !== 0 ) {
                $href = rtrim( get_site_url(), '/' ) . '/' . ltrim( $href, '/' );
            }

            // Skip external links — evaluate_content handles those via HTTP.
            $link_host = wp_parse_url( $href, PHP_URL_HOST );
            if ( $link_host !== $site_host ) {
                continue;
            }

            // Deduplicate within the same post.
            if ( isset( $seen[ $href ] ) ) {
                continue;
            }
            $seen[ $href ] = true;

            // Resolve the internal URL to a WordPress post/page using get_page_by_path().
            // Unlike url_to_postid() which only returns published posts, get_page_by_path()
            // queries post_name without filtering by post_status — covers all statuses
            // including draft, pending, private, future, in one call.
            // The path (without domain) is passed directly — handles hierarchical slugs
            // like /parent/child/ correctly, unlike a slug-only approach.
            $path = trim( wp_parse_url( $href, PHP_URL_PATH ), '/' );
            if ( empty( $path ) ) {
                continue; // Home page or malformed URL — skip.
            }

            $matched = get_page_by_path( $path, OBJECT, array( 'post', 'page' ) );

            if ( ! $matched ) {
                // No WordPress post/page at this path.
                // Could be a taxonomy, archive, or genuinely missing page → HTTP check.
                continue;
            }

            $post_status = $matched->post_status;

            if ( $post_status === 'publish' ) {
                // Published: known-good, no HTTP check needed.
                $result[] = array( 'url' => $href, 'status' => 200, 'checked_at' => $now );
            } elseif ( in_array( $post_status, array( 'draft', 'pending', 'private', 'future' ), true ) ) {
                // Non-public: sentinel 1 = not broken, just not yet published.
                // evaluate_content will skip HTTP check for status 1 entries.
                $result[] = array( 'url' => $href, 'status' => 1, 'checked_at' => $now );
            }
            // 'trash' and other edge statuses → excluded so HTTP check can flag them.
        }

        return $result;
    }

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
     *   2. scrape_post_seo()   — wp_remote_get on front-end URL, parses HTML head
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
                "Post {$post_id} is a WP revision (parent: {$parent_id}). Sync the parent post instead.",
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
        // For draft posts, scraping the rendered URL is not possible (requires
        // authentication). Instead, the values are those step 1 just resolved
        // and sent — resolve_post_seo(), the same reader, the same sources —
        // taken from $this->resolved_seo rather than read a second time.
        // Sources are not part of a seo_only push: upsert_wp_posts ignores
        // them there, and step 1 has already stored them for this post.
        $post        = get_post($post_id);
        $is_draft    = $post && in_array($post->post_status, array('draft', 'trash', 'pending', 'private'), true);

        if ($is_draft) {
            $seo = isset($this->resolved_seo[$post_id]) ? $this->resolved_seo[$post_id] : null;

            if (null !== $seo && (null !== $seo['seo_title'] || null !== $seo['seo_description'])) {
                $seo_data = array(
                    'wp_post_id'      => $post_id,
                    'seo_title'       => $seo['seo_title'],
                    'seo_description' => $seo['seo_description'],
                    'canonical'       => null,
                    'robots'          => null,
                );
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
                    'reason'  => 'draft_no_seo_meta',
                ), 200);
            }
        } else {
            $seo_data = $this->scrape_post_seo_guarded($post_id);
        }

        if (empty($seo_data)) {
            // Sync succeeded but scraping failed — not a hard error.
            // The batch cron will retry on next cycle.
            //
            // Queued here rather than at step 1, which is the only reason this
            // request may leave the post in the queue at all: nothing scraped it,
            // so the retry this comment promises still has to happen. Every path
            // that does scrape the post leaves the queue untouched.
            $this->enqueue_seo_scrape(array($post_id));

            return new WP_REST_Response(array(
                'synced'  => true,
                'scraped' => false,
                'reason'  => 'scrape_failed',
            ), 200);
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
                'reason'  => 'seo_push_failed',
            ), 200);
        }

        return new WP_REST_Response(array(
            'synced'          => true,
            'scraped'         => true,
            'wp_post_id'      => $post_id,
            'seo_title'       => $seo_data['seo_title'],
            'seo_description' => $seo_data['seo_description'],
            'canonical'       => $seo_data['canonical'],
            'robots'          => $seo_data['robots'],
        ), 200);
    }

    // ─── Endpoint: upload-from-url ────────────────────────────────────────────

    /**
     * Downloads a remote file and adds it to the WordPress media library.
     * Uses download_url() + media_handle_sideload() — no re-encoding, quality preserved.
     * Called by MCP upload_media_from_url tool.
     *
     * Body params: url (required), title, alt_text, caption, description (optional).
     */
    public function handle_upload_media_from_url( $request ) {
        // Load WordPress admin file/media helpers — not available on REST bootstrap.
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        $url = sanitize_url( trim( $request->get_param( 'url' ) ?? '' ) );
        if ( empty( $url ) || ! filter_var( $url, FILTER_VALIDATE_URL ) ) {
            return $this->error_response( 'missing_url', 'url parameter is required and must be a valid URL.' );
        }

        // Optional metadata fields.
        $title       = sanitize_text_field( $request->get_param( 'title' )       ?? '' );
        $alt_text    = sanitize_text_field( $request->get_param( 'alt_text' )    ?? '' );
        $caption     = sanitize_text_field( $request->get_param( 'caption' )     ?? '' );
        $description = sanitize_text_field( $request->get_param( 'description' ) ?? '' );

        // Download the remote file to a WordPress temp location.
        $tmp = download_url( $url, 30 );
        if ( is_wp_error( $tmp ) ) {
            return $this->error_response( 'download_failed', 'Could not download URL: ' . $tmp->get_error_message() );
        }

        // Build file array for sideload — infer filename from URL path.
        $url_path = wp_parse_url( $url, PHP_URL_PATH ) ?: '';
        $filename  = sanitize_file_name( basename( $url_path ) ?: ( 'upload-' . time() ) );

        $file_array = array(
            'name'     => $filename,
            'tmp_name' => $tmp,
        );

        // media_handle_sideload: moves temp file → /wp-content/uploads/, creates
        // the attachment post, and generates sub-sizes (thumbnail, medium, etc.).
        $attachment_id = media_handle_sideload( $file_array, 0, ! empty( $title ) ? $title : null );

        // Always clean up temp file, whether sideload succeeded or not.
        wp_delete_file( $tmp );

        if ( is_wp_error( $attachment_id ) ) {
            return $this->error_response( 'sideload_failed', 'Sideload failed: ' . $attachment_id->get_error_message() );
        }

        // Apply optional metadata after attachment is created.
        if ( ! empty( $alt_text ) ) {
            update_post_meta( $attachment_id, '_wp_attachment_image_alt', $alt_text );
        }
        if ( ! empty( $caption ) || ! empty( $description ) ) {
            $update_args = array( 'ID' => $attachment_id );
            if ( ! empty( $caption ) )     $update_args['post_excerpt'] = $caption;
            if ( ! empty( $description ) ) $update_args['post_content'] = $description;
            wp_update_post( $update_args );
        }

        $post = get_post( $attachment_id );

        return new WP_REST_Response( array(
            'success'       => true,
            'attachment_id' => $attachment_id,
            'media'         => $this->format_media_item( $post ),
        ), 200 );
    }

    // ─── Endpoint: upload (base64) ────────────────────────────────────────────

    /**
     * Uploads an image provided as a base64-encoded string to the media library.
     * Decodes the base64 data, writes to a temp file, then calls media_handle_sideload.
     * Called by MCP upload_media tool (AI-first flow: user gives image → AI uploads).
     *
     * Body params: data (base64, required), filename (required), mime_type (required),
     *              title, alt_text, caption, description (optional).
     */
    public function handle_upload_media( $request ) {
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        $allowed_mime_types = array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/svg+xml' );

        // Detect upload mode: multipart/form-data (binary) or application/json (base64).
        // Multipart path is preferred — PHP handles the file natively via $_FILES,
        // no base64 decode needed, and file size on the wire is ~25% smaller.
        $content_type = isset( $_SERVER['CONTENT_TYPE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['CONTENT_TYPE'] ) ) : '';
        $is_multipart = ( strpos( $content_type, 'multipart/form-data' ) !== false );

        if ( $is_multipart ) {
            // ── Binary multipart path ──────────────────────────────────────────
            // The MCP server decodes base64 to binary and sends it as FormData.
            // PHP receives a real uploaded file via $_FILES — no decode step needed.

            // No nonce: this is a machine-to-machine REST route, not a browser form.
            // The route's permission_callback is verify_connector_secret(), which
            // authenticates the caller against the connector secret stored at pairing
            // time before this handler ever runs. A nonce would be meaningless here —
            // there is no logged-in session and no cookie to protect against CSRF.
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Authenticated by verify_connector_secret() on the route.
            if ( empty( $_FILES['file'] ) || ! isset( $_FILES['file']['error'] ) || $_FILES['file']['error'] !== UPLOAD_ERR_OK ) {
                // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Authenticated by verify_connector_secret(); the value is a PHP UPLOAD_ERR_* integer constant set by PHP itself, not caller input.
                $upload_error = isset( $_FILES['file']['error'] ) ? $_FILES['file']['error'] : 'missing';
                return $this->error_response(
                    'missing_file',
                    'No valid file in multipart upload. PHP upload error code: ' . $upload_error
                );
            }

            // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Authenticated by verify_connector_secret(); the raw upload array goes to media_handle_sideload(), and every field read from it here is sanitized at the point of use just below.
            $file_data = $_FILES['file'];

            // Validate MIME type against the uploaded file.
            $mime_type = sanitize_text_field( $request->get_param( 'mime_type' ) ?? $file_data['type'] ?? '' );
            if ( ! in_array( $mime_type, $allowed_mime_types, true ) ) {
                return $this->error_response(
                    'invalid_mime_type',
                    'Unsupported mime type: ' . $mime_type . '. Allowed: ' . implode( ', ', $allowed_mime_types )
                );
            }

            $filename = sanitize_file_name( $request->get_param( 'filename' ) ?? $file_data['name'] ?? '' );
            if ( empty( $filename ) ) {
                return $this->error_response( 'missing_filename', 'filename is required.' );
            }

            $file_array = array(
                'name'     => $filename,
                'type'     => $mime_type,
                'tmp_name' => $file_data['tmp_name'],
                'error'    => $file_data['error'],
                'size'     => $file_data['size'],
            );

        } else {
            // ── Base64 JSON path (fallback) ────────────────────────────────────
            // Used when the MCP server cannot send binary (legacy or compatibility).

            $data      = $request->get_param( 'data' );
            $filename  = sanitize_file_name( $request->get_param( 'filename' ) ?? '' );
            $mime_type = sanitize_text_field( $request->get_param( 'mime_type' ) ?? '' );

            if ( empty( $data ) ) {
                return $this->error_response( 'missing_data', 'data (base64-encoded image) is required.' );
            }
            if ( empty( $filename ) ) {
                return $this->error_response( 'missing_filename', 'filename is required (e.g. hero-image.jpg).' );
            }
            if ( empty( $mime_type ) ) {
                return $this->error_response( 'missing_mime_type', 'mime_type is required (e.g. image/jpeg).' );
            }

            if ( ! in_array( $mime_type, $allowed_mime_types, true ) ) {
                return $this->error_response(
                    'invalid_mime_type',
                    'Unsupported mime type: ' . $mime_type . '. Allowed: ' . implode( ', ', $allowed_mime_types )
                );
            }

            // Decode base64 — strict mode rejects malformed input.
            $decoded = base64_decode( $data, true );
            if ( $decoded === false || strlen( $decoded ) === 0 ) {
                return $this->error_response( 'invalid_base64', 'Could not decode base64 data.' );
            }

            // Write decoded bytes to a WordPress temp file.
            $tmp = wp_tempnam( $filename );
            if ( file_put_contents( $tmp, $decoded ) === false ) {
                return $this->error_response( 'tmp_write_failed', 'Could not write temp file.' );
            }

            $file_array = array(
                'name'     => $filename,
                'type'     => $mime_type,
                'tmp_name' => $tmp,
                'error'    => 0,
                'size'     => strlen( $decoded ),
            );
        }

        // ── Common path: sideload + metadata ──────────────────────────────────

        $title       = sanitize_text_field( $request->get_param( 'title' )       ?? '' );
        $alt_text    = sanitize_text_field( $request->get_param( 'alt_text' )    ?? '' );
        $caption     = sanitize_text_field( $request->get_param( 'caption' )     ?? '' );
        $description = sanitize_text_field( $request->get_param( 'description' ) ?? '' );

        $attachment_id = media_handle_sideload( $file_array, 0, ! empty( $title ) ? $title : null );

        // Clean up temp file only on the base64 path (multipart tmp is managed by PHP).
        if ( ! $is_multipart && isset( $tmp ) ) {
            wp_delete_file( $tmp );
        }

        if ( is_wp_error( $attachment_id ) ) {
            return $this->error_response( 'upload_failed', 'Upload failed: ' . $attachment_id->get_error_message() );
        }

        if ( ! empty( $alt_text ) ) {
            update_post_meta( $attachment_id, '_wp_attachment_image_alt', $alt_text );
        }
        if ( ! empty( $caption ) || ! empty( $description ) ) {
            $update_args = array( 'ID' => $attachment_id );
            if ( ! empty( $caption ) )     $update_args['post_excerpt'] = $caption;
            if ( ! empty( $description ) ) $update_args['post_content'] = $description;
            wp_update_post( $update_args );
        }

        $post = get_post( $attachment_id );

        return new WP_REST_Response( array(
            'success'       => true,
            'attachment_id' => $attachment_id,
            'media'         => $this->format_media_item( $post ),
        ), 200 );
    }

    // ─── Endpoint: delete media ───────────────────────────────────────────────

    /**
     * Deletes a media attachment from the WordPress media library.
     * force=false (default): moves to trash. force=true: permanent delete.
     * Captures a snapshot of the item before deletion for MCP logAction.
     * Called by MCP delete_media tool.
     */
    public function handle_delete_media( $request ) {
        $media_id        = (int)  ( $request->get_param( 'media_id' )        ?? 0     );
        $force           = (bool) ( $request->get_param( 'force' )           ?? false );
        $confirm_if_used = (bool) ( $request->get_param( 'confirm_if_used' ) ?? false );

        $post = get_post( $media_id );
        if ( ! $post || $post->post_type !== 'attachment' ) {
            return $this->error_response( 'media_not_found', "Media attachment {$media_id} not found.", 404 );
        }

        // ── Usage check — runs unless the caller explicitly confirmed ─────────
        // Prevents accidental deletion of media still referenced in content.
        // Returns usage details so the AI can inform the user before re-calling
        // with confirm_if_used=true.
        if ( ! $confirm_if_used ) {
            // Posts using this attachment as featured image (_thumbnail_id meta).
            $featured_ids = get_posts( array(
                'meta_key'    => '_thumbnail_id',
                'meta_value'  => $media_id,
                'post_status' => 'any',
                'post_type'   => 'any',
                'fields'      => 'ids',
                'numberposts' => -1,
            ) );
            $featured_ids = is_array( $featured_ids ) ? $featured_ids : array();

            global $wpdb;

            // Posts referencing the attachment URL directly in post_content.
            $attachment_url  = wp_get_attachment_url( $media_id );
            $content_ids     = array();
            if ( $attachment_url ) {
                $like    = '%' . $wpdb->esc_like( $attachment_url ) . '%';
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching -- safety gate read before a permanent media deletion, run at most once per delete call; caching it would let a stale result report a referenced attachment as unused and delete it, which is a correctness risk traded for no real performance gain.
                $raw_ids = $wpdb->get_col(
                    $wpdb->prepare(
                        "SELECT ID FROM {$wpdb->posts}
                         WHERE post_content LIKE %s
                           AND post_status != 'trash'
                         LIMIT 50",
                        $like
                    )
                );
                $content_ids = array_map( 'intval', $raw_ids ?: array() );
            }

            // ── Builder pages — Elementor / Bricks ────────────────────────────
            // These builders never reference their images from post_content: the
            // whole page lives in a JSON post meta, so the post_content scan above
            // is blind to them and would report the attachment as unused.
            //
            // Format assumption for Elementor (the one documented in elementor_has_media()):
            // an image is a JSON object {"id":123,"url":"…"} (Bricks: see below)
            // inside the element settings. The id property is therefore the primary
            // match. In serialised JSON the id value is always followed by ',' or
            // '}', and both variants are matched explicitly — a bare '"id":123'
            // prefix would also match "id":1234 and flag unrelated attachments.
            // The quoted form "id":"123" is matched too: the id is typed as an int
            // by Elementor's image control but some elements store it as a string.
            //
            // The attachment URL is matched as a fallback, for elements that carry
            // only a url and for pages saved before JSON_UNESCAPED_SLASHES was
            // applied, where slashes are stored escaped as \/.
            //
            // This check is intentionally over-inclusive: "id":123 can also match an
            // unrelated numeric id in some other setting, which blocks a deletion
            // that would have been safe. Erring toward refusing to delete is the
            // right direction — the caller can still pass confirm_if_used=true.
            //
            // Revisions are excluded: their post_id is the revision's own ID, which
            // is not a page the user can act on. Only live content is reported.
            $meta_likes = array(
                '%' . $wpdb->esc_like( '"id":' . $media_id . ',' ) . '%',
                '%' . $wpdb->esc_like( '"id":' . $media_id . '}' ) . '%',
                '%' . $wpdb->esc_like( '"id":"' . $media_id . '"' ) . '%',
            );
            // Bricks does not store JSON: its element list is a serialised PHP
            // array (Ajax::save_post, Bricks 2.4.1 ajax.php:3165), where an image
            // id reads s:2:"id";i:123; — or s:2:"id";s:3:"123"; when stored as a
            // string — and never matches the JSON forms above. The ';' closing a
            // serialised value bounds the id as ',' and '}' do in JSON. Header
            // and footer templates keep theirs under their own area keys, which
            // the query below covers too. The URL fallback needs no Bricks
            // variant: a serialised string is stored verbatim.
            $meta_likes[] = '%' . $wpdb->esc_like( 's:2:"id";i:' . $media_id . ';' ) . '%';
            $meta_likes[] = '%' . $wpdb->esc_like( 's:2:"id";s:' . strlen( (string) $media_id ) . ':"' . $media_id . '";' ) . '%';
            if ( $attachment_url ) {
                $meta_likes[] = '%' . $wpdb->esc_like( $attachment_url ) . '%';
                $meta_likes[] = '%' . $wpdb->esc_like( str_replace( '/', '\\/', $attachment_url ) ) . '%';
            }

            // Placeholder list built from a fixed count — no caller data reaches the
            // SQL string itself, every value goes through prepare().
            $like_sql = implode(
                ' OR ',
                array_fill( 0, count( $meta_likes ), 'pm.meta_value LIKE %s' )
            );

            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $like_sql is a placeholder list built by array_fill() from a count, never from caller data; every value is passed through prepare() as the second argument.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching -- same pre-deletion safety gate as the post_content scan above, run at most once per delete call; caching it would let a stale result delete an image a builder page still references, rather than buy any real performance.
            $raw_builder_ids = $wpdb->get_col(
                $wpdb->prepare(
                    "SELECT DISTINCT pm.post_id
                       FROM {$wpdb->postmeta} pm
                       INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
                      WHERE pm.meta_key IN ('_elementor_data', '_bricks_page_content_2', '_bricks_page_header_2', '_bricks_page_footer_2')
                        AND ( {$like_sql} )
                        AND p.post_type != 'revision'
                        AND p.post_status != 'trash'
                      LIMIT 50",
                    $meta_likes
                )
            );
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
            $builder_ids = array_map( 'intval', $raw_builder_ids ?: array() );

            $all_post_ids = array_values( array_unique(
                array_merge( $featured_ids, $content_ids, $builder_ids )
            ) );

            if ( ! empty( $all_post_ids ) ) {
                return new WP_REST_Response( array(
                    'success'          => false,
                    'in_use'           => true,
                    'media_id'         => $media_id,
                    'used_as_featured' => count( $featured_ids ),
                    'used_in_content'  => count( $content_ids ),
                    'used_in_builder'  => count( $builder_ids ),
                    'post_ids'         => $all_post_ids,
                    'title'            => $post->post_title,
                    'message'          => sprintf(
                        'Media #%d ("%s") is used in %d post(s). Pass confirm_if_used=true to force deletion.',
                        $media_id,
                        $post->post_title,
                        count( $all_post_ids )
                    ),
                ), 200 );
            }
        }

        // ── Safe to delete (or user confirmed) ────────────────────────────────

        // Capture a snapshot before deletion — used by MCP logAction display.
        $snapshot = $this->format_media_item( $post );

        $result = wp_delete_attachment( $media_id, $force );

        if ( $result === false || $result === null ) {
            return $this->error_response( 'delete_failed', "Could not delete media attachment {$media_id}." );
        }

        return new WP_REST_Response( array(
            'success'  => true,
            'in_use'   => false,
            'media_id' => $media_id,
            'force'    => $force,
            'deleted'  => array(
                'url'       => $snapshot['url'],
                'mime_type' => $snapshot['mime_type'],
                'title'     => $snapshot['title'],
            ),
        ), 200 );
    }

    // ─── Endpoint: count media ────────────────────────────────────────────────

    /**
     * Returns the total count of media attachments, broken down by top-level type
     * (image, video, audio, application, etc.) using wp_count_attachments().
     * Called by MCP count_media tool.
     */
    public function handle_count_media( $request ) {
        $counts  = wp_count_attachments();
        $total   = 0;
        $by_type = array();

        // wp_count_attachments() returns an object with MIME types as properties.
        // Aggregate by top-level type group (e.g. 'image/jpeg' → 'image').
        foreach ( (array) $counts as $mime => $count ) {
            $group = strstr( $mime, '/', true ) ?: $mime;
            $by_type[ $group ] = ( $by_type[ $group ] ?? 0 ) + (int) $count;
            $total += (int) $count;
        }

        return new WP_REST_Response( array(
            'total'   => $total,
            'by_type' => $by_type,
        ), 200 );
    }

}


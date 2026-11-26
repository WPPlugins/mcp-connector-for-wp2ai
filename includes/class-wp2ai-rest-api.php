<?php
/**
 * The connector's engine: everything wp2ai's calls, the scheduled tasks and
 * the saves in WordPress run, split by domain into the traits of
 * includes/modules/. Loaded on first use by WP2AI_Core::autoload(), never on
 * a page seen by a visitor. See WP2AI_Core for the hooks and routes.
 *
 * The class holds the constants and the state; the traits hold the code.
 */

if (! defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-wp2ai-core.php';
require_once __DIR__ . '/modules/trait-wp2ai-common.php';
require_once __DIR__ . '/modules/trait-wp2ai-pairing.php';
require_once __DIR__ . '/modules/trait-wp2ai-events.php';
require_once __DIR__ . '/modules/trait-wp2ai-tracking.php';
require_once __DIR__ . '/modules/trait-wp2ai-rendered-page.php';
require_once __DIR__ . '/modules/trait-wp2ai-seo.php';
require_once __DIR__ . '/modules/trait-wp2ai-builders.php';
require_once __DIR__ . '/modules/trait-wp2ai-blocks.php';
require_once __DIR__ . '/modules/trait-wp2ai-rollback.php';
require_once __DIR__ . '/modules/trait-wp2ai-content-patch.php';
require_once __DIR__ . '/modules/trait-wp2ai-writes.php';
require_once __DIR__ . '/modules/trait-wp2ai-taxonomies.php';
require_once __DIR__ . '/modules/trait-wp2ai-media.php';
require_once __DIR__ . '/modules/trait-wp2ai-sync.php';
require_once __DIR__ . '/modules/trait-wp2ai-woocommerce.php';
require_once __DIR__ . '/modules/trait-wp2ai-write-gate.php';
require_once __DIR__ . '/modules/trait-wp2ai-product-backup.php';
require_once __DIR__ . '/modules/trait-wp2ai-product-writes.php';
require_once __DIR__ . '/modules/trait-wp2ai-write-id.php';
require_once __DIR__ . '/modules/trait-wp2ai-blocking-diagnostic.php';
require_once __DIR__ . '/modules/trait-wp2ai-blocking-diagnostic.php';

class WP2AI_REST_API extends WP2AI_Core
{
    use WP2AI_Common_Module;
    use WP2AI_Pairing_Module;
    use WP2AI_Events_Module;
    use WP2AI_Tracking_Module;
    use WP2AI_Rendered_Page_Module;
    use WP2AI_Seo_Module;
    use WP2AI_Builders_Module;
    use WP2AI_Blocks_Module;
    use WP2AI_Rollback_Module;
    use WP2AI_Patch_Module;
    use WP2AI_Writes_Module;
    use WP2AI_Taxonomies_Module;
    use WP2AI_Media_Module;
    use WP2AI_Sync_Module;
    use WP2AI_WooCommerce_Module;
    use WP2AI_Write_Gate_Module;
    use WP2AI_Product_Backup_Module;
    use WP2AI_Product_Writes_Module;
    use WP2AI_Write_Id_Module;
    use WP2AI_Blocking_Diagnostic_Module;

    /**
     * The WooCommerce product types wp2ai reads and writes. A product of any
     * other type (added by another extension: bundle, subscription...) is
     * refused by every write (write_target_refusal()).
     */
    const WOOCOMMERCE_PRODUCT_TYPES = array('simple', 'variable', 'grouped', 'external');

    /**
     * Fields POST product/{id} writes (MCP contract § 6.1). backorders is
     * deliberately absent: read, never written.
     */
    const PRODUCT_WRITABLE_FIELDS = array(
        'title', 'content', 'excerpt', 'slug', 'status', 'type',
        'image_id', 'gallery_image_ids',
        'regular_price', 'sale_price', 'date_on_sale_from', 'date_on_sale_to',
        'sku', 'global_unique_id', 'manage_stock', 'stock_status',
        'weight', 'length', 'width', 'height',
        'attributes', 'default_attributes',
        'upsell_ids', 'cross_sell_ids', 'children',
        'product_url', 'button_text',
        'category_ids', 'tag_ids', 'brand_ids',
        'catalog_visibility', 'featured', 'reviews_allowed',
        'seo_title', 'seo_description',
    );

    /**
     * Fields of a variation POST product/{id}/variations writes (MCP
     * contract § 6.2); stock_quantity at creation only.
     */
    const PRODUCT_VARIATION_WRITABLE_FIELDS = array(
        'status', 'sku', 'regular_price', 'sale_price', 'date_on_sale_from', 'date_on_sale_to',
        'manage_stock', 'stock_status', 'stock_quantity', 'image_id', 'description',
        'weight', 'length', 'width', 'height', 'attributes',
    );

    /**
     * Prefix of the post meta holding one product backup, followed by its id.
     */
    const PRODUCT_BACKUP_META_PREFIX = '_wp2ai_pbk_';

    /**
     * Post meta listing a product's backup ids, oldest first.
     */
    const PRODUCT_BACKUP_INDEX_META = '_wp2ai_pbk_index';

    /**
     * Backups kept per product; an older one is removed and its undo answers
     * backup_not_found.
     */
    const PRODUCT_BACKUPS_KEPT = 30;

    /**
     * Prefix of the option holding one write id (WP2AI_Write_Id_Module),
     * followed by the md5 of the id.
     */
    const WRITE_ID_OPTION_PREFIX = 'wp2ai_wid_';

    /**
     * How long a write id is remembered, in seconds: 26 hours, past the 24
     * the contract asks for.
     */
    const WRITE_ID_TTL = 93600;

    /**
     * Seconds after which a first pass that never answered (a request that
     * died) no longer blocks its write id.
     */
    const WRITE_ID_STALE_AFTER = 300;

    /**
     * Props of WC_Product::get_data() a backup leaves out: derived (price),
     * counted by WooCommerce (sales, ratings), or not wp2ai's (dates of the
     * post, metas, kept apart).
     */
    const PRODUCT_BACKUP_SKIPPED_PROPS = array('id', 'price', 'date_created', 'date_modified', 'total_sales', 'average_rating', 'rating_counts', 'review_count', 'meta_data');

    /**
     * Stock settings of a product or variation that a product_snapshot undo
     * puts back only on the targets whose undone write changed them itself
     * (stock_settings_written of the backup): a setting the merchant changed
     * since is kept. A variation recreated by the undo takes them all back.
     */
    const PRODUCT_STOCK_SETTINGS = array('manage_stock', 'stock_status');

    /**
     * Props a product_snapshot undo puts back on the product: those wp2ai
     * writes (PRODUCT_WRITABLE_FIELDS, by their WooCommerce names) and the
     * status. Never backorders, never the quantity (given back as a delta).
     * The PRODUCT_STOCK_SETTINGS among them only when the write changed them.
     */
    const PRODUCT_RESTORED_PROPS = array(
        'name', 'slug', 'status', 'description', 'short_description',
        'image_id', 'gallery_image_ids',
        'regular_price', 'sale_price', 'date_on_sale_from', 'date_on_sale_to',
        'sku', 'global_unique_id', 'manage_stock', 'stock_status',
        'weight', 'length', 'width', 'height',
        'attributes', 'default_attributes',
        'upsell_ids', 'cross_sell_ids', 'children', 'product_url', 'button_text',
        'category_ids', 'tag_ids', 'brand_ids',
        'catalog_visibility', 'featured', 'reviews_allowed',
    );

    /**
     * Props a product_snapshot undo puts back on a variation that still
     * exists (PRODUCT_VARIATION_WRITABLE_FIELDS, less the quantity).
     */
    const PRODUCT_VARIATION_RESTORED_PROPS = array(
        'status', 'sku', 'regular_price', 'sale_price', 'date_on_sale_from', 'date_on_sale_to',
        'manage_stock', 'stock_status', 'image_id', 'description',
        'weight', 'length', 'width', 'height', 'attributes',
    );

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
     * Maximum contents find_media_usage() keeps per source (featured image,
     * post_content, Elementor, Bricks): the bound on its queries and on the
     * GET media/{id}/usage response. The delete_media gate used 50 already.
     */
    const MEDIA_USAGE_LIMIT = 50;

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
     * rest stay in the local queue (POST_PROCESSING_QUEUE_OPTION) rather than
     * hold the PHP worker, and a later run sends them.
     */
    const POST_PROCESSING_BUDGET = 3; // 3 seconds

    /**
     * Timeout, and total time, in seconds, of the enqueue_post_processing calls
     * a cron run makes from the local queue (send_queued_post_processing()).
     * The poll goes on with its own work afterwards, within the PHP time limit.
     */
    const POST_PROCESSING_CRON_TIMEOUT = 5;
    const POST_PROCESSING_CRON_BUDGET  = 10;

    /**
     * Reasons that take over the one already queued for a post: they say what
     * the post now is (edited, trashed, restored), any other reason only what
     * changed in it.
     */
    const POST_PROCESSING_LEADING_REASONS = array('plugin_edit', 'plugin_trash', 'plugin_untrash');

    /**
     * Option holding the requests to enqueue_post_processing not yet confirmed
     * by wp2ai: items (post ID => reason, needs_resync, attempts, queued_at,
     * request_id, last_error) and next_at (Unix time before which none is
     * sent). See flush_pending_post_processing().
     */
    const POST_PROCESSING_QUEUE_OPTION = 'wp2ai_post_processing_queue';

    /**
     * Most posts the local queue holds. A post past it is given up at once and
     * reported (local_queue_full), so the option can never grow without bound.
     */
    const POST_PROCESSING_QUEUE_MAX = 500;

    /**
     * Failed sends in a row after which a request is given up and reported to
     * wp2ai: 5 attempts, 5, 10, 20 then 40 min apart (api_retry_delay()),
     * like notify_post_change.
     */
    const POST_PROCESSING_MAX_ATTEMPTS = 5;

    /**
     * Option holding the given-up requests not yet reported to wp2ai:
     * reports (list), dropped (count of reports dropped past
     * POST_PROCESSING_ABANDONS_MAX) and next_at. See
     * flush_post_processing_abandons().
     */
    const POST_PROCESSING_ABANDONS_OPTION = 'wp2ai_post_processing_abandons';

    /**
     * Most given-up requests kept until wp2ai takes them; past it the oldest
     * is dropped, counted in 'dropped' and sent along with the others.
     */
    const POST_PROCESSING_ABANDONS_MAX = 100;

    /**
     * Option holding the template changes not yet confirmed by wp2ai
     * (report_template_changes): items (key => change), overflow, attempts
     * and next_at. See record_template_change().
     */
    const TEMPLATE_CHANGES_OPTION = 'wp2ai_template_changes';

    /**
     * Seconds a template must stay unchanged before its change is sent: a
     * burst of saves (an editor saving several times, a template and its
     * parts saved one after the other) is reported once.
     */
    const TEMPLATE_CHANGE_QUIET = 60;

    /**
     * Most distinct templates the queue holds. A change past it is only
     * counted (overflow), so the option stays bounded and nothing is lost:
     * wp2ai learns that more templates changed than were listed.
     */
    const TEMPLATE_CHANGES_MAX = 200;

    /**
     * Changes sent per request to report_template_changes.
     */
    const TEMPLATE_CHANGES_BATCH = 50;

    /**
     * Largest JSON, in bytes, of the display conditions sent with a change;
     * past it they are sent null (unknown).
     */
    const TEMPLATE_CONDITIONS_MAX_BYTES = 4096;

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
     * Running record of the page walk being served by /trigger-sync, whoever
     * drives it (the app, wp2ai-mcp's sync_site, the cron walk): the offset and
     * limit its next page must have to follow on, the posts read and left out
     * so far, whether every page so far was served in order (a failed page
     * counting only once its exact retry has served it), and when its offset-0
     * page was served. Read back by the last page, which
     * reports the walk to upsert_wp_posts as sync_walk_end (see
     * open_site_walk_page()).
     */
    const SITE_WALK_REPORT_OPTION = 'wp2ai_site_walk_report';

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
     * Refusals in a row of a walk's batch by the plugin's own sync cooldown
     * (another run started less than SYNC_COOLDOWN_TTL ago) that the walk waits
     * out, each for the time the cooldown still runs, before ending as failed.
     */
    const SYNC_WALK_COOLDOWN_MAX_WAITS = 3;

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
     * Templates being deleted in this request: their meta deletions are part
     * of the deletion already reported (on_template_delete()).
     *
     * @var array<int, true>
     */
    private static $template_deleting = array();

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
     * Revisions mark_own_write_revision() could not mark as wp2ai's during the
     * write under way: emptied before the write, read after it
     * (take_unmarked_write_revisions()).
     *
     * @var int[]
     */
    private static array $unmarked_write_revisions = array();

    /**
     * Meta of a rollback revision holding the post's state that WordPress
     * revisions do not keep and wp2ai writes: rollback_state().
     */
    const ROLLBACK_STATE_META = '_wp2ai_rollback_state';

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
     * Why the last scrape_rendered_page() call returned null: cause (a
     * snake_case token: timeout, transport, http_<status>, maintenance,
     * empty_body, no_permalink, exception), http_status (int|null), detail
     * and url. Null after a successful read.
     *
     * @var array|null
     */
    private $page_read_failure = null;

    // ─── Rendered page signals ───────────────────────────────────────────────
    //
    // Facts read from the published page as served, not judgements: what is a
    // CTA, or whether the media found is enough, is decided by wp2ai from these
    // facts, so the definitions can change without a plugin release. A fact the
    // page does not establish with certainty is sent null, never a default.

    /**
     * Largest page, in bytes, whose HTML is parsed for the rendered signals.
     * A DOM costs several times the size of its source: past this, the
     * signals are sent null rather than risk the memory of the request.
     */
    const RENDERED_PAGE_MAX_BYTES = 3145728;

    /**
     * Most headings rendered_structure describes: past this, the content
     * zone is not a page an editor writes, and rendered_structure is null.
     */
    const RENDERED_HEADINGS_MAX = 500;

    /**
     * Option keeping the blocking diagnostic and when it was computed:
     * {computed_at, value}, value null when it could not be read.
     */
    const BLOCKING_DIAGNOSTIC_OPTION = 'wp2ai_blocking_diagnostic';

    /**
     * Seconds between two computations of the blocking diagnostic: its
     * loopback test is an HTTP request of the site to itself.
     */
    const BLOCKING_DIAGNOSTIC_TTL = 21600; // 6 hours

    /** Most security plugins and longest text the diagnostic sends. */
    const BLOCKING_DIAGNOSTIC_MAX_PLUGINS = 30;
    const BLOCKING_DIAGNOSTIC_TEXT_MAX    = 200;

    /**
     * Plugins, by directory slug, that commonly filter incoming requests,
     * logins or the REST API: firewalls, login protection, REST blockers,
     * hardening suites.
     */
    const SECURITY_PLUGIN_SLUGS = array(
        'wordfence', 'better-wp-security', 'ithemes-security-pro', 'all-in-one-wp-security-and-firewall',
        'sucuri-scanner', 'wp-cerber', 'wp-simple-firewall', 'bulletproof-security', 'ninjafirewall',
        'malcare-security', 'defender-security', 'wpdefender', 'security-malware-firewall', 'secupress',
        'sg-security', 'really-simple-ssl', 'jetpack-protect', 'wps-hide-login', 'hide-my-wp',
        'wp-hide-security-enhancer', 'limit-login-attempts-reloaded', 'limit-login-attempts', 'loginizer',
        'disable-json-api', 'disable-wp-rest-api', 'wp-fail2ban', 'blackhole-bad-bots', 'anti-malware',
        'wp-2fa', 'two-factor', 'admin-site-enhancements',
    );

    /**
     * Longest heading text sent in rendered_structure, in characters.
     */
    const RENDERED_HEADING_TEXT_MAX = 200;

    /**
     * Hosts of the video providers whose player is embedded as an <iframe>.
     */
    const RENDERED_VIDEO_HOSTS = array(
        'youtube.com', 'youtube-nocookie.com', 'youtu.be', 'vimeo.com',
        'dailymotion.com', 'dai.ly', 'wistia.com', 'wistia.net', 'loom.com',
        'videopress.com', 'video.wordpress.com', 'tiktok.com', 'twitch.tv',
        'streamable.com', 'vidyard.com', 'rumble.com',
    );

    /**
     * Class tokens of the containers of a video player that is only built in
     * the browser, by JavaScript, so the served HTML holds no <iframe> or
     * <video> yet: Elementor's classic video widget (YouTube:
     * <div class="elementor-video">), the Atomic Editor's YouTube widget
     * (e-youtube-base), and Bricks' video with a preview image, whose iframe
     * loads on click (bricks-video-preview-image).
     */
    const RENDERED_VIDEO_PLAYER_CLASSES = array(
        'elementor-video', 'e-youtube-base', 'bricks-video-preview-image',
    );

    /**
     * Class tokens that present a link as a button, in the builders and
     * themes: core button block, Elementor (classic widget, and the Atomic
     * Editor's button, e-button-base), Bricks, Divi, WPBakery, and the
     * generic button / btn of themes and CSS frameworks.
     */
    const RENDERED_BUTTON_CLASSES = array(
        'wp-block-button__link', 'elementor-button', 'e-button-base', 'brxe-button',
        'et_pb_button', 'vc_btn', 'vc_btn3', 'button', 'btn',
    );

    /**
     * Most action elements sent per page, and most characters per text.
     */
    const RENDERED_ACTIONS_MAX = 50;
    const RENDERED_ACTION_TEXT_MAX = 200;

    /**
     * Most anchor identifiers sent per page.
     */
    const RENDERED_ANCHOR_IDS_MAX = 500;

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
     * Option holding the SEO scrape queue: a flat array of wp_post_ids.
     */
    const SEO_SCRAPE_QUEUE_OPTION = 'wp2ai_seo_scrape_queue';

    /**
     * Option holding the connector the SEO scrape queue, its retry state and
     * its read failures were queued under. Kept beside them, as the queue
     * and the failures are flat arrays keyed by post ID: written before the
     * queue by enqueue_seo_scrape(), checked by run_seo_scrape_batch(). See
     * drop_foreign_seo_scrape_queue().
     */
    const SEO_SCRAPE_OWNER_OPTION = 'wp2ai_seo_scrape_owner';

    /**
     * Failed attempts in a row after which a scrape batch is dropped.
     */
    const SEO_SCRAPE_MAX_ATTEMPTS = 5;

    /**
     * Option holding the published pages whose read failed, post ID =>
     * attempts, next_at (Unix time), cause. A page stays in the scrape queue
     * until next_at, then is read again; see note_page_read_failure().
     */
    const PAGE_READ_FAILURES_OPTION = 'wp2ai_page_read_failures';

    /**
     * Failed reads in a row after which a page leaves the local scrape queue.
     * It stays unread on the server (seo_scraped false), whose page-read sweep
     * reads it again later.
     */
    const PAGE_READ_MAX_ATTEMPTS = 5;

    /**
     * Seconds a cron pass spends reading published pages, one after the
     * other; the pages not reached wait for the next pass. Leaves room in a
     * 30 s PHP limit (O2Switch) for the seo_only push that follows.
     */
    const SEO_SCRAPE_READ_BUDGET = 20;

    /**
     * Seconds that must be left in the budget to start one more page read.
     */
    const SEO_SCRAPE_MIN_READ_TIME = 2;

    /**
     * Most pages one cron pass reads, whatever the budget, so the seo_only
     * request that sends them to wp2ai stays bounded.
     */
    const SEO_SCRAPE_MAX_PAGES_PER_PASS = 100;

    /**
     * Option holding the posts whose save_post push was refused, for
     * retry_failed_post_pushes(): ids (post ID => failed attempts), next_at.
     */
    const POST_PUSH_RETRY_OPTION = 'wp2ai_post_push_retry';

    /**
     * Option holding the event outcomes mark_event_done refused, for
     * flush_event_reports(): a list of event_id, status, error_message, attempts
     * and connector_id, the connection the event belongs to.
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
     * Oldest Squirrly SEO wp2ai reads and writes: 14.2.7, the version its
     * request-free service layer SQ_Models_Api_Seo (models/api/Seo.php) was
     * checked against — target resolution, partial saveSeo(), the hash bound
     * to its target (readme.txt, 14.2.7). Older ones stay unsupported.
     */
    const SQUIRRLY_MIN_VERSION = '14.2.7';

    // ─── SEO writes ───────────────────────────────────────────────────────────
    //
    // The post's own SEO title and description are written to the SEO plugin
    // that renders them, never into the fields of an inactive one. Each plugin
    // is recognised as the read recognises it (detect_active_seo_plugin()).

    /**
     * Post meta holding the post's own SEO title and description, for the SEO
     * plugins that keep them there. All in One SEO (its aioseo_posts table)
     * and Squirrly (its qss table) are written through their own API instead.
     *
     *   Yoast SEO   _yoast_wpseo_title, _yoast_wpseo_metadesc
     *   Rank Math   rank_math_title, rank_math_description
     *   SEOPress    _seopress_titles_title, _seopress_titles_desc: written by
     *               its own metabox and REST route with update_post_meta(), an
     *               empty value deleted (SEOPress 10.2,
     *               src/Actions/Admin/ModuleMetabox.php:182-189,
     *               src/Actions/Api/TitleDescriptionMeta.php), read back on
     *               render with get_post_meta() (TitleOption::getSingleCptTitle()).
     * All in One SEO: its aioseo_posts table, through Models\Post::getPost()
     * and savePost(), from AIOSEO_WRITE_MIN_VERSION (read_seo_store_value(),
     * write_seo_store_value()).
     * Squirrly SEO: its qss table, through SQ_Models_Api_Seo::getSeo() and
     * saveSeo(), from SQUIRRLY_MIN_VERSION (write_squirrly_value()).
     */
    const SEO_META_KEYS = array(
        'yoast'    => array('seo_title' => '_yoast_wpseo_title', 'seo_description' => '_yoast_wpseo_metadesc'),
        'rankmath' => array('seo_title' => 'rank_math_title', 'seo_description' => 'rank_math_description'),
        'seopress' => array('seo_title' => '_seopress_titles_title', 'seo_description' => '_seopress_titles_desc'),
    );

    /**
     * Meta of a revision holding the SEO values it proposes, whatever the SEO
     * plugin (from 0.6.140; before, the Yoast and Rank Math keys, still read).
     */
    const REVISION_SEO_META_KEYS = array(
        'seo_title'       => '_wp2ai_seo_title',
        'seo_description' => '_wp2ai_seo_description',
    );

    /**
     * Key of rollback_state() under which the values of the SEO plugins kept
     * outside post meta are stored. Not a meta key: never written as one.
     */
    const ROLLBACK_SEO_STATE_KEY = '__wp2ai_seo_stores';

    /**
     * Oldest All in One SEO wp2ai writes to. Its public save,
     * Models\Post::savePost(), changes only the fields it is given from 4.9.8
     * (sanitizeAndSetDefaults(), "Patch semantics", app/Common/Models/Post.php);
     * up to 4.9.7.2 it reset every field it was not given — robots, keyphrases,
     * social, schema — to its default, so writing a title would wipe the rest
     * of the post's AIOSEO settings. Checked in the sources of 4.9.0, 4.9.5,
     * 4.9.7.2 (reset) and 4.9.8, 4.9.9, 5.0.0.1, 5.0.1, 5.0.2, 5.0.3 (patch).
     */
    const AIOSEO_WRITE_MIN_VERSION = '4.9.8';

    /**
     * SEO plugins that render a page's <title> and meta description but whose
     * values this plugin cannot read, each recognised by a constant its main
     * file defines unconditionally at load time — checked in the plugin
     * sources on plugins.svn.wordpress.org (trunk, 2026-09-29):
     *
     *   The SEO Framework 5.1.4  autodescription.php:56    THE_SEO_FRAMEWORK_VERSION
     *   Slim SEO 4.11.0          slim-seo.php:35           SLIM_SEO_VER
     *   SmartCrawl 3.16.4        wpmu-dev-seo.php:176      SMARTCRAWL_PLUGIN_BASENAME
     *   Squirrly SEO 14.2.6      squirrly.php:23           SQ_VERSION (only
     *                            older than SQUIRRLY_MIN_VERSION, or unreadable:
     *                            see squirrly_state())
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
     * What the renders of extract_content_text() met for the last post:
     * units (third-party blocks and shortcodes rendered), failed (renders
     * that threw or came out empty), failed_bytes (their share of the stored
     * markup, for extraction_confidence()), total_bytes (post_content), ms
     * (time spent rendering). Reset by render_blocks_for_text() /
     * render_shortcodes_for_text() callers through reset_render_report().
     *
     * @var array{units: int, failed: int, failed_bytes: int, total_bytes: int, ms: float}|null
     */
    private $render_report = null;

    /**
     * Elements whose content is not displayed as text on the page — code,
     * styles, fallbacks for disabled features, inert templates, embedded
     * documents — and which the content written by wp2ai never needs.
     * wp_kses_post() removes their tags but keeps what they hold, so a <style>
     * written into a page showed its CSS as text to every visitor: they go
     * with their content, before kses runs.
     */
    const UNDISPLAYED_ELEMENTS = array(
        'script', 'style', 'noscript', 'template', 'title',
        'iframe', 'frameset', 'noframes', 'object', 'noembed', 'applet',
    );

    /**
     * Void elements of the same kind, a single tag with no content: removed
     * as a tag, counted the same way.
     */
    const UNDISPLAYED_VOID_ELEMENTS = array('embed', 'frame', 'base', 'meta', 'link');

    /**
     * Elements removed by remove_undisplayed_elements() during this request,
     * element name => count. Read and reset by take_removed_elements(), sent
     * by with_removed_elements().
     *
     * @var array<string, int>
     */
    private $removed_elements = array();
}


/**
 * Thrown by WP2AI_REST_API::remove_undisplayed_elements() when content written
 * by the AI holds an element not meant to be displayed (style, script,
 * noscript, template...) that is never closed: in a browser it would hide
 * everything after it, and cutting the content there would lose text the AI
 * meant to write. The write is refused before anything is written —
 * WP2AI_REST_API::refuse_unclosed_element().
 */
class WP2AI_Unclosed_Element_Exception extends \RuntimeException
{
    /** @var string Lowercase element name. */
    private $tag;

    /**
     * @param string $tag Lowercase element name.
     */
    public function __construct($tag)
    {
        $this->tag = strtolower((string) $tag);
        parent::__construct(sprintf('The written content holds a <%1$s> element that is never closed (no </%1$s>).', $this->tag));
    }

    /**
     * @return string Lowercase element name.
     */
    public function get_tag()
    {
        return $this->tag;
    }
}

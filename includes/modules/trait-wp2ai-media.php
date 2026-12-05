<?php
/**
 * Media: media endpoints, signed image tokens and the image proxy, uploads, deletion and usage.
 *
 * Part of WP2AI_REST_API (includes/class-wp2ai-rest-api.php), which holds
 * the constants and the state this code uses.
 */

if (! defined('ABSPATH')) {
    exit;
}

trait WP2AI_Media_Module
{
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
    protected function sign_media_image_token($media_id, $expires_at, $secret)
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
            // 'inherit' for a media in the library, 'trash' once trashed.
            'post_status' => (string) $post->post_status,
        );
    }

    /**
     * Whether deleting a media without force moves it to the trash: true when
     * MEDIA_TRASH is on and the trash itself is kept (EMPTY_TRASH_DAYS not 0),
     * the two conditions wp_delete_attachment() checks. False: such a delete
     * is permanent. Sent as media_trash_enabled in the media responses.
     *
     * @return bool
     */
    private function media_trash_enabled()
    {
        return defined('MEDIA_TRASH') && MEDIA_TRASH
            && defined('EMPTY_TRASH_DAYS') && EMPTY_TRASH_DAYS;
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
            header('X-WP2AI-Error-Code: media_not_found');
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
            header('X-WP2AI-Error-Code: media_file_missing');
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
            'success'             => true,
            'media'               => $this->format_media_item($post),
            'media_trash_enabled' => $this->media_trash_enabled(),
        ), 200);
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
            'media_trash_enabled' => $this->media_trash_enabled(),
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
        $caption     = isset($body['caption'])     ? $this->kses_written_content((string) $body['caption'])            : null;
        $description = isset($body['description']) ? $this->kses_written_content((string) $body['description'])        : null;

        if ($alt_text === null && $title === null && $caption === null && $description === null) {
            return $this->error_response('nothing_to_update', 'The request holds none of: alt_text, title, caption, description.', 400);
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
        return new WP_REST_Response($this->with_removed_elements(array(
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
            // The media item and trash flag every other media response carries.
            'media'               => $this->format_media_item($updated_post),
            'media_trash_enabled' => $this->media_trash_enabled(),
        )), 200);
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
            return $this->error_response( 'missing_url', 'url parameter is missing or not a valid URL.' );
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
            'media_trash_enabled' => $this->media_trash_enabled(),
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
            'media_trash_enabled' => $this->media_trash_enabled(),
        ), 200 );
    }

    // ─── Endpoint: delete media ───────────────────────────────────────────────

    /**
     * Deletes a media attachment from the WordPress media library.
     * force=false (default): moves it to the trash when the media trash is
     * active (media_trash_enabled()), deletes it permanently otherwise — and
     * permanently too when it is already in the trash (wp_delete_attachment()).
     * force=true: permanent delete.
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
            $usage        = $this->find_media_usage( $media_id, self::MEDIA_USAGE_LIMIT );
            $featured_ids = $usage['featured_image'];
            $content_ids  = $usage['post_content'];
            $builder_ids  = array_values( array_unique( array_merge( $usage['elementor_data'], $usage['bricks_data'] ) ) );

            $all_post_ids = array_values( array_unique(
                array_merge( $featured_ids, $content_ids, $builder_ids )
            ) );

            if ( ! empty( $all_post_ids ) ) {
                return new WP_REST_Response( array(
                    'success'             => false,
                    'in_use'              => true,
                    'code'                => 'media_in_use',
                    'media_id'            => $media_id,
                    'used_as_featured'    => count( $featured_ids ),
                    'used_in_content'     => count( $content_ids ),
                    'used_in_builder'     => count( $builder_ids ),
                    'post_ids'            => $all_post_ids,
                    'title'               => $post->post_title,
                    'media_trash_enabled' => $this->media_trash_enabled(),
                    'message'             => sprintf(
                        'Media #%d ("%s") is used in %d post(s). confirm_if_used=true deletes it anyway.',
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

        $previous_status = (string) $post->post_status;
        $result          = wp_delete_attachment( $media_id, $force );

        if ( $result === false || $result === null ) {
            return $this->error_response( 'delete_failed', "Could not delete media attachment {$media_id}." );
        }

        // What actually happened, read back rather than inferred from force:
        // 'trashed' when the attachment is now in the trash, 'deleted' when it
        // is gone — the case of a media already in the trash, even without force.
        clean_post_cache( $media_id );
        $after   = get_post( $media_id );
        $outcome = ( $after && $after->post_status === 'trash' ) ? 'trashed' : 'deleted';

        return new WP_REST_Response( array(
            'success'             => true,
            'in_use'              => false,
            'media_id'            => $media_id,
            'force'               => $force,
            'outcome'             => $outcome,
            'previous_status'     => $previous_status,
            'media_trash_enabled' => $this->media_trash_enabled(),
            'deleted'             => array(
                'url'       => $snapshot['url'],
                'mime_type' => $snapshot['mime_type'],
                'title'     => $snapshot['title'],
            ),
        ), 200 );
    }

    // ─── Endpoint: media usage ────────────────────────────────────────────────

    /**
     * Lists the contents that display a media attachment, and how: as their
     * featured image, in post_content, in Elementor data, in Bricks data.
     * Read-only. Runs the scan that guards handle_delete_media()
     * (find_media_usage()), so both report the same usage.
     *
     * Response: the media item (format_media_item(), post_status included),
     * media_trash_enabled, in_use, usage — one entry per content: post_id,
     * title, post_type, post_status, used_as (featured_image, post_content,
     * elementor_data, bricks_data) — and, per source, the count found and
     * whether the source hit the limit (truncated).
     */
    public function handle_get_media_usage( $request ) {
        $media_id = (int) $request->get_param( 'media_id' );
        $post     = get_post( $media_id );

        if ( ! $post || $post->post_type !== 'attachment' ) {
            return $this->error_response( 'media_not_found', "Media attachment {$media_id} not found.", 404 );
        }

        $usage   = $this->find_media_usage( $media_id, self::MEDIA_USAGE_LIMIT );
        $sources = array( 'featured_image', 'post_content', 'elementor_data', 'bricks_data' );

        $used_as = array();
        foreach ( $sources as $source ) {
            foreach ( $usage[ $source ] as $post_id ) {
                $used_as[ $post_id ][] = $source;
            }
        }

        // Title, type and status of every content found, in one query.
        $rows = array();
        if ( ! empty( $used_as ) ) {
            global $wpdb;
            $ids          = array_map( 'intval', array_keys( $used_as ) );
            $placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $placeholders is a %d list built by array_fill() from a count, never from caller data; every ID goes through prepare().
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- one read of at most four times MEDIA_USAGE_LIMIT rows, fetched once per call; get_posts() would load whole post objects for title, type and status only.
            $found = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT ID, post_title, post_type, post_status FROM {$wpdb->posts} WHERE ID IN ($placeholders)",
                    $ids
                )
            );
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
            foreach ( (array) $found as $row ) {
                $rows[ (int) $row->ID ] = $row;
            }
        }

        $items = array();
        foreach ( $used_as as $post_id => $how ) {
            $row     = isset( $rows[ $post_id ] ) ? $rows[ $post_id ] : null;
            $items[] = array(
                'post_id'     => (int) $post_id,
                'title'       => $row ? (string) $row->post_title : null,
                'post_type'   => $row ? (string) $row->post_type : null,
                'post_status' => $row ? (string) $row->post_status : null,
                'used_as'     => $how,
            );
        }

        $counts    = array();
        $truncated = array();
        foreach ( $sources as $source ) {
            $counts[ $source ]    = count( $usage[ $source ] );
            $truncated[ $source ] = in_array( $source, $usage['truncated'], true );
        }

        return new WP_REST_Response( array(
            'success'             => true,
            'media_id'            => $media_id,
            'media'               => $this->format_media_item( $post ),
            'media_trash_enabled' => $this->media_trash_enabled(),
            'in_use'              => ! empty( $items ),
            'usage'               => $items,
            'counts'              => $counts,
            'truncated'           => $truncated,
            'limit'               => self::MEDIA_USAGE_LIMIT,
        ), 200 );
    }

    /**
     * Whether a classic gallery shortcode of a content shows a media: its
     * ids (or include) attribute, read as the list of attachment IDs
     * gallery_shortcode() reads, so media 12 is never taken for 123.
     *
     * @param string $content  post_content.
     * @param int    $media_id Attachment ID.
     * @return bool
     */
    private function media_in_gallery_shortcode( $content, $media_id ) {
        if ( false === stripos( $content, '[gallery' ) || ! preg_match_all( '/\[gallery\b([^\]]*)\]/i', $content, $galleries ) ) {
            return false;
        }
        foreach ( $galleries[1] as $attributes ) {
            $atts = shortcode_parse_atts( $attributes );
            if ( ! is_array( $atts ) ) {
                continue;
            }
            foreach ( array( 'ids', 'include' ) as $key ) {
                if ( isset( $atts[ $key ] ) && in_array( (int) $media_id, array_map( 'intval', wp_parse_id_list( (string) $atts[ $key ] ) ), true ) ) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Finds the contents that display a media attachment, per source:
     * featured_image (_thumbnail_id), post_content (the attachment URL),
     * elementor_data and bricks_data (the builder metas). Shared by
     * handle_delete_media(), as its safety gate, and handle_get_media_usage().
     *
     * Bounded on any site size: three queries, each stopping at $limit + 1
     * rows of IDs only; a source that reaches it is listed in 'truncated' and
     * keeps $limit IDs. The two LIKE '%…%' scans cannot use an index, so on a
     * media used nowhere they read the whole posts and builder-meta rows once —
     * the cost of one SQL scan, never of loading posts into PHP.
     *
     * Trashed contents and revisions are left out of every source: a revision
     * displays nothing and its ID is not a content anyone can act on — only
     * live content is reported.
     *
     * @param int $media_id Attachment ID.
     * @param int $limit    Maximum IDs kept per source.
     * @return array{featured_image: int[], post_content: int[], elementor_data: int[], bricks_data: int[], truncated: string[]}
     */
    private function find_media_usage( $media_id, $limit ) {
        global $wpdb;

        $usage = array(
            'featured_image' => array(),
            'post_content'   => array(),
            'elementor_data' => array(),
            'bricks_data'    => array(),
            'truncated'      => array(),
        );

        // Posts using this attachment as featured image (_thumbnail_id meta).
        $featured_ids = get_posts( array(
            'meta_key'    => '_thumbnail_id',
            'meta_value'  => $media_id,
            'post_status' => 'any',
            'post_type'   => 'any',
            'fields'      => 'ids',
            'numberposts' => $limit + 1,
        ) );
        $usage['featured_image'] = array_map( 'intval', is_array( $featured_ids ) ? $featured_ids : array() );

        // Posts displaying the attachment in post_content. The URL of the
        // original file is only one way: an image inserted at another size
        // (photo-300x200.jpg) carries a resized URL, but the editor marks it
        // with the class wp-image-{id} (block and classic editors alike) and
        // the image block records {"id":{id}} first in its delimiter. Each
        // pattern ends the id with the character that follows it there — a
        // quote or a space in the class, ',' or '}' in the JSON — so media 12
        // never matches wp-image-123 or "id":123. A classic gallery
        // ([gallery ids="12,34"]) holds neither URL nor class: a post holding
        // "[gallery" and the id's digits is a candidate, and its galleries'
        // id lists are read in PHP (media_in_gallery_shortcode()), never
        // matched as text.
        //
        // Each LIKE '%...%' reads the whole content of every post it does not
        // match, so the id patterns sit behind one LIKE on the bare id: a post
        // without those digits is read twice (that LIKE and the URL's), not
        // seven times. Measured on 20,000 posts (67 MB of content): the URL
        // alone 0.33 s, the six patterns side by side 1.88 s, this form 0.61 s
        // (0.68 s for a two-digit id, whose digits most posts hold; 0.83 s
        // when 1,120 of those posts also hold a gallery read in PHP).
        //
        // Read in batches by ID, so that gallery candidates which turn out not
        // to hold the media never take the place of real matches under the
        // limit.
        $attachment_url = wp_get_attachment_url( $media_id );
        $exact_likes    = array(
            '%' . $wpdb->esc_like( 'wp-image-' . $media_id . '"' ) . '%',
            '%' . $wpdb->esc_like( 'wp-image-' . $media_id . ' ' ) . '%',
            '%' . $wpdb->esc_like( 'wp-image-' . $media_id . "'" ) . '%',
            '%' . $wpdb->esc_like( '<!-- wp:image {"id":' . $media_id . ',' ) . '%',
            '%' . $wpdb->esc_like( '<!-- wp:image {"id":' . $media_id . '}' ) . '%',
        );
        $exact_sql   = implode( ' OR ', array_fill( 0, count( $exact_likes ), 'post_content LIKE %s' ) );
        $where_sql   = 'post_content LIKE %s AND ( ' . $exact_sql . ' OR post_content LIKE %s )';
        $where_likes = array_merge(
            array( '%' . $wpdb->esc_like( (string) $media_id ) . '%' ),
            $exact_likes,
            array( '%' . $wpdb->esc_like( '[gallery' ) . '%' )
        );
        if ( $attachment_url ) {
            $url_like      = '%' . $wpdb->esc_like( $attachment_url ) . '%';
            $exact_sql    .= ' OR post_content LIKE %s';
            $exact_likes[] = $url_like;
            $where_sql     = '( ' . $where_sql . ' ) OR post_content LIKE %s';
            $where_likes[] = $url_like;
        }
        $batch      = 200;
        $last_id    = 0;
        $in_content = array();
        do {
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- $exact_sql and $where_sql are fixed placeholder lists built by array_fill() from a count, never from caller data; every value is passed through prepare(), as one array whose size matches the placeholders.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- safety gate read before a permanent media deletion, run at most once per delete call; caching it would let a stale result report a referenced attachment as unused and delete it, which is a correctness risk traded for no real performance gain.
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT ID, ( {$exact_sql} ) AS exact_match FROM {$wpdb->posts}
                     WHERE ( {$where_sql} )
                       AND post_type != 'revision'
                       AND post_status != 'trash'
                       AND ID > %d
                     ORDER BY ID
                     LIMIT %d",
                    array_merge( $exact_likes, $where_likes, array( $last_id, $batch ) )
                )
            );
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter
            $rows = is_array( $rows ) ? $rows : array();
            foreach ( $rows as $row ) {
                $last_id = (int) $row->ID;
                if ( (int) $row->exact_match || $this->media_in_gallery_shortcode( (string) get_post_field( 'post_content', $last_id, 'raw' ), $media_id ) ) {
                    $in_content[] = $last_id;
                    if ( count( $in_content ) > $limit ) {
                        break 2;
                    }
                }
            }
        } while ( count( $rows ) === $batch );
        $usage['post_content'] = $in_content;

        // ── Builder pages — Elementor / Bricks ────────────────────────────────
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

        // One row per post and builder: the meta key tells which builder
        // displays the media.
        $builder_limit = 2 * ( $limit + 1 );
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $like_sql is a placeholder list built by array_fill() from a count, never from caller data; every value is passed through prepare() as the second argument.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- same pre-deletion safety gate as the post_content scan above, run at most once per delete call; caching it would let a stale result delete an image a builder page still references, rather than buy any real performance.
        $builder_rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT DISTINCT pm.post_id,
                        CASE WHEN pm.meta_key = '_elementor_data' THEN 'elementor_data' ELSE 'bricks_data' END AS source
                   FROM {$wpdb->postmeta} pm
                   INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
                  WHERE pm.meta_key IN ('_elementor_data', '_bricks_page_content_2', '_bricks_page_header_2', '_bricks_page_footer_2')
                    AND ( {$like_sql} )
                    AND p.post_type != 'revision'
                    AND p.post_status != 'trash'
                  LIMIT %d",
                array_merge( $meta_likes, array( $builder_limit ) )
            )
        );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        foreach ( (array) $builder_rows as $row ) {
            $usage[ $row->source ][] = (int) $row->post_id;
        }
        if ( count( (array) $builder_rows ) >= $builder_limit ) {
            // The query stopped before reading every builder match.
            $usage['truncated'][] = 'elementor_data';
            $usage['truncated'][] = 'bricks_data';
        }

        foreach ( array( 'featured_image', 'post_content', 'elementor_data', 'bricks_data' ) as $source ) {
            $ids = array_values( array_unique( $usage[ $source ] ) );
            if ( count( $ids ) > $limit ) {
                $ids = array_slice( $ids, 0, $limit );
                $usage['truncated'][] = $source;
            }
            $usage[ $source ] = $ids;
        }
        $usage['truncated'] = array_values( array_unique( $usage['truncated'] ) );

        return $usage;
    }

    // ─── Endpoint: readable media ─────────────────────────────────────────────

    /**
     * GET media/readable: the media wp2ai can read, listed and counted on the
     * same set (04/12/2026, webndev.io: wp/v2/media and media/count said 88,
     * a walk of every page returned 83).
     *
     * The set is exactly what wp/v2/media returns to wp2ai for the same
     * request, all pages together: wp2ai reads wp/v2/media with the connector
     * secret, which is not a WordPress user, so WordPress serves it to the
     * anonymous user (user 0, context view). WP_REST_Posts_Controller::get_items
     * counts X-WP-Total from its query, then drops from the page every item its
     * check_read_permission() refuses; here the check runs before the count.
     * See readable_media_walk() for how the query and the check are WordPress's
     * own, filters included.
     *
     * Parameters, as get_media: per_page (1-100, default 20), page (from 1),
     * search, media_type (WordPress's own: image, video, audio, text,
     * application). Order: wp/v2/media's orderby=id order=desc.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function handle_get_readable_media($request)
    {
        $per_page   = min(100, max(1, (int) ($request->get_param('per_page') ?? 20)));
        $page       = max(1, (int) ($request->get_param('page') ?? 1));
        $search     = (string) ($request->get_param('search') ?? '');
        $media_type = (string) ($request->get_param('media_type') ?? '');

        $walk = $this->readable_media_walk($search, $media_type, ($page - 1) * $per_page, $per_page);
        if (isset($walk['response'])) {
            return $walk['response'];
        }

        $items = array();
        if (!empty($walk['ids'])) {
            _prime_post_caches($walk['ids'], false, true);
            foreach ($walk['ids'] as $id) {
                $post = get_post($id);
                if ($post instanceof WP_Post) {
                    $items[] = $this->format_media_item($post);
                }
            }
        }

        $total       = (int) $walk['total'];
        $total_pages = max(1, (int) ceil($total / $per_page));

        return new WP_REST_Response(array(
            'success'             => true,
            'media'               => $items,
            'count'               => count($items),
            'total'               => $total,
            'page'                => $page,
            'per_page'            => $per_page,
            'total_pages'         => $total_pages,
            'has_more'            => $page < $total_pages,
            'by_type'             => $walk['by_type'],
            'total_is_exact'      => $walk['exact'],
            'media_trash_enabled' => $this->media_trash_enabled(),
        ), 200);
    }

    /**
     * Walks the media wp/v2/media lets wp2ai read, for one search and
     * media_type, in its order (id descending): counts them, groups them by
     * top-level MIME type and keeps the IDs of positions [$offset, $offset +
     * $limit).
     *
     * The query is WordPress's own. A GET /wp/v2/media request is dispatched
     * internally as the anonymous user, with the parameters wp2ai sends to it
     * (orderby=id, order=desc, search, media_type), so WordPress validates them
     * and builds its WP_Query exactly as for wp2ai, every filter included
     * (rest_attachment_query, pre_get_posts, posts_where, the filename search
     * and media type mapping of WP_REST_Attachments_Controller, which differ
     * between WordPress versions). That one query is caught as it runs: its
     * paging is lifted, it selects only ID, post_parent, post_mime_type,
     * post_status and post_type, and its SQL is taken instead of run, so the
     * controller prepares no item. The SQL is then read here in chunks of
     * READABLE_MEDIA_CHUNK rows.
     *
     * The check is WordPress's own too: the attachments controller's
     * check_read_permission(), as the anonymous user. As long as that method is
     * core's (WP_REST_Posts_Controller, unchanged from WordPress 6.0 to 7.1), an
     * attachment in status inherit whose post type is shown in REST is readable
     * when its parent is 0, missing, or itself readable, whatever else the
     * check would say: its conditions are joined by "or". The parent's
     * readability is therefore decided once per parent, published parents of a
     * post type shown in REST from one light SQL read, every other parent by
     * the controller's own check_read_permission() on the parent. Every other
     * attachment (parent not readable, another status) goes through the
     * controller's own check_read_permission() one by one, so a capability
     * filter (map_meta_cap, user_has_cap) that lets the anonymous user read it
     * counts exactly as in wp/v2/media. When a plugin replaces the controller
     * or overrides that method, every row goes through it one by one.
     *
     * Cost, for N media matching the request: per chunk of READABLE_MEDIA_CHUNK
     * rows, one read of the candidates (5 columns), one light read of their
     * parents not decided yet, and, only when there are some, one read loading
     * the non-published parents and one loading the attachments whose parent is
     * not readable, each then checked by the controller. Memory: one chunk of
     * rows, one boolean per distinct parent and one per ID seen (dedup), and
     * the posts loaded for a full check; never the other posts. Measured
     * (media-readable-scale.sh, 10% of attachments on a draft or a type not in
     * REST): 48,485 candidates, 0.3 s, about 100 queries, +18 MB; 96,970
     * candidates, 0.7 s, about 130 queries, +30 MB.
     *
     * @param string $search     wp/v2/media's search, '' for none.
     * @param string $media_type wp/v2/media's media_type, '' for none.
     * @param int    $offset     First position kept.
     * @param int    $limit      Positions kept, 0 for none (count only).
     * @return array Either ['response' => WP_REST_Response] (the request could
     *               not be mirrored), or ['total' => int, 'by_type' => array,
     *               'ids' => int[], 'exact' => bool].
     */
    private function readable_media_walk($search, $media_type, $offset, $limit)
    {
        global $wpdb;

        $state = array('armed' => false, 'query' => null, 'sql' => null, 'served' => false);

        // rest_attachment_query fires right before WP_REST_Posts_Controller::get_items
        // builds and runs its query: the next attachment WP_Query is that one.
        $arm = function ($args) use (&$state) {
            if (null === $state['query']) {
                $state['armed'] = true;
            }
            return $args;
        };
        $capture = function ($query) use (&$state) {
            if (!$state['armed'] || null !== $state['query'] || !($query instanceof WP_Query)) {
                return;
            }
            $state['armed'] = false;
            $state['query'] = $query;
            // Last on pre_get_posts: every other filter already shaped the query.
            // Only its paging changes: the walk reads every row, in chunks.
            $query->set('nopaging', true);
            $query->set('posts_per_page', -1);
            $query->set('no_found_rows', true);
        };
        $fields = function ($fields_sql, $query) use (&$state, $wpdb) {
            if ($query !== $state['query']) {
                return $fields_sql;
            }
            return "{$wpdb->posts}.ID, {$wpdb->posts}.post_parent, {$wpdb->posts}.post_mime_type, {$wpdb->posts}.post_status, {$wpdb->posts}.post_type";
        };
        $take = function ($posts, $query) use (&$state) {
            if ($query !== $state['query']) {
                return $posts;
            }
            if (null !== $posts) {
                // Another plugin answers this query itself (a search engine
                // plugin): its results are not an SQL this walk can read.
                $state['served'] = true;
                return $posts;
            }
            $state['sql'] = (string) $query->request;
            return array();
        };

        $params = array('orderby' => 'id', 'order' => 'desc', 'page' => 1);
        if ('' !== $search) {
            $params['search'] = $search;
        }
        if ('' !== $media_type) {
            $params['media_type'] = $media_type;
        }

        $previous_user = get_current_user_id();
        wp_set_current_user(0);
        try {
            add_filter('rest_attachment_query', $arm, PHP_INT_MAX);
            add_action('pre_get_posts', $capture, PHP_INT_MAX);
            add_filter('posts_fields_request', $fields, PHP_INT_MAX, 2);
            add_filter('posts_pre_query', $take, PHP_INT_MAX, 2);
            try {
                $inner = new WP_REST_Request('GET', '/wp/v2/media');
                $inner->set_query_params($params);
                $response = rest_do_request($inner);
            } catch (\Throwable $e) {
                $this->log_readable_media_failure('GET /wp/v2/media (internal dispatch)', 0, $e);
                return array('response' => $this->error_response('readable_media_failed', 'WordPress failed while building the media query.', 500));
            } finally {
                remove_filter('rest_attachment_query', $arm, PHP_INT_MAX);
                remove_action('pre_get_posts', $capture, PHP_INT_MAX);
                remove_filter('posts_fields_request', $fields, PHP_INT_MAX);
                remove_filter('posts_pre_query', $take, PHP_INT_MAX);
            }

            if (null === $state['sql']) {
                if ($response instanceof WP_REST_Response && $response->is_error()) {
                    // What wp/v2/media itself answers this request (an invalid
                    // media_type, the route refused...), passed on as it is.
                    $data = (array) $response->get_data();
                    return array('response' => $this->error_response(
                        isset($data['code']) ? (string) $data['code'] : 'readable_media_failed',
                        isset($data['message']) ? (string) $data['message'] : 'wp/v2/media refused the request.',
                        (int) $response->get_status()
                    ));
                }
                return array('response' => $this->error_response(
                    'readable_media_unmirrored',
                    $state['served']
                        ? 'Another plugin answers the media query itself: the readable media cannot be listed from it.'
                        : 'The media query of wp/v2/media could not be read on this site.',
                    501
                ));
            }

            return $this->readable_media_rows($state['sql'], $offset, $limit);
        } finally {
            wp_set_current_user($previous_user);
        }
    }

    /**
     * Second half of readable_media_walk(), run as the anonymous user: reads
     * the caught SQL in chunks and applies the read check (see there).
     *
     * @param string $sql    The SQL of wp/v2/media's query, without paging.
     * @param int    $offset First position kept.
     * @param int    $limit  Positions kept.
     * @return array
     */
    private function readable_media_rows($sql, $offset, $limit)
    {
        global $wpdb;

        $type_object = get_post_type_object('attachment');
        $controller  = $type_object ? $type_object->get_rest_controller() : null;
        if (!($controller instanceof WP_REST_Controller) || !method_exists($controller, 'check_read_permission')) {
            return array('response' => $this->error_response('readable_media_unmirrored', 'The media REST controller is not available on this site.', 501));
        }

        $exact    = true;
        $type_ok  = null;
        $fast     = false;
        try {
            $check_method = new ReflectionMethod($controller, 'check_read_permission');
            if ($controller instanceof WP_REST_Posts_Controller
                && 'WP_REST_Posts_Controller' === $check_method->getDeclaringClass()->getName()
                && method_exists($controller, 'check_is_post_type_allowed')) {
                $allowed_method = new ReflectionMethod($controller, 'check_is_post_type_allowed');
                if ('WP_REST_Posts_Controller' === $allowed_method->getDeclaringClass()->getName()) {
                    $allowed_method->setAccessible(true);
                    $type_ok = function ($post_type) use ($allowed_method, $controller) {
                        return (bool) $allowed_method->invoke($controller, $post_type);
                    };
                    $fast = $type_ok('attachment');
                }
            }
        } catch (\Throwable $e) {
            $this->log_readable_media_failure('attachments controller inspection', 0, $e);
            $fast = false;
        }

        // The controller's own check, on one post.
        $check = function ($post_id) use ($controller, &$exact) {
            $post = get_post((int) $post_id);
            if (!($post instanceof WP_Post)) {
                return false;
            }
            try {
                return (bool) $controller->check_read_permission($post);
            } catch (\Throwable $e) {
                $this->log_readable_media_failure(get_class($controller) . '::check_read_permission', (int) $post_id, $e);
                $exact = false;
                return false;
            }
        };

        $parent_ok = array();
        $seen      = array();
        $total     = 0;
        $by_type   = array();
        $ids       = array();
        $chunk     = (int) self::READABLE_MEDIA_CHUNK;
        $sql       = rtrim($sql);
        // A LIMIT another plugin set on this query is kept: the query is then read once.
        $chunked   = !preg_match('/\sLIMIT\s+\d+(\s*,\s*\d+)?(\s+OFFSET\s+\d+)?$/i', $sql);

        for ($start = 0; ; $start += $chunk) {
            $read = $chunked ? $sql . ' LIMIT ' . (int) $start . ', ' . $chunk : $sql;
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is the request WP_Query itself built and prepared for wp/v2/media's query (readable_media_walk()), read in chunks of fixed integers; nothing here comes from the caller.
            $rows = $wpdb->get_results($read, ARRAY_A);
            if ('' !== (string) $wpdb->last_error || !is_array($rows)) {
                return array('response' => $this->error_response('readable_media_failed', 'The media query failed on this site.', 500));
            }

            if ($fast) {
                // Parents of this chunk not decided yet, read once, lightly.
                $pending = array();
                foreach ($rows as $row) {
                    $parent = (int) ($row['post_parent'] ?? 0);
                    if ($parent > 0 && !isset($parent_ok[$parent])) {
                        $pending[$parent] = true;
                    }
                }
                foreach (array_chunk(array_keys($pending), 1000) as $parents) {
                    $placeholders = implode(',', array_fill(0, count($parents), '%d'));
                    // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $placeholders is a %d list built by array_fill() from a count, never from caller data; every ID goes through prepare().
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- type and status of at most 1000 parents per read, to decide their readability without loading whole posts.
                    $found = $wpdb->get_results($wpdb->prepare("SELECT ID, post_type, post_status FROM {$wpdb->posts} WHERE ID IN ($placeholders)", $parents), ARRAY_A);
                    // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
                    $known = array();
                    foreach ((array) $found as $p) {
                        $known[(int) $p['ID']] = $p;
                    }
                    $full = array();
                    foreach ($parents as $parent) {
                        if (!isset($known[$parent])) {
                            // No such post: check_read_permission() falls through
                            // to "inherit without a parent", readable.
                            $parent_ok[$parent] = true;
                        } elseif ('publish' === $known[$parent]['post_status'] && $type_ok((string) $known[$parent]['post_type'])) {
                            $parent_ok[$parent] = true;
                        } else {
                            $full[] = $parent;
                        }
                    }
                    if ($full) {
                        _prime_post_caches($full, false, false);
                        foreach ($full as $parent) {
                            $parent_ok[$parent] = $check($parent);
                        }
                    }
                }
            }

            // Decided without loading the attachment (see readable_media_walk()),
            // or left to the controller's own check, loaded in one read per chunk.
            $decided = array();
            $full    = array();
            foreach ($rows as $index => $row) {
                $id = (int) ($row['ID'] ?? 0);
                if ($id <= 0 || isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
                if ($fast && 'inherit' === ($row['post_status'] ?? '') && 'attachment' === ($row['post_type'] ?? '')) {
                    $parent = (int) ($row['post_parent'] ?? 0);
                    if ($parent <= 0 || !empty($parent_ok[$parent])) {
                        $decided[$index] = true;
                        continue;
                    }
                }
                $full[$index] = $id;
            }
            if ($full) {
                _prime_post_caches(array_values($full), false, true);
                foreach ($full as $index => $id) {
                    $decided[$index] = $check($id);
                }
            }
            ksort($decided);

            foreach ($decided as $index => $readable) {
                if (!$readable) {
                    continue;
                }
                $id = (int) $rows[$index]['ID'];
                if ($total >= $offset && $total < $offset + $limit) {
                    $ids[] = $id;
                }
                $total++;
                $group = $this->media_type_group((string) ($rows[$index]['post_mime_type'] ?? ''));
                $by_type[$group] = ($by_type[$group] ?? 0) + 1;
            }

            if (!$chunked || count($rows) < $chunk) {
                break;
            }
        }

        return array('total' => $total, 'by_type' => $by_type, 'ids' => $ids, 'exact' => $exact);
    }

    /**
     * The top-level type a media is counted under: 'image/jpeg' → 'image', a
     * MIME type without a slash as it is, an empty one 'unknown'.
     *
     * @param string $mime MIME type.
     * @return string
     */
    private function media_type_group($mime)
    {
        $group = strstr($mime, '/', true);
        if (false === $group) {
            $group = $mime;
        }
        return '' === $group ? 'unknown' : $group;
    }

    /**
     * Logs a call into WordPress or third-party code that threw while the
     * readable media were walked: the call, the media concerned, the exception
     * class, its cleaned message and file:line.
     *
     * @param string     $call    What was called.
     * @param int        $post_id Post or attachment concerned, 0 for none.
     * @param \Throwable $e       What it threw.
     * @return void
     */
    private function log_readable_media_failure($call, $post_id, $e)
    {
        $file = $this->scrub_seo_warning_file($e->getFile());
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
        error_log(sprintf(
            'wp2ai: readable media, %s failed for post %d — %s: %s in %s:%d.',
            $call,
            (int) $post_id,
            get_class($e),
            substr((string) $e->getMessage(), 0, 500),
            null !== $file ? $file : 'unknown file',
            (int) $e->getLine()
        ));
    }

    // ─── Endpoint: count media ────────────────────────────────────────────────

    /**
     * Returns the total count of media wp2ai can read, broken down by top-level
     * type (image, video, audio, application, etc.): the same set as GET
     * media/readable with no filter (readable_media_walk()), so its total is
     * that route's, trashed media excluded. Called by MCP count_media tool.
     *
     * Shape kept for older MCP versions: total and by_type, plus
     * total_is_exact. When the readable media cannot be walked on the site, the
     * total falls back to wp_count_attachments() without the trash, with
     * total_is_exact false.
     */
    public function handle_count_media( $request ) {
        $walk = $this->readable_media_walk('', '', 0, 0);
        if (!isset($walk['response'])) {
            return new WP_REST_Response( array(
                'total'          => (int) $walk['total'],
                'by_type'        => $walk['by_type'],
                'total_is_exact' => (bool) $walk['exact'],
            ), 200 );
        }

        $counts  = wp_count_attachments();
        $total   = 0;
        $by_type = array();

        // wp_count_attachments() returns an object with MIME types as properties,
        // and the trashed media under 'trash': left out.
        foreach ( (array) $counts as $mime => $count ) {
            if ( 'trash' === $mime ) {
                continue;
            }
            $group = $this->media_type_group( (string) $mime );
            $by_type[ $group ] = ( $by_type[ $group ] ?? 0 ) + (int) $count;
            $total += (int) $count;
        }

        return new WP_REST_Response( array(
            'total'          => $total,
            'by_type'        => $by_type,
            'total_is_exact' => false,
        ), 200 );
    }

}

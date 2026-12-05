<?php
/**
 * Reading the rendered page: fetches a post as a visitor sees it, records failed reads, and extracts the signals of its rendered HTML.
 *
 * Part of WP2AI_REST_API (includes/class-wp2ai-rest-api.php), which holds
 * the constants and the state this code uses.
 */

if (! defined('ABSPATH')) {
    exit;
}

trait WP2AI_Rendered_Page_Module
{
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
     * On failure it returns null and leaves why in $this->page_read_failure
     * (see page_read_failed()), for the caller to log and report.
     *
     * @param  int $wp_post_id  WordPress post ID.
     * @param  int $timeout     Seconds the HTTP read may take (1 or more).
     * @return array|null       Associative array of SEO fields, or null on failure.
     */
    private function scrape_rendered_page( $wp_post_id, $timeout = 10 )
    {
        $this->page_read_failure = null;

        $url = get_permalink( (int) $wp_post_id );
        if ( empty( $url ) ) {
            return $this->page_read_failed( 'no_permalink', null, 'WordPress returned no permalink for the post', '' );
        }
        $page_url = $url;

        // Always the page as it is now, never a copy kept by a page cache
        // (LiteSpeed Cache, WP Rocket, Varnish, a CDN) from before the last
        // change: a query parameter no cache has seen yet, plus request
        // headers asking every cache on the way not to answer from storage.
        // The site's cache itself is never purged: other visitors keep it.
        $url = add_query_arg( 'wp2ai_fresh', wp_generate_uuid4(), $url );

        // A maintenance or coming-soon page the site shows to visitors
        // (WP2AI_Maintenance). One the connector does not cover cannot be
        // lifted: the page is not read, and wp2ai is told which one it is.
        $solutions = WP2AI_Maintenance::active();
        $uncovered = array_values( array_filter( $solutions, function ( $s ) { return ! $s['covered']; } ) );
        if ( ! empty( $uncovered ) ) {
            return $this->page_read_failed( 'maintenance', null, sprintf( '%s active: not lifted by the connector', implode( ', ', array_column( $uncovered, 'id' ) ) ), $page_url,
                $this->maintenance_facts( $solutions, 'none', array() ) );
        }

        $headers = array(
            'Cache-Control' => 'no-cache, no-store, max-age=0',
            'Pragma'        => 'no-cache',
        );

        // Redirects are never followed by the HTTP client: what another page
        // answers is never taken for this one (rendered_redirect()). Only a
        // redirect to this same page under its canonical form is followed
        // (rendered_redirect_same_page()), at most twice, within the read's
        // own time.
        $deadline = microtime( true ) + max( 1, (int) $timeout );
        $hops     = 0;
        $facts    = null;
        while ( true ) {
            $hop_timeout = 0 === $hops ? max( 1, (int) $timeout ) : (int) ceil( $deadline - microtime( true ) );
            if ( $hop_timeout < 1 ) {
                return $this->page_read_failed( 'timeout', null, 'no time left to follow the redirect to the canonical address', $page_url, $facts );
            }

            // A covered one is lifted for this read alone, by a read pass
            // (WP2AI_Read_Pass): single-use, bound to this address, valid for
            // this read's time. Never logged, never sent to wp2ai. A followed
            // redirect is a new request: it carries a pass of its own.
            $pass = empty( $solutions ) ? null : WP2AI_Read_Pass::issue( $url, $hop_timeout );
            if ( null !== $pass ) {
                $headers[ WP2AI_Read_Pass::HEADER ] = $pass['token'];
            }

            $response = wp_remote_get( $url, array(
                'timeout'     => $hop_timeout,
                'redirection' => 0,
                'user-agent'  => 'wp2ai-scraper/1.0 (+https://app.wp2ai.io)',
                'headers'     => $headers,
            ) );
            unset( $headers[ WP2AI_Read_Pass::HEADER ] );

            $seen  = null !== $pass ? WP2AI_Read_Pass::settle( $pass ) : array( 'honored' => false, 'consulted' => array() );
            $facts = empty( $solutions ) ? null : $this->maintenance_facts(
                $solutions,
                null === $pass ? 'unavailable' : ( $seen['honored'] ? 'honored' : 'not_received' ),
                $seen['consulted']
            );

            if ( is_wp_error( $response ) ) {
                $message = (string) $response->get_error_message();
                // cURL error 28 / "Operation timed out": the site did not answer in time.
                $cause = preg_match( '/timed out|cURL error 28\b/i', $message ) ? 'timeout' : 'transport';
                return $this->page_read_failed( $cause, null, $response->get_error_code() . ': ' . $message, $page_url, $facts );
            }

            $status = (int) wp_remote_retrieve_response_code( $response );
            $html   = (string) wp_remote_retrieve_body( $response );

            // A maintenance or coming-soon page answers in place of the post
            // (with a 503, or a 200): reading it would record that page's title
            // and description as the post's.
            $served = WP2AI_Maintenance::served_by( $status, $html, (string) wp_remote_retrieve_header( $response, 'retry-after' ) );
            if ( null !== $served ) {
                return $this->page_read_failed( 'maintenance', $status, sprintf( 'maintenance or coming-soon page served (%s, HTTP %d)', $served, $status ), $page_url,
                    null !== $facts ? $facts : $this->maintenance_facts( array( array( 'id' => $served, 'mode' => null, 'covered' => false ) ), 'none', array() ) );
            }

            // The same page under its canonical form (a server or WordPress
            // redirect that may never reach the plugin, so before the pass
            // check below): read there.
            $redirect = $this->rendered_redirect( $response, $status, $url );
            if ( null !== $redirect && $hops < 2 && $this->rendered_redirect_same_page( $page_url, $redirect['location'] ) ) {
                $url = add_query_arg( 'wp2ai_fresh', wp_generate_uuid4(), $redirect['location'] );
                ++$hops;
                continue;
            }
            break;
        }

        // A covered solution is active but the pass never reached WordPress
        // (a page or host cache answered, a proxy dropped the header): what
        // came back cannot be taken for the post. A redirect that did not go
        // through WordPress with the pass may be the maintenance page's own.
        if ( null !== $facts && ! $seen['honored'] ) {
            return $this->page_read_failed( 'maintenance', $status, sprintf( '%s active: the read pass did not reach WordPress (%s)', implode( ', ', array_column( $solutions, 'id' ) ), $facts['pass'] ), $page_url, $facts );
        }

        // The page sends visitors elsewhere (a redirection rule, a moved page,
        // WooCommerce's checkout with an empty cart): a fact about the page,
        // reported as such; nothing measured on the destination is sent.
        if ( null !== $redirect ) {
            $fact = $this->rendered_redirect_fact( $redirect, $page_url );
            return $this->page_read_failed( 'redirect', $status, sprintf( 'HTTP %d redirect to %s', $status, $fact['same_site'] ? $fact['path'] . ' on this site' : 'another site' ), $page_url, $facts, $fact );
        }

        if ( $status < 200 || $status >= 300 ) {
            return $this->page_read_failed( 'http_' . $status, $status, 'HTTP ' . $status, $page_url, $facts );
        }

        if ( '' === $html ) {
            return $this->page_read_failed( 'empty_body', $status, 'HTTP ' . $status . ' with an empty body', $page_url, $facts );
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

        // rendered_has_media, rendered_action_elements, rendered_anchor_ids:
        // facts read from this same HTML, null when they cannot be read with
        // certainty. Never a reason for the read above to fail.
        // display_lists: the lists the post's stored content builds at
        // display time, on every read page (an empty array when none, null
        // when they could not be read); with whether the page is the posts
        // page or a WooCommerce page, they decide whether its zone is sent
        // as HTML (rendered_zone_html_reasons()). So does a stored content
        // nearly empty under a zone that is not (stored_content_empty),
        // measured only when the zone holds enough text to qualify.
        $lists   = $this->display_time_lists_guarded( (int) $wp_post_id );
        $stored  = function () use ( $wp_post_id ) {
            return $this->stored_content_chars_guarded( (int) $wp_post_id );
        };
        $signals = $this->rendered_page_signals( $html, $page_url, (int) $wp_post_id, $this->rendered_zone_html_reasons( (int) $wp_post_id, $lists ), $stored );
        $signals['display_lists'] = $lists;

        // Read while a maintenance or coming-soon page is active: which one,
        // and whether this read lifted it. Absent on a site without one.
        if ( null !== $facts ) {
            $signals['page_read'] = array( 'maintenance' => $facts );
        }

        return array_merge( array(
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
        ), $signals );
    }

    /**
     * scrape_rendered_page(), for callers that must not stop on one page: its
     * permalink and HTTP reads run filters any plugin can hook. A throw is a
     * page that could not be read, null, as when the fetch fails; logged.
     *
     * @param int $wp_post_id WordPress post ID.
     * @param int $timeout    Seconds the page read may take, 1 or more.
     * @return array|null
     */
    private function scrape_rendered_page_guarded( $wp_post_id, $timeout = 10 )
    {
        try {
            return $this->scrape_rendered_page( $wp_post_id, $timeout );
        } catch ( \Throwable $e ) {
            return $this->page_read_failed( 'exception', null, sprintf( '%s: %s in %s:%d', get_class( $e ), $e->getMessage(), $e->getFile(), $e->getLine() ), '' );
        }
    }

    /**
     * Records why the page read failed, for page_read_failure; returns null.
     *
     * @param string   $cause       Snake_case token, used in the reason sent to wp2ai.
     * @param int|null $http_status Status of the answer, when there was one.
     * @param string   $detail      What happened, for the log.
     * @param string   $url         Permalink read, without the cache-busting parameter.
     * @param array|null $maintenance maintenance_facts(), when a maintenance or
     *                                coming-soon page was active or served.
     * @param array|null $redirect    rendered_redirect_fact(), when the page
     *                                answered with a redirect (cause redirect).
     * @return null
     */
    private function page_read_failed( $cause, $http_status, $detail, $url, $maintenance = null, $redirect = null )
    {
        $this->page_read_failure = array(
            'cause'       => (string) $cause,
            'http_status' => null === $http_status ? null : (int) $http_status,
            'detail'      => substr( (string) $detail, 0, 500 ),
            'url'         => (string) $url,
        );
        if ( null !== $maintenance ) {
            $this->page_read_failure['maintenance'] = $maintenance;
        }
        if ( null !== $redirect ) {
            $this->page_read_failure['redirect'] = $redirect;
        }
        return null;
    }

    /**
     * The redirect a page read was answered with, or null when the answer is
     * not one: a 301, 302, 303, 307 or 308 with a Location header.
     *
     * @param array|WP_Error $response    wp_remote_get() answer.
     * @param int            $status      Its HTTP status.
     * @param string         $request_url Address that was requested, a relative Location is resolved against it.
     * @return array|null { status: int, location: string (absolute) }
     */
    private function rendered_redirect( $response, $status, $request_url )
    {
        if ( ! in_array( (int) $status, array( 301, 302, 303, 307, 308 ), true ) ) {
            return null;
        }
        $location = wp_remote_retrieve_header( $response, 'location' );
        if ( is_array( $location ) ) {
            $location = (string) reset( $location );
        }
        $location = trim( (string) $location );
        if ( '' === $location ) {
            return null;
        }
        return array(
            'status'   => (int) $status,
            'location' => WP_Http::make_absolute_url( $location, (string) $request_url ),
        );
    }

    /**
     * Whether a redirect leads to the page itself under its canonical form,
     * the one redirect a read follows: only a trailing slash added or removed,
     * http turned into https, or www. added to the host. Same port, same path
     * otherwise, same query (the wp2ai_fresh parameter aside), no credentials.
     * Never https to http, a host losing www., another path or another query:
     * those may be another page, or the same page under a weaker address.
     *
     * @param string $page_url The post's permalink.
     * @param string $location Absolute destination of the redirect.
     * @return bool
     */
    private function rendered_redirect_same_page( $page_url, $location )
    {
        $from = wp_parse_url( (string) $page_url );
        $to   = wp_parse_url( (string) $location );
        if ( ! is_array( $from ) || ! is_array( $to ) || empty( $from['host'] ) || empty( $to['host'] ) || isset( $to['user'] ) || isset( $to['pass'] ) ) {
            return false;
        }
        $from_scheme = strtolower( isset( $from['scheme'] ) ? $from['scheme'] : '' );
        $to_scheme   = strtolower( isset( $to['scheme'] ) ? $to['scheme'] : '' );
        if ( $to_scheme !== $from_scheme && ! ( 'http' === $from_scheme && 'https' === $to_scheme ) ) {
            return false;
        }
        $from_host = strtolower( $from['host'] );
        $to_host   = strtolower( $to['host'] );
        if ( $to_host !== $from_host && $to_host !== 'www.' . $from_host ) {
            return false;
        }
        if ( ( isset( $from['port'] ) ? (int) $from['port'] : 0 ) !== ( isset( $to['port'] ) ? (int) $to['port'] : 0 ) ) {
            return false;
        }
        $from_path = rtrim( isset( $from['path'] ) ? $from['path'] : '', '/' );
        $to_path   = rtrim( isset( $to['path'] ) ? $to['path'] : '', '/' );
        if ( $to_path !== $from_path ) {
            return false;
        }
        $query = function ( array $parts ) {
            $vars = array();
            if ( isset( $parts['query'] ) ) {
                parse_str( $parts['query'], $vars );
            }
            unset( $vars['wp2ai_fresh'] );
            ksort( $vars );
            return $vars;
        };
        return $query( $from ) === $query( $to );
    }

    /**
     * What wp2ai is told of a redirect: identifiers only, never the full
     * destination address of another site nor any query string.
     *
     * @param array  $redirect rendered_redirect().
     * @param string $page_url The post's permalink.
     * @return array { status: int, same_site: bool, path: string|null }
     *               path: the destination path on this site (no query, no
     *               fragment), null when the destination is another site.
     */
    private function rendered_redirect_fact( array $redirect, $page_url )
    {
        $bare = function ( $host ) {
            $host = strtolower( (string) $host );
            return 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : $host;
        };
        $to        = wp_parse_url( (string) $redirect['location'] );
        $to        = is_array( $to ) ? $to : array();
        $same_site = isset( $to['host'] ) && '' !== $to['host'] && $bare( $to['host'] ) === $bare( wp_parse_url( (string) $page_url, PHP_URL_HOST ) );
        $path      = null;
        if ( $same_site ) {
            $path = preg_replace( '/[\x00-\x1F\x7F]/', '', isset( $to['path'] ) && '' !== $to['path'] ? (string) $to['path'] : '/' );
            $path = substr( $path, 0, 255 );
        }
        return array(
            'status'    => (int) $redirect['status'],
            'same_site' => $same_site,
            'path'      => $path,
        );
    }

    /**
     * What wp2ai is told of a maintenance or coming-soon page met by a read:
     * facts only, wp2ai decides what they mean.
     *
     * @param array[]  $solutions Active solutions (WP2AI_Maintenance::active()),
     *                            each { id, mode, covered }.
     * @param string   $pass      none (no pass: no covered solution), unavailable
     *                            (none could be issued), honored (it reached
     *                            WordPress and let the request through),
     *                            not_received (it never reached WordPress).
     * @param string[] $lifted    Solutions that asked and were answered to let
     *                            the read through.
     * @return array { solutions, pass, lifted, bypassed }
     */
    private function maintenance_facts( array $solutions, $pass, array $lifted )
    {
        return array(
            'solutions' => array_values( $solutions ),
            'pass'      => (string) $pass,
            'lifted'    => array_values( $lifted ),
            'bypassed'  => ! empty( $lifted ),
        );
    }

    /**
     * Logs a failed page read with its cause and counts it against the page:
     * the page stays to be read again, after the same backoff as the wp2ai API
     * retries (api_retry_delay(): 5 min, doubling, at most 1 h), up to
     * PAGE_READ_MAX_ATTEMPTS failures in a row. Shared by the cron read and
     * sync-and-scrape, so a page failing on both is not hammered by either.
     * A redirect (cause redirect) is a fact about the page, not a failure that
     * may pass: the page leaves the local read queue at once, its count reset.
     *
     * Never throws: option filters any plugin can hook are guarded, and a
     * failure to keep the count only loses the backoff, logged.
     *
     * @param int   $wp_post_id WordPress post ID.
     * @param array $failure    $this->page_read_failure.
     * @param string $path      'cron' | 'sync-and-scrape', for the log.
     * @return bool Whether the page is still to be read (false once
     *              PAGE_READ_MAX_ATTEMPTS is reached, or on a redirect: the count is reset).
     */
    private function note_page_read_failure( $wp_post_id, array $failure, $path )
    {
        $wp_post_id = (int) $wp_post_id;
        $attempts   = 1;
        $settled    = 'redirect' === $failure['cause'];
        $retry      = ! $settled;
        try {
            $failures = (array) get_option( self::PAGE_READ_FAILURES_OPTION, array() );
            $previous = isset( $failures[ $wp_post_id ]['attempts'] ) ? (int) $failures[ $wp_post_id ]['attempts'] : 0;
            $attempts = $previous + 1;
            if ( $settled || $attempts >= self::PAGE_READ_MAX_ATTEMPTS ) {
                unset( $failures[ $wp_post_id ] );
                $retry = false;
            } else {
                $failures[ $wp_post_id ] = array(
                    'attempts' => $attempts,
                    'next_at'  => time() + $this->api_retry_delay( $attempts ),
                    'cause'    => $failure['cause'],
                );
            }
            update_option( self::PAGE_READ_FAILURES_OPTION, $failures, false );
        } catch ( \Throwable $e ) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log( sprintf( 'wp2ai: the failed read of post %d could not be counted — %s: %s in %s:%d. It is read again on the next pass, without backoff.', $wp_post_id, get_class( $e ), $e->getMessage(), $e->getFile(), $e->getLine() ) );
        }

        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
        error_log( sprintf(
            'wp2ai: published page of post %d not read (%s, %s) — %s%s. %s',
            $wp_post_id,
            $path,
            $failure['cause'],
            $failure['detail'],
            '' !== $failure['url'] ? ' at ' . $failure['url'] : '',
            $settled
                ? 'The page redirects: left out of the local read queue; reported to wp2ai.'
                : ( $retry
                ? sprintf( 'Read again in %d min (failure %d of %d); reported to wp2ai.', (int) round( $this->api_retry_delay( $attempts ) / 60 ), $attempts, self::PAGE_READ_MAX_ATTEMPTS )
                : sprintf( 'Failed %d times in a row: left out of the local read queue; reported to wp2ai, which reads it again later.', $attempts ) )
        ) );

        return $retry;
    }

    /**
     * Forgets the failed-read count of pages that have just been read.
     *
     * @param int[] $wp_post_ids Post IDs read successfully.
     * @return void
     */
    private function clear_page_read_failures( array $wp_post_ids )
    {
        // Option filters any plugin can hook: a throw only leaves a stale
        // backoff behind, logged; the page was read all the same.
        try {
            $failures = (array) get_option( self::PAGE_READ_FAILURES_OPTION, array() );
            if ( empty( $failures ) ) {
                return;
            }
            $kept = array_diff_key( $failures, array_flip( array_map( 'intval', $wp_post_ids ) ) );
            if ( count( $kept ) !== count( $failures ) ) {
                update_option( self::PAGE_READ_FAILURES_OPTION, $kept, false );
            }
        } catch ( \Throwable $e ) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log( sprintf( 'wp2ai: the failed-read count of posts %s could not be cleared — %s: %s in %s:%d.', implode( ', ', array_map( 'intval', $wp_post_ids ) ), get_class( $e ), $e->getMessage(), $e->getFile(), $e->getLine() ) );
        }
    }

    /**
     * Reports a failed cron page read to wp2ai through enqueue_post_processing,
     * whose reason ("page_read_failed_<cause>", e.g. page_read_failed_timeout,
     * page_read_failed_http_503, page_read_failed_maintenance) is kept on
     * wp2ai's processing queue for diagnosis. The request also has wp2ai read
     * the page itself before its next analysis (sync-and-scrape), so the page
     * is read again from both sides.
     *
     * Only the cron read reports this way: sync-and-scrape is called by wp2ai
     * itself and answers the cause in its response. Never throws; a report
     * that cannot be sent is logged, not retried.
     *
     * @param int   $wp_post_id WordPress post ID.
     * @param array $failure    $this->page_read_failure.
     * @return void
     */
    private function report_page_read_failure( $wp_post_id, array $failure )
    {
        $connector_id     = (string) WP2AI_Storage::get( 'connector_id' );
        $connector_secret = (string) WP2AI_Storage::get( 'connector_secret' );
        if ( '' === $connector_id || '' === $connector_secret ) {
            return;
        }
        // enqueue_post_processing accepts ^[a-z][a-z0-9_]{0,39}$.
        $reason = substr( 'page_read_failed_' . preg_replace( '/[^a-z0-9_]/', '_', strtolower( $failure['cause'] ) ), 0, 40 );
        try {
            $response = wp_remote_post(
                trailingslashit( WP2AI_API_BASE_URL ) . 'enqueue_post_processing',
                array(
                    'timeout'  => 3,
                    'blocking' => true,
                    'headers'  => array( 'Content-Type' => 'application/json' ),
                    'body'     => wp_json_encode( array(
                        'connector_id'          => $connector_id,
                        'connector_secret_hash' => hash( 'sha256', $connector_secret ),
                        'wp_post_id'            => (int) $wp_post_id,
                        'mode'                  => 'deferred',
                        'needs_resync'          => false,
                        'reason'                => $reason,
                    ) ),
                )
            );
        } catch ( \Throwable $e ) {
            $response = new WP_Error( 'http_request_failed', sprintf( 'The HTTP request to enqueue_post_processing threw %s: %s', get_class( $e ), $e->getMessage() ) );
        }
        $api_failure = $this->api_response_failure( $response );
        if ( null !== $api_failure ) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log( sprintf( 'wp2ai: failed read of post %d not reported to wp2ai — %s. Not retried: the page stays to be read.', (int) $wp_post_id, $this->describe_api_failure( $api_failure ) ) );
        }
    }

    /**
     * Runs one source inference of scrape_rendered_page(): null when it throws.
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
     * The rendered-page signals sent in the seo_only payload, each null when
     * it could not be read: the first two when the page could not be read or
     * its content zone delimited, rendered_anchor_ids, which covers the whole
     * page, only when the page could not be read:
     *   rendered_has_media       bool|null   rendered_zone_has_media()
     *   rendered_action_elements array|null  rendered_zone_action_elements()
     *   rendered_anchor_ids      array|null  rendered_anchor_ids()
     *
     * @return array{rendered_has_media: null, rendered_action_elements: null, rendered_anchor_ids: null}
     */
    private function rendered_page_signals_unknown()
    {
        return array(
            'rendered_has_media'       => null,
            'rendered_action_elements' => null,
            'rendered_anchor_ids'      => null,
        );
    }

    /**
     * Reads the rendered-page signals from the page's HTML.
     *
     * Never throws and never fails the page read: a page too heavy to parse
     * (RENDERED_PAGE_MAX_BYTES) or HTML that does not parse gives the three
     * signals null. rendered_anchor_ids covers the whole page, so it never
     * depends on the content zone: a zone that cannot be delimited with
     * certainty gives null to rendered_has_media and rendered_action_elements
     * only. Each part is read on its own, so a Throwable in one leaves the
     * other standing. wp2ai suspends the rules whose signal is null. Every
     * null is logged with the URL; an undelimited zone also names the active
     * theme, so its markup can be looked at.
     *
     * Then the facts of the read itself (rendered_read_facts()): the landmark
     * list applied, what the page shows at its top and bottom when no zone
     * could be delimited, and the zone's HTML for the pages that need it.
     *
     * @param string   $html          Page HTML.
     * @param string   $url           Permalink read, without the cache-busting parameter.
     * @param int      $wp_post_id    WordPress post ID, for the log.
     * @param string[] $zone_html_for Why the zone's HTML is sent
     *                                (rendered_zone_html_reasons()); empty: not sent.
     * @param callable|null $stored_chars The stored text's length
     *                                (stored_content_chars_guarded()), measured
     *                                only when needed; null: not considered.
     * @return array See rendered_page_signals_unknown().
     */
    private function rendered_page_signals($html, $url, $wp_post_id, array $zone_html_for = array(), $stored_chars = null)
    {
        $doc     = null;
        $zone    = null;
        $signals = $this->rendered_page_zone_signals($html, $url, $wp_post_id, $doc, $zone);
        return $this->rendered_read_facts($signals, $doc, $zone, $zone_html_for, $url, $wp_post_id, $stored_chars);
    }

    /**
     * The signals of rendered_page_signals(), as they were before the facts
     * of the read: their values do not depend on them.
     *
     * @param string           $html       Page HTML.
     * @param string           $url        Permalink read.
     * @param int              $wp_post_id WordPress post ID, for the log.
     * @param DOMDocument|null $doc        Set to the parsed page, when it parsed.
     * @param array|null       $zone       Set to rendered_content_zone(), when it ran.
     * @return array
     */
    private function rendered_page_zone_signals($html, $url, $wp_post_id, &$doc, &$zone)
    {
        // rendered_structure and rendered_signals_unknown_reason are sent only
        // for a page that was read. rendered_structure is null when the content
        // zone cannot be measured (see rendered_zone_structure()); the reason
        // says why rendered_has_media and rendered_action_elements are null —
        // too_large, unparsable, no_header_landmark, no_footer_landmark,
        // footer_before_header, extra_landmark or exception — and is null when
        // they are known.
        $unknown = $this->rendered_page_signals_unknown() + array('rendered_structure' => null, 'rendered_signals_unknown_reason' => 'exception');
        try {
            // Script and style contents and data: URI payloads serve no signal:
            // they are emptied before the size limit applies, and never parsed.
            $html = $this->rendered_html_without_payloads($html);
            if (strlen($html) > self::RENDERED_PAGE_MAX_BYTES) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
                error_log(sprintf('wp2ai: rendered page of post %d not analysed — %d bytes without its scripts, styles and data: URIs, over the %d-byte limit, at %s. Its rendered signals are sent null.', (int) $wp_post_id, strlen($html), self::RENDERED_PAGE_MAX_BYTES, $url));
                $unknown['rendered_signals_unknown_reason'] = 'too_large';
                return $unknown;
            }
            $doc = $this->parse_rendered_html($html);
            if (null === $doc) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
                error_log(sprintf('wp2ai: rendered page of post %d not analysed — %s, at %s. Its rendered signals are sent null.', (int) $wp_post_id, class_exists('DOMDocument') ? 'its HTML could not be parsed' : 'the PHP DOM extension is missing', $url));
                $unknown['rendered_signals_unknown_reason'] = 'unparsable';
                return $unknown;
            }
        } catch (\Throwable $e) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf('wp2ai: rendered page of post %d not analysed — %s: %s in %s:%d, at %s. Its rendered signals are sent null; the page read itself stands.', (int) $wp_post_id, get_class($e), $e->getMessage(), $e->getFile(), $e->getLine(), $url));
            return $unknown;
        }

        $signals = $unknown;
        try {
            $signals['rendered_anchor_ids'] = $this->rendered_anchor_ids($doc);
        } catch (\Throwable $e) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf('wp2ai: rendered page of post %d: anchor ids not read — %s: %s in %s:%d, at %s. rendered_anchor_ids is sent null; the page read itself stands.', (int) $wp_post_id, get_class($e), $e->getMessage(), $e->getFile(), $e->getLine(), $url));
        }

        try {
            $zone = $this->rendered_content_zone($doc);
            if (null === $zone['zone']) {
                $theme = wp_get_theme();
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
                error_log(sprintf(
                    'wp2ai: rendered page of post %d: content zone not delimited — %s — at %s, active theme %s (%s, parent %s). rendered_has_media and rendered_action_elements are sent null; rendered_anchor_ids is read on the whole page.',
                    (int) $wp_post_id,
                    $zone['reason'],
                    $url,
                    (string) $theme->get('Name'),
                    (string) get_stylesheet(),
                    (string) get_template()
                ));
                $signals['rendered_signals_unknown_reason'] = $zone['code'];
                return $signals;
            }
            $signals['rendered_has_media']       = $this->rendered_zone_has_media($zone['zone']);
            $signals['rendered_action_elements'] = $this->rendered_zone_action_elements($zone['zone']);
            $signals['rendered_signals_unknown_reason'] = null;
        } catch (\Throwable $e) {
            $signals['rendered_has_media']       = null;
            $signals['rendered_action_elements'] = null;
            $signals['rendered_signals_unknown_reason'] = 'exception';
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf('wp2ai: rendered page of post %d: content zone not analysed — %s: %s in %s:%d, at %s. rendered_has_media and rendered_action_elements are sent null; the page read itself stands.', (int) $wp_post_id, get_class($e), $e->getMessage(), $e->getFile(), $e->getLine(), $url));
            return $signals;
        }

        try {
            $signals['rendered_structure'] = $this->rendered_zone_structure($doc, $zone['zone']);
            if (null === $signals['rendered_structure']) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
                error_log(sprintf('wp2ai: rendered page of post %d: more than %d headings in the content zone, at %s. rendered_structure is sent null.', (int) $wp_post_id, self::RENDERED_HEADINGS_MAX, $url));
            }
        } catch (\Throwable $e) {
            $signals['rendered_structure'] = null;
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf('wp2ai: rendered page of post %d: headings not measured — %s: %s in %s:%d, at %s. rendered_structure is sent null; the page read itself stands.', (int) $wp_post_id, get_class($e), $e->getMessage(), $e->getFile(), $e->getLine(), $url));
        }
        return $signals;
    }

    /**
     * The facts of a page read, added after its signals:
     *   rendered_landmarks_version    string|null  the version of wp2ai's
     *       landmark list the read applied, null when there is none; on
     *       every read page.
     *   rendered_landmark_candidates  {top, bottom}  only when no zone could
     *       be delimited for want of a landmark (no_header_landmark,
     *       no_footer_landmark, footer_before_header, extra_landmark):
     *       rendered_landmark_candidates().
     * And, only when $zone_html_for is not empty:
     *   rendered_zone_html            string|null  the content zone as
     *       cleaned HTML (rendered_zone_clean_html()), null when not sent;
     *   rendered_zone_html_reason     string|null  why it is null: no_zone
     *       (the zone could not be delimited, rendered_signals_unknown_reason
     *       says why), too_large (over RENDERED_ZONE_HTML_MAX_BYTES),
     *       page_too_large, unparsable, exception; null when sent;
     *   rendered_zone_html_bytes      int|null  its size as sent (JSON), also
     *       when too_large;
     *   rendered_zone_html_for        string[]  $zone_html_for, and
     *       stored_content_empty when the stored text ($stored_chars) holds
     *       fewer than RENDERED_STORED_EMPTY_MAX_CHARS characters while the
     *       zone holds at least RENDERED_ZONE_TEXT_MIN_CHARS: a page a
     *       template renders. Only a delimited zone can qualify.
     *
     * Never throws: a part that fails is left out or null, logged.
     *
     * @param array            $signals       rendered_page_zone_signals().
     * @param DOMDocument|null $doc           Parsed page, null when it did not parse.
     * @param array|null       $zone          rendered_content_zone(), null when it did not run.
     * @param string[]         $zone_html_for Why the zone's HTML is sent.
     * @param string           $url           Permalink read, for the log.
     * @param int              $wp_post_id    WordPress post ID, for the log.
     * @param callable|null    $stored_chars  See rendered_page_signals().
     * @return array
     */
    private function rendered_read_facts(array $signals, $doc, $zone, array $zone_html_for, $url, $wp_post_id, $stored_chars = null)
    {
        $signals['rendered_landmarks_version'] = $this->rendered_landmark_rules()['version'];

        $landmark_codes = array('no_header_landmark', 'no_footer_landmark', 'footer_before_header', 'extra_landmark');
        if ($doc instanceof DOMDocument && is_array($zone) && null === $zone['zone'] && in_array($zone['code'], $landmark_codes, true)) {
            try {
                $signals['rendered_landmark_candidates'] = $this->rendered_landmark_candidates($doc);
            } catch (\Throwable $e) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
                error_log(sprintf('wp2ai: rendered page of post %d: landmark candidates not read — %s: %s in %s:%d, at %s. Not sent.', (int) $wp_post_id, get_class($e), $e->getMessage(), $e->getFile(), $e->getLine(), $url));
            }
        }

        // A page a template renders: its zone is cleaned once here, and its
        // stored text measured only when the zone holds enough text.
        $clean = null;
        if (is_callable($stored_chars) && $doc instanceof DOMDocument && is_array($zone) && null !== $zone['zone']) {
            try {
                $clean = $this->rendered_zone_clean_html($zone['zone']);
                if ($this->text_chars(wp_strip_all_tags($clean)) >= self::RENDERED_ZONE_TEXT_MIN_CHARS) {
                    $chars = call_user_func($stored_chars);
                    if (null !== $chars && $chars < self::RENDERED_STORED_EMPTY_MAX_CHARS && !in_array('stored_content_empty', $zone_html_for, true)) {
                        $zone_html_for[] = 'stored_content_empty';
                    }
                }
            } catch (Throwable $e) {
                $clean = null;
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
                error_log(sprintf('wp2ai: rendered page of post %d: whether a template renders it could not be read — %s: %s in %s:%d, at %s. Its zone HTML is sent only for its other reasons.', (int) $wp_post_id, get_class($e), $e->getMessage(), $e->getFile(), $e->getLine(), $url));
            }
        }

        if (empty($zone_html_for)) {
            return $signals;
        }
        $html   = null;
        $bytes  = null;
        $reason = null;
        if (!$doc instanceof DOMDocument) {
            $reason = 'too_large' === $signals['rendered_signals_unknown_reason'] ? 'page_too_large'
                : ('unparsable' === $signals['rendered_signals_unknown_reason'] ? 'unparsable' : 'exception');
        } elseif (!is_array($zone)) {
            $reason = 'exception';
        } elseif (null === $zone['zone']) {
            $reason = 'no_zone';
        } else {
            try {
                if (null === $clean) {
                    $clean = $this->rendered_zone_clean_html($zone['zone']);
                }
                $json  = wp_json_encode($clean);
                if (!is_string($json)) {
                    $reason = 'exception';
                    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
                    error_log(sprintf('wp2ai: rendered page of post %d: its zone HTML could not be encoded as JSON, at %s. rendered_zone_html is sent null.', (int) $wp_post_id, $url));
                } else {
                    $bytes = strlen($json);
                    if ($bytes > self::RENDERED_ZONE_HTML_MAX_BYTES) {
                        $reason = 'too_large';
                        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
                        error_log(sprintf('wp2ai: rendered page of post %d: zone HTML of %d bytes, over the %d-byte limit, at %s. rendered_zone_html is sent null, too_large.', (int) $wp_post_id, $bytes, self::RENDERED_ZONE_HTML_MAX_BYTES, $url));
                    } else {
                        $html = $clean;
                    }
                }
            } catch (\Throwable $e) {
                $reason = 'exception';
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
                error_log(sprintf('wp2ai: rendered page of post %d: zone HTML not built — %s: %s in %s:%d, at %s. rendered_zone_html is sent null.', (int) $wp_post_id, get_class($e), $e->getMessage(), $e->getFile(), $e->getLine(), $url));
            }
        }
        $signals['rendered_zone_html']        = $html;
        $signals['rendered_zone_html_reason'] = $reason;
        $signals['rendered_zone_html_bytes']  = $bytes;
        $signals['rendered_zone_html_for']    = array_values($zone_html_for);
        return $signals;
    }

    /**
     * What a page whose zone could not be delimited shows at the top and at
     * the bottom of its <body>, for wp2ai to recognise a builder's header or
     * footer: identifiers only, never text.
     *
     * The elements at most RENDERED_CANDIDATES_DEPTH levels under <body>
     * (scripts, styles, icons and other non-containers left out):
     *   top     the first RENDERED_CANDIDATES_MAX in document order;
     *   bottom  the RENDERED_CANDIDATES_MAX that end last, the last first —
     *           so the outermost wrappers of the page's end come before
     *           what they hold.
     * Each {depth, tag, id, classes, role}: depth 1 for a child of <body>;
     * id and role null when absent; at most RENDERED_CANDIDATE_CLASSES_MAX
     * classes. An identifier longer than RENDERED_CANDIDATE_IDENT_MAX is
     * left out, never cut.
     *
     * @param DOMDocument $doc Parsed page.
     * @return array{top: array[], bottom: array[]}
     */
    private function rendered_landmark_candidates(DOMDocument $doc)
    {
        $body = $doc->getElementsByTagName('body')->item(0);
        if (!$body instanceof DOMElement) {
            return array('top' => array(), 'bottom' => array());
        }
        $skip = array('script', 'style', 'link', 'meta', 'noscript', 'template', 'svg', 'br', 'hr', 'img', 'picture', 'input', 'iframe', 'source');
        $pre  = array();
        $post = array();
        $walk = function (DOMElement $parent, $depth) use (&$walk, &$pre, &$post, $skip) {
            foreach ($parent->childNodes as $child) {
                if (!$child instanceof DOMElement || in_array(strtolower($child->nodeName), $skip, true)) {
                    continue;
                }
                $pre[] = array($child, $depth);
                if ($depth < self::RENDERED_CANDIDATES_DEPTH) {
                    $walk($child, $depth + 1);
                }
                $post[] = array($child, $depth);
            }
        };
        $walk($body, 1);

        $describe = function (array $item) {
            list($el, $depth) = $item;
            $ident = function ($value) {
                $value = trim((string) $value);
                return ('' === $value || strlen($value) > self::RENDERED_CANDIDATE_IDENT_MAX || !preg_match('//u', $value)) ? null : $value;
            };
            $classes = array();
            foreach ($this->rendered_classes($el) as $class) {
                $class = $ident($class);
                if (null !== $class && !in_array($class, $classes, true)) {
                    $classes[] = $class;
                    if (count($classes) >= self::RENDERED_CANDIDATE_CLASSES_MAX) {
                        break;
                    }
                }
            }
            $role = $ident(strtolower($el->getAttribute('role')));
            return array(
                'depth'   => (int) $depth,
                'tag'     => strtolower($el->nodeName),
                'id'      => $ident($el->getAttribute('id')),
                'classes' => $classes,
                'role'    => $role,
            );
        };
        return array(
            'top'    => array_map($describe, array_slice($pre, 0, self::RENDERED_CANDIDATES_MAX)),
            'bottom' => array_map($describe, array_slice(array_reverse($post), 0, self::RENDERED_CANDIDATES_MAX)),
        );
    }

    /**
     * Why a page's content zone is sent as HTML with its read: the facts
     * that make its display come from more than its own stored content.
     *   posts_page                 the static posts page (is_static_posts_page());
     *   woocommerce_page:<role>    a WooCommerce page (detect_woocommerce_page_role());
     *   display_lists              its stored content builds lists at
     *                              display time (display_lists not empty);
     *   display_lists_unknown      they could not be read (display_lists null).
     * Empty for any other page: nothing is sent. Which pages wp2ai judges
     * on the zone is wp2ai's decision; these are only the facts.
     *
     * Never throws: a fact that cannot be read is left out, logged.
     *
     * @param int           $wp_post_id WordPress post ID.
     * @param string[]|null $lists      display_time_lists_guarded().
     * @return string[]
     */
    private function rendered_zone_html_reasons($wp_post_id, $lists)
    {
        $reasons = array();
        try {
            $post = get_post((int) $wp_post_id);
            if ($post instanceof WP_Post) {
                if ($this->is_static_posts_page($post)) {
                    $reasons[] = 'posts_page';
                }
                $role = $this->detect_woocommerce_page_role($post);
                if (null !== $role) {
                    $reasons[] = 'woocommerce_page:' . $role;
                }
            }
        } catch (\Throwable $e) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf('wp2ai: whether post %d is the posts page or a WooCommerce page could not be read — %s: %s in %s:%d. Its zone HTML is sent only if its display lists call for it.', (int) $wp_post_id, get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()));
        }
        if (null === $lists) {
            $reasons[] = 'display_lists_unknown';
        } elseif (!empty($lists)) {
            $reasons[] = 'display_lists';
        }
        return $reasons;
    }

    /**
     * The content zone as cleaned HTML that wp2ai's checks read as they read
     * a post's content: headings, paragraphs, lists, tables, quotes, figures
     * and their captions, emphasis, links with their href, images with their
     * alt (when the page gives one). Nothing else is kept:
     *   - left out with what they hold: scripts, styles, <noscript>,
     *     <template>, <svg>, forms and their controls, buttons, embedded
     *     frames and players, and anything not displayed
     *     (rendered_is_displayed());
     *   - unwrapped, their content kept: every other element (<div>,
     *     <section>, <span>...); the text a container holds outside any
     *     paragraph becomes a <p>, so no two blocks' words run together;
     *   - no attribute but href on <a> (javascript: links lose it) and alt
     *     on <img>.
     * Whitespace is collapsed; empty elements are dropped.
     *
     * @param DOMElement[] $zone rendered_content_zone(), in document order.
     * @return string
     */
    private function rendered_zone_clean_html(array $zone)
    {
        $in_zone = new SplObjectStorage();
        foreach ($zone as $el) {
            $in_zone->attach($el);
        }
        // The zone's roots: its elements whose parent is not in it. All that
        // a root holds is in the zone (a subtree is contiguous, and an
        // element holding the footer is never in it).
        $html = '';
        $run  = '';
        foreach ($zone as $el) {
            if ($el->parentNode instanceof DOMElement && $in_zone->contains($el->parentNode)) {
                continue;
            }
            // A root under an element that is not displayed is not shown.
            if (!$this->rendered_is_displayed($el)) {
                continue;
            }
            $this->rendered_clean_node($el, false, $html, $run);
        }
        $html .= $this->rendered_clean_flush_run($run);
        $html  = preg_replace(array('/[ ]{2,}/', "/\n{2,}/", "/ ?\n ?/"), array(' ', "\n", "\n"), $html);
        return trim((string) $html);
    }

    /**
     * Elements rendered_zone_clean_html() keeps, and those it leaves out
     * with all they hold.
     *
     * @return array{block: string[], text: string[], inline: string[], drop: string[], unwrap_block: string[]}
     */
    private function rendered_clean_tags()
    {
        static $tags = null;
        if (null !== $tags) {
            return $tags;
        }
        return $tags = array(
            // Kept, their content read as blocks.
            'block'        => array('ul', 'ol', 'dl', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'blockquote', 'figure'),
            // Kept, their content read as text.
            'text'         => array('h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'li', 'dt', 'dd', 'td', 'th', 'caption', 'figcaption', 'pre'),
            // Kept inside text.
            'inline'       => array('a', 'strong', 'em', 'b', 'i', 'code', 'br', 'img'),
            'drop'         => array('script', 'style', 'noscript', 'template', 'svg', 'form', 'button', 'input', 'select', 'textarea', 'option', 'label',
                'iframe', 'object', 'embed', 'video', 'audio', 'canvas', 'map', 'dialog', 'head', 'link', 'meta'),
            // Not kept, but they separate what they hold from what is around.
            'unwrap_block' => array('div', 'section', 'article', 'main', 'header', 'footer', 'aside', 'nav', 'address', 'details', 'summary',
                'center', 'hgroup', 'fieldset', 'picture', 'search'),
        );
    }

    /**
     * Appends one node to the cleaned HTML (rendered_zone_clean_html()).
     *
     * @param DOMNode $node    Node.
     * @param bool    $in_text Whether it sits inside a kept text element.
     * @param string  $out     Cleaned HTML so far (blocks).
     * @param string  $run     Inline content not yet put in a block, outside text.
     * @return void
     */
    private function rendered_clean_node(DOMNode $node, $in_text, &$out, &$run)
    {
        if (XML_TEXT_NODE === $node->nodeType || XML_CDATA_SECTION_NODE === $node->nodeType) {
            $text = $this->rendered_clean_text((string) $node->nodeValue);
            if ($in_text) {
                $out .= $text;
            } else {
                $run .= $text;
            }
            return;
        }
        if (!$node instanceof DOMElement) {
            return;
        }
        $tags = $this->rendered_clean_tags();
        $tag  = strtolower($node->nodeName);
        if (in_array($tag, $tags['drop'], true) || !$this->rendered_is_displayed_self($node)) {
            return;
        }

        if (in_array($tag, $tags['inline'], true)) {
            $piece = $this->rendered_clean_inline($node);
            if ($in_text) {
                $out .= $piece;
            } else {
                $run .= $piece;
            }
            return;
        }

        $is_block  = in_array($tag, $tags['block'], true);
        $is_text   = in_array($tag, $tags['text'], true);
        $is_unwrap = in_array($tag, $tags['unwrap_block'], true);

        if ($in_text) {
            // Inside a paragraph, a heading or a list item: only text and
            // inline elements, blocks set apart by a space.
            $inner = '';
            $none  = '';
            foreach ($node->childNodes as $child) {
                $this->rendered_clean_node($child, true, $inner, $none);
            }
            $out .= ($is_block || $is_text || $is_unwrap) ? ' ' . $inner . ' ' : $inner;
            return;
        }

        if (!$is_block && !$is_text && !$is_unwrap) {
            // An inline element unwrapped (<span>, <small>...): its content
            // joins the run around it.
            $none = '';
            foreach ($node->childNodes as $child) {
                $this->rendered_clean_node($child, false, $none, $run);
            }
            $out .= $none;
            return;
        }

        $out .= $this->rendered_clean_flush_run($run);
        $inner     = '';
        $inner_run = '';
        foreach ($node->childNodes as $child) {
            $this->rendered_clean_node($child, $is_text, $inner, $inner_run);
        }
        $inner .= $this->rendered_clean_flush_run($inner_run);
        if ($is_unwrap) {
            $out .= $inner;
            return;
        }
        $inner = trim($inner);
        if ('' === wp_strip_all_tags($inner) && false === strpos($inner, '<img')) {
            return;
        }
        $out .= '<' . $tag . '>' . $inner . '</' . $tag . ">\n";
    }

    /**
     * An inline element kept by rendered_zone_clean_html(): <a> with its
     * href, <img> with its alt, <br>, emphasis and code with their text.
     *
     * @param DOMElement $el Element.
     * @return string
     */
    private function rendered_clean_inline(DOMElement $el)
    {
        $tag = strtolower($el->nodeName);
        if ('br' === $tag) {
            return '<br>';
        }
        if ('img' === $tag) {
            return $el->hasAttribute('alt')
                ? '<img alt="' . htmlspecialchars(trim(preg_replace('/\s+/', ' ', $el->getAttribute('alt'))), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">'
                : '<img>';
        }
        $inner = '';
        $none  = '';
        foreach ($el->childNodes as $child) {
            $this->rendered_clean_node($child, true, $inner, $none);
        }
        if ('a' === $tag) {
            $href = trim($el->getAttribute('href'));
            if ('' === $href || preg_match('/^\s*javascript:/i', $href)) {
                return $inner;
            }
            // A link the page built from the address it was read at (an
            // add-to-cart link, a pagination link) carries this read's
            // cache-busting parameter: left out, so the zone is the same
            // from one read to the next.
            $stripped = preg_replace(array('/([?&])wp2ai_fresh=[^&#]*(?:&|(?=#)|$)/', '/[?&](?=#|$)/'), array('$1', ''), $href);
            if (is_string($stripped)) {
                $href = $stripped;
            }
            if ('' === wp_strip_all_tags($inner) && false === strpos($inner, '<img')) {
                $inner = '';
            }
            return '<a href="' . htmlspecialchars($href, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">' . $inner . '</a>';
        }
        return '' === trim($inner) ? $inner : '<' . $tag . '>' . $inner . '</' . $tag . '>';
    }

    /**
     * Inline content left outside any block, as a paragraph — nothing when
     * it shows neither text nor an image. Empties the run.
     *
     * @param string $run Inline content.
     * @return string
     */
    private function rendered_clean_flush_run(&$run)
    {
        $piece = trim($run);
        $run   = '';
        if ('' === wp_strip_all_tags($piece) && false === strpos($piece, '<img')) {
            return '';
        }
        return '<p>' . $piece . "</p>\n";
    }

    /**
     * A text node's text for the cleaned HTML: escaped, whitespace collapsed
     * to one space (kept at the ends, so words stay apart).
     *
     * @param string $text Text.
     * @return string
     */
    private function rendered_clean_text($text)
    {
        // Invalid UTF-8 makes the /u pattern fail: collapse bytewise then.
        $collapsed = preg_replace('/\s+/u', ' ', $text);
        if (null === $collapsed) {
            $collapsed = preg_replace('/\s+/', ' ', $text);
        }
        return htmlspecialchars((string) $collapsed, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Whether an element itself is displayed, its ancestors aside: the test
     * of rendered_is_displayed() on this element alone.
     *
     * @param DOMElement $el Element.
     * @return bool
     */
    private function rendered_is_displayed_self(DOMElement $el)
    {
        return !(in_array(strtolower($el->nodeName), array('script', 'style', 'svg', 'noscript', 'template'), true)
            || $el->hasAttribute('hidden')
            || 'true' === strtolower($el->getAttribute('aria-hidden'))
            || array_intersect($this->rendered_classes($el), array('screen-reader-text', 'sr-only', 'elementor-screen-only', 'visually-hidden')));
    }

    /**
     * rendered_structure: the headings of the content zone, measured as the
     * page shows them — {h1_count, headings: [{level, text, words}]}, in
     * document order. text is the heading's visible text, cut to
     * RENDERED_HEADING_TEXT_MAX characters; words is the number of words of
     * prose shown between this heading and the next one (text inside a
     * heading, or not displayed, is not prose). The prose itself is never
     * sent. Null when the zone holds more than RENDERED_HEADINGS_MAX
     * headings.
     *
     * @param DOMDocument  $doc  Parsed page.
     * @param DOMElement[] $zone rendered_content_zone().
     * @return array{h1_count: int, headings: array[]}|null
     */
    private function rendered_zone_structure(DOMDocument $doc, array $zone)
    {
        $in_zone = new SplObjectStorage();
        foreach ($zone as $el) {
            $in_zone->attach($el);
        }
        $headings = array();
        $h1_count = 0;
        $current  = null;
        $nodes    = (new DOMXPath($doc))->query('//body//*[self::h1 or self::h2 or self::h3 or self::h4 or self::h5 or self::h6] | //body//text()');
        foreach ($nodes as $node) {
            if ($node instanceof DOMElement) {
                if (! $in_zone->contains($node) || ! $this->rendered_is_displayed($node)) {
                    continue;
                }
                if (count($headings) >= self::RENDERED_HEADINGS_MAX) {
                    return null;
                }
                $level = (int) substr(strtolower($node->nodeName), 1);
                if (1 === $level) {
                    $h1_count++;
                }
                $text       = $this->rendered_visible_text($node);
                $headings[] = array(
                    'level' => $level,
                    'text'  => function_exists('mb_substr') ? mb_substr($text, 0, self::RENDERED_HEADING_TEXT_MAX) : substr($text, 0, self::RENDERED_HEADING_TEXT_MAX),
                    'words' => 0,
                );
                $current = count($headings) - 1;
                continue;
            }
            $parent = $node->parentNode;
            if (null === $current || ! $parent instanceof DOMElement || ! $in_zone->contains($parent)) {
                continue;
            }
            if (preg_match('/^h[1-6]$/', strtolower($parent->nodeName)) || $this->rendered_inside($parent, array('h1', 'h2', 'h3', 'h4', 'h5', 'h6'))
                || ! $this->rendered_is_displayed($parent)) {
                continue;
            }
            $headings[$current]['words'] += $this->rendered_word_count((string) $node->nodeValue);
        }
        return array('h1_count' => $h1_count, 'headings' => $headings);
    }

    /**
     * Whether an element is displayed: not a <script>, <style>, <svg>,
     * <noscript> or <template> or inside one, nor hidden (hidden,
     * aria-hidden="true") or kept for screen readers only, itself or an
     * ancestor — as rendered_visible_text() leaves them out.
     *
     * @param DOMElement $el Element.
     * @return bool
     */
    private function rendered_is_displayed(DOMElement $el)
    {
        for ($p = $el; $p instanceof DOMElement; $p = $p->parentNode) {
            if (in_array(strtolower($p->nodeName), array('script', 'style', 'svg', 'noscript', 'template'), true)
                || $p->hasAttribute('hidden')
                || 'true' === strtolower($p->getAttribute('aria-hidden'))
                || array_intersect($this->rendered_classes($p), array('screen-reader-text', 'sr-only', 'elementor-screen-only', 'visually-hidden'))) {
                return false;
            }
        }
        return true;
    }

    /**
     * The words of a text: runs of characters separated by whitespace that
     * hold at least one letter or digit.
     *
     * @param string $text Text.
     * @return int
     */
    private function rendered_word_count($text)
    {
        $tokens = preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY);
        if (false === $tokens) {
            $tokens = preg_split('/\s+/', trim($text), -1, PREG_SPLIT_NO_EMPTY);
        }
        $count = 0;
        foreach ((array) $tokens as $token) {
            if (preg_match('/[\p{L}\p{N}]/u', $token) || preg_match('/[A-Za-z0-9]/', $token)) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * The page's HTML without what no rendered signal reads: the contents of
     * <script> and <style> elements (inline data, a map's points, critical
     * CSS) and the payload of data: URIs (base64 images in the content). The
     * tags and attributes stay: an <img src="data:..."> is still a medium, a
     * script's id still an anchor. A scan, not a regular expression over the
     * whole page, so a page of several megabytes cannot exhaust PCRE; a
     * data: payload that PCRE cannot handle leaves the HTML as it was.
     *
     * @param string $html Page HTML.
     * @return string
     */
    private function rendered_html_without_payloads($html)
    {
        $html = (string) $html;
        foreach (array('script', 'style') as $tag) {
            $out    = '';
            $offset = 0;
            while (false !== ($open = stripos($html, '<' . $tag, $offset))) {
                $after = substr($html, $open + strlen($tag) + 1, 1);
                $gt    = strpos($html, '>', $open);
                if (false === $gt) {
                    break;
                }
                if ('' !== $after && ! in_array($after, array('>', ' ', "\t", "\n", "\r", '/'), true)) {
                    // <scripts>, <styled-...>: not this element.
                    $out   .= substr($html, $offset, $gt + 1 - $offset);
                    $offset = $gt + 1;
                    continue;
                }
                $close = stripos($html, '</' . $tag, $gt + 1);
                if (false === $close) {
                    break;
                }
                $out   .= substr($html, $offset, $gt + 1 - $offset);
                $offset = $close;
            }
            $html = $out . substr($html, $offset);
        }
        $stripped = preg_replace('#(data:[a-z0-9.+/-]{0,100}(?:;[a-z0-9=._-]{1,40}){0,4};base64,)[A-Za-z0-9+/=]++#i', '$1', $html);
        return is_string($stripped) ? $stripped : $html;
    }

    /**
     * Parses a page's HTML into a DOM, quietly: real pages are rarely valid
     * HTML, and libxml's warnings about HTML5 tags are noise.
     *
     * @param string $html Page HTML, UTF-8.
     * @return DOMDocument|null Null when the DOM extension is missing or the
     *                          HTML does not parse.
     */
    private function parse_rendered_html($html)
    {
        if (!class_exists('DOMDocument')) {
            return null;
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $doc = new DOMDocument();
            // The XML declaration makes libxml read the page as UTF-8 rather
            // than its HTML default, ISO-8859-1.
            $ok = $doc->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_NONET | LIBXML_COMPACT);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        return $ok ? $doc : null;
    }

    /**
     * The content zone of a rendered page: every element between the end of
     * the site header and the start of the site footer, in document order,
     * whatever the builder or theme.
     *
     * The header and footer are found from known landmarks only
     * (rendered_landmark_kind()): the built-in ones (RENDERED_LANDMARK_RULES)
     * and those wp2ai added (accept_rendered_landmarks()), e.g.
     *   - Elementor Theme Builder: class elementor-location-header / -footer;
     *   - Bricks: id brx-header / brx-footer;
     *   - ElementsKit: class ekit-template-content-header / -footer;
     *   - Avada: class fusion-tb-header, fusion-tb-footer / fusion-footer;
     *   - block themes: header / footer template parts, which are <header> /
     *     <footer> elements with class wp-block-template-part;
     *   - any theme: a <header> / <footer> element, or role="banner" /
     *     role="contentinfo",
     * at the top level — not inside article, aside, main, nav or section (an
     * article's own header or footer), nor inside another landmark.
     *
     * The site header is the first header landmark, the site footer the last
     * footer landmark. Content can itself be rendered in a <header> or
     * <footer> tag outside any article or main: a page builder's container
     * set to that tag (an Atomic Editor Div block, a container, a section)
     * inside a Theme Builder single template, which wraps the content in a
     * plain <div>. Such a landmark is told apart by structure alone: it sits
     * inside an element that lies entirely between the site header and the
     * site footer, i.e. inside the content. Any other extra landmark (a
     * second header or footer next to the site's, in the same wrapper) is
     * page chrome the zone cannot be told apart from.
     *
     * Two cases are delimited all the same: an explicit role="banner" /
     * role="contentinfo" the parser nested is taken when no top-level
     * landmark of its kind exists, and a page with a header and no footer
     * has the single top-level <main> after the header as its zone
     * (rendered_main_zone()).
     *
     * The zone is only returned when it is certain. No header, no footer (and
     * no single <main>), a footer before the header, or an extra landmark
     * outside the content gives null, the code sent as
     * rendered_signals_unknown_reason (no_header_landmark,
     * no_footer_landmark, footer_before_header, extra_landmark) and the
     * reason, for the log.
     *
     * @param DOMDocument $doc Parsed page.
     * @return array{zone: DOMElement[]|null, code: string|null, reason: string}
     *         Zone elements, or null and why it could not be delimited.
     */
    private function rendered_content_zone(DOMDocument $doc)
    {
        $xpath    = new DOMXPath($doc);
        $elements = array();
        $order    = new SplObjectStorage();
        foreach ($xpath->query('//body//*') as $i => $el) {
            $elements[] = $el;
            $order[$el] = $i;
        }

        $landmarks = array('header' => array(), 'footer' => array());
        $explicit  = array('header' => array(), 'footer' => array());
        foreach ($elements as $el) {
            $kind = $this->rendered_landmark_kind($el);
            if (null === $kind) {
                continue;
            }
            // Top level only: an article's header, or a landmark inside
            // another one (Elementor's header inside a theme header), is not
            // the site's.
            $nested = false;
            for ($p = $el->parentNode; $p instanceof DOMElement; $p = $p->parentNode) {
                if (in_array(strtolower($p->nodeName), array('article', 'aside', 'main', 'nav', 'section'), true)
                    || null !== $this->rendered_landmark_kind($p)) {
                    $nested = true;
                    break;
                }
            }
            if (!$nested) {
                $landmarks[$kind][] = $el;
            } elseif ($this->rendered_has_explicit_role($el, $kind)) {
                $explicit[$kind][] = $el;
            }
        }

        // An explicit ARIA landmark, role="banner" / role="contentinfo", is
        // the site's by definition, even when the parser nested it: content
        // left unclosed (a <section> or <div> never closed) makes libxml put
        // the site footer inside the article. It is taken only when no
        // top-level landmark of its kind exists, and only the last one.
        foreach (array('header', 'footer') as $kind) {
            if (0 === count($landmarks[$kind]) && ! empty($explicit[$kind])) {
                $landmarks[$kind][] = $explicit[$kind][count($explicit[$kind]) - 1];
            }
        }

        if (0 === count($landmarks['header'])) {
            return array('zone' => null, 'code' => 'no_header_landmark', 'reason' => sprintf('%d header and %d footer landmarks found, at least one of each needed', count($landmarks['header']), count($landmarks['footer'])));
        }
        // Landmarks are collected in document order.
        $header = $landmarks['header'][0];
        // Elements of a subtree are contiguous in document order.
        $header_end = $order[$header] + (int) $xpath->evaluate('count(descendant::*)', $header);

        if (0 === count($landmarks['footer'])) {
            return $this->rendered_main_zone($xpath, $elements, $order, $landmarks['header'], $header_end);
        }
        $footer       = $landmarks['footer'][count($landmarks['footer']) - 1];
        $footer_start = $order[$footer];
        if ($footer_start <= $header_end) {
            return array('zone' => null, 'code' => 'footer_before_header', 'reason' => 'the footer landmark does not follow the header landmark');
        }

        // Every other landmark must be content: its parent lies entirely
        // between the site header and the site footer. A parent shared with
        // them (body, a site wrapper) makes it a second header or footer of
        // the page chrome.
        foreach (array_merge($landmarks['header'], $landmarks['footer']) as $el) {
            if ($el === $header || $el === $footer) {
                continue;
            }
            $parent = $el->parentNode;
            $inside = $parent instanceof DOMElement
                && $order->contains($parent)
                && $order[$parent] > $header_end
                && $order[$parent] + (int) $xpath->evaluate('count(descendant::*)', $parent) < $footer_start;
            if (!$inside) {
                return array('zone' => null, 'code' => 'extra_landmark', 'reason' => sprintf(
                    '%d header and %d footer landmarks found, and the <%s> at element %d is outside the content between the first header and the last footer',
                    count($landmarks['header']),
                    count($landmarks['footer']),
                    strtolower($el->nodeName),
                    $order[$el]
                ));
            }
        }

        // The footer's ancestors (page wrappers) start before it but are not
        // content: only what they hold between the two landmarks is.
        $footer_ancestors = new SplObjectStorage();
        for ($p = $footer->parentNode; $p instanceof DOMElement; $p = $p->parentNode) {
            $footer_ancestors->attach($p);
        }
        $zone = array();
        for ($i = $header_end + 1; $i < $footer_start; $i++) {
            if (!$footer_ancestors->contains($elements[$i])) {
                $zone[] = $elements[$i];
            }
        }
        return array('zone' => $zone, 'code' => null, 'reason' => '');
    }

    /**
     * The zone of a page with a site header and no site footer (a block
     * theme's template without a footer part): the single top-level <main>
     * that follows the header, whose content is the page's by HTML's own
     * definition. What follows the <main> (a cookie banner) stays out. Any
     * other header landmark must lie inside it. Otherwise no zone,
     * no_footer_landmark.
     *
     * @param DOMXPath         $xpath      XPath of the page.
     * @param DOMElement[]     $elements   Body elements, in document order.
     * @param SplObjectStorage $order      Element => its index in $elements.
     * @param DOMElement[]     $headers    Header landmarks; the first is the site's.
     * @param int              $header_end Index of the header's last descendant.
     * @return array{zone: DOMElement[]|null, code: string|null, reason: string}
     */
    private function rendered_main_zone(DOMXPath $xpath, array $elements, SplObjectStorage $order, array $headers, $header_end)
    {
        $refused = array('zone' => null, 'code' => 'no_footer_landmark', 'reason' => sprintf('%d header and 0 footer landmarks found, and no single top-level <main> after the header', count($headers)));
        $mains   = array();
        foreach ($elements as $el) {
            if ('main' !== strtolower($el->nodeName)) {
                continue;
            }
            $nested = false;
            for ($p = $el->parentNode; $p instanceof DOMElement; $p = $p->parentNode) {
                if (in_array(strtolower($p->nodeName), array('article', 'aside', 'main', 'nav', 'section'), true)
                    || null !== $this->rendered_landmark_kind($p)) {
                    $nested = true;
                    break;
                }
            }
            if (! $nested) {
                $mains[] = $el;
            }
        }
        if (1 !== count($mains) || $order[$mains[0]] <= $header_end) {
            return $refused;
        }
        $start = $order[$mains[0]];
        $end   = $start + (int) $xpath->evaluate('count(descendant::*)', $mains[0]);
        foreach (array_slice($headers, 1) as $other) {
            if ($order[$other] <= $start || $order[$other] > $end) {
                return $refused;
            }
        }
        $zone = array_slice($elements, $start + 1, $end - $start);
        // A footer landmark inside the <main> other than an article's own
        // (article > footer) may be the site footer the parser nested there,
        // content left unclosed: the zone is not certain.
        foreach ($zone as $el) {
            if ('footer' === $this->rendered_landmark_kind($el)
                && ! ($el->parentNode instanceof DOMElement && 'article' === strtolower($el->parentNode->nodeName))) {
                $refused['reason'] = sprintf('%d header and 0 footer landmarks found, and the single top-level <main> holds a <%s> footer landmark that may be the site footer', count($headers), strtolower($el->nodeName));
                return $refused;
            }
        }
        return array('zone' => $zone, 'code' => null, 'reason' => '');
    }

    /**
     * Whether an element carries the ARIA role of a landmark of that kind:
     * role="banner" for a header, role="contentinfo" for a footer.
     *
     * @param DOMElement $el   Element.
     * @param string     $kind 'header' or 'footer'.
     * @return bool
     */
    private function rendered_has_explicit_role(DOMElement $el, $kind)
    {
        $roles = preg_split('/\s+/', strtolower(trim($el->getAttribute('role'))));
        return in_array('header' === $kind ? 'banner' : 'contentinfo', (array) $roles, true);
    }

    /**
     * Whether an element is a header or footer landmark (see
     * rendered_content_zone()), before the top-level test.
     *
     * @param DOMElement $el Element.
     * @return string|null 'header', 'footer' or null.
     */
    private function rendered_landmark_kind(DOMElement $el)
    {
        $by_match = $this->rendered_landmark_rules()['by_match'];
        $kinds    = array();
        $tag      = strtolower($el->nodeName);
        if (isset($by_match['tag'][$tag])) {
            $kinds += $by_match['tag'][$tag];
        }
        $role = strtolower(trim($el->getAttribute('role')));
        if ('' !== $role && isset($by_match['role'][$role])) {
            $kinds += $by_match['role'][$role];
        }
        $id = $el->getAttribute('id');
        if ('' !== $id && isset($by_match['id'][$id])) {
            $kinds += $by_match['id'][$id];
        }
        foreach ($this->rendered_classes($el) as $class) {
            if (isset($by_match['class'][$class])) {
                $kinds += $by_match['class'][$class];
            }
        }
        // A header rule wins over a footer rule, as it always has.
        if (isset($kinds['header'])) {
            return 'header';
        }
        return isset($kinds['footer']) ? 'footer' : null;
    }

    /**
     * The landmark rules in force: the built-in ones
     * (RENDERED_LANDMARK_RULES) and, on top, those of the last valid list
     * wp2ai sent (RENDERED_LANDMARKS_OPTION). Built once per request.
     *
     * A list that cannot be read (an option filter that throws, a value
     * that does not validate) leaves the built-in rules alone, logged.
     *
     * @return array{version: string|null, by_match: array<string, array<string, array<string, true>>>}
     *         version: the remote list applied, null when none; by_match:
     *         match => value => kinds.
     */
    private function rendered_landmark_rules()
    {
        if (null !== $this->rendered_landmark_rules) {
            return $this->rendered_landmark_rules;
        }
        $rules   = self::RENDERED_LANDMARK_RULES;
        $version = null;
        try {
            $stored = $this->validate_rendered_landmarks(get_option(self::RENDERED_LANDMARKS_OPTION, null));
            if (null !== $stored) {
                $rules   = array_merge($rules, $stored['rules']);
                $version = $stored['version'];
            }
        } catch (\Throwable $e) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf('wp2ai: the landmark list from wp2ai could not be read — %s: %s in %s:%d. The built-in landmarks apply alone.', get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()));
        }
        $by_match = array('tag' => array(), 'role' => array(), 'id' => array(), 'class' => array());
        foreach ($rules as $rule) {
            $by_match[$rule['match']][$rule['value']][$rule['kind']] = true;
        }
        $this->rendered_landmark_rules = array('version' => $version, 'by_match' => $by_match);
        return $this->rendered_landmark_rules;
    }

    /**
     * A landmark list as wp2ai sends it in the poll, checked:
     * {version: string, rules: [{kind, match, value}]}, kind header or
     * footer, match class, id, tag or role, value an identifier — no
     * whitespace, at most RENDERED_LANDMARK_VALUE_MAX characters; a tag or
     * role made of letters, digits and dashes, lowercased, never html, head
     * or body. At most RENDERED_LANDMARKS_MAX_RULES rules (an empty list is
     * valid: no rule on top of the built-in ones). Anything else, or one
     * rule wrong, gives null: the list is taken whole or not at all.
     *
     * @param mixed $value Decoded rendered_landmarks.
     * @return array{version: string, rules: array[]}|null
     */
    private function validate_rendered_landmarks($value)
    {
        if (!is_array($value) || !isset($value['version'], $value['rules']) || !is_string($value['version']) || !is_array($value['rules'])) {
            return null;
        }
        $version = trim($value['version']);
        if ('' === $version || strlen($version) > self::RENDERED_LANDMARKS_VERSION_MAX || !preg_match('/^[\x21-\x7e]+$/', $version)) {
            return null;
        }
        if (count($value['rules']) > self::RENDERED_LANDMARKS_MAX_RULES) {
            return null;
        }
        $rules = array();
        foreach ($value['rules'] as $rule) {
            if (!is_array($rule) || !isset($rule['kind'], $rule['match'], $rule['value'])
                || !is_string($rule['kind']) || !is_string($rule['match']) || !is_string($rule['value'])
                || !in_array($rule['kind'], array('header', 'footer'), true)
                || !in_array($rule['match'], array('class', 'id', 'tag', 'role'), true)) {
                return null;
            }
            $v = $rule['value'];
            if ('' === $v || strlen($v) > self::RENDERED_LANDMARK_VALUE_MAX || preg_match('/[\s\x00-\x1f\x7f]/', $v)) {
                return null;
            }
            if (in_array($rule['match'], array('tag', 'role'), true)) {
                $v = strtolower($v);
                if (!preg_match('/^[a-z][a-z0-9-]*$/', $v) || ('tag' === $rule['match'] && in_array($v, array('html', 'head', 'body'), true))) {
                    return null;
                }
            }
            $rules[] = array('kind' => $rule['kind'], 'match' => $rule['match'], 'value' => $v);
        }
        return array('version' => $version, 'rules' => $rules);
    }

    /**
     * Takes the landmark list of a get_pending_events answer
     * (rendered_landmarks), when there is one: a valid list replaces the one
     * kept (RENDERED_LANDMARKS_OPTION), whatever its version — wp2ai owns
     * it, and the built-in rules stay whatever it says. An absent field
     * keeps the last list; an invalid one is ignored, logged, and keeps it
     * too. Never throws: the poll goes on.
     *
     * @param mixed $body Decoded poll answer.
     * @return void
     */
    private function accept_rendered_landmarks($body)
    {
        if (!is_array($body) || !array_key_exists('rendered_landmarks', $body)) {
            return;
        }
        try {
            $list = $this->validate_rendered_landmarks($body['rendered_landmarks']);
            if (null === $list) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
                error_log('wp2ai: the landmark list sent with the poll is not valid; ignored, the last valid one and the built-in landmarks stay in force.');
                return;
            }
            if ($list !== $this->validate_rendered_landmarks(get_option(self::RENDERED_LANDMARKS_OPTION, null))) {
                update_option(self::RENDERED_LANDMARKS_OPTION, $list, false);
            }
            $this->rendered_landmark_rules = null;
        } catch (\Throwable $e) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf('wp2ai: the landmark list sent with the poll could not be kept — %s: %s in %s:%d. The last one stays in force.', get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()));
        }
    }

    /**
     * The class tokens of an element.
     *
     * @param DOMElement $el Element.
     * @return string[]
     */
    private function rendered_classes(DOMElement $el)
    {
        $class = trim($el->getAttribute('class'));
        return '' === $class ? array() : preg_split('/\s+/', $class);
    }

    /**
     * rendered_has_media: whether the content zone shows at least one image
     * or video — an <img>, <picture> or <video> element, an <iframe> of a
     * video provider (RENDERED_VIDEO_HOSTS, its src or the lazy-load copy
     * of it), the container of a video player built by JavaScript
     * (RENDERED_VIDEO_PLAYER_CLASSES, or WordPress' video embed block,
     * wp-block-embed is-type-video, whose iframe an optimisation plugin may
     * defer), or an element with a background image declared in its inline
     * style. Nothing else is excluded: a list of posts with thumbnails
     * counts.
     *
     * @param DOMElement[] $zone rendered_content_zone().
     * @return bool
     */
    private function rendered_zone_has_media(array $zone)
    {
        foreach ($zone as $el) {
            if ($this->rendered_inside($el, array('template', 'script'))) {
                continue;
            }
            $tag = strtolower($el->nodeName);
            if (in_array($tag, array('img', 'picture', 'video'), true)) {
                return true;
            }
            if ('iframe' === $tag) {
                foreach (array('src', 'data-src', 'data-lazy-src') as $attr) {
                    $host = strtolower((string) wp_parse_url(trim($el->getAttribute($attr)), PHP_URL_HOST));
                    foreach (self::RENDERED_VIDEO_HOSTS as $video_host) {
                        if ($host === $video_host || substr($host, -strlen('.' . $video_host)) === '.' . $video_host) {
                            return true;
                        }
                    }
                }
            }
            $classes = $this->rendered_classes($el);
            if (array_intersect($classes, self::RENDERED_VIDEO_PLAYER_CLASSES)
                || (in_array('wp-block-embed', $classes, true) && in_array('is-type-video', $classes, true))) {
                return true;
            }
            if (preg_match('/background(?:-image)?\s*:[^;]*url\s*\(/i', $el->getAttribute('style'))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether an element sits inside one of the given tags.
     *
     * @param DOMElement $el   Element.
     * @param string[]   $tags Lowercase tag names.
     * @return bool
     */
    private function rendered_inside(DOMElement $el, array $tags)
    {
        for ($p = $el->parentNode; $p instanceof DOMElement; $p = $p->parentNode) {
            if (in_array(strtolower($p->nodeName), $tags, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * rendered_action_elements: the action elements of the content zone, in
     * page order, with no judgement on them — wp2ai decides what is a CTA:
     *   - each <form>, except a search form (role="search" on it or around
     *     it, or an input of type search or named s, WordPress' search
     *     parameter): {"kind": "form", "text": null};
     *   - each button — a <button> element, or a link carrying a button class
     *     (RENDERED_BUTTON_CLASSES) — outside search forms:
     *     {"kind": "button", "text": its visible text, else its aria-label,
     *     else null}.
     * At most RENDERED_ACTIONS_MAX elements, each text cut to
     * RENDERED_ACTION_TEXT_MAX characters. An empty array when there is none.
     *
     * @param DOMElement[] $zone rendered_content_zone().
     * @return array<int, array{kind: string, text: string|null}>
     */
    private function rendered_zone_action_elements(array $zone)
    {
        $elements = array();
        foreach ($zone as $el) {
            if (count($elements) >= self::RENDERED_ACTIONS_MAX) {
                break;
            }
            if ($this->rendered_inside($el, array('template', 'script'))) {
                continue;
            }
            $tag = strtolower($el->nodeName);
            if ('form' === $tag) {
                if (!$this->rendered_is_search_form($el)) {
                    $elements[] = array('kind' => 'form', 'text' => null);
                }
                continue;
            }
            $is_button = 'button' === $tag
                || ('a' === $tag && array_intersect($this->rendered_classes($el), self::RENDERED_BUTTON_CLASSES));
            if (!$is_button || $this->rendered_in_search_form($el)) {
                continue;
            }
            $text = $this->rendered_visible_text($el);
            if ('' === $text) {
                $text = trim(preg_replace('/\s+/', ' ', $el->getAttribute('aria-label')));
            }
            $elements[] = array(
                'kind' => 'button',
                'text' => '' === $text ? null : mb_substr($text, 0, self::RENDERED_ACTION_TEXT_MAX),
            );
        }
        return $elements;
    }

    /**
     * Whether a form is a search form: role="search" on it or around it, or
     * an input of type search or named "s" (WordPress' search parameter).
     *
     * @param DOMElement $form <form> element.
     * @return bool
     */
    private function rendered_is_search_form(DOMElement $form)
    {
        for ($p = $form; $p instanceof DOMElement; $p = $p->parentNode) {
            if ('search' === strtolower(trim($p->getAttribute('role')))) {
                return true;
            }
        }
        foreach ($form->getElementsByTagName('input') as $input) {
            if ('search' === strtolower($input->getAttribute('type')) || 's' === $input->getAttribute('name')) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether an element sits inside a search form.
     *
     * @param DOMElement $el Element.
     * @return bool
     */
    private function rendered_in_search_form(DOMElement $el)
    {
        for ($p = $el->parentNode; $p instanceof DOMElement; $p = $p->parentNode) {
            if ('form' === strtolower($p->nodeName)) {
                return $this->rendered_is_search_form($p);
            }
        }
        return false;
    }

    /**
     * The text of an element as shown on the page, whitespace collapsed:
     * without what is not displayed — <script>, <style>, <svg> (an icon's
     * <title>), <noscript>, <template>, elements hidden (hidden,
     * aria-hidden="true") or kept for screen readers only
     * (screen-reader-text, sr-only, elementor-screen-only, visually-hidden).
     *
     * @param DOMNode $node Element.
     * @return string
     */
    private function rendered_visible_text(DOMNode $node)
    {
        $text = '';
        foreach ($node->childNodes as $child) {
            if (XML_TEXT_NODE === $child->nodeType || XML_CDATA_SECTION_NODE === $child->nodeType) {
                $text .= $child->nodeValue;
                continue;
            }
            if (!$child instanceof DOMElement) {
                continue;
            }
            if (in_array(strtolower($child->nodeName), array('script', 'style', 'svg', 'noscript', 'template'), true)
                || $child->hasAttribute('hidden')
                || 'true' === strtolower($child->getAttribute('aria-hidden'))
                || array_intersect($this->rendered_classes($child), array('screen-reader-text', 'sr-only', 'elementor-screen-only', 'visually-hidden'))) {
                continue;
            }
            $text .= ' ' . $this->rendered_visible_text($child) . ' ';
        }
        // Invalid UTF-8 makes the /u pattern fail: collapse bytewise then.
        $collapsed = preg_replace('/\s+/u', ' ', $text);
        return trim(null === $collapsed ? preg_replace('/\s+/', ' ', $text) : $collapsed);
    }

    /**
     * rendered_anchor_ids: the identifiers a link's #fragment can point to,
     * anywhere in the displayed page (a link can target the header or the
     * footer as well as the content): every id attribute, and the name of
     * every <a>, of the <body> and what it holds. Elements that are never
     * displayed, so no link can scroll to them — <script>, <style>, <link>,
     * <meta>, <template> and anything inside them, and all of <head> — are
     * left out: on a real page they are dozens of style and script handles.
     * In page order, without duplicates or empty values, at most
     * RENDERED_ANCHOR_IDS_MAX.
     *
     * @param DOMDocument $doc Parsed page.
     * @return string[]
     */
    private function rendered_anchor_ids(DOMDocument $doc)
    {
        $ids = array();
        foreach ((new DOMXPath($doc))->query('//body[@id] | //body//*[@id] | //body//a[@name]') as $el) {
            if (in_array(strtolower($el->nodeName), array('script', 'style', 'link', 'meta', 'template'), true)
                || $this->rendered_inside($el, array('template'))) {
                continue;
            }
            foreach (array('id', 'name') as $attr) {
                if ('name' === $attr && 'a' !== strtolower($el->nodeName)) {
                    continue;
                }
                $value = trim($el->getAttribute($attr));
                if ('' !== $value && !isset($ids[$value])) {
                    $ids[$value] = true;
                    if (count($ids) >= self::RENDERED_ANCHOR_IDS_MAX) {
                        return array_map('strval', array_keys($ids));
                    }
                }
            }
        }
        return array_map('strval', array_keys($ids));
    }
}

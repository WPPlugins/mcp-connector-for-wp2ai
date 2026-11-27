<?php
/**
 * The read pass: lets the connector's own read of one of its pages through a
 * maintenance or coming-soon page, and nothing else.
 *
 * The page read (WP2AI_Rendered_Page_Module::scrape_rendered_page()) is an
 * anonymous loopback HTTP request: while the site is behind a maintenance or
 * coming-soon page, it gets that page instead of the post. When a maintenance
 * solution the connector covers is active, the read carries a pass, in a
 * request header the connector alone generates:
 *
 * - unpredictable: 32 random bytes;
 * - single-use: its record is deleted by the request that presents it, and
 *   only the request whose delete removed the record is let through;
 * - short-lived: valid for the read's own timeout, plus a few seconds;
 * - bound to the address read: the path and query of that one request, which
 *   holds a wp2ai_fresh parameter no other request carries;
 * - never written to a log nor sent to wp2ai: only its SHA-256 is stored, as
 *   the name of the record, and the header is never logged.
 *
 * A request without a valid pass sees the maintenance page exactly as before.
 * The request a pass lets through is marked uncacheable for every page cache
 * and host cache that honours the usual signals (DONOTCACHEPAGE, LiteSpeed's
 * no-cache, Cache-Control: private, no-store, X-Accel-Expires, Surrogate-
 * Control, CDN-Cache-Control) and noindex for any robot.
 *
 * WordPress core's maintenance (the .maintenance file during an update) runs
 * before any plugin is loaded: it is never lifted, by design.
 */

if (! defined('ABSPATH')) {
    exit;
}

class WP2AI_Read_Pass
{
    /** Request header carrying the pass. */
    const HEADER = 'X-WP2AI-Read-Pass';

    /** $_SERVER key of that header. */
    const SERVER_KEY = 'HTTP_X_WP2AI_READ_PASS';

    /** Option name prefix of a pass record; followed by the pass's SHA-256. */
    const PASS_PREFIX = 'wp2ai_read_pass_';

    /** Transient name prefix of what the request let through saw: a transient, so that one written after the read gave up expires on its own. */
    const SEEN_PREFIX = 'wp2ai_read_seen_';

    /** Seconds what a request let through saw is kept for the read. */
    const SEEN_TTL = 60;

    /** Seconds a pass outlives the read's own timeout. */
    const GRACE = 5;

    /** Longest life of a pass, whatever the read's timeout. */
    const MAX_TTL = 20;

    /**
     * Whether this request was let through by a pass.
     *
     * @var bool
     */
    private static $honored = false;

    /**
     * SHA-256 of the pass that let this request through.
     *
     * @var string
     */
    private static $hash = '';

    /**
     * Solutions that asked, on this request, and were answered to let it through.
     *
     * @var string[]
     */
    private static $consulted = array();

    /**
     * Issues a pass for one read of $url.
     *
     * @param string $url     Address read, wp2ai_fresh parameter included.
     * @param int    $timeout Seconds the read may take.
     * @return array|null { token, hash }, or null when none could be issued
     *                    (no secure random source, or the record could not
     *                    be written): the read then goes without one.
     */
    public static function issue($url, $timeout)
    {
        try {
            $token = bin2hex(random_bytes(32));
            $hash  = hash('sha256', $token);
            $ttl   = min(self::MAX_TTL, max(1, (int) $timeout) + self::GRACE);
            $added = add_option(self::PASS_PREFIX . $hash, array(
                'path'    => self::request_key((string) $url),
                'expires' => time() + $ttl,
            ), '', 'no');
            return $added ? array('token' => $token, 'hash' => $hash) : null;
        } catch (\Throwable $e) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf('wp2ai: no read pass could be issued — %s: %s in %s:%d. The page is read without one.', get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()));
            return null;
        }
    }

    /**
     * After the read: what the request let through saw, and both records
     * removed (a pass no request presented must not stay valid).
     *
     * @param array $pass What issue() returned.
     * @return array { honored: bool, consulted: string[] }
     */
    public static function settle(array $pass)
    {
        $seen = array('honored' => false, 'consulted' => array());
        try {
            $name = self::SEEN_PREFIX . $pass['hash'];
            // Written by the request that was let through: never this
            // process's cached copy.
            wp_cache_delete('_transient_' . $name, 'options');
            wp_cache_delete('_transient_timeout_' . $name, 'options');
            $record = get_transient($name);
            if (is_array($record)) {
                $seen = array(
                    'honored'   => true,
                    'consulted' => array_values(array_unique(array_map('strval', isset($record['consulted']) ? (array) $record['consulted'] : array()))),
                );
            }
            delete_transient($name);
            delete_option(self::PASS_PREFIX . $pass['hash']);
        } catch (\Throwable $e) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf('wp2ai: the read pass could not be settled — %s: %s in %s:%d.', get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()));
        }
        return $seen;
    }

    /**
     * Whether this request was let through by a pass.
     *
     * @return bool
     */
    public static function honored()
    {
        return self::$honored;
    }

    /**
     * Records that a maintenance solution asked whether to let this request
     * through and was answered yes, for the read to report.
     *
     * @param string $solution Solution id (elementor, woocommerce, ...).
     * @return void
     */
    public static function consulted($solution)
    {
        if (! self::$honored) {
            return;
        }
        try {
            self::$consulted[] = (string) $solution;
            set_transient(self::SEEN_PREFIX . self::$hash, array('consulted' => self::$consulted), self::SEEN_TTL);
        } catch (\Throwable $e) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf('wp2ai: the read pass could not record %s — %s: %s in %s:%d.', (string) $solution, get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()));
        }
    }

    /**
     * On every request, as soon as the plugin is loaded: lets the request
     * through when it presents a valid pass. A no-op without the header.
     *
     * @return void
     */
    public static function honor_request()
    {
        if (empty($_SERVER[self::SERVER_KEY])) {
            return;
        }
        try {
            $token = (string) wp_unslash($_SERVER[self::SERVER_KEY]); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared as a hex string, never output nor stored.
            if (! self::is_front_end_get() || ! preg_match('/^[a-f0-9]{64}$/', $token)) {
                return;
            }
            $hash   = hash('sha256', $token);
            $name   = self::PASS_PREFIX . $hash;
            $record = get_option($name, null);
            if (! is_array($record)) {
                return;
            }
            // Single use: of all the requests presenting this pass, only the
            // one whose delete removed the record goes on.
            if (! delete_option($name)) {
                return;
            }
            $uri = isset($_SERVER['REQUEST_URI']) ? (string) wp_unslash($_SERVER['REQUEST_URI']) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared, never output nor stored.
            if ((int) $record['expires'] < time() || ! hash_equals((string) $record['path'], self::request_key($uri))) {
                return;
            }
            self::$honored = true;
            self::$hash    = $hash;
            set_transient(self::SEEN_PREFIX . $hash, array('consulted' => array()), self::SEEN_TTL);
            self::forbid_caching();
            WP2AI_Maintenance::let_through();
        } catch (\Throwable $e) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf('wp2ai: a read pass could not be checked — %s: %s in %s:%d. The request is served as to any visitor.', get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()));
        }
    }

    /**
     * Path and query of an address, the part a request carries in
     * REQUEST_URI: what a pass is bound to.
     *
     * @param string $url Absolute URL or request URI.
     * @return string
     */
    private static function request_key($url)
    {
        $path  = (string) wp_parse_url($url, PHP_URL_PATH);
        $query = (string) wp_parse_url($url, PHP_URL_QUERY);
        return ('' === $path ? '/' : $path) . ('' === $query ? '' : '?' . $query);
    }

    /**
     * A GET of the front end: never the administration, the login page,
     * REST, AJAX, XML-RPC, cron or WP-CLI.
     *
     * @return bool
     */
    private static function is_front_end_get()
    {
        if ('GET' !== (isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) wp_unslash($_SERVER['REQUEST_METHOD'])) : '')) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared only.
            return false;
        }
        if ((defined('WP_CLI') && WP_CLI) || (defined('DOING_CRON') && DOING_CRON) || (defined('DOING_AJAX') && DOING_AJAX) || (defined('REST_REQUEST') && REST_REQUEST) || (defined('XMLRPC_REQUEST') && XMLRPC_REQUEST)) {
            return false;
        }
        $uri  = isset($_SERVER['REQUEST_URI']) ? (string) wp_unslash($_SERVER['REQUEST_URI']) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared only.
        $path = (string) wp_parse_url($uri, PHP_URL_PATH);
        if (preg_match('#/(wp-admin|wp-json|wp-login\.php|wp-cron\.php|xmlrpc\.php|wp-comments-post\.php)(/|$)#', $path)) {
            return false;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read only to refuse the pass.
        return ! isset($_GET['rest_route']);
    }

    /**
     * Makes the response uncacheable, by every page cache and host cache that
     * honours the usual signals, and noindex. Set now and again just before
     * the headers go out, after what a cache plugin may have set.
     *
     * @return void
     */
    private static function forbid_caching()
    {
        if (! defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
        $headers = self::no_cache_headers();
        if (! headers_sent()) {
            foreach ($headers as $name => $value) {
                header($name . ': ' . $value);
            }
        }
        add_filter('wp_headers', function ($sent) use ($headers) {
            return array_merge(is_array($sent) ? $sent : array(), $headers);
        }, PHP_INT_MAX);
        add_action('send_headers', function () use ($headers) {
            if (! headers_sent()) {
                foreach ($headers as $name => $value) {
                    header($name . ': ' . $value);
                }
            }
        }, PHP_INT_MAX);
        // LiteSpeed Cache sends its own X-LiteSpeed-Cache-Control from its
        // state at the end of the request: this sets that state.
        $nocache = function () {
            try {
                do_action('litespeed_control_set_nocache', 'wp2ai read pass');
            } catch (\Throwable $e) {
                // The other no-cache signals above still go out.
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
                error_log(sprintf('wp2ai: LiteSpeed Cache could not be told not to cache a read pass\'s page (litespeed_control_set_nocache) — %s: %s in %s:%d.', get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()));
            }
        };
        add_action('init', $nocache, PHP_INT_MAX);
        add_action('template_redirect', $nocache, 0);
    }

    /**
     * The headers a pass's response carries.
     *
     * @return array<string,string>
     */
    public static function no_cache_headers()
    {
        return array(
            'Cache-Control'             => 'private, no-store, no-cache, must-revalidate, max-age=0',
            'Pragma'                    => 'no-cache',
            'Expires'                   => 'Wed, 11 Jan 1984 05:00:00 GMT',
            'X-LiteSpeed-Cache-Control' => 'no-cache',
            'X-Accel-Expires'           => '0',
            'Surrogate-Control'         => 'no-store',
            'CDN-Cache-Control'         => 'no-store',
            'X-Robots-Tag'              => 'noindex, nofollow, noarchive',
        );
    }
}

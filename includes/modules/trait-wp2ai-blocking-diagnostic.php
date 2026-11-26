<?php
/**
 * Blocking diagnostic: what this site knows about why wp2ai may not reach
 * it, sent as blocking_diagnostic with the poll (get_pending_events) and
 * every content push (upsert_wp_posts):
 *   - security_plugins: the active plugins known to filter requests, logins
 *     or the REST API, [{slug, name, version}];
 *   - loopback: WordPress's own Site Health loopback test, {status, label},
 *     null when it could not run.
 * Internal to wp2ai: it names the likely cause of a sync incident, it is
 * never shown to the site's owner. Computed at most every
 * BLOCKING_DIAGNOSTIC_TTL seconds, on the poll, and kept in
 * BLOCKING_DIAGNOSTIC_OPTION; nothing is sent until it has been computed.
 *
 * Part of WP2AI_REST_API (includes/class-wp2ai-rest-api.php), which holds
 * the constants and the state this code uses.
 */

if (! defined('ABSPATH')) {
    exit;
}

trait WP2AI_Blocking_Diagnostic_Module
{
    /**
     * The envelope field, from the kept diagnostic: array('blocking_diagnostic'
     * => ...), or an empty array when there is none yet (wp2ai then keeps the
     * one it has).
     *
     * @return array<string, mixed>
     */
    private function blocking_diagnostic_envelope()
    {
        $kept = get_option(self::BLOCKING_DIAGNOSTIC_OPTION);
        if (! is_array($kept) || ! isset($kept['value']) || ! is_array($kept['value'])) {
            return array();
        }
        return array('blocking_diagnostic' => $kept['value']);
    }

    /**
     * Computes the diagnostic again when the kept one is older than
     * BLOCKING_DIAGNOSTIC_TTL. Called by the poll, before get_pending_events.
     * A security plugin list that cannot be read leaves no diagnostic to send
     * (an empty list would read as "none"); the attempt is kept all the same,
     * so it is tried again only after the TTL.
     *
     * @return void
     */
    private function refresh_blocking_diagnostic()
    {
        $kept = get_option(self::BLOCKING_DIAGNOSTIC_OPTION);
        if (is_array($kept) && isset($kept['computed_at']) && time() - (int) $kept['computed_at'] < self::BLOCKING_DIAGNOSTIC_TTL) {
            return;
        }

        $plugins = $this->read_security_plugins();
        $value   = null === $plugins ? null : array(
            'security_plugins' => $plugins,
            'loopback'         => $this->read_loopback_test(),
        );
        update_option(self::BLOCKING_DIAGNOSTIC_OPTION, array('computed_at' => time(), 'value' => $value), false);
    }

    /**
     * The active plugins of SECURITY_PLUGIN_SLUGS (network-activated ones
     * included), at most BLOCKING_DIAGNOSTIC_MAX_PLUGINS, texts cut to
     * BLOCKING_DIAGNOSTIC_TEXT_MAX characters. Null when the plugin list
     * cannot be read.
     *
     * @return array<int, array{slug: string, name: string, version: string|null}>|null
     */
    private function read_security_plugins()
    {
        try {
            if (! function_exists('get_plugins')) {
                // A require of a missing file is a fatal error no catch can
                // stop: checked first, like the loopback read.
                $file = ABSPATH . 'wp-admin/includes/plugin.php';
                if (! file_exists($file)) {
                    return null;
                }
                require_once $file;
            }
            $active = (array) get_option('active_plugins', array());
            if (is_multisite()) {
                $active = array_merge($active, array_keys((array) get_site_option('active_sitewide_plugins', array())));
            }
            $installed = get_plugins();
        } catch (\Throwable $e) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf('wp2ai: blocking diagnostic: the plugin list could not be read (%s: %s in %s:%d); no diagnostic is sent until the next attempt.', get_class($e), substr((string) $e->getMessage(), 0, 500), $e->getFile(), $e->getLine()));
            return null;
        }

        $found = array();
        foreach (array_unique(array_filter($active, 'is_string')) as $file) {
            $slug = false !== strpos($file, '/') ? strstr($file, '/', true) : preg_replace('/\.php$/', '', $file);
            if (! in_array($slug, self::SECURITY_PLUGIN_SLUGS, true) || isset($found[$slug])) {
                continue;
            }
            $data         = isset($installed[$file]) && is_array($installed[$file]) ? $installed[$file] : array();
            $name         = isset($data['Name']) && '' !== trim((string) $data['Name']) ? (string) $data['Name'] : $slug;
            $version      = isset($data['Version']) && '' !== trim((string) $data['Version']) ? (string) $data['Version'] : null;
            $found[$slug] = array(
                'slug'    => $this->blocking_diagnostic_text($slug),
                'name'    => $this->blocking_diagnostic_text(wp_strip_all_tags($name)),
                'version' => null === $version ? null : $this->blocking_diagnostic_text($version),
            );
            if (count($found) >= self::BLOCKING_DIAGNOSTIC_MAX_PLUGINS) {
                break;
            }
        }
        return array_values($found);
    }

    /**
     * WordPress's Site Health loopback test (WP_Site_Health, 5.2+): its status
     * and label. Null when it cannot run: no Site Health, or a throw (the test
     * runs filters any plugin can hook), logged.
     *
     * @return array{status: string, label: string|null}|null
     */
    private function read_loopback_test()
    {
        try {
            if (! class_exists('WP_Site_Health')) {
                $file = ABSPATH . 'wp-admin/includes/class-wp-site-health.php';
                if (! file_exists($file)) {
                    return null;
                }
                require_once $file;
            }
            if (! class_exists('WP_Site_Health') || ! method_exists('WP_Site_Health', 'get_instance')) {
                return null;
            }
            $result = WP_Site_Health::get_instance()->get_test_loopback_requests();
        } catch (\Throwable $e) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf('wp2ai: blocking diagnostic: the Site Health loopback test threw (%s: %s in %s:%d); loopback is sent as null.', get_class($e), substr((string) $e->getMessage(), 0, 500), $e->getFile(), $e->getLine()));
            return null;
        }
        if (! is_array($result) || ! isset($result['status']) || ! in_array($result['status'], array('good', 'recommended', 'critical'), true)) {
            return null;
        }
        $label = isset($result['label']) && is_string($result['label']) ? trim(wp_strip_all_tags($result['label'])) : '';
        return array(
            'status' => $result['status'],
            'label'  => '' === $label ? null : $this->blocking_diagnostic_text($label),
        );
    }

    /**
     * A text of the diagnostic, cut to BLOCKING_DIAGNOSTIC_TEXT_MAX characters.
     *
     * @param string $text Text.
     * @return string
     */
    private function blocking_diagnostic_text($text)
    {
        $text = trim((string) $text);
        return function_exists('mb_substr') ? mb_substr($text, 0, self::BLOCKING_DIAGNOSTIC_TEXT_MAX, 'UTF-8') : substr($text, 0, self::BLOCKING_DIAGNOSTIC_TEXT_MAX);
    }
}

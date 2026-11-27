<?php
/**
 * The maintenance and coming-soon solutions the connector knows: which one is
 * active, and, on a request a read pass let through (WP2AI_Read_Pass), how
 * each covered one is asked to let that request through, by the means its own
 * code provides.
 *
 * Every solution here was read from its source; see the comment of each.
 * A covered solution is lifted only through a filter it applies itself to
 * decide whether to show its page. A solution whose code offers no such means
 * is listed as not covered: detected, reported, never worked around.
 *
 * Only facts are reported (which solution, which mode, covered or not, lifted
 * or not); wp2ai decides what they mean.
 */

if (! defined('ABSPATH')) {
    exit;
}

class WP2AI_Maintenance
{
    /**
     * Filters the covered solutions apply to decide whether to show their
     * page, each with the value that lets the request through.
     *
     * @return void
     */
    public static function let_through()
    {
        // Elementor 4.4.2 (and 3.x), includes/maintenance-mode.php: on
        // template_redirect, priority 11, a request for which this filter
        // answers true is served as usual. Elementor Pro does not touch
        // maintenance mode.
        add_filter('elementor/maintenance_mode/is_login_page', function ($is_login_page) {
            WP2AI_Read_Pass::consulted('elementor');
            return true;
        }, PHP_INT_MAX);

        // WooCommerce 11.3.1, ComingSoonRequestHandler::should_show_coming_soon()
        // on template_include, priority 10, in both modes (entire site, store
        // pages only): true excludes the request from the coming-soon page.
        add_filter('woocommerce_coming_soon_exclude', function ($exclude) {
            WP2AI_Read_Pass::consulted('woocommerce');
            return true;
        }, PHP_INT_MAX);

        // Bricks 2.4.1, includes/maintenance.php: on wp, priority 9, after its
        // own checks have decided to show the page; false lets it through.
        add_filter('bricks/maintenance/should_apply', function ($apply) {
            if ($apply) {
                WP2AI_Read_Pass::consulted('bricks');
            }
            return false;
        }, PHP_INT_MAX);

        // Maintenance (WebFactory) 4.33, load_maintenance_page() on
        // template_include: its final decision, 1 to show the page, goes
        // through this filter; 0 lets the request through.
        add_filter('mtnc_force_display', function ($show) {
            if ($show) {
                WP2AI_Read_Pass::consulted('maintenance');
            }
            return 0;
        }, PHP_INT_MAX);

        // LightStart (wp-maintenance-mode) 2.6.26, check_exclude() on
        // template_redirect, priority 10: true excludes the request. Its "new
        // look" mode is not covered (see detectors()).
        add_filter('wpmm_is_excluded', function ($excluded) {
            if (! $excluded) {
                WP2AI_Read_Pass::consulted('lightstart');
            }
            return true;
        }, PHP_INT_MAX);

        // Under Construction (WebFactory) 5.83, is_construction_mode_enabled():
        // a boolean from this filter is its answer; false lets it through.
        add_filter('ucp_is_construction_mode_enabled', function ($enabled) {
            WP2AI_Read_Pass::consulted('under_construction');
            return false;
        }, PHP_INT_MAX);
    }

    /**
     * The maintenance and coming-soon solutions active on this site, read
     * from their own settings. Never throws: a setting that cannot be read
     * leaves that solution out, logged.
     *
     * @return array[] Each { id, mode, covered }.
     */
    public static function active()
    {
        $found = array();
        foreach (self::detectors() as $id => $detector) {
            try {
                $state = $detector();
            } catch (\Throwable $e) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
                error_log(sprintf('wp2ai: whether %s is in maintenance could not be read — %s: %s in %s:%d.', $id, get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()));
                continue;
            }
            if (is_array($state)) {
                $found[] = array('id' => $id, 'mode' => $state['mode'], 'covered' => $state['covered']);
            }
        }
        return $found;
    }

    /**
     * Which maintenance or coming-soon page an answer is, from what its
     * solution puts in it; null when it carries none of these marks.
     *
     * @param int    $status Its HTTP status.
     * @param string $html   Its body.
     * @param string $retry  Its Retry-After header, '' when absent.
     * @return string|null Solution id, 'wordpress_core', or 'unknown' for a
     *                     503 with Retry-After of no known solution.
     */
    public static function served_by($status, $html, $retry)
    {
        $marks = array(
            'elementor'           => '/<body\b[^>]*\bclass=["\'][^"\']*\belementor-maintenance-mode\b/i',
            'woocommerce'         => '/<meta\b[^>]*\bname=["\']woo-coming-soon-page["\']/i',
            'maintenance'         => '/\bclass=["\'][^"\']*\bmtnc_module\b/i',
            'under_construction'  => '/<meta\b[^>]*\bname=["\']generator["\'][^>]*UnderConstructionPage/i',
            'minimal_coming_soon' => '/<meta\b[^>]*\bname=["\']generator["\'][^>]*Coming Soon (?:&amp;|&|&#038;) Maintenance Mode plugin/i',
            'hostinger'           => '/\bclass=["\'][^"\']*\bhsr-coming-soon-body\b/i',
            'lightstart'          => '#/wp-maintenance-mode/assets/css/style\.min\.css|\bwpmmVars\b#i',
            'seedprod'            => '/\bclass=["\'][^"\']*\bsp-seedprod\b/i',
            'cmp'                 => '#/plugins/cmp-(?:coming-soon-maintenance|premium-themes)/themes/#i',
        );
        foreach ($marks as $id => $pattern) {
            if (preg_match($pattern, $html)) {
                return $id;
            }
        }
        if (503 === (int) $status) {
            if (false !== stripos($html, 'Briefly unavailable for scheduled maintenance')) {
                return 'wordpress_core';
            }
            if ('' !== $retry) {
                return 'unknown';
            }
        }
        return null;
    }

    /**
     * One detector per solution: null when it is not showing its page to
     * visitors, else { mode, covered }.
     *
     * @return callable[]
     */
    private static function detectors()
    {
        return array(
            // Elementor: elementor_maintenance_mode_mode is 'maintenance' or
            // 'coming_soon', and a template must be chosen for it to apply.
            'elementor' => function () {
                if (! defined('ELEMENTOR_VERSION')) {
                    return null;
                }
                $mode = (string) get_option('elementor_maintenance_mode_mode', '');
                if (! in_array($mode, array('maintenance', 'coming_soon'), true) || ! get_option('elementor_maintenance_mode_template_id')) {
                    return null;
                }
                return array('mode' => $mode, 'covered' => true);
            },
            // WooCommerce: woocommerce_coming_soon 'yes'; store pages only when
            // woocommerce_store_pages_only is 'yes' too (the default of a new
            // store not launched yet).
            'woocommerce' => function () {
                if (! class_exists('WooCommerce', false) || 'yes' !== get_option('woocommerce_coming_soon')) {
                    return null;
                }
                return array('mode' => 'yes' === get_option('woocommerce_store_pages_only') ? 'coming_soon_store' : 'coming_soon', 'covered' => true);
            },
            // Bricks: the theme's maintenanceMode setting, 'maintenance' or
            // 'comingSoon'.
            'bricks' => function () {
                if ('bricks' !== get_template()) {
                    return null;
                }
                $settings = get_option('bricks_global_settings', array());
                $mode     = is_array($settings) && isset($settings['maintenanceMode']) ? (string) $settings['maintenanceMode'] : '';
                if ('maintenance' === $mode) {
                    return array('mode' => 'maintenance', 'covered' => true);
                }
                return 'comingSoon' === $mode ? array('mode' => 'coming_soon', 'covered' => true) : null;
            },
            // Maintenance (WebFactory): mtnc-options['options']['status'] '1'.
            'maintenance' => function () {
                if (! class_exists('MTNC', false)) {
                    return null;
                }
                $options = get_option('mtnc-options', array());
                $status  = is_array($options) && isset($options['options']['status']) ? (string) $options['options']['status'] : '';
                return '1' === $status ? array('mode' => 'maintenance', 'covered' => true) : null;
            },
            // Under Construction (WebFactory): ucp_options['status'] '1'.
            'under_construction' => function () {
                if (! class_exists('UCP', false)) {
                    return null;
                }
                $options = get_option('ucp_options', array());
                return is_array($options) && isset($options['status']) && '1' === (string) $options['status']
                    ? array('mode' => 'coming_soon', 'covered' => true)
                    : null;
            },
            // LightStart: wpmm_settings['general']['status'] === 1. Its "new
            // look" (wpmm_new_look with a design page) rewrites show_on_front
            // while active, which a request it excludes keeps: the home page
            // would not be the one visitors get once the site is live. Not
            // covered in that mode.
            'lightstart' => function () {
                if (! defined('WPMM_FILE')) {
                    return null;
                }
                $settings = get_option('wpmm_settings', array());
                if (! is_array($settings) || ! isset($settings['general']['status']) || 1 !== $settings['general']['status']) {
                    return null;
                }
                $category = (string) get_option('wpmm_page_category', '');
                $new_look = get_option('wpmm_new_look') && ! empty($settings['design']['page_id']);
                return array('mode' => 'coming-soon' === $category ? 'coming_soon' : 'maintenance', 'covered' => ! $new_look);
            },
            // SeedProd (coming-soon): seedprod_settings, a JSON string. Not
            // covered: its code offers no means to let a request through.
            'seedprod' => function () {
                if (! defined('SEEDPROD_VERSION')) {
                    return null;
                }
                $settings = json_decode((string) get_option('seedprod_settings', ''), true);
                if (! is_array($settings)) {
                    return null;
                }
                if (! empty($settings['enable_coming_soon_mode'])) {
                    return array('mode' => 'coming_soon', 'covered' => false);
                }
                return ! empty($settings['enable_maintenance_mode']) ? array('mode' => 'maintenance', 'covered' => false) : null;
            },
            // CMP (NiteoThemes): niteoCS_status not '0'; niteoCS_activation 1
            // maintenance, 2 coming soon, 3 redirect. Not covered: its code
            // offers no means to let a request through.
            'cmp' => function () {
                if (! class_exists('CMP_Coming_Soon_and_Maintenance', false) || '0' === (string) get_option('niteoCS_status', '0')) {
                    return null;
                }
                $activation = (string) get_option('niteoCS_activation', '2');
                return array('mode' => '1' === $activation ? 'maintenance' : ('3' === $activation ? 'redirect' : 'coming_soon'), 'covered' => false);
            },
            // Minimal Coming Soon (WebFactory): signals_csmm_options['status']
            // '1'. Not covered: its code offers no means to let a request
            // through.
            'minimal_coming_soon' => function () {
                if (! function_exists('csmm_plugin_init')) {
                    return null;
                }
                $options = get_option('signals_csmm_options', array());
                return is_array($options) && isset($options['status']) && '1' === (string) $options['status']
                    ? array('mode' => 'coming_soon', 'covered' => false)
                    : null;
            },
            // Hostinger Tools: hostinger_tools['maintenance_mode']. Not
            // covered: only an administrator or its secret bypass code pass.
            'hostinger' => function () {
                if (! defined('HOSTINGER_WORDPRESS_PLUGIN_VERSION')) {
                    return null;
                }
                $options = get_option('hostinger_tools', array());
                return is_array($options) && ! empty($options['maintenance_mode'])
                    ? array('mode' => 'coming_soon', 'covered' => false)
                    : null;
            },
        );
    }
}

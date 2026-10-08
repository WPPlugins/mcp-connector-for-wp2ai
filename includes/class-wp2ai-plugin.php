<?php
/**
 * Main plugin bootstrap.
 */
class WP2AI_Plugin
{
    /**
     * Singleton instance.
     *
     * @var WP2AI_Plugin|null
     */
    private static $instance = null;

    /**
     * Admin controller.
     *
     * @var WP2AI_Admin
     */
    private $admin;

    /**
     * Returns the singleton instance.
     *
     * @return WP2AI_Plugin
     */
    public static function instance()
    {
        if (null === self::$instance) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    /**
     * Activation hook callback.
     *
     * @return void
     */
    public static function activate()
    {
        WP2AI_Storage::ensure_defaults();
        WP2AI_REST_API::schedule_cron();
    }

    /**
     * Deactivation hook callback.
     *
     * @return void
     */
    public static function deactivate()
    {
        WP2AI_REST_API::unschedule_cron();
    }

    /**
     * Constructor.
     */
    private function __construct()
    {
        add_action('plugins_loaded', array($this, 'init'));

        // On 'init', not 'plugins_loaded': since WordPress 6.7 a translation
        // loaded before 'init' triggers a _doing_it_wrong notice ("Translation
        // loading … was triggered too early").
        add_action('init', array($this, 'load_textdomain'));
    }

    /**
     * Declares the French catalog bundled in /languages as the fallback for
     * the plugin's translations.
     *
     * A language pack from translate.wordpress.org always wins: WordPress looks
     * in wp-content/languages/plugins first, and only falls back to the path
     * given here when it finds nothing there — through the textdomain
     * registry from 6.7 (WP_Textdomain_Registry::get_path_from_lang_dir()),
     * through load_plugin_textdomain() itself from 4.6 to 6.6. Just-in-time
     * loading alone never reads a plugin's own folder, whatever its Domain
     * Path header says, which is why the catalog bundled up to 0.6.125 went
     * unread once this call was removed in 0.6.126. It stays until the French
     * pack is approved on translate.wordpress.org.
     *
     * @return void
     */
    public function load_textdomain()
    {
        load_plugin_textdomain('mcp-connector-for-wp2ai', false, dirname(plugin_basename(WP2AI_CONNECTOR_PATH . 'mcp-connector-for-wp2ai.php')) . '/languages');
    }

    /**
     * Initializes plugin services.
     *
     * @return void
     */
    public function init()
    {
        WP2AI_Storage::ensure_defaults();

        add_filter('cron_schedules', array('WP2AI_REST_API', 'add_cron_interval'));

        // Self-healing: re-schedule the cron if it was lost (e.g. after a ZIP update
        // that bypasses register_activation_hook)
        WP2AI_REST_API::schedule_cron();

        $api = new WP2AI_API();
        $this->admin = new WP2AI_Admin($api);
        $this->admin->hooks();

        // Boot REST API endpoints + save_post hook + cron handler
        new WP2AI_REST_API();
    }
}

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
        WP2AI_Core::schedule_cron();
    }

    /**
     * Deactivation hook callback.
     *
     * @return void
     */
    public static function deactivate()
    {
        WP2AI_Core::unschedule_cron();
    }

    /**
     * Constructor.
     */
    private function __construct()
    {
        add_action('plugins_loaded', array($this, 'init'));

        // The connector's own read of one of its pages, carrying a read pass,
        // goes through a covered maintenance or coming-soon page: set before
        // any of them decides (on wp, template_redirect or template_include at
        // the earliest). A no-op on every other request.
        require_once WP2AI_CONNECTOR_PATH . 'includes/class-wp2ai-maintenance.php';
        require_once WP2AI_CONNECTOR_PATH . 'includes/class-wp2ai-read-pass.php';
        add_action('plugins_loaded', array('WP2AI_Read_Pass', 'honor_request'), 0);

        // Products whose metas a write of 0.6.143 or 0.6.144 duplicated:
        // cleaned on init, before anything loads them, until all are.
        require_once WP2AI_CONNECTOR_PATH . 'includes/class-wp2ai-product-meta-repair.php';
        add_action('init', array('WP2AI_Product_Meta_Repair', 'maybe_run'), 0);
    }

    /**
     * Initializes plugin services.
     *
     * @return void
     */
    public function init()
    {
        WP2AI_Storage::ensure_defaults();

        add_filter('cron_schedules', array('WP2AI_Core', 'add_cron_interval'));

        // Self-healing: re-schedule the cron if it was lost (e.g. after a ZIP update
        // that bypasses register_activation_hook)
        WP2AI_Core::schedule_cron();

        $api = new WP2AI_API();
        $this->admin = new WP2AI_Admin($api);
        $this->admin->hooks();

        // Boot REST API endpoints + save_post hook + cron handler. Registered by
        // the core; the engine (WP2AI_REST_API) is loaded only when one runs.
        (new WP2AI_Core())->register_hooks();
    }
}

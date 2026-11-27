<?php
/**
 * Plugin Name: MCP Connector for wp2ai
 * Plugin URI: https://wp2ai.io
 * Description: The WordPress MCP server that protects your sites from AI mistakes. Nothing is published without your approval. Undo anything in one click.
 * Version: 0.6.144
 * Author: webNdev
 * Author URI: https://webndev.io
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: mcp-connector-for-wp2ai
 * Requires at least: 6.0
 * Requires PHP: 7.4
 */

if (! defined('ABSPATH')) {
    exit;
}

if (! defined('WP2AI_CONNECTOR_VERSION')) {
    define('WP2AI_CONNECTOR_VERSION', '0.6.144');
}

if (! defined('WP2AI_CONNECTOR_PATH')) {
    define('WP2AI_CONNECTOR_PATH', plugin_dir_path(__FILE__));
}

if (! defined('WP2AI_CONNECTOR_URL')) {
    define('WP2AI_CONNECTOR_URL', plugin_dir_url(__FILE__));
}

if (! defined('WP2AI_APP_URL')) {
    define('WP2AI_APP_URL', 'https://app.wp2ai.io');
}

if (! defined('WP2AI_API_BASE_URL')) {
    define('WP2AI_API_BASE_URL', 'https://api.wp2ai.app/functions/v1');
}

require_once WP2AI_CONNECTOR_PATH . 'includes/class-wp2ai-storage.php';
require_once WP2AI_CONNECTOR_PATH . 'includes/class-wp2ai-api.php';
require_once WP2AI_CONNECTOR_PATH . 'includes/class-wp2ai-admin.php';
require_once WP2AI_CONNECTOR_PATH . 'includes/class-wp2ai-plugin.php';
// The core only: it registers every hook and route, and loads the engine
// (includes/class-wp2ai-rest-api.php) the first time one of them needs it.
require_once WP2AI_CONNECTOR_PATH . 'includes/class-wp2ai-core.php';

// CORS for the app's wp-cron.php nudge, set here rather than on a hook because this
// is the earliest point at which the class exists and nothing has been written to the
// response yet. wp-cron.php boots through wp-load.php and never enters the REST stack,
// so no filter of ours would ever run on it. The call is a no-op on every request that
// is not that nudge — see allow_cron_nudge_origin().
WP2AI_Core::allow_cron_nudge_origin();

/**
 * Boots the plugin singleton.
 *
 * @return WP2AI_Plugin
 */
function wp2ai_connector()
{
    return WP2AI_Plugin::instance();
}

register_activation_hook(__FILE__, array('WP2AI_Plugin', 'activate'));
register_deactivation_hook(__FILE__, array('WP2AI_Plugin', 'deactivate'));

wp2ai_connector();




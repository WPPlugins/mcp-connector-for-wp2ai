<?php
/**
 * Cleans plugin data on uninstall.
 */

if (! defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

// wp2ai_seo_scrape_queue is an option like the others, despite the name: it holds a
// plain array of wp_post_ids waiting to be scraped, written with update_option() and
// autoload false. No custom table is ever created by this plugin, and no transient
// carries it.
delete_option('wp2ai_connector_options');
delete_option('wp2ai_sync_walk');
delete_option('wp2ai_seo_scrape_queue');
delete_option('wp2ai_loopback_fatal');
delete_option('wp2ai_last_sync_walk');
delete_transient('wp2ai_admin_notice');

// Both one-shot hooks can be scheduled when the plugin is removed — a walk in
// progress owns a step, and a finished walk queues a scrape. Neither must be left
// behind: the callback disappears with the plugin, and the entry would sit in the
// cron option until it happened to run.
wp_clear_scheduled_hook('wp2ai_sync_walk_step');
wp_clear_scheduled_hook('wp2ai_scrape_seo_immediate');

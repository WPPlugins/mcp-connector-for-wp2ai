<?php
/**
 * Cleans plugin data on uninstall.
 */

if (! defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

// A revocation wp2ai has not confirmed yet (see WP2AI_Admin::disconnect_site()):
// once the plugin is gone, nothing would retry it. One last attempt, bounded to
// 5 seconds, its outcome logged; whatever happens, even an exception, the
// uninstall goes on. Only the connector id and the secret hash are sent, as by
// every revocation.
$wp2ai_pending_revocation = get_option('wp2ai_pending_revocation');
if (is_array($wp2ai_pending_revocation) && ! empty($wp2ai_pending_revocation['connector_id']) && ! empty($wp2ai_pending_revocation['connector_secret_hash'])) {
    $wp2ai_connector_id = (string) $wp2ai_pending_revocation['connector_id'];
    try {
        // The plugin's main file is not loaded during uninstall: same default
        // as there, unless wp-config.php defines the constant.
        $wp2ai_api_base = defined('WP2AI_API_BASE_URL') ? WP2AI_API_BASE_URL : 'https://api.wp2ai.app/functions/v1';
        $wp2ai_response = wp_remote_post(
            trailingslashit($wp2ai_api_base) . 'notify_disconnect',
            array(
                'timeout'  => 5,
                'blocking' => true,
                'headers'  => array('Content-Type' => 'application/json'),
                'body'     => wp_json_encode(array(
                    'connector_id'          => $wp2ai_connector_id,
                    'connector_secret_hash' => (string) $wp2ai_pending_revocation['connector_secret_hash'],
                )),
            )
        );
        $wp2ai_status = is_wp_error($wp2ai_response) ? 0 : (int) wp_remote_retrieve_response_code($wp2ai_response);
        if ($wp2ai_status >= 200 && $wp2ai_status < 300) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf('wp2ai: plugin uninstalled; wp2ai confirmed the revocation of connector %s.', $wp2ai_connector_id));
        } else {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf(
                'wp2ai: plugin uninstalled; wp2ai did not confirm the revocation of connector %s (%s). Remove this site from the wp2ai account to end the connection there.',
                $wp2ai_connector_id,
                is_wp_error($wp2ai_response) ? $wp2ai_response->get_error_message() : 'HTTP ' . $wp2ai_status
            ));
        }
    } catch (\Throwable $e) {
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
        error_log(sprintf(
            'wp2ai: plugin uninstalled; the last revocation of connector %s failed (%s: %s). Remove this site from the wp2ai account to end the connection there.',
            $wp2ai_connector_id,
            get_class($e),
            $e->getMessage()
        ));
    }
}

// wp2ai_seo_scrape_queue is an option like the others, despite the name: it holds a
// plain array of wp_post_ids waiting to be scraped, written with update_option() and
// autoload false. No custom table is ever created by this plugin, and no transient
// carries it.
delete_option('wp2ai_connector_options');
delete_option('wp2ai_sync_walk');
delete_option('wp2ai_seo_scrape_queue');
delete_option('wp2ai_seo_scrape_owner');
delete_option('wp2ai_loopback_fatal');
delete_option('wp2ai_last_sync_walk');
delete_option('wp2ai_client_walk_unsent');
delete_option('wp2ai_site_walk_report');
// Retry state of work the wp2ai API did not confirm yet: a batch of the SEO
// scrape, the backoff of published pages whose read failed, refused save_post
// pushes, event outcomes, post change notifications, post-processing requests
// and their given-up reports, template changes, and a revocation still to
// confirm or given up.
delete_option('wp2ai_seo_scrape_retry');
delete_option('wp2ai_page_read_failures');
delete_option('wp2ai_post_push_retry');
delete_option('wp2ai_pending_event_reports');
delete_option('wp2ai_post_change_queue');
delete_option('wp2ai_post_processing_queue');
delete_option('wp2ai_post_processing_abandons');
delete_option('wp2ai_template_changes');
delete_option('wp2ai_pending_revocation');
delete_option('wp2ai_revocation_unconfirmed');
// The landmark list wp2ai sent for the page reads.
delete_option('wp2ai_rendered_landmarks');
// The state of the one-time repair of duplicated product metas.
delete_option('wp2ai_product_meta_repair');
delete_transient('wp2ai_product_meta_repair_lock');
delete_transient('wp2ai_admin_notice');
delete_transient('wp2ai_sync_cooldown');

// The write ids remembered for a replay (wp2ai_wid_<md5>), one option each.
global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall: names of wp2ai's own options, by prefix.
$wp2ai_write_ids = $wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like('wp2ai_wid_') . '%'));
foreach ((array) $wp2ai_write_ids as $wp2ai_option) {
    delete_option($wp2ai_option);
}
delete_transient('wp2ai_write_ids_pruned');

// A pairing exchange still waiting for its acknowledgement, and, per admin,
// the pending pairing token and the failure report still to send.
delete_option('wp2ai_pending_pairing');
delete_option('wp2ai_blocking_diagnostic');
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall: names of wp2ai's own options, by prefix.
$wp2ai_pairing_options = $wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like('wp2ai_pairing_token_') . '%', $wpdb->esc_like('wp2ai_pairing_failure_') . '%'));
foreach ((array) $wp2ai_pairing_options as $wp2ai_option) {
    delete_option($wp2ai_option);
}

// Read passes no request presented (WP2AI_Read_Pass), and what a request let
// through saw, kept as a transient; and the answer a sync page that outlasted
// the cron walk's wait kept for it (keep_late_loopback_answer()).
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall: names of wp2ai's own options, by prefix.
$wp2ai_read_passes = $wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like('wp2ai_read_pass_') . '%', $wpdb->esc_like('_transient_wp2ai_read_seen_') . '%', $wpdb->esc_like('_transient_wp2ai_lb_') . '%'));
foreach ((array) $wp2ai_read_passes as $wp2ai_option) {
    if (0 === strpos($wp2ai_option, '_transient_')) {
        delete_transient(substr($wp2ai_option, strlen('_transient_')));
    } else {
        delete_option($wp2ai_option);
    }
}

// The product backups, kept on each product under _wp2ai_pbk_<id> and listed
// by _wp2ai_pbk_index.
$wp2ai_backed_up = get_posts(array(
    'post_type'        => 'product',
    'post_status'      => 'any',
    'numberposts'      => -1,
    'fields'           => 'ids',
    'meta_key'         => '_wp2ai_pbk_index', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Uninstall, once.
));
foreach ($wp2ai_backed_up as $wp2ai_product_id) {
    foreach ((array) get_post_meta($wp2ai_product_id, '_wp2ai_pbk_index', true) as $wp2ai_backup_id) {
        if (is_string($wp2ai_backup_id)) {
            delete_post_meta($wp2ai_product_id, '_wp2ai_pbk_' . $wp2ai_backup_id);
        }
    }
    delete_post_meta($wp2ai_product_id, '_wp2ai_pbk_index');
}

// The one-shot hooks can be scheduled when the plugin is removed — a walk in
// progress owns a step, a finished walk queues a scrape, a post saved under
// mod_php queues a post-processing flush, and a template change its report.
// None must be left
// behind: the callback disappears with the plugin, and the entry would sit in the
// cron option until it happened to run.
wp_clear_scheduled_hook('wp2ai_sync_walk_step');
wp_clear_scheduled_hook('wp2ai_scrape_seo_immediate');
wp_clear_scheduled_hook('wp2ai_flush_post_processing');
wp_clear_scheduled_hook('wp2ai_flush_template_changes');

// The polling event too, every occurrence of it: deactivation removes it, but
// a duplicate scheduled by two concurrent requests, or an event left by a
// version whose deactivation removed only the next one, would otherwise stay.
wp_unschedule_hook('wp2ai_poll_events');

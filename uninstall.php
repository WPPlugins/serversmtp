<?php
// Removes the plugin settings, the scheduled cleanup and the local send history when the plugin is deleted.
// Delivery logs kept by ServerSMTP are not affected.

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

global $wpdb;
delete_option('serversmtp_settings');
delete_option('serversmtp_woocommerce');
delete_option('serversmtp_abandoned_carts');
delete_option('serversmtp_forms');
wp_clear_scheduled_hook('serversmtp_prune_mail_log');
wp_clear_scheduled_hook('serversmtp_check_abandoned_carts');
// The plugin's own table, which has no WordPress API.
$wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix . 'serversmtp_mail_log')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange

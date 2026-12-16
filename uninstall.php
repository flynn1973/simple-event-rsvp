<?php
/**
 * Removes all plugin data when the plugin is deleted from Plugins → Installed Plugins.
 * Define SERV_KEEP_DATA as true in wp-config.php to keep attendees and settings.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( defined( 'SERV_KEEP_DATA' ) && SERV_KEEP_DATA ) {
	return;
}

global $wpdb;

$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}serv_attendees" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE '\\_serv\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
// Queued "Email attendees" jobs, pending registrations and rate-limit counters.
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'serv\\_mail\\_job\\_%' OR option_name LIKE '\\_transient\\_serv\\_%' OR option_name LIKE '\\_transient\\_timeout\\_serv\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
wp_unschedule_hook( 'serv_send_batch' );
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'serv_send_batch' );
}
delete_option( 'serv_db_version' );
delete_option( 'serv_email_templates' );
delete_option( 'serv_settings' );

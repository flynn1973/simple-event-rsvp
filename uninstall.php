<?php
/**
 * Removes all plugin data when the plugin is deleted from Plugins → Installed Plugins.
 * On multisite, every site's data is removed.
 * Define SERV_KEEP_DATA as true in wp-config.php to keep attendees and settings.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( defined( 'SERV_KEEP_DATA' ) && SERV_KEEP_DATA ) {
	return;
}

/** Remove the plugin's data from the current site. */
function serv_uninstall_site(): void {
	global $wpdb;

	// phpcs:disable WordPress.DB.DirectDatabaseQuery
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}serv_attendees" );
	$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE '\\_serv\\_%'" );
	// Queued "Email attendees" jobs, pending registrations, rate-limit counters and locks.
	$wpdb->query(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE 'serv\\_mail\\_job\\_%'"
		. " OR option_name LIKE '\\_transient\\_serv\\_%'"
		. " OR option_name LIKE '\\_transient\\_timeout\\_serv\\_%'"
		. " OR option_name LIKE '\\_serv\\_lock\\_%'"
	);
	// phpcs:enable

	wp_unschedule_hook( 'serv_send_batch' );
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( 'serv_send_batch' );
	}
	delete_option( 'serv_db_version' );
	delete_option( 'serv_email_templates' );
	delete_option( 'serv_settings' );
	delete_option( 'serv_notice_confirm' );
}

if ( is_multisite() ) {
	$serv_site_ids = get_sites(
		[
			'fields' => 'ids',
			'number' => 0,
		]
	);
	foreach ( $serv_site_ids as $serv_site_id ) {
		switch_to_blog( (int) $serv_site_id );
		serv_uninstall_site();
		restore_current_blog();
	}
} else {
	serv_uninstall_site();
}

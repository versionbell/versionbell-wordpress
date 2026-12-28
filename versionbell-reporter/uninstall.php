<?php
/**
 * Uninstall: removes everything the plugin stored. WordPress runs this file when the plugin is deleted from the
 * Plugins screen (or with `wp plugin uninstall`). It never runs for a must-use copy: readme.txt says how to remove one.
 *
 * The names below are the plugin's (VersionBell_Reporter::OPTION_*, ::HOOK_*, VersionBell_Reporter_Admin::*): the main
 * file is not loaded here.
 *
 * @package VersionBell_Reporter
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$versionbell_reporter_clean_site = static function () {
	wp_clear_scheduled_hook( 'versionbell_reporter_daily' );
	wp_clear_scheduled_hook( 'versionbell_reporter_send' );
	delete_option( 'versionbell_reporter_lock' );
};

// The schedules live on the main site of a network.
if ( is_multisite() && ! is_main_site() ) {
	switch_to_blog( get_main_site_id() );
	$versionbell_reporter_clean_site();
	restore_current_blog();
}
$versionbell_reporter_clean_site();

delete_site_option( 'versionbell_reporter_settings' );
delete_site_option( 'versionbell_reporter_state' );
delete_metadata( 'user', 0, 'versionbell_reporter_dismissed', '', true );

// The messages and the requests to connect of all users: deactivating removes them too, a later visit may leave new ones.
global $wpdb;
$versionbell_reporter_like = $wpdb->esc_like( '_site_transient_versionbell_reporter_' ) . '%';
// phpcs:disable WordPress.DB.DirectDatabaseQuery
if ( is_multisite() ) {
	$versionbell_reporter_rows = $wpdb->get_col( $wpdb->prepare( "SELECT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $versionbell_reporter_like ) );
} else {
	$versionbell_reporter_rows = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $versionbell_reporter_like ) );
}
// phpcs:enable
foreach ( $versionbell_reporter_rows as $versionbell_reporter_row ) {
	delete_site_transient( substr( $versionbell_reporter_row, strlen( '_site_transient_' ) ) );
}

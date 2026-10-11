<?php
/**
 * Uninstall cleanup for TimeGuard - Freelancer Time Log Pro.
 *
 * Options and transient timer state are removed. The entries table is
 * deliberately left in place so that uninstalling never destroys billing
 * history; drop wp_frtlp_time_entries (and wp_frtlp_planning for the
 * calendar) by hand if you really want them gone.
 *
 * @package freelancer-time-log-pro
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

// Options.
delete_option( 'frtlp_tlog_projects' );
delete_option( 'frtlp_tlog_settings_opts' );
delete_option( 'frtlp_tlog_db_version' );
delete_option( 'awd_ttt_projects' );
delete_option( 'awd_ttt_db_version' );

// Multisite: the same options on every site.
if ( is_multisite() ) {
	delete_site_option( 'frtlp_tlog_db_version' );
}

// Running-timer state for every user, current and legacy key.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
$wpdb->delete( $wpdb->usermeta, array( 'meta_key' => 'frtlp_tlog_running' ), array( '%s' ) );
$wpdb->delete( $wpdb->usermeta, array( 'meta_key' => 'awd_ttt_running' ), array( '%s' ) );
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

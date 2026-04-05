<?php
/**
 * Uninstall cleanup for Freelancer Time Log Pro.
 *
 * @package freelancer-time-log-pro
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

global $wpdb;

// Delete options.
delete_option( 'frtlp_tlog_projects' );
delete_option( 'awd_ttt_projects' );
delete_option( 'frtlp_tlog_db_version' );
delete_option( 'awd_ttt_db_version' );

/*
 * Direct DB operations are acceptable during uninstall.
 * We intentionally do not cache here, and identifiers cannot be prepared placeholders.
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

// Remove running state usermeta for all users.
$wpdb->delete(
    $wpdb->usermeta,
    [ 'meta_key' => 'frtlp_tlog_running' ],
    [ '%s' ]
);

// Drop custom table.
// Build a safe table identifier (only letters, numbers and underscores).
$raw_table = $wpdb->prefix . 'frtlp_time_entries';
$table     = preg_replace( '/[^A-Za-z0-9_]/', '', $raw_table );

// Escape identifier for safety (best-effort) and silence Plugin Check warning.
$table = esc_sql( $table );

// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter
// NOTE: we no longer drop entries table on uninstall to prevent accidental data loss.
// $wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );

// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

<?php
/**
 * Fired when the plugin is uninstalled.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

// Drop custom tables.
$tables = array(
    $wpdb->prefix . 'makeitso_snapshots',
    $wpdb->prefix . 'makeitso_tasks',
    $wpdb->prefix . 'makeitso_messages',
    $wpdb->prefix . 'makeitso_sessions',
);

foreach ( $tables as $table ) {
    $wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}

// Clean up options.
delete_option( 'makeitso_db_version' );

// Remove capability from administrator role.
$role = get_role( 'administrator' );
if ( $role ) {
    $role->remove_cap( 'manage_makeitso' );
}

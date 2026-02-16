<?php

defined( 'ABSPATH' ) || exit;

class MakeItSo_Activator {

    /**
     * Run on plugin activation.
     */
    public static function activate() {
        self::check_requirements();
        self::create_tables();
        self::add_capabilities();
        update_option( 'makeitso_db_version', MAKEITSO_DB_VERSION );
    }

    /**
     * Run on plugin deactivation.
     */
    public static function deactivate() {
        self::remove_capabilities();
        MakeItSo_Recovery::uninstall();
    }

    /**
     * Verify minimum requirements.
     */
    private static function check_requirements() {
        if ( version_compare( PHP_VERSION, '7.4', '<' ) ) {
            deactivate_plugins( plugin_basename( MAKEITSO_PLUGIN_FILE ) );
            wp_die(
                esc_html__( 'MakeItSo requires PHP 7.4 or higher.', 'makeitso' ),
                'Plugin Activation Error',
                array( 'back_link' => true )
            );
        }

        global $wp_version;
        if ( version_compare( $wp_version, '6.4', '<' ) ) {
            deactivate_plugins( plugin_basename( MAKEITSO_PLUGIN_FILE ) );
            wp_die(
                esc_html__( 'MakeItSo requires WordPress 6.4 or higher.', 'makeitso' ),
                'Plugin Activation Error',
                array( 'back_link' => true )
            );
        }
    }

    /**
     * Create the four custom database tables.
     */
    private static function create_tables() {
        global $wpdb;

        $charset_collate = $wpdb->get_charset_collate();

        $sql = array();

        // Sessions table.
        $sql[] = "CREATE TABLE {$wpdb->prefix}makeitso_sessions (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            user_id bigint(20) unsigned NOT NULL,
            title varchar(255) NOT NULL DEFAULT '',
            status varchar(20) NOT NULL DEFAULT 'active',
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY idx_user_id (user_id),
            KEY idx_status (status)
        ) $charset_collate;";

        // Messages table.
        $sql[] = "CREATE TABLE {$wpdb->prefix}makeitso_messages (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            session_id bigint(20) unsigned NOT NULL,
            role varchar(20) NOT NULL DEFAULT 'user',
            content longtext,
            tool_calls longtext,
            tool_results longtext,
            token_count int unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY idx_session_id (session_id),
            KEY idx_role (role)
        ) $charset_collate;";

        // Tasks table.
        $sql[] = "CREATE TABLE {$wpdb->prefix}makeitso_tasks (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            session_id bigint(20) unsigned NOT NULL,
            parent_task_id bigint(20) unsigned DEFAULT NULL,
            sequence_order int unsigned NOT NULL DEFAULT 0,
            status varchar(20) NOT NULL DEFAULT 'pending',
            description text NOT NULL,
            estimated_seconds int unsigned NOT NULL DEFAULT 30,
            depends_on text,
            tool_calls_log longtext,
            result longtext,
            error text,
            retry_count tinyint unsigned NOT NULL DEFAULT 0,
            state_snapshot longtext,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            started_at datetime DEFAULT NULL,
            completed_at datetime DEFAULT NULL,
            PRIMARY KEY  (id),
            KEY idx_session_id (session_id),
            KEY idx_parent_task_id (parent_task_id),
            KEY idx_status (status),
            KEY idx_session_status (session_id, status)
        ) $charset_collate;";

        // Snapshots table.
        $sql[] = "CREATE TABLE {$wpdb->prefix}makeitso_snapshots (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            task_id bigint(20) unsigned NOT NULL,
            snapshot_type varchar(20) NOT NULL,
            reference varchar(500) NOT NULL,
            original_value longtext,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY idx_task_id (task_id),
            KEY idx_snapshot_type (snapshot_type)
        ) $charset_collate;";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( $sql );
    }

    /**
     * Add the manage_makeitso capability to administrators.
     */
    private static function add_capabilities() {
        $role = get_role( 'administrator' );
        if ( $role ) {
            $role->add_cap( 'manage_makeitso' );
        }
    }

    /**
     * Remove the manage_makeitso capability from administrators.
     */
    private static function remove_capabilities() {
        $role = get_role( 'administrator' );
        if ( $role ) {
            $role->remove_cap( 'manage_makeitso' );
        }
    }
}

<?php
/**
 * MakeItSo Recovery — mu-plugin installer and recovery token management.
 *
 * Installs a must-use plugin that provides two safety nets:
 * 1. Auto-deactivates agent-created plugins that cause fatal errors.
 * 2. Provides a secret recovery URL to rollback the last task when admin is inaccessible.
 */

defined( 'ABSPATH' ) || exit;

class MakeItSo_Recovery {

    const MU_PLUGIN_FILE = 'makeitso-recovery.php';
    const TOKEN_OPTION   = 'makeitso_recovery_token';

    /**
     * Ensure the mu-plugin is installed and the recovery token exists.
     */
    public static function install() {
        self::ensure_recovery_token();
        self::install_mu_plugin();
    }

    /**
     * Remove the mu-plugin on deactivation.
     */
    public static function uninstall() {
        $mu_path = WPMU_PLUGIN_DIR . '/' . self::MU_PLUGIN_FILE;
        if ( file_exists( $mu_path ) ) {
            wp_delete_file( $mu_path );
        }
        delete_option( self::TOKEN_OPTION );
    }

    /**
     * Generate a recovery token if one doesn't exist.
     */
    private static function ensure_recovery_token() {
        if ( ! get_option( self::TOKEN_OPTION ) ) {
            update_option( self::TOKEN_OPTION, wp_generate_password( 32, false ), false );
        }
    }

    /**
     * Get the recovery URL for display in the admin.
     */
    public static function get_recovery_url(): string {
        $token = get_option( self::TOKEN_OPTION );
        return add_query_arg( 'makeitso_recover', $token, site_url( '/' ) );
    }

    /**
     * Install the must-use plugin.
     */
    private static function install_mu_plugin() {
        if ( ! is_dir( WPMU_PLUGIN_DIR ) ) {
            wp_mkdir_p( WPMU_PLUGIN_DIR );
        }

        $mu_path = WPMU_PLUGIN_DIR . '/' . self::MU_PLUGIN_FILE;

        // Only write if missing or outdated.
        $current_version = '1.0.1';
        if ( file_exists( $mu_path ) && strpos( file_get_contents( $mu_path ), $current_version ) !== false ) { // phpcs:ignore
            return;
        }

        $code = self::get_mu_plugin_code( $current_version );
        file_put_contents( $mu_path, $code, LOCK_EX ); // phpcs:ignore
    }

    /**
     * Generate the mu-plugin PHP code.
     */
    private static function get_mu_plugin_code( string $version ): string {
        return <<<'PHP'
<?php
/**
 * Plugin Name: MakeItSo Recovery
 * Description: Safety net for the MakeItSo AI agent. Auto-deactivates agent-created plugins that cause fatal errors and provides a recovery URL.
 * Version: %%VERSION%%
 */

defined( 'ABSPATH' ) || exit;

/**
 * 1. RECOVERY URL — rollback last task when admin is broken.
 *    Usage: https://yoursite.com/?makeitso_recover=YOUR_TOKEN
 */
if ( isset( $_GET['makeitso_recover'] ) ) { // phpcs:ignore
    $token = get_option( 'makeitso_recovery_token' );
    if ( $token && $_GET['makeitso_recover'] === $token ) { // phpcs:ignore
        makeitso_emergency_recover();
        // Redirect to admin after recovery.
        wp_safe_redirect( admin_url( '?makeitso_recovered=1' ) );
        exit;
    }
}

/**
 * 2. AUTO-DEACTIVATE — catch fatal errors from agent-created plugins.
 */
register_shutdown_function( 'makeitso_fatal_error_handler' );

function makeitso_fatal_error_handler() {
    $error = error_get_last();
    if ( ! $error || ! in_array( $error['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR ), true ) ) {
        return;
    }

    $file = $error['file'];

    // Check if the fatal error is in a plugin directory.
    $plugins_dir = WP_PLUGIN_DIR . '/';
    if ( strpos( $file, $plugins_dir ) !== 0 ) {
        return;
    }

    // Extract plugin slug from the file path.
    $relative = substr( $file, strlen( $plugins_dir ) );
    $parts    = explode( '/', $relative );
    $slug     = $parts[0];

    // Don't deactivate MakeItSo itself.
    if ( $slug === 'makeitso' ) {
        return;
    }

    // Check if this plugin was created by MakeItSo (has snapshots).
    if ( ! makeitso_is_agent_plugin( $slug ) ) {
        return;
    }

    // Deactivate the offending plugin directly in the database.
    $active_plugins = get_option( 'active_plugins', array() );
    $updated        = array();
    $deactivated    = false;

    foreach ( $active_plugins as $plugin_file ) {
        if ( strpos( $plugin_file, $slug . '/' ) === 0 || $plugin_file === $slug . '.php' ) {
            $deactivated = true;
            continue;
        }
        $updated[] = $plugin_file;
    }

    if ( $deactivated ) {
        update_option( 'active_plugins', $updated );
        // Log it.
        error_log( sprintf(
            '[MakeItSo Recovery] Auto-deactivated agent plugin "%s" due to fatal error: %s in %s on line %d',
            $slug,
            $error['message'],
            $error['file'],
            $error['line']
        ) );
    }
}

/**
 * Check if a plugin was created by MakeItSo by looking at snapshots.
 */
function makeitso_is_agent_plugin( string $slug ): bool {
    global $wpdb;

    $table = $wpdb->prefix . 'makeitso_snapshots';

    // Check if the table exists first.
    if ( $wpdb->get_var( "SHOW TABLES LIKE '{$table}'" ) !== $table ) { // phpcs:ignore
        return false;
    }

    $plugin_dir = WP_PLUGIN_DIR . '/' . $slug . '/';

    $count = $wpdb->get_var( $wpdb->prepare(
        "SELECT COUNT(*) FROM {$table} WHERE snapshot_type = 'file' AND reference LIKE %s",
        $wpdb->esc_like( $plugin_dir ) . '%'
    ) );

    return (int) $count > 0;
}

/**
 * Emergency recovery: deactivate all agent-created plugins and rollback the latest task.
 */
function makeitso_emergency_recover() {
    global $wpdb;

    $table = $wpdb->prefix . 'makeitso_snapshots';

    // Check if our tables exist.
    if ( $wpdb->get_var( "SHOW TABLES LIKE '{$table}'" ) !== $table ) { // phpcs:ignore
        return;
    }

    // Find all plugin slugs created by the agent.
    $plugin_dir  = WP_PLUGIN_DIR . '/';
    $agent_files = $wpdb->get_col( $wpdb->prepare(
        "SELECT DISTINCT reference FROM {$table} WHERE snapshot_type = 'file' AND reference LIKE %s",
        $wpdb->esc_like( $plugin_dir ) . '%'
    ) );

    $agent_slugs = array();
    foreach ( $agent_files as $path ) {
        $relative = substr( $path, strlen( $plugin_dir ) );
        $parts    = explode( '/', $relative );
        if ( ! empty( $parts[0] ) && $parts[0] !== 'makeitso' ) {
            $agent_slugs[ $parts[0] ] = true;
        }
    }

    // Deactivate all agent-created plugins.
    if ( ! empty( $agent_slugs ) ) {
        $active_plugins = get_option( 'active_plugins', array() );
        $updated        = array();

        foreach ( $active_plugins as $plugin_file ) {
            $file_slug = explode( '/', $plugin_file )[0];
            if ( isset( $agent_slugs[ $file_slug ] ) ) {
                continue;
            }
            $updated[] = $plugin_file;
        }

        update_option( 'active_plugins', $updated );
    }

    // Rollback the most recent task's file changes.
    $tasks_table = $wpdb->prefix . 'makeitso_tasks';
    if ( $wpdb->get_var( "SHOW TABLES LIKE '{$tasks_table}'" ) !== $tasks_table ) { // phpcs:ignore
        return;
    }

    $last_task_id = $wpdb->get_var(
        "SELECT id FROM {$tasks_table} WHERE status IN ('completed', 'running', 'failed') ORDER BY id DESC LIMIT 1"
    );

    if ( ! $last_task_id ) {
        return;
    }

    // Rollback snapshots in reverse order.
    $snapshots = $wpdb->get_results( $wpdb->prepare(
        "SELECT * FROM {$table} WHERE task_id = %d ORDER BY id DESC",
        $last_task_id
    ), ARRAY_A );

    foreach ( $snapshots as $snap ) {
        if ( 'file' === $snap['snapshot_type'] ) {
            $path = $snap['reference'];
            if ( null === $snap['original_value'] ) {
                // File didn't exist before — delete it.
                if ( file_exists( $path ) ) {
                    @unlink( $path );
                }
                // Try removing empty parent dir.
                $dir = dirname( $path );
                if ( is_dir( $dir ) && count( glob( $dir . '/*' ) ) === 0 ) {
                    @rmdir( $dir );
                }
            } else {
                // Restore original content.
                $dir = dirname( $path );
                if ( ! is_dir( $dir ) ) {
                    wp_mkdir_p( $dir );
                }
                file_put_contents( $path, base64_decode( $snap['original_value'] ), LOCK_EX ); // phpcs:ignore
            }
        } elseif ( 'option' === $snap['snapshot_type'] ) {
            $option_name = $snap['reference'];
            $original    = maybe_unserialize( $snap['original_value'] );
            if ( false === $original ) {
                delete_option( $option_name );
            } else {
                update_option( $option_name, $original );
            }
        }
    }

    // Mark task as rolled back.
    $wpdb->update(
        $tasks_table,
        array( 'status' => 'cancelled', 'error' => 'Emergency recovery rollback' ),
        array( 'id' => $last_task_id )
    );

    error_log( '[MakeItSo Recovery] Emergency recovery executed. Rolled back task #' . $last_task_id );
}
PHP;
        // Replace version placeholder.
        return str_replace( '%%VERSION%%', $version, $code );
    }
}

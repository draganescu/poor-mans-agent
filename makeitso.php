<?php
/**
 * Plugin Name: MakeItSo
 * Plugin URI: https://github.com/andraganescu/makeitso
 * Description: AI agent for WordPress administration. Chat with an LLM that can modify your site — files, database, themes, plugins, content, and settings.
 * Version: 1.0.0
 * Requires PHP: 7.4
 * Requires at least: 6.4
 * Author: Andrei Draganescu
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: makeitso
 */

defined( 'ABSPATH' ) || exit;

define( 'MAKEITSO_VERSION', '1.0.0' );
define( 'MAKEITSO_DB_VERSION', '1.0.0' );
define( 'MAKEITSO_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'MAKEITSO_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'MAKEITSO_PLUGIN_FILE', __FILE__ );

// Composer autoloader.
if ( file_exists( MAKEITSO_PLUGIN_DIR . 'vendor/autoload.php' ) ) {
    require_once MAKEITSO_PLUGIN_DIR . 'vendor/autoload.php';
}

// -------------------------------------------------------------------
// Early fatal-error safety net.
// This runs during plugin loading (before plugins_loaded) so it can
// catch fatal errors from agent-created plugins that load after
// MakeItSo alphabetically. If the fatal comes from a plugin whose
// files are tracked in the makeitso_snapshots table, we deactivate it
// directly in the DB so the site recovers on the next request.
// -------------------------------------------------------------------
register_shutdown_function( function () {
    $error = error_get_last();
    if ( ! $error || ! in_array( $error['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR ), true ) ) {
        return;
    }

    $file        = $error['file'];
    $plugins_dir = WP_PLUGIN_DIR . '/';

    // Only handle errors inside the plugins directory.
    if ( strpos( $file, $plugins_dir ) !== 0 ) {
        return;
    }

    $relative = substr( $file, strlen( $plugins_dir ) );
    $parts    = explode( '/', $relative );
    $slug     = $parts[0];

    // Never deactivate MakeItSo itself.
    if ( 'makeitso' === $slug ) {
        return;
    }

    // Check if this plugin was created by the agent (has snapshot records).
    global $wpdb;
    $table = $wpdb->prefix . 'makeitso_snapshots';

    // If our table doesn't exist yet, we can't check — bail.
    if ( $wpdb->get_var( "SHOW TABLES LIKE '{$table}'" ) !== $table ) { // phpcs:ignore
        return;
    }

    $plugin_dir_path = $plugins_dir . $slug . '/';
    $count = $wpdb->get_var( $wpdb->prepare(
        "SELECT COUNT(*) FROM {$table} WHERE snapshot_type = 'file' AND reference LIKE %s",
        $wpdb->esc_like( $plugin_dir_path ) . '%'
    ) );

    if ( (int) $count === 0 ) {
        return;
    }

    // Deactivate the offending agent-created plugin.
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
        error_log( sprintf(
            '[MakeItSo] Auto-deactivated agent plugin "%s" due to fatal error: %s in %s on line %d',
            $slug,
            $error['message'],
            $error['file'],
            $error['line']
        ) );
    }
} );

// Activation / deactivation.
register_activation_hook( __FILE__, array( 'MakeItSo_Activator', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'MakeItSo_Activator', 'deactivate' ) );

// Load the activator early so hooks work.
require_once MAKEITSO_PLUGIN_DIR . 'includes/class-activator.php';

// Initialize the WP AI Client on the init hook — this registers the
// Settings > AI Credentials page where users enter their LLM API keys.
add_action( 'init', function () {
    if ( class_exists( 'WordPress\AI_Client\AI_Client' ) ) {
        WordPress\AI_Client\AI_Client::init();
    }
} );

// Bootstrap the plugin after all plugins are loaded.
add_action( 'plugins_loaded', function () {
    require_once MAKEITSO_PLUGIN_DIR . 'includes/class-makeitso.php';
    MakeItSo::instance()->init();
} );

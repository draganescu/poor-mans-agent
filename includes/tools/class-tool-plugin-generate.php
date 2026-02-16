<?php

defined( 'ABSPATH' ) || exit;

class MakeItSo_Tool_Plugin_Generate implements MakeItSo_Tool_Interface {

    /** @var MakeItSo_Snapshot_Manager */
    private $snapshot_manager;

    public function __construct( MakeItSo_Snapshot_Manager $snapshot_manager ) {
        $this->snapshot_manager = $snapshot_manager;
    }

    public function get_name(): string {
        return 'plugin_generate';
    }

    public function get_description(): string {
        return 'Generate a new WordPress plugin, install plugins from WordPress.org, list plugins, and activate/deactivate them.';
    }

    public function get_parameters_schema(): array {
        return array(
            'type'       => 'object',
            'properties' => array(
                'action' => array(
                    'type'        => 'string',
                    'enum'        => array( 'create', 'install', 'search', 'list', 'activate', 'deactivate' ),
                    'description' => 'The action to perform. Use "install" to install from WordPress.org, "create" to generate a custom plugin from scratch, "search" to find plugins on WordPress.org.',
                ),
                'slug'   => array(
                    'type'        => 'string',
                    'description' => 'Plugin directory name (lowercase, hyphens only). Required for create/activate/deactivate.',
                ),
                'name'   => array(
                    'type'        => 'string',
                    'description' => 'Plugin display name (for create).',
                ),
                'description' => array(
                    'type'        => 'string',
                    'description' => 'Plugin description (for create).',
                ),
                'search' => array(
                    'type'        => 'string',
                    'description' => 'Search term for searching WordPress.org plugins (for search action).',
                ),
                'files'  => array(
                    'type'  => 'array',
                    'items' => array(
                        'type'       => 'object',
                        'properties' => array(
                            'path'    => array(
                                'type'        => 'string',
                                'description' => 'File path relative to the plugin directory.',
                            ),
                            'content' => array(
                                'type'        => 'string',
                                'description' => 'File contents.',
                            ),
                        ),
                        'required' => array( 'path', 'content' ),
                    ),
                    'description' => 'Array of files to create. Paths are relative to the plugin directory.',
                ),
            ),
            'required'   => array( 'action' ),
        );
    }

    public function execute( array $args ) {
        $action  = $args['action'] ?? '';
        $slug    = $args['slug'] ?? '';
        $task_id = (int) ( $args['_task_id'] ?? 0 );

        switch ( $action ) {
            case 'create':
                return $this->create_plugin( $slug, $args, $task_id );
            case 'install':
                return $this->install_plugin( $slug, $task_id );
            case 'search':
                return $this->search_plugins( $args['search'] ?? $args['slug'] ?? '' );
            case 'list':
                return $this->list_plugins();
            case 'activate':
                return $this->activate_plugin( $slug, $task_id );
            case 'deactivate':
                return $this->deactivate_plugin( $slug, $task_id );
            default:
                return array( 'error' => "Unknown action: {$action}" );
        }
    }

    public function is_available(): bool {
        return true;
    }

    private function create_plugin( string $slug, array $args, int $task_id ): array {
        if ( empty( $slug ) ) {
            return array( 'error' => 'Plugin slug is required.' );
        }

        // Sanitize slug.
        $slug = sanitize_file_name( $slug );
        $slug = preg_replace( '/[^a-z0-9\-]/', '', strtolower( $slug ) );

        if ( empty( $slug ) ) {
            return array( 'error' => 'Invalid plugin slug.' );
        }

        $plugin_dir = WP_PLUGIN_DIR . '/' . $slug;

        if ( is_dir( $plugin_dir ) ) {
            return array( 'error' => "Plugin directory already exists: {$slug}" );
        }

        $files = $args['files'] ?? array();

        if ( empty( $files ) ) {
            return array( 'error' => 'At least one file is required.' );
        }

        // Create plugin directory.
        if ( ! wp_mkdir_p( $plugin_dir ) ) {
            return array( 'error' => "Could not create plugin directory: {$plugin_dir}" );
        }

        $created_files = array();

        foreach ( $files as $file ) {
            $file_path = $plugin_dir . '/' . ltrim( $file['path'], '/' );
            $file_dir  = dirname( $file_path );

            // Prevent directory traversal.
            $real_dir = realpath( $file_dir ) ?: $file_dir;
            if ( strpos( $real_dir, realpath( WP_PLUGIN_DIR ) ?: WP_PLUGIN_DIR ) !== 0 ) {
                continue;
            }

            if ( ! is_dir( $file_dir ) ) {
                wp_mkdir_p( $file_dir );
            }

            // Snapshot (file doesn't exist yet, so original_value = null).
            if ( $task_id > 0 ) {
                $this->snapshot_manager->snapshot_file( $task_id, $file_path );
            }

            file_put_contents( $file_path, $file['content'], LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
            $created_files[] = $file['path'];
        }

        return array(
            'success'       => true,
            'slug'          => $slug,
            'path'          => $plugin_dir,
            'created_files' => $created_files,
        );
    }

    private function list_plugins(): array {
        if ( ! function_exists( 'get_plugins' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $all_plugins    = get_plugins();
        $active_plugins = get_option( 'active_plugins', array() );
        $list           = array();

        foreach ( $all_plugins as $file => $data ) {
            $list[] = array(
                'file'        => $file,
                'name'        => $data['Name'],
                'version'     => $data['Version'],
                'description' => $data['Description'],
                'active'      => in_array( $file, $active_plugins, true ),
            );
        }

        return array( 'plugins' => $list );
    }

    private function activate_plugin( string $slug, int $task_id = 0 ): array {
        if ( empty( $slug ) ) {
            return array( 'error' => 'Plugin slug is required.' );
        }

        if ( ! function_exists( 'get_plugins' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        // Find the plugin file.
        $plugin_file = $this->find_plugin_file( $slug );
        if ( ! $plugin_file ) {
            return array( 'error' => "Plugin not found: {$slug}" );
        }

        // Snapshot the active_plugins option before changing it.
        if ( $task_id > 0 ) {
            $this->snapshot_manager->snapshot_option( $task_id, 'active_plugins' );
        }

        $result = activate_plugin( $plugin_file );

        if ( is_wp_error( $result ) ) {
            return array( 'error' => $result->get_error_message() );
        }

        return array(
            'success' => true,
            'plugin'  => $plugin_file,
            'active'  => true,
        );
    }

    private function deactivate_plugin( string $slug, int $task_id = 0 ): array {
        if ( empty( $slug ) ) {
            return array( 'error' => 'Plugin slug is required.' );
        }

        if ( ! function_exists( 'get_plugins' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $plugin_file = $this->find_plugin_file( $slug );
        if ( ! $plugin_file ) {
            return array( 'error' => "Plugin not found: {$slug}" );
        }

        // Snapshot the active_plugins option before changing it.
        if ( $task_id > 0 ) {
            $this->snapshot_manager->snapshot_option( $task_id, 'active_plugins' );
        }

        deactivate_plugins( $plugin_file );

        return array(
            'success' => true,
            'plugin'  => $plugin_file,
            'active'  => false,
        );
    }

    private function install_plugin( string $slug, int $task_id = 0 ): array {
        if ( empty( $slug ) ) {
            return array( 'error' => 'Plugin slug is required.' );
        }

        if ( ! function_exists( 'get_plugins' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        // Check if already installed.
        $existing = $this->find_plugin_file( $slug );
        if ( $existing ) {
            $all = get_plugins();
            return array(
                'success' => true,
                'slug'    => $slug,
                'name'    => $all[ $existing ]['Name'] ?? $slug,
                'message' => 'Plugin is already installed.',
            );
        }

        // Load required files for plugin installation.
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
        require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

        // Get plugin info from WordPress.org API.
        $api = plugins_api( 'plugin_information', array(
            'slug'   => $slug,
            'fields' => array( 'sections' => false ),
        ) );

        if ( is_wp_error( $api ) ) {
            return array( 'error' => 'Plugin not found on WordPress.org: ' . $api->get_error_message() );
        }

        // Snapshot the plugin directory entry.
        if ( $task_id > 0 ) {
            $plugin_dir = WP_PLUGIN_DIR . '/' . $slug;
            $this->snapshot_manager->snapshot_file( $task_id, $plugin_dir . '/' . $slug . '.php' );
        }

        // Use the WordPress upgrader with a quiet skin.
        $skin     = new \WP_Ajax_Upgrader_Skin();
        $upgrader = new \Plugin_Upgrader( $skin );
        $result   = $upgrader->install( $api->download_link );

        if ( is_wp_error( $result ) ) {
            return array( 'error' => 'Installation failed: ' . $result->get_error_message() );
        }

        if ( ! $result ) {
            $errors = $skin->get_errors();
            if ( is_wp_error( $errors ) && $errors->has_errors() ) {
                return array( 'error' => 'Installation failed: ' . $errors->get_error_message() );
            }
            return array( 'error' => 'Installation failed for an unknown reason.' );
        }

        return array(
            'success' => true,
            'slug'    => $slug,
            'name'    => $api->name ?? $slug,
            'version' => $api->version ?? 'unknown',
            'message' => 'Plugin installed successfully. Use the "activate" action to activate it.',
        );
    }

    private function search_plugins( string $search ): array {
        if ( empty( $search ) ) {
            return array( 'error' => 'search parameter is required.' );
        }

        require_once ABSPATH . 'wp-admin/includes/plugin-install.php';

        $api = plugins_api( 'query_plugins', array(
            'search'   => $search,
            'per_page' => 10,
            'fields'   => array(
                'short_description' => true,
                'sections'          => false,
                'rating'            => true,
                'downloaded'        => true,
                'active_installs'   => true,
            ),
        ) );

        if ( is_wp_error( $api ) ) {
            return array( 'error' => 'Search failed: ' . $api->get_error_message() );
        }

        $results = array();
        if ( ! empty( $api->plugins ) ) {
            foreach ( $api->plugins as $plugin ) {
                $results[] = array(
                    'name'            => $plugin->name,
                    'slug'            => $plugin->slug,
                    'version'         => $plugin->version,
                    'author'          => wp_strip_all_tags( $plugin->author ),
                    'description'     => wp_trim_words( wp_strip_all_tags( $plugin->short_description ), 30 ),
                    'rating'          => $plugin->rating,
                    'active_installs' => $plugin->active_installs,
                );
            }
        }

        return array(
            'search'  => $search,
            'count'   => count( $results ),
            'plugins' => $results,
        );
    }

    /**
     * Find the main plugin file for a given slug.
     */
    private function find_plugin_file( string $slug ): ?string {
        $all_plugins = get_plugins();

        foreach ( $all_plugins as $file => $data ) {
            if ( strpos( $file, $slug . '/' ) === 0 || $file === $slug . '.php' ) {
                return $file;
            }
        }

        return null;
    }
}

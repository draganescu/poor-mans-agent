<?php

defined( 'ABSPATH' ) || exit;

class MakeItSo_Tool_Theme implements MakeItSo_Tool_Interface {

    /** @var MakeItSo_Snapshot_Manager */
    private $snapshot_manager;

    public function __construct( MakeItSo_Snapshot_Manager $snapshot_manager ) {
        $this->snapshot_manager = $snapshot_manager;
    }

    public function get_name(): string {
        return 'theme';
    }

    public function get_description(): string {
        return 'Get information about installed themes, list template files, switch the active theme, or install a theme from the WordPress.org repository.';
    }

    public function get_parameters_schema(): array {
        return array(
            'type'       => 'object',
            'properties' => array(
                'action'     => array(
                    'type'        => 'string',
                    'enum'        => array( 'get_active', 'list', 'get_info', 'switch', 'list_files', 'install', 'search' ),
                    'description' => 'The action to perform.',
                ),
                'theme_slug' => array(
                    'type'        => 'string',
                    'description' => 'Theme directory name (for get_info, switch, list_files, install).',
                ),
                'search'     => array(
                    'type'        => 'string',
                    'description' => 'Search term for searching WordPress.org themes (for search action).',
                ),
            ),
            'required'   => array( 'action' ),
        );
    }

    public function execute( array $args ) {
        $action  = $args['action'] ?? '';
        $slug    = $args['theme_slug'] ?? '';
        $task_id = (int) ( $args['_task_id'] ?? 0 );

        switch ( $action ) {
            case 'get_active':
                return $this->get_active_theme();

            case 'list':
                return $this->list_themes();

            case 'get_info':
                return $this->get_theme_info( $slug );

            case 'switch':
                return $this->switch_theme( $slug, $task_id );

            case 'list_files':
                return $this->list_theme_files( $slug );

            case 'install':
                return $this->install_theme( $slug, $task_id );

            case 'search':
                return $this->search_themes( $args['search'] ?? '' );

            default:
                return array( 'error' => "Unknown action: {$action}" );
        }
    }

    public function is_available(): bool {
        return true;
    }

    private function get_active_theme(): array {
        $theme = wp_get_theme();
        return array(
            'name'       => $theme->get( 'Name' ),
            'slug'       => $theme->get_stylesheet(),
            'version'    => $theme->get( 'Version' ),
            'author'     => $theme->get( 'Author' ),
            'template'   => $theme->get_template(),
            'is_child'   => $theme->parent() ? true : false,
            'parent'     => $theme->parent() ? $theme->parent()->get_stylesheet() : null,
            'theme_root' => $theme->get_theme_root(),
        );
    }

    private function list_themes(): array {
        $themes = wp_get_themes();
        $list   = array();

        foreach ( $themes as $slug => $theme ) {
            $list[] = array(
                'name'    => $theme->get( 'Name' ),
                'slug'    => $slug,
                'version' => $theme->get( 'Version' ),
                'active'  => ( $slug === get_stylesheet() ),
            );
        }

        return array( 'themes' => $list );
    }

    private function get_theme_info( string $slug ): array {
        if ( empty( $slug ) ) {
            return array( 'error' => 'theme_slug is required.' );
        }

        $theme = wp_get_theme( $slug );
        if ( ! $theme->exists() ) {
            return array( 'error' => "Theme not found: {$slug}" );
        }

        return array(
            'name'        => $theme->get( 'Name' ),
            'slug'        => $slug,
            'version'     => $theme->get( 'Version' ),
            'author'      => $theme->get( 'Author' ),
            'description' => $theme->get( 'Description' ),
            'template'    => $theme->get_template(),
            'tags'        => $theme->get( 'Tags' ),
            'theme_root'  => $theme->get_theme_root(),
        );
    }

    private function switch_theme( string $slug, int $task_id = 0 ): array {
        if ( empty( $slug ) ) {
            return array( 'error' => 'theme_slug is required.' );
        }

        $theme = wp_get_theme( $slug );
        if ( ! $theme->exists() ) {
            return array( 'error' => "Theme not found: {$slug}" );
        }

        // Snapshot the current theme options before switching.
        if ( $task_id > 0 ) {
            $this->snapshot_manager->snapshot_option( $task_id, 'stylesheet' );
            $this->snapshot_manager->snapshot_option( $task_id, 'template' );
            $this->snapshot_manager->snapshot_option( $task_id, 'current_theme' );
        }

        switch_theme( $slug );

        return array(
            'success' => true,
            'active'  => $slug,
            'name'    => $theme->get( 'Name' ),
        );
    }

    private function list_theme_files( string $slug ): array {
        if ( empty( $slug ) ) {
            $slug = get_stylesheet();
        }

        $theme = wp_get_theme( $slug );
        if ( ! $theme->exists() ) {
            return array( 'error' => "Theme not found: {$slug}" );
        }

        $theme_dir = $theme->get_stylesheet_directory();
        $files     = $this->scan_directory( $theme_dir, $theme_dir );

        return array(
            'theme' => $slug,
            'root'  => $theme_dir,
            'files' => $files,
        );
    }

    private function install_theme( string $slug, int $task_id = 0 ): array {
        if ( empty( $slug ) ) {
            return array( 'error' => 'theme_slug is required.' );
        }

        // Check if already installed.
        $existing = wp_get_theme( $slug );
        if ( $existing->exists() ) {
            return array(
                'success' => true,
                'slug'    => $slug,
                'name'    => $existing->get( 'Name' ),
                'message' => 'Theme is already installed.',
            );
        }

        // Load required files for theme installation.
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/theme.php';
        require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

        // Get theme info from WordPress.org API.
        $api = themes_api( 'theme_information', array(
            'slug'   => $slug,
            'fields' => array( 'sections' => false ),
        ) );

        if ( is_wp_error( $api ) ) {
            return array( 'error' => 'Theme not found on WordPress.org: ' . $api->get_error_message() );
        }

        // Snapshot the themes directory entry if it will be created.
        $theme_dir = get_theme_root() . '/' . $slug;
        if ( $task_id > 0 ) {
            // Snapshot as a directory marker — original_value = null means "didn't exist".
            $this->snapshot_manager->snapshot_file( $task_id, $theme_dir . '/style.css' );
        }

        // Use the WordPress upgrader with a quiet skin (no HTML output).
        $skin     = new \WP_Ajax_Upgrader_Skin();
        $upgrader = new \Theme_Upgrader( $skin );
        $result   = $upgrader->install( $api->download_link );

        if ( is_wp_error( $result ) ) {
            return array( 'error' => 'Installation failed: ' . $result->get_error_message() );
        }

        if ( ! $result ) {
            // Check skin for errors.
            $errors = $skin->get_errors();
            if ( is_wp_error( $errors ) && $errors->has_errors() ) {
                return array( 'error' => 'Installation failed: ' . $errors->get_error_message() );
            }
            return array( 'error' => 'Installation failed for an unknown reason.' );
        }

        $installed = wp_get_theme( $slug );

        return array(
            'success' => true,
            'slug'    => $slug,
            'name'    => $installed->exists() ? $installed->get( 'Name' ) : $slug,
            'version' => $installed->exists() ? $installed->get( 'Version' ) : 'unknown',
            'message' => 'Theme installed successfully. Use the "switch" action to activate it.',
        );
    }

    private function search_themes( string $search ): array {
        if ( empty( $search ) ) {
            return array( 'error' => 'search parameter is required.' );
        }

        require_once ABSPATH . 'wp-admin/includes/theme.php';

        $api = themes_api( 'query_themes', array(
            'search'   => $search,
            'per_page' => 10,
            'fields'   => array(
                'description' => true,
                'sections'    => false,
                'rating'      => true,
                'downloaded'  => true,
            ),
        ) );

        if ( is_wp_error( $api ) ) {
            return array( 'error' => 'Search failed: ' . $api->get_error_message() );
        }

        $results = array();
        if ( ! empty( $api->themes ) ) {
            foreach ( $api->themes as $theme ) {
                $results[] = array(
                    'name'        => $theme->name,
                    'slug'        => $theme->slug,
                    'version'     => $theme->version,
                    'author'      => wp_strip_all_tags( $theme->author ),
                    'description' => wp_trim_words( wp_strip_all_tags( $theme->description ), 30 ),
                    'rating'      => $theme->rating,
                    'downloads'   => $theme->downloaded,
                );
            }
        }

        return array(
            'search'  => $search,
            'count'   => count( $results ),
            'themes'  => $results,
        );
    }

    /**
     * Recursively scan a directory and return relative file paths.
     */
    private function scan_directory( string $dir, string $base, int $depth = 0 ): array {
        if ( $depth > 5 ) {
            return array();
        }

        $files  = array();
        $handle = opendir( $dir );

        if ( ! $handle ) {
            return array();
        }

        while ( false !== ( $entry = readdir( $handle ) ) ) {
            if ( '.' === $entry || '..' === $entry || 'node_modules' === $entry || '.git' === $entry ) {
                continue;
            }

            $full_path     = $dir . '/' . $entry;
            $relative_path = ltrim( str_replace( $base, '', $full_path ), '/' );

            if ( is_dir( $full_path ) ) {
                $files = array_merge( $files, $this->scan_directory( $full_path, $base, $depth + 1 ) );
            } else {
                $files[] = $relative_path;
            }
        }

        closedir( $handle );
        sort( $files );

        return $files;
    }
}

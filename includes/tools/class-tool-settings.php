<?php

defined( 'ABSPATH' ) || exit;

class MakeItSo_Tool_Settings implements MakeItSo_Tool_Interface {

    /** @var MakeItSo_Snapshot_Manager */
    private $snapshot_manager;

    /**
     * Map of semantic setting names to WordPress option names.
     */
    private const SETTINGS_MAP = array(
        'site_title'       => 'blogname',
        'tagline'          => 'blogdescription',
        'site_url'         => 'siteurl',
        'home_url'         => 'home',
        'admin_email'      => 'admin_email',
        'timezone'         => 'timezone_string',
        'date_format'      => 'date_format',
        'time_format'      => 'time_format',
        'start_of_week'    => 'start_of_week',
        'language'         => 'WPLANG',
        'posts_per_page'   => 'posts_per_page',
        'permalink'        => 'permalink_structure',
        'default_category' => 'default_category',
        'default_post_format' => 'default_post_format',
        'uploads_use_yearmonth' => 'uploads_use_yearmonth_folders',
        'comments_open'    => 'default_comment_status',
        'pingbacks_open'   => 'default_ping_status',
        'comment_registration' => 'comment_registration',
        'comments_per_page' => 'comments_per_page',
        'show_avatars'     => 'show_avatars',
        'blog_public'      => 'blog_public',
    );

    public function __construct( MakeItSo_Snapshot_Manager $snapshot_manager ) {
        $this->snapshot_manager = $snapshot_manager;
    }

    public function get_name(): string {
        return 'settings';
    }

    public function get_description(): string {
        $available = implode( ', ', array_keys( self::SETTINGS_MAP ) );
        return "Read or modify WordPress site settings using semantic names. Available settings: {$available}. Use 'list' action to see all settings and their current values.";
    }

    public function get_parameters_schema(): array {
        return array(
            'type'       => 'object',
            'properties' => array(
                'action'  => array(
                    'type'        => 'string',
                    'enum'        => array( 'get', 'set', 'list' ),
                    'description' => 'The action to perform.',
                ),
                'setting' => array(
                    'type'        => 'string',
                    'description' => 'Setting name (e.g., "site_title", "permalink"). Required for get/set.',
                ),
                'value'   => array(
                    'description' => 'New value for the setting (for "set" action).',
                ),
            ),
            'required'   => array( 'action' ),
        );
    }

    public function execute( array $args ) {
        $action  = $args['action'] ?? '';
        $setting = $args['setting'] ?? '';
        $task_id = (int) ( $args['_task_id'] ?? 0 );

        switch ( $action ) {
            case 'list':
                return $this->list_settings();

            case 'get':
                return $this->get_setting( $setting );

            case 'set':
                if ( ! array_key_exists( 'value', $args ) ) {
                    return array( 'error' => 'Value is required for "set" action.' );
                }
                return $this->set_setting( $setting, $args['value'], $task_id );

            default:
                return array( 'error' => "Unknown action: {$action}" );
        }
    }

    public function is_available(): bool {
        return true;
    }

    private function list_settings(): array {
        $settings = array();
        foreach ( self::SETTINGS_MAP as $name => $option ) {
            $settings[ $name ] = array(
                'option_name' => $option,
                'value'       => get_option( $option ),
            );
        }
        return array( 'settings' => $settings );
    }

    private function get_setting( string $setting ): array {
        if ( empty( $setting ) ) {
            return array( 'error' => 'Setting name is required.' );
        }

        if ( ! isset( self::SETTINGS_MAP[ $setting ] ) ) {
            $available = implode( ', ', array_keys( self::SETTINGS_MAP ) );
            return array( 'error' => "Unknown setting: {$setting}. Available: {$available}" );
        }

        $option = self::SETTINGS_MAP[ $setting ];

        return array(
            'setting' => $setting,
            'option'  => $option,
            'value'   => get_option( $option ),
        );
    }

    private function set_setting( string $setting, $value, int $task_id ): array {
        if ( empty( $setting ) ) {
            return array( 'error' => 'Setting name is required.' );
        }

        if ( ! isset( self::SETTINGS_MAP[ $setting ] ) ) {
            $available = implode( ', ', array_keys( self::SETTINGS_MAP ) );
            return array( 'error' => "Unknown setting: {$setting}. Available: {$available}" );
        }

        $option = self::SETTINGS_MAP[ $setting ];

        // Block site_url and home_url changes (can break the site).
        if ( in_array( $setting, array( 'site_url', 'home_url' ), true ) ) {
            return array( 'error' => "Changing {$setting} is blocked because it can break the site. Modify these manually in wp-config.php." );
        }

        // Snapshot.
        if ( $task_id > 0 ) {
            $this->snapshot_manager->snapshot_option( $task_id, $option );
        }

        $result = update_option( $option, $value );

        // Flush rewrite rules if permalink changed.
        if ( 'permalink' === $setting ) {
            flush_rewrite_rules();
        }

        return array(
            'setting' => $setting,
            'option'  => $option,
            'updated' => $result,
            'value'   => $value,
        );
    }
}

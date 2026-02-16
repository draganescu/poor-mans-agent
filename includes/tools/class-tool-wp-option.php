<?php

defined( 'ABSPATH' ) || exit;

class MakeItSo_Tool_WP_Option implements MakeItSo_Tool_Interface {

    /** @var MakeItSo_Snapshot_Manager */
    private $snapshot_manager;

    public function __construct( MakeItSo_Snapshot_Manager $snapshot_manager ) {
        $this->snapshot_manager = $snapshot_manager;
    }

    public function get_name(): string {
        return 'wp_option';
    }

    public function get_description(): string {
        return 'Get, set, or delete a WordPress option. Options are key-value settings stored in the wp_options table.';
    }

    public function get_parameters_schema(): array {
        return array(
            'type'       => 'object',
            'properties' => array(
                'action' => array(
                    'type'        => 'string',
                    'enum'        => array( 'get', 'set', 'delete' ),
                    'description' => 'The action to perform.',
                ),
                'name'   => array(
                    'type'        => 'string',
                    'description' => 'The option name.',
                ),
                'value'  => array(
                    'description' => 'The value to set (for "set" action). Can be string, number, boolean, array, or object.',
                ),
            ),
            'required'   => array( 'action', 'name' ),
        );
    }

    public function execute( array $args ) {
        $action  = $args['action'] ?? '';
        $name    = $args['name'] ?? '';
        $task_id = (int) ( $args['_task_id'] ?? 0 );

        if ( empty( $name ) ) {
            return array( 'error' => 'Option name is required.' );
        }

        // Block sensitive options.
        $blocked = array(
            'db_password', 'auth_key', 'secure_auth_key', 'logged_in_key',
            'nonce_key', 'auth_salt', 'secure_auth_salt', 'logged_in_salt', 'nonce_salt',
        );
        if ( in_array( $name, $blocked, true ) ) {
            return array( 'error' => "Access to option '{$name}' is blocked for security." );
        }

        switch ( $action ) {
            case 'get':
                $value  = get_option( $name );
                $exists = ( false !== $value || false !== get_option( $name, '__makeitso_check__' ) );
                return array(
                    'option' => $name,
                    'value'  => $value,
                    'exists' => $exists,
                );

            case 'set':
                if ( ! array_key_exists( 'value', $args ) ) {
                    return array( 'error' => 'Value is required for "set" action.' );
                }

                // Snapshot before modifying.
                if ( $task_id > 0 ) {
                    $this->snapshot_manager->snapshot_option( $task_id, $name );
                }

                $result = update_option( $name, $args['value'] );

                return array(
                    'option'  => $name,
                    'updated' => $result,
                    'value'   => $args['value'],
                );

            case 'delete':
                // Snapshot before deleting.
                if ( $task_id > 0 ) {
                    $this->snapshot_manager->snapshot_option( $task_id, $name );
                }

                $result = delete_option( $name );

                return array(
                    'option'  => $name,
                    'deleted' => $result,
                );

            default:
                return array( 'error' => "Unknown action: {$action}. Use 'get', 'set', or 'delete'." );
        }
    }

    public function is_available(): bool {
        return true;
    }
}

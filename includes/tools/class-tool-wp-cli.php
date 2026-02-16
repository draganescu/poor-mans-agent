<?php

defined( 'ABSPATH' ) || exit;

class MakeItSo_Tool_WP_CLI implements MakeItSo_Tool_Interface {

    public function get_name(): string {
        return 'wp_cli';
    }

    public function get_description(): string {
        return 'Execute a WP-CLI command. Only available if shell_exec is allowed and wp command is found on the system. Commands run with --path set to the WordPress root.';
    }

    public function get_parameters_schema(): array {
        return array(
            'type'       => 'object',
            'properties' => array(
                'command' => array(
                    'type'        => 'string',
                    'description' => 'WP-CLI command without the "wp" prefix. Example: "plugin list --format=json".',
                ),
            ),
            'required'   => array( 'command' ),
        );
    }

    public function execute( array $args ) {
        $command = $args['command'] ?? '';

        if ( empty( $command ) ) {
            return array( 'error' => 'Command is required.' );
        }

        // Block dangerous commands.
        $blocked = array( 'db drop', 'db reset', 'site empty', 'core update', 'eval', 'eval-file', 'shell' );
        foreach ( $blocked as $pattern ) {
            if ( strpos( $command, $pattern ) === 0 ) {
                return array( 'error' => "Command blocked for safety: wp {$pattern}" );
            }
        }

        // Build the full command.
        $wp_path = escapeshellarg( ABSPATH );
        $command = escapeshellarg( $command );

        // Find wp-cli binary.
        $wp_bin = $this->find_wp_cli();
        if ( ! $wp_bin ) {
            return array( 'error' => 'WP-CLI binary not found.' );
        }

        $full_command = "{$wp_bin} {$command} --path={$wp_path} 2>&1";

        $output = shell_exec( $full_command ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec

        return array(
            'command' => "wp {$command}",
            'output'  => $output ?? '',
        );
    }

    public function is_available(): bool {
        // Check if shell_exec is available.
        if ( ! function_exists( 'shell_exec' ) ) {
            return false;
        }

        $disabled = explode( ',', ini_get( 'disable_functions' ) );
        $disabled = array_map( 'trim', $disabled );
        if ( in_array( 'shell_exec', $disabled, true ) ) {
            return false;
        }

        return (bool) $this->find_wp_cli();
    }

    /**
     * Try to find the wp-cli binary.
     */
    private function find_wp_cli(): ?string {
        $paths = array( 'wp', '/usr/local/bin/wp', '/usr/bin/wp', '~/.wp-cli/wp' );

        foreach ( $paths as $path ) {
            $check = shell_exec( "which {$path} 2>/dev/null" ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec
            if ( ! empty( trim( $check ?? '' ) ) ) {
                return trim( $check );
            }
        }

        return null;
    }
}

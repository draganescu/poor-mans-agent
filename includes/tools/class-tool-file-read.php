<?php

defined( 'ABSPATH' ) || exit;

class MakeItSo_Tool_File_Read implements MakeItSo_Tool_Interface {

    public function get_name(): string {
        return 'file_read';
    }

    public function get_description(): string {
        return 'Read the contents of a file. Returns the file content with line numbers. Paths can be absolute or relative to wp-content/.';
    }

    public function get_parameters_schema(): array {
        return array(
            'type'       => 'object',
            'properties' => array(
                'path'   => array(
                    'type'        => 'string',
                    'description' => 'File path. Absolute or relative to wp-content/.',
                ),
                'offset' => array(
                    'type'        => 'integer',
                    'description' => 'Line number to start reading from (1-based). Default: 1.',
                ),
                'limit'  => array(
                    'type'        => 'integer',
                    'description' => 'Maximum number of lines to return. Default: 500.',
                ),
            ),
            'required'   => array( 'path' ),
        );
    }

    public function execute( array $args ) {
        $path   = $this->resolve_path( $args['path'] ?? '' );
        $offset = max( 1, (int) ( $args['offset'] ?? 1 ) );
        $limit  = max( 1, min( 1000, (int) ( $args['limit'] ?? 500 ) ) );

        if ( ! $path ) {
            return array( 'error' => 'Invalid path.' );
        }

        if ( ! file_exists( $path ) ) {
            return array( 'error' => "File not found: {$path}" );
        }

        if ( ! is_file( $path ) ) {
            return array( 'error' => "Not a file: {$path}. Use a directory listing tool instead." );
        }

        if ( ! is_readable( $path ) ) {
            return array( 'error' => "File not readable: {$path}" );
        }

        $size = filesize( $path );
        if ( $size > 1024 * 1024 ) { // 1MB limit.
            return array( 'error' => "File too large ({$size} bytes). Use offset/limit to read in chunks." );
        }

        $lines       = file( $path );
        $total_lines = count( $lines );
        $slice       = array_slice( $lines, $offset - 1, $limit, true );

        $numbered = array();
        foreach ( $slice as $i => $line ) {
            $numbered[] = sprintf( '%4d | %s', $i + 1, rtrim( $line ) );
        }

        $output = implode( "\n", $numbered );

        $meta = "File: {$path} ({$total_lines} lines, {$size} bytes)";
        if ( $total_lines > ( $offset - 1 + $limit ) ) {
            $meta .= sprintf( "\nShowing lines %d-%d of %d.", $offset, min( $offset + $limit - 1, $total_lines ), $total_lines );
        }

        return $meta . "\n\n" . $output;
    }

    public function is_available(): bool {
        return true;
    }

    /**
     * Resolve a path to an absolute path within allowed directories.
     */
    private function resolve_path( string $path ): ?string {
        if ( empty( $path ) ) {
            return null;
        }

        // If relative, prepend WP_CONTENT_DIR.
        if ( strpos( $path, '/' ) !== 0 && strpos( $path, ABSPATH ) !== 0 ) {
            $path = WP_CONTENT_DIR . '/' . $path;
        }

        // Resolve to real path to prevent directory traversal.
        $real = realpath( $path );
        if ( ! $real ) {
            // File might not exist yet — resolve the directory.
            $dir = realpath( dirname( $path ) );
            if ( ! $dir ) {
                return null;
            }
            $real = $dir . '/' . basename( $path );
        }

        // Validate the path is within allowed directories.
        $allowed = array( WP_CONTENT_DIR, ABSPATH );
        $is_allowed = false;
        foreach ( $allowed as $allowed_dir ) {
            if ( strpos( $real, realpath( $allowed_dir ) ) === 0 ) {
                $is_allowed = true;
                break;
            }
        }

        // Block access to core directories.
        $blocked = array(
            realpath( ABSPATH . 'wp-includes' ),
            realpath( ABSPATH . 'wp-admin' ),
        );
        foreach ( $blocked as $blocked_dir ) {
            if ( $blocked_dir && strpos( $real, $blocked_dir ) === 0 ) {
                return null;
            }
        }

        return $is_allowed ? $real : null;
    }
}

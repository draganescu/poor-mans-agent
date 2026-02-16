<?php

defined( 'ABSPATH' ) || exit;

class MakeItSo_Tool_File_Write implements MakeItSo_Tool_Interface {

    /** @var MakeItSo_Snapshot_Manager */
    private $snapshot_manager;

    public function __construct( MakeItSo_Snapshot_Manager $snapshot_manager ) {
        $this->snapshot_manager = $snapshot_manager;
    }

    public function get_name(): string {
        return 'file_write';
    }

    public function get_description(): string {
        return 'Write content to a file. Creates the file if it does not exist. A snapshot of the original file is saved for rollback. Paths can be absolute or relative to wp-content/.';
    }

    public function get_parameters_schema(): array {
        return array(
            'type'       => 'object',
            'properties' => array(
                'path'    => array(
                    'type'        => 'string',
                    'description' => 'File path. Absolute or relative to wp-content/.',
                ),
                'content' => array(
                    'type'        => 'string',
                    'description' => 'The full file content to write.',
                ),
                'mode'    => array(
                    'type'        => 'string',
                    'enum'        => array( 'overwrite', 'append', 'prepend' ),
                    'description' => 'Write mode. Default: overwrite.',
                ),
            ),
            'required'   => array( 'path', 'content' ),
        );
    }

    public function execute( array $args ) {
        $path    = $this->resolve_path( $args['path'] ?? '' );
        $content = $args['content'] ?? '';
        $mode    = $args['mode'] ?? 'overwrite';
        $task_id = (int) ( $args['_task_id'] ?? 0 );

        if ( ! $path ) {
            return array( 'error' => 'Invalid or disallowed path.' );
        }

        // Ensure directory exists.
        $dir = dirname( $path );
        if ( ! is_dir( $dir ) ) {
            if ( ! wp_mkdir_p( $dir ) ) {
                return array( 'error' => "Could not create directory: {$dir}" );
            }
        }

        // Create snapshot before writing.
        if ( $task_id > 0 ) {
            $this->snapshot_manager->snapshot_file( $task_id, $path );
        }

        // Handle write mode.
        if ( 'append' === $mode && file_exists( $path ) ) {
            $existing = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
            $content  = $existing . $content;
        } elseif ( 'prepend' === $mode && file_exists( $path ) ) {
            $existing = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
            $content  = $content . $existing;
        }

        $bytes = file_put_contents( $path, $content, LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

        if ( false === $bytes ) {
            return array( 'error' => "Failed to write to: {$path}" );
        }

        return array(
            'success' => true,
            'path'    => $path,
            'bytes'   => $bytes,
            'mode'    => $mode,
        );
    }

    public function is_available(): bool {
        return true;
    }

    /**
     * Resolve and validate a file path.
     */
    private function resolve_path( string $path ): ?string {
        if ( empty( $path ) ) {
            return null;
        }

        // If relative, prepend WP_CONTENT_DIR.
        if ( strpos( $path, '/' ) !== 0 && strpos( $path, ABSPATH ) !== 0 ) {
            $path = WP_CONTENT_DIR . '/' . $path;
        }

        // Normalize .. and . components.
        $parts  = explode( '/', $path );
        $stack  = array();
        foreach ( $parts as $part ) {
            if ( '..' === $part ) {
                array_pop( $stack );
            } elseif ( '.' !== $part && '' !== $part ) {
                $stack[] = $part;
            }
        }
        $resolved = '/' . implode( '/', $stack );

        // Must be within wp-content.
        $wp_content_real = realpath( WP_CONTENT_DIR );
        if ( $wp_content_real && strpos( $resolved, $wp_content_real ) !== 0 ) {
            // Also allow paths that resolve to wp-content when it exists.
            if ( strpos( $resolved, WP_CONTENT_DIR ) !== 0 ) {
                return null;
            }
        }

        // Block writing to core directories.
        $blocked = array( 'wp-includes', 'wp-admin' );
        foreach ( $blocked as $dir ) {
            $blocked_path = realpath( ABSPATH . $dir );
            if ( $blocked_path && strpos( $resolved, $blocked_path ) === 0 ) {
                return null;
            }
        }

        // Block wp-config.php.
        if ( basename( $resolved ) === 'wp-config.php' ) {
            return null;
        }

        return $resolved;
    }
}

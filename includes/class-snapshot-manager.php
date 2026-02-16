<?php

defined( 'ABSPATH' ) || exit;

class MakeItSo_Snapshot_Manager {

    /**
     * Create a file snapshot before modifying a file.
     *
     * @param int    $task_id The task that is making the change.
     * @param string $path    Absolute file path.
     */
    public function snapshot_file( int $task_id, string $path ): void {
        global $wpdb;

        $original = null;
        if ( file_exists( $path ) ) {
            $original = base64_encode( file_get_contents( $path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
        }

        $wpdb->insert(
            $wpdb->prefix . 'makeitso_snapshots',
            array(
                'task_id'        => $task_id,
                'snapshot_type'  => 'file',
                'reference'      => $path,
                'original_value' => $original,
                'created_at'     => current_time( 'mysql', true ),
            ),
            array( '%d', '%s', '%s', '%s', '%s' )
        );
    }

    /**
     * Create an option snapshot before modifying an option.
     *
     * @param int    $task_id     The task making the change.
     * @param string $option_name The option name.
     */
    public function snapshot_option( int $task_id, string $option_name ): void {
        global $wpdb;

        $value = get_option( $option_name );

        $wpdb->insert(
            $wpdb->prefix . 'makeitso_snapshots',
            array(
                'task_id'        => $task_id,
                'snapshot_type'  => 'option',
                'reference'      => $option_name,
                'original_value' => maybe_serialize( $value ),
                'created_at'     => current_time( 'mysql', true ),
            ),
            array( '%d', '%s', '%s', '%s', '%s' )
        );
    }

    /**
     * Create a post snapshot before modifying a post.
     *
     * @param int $task_id The task making the change.
     * @param int $post_id The post ID.
     */
    public function snapshot_post( int $task_id, int $post_id ): void {
        global $wpdb;

        $post = get_post( $post_id, ARRAY_A );
        if ( ! $post ) {
            return;
        }

        $meta = get_post_meta( $post_id );
        $terms = wp_get_object_terms( $post_id, get_object_taxonomies( $post['post_type'] ), array( 'fields' => 'all' ) );

        $snapshot = array(
            'post'  => $post,
            'meta'  => $meta,
            'terms' => is_wp_error( $terms ) ? array() : $terms,
        );

        $wpdb->insert(
            $wpdb->prefix . 'makeitso_snapshots',
            array(
                'task_id'        => $task_id,
                'snapshot_type'  => 'post',
                'reference'      => (string) $post_id,
                'original_value' => wp_json_encode( $snapshot ),
                'created_at'     => current_time( 'mysql', true ),
            ),
            array( '%d', '%s', '%s', '%s', '%s' )
        );
    }

    /**
     * Get all snapshots for a task.
     *
     * @param int $task_id The task ID.
     * @return array
     */
    public function get_snapshots_for_task( int $task_id ): array {
        global $wpdb;

        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}makeitso_snapshots WHERE task_id = %d ORDER BY id ASC",
                $task_id
            ),
            ARRAY_A
        );
    }

    /**
     * Rollback all changes from a task (in reverse order).
     *
     * @param int $task_id The task ID.
     * @return array Results of each rollback operation.
     */
    public function rollback_task( int $task_id ): array {
        global $wpdb;

        $snapshots = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}makeitso_snapshots WHERE task_id = %d ORDER BY id DESC",
                $task_id
            ),
            ARRAY_A
        );

        $results = array();

        foreach ( $snapshots as $snapshot ) {
            switch ( $snapshot['snapshot_type'] ) {
                case 'file':
                    $results[] = $this->rollback_file( $snapshot );
                    break;
                case 'option':
                    $results[] = $this->rollback_option( $snapshot );
                    break;
                case 'post':
                    $results[] = $this->rollback_post( $snapshot );
                    break;
            }
        }

        // Clean up snapshot records.
        $wpdb->delete(
            $wpdb->prefix . 'makeitso_snapshots',
            array( 'task_id' => $task_id ),
            array( '%d' )
        );

        return $results;
    }

    /**
     * Rollback a file to its original state.
     */
    private function rollback_file( array $snapshot ): array {
        $path = $snapshot['reference'];

        if ( null === $snapshot['original_value'] ) {
            // File did not exist before — delete it.
            if ( file_exists( $path ) ) {
                wp_delete_file( $path );
            }
            return array(
                'type'   => 'file',
                'path'   => $path,
                'action' => 'deleted',
            );
        }

        $content = base64_decode( $snapshot['original_value'] );
        $dir     = dirname( $path );

        if ( ! is_dir( $dir ) ) {
            wp_mkdir_p( $dir );
        }

        file_put_contents( $path, $content, LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

        return array(
            'type'   => 'file',
            'path'   => $path,
            'action' => 'restored',
        );
    }

    /**
     * Rollback an option to its original value.
     */
    private function rollback_option( array $snapshot ): array {
        $option_name = $snapshot['reference'];
        $original    = maybe_unserialize( $snapshot['original_value'] );

        if ( false === $original ) {
            delete_option( $option_name );
            return array(
                'type'   => 'option',
                'name'   => $option_name,
                'action' => 'deleted',
            );
        }

        update_option( $option_name, $original );

        return array(
            'type'   => 'option',
            'name'   => $option_name,
            'action' => 'restored',
        );
    }

    /**
     * Rollback a post to its original state.
     */
    private function rollback_post( array $snapshot ): array {
        $post_id = (int) $snapshot['reference'];
        $data    = json_decode( $snapshot['original_value'], true );

        if ( ! $data || ! isset( $data['post'] ) ) {
            return array(
                'type'   => 'post',
                'id'     => $post_id,
                'action' => 'skipped',
                'reason' => 'Invalid snapshot data.',
            );
        }

        // Restore post.
        wp_update_post( $data['post'] );

        // Restore meta.
        if ( ! empty( $data['meta'] ) ) {
            // Delete current meta.
            $current_meta = get_post_meta( $post_id );
            foreach ( $current_meta as $key => $values ) {
                delete_post_meta( $post_id, $key );
            }
            // Re-add original meta.
            foreach ( $data['meta'] as $key => $values ) {
                foreach ( $values as $value ) {
                    add_post_meta( $post_id, $key, maybe_unserialize( $value ) );
                }
            }
        }

        return array(
            'type'   => 'post',
            'id'     => $post_id,
            'action' => 'restored',
        );
    }
}

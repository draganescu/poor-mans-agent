<?php

defined( 'ABSPATH' ) || exit;

class MakeItSo_Tool_Post_CRUD implements MakeItSo_Tool_Interface {

    /** @var MakeItSo_Snapshot_Manager */
    private $snapshot_manager;

    public function __construct( MakeItSo_Snapshot_Manager $snapshot_manager ) {
        $this->snapshot_manager = $snapshot_manager;
    }

    public function get_name(): string {
        return 'post_crud';
    }

    public function get_description(): string {
        return 'Create, read, update, or delete WordPress posts, pages, and custom post types. Also handles post meta and taxonomy terms.';
    }

    public function get_parameters_schema(): array {
        return array(
            'type'       => 'object',
            'properties' => array(
                'action'    => array(
                    'type'        => 'string',
                    'enum'        => array( 'get', 'list', 'create', 'update', 'delete' ),
                    'description' => 'The action to perform.',
                ),
                'post_id'   => array(
                    'type'        => 'integer',
                    'description' => 'Post ID (required for get, update, delete).',
                ),
                'post_type' => array(
                    'type'        => 'string',
                    'description' => 'Post type slug (for list/create). Default: "post".',
                ),
                'args'      => array(
                    'type'        => 'object',
                    'description' => 'Arguments: title, content, excerpt, status, meta (object of key/value), taxonomies (object of taxonomy_name/array of term slugs), per_page, page, orderby, order, search.',
                ),
            ),
            'required'   => array( 'action' ),
        );
    }

    public function execute( array $args ) {
        $action    = $args['action'] ?? '';
        $post_id   = (int) ( $args['post_id'] ?? 0 );
        $post_type = $args['post_type'] ?? 'post';
        $extra     = $args['args'] ?? array();
        $task_id   = (int) ( $args['_task_id'] ?? 0 );

        switch ( $action ) {
            case 'get':
                return $this->get_post( $post_id );

            case 'list':
                return $this->list_posts( $post_type, $extra );

            case 'create':
                return $this->create_post( $post_type, $extra );

            case 'update':
                return $this->update_post( $post_id, $extra, $task_id );

            case 'delete':
                return $this->delete_post( $post_id, $task_id );

            default:
                return array( 'error' => "Unknown action: {$action}" );
        }
    }

    public function is_available(): bool {
        return true;
    }

    private function get_post( int $post_id ): array {
        $post = get_post( $post_id );
        if ( ! $post ) {
            return array( 'error' => "Post not found: {$post_id}" );
        }

        return array(
            'post'       => $post->to_array(),
            'meta'       => get_post_meta( $post_id ),
            'taxonomies' => $this->get_post_taxonomies( $post ),
        );
    }

    private function list_posts( string $post_type, array $extra ): array {
        $query_args = array(
            'post_type'      => $post_type,
            'posts_per_page' => min( (int) ( $extra['per_page'] ?? 20 ), 100 ),
            'paged'          => max( 1, (int) ( $extra['page'] ?? 1 ) ),
            'orderby'        => $extra['orderby'] ?? 'date',
            'order'          => $extra['order'] ?? 'DESC',
            'post_status'    => $extra['status'] ?? 'any',
        );

        if ( ! empty( $extra['search'] ) ) {
            $query_args['s'] = $extra['search'];
        }

        $query = new WP_Query( $query_args );

        $posts = array();
        foreach ( $query->posts as $post ) {
            $posts[] = array(
                'ID'          => $post->ID,
                'title'       => $post->post_title,
                'status'      => $post->post_status,
                'date'        => $post->post_date,
                'type'        => $post->post_type,
                'author'      => $post->post_author,
            );
        }

        return array(
            'posts'       => $posts,
            'total'       => $query->found_posts,
            'total_pages' => $query->max_num_pages,
            'page'        => $query_args['paged'],
        );
    }

    private function create_post( string $post_type, array $extra ): array {
        $post_data = array(
            'post_type'   => $post_type,
            'post_title'  => $extra['title'] ?? '',
            'post_content' => $extra['content'] ?? '',
            'post_excerpt' => $extra['excerpt'] ?? '',
            'post_status' => $extra['status'] ?? 'draft',
        );

        $post_id = wp_insert_post( $post_data, true );

        if ( is_wp_error( $post_id ) ) {
            return array( 'error' => $post_id->get_error_message() );
        }

        // Set meta.
        if ( ! empty( $extra['meta'] ) && is_array( $extra['meta'] ) ) {
            foreach ( $extra['meta'] as $key => $value ) {
                update_post_meta( $post_id, $key, $value );
            }
        }

        // Set taxonomy terms.
        if ( ! empty( $extra['taxonomies'] ) && is_array( $extra['taxonomies'] ) ) {
            foreach ( $extra['taxonomies'] as $taxonomy => $terms ) {
                wp_set_object_terms( $post_id, $terms, $taxonomy );
            }
        }

        return array(
            'success' => true,
            'post_id' => $post_id,
            'url'     => get_permalink( $post_id ),
        );
    }

    private function update_post( int $post_id, array $extra, int $task_id ): array {
        $post = get_post( $post_id );
        if ( ! $post ) {
            return array( 'error' => "Post not found: {$post_id}" );
        }

        // Snapshot before modifying.
        if ( $task_id > 0 ) {
            $this->snapshot_manager->snapshot_post( $task_id, $post_id );
        }

        $post_data = array( 'ID' => $post_id );

        if ( isset( $extra['title'] ) ) {
            $post_data['post_title'] = $extra['title'];
        }
        if ( isset( $extra['content'] ) ) {
            $post_data['post_content'] = $extra['content'];
        }
        if ( isset( $extra['excerpt'] ) ) {
            $post_data['post_excerpt'] = $extra['excerpt'];
        }
        if ( isset( $extra['status'] ) ) {
            $post_data['post_status'] = $extra['status'];
        }

        $result = wp_update_post( $post_data, true );

        if ( is_wp_error( $result ) ) {
            return array( 'error' => $result->get_error_message() );
        }

        // Update meta.
        if ( ! empty( $extra['meta'] ) && is_array( $extra['meta'] ) ) {
            foreach ( $extra['meta'] as $key => $value ) {
                update_post_meta( $post_id, $key, $value );
            }
        }

        // Update taxonomy terms.
        if ( ! empty( $extra['taxonomies'] ) && is_array( $extra['taxonomies'] ) ) {
            foreach ( $extra['taxonomies'] as $taxonomy => $terms ) {
                wp_set_object_terms( $post_id, $terms, $taxonomy );
            }
        }

        return array(
            'success' => true,
            'post_id' => $post_id,
        );
    }

    private function delete_post( int $post_id, int $task_id ): array {
        $post = get_post( $post_id );
        if ( ! $post ) {
            return array( 'error' => "Post not found: {$post_id}" );
        }

        // Snapshot before deleting.
        if ( $task_id > 0 ) {
            $this->snapshot_manager->snapshot_post( $task_id, $post_id );
        }

        $result = wp_delete_post( $post_id, true );

        if ( ! $result ) {
            return array( 'error' => "Failed to delete post: {$post_id}" );
        }

        return array(
            'success' => true,
            'post_id' => $post_id,
            'deleted' => true,
        );
    }

    private function get_post_taxonomies( $post ): array {
        $taxonomies = get_object_taxonomies( $post->post_type );
        $result     = array();

        foreach ( $taxonomies as $taxonomy ) {
            $terms = wp_get_post_terms( $post->ID, $taxonomy, array( 'fields' => 'names' ) );
            if ( ! is_wp_error( $terms ) && ! empty( $terms ) ) {
                $result[ $taxonomy ] = $terms;
            }
        }

        return $result;
    }
}

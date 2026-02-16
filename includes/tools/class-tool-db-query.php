<?php

defined( 'ABSPATH' ) || exit;

class MakeItSo_Tool_DB_Query implements MakeItSo_Tool_Interface {

    public function get_name(): string {
        return 'db_query';
    }

    public function get_description(): string {
        return 'Execute a read-only SQL SELECT query against the WordPress database. Use {prefix} as a placeholder for the table prefix. For modifications, use the wp_option, post_crud, or settings tools instead.';
    }

    public function get_parameters_schema(): array {
        return array(
            'type'       => 'object',
            'properties' => array(
                'query' => array(
                    'type'        => 'string',
                    'description' => 'SQL SELECT query. Use {prefix} for table prefix (e.g., "SELECT * FROM {prefix}posts LIMIT 10").',
                ),
            ),
            'required'   => array( 'query' ),
        );
    }

    public function execute( array $args ) {
        global $wpdb;

        $query = trim( $args['query'] ?? '' );

        if ( empty( $query ) ) {
            return array( 'error' => 'Query is empty.' );
        }

        // Replace {prefix} with actual table prefix.
        $query = str_replace( '{prefix}', $wpdb->prefix, $query );

        // Validate it's a SELECT query.
        $normalized = strtoupper( ltrim( $query ) );
        $allowed_starts = array( 'SELECT', 'SHOW', 'DESCRIBE', 'DESC', 'EXPLAIN' );
        $is_allowed = false;
        foreach ( $allowed_starts as $start ) {
            if ( strpos( $normalized, $start ) === 0 ) {
                $is_allowed = true;
                break;
            }
        }

        if ( ! $is_allowed ) {
            return array( 'error' => 'Only SELECT, SHOW, DESCRIBE, and EXPLAIN queries are allowed. Use other tools for data modifications.' );
        }

        // Block dangerous patterns.
        $dangerous = array( 'INTO OUTFILE', 'INTO DUMPFILE', 'LOAD_FILE', 'BENCHMARK(' );
        foreach ( $dangerous as $pattern ) {
            if ( stripos( $query, $pattern ) !== false ) {
                return array( 'error' => "Query contains disallowed pattern: {$pattern}" );
            }
        }

        // Execute.
        $results = $wpdb->get_results( $query, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

        if ( $wpdb->last_error ) {
            return array( 'error' => 'SQL error: ' . $wpdb->last_error );
        }

        if ( null === $results ) {
            return array( 'error' => 'Query returned null.' );
        }

        $total = count( $results );

        // Limit results to prevent context overflow.
        $max_rows = 100;
        $truncated = false;
        if ( $total > $max_rows ) {
            $results   = array_slice( $results, 0, $max_rows );
            $truncated = true;
        }

        $output = array(
            'rows'      => $results,
            'row_count' => $total,
        );

        if ( $truncated ) {
            $output['warning'] = "Results truncated to {$max_rows} rows out of {$total}.";
        }

        return $output;
    }

    public function is_available(): bool {
        return true;
    }
}

<?php

defined( 'ABSPATH' ) || exit;

class MakeItSo_Session_Manager {

    /**
     * Create a new chat session.
     *
     * @param int    $user_id The WordPress user ID.
     * @param string $title   Session title.
     * @return array The created session row.
     */
    public function create_session( int $user_id, string $title = '' ): array {
        global $wpdb;

        $now = current_time( 'mysql', true );

        $wpdb->insert(
            $wpdb->prefix . 'makeitso_sessions',
            array(
                'user_id'    => $user_id,
                'title'      => $title ?: 'New Chat',
                'status'     => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ),
            array( '%d', '%s', '%s', '%s', '%s' )
        );

        return $this->get_session( (int) $wpdb->insert_id );
    }

    /**
     * Get a session by ID.
     *
     * @param int $session_id Session ID.
     * @return array|null
     */
    public function get_session( int $session_id ): ?array {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}makeitso_sessions WHERE id = %d",
                $session_id
            ),
            ARRAY_A
        );

        return $row ?: null;
    }

    /**
     * List sessions for a user.
     *
     * @param int $user_id The WordPress user ID.
     * @return array
     */
    public function list_sessions( int $user_id ): array {
        global $wpdb;

        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}makeitso_sessions
                 WHERE user_id = %d AND status = 'active'
                 ORDER BY updated_at DESC",
                $user_id
            ),
            ARRAY_A
        );
    }

    /**
     * Archive a session.
     *
     * @param int $session_id Session ID.
     */
    public function archive_session( int $session_id ): void {
        global $wpdb;

        $wpdb->update(
            $wpdb->prefix . 'makeitso_sessions',
            array(
                'status'     => 'archived',
                'updated_at' => current_time( 'mysql', true ),
            ),
            array( 'id' => $session_id ),
            array( '%s', '%s' ),
            array( '%d' )
        );
    }

    /**
     * Update session title and timestamp.
     *
     * @param int    $session_id Session ID.
     * @param string $title      New title.
     */
    public function update_session_title( int $session_id, string $title ): void {
        global $wpdb;

        $wpdb->update(
            $wpdb->prefix . 'makeitso_sessions',
            array(
                'title'      => $title,
                'updated_at' => current_time( 'mysql', true ),
            ),
            array( 'id' => $session_id ),
            array( '%s', '%s' ),
            array( '%d' )
        );
    }

    /**
     * Touch the session updated_at timestamp.
     *
     * @param int $session_id Session ID.
     */
    public function touch_session( int $session_id ): void {
        global $wpdb;

        $wpdb->update(
            $wpdb->prefix . 'makeitso_sessions',
            array( 'updated_at' => current_time( 'mysql', true ) ),
            array( 'id' => $session_id ),
            array( '%s' ),
            array( '%d' )
        );
    }

    // -------------------------------------------------------------------------
    // Messages
    // -------------------------------------------------------------------------

    /**
     * Add a message to a session.
     *
     * @param int    $session_id   Session ID.
     * @param string $role         Message role: 'user', 'model', 'system'.
     * @param string $content      Text content (may be null for tool-only messages).
     * @param array  $tool_calls   Optional JSON-serializable tool call data.
     * @param array  $tool_results Optional JSON-serializable tool result data.
     * @return array The created message row.
     */
    public function add_message(
        int $session_id,
        string $role,
        ?string $content = null,
        ?array $tool_calls = null,
        ?array $tool_results = null
    ): array {
        global $wpdb;

        // Rough token estimate: ~4 chars per token.
        $token_count = 0;
        if ( $content ) {
            $token_count += (int) ( strlen( $content ) / 4 );
        }
        if ( $tool_calls ) {
            $token_count += (int) ( strlen( wp_json_encode( $tool_calls ) ) / 4 );
        }
        if ( $tool_results ) {
            $token_count += (int) ( strlen( wp_json_encode( $tool_results ) ) / 4 );
        }

        $wpdb->insert(
            $wpdb->prefix . 'makeitso_messages',
            array(
                'session_id'   => $session_id,
                'role'         => $role,
                'content'      => $content,
                'tool_calls'   => $tool_calls ? wp_json_encode( $tool_calls ) : null,
                'tool_results' => $tool_results ? wp_json_encode( $tool_results ) : null,
                'token_count'  => $token_count,
                'created_at'   => current_time( 'mysql', true ),
            ),
            array( '%d', '%s', '%s', '%s', '%s', '%d', '%s' )
        );

        return $this->get_message( (int) $wpdb->insert_id );
    }

    /**
     * Get a single message by ID.
     *
     * @param int $message_id Message ID.
     * @return array|null
     */
    public function get_message( int $message_id ): ?array {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}makeitso_messages WHERE id = %d",
                $message_id
            ),
            ARRAY_A
        );

        if ( $row ) {
            $row['tool_calls']   = $row['tool_calls'] ? json_decode( $row['tool_calls'], true ) : null;
            $row['tool_results'] = $row['tool_results'] ? json_decode( $row['tool_results'], true ) : null;
        }

        return $row ?: null;
    }

    /**
     * Get all messages for a session.
     *
     * @param int $session_id Session ID.
     * @param int $limit      Max messages to return (0 = all).
     * @param int $offset     Offset for pagination.
     * @return array
     */
    public function get_messages( int $session_id, int $limit = 0, int $offset = 0 ): array {
        global $wpdb;

        $sql = $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}makeitso_messages
             WHERE session_id = %d
             ORDER BY id ASC",
            $session_id
        );

        if ( $limit > 0 ) {
            $sql .= $wpdb->prepare( ' LIMIT %d OFFSET %d', $limit, $offset );
        }

        $rows = $wpdb->get_results( $sql, ARRAY_A );

        foreach ( $rows as &$row ) {
            $row['tool_calls']   = $row['tool_calls'] ? json_decode( $row['tool_calls'], true ) : null;
            $row['tool_results'] = $row['tool_results'] ? json_decode( $row['tool_results'], true ) : null;
        }

        return $rows;
    }

    /**
     * Get total estimated tokens for a session's messages.
     *
     * @param int $session_id Session ID.
     * @return int
     */
    public function get_session_token_count( int $session_id ): int {
        global $wpdb;

        return (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT SUM(token_count) FROM {$wpdb->prefix}makeitso_messages WHERE session_id = %d",
                $session_id
            )
        );
    }

    /**
     * Get recent messages for context building (most recent N messages).
     *
     * @param int $session_id Session ID.
     * @param int $count      Number of messages.
     * @return array Messages in chronological order (oldest first).
     */
    public function get_recent_messages( int $session_id, int $count = 20 ): array {
        global $wpdb;

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM (
                    SELECT * FROM {$wpdb->prefix}makeitso_messages
                    WHERE session_id = %d
                    ORDER BY id DESC
                    LIMIT %d
                ) sub ORDER BY id ASC",
                $session_id,
                $count
            ),
            ARRAY_A
        );

        foreach ( $rows as &$row ) {
            $row['tool_calls']   = $row['tool_calls'] ? json_decode( $row['tool_calls'], true ) : null;
            $row['tool_results'] = $row['tool_results'] ? json_decode( $row['tool_results'], true ) : null;
        }

        return $rows;
    }
}

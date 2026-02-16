<?php

defined( 'ABSPATH' ) || exit;

class MakeItSo_Task_Manager {

    /** @var MakeItSo_LLM_Client */
    private $llm_client;

    public function __construct( MakeItSo_LLM_Client $llm_client ) {
        $this->llm_client = $llm_client;
    }

    // -------------------------------------------------------------------------
    // Task CRUD
    // -------------------------------------------------------------------------

    /**
     * Create a single task.
     *
     * @param array $data Task data.
     * @return array The created task row.
     */
    public function create_task( array $data ): array {
        global $wpdb;

        $wpdb->insert(
            $wpdb->prefix . 'makeitso_tasks',
            array(
                'session_id'        => $data['session_id'],
                'parent_task_id'    => $data['parent_task_id'] ?? null,
                'sequence_order'    => $data['sequence_order'] ?? 0,
                'status'            => 'pending',
                'description'       => $data['description'],
                'estimated_seconds' => $data['estimated_seconds'] ?? 30,
                'depends_on'        => isset( $data['depends_on'] ) ? wp_json_encode( $data['depends_on'] ) : '[]',
                'tool_calls_log'    => '[]',
                'retry_count'       => 0,
                'created_at'        => current_time( 'mysql', true ),
            ),
            array( '%d', '%d', '%d', '%s', '%s', '%d', '%s', '%s', '%d', '%s' )
        );

        return $this->get_task( (int) $wpdb->insert_id );
    }

    /**
     * Get a task by ID.
     *
     * @param int $task_id Task ID.
     * @return array|null
     */
    public function get_task( int $task_id ): ?array {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}makeitso_tasks WHERE id = %d",
                $task_id
            ),
            ARRAY_A
        );

        if ( $row ) {
            $row['depends_on']      = json_decode( $row['depends_on'] ?: '[]', true );
            $row['tool_calls_log']  = json_decode( $row['tool_calls_log'] ?: '[]', true );
        }

        return $row ?: null;
    }

    /**
     * Get all tasks for a session.
     *
     * @param int $session_id Session ID.
     * @return array
     */
    public function get_tasks_for_session( int $session_id ): array {
        global $wpdb;

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}makeitso_tasks
                 WHERE session_id = %d
                 ORDER BY sequence_order ASC, id ASC",
                $session_id
            ),
            ARRAY_A
        );

        foreach ( $rows as &$row ) {
            $row['depends_on']      = json_decode( $row['depends_on'] ?: '[]', true );
            $row['tool_calls_log']  = json_decode( $row['tool_calls_log'] ?: '[]', true );
        }

        return $rows;
    }

    /**
     * Update a task's status.
     *
     * @param int    $task_id Task ID.
     * @param string $status  New status.
     * @param array  $extra   Additional columns to update.
     */
    public function update_task( int $task_id, string $status, array $extra = array() ): void {
        global $wpdb;

        $data   = array_merge( array( 'status' => $status ), $extra );
        $format = array( '%s' );

        // Set started_at on first run.
        if ( 'running' === $status && ! isset( $extra['started_at'] ) ) {
            $data['started_at'] = current_time( 'mysql', true );
            $format[]           = '%s';
        }

        // Set completed_at on completion/failure.
        if ( in_array( $status, array( 'completed', 'failed', 'cancelled' ), true ) && ! isset( $extra['completed_at'] ) ) {
            $data['completed_at'] = current_time( 'mysql', true );
            $format[]             = '%s';
        }

        // Handle JSON columns.
        foreach ( array( 'depends_on', 'tool_calls_log' ) as $json_col ) {
            if ( isset( $data[ $json_col ] ) && is_array( $data[ $json_col ] ) ) {
                $data[ $json_col ] = wp_json_encode( $data[ $json_col ] );
            }
        }

        $wpdb->update(
            $wpdb->prefix . 'makeitso_tasks',
            $data,
            array( 'id' => $task_id ),
            null,
            array( '%d' )
        );
    }

    /**
     * Append a tool call entry to the task's log.
     *
     * @param int   $task_id   Task ID.
     * @param array $tool_call The tool call data to log.
     */
    public function log_tool_call( int $task_id, array $tool_call ): void {
        $task = $this->get_task( $task_id );
        if ( ! $task ) {
            return;
        }

        $log   = $task['tool_calls_log'];
        $log[] = $tool_call;

        $this->update_task( $task_id, $task['status'], array(
            'tool_calls_log' => $log,
        ) );
    }

    /**
     * Get the next runnable task for a session.
     *
     * A task is runnable if it is 'pending' or 'running' (needs continuation)
     * and all its dependencies are completed.
     *
     * @param int $session_id Session ID.
     * @return array|null The next task or null if none available.
     */
    public function get_next_runnable_task( int $session_id ): ?array {
        $tasks = $this->get_tasks_for_session( $session_id );

        // Build a map of task index (sequence_order) to status.
        $status_by_index = array();
        foreach ( $tasks as $i => $task ) {
            $status_by_index[ $i ] = $task['status'];
        }

        // Find first pending or running task with all dependencies met.
        foreach ( $tasks as $i => $task ) {
            if ( ! in_array( $task['status'], array( 'pending', 'running' ), true ) ) {
                continue;
            }

            $deps_met = true;
            foreach ( $task['depends_on'] as $dep_index ) {
                if ( ! isset( $status_by_index[ $dep_index ] ) || 'completed' !== $status_by_index[ $dep_index ] ) {
                    $deps_met = false;
                    break;
                }
            }

            if ( $deps_met ) {
                return $task;
            }
        }

        return null;
    }

    /**
     * Check if a session has any runnable tasks.
     *
     * @param int $session_id Session ID.
     * @return bool
     */
    public function has_runnable_tasks( int $session_id ): bool {
        return null !== $this->get_next_runnable_task( $session_id );
    }

    // -------------------------------------------------------------------------
    // Task Decomposition
    // -------------------------------------------------------------------------

    /**
     * Decompose a user message into tasks using the LLM.
     *
     * @param int    $session_id     Session ID.
     * @param string $user_message   The user's request.
     * @param string $tools_summary  Summary of available tools.
     * @param int    $time_budget    Available PHP execution seconds.
     * @return array Contains 'analysis' (string) and 'tasks' (array of created task rows).
     */
    public function decompose( int $session_id, string $user_message, string $tools_summary, int $time_budget = 25 ): array {
        $system_prompt = $this->build_decomposition_prompt( $tools_summary, $time_budget );

        try {
            $plan = $this->llm_client->call_for_json( $system_prompt, $user_message );
        } catch ( \Throwable $e ) {
            // If decomposition fails, create a single task with the full request.
            $task = $this->create_task( array(
                'session_id'        => $session_id,
                'sequence_order'    => 0,
                'description'       => $user_message,
                'estimated_seconds' => $time_budget,
                'depends_on'        => array(),
            ) );

            return array(
                'analysis' => 'Could not decompose request: ' . $e->getMessage() . '. Created a single task.',
                'tasks'    => array( $task ),
            );
        }

        $analysis = $plan['analysis'] ?? 'No analysis provided.';
        $tasks    = array();

        if ( ! empty( $plan['tasks'] ) ) {
            foreach ( $plan['tasks'] as $index => $task_data ) {
                $tasks[] = $this->create_task( array(
                    'session_id'        => $session_id,
                    'sequence_order'    => $index,
                    'description'       => $task_data['description'] ?? 'Task ' . ( $index + 1 ),
                    'estimated_seconds' => $task_data['estimated_seconds'] ?? $time_budget,
                    'depends_on'        => $task_data['depends_on'] ?? array(),
                ) );
            }
        }

        // If the LLM returned no tasks, create one with the full request.
        if ( empty( $tasks ) ) {
            $tasks[] = $this->create_task( array(
                'session_id'        => $session_id,
                'sequence_order'    => 0,
                'description'       => $user_message,
                'estimated_seconds' => $time_budget,
                'depends_on'        => array(),
            ) );
        }

        return array(
            'analysis' => $analysis,
            'tasks'    => $tasks,
        );
    }

    /**
     * Re-decompose a failed task into smaller subtasks.
     *
     * @param array  $task           The failed task.
     * @param string $tools_summary  Available tools summary.
     * @param int    $time_budget    Available seconds.
     * @return array The new subtasks.
     */
    public function redecompose_failed_task( array $task, string $tools_summary, int $time_budget = 25 ): array {
        $prompt = sprintf(
            "The following task has failed %d times:\n\nDescription: %s\n\nErrors:\n%s\n\nPlease break this task into smaller subtasks that are more likely to succeed within %d seconds each.",
            $task['retry_count'],
            $task['description'],
            $task['error'] ?? 'Unknown error',
            $time_budget
        );

        $system_prompt = $this->build_decomposition_prompt( $tools_summary, $time_budget );

        try {
            $plan = $this->llm_client->call_for_json( $system_prompt, $prompt );
        } catch ( \Throwable $e ) {
            return array();
        }

        $subtasks = array();
        if ( ! empty( $plan['tasks'] ) ) {
            // Cancel the original task.
            $this->update_task( (int) $task['id'], 'cancelled' );

            foreach ( $plan['tasks'] as $index => $task_data ) {
                $subtasks[] = $this->create_task( array(
                    'session_id'        => $task['session_id'],
                    'parent_task_id'    => $task['id'],
                    'sequence_order'    => ( (int) $task['sequence_order'] * 100 ) + $index,
                    'description'       => $task_data['description'] ?? 'Subtask ' . ( $index + 1 ),
                    'estimated_seconds' => $task_data['estimated_seconds'] ?? $time_budget,
                    'depends_on'        => $task_data['depends_on'] ?? array(),
                ) );
            }
        }

        return $subtasks;
    }

    /**
     * Build the system prompt used for task decomposition.
     *
     * @param string $tools_summary Available tools summary.
     * @param int    $time_budget   Seconds per task.
     * @return string
     */
    private function build_decomposition_prompt( string $tools_summary, int $time_budget ): string {
        return <<<PROMPT
You are a JSON API that plans WordPress administration tasks. You receive a user request and return a JSON task plan.

RULES:
- Your entire response must be a single valid JSON object. No text before or after.
- Do not explain, think aloud, or include any commentary. Output ONLY JSON.
- Simple requests (answering a question, checking a setting, reading info) = 1 task.
- Complex requests (build a plugin, redesign a theme) = multiple tasks.
- Each task must complete within {$time_budget} seconds of PHP execution time.
- Each task description must be self-contained with full context.
- Tasks are ordered by dependency. The "depends_on" array contains zero-based indices.

AVAILABLE TOOLS:
{$tools_summary}

REQUIRED OUTPUT FORMAT:
{"analysis":"Brief analysis","tasks":[{"description":"What to do","estimated_seconds":15,"depends_on":[]}]}
PROMPT;
    }
}

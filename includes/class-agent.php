<?php

defined( 'ABSPATH' ) || exit;

use WordPress\AiClient\Messages\DTO\Message;
use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Messages\Enums\MessageRoleEnum;
use WordPress\AiClient\Tools\DTO\FunctionResponse;

class MakeItSo_Agent {

    const MAX_ITERATIONS_PER_CYCLE = 50;
    const SAFETY_MARGIN_SECONDS    = 15;
    const MAX_RETRIES              = 3;

    /** @var MakeItSo_LLM_Client */
    private $llm_client;

    /** @var MakeItSo_Tool_Registry */
    private $tool_registry;

    /** @var MakeItSo_Task_Manager */
    private $task_manager;

    /** @var MakeItSo_Session_Manager */
    private $session_manager;

    /** @var MakeItSo_Snapshot_Manager */
    private $snapshot_manager;

    /** @var float */
    private $start_time;

    /** @var int */
    private $time_budget;

    /** @var int */
    private $current_task_id;

    public function __construct(
        MakeItSo_LLM_Client $llm_client,
        MakeItSo_Tool_Registry $tool_registry,
        MakeItSo_Task_Manager $task_manager,
        MakeItSo_Session_Manager $session_manager,
        MakeItSo_Snapshot_Manager $snapshot_manager
    ) {
        $this->llm_client       = $llm_client;
        $this->tool_registry    = $tool_registry;
        $this->task_manager     = $task_manager;
        $this->session_manager  = $session_manager;
        $this->snapshot_manager = $snapshot_manager;
    }

    /**
     * Run a single task execution cycle.
     *
     * @param int $task_id The task to execute.
     * @return array {
     *     @type string $status          'completed', 'needs_continuation', 'failed'
     *     @type array  $task            Updated task data.
     *     @type array  $new_messages    Messages generated during this cycle.
     *     @type int|null $next_task_id  Next runnable task ID (if current completed).
     * }
     */
    public function run_task( int $task_id ): array {
        $this->start_time     = microtime( true );
        $this->current_task_id = $task_id;
        $this->time_budget    = $this->calculate_time_budget();

        $task = $this->task_manager->get_task( $task_id );
        if ( ! $task ) {
            return array(
                'status'       => 'failed',
                'task'         => null,
                'new_messages' => array(),
                'next_task_id' => null,
            );
        }

        // Mark as running.
        $this->task_manager->update_task( $task_id, 'running' );

        $new_messages = array();

        try {
            // Restore or build initial conversation state.
            if ( ! empty( $task['state_snapshot'] ) ) {
                $state     = json_decode( $task['state_snapshot'], true );
                $messages  = $this->deserialize_messages( $state['messages'] );
                $iteration = $state['iteration'] ?? 0;
            } else {
                $messages  = $this->build_initial_messages( $task );
                $iteration = 0;
            }

            $system_prompt = $this->build_system_prompt( $task );
            $tools         = $this->tool_registry->to_function_declarations();

            // One LLM call per request cycle. After tool execution, save state
            // and return needs_continuation so the next LLM call gets a fresh
            // PHP request with a fresh execution timer.

            // Time check before LLM call.
            if ( $this->is_time_up() ) {
                return $this->pause_task( $task_id, $messages, $iteration, $new_messages );
            }

            // Call LLM.
            $result        = $this->llm_client->call( $system_prompt, $messages, $tools );
            $model_message = $result->toMessage();

            // Add model message to conversation.
            $messages[] = $model_message;

            // Persist model message to DB.
            $model_db_msg   = $this->persist_model_message( $task['session_id'], $model_message );
            $new_messages[] = $model_db_msg;

            // Check for function calls in the model's response.
            $function_calls = $this->extract_function_calls( $model_message );

            if ( ! empty( $function_calls ) ) {
                // Execute ALL tool calls from the model's response.
                // Each FunctionResponse goes in its own message (API requirement).
                foreach ( $function_calls as $fc ) {
                    $tool_name = $fc->getName();
                    $tool_args = $fc->getArgs();

                    if ( is_string( $tool_args ) ) {
                        $tool_args = json_decode( $tool_args, true ) ?: array();
                    }
                    if ( ! is_array( $tool_args ) ) {
                        $tool_args = array();
                    }

                    // Inject task_id for tools that need it (for snapshots).
                    $tool_args['_task_id'] = $task_id;

                    // Execute tool.
                    $tool_result = $this->tool_registry->execute( $tool_name, $tool_args );

                    // Log the tool call.
                    $this->task_manager->log_tool_call( $task_id, array(
                        'tool'      => $tool_name,
                        'args'      => $tool_args,
                        'result'    => $tool_result,
                        'timestamp' => current_time( 'mysql', true ),
                    ) );

                    // Build function response — must be a string for the API.
                    if ( isset( $tool_result['error'] ) ) {
                        $response_content = wp_json_encode( array( 'error' => $tool_result['error'] ) );
                    } else {
                        $raw = $tool_result['result'];
                        $response_content = is_string( $raw ) ? $raw : wp_json_encode( $raw );
                    }

                    $fr = new FunctionResponse(
                        $fc->getId() ?? $tool_name,
                        $tool_name,
                        $response_content
                    );

                    // One FunctionResponse per message.
                    $response_message = new Message(
                        MessageRoleEnum::user(),
                        array( new MessagePart( $fr ) )
                    );
                    $messages[] = $response_message;

                    // Persist to DB.
                    $tool_db_msg    = $this->persist_tool_response(
                        $task['session_id'],
                        array( $fc ),
                        array( new MessagePart( $fr ) )
                    );
                    $new_messages[] = $tool_db_msg;
                }

                $iteration++;

                // Save state and return — the frontend will fire a new request
                // for the next LLM call (to generate a response or request more tools).
                return $this->pause_task( $task_id, $messages, $iteration, $new_messages );
            }

            // No function calls — model returned a text response.
            try {
                $response_text = $result->toText();
            } catch ( \Throwable $e ) {
                $response_text = 'Task completed.';
                foreach ( $model_message->getParts() as $part ) {
                    if ( $part->getType()->value === 'text' && $part->getText() ) {
                        $response_text = $part->getText();
                        break;
                    }
                }
            }

            // Check if this is actually a completion or the LLM thinking out loud.
            // If the response contains future-intent phrases and we haven't hit the
            // iteration limit, treat it as a mid-task pause and continue.
            if ( $iteration < self::MAX_ITERATIONS_PER_CYCLE && $this->looks_like_planning( $response_text ) ) {
                $iteration++;
                return $this->pause_task( $task_id, $messages, $iteration, $new_messages );
            }

            // Mark task completed.
            $this->task_manager->update_task( $task_id, 'completed', array(
                'result'         => $response_text,
                'state_snapshot' => null,
            ) );

            $task = $this->task_manager->get_task( $task_id );

            // Find next runnable task.
            $next_task = $this->task_manager->get_next_runnable_task( (int) $task['session_id'] );

            return array(
                'status'       => 'completed',
                'task'         => $task,
                'new_messages' => $new_messages,
                'next_task_id' => $next_task ? (int) $next_task['id'] : null,
            );

        } catch ( \Throwable $e ) {
            return $this->fail_task( $task_id, $e->getMessage(), $new_messages, $task );
        }
    }

    /**
     * Detect if a text response is the LLM planning rather than reporting completion.
     *
     * If the LLM says "Let me create..." or "I need to..." instead of actually
     * calling tools, we should continue the task rather than mark it complete.
     *
     * @param string $text The model's text response.
     * @return bool True if this looks like planning/thinking, not a completion.
     */
    private function looks_like_planning( string $text ): bool {
        $planning_patterns = array(
            '/\blet me\b/i',
            '/\bI need to\b/i',
            '/\bI will\b/i',
            '/\bI\'ll\b/i',
            '/\bnow I (?:should|can|must|want to|have to)\b/i',
            '/\bI\'m going to\b/i',
            '/\blet\'s\b/i',
            '/\bnext(?:,| I| step)\b/i',
            '/\bfirst(?:,| I| let)\b/i',
        );

        foreach ( $planning_patterns as $pattern ) {
            if ( preg_match( $pattern, $text ) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Calculate the time budget for this execution cycle.
     *
     * @return int Seconds available for the agent loop.
     */
    private function calculate_time_budget(): int {
        $max_time = (int) ini_get( 'max_execution_time' );
        if ( $max_time <= 0 ) {
            // No limit (CLI or set to 0) — use a generous default.
            $max_time = 300;
        }
        return max( 10, $max_time - self::SAFETY_MARGIN_SECONDS );
    }

    /**
     * Check if we've exceeded the time budget.
     *
     * @return bool
     */
    private function is_time_up(): bool {
        $elapsed = microtime( true ) - $this->start_time;
        return $elapsed >= $this->time_budget;
    }

    /**
     * Pause a task by serializing state.
     */
    private function pause_task( int $task_id, array $messages, int $iteration, array $new_messages ): array {
        $state = wp_json_encode( array(
            'messages'  => $this->serialize_messages( $messages ),
            'iteration' => $iteration,
        ) );

        $this->task_manager->update_task( $task_id, 'running', array(
            'state_snapshot' => $state,
        ) );

        $task = $this->task_manager->get_task( $task_id );

        return array(
            'status'       => 'needs_continuation',
            'task'         => $task,
            'new_messages' => $new_messages,
            'next_task_id' => null,
        );
    }

    /**
     * Handle a task failure.
     */
    private function fail_task( int $task_id, string $error, array $new_messages, array $task ): array {
        $retry_count = (int) ( $task['retry_count'] ?? 0 );

        // Check if we should re-decompose after 2 failures.
        if ( $retry_count >= 2 ) {
            $subtasks = $this->task_manager->redecompose_failed_task(
                $task,
                $this->tool_registry->get_tools_summary(),
                $this->calculate_time_budget()
            );

            if ( ! empty( $subtasks ) ) {
                $this->task_manager->update_task( $task_id, 'cancelled', array(
                    'error' => $error . ' (re-decomposed into subtasks)',
                ) );

                $task = $this->task_manager->get_task( $task_id );

                return array(
                    'status'       => 'redecomposed',
                    'task'         => $task,
                    'new_messages' => $new_messages,
                    'next_task_id' => ! empty( $subtasks ) ? (int) $subtasks[0]['id'] : null,
                );
            }
        }

        $this->task_manager->update_task( $task_id, 'failed', array(
            'error'          => $error,
            'retry_count'    => $retry_count + 1,
            'state_snapshot' => null,
        ) );

        $task = $this->task_manager->get_task( $task_id );

        return array(
            'status'       => 'failed',
            'task'         => $task,
            'new_messages' => $new_messages,
            'next_task_id' => null,
        );
    }

    /**
     * Retry a failed task with error context.
     *
     * @param int $task_id Task ID.
     * @return array Same as run_task().
     */
    public function retry_task( int $task_id ): array {
        $task = $this->task_manager->get_task( $task_id );
        if ( ! $task || 'failed' !== $task['status'] ) {
            return array(
                'status'       => 'failed',
                'task'         => $task,
                'new_messages' => array(),
                'next_task_id' => null,
            );
        }

        if ( (int) $task['retry_count'] >= self::MAX_RETRIES ) {
            return array(
                'status'       => 'failed',
                'task'         => $task,
                'new_messages' => array(),
                'next_task_id' => null,
                'message'      => 'Max retries reached.',
            );
        }

        // Reset state and re-run.
        $this->task_manager->update_task( $task_id, 'pending', array(
            'state_snapshot' => null,
            'error'          => null,
        ) );

        return $this->run_task( $task_id );
    }

    // -------------------------------------------------------------------------
    // Message Building
    // -------------------------------------------------------------------------

    /**
     * Build the initial message array for a new task.
     */
    private function build_initial_messages( array $task ): array {
        $parts = array();

        // Include previous task results for continuity.
        $context = $this->get_previous_task_context( $task );
        if ( $context ) {
            $parts[] = new MessagePart( $context . "\n\nCurrent task: " . $task['description'] );
        } else {
            $parts[] = new MessagePart( $task['description'] );
        }

        // If task was previously attempted and failed, include error context.
        if ( (int) $task['retry_count'] > 0 && ! empty( $task['error'] ) ) {
            $parts[] = new MessagePart(
                sprintf(
                    "\n\nIMPORTANT: A previous attempt at this task failed with error: %s\nPlease try a different approach.",
                    $task['error']
                )
            );
        }

        return array(
            new Message( MessageRoleEnum::user(), $parts ),
        );
    }

    /**
     * Build the system prompt for task execution.
     */
    private function build_system_prompt( array $task ): string {
        global $wp_version;

        $active_theme   = wp_get_theme()->get( 'Name' );
        $active_plugins = implode( ', ', array_map( function ( $p ) {
            $data = get_plugin_data( WP_PLUGIN_DIR . '/' . $p, false, false );
            return $data['Name'] ?? $p;
        }, array_keys( get_option( 'active_plugins', array() ) ) ) );

        $allowed_paths = implode( ', ', array(
            WP_CONTENT_DIR,
            ABSPATH . 'wp-config.php (READ ONLY)',
        ) );

        $memory = $this->build_agent_memory();

        $prompt = <<<PROMPT
You are MakeItSo, an AI agent operating within a WordPress installation. You are executing a specific task.

ENVIRONMENT:
- WordPress version: {$wp_version}
- PHP version: {$_SERVER['SERVER_SOFTWARE']}
- Active theme: {$active_theme}
- Active plugins: {$active_plugins}
- WordPress root: {ABSPATH}
- Content directory: {WP_CONTENT_DIR}
- Site URL: {site_url()}
- Database prefix: {$GLOBALS['wpdb']->prefix}

CRITICAL BEHAVIOR:
- You MUST use tool calls to accomplish work. NEVER respond with only text describing what you plan to do.
- If you need to create a file, call the file_write tool. If you need to create a page, call post_crud. Always ACT, never just describe.
- A text-only response means the task is FINISHED. Only respond with text when you have completed ALL the work and are summarizing what was done.
- If you still have work to do, you MUST make tool calls. Do not say "Let me..." or "I need to..." or "Now I will..." — just call the tools.

RULES:
1. Execute the task using the available tools. Be methodical and precise.
2. Before modifying any file, read it first to understand its current state.
3. Before modifying database values, check current values first.
4. If a tool call fails, analyze the error and try a different approach.
5. When writing PHP code, follow WordPress coding standards (tabs for indentation, Yoda conditions, etc.).
6. NEVER modify core WordPress files in wp-includes/ or wp-admin/.
7. NEVER modify wp-config.php.
8. File operations are restricted to: {$allowed_paths}
9. When done, respond with a past-tense summary of what was accomplished (e.g. "Created the contact page with...").
10. If you cannot complete the task, explain why clearly.
11. Do not make unnecessary changes. Be precise and minimal.
12. When creating plugins, always include a proper plugin header.
13. When creating themes, always include a proper style.css header and basic templates.
14. To install themes or plugins from WordPress.org, use the theme/plugin_generate tools with the "install" action. NEVER create helper plugins to download or install themes/plugins.
PROMPT;

        if ( $memory ) {
            $prompt .= "\n\nAGENT MEMORY — your previous actions on this site:\n" . $memory;
        }

        return $prompt;
    }

    /**
     * Get summaries of previously completed tasks in this session for context.
     */
    private function get_previous_task_context( array $current_task ): string {
        $tasks = $this->task_manager->get_tasks_for_session( (int) $current_task['session_id'] );

        $completed = array();
        foreach ( $tasks as $t ) {
            if ( (int) $t['id'] === (int) $current_task['id'] ) {
                break; // Only tasks before the current one.
            }
            if ( 'completed' === $t['status'] && ! empty( $t['result'] ) ) {
                $completed[] = sprintf( '- %s: %s', $t['description'], $t['result'] );
            }
        }

        if ( empty( $completed ) ) {
            return '';
        }

        return "Previous completed tasks in this session:\n" . implode( "\n", $completed );
    }

    /**
     * Build a memory summary of all agent actions on this site.
     *
     * Queries completed tasks and snapshots to give the agent awareness of
     * what it has previously done — plugins created, files modified, options
     * changed, themes installed, etc.
     */
    public function build_agent_memory(): string {
        global $wpdb;

        $sections = array();

        // 1. Plugins created by the agent (file snapshots in wp-content/plugins/).
        $plugins_dir  = WP_PLUGIN_DIR . '/';
        $agent_files  = $wpdb->get_col( $wpdb->prepare(
            "SELECT DISTINCT reference FROM {$wpdb->prefix}makeitso_snapshots
             WHERE snapshot_type = 'file' AND reference LIKE %s",
            $wpdb->esc_like( $plugins_dir ) . '%'
        ) );

        $agent_plugins = array();
        foreach ( $agent_files as $path ) {
            $relative = substr( $path, strlen( $plugins_dir ) );
            $slug     = explode( '/', $relative )[0];
            if ( $slug && 'makeitso' !== $slug ) {
                $agent_plugins[ $slug ] = true;
            }
        }

        if ( ! empty( $agent_plugins ) ) {
            $active = get_option( 'active_plugins', array() );
            $lines  = array();
            foreach ( array_keys( $agent_plugins ) as $slug ) {
                $is_active  = false;
                $exists     = is_dir( $plugins_dir . $slug );
                foreach ( $active as $pf ) {
                    if ( strpos( $pf, $slug . '/' ) === 0 || $pf === $slug . '.php' ) {
                        $is_active = true;
                        break;
                    }
                }
                $status  = ! $exists ? 'deleted/rolled back' : ( $is_active ? 'active' : 'inactive' );
                $lines[] = "  - {$slug} ({$status})";
            }
            $sections[] = "Plugins you created:\n" . implode( "\n", $lines );
        }

        // 2. Theme files modified by the agent.
        $themes_dir   = get_theme_root() . '/';
        $theme_files  = $wpdb->get_col( $wpdb->prepare(
            "SELECT DISTINCT reference FROM {$wpdb->prefix}makeitso_snapshots
             WHERE snapshot_type = 'file' AND reference LIKE %s",
            $wpdb->esc_like( $themes_dir ) . '%'
        ) );

        if ( ! empty( $theme_files ) ) {
            $theme_slugs = array();
            foreach ( $theme_files as $path ) {
                $relative = substr( $path, strlen( $themes_dir ) );
                $slug     = explode( '/', $relative )[0];
                if ( $slug ) {
                    $theme_slugs[ $slug ] = true;
                }
            }
            $lines = array();
            foreach ( array_keys( $theme_slugs ) as $slug ) {
                $theme  = wp_get_theme( $slug );
                $status = $theme->exists() ? ( get_stylesheet() === $slug ? 'active' : 'installed' ) : 'removed';
                $lines[] = "  - {$slug} ({$status})";
            }
            $sections[] = "Themes you modified or installed:\n" . implode( "\n", $lines );
        }

        // 3. Options modified by the agent (excluding internal WP ones from theme switching).
        $skip_options  = array( 'active_plugins', 'stylesheet', 'template', 'current_theme' );
        $placeholders  = implode( ',', array_fill( 0, count( $skip_options ), '%s' ) );
        $changed_opts  = $wpdb->get_col( $wpdb->prepare(
            "SELECT DISTINCT reference FROM {$wpdb->prefix}makeitso_snapshots
             WHERE snapshot_type = 'option' AND reference NOT IN ({$placeholders})",
            ...$skip_options
        ) );

        if ( ! empty( $changed_opts ) ) {
            $lines = array();
            foreach ( $changed_opts as $opt ) {
                $lines[] = "  - {$opt}";
            }
            $sections[] = "Options you modified:\n" . implode( "\n", $lines );
        }

        // 4. Recent completed tasks (last 20 across all sessions).
        $recent_tasks = $wpdb->get_results(
            "SELECT description, result, completed_at, status
             FROM {$wpdb->prefix}makeitso_tasks
             WHERE status IN ('completed', 'failed', 'cancelled')
             ORDER BY id DESC
             LIMIT 20",
            ARRAY_A
        );

        if ( ! empty( $recent_tasks ) ) {
            $lines = array();
            foreach ( array_reverse( $recent_tasks ) as $t ) {
                $result  = $t['result'] ? ' → ' . wp_trim_words( $t['result'], 20, '...' ) : '';
                $status  = $t['status'] !== 'completed' ? " [{$t['status']}]" : '';
                $lines[] = "  - {$t['description']}{$status}{$result}";
            }
            $sections[] = "Recent task history:\n" . implode( "\n", $lines );
        }

        return implode( "\n\n", $sections );
    }

    // -------------------------------------------------------------------------
    // Message Persistence
    // -------------------------------------------------------------------------

    /**
     * Persist a model message (potentially with tool calls) to the DB.
     */
    private function persist_model_message( int $session_id, Message $model_message ): array {
        $content    = null;
        $tool_calls = array();

        foreach ( $model_message->getParts() as $part ) {
            if ( $part->getType()->value === 'text' && $part->getText() ) {
                $content = $part->getText();
            } elseif ( $part->getType()->value === 'function_call' && $part->getFunctionCall() ) {
                $tool_calls[] = $part->getFunctionCall()->toArray();
            }
        }

        return $this->session_manager->add_message(
            $session_id,
            'model',
            $content,
            ! empty( $tool_calls ) ? $tool_calls : null
        );
    }

    /**
     * Persist tool responses to the DB.
     *
     * @param int              $session_id     Session ID.
     * @param array            $function_calls The FunctionCall objects.
     * @param MessagePart[]    $response_parts The response MessageParts.
     * @return array The created message row.
     */
    private function persist_tool_response( int $session_id, array $function_calls, array $response_parts ): array {
        $tool_results = array();

        foreach ( $response_parts as $part ) {
            $fr = $part->getFunctionResponse();
            if ( $fr ) {
                $tool_results[] = $fr->toArray();
            }
        }

        return $this->session_manager->add_message(
            $session_id,
            'user',
            null,
            null,
            ! empty( $tool_results ) ? $tool_results : null
        );
    }

    // -------------------------------------------------------------------------
    // Message Serialization (for state_snapshot)
    // -------------------------------------------------------------------------

    /**
     * Extract FunctionCall objects from a model message.
     *
     * @param Message $message The model's response message.
     * @return \WordPress\AiClient\Tools\DTO\FunctionCall[]
     */
    private function extract_function_calls( Message $message ): array {
        $calls = array();
        foreach ( $message->getParts() as $part ) {
            if ( $part->getType()->value === 'function_call' && $part->getFunctionCall() ) {
                $calls[] = $part->getFunctionCall();
            }
        }
        return $calls;
    }

    /**
     * Serialize Message objects to a JSON-safe array.
     *
     * @param Message[] $messages Array of Message objects.
     * @return array
     */
    private function serialize_messages( array $messages ): array {
        $serialized = array();
        foreach ( $messages as $msg ) {
            $parts = array();
            foreach ( $msg->getParts() as $part ) {
                $parts[] = $part->toArray();
            }
            $serialized[] = array(
                'role'  => $msg->getRole()->value,
                'parts' => $parts,
            );
        }
        return $serialized;
    }

    /**
     * Deserialize Message objects from a JSON-safe array.
     *
     * @param array $data Serialized messages.
     * @return Message[]
     */
    private function deserialize_messages( array $data ): array {
        $messages = array();
        foreach ( $data as $msg_data ) {
            $role  = $msg_data['role'] === 'model' ? MessageRoleEnum::model() : MessageRoleEnum::user();
            $parts = array();
            foreach ( $msg_data['parts'] as $part_data ) {
                $parts[] = MessagePart::fromArray( $part_data );
            }
            $messages[] = new Message( $role, $parts );
        }
        return $messages;
    }
}

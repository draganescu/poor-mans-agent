<?php

defined( 'ABSPATH' ) || exit;

class MakeItSo_REST_API {

    /** @var MakeItSo_Agent */
    private $agent;

    /** @var MakeItSo_Session_Manager */
    private $session_manager;

    /** @var MakeItSo_Task_Manager */
    private $task_manager;

    /** @var MakeItSo_Snapshot_Manager */
    private $snapshot_manager;

    public function __construct(
        MakeItSo_Agent $agent,
        MakeItSo_Session_Manager $session_manager,
        MakeItSo_Task_Manager $task_manager,
        MakeItSo_Snapshot_Manager $snapshot_manager
    ) {
        $this->agent            = $agent;
        $this->session_manager  = $session_manager;
        $this->task_manager     = $task_manager;
        $this->snapshot_manager = $snapshot_manager;
    }

    /**
     * Register all REST routes.
     */
    public function register_routes() {
        $namespace = 'makeitso/v1';

        // Sessions.
        register_rest_route( $namespace, '/sessions', array(
            array(
                'methods'             => 'GET',
                'callback'            => array( $this, 'list_sessions' ),
                'permission_callback' => array( $this, 'check_permission' ),
            ),
            array(
                'methods'             => 'POST',
                'callback'            => array( $this, 'create_session' ),
                'permission_callback' => array( $this, 'check_permission' ),
                'args'                => array(
                    'title' => array(
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                        'default'           => '',
                    ),
                ),
            ),
        ) );

        register_rest_route( $namespace, '/sessions/(?P<id>\d+)', array(
            array(
                'methods'             => 'GET',
                'callback'            => array( $this, 'get_session' ),
                'permission_callback' => array( $this, 'check_permission' ),
            ),
            array(
                'methods'             => 'DELETE',
                'callback'            => array( $this, 'archive_session' ),
                'permission_callback' => array( $this, 'check_permission' ),
            ),
        ) );

        // Messages.
        register_rest_route( $namespace, '/sessions/(?P<id>\d+)/messages', array(
            array(
                'methods'             => 'GET',
                'callback'            => array( $this, 'get_messages' ),
                'permission_callback' => array( $this, 'check_permission' ),
            ),
            array(
                'methods'             => 'POST',
                'callback'            => array( $this, 'send_message' ),
                'permission_callback' => array( $this, 'check_permission' ),
                'args'                => array(
                    'content' => array(
                        'type'     => 'string',
                        'required' => true,
                    ),
                ),
            ),
        ) );

        // Tasks.
        register_rest_route( $namespace, '/sessions/(?P<id>\d+)/tasks', array(
            'methods'             => 'GET',
            'callback'            => array( $this, 'get_tasks' ),
            'permission_callback' => array( $this, 'check_permission' ),
        ) );

        register_rest_route( $namespace, '/tasks/(?P<id>\d+)/run', array(
            'methods'             => 'POST',
            'callback'            => array( $this, 'run_task' ),
            'permission_callback' => array( $this, 'check_permission' ),
        ) );

        register_rest_route( $namespace, '/tasks/(?P<id>\d+)/retry', array(
            'methods'             => 'POST',
            'callback'            => array( $this, 'retry_task' ),
            'permission_callback' => array( $this, 'check_permission' ),
        ) );

        register_rest_route( $namespace, '/sessions/(?P<id>\d+)/run-all', array(
            'methods'             => 'POST',
            'callback'            => array( $this, 'run_all' ),
            'permission_callback' => array( $this, 'check_permission' ),
        ) );

        register_rest_route( $namespace, '/tasks/(?P<id>\d+)/cancel', array(
            'methods'             => 'POST',
            'callback'            => array( $this, 'cancel_task' ),
            'permission_callback' => array( $this, 'check_permission' ),
        ) );

        // Snapshots / Rollback.
        register_rest_route( $namespace, '/tasks/(?P<id>\d+)/snapshots', array(
            'methods'             => 'GET',
            'callback'            => array( $this, 'get_snapshots' ),
            'permission_callback' => array( $this, 'check_permission' ),
        ) );

        register_rest_route( $namespace, '/tasks/(?P<id>\d+)/rollback', array(
            'methods'             => 'POST',
            'callback'            => array( $this, 'rollback_task' ),
            'permission_callback' => array( $this, 'check_permission' ),
        ) );
    }

    /**
     * Permission check: must have manage_makeitso capability.
     */
    public function check_permission(): bool {
        return current_user_can( 'manage_makeitso' );
    }

    // -------------------------------------------------------------------------
    // Sessions
    // -------------------------------------------------------------------------

    public function list_sessions( WP_REST_Request $request ) {
        $sessions = $this->session_manager->list_sessions( get_current_user_id() );
        return rest_ensure_response( $sessions );
    }

    public function create_session( WP_REST_Request $request ) {
        $title   = $request->get_param( 'title' ) ?: 'New Chat';
        $session = $this->session_manager->create_session( get_current_user_id(), $title );
        return rest_ensure_response( $session );
    }

    public function get_session( WP_REST_Request $request ) {
        $session = $this->session_manager->get_session( (int) $request['id'] );

        if ( ! $session ) {
            return new WP_Error( 'not_found', 'Session not found.', array( 'status' => 404 ) );
        }

        return rest_ensure_response( $session );
    }

    public function archive_session( WP_REST_Request $request ) {
        $session = $this->session_manager->get_session( (int) $request['id'] );

        if ( ! $session ) {
            return new WP_Error( 'not_found', 'Session not found.', array( 'status' => 404 ) );
        }

        $this->session_manager->archive_session( (int) $request['id'] );

        return rest_ensure_response( array( 'success' => true ) );
    }

    // -------------------------------------------------------------------------
    // Messages
    // -------------------------------------------------------------------------

    public function get_messages( WP_REST_Request $request ) {
        $session_id = (int) $request['id'];
        $messages   = $this->session_manager->get_messages( $session_id );
        return rest_ensure_response( $messages );
    }

    /**
     * Handle a user message: store it, run decomposition, return tasks.
     */
    public function send_message( WP_REST_Request $request ) {
        $session_id = (int) $request['id'];
        $content    = $request->get_param( 'content' );

        $session = $this->session_manager->get_session( $session_id );
        if ( ! $session ) {
            return new WP_Error( 'not_found', 'Session not found.', array( 'status' => 404 ) );
        }

        // Store user message.
        $user_message = $this->session_manager->add_message( $session_id, 'user', $content );

        // Auto-title the session from first message.
        if ( 'New Chat' === $session['title'] ) {
            $title = mb_substr( $content, 0, 80 );
            $this->session_manager->update_session_title( $session_id, $title );
        }

        $this->session_manager->touch_session( $session_id );

        // Calculate time budget for tasks.
        $max_time    = (int) ini_get( 'max_execution_time' );
        $time_budget = ( $max_time > 0 ) ? max( 10, $max_time - 15 ) : 60;

        // Get tools summary for the decomposition prompt.
        $tools_summary = MakeItSo::instance()->tool_registry()->get_tools_summary();

        // Build memory context so decomposition knows about previous agent actions.
        $memory          = $this->agent->build_agent_memory();
        $decompose_input = $content;
        if ( $memory ) {
            $decompose_input = "CONTEXT — previous agent actions on this site:\n{$memory}\n\nUSER REQUEST:\n{$content}";
        }

        // Run decomposition.
        try {
            $result = $this->task_manager->decompose(
                $session_id,
                $decompose_input,
                $tools_summary,
                $time_budget
            );
        } catch ( \Throwable $e ) {
            // If decomposition completely fails, store an error message.
            $model_message = $this->session_manager->add_message(
                $session_id,
                'model',
                'I encountered an error while planning: ' . $e->getMessage() . '. Please check your AI credentials under Settings > AI Credentials.'
            );

            return rest_ensure_response( array(
                'user_message'  => $user_message,
                'model_message' => $model_message,
                'tasks'         => array(),
            ) );
        }

        // Store the model's analysis as a message.
        $model_message = $this->session_manager->add_message(
            $session_id,
            'model',
            $result['analysis']
        );

        return rest_ensure_response( array(
            'user_message'  => $user_message,
            'model_message' => $model_message,
            'tasks'         => $result['tasks'],
        ) );
    }

    // -------------------------------------------------------------------------
    // Tasks
    // -------------------------------------------------------------------------

    public function get_tasks( WP_REST_Request $request ) {
        $session_id = (int) $request['id'];
        $tasks      = $this->task_manager->get_tasks_for_session( $session_id );
        return rest_ensure_response( $tasks );
    }

    public function run_task( WP_REST_Request $request ) {
        $task_id = (int) $request['id'];

        $task = $this->task_manager->get_task( $task_id );
        if ( ! $task ) {
            return new WP_Error( 'not_found', 'Task not found.', array( 'status' => 404 ) );
        }

        if ( ! in_array( $task['status'], array( 'pending', 'running' ), true ) ) {
            return new WP_Error( 'invalid_status', 'Task cannot be run in its current state.', array( 'status' => 400 ) );
        }

        $result = $this->agent->run_task( $task_id );

        return rest_ensure_response( $result );
    }

    public function retry_task( WP_REST_Request $request ) {
        $task_id = (int) $request['id'];

        $task = $this->task_manager->get_task( $task_id );
        if ( ! $task ) {
            return new WP_Error( 'not_found', 'Task not found.', array( 'status' => 404 ) );
        }

        if ( 'failed' !== $task['status'] ) {
            return new WP_Error( 'invalid_status', 'Only failed tasks can be retried.', array( 'status' => 400 ) );
        }

        $result = $this->agent->retry_task( $task_id );

        return rest_ensure_response( $result );
    }

    public function run_all( WP_REST_Request $request ) {
        $session_id = (int) $request['id'];

        $task = $this->task_manager->get_next_runnable_task( $session_id );
        if ( ! $task ) {
            return rest_ensure_response( array(
                'status'       => 'no_tasks',
                'task'         => null,
                'new_messages' => array(),
                'next_task_id' => null,
            ) );
        }

        $result = $this->agent->run_task( (int) $task['id'] );

        // If the task completed and there are more, include next task ID.
        if ( 'completed' === $result['status'] && ! $result['next_task_id'] ) {
            $next = $this->task_manager->get_next_runnable_task( $session_id );
            if ( $next ) {
                $result['next_task_id'] = (int) $next['id'];
            }
        }

        return rest_ensure_response( $result );
    }

    public function cancel_task( WP_REST_Request $request ) {
        $task_id = (int) $request['id'];

        $task = $this->task_manager->get_task( $task_id );
        if ( ! $task ) {
            return new WP_Error( 'not_found', 'Task not found.', array( 'status' => 404 ) );
        }

        $this->task_manager->update_task( $task_id, 'cancelled' );

        return rest_ensure_response( array( 'success' => true ) );
    }

    // -------------------------------------------------------------------------
    // Snapshots / Rollback
    // -------------------------------------------------------------------------

    public function get_snapshots( WP_REST_Request $request ) {
        $task_id   = (int) $request['id'];
        $snapshots = $this->snapshot_manager->get_snapshots_for_task( $task_id );
        return rest_ensure_response( $snapshots );
    }

    public function rollback_task( WP_REST_Request $request ) {
        $task_id = (int) $request['id'];

        $task = $this->task_manager->get_task( $task_id );
        if ( ! $task ) {
            return new WP_Error( 'not_found', 'Task not found.', array( 'status' => 404 ) );
        }

        $results = $this->snapshot_manager->rollback_task( $task_id );

        return rest_ensure_response( array(
            'success'    => true,
            'task_id'    => $task_id,
            'operations' => $results,
        ) );
    }
}

<?php

defined( 'ABSPATH' ) || exit;

class MakeItSo {

    /** @var MakeItSo|null */
    private static $instance = null;

    /** @var MakeItSo_Tool_Registry */
    private $tool_registry;

    /** @var MakeItSo_Snapshot_Manager */
    private $snapshot_manager;

    /** @var MakeItSo_Session_Manager */
    private $session_manager;

    /** @var MakeItSo_Task_Manager */
    private $task_manager;

    /** @var MakeItSo_LLM_Client */
    private $llm_client;

    /** @var MakeItSo_Agent */
    private $agent;

    /** @var MakeItSo_Admin_Page */
    private $admin_page;

    /** @var MakeItSo_REST_API */
    private $rest_api;

    /**
     * Get the singleton instance.
     */
    public static function instance() {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {}

    /**
     * Initialize the plugin.
     */
    public function init() {
        $this->load_dependencies();
        $this->maybe_upgrade_db();

        // LLM API calls can take 60-120s. Set timeout at the WordPress HTTP level
        // to guarantee it applies regardless of wp-ai-client internals.
        add_filter( 'http_request_args', function ( $args, $url ) {
            $ai_hosts = array(
                'api.anthropic.com',
                'api.openai.com',
                'generativelanguage.googleapis.com',
            );
            $host = wp_parse_url( $url, PHP_URL_HOST );
            if ( in_array( $host, $ai_hosts, true ) ) {
                $args['timeout'] = 120;
            }
            return $args;
        }, 10, 2 );

        // Install the recovery mu-plugin (safety net for agent-created plugins).
        MakeItSo_Recovery::install();

        $this->snapshot_manager = new MakeItSo_Snapshot_Manager();
        $this->tool_registry   = new MakeItSo_Tool_Registry();
        $this->session_manager = new MakeItSo_Session_Manager();
        $this->llm_client      = new MakeItSo_LLM_Client();
        $this->task_manager    = new MakeItSo_Task_Manager( $this->llm_client );
        $this->agent           = new MakeItSo_Agent(
            $this->llm_client,
            $this->tool_registry,
            $this->task_manager,
            $this->session_manager,
            $this->snapshot_manager
        );

        $this->register_tools();

        $this->admin_page = new MakeItSo_Admin_Page();
        $this->rest_api   = new MakeItSo_REST_API(
            $this->agent,
            $this->session_manager,
            $this->task_manager,
            $this->snapshot_manager
        );

        add_action( 'admin_menu', array( $this->admin_page, 'register_menu' ) );
        add_action( 'admin_enqueue_scripts', array( $this->admin_page, 'enqueue_assets' ) );
        add_action( 'rest_api_init', array( $this->rest_api, 'register_routes' ) );
    }

    /**
     * Load all class files.
     */
    private function load_dependencies() {
        $dir = MAKEITSO_PLUGIN_DIR . 'includes/';

        require_once $dir . 'interface-tool.php';
        require_once $dir . 'class-snapshot-manager.php';
        require_once $dir . 'class-tool-registry.php';
        require_once $dir . 'class-session-manager.php';
        require_once $dir . 'class-llm-client.php';
        require_once $dir . 'class-task-manager.php';
        require_once $dir . 'class-agent.php';
        require_once $dir . 'class-recovery.php';
        require_once $dir . 'admin/class-admin-page.php';
        require_once $dir . 'admin/class-rest-api.php';

        // Tools.
        $tools_dir = $dir . 'tools/';
        require_once $tools_dir . 'class-tool-file-read.php';
        require_once $tools_dir . 'class-tool-file-write.php';
        require_once $tools_dir . 'class-tool-db-query.php';
        require_once $tools_dir . 'class-tool-wp-option.php';
        require_once $tools_dir . 'class-tool-post-crud.php';
        require_once $tools_dir . 'class-tool-theme.php';
        require_once $tools_dir . 'class-tool-plugin-generate.php';
        require_once $tools_dir . 'class-tool-http-request.php';
        require_once $tools_dir . 'class-tool-wp-cli.php';
        require_once $tools_dir . 'class-tool-settings.php';
    }

    /**
     * Register all built-in tools.
     */
    private function register_tools() {
        $this->tool_registry->register( new MakeItSo_Tool_File_Read() );
        $this->tool_registry->register( new MakeItSo_Tool_File_Write( $this->snapshot_manager ) );
        $this->tool_registry->register( new MakeItSo_Tool_DB_Query() );
        $this->tool_registry->register( new MakeItSo_Tool_WP_Option( $this->snapshot_manager ) );
        $this->tool_registry->register( new MakeItSo_Tool_Post_CRUD( $this->snapshot_manager ) );
        $this->tool_registry->register( new MakeItSo_Tool_Theme( $this->snapshot_manager ) );
        $this->tool_registry->register( new MakeItSo_Tool_Plugin_Generate( $this->snapshot_manager ) );
        $this->tool_registry->register( new MakeItSo_Tool_HTTP_Request() );
        $this->tool_registry->register( new MakeItSo_Tool_WP_CLI() );
        $this->tool_registry->register( new MakeItSo_Tool_Settings( $this->snapshot_manager ) );
    }

    /**
     * Run DB migrations if version changed.
     */
    private function maybe_upgrade_db() {
        $installed_version = get_option( 'makeitso_db_version', '0' );
        if ( version_compare( $installed_version, MAKEITSO_DB_VERSION, '<' ) ) {
            MakeItSo_Activator::activate();
        }
    }

    /**
     * Get a manager instance.
     */
    public function agent() {
        return $this->agent;
    }

    public function session_manager() {
        return $this->session_manager;
    }

    public function task_manager() {
        return $this->task_manager;
    }

    public function tool_registry() {
        return $this->tool_registry;
    }

    public function snapshot_manager() {
        return $this->snapshot_manager;
    }
}

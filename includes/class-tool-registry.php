<?php

defined( 'ABSPATH' ) || exit;

use WordPress\AiClient\Tools\DTO\FunctionDeclaration;

class MakeItSo_Tool_Registry {

    /** @var MakeItSo_Tool_Interface[] */
    private $tools = array();

    /**
     * Register a tool.
     *
     * @param MakeItSo_Tool_Interface $tool The tool instance.
     */
    public function register( MakeItSo_Tool_Interface $tool ): void {
        $this->tools[ $tool->get_name() ] = $tool;
    }

    /**
     * Get a tool by name.
     *
     * @param string $name Tool name.
     * @return MakeItSo_Tool_Interface|null
     */
    public function get( string $name ): ?MakeItSo_Tool_Interface {
        return $this->tools[ $name ] ?? null;
    }

    /**
     * Get all registered tools.
     *
     * @return MakeItSo_Tool_Interface[]
     */
    public function get_all(): array {
        return $this->tools;
    }

    /**
     * Convert available tools to FunctionDeclaration objects for the LLM prompt builder.
     *
     * @return FunctionDeclaration[]
     */
    public function to_function_declarations(): array {
        $declarations = array();
        foreach ( $this->tools as $tool ) {
            if ( $tool->is_available() ) {
                $declarations[] = new FunctionDeclaration(
                    $tool->get_name(),
                    $tool->get_description(),
                    $tool->get_parameters_schema()
                );
            }
        }
        return $declarations;
    }

    /**
     * Get a summary of available tools for use in system prompts.
     *
     * @return string
     */
    public function get_tools_summary(): string {
        $lines = array();
        foreach ( $this->tools as $tool ) {
            if ( $tool->is_available() ) {
                $lines[] = sprintf( '- %s: %s', $tool->get_name(), $tool->get_description() );
            }
        }
        return implode( "\n", $lines );
    }

    /**
     * Execute a tool by name with given arguments.
     *
     * @param string $name Tool name.
     * @param array  $args Arguments from the LLM function call.
     * @return array Contains 'result' or 'error' key.
     */
    public function execute( string $name, array $args ): array {
        $tool = $this->get( $name );

        if ( ! $tool ) {
            return array( 'error' => "Unknown tool: {$name}" );
        }

        if ( ! $tool->is_available() ) {
            return array( 'error' => "Tool not available in this environment: {$name}" );
        }

        try {
            $result = $tool->execute( $args );
            return array( 'result' => $result );
        } catch ( \Throwable $e ) {
            return array( 'error' => $e->getMessage() );
        }
    }
}

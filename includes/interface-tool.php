<?php

defined( 'ABSPATH' ) || exit;

interface MakeItSo_Tool_Interface {

    /**
     * Get the tool name (used as the function name in LLM calls).
     *
     * @return string
     */
    public function get_name(): string;

    /**
     * Get a human-readable description of what this tool does.
     *
     * @return string
     */
    public function get_description(): string;

    /**
     * Get the JSON Schema for the tool's parameters.
     *
     * @return array
     */
    public function get_parameters_schema(): array;

    /**
     * Execute the tool with the given arguments.
     *
     * @param array $args The arguments from the LLM function call.
     * @return mixed The result to send back to the LLM.
     */
    public function execute( array $args );

    /**
     * Check if this tool is available in the current environment.
     *
     * @return bool
     */
    public function is_available(): bool;
}

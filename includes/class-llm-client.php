<?php

defined( 'ABSPATH' ) || exit;

use WordPress\AiClient\AiClient;
use WordPress\AiClient\Messages\DTO\Message;
use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Messages\Enums\MessageRoleEnum;
use WordPress\AiClient\Tools\DTO\FunctionDeclaration;
use WordPress\AiClient\Tools\DTO\FunctionCall;
use WordPress\AiClient\Tools\DTO\FunctionResponse;

class MakeItSo_LLM_Client {

    /**
     * Check if the AI client is available and configured.
     *
     * @return bool
     */
    public function is_available(): bool {
        return class_exists( 'WordPress\AiClient\AiClient' );
    }

    /**
     * Call the LLM with message history and function declarations.
     *
     * The messages array is passed directly to the PromptBuilder constructor,
     * which accepts a list of Message objects. This avoids issues with splitting
     * prompt text from function responses.
     *
     * @param string                $system_prompt  System instruction.
     * @param Message[]             $messages       Full conversation (Message objects).
     * @param FunctionDeclaration[] $tools          Available function declarations.
     * @param float                 $temperature    Sampling temperature.
     * @param int                   $max_tokens     Max response tokens.
     * @return \WordPress\AiClient\Results\DTO\GenerativeAiResult
     * @throws \RuntimeException If the AI client is not available.
     */
    public function call( string $system_prompt, array $messages, array $tools = array(), float $temperature = 0.2, int $max_tokens = 4096 ) {
        if ( ! $this->is_available() ) {
            throw new \RuntimeException( 'WordPress AI Client is not available. Please install and configure it.' );
        }

        // Pass the full messages array directly to the PromptBuilder.
        // The constructor detects a list of Message objects and uses them as-is.
        $builder = AiClient::prompt( $messages )
            ->usingSystemInstruction( $system_prompt )
            ->usingMaxTokens( $max_tokens )
            ->usingTemperature( $temperature );

        // Add function declarations if we have tools.
        if ( ! empty( $tools ) ) {
            $builder->usingFunctionDeclarations( ...$tools );
        }

        return $builder->generateTextResult();
    }

    /**
     * Call the LLM for a plain text response with a JSON-requesting system prompt.
     *
     * We do NOT use asJsonResponse() because not all providers support the
     * response_format parameter. Instead, the system prompt instructs the LLM
     * to return JSON, and we parse it ourselves.
     *
     * @param string $system_prompt System instruction (should ask for JSON output).
     * @param string $user_message  The user's message.
     * @param float  $temperature   Sampling temperature.
     * @return array Decoded JSON response.
     * @throws \RuntimeException If the AI client is not available or response is not valid JSON.
     */
    public function call_for_json( string $system_prompt, string $user_message, float $temperature = 0.1 ): array {
        if ( ! $this->is_available() ) {
            throw new \RuntimeException( 'WordPress AI Client is not available. Please install and configure it.' );
        }

        $text = AiClient::prompt( $user_message )
            ->usingSystemInstruction( $system_prompt )
            ->usingTemperature( $temperature )
            ->usingMaxTokens( 4096 )
            ->generateText();

        // Try to extract valid JSON from the response.
        // The LLM sometimes wraps JSON in markdown fences or adds
        // natural-language commentary before/after the JSON object.
        $text = trim( $text );

        // Strip markdown code fences.
        if ( strpos( $text, '```' ) !== false ) {
            $text = preg_replace( '/```(?:json)?\s*/i', '', $text );
            $text = preg_replace( '/\s*```/', '', $text );
            $text = trim( $text );
        }

        // Try parsing the full text first.
        $decoded = json_decode( $text, true );
        if ( null !== $decoded || json_last_error() === JSON_ERROR_NONE ) {
            return $decoded;
        }

        // If that failed, extract the first JSON object from the text.
        $first_brace = strpos( $text, '{' );
        $last_brace  = strrpos( $text, '}' );

        if ( false !== $first_brace && false !== $last_brace && $last_brace > $first_brace ) {
            $json_candidate = substr( $text, $first_brace, $last_brace - $first_brace + 1 );
            $decoded        = json_decode( $json_candidate, true );
            if ( null !== $decoded || json_last_error() === JSON_ERROR_NONE ) {
                return $decoded;
            }
        }

        throw new \RuntimeException( 'LLM did not return valid JSON: ' . json_last_error_msg() . '. Raw: ' . mb_substr( $text, 0, 200 ) );
    }

    /**
     * Build a Message object from DB message row data.
     *
     * @param array $row A message row from MakeItSo_Session_Manager::get_messages().
     * @return Message
     */
    public function row_to_message( array $row ): Message {
        $role  = $row['role'] === 'model' ? MessageRoleEnum::model() : MessageRoleEnum::user();
        $parts = array();

        // Text content.
        if ( ! empty( $row['content'] ) ) {
            $parts[] = new MessagePart( $row['content'] );
        }

        // Tool calls (from model messages).
        if ( ! empty( $row['tool_calls'] ) ) {
            $calls = is_array( $row['tool_calls'] ) ? $row['tool_calls'] : json_decode( $row['tool_calls'], true );
            if ( $calls ) {
                foreach ( $calls as $call_data ) {
                    $parts[] = new MessagePart( FunctionCall::fromArray( $call_data ) );
                }
            }
        }

        // Tool results (from user/tool response messages).
        if ( ! empty( $row['tool_results'] ) ) {
            $results = is_array( $row['tool_results'] ) ? $row['tool_results'] : json_decode( $row['tool_results'], true );
            if ( $results ) {
                foreach ( $results as $result_data ) {
                    $parts[] = new MessagePart( FunctionResponse::fromArray( $result_data ) );
                }
            }
        }

        // Ensure at least one part.
        if ( empty( $parts ) ) {
            $parts[] = new MessagePart( '(empty)' );
        }

        return new Message( $role, $parts );
    }

    /**
     * Build Message objects from an array of DB rows.
     *
     * @param array $rows Message rows.
     * @return Message[]
     */
    public function rows_to_messages( array $rows ): array {
        $messages = array();
        foreach ( $rows as $row ) {
            $messages[] = $this->row_to_message( $row );
        }
        return $messages;
    }
}

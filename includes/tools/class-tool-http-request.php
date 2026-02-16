<?php

defined( 'ABSPATH' ) || exit;

class MakeItSo_Tool_HTTP_Request implements MakeItSo_Tool_Interface {

    public function get_name(): string {
        return 'http_request';
    }

    public function get_description(): string {
        return 'Make an HTTP request to a URL. Useful for testing endpoints, fetching remote data, or downloading files. Uses WordPress HTTP API.';
    }

    public function get_parameters_schema(): array {
        return array(
            'type'       => 'object',
            'properties' => array(
                'url'     => array(
                    'type'        => 'string',
                    'description' => 'The URL to request.',
                ),
                'method'  => array(
                    'type'        => 'string',
                    'enum'        => array( 'GET', 'POST', 'PUT', 'DELETE', 'PATCH', 'HEAD' ),
                    'description' => 'HTTP method. Default: GET.',
                ),
                'headers' => array(
                    'type'        => 'object',
                    'description' => 'Request headers as key-value pairs.',
                ),
                'body'    => array(
                    'type'        => 'string',
                    'description' => 'Request body (for POST/PUT/PATCH).',
                ),
                'timeout' => array(
                    'type'        => 'integer',
                    'description' => 'Request timeout in seconds. Default: 10.',
                ),
            ),
            'required'   => array( 'url' ),
        );
    }

    public function execute( array $args ) {
        $url     = $args['url'] ?? '';
        $method  = strtoupper( $args['method'] ?? 'GET' );
        $headers = $args['headers'] ?? array();
        $body    = $args['body'] ?? null;
        $timeout = min( 30, max( 1, (int) ( $args['timeout'] ?? 10 ) ) );

        if ( empty( $url ) ) {
            return array( 'error' => 'URL is required.' );
        }

        // Validate URL.
        if ( ! filter_var( $url, FILTER_VALIDATE_URL ) ) {
            return array( 'error' => 'Invalid URL.' );
        }

        // SSRF prevention: block internal/private IPs.
        $host = wp_parse_url( $url, PHP_URL_HOST );
        if ( $this->is_private_host( $host ) ) {
            return array( 'error' => 'Requests to private/internal IP addresses are blocked.' );
        }

        $request_args = array(
            'method'    => $method,
            'headers'   => $headers,
            'timeout'   => $timeout,
            'sslverify' => true,
        );

        if ( $body && in_array( $method, array( 'POST', 'PUT', 'PATCH' ), true ) ) {
            $request_args['body'] = $body;
        }

        $response = wp_remote_request( $url, $request_args );

        if ( is_wp_error( $response ) ) {
            return array( 'error' => $response->get_error_message() );
        }

        $status_code    = wp_remote_retrieve_response_code( $response );
        $response_headers = wp_remote_retrieve_headers( $response )->getAll();
        $response_body  = wp_remote_retrieve_body( $response );

        // Truncate large responses.
        $max_body = 10240; // 10KB.
        $truncated = false;
        if ( strlen( $response_body ) > $max_body ) {
            $response_body = substr( $response_body, 0, $max_body );
            $truncated     = true;
        }

        $result = array(
            'status_code' => $status_code,
            'headers'     => $response_headers,
            'body'        => $response_body,
        );

        if ( $truncated ) {
            $result['warning'] = 'Response body truncated to 10KB.';
        }

        return $result;
    }

    public function is_available(): bool {
        return true;
    }

    /**
     * Check if a host resolves to a private/internal IP.
     */
    private function is_private_host( ?string $host ): bool {
        if ( empty( $host ) ) {
            return true;
        }

        // Block common private hostnames.
        $blocked_hosts = array( 'localhost', '127.0.0.1', '0.0.0.0', '::1' );
        if ( in_array( strtolower( $host ), $blocked_hosts, true ) ) {
            return true;
        }

        // Resolve DNS and check if IP is private.
        $ip = gethostbyname( $host );
        if ( $ip === $host ) {
            return false; // Could not resolve — allow and let wp_remote_request handle it.
        }

        // Check private IP ranges.
        return ! filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        );
    }
}

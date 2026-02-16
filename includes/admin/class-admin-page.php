<?php

defined( 'ABSPATH' ) || exit;

class MakeItSo_Admin_Page {

    /**
     * Register the admin menu page.
     */
    public function register_menu() {
        add_menu_page(
            __( 'MakeItSo', 'makeitso' ),
            __( 'MakeItSo', 'makeitso' ),
            'manage_makeitso',
            'makeitso',
            array( $this, 'render_page' ),
            'dashicons-superhero-alt',
            30
        );
    }

    /**
     * Enqueue admin assets on the MakeItSo page only.
     *
     * @param string $hook The current admin page hook.
     */
    public function enqueue_assets( $hook ) {
        if ( 'toplevel_page_makeitso' !== $hook ) {
            return;
        }

        wp_enqueue_style(
            'makeitso-admin',
            MAKEITSO_PLUGIN_URL . 'assets/css/makeitso-admin.css',
            array(),
            MAKEITSO_VERSION
        );

        // Our script must load BEFORE Alpine so it can register via alpine:init.
        wp_enqueue_script(
            'makeitso-admin',
            MAKEITSO_PLUGIN_URL . 'assets/js/makeitso-admin.js',
            array(),
            MAKEITSO_VERSION,
            array( 'in_footer' => true, 'strategy' => 'defer' )
        );

        wp_enqueue_script(
            'makeitso-alpine',
            MAKEITSO_PLUGIN_URL . 'assets/js/alpine.min.js',
            array( 'makeitso-admin' ),
            '3.14.8',
            array( 'in_footer' => true, 'strategy' => 'defer' )
        );

        wp_localize_script( 'makeitso-admin', 'makeitsoConfig', array(
            'restUrl' => esc_url_raw( rest_url( 'makeitso/v1/' ) ),
            'nonce'   => wp_create_nonce( 'wp_rest' ),
            'userId'  => get_current_user_id(),
        ) );
    }

    /**
     * Render the admin page.
     */
    public function render_page() {
        if ( ! current_user_can( 'manage_makeitso' ) ) {
            wp_die( esc_html__( 'You do not have permission to access this page.', 'makeitso' ) );
        }

        include MAKEITSO_PLUGIN_DIR . 'includes/admin/views/admin-page.php';
    }
}

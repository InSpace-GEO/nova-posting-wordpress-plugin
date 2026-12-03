<?php
/** Code-free recipe onboarding; the API owns validation, storage and native writes. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once dirname( __DIR__, 2 ) . '/posting-service/includes/class-nova-wordpress-environment.php';

final class Nova_Bridge_Suite_Layout_Recipes_Admin {
    private static $bootstrapped = false;

    public static function bootstrap(): void {
        if ( self::$bootstrapped ) { return; }
        self::$bootstrapped = true;
        add_filter( 'nova_bridge_suite_settings_tabs', [ __CLASS__, 'tab' ], 102 );
        add_action( 'admin_enqueue_scripts', [ __CLASS__, 'assets' ], 20 );
    }
    public static function tab( array $tabs ): array { return [ 'layout-recipes' => [ 'label' => __( 'Create a content template', 'nova-bridge-suite' ), 'nav_parent' => 'layouts', 'render_callback' => [ __CLASS__, 'render' ] ] ] + $tabs; }

    public static function assets( string $hook ): void {
        if ( false === strpos( $hook, 'nova-settings' ) || ! current_user_can( 'manage_options' ) ) { return; }
        $directory = __DIR__ . '/../assets/';
        $base = plugin_dir_url( NOVA_BRIDGE_SUITE_PLUGIN_FILE ) . 'modules/api-mapping-context/assets/';
        wp_enqueue_style( 'nova-layout-recipes', $base . 'layout-recipes.css', [], NOVA_BRIDGE_SUITE_VERSION . '-' . filemtime( $directory . 'layout-recipes.css' ) );
        $digest = substr( hash_file( 'sha256', $directory . 'layout-recipes.js' ), 0, 12 );
        $asset = 'layout-recipes.' . $digest . '.js';
        // Installable builds include a fingerprinted path for caches that ignore query parameters.
        if ( ! is_file( $directory . $asset ) ) { $asset = 'layout-recipes.js'; }
        wp_enqueue_script( 'nova-layout-recipes', $base . $asset, [], NOVA_BRIDGE_SUITE_VERSION . '-' . $digest, true );
        wp_localize_script( 'nova-layout-recipes', 'NovaLayoutRecipes', [
            'url' => esc_url_raw( rest_url( 'nova-bridge/v1/mapping/layout-recipes' ) ),
            'nonce' => wp_create_nonce( 'wp_rest' ),
            'environment' => Nova_WordPress_Environment::identity(),
            'resourceId' => is_string( $_GET['resource_id'] ?? null ) && preg_match( '/^(?:post_type|taxonomy):[a-z0-9_-]{1,32}$/D', $_GET['resource_id'] ) ? $_GET['resource_id'] : '',
            'profileId' => is_string( $_GET['recipe_id'] ?? null ) && preg_match( '/^[a-zA-Z0-9:_-]{1,200}$/D', $_GET['recipe_id'] ) ? $_GET['recipe_id'] : '',
            'newSetup' => '1' === ( $_GET['new'] ?? '' ),
            'layoutsUrl' => admin_url( 'options-general.php?page=nova-settings&tab=layouts' ),
        ] );
    }

    public static function render(): void {
        if ( ! current_user_can( 'manage_options' ) ) { return; }
        if ( Nova_Bridge_Suite_Layout_Recipes::receives_shared_layouts() ) {
            echo '<p>This installation receives shared layouts. Make changes on the installation that exports them.</p>';
            echo '<p><a class="button" href="' . esc_url( admin_url( 'options-general.php?page=nova-settings&tab=layouts#nova-shared-layouts' ) ) . '">Import shared layouts</a></p>';
            return;
        }
        echo '<section id="nova-layout-recipes-app" class="nlr"><p role="status">Loading template choices…</p></section>';
        echo '<noscript><p>Enable JavaScript to create and review your content template.</p></noscript>';
    }
}

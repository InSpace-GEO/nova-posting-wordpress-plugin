<?php
/** Code-free recipe onboarding; the API owns validation, storage and native writes. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once dirname( __DIR__, 2 ) . '/posting-service/includes/class-nova-wordpress-environment.php';
require_once __DIR__ . '/class-nova-wordpress-halo-manifest.php';

final class Nova_Bridge_Suite_Layout_Recipes_Admin {
    private static $bootstrapped = false;

    public static function bootstrap(): void {
        if ( self::$bootstrapped ) { return; }
        self::$bootstrapped = true;
        add_filter( 'nova_bridge_suite_settings_tabs', [ __CLASS__, 'tab' ], 102 );
        add_action( 'admin_enqueue_scripts', [ __CLASS__, 'assets' ], 20 );
        add_action( 'admin_post_nova_halo_draft_policy', [ __CLASS__, 'save_halo_draft_policy' ] );
        add_action( 'admin_post_nova_halo_preset', [ __CLASS__, 'import_halo' ] );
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

    public static function save_halo_draft_policy(): void {
        check_admin_referer( 'nova_halo_draft_policy' );
        if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Administrator access required.', '', [ 'response' => 403 ] ); }
        update_option( Nova_WordPress_Halo_Manifest::KEEP_DRAFTS_OPTION, isset( $_POST['keep_drafts'] ) ? '1' : '0', false );
        wp_safe_redirect( admin_url( 'options-general.php?page=nova-settings&tab=layout-recipes' ) );
        exit;
    }

    public static function import_halo(): void {
        check_admin_referer( 'nova_halo_preset_' . Nova_WordPress_Environment::identity() );
        $key = $_POST['destination'] ?? null;
        $result = Nova_Bridge_Suite_Layout_Recipes::import_halo( is_string( $key ) ? wp_unslash( $key ) : '', isset( $_POST['refresh'] ) );
        if ( is_wp_error( $result ) ) { wp_die( esc_html( $result->get_error_message() ), 'HALO layout', [ 'back_link' => true ] ); }
        if ( ! empty( $result['refresh_skipped'] ) ) { wp_die( 'This layout was saved manually or has no import baseline. Its mapping was preserved.', 'HALO layout', [ 'back_link' => true, 'response' => 200 ] ); }
        wp_safe_redirect( add_query_arg( [
            'page' => 'nova-settings', 'tab' => 'layout-recipes', 'recipe_id' => $result['id'],
        ], admin_url( 'options-general.php' ) ) );
        exit;
    }

    public static function render(): void {
        if ( ! current_user_can( 'manage_options' ) ) { return; }
        $entries = Nova_WordPress_Halo_Manifest::read();
        if ( ! is_wp_error( $entries ) && $entries ) {
            echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="nova_halo_draft_policy">';
            wp_nonce_field( 'nova_halo_draft_policy' );
            echo '<label><input type="checkbox" name="keep_drafts" value="1" ' . checked( '0' !== get_option( Nova_WordPress_Halo_Manifest::KEEP_DRAFTS_OPTION, '1' ), true, false ) . '> Keep existing drafts in draft when NOVA updates them</label> <button class="button">Save draft setting</button></form>';
        }
        if ( Nova_Bridge_Suite_Layout_Recipes::receives_shared_layouts() ) {
            echo '<p>This installation receives shared layouts. Make changes on the installation that exports them.</p>';
            echo '<p><a class="button" href="' . esc_url( admin_url( 'options-general.php?page=nova-settings&tab=layouts#nova-shared-layouts' ) ) . '">Import shared layouts</a></p>';
            return;
        }
        if ( is_wp_error( $entries ) ) {
            echo '<p role="alert">' . esc_html( $entries->get_error_message() ) . '</p>';
        } elseif ( $entries ) {
            echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="nova_halo_preset">';
            wp_nonce_field( 'nova_halo_preset_' . Nova_WordPress_Environment::identity() );
            echo '<label>HALO theme layout <select name="destination">';
            foreach ( $entries as $key => $entry ) { echo '<option value="' . esc_attr( $key ) . '">' . esc_html( $entry['nova_type'] . ' · ' . $entry['route'] . ' · ' . $entry['template'] ) . '</option>'; }
            echo '</select></label> <button class="button">Open editable preset</button> <button class="button" name="refresh" value="1">Refresh unedited preset</button><p>First use saves the layout locally. Connect to NOVA to synchronize it.</p></form>';
        }
        echo '<section id="nova-layout-recipes-app" class="nlr"><p role="status">Loading template choices…</p></section>';
        echo '<noscript><p>Enable JavaScript to create and review your content template.</p></noscript>';
    }
}

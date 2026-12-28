<?php
/** Real WordPress hooks, cron and rewrite-cache reads, with in-memory sites and options. */
$core = getenv( 'NOVA_WP_CORE_FIXTURE' );
define( 'ABSPATH', dirname( $core ) . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'WP_PLUGIN_DIR', '/plugins' );
define( 'WPMU_PLUGIN_DIR', '/mu-plugins' );
require_once $core . '/plugin.php';
require_once $core . '/class-wp-error.php';
require_once $core . '/cron.php';
require_once $core . '/class-wp-rewrite.php';
function wp_normalize_path( $path ) { return str_replace( '\\', '/', $path ); }
function trailingslashit( $path ) { return rtrim( $path, '/\\' ) . '/'; }
function plugins_url() { return 'https://example.test/plugins/'; }
class WP_REST_Posts_Controller {}
class WP_REST_Terms_Controller {}
function is_admin() { return false; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function is_multisite() { return $GLOBALS['multi']; }
function get_current_blog_id() { return $GLOBALS['blog']; }
function get_current_network_id() { return 7; }
function get_option( $key, $default = false ) { return $GLOBALS['options'][get_current_blog_id()][$key] ?? $default; }
function delete_option( $key ) { unset( $GLOBALS['options'][get_current_blog_id()][$key] ); }
function update_option( $key, $value ) { $GLOBALS['options'][get_current_blog_id()][$key] = $value; return true; }
function get_site_option( $key, $default = false ) { return $GLOBALS['network'][$key] ?? $default; }
function get_plugins() { return $GLOBALS['plugins']; }
function get_mu_plugins() { return []; }
function get_sites( $query ) {
    check_lifecycle( 7 === $query['network_id'] && 0 === $query['deleted'], 'Wrong site scope.' );
    if ( ! empty( $query['count'] ) ) { return count( $GLOBALS['options'] ); }
    check_lifecycle( 'ids' === $query['fields'] && $query['number'] <= 100, 'Unbounded site query.' );
    return array_slice( array_keys( $GLOBALS['options'] ), $query['offset'], $query['number'] );
}
function switch_to_blog( $id ) { $GLOBALS['stack'][] = get_current_blog_id(); $GLOBALS['blog'] = $id; }
function restore_current_blog() { $GLOBALS['blog'] = array_pop( $GLOBALS['stack'] ); }
function check_lifecycle( $test, $message ) { if ( ! $test ) { throw new RuntimeException( $message ); } }

$multi = false;
$blog = 1;
$stack = [];
$slug = 'nova-wordpress-plugin/nova-wordpress-plugin.php';
$plugins = [ $slug => [] ];
$wp_plugin_paths = [ '/plugins/nova-wordpress-plugin' => wp_normalize_path( dirname( __DIR__ ) ) ];
$options = [ 1 => [ 'active_plugins' => [ $slug ] ] ];
require dirname( __DIR__ ) . '/nova-wordpress-plugin.php';
do_action( 'plugins_loaded' );
$taxonomy = [ 'show_in_rest' => false, 'public' => false ];
$exposed = [ 'show_in_rest' => true, 'public' => false ];
$initial_options = $options;
foreach ( [
    [ NOVA_BRIDGE_SUITE_VERSION_OPTION => '1.15.4' ],
    [ 'nova_bridge_settings' => [ 'woocommerce_rich_text' => 0 ] ],
    [ NOVA_BRIDGE_SUITE_OPTION => [ 'woocommerce_rich_text' => 0 ] ],
] as $existing ) {
    $options[1] = $existing + $initial_options[1];
    check_lifecycle( $exposed === apply_filters( 'woocommerce_taxonomy_args_product_cat', $taxonomy ), 'Upgrade lost native category REST access.' );
    $options[1][NOVA_BRIDGE_SUITE_OPTION] = apply_filters( 'sanitize_option_' . NOVA_BRIDGE_SUITE_OPTION, nova_bridge_suite_default_settings() );
    check_lifecycle( $exposed === apply_filters( 'woocommerce_taxonomy_args_product_cat', $taxonomy ), 'Saving existing settings lost native category REST access.' );
}
$options = $initial_options;
$options[1][NOVA_BRIDGE_SUITE_OPTION] = apply_filters( 'sanitize_option_' . NOVA_BRIDGE_SUITE_OPTION, nova_bridge_suite_default_settings() );
check_lifecycle( $taxonomy === apply_filters( 'woocommerce_taxonomy_args_product_cat', $taxonomy ), 'Fresh installation changed WooCommerce while the module was disabled.' );
$options = $initial_options;
$options[1][NOVA_BRIDGE_SUITE_VERSION_OPTION] = '1.15.4';
define( 'NOVA_WORDPRESS_LEGACY_PRODUCT_CAT_REST', false );
check_lifecycle( $taxonomy === apply_filters( 'woocommerce_taxonomy_args_product_cat', $taxonomy ), 'The deployment opt-out did not preserve the store’s hidden category route.' );
check_lifecycle( $exposed === apply_filters( 'woocommerce_taxonomy_args_product_cat', $exposed ), 'The deployment opt-out hid a category route already exposed by WooCommerce.' );
require dirname( __DIR__ ) . '/modules/woocommerce/wc-content-below-products.php';
check_lifecycle( $exposed === apply_filters( 'woocommerce_taxonomy_args_product_cat', $taxonomy ), 'Enabled category module lost the native route.' );
$options = $initial_options;

$hook = Nova_Bridge_Suite_Posting_Delivery::CRON_HOOK;
wp_schedule_single_event( time() + 1200, $hook );
wp_schedule_single_event( time() + 2300, $hook );
wp_schedule_single_event( time() + 1800, 'unrelated' );
$stored = [
    'nova_bridge_posting_connection' => [ 'token' => 'example', 'webhook_secret' => 'sample', 'site_id' => 'demo' ],
    'nova_bridge_posting_schema_version' => 'options',
    'nova_wordpress_plugin_modules' => [ 'custom_post_types' => 1, 'service_page_cpt' => 1 ],
    'layouts' => [ 'sample' ],
    'posts' => [ 'Blog', 'Service' ],
    'receipts' => [ 1, 2 ],
];
$clean = [
    'nova_wordpress_plugin_version' => '1.0.0',
    'nova_bridge_posting_continuation_failure' => 'offline',
    'nova_bridge_posting_wakes_0' => [ 1 ],
    'nova_bridge_posting_wakes_f' => [ 2 ],
];
$delivery = [
    'nova_bridge_posting_continuation' => [ 'hash' => 'sample' ],
    'nova_bridge_posting_webhook_bootstrap' => 'saved',
];
$routes = [
    'quarantined_cpt_rewrite_ready' => 1,
    'quarantined_cpt_bodyclean_rewrite_signature' => 'cached',
    'rewrite_rules' => [ 'blog' => 'index.php?post_type=blog', 'unrelated' => 'index.php?page_id=7' ],
];
$options[1] += $stored + $clean + $delivery + $routes;
$initial = $options[1];
$queued = new ReflectionProperty( Nova_Bridge_Suite_Posting_Delivery::class, 'run_queued' );
if ( PHP_VERSION_ID < 80100 ) { $queued->setAccessible( true ); }
$queued->setValue( null, true );
do_action( 'deactivate_' . $slug, false );
check_lifecycle( ! wp_next_scheduled( $hook ) && wp_next_scheduled( 'unrelated' ), 'Cron cleanup scope was incorrect.' );
check_lifecycle( ! $queued->getValue() && ! has_action( $hook, [ Nova_Bridge_Suite_Posting_Delivery::class, 'cron_run' ] ), 'A queued batch could still run.' );
foreach ( $stored + $clean as $key => $value ) {
    check_lifecycle( $value === get_option( $key ), 'Deactivation removed retained data ' . $key );
}
foreach ( $delivery + $routes as $key => $value ) {
    check_lifecycle( false === get_option( $key ), 'Deactivation retained stale state ' . $key );
}

// Let core read the invalidated cache, simulating registrations on the next request.
$wp_actions['wp_loaded'] = 1;
$rewrites = new class extends WP_Rewrite {
    public function __construct() {}
    public function rewrite_rules() { return $this->rules = [ 'unrelated' => 'index.php?page_id=7' ]; }
};
check_lifecycle( [ 'unrelated' => 'index.php?page_id=7' ] === $rewrites->wp_rewrite_rules(), 'Core did not rebuild the cache from remaining registrations.' );
require dirname( __DIR__ ) . '/modules/cpt/quarantined-cpt.php';
require dirname( __DIR__ ) . '/modules/service-page-cpt/service-page-cpt.php';
foreach ( [ SEORAI\BodycleanCPT\Plugin::class, SEORAI\ServicePageCPT\Plugin::class ] as $module ) {
    update_option( 'rewrite_rules', $routes['rewrite_rules'] );
    $module::deactivate();
    check_lifecycle( false === get_option( 'rewrite_rules' ), 'A disabled module left stale rules.' );
}

$multi = true;
$network = [ 'active_sitewide_plugins' => [ $slug => 1 ] ];
$site = [ 'active_plugins' => [] ] + $initial;
$options = array_fill( 1, 102, $site );
$options[2]['active_plugins'] = [ $slug ];
$options[3]['active_plugins'] = [ 'other/nova-bridge-suite.php' ];
$options[4]['active_plugins'] = [ 'other/quarantined-cpt.php', 'other/service-page-cpt.php' ];
$options[5]['nova_wordpress_plugin_modules'] = [];
do_action( 'deactivate_' . $slug, true );
check_lifecycle( 1 === get_current_blog_id() && ! $stack && ! isset( $options[102]['rewrite_rules'] ), 'Multisite pagination or context restore failed.' );
foreach ( [ 2, 3 ] as $id ) {
    check_lifecycle( isset( $options[$id]['nova_bridge_posting_continuation'], $options[$id]['rewrite_rules'] ), 'Cleared a still-active installation.' );
}
foreach ( [ 4, 5 ] as $id ) {
    check_lifecycle( ! isset( $options[$id]['nova_bridge_posting_continuation'] ) && isset( $options[$id]['rewrite_rules'] ), 'Disturbed unrelated routing.' );
}

define( 'WP_UNINSTALL_PLUGIN', $slug );
$network = [];
$options = [ 1 => $site, 2 => $site ];
$plugins['other/nova-bridge-suite.php'] = [];
require dirname( __DIR__ ) . '/uninstall.php';
check_lifecycle( $site === $options[1], 'Uninstall touched shared Bridge Suite state.' );
unset( $plugins['other/nova-bridge-suite.php'] );
require dirname( __DIR__ ) . '/uninstall.php';
foreach ( $stored as $key => $value ) {
    check_lifecycle( $value === get_option( $key ), 'Uninstall removed protected data ' . $key );
}
foreach ( $delivery + $clean as $key => $value ) {
    check_lifecycle( false === get_option( $key ), 'Uninstall retained temporary state ' . $key );
}
define( 'NOVA_WORDPRESS_DELETE_SECRETS_ON_UNINSTALL', true );
require dirname( __DIR__ ) . '/uninstall.php';
check_lifecycle( [ 'site_id' => 'demo' ] === get_option( 'nova_bridge_posting_connection' ) && $site === $options[2], 'Secret cleanup had incorrect scope.' );
echo "PASS optional WooCommerce REST, cron and rewrite cleanup, network ownership and safe uninstall\n";

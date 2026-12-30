<?php
/** Actual module registration and request filters with in-memory site data and core hook ordering. */
use SEORAI\BodycleanCPT\Plugin as Blog;
use SEORAI\ServicePageCPT\Plugin as Service;

define( 'ABSPATH', __DIR__ . '/' );
define( 'OBJECT', 'OBJECT' );
define( 'NOVA_BRIDGE_SUITE_PLUGIN_DIR', dirname( __DIR__ ) . '/' );
define( 'NOVA_BRIDGE_SUITE_OPTION', 'nova_wordpress_plugin_modules' );
define( 'NOVA_BRIDGE_SUITE_VERSION_OPTION', 'nova_wordpress_plugin_version' );
define( 'NOVA_BRIDGE_SUITE_VERSION', '1.17.0' );
define( 'WP_PLUGIN_DIR', dirname( __DIR__, 2 ) );
define( 'WPMU_PLUGIN_DIR', WP_PLUGIN_DIR . '/mu-plugins' );
require getenv( 'NOVA_WP_CORE_FIXTURE' ) . '/plugin.php';
require getenv( 'NOVA_WP_CORE_FIXTURE' ) . '/class-wp-error.php';
function is_wp_error( $value ) { return $value instanceof WP_Error; }
$wp_plugin_paths = [];
$options = [ NOVA_BRIDGE_SUITE_OPTION => [ 'custom_post_types' => 0, 'service_page_cpt' => 1 ] ];
$checks = 0;
function route_check( $ok, $what ) { ++$GLOBALS['checks']; if ( ! $ok ) { throw new RuntimeException( $what ); } }
function wp_normalize_path( $path ) { return str_replace( '\\', '/', $path ); }
function trailingslashit( $path ) { return rtrim( $path, '/\\' ) . '/'; }
function plugins_url() { return 'https://example.test/plugins/'; }
function home_url() { return 'https://example.test/'; }
function wp_parse_url( $url, $component ) { return parse_url( $url, $component ); }
function wp_parse_args( $value, $defaults ) { return array_merge( $defaults, $value ); }
function __( $label ) { return $label; }
function get_locale() { return 'en_US'; }
function esc_html( $value ) { return htmlspecialchars( $value ); }
function sanitize_key( $slug ) { return strtolower( $slug ); }
function sanitize_title( $slug ) { return sanitize_title_with_dashes( $slug ); }
function sanitize_title_with_dashes( $slug ) { return strtolower( str_replace( ' ', '-', trim( $slug ) ) ); }
function sanitize_text_field( $value ) { return trim( $value ); }
function wp_strip_all_tags( $value ) { return strip_tags( $value ); }
function is_admin() { return $GLOBALS['admin'] ?? false; }
function wp_unslash( $input ) { return $input; }
function is_multisite() { return false; }
function get_option( $key, $default = false ) { return $GLOBALS['options'][$key] ?? $default; }
function add_option( $key, $value ) {
    if ( isset( $GLOBALS['options'][$key] ) ) { return; }
    $value = apply_filters( 'sanitize_option_' . $key, $value );
    $GLOBALS['options'][$key] = $value;
    do_action( 'add_option_' . $key, $key, $value );
}
function update_option( $key, $value ) {
    $old = get_option( $key, null );
    $value = apply_filters( 'sanitize_option_' . $key, $value );
    if ( null === $old ) { add_option( $key, $value ); return; }
    if ( $old === $value ) { return; }
    $GLOBALS['options'][$key] = $value;
    do_action( 'update_option_' . $key, $old, $value, $key );
}
function delete_option( $key ) { unset( $GLOBALS['options'][$key] ); }
function flush_rewrite_rules( $hard = true ) { $GLOBALS['flushes']++; }
function add_settings_error( $option, $code, $message ) { $GLOBALS['errors'][] = $code; }
class WP_Post_Type extends stdClass {
    public $_builtin = false;
    public function __construct( $type, $args ) {
        $this->name = $type;
        foreach ( $args as $key => $value ) { $this->$key = $value; }
    }
}
function register_post_type( $type, $args ) { $GLOBALS['types'][$type] = new WP_Post_Type( $type, $args ); }
function post_type_supports( $type, $what ) { return in_array( $what, get_post_type_object( $type )->supports, true ); }
function get_registered_meta_keys( $kind, $type = '' ) {
    return '' === $type ? [] : [ 'subtitle' => [ 'type' => 'string', 'single' => true, 'show_in_rest' => true ] ];
}
function is_protected_meta( $name ) { return false; }
function current_user_can( $cap ) { return 'manage_options' === $cap || ( 'edit_post' === $cap && ! empty( $GLOBALS['can_edit_example'] ) ); }
function get_post_type_object( $type ) { return $GLOBALS['types'][$type] ?? null; }
function post_type_exists( $type ) { return isset( $GLOBALS['types'][$type] ); }
function get_post_types( $args, $format ) { return 'names' === $format ? array_merge( [ 'page' ], array_keys( $GLOBALS['types'] ) ) : $GLOBALS['types']; }
function get_taxonomies() { return []; }
function get_post_stati() { return [ 'publish' => 'publish', 'draft' => 'draft', 'private' => 'private' ]; }
function get_posts( $args ) {
    ++$GLOBALS['post_lookups'];
    route_check( in_array( $args['post_type'], [ 'quarantined', 'service_page' ], true ) && 'ids' === $args['fields'] && 1 === $args['numberposts'] && in_array( 'draft', $args['post_status'], true ), 'Bounded lookup includes old drafts.' );
    return $GLOBALS['old_ids'];
}
class WP_REST_Posts_Controller {}
class WP_REST_Terms_Controller {}
class WP_Post {
    public $post_type = 'page'; public $ID = 5; public $post_name = 'services'; public $post_status;
    public function __construct( $status = 'publish' ) { $this->post_status = $status; }
}
function get_post_status_object( $status ) { return (object) [ 'public' => 'publish' === $status, 'private' => 'private' === $status ]; }
function get_the_title() { return 'Existing page'; }
function get_page_by_path( $path, $output, $types ) {
    ++$GLOBALS['page_lookups'];
    return in_array( 'page', (array) $types, true ) ? ( $GLOBALS['pages'][$path] ?? null ) : null;
}

require NOVA_BRIDGE_SUITE_PLUGIN_DIR . 'includes/runtime.php';
require_once NOVA_BRIDGE_SUITE_PLUGIN_DIR . 'modules/posting-service/includes/class-nova-bridge-suite-stored-custom-fields.php';
require_once NOVA_BRIDGE_SUITE_PLUGIN_DIR . 'modules/api-mapping-context/includes/class-nova-bridge-suite-content-transport.php';
add_filter( 'sanitize_option_' . NOVA_BRIDGE_SUITE_OPTION, 'nova_wordpress_module_choices' );
// Before loading Blog, a theme can own the same slug, even with no classic editor.
function acf_get_field_groups( $screen ) { return 'blog' === $screen['post_type'] ? [ [ 'key' => 'group_article' ] ] : []; }
function acf_get_fields( $group ) {
    return [ [ 'name' => 'sections', 'key' => 'field_sections', 'type' => 'flexible_content', 'layouts' => [
        [ 'name' => 'article', 'key' => 'layout_article', 'sub_fields' => [
            [ 'key' => 'field_copy', 'name' => 'copy', 'type' => 'group', 'sub_fields' => [
                [ 'key' => 'field_text', 'name' => 'text', 'type' => 'wysiwyg' ],
            ] ],
        ] ],
    ] ] ];
}
function get_field( $key, $id, $format ) { return [ [ 'acf_fc_layout' => 'article', 'field_copy' => [ 'field_text' => 'Example' ] ] ]; }
function update_field() { throw new RuntimeException( 'Discovery must be read only.' ); }
function get_post( $id ) { return (object) [ 'post_type' => 'blog', 'post_content' => '' ]; }
function get_page_template_slug( $id ) { return ''; }
require_once NOVA_BRIDGE_SUITE_PLUGIN_DIR . 'modules/api-mapping-context/includes/class-nova-bridge-suite-recipe-acf.php';
register_post_type( 'blog', [ 'public' => true, 'show_ui' => true, 'supports' => [ 'title' ] ] );
$can_edit_example = true;
foreach ( [ null, [ [ 'type' => 'blog', 'slug' => 'articles' ] ] ] as $saved ) {
    if ( null !== $saved ) { $options['quarantined_cpt_bodyclean_cpts'] = $saved; }
    $before = $options;
    route_check( Nova_Bridge_Suite_Recipe_ACF::has_layout( 42 ), 'A third-party blog must expose its populated ACF layout with Blog off.' );
    route_check( '/nova-bridge/v1/content/blog' === Nova_Bridge_Suite_Content_Transport::route_for( 'blog' ), 'A third-party blog uses normal editorial routing.' );
    route_check( [] === nova_bridge_suite_get_managed_blog_post_types() && [] === nova_bridge_suite_get_managed_blog_rest_bases(), 'Dormant Blog settings must not claim types or REST bases.' );
    $values = Nova_Bridge_Suite_Content_Transport::read_named_acf( Nova_Bridge_Suite_Content_Transport::field_catalog( 'blog', 42 )['acf'], 42 );
    route_check( 'Example' === ( $values['sections'][0]['copy']['text'] ?? null ), 'Nested article content must be readable by field name.' );
    route_check( $options === $before, 'Detection must not rewrite Blog settings.' );
}
$can_edit_example = false;
route_check( ! Nova_Bridge_Suite_Recipe_ACF::has_layout( 42 ), 'Layout capture still requires permission to edit the example.' );
$types['blog']->public = $types['blog']->publicly_queryable = false;
route_check( '' === Nova_Bridge_Suite_Content_Transport::route_for( 'blog' ), 'An internal blog must not gain a route.' );
unset( $options['quarantined_cpt_bodyclean_cpts'] );
$options[NOVA_BRIDGE_SUITE_OPTION]['custom_post_types'] = 1;
require_once NOVA_BRIDGE_SUITE_PLUGIN_DIR . 'modules/cpt/quarantined-cpt.php';
$instance = new ReflectionProperty( Blog::class, 'instance' );
$definitions = new ReflectionProperty( Blog::class, 'cpt_definitions' );
if ( PHP_VERSION_ID < 80100 ) { $instance->setAccessible( true ); $definitions->setAccessible( true ); }
$blog = $instance->getValue();
$service = Service::instance();
$wp = (object) [ 'request' => '' ];
$pages = $old_ids = $types = $errors = [];
$single = 'quarantined_cpt_bodyclean_cpt_slug';
$multi = 'quarantined_cpt_bodyclean_cpts';
$signature = 'quarantined_cpt_bodyclean_rewrite_signature';
function register_blog( array $settings, bool $modern = true ) {
    global $options, $types, $definitions, $blog, $new_site;
    $options = $modern ? $settings + $new_site : $settings;
    $types = [];
    $definitions->setValue( $blog, null );
    $blog->register_post_type();
    if ( ! $modern ) { return; }
    route_check( array_keys( $types ) === nova_bridge_suite_get_managed_blog_post_types(), 'Profile sync must see exactly the registered Blog types.' );
    route_check( array_values( array_column( $types, 'rest_base' ) ) === nova_bridge_suite_get_managed_blog_rest_bases(), 'REST guidance matches the registered bases.' );
}

$flushes = $page_lookups = $post_lookups = 0;
$legacy = $options + [ NOVA_BRIDGE_SUITE_VERSION_OPTION => '1.15.4' ];
$pages = [ 'quarantined' => new WP_Post(), 'news' => new WP_Post(), 'services' => new WP_Post(), 'services/private' => new WP_Post( 'private' ) ];
$input = new ReflectionMethod( Nova_Bridge_Suite_Stored_Custom_Fields::class, 'input' );
if ( PHP_VERSION_ID < 80100 ) { $input->setAccessible( true ); }
foreach ( [ 'quarantined' => [ $signature => 'pre-upgrade' ], 'news' => [ $single => 'news' ] ] as $type => $saved ) {
    register_blog( $legacy + $saved, false );
    $service->register_post_type();
    route_check( $type === $types[$type]->has_archive && 'services' === $types['service_page']->has_archive, 'Active archive changed on upgrade.' );
    route_check( [] === array_filter( nova_bridge_suite_get_managed_blog_post_types(), 'post_type_exists' ), 'A previously unmapped type was selected for provisioning.' );
    route_check( '/nova-bridge/v1/content/' . $type === Nova_Bridge_Suite_Content_Transport::route_for( $type ), 'Existing generic content route changed.' );
    $binding = [ 'subtitle' => [ 'provider' => 'meta', 'type' => 'string', 'key' => 'subtitle', 'value' => 'saved' ] ];
    route_check( [ 'subtitle' => 'saved' ] === $input->invoke( null, $type, 0, '', $binding, false ), 'Existing custom-field binding became invalid.' );
    foreach ( [ $type => $type, 'services' => 'service_page', 'services/private' => 'service_page' ] as $path => $target ) {
        $wp->request = $path;
        $query = [ 'post_type' => $target ];
        if ( 'services/private' === $path ) { $query['name'] = 'private'; }
        route_check( $query === apply_filters( 'request', $query ), 'Existing route switched to a Page on upgrade.' );
    }
}
register_blog( $legacy, false );
route_check( isset( $types['quarantined'] ) && ! $page_lookups && ! $post_lookups, 'Unmarked upgrade performed a content lookup or changed types after losing rewrite state.' );
$admin = true;
$service->register_post_type();
ob_start();
do_action( 'admin_notices' );
$notice = ob_get_clean();
route_check( str_contains( $notice, '/services/' ) && str_contains( $notice, 'kept the existing routes' ), 'Upgrade collision was not reported to the administrator.' );
$admin = false;
// A site can use legacy Bridge settings until the first save of the current form.
$options = [ 'nova_bridge_settings' => $legacy[NOVA_BRIDGE_SUITE_OPTION] ];
$types = [];
$definitions->setValue( $blog, null );
nova_wordpress_activate_modules();
route_check( isset( $types['quarantined'] ) && ! isset( $options[$single] ) && 'services' === $types['service_page']->has_archive, 'Reactivation changed a site using Bridge settings.' );
update_option( NOVA_BRIDGE_SUITE_OPTION, [ 'woocommerce_rich_text' => 1 ] );
route_check( ! isset( $options['rewrite_rules'], $options[$signature] ), 'Toggling off retained stale route state.' );
$types = [];
$definitions->setValue( $blog, null );
update_option( NOVA_BRIDGE_SUITE_OPTION, $legacy[NOVA_BRIDGE_SUITE_OPTION] );
route_check( isset( $types['quarantined'] ) && 'services' === $types['service_page']->has_archive && ! $post_lookups, 'Re-enabling existing modules guessed new routes.' );
register_blog( $legacy + [ $multi => [ [ 'slug' => 'news' ], [ 'slug' => 'features' ] ] ], false );
route_check( [ 'news', 'features' ] === nova_bridge_suite_get_managed_blog_post_types() && 'news' === $types['news']->has_archive, 'Saved Blog definitions changed ownership or archive priority.' );
route_check( '' === Nova_Bridge_Suite_Content_Transport::route_for( 'news' ), 'An active NOVA news type must not gain a duplicate content route.' );
$pages = $options = $types = [];
$definitions->setValue( $blog, null );
nova_wordpress_activate_modules();
route_check( nova_wordpress_uses_new_module_routes( 'woocommerce_rich_text' ) && ! array_filter( nova_bridge_suite_get_settings() ), 'Fresh activation changed the module defaults.' );
update_option( NOVA_BRIDGE_SUITE_OPTION, $legacy[NOVA_BRIDGE_SUITE_OPTION] );
route_check( 'blog' === $options[$single] && isset( $types['blog'], $types['service_page'] ) && 2 === $post_lookups, 'Fresh enablement failed to check for old content or register modules.' );
$new_site = [ NOVA_BRIDGE_SUITE_OPTION => get_option( NOVA_BRIDGE_SUITE_OPTION ) ];
update_option( NOVA_BRIDGE_SUITE_OPTION, $legacy[NOVA_BRIDGE_SUITE_OPTION] );
route_check( $new_site[NOVA_BRIDGE_SUITE_OPTION] === get_option( NOVA_BRIDGE_SUITE_OPTION ) && 2 === $post_lookups, 'Unrelated settings save changed the routing choice or repeated the lookup.' );
$options['rewrite_rules'] = [ 'blog' => 'index.php?post_type=blog' ];
update_option( NOVA_BRIDGE_SUITE_OPTION, [] );
route_check( ! isset( $options['rewrite_rules'] ), 'Disabled routes were still cached.' );
$types = [];
$definitions->setValue( $blog, null );
update_option( NOVA_BRIDGE_SUITE_OPTION, $legacy[NOVA_BRIDGE_SUITE_OPTION] );
route_check( isset( $types['blog'] ) && $new_site[NOVA_BRIDGE_SUITE_OPTION] === get_option( NOVA_BRIDGE_SUITE_OPTION ) && 2 === $post_lookups, 'Re-enabling new modules reverted to legacy behavior.' );
$flushes = 0;
register_blog( [] );
route_check( isset( $types['blog'] ) && 'blog' === $types['blog']->has_archive && 'blog' === $types['blog']->rewrite['slug'] && 'Blog Page' === $types['blog']->labels['singular_name'], 'First enablement registers Blog before any settings save.' );
route_check( $new_site === $options, 'Registration does not write settings.' );
route_check( '' === Nova_Bridge_Suite_Content_Transport::route_for( 'blog' ), 'An active NOVA blog type must not gain a duplicate content route.' );
$blog->maybe_flush_rewrite_rules();
register_blog( $options );
$blog->maybe_flush_rewrite_rules();
route_check( isset( $types['blog'] ) && 1 === $flushes, 'Rewrite initialization does not change the default or repeat the flush on the next request.' );
$options = $new_site;
$types = [];
$definitions->setValue( $blog, null );
Blog::activate();
route_check( 'blog' === $options[$single] && isset( $types['blog'] ), 'Activation pins the fresh choice.' );
register_blog( [ $signature => 'pre-upgrade' ] + $legacy, false );
route_check( isset( $types['quarantined'] ), 'Existing implicit archives keep their old URL on upgrade.' );
$old_ids = [ 91 ];
$options = [ NOVA_BRIDGE_SUITE_OPTION => nova_bridge_suite_default_settings() ];
$definitions->setValue( $blog, null );
$types = [];
update_option( NOVA_BRIDGE_SUITE_OPTION, [ 'custom_post_types' => 1 ] );
route_check( [ 91 ] === $old_ids && isset( $types['quarantined'] ), 'Existing content remains registered even after rewrite settings are lost.' );
$old_ids = [];
register_blog( [ $single => 'news', 'quarantined_cpt_bodyclean_cpt_singular' => 'News item' ] );
route_check( 'News item' === $types['news']->labels['singular_name'], 'Single-type settings and labels survive.' );
register_blog( [ $multi => [ [ 'slug' => 'news' ], [ 'slug' => 'features' ] ] ] );
route_check( [ 'news', 'features' ] === array_keys( $types ) && ! isset( $options[$single] ), 'Saved definitions have precedence.' );
register_blog( [ $multi => [] ] );
route_check( [] === $types, 'An explicitly empty list stays empty.' );
register_blog( [ 'quarantined_cpt_bodyclean_enable_cpts' => false ] );
route_check( [] === $types, 'Disabled registration stays disabled.' );

$pages = [ 'blog' => new WP_Post(), 'services' => new WP_Post(), 'services/team' => new WP_Post(), 'services/private' => new WP_Post( 'private' ), 'services/draft' => new WP_Post( 'draft' ) ];
register_blog( [] );
$service->register_post_type();
route_check( false === $types['blog']->has_archive && false === $types['service_page']->has_archive, 'Native Pages retain both archive paths.' );
route_check( 'services' === $types['service_page']->rewrite['slug'] && 'services' === $types['service_page']->rest_base, 'Service posts keep their URLs and REST base.' );
foreach ( [ 'services', 'services/team', 'services/private', 'blog' ] as $path ) {
    $wp->request = $path;
    $query = apply_filters( 'request', [ 'post_type' => 'blog' === $path ? 'blog' : 'service_page', 'name' => 'team', 'lang' => 'nl' ] );
    route_check( [ 'lang' => 'nl', 'pagename' => $path ] === $query, 'Native page survives stale archive rules or child routes at ' . $path );
}
$wp->request = 'blog';
route_check( [ 'pagename' => 'blog' ] === apply_filters( 'request', [ 'pagename' => 'blog' ] ), 'Forced Blog routing cannot replace the original Page.' );
foreach ( [ 'services/new', 'services/draft', 'elsewhere' ] as $path ) {
    $wp->request = $path;
    $query = [ 'post_type' => 'service_page', 'name' => 'new' ];
    route_check( $query === apply_filters( 'request', $query ), 'Service URLs and unrelated paths remain unchanged at ' . $path );
}
$pages['consulting'] = new WP_Post();
$admin = true;
$_POST = [ 'option_page' => 'quarantined_cpt_bodyclean', 'action' => 'update', $multi => [ [ 'slug' => 'blog' ] ] ];
route_check( 'blog' === $blog->sanitize_cpt_definitions_option( $_POST[$multi] )[0]['type'], 'Saving the implicit Blog for the first time retains the active type even with an occupied page base.' );
route_check( 'blog' === $blog->sanitize_cpt_definitions_option( [ [ 'slug' => 'consulting' ] ] )[0]['type'], 'Refusing a conflicting change does not drop the initial Blog definition.' );
$_POST = [];
$admin = false;
route_check( 'services' === $service->sanitize_base_slug( 'consulting' ) && 'service_cpt_slug_conflict' === end( $errors ), 'Conflicting Service settings retain the existing slug.' );
route_check( 'services' === $service->sanitize_base_slug( 'wp-json' ) && 'offers' === $service->sanitize_base_slug( 'offers' ), 'Reserved routes are rejected and free routes accepted.' );
$options['service_cpt_slug'] = 'offers';
$service->register_post_type();
route_check( 'offers' === $types['service_page']->has_archive && 'offers' === $types['service_page']->rest_base, 'A saved free Service slug remains active.' );
$pages = [];
$options = $new_site;
$types = [];
$service->register_post_type();
route_check( 'services' === $types['service_page']->has_archive, 'A free default base keeps the normal Service archive.' );
$external = $types['blog'] = (object) [ 'rest_base' => 'external' ];
$definitions->setValue( $blog, null );
$blog->register_post_type();
route_check( $external === $types['blog'] && [] === nova_bridge_suite_get_managed_blog_post_types(), 'An existing Blog post type remains outside automatic registration and publishing.' );
echo "PASS $checks Blog and Service route checks\n";

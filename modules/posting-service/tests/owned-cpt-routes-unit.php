<?php
/** Upgrade from an already provisioned profile, including a manual Posts/Pages fallback. */
require __DIR__ . '/owned-cpt-sync-unit.php';

function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function trailingslashit( $url ) { return rtrim( $url, '/' ) . '/'; }
function get_post_types( $args, $format ) { return array_keys( $GLOBALS['wp_rewrite']->structures ); }
function get_post_type_object( $name ) { return (object) [ 'rewrite' => [ 'slug' => [ 'blog_two' => 'news', 'service_page' => 'services' ][$name] ?? $name ] ]; }
function has_filter( $hook ) { return ! empty( $GLOBALS['wpml'] ); }
function apply_filters( $hook, $value, ...$args ) {
    if ( 'wpml_active_languages' === $hook ) { return $GLOBALS['languages']; }
    if ( 'wpml_permalink' === $hook ) { return $GLOBALS['homes'][$args[0]]; }
    if ( 'wpml_get_translated_slug' === $hook ) { return $GLOBALS['slugs'][$args[0]][$args[1]] ?? $value; }
    return $value;
}
$wp_rewrite = new class {
    public $structures = [ 'post' => '', 'blog' => 'blog/%blog%', 'blog_two' => 'news/%blog_two%', 'service_page' => 'services/%service_page%' ];
    public function get_extra_permastruct( $name ) { return $this->structures[$name] ?? false; }
};
$options['home'] = 'https://example.test';
$options['permalink_structure'] = '/%postname%/';
$profiles = [];
foreach ( [ 'service_page' => 'service', 'blog' => 'informative', 'blog_two' => 'informative' ] as $name => $type ) {
    $types[$name] = [ 'page_type' => $type ];
    $profiles[$name] = Nova_Bridge_Suite_Mapping_Sync::$states[$client->site . ':owned-cpt:' . $name . ':' . $type]['template']['id'];
}
use Nova_Bridge_Suite_Owned_CPT_Routes as Routes;
$desired = Routes::candidates( $types, $profiles );
check( array_keys( $desired ) === [ 'informative:/blog/', 'informative:/news/', 'service:/services/' ], 'Each owned namespace has its own selector.' );
check( array_column( $desired, 'template_id' ) === [ $profiles['blog'], $profiles['blog_two'], $profiles['service_page'] ], 'Distinct profiles retain their identities.' );
// The included fixture ends with three cached "unselected" markers from the old sync.
$supports_thumbnail = false; Nova_Bridge_Suite_Owned_CPT_SEO::$enabled = false;
unset( $GLOBALS['wp_rest_additional_fields']['service_page']['meta_descriptions']['schema']['properties']['sp_image_1'] );
$GLOBALS['wp_rest_additional_fields']['service_page']['meta_descriptions']['get_callback'] = 'descriptions';
Nova_Bridge_Suite_Posting_Client::$seed_defaults['informative'] = '99999999-1234-4234-8123-aaaaaaaaaaaa';
Nova_Bridge_Suite_Posting_Client::$seed_routes = [];
$syncs = Nova_Bridge_Suite_Mapping_Sync::$syncs;
Nova_Bridge_Suite_Owned_CPT_Sync::refresh();
check( $syncs === Nova_Bridge_Suite_Mapping_Sync::$syncs && array_values( $desired ) === Nova_Bridge_Suite_Posting_Client::$seed_routes, 'Upgrade repairs routes without reauthoring unchanged profiles.' );
$requests = count( Nova_Bridge_Suite_Posting_Client::$instances );
Nova_Bridge_Suite_Owned_CPT_Sync::refresh();
check( $requests === count( Nova_Bridge_Suite_Posting_Client::$instances ), 'Ordinary page loads do not poll posting service.' );
$wp_rewrite->structures['blog'] = 'articles/%blog%';
Routes::refresh( $primary_connection, $types, array_diff_key( $profiles, [ 'service_page' => true ] ) );
$paths = array_column( Nova_Bridge_Suite_Posting_Client::$seed_routes, 'path_prefix' );
check( in_array( '/articles/', $paths, true ) && in_array( '/services/', $paths, true ) && ! in_array( '/blog/', $paths, true ), 'A failed Service refresh leaves its route alone while Blog moves.' );
$wp_rewrite->structures['blog'] = 'blog/%blog%';
Routes::refresh( $primary_connection, [], [] );
check( [] === Nova_Bridge_Suite_Posting_Client::$seed_routes, 'Disabling both modules cleans up their exact routes, including the deferred Service route.' );
Nova_Bridge_Suite_Posting_Client::$seed_routes = null;
class Owned_Route_Client extends Nova_Bridge_Suite_Posting_Client {
    public $routes = [], $race = false, $legacy = false, $bad_read = false;
    public function site_request( $method, $path, $body = [], $headers = [] ) {
        check( '/template-defaults' === $path, 'No template or per-URL mutation during route repair.' );
        if ( 'PUT' === $method ) {
            if ( $this->race ) { return new WP_Error( 'stale_revision', 'A different writer won.' ); }
            check( $headers['If-Match'] === '"' . $this->revision . '"', 'Compare with exact revision.' );
            $this->routes = array_reverse( $body['routes'] );
            $body['defaults'] = (array) $body['defaults'];
        }
        $reply = parent::site_request( $method, $path, $body, $headers );
        if ( ! $this->legacy ) { $reply['body']['routes'] = $this->bad_read && $this->writes && 'GET' === $method ? [] : $this->routes; }
        return $reply;
    }
}
foreach ( [ true, false ] as $native_first ) {
    $api = new Owned_Route_Client();
    $manual = [ 'informative' => '11111111-1234-4234-8123-aaaaaaaaaaaa', 'service' => '22222222-1234-4234-8123-aaaaaaaaaaaa' ];
    $api->defaults = $native_first ? $manual : [ 'informative' => $profiles['blog'], 'service' => $profiles['service_page'] ];
    $before = $api->defaults;
    $api->routes[] = $nested = [ 'page_type' => 'informative', 'path_prefix' => '/blog/events/', 'installation_path' => '/', 'template_id' => $manual['informative'] ];
    $managed = Routes::reconcile( $api, [], $desired );
    check( $managed === $desired && $before === $api->defaults && in_array( $nested, $api->routes, true ), 'Manual child routes and every default survive in either setup order.' );
    $api->defaults = $manual;
    check( Routes::reconcile( $api, $managed, $desired ) === $managed && count( $api->writes ) === 1, 'No second PUT when Posts takes over the fallback.' );
    $changed = $desired;
    unset( $changed['service:/services/'] );
    $changed['service:/offers/'] = array_replace( $desired['service:/services/'], [ 'path_prefix' => '/offers/' ] );
    $managed = Routes::reconcile( $api, $managed, $changed );
    check( $managed === $changed && ! in_array( '/services/', array_column( $api->routes, 'path_prefix' ), true ), 'Move only our old selector.' );
    $api->routes[] = $foreign = array_replace( $nested, [ 'path_prefix' => '/external/' ] );
    foreach ( $api->routes as $i => $row ) {
        if ( '/blog/' === $row['path_prefix'] ) { $api->routes[$i]['template_id'] = $manual['informative']; }
    }
    check( [] === Routes::reconcile( $api, $managed, [] ) && count( $api->routes ) === 3 && in_array( $foreign, $api->routes, true ), 'Disable removes only unchanged owned rows.' );
}
$blog = $desired['informative:/blog/'];
[ $same, $owned ] = Routes::plan( $desired, [], $desired );
check( $same === $desired && ! $owned, 'Never take ownership of pre-existing rows, including equal UUIDs.' );
foreach ( [ '/blog/', '/blog/events/', '/other/' ] as $prefix ) {
    $manual_route = array_replace( $blog, [ 'template_id' => $manual['informative'], 'path_prefix' => $prefix ] );
    if ( '/other/' === $prefix ) { unset( $manual_route['installation_path'] ); }
    $key = 'informative:' . $prefix;
    [ $next, $owned ] = Routes::plan( [ $key => $manual_route ], [], $desired );
    check( $next[$key] === $manual_route && isset( $owned['informative:/blog/'] ) === ( '/blog/events/' === $prefix ), 'Preserve explicit routes and installation boundaries.' );
}
$limit = new Owned_Route_Client();
for ( $i = 0; $i < 128; $i++ ) { $limit->routes[] = array_replace( $blog, [ 'path_prefix' => "/custom-$i/" ] ); }
check( 'nova_cpt_routes_limit' === Routes::reconcile( $limit, [], $desired )->get_error_code() && ! $limit->writes, 'Never truncate an existing table to fit the service limit.' );
$api = new Owned_Route_Client();
$api->legacy = true;
check( is_wp_error( Routes::reconcile( $api, [], $desired ) ) && ! $api->writes, 'Never infer an empty list from an old service.' );
$api->legacy = false; $api->race = true;
check( 'stale_revision' === Routes::reconcile( $api, [], $desired )->get_error_code() && ! $api->writes, 'Stale ETags do not overwrite newer decisions.' );
$api->race = false; $api->bad_read = true;
check( is_wp_error( Routes::reconcile( $api, [], $desired, $accepted ) ) && $accepted === $desired, 'A successful PUT without matching readback is not confirmed.' );
$api->bad_read = false;
check( $accepted === Routes::reconcile( $api, $accepted, $desired ) && count( $api->writes ) === 1, 'Retry verifies the accepted rows without losing ownership or writing twice.' );
foreach ( [ '%blog%', 'a/%year%/%blog%', 'a//b/%blog%', 'a/%2F/%blog%', '%2e%2e/%blog%', 'blog/%blog%/suffix' ] as $invalid ) {
    $wp_rewrite->structures['blog'] = $invalid;
    check( count( Routes::candidates( $types, $profiles ) ) === 2, 'Never claim ' . $invalid );
}
$wp_rewrite->structures['blog'] = 'blog/%blog%';
$options['permalink_structure'] = '/blog/%postname%/';
check( ! isset( Routes::candidates( $types, $profiles )['informative:/blog/'] ), 'Do not displace native Posts sharing the same base.' );
$options['permalink_structure'] = '/%postname%/';
$wp_rewrite->structures['blog_two'] = 'blog/%blog_two%';
check( array_keys( Routes::candidates( $types, $profiles ) ) === [ 'service:/services/' ], 'Two identical blog bases do not elect a winner.' );
$wp_rewrite->structures['blog_two'] = 'news/%blog_two%';
$options['home'] = 'https://example.test/shop/';
$wpml = true;
$languages = [ 'en' => [ 'default_locale' => 'en_US' ], 'fr' => [ 'default_locale' => 'fr_FR' ] ];
$homes = [ 'en' => $options['home'], 'fr' => 'https://example.test/shop/fr/' ];
$slugs['blog']['fr'] = 'actualités';
$localized = Routes::candidates( $types, $profiles );
check( isset( $localized['informative:/shop/fr/actualit%C3%A9s/'], $localized['informative:/shop/blog/'], $localized['service:/shop/fr/services/'] ) && count( $localized ) === 6, 'WPML localized slugs, language directories and hidden default.' );
check( array_unique( array_column( $localized, 'installation_path' ) ) === [ '/shop/' ], 'A language directory is not an installation path.' );
$homes['fr'] = 'https://fr.example.test/shop/';
$slugs = [];
check( count( Routes::candidates( $types, $profiles ) ) === 3, 'Shared paths on language domains are deduplicated.' );
$homes['fr'] .= '?lang=fr';
check( null === Routes::candidates( $types, $profiles ), 'Do not prune routes when a language home is unverifiable.' );
$wpml = false;
require_once __DIR__ . '/../includes/class-nova-bridge-suite-translation-writer.php';
require_once __DIR__ . '/../includes/class-nova-bridge-suite-mapped-content-target.php';
define( 'GTRANSLATE_VERSION', '5.0.2' );
class GTranslate { public static $lang_array = [ 'en' => 'English', 'nl' => 'Dutch' ]; }
$options['GTranslate'] = [ 'default_language' => 'en', 'pro_version' => 1, 'widget_look' => 'float', 'fincl_langs' => [ 'en', 'nl' ] ];
$translated = Routes::candidates( $types, $profiles );
check( isset( $translated['informative:/shop/nl/blog/'], $translated['service:/shop/nl/services/'] ) && count( $translated ) === 6, 'Hosted dictionary translations share the correct native profiles.' );
$options['GTranslate']['pro_version'] = 0;
check( count( Routes::candidates( $types, $profiles ) ) === 3, 'A translation widget does not invent language directories.' );
echo "Owned CPT route checks passed.\n";

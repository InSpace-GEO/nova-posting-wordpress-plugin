<?php
/** Real hook dispatch, in-memory localized options. REST_REQUEST is defined after plugin load. */
define( 'ABSPATH', __DIR__ . '/' );
require getenv( 'NOVA_WP_CORE_FIXTURE' ) . '/plugin.php';
require dirname( __DIR__, 3 ) . '/includes/class-nova-bridge-suite-wpml-support.php';
use Nova_Bridge_Suite_WPML_Support as Languages;

function wp_unslash( $value ) { return $value; }
function is_admin() { return false; }
function language_check( $ok, $message ) { if ( ! $ok ) { throw new RuntimeException( $message ); } }

$option = 'quarantined_cpt_bodyclean_label_author';
$shadow = $option . '__nova_lang_fr';
$group = 'quarantined_cpt_bodyclean';
$reads = 0;
add_filter( 'wpml_current_language', static function () { ++$GLOBALS['reads']; return 'fr'; } );
add_filter( 'wpml_default_language', static function () { ++$GLOBALS['reads']; return 'en'; } );
add_filter( 'wpml_object_id', static function ( $id ) { return $id + 1; } );
foreach ( [ 'localized_option_cache_language' => 'fr', 'localized_option_cache' => [ $shadow => [ 'exists' => true, 'value' => 'Auteur' ] ] ] as $key => $value ) {
    $property = new ReflectionProperty( Languages::class, $key );
    if ( PHP_VERSION_ID < 80100 ) { $property->setAccessible( true ); }
    $property->setValue( null, $value );
}
$_SERVER['REQUEST_METHOD'] = 'POST';
$_REQUEST = [ 'option_page' => $group ];
Languages::bootstrap();
Languages::register_localized_settings( $group, [ $option ] );
language_check( [ $group => [ $shadow ] ] === apply_filters( 'allowed_options', [ $group => [ $option ] ] ), 'Normal settings forms save the localized value.' );
language_check( 'old' === apply_filters( 'pre_update_option', 'new', $option, 'old' ), 'A localized form cannot overwrite global settings.' );
language_check( 'Auteur' === apply_filters( 'pre_option_' . $option, false, $option, '' ), 'Normal form posts retain localized options.' );
$_SERVER['REQUEST_METHOD'] = 'GET';
language_check( 'Auteur' === apply_filters( 'pre_option_' . $option, false, $option, '' ), 'Normal visitor reads retain language routing.' );

// WordPress recognizes the REST route during parse_request, after all plugin bootstrap calls.
define( 'REST_REQUEST', true );
foreach ( [
    [ 'GET', null, null, false ], [ 'HEAD', null, null, false ], [ 'OPTIONS', null, null, false ],
    [ 'POST', null, null, true ], [ 'PUT', null, null, true ], [ 'PATCH', null, null, true ], [ 'DELETE', null, null, true ],
    [ 'GET', 'PATCH', null, true ], [ 'GET', null, 'delete', true ], [ 'POST', 'GET', 'DELETE', false ],
    [ 'POST', null, 'GET', false ], [ 'GET', [ 'invalid' ], null, true ],
] as [ $method, $override, $header, $writing ] ) {
    $_SERVER['REQUEST_METHOD'] = $method;
    $_GET['_method'] = $override;
    $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] = $header;
    $reads = 0;
    $actual = apply_filters( 'pre_option_' . $option, false, $option, '' );
    language_check( ( $writing ? false : 'Auteur' ) === $actual, 'Option shadowing follows the effective REST method.' );
    language_check( ( $writing ? $option : $shadow ) === Languages::get_localized_option_name( $option ), 'Direct option helpers follow the same request scope.' );
    language_check( [ $group => [ $writing ? $option : $shadow ] ] === apply_filters( 'allowed_options', [ $group => [ $option ] ] ), 'REST write callbacks skip form remapping.' );
    language_check( 'existing' === apply_filters( 'pre_option_' . $option, 'existing', $option, '' ), 'Other plugins can still supply an option.' );
    apply_filters( 'pre_update_option', 'new', $option, 'old' );
    language_check( $writing ? 0 === $reads : $reads > 0, 'REST writes must not recurse through language lookup.' );
    language_check( has_filter( 'wpml_config_array' ) && has_filter( 'pll_get_post_types' ) && has_filter( 'pll_translate_post_meta' ) && 8 === Languages::maybe_translate_post_id( 7, 'post' ), 'Taxonomy, translation and post-type integration remain available.' );
}
echo "PASS localized options through visitor, settings and REST method changes\n";

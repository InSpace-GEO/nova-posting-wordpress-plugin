<?php
/** Known-ID publishing for saved Divi 4 shortcode layouts. */
putenv( 'NOVA_DIVI_UNIT_VERSION=4.27.5' );
require __DIR__ . '/recipe-builders-unit.php';
$before_checks = $assertions;

if ( ! function_exists( 'metadata_exists' ) ) { function metadata_exists( $type, $id, $key ) { return array_key_exists( $key, $GLOBALS['recipe_meta'][ $id ] ?? [] ); } }
if ( ! function_exists( 'clean_post_cache' ) ) { function clean_post_cache( $id ) {} }
if ( ! function_exists( 'wp_update_post' ) ) { function wp_update_post( $data, $error = false ) { $data = wp_unslash( $data ); $id = (int) $data['ID']; foreach ( $data as $key => $value ) { $GLOBALS['recipe_posts'][ $id ]->$key = $value; } return $id; } }
if ( ! class_exists( 'ET_Core_PageResource' ) ) {
    class ET_Core_PageResource { public static $cleared = 0; public static function remove_static_resources( $post_id, $owner ) { self::$cleared++; } }
}

$content = '[et_pb_section fb_built="1" _builder_version="4.27.5"][et_pb_row _builder_version="4.27.5"][et_pb_column type="4_4"]'
    . '[et_pb_text _builder_version="4.27.5"]<h1>Dakonderhoud</h1>[/et_pb_text][et_pb_text]<p>Old body text.</p>[/et_pb_text]'
    . '[et_pb_button button_text="Contact" button_url="/contact/"][/et_pb_button][/et_pb_column][/et_pb_row][/et_pb_section]';
$GLOBALS['recipe_posts'][930] = (object) [ 'ID' => 930, 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Divi', 'post_content' => $content, 'post_excerpt' => '' ];
$GLOBALS['recipe_meta'][930] = [ '_et_pb_use_builder' => 'on', '_et_pb_page_layout' => 'et_full_width_page' ];
$divi = Nova_Bridge_Suite_Recipe_Builders::adapter( 'divi4' );
$capture = recipe_ok( $divi->capture( 930 ), 'A Divi 4 page is captured' );
recipe_assert( ! array_key_exists( '_et_pb_use_builder', $capture['blueprint']['meta'] ), 'The Divi builder flag is not captured as page metadata, so saved layouts stay valid' );
$col = '/document/0/children/0/children/0/children/';
$recipe = [ 'format' => 'nova-layout-recipe/v1', 'builder' => 'divi4', 'mode' => 'static', 'blueprint' => $capture['blueprint'], 'regions' => [], 'bindings' => [
    [ 'target' => $col . '0/text', 'source' => '/title', 'format' => 'text', 'required' => true ],
    [ 'target' => $col . '1/text', 'source' => '/body', 'format' => 'html', 'required' => true ],
    [ 'target' => $col . '2/attributes/button_text', 'source' => '/cta', 'format' => 'text', 'required' => true ],
] ];
$compiled = recipe_ok( Nova_Bridge_Suite_Recipe_Engine::compile( $recipe, [ 'title' => 'Nieuwe titel', 'body' => '<p>Nieuwe tekst.</p>', 'cta' => 'Bel "nu" [gratis]' ], 'divi4-publish' ), 'A Divi 4 layout compiles' );
$payload = $compiled['writer_payload'];
recipe_assert( is_array( $payload['divi4_document'] ?? null ) && nova_mapping_wpb_compact_to_shortcodes( $payload['divi4_document'] ) === $payload['layout']['raw_shortcodes'], 'The structured Divi document matches the generated shortcodes' );
$raw = $payload['layout']['raw_shortcodes'];
recipe_assert( false !== strpos( $raw, 'Nieuwe titel' ) && false !== strpos( $raw, '<p>Nieuwe tekst.</p>' ) && false === strpos( $raw, 'Old body text' ), 'Mapped Divi text is written into the layout' );
recipe_assert( false !== strpos( $raw, '[et_pb_button button_text="Bel %22nu%22 %91gratis%93" button_url="/contact/"]' ), 'Quotes and brackets in a mapped Divi attribute use Divi\'s own encoding: ' . $raw );

// Publishing writes the document, the page settings and the Divi builder flag, then verifies them.
$GLOBALS['recipe_posts'][931] = (object) [ 'ID' => 931, 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Draft', 'post_content' => '', 'post_excerpt' => '' ];
$GLOBALS['recipe_meta'][931] = [];
recipe_assert( true === $divi->publication_support( 'page' )['supported'], 'Divi 4 has a publishing provider' );
recipe_assert( 'divi4-shortcodes-v1' === recipe_ok( $divi->publication_probe( 'page', $payload, 'draft' ), 'Divi probe' )['provider_version'], 'The Divi provider version is stable' );
$cleared = ET_Core_PageResource::$cleared;
recipe_ok( $divi->publication_apply( 931, $payload, [ 'title' => 'Dienst', 'excerpt' => 'Samenvatting' ] ), 'A Divi page is written by known ID' );
$saved = $GLOBALS['recipe_meta'][931];
recipe_assert( $raw === $GLOBALS['recipe_posts'][931]->post_content && 'Dienst' === $GLOBALS['recipe_posts'][931]->post_title, 'Divi content and title are saved' );
recipe_assert( 'on' === ( $saved['_et_pb_use_builder'] ?? null ) && 'et_full_width_page' === ( $saved['_et_pb_page_layout'] ?? null ), 'The page opens in the Divi builder with its page settings' );
recipe_assert( [] === array_filter( array_keys( $saved ), static function ( $key ) { return 0 === strpos( $key, '_wpb_' ) || 0 === strpos( $key, '_fusion_' ); } ), 'No WPBakery or Avada state is written to a Divi page' );
recipe_assert( $cleared < ET_Core_PageResource::$cleared, 'Divi static CSS is cleared after the save' );
recipe_ok( $divi->publication_verify( 931, $payload ), 'The saved Divi page verifies' );
$GLOBALS['recipe_meta'][931]['_et_pb_use_builder'] = 'off';
recipe_assert( is_wp_error( $divi->publication_verify( 931, $payload ) ), 'A page switched out of the Divi builder fails verification' );
$GLOBALS['recipe_meta'][931]['_et_pb_use_builder'] = 'on'; $GLOBALS['recipe_posts'][931]->post_content .= ' ';
recipe_assert( is_wp_error( $divi->publication_verify( 931, $payload ) ), 'A changed Divi document fails verification' );
$bad = $payload; $bad['meta']['_et_pb_use_builder'] = 'off';
recipe_assert( is_wp_error( $divi->publication_probe( 'page', $bad, 'draft' ) ), 'The Divi builder flag cannot be overridden by stored page metadata' );
$GLOBALS['recipe_posts'][931]->post_content = $raw;
recipe_assert( ! is_wp_error( $divi->verify_saved( 931, $payload ) ), 'A Divi draft verifies against its structured document' );

$GLOBALS['recipe_denied'] = [ 'edit_posts' ];
recipe_assert( ! $divi->publication_support( 'page' )['supported'], 'The publishing actor must be allowed to edit the post type' );
unset( $GLOBALS['recipe_denied'] );
recipe_assert( ! Nova_Bridge_Suite_Recipe_Builders::adapter( 'divi5' )->publication_support( 'page' )['supported'], 'Divi 5 still reports no shortcode publishing provider' );

echo 'Divi 4 publishing checks: ' . ( $assertions - $before_checks ) . " passed.\n";

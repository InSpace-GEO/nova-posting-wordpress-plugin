<?php
/** Full registered API harness plus signed source/manual-selection regressions. */
require __DIR__ . '/layout-recipes-api-unit.php';
function home_url( $path = '/' ) { return 'https://site.example' . $path; }
function wp_parse_url( $url ) { return parse_url( $url ); }
function url_to_postid( $url ) { return 'https://site.example/original/' === $url ? 11 : ( 'https://site.example/article/' === $url ? 12 : 0 ); }
function add_query_arg( $args, $url ) { return $url . ( strpos( $url, '?' ) === false ? '?' : '&' ) . http_build_query( $args ); }
if ( ! function_exists( 'get_post_thumbnail_id' ) ) { function get_post_thumbnail_id( $id ) { return $GLOBALS['visual_thumbnails'][$id] ?? 0; } }
if ( ! function_exists( 'wp_get_attachment_url' ) ) { function wp_get_attachment_url( $id ) { return 'https://site.example/media/' . $id . '.png'; } }
class Nova_Bridge_Suite_Mapping_Preview { public static function url( $source ) { return $source['url'] . '?authenticated-preview=1'; } }
require dirname( __DIR__ ) . '/includes/class-nova-bridge-suite-recipe-visual.php';
$visual_checks = 0;
function visual_ok( $condition, $message ) { global $visual_checks; ++$visual_checks; if ( ! $condition ) { throw new RuntimeException( $message ); } }
function visual_result( $response ) { if ( is_wp_error( $response ) ) { throw new RuntimeException( $response->get_error_message() ); } return $response->get_data(); }
$administrator = true; $nonce_valid = true; $denied_caps = []; $posts[11]->post_type = 'page'; $posts[11]->post_content = '<p>Original source.</p>'; $posts[11]->post_title = 'Original example';
$posts[11]->post_excerpt = '<p>The example&#039;s own summary.</p>'; $visual_thumbnails[11] = 3537;
$resource = Nova_Bridge_Suite_Document_Mapping::resources()[0];
$source_before = serialize( $posts[11] ); $settings_before = serialize( $options ); $writes_before = $writes;
// Exercise the Core-only provider with no ACF group registered for this example.
$previous_acf_schema = $acf_schema;
$acf_schema = [];
$design = visual_result( Nova_Bridge_Suite_Layout_Recipes::design( new RecipeRequest( [], [ 'resource_id'=>'post_type:page','builder'=>'auto','reference_id'=>11,'mode'=>'static','manual_selection'=>true ] ) ) );
visual_ok( $design['builder'] === 'core', 'Auto capture identifies the real provider.' );
$body_fields = array_values( array_filter( $design['fields'], static function ( $field ) { return empty( $field['native_media'] ); } ) );
$media_fields = array_values( array_filter( $design['fields'], static function ( $field ) { return ! empty( $field['native_media'] ); } ) );
visual_ok( count( $body_fields ) === 3 && count( $design['preview_fields'] ) === count( $design['fields'] ), 'Captured Core inventory keeps title/body, adds the native excerpt and keeps the complete preview inventory.' );
visual_ok( count( $media_fields ) === 1 && $media_fields[0]['target'] === '/native_post/featured_image' && false === $media_fields[0]['required'], 'Thumbnail-capable native destinations expose an optional Featured image alongside their real body fields.' );
visual_ok( $design['recipe_preset']['bindings'] === [] && $design['recipe_preset']['regions'] === [], 'A manual capture keeps content fixed until explicitly selected.' );
visual_ok( $design['sample'] instanceof stdClass, 'Empty manual sample exports as a JSON object, never an array.' );
visual_ok( $design['source_reference']['reference_id'] === 11 && $design['source_reference']['resource_id'] === 'post_type:page', 'Source identity is explicit.' );
visual_ok( $design['visual_preview']['status'] === 'available' && strpos( $design['visual_preview']['url'],'nova_recipe_canvas=') !== false, 'Authenticated correlated canvas URL exists.' );
parse_str( parse_url( $design['visual_preview']['url'], PHP_URL_QUERY ), $canvas_query );
visual_ok( '1' === ( $canvas_query['ao_noptimize'] ?? null ) && isset( $canvas_query['authenticated-preview'], $canvas_query['nova_recipe_digest'] )
    && ! str_contains( $design['source_reference']['url'], 'ao_noptimize' ), 'Only the signed canvas URL requests the unoptimized document; public source URLs are unchanged.' );
visual_ok( $design['preview_fields'][0]['locator']['reference_id'] === 11 && $design['preview_fields'][0]['field_id'] === $design['fields'][0]['field_id'], 'Canvas IDs belong to the captured native inventory.' );
visual_ok( $design['fields'][0]['current_value'] === 'Original example', 'Current native values are shown independently of mapping selection.' );
$native_preview = array_column( $design['preview_fields'], null, 'target' );
visual_ok( isset( $native_preview['/native_post/excerpt'] ) && ! isset( $native_preview['/native_post/title'] ), 'Core exposes an independent excerpt without duplicating its document title.' );
visual_ok( $native_preview['/native_post/excerpt']['locator']['text'] === "The example's own summary." && $native_preview['/native_post/excerpt']['current_value'] === $posts[11]->post_excerpt, 'Excerpt preview receives decoded visible text and retains the actual stored value.' );
visual_ok( $native_preview['/native_post/featured_image']['locator']['media'] === wp_get_attachment_url( 3537 ) && $native_preview['/native_post/featured_image']['locator']['attachment_id'] === 3537 && $native_preview['/native_post/featured_image']['current_value'] === wp_get_attachment_url( 3537 ), 'Featured preview receives the validated example attachment identity and URL.' );
$excerpt_recipe = $design['recipe_preset']; $excerpt_recipe['bindings'][] = [ 'target' => '/native_post/excerpt', 'source' => '/summary', 'format' => 'text', 'required' => false, 'label' => 'Excerpt' ];
$excerpt_plan = Nova_Bridge_Suite_Recipe_Engine::compile( $excerpt_recipe, [ 'summary' => 'A new mapped summary.' ], 'core-excerpt' );
visual_ok( ! is_wp_error( $excerpt_plan ) && $excerpt_plan['post_fields']['excerpt'] === 'A new mapped summary.' && $excerpt_plan['writer_payload']['content'] === $posts[11]->post_content, 'A mapped core excerpt compiles as its post column and leaves the body unchanged.' );
$without_excerpt = Nova_Bridge_Suite_Recipe_Engine::compile( $excerpt_recipe, [], 'core-excerpt-omitted' );
visual_ok( ! is_wp_error( $without_excerpt ) && ! isset( $without_excerpt['post_fields']['excerpt'] ), 'Missing optional excerpt content does not copy the example summary.' );
visual_ok( serialize($posts[11]) === $source_before && serialize($options) === $settings_before && $writes === $writes_before, 'Capture has no page/settings/backend writes.' );
$url_design = visual_result( Nova_Bridge_Suite_Layout_Recipes::design( new RecipeRequest( [], [ 'resource_id'=>'post_type:page','builder'=>'auto','reference_id'=>0,'reference_url'=>'https://site.example/original/','mode'=>'static','manual_selection'=>true ] ) ) );
visual_ok( $url_design['source_reference']['reference_id'] === 11, 'Local URL resolves to the exact source ID.' );
foreach ( [ 'https://attacker.example/original/','https://user:pass@site.example/original/','javascript:alert(1)' ] as $url ) { visual_ok( is_wp_error( Nova_Bridge_Suite_Recipe_Visual::resolve_url($resource,$url) ), 'External/credential-bearing URL refused.' ); }
visual_ok( is_wp_error( Nova_Bridge_Suite_Layout_Recipes::design( new RecipeRequest([],['resource_id'=>'post_type:page','builder'=>'auto','reference_id'=>12,'reference_url'=>'https://site.example/original/','mode'=>'static']) ) ), 'Conflicting source URL and ID rejected.' );
visual_ok( is_wp_error( Nova_Bridge_Suite_Recipe_Visual::resolve_url($resource,'https://site.example/article/') ), 'Source post type must match destination.' );
visual_ok( is_wp_error( Nova_Bridge_Suite_Layout_Recipes::design( new RecipeRequest([],['resource_id'=>'post_type:page','builder'=>'auto','reference_id'=>0,'mode'=>'static']) ) ), 'Auto detection needs an existing example.' );
$recipe=$design['recipe_preset'];$recipe['bindings'][]=['id'=>'nova_role_intro_123','label'=>'Introduction','target'=>'/document/sections/0/body','source'=>'/custom/intro_123','format'=>'html','required'=>false,'instructions'=>'Introduce the subject of this page.'];
$body=['recipe'=>$recipe,'source_reference'=>$design['source_reference'],'source_receipt'=>$design['source_receipt']];
visual_ok( is_array(Nova_Bridge_Suite_Recipe_Visual::validate_source($body,$recipe,$resource)), 'Certified source validates against current native design.' );
$reordered=$body;$reordered['source_reference']=array_reverse($body['source_reference'],true);
visual_ok( is_array(Nova_Bridge_Suite_Recipe_Visual::validate_source($reordered,$recipe,$resource)), 'Source receipt is independent of object key order.' );
foreach ( ['reference_id'=>12,'builder'=>'elementor','native_digest'=>str_repeat('a',64)] as $key=>$value ) { $forged=$body;$forged['source_reference'][$key]=$value;visual_ok(is_wp_error(Nova_Bridge_Suite_Recipe_Visual::validate_source($forged,$recipe,$resource)),'Source identity/digest forgery refused.'); }
$changed=$body;$changed['source_reference']['title']='Injected title';$changed['source_reference']['url']='https://attacker.example/';$canonical=Nova_Bridge_Suite_Recipe_Visual::validate_source($changed,$recipe,$resource);
visual_ok( is_array($canonical) && $canonical['title']==='Original example' && $canonical['url']===get_permalink(11), 'Presentation strings and URLs are recomputed, not trusted.' );
$posts[11]->post_content='<p>Changed while mapping.</p>';
visual_ok( is_wp_error(Nova_Bridge_Suite_Recipe_Visual::validate_source($body,$recipe,$resource)), 'Changed source refuses an outdated mapping save.' );
$stale=Nova_Bridge_Suite_Recipe_Visual::enrich($design,$resource,0,$body['source_reference'],$body['source_receipt']);
visual_ok( $stale['visual_preview']['status']==='stale' && !isset($stale['visual_preview']['url']), 'A stale example never receives misleading clickable provenance.' );
$save = $body + [
    'id' => wp_generate_uuid4(), 'expected_revision' => 0, 'expected_default' => Nova_Bridge_Suite_Layout_Recipes::defaults()['post_type:page'] ?? null,
    'resource_id' => 'post_type:page', 'label' => 'Visual example', 'seal' => $design['seal'],
];
rejected( Nova_Bridge_Suite_Layout_Recipes::save( new RecipeRequest( [], $save ) ), 409, 'Direct save accepted a source that changed after capture.' );
visual_ok( serialize( $options ) === $settings_before && $writes === $writes_before, 'A rejected direct save changed settings or a native item.' );
$posts[11]->post_content='<p>Original source.</p>';
$forged = $save; $forged['source_receipt'] = 'forged';
rejected( Nova_Bridge_Suite_Layout_Recipes::save( new RecipeRequest( [], $forged ) ), 409, 'Direct save accepted an invalid source receipt.' );
$saved=visual_result(Nova_Bridge_Suite_Layout_Recipes::save(new RecipeRequest([],$save)));
visual_ok( $saved['source_reference']['reference_id']===11 && $saved['source_receipt']===$design['source_receipt'], 'Source evidence is retained with immutable revision.' );
visual_ok( serialize( $posts[11] ) === $source_before && $writes === $writes_before, 'Direct save modified the original source.' );
$profile=visual_result(Nova_Bridge_Suite_Layout_Recipes::profile(new RecipeRequest(['id'=>$saved['id']])));
visual_ok( $profile['design']['visual_preview']['status']==='available' && $profile['design']['visual_preview']['session_id']!==$design['visual_preview']['session_id'], 'Reload issues a fresh canvas session for the same certified source.' );
$lookup = [ 'resource_id' => 'post_type:page', 'builder' => 'auto', 'reference_id' => 0, 'reference_url' => 'https://site.example/original/', 'mode' => 'mixed', 'manual_selection' => true, 'resume' => [] ];
$existing = visual_result( route( 'design', 'POST', [], $lookup ) )['resume_profile'];
visual_ok( $existing['id'] === $saved['id'] && $existing['revision'] === $saved['revision'] && $existing['recipe'] === $saved['recipe'], 'A fresh wizard restores the saved mapping for the native page resolved from a URL.' );
$current = $lookup; $current['resume'] = [ 'current_reference_id' => 11 ];
visual_ok( visual_result( route( 'design', 'POST', [], $current ) )['resume_current'] === 11, 'An in-progress mapping takes precedence over the saved profile for the same URL.' );
$filtered = $lookup; $filtered['resume'] = [ 'mode' => 'static' ];
visual_ok( isset( visual_result( route( 'design', 'POST', [], $filtered ) )['resume_profile'] ), 'The static choice resumes an existing fixed-field template.' );
$filtered['resume'] = [ 'posting_page_type' => 'informative' ];
visual_ok( isset( visual_result( route( 'design', 'POST', [], $filtered ) )['recipe_preset'] ), 'An explicit informative layout does not reuse a Service profile.' );
$filtered = $lookup; $filtered['resource_id'] = 'post_type:post';
rejected( route( 'design', 'POST', [], $filtered ), 403, 'A matching URL on a different endpoint cannot resume a profile.' );
$duplicate = $save; $duplicate['id'] = wp_generate_uuid4(); $duplicate['expected_default'] = Nova_Bridge_Suite_Layout_Recipes::defaults()['post_type:page'];
$duplicate = visual_result( route( 'save', 'POST', [], $duplicate ) );
visual_ok( visual_result( route( 'design', 'POST', [], $lookup ) )['resume_profile']['id'] === $duplicate['id'], 'Two matching profiles prefer the active endpoint default.' );
$defaults_before = $options[RECIPE_OPTION]['defaults']; unset( $options[RECIPE_OPTION]['defaults']['post_type:page'] );
rejected( route( 'design', 'POST', [], $lookup ), 409, 'Multiple matches without a matching default require the administrator to choose.' );
$options[RECIPE_OPTION]['defaults'] = $defaults_before;
$recipe['bindings'][0]['id']='nova_role_custom_123';$recipe['bindings'][0]['instructions']='';
visual_ok( is_wp_error(Nova_Bridge_Suite_Layout_Recipes::preview(new RecipeRequest([],['recipe'=>$recipe,'seal'=>$design['seal'],'input'=>['content'=>[]]]))), 'Custom purpose requires an explicit instruction.' );
$recipe['bindings'][0]['instructions']='A short plain-language promise relevant to the page.';
visual_ok( !is_wp_error(Nova_Bridge_Suite_Layout_Recipes::preview(new RecipeRequest([],['recipe'=>$recipe,'seal'=>$design['seal'],'input'=>['content'=>['custom'=>['intro_123'=>'<p>Custom promise.</p>']]]]))), 'An instructed custom purpose compiles.' );
$compound = $design; $compound['builder'] = 'gutenberg'; $compound['blueprint'] = [ 'document' => [ [ 'innerHTML' => '<figure><img src="https://site.example/a.jpg" /></figure>' ] ] ]; $compound['fields'] = [ [ 'target'=>'/document/0/innerHTML','label'=>'Image URL','format'=>'url','kind'=>'image_url','value'=>'https://site.example/a.jpg','writable'=>true,'native_node_id'=>'internal-block-id','locator'=>[ 'strategy'=>'native_anchor','anchor'=>'hero-photo' ] ] ]; $compound['containers']=[];
$semantic = Nova_Bridge_Suite_Recipe_Visual::enrich($compound,$resource);
visual_ok( $semantic['fields'][0]['current_value']==='https://site.example/a.jpg', 'Compound carriers show the decoded content value, never native HTML as a URL.' );
visual_ok( $semantic['preview_fields'][0]['locator']['strategy']==='native_anchor' && $semantic['preview_fields'][0]['locator']['node_id']==='hero-photo', 'Native DOM anchors use the exact declared anchor rather than an internal builder node ID.' );
$term_visual=Nova_Bridge_Suite_Recipe_Visual::enrich($design,['type'=>'taxonomy','id'=>'taxonomy:product_cat','taxonomy'=>'product_cat']);
visual_ok( $term_visual['preview_fields'][0]['locator']['control_path']===['name'], 'Term title uses its native archive-name locator.' );
$body_locator=array_values(array_filter($term_visual['preview_fields'],static function($f){return $f['target']==='/document/sections/0/body';}));
visual_ok( $body_locator[0]['locator']['control_path']===['description'], 'Term content uses its native archive-description locator.' );
echo 'PASS '.$visual_checks." visual recipe API checks.\n";

$acf_schema = $previous_acf_schema;

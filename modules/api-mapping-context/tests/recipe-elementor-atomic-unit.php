<?php
/** Elementor v4 stores these two widgets as typed property trees inside Flexboxes. */
require_once __DIR__ . '/recipe-engine-unit.php';

function esc_url( $url ) { return htmlspecialchars( $url, ENT_QUOTES ); }
function wp_get_attachment_url( $id ) { return 'https://example.test/media/' . $id . '.jpg'; }

$prop = static function ( $type, $value ) { return [ '$$type' => $type, 'value' => $value ]; };
$paragraph = widget( 'para', 'e-paragraph', [ 'paragraph' => $prop( 'escaped-html', 'Original <strong>paragraph</strong>' ) ] );
$src = $prop( 'image-src', [ 'id' => $prop( 'image-attachment-id', 87 ) ] );
$image = widget( 'photo', 'e-image', [ 'image' => $prop( 'image', [ 'src' => $src, 'size' => $prop( 'string', 'large' ) ] ) ] );
$layout = [ 'document' => [ [ 'elType' => 'e-flexbox', 'id' => 'flex', 'elements' => [ $paragraph, $image ] ] ] ];
$fields = array_values( array_filter( good( $adapter->describe( $layout ), 'Atomic widget inventory' )['fields'], static fn( $field ) => $field['writable'] ) );
check( count( $fields ) === 2 && $fields[0]['value'] === 'Original <strong>paragraph</strong>' && $fields[1]['value'] === wp_get_attachment_url( 87 ), 'Capture both widget values and keep their native owners' );
$photo = binding( $fields[1]['target'], '/custom/photo', 'url' ) + [ 'native_media' => true ];
$copy = binding( $fields[0]['target'], '/custom/copy', 'html' );
$result = good( Nova_Bridge_Suite_Recipe_Engine::compile( recipe( $layout, [ $copy, $photo ], [], 'static' ), [ 'custom' => [ 'copy' => 'New <em>copy</em>', 'photo' => 'https://example.test/new.jpg' ] ], 'atomic' ), 'Both mappings compile' );
check( str_contains( $result['preview_html'], 'New <em>copy</em>' ) && str_contains( $result['preview_html'], wp_get_attachment_url( 87 ) ), 'Preview shows mapped copy and the captured image pending import' );
check( $result['writer_payload']['nova_media'][$photo['target']]['kind'] === 'elementor_atomic', 'Publication receives the typed image source target' );
$external = good( $adapter->bind( $layout, binding( $photo['target'], '/image', 'url' ), 'https://example.test/replacement.jpg' ), 'External image URL binding' );
$external_fields = good( $adapter->describe( $external ), 'Recapture an external Atomic Image' )['fields'];
check( $external_fields[1]['value'] === 'https://example.test/replacement.jpg', 'External image exposes the authored URL' );
check( Nova_Bridge_Suite_Elementor_Atomic::is_image_target( $external, $photo['target'] ) && ! Nova_Bridge_Suite_Elementor_Atomic::is_image_target( $external, $copy['target'] ), 'Only a typed image source accepts an imported attachment' );
$protected = $layout;
$protected['document'][0]['elements'][0]['settings']['paragraph']['$$type'] = 'dynamic';
$protected['document'][0]['elements'][1]['settings']['image']['value']['src']['disabled'] = true;
bad( $adapter->validate_binding( $protected, $copy ), 'A dynamic paragraph stays protected' );
bad( $adapter->validate_binding( $protected, $photo ), 'A disabled image source stays protected' );

// Inherited controls have no native value until the binding is written.
$classic_default = widget( 'classic-default', 'text-editor', [] );
$atomic_default = widget( 'atomic-default', 'e-paragraph', [] );
unset( $atomic_default['settings'] );
$code = widget( 'example-code', 'shortcode', [ 'shortcode' => '[example]' ] );
$reference = [ 'document' => [ container( 'layout', [ $classic_default, $atomic_default, container( 'promo', [ $code ] ) ] ) ] ];
$inventory = good( $adapter->describe( $reference ), 'Default widgets and structural controls are discoverable' );
check( $inventory['blueprint'] === $reference, 'Describing defaults preserves the frozen source' );
$items = array_column( $inventory['fields'], null, 'target' );
$base = '/document/0/elements/';
$plain = binding( $base . '0/settings/editor', '/classic' );
$atomic_body = binding( $base . '1/settings/paragraph/value', '/atomic' );
$promo = $base . '2';
$code_target = $promo . '/elements/0';
check( isset( $items[$plain['target']], $items[$atomic_body['target']] ) && $items[$code_target]['roles'] === [], 'Code offers only structural actions' );
bad( $adapter->validate_binding( $reference, binding( $code_target, '/copy' ) ), 'Cannot map generated content into executable code' );
$html = '<h2>Title</h2><p>Body <em>copy</em></p><table><tr><td>Cell</td></tr></table>';
$recipe = recipe( $reference, [ $plain, $atomic_body ], [], 'static' );
$recipe['omissions'] = [ [ 'target' => $promo ] ];
$output = good( Nova_Bridge_Suite_Recipe_Engine::compile( $recipe, [ 'classic' => $html, 'atomic' => $html ], 'default-body' ), 'Inherited values compile with section omission' );
$nodes = $output['writer_payload']['elementor_data'][0]['elements'];
check( count( $nodes ) === 2 && $nodes[0]['settings']['editor'] === $html, 'Classic editor retains the HTML and the shortcode section is omitted' );
check( $nodes[1]['elType'] === 'e-div-block' && count( $nodes[1]['elements'] ) === 3 && str_contains( $nodes[1]['elements'][2]['settings']['editor'], '<td>Cell</td>' ), 'Atomic body retains every top-level block in an editable child' );

// Use the typed destination stored by Elementor. Its renderer derives href from this value.
$linked = $paragraph;
$linked['settings']['link'] = $prop( 'link', [ 'destination' => $prop( 'url', 'https://example.test/event' ) ] );
$target = binding( '/document/0/settings/paragraph/value', '/body', 'html' );
foreach ( [ '<ul><li>One</li></ul>', '<ol><li>Two</li></ol>', '<blockquote>Three</blockquote>' ] as $supported ) {
    $changed = good( $adapter->bind( [ 'document' => [ $linked ] ], $target, $supported ), 'Native linked paragraph accepts supported markup' );
    $expected = $linked;
    $expected['settings']['paragraph']['value'] = $supported;
    check( $changed['document'][0] === $expected, 'Keep the original linked widget and its settings' );
}
bad( $adapter->bind( [ 'document' => [ $linked ] ], $target, '<h2>Section</h2>' ), 'Protect an active link during structural expansion' );
foreach ( [ null, $prop( 'url', '' ) ] as $destination ) {
    $cleared = $linked;
    $cleared['settings']['link']['value']['destination'] = $destination;
    $body = good( $adapter->bind( [ 'document' => [ $cleared ] ], $target, '<p>Figure [A] shows the layout.</p>' ), 'Expand body with a cleared link and bracketed prose' );
    check( $body['document'][0]['elements'][0]['settings']['editor'] === '<p>Figure [A] shows the layout.</p>' && ! isset( $body['document'][0]['settings']['link'] ), 'Keep bracketed prose and avoid adding a wrapper link' );
}

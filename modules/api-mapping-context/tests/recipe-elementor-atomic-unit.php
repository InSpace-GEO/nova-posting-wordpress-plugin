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

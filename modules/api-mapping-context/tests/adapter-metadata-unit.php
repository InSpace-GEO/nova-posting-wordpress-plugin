<?php
/** Exercise legacy adapter inputs with the real WordPress serialization checks. */
use Nova_Mapping_Breakdance_Document as Breakdance;
use Nova_Mapping_Gutenberg_ACF as Gutenberg_ACF;
use NOVA_Mapping_Elementor\Elementor_Service;

$core = getenv( 'NOVA_WP_CORE_FIXTURE' );
if ( ! $core || ! is_file( $core . '/functions.php' ) ) { throw new RuntimeException( 'Set NOVA_WP_CORE_FIXTURE to a WordPress core fixture.' ); }
define( 'ABSPATH', dirname( $core ) . '/' );
define( 'WPINC', basename( $core ) );
require $core . '/functions.php';
require $core . '/formatting.php';
require $core . '/plugin.php';
require $core . '/class-wp-error.php';
require dirname( __DIR__ ) . '/adapters/breakdance-document.php';
require dirname( __DIR__ ) . '/adapters/gutenberg-acf.php';
require dirname( __DIR__ ) . '/adapters/elementor/class-elementor-service.php';

function __( $message, $domain ) { return $message; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function metadata_exists( $kind, $id, $key ) { return true; }
function get_post( $id ) { return (object) [ 'post_type' => 'page' ]; }
function get_page_template_slug( $id ) { return ''; }
function get_post_meta( $id, $key = '', $single = false ) {
    return $single ? $GLOBALS['stored'] : [ 'intro' => [ $GLOBALS['stored'] ], '_intro' => [ 'field_intro' ] ];
}
function acf_get_field( $key ) { return [ 'key' => $key ]; }
class Nova_Bridge_Suite_Content_Transport {
    public static function field_catalog() { return [ 'acf' => [ 'intro' => [ 'key' => 'field_intro' ] ] ]; }
}
class Nova_WordPress_Meta_Permission {
    public static function can_edit() { return true; }
}
class Adapter_Metadata_Fixture {
    public static $restored = false;
    public function __wakeup() { self::$restored = true; }
}
function verify_meta( $ok, $message ) {
    if ( ! $ok ) { throw new RuntimeException( $message ); }
    ++$GLOBALS['checks'];
}

$checks = 0;
$elementor = new Elementor_Service();
$tree = [ 'root' => [ 'id' => 1, 'children' => [] ] ];
$json = wp_json_encode( $tree );
foreach ( [ $tree, $json, wp_slash( $json ), serialize( $tree ), '  ' . serialize( $tree ) . '  ' ] as $stored ) {
    verify_meta( $elementor->get_document_data_from_meta( 1 ) === $tree, 'Elementor preserves native, JSON and serialized data.' );
    verify_meta( Breakdance::decode_breakdance_tree( $stored )['root'] === $tree['root'], 'Breakdance accepts its existing formats.' );
}
verify_meta( Breakdance::decode_breakdance_tree( serialize( $json ) )['root'] === $tree['root'], 'Serialized JSON remains readable.' );
foreach ( [ serialize( $json ), serialize( wp_slash( $json ) ) ] as $stored ) {
    verify_meta( $tree === $elementor->get_document_data_from_meta( 1 ) && 'meta:serialized' === $elementor->get_last_document_source(), 'Elementor recovers JSON inside one serialized string.' );
}
foreach ( [ $tree, $json, serialize( $tree ) ] as $stored ) {
    verify_meta( Breakdance::normalize_breakdance_meta_value( $stored ) === wp_slash( $json ), 'Breakdance keeps its write format.' );
}
$wrapped = serialize( '{"root":{"settings":{},"children":[]}}' );
verify_meta( wp_slash( $wrapped ) === Breakdance::normalize_breakdance_meta_value( $wrapped ), 'Breakdance retains serialized JSON and empty objects on write.' );
foreach ( [ $tree, $json, '  plain text  ', serialize( $tree ), serialize( $json ), 'N;', 'b:0;', 'b:1;', 'i:0;', 'd:1.75;' ] as $stored ) {
    $captured = Gutenberg_ACF::capture_meta( 1 );
    verify_meta( $captured === [ 'intro' => maybe_unserialize( $stored ), '_intro' => 'field_intro' ], 'ACF retains the original WordPress value and field key.' );
}
// A builder may reuse an identical settings array in a second widget. Capture
// both values while allowing a subsequent edit to affect only the targeted row.
$title = 'Shared label';
$settings = [ 'title' => &$title, 'columns' => 0, 'enabled' => false, 'link' => [ 'url' => '', 'custom' => null ] ];
$widgets = [
    [ 'id' => 'heading1', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => &$settings, 'elements' => [] ],
    [ 'id' => 'heading2', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => &$settings, 'elements' => [] ],
];
foreach ( [ $widgets, [ 'content' => $widgets ], serialize( [ 'data' => [ 'elements' => $widgets ] ] ) ] as $stored ) {
    verify_meta( $widgets === $elementor->get_elementor_document_data( 1 ), 'Elementor preserves ordered widgets in standard nested documents.' );
}
$linked = [ 'root' => [ 'children' => $widgets, 'caption' => &$title ] ];
foreach ( [ $linked, serialize( $linked ) ] as $stored ) {
    $document = $elementor->get_document_data_from_meta( 1 );
    $layout = Breakdance::decode_breakdance_tree( $stored );
    $acf = Gutenberg_ACF::capture_meta( 1 );
    verify_meta( $document === $linked && $layout['root'] === $linked['root'] && $acf['intro'] === $linked, 'Shared plain values retain nested keys, false, zero, empty strings and null.' );
    verify_meta( Breakdance::normalize_breakdance_meta_value( $stored ) === wp_slash( wp_json_encode( $linked ) ), 'Shared settings remain JSON-compatible.' );
    foreach ( [ $document, $layout['decoded'], $acf['intro'] ] as $copy ) {
        $copy['root']['children'][0]['settings']['title'] = 'One edit';
        verify_meta( 'Shared label' === $copy['root']['children'][1]['settings']['title'] && 'Shared label' === $copy['root']['caption'] && 'Shared label' === $title, 'References must be detached from sibling rows and original metadata.' );
    }
}
$inner = $tree + [ '_nextNodeId' => 8, 'status' => 'exported' ];
$envelope = [ 'tree_json_string' => wp_json_encode( $inner ), 'vendor' => [ 'flags' => [ true, false ], 'layout' => 'wide' ] ];
foreach ( [ $envelope, serialize( $envelope ), wp_json_encode( $envelope ), wp_slash( wp_json_encode( $envelope ) ) ] as $stored ) {
    $wrapper = Breakdance::decode_breakdance_tree( $stored );
    $root = $tree['root'] + [ 'data' => [ 'type' => 'root', 'properties' => [ 'title' => 'An edited title' ] ] ];
    $roundtrip = Breakdance::decode_breakdance_tree( Breakdance::encode_breakdance_tree( $wrapper, $root ) );
    verify_meta( $roundtrip['decoded']['vendor'] === $envelope['vendor'] && $roundtrip['inner'] === [ 'root' => $root ] + $inner, 'A nested Breakdance edit retains wrapper and inner settings.' );
}
$recursive = [];
$recursive['root'] = &$recursive;
$object = [ 'root' => [ 'children' => [ new Adapter_Metadata_Fixture() ] ] ];
foreach ( [ new Adapter_Metadata_Fixture(), serialize( new Adapter_Metadata_Fixture() ), $object, serialize( $object ), $recursive, serialize( $recursive ), 's:20:"truncated";', 'a:2:{i:0;s:4:"only";}' ] as $stored ) {
    verify_meta( $elementor->get_document_data_from_meta( 1 ) instanceof WP_Error, 'Elementor rejects unsupported values.' );
    verify_meta( null === Breakdance::decode_breakdance_tree( $stored ), 'Breakdance rejects unsupported trees.' );
    verify_meta( '' === Breakdance::normalize_breakdance_meta_value( $stored ), 'Breakdance skips unsupported writes.' );
    try {
        Gutenberg_ACF::capture_meta( 1 );
        throw new RuntimeException( 'ACF must reject unsupported input before returning partial metadata.' );
    } catch ( UnexpectedValueException $error ) {
        verify_meta( ! Adapter_Metadata_Fixture::$restored, 'No adapter may restore object classes.' );
    }
}
echo "$checks adapter metadata checks passed\n";

<?php
/** Background Elementor deliveries must use the theme's own document controls. */
namespace Elementor\Core\DocumentTypes {
    class PageBase {
        private $id;
        public $controls = [];
        public function __construct( $id ) { $this->id = $id; }
        public function get_id() { return $this->id; }
        public function get_controls() { do_action( 'elementor/documents/register_controls', $this ); return $this->controls; }
        public function get_settings() { return [ 'ast-site-content-layout' => $GLOBALS['width'] ]; }
    }
}
namespace Elementor {
    class Base_Data_Control {}
    class Plugin {
        public static function instance() { return $GLOBALS['elementor']; }
        public function get( $id, $cached ) { return new Core\DocumentTypes\PageBase( $id ); }
        public function get_control( $type ) { return 'choose' === $type ? new Base_Data_Control() : null; }
        public function delete_stack( $document ) { $document->controls = []; }
    }
}
namespace {
use NOVA_Mapping_Elementor\Document_Presentation as Presentation;
use Elementor\Core\DocumentTypes\PageBase;
define( 'ABSPATH', __DIR__ );
require dirname( __DIR__ ) . '/adapters/elementor/class-document-presentation.php';
class WP_Error { public function __construct( $code, $message ) {} }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function wp_json_encode( $value ) { return json_encode( $value ); }
function check( $condition, $why ) { if ( ! $condition ) { throw new RuntimeException( $why ); } }
function get_post( $id ) { return (object) [ 'ID' => $id, 'post_type' => $GLOBALS['type'] ]; }
function current_user_can( $cap, $id ) { return 45 === $id; }
function get_template() { return $GLOBALS['theme']; }
function apply_filters( $tag, $value, ...$args ) {
    if ( 'astra_disable_elementor_editor_meta_settings' === $tag ) { return $GLOBALS['disabled']; }
    foreach ( $GLOBALS['actions'][$tag] ?? [] as $callbacks ) { foreach ( $callbacks as $callback ) { $value = $callback( $value, ...$args ); } }
    return $value;
}
function add_filter( $tag, $callback, $priority, $arguments ) { add_action( $tag, $callback, $priority ); }
function remove_filter( $tag, $callback, $priority ) { remove_action( $tag, $callback, $priority ); }
function add_action( $tag, $callback, $priority = 10 ) { $GLOBALS['actions'][$tag][$priority][] = $callback; }
function remove_action( $tag, $callback, $priority = 10 ) {
    $i = array_search( $callback, $GLOBALS['actions'][$tag][$priority], true );
    if ( false !== $i ) { unset( $GLOBALS['actions'][$tag][$priority][$i] ); }
}
function has_action( $tag, $callback = null ) {
    foreach ( $GLOBALS['actions'][$tag] ?? [] as $priority => $callbacks ) {
        if ( $callbacks && ( ! $callback || in_array( $callback, $callbacks, true ) ) ) { return $priority; }
    }
    return false;
}
function do_action( $tag, $document ) {
    foreach ( $GLOBALS['actions'][$tag] ?? [] as $callbacks ) { foreach ( $callbacks as $callback ) { $callback( $document ); } }
}
class Astra_Elementor_Editor_Settings {
    public static function get_instance() { return $GLOBALS['astra']; }
    public static function get_excluded_post_types() { return [ 'astra-advanced-hook' ]; }
    public function register_document_controls( $document ) {
        check( $GLOBALS['post']->ID === $document->get_id(), 'Astra needs the correct post for its defaults.' );
        $document->controls['ast-site-content-layout'] = [ 'type' => 'choose' ];
    }
    public function sync_save_settings( $document ) {
        $GLOBALS['saved'][] = $document->get_id();
        foreach ( [ 'delete_post_metadata', 'update_post_metadata' ] as $tag ) {
            $GLOBALS['title_checks'][] = apply_filters( $tag, null, $document->get_id(), 'site-post-title' );
            check( null === apply_filters( $tag, null, 12, 'site-post-title' ) && null === apply_filters( $tag, null, 45, 'site-sidebar-layout' ), 'Other posts and settings keep native behavior.' );
        }
    }
}
$astra = new Astra_Elementor_Editor_Settings();
$elementor = (object) [ 'documents' => new Elementor\Plugin(), 'controls_manager' => new Elementor\Plugin() ];
$register = 'elementor/documents/register_controls';
$save = 'elementor/document/after_save';
$theme = 'astra'; $type = 'page'; $disabled = false; $saved = []; $post = get_post( 12 );
$settings = [ 'ast-site-content-layout' => 'full-width-container' ]; $width = 'full-width-container';
check( true === Presentation::verify( 45, $settings ), 'A background delivery reads the native layout.' );
$width = 'normal-width-container';
check( is_wp_error( Presentation::verify( 45, $settings ) ), 'A mismatched native layout still fails verification.' );
check( is_wp_error( Presentation::assert_supported( 45, $settings + [ 'unrelated' => '' ] ) ), 'Unknown controls still block saving.' );
check( is_wp_error( Presentation::assert_supported( 12, $settings ) ), 'The permission check is still required.' );
$target = new PageBase( 45 ); $other = new PageBase( 12 );
$throw = static function () use ( $target, $other, $save ) {
    check( $target->get_controls() && ! $other->get_controls(), 'Only the current document receives controls.' );
    do_action( $save, $other ); do_action( $save, $target );
    throw new RuntimeException( 'Save failed' );
};
check( is_wp_error( Presentation::with_post( 45, $throw, $settings, true ) ) && [ 45 ] === $saved, 'Only the target is synchronized.' );
check( [ false, false ] === $title_checks && ! has_action( 'delete_post_metadata' ) && ! has_action( 'update_post_metadata' ), 'An unmapped title is protected only inside the theme callback.' );
Presentation::with_post( 45, static function () use ( $save, $target ) { do_action( $save, $target ); }, $settings + [ 'hide_title' => 'yes' ], true );
check( [ false, false, null, null ] === $title_checks, 'A saved title switch uses native Astra synchronization.' );
check( ! $target->controls && ! has_action( $register ) && ! has_action( $save ) && 12 === $post->ID, 'Exceptions release hooks, stack and post context.' );
foreach ( [ [ 'other', 'page', false ], [ 'astra', 'astra-advanced-hook', false ], [ 'astra', 'page', true ] ] as [ $theme, $type, $disabled ] ) {
    check( is_wp_error( Presentation::assert_supported( 45, $settings ) ), 'Respect active theme, post type exclusions and opt-outs.' );
}
$disabled = false;
check( ! Presentation::with_post( 45, static fn() => has_action( $register ), [] ), 'Other layouts do not gain controls.' );
add_action( $register, [ $astra, 'register_document_controls' ], 20 );
add_action( $save, [ $astra, 'sync_save_settings' ] );
Presentation::with_post( 45, static function () use ( $save, $target ) { do_action( $save, $target ); }, $settings, true );
check( [ 45, 45, 45 ] === $saved && has_action( $register ) && has_action( $save ), 'Existing editor hooks run once and remain installed.' );
echo "PASS Astra background document controls, readback and callback isolation.\n";
}

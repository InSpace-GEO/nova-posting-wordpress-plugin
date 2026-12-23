<?php
/** Background deliveries must see Elementor's selector-only document controls, such as hide_title. */
namespace Elementor\Core\Frontend {
    class Performance {
        private static $use_style_controls = false;
        public static function set_use_style_controls( bool $is_use ): void { static::$use_style_controls = $is_use; }
        public static function is_use_style_controls(): bool { return static::$use_style_controls; }
    }
}
namespace Elementor\Core\DocumentTypes {
    class PageBase {
        private $id;
        public function __construct( $id ) { $this->id = $id; }
        public function get_id() { return $this->id; }
        /** Mirrors Elementor 4.x outside admin, editor and REST: selector controls sit in style_controls. */
        public function get_controls() {
            $controls = [ 'post_status' => [ 'type' => 'select' ] ];
            if ( \Elementor\Core\Frontend\Performance::is_use_style_controls() ) { $controls += [ 'hide_title' => [ 'type' => 'switcher' ] ]; }
            return $controls;
        }
        public function get_settings() { return [ 'hide_title' => 'yes' ]; }
    }
}
namespace Elementor {
    class Base_Data_Control {}
    class Plugin {
        public static function instance() { return $GLOBALS['elementor']; }
        public function get( $id, $cached ) { return new Core\DocumentTypes\PageBase( $id ); }
        public function get_control( $type ) { return in_array( $type, [ 'switcher', 'select' ], true ) ? new Base_Data_Control() : null; }
        public function delete_stack( $document ) {}
    }
}
namespace {
use NOVA_Mapping_Elementor\Document_Presentation as Presentation;
use Elementor\Core\Frontend\Performance;
define( 'ABSPATH', __DIR__ );
require dirname( __DIR__ ) . '/adapters/elementor/class-document-presentation.php';
class WP_Error { public function __construct( public $code, public $message ) {} }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function wp_json_encode( $value ) { return json_encode( $value ); }
function check( $condition, $why ) { if ( ! $condition ) { throw new RuntimeException( $why ); } }
function get_post( $id ) { return (object) [ 'ID' => $id, 'post_type' => 'page' ]; }
function current_user_can( $cap, $id ) { return true; }
$elementor = (object) [ 'documents' => new Elementor\Plugin(), 'controls_manager' => new Elementor\Plugin() ];

check( true === Presentation::assert_supported( 45, [ 'hide_title' => 'yes' ] ), 'A saved hide_title stays supported in a background delivery.' );
check( false === Performance::is_use_style_controls(), 'The style-control switch is restored after the check.' );
Performance::set_use_style_controls( true );
check( true === Presentation::assert_supported( 45, [ 'hide_title' => '' ] ) && true === Performance::is_use_style_controls(), 'An enabled switch is left enabled.' );
Performance::set_use_style_controls( false );
check( is_wp_error( Presentation::assert_supported( 45, [ 'unrelated' => 'yes' ] ) ), 'Unknown controls still block saving.' );
check( false === Performance::is_use_style_controls(), 'The switch is restored after a failed check.' );
echo "PASS Elementor style document controls in background deliveries.\n";
}

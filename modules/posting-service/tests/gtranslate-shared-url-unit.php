<?php
/** A GTranslate translation may arrive with its original's own URL (one NOVA URL per page). */
define( 'ABSPATH', __DIR__ );
define( 'GTRANSLATE_VERSION', '5.0.2' );
class GTranslate { public static $lang_array = [ 'en' => 'English', 'nl' => 'Dutch', 'de' => 'German' ]; }
class WP_Error {
    public function __construct( public $code = '', public $message = '', public $data = [] ) {}
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function get_option( $key, $default = false ) {
    if ( 'GTranslate' === $key ) { return [ 'default_language' => 'en', 'pro_version' => 1, 'widget_look' => 'float', 'fincl_langs' => [ 'en', 'nl', 'de' ] ]; }
    return in_array( $key, [ 'home', 'siteurl' ], true ) ? 'https://example.test' : $default;
}
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function has_filter( $hook ) { return false; }
function apply_filters( $hook, $value ) { return $value; }
function trailingslashit( $value ) { return rtrim( $value, '/' ) . '/'; }
function untrailingslashit( $value ) { return rtrim( $value, '/' ); }
function home_url( $path = '' ) { return 'https://example.test' . $path; }
function is_multisite() { return false; }
function current_user_can( ...$args ) { return true; }
function get_post( $id ) { return 7 === $id ? (object) [ 'ID' => 7, 'post_type' => 'post', 'post_status' => 'publish', 'post_password' => '' ] : null; }
function get_post_status( $id ) { return 7 === $id ? 'publish' : false; }
function get_permalink( $id ) { return 7 === $id ? 'https://example.test/horloge-maat-bepalen/' : false; }

final class Nova_Bridge_Suite_Translation_Source {
    public static function post_id( ...$args ) { return 7; }
}
final class Nova_Bridge_Suite_Mapped_Content_Target {
    public static function normalize_url( $url ) {
        $parts = parse_url( (string) $url );
        if ( ! is_array( $parts ) || ( $parts['scheme'] ?? '' ) !== 'https' || empty( $parts['host'] ) ) { return new WP_Error( 'nova_mapped_target_url', 'Supply a complete native HTTPS URL.' ); }
        $origin = 'https://' . strtolower( $parts['host'] );
        $path = rtrim( $parts['path'] ?? '/', '/' ); if ( '' === $path ) { $path = '/'; }
        return [ 'origin' => $origin, 'path' => $path, 'identity' => $origin . $path ];
    }
}
require dirname( __DIR__ ) . '/includes/class-nova-bridge-suite-translation-writer.php';

$checks = 0;
function check( bool $ok, string $label ) { global $checks; if ( ! $ok ) { throw new RuntimeException( $label ); } $checks++; }
$configuration = [ 'local' => [ 'routing' => [ 'post_type' => 'post' ] ] ];
$policy = static fn( string $url, string $language = 'nl-NL' ) => Nova_Bridge_Suite_Translation_Writer::policy( [ 'url' => $url, 'language' => $language ], $configuration );
$code = static fn( $result ) => is_wp_error( $result ) ? $result->get_error_code() : 'ok';

// The Dutch translation carries the English original's own URL and lands on GTranslate's /nl/ URL.
$shared = $policy( '/horloge-maat-bepalen/' );
check( ! is_wp_error( $shared ), 'A translation with the original\'s shared URL is accepted: ' . $code( $shared ) );
$target = ( new ReflectionMethod( Nova_Bridge_Suite_Translation_Writer::class, 'target' ) )->invoke( null, [ 'url' => '/horloge-maat-bepalen/', 'language' => 'nl-NL' ], $configuration );
check( 'https://example.test/nl/horloge-maat-bepalen' === ( $target['url'] ?? null ) && 7 === ( $target['post_id'] ?? null ), 'The shared URL resolves to the GTranslate URL of the original: ' . json_encode( $target ) );
check( ! is_wp_error( $policy( 'https://example.test/horloge-maat-bepalen/' ) ), 'An absolute shared URL is accepted too.' );
// The localized URL itself still works as before.
check( ! is_wp_error( $policy( '/nl/horloge-maat-bepalen/' ) ), 'The GTranslate URL itself is still accepted.' );
// Anything else at the root is still refused.
check( 'nova_translation_url' === $code( $policy( '/another-page/' ) ), 'A root URL that is not the original stays refused.' );
check( 'nova_translation_url' === $code( $policy( '/de/horloge-maat-bepalen/' ) ), 'Another language\'s URL stays refused.' );
check( 'nova_translation_url' === $code( $policy( 'https://other.test/horloge-maat-bepalen/' ) ), 'Another host stays refused.' );
check( 'nova_translation_url' === $code( $policy( '/nl/another-page/' ) ), 'A localized URL of another page stays refused.' );

// The worker's early language check defers a shared URL to the writer and keeps other answers.
check( true === Nova_WordPress_GTranslate::check_delivery( [ 'language' => 'nl-NL', 'url' => '/horloge-maat-bepalen/' ], 'received', '' ), 'The early check defers the shared URL to the writer.' );
check( true === Nova_WordPress_GTranslate::check_delivery( [ 'language' => 'nl-NL', 'url' => '/horloge-maat-bepalen/' ], 'planned', 'dictionary_translation' ), 'A retained translation writer is deferred too.' );
check( 'nova_gtranslate_secondary_delivery' === $code( Nova_WordPress_GTranslate::check_delivery( [ 'language' => 'nl-NL', 'url' => '/horloge-maat-bepalen/' ], 'planned', 'stored_layout_v3' ) ), 'A retained native writer is still refused a translated delivery.' );

echo "GTranslate shared-URL translations: $checks checks passed.\n";

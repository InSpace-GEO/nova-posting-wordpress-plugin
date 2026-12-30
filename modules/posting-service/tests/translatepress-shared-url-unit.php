<?php
/** A TranslatePress translation may arrive with its original's own URL (one NOVA URL per page). */
define( 'ABSPATH', __DIR__ );
class WP_Error {
    public function __construct( public $code = '', public $message = '', public $data = [] ) {}
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
}
class WP_Term {}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function get_option( $key, $default = false ) { return in_array( $key, [ 'home', 'siteurl' ], true ) ? 'https://example.test' : $default; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function has_filter( $hook ) { return false; }
function apply_filters( $hook, $value ) { return $value; }
function trailingslashit( $value ) { return rtrim( $value, '/' ) . '/'; }
function home_url( $path = '' ) { return 'https://example.test' . $path; }
function is_multisite() { return false; }
function current_user_can( ...$args ) { return true; }
function wp_cache_delete( ...$args ) {}
function get_post( $id ) { return 7 === $id ? (object) [ 'ID' => 7, 'post_type' => 'post', 'post_status' => 'publish', 'post_password' => '' ] : null; }
function get_post_status( $id ) { return 7 === $id ? 'publish' : false; }
function get_permalink( $id ) { return 7 === $id ? 'https://example.test/blog/cleanroom-validatie-stappenplan/' : false; }

// TranslatePress: Dutch original at the root, English and German under their slugs.
final class TRP_Translate_Press {
    public static function get_trp_instance() { return new self(); }
    public function get_component( $name ) {
        return 'settings' === $name ? new class {
            public function get_settings() { return [ 'default-language' => 'nl_NL', 'publish-languages' => [ 'nl_NL', 'en_GB', 'de_DE' ],
                'url-slugs' => [ 'nl_NL' => 'nl', 'en_GB' => 'en', 'de_DE' => 'de' ] ]; }
        } : new class {
            public function get_url_for_language( $locale, $url, $unused ) {
                $slug = [ 'nl_NL' => '', 'en_GB' => 'en/', 'de_DE' => 'de/' ][$locale];
                return str_replace( 'https://example.test/', 'https://example.test/' . $slug, $url );
            }
        };
    }
}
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
$target = static fn( string $url, string $language = 'en-GB' ) => ( new ReflectionMethod( Nova_Bridge_Suite_Translation_Writer::class, 'target' ) )
    ->invoke( null, [ 'url' => $url, 'language' => $language ], $configuration );
$code = static fn( $result ) => is_wp_error( $result ) ? $result->get_error_code() : 'ok';

// English sent with the Dutch original's absolute URL lands on TranslatePress's English URL.
$shared = $target( 'https://example.test/blog/cleanroom-validatie-stappenplan/' );
check( 'https://example.test/en/blog/cleanroom-validatie-stappenplan' === ( $shared['url'] ?? null ), 'The shared URL resolves to the TranslatePress URL: ' . json_encode( $shared ) );
check( 'ok' === $code( $target( '/blog/cleanroom-validatie-stappenplan/' ) ), 'A relative shared URL is accepted too.' );
check( 'ok' === $code( $target( '/en/blog/cleanroom-validatie-stappenplan/' ) ), 'The localized URL itself is still accepted.' );
// A wrong URL from NOVA stays refused.
check( 'nova_translation_url' === $code( $target( '/de/blog/atmp-reinraum-eisen-zonierung/' ) ), 'Another language\'s URL stays refused.' );
check( 'nova_translation_url' === $code( $target( '/blog/another-article/' ) ), 'A root URL that is not the original stays refused.' );
check( 'https://example.test/de/blog/cleanroom-validatie-stappenplan' === ( $target( '/blog/cleanroom-validatie-stappenplan/', 'de-DE' )['url'] ?? null ), 'German lands on the German URL.' );
check( Nova_Bridge_Suite_Translation_Writer::follows_shared_url( Nova_Bridge_Suite_Translation_Writer::provider( 'en-GB' ) ), 'TranslatePress follows the shared URL.' );
check( ! Nova_Bridge_Suite_Translation_Writer::follows_shared_url( [ 'provider' => 'weglot' ] ) && ! Nova_Bridge_Suite_Translation_Writer::follows_shared_url( null ), 'Weglot and sites without a provider do not.' );

echo "TranslatePress shared-URL translations: $checks checks passed.\n";

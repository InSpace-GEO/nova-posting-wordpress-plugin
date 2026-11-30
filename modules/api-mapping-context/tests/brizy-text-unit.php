<?php
/** The editor and compiled section may have different attributes around identical editorial text. */
$core = getenv( 'NOVA_WP_CORE_FIXTURE' );
if ( ! is_file( $core . '/html-api/class-wp-html-tag-processor.php' ) ) { echo "SKIP: provide a WordPress HTML API fixture.\n"; exit; }
define( 'ABSPATH', __DIR__ . '/' );
require_once $core . '/class-wp-token-map.php';
require_once $core . '/compat-utf8.php';
require_once $core . '/utf8.php';
require_once $core . '/html-api/html5-named-character-references.php';
function _wp_can_use_pcre_u() { return true; }
function esc_html( $value ) { return htmlspecialchars( $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ); }
spl_autoload_register( static function ( $class ) use ( $core ) {
    if ( str_starts_with( $class, 'WP_HTML_' ) ) { require_once $core . '/html-api/class-' . strtolower( str_replace( '_', '-', $class ) ) . '.php'; }
} );
require_once dirname( __DIR__ ) . '/adapters/brizy-text.php';
$before = '<div data-brz-custom-id="left"><p class="one">Before &amp; after</p><p><a href="/keep">Keep link</a></p></div>';
$neighbor = '<div data-brz-custom-id="right"><p>Before &amp; after</p></div>';
$slots = Nova_Mapping_Brizy_Text::slots( $before . $neighbor, 'left' );
if ( [ 'Before & after', 'Keep link' ] !== array_column( $slots, 'text' ) ) { throw new RuntimeException( 'Wrong visible text slots.' ); }
$after = Nova_Mapping_Brizy_Text::replace( $before . $neighbor, $slots, [ 'Café & tea', 'Read more' ] );
$expected = str_replace( [ 'Before &amp; after', 'Keep link' ], [ 'Café &amp; tea', 'Read more' ], $before ) . $neighbor;
if ( $after !== $expected ) { throw new RuntimeException( 'A sibling, link, style, or entity changed unexpectedly.' ); }
foreach ( [ $before . $before, '<div data-brz-custom-id="left"><p>Unbalanced</div>', $neighbor ] as $invalid ) {
    if ( Nova_Mapping_Brizy_Text::slots( $invalid, 'left' ) ) { throw new RuntimeException( 'Ambiguous or missing control accepted.' ); }
}
echo "PASS Brizy scoped text extraction and markup-preserving writes.\n";
$wrapper = '<div class="brz-wrapper">';
foreach ( [
    [ $wrapper . $before . '</div>' . $neighbor, $neighbor ],
    [ $wrapper . $before . $neighbor . '</div>', $wrapper . $neighbor . '</div>' ],
    [ $before . $before, null ],
] as [ $html, $expected ] ) {
    if ( Nova_Mapping_Brizy_Text::without_widget( $html, 'left' ) !== $expected ) { throw new RuntimeException( 'FAQ removal changed surrounding content or accepted an ambiguous widget.' ); }
}

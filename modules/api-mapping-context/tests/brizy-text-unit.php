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
$intro = '<p class="intro">Our <strong>full</strong> <span>introduction.</span></p>';
$slots = Nova_Mapping_Brizy_Text::slots( $intro );
$groups = Nova_Mapping_Brizy_Text::paragraphs( $intro, $slots );
if ( [ 'Our full introduction.' ] !== array_column( $groups, 'text' ) || '<p class="intro">Replacement &amp; text</p>' !== Nova_Mapping_Brizy_Text::replace( $intro, $groups, [ 'Replacement & text' ] ) ) {
    throw new RuntimeException( 'Fresh capture must replace one complete styled paragraph.' );
}
if ( '<p class="intro">Our <strong>old</strong> <span>introduction.</span></p>' !== Nova_Mapping_Brizy_Text::replace( $intro, $slots, [ 1 => 'old' ] ) ) {
    throw new RuntimeException( 'A saved fragment binding lost its original pointer.' );
}
require_once dirname( __DIR__ ) . '/adapters/brizy-image.php';
$mixed = '<p>Part <a href="/detail/">two</a> and three.</p><ul><li><b>One:</b> first</li><li><b>Two:</b> second</li></ul>';
$compiled = '<div data-brz-custom-id="mixed">' . $mixed . '</div>';
$grouped = Nova_Mapping_Brizy_Text::compiled_groups( $compiled, 'mixed', true );
if ( array_column( $grouped, 'text' ) !== [ 'Part two and three.', 'One: first', 'Two: second' ] || empty( $grouped[0]['body'] ) ||
    Nova_Mapping_Brizy_Text::replace( $compiled, $grouped, [], [ 1 => true ] ) !== str_replace( '<li><b>One:</b> first</li>', '', $compiled ) ||
    Nova_Mapping_Brizy_Text::replace( $compiled, $grouped, [ '<p>Mapped</p>' ], [], [ true ], [ 1 => true ] ) !== '<div data-brz-custom-id="mixed"><p>Mapped</p></div>' ) {
    throw new RuntimeException( 'Paragraph, list and list-item operations must respect their own element boundaries.' );
}
$source = '<p class="lead">Sample body</p><ul><li>Keep this list</li></ul>';
$body_slots = Nova_Mapping_Brizy_Text::body_slots( $source, Nova_Mapping_Brizy_Text::slots( $source ), false );
$parts = [ '<h2>Heading</h2>', '<p><a href="/detail/">Link</a></p>', '<ol><li>First</li></ol>', '<table><tbody><tr><td>Cell</td></tr></tbody></table>' ];
$body = implode( '', $parts );
if ( empty( $body_slots[0]['body'] ) || isset( $body_slots[1]['body'] ) || Nova_Mapping_Brizy_Text::elements( $body ) !== $parts ||
    Nova_Mapping_Brizy_Text::replace( $source, $body_slots, [ $body ], [], [ true ] ) !== $body . '<ul><li>Keep this list</li></ul>' ) {
    throw new RuntimeException( 'A body binding must preserve complete semantic elements and adjacent reference markup.' );
}
if ( Nova_Mapping_Brizy_Text::replace( $source, $body_slots, [ '<em>Intro</em>' ], [], [ true ] ) !== '<p class="lead"><em>Intro</em></p><ul><li>Keep this list</li></ul>' ) {
    throw new RuntimeException( 'An inline delivery must retain the native paragraph.' );
}
$uid = 'wp-' . str_repeat( 'a', 32 ) . '.jpg';
$source = 'url("https://example.test/?brizy_media=' . $uid . '&brizy_crop=2x")';
$rule = ' > .brz-bg > .brz-bg-image{background-image:' . $source . ';}';
$css = '.brz .brz-css-owner' . $rule . '.brz .brz-css-neighbor' . $rule;
$block = [ 'assets' => [ 'freeStyles' => [ 'generic' => [ [ 'content' => [ 'content' => $css ] ] ] ] ] ];
if ( ! Nova_Mapping_Brizy_Image::background( $block, [ 'uid' => $uid, 'class' => 'brz-css-owner' ], '' )
    || $block['assets']['freeStyles']['generic'][0]['content']['content'] !== '.brz .brz-css-owner > .brz-bg > .brz-bg-image{background-image:none;}.brz .brz-css-neighbor' . $rule ) {
    throw new RuntimeException( 'Omitting a background must preserve neighboring responsive rules using the same image.' );
}

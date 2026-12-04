<?php
/** Manifest validation and render-only probes without a WordPress database. */
define( 'ABSPATH', __DIR__ );
$directory = sys_get_temp_dir() . '/nova-halo-' . bin2hex( random_bytes( 8 ) );
function get_stylesheet_directory() { return $GLOBALS['directory']; }
function trailingslashit( $value ) { return rtrim( $value, '/' ) . '/'; }
function home_url( $path ) { return 'https://example.test' . $path; }
class WP_Error { public function __construct( ...$args ) {} }
require dirname( __DIR__ ) . '/includes/class-nova-wordpress-halo-manifest.php';
function expect_manifest( bool $passed, string $reason ) { if ( ! $passed ) { throw new RuntimeException( $reason ); } }
function read_fixture( array $destinations ) {
    file_put_contents( get_stylesheet_directory() . '/halo/nova.json', json_encode( [ 'version' => 1, 'builder' => 'core', 'theme_prints_title' => true, 'destinations' => $destinations ] ) );
    return Nova_WordPress_Halo_Manifest::read();
}
mkdir( $directory . '/halo', 0700, true );
try {
    expect_manifest( [] === Nova_WordPress_Halo_Manifest::read(), 'Unconfigured themes keep the ordinary editor.' );
    $blog = [ 'nova_type' => 'informative', 'post_type' => 'post', 'template' => 'single.php', 'route' => '/blog/', 'example' => '/blog/example/', 'body' => [ 'rules' => 'Use chapters.' ], 'fields' => [ 'optional' => [ 'article_faq_questions' ] ] ];
    $knowledge = array_replace( $blog, [ 'route' => '/knowledge/', 'id' => 'knowledge' ] );
    expect_manifest( [ 'informative:/blog/', 'knowledge' ] === array_keys( read_fixture( [ $blog, $knowledge ] ) ), 'Multiple destinations have independent identities.' );
    foreach ( [
        [ $blog, $blog ], [ array_replace( $blog, [ 'example' => '//external.test/' ] ) ],
        [ array_replace( $blog, [ 'template' => '../other.php' ] ) ],
        [ array_replace( $blog, [ 'fields' => [ 'required' => [ 'x' ], 'optional' => [ 'x' ] ] ] ) ],
    ] as $invalid ) { expect_manifest( read_fixture( $invalid ) instanceof WP_Error, 'Malformed or conflicting declarations must fail.' ); }
    $faq = [ 'name' => 'article_faq_questions', 'type' => 'array', 'schema' => [ 'items' => [ 'properties' => [ 'question' => [ 'type' => 'string' ], 'answer' => [ 'type' => 'string' ] ] ] ] ];
    $sample = Nova_WordPress_Halo_Manifest::preview_sample( $faq, [], 'Unique question' );
    expect_manifest( 'Unique question' === $sample[0]['question'] && '' !== $sample[0]['answer'], 'An empty FAQ gets one renderable sample row.' );
    expect_manifest( null === Nova_WordPress_Halo_Manifest::preview_sample( [ 'name' => 'seo_title_text', 'type' => 'string' ], '', 'Marker' ), 'Metadata has no visible page locator.' );
} finally {
    if ( file_exists( $directory . '/halo/nova.json' ) ) { unlink( $directory . '/halo/nova.json' ); }
    rmdir( $directory . '/halo' ); rmdir( $directory );
}
echo "PASS HALO theme manifest contracts\n";

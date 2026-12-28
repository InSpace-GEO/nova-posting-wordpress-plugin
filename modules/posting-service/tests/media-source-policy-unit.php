<?php
/** The downloader and URL validator are local test doubles. */
use Nova_Bridge_Suite_Media_Importer as Importer;
require __DIR__ . '/stored-layout-media-writer-unit.php';
$start = $checks;
reset_media(); existing_page();
$media_validations = [];
$source = 'https://images.example.test/bucket/images/item.png?size=large';
Importer::resolve( 'legacy', 'http://legacy.example.test/item.png', 10 );
check( [ 'http://legacy.example.test/item.png' ] === $media_validations, 'An unconfigured site still delegates HTTP to WordPress.' );

$policy = [ 'cdn.example.test', 'images.example.test/bucket/images/' ];
$media_validations = [];
$media_policy = $policy;
foreach ( [
    'http://cdn.example.test/item.png', 'https://other.example.test/item.png',
    'https://sub.cdn.example.test/item.png', 'https://cdn.example.test.invalid/item.png',
    'https://reader@cdn.example.test/item.png', 'https://cdn.example.test:8443/item.png',
    'https://cdn.example.test\@other.example.test/item.png', "https://cdn.example.test/\nitem.png",
    'https://images.example.test/bucket2/images/item.png', 'https://images.example.test/bucket/images-2/item.png',
    'https://images.example.test/bucket/images/../other/item.png', 'https://images.example.test/bucket/images/./item.png',
    'https://images.example.test/bucket/images/%2e%2E/other/item.png', 'https://images.example.test/bucket/images/%252e%252e%252fitem.png',
    'https://images.example.test/bucket/images//item.png', 'https://images.example.test/bucket/images/a%2fb.png',
] as $index => $url ) {
    check( 0 === Importer::resolve( 'blocked-' . $index, $url, 10 ), 'Rejected media must be skipped.' );
}
foreach ( [ [], false, 'images.example.test', [ false ], [ '*.example.test' ], [ 'images.example.test/bucket' ] ] as $index => $media_policy ) {
    check( 0 === Importer::resolve( 'invalid-' . $index, $source, 10 ), 'An invalid or empty policy cannot enable imports.' );
}
check( ! $media_validations && ! $media_downloads, 'Rejected URLs must never reach DNS or download.' );
$media_policy = $policy;
check( 0 === Importer::resolve( 'invalid-0', $source, 10 ) && ! $media_validations, 'An earlier skip remains final after changing policy.' );
$cdn = 'https://CDN.example.test:443/item.png';
check( 0 === Importer::resolve( 'cdn', $cdn, 10 ) && [ $cdn ] === $media_validations, 'The host matches case-insensitively and WordPress can still reject it.' );
$crash_image = true;
try {
    Importer::resolve( 'allowed', $source, 10 );
    throw new RuntimeException( 'Expected an interrupted import.' );
} catch ( RuntimeException $error ) {
    check( 'Lost sideload response' === $error->getMessage(), 'Allowed bucket reached the upload fixture.' );
}
$media_policy = [];
check( 100 === Importer::resolve( 'allowed', $source, 10 ), 'Existing attachments survive a tighter policy during recovery.' );
check( 100 === Importer::resolve( 'allowed', $source, 10 ) && 1 === $media_downloads && [ $cdn, $source ] === $media_validations, 'Replay never downloads the retained attachment.' );
define( 'NOVA_MEDIA_ALLOWED_HOSTS', [ 'images.example.test/bucket/images/' ] );
$media_policy = [ 'cdn.example.test' ];
$media_validations = [];
check( 0 === Importer::resolve( 'locked', $cdn, 10 ) && ! $media_validations, 'Filters cannot expand a deployment policy.' );
Importer::resolve( 'locked-pass', $source, 10 );
check( [ $source ] === $media_validations, 'A deployment policy can approve just one directory.' );
echo 'Media source policy checks passed (' . ( $checks - $start ) . ").\n";

<?php
/** Optional image metadata has a closed shape and remains covered by the delivery ETag. */
require __DIR__ . '/delivery-unit.php';
$snapshot = nova_contract_fixture()['snapshot'];
$snapshot['primary_image'] = [ 'url_sha256' => str_repeat( 'a', 64 ), 'title' => 'Bike', 'alt' => 'Bike by a canal' ];
foreach ( [ true, false ] as $valid ) {
    if ( ! $valid ) { $snapshot['primary_image']['url_sha256'] = 'bad'; }
    $fixture = nova_contract_fixture( [ 'content' => $snapshot ] );
    $response = [ 'status' => 200, 'raw_body' => $fixture['raw'], 'etag' => $fixture['etag'], 'attempt_id' => $fixture['attempt_id'] ];
    $decoded = Nova_Bridge_Suite_Posting_Protocol::snapshot( $response, $fixture['job'] );
    delivery_check( $valid ? ( ! is_wp_error( $decoded ) && $decoded['primary_image'] === $snapshot['primary_image'] ) : is_wp_error( $decoded ), 'Image metadata validates its primary URL digest.' );
}

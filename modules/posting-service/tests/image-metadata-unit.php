<?php
/** Optional image hints are bound to an unchanged delivery. */
require __DIR__ . '/delivery-unit.php';
$f = nova_contract_fixture();
$response = [ 'status' => 200, 'raw_body' => $f['raw'], 'etag' => $f['etag'], 'attempt_id' => $f['attempt_id'] ];
$image = [ 'url_sha256' => str_repeat( 'a', 64 ), 'title' => 'Bike', 'alt' => 'Bike by a canal' ];
$hint = $image + [ 'delivery_sha256' => hash( 'sha256', $f['raw'] ) ];
$encode = static function ( $value ) { return base64_encode( json_encode( $value ) ); };
$decode = static function ( $header, $job ) use ( $response ) {
    return Nova_Bridge_Suite_Posting_Protocol::snapshot( $response + [ 'image_header' => $header ], $job );
};
$first = $decode( $encode( $hint ), $f['job'] );
delivery_check( $first['primary_image'] === $image, 'Valid hint accompanies the original bytes.' );
foreach ( [ null, '!', str_repeat( 'a', 6145 ), $encode( [ 'url_sha256' => 'bad' ] + $hint ), $encode( [ 'alt' => [] ] + $hint ), $encode( [ 'delivery_sha256' => 'other' ] + $hint ), $encode( $hint + [ 'unknown' => 'x' ] ) ] as $bad ) {
    $result = $decode( $bad, $f['job'] );
    delivery_check( is_array( $result ) && ! isset( $result['primary_image'] ), 'Invalid hints cannot break publishing.' );
}
$job = $f['job'];
$job['payload']['snapshot_raw'] = $f['raw'];
$job['payload']['content'] = $first;
delivery_check( $decode( null, $job )['primary_image'] === $image, 'Retries preserve the original hint.' );
unset( $job['payload']['content']['primary_image'] );
delivery_check( ! isset( $decode( $encode( $hint ), $job )['primary_image'] ), 'Retries preserve absence.' );

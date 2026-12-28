<?php
/** Frozen publication intent travels with the exact snapshot and controls native post status. */
require __DIR__ . '/stored-layout-generic-writer-unit.php';
require __DIR__ . '/contract-fixture.php';
use Nova_Bridge_Suite_Publication_Policy as Policy;
use Nova_Bridge_Suite_Stored_Layout_Writer as Writer;
$before_checks = $checks;
$wire = nova_contract_fixture();
foreach ( [ 'draft', 'publish' ] as $status ) {
    $snapshot = $wire['snapshot'];
    $snapshot['publication_status'] = $status;
    $raw = json_encode( $snapshot );
    $reply = [ 'status' => 200, 'raw_body' => $raw, 'etag' => '"' . hash( 'sha256', $raw ) . '"', 'attempt_id' => $wire['attempt_id'] ];
    $accepted = Nova_Bridge_Suite_Posting_Protocol::snapshot( $reply, $wire['job'] );
    check( ! is_wp_error( $accepted ) && $accepted === $snapshot, 'Frozen publication status must be accepted without changing the snapshot.' );
    $unified = $snapshot;
    unset( $unified['attempt_id'] );
    $unified['configuration'] = Nova_Bridge_Suite_Posting_Protocol::public_configuration( $snapshot['configuration'] );
    $unified['content'] = [ 'heading' => 'Fixture heading' ];
    check( true === Nova_Bridge_Suite_Posting_Protocol::validate( json_decode( json_encode( $unified ) ), 'Delivery' ), 'The unified delivery accepts publication intent.' );
}
foreach ( [ null, false, 'private', 'pending', '' ] as $status ) {
    $snapshot = $wire['snapshot']; $snapshot['publication_status'] = $status;
    check( is_wp_error( Nova_Bridge_Suite_Posting_Protocol::validate( json_decode( json_encode( $snapshot ) ), 'DeliverySnapshot' ) ), 'Unsupported publication status must be rejected.' );
}
check( true === Nova_Bridge_Suite_Posting_Protocol::validate( json_decode( $wire['raw'] ), 'DeliverySnapshot' ), 'Previously frozen snapshots without publication status still pass.' );

foreach ( [ 'draft', 'publish' ] as $requested ) {
    reset_native();
    [ $content, $configuration ] = fixture( 'core', 'page', '501', $requested === 'draft' ? 'publish' : 'draft' );
    $content['publication_status'] = $requested;
    $policy = ok( Writer::policy( $content, $configuration ) );
    check( $policy['routing']['publication'] === $requested, 'Frozen status overrides the mapping default for a new page.' );
    $plan = ok( Writer::plan( $content, $configuration, [ 'operation_id' => op( 801 ) ] ) );
    check( $plan['desired_status'] === $requested, 'The native plan uses the frozen status.' );
    $result = ok( Writer::apply( $plan, op( 801 ) ) );
    check( $result['cms_post_status'] === $requested, 'The saved page reaches the frozen status.' );
    $id = $result['post_id'];
    [ $update, $configuration ] = fixture( 'core', 'page', '502', 'publish' );
    $update['publication_status'] = 'draft';
    $policy = ok( Writer::policy( $update, $configuration ) );
    check( $requested === $policy['routing']['publication'], 'Draft delivery preserves the current publication state.' );
    $plan = ok( Writer::plan( $update, $configuration, [ 'operation_id' => op( 802 ) ] ) );
    $updated = ok( Writer::apply( $plan, op( 802 ) ) );
    check( $id === $updated['post_id'] && $requested === get_post_status( $id ) && '<p>Mapped 502</p>' === get_post( $id )->post_content && 1 === $inserts, 'Draft delivery updates the same page in place without changing visibility.' );
    [ $update, $configuration ] = fixture( 'core', 'page', '503', 'draft' );
    $update['publication_status'] = 'publish';
    $plan = ok( Writer::plan( $update, $configuration, [ 'operation_id' => op( 804 ) ] ) );
    $updated = ok( Writer::apply( $plan, op( 804 ) ) );
    check( $id === $updated['post_id'] && 'publish' === get_post_status( $id ) && '<p>Mapped 503</p>' === get_post( $id )->post_content, 'A subsequent publish delivery can update the same ' . $requested . ' page.' );
}
// A human may publish the target after the draft plan is prepared.
reset_native();
$result = ok( Writer::apply( planned( 'core', 'page', '501', 805, 'draft' ), op( 805 ) ) );
[ $update, $configuration ] = fixture( 'core', 'page', '502', 'publish' );
$update['publication_status'] = 'draft';
$plan = ok( Writer::plan( $update, $configuration, [ 'operation_id' => op( 806 ) ] ) );
$id = $result['post_id'];
wp_update_post( [ 'ID' => $id, 'post_status' => 'publish' ] );
$before = clone get_post( $id );
$before_meta = get_post_meta( $id );
check( is_wp_error( Writer::apply( $plan, op( 806 ) ) ), 'A stale draft update cannot run on a newly published page.' );
check( $before == get_post( $id ) && $before_meta === get_post_meta( $id ), 'The publication between planning and applying remains untouched.' );

reset_native();
[ $content, $configuration ] = fixture( 'core', 'page', '501', 'draft' );
$content['publication_status'] = 'publish'; $denied = [ 'publish_page' ];
check( is_wp_error( Writer::plan( $content, $configuration, [ 'operation_id' => op( 803 ) ] ) ), 'Missing publish permission must not silently downgrade the request.' );
check( $inserts === 0, 'A rejected publication request creates no page.' );
reset_native();
check( 'preserve' === Policy::publication( [], 'preserve', 'publish' ), 'An absent status preserves the existing mapping behavior.' );
check( 'draft' === Policy::publication( [], 'draft', 'publish' ), 'A status-less live update follows its saved draft mapping.' );
$result = ok( Writer::apply( planned( 'core', 'page', '501', 890, 'publish' ), op( 890 ) ) );
[ $legacy, $configuration ] = fixture( 'core', 'page', '502', 'draft' );
unset( $legacy['publication_status'] );
$plan = ok( Writer::plan( $legacy, $configuration, [ 'operation_id' => op( 891 ) ] ) );
$updated = ok( Writer::apply( $plan, op( 891 ) ) );
check( $updated['post_id'] === $result['post_id'] && 'draft' === get_post_status( $result['post_id'] ), 'Legacy draft mapping updates the existing item with its configured status.' );
foreach ( [ '', 'draft', 'publish', 'private', 'pending', 'future' ] as $existing ) {
    $expected = in_array( $existing, [ '', 'draft' ], true ) ? 'draft' : 'unsupported';
    check( ( 'publish' === $existing ? 'publish' : $expected ) === Policy::publication( [ 'publication_status' => 'draft' ], 'publish', $existing ), 'Only a published target may stay live on a draft request.' );
    foreach ( [ [], [ 'publication_status' => 'draft' ], [ 'publication_status' => 'publish' ] ] as $request ) {
        $request['url'] = '/lorem-ipsum-demo-service/';
        $demo_expected = 'publish' === $existing && isset( $request['publication_status'] ) ? 'publish' : $expected;
        check( $demo_expected === Policy::publication( $request, 'publish', $existing ), 'Status-bearing demo retries preserve an already published target.' );
    }
}
echo 'PASS ' . ( $checks - $before_checks ) . " publication-status assertions\n";

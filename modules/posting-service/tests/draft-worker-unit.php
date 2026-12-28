<?php
/** Only the current delivery and WordPress capabilities determine publication. */
require __DIR__ . '/delivery-unit.php';
require __DIR__ . '/worker-publication-fixture.php';
check_worker_publication( nova_contract_fixture()['connection'] );
function is_multisite() { return false; }
function get_post_type_object( $type ) { return (object) [ 'cap' => (object) [ 'publish_posts' => 'publish_pages' ] ]; }
define( 'NOVA_POSTING_ACTOR_USER_ID', 2 );
$GLOBALS['restricted_member'] = 2;
$connection = array_replace( nova_contract_fixture()['connection'], [ 'actor_user_id' => 2, 'author_user_id' => 2, 'dedicated_actor' => true ] );
[ $job, $store, $server, $worker ] = publication_worker_fixture( $connection, 'publish', 'draft' );
Contract_Test_Writer::$crash = true;
$old = $worker->process( $job );
delivery_check( 'applying' === $old['phase'], 'Interrupted operation has a retained publish plan.' );
Contract_Test_Writer::reset();
$GLOBALS['no_publish_actor'] = 2;
$blocked = $worker->process( delivery_resume( $old ) );
delivery_check( 'publishing_user_unavailable' === $blocked['last_error'] && ! Contract_Test_Writer::$recover && ! Contract_Test_Writer::$apply, 'A retained publish plan cannot resume after publishing permission is revoked.' );
foreach ( [ [ 'publish', 'draft' ], [ 'publish', 'publish' ], [ 'draft', 'publish' ] ] as [ $request, $status ] ) {
    [ $job, $store, $server, $worker ] = publication_worker_fixture( $connection, $request, $status );
    $result = $worker->process( $job );
    $event = json_decode( end( $server->posts ), true );
    delivery_check( 'complete' === $result['state'] && 'publication_failed' === $event['kind'] && 'publishing_user_unavailable' === $event['reason']
        && ! Contract_Test_Writer::$apply && ! Contract_Test_Writer::$finish, 'Report missing publication permission before mutation without substituting a draft or administrator.' );
}
[ $job, $store, $server, $worker ] = publication_worker_fixture( $connection, 'draft', 'draft' );
$complete = $worker->process( $job );
delivery_check( 'complete' === $complete['state'] && 'draft' === Contract_Test_Writer::$context['desired_status'] && 1 === Contract_Test_Writer::$apply, 'The same account can still update drafts.' );
foreach ( [ 'dictionary_translation', 'dictionary_term_translation', 'weglot_source', 'static_recipe_v1' ] as $writer ) {
    delivery_check( ! Nova_Bridge_Suite_Posting_Actor::can_deliver( 2, $writer, [ 'desired_status' => 'draft' ] ), 'Shared destinations need a publishing member.' );
    $unsafe = $complete;
    $unsafe['phase'] = 'applying';
    $unsafe['payload']['native_writer'] = $writer;
    $held = $worker->process( delivery_resume( $unsafe ) );
    delivery_check( 'local_draft_required' === $held['last_error'] && ! Contract_Test_Writer::$recover, 'Destinations without private draft status cannot be resumed.' );
}
echo "PASS draft worker restrictions\n";

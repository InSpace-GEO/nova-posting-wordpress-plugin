<?php
/** Exercise pinned identities through actual worker transitions with simulated storage and HTTP. */
require __DIR__ . '/backend-resend-worker-unit.php';
require __DIR__ . '/worker-publication-fixture.php';
function is_multisite() { return false; }
function get_post_type_object( $type ) { return (object) [ 'cap' => (object) [ 'publish_posts' => 'publish_pages' ] ]; }
$checks = 0;
[ $job, $store, $server, $worker ] = delivery_fixture();
Contract_Test_Writer::$crash = true;
$old = $worker->process( $job );
Contract_Test_Writer::$crash = false;
delivery_check( 'applying' === $old['phase'] && 1 === $old['payload']['context']['actor_user_id'], 'The interrupted administrator operation has a pinned actor.' );
if ( defined( 'NOVA_TEST_DASHBOARD_SELECTION' ) ) {
    $GLOBALS['worker_options'][Nova_Bridge_Suite_Posting_Actor::CONNECTION_OPTION] = [
        'actor_user_id' => 2, 'dedicated_actor' => true, 'dashboard_actor' => true,
    ];
} else {
    define( 'NOVA_POSTING_ACTOR_USER_ID', 2 );
}
$GLOBALS['restricted_member'] = 2;
$fixture = $server->fixture;
$fixture['connection']['actor_user_id'] = 2;
$fixture['connection']['author_user_id'] = 1;
$fixture['connection']['dedicated_actor'] = true;
$worker = delivery_worker( $fixture, $store );
$blocked = $worker->process( delivery_resume( $old ) );
delivery_check( 'blocked' === $blocked['state'] && 'dedicated_actor_mismatch' === $blocked['last_error'] && 0 === Contract_Test_Writer::$recover && $old['payload'] === $blocked['payload'], 'No recovery or reattribution of interrupted work from another account.' );

Contract_Test_Writer::reset();
$store = new Contract_Test_Store();
$server = new Contract_Test_Server( $fixture );
$worker = handover_worker( $fixture, $store, $server );
$GLOBALS['actor'] = 9;
Handover_Writer::$after_apply = static function () { $GLOBALS['applied_as'] = get_current_user_id(); };
$complete = $worker->process( $fixture['job'] );
delivery_check( 'complete' === $complete['state'] && 2 === $GLOBALS['applied_as'] && 1 === Contract_Test_Writer::$context['author_user_id'] && 9 === get_current_user_id(), 'New work executes as the dedicated actor, preserves the byline and restores the caller.' );
$calls = $server->calls;
foreach ( [ 'payload', 'context', 'plan', 'source', 'missing' ] as $copy ) {
    $prior = $complete;
    if ( 'payload' === $copy ) { $prior['payload']['actor_user_id'] = 1; }
    if ( 'context' === $copy ) { $prior['payload']['context']['actor_user_id'] = 1; }
    if ( 'plan' === $copy ) { $prior['payload']['plan']['context']['actor_user_id'] = 1; }
    if ( 'source' === $copy ) { $prior['payload']['plan']['source_plan']['context']['actor_user_id'] = 1; }
    if ( 'missing' === $copy ) { unset( $prior['payload']['context']['actor_user_id'] ); }
    $blocked = $worker->process( delivery_resume( $prior ) );
    delivery_check( 'dedicated_actor_mismatch' === $blocked['last_error'] && $server->calls === $calls && 1 === Contract_Test_Writer::$finish, 'Conflicting ' . $copy . ' actor cannot finish committed work.' );
}
foreach ( [ 'demoted', 'promoted' ] as $change ) {
    if ( 'demoted' === $change ) { $GLOBALS['revoked_actor'] = 2; }
    else { unset( $GLOBALS['revoked_actor'], $GLOBALS['restricted_member'] ); }
    $blocked = $worker->process( $fixture['job'] );
    delivery_check( 'dedicated_actor_mismatch' === $blocked['last_error'] && $server->calls === $calls, 'A stale worker cannot execute after the actor was ' . $change . '.' );
}
$GLOBALS['restricted_member'] = 2;
Contract_Test_Writer::reset();
$store = new Predecessor_Store();
$server = new Previous_Delivery_Server( $fixture );
$previous = $old;
$previous['payload']['content']['version_number'] = $fixture['snapshot']['version_number'] - 1;
$previous['payload']['discovery']['id'] = $server->previous_id = '99999999-9999-4999-8999-999999999999';
$store->previous = [ $previous ];
$blocked = handover_worker( $fixture, $store, $server )->process( $fixture['job'] );
delivery_check( 'dedicated_actor_mismatch' === $blocked['last_error'] && ! $store->retired && ! Contract_Test_Writer::$recover && ! Contract_Test_Writer::$apply, 'A previous operation retains its identity and cannot be reconciled as administrator.' );
check_worker_publication( $fixture['connection'] );
echo "PASS $checks dedicated actor worker checks.\n";

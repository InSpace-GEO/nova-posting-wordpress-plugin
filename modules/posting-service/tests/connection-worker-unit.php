<?php
/** Real webhook/discovery/worker entry points share the switch lock. No DB/network. */
require __DIR__ . '/webhook-worker-unit.php';
$checks = 0;
[ $store, $server, $request ] = wake_fixture();
$store->locks['connection'] = true; $store->locks['connection-switch'] = true;
$result = Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request );
delivery_check( is_wp_error( $result ) && 'nova_posting_connection_busy' === $result->get_error_code() && 0 === $store->state['wake_sequence'], 'A switching connection cannot accept a stale webhook wake.' );
unset( $store->locks['connection-switch'] );
$result = Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request );
delivery_check( 202 === $result->status && 1 === $store->state['wake_sequence'] && ! isset( $store->locks['connection-switch'] ) && isset( $GLOBALS['wake_cron'][Nova_Bridge_Suite_Posting_Delivery::CRON_HOOK] ), 'A wake beside a running batch is recorded with a backstop event and releases the switch lock.' );
unset( $store->locks['connection'] );
$result = Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request );
delivery_check( 202 === $result->status && 1 === $store->state['wake_sequence'] && ! Nova_Bridge_Suite_Posting_Delivery::has_queued_work(), 'Busy and idle requests share replay state.' );
wake_resign( $request );
$result = Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request );
delivery_check( 202 === $result->status && ! isset( $store->locks['connection'] ), 'Ready wakes release the shared connection lock.' );
$server->on_discovery = static function () use ( $store ) { delivery_check( isset( $store->locks['connection'] ), 'The runner holds the connection lock across remote discovery and native processing.' ); };
Nova_Bridge_Suite_Posting_Delivery::guarded_run_queued();
delivery_check( 'complete' === $store->row['state'] && 1 === Contract_Test_Writer::$apply && ! isset( $store->locks['connection'] ), 'Guarded delivery still publishes exactly once and releases its lock.' );
delivery_check( in_array( Nova_Bridge_Suite_Posting_Settings::OPTION, $GLOBALS['cleared'], true ), 'Worker entry invalidates connection data cached before a switch.' );
[ $store, $server, $request ] = wake_fixture();
Nova_Bridge_Suite_Posting_Settings::$connection['webhook_secret'] = 'production-secret';
$result = Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request );
delivery_check( is_wp_error( $result ) && 0 === $store->state['wake_sequence'] && 0 === Contract_Test_Writer::$apply, 'Old test signatures cannot wake the production connection.' );
delivery_check( [] === $store->attempted_locks, 'An invalid HMAC does not attempt any lock.' );
[ $store, $server, $request ] = wake_fixture();
$GLOBALS['refresh_settings'] = static function () use ( $store ) {
    delivery_check( isset( $store->locks['connection-switch'] ), 'Refresh follows acquisition of the switch lock.' );
    Nova_Bridge_Suite_Posting_Settings::$connection['webhook_secret'] = 'another-fixture-secret';
};
$result = Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request );
delivery_check( 401 === $result->get_error_data()['status'] && 0 === $store->state['wake_sequence'] && [ 'connection-switch' ] === $store->attempted_locks && ! $store->locks, 'Credential rotation between preflight and lock invalidates the old signature.' );
[ $store, $server, $request ] = wake_fixture();
foreach ( [ 'oversize', 'expired', 'schema' ] as $mode ) {
    $bad = clone $request;
    if ( 'oversize' === $mode ) { $bad->body = str_repeat( 'x', 16385 ); }
    if ( 'expired' === $mode ) { $bad->headers['x-nova-timestamp'] = (string) ( time() - 310 ); }
    if ( 'schema' === $mode ) { $bad->body = '{"event":"content.ready"}'; }
    wake_resign( $bad );
    $result = Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $bad );
    delivery_check( is_wp_error( $result ) && [] === $store->attempted_locks && 0 === $store->state['wake_sequence'], 'Rejected ' . $mode . ' before locking.' );
}
Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request );
Nova_Bridge_Suite_Posting_Delivery::guarded_run_queued();
$pages = $server->pages;
$store->attempted_locks = [];
$result = Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request );
Nova_Bridge_Suite_Posting_Delivery::guarded_run_queued();
delivery_check( 202 === $result->status && [ 'connection-switch' ] === $store->attempted_locks && ! $store->locks && $server->pages === $pages && 1 === $store->state['wake_sequence'] && 1 === Contract_Test_Writer::$apply, 'An exact retry after completion cannot lock a worker, query the feed, or repeat a CMS write.' );
Nova_Bridge_Suite_Posting_Settings::$connection['token'] = 'another-fixture-token';
Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request );
delivery_check( 2 === $store->state['wake_sequence'] && Nova_Bridge_Suite_Posting_Delivery::has_queued_work(), 'Rotating credentials starts a separate wake scope.' );
echo "PASS {$checks} connection worker checks\n";

<?php
/** Run all delivery, recovery and stale identity checks with a dashboard selection. */
define( 'NOVA_TEST_DASHBOARD_SELECTION', true );
require __DIR__ . '/dedicated-actor-worker-unit.php';

use Nova_Bridge_Suite_Posting_Actor as Actor;
use Nova_Bridge_Suite_Publication_Policy as Policy;

delivery_check( null === Actor::configured_id() && 2 === Actor::dedicated_id(), 'Only the saved dashboard selection controls this site.' );
delivery_check( 'publish' === Policy::publication( [ 'publication_status' => 'publish' ], 'draft' ), 'A dashboard account does not override the delivery status.' );
delivery_check( 'publish' === Policy::publication( [], 'publish' ), 'An approved live mapping can publish.' );
$GLOBALS['worker_options'][Actor::CONNECTION_OPTION]['actor_user_id'] = 1;
$blocked = $worker->process( $fixture['job'] );
delivery_check( 'dedicated_actor_mismatch' === $blocked['last_error'], 'A stale worker must notice a different saved selection.' );
unset( $GLOBALS['worker_options'][Actor::CONNECTION_OPTION] );
$blocked = $worker->process( $fixture['job'] );
delivery_check( 'dedicated_actor_mismatch' === $blocked['last_error'], 'A stale worker must notice removal of its dedicated account.' );
echo "PASS dashboard actor delivery checks.\n";

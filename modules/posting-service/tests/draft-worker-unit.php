<?php
/** An opt-in deployment restriction also applies to previously journaled plans. */
require __DIR__ . '/delivery-unit.php';
require __DIR__ . '/worker-publication-fixture.php';
check_worker_publication( nova_contract_fixture()['connection'] );
[ $job, $store, $server, $worker ] = delivery_fixture();
Contract_Test_Writer::$crash = true;
$old = $worker->process( $job );
delivery_check( 'applying' === $old['phase'], 'Interrupted operation has a retained publish plan.' );
Contract_Test_Writer::reset();
define( 'NOVA_POSTING_DRAFT_ONLY', true );
$blocked = $worker->process( delivery_resume( $old ) );
delivery_check( 'local_draft_required' === $blocked['last_error'] && ! Contract_Test_Writer::$recover && ! Contract_Test_Writer::$apply, 'A retained publish plan cannot resume under a stricter policy.' );
check_rejected_publication( nova_contract_fixture()['connection'], 'publish', 'draft' );
check_rejected_publication( nova_contract_fixture()['connection'], 'draft', 'publish' );
[ $job, $store, $server, $worker ] = delivery_fixture();
$blocked = $worker->process( $job );
delivery_check( 'local_draft_required' === $blocked['last_error'] && ! Contract_Test_Writer::$apply, 'Live target held before apply.' );
[ $job, $store, $server, $worker ] = delivery_fixture();
Contract_Test_Writer::$status = 'draft';
$complete = $worker->process( $job );
delivery_check( 'complete' === $complete['state'] && 'draft' === Contract_Test_Writer::$context['desired_status'] && 1 === Contract_Test_Writer::$apply, 'An existing draft can still be updated under the ceiling.' );
foreach ( [ 'dictionary_translation', 'dictionary_term_translation', 'weglot_source', 'static_recipe_v1' ] as $writer ) {
    $unsafe = $complete;
    $unsafe['phase'] = 'applying';
    $unsafe['payload']['native_writer'] = $writer;
    $held = $worker->process( delivery_resume( $unsafe ) );
    delivery_check( 'local_draft_required' === $held['last_error'] && ! Contract_Test_Writer::$recover, 'Destinations without private draft status cannot be resumed.' );
}
echo "PASS draft worker restrictions\n";

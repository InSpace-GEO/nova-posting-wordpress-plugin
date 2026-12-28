<?php
/** Real stored-layout compiler/writer through default worker dispatch, with deterministic API and CMS. */
require __DIR__ . '/stored-layout-writer-unit.php';
require_once __DIR__ . '/posting-actor-worker-fixture.php';
require_once dirname( __DIR__ ) . '/includes/class-nova-bridge-suite-receipt-json.php';
require_once dirname( __DIR__ ) . '/includes/class-nova-bridge-suite-posting-worker.php';
require_once __DIR__ . '/contract-fixture.php';
function wp_generate_uuid4() { static $n = 5000; return op( ++$n ); }
class Nova_Bridge_Suite_Mapping_Sync {
    public static function configuration_for_snapshot( $snapshot, $site ) { return $GLOBALS['delivery_configuration']; }
    public static function frozen_policy( $client, $snapshot, $configuration ) { return Nova_Bridge_Suite_Stored_Layout_Writer::policy( $snapshot, $configuration ); }
}
class Layout_Delivery_Store {
    public $history = []; public $locks = []; public $lock_history = [];
    public function save( $job, $changes ) { $saved = array_merge( $job, $changes ); $this->history[] = $saved; return $saved; }
    public function lock( $key ) { $this->locks[$key] = true; $this->lock_history[] = $key; return true; }
    public function unlock( $key ) { unset( $this->locks[$key] ); }
    public function uncertain_target( $job ) { return false; }
}
class Layout_Delivery_Client {
    public $fixture; public $events = []; public $gets = []; public $lose_receipt = false;
    public $receipt_to_lose = 'publication_succeeded';
    public function __construct( $fixture ) { $this->fixture = $fixture; }
    public function site_request( $method, $path ) {
        $expected = '/deliveries/' . $this->fixture['snapshot']['id'];
        check( $method === 'GET' && $path === $expected, 'Each mapping version uses its contracted result endpoint.' ); $this->gets[] = $path;
        return [ 'status' => 200, 'raw_body' => $this->fixture['raw'], 'etag' => $this->fixture['etag'], 'attempt_id' => $this->fixture['attempt_id'] ];
    }
    public function site_request_bytes( $method, $path, $bytes ) {
        check( $method === 'POST' && $path === '/deliveries/' . $this->fixture['snapshot']['id'] . '/events', 'Stored-layout publication keeps the existing event contract.' );
        $event = json_decode( $bytes, true ); $this->events[] = $event;
        if ( $this->lose_receipt && $event['kind'] === $this->receipt_to_lose ) { $this->lose_receipt = false; throw new RuntimeException( 'Receipt acknowledgement lost' ); }
        return [ 'status' => 202, 'raw_body' => json_encode( nova_contract_fixture_event_accept( $bytes ) ) ];
    }
}
class Interrupted_Layout_Policy_Store extends Layout_Delivery_Store {
    public $interrupted = false;
    public function save( $job, $changes ) {
        $saved = parent::save( $job, $changes );
        if ( ! $this->interrupted && 'received' === $saved['phase'] && isset( $saved['payload']['selected_policy'], $saved['payload']['context'] ) && ! isset( $saved['payload']['plan'] ) ) {
            $this->interrupted = true;
            return new WP_Error( 'test_policy_interruption', 'Interrupted after the durable policy checkpoint.' );
        }
        return $saved;
    }
}
function delivery_setup( $version = 3, $target_url = null, $publication = 'draft', $retained_settings = false ) {
    reset_native(); if ( $retained_settings ) { retained_presentation_source(); } list( $content, $configuration ) = fixture( '501', $version, $publication );
    if ( null !== $target_url ) { $content['url'] = $target_url; }
    if ( $version === 1 ) { $configuration['local']['template'] = [ 'id' => 'nova-delivery-fields-v1', 'revision' => '1' ]; }
    $wire = ok( Nova_Bridge_Suite_Writing_Adapter::template_input( $configuration['local'] ) ); unset( $wire['enabled'] );
    $configuration['template'] = [ 'id' => op( 99 ), 'revision' => 1 ] + $wire; $configuration['profile_digest'] = hash( 'sha256', Nova_Bridge_Suite_Writing_Adapter::canonical_json( $configuration['local'] ) );
    $base = nova_contract_fixture( [ 'configuration' => $configuration ] );
    if ( $version === 1 ) { $content['content'] = array_replace( $base['snapshot']['content'], $content['content'] ); }
    $base['snapshot'] = array_replace( $base['snapshot'], $content, [ 'configuration' => $configuration['template'] ] );
    if ( $version === 3 ) {
        unset( $base['snapshot']['content'], $base['snapshot']['attempt_id'] );
        $base['snapshot'] += [ 'job_id' => op( 201 ), 'run_id' => op( 202 ), 'source_event_id' => 'posting-source-v1-' . str_repeat( 'a', 64 ) ];
    }
    $base['item'] = [ 'id' => $base['snapshot']['id'], 'content_item_version_id' => $base['snapshot']['content_item_version_id'], 'source_sha256' => $base['snapshot']['source_sha256'], 'created_at' => '2026-10-26T12:00:00.000Z' ];
    if ( $version === 3 ) { unset( $base['item']['created_at'] ); $base['item']['contract'] = Nova_Bridge_Suite_Posting_Protocol::DESTINATION; foreach ( [ 'job_id', 'run_id', 'source_event_id', 'client_id', 'content_item_id', 'version_number' ] as $key ) { $base['item'][$key] = $base['snapshot'][$key]; } }
    $base['job']['content_id'] = $base['snapshot']['id']; $base['job']['payload']['discovery'] = $base['item'];
    $base['raw'] = json_encode( $base['snapshot'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); $base['etag'] = '"' . hash( 'sha256', $base['raw'] ) . '"';
    $GLOBALS['delivery_configuration'] = $configuration;
    ok( Nova_Bridge_Suite_Posting_Protocol::snapshot( [ 'status' => 200, 'raw_body' => $base['raw'], 'etag' => $base['etag'], 'attempt_id' => $base['attempt_id'] ], $base['job'] ) );
    $store = new Layout_Delivery_Store(); $client = new Layout_Delivery_Client( $base ); $worker = new Nova_Bridge_Suite_Posting_Worker( $base['connection'], $store, $client );
    return [ $base, $store, $client, $worker ];
}
$checks = 0;
list( $f, , $client ) = delivery_setup();
$store = new Interrupted_Layout_Policy_Store();
$worker = new Nova_Bridge_Suite_Posting_Worker( $f['connection'], $store, $client );
$interrupted = $worker->process( $f['job'] );
check( is_wp_error( $interrupted ) && $store->interrupted && ! $inserts, 'Interrupted after retaining native authority and before creation.' );
$pending = end( $store->history ); $frozen_digest = $pending['payload']['configuration']['profile_digest'];
$GLOBALS['delivery_configuration'] = new WP_Error( 'changed_layout', 'Another import changed the currently active definition.' );
$pending['state'] = 'running'; $recovered = ok( $worker->process( $pending ) );
check( 'complete' === $recovered['state'] && $frozen_digest === $recovered['payload']['plan']['profile_digest'] && 1 === $inserts, 'A job which already selected a layout resumes with its original native authority after an import.' );
list( $f, $store, $client, $worker ) = delivery_setup();
$worker = new Nova_Bridge_Suite_Posting_Worker( array_replace( $f['connection'], [ 'actor_user_id' => 2 ] ), $store, $client );
$client->lose_receipt = true; $client->receipt_to_lose = 'received_complete';
$pending = ok( $worker->process( $f['job'] ) );
check( $pending['phase'] === 'event_pending' && 2 === $pending['payload']['actor_user_id'] && ! $inserts, 'The first receipt retains the selected actor before a native post exists.' );
$pending['state'] = 'running';
$done = ok( ( new Nova_Bridge_Suite_Posting_Worker( $f['connection'], $store, $client ) )->process( $pending ) );
check( 'complete' === $done['state'] && get_post( 10 )->post_author === 2 && get_current_user_id() === 1, 'Changing the selected account before replay preserves the original author and restores the surrounding user.' );
list( $f, $store, $client, $worker ) = delivery_setup();
$revoked_actor = 1;
$pending = ok( $worker->process( $f['job'] ) );
check( 'publishing_user_unavailable' === $pending['last_error'] && ! isset( $pending['payload']['actor_user_id'] ) && ! $inserts && ! $client->events, 'An ineligible actor cannot receive or mutate new work.' );
unset( $revoked_actor ); $pending['state'] = 'running';
$worker = new Nova_Bridge_Suite_Posting_Worker( array_replace( $f['connection'], [ 'actor_user_id' => 2 ] ), $store, $client );
$done = ok( $worker->process( $pending ) );
check( 'complete' === $done['state'] && get_post( 10 )->post_author === 2, 'Correcting the actor resumes unstarted work on the existing mapping.' );
list( $f, $store, $client, $worker ) = delivery_setup( 3, null, 'publish', true ); $crash_insert = true;
$pending = ok( $worker->process( $f['job'] ) );
check( $pending['state'] === 'ready' && $pending['phase'] === 'applying' && $pending['last_error'] === 'native_commit_reconciliation', 'An interrupted native reservation retains the real worker reconciliation state.' );
check( $inserts === 1 && $saves === 0 && get_post_status( 10 ) === 'draft' && get_post_meta( 10, '_elementor_data' ) === '' && array_column( $client->events, 'kind' ) === [ 'received_complete' ], 'The empty draft is reserved but neither published nor acknowledged as a successful save.' );
$frozen_plan = $pending['payload']['plan']; $operation_key = 'nova_layout_operation_' . hash( 'sha256', $pending['operation_id'] );
// Match the reservation retained by the pre-fix missing-setting failure.
$options[$operation_key]['state'] = 'reserved'; $options[$operation_key]['post_id'] = 10;
$pending['state'] = 'running'; $done = ok( $worker->process( $pending ) );
check( $done['state'] === 'complete' && $done['phase'] === 'committed' && $done['target_id'] === 10 && $inserts === 1 && $saves === 1, 'The same real worker operation fills its reserved draft without creating another page.' );
check( $done['operation_id'] === $pending['operation_id'] && $done['payload']['plan'] === $frozen_plan && $done['payload']['attempt_id'] === $pending['payload']['attempt_id'], 'Recovery preserves the frozen plan and delivery attempt rather than requesting a fresh mapping.' );
check( get_post_status( 10 ) === 'publish' && get_post_meta( 10, '_elementor_page_settings' )['vendor_brand_color'] === '#123456' && array_column( $client->events, 'kind' ) === [ 'received_complete', 'publication_succeeded' ], 'Only verified content and retained settings produce the final success receipt.' );
foreach ( [ 1, 3 ] as $version ) {
    list( $f, $store, $client, $worker ) = delivery_setup( $version ); $saved = ok( $worker->process( $f['job'] ) );
    check( $saved['state'] === 'complete' && $saved['target_id'] === 10 && $saved['payload']['native_writer'] === 'stored_layout_v3' && $inserts === 1 && $saves === 1, 'Default worker dispatch creates and retains exactly one native page.' );
    check( $saved['payload']['selected_policy']['reference']['reference_id'] === 0 && $saved['payload']['context']['operation'] === 'create', 'Worker accepts a source-free creation policy with target zero.' );
    check( $saved['payload']['result']['cms_post_status'] === 'draft' && array_column( $client->events, 'kind' ) === [ 'received_complete', 'publication_succeeded' ], 'A verified saved draft receives the authorized initial-webhook success receipt.' );
    check( $client->events[1]['publication_ref'] === 'wordpress:post:10;operation:' . $f['job']['operation_id'], 'Receipt references the newly created post, never the example or target zero.' );
    check( $saved['payload']['content']['configuration']['definition']['version'] === $version && $source_reads === 0, 'Wire version remains unchanged and no source page is read.' );
    check( ! in_array( 'target:' . $f['job']['site_id'] . ':0', $store->lock_history, true ) && count( array_filter( $store->lock_history, static function ( $key ) { return str_starts_with( $key, 'layout-url:' ); } ) ) === 1 && $store->locks === [], 'Source-free creation locks the native URL and releases its locks.' );
}
foreach ( [ 1, 3 ] as $version ) {
    list( $f, $store, $client, $worker ) = delivery_setup( $version, '/services/article/', 'preserve' );
    existing_page( 20, 'services' ); existing_page( 15179, 'article', 'publish', 20 );
    $saved = ok( $worker->process( $f['job'] ) );
    check( $saved['state'] === 'complete' && $saved['phase'] === 'committed' && $saved['target_id'] === 15179 && $inserts === 0 && $saves === 1, 'Default dispatch applies the stored template to the existing page without a second insert.' );
    check( $saved['payload']['selected_policy']['reference']['reference_id'] === 15179 && $saved['payload']['context']['target_post_id'] === 15179 && $saved['payload']['context']['operation'] === 'update', 'Existing-page policy and worker context retain the same concrete update target.' );
    check( $saved['payload']['result']['url'] === 'https://example.test/services/article/' && get_post( 15179 )->post_parent === 20 && get_post( 15179 )->post_author === 7 && get_post_status( 15179 ) === 'publish', 'Existing-page replacement preserves canonical hierarchy, author and preserved publication state.' );
    check( array_column( $client->events, 'kind' ) === [ 'received_complete', 'publication_succeeded' ] && $client->events[1]['publication_ref'] === 'wordpress:post:15179;operation:' . $f['job']['operation_id'], 'The final receipt identifies the updated page after its native commit.' );
    check( $saved['payload']['content']['url'] === '/services/article/' && $saved['payload']['content']['configuration']['definition']['version'] === $version && $source_reads === 0, 'Relative target resolution leaves the authenticated snapshot and mapping version unchanged.' );
}
list( $f, $store, $client, $worker ) = delivery_setup( 3, '/services/article/', 'preserve' );
existing_page( 20, 'services' ); existing_page( 15179, 'article', 'publish', 20 ); $client->lose_receipt = true;
$pending = ok( $worker->process( $f['job'] ) ); $event_id = $pending['payload']['pending_event']['event_id'];
check( $pending['phase'] === 'event_pending' && $pending['target_id'] === 15179 && $inserts === 0 && $saves === 1, 'A lost replacement receipt retains the existing target and completed native save.' );
$pending['state'] = 'running'; $done = ok( ( new Nova_Bridge_Suite_Posting_Worker( $f['connection'], $store, $client ) )->process( $pending ) );
check( $done['state'] === 'complete' && $done['target_id'] === 15179 && $inserts === 0 && $saves === 1 && $client->events[2]['event_id'] === $event_id, 'Replacement receipt retry neither reinserts nor rewrites the existing page.' );
foreach ( [ 'crash_owner', 'crash_before_save', 'crash_save' ] as $crash ) {
    list( $f, $store, $client, $worker ) = delivery_setup( 3, '/services/article/', 'publish' );
    existing_page( 20, 'services' ); existing_page( 15179, 'article', 'draft', 20 ); $GLOBALS[$crash] = true;
    $pending = ok( $worker->process( $f['job'] ) );
    check( $pending['state'] === 'ready' && $pending['phase'] === 'applying' && $pending['target_id'] === 15179 && $inserts === 0, 'Interrupted replacement preserves its frozen plan and existing target for worker recovery.' );
    $pending['state'] = 'running'; $done = ok( ( new Nova_Bridge_Suite_Posting_Worker( $f['connection'], $store, $client ) )->process( $pending ) );
    check( $done['state'] === 'complete' && $done['target_id'] === 15179 && $inserts === 0 && $saves === 1 && $publication_changes === 1, 'A new worker recovers interrupted ownership and native saves without duplicate replacement or publication.' );
}
list( $f, $store, $client, $worker ) = delivery_setup(); $crash_insert = true; $first = ok( $worker->process( $f['job'] ) );
check( $first['state'] === 'ready' && $first['phase'] === 'applying' && $first['payload']['native_writer'] === 'stored_layout_v3' && $inserts === 1, 'An uncertain insert retains the selected native writer and its frozen plan.' );
$first['state'] = 'running'; $resumed = ok( ( new Nova_Bridge_Suite_Posting_Worker( $f['connection'], $store, $client ) )->process( $first ) );
check( $resumed['state'] === 'complete' && $inserts === 1 && $saves === 1 && $resumed['target_id'] === 10, 'A new worker restores source-free dispatch and reuses the reserved page after response loss.' );
list( $f, $store, $client, $worker ) = delivery_setup(); $client->lose_receipt = true; $pending = ok( $worker->process( $f['job'] ) ); $event_id = $pending['payload']['pending_event']['event_id'];
check( $pending['phase'] === 'event_pending' && $inserts === 1, 'Lost final receipt acknowledgement retains its exact outgoing event.' );
$pending['state'] = 'running'; $done = ok( ( new Nova_Bridge_Suite_Posting_Worker( $f['connection'], $store, $client ) )->process( $pending ) );
check( $done['state'] === 'complete' && $inserts === 1 && $saves === 1 && $client->events[2]['event_id'] === $event_id, 'Receipt replay changes neither page nor event identity.' );
list( $f, $store, $client, $worker ) = delivery_setup(); $crash_insert = true; $bad = ok( $worker->process( $f['job'] ) ); $bad['state'] = 'running'; $bad['payload']['plan']['format'] = 'wrong-writer'; $blocked = ok( $worker->process( $bad ) );
check( $blocked['state'] === 'blocked' && $blocked['last_error'] === 'native_writer_identity' && $inserts === 1 && $saves === 0, 'Resume rejects a mismatched native writer identity before another native action.' );
foreach ( [ 'crash_insert', 'crash_save', 'lost_receipt' ] as $interruption ) {
    list( $f, $store, $client, $worker ) = delivery_setup();
    if ( 'lost_receipt' === $interruption ) { $client->lose_receipt = true; } else { $GLOBALS[$interruption] = true; }
    $old = ok( $worker->process( $f['job'] ) ); $before_events = count( $client->events );
    $client->fixture['attempt_id'] = op( 900 ); $old['state'] = 'running';
    $current = ok( ( new Nova_Bridge_Suite_Posting_Worker( $f['connection'], $store, $client ) )->process( $old ) );
    check( $current['state'] === 'complete' && $current['target_id'] === 10 && $inserts === 1 && $saves === 1, 'Current attempt recovers exactly one real stored-layout page after ' . $interruption );
    foreach ( array_slice( $client->events, $before_events ) as $event ) { check( $event['attempt_id'] === op( 900 ), 'Reconciled native publication only sends receipts for current authority.' ); }
    check( count( $current['payload']['prior_attempts'] ) === 1, 'Native takeover retains its prior attempt history.' );
}
foreach ( [ 1, 3 ] as $version ) {
    foreach ( [ 'draft', 'publish' ] as $status ) {
        [ $f, $store, $client, $worker ] = delivery_setup( $version, null, $status === 'draft' ? 'publish' : 'draft' );
        $f['snapshot']['publication_status'] = $status;
        $f['raw'] = json_encode( $f['snapshot'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
        $f['etag'] = '"' . hash( 'sha256', $f['raw'] ) . '"';
        $client->fixture = $f;
        $f['job']['last_error'] = 'nova_posting_schema';
        $done = ok( $worker->process( $f['job'] ) );
        check( $done['state'] === 'complete' && $done['payload']['result']['cms_post_status'] === $status, 'A schema-blocked V' . $version . ' job resumes with its frozen publication status.' );
        check( $done['payload']['snapshot_raw'] === $f['raw'] && $inserts === 1, 'Status metadata retains exact bytes and creates one native page.' );
    }
}

foreach ( [ [ 'publish', 'draft' ], [ 'publish', 'publish' ], [ 'trash', 'publish' ], [ 'deleted', 'publish' ] ] as [ $previous_status, $requested ] ) {
    [ $f, $store, $client, $worker ] = delivery_setup( 3, 'https://example.test/lorem-ipsum-demo-service/', 'publish' );
    $f['snapshot']['publication_status'] = 'draft';
    $f['raw'] = json_encode( $f['snapshot'] ); $f['etag'] = '"' . hash( 'sha256', $f['raw'] ) . '"'; $client->fixture = $f;
    $first = ok( $worker->process( $f['job'] ) );
    check( $first['state'] === 'complete' && $first['payload']['result']['cms_post_status'] === 'draft', 'The worker creates a status-bearing demo draft.' );
    $posts[$first['target_id']]->post_status = $previous_status;
    if ( 'trash' === $previous_status ) { $posts[$first['target_id']]->post_name .= '__trashed'; }
    if ( 'deleted' === $previous_status ) {
        unset( $posts[$first['target_id']] );
        $f['snapshot']['url'] = 'https://example.test/lorem-ipsum-demo-informative/';
    }
    $f['snapshot']['publication_status'] = $requested;
    $f['snapshot']['id'] = op( 810 ); $f['snapshot']['content_item_version_id'] = '502'; $f['snapshot']['version_number'] = 2;
    $f['raw'] = json_encode( $f['snapshot'] ); $f['etag'] = '"' . hash( 'sha256', $f['raw'] ) . '"'; $client->fixture = $f;
    $job = $f['job']; $job['operation_id'] = op( 811 ); $job['payload']['business_result_id'] = $job['operation_id'];
    foreach ( [ 'id', 'content_item_version_id', 'version_number' ] as $key ) { $job['payload']['discovery'][$key] = $f['snapshot'][$key]; }
    $second = ok( $worker->process( $job ) );
    if ( 'deleted' === $previous_status ) {
        check( $second['phase'] === 'committed' && $second['target_id'] !== $first['target_id'] && $posts[$second['target_id']]->post_name === 'lorem-ipsum-demo-informative' && get_post_status( $second['target_id'] ) === 'draft', 'A newer demo can recreate a permanently deleted post at the new demo URL.' );
        continue;
    }
    if ( 'trash' === $previous_status ) {
        check( $second['state'] === 'complete' && $second['payload']['result']['cms_post_status'] === 'draft' && $second['target_id'] !== $first['target_id'], 'A new demo delivery replaces a trashed target with a fresh draft.' );
        check( get_post_status( $first['target_id'] ) === 'trash' && $inserts === 2, 'The original remains in the Trash.' );
        continue;
    }
    check( $second['state'] === 'complete' && $second['target_id'] === $first['target_id']
        && 'publish' === ( $second['payload']['result']['cms_post_status'] ?? '' )
        && 'publish' === get_post_status( $first['target_id'] ) && 2 === $saves && 1 === $inserts,
        'An explicit ' . $requested . ' demo update retains the published page and reports the live status.' );
}

/** Simulate a process stop immediately after saving a plan, before any native work. */
class Upgrade_Layout_Store extends Layout_Delivery_Store {
    public $stop = 'applying';
    public $refresh_locks = [];
    public function save( $job, $changes ) {
        if ( 'planned' === $job['phase'] && 'planned' === ( $changes['phase'] ?? '' ) ) { $this->refresh_locks = array_keys( $this->locks ); }
        if ( $this->stop === ( $changes['phase'] ?? null ) ) { return new WP_Error( 'fixture_interrupted' ); }
        return parent::save( $job, $changes );
    }
}
function layout_upgrade_fixture( $existing = false ) {
    list( $f, , $client ) = delivery_setup( 3, '/services/article/' );
    existing_page( 20, 'services' );
    if ( $existing ) { existing_page( 15179, 'article', 'draft', 20 ); }
    $store = new Upgrade_Layout_Store();
    $worker = new Nova_Bridge_Suite_Posting_Worker( $f['connection'], $store, $client );
    check( is_wp_error( $worker->process( $f['job'] ) ) && 'planned' === end( $store->history )['phase'], 'Stop at the planned journal checkpoint.' );
    $job = json_decode( json_encode( end( $store->history ) ), true );
    $current = $job['payload']['plan'];
    $plan = $current; unset( $plan['plan_digest'] ); $plan['provider']['bridge'] = '1.15.4';
    $plan['plan_digest'] = hash( 'sha256', Nova_Bridge_Suite_Writing_Adapter::canonical_json( $plan ) );
    $job['payload']['plan'] = $plan;
    $store->stop = ''; $store->history = [];
    $GLOBALS['delivery_configuration'] = new WP_Error( 'fixture_binding_changed' );
    return [ $worker, $job, $store, $client, $current ];
}
foreach ( [ false, true ] as $existing ) {
    list( $worker, $job, $store, $client, $current ) = layout_upgrade_fixture( $existing );
    $done = ok( $worker->process( $job ) );
    check( 'complete' === $done['state'] && $current === $done['payload']['plan'] && ( $existing ? 0 : 1 ) === $inserts && 1 === $saves, 'A verified plugin-only change resumes the original create or update exactly once.' );
    check( [ 'planned', 'applying' ] === array_slice( array_column( $store->history, 'phase' ), 0, 2 ) && $current === $store->history[0]['payload']['plan'], 'The revalidated plan is journaled before applying.' );
    check( 3 <= count( $store->refresh_locks ) && ! $store->locks && [ 'received_complete', 'publication_succeeded' ] === array_column( $client->events, 'kind' ), 'Refresh holds the delivery, publication and native target locks and preserves receipt identity.' );
}
list( $worker, $job, $store ) = layout_upgrade_fixture(); $store->stop = 'planned';
check( is_wp_error( $worker->process( $job ) ) && ! $inserts && ! $saves && ! $store->history, 'A failed replacement checkpoint cannot reach native apply.' );
foreach ( [ 'digest', 'builder', 'wordpress', 'layout', 'author', 'actor', 'operation', 'target', 'native', 'record', 'reservation', 'result', 'prior_attempts', 'applying', 'committed', 'downgrade' ] as $case ) {
    list( $worker, $job, $store, $client ) = layout_upgrade_fixture( 'native' === $case );
    $plan = $job['payload']['plan'];
    switch ( $case ) {
        case 'digest': $plan['plan_digest'] = str_repeat( '0', 64 ); break;
        case 'builder': $plan['provider']['elementor'] = '3.20.1'; break;
        case 'wordpress': $plan['provider']['wordpress'] = '6.5'; break;
        case 'layout': $plan['layout_digest'] = str_repeat( 'a', 64 ); break;
        case 'author': $job['payload']['context']['author_user_id'] = 2; break;
        case 'actor': $job['payload']['context']['actor_user_id'] = 2; break;
        case 'operation': $plan['operation_id'] = op( 991 ); break;
        case 'target': $job['target_id'] = 91; break;
        case 'native': $posts[15179]->post_title = 'Edited since planning'; break;
        case 'record': $options['nova_layout_operation_' . hash( 'sha256', $job['operation_id'] )] = [ 'state' => 'prepared', 'plan_digest' => $plan['plan_digest'] ]; break;
        case 'reservation':
            existing_page( 73, 'reserved', 'draft' );
            $posts[73]->post_content_filtered = $plan['format'] . ':' . $job['operation_id'] . ':' . $plan['plan_digest'];
            break;
        case 'result': $job['payload']['result'] = [ 'post_id' => 73 ]; break;
        case 'prior_attempts': $job['payload']['prior_attempts'] = [ [ 'phase' => 'applying' ] ]; break;
        case 'applying': case 'committed': $job['phase'] = $case; break;
        case 'downgrade': $plan['provider']['bridge'] = '4.0.0'; break;
    }
    if ( 'digest' !== $case ) {
        unset( $plan['plan_digest'] ); $plan['plan_digest'] = hash( 'sha256', Nova_Bridge_Suite_Writing_Adapter::canonical_json( $plan ) );
    }
    $job['payload']['plan'] = $plan;
    $stopped = ok( $worker->process( $job ) );
    if ( in_array( $case, [ 'applying', 'downgrade' ], true ) ) {
        check( 'nova_layout_writer_provider_changed' === $stopped['payload']['failure_code'] && 'publication_failed' === end( $client->events )['kind'], 'Ordinary provider drift checks still handle ' . $case . '.' );
    } else { check( 'blocked' === $stopped['state'], 'Stop before applying on ' . $case . '.' ); }
    check( $plan === $stopped['payload']['plan'] && ! $store->refresh_locks && ! $inserts && ! $saves, 'The original plan stays intact on ' . $case . '.' );
}

echo "Stored-layout delivery checks: $checks passed.\n";

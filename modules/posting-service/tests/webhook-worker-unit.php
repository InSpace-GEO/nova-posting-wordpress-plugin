<?php
/** Signed wake -> production discovery/client/worker, with an in-memory CMS and journal. */
require __DIR__ . '/delivery-unit.php';
$checks = 0;
class WP_REST_Response {
    public $data; public $status;
    public function __construct( $data, $status ) { $this->data = $data; $this->status = $status; }
    public function header( $name, $value ) {}
}
class Wake_Request {
    public $body; public $headers;
    public function get_body() { return $this->body; }
    public function get_header( $name ) { return $this->headers[$name] ?? ''; }
    public function get_param( $name ) { return 1; }
}
function current_user_can( $cap ) { return true; }
function is_user_logged_in() { return true; }
function wp_verify_nonce( $nonce, $action ) { return 'fixture-nonce' === $nonce && 'wp_rest' === $action; }
function get_option( $key, $fallback = false ) { return $GLOBALS['wake_options'][$key] ?? $fallback; }
function update_option( $key, $value, ...$args ) { $GLOBALS['wake_options'][$key] = $value; return true; }
function delete_option( $key ) { unset( $GLOBALS['wake_options'][$key] ); }
function wp_cache_delete( $key, $group ) {
    $GLOBALS['cleared'][] = $key;
    if ( Nova_Bridge_Suite_Posting_Settings::OPTION === $key && isset( $GLOBALS['refresh_settings'] ) ) {
        $refresh = $GLOBALS['refresh_settings']; unset( $GLOBALS['refresh_settings'] ); $refresh();
    }
}
function wp_next_scheduled( $hook ) { return $GLOBALS['wake_cron'][$hook] ?? false; }
function wp_schedule_single_event( $at, $hook ) { $GLOBALS['wake_cron'][$hook] = $at; return true; }
function wp_clear_scheduled_hook( $hook ) { unset( $GLOBALS['wake_cron'][$hook] ); return 1; }
class Nova_Bridge_Suite_Posting_Settings {
    public const OPTION = 'nova_bridge_posting_connection';
    public static $connection;
    public static function connection() { return self::$connection; }
}
class Nova_Bridge_Suite_Mapping_Sync {
    public static function destination_enabled( string $site ): bool { return false; }
    public static function configuration_for_snapshot( $snapshot, $site ) { return $GLOBALS['wake_fixture']['configuration']; }
    public static function frozen_policy( $client, $snapshot, $configuration ) {
        return [ 'reference' => [ 'reference_type' => 'post', 'reference_id' => 77 ], 'routing' => [ 'operation' => 'update', 'publication' => 'publish' ] ];
    }
}
class Nova_Bridge_Suite_Mapped_Writer extends Contract_Test_Writer {}
class Wake_Store extends Contract_Test_Store {
    public $state = [ 'cursor' => null, 'cycle_started' => 0, 'last_completed' => 0, 'next_attempt' => 0, 'consumed_sequence' => 0, 'wake_sequence' => 0, 'failures' => 0, 'last_error' => '', 'connection_key' => '', 'suspended' => false, 'auth_status' => 0 ];
    public $row; public $claims = 0; public $pruned = 0; public $claim_error = false;
    public $attempted_locks = [];
    public function lock( $key ) { $this->attempted_locks[] = $key; if ( isset( $this->locks[$key] ) ) { return new WP_Error( 'fixture_busy' ); } return parent::lock( $key ); }
    public function request_discovery( $site ) { ++$this->state['wake_sequence']; return true; }
    public function discovery_state( $site ) { return $this->state; }
    public function save_discovery_state( $site, $state ) { $state['wake_sequence'] = $this->state['wake_sequence']; $this->state = $state; return true; }
    public function enqueue_discovered( $site, $item, $checkpoint ) {
        if ( ! $this->row ) { $this->row = array_merge( $GLOBALS['wake_fixture']['job'], [ 'state' => 'ready', 'lease_until' => 0, 'attempts' => 0 ] ); }
        return $this->row;
    }
    public function claim( $site, $paused ) {
        if ( $this->claim_error ) { return new WP_Error( 'nova_posting_storage' ); }
        $job = $this->row;
        if ( ! $job || ! in_array( $job['state'], [ 'ready', 'running' ], true ) || $job['next_attempt'] > time() || $job['lease_until'] >= time() ) { return null; }
        if ( $paused && ! in_array( $job['phase'], [ 'applying', 'committed', 'event_pending' ], true ) ) { return null; }
        ++$this->claims; ++$job['attempts']; $job['state'] = 'running'; $job['lease_until'] = time() + 300;
        return $this->row = $job;
    }
    public function save( $job, $changes ) {
        $saved = parent::save( $job, $changes );
        if ( ! is_wp_error( $saved ) ) { if ( 'running' !== $saved['state'] ) { $saved['lease_until'] = 0; } $this->row = $saved; }
        return $saved;
    }
    public function resume( $id, $site ) {
        if ( ! $this->row || 'blocked' !== $this->row['state'] ) { return new WP_Error( 'fixture_not_blocked' ); }
        $this->row = array_merge( $this->row, [ 'state' => 'ready', 'attempts' => 0, 'next_attempt' => 0, 'last_error' => '' ] ); return true;
    }
    public function prune() { ++$this->pruned; }
    public function pending_work( $site, $paused ) {
        $job = $this->row;
        if ( ! $job || ! in_array( $job['state'], [ 'ready', 'running' ], true ) || ( $paused && ! in_array( $job['phase'], [ 'applying', 'committed', 'event_pending' ], true ) ) ) { return [ 'pending' => 0, 'due' => 0, 'next_due' => null ]; }
        $due = $job['next_attempt'] <= time() && $job['lease_until'] < time();
        return [ 'pending' => 1, 'due' => $due ? 1 : 0, 'next_due' => max( $job['next_attempt'], $job['lease_until'] + 1 ) ];
    }
}
class Nova_Bridge_Suite_Posting_Jobs {
    public function __call( $name, $args ) { return call_user_func_array( [ $GLOBALS['wake_store'], $name ], $args ); }
}
class Wake_Server extends Contract_Test_Server {
    public $discovery_status = 200; public $on_discovery; public $pages = 0;
    public function request( $url, $args ) {
        if ( false === strpos( $url, '/deliveries?' ) ) { return parent::request( $url, $args ); }
        ++$this->pages;
        if ( $this->on_discovery ) { $callback = $this->on_discovery; $this->on_discovery = null; $callback(); }
        if ( 200 !== $this->discovery_status ) { return self::reply( $this->discovery_status, '{"error":{"code":"fixture_discovery_error"}}' ); }
        $items = false === strpos( $url, '&cursor=' ) ? [ $this->fixture['item'] ] : [];
        return self::reply( 200, json_encode( [ 'items' => $items, 'next_cursor' => '1' ] ) );
    }
}
require dirname( __DIR__ ) . '/includes/class-nova-bridge-suite-posting-delivery.php';
require dirname( __DIR__ ) . '/includes/class-nova-bridge-suite-posting-connection.php';
function wake_fixture( array $patch = [] ) {
    Contract_Test_Writer::reset();
    $f = nova_contract_fixture(); $f['connection'] = array_merge( $f['connection'], $patch );
    $GLOBALS['wake_fixture'] = $f; $GLOBALS['wake_store'] = $store = new Wake_Store(); $GLOBALS['server'] = $server = new Wake_Server( $f );
    $GLOBALS['wake_options'] = [ 'nova_bridge_posting_schema_version' => Nova_Bridge_Suite_Posting_Delivery::SCHEMA_VERSION ]; $GLOBALS['wake_cron'] = [];
    Nova_Bridge_Suite_Posting_Settings::$connection = $f['connection'];
    $request = new Wake_Request();
    $request->body = json_encode( [ 'event' => 'content.ready', 'content_id' => $f['snapshot']['content_item_id'], 'site' => $f['snapshot']['site_id'], 'version' => $f['snapshot']['version_number'] ] );
    $timestamp = (string) time();
    $request->headers = [ 'x-nova-timestamp' => $timestamp, 'x-nova-signature' => 'sha256=' . hash_hmac( 'sha256', $timestamp . '.' . $request->body, $f['connection']['webhook_secret'] ), 'x-wp-nonce' => 'fixture-nonce' ];
    return [ $store, $server, $request ];
}
/** A new sender notification can refer to the same content and version. */
function wake_resign( $request ) {
    $stamp = (string) ( (int) $request->headers['x-nova-timestamp'] + 1 );
    $request->headers['x-nova-timestamp'] = $stamp;
    $request->headers['x-nova-signature'] = 'sha256=' . hash_hmac( 'sha256', $stamp . '.' . $request->body, Nova_Bridge_Suite_Posting_Settings::connection()['webhook_secret'] );
}
function wake_run( $request ) {
    wake_resign( $request );
    $answer = Nova_Bridge_Suite_Posting_Delivery::ready( $request );
    delivery_check( ! is_wp_error( $answer ) && 202 === $answer->status, 'Signed wake is acknowledged.' );
    Nova_Bridge_Suite_Posting_Delivery::run_queued();
}

[ $store, $server, $request ] = wake_fixture();
$answer = Nova_Bridge_Suite_Posting_Delivery::ready( $request );
delivery_check( 202 === $answer->status && 1 === $store->state['wake_sequence'] && ! $store->row && [] === $server->calls && 0 === Contract_Test_Writer::$apply, '202 accepts a wake before discovery, receipt or native write; it does not confirm publication.' );
// Simulate PHP dying before its shutdown hook: persisted storage survives; request statics do not.
$queued = new ReflectionProperty( Nova_Bridge_Suite_Posting_Delivery::class, 'run_queued' );
if ( PHP_VERSION_ID < 80100 ) { $queued->setAccessible( true ); }
$queued->setValue( null, false );
$again = Nova_Bridge_Suite_Posting_Delivery::ready( $request );
delivery_check( 202 === $again->status && 1 === $store->state['wake_sequence'] && ! $queued->getValue() && ! empty( $GLOBALS['wake_cron'] ), 'An exact retry after shutdown loss leaves one durable wake and its backstop.' );
Nova_Bridge_Suite_Posting_Delivery::cron_run();
delivery_check( 'complete' === $store->row['state'] && 1 === Contract_Test_Writer::$apply, 'The backstop recovers a lost shutdown and publishes once without another notification.' );
$diagnostic = get_option( Nova_Bridge_Suite_Posting_Delivery::LAST_RUN_OPTION );
delivery_check( $diagnostic['completed'] && true === $diagnostic['successful'] && 1 === $diagnostic['jobs_claimed'] && 'complete' === $diagnostic['last_job']['state'] && 'none' === $diagnostic['last_job']['recovery_action'], 'Real worker diagnostics count the successful claim and completed native work.' );
delivery_check( 'idle' === $diagnostic['follow_up'] && null === $diagnostic['next_run_at'] && [] === $GLOBALS['wake_cron'], 'A run that leaves nothing pending schedules no follow-up.' );
delivery_check( $GLOBALS['wake_fixture']['snapshot']['site_id'] === $diagnostic['site_id'] && $GLOBALS['wake_fixture']['item']['id'] === $diagnostic['last_job']['delivery_id'] && $server->attempt === $diagnostic['last_job']['attempt_id'], 'Real journal IDs correlate the safe run snapshot with the authenticated site, delivery and attempt.' );
delivery_check( $store->row['content_id'] === $diagnostic['last_job']['content_id'], 'The journal delivery UUID remains available in the historical content_id diagnostic field.' );
$posts = $server->posts; wake_run( $request );
delivery_check( $posts === $server->posts && 1 === Contract_Test_Writer::$apply, 'Repeated same-content notification cannot replay a completed CMS write or produce new receipts.' );

[ $store, $server, $request ] = wake_fixture();
$server->on_discovery = static function () use ( $request ) { wake_resign( $request ); Nova_Bridge_Suite_Posting_Delivery::ready( $request ); Nova_Bridge_Suite_Posting_Delivery::run_queued(); };
wake_run( $request );
delivery_check( 2 === $store->state['wake_sequence'] && 1 === $store->state['consumed_sequence'] && 1 === $store->claims && 1 === Contract_Test_Writer::$apply, 'A concurrent wake survives discovery save; recursive runner entry cannot create a second write.' );
wake_run( $request );
delivery_check( $store->state['wake_sequence'] === $store->state['consumed_sequence'] && 1 === Contract_Test_Writer::$apply, 'An explicitly supplied later notification consumes outstanding wake without repeating publication.' );

[ $store, $server, $request ] = wake_fixture(); $server->lose = 'publication_succeeded';
wake_run( $request ); $pending = $store->row['payload']['event_bytes']; $attempts = $store->row['attempts']; $due = $store->row['next_attempt'];
delivery_check( 'event_pending' === $store->row['phase'] && 'ready' === $store->row['state'] && $due > time(), 'Lost final receipt acknowledgement retains exact bytes and local back-off.' );
$diagnostic = get_option( Nova_Bridge_Suite_Posting_Delivery::LAST_RUN_OPTION );
delivery_check( $diagnostic['completed'] && false === $diagnostic['successful'] && 1 === $diagnostic['jobs_claimed'] && 'nova_posting_transport' === $diagnostic['last_error'] && $due === $diagnostic['last_job']['next_attempt'] && 'automatic_when_due' === $diagnostic['last_job']['recovery_action'], 'Retry diagnostics preserve safe error code and exact due time.' );
delivery_check( 'scheduled' === $diagnostic['follow_up'] && $due === $diagnostic['next_run_at'] && $due === $GLOBALS['wake_cron'][Nova_Bridge_Suite_Posting_Delivery::CRON_HOOK], 'A back-off retry gets one follow-up event at its due time, so it no longer waits for another wake.' );
wake_run( $request );
delivery_check( $attempts === $store->row['attempts'] && $due === $store->row['next_attempt'], 'A notification before the retry is due does not reset back-off or consume attempts.' );
$store->row['next_attempt'] = time() - 1; wake_run( $request );
delivery_check( 'complete' === $store->row['state'] && 1 === Contract_Test_Writer::$apply && 2 === count( array_filter( $server->posts, static function ( $bytes ) use ( $pending ) { return $bytes === $pending; } ) ), 'A later wake replays the final receipt byte-for-byte without another write.' );

[ $store, $server, $request ] = wake_fixture(); $server->lose = 'publication_succeeded';
Nova_Bridge_Suite_Posting_Delivery::initialize(); Nova_Bridge_Suite_Posting_Delivery::run_queued();
$pending = $store->row['payload']['event_bytes']; $store->row['next_attempt'] = time() - 1;
Nova_Bridge_Suite_Posting_Settings::$connection['token'] = 'rotated-synthetic-test-token';
Nova_Bridge_Suite_Posting_Settings::$connection['paused'] = true;
Nova_Bridge_Suite_Posting_Delivery::initialize(); Nova_Bridge_Suite_Posting_Delivery::run_queued();
delivery_check( 'complete' === $store->row['state'] && 1 === Contract_Test_Writer::$apply && 2 === count( array_filter( $server->posts, static function ( $bytes ) use ( $pending ) { return $bytes === $pending; } ) ), 'Explicit reconnect catch-up can clear an already accepted final receipt journal while new writes are paused.' );

[ $store, $server, $request ] = wake_fixture( [ 'paused' => true ] ); wake_run( $request );
delivery_check( 'accepted' === $store->row['phase'] && 0 === $store->claims && 0 === Contract_Test_Writer::$apply, 'Paused wake discovers work but never starts a new native write.' );
Nova_Bridge_Suite_Posting_Settings::$connection['paused'] = false; wake_run( $request );
delivery_check( 'complete' === $store->row['state'] && 1 === Contract_Test_Writer::$apply, 'A notification after unpausing processes the retained job.' );

[ $store, $server, $request ] = wake_fixture(); Contract_Test_Writer::$status = 'draft'; wake_run( $request );
delivery_check( 'complete' === $store->row['state'] && 'draft' === $store->row['payload']['result']['cms_post_status'] && 2 === count( $server->posts ), 'A verified draft immediately completes through the existing success receipt.' );
$posts = $server->posts; Contract_Test_Writer::$status = 'publish'; wake_run( $request );
delivery_check( $posts === $server->posts && 1 === Contract_Test_Writer::$apply, 'A later status change and duplicate wake cannot repeat a completed draft save or receipt.' );

[ $store, $server, $request ] = wake_fixture(); Contract_Test_Writer::$status = 'future'; Contract_Test_Writer::$verify_error = new WP_Error( 'fixture_verification_failed' );
Nova_Bridge_Suite_Posting_Delivery::initialize(); Nova_Bridge_Suite_Posting_Delivery::run_queued();
delivery_check( 'committed' === $store->row['phase'] && 1 === count( $server->posts ), 'Unverified scheduled save retains recovery evidence without a success receipt.' );
Contract_Test_Writer::$verify_error = null; $store->row['last_error'] = 'awaiting_publication'; $store->row['next_attempt'] = time() - 1;
Nova_Bridge_Suite_Posting_Settings::$connection['token'] = 'rotated-synthetic-test-token'; Nova_Bridge_Suite_Posting_Settings::$connection['paused'] = true;
Nova_Bridge_Suite_Posting_Delivery::initialize(); Nova_Bridge_Suite_Posting_Delivery::run_queued();
delivery_check( 'complete' === $store->row['state'] && 1 === Contract_Test_Writer::$apply && 2 === count( $server->posts ) && 'future' === $store->row['payload']['result']['cms_post_status'], 'Explicit reconnect after back-off completes a legacy awaiting-publication job while new writes are paused.' );

[ $store, $server, $request ] = wake_fixture(); $server->read_status = 401; wake_run( $request );
delivery_check( 'blocked' === $store->row['state'] && $store->state['suspended'], 'Authentication failure suspends discovery and retains the blocked job.' );
$diagnostic = get_option( Nova_Bridge_Suite_Posting_Delivery::LAST_RUN_OPTION );
delivery_check( false === $diagnostic['successful'] && 'authentication_required' === $diagnostic['last_job']['error_code'] && 'explicit_resume' === $diagnostic['last_job']['recovery_action'], 'Blocked diagnostics expose an explicit recovery requirement without storing response bodies.' );
delivery_check( 'blocked' === $diagnostic['follow_up'] && [] === $GLOBALS['wake_cron'], 'Suspended authentication schedules nothing; only an administrator continues.' );
$server->read_status = 200; $claims = $store->claims; wake_run( $request );
delivery_check( $claims === $store->claims && 'blocked' === $store->row['state'], 'Notification cannot reset auth suspension or resume a manually blocked job.' );
Nova_Bridge_Suite_Posting_Delivery::retry_discovery( $request ); Nova_Bridge_Suite_Posting_Delivery::run_queued();
delivery_check( ! $store->state['suspended'] && 'blocked' === $store->row['state'], 'Explicit access recheck invokes discovery but preserves manual block policy.' );
Nova_Bridge_Suite_Posting_Delivery::resume( $request ); Nova_Bridge_Suite_Posting_Delivery::run_queued();
delivery_check( 'complete' === $store->row['state'] && 1 === Contract_Test_Writer::$apply, 'Explicit blocked-job resume actually runs the retained phase without cron.' );

[ $store, $server, $request ] = wake_fixture(); $server->discovery_status = 503; wake_run( $request );
$due = $store->state['next_attempt']; $pages = $server->pages; $server->discovery_status = 200; wake_run( $request );
delivery_check( $due > time() && $due === $store->state['next_attempt'] && $pages === $server->pages, 'Repeated wake cannot bypass discovery back-off.' );
$store->state['next_attempt'] = time() - 1; wake_run( $request );
delivery_check( 'complete' === $store->row['state'] && 1 === Contract_Test_Writer::$apply, 'An explicitly supplied notification after back-off recovers failed discovery.' );

[ $store, $server, $request ] = wake_fixture();
$store->row = $GLOBALS['wake_fixture']['job']; $store->row['lease_until'] = time() + 300;
wake_run( $request );
delivery_check( 0 === $store->claims && 0 === Contract_Test_Writer::$apply, 'Another live lease prevents a concurrent notification from processing its job.' );
delivery_check( 0 === get_option( Nova_Bridge_Suite_Posting_Delivery::LAST_RUN_OPTION )['jobs_claimed'] && null === get_option( Nova_Bridge_Suite_Posting_Delivery::LAST_RUN_OPTION )['last_job'], 'An unclaimed live lease is not counted as processed work.' );
$store->row['lease_until'] = time() - 1; wake_run( $request );
delivery_check( 'complete' === $store->row['state'] && 1 === Contract_Test_Writer::$apply, 'An explicitly supplied later notification can recover an expired processing lease.' );

[ $store, $server, $request ] = wake_fixture(); $store->claim_error = true; wake_run( $request );
$diagnostic = get_option( Nova_Bridge_Suite_Posting_Delivery::LAST_RUN_OPTION );
delivery_check( 0 === $diagnostic['jobs_claimed'] && 'nova_posting_storage' === $diagnostic['last_error'] && false === $diagnostic['successful'] && 0 === Contract_Test_Writer::$apply, 'A failed claim is diagnosed without being counted or authorizing a native write.' );
[ $store, $server, $request ] = wake_fixture();
( new Nova_Bridge_Suite_Posting_Worker( Nova_Bridge_Suite_Posting_Settings::connection() ) )->run( static function () { throw new RuntimeException( 'Fixture diagnostic sink failure' ); } );
delivery_check( 'complete' === $store->row['state'] && 1 === Contract_Test_Writer::$apply, 'An observer failure cannot alter worker execution or native write count.' );
class Nova_Bridge_Suite_Stored_Layout_Writer extends Contract_Test_Writer {
    public static $cold_policy = true;
    public static $cold_plan = true;
    public static function policy( $snapshot, $configuration ) {
        if ( self::$cold_policy ) { self::$cold_policy = false; return new WP_Error( 'nova_wpml_permalink_warmup' ); }
        return Nova_Bridge_Suite_Mapping_Sync::frozen_policy( null, $snapshot, $configuration );
    }
    public static function plan( $snapshot, $config, $context ) {
        if ( self::$cold_plan ) { self::$cold_plan = false; return new WP_Error( 'nova_wpml_permalink_warmup' ); }
        return parent::plan( $snapshot, $config, $context );
    }
}
[ $store, $server, $request ] = wake_fixture();
$GLOBALS['wake_fixture']['configuration']['mode'] = 'stored_layout_v3';
wake_run( $request );
foreach ( [ 'policy', 'plan' ] as $boundary ) {
    $diagnostic = get_option( Nova_Bridge_Suite_Posting_Delivery::LAST_RUN_OPTION );
    delivery_check( 'continue' === $diagnostic['follow_up'] && 1 === $diagnostic['jobs_claimed'] && $diagnostic['successful'] && ! empty( $GLOBALS['wake_cron'] ), 'A cold ' . $boundary . ' ends this batch and schedules a fresh batch plus a cron backstop.' );
    delivery_check( 'ready' === $store->row['state'] && 'received' === $store->row['phase'] && 1 === count( $server->posts ) && 0 === Contract_Test_Writer::$apply, 'A yielded scan retains the receipt and performs no native write.' );
    $queued->setValue( null, true );
    Nova_Bridge_Suite_Posting_Delivery::run_queued();
}
delivery_check( 'complete' === $store->row['state'] && 2 === count( $server->posts ) && 1 === Contract_Test_Writer::$apply, 'Completing the exact scan produces one write and one publication receipt.' );
echo 'PASS ' . $checks . " webhook-driven worker checks.\n";

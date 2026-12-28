<?php
/** Wake -> batch -> follow-up: the queue is drained in bounded batches without further wakes. In-memory WordPress, queue and worker. */
define( 'ABSPATH', __DIR__ . '/' );
class WP_Error {
    private $code; private $data;
    public function __construct( $code, $message = '', $data = [] ) { $this->code = $code; $this->data = $data; }
    public function get_error_code() { return $this->code; }
    public function get_error_data() { return $this->data; }
}
class WP_REST_Response {
    public $data; public $status;
    public function __construct( $data, $status ) { $this->data = $data; $this->status = $status; }
    public function header( $name, $value ) {}
}
class Drain_Request {
    public $body = ''; public $headers = [];
    public function get_body() { return $this->body; }
    public function get_header( $name ) { return $this->headers[$name] ?? ''; }
    public function get_param( $name ) { return null; }
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function current_user_can( $cap ) { return true; }
function wp_doing_cron() { return 'cron' === ( $GLOBALS['request_type'] ?? '' ); }
function wp_doing_ajax() { return 'ajax' === ( $GLOBALS['request_type'] ?? '' ); }
function is_admin() { return in_array( $GLOBALS['request_type'] ?? '', [ 'admin', 'ajax' ], true ); }
function is_user_logged_in() { return true; }
function wp_date( $format, $timestamp ) { return gmdate( $format, $timestamp ); }
function get_option( $name, $default = false ) { return $GLOBALS['options'][$name] ?? $default; }
function wp_cache_delete( $key, $group ) {
    if ( 'nova_bridge_posting_continuation' === $key && ! empty( $GLOBALS['concurrent_consumption'] ) ) { unset( $GLOBALS['options'][$key] ); }
}
function update_option( $name, $value, $autoload = null ) {
    if ( 'nova_bridge_posting_continuation' === $name && ! empty( $GLOBALS['reject_token'] ) ) { return false; }
    if ( 0 === strpos( $name, 'nova_bridge_posting_wakes_' ) ) {
        if ( false !== $autoload ) { throw new RuntimeException( 'Replay markers cannot autoload.' ); }
        if ( ! empty( $GLOBALS['reject_marker'] ) ) { return false; }
    }
    $GLOBALS['options'][$name] = $value; return true;
}
function delete_option( $name ) { unset( $GLOBALS['options'][$name] ); return true; }
function add_action( $hook, $callback, ...$args ) { $GLOBALS['hooks'][$hook][] = $callback; }
function register_rest_route( $namespace, $path, $route ) { $GLOBALS['routes'][$path] = $route; }
function wp_next_scheduled( $hook ) { return $GLOBALS['cron'][$hook] ?? false; }
function wp_unschedule_event( $at, $hook ) {
    if ( $at !== wp_next_scheduled( $hook ) || ! empty( $GLOBALS['refuse_removal'] ) ) { return false; }
    unset( $GLOBALS['cron'][$hook] );
    return true;
}
function wp_schedule_single_event( $at, $hook ) {
    if ( ! empty( $GLOBALS['throw_cron'] ) ) { throw new RuntimeException( 'fixture scheduler exception' ); }
    if ( ! empty( $GLOBALS['reject_cron'] ) ) { return false; }
    $GLOBALS['cron'][$hook] = $at; return true;
}
function wp_clear_scheduled_hook( $hook ) {
    if ( isset( $GLOBALS['during_clear'] ) ) {
        $callback = $GLOBALS['during_clear']; unset( $GLOBALS['during_clear'] ); $callback();
    }
    unset( $GLOBALS['cron'][$hook] ); return 1;
}
function wp_get_scheduled_event( $hook ) { return isset( $GLOBALS['cron'][$hook] ) ? (object) [ 'timestamp' => $GLOBALS['cron'][$hook], 'schedule' => false ] : false; }
function rest_url( $path ) { return ( $GLOBALS['loopback_root'] ?? 'https://site.fixture.invalid/wp-json/' ) . $path; }
function apply_filters( $hook, $value ) { return $value; }
function wp_remote_post( $url, $args ) {
    $GLOBALS['loopbacks'][] = [ 'url' => $url, 'args' => $args ];
    if ( ! empty( $GLOBALS['throw_transport'] ) ) { throw new RuntimeException( 'sensitive-exception' ); }
    return $GLOBALS['transport_response'] ?? [];
}
class Nova_Bridge_Suite_Posting_Settings {
    public static $connection = [];
    public static function connection() { return self::$connection; }
}
class Nova_Bridge_Suite_Posting_Client { public function __construct( $connection ) {} }
class Nova_Bridge_Suite_Posting_Connection {
    public static $busy = false;
    public static function guard( callable $callback ) {
        if ( self::$busy ) { return new WP_Error( 'nova_posting_connection_busy', 'busy', [ 'status' => 409 ] ); }
        return $callback();
    }
    public static $switching = false;
    public static function switching( callable $callback, int $wait = 0 ) {
        if ( self::$switching ) { return new WP_Error( 'nova_posting_connection_busy', 'busy', [ 'status' => 409 ] ); }
        return $callback();
    }
}
/** The durable queue: one row per delivery. */
class Nova_Bridge_Suite_Posting_Jobs {
    public static $rows = []; public static $discovery = []; public static $paused_queries = [];
    public function lock( $key ) { return true; }
    public function unlock( $key ) {}
    public function install() { return true; }
    public function storage_exists() { return true; }
    public function summaries( $site ) { return []; }
    public function discovery_state( $site ) { return self::$discovery; }
    public function save_discovery_state( $site, $state ) { self::$discovery = $state; return true; }
    public function request_discovery( $site ) { ++self::$discovery['wake_sequence']; return true; }
    public static function claimable( array $row, bool $paused ): bool {
        return in_array( $row['state'], [ 'ready', 'running' ], true ) && ( ! $paused || in_array( $row['phase'], [ 'applying', 'committed', 'event_pending' ], true ) );
    }
    public function pending_work( $site, $paused ) {
        if ( isset( $GLOBALS['during_pending'] ) ) {
            $callback = $GLOBALS['during_pending']; unset( $GLOBALS['during_pending'] ); $callback();
        }
        self::$paused_queries[] = $paused; $now = time(); $due = 0; $next = null; $pending = 0;
        foreach ( self::$rows as $row ) {
            if ( ! self::claimable( $row, $paused ) ) { continue; }
            ++$pending; if ( $row['next_attempt'] <= $now && $row['lease_until'] < $now ) { ++$due; }
            $at = max( $row['next_attempt'], $row['lease_until'] + 1 ); $next = null === $next ? $at : min( $next, $at );
        }
        return [ 'pending' => $pending, 'due' => $due, 'next_due' => $next ];
    }
}
/** Same budget as the production worker: at most three deliveries per batch. */
class Nova_Bridge_Suite_Posting_Worker {
    public static $batches = []; public static $claim_nothing = false; public static $during = null;
    private $connection;
    public function __construct( $connection ) { $this->connection = $connection; }
    public function run( ?callable $observe = null ): void {
        if ( empty( $this->connection['enabled'] ) ) { return; }
        $state = &Nova_Bridge_Suite_Posting_Jobs::$discovery;
        if ( $state['next_attempt'] <= time() ) {
            $state['consumed_sequence'] = $state['wake_sequence']; $state['cycle_started'] = 0;
        }
        if ( self::$during ) { $during = self::$during; self::$during = null; $during(); }
        $done = [];
        foreach ( Nova_Bridge_Suite_Posting_Jobs::$rows as $id => &$row ) {
            if ( self::$claim_nothing || count( $done ) >= 3 ) { break; }
            if ( ! Nova_Bridge_Suite_Posting_Jobs::claimable( $row, ! empty( $this->connection['paused'] ) ) || $row['next_attempt'] > time() || $row['lease_until'] >= time() ) { continue; }
            $row['state'] = 'complete'; $done[] = $id;
            if ( $observe ) { $observe( [ 'jobs_claimed' => count( $done ), 'last_job' => [ 'id' => $id, 'state' => 'complete', 'phase' => 'committed' ] ] ); }
        }
        unset( $row );
        self::$batches[] = $done;
    }
}
require dirname( __DIR__ ) . '/includes/class-nova-bridge-suite-posting-protocol.php';
require dirname( __DIR__ ) . '/includes/class-nova-bridge-suite-posting-discovery.php';
require dirname( __DIR__ ) . '/includes/class-nova-bridge-suite-posting-delivery.php';
$checks = 0;
function drain_check( $condition, $message ) { ++$GLOBALS['checks']; if ( ! $condition ) { throw new RuntimeException( $message ); } }
const DRAIN_SITE = '11111111-1111-4111-8111-111111111111';
const DRAIN_SECRET = 'fixture-signing-secret';
function drain_reset( int $deliveries, array $patch = [] ): Drain_Request {
    unset( $GLOBALS['reject_cron'], $GLOBALS['reject_marker'], $GLOBALS['reject_token'], $GLOBALS['concurrent_consumption'], $GLOBALS['loopback_root'], $GLOBALS['transport_response'], $GLOBALS['throw_transport'] );
    $GLOBALS['options'] = [ Nova_Bridge_Suite_Posting_Delivery::SCHEMA_OPTION => Nova_Bridge_Suite_Posting_Delivery::SCHEMA_VERSION ];
    $GLOBALS['cron'] = []; $GLOBALS['loopbacks'] = []; $GLOBALS['hooks'] = []; $GLOBALS['routes'] = [];
    Nova_Bridge_Suite_Posting_Connection::$busy = false; Nova_Bridge_Suite_Posting_Connection::$switching = false;
    Nova_Bridge_Suite_Posting_Worker::$batches = []; Nova_Bridge_Suite_Posting_Worker::$claim_nothing = false; Nova_Bridge_Suite_Posting_Worker::$during = null;
    Nova_Bridge_Suite_Posting_Jobs::$paused_queries = [];
    Nova_Bridge_Suite_Posting_Jobs::$rows = [];
    for ( $i = 1; $i <= $deliveries; ++$i ) { Nova_Bridge_Suite_Posting_Jobs::$rows[ $i ] = [ 'state' => 'ready', 'phase' => 'accepted', 'next_attempt' => 0, 'lease_until' => 0 ]; }
    Nova_Bridge_Suite_Posting_Jobs::$discovery = [ 'cursor' => null, 'cycle_started' => 0, 'last_completed' => 0, 'next_attempt' => 0, 'consumed_sequence' => 0, 'wake_sequence' => 0, 'failures' => 0, 'last_error' => '', 'connection_key' => '', 'suspended' => false, 'auth_status' => 0 ];
    Nova_Bridge_Suite_Posting_Settings::$connection = array_merge( [ 'enabled' => true, 'paused' => false, 'site_id' => DRAIN_SITE, 'base_url' => 'https://posting.fixture.invalid', 'token' => 'fixture-token', 'webhook_secret' => DRAIN_SECRET ], $patch );
    $flag = new ReflectionProperty( Nova_Bridge_Suite_Posting_Delivery::class, 'hops' ); if ( PHP_VERSION_ID < 80100 ) { $flag->setAccessible( true ); } $flag->setValue( null, 0 );
    return drain_reset_request();
}
function drain_reset_request(): Drain_Request {
    $request = new Drain_Request();
    $request->body = json_encode( [ 'event' => 'content.ready', 'content_id' => '123', 'site' => DRAIN_SITE, 'version' => 1 ] );
    $timestamp = (string) time();
    $request->headers = [ 'x-nova-timestamp' => $timestamp, 'x-nova-signature' => 'sha256=' . hash_hmac( 'sha256', $timestamp . '.' . $request->body, DRAIN_SECRET ) ];
    return $request;
}
/** Deliver the newest loopback the way the web server would: a new request to /posting/continue, then its shutdown. */
function drain_follow_loopbacks( int $limit = 500 ): int {
    $hops = 0;
    while ( $GLOBALS['loopbacks'] && $hops < $limit ) {
        $call = array_pop( $GLOBALS['loopbacks'] ); $GLOBALS['loopbacks'] = [];
        $request = new Drain_Request(); $request->headers = [ 'x-nova-continue' => $call['args']['headers']['X-NOVA-Continue'] ];
        $answer = Nova_Bridge_Suite_Posting_Delivery::continue_run( $request );
        drain_check( ! is_wp_error( $answer ) && 202 === $answer->status, 'A continuation from this site is accepted.' );
        Nova_Bridge_Suite_Posting_Delivery::guarded_run_queued(); ++$hops;
    }
    return $hops;
}
function drain_done(): int { return count( array_filter( Nova_Bridge_Suite_Posting_Jobs::$rows, static function ( $row ) { return 'complete' === $row['state']; } ) ); }
function drain_last_run(): array { return get_option( Nova_Bridge_Suite_Posting_Delivery::LAST_RUN_OPTION ); }
$hook = Nova_Bridge_Suite_Posting_Delivery::CRON_HOOK;
function drain_fire_event(): void {
    // WordPress removes a single event before invoking its callback.
    unset( $GLOBALS['cron'][Nova_Bridge_Suite_Posting_Delivery::CRON_HOOK] );
    Nova_Bridge_Suite_Posting_Delivery::cron_run();
}

// 1. Ten ready deliveries and one wake: every delivery is written, three per request.
$request = drain_reset( 10 );
drain_check( 202 === Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request )->status, 'The wake is acknowledged.' );
Nova_Bridge_Suite_Posting_Delivery::guarded_run_queued();
drain_check( [ [ 1, 2, 3 ] ] === Nova_Bridge_Suite_Posting_Worker::$batches && 1 === count( $GLOBALS['loopbacks'] ), 'The first batch keeps its three-delivery budget and starts a continuation for the rest.' );
$loopback = $GLOBALS['loopbacks'][0];
drain_check( 'https://site.fixture.invalid/wp-json/nova-bridge/v1/posting/continue' === $loopback['url'] && true === $loopback['args']['sslverify'] && false === $loopback['args']['blocking'] && 0 === $loopback['args']['redirection'] && preg_match( '/^[a-f0-9]{64}$/', $loopback['args']['headers']['X-NOVA-Continue'] ), 'The continuation uses verified TLS, no redirects and a nonblocking request with a one-time token.' );
drain_check( ! isset( get_option( Nova_Bridge_Suite_Posting_Delivery::CONTINUE_OPTION )['token'] ) && hash( 'sha256', $loopback['args']['headers']['X-NOVA-Continue'] ) === get_option( Nova_Bridge_Suite_Posting_Delivery::CONTINUE_OPTION )['hash'], 'Only a hash of the continuation token is stored.' );
drain_check( 'continue' === drain_last_run()['follow_up'] && isset( $GLOBALS['cron'][$hook] ) && $GLOBALS['cron'][$hook] > time() + 60, 'A continuing chain keeps one backstop event in case the continuation never arrives.' );
$hops = drain_follow_loopbacks();
drain_check( 3 === $hops && [ [ 1, 2, 3 ], [ 4, 5, 6 ], [ 7, 8, 9 ], [ 10 ] ] === Nova_Bridge_Suite_Posting_Worker::$batches && 10 === drain_done(), 'Ten deliveries are written in batches of 3, 3, 3 and 1 after a single wake.' );
drain_check( 'idle' === drain_last_run()['follow_up'] && 4 === drain_last_run()['batch'] && [] === $GLOBALS['cron'] && [] === $GLOBALS['loopbacks'] && false === get_option( Nova_Bridge_Suite_Posting_Delivery::CONTINUE_OPTION ), 'The chain stops by itself once the queue is empty and leaves no event or token behind.' );

// 2. Continuation tokens are single-use, exact and short-lived.
$request = drain_reset( 4 );
Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request ); Nova_Bridge_Suite_Posting_Delivery::guarded_run_queued();
$token = $GLOBALS['loopbacks'][0]['args']['headers']['X-NOVA-Continue'];
$forged = new Drain_Request(); $forged->headers = [ 'x-nova-continue' => str_repeat( 'a', 64 ) ];
drain_check( 401 === Nova_Bridge_Suite_Posting_Delivery::continue_run( $forged )->get_error_data()['status'], 'A guessed continuation token is refused.' );
$forged->headers = [ 'x-nova-continue' => '' ];
drain_check( 401 === Nova_Bridge_Suite_Posting_Delivery::continue_run( $forged )->get_error_data()['status'], 'A request without a token is refused.' );
$GLOBALS['options'][Nova_Bridge_Suite_Posting_Delivery::CONTINUE_OPTION]['expires'] = time() - 1;
$late = new Drain_Request(); $late->headers = [ 'x-nova-continue' => $token ];
drain_check( 401 === Nova_Bridge_Suite_Posting_Delivery::continue_run( $late )->get_error_data()['status'], 'An expired continuation token is refused.' );
$GLOBALS['options'][Nova_Bridge_Suite_Posting_Delivery::CONTINUE_OPTION]['expires'] = time() + 60;
drain_check( 202 === Nova_Bridge_Suite_Posting_Delivery::continue_run( $late )->status, 'The real token is accepted once.' );
drain_check( 401 === Nova_Bridge_Suite_Posting_Delivery::continue_run( $late )->get_error_data()['status'], 'A replayed continuation token is refused.' );
Nova_Bridge_Suite_Posting_Delivery::guarded_run_queued();
drain_check( 4 === drain_done() && 'idle' === drain_last_run()['follow_up'], 'The accepted continuation ran the remaining delivery.' );

// 3. A wake that arrives while a batch holds the connection is recorded, not refused.
$request = drain_reset( 2 );
Nova_Bridge_Suite_Posting_Connection::$busy = true;
$answer = Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request );
drain_check( ! is_wp_error( $answer ) && 202 === $answer->status && 1 === Nova_Bridge_Suite_Posting_Jobs::$discovery['wake_sequence'], 'A wake during a running batch is answered 202 and recorded.' );
drain_check( isset( $GLOBALS['cron'][$hook] ) && $GLOBALS['cron'][$hook] <= time() + 60 && [] === Nova_Bridge_Suite_Posting_Worker::$batches, 'The recorded wake gets a backstop event within a minute and runs nothing in the refused request.' );
$request->body .= ' ';
drain_check( 401 === Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request )->get_error_data()['status'] && 1 === Nova_Bridge_Suite_Posting_Jobs::$discovery['wake_sequence'], 'A wake during a batch is still signature-checked before anything is recorded.' );
Nova_Bridge_Suite_Posting_Connection::$switching = true;
drain_check( 409 === Nova_Bridge_Suite_Posting_Delivery::guarded_ready( drain_reset_request() )->get_error_data()['status'] && 1 === Nova_Bridge_Suite_Posting_Jobs::$discovery['wake_sequence'], 'A wake during a connection switch is still refused, never recorded against the old connection.' );
Nova_Bridge_Suite_Posting_Connection::$switching = false;
Nova_Bridge_Suite_Posting_Connection::$busy = false;
Nova_Bridge_Suite_Posting_Delivery::cron_run();
drain_check( 2 === drain_done() && Nova_Bridge_Suite_Posting_Jobs::$discovery['consumed_sequence'] === Nova_Bridge_Suite_Posting_Jobs::$discovery['wake_sequence'] && [] === $GLOBALS['cron'], 'The backstop event consumes the recorded wake and drains the queue.' );
$request = drain_reset( 0 );
Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request );
Nova_Bridge_Suite_Posting_Connection::$busy = true; Nova_Bridge_Suite_Posting_Delivery::guarded_run_queued();
drain_check( isset( $GLOBALS['cron'][$hook] ) && [] === Nova_Bridge_Suite_Posting_Worker::$batches, 'A queued run that cannot get the connection leaves a backstop event instead of dropping the work.' );

// 4. A wake that arrives during the batch itself is picked up by the chain, not left for the next wake.
$request = drain_reset( 2 );
Nova_Bridge_Suite_Posting_Worker::$during = static function () { Nova_Bridge_Suite_Posting_Jobs::$rows[3] = [ 'state' => 'ready', 'phase' => 'accepted', 'next_attempt' => 0, 'lease_until' => 0 ]; ++Nova_Bridge_Suite_Posting_Jobs::$discovery['wake_sequence']; };
Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request ); Nova_Bridge_Suite_Posting_Delivery::guarded_run_queued();
drain_check( 'continue' === drain_last_run()['follow_up'], 'An unconsumed wake after a productive batch continues the chain.' );
drain_follow_loopbacks();
drain_check( 3 === drain_done() && 'idle' === drain_last_run()['follow_up'] && Nova_Bridge_Suite_Posting_Jobs::$discovery['consumed_sequence'] === Nova_Bridge_Suite_Posting_Jobs::$discovery['wake_sequence'], 'The next batch consumes that wake and writes its delivery.' );

// 5. Back-off retries run at their due time through the single event, not on the next wake.
$request = drain_reset( 1 );
$due = time() + 120; Nova_Bridge_Suite_Posting_Jobs::$rows[1]['next_attempt'] = $due;
Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request ); Nova_Bridge_Suite_Posting_Delivery::guarded_run_queued();
drain_check( 'scheduled' === drain_last_run()['follow_up'] && $due === drain_last_run()['next_run_at'] && $due === $GLOBALS['cron'][$hook] && [] === $GLOBALS['loopbacks'], 'A retry in back-off gets one event at exactly its due time and no continuation.' );
Nova_Bridge_Suite_Posting_Jobs::$rows[1]['next_attempt'] = time() - 1; Nova_Bridge_Suite_Posting_Delivery::cron_run();
drain_check( 1 === drain_done() && [] === $GLOBALS['cron'], 'The due event writes the retried delivery and clears itself.' );
$request = drain_reset( 2 );
$lease = time() + 200;
Nova_Bridge_Suite_Posting_Jobs::$rows[1]['lease_until'] = $lease; Nova_Bridge_Suite_Posting_Jobs::$rows[2]['next_attempt'] = time() + 900;
Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request ); Nova_Bridge_Suite_Posting_Delivery::guarded_run_queued();
drain_check( $GLOBALS['cron'][$hook] < $lease && 0 === drain_done(), 'The safety event stays in place until the first check.' );
drain_fire_event();
drain_check( $lease + 1 === $GLOBALS['cron'][$hook] && 0 === drain_done(), 'The early check respects both leases and schedules the next event right after the lease.' );

// 6. If continuations cannot reach the site, the backstop event drains the queue instead.
$request = drain_reset( 7 );
Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request ); Nova_Bridge_Suite_Posting_Delivery::guarded_run_queued();
$runs = 0;
while ( drain_done() < 7 && $runs < 10 ) { $GLOBALS['loopbacks'] = []; drain_check( isset( $GLOBALS['cron'][$hook] ), 'Every unfinished batch leaves a backstop event.' ); Nova_Bridge_Suite_Posting_Delivery::cron_run(); ++$runs; }
drain_check( 2 === $runs && 7 === drain_done() && [] === $GLOBALS['cron'], 'With every continuation lost, the backstop events alone finish all deliveries.' );

// 6a. Immediate failures and silent loopback loss are observable without disclosing transport data.
foreach ( [ 'http' => 'https_required', 'storage' => 'token_storage', 'throw' => 'transport_error', 'error' => 'transport_error', 'redirect' => 'http_error', 'lost' => 'callback_timeout' ] as $mode => $code ) {
    $request = drain_reset( 4 );
    if ( 'http' === $mode ) { $GLOBALS['loopback_root'] = 'http://site.fixture.invalid/wp-json/'; }
    if ( 'storage' === $mode ) { $GLOBALS['reject_token'] = true; }
    if ( 'throw' === $mode ) { $GLOBALS['throw_transport'] = true; }
    if ( 'error' === $mode ) { $GLOBALS['transport_response'] = new WP_Error( 'sensitive-code', 'sensitive-message' ); }
    if ( 'redirect' === $mode ) { $GLOBALS['transport_response'] = [ 'response' => [ 'code' => 302 ], 'body' => 'sensitive-body' ]; }
    Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request ); Nova_Bridge_Suite_Posting_Delivery::guarded_run_queued();
    drain_check( isset( $GLOBALS['cron'][$hook] ) && 3 === drain_done(), 'The first batch and cron fallback survive ' . $mode );
    if ( in_array( $mode, [ 'http', 'storage' ], true ) ) { drain_check( [] === $GLOBALS['loopbacks'], 'No token is sent for ' . $mode ); }
    if ( 'lost' === $mode ) {
        drain_check( null === Nova_Bridge_Suite_Posting_Delivery::status( $request )->data['last_continuation_failure'], 'Lack of a synchronous response alone is normal.' );
        $GLOBALS['options'][Nova_Bridge_Suite_Posting_Delivery::CONTINUE_OPTION]['expires'] = time() - 1;
    }
    Nova_Bridge_Suite_Posting_Delivery::cron_run();
    $data = Nova_Bridge_Suite_Posting_Delivery::status( $request )->data;
    $failure = $data['last_continuation_failure'];
    drain_check( 4 === drain_done() && [] === $GLOBALS['cron'] && [ 'code', 'at' ] === array_keys( $failure ) && $code === $failure['code'] && $failure['at'] > 0 && false === strpos( json_encode( $data ), 'sensitive-' ), 'Recovery preserves a safe failure code for ' . $mode );
    Nova_Bridge_Suite_Posting_Settings::$connection['token'] = 'rotated-fixture-token';
    drain_check( null === Nova_Bridge_Suite_Posting_Delivery::status( $request )->data['last_continuation_failure'], 'A different connection never sees old diagnostics.' );
}
foreach ( [ 'concurrent', 'rotated' ] as $mode ) {
    $request = drain_reset( 4 );
    Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request ); Nova_Bridge_Suite_Posting_Delivery::guarded_run_queued();
    $late = new Drain_Request();
    $late->headers = [ 'x-nova-continue' => $GLOBALS['loopbacks'][0]['args']['headers']['X-NOVA-Continue'] ];
    if ( 'concurrent' === $mode ) { $GLOBALS['concurrent_consumption'] = true; }
    else { Nova_Bridge_Suite_Posting_Settings::$connection['token'] = 'rotated-fixture-token'; }
    drain_check( 401 === Nova_Bridge_Suite_Posting_Delivery::continue_run( $late )->get_error_data()['status'] && ! Nova_Bridge_Suite_Posting_Delivery::has_queued_work() && isset( $GLOBALS['cron'][$hook] ), 'A ' . $mode . ' token cannot start another worker.' );
}

// 6b. Cache and scheduler failure cannot poison the next attempt.
$request = drain_reset( 1 );
Nova_Bridge_Suite_Posting_Connection::$busy = true;
$GLOBALS['reject_cron'] = true;
drain_check( 503 === Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request )->get_error_data()['status'] && ! Nova_Bridge_Suite_Posting_Delivery::has_queued_work(), 'Busy intake requests a retry if it cannot arrange recovery.' );
unset( $GLOBALS['reject_cron'] );
drain_check( 202 === Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request )->status && isset( $GLOBALS['cron'][$hook] ), 'The identical retry can still schedule recovery.' );
Nova_Bridge_Suite_Posting_Connection::$busy = false;
Nova_Bridge_Suite_Posting_Delivery::cron_run();
drain_check( 1 === drain_done(), 'Two discovery hints still publish once.' );
$request = drain_reset( 1 );
$GLOBALS['reject_marker'] = true;
Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request ); Nova_Bridge_Suite_Posting_Delivery::guarded_run_queued();
unset( $GLOBALS['reject_marker'] );
Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request ); Nova_Bridge_Suite_Posting_Delivery::guarded_run_queued();
Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request ); Nova_Bridge_Suite_Posting_Delivery::guarded_run_queued();
drain_check( 2 === Nova_Bridge_Suite_Posting_Jobs::$discovery['wake_sequence'] && [ [ 1 ], [] ] === Nova_Bridge_Suite_Posting_Worker::$batches, 'Marker failure favors delivery and the next successful marker coalesces retries.' );

// 6c. An idle batch is clearing the previous backstop just as a different signed event arrives.
$request = drain_reset( 1 );
Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request );
$other = clone $request;
$other->body = str_replace( '"123"', '"124"', $other->body );
$other->headers['x-nova-signature'] = 'sha256=' . hash_hmac( 'sha256', $other->headers['x-nova-timestamp'] . '.' . $other->body, DRAIN_SECRET );
$GLOBALS['during_clear'] = static function () use ( $other ) {
    Nova_Bridge_Suite_Posting_Connection::$busy = true;
    Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $other );
    Nova_Bridge_Suite_Posting_Connection::$busy = false;
};
Nova_Bridge_Suite_Posting_Delivery::guarded_run_queued();
Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request );
Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $other );
drain_check( 2 === Nova_Bridge_Suite_Posting_Jobs::$discovery['wake_sequence'] && isset( $GLOBALS['cron'][$hook] ) && ! Nova_Bridge_Suite_Posting_Delivery::has_queued_work(), 'Distinct, simultaneous signatures survive the idle cleanup race, including interleaved exact retries.' );
Nova_Bridge_Suite_Posting_Delivery::cron_run();
drain_check( 2 === Nova_Bridge_Suite_Posting_Jobs::$discovery['consumed_sequence'] && [] === $GLOBALS['cron'], 'The final hint is discoverable without any further notification.' );

// 6d. An unrelated long retry must not displace a wake arriving after the discovery snapshot.
foreach ( [ false, true ] as $stale ) {
    $request = drain_reset( 1 );
    $due = time() + 3600;
    Nova_Bridge_Suite_Posting_Jobs::$rows[1]['next_attempt'] = $due;
    Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request );
    $GLOBALS['during_pending'] = static function () use ( $other, $hook, $stale ) {
        $previous = $GLOBALS['cron'][$hook];
        Nova_Bridge_Suite_Posting_Connection::$busy = true;
        $response = Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $other );
        Nova_Bridge_Suite_Posting_Connection::$busy = false;
        drain_check( 202 === $response->status && $GLOBALS['cron'][$hook] <= time() + 60, 'Busy notification gets a prompt recovery event.' );
        if ( $stale ) { $GLOBALS['cron'][$hook] = $previous; } // Simulate the worker request's earlier cron cache.
    };
    Nova_Bridge_Suite_Posting_Delivery::guarded_run_queued();
    Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $other );
    drain_check( 2 === Nova_Bridge_Suite_Posting_Jobs::$discovery['wake_sequence'] && $GLOBALS['cron'][$hook] <= time() + 60, 'An exact retry preserves the earlier distinct wake and event.' );
    drain_fire_event();
    drain_check( 2 === Nova_Bridge_Suite_Posting_Jobs::$discovery['consumed_sequence'] && 0 === drain_done() && $due === $GLOBALS['cron'][$hook], 'Only the notification runs early. The unrelated job keeps its retry time.' );
}

// 6e. Preserve shutdown intake on hosts that reject new WP-Cron events.
foreach ( [ 'reject_cron', 'throw_cron' ] as $failure ) {
    $request = drain_reset( 1 );
    $GLOBALS[$failure] = true;
    $response = Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request );
    Nova_Bridge_Suite_Posting_Delivery::guarded_run_queued();
    unset( $GLOBALS[$failure] );
    drain_check( 202 === $response->status && 1 === drain_done() && [] === $GLOBALS['cron'], 'A durable idle wake still runs at shutdown after ' . $failure );
}
foreach ( [ 'replay', 'maintenance' ] as $repair ) {
    $request = drain_reset( 1 );
    $due = time() + 90;
    Nova_Bridge_Suite_Posting_Jobs::$rows[1]['next_attempt'] = $due;
    $GLOBALS['options'][Nova_Bridge_Suite_Posting_Delivery::BOOTSTRAP_OPTION] = Nova_Bridge_Suite_Posting_Delivery::bootstrap_key( Nova_Bridge_Suite_Posting_Settings::$connection );
    Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request );
    $GLOBALS['reject_cron'] = true;
    Nova_Bridge_Suite_Posting_Delivery::guarded_run_queued();
    unset( $GLOBALS['reject_cron'] );
    $record = drain_last_run();
    drain_check( [] === $GLOBALS['cron'] && 'unscheduled' === $record['follow_up'] && null === $record['next_run_at'] && ! $record['successful'] && 'nova_posting_schedule_failed' === $record['last_error'], 'Failed replacement and restoration never report a scheduled event at epoch zero.' );
    if ( 'replay' === $repair ) { Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request ); }
    else { Nova_Bridge_Suite_Posting_Delivery::guarded_initialize(); }
    Nova_Bridge_Suite_Posting_Delivery::guarded_run_queued();
    drain_check( 1 === Nova_Bridge_Suite_Posting_Jobs::$discovery['wake_sequence'] && 0 === drain_done() && $GLOBALS['cron'][$hook] <= $due, 'The next ' . $repair . ' repairs missing recovery without a new discovery wake.' );
    Nova_Bridge_Suite_Posting_Jobs::$rows[1]['next_attempt'] = 0;
    drain_fire_event();
    drain_check( 1 === drain_done() && [] === $GLOBALS['cron'], 'Recovered event drains and releases the backstop.' );
}

// 6f. A site with neither HTTPS loopbacks nor a working cron scheduler.
$request = drain_reset( 8 );
$GLOBALS['loopback_root'] = 'http://site.fixture.invalid/wp-json/';
$GLOBALS['options'][Nova_Bridge_Suite_Posting_Delivery::BOOTSTRAP_OPTION] = Nova_Bridge_Suite_Posting_Delivery::bootstrap_key( Nova_Bridge_Suite_Posting_Settings::$connection );
$due = time() + 3600;
Nova_Bridge_Suite_Posting_Jobs::$rows[8]['next_attempt'] = $due;
Nova_Bridge_Suite_Posting_Delivery::bootstrap();
Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request );
Nova_Bridge_Suite_Posting_Delivery::shutdown_run_queued();
$visit = static function ( $type ) {
    $GLOBALS['request_type'] = $type;
    foreach ( [ 'wp_loaded', 'shutdown' ] as $action ) {
        foreach ( $GLOBALS['hooks'][$action] as $callback ) { $callback(); }
    }
};
$GLOBALS['cron'][$hook] = time() - 60;
$visit( 'admin' );
drain_check( 3 === drain_done() && [] === $GLOBALS['loopbacks'], 'A recently due event still belongs to the scheduler. No continuation may cross HTTP.' );
$overdue = time() - 181;
$GLOBALS['cron'][$hook] = $overdue;
foreach ( [ 'visitor', 'ajax', 'cron' ] as $type ) { $visit( $type ); }
$GLOBALS['refuse_removal'] = true;
$visit( 'admin' );
unset( $GLOBALS['refuse_removal'] );
drain_check( 3 === drain_done() && $overdue === $GLOBALS['cron'][$hook], 'No visitor, AJAX, cron bootstrap or failed event removal can start another worker.' );
$visit( 'admin' );
$visit( 'admin' );
drain_check( 6 === drain_done() && $GLOBALS['cron'][$hook] > time(), 'A maintenance visit retires the overdue event and runs one bounded batch with fresh recovery.' );
$GLOBALS['cron'][$hook] = $overdue;
$visit( 'admin' );
drain_check( 7 === drain_done() && [] === $GLOBALS['loopbacks'], 'Another stalled event releases the final due delivery without sending any HTTP tokens.' );
$GLOBALS['cron'][$hook] = $overdue;
$visit( 'admin' );
$visit( 'admin' );
drain_check( 3 === count( Nova_Bridge_Suite_Posting_Worker::$batches ) && $due === $GLOBALS['cron'][$hook] && 1 === Nova_Bridge_Suite_Posting_Jobs::$discovery['wake_sequence'], 'A future retry is re-armed without another worker or a discovery poll.' );
unset( $GLOBALS['request_type'] );

// 6g. An exact signed retry can rescue stranded work within the signature window.
foreach ( [ 'late', 'missing', 'busy', 'suspended', 'leased', 'retry_after', 'lost_shutdown' ] as $mode ) {
    $request = drain_reset( 7 );
    $GLOBALS['loopback_root'] = 'http://site.fixture.invalid/wp-json/';
    Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request );
    if ( 'lost_shutdown' === $mode ) {
        $flag = new ReflectionProperty( Nova_Bridge_Suite_Posting_Delivery::class, 'run_queued' );
        if ( PHP_VERSION_ID < 80100 ) { $flag->setAccessible( true ); }
        $flag->setValue( null, false );
        unset( $GLOBALS['cron'][$hook] );
    } else {
        Nova_Bridge_Suite_Posting_Delivery::shutdown_run_queued();
        $GLOBALS['cron'][$hook] = time() - 10;
        Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request );
        drain_check( ! Nova_Bridge_Suite_Posting_Delivery::has_queued_work(), 'An exact retry gives the scheduler a chance to process an event that just came due.' );
        $GLOBALS['cron'][$hook] = time() - 61;
        $GLOBALS['options'][Nova_Bridge_Suite_Posting_Delivery::LAST_RUN_OPTION]['started_at'] = time() - 241;
    }
    if ( 'missing' === $mode ) { unset( $GLOBALS['cron'][$hook] ); }
    if ( 'busy' === $mode ) { Nova_Bridge_Suite_Posting_Connection::$busy = true; }
    if ( 'suspended' === $mode ) {
        Nova_Bridge_Suite_Posting_Jobs::$discovery['suspended'] = true;
        Nova_Bridge_Suite_Posting_Jobs::$discovery['auth_status'] = 401;
    }
    $due = time() + 600;
    if ( 'leased' === $mode ) {
        foreach ( Nova_Bridge_Suite_Posting_Jobs::$rows as $id => $row ) { Nova_Bridge_Suite_Posting_Jobs::$rows[$id]['lease_until'] = $due - 1; }
    }
    if ( 'retry_after' === $mode ) {
        Nova_Bridge_Suite_Posting_Jobs::$rows = array_slice( Nova_Bridge_Suite_Posting_Jobs::$rows, 0, 3, true );
        Nova_Bridge_Suite_Posting_Jobs::$discovery['cycle_started'] = time() - 300;
        Nova_Bridge_Suite_Posting_Jobs::$discovery['next_attempt'] = $due;
    }
    $bad = clone $request;
    $bad->body .= ' ';
    drain_check( 401 === Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $bad )->get_error_data()['status'] && ! Nova_Bridge_Suite_Posting_Delivery::has_queued_work(), 'An invalid signature cannot intervene in stalled delivery.' );
    $result = Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request );
    drain_check( 202 === $result->status && 1 === Nova_Bridge_Suite_Posting_Jobs::$discovery['wake_sequence'] && ( 'lost_shutdown' === $mode ? 0 : 3 ) === drain_done(), 'The duplicate neither wakes discovery again nor executes in the response path.' );
    Nova_Bridge_Suite_Posting_Delivery::shutdown_run_queued();
    if ( in_array( $mode, [ 'late', 'missing', 'lost_shutdown' ], true ) ) {
        Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request );
        Nova_Bridge_Suite_Posting_Delivery::shutdown_run_queued();
        drain_check( ( 'lost_shutdown' === $mode ? 3 : 6 ) === drain_done() && $GLOBALS['cron'][$hook] > time() && [] === $GLOBALS['loopbacks'], 'A verified retry rescues exactly one stranded batch without insecure HTTP or another immediate run.' );
    } else {
        drain_check( 1 === count( Nova_Bridge_Suite_Posting_Worker::$batches ), 'Recovery honors ' . $mode );
        if ( 'busy' === $mode ) { drain_check( $GLOBALS['cron'][$hook] < time(), 'A busy connection retains its event.' ); }
        elseif ( 'suspended' === $mode ) { drain_check( [] === $GLOBALS['cron'] && Nova_Bridge_Suite_Posting_Jobs::$discovery['suspended'], 'An authentication suspension requires explicit recovery.' ); }
        else { drain_check( $due === $GLOBALS['cron'][$hook], 'The replacement event honors the exact future retry or lease.' ); }
    }
}

// If the original HTTPS loopback never arrived, a verified retry preserves the diagnostic, too.
$request = drain_reset( 4 );
Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request );
Nova_Bridge_Suite_Posting_Delivery::shutdown_run_queued();
$GLOBALS['loopbacks'] = [];
$GLOBALS['options'][Nova_Bridge_Suite_Posting_Delivery::CONTINUE_OPTION]['expires'] = time() - 120;
$GLOBALS['cron'][$hook] = time() - 61;
Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request );
Nova_Bridge_Suite_Posting_Delivery::shutdown_run_queued();
$status = Nova_Bridge_Suite_Posting_Delivery::status( $request )->data;
drain_check( 4 === drain_done() && 'callback_timeout' === $status['last_continuation_failure']['code'] && [] === $GLOBALS['cron'], 'A missed HTTPS callback and a stalled cron event recover without losing the diagnostic.' );

// 6h. Bound storage per site and preserve new hints under sustained load.
$request = drain_reset( 0 );
Nova_Bridge_Suite_Posting_Connection::$busy = true;
$stamp = (string) ( time() + 295 );
for ( $i = 1; $i <= 2200; ++$i ) {
    $request->body = json_encode( [ 'event' => 'content.ready', 'content_id' => (string) $i, 'site' => DRAIN_SITE, 'version' => 1 ] );
    $request->headers = [ 'x-nova-timestamp' => $stamp, 'x-nova-signature' => 'sha256=' . hash_hmac( 'sha256', $stamp . '.' . $request->body, DRAIN_SECRET ) ];
    Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request );
}
Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request );
$buckets = array_filter( $GLOBALS['options'], static function ( $key ) { return 0 === strpos( $key, 'nova_bridge_posting_wakes_' ); }, ARRAY_FILTER_USE_KEY );
$encoded = json_encode( $buckets );
drain_check( 2200 === Nova_Bridge_Suite_Posting_Jobs::$discovery['wake_sequence'] && 16 === count( $buckets ) && max( array_map( 'count', $buckets ) ) <= 128, 'High volume keeps bounded non-autoloaded options and accepts distinct notifications.' );
drain_check( false === strpos( $encoded, DRAIN_SECRET ) && false === strpos( $encoded, 'fixture-token' ) && false === strpos( $encoded, 'content_id' ) && false === strpos( $encoded, 'sha256=' ) && [ (int) $stamp + 300 ] === array_values( array_unique( array_merge( ...array_values( $buckets ) ) ) ), 'Only hashes and expirations are retained through the full signed timestamp window, including forward clock skew.' );

// 7. A batch that makes no progress never spins; the chain is bounded.
$request = drain_reset( 5 );
Nova_Bridge_Suite_Posting_Worker::$claim_nothing = true;
Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request ); Nova_Bridge_Suite_Posting_Delivery::guarded_run_queued();
drain_check( [] === $GLOBALS['loopbacks'] && 'scheduled' === drain_last_run()['follow_up'] && $GLOBALS['cron'][$hook] <= time() + 60, 'Due work that a batch could not claim waits a minute for the backstop instead of looping.' );
$request = drain_reset( 3 * Nova_Bridge_Suite_Posting_Delivery::MAX_HOPS + 9 );
Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request ); Nova_Bridge_Suite_Posting_Delivery::guarded_run_queued();
$hops = drain_follow_loopbacks();
drain_check( Nova_Bridge_Suite_Posting_Delivery::MAX_HOPS - 1 === $hops && Nova_Bridge_Suite_Posting_Delivery::MAX_HOPS === drain_last_run()['batch'] && 'scheduled' === drain_last_run()['follow_up'] && $GLOBALS['cron'][$hook] <= time() + 60, 'A long chain hands over to the backstop after its bounded number of batches.' );
Nova_Bridge_Suite_Posting_Delivery::cron_run(); drain_follow_loopbacks();
drain_check( 3 * Nova_Bridge_Suite_Posting_Delivery::MAX_HOPS + 9 === drain_done() && 'idle' === drain_last_run()['follow_up'], 'The backstop starts a fresh chain that finishes the queue.' );

// 8. Pause, suspension and disabling are respected.
$request = drain_reset( 2, [ 'paused' => true ] );
Nova_Bridge_Suite_Posting_Jobs::$rows[2]['phase'] = 'event_pending';
Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request ); Nova_Bridge_Suite_Posting_Delivery::guarded_run_queued();
drain_check( 'complete' === Nova_Bridge_Suite_Posting_Jobs::$rows[2]['state'] && 'ready' === Nova_Bridge_Suite_Posting_Jobs::$rows[1]['state'] && 'idle' === drain_last_run()['follow_up'] && [ true ] === Nova_Bridge_Suite_Posting_Jobs::$paused_queries, 'A paused connection only finishes work already in the CMS and does not wait on new writes.' );
$request = drain_reset( 3 );
Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request );
Nova_Bridge_Suite_Posting_Worker::$during = static function () { Nova_Bridge_Suite_Posting_Jobs::$discovery['suspended'] = true; Nova_Bridge_Suite_Posting_Jobs::$discovery['auth_status'] = 401; };
Nova_Bridge_Suite_Posting_Delivery::guarded_run_queued();
drain_check( 'blocked' === drain_last_run()['follow_up'] && [] === $GLOBALS['cron'] && [] === $GLOBALS['loopbacks'], 'Rejected credentials stop the chain; an administrator has to recheck access.' );
$request = drain_reset( 6 );
Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request );
Nova_Bridge_Suite_Posting_Worker::$during = static function () { Nova_Bridge_Suite_Posting_Jobs::$discovery['suspended'] = true; Nova_Bridge_Suite_Posting_Jobs::$discovery['auth_status'] = 403; };
Nova_Bridge_Suite_Posting_Delivery::guarded_run_queued();
drain_check( 'idle' === drain_last_run()['follow_up'] && [ true ] === Nova_Bridge_Suite_Posting_Jobs::$paused_queries, 'An ineligible site only counts work that already reached the CMS.' );
$request = drain_reset( 6 );
Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request );
Nova_Bridge_Suite_Posting_Worker::$during = static function () { Nova_Bridge_Suite_Posting_Settings::$connection['enabled'] = false; };
Nova_Bridge_Suite_Posting_Delivery::guarded_run_queued();
drain_check( 'idle' === drain_last_run()['follow_up'] && [] === $GLOBALS['cron'] && [] === $GLOBALS['loopbacks'], 'Disabling the connection ends the chain and clears the event.' );

// 9. Discovery that is still paging or backing off is followed up, too.
$request = drain_reset( 0 );
Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request );
$due = time() + 300;
Nova_Bridge_Suite_Posting_Worker::$during = static function () use ( $due ) { Nova_Bridge_Suite_Posting_Jobs::$discovery['next_attempt'] = $due; ++Nova_Bridge_Suite_Posting_Jobs::$discovery['wake_sequence']; };
Nova_Bridge_Suite_Posting_Delivery::guarded_run_queued();
drain_check( 'scheduled' === drain_last_run()['follow_up'] && $GLOBALS['cron'][$hook] < $due, 'Discovery back-off retains the earlier wake event.' );
drain_fire_event();
drain_check( 'scheduled' === drain_last_run()['follow_up'] && $due === $GLOBALS['cron'][$hook], 'A wake held back by discovery back-off runs when the back-off ends.' );

// 10. Status, routes and the upgrade path.
$request = drain_reset( 1 );
$due = time() + 600; Nova_Bridge_Suite_Posting_Jobs::$rows[1]['next_attempt'] = $due;
Nova_Bridge_Suite_Posting_Delivery::guarded_ready( $request ); Nova_Bridge_Suite_Posting_Delivery::guarded_run_queued();
drain_fire_event();
drain_check( gmdate( 'c', $due ) === Nova_Bridge_Suite_Posting_Delivery::status( $request )->data['next_scheduled'], 'Administrator status shows when the next batch is due.' );
Nova_Bridge_Suite_Posting_Delivery::register_routes();
drain_check( 'POST' === $GLOBALS['routes']['/posting/continue']['methods'] && '__return_true' === $GLOBALS['routes']['/posting/continue']['permission_callback'], 'The continuation route is public and authenticated by its one-time token.' );
$GLOBALS['options'][Nova_Bridge_Suite_Posting_Delivery::BOOTSTRAP_OPTION] = hash( 'sha256', 'unchanged' );
Nova_Bridge_Suite_Posting_Delivery::initialize();
drain_check( $due === $GLOBALS['cron'][$hook], 'Ordinary page loads keep the single follow-up event.' );
echo 'PASS ' . $checks . " batch follow-up checks.\n";

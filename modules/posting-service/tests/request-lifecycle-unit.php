<?php
/** Real WordPress hook ordering. All storage, locks, network and publishing are in memory. */
define( 'ABSPATH', __DIR__ . '/' );
require getenv( 'NOVA_WP_CORE_FIXTURE' ) . '/plugin.php';
require getenv( 'NOVA_WP_CORE_FIXTURE' ) . '/class-wp-error.php';
use Nova_Bridge_Suite_Posting_Delivery as Delivery;
use Nova_Bridge_Suite_Owned_CPT_Sync as Profiles;

function check_request( $ok, $reason ) { if ( ! $ok ) { throw new RuntimeException( $reason ); } }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function wp_doing_cron() { return 'cron' === $GLOBALS['context']; }
function is_admin() { return in_array( $GLOBALS['context'], [ 'administrator', 'editor', 'ajax' ], true ); }
function wp_doing_ajax() { return 'ajax' === $GLOBALS['context']; }
function current_user_can( $cap ) { return empty( $GLOBALS['no_permission'] ) && 'editor' !== $GLOBALS['context'] && 'manage_options' === $cap; }
function wp_json_encode( $value ) { return json_encode( $value ); }
function wp_cache_delete( $key, $group ) { $GLOBALS['calls'][] = 'evict:' . $key; }
function get_option( $key, $default = false ) { $GLOBALS['calls'][] = 'get:' . $key; return $GLOBALS['options'][$key] ?? $default; }
function update_option( $key, $value, $autoload ) { $GLOBALS['calls'][] = 'set:' . $key; $GLOBALS['options'][$key] = $value; }
function delete_option( $key ) { $GLOBALS['calls'][] = 'delete:' . $key; unset( $GLOBALS['options'][$key] ); }
function wp_next_scheduled( $hook ) { $GLOBALS['calls'][] = 'schedule'; return $GLOBALS['event'] ?? false; }
function wp_schedule_single_event( $time, $hook ) {
    $GLOBALS['calls'][] = 'backstop';
    if ( isset( $GLOBALS['event'] ) ) { $GLOBALS['event'] = $time; }
    return true;
}
function wp_unschedule_event( $time, $hook ) {
    if ( $time !== ( $GLOBALS['event'] ?? null ) ) { return false; }
    $GLOBALS['calls'][] = 'retire';
    $GLOBALS['event'] = false;
    return true;
}
function rest_get_server() {
    $GLOBALS['calls'][] = 'rest';
    if ( ! empty( $GLOBALS['interrupt_profile'] ) ) { throw new Error( 'private-profile-detail' ); }
}
function register_rest_route( $namespace, $path, $route ) { $GLOBALS['routes'][$path] = $route['callback']; }

class WP_REST_Response {
    public $status;
    public function __construct( $data, $status ) { $this->status = $status; }
    public function header( $name, $value ) {}
}
class Lifecycle_Request {
    public $headers = [];
    public function get_header( $key ) { return $this->headers[$key] ?? ''; }
    public function get_param( $key ) { return 1; }
    public function get_body() { return '{"event":"content.ready","content_id":"1","site":"fixture","version":1}'; }
}
class Nova_Bridge_Suite_Posting_Settings {
    const OPTION = 'fixture_connection';
    public static $value = [ 'enabled' => true, 'base_url' => 'https://example.test', 'site_id' => 'fixture', 'webhook_secret' => 'fixture-secret' ];
    public static function connection() { $GLOBALS['calls'][] = 'settings'; return self::$value; }
}
class Nova_Bridge_Suite_Posting_Jobs {
    public function install() { $GLOBALS['calls'][] = 'install'; return true; }
    public function resume( $id, $site ) { $GLOBALS['calls'][] = 'resume'; return true; }
    public function lock( $name, $wait = 0 ) {
        $GLOBALS['calls'][] = 'lock:' . $name;
        return ( $GLOBALS['busy'] ?? '' ) === $name ? new WP_Error( 'busy' ) : true;
    }
    public function unlock( $name ) { $GLOBALS['calls'][] = 'unlock:' . $name; }
    public function request_discovery( $site ) { $GLOBALS['calls'][] = 'wake'; return true; }
    public function discovery_state( $site ) { return []; }
    public function pending_work( $site, $paused ) { return [ 'due' => (int) ! empty( $GLOBALS['pending'] ), 'next_due' => null ]; }
}
class Nova_Bridge_Suite_Posting_Client {}
class Nova_Bridge_Suite_Posting_Worker {
    public function run() {
        $GLOBALS['calls'][] = 'worker';
        if ( ! empty( $GLOBALS['interrupt_batch'] ) ) { throw new Error( 'private-worker-detail' ); }
    }
}
foreach ( [ 'posting-connection', 'posting-discovery', 'posting-delivery', 'owned-cpt-sync' ] as $part ) {
    require_once dirname( __DIR__ ) . '/includes/class-nova-bridge-suite-' . $part . '.php';
}

function request_start( string $context ): void {
    global $wp_filter, $wp_actions, $calls, $routes;
    $wp_filter = $wp_actions = $calls = $routes = [];
    $attempt = new ReflectionProperty( Delivery::class, 'schema_attempted' );
    if ( PHP_VERSION_ID < 80100 ) { $attempt->setAccessible( true ); }
    $attempt->setValue( null, null );
    $GLOBALS['context'] = $context;
    Delivery::bootstrap();
    Profiles::bootstrap();
    if ( 'alternate-cron' === $context ) {
        add_action( 'wp_loaded', static function () { do_action( Delivery::CRON_HOOK ); }, 20 );
    }
    do_action( 'init' );
    check_request( ! in_array( 'lock:connection', $calls, true ), 'Wait for late post type registration before checking member eligibility.' );
    do_action( 'wp_loaded' );
}
function check_batch( string $context ): void {
    global $calls;
    do_action( 'shutdown' );
    $counts = array_count_values( $calls );
    check_request( 1 === ( $counts['rest'] ?? 0 ) && 1 === ( $counts['worker'] ?? 0 ), $context . ' needs exactly one profile refresh and batch.' );
    check_request( 1 === ( $counts['unlock:connection-authoring'] ?? 0 )
        && array_search( 'unlock:connection-authoring', $calls, true ) < array_search( 'worker', $calls, true )
        && in_array( 'evict:' . Nova_Bridge_Suite_Posting_Settings::OPTION, $calls, true ) && ! in_array( 'evict:alloptions', $calls, true ), $context . ' refresh precedes publication without evicting the shared autoloaded options.' );
}

$options = [ Delivery::SCHEMA_OPTION => Delivery::SCHEMA_VERSION ];
request_start( 'administrator' );
check_batch( 'First setup' );
check_request( isset( $options[Delivery::BOOTSTRAP_OPTION] ), 'Setup must record the active connection.' );
foreach ( [ 'unchanged', 'rotated', 'disabled' ] as $mode ) {
    if ( 'rotated' === $mode ) { Nova_Bridge_Suite_Posting_Settings::$value['token'] = 'rotated'; }
    if ( 'disabled' === $mode ) { Nova_Bridge_Suite_Posting_Settings::$value['enabled'] = false; }
    foreach ( [ 'frontend', 'editor', 'ajax', 'store-api' ] as $context ) {
        request_start( $context );
        if ( 'store-api' === $context ) { do_action( 'rest_api_init' ); }
        do_action( 'shutdown' );
        check_request( [] === $calls, $mode . ' ' . $context . ' touched delivery or profiles: ' . implode( ', ', $calls ) );
    }
}
Nova_Bridge_Suite_Posting_Settings::$value['enabled'] = true;
request_start( 'cron' );
check_batch( 'Configuration change on cron' );
request_start( 'cron' );
do_action( 'shutdown' );
check_request( ! in_array( 'worker', $calls, true ), 'An unchanged cron request must not poll.' );
request_start( 'cron' );
do_action( Delivery::CRON_HOOK );
check_batch( 'Scheduled recovery' );
request_start( 'alternate-cron' );
check_batch( 'Alternate scheduler during wp_loaded' );

$request = new Lifecycle_Request();
request_start( 'rest' );
do_action( 'rest_api_init' );
check_request( 401 === call_user_func( $routes['/posting/ready'], $request )->get_error_data()['status'], 'Invalid wake denied.' );
check_request( 401 === call_user_func( $routes['/posting/continue'], $request )->get_error_data()['status'], 'Invalid continuation denied.' );
do_action( 'shutdown' );
check_request( ! array_intersect( [ 'rest', 'wake', 'worker', 'lock:connection-authoring', 'lock:connection', 'lock:connection-switch', 'lock:continuation', 'evict:alloptions' ], $calls ), 'Bad input cannot lock delivery, evict caches, synchronize profiles or publish.' );

request_start( 'rest' );
do_action( 'rest_api_init' );
$timestamp = (string) time();
$request->headers = [ 'x-nova-timestamp' => $timestamp, 'x-nova-signature' => 'sha256=' . hash_hmac( 'sha256', $timestamp . '.' . $request->get_body(), 'fixture-secret' ) ];
check_request( 202 === call_user_func( $routes['/posting/ready'], $request )->status, 'Signed wake accepted.' );
check_batch( 'Signed wake' );

request_start( 'rest' );
do_action( 'rest_api_init' );
$token = str_repeat( 'a', 64 );
$options[Delivery::SCHEMA_OPTION] = Delivery::SCHEMA_VERSION - 1;
$request->headers = [ 'x-nova-continue' => $token ];
$options[Delivery::CONTINUE_OPTION] = [ 'hash' => hash( 'sha256', $token ), 'expires' => time() + 60 ];
check_request( 202 === call_user_func( $routes['/posting/continue'], $request )->status, 'Continuation accepted.' );
check_batch( 'Continuation' );
check_request( in_array( 'install', $calls, true ) && array_search( 'install', $calls, true ) < array_search( 'worker', $calls, true ), 'Upgrade before draining a continuation.' );

request_start( 'rest' );
do_action( 'rest_api_init' );
$options[Delivery::SCHEMA_OPTION] = Delivery::SCHEMA_VERSION - 1;
$busy = 'schema';
check_request( 503 === Delivery::guarded_resume( $request )->get_error_data()['status'] && ! in_array( 'resume', $calls, true ), 'No resume on unavailable storage.' );
unset( $busy );
request_start( 'rest' );
do_action( 'rest_api_init' );
$options[Delivery::SCHEMA_OPTION] = Delivery::SCHEMA_VERSION;
check_request( 200 === Delivery::guarded_resume( $request )->status, 'Administrator can resume with healthy storage.' );
check_batch( 'Administrative retry' );

request_start( 'rest' );
do_action( 'rest_api_init' );
$interrupt_batch = true;
check_request( 200 === Delivery::guarded_resume( $request )->status, 'A response is available before the failing worker starts.' );
add_action( 'shutdown', static function () { $GLOBALS['calls'][] = 'after-worker'; }, 30 );
ob_start();
do_action( 'shutdown' );
$shutdown_output = ob_get_clean();
unset( $interrupt_batch );
$interrupted = $options[Delivery::LAST_RUN_OPTION];
check_request( '' === $shutdown_output && in_array( 'after-worker', $calls, true ) && ! Delivery::has_queued_work(), 'A worker error cannot append to the response or prevent later shutdown callbacks.' );
check_request( 'interrupted' === $interrupted['state'] && ! $interrupted['completed'] && false === $interrupted['successful'] && 'runner_exception' === $interrupted['last_error'] && false === strpos( json_encode( $interrupted ), 'private-worker-detail' ), 'Shutdown records a sanitized interruption.' );
check_request( 'scheduled' === $interrupted['follow_up'] && $interrupted['next_run_at'] >= time() && $interrupted['next_run_at'] <= time() + 60 && in_array( 'backstop', $calls, true ) && end( $calls ) === 'after-worker', 'The interrupted batch schedules recovery before returning to WordPress.' );

request_start( 'rest' );
do_action( 'rest_api_init' );
$interrupt_profile = true;
check_request( 200 === Delivery::guarded_resume( $request )->status, 'Queue a delivery before a failed profile refresh.' );
add_action( 'shutdown', static function () { $GLOBALS['calls'][] = 'after-profile'; }, 30 );
ob_start();
check_batch( 'Interrupted profile refresh' );
$output = ob_get_clean();
unset( $interrupt_profile );
check_request( '' === $output && 'after-profile' === end( $calls ), 'A throwing profile hook releases its lock and cannot interrupt later callbacks or append to the response.' );

request_start( 'cron' );
$interrupt_batch = true;
add_action( Delivery::CRON_HOOK, static function () { $GLOBALS['calls'][] = 'after-cron'; }, 30 );
do_action( Delivery::CRON_HOOK );
unset( $interrupt_batch );
check_request( 'interrupted' === $options[Delivery::LAST_RUN_OPTION]['state'] && in_array( 'backstop', $calls, true ) && 'after-cron' === end( $calls ), 'A failing scheduled worker arranges recovery and lets subsequent cron callbacks run.' );

// Only an authenticated dashboard Heartbeat may help, and only after returning its response.
$event = time() - 70;
$pending = true;
foreach ( [ 'anonymous', 'editor', 'front', 'post' ] as $mode ) {
    request_start( 'ajax' );
    $no_permission = 'editor' === $mode;
    do_action( 'anonymous' === $mode ? 'heartbeat_nopriv_tick' : 'heartbeat_tick', [], in_array( $mode, [ 'post', 'front' ], true ) ? $mode : 'dashboard' );
    do_action( 'shutdown' );
    check_request( [] === $calls, 'No scheduler access from a ' . $mode . ' Heartbeat.' );
}
unset( $no_permission );
foreach ( [ false, time() + 180, time() - 15 ] as $event ) {
    request_start( 'ajax' );
    do_action( 'heartbeat_tick', [], 'dashboard' );
    check_request( [] === $calls, 'The dashboard Heartbeat itself performs no queue work.' );
    do_action( 'shutdown' );
    check_request( [ 'schedule' ] === $calls, 'Healthy or idle dashboards never touch a lock, journal or delivery option.' );
}
$event = time() - 70;
request_start( 'ajax' );
do_action( 'heartbeat_tick', [], 'dashboard' );
check_request( [] === $calls && ! Delivery::has_queued_work(), 'Even for a late event, the Heartbeat response comes first.' );
check_batch( 'Stalled dashboard recovery' );
check_request( 1 === array_count_values( $calls )['retire'] && ! in_array( 'wake', $calls, true ) && $event > time(), 'One overdue event is retired and replaced without incrementing discovery.' );
request_start( 'ajax' );
do_action( 'heartbeat_tick', [], 'dashboard' );
do_action( 'shutdown' );
check_request( [ 'schedule' ] === $calls, 'Repeated dashboard ticks leave a fresh event alone.' );
unset( $event, $pending );

define( 'WP_CLI', true );
request_start( 'cli' );
check_request( in_array( 'lock:connection', $calls, true ) && in_array( 'rest', $calls, true ), 'CLI schedulers keep maintenance.' );
echo "PASS delivery and profile request lifecycle\n";

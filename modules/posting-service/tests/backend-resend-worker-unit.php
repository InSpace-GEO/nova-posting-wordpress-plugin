<?php
/** Real client/worker with deterministic HTTP, journal and CMS boundaries. No DB/network. */
require __DIR__ . '/delivery-unit.php';
$checks = 0;
const REPLACEMENT_ATTEMPT = '00000000-0000-4000-8000-000000000099';
function get_option( $key, $default = false ) { return 'home' === $key ? 'https://native.fixture.invalid' : ( $GLOBALS['worker_options'][$key] ?? $default ); }
function home_url( $path = '/' ) { return get_option( 'home' ) . $path; }

foreach ( [ 'publication_failed', 'publication_succeeded' ] as $kind ) {
    [ $job, $store, $server, $worker ] = delivery_fixture();
    Contract_Test_Writer::$plan_error = 'publication_failed' === $kind;
    $server->lose = $kind; $old = $worker->process( $job );
    $pending = $old['payload']['event_bytes']; $posts = count( $server->posts );
    Contract_Test_Writer::$plan_error = false; $server->attempt = REPLACEMENT_ATTEMPT;
    $next = $worker->process( delivery_resume( $old ) );
    delivery_check( 'complete' === $next['state'] && 1 === Contract_Test_Writer::$apply, 'Replacement completes without duplicating native publication.' );
    delivery_check( $pending === $next['payload']['prior_attempts'][0]['event_bytes'], 'Rejected/pending old receipt bytes remain exact history.' );
    foreach ( array_slice( $server->posts, $posts ) as $bytes ) {
        delivery_check( json_decode( $bytes, true )['attempt_id'] === REPLACEMENT_ATTEMPT && $bytes !== $pending, 'Only the current attempt receives new receipts.' );
    }
}
foreach ( [ 'accepted', 'applying', 'event_pending' ] as $phase ) {
    [ $job, $store, $server, $worker ] = delivery_fixture();
    if ( 'applying' === $phase ) { Contract_Test_Writer::$crash = true; $job = $worker->process( $job ); }
    if ( 'event_pending' === $phase ) { $server->lose = 'publication_succeeded'; $job = $worker->process( $job ); }
    $posts = $server->posts; $writes = Contract_Test_Writer::$apply; $history = $job['payload']; $server->read_status = 410;
    $retired = $worker->process( delivery_resume( $job ) );
    delivery_check( 'complete' === $retired['state'] && 'superseded' === $retired['phase'], 'HTTP 410 retires ' . $phase . ' work.' );
    delivery_check( $posts === $server->posts && $writes === Contract_Test_Writer::$apply, 'Retirement neither posts stale receipts nor starts a native write.' );
    foreach ( [ 'plan', 'result', 'event_bytes' ] as $key ) { if ( isset( $history[$key] ) ) { delivery_check( $retired['payload'][$key] === $history[$key], 'Retirement preserves ' . $key . '.' ); } }
    $calls = $server->calls; $worker->process( delivery_resume( $retired ) );
    delivery_check( $calls === $server->calls, 'A retired job remains terminal on accidental replay.' );
}

class Handover_Writer extends Contract_Test_Writer {
    public static $after_plan; public static $after_apply;
    public static function plan( $snapshot, $configuration, $context ) {
        $plan = parent::plan( $snapshot, $configuration, $context );
        if ( self::$after_plan ) { $fn = self::$after_plan; self::$after_plan = null; $fn(); }
        return $plan;
    }
    public static function apply( $plan, $operation ) {
        $result = parent::apply( $plan, $operation );
        if ( self::$after_apply ) { $fn = self::$after_apply; self::$after_apply = null; $fn(); }
        return $result;
    }
}
function handover_worker( $fixture, $store, $server, $writer = 'Handover_Writer' ) {
    $GLOBALS['server'] = $server;
    return new Nova_Bridge_Suite_Posting_Worker( $fixture['connection'], $store, new Nova_Bridge_Suite_Posting_Client( $fixture['connection'] ),
        static function () use ( $fixture ) { return $fixture['configuration']; }, $writer,
        static function () { return [ 'reference' => [ 'reference_type' => 'post', 'reference_id' => 77 ], 'routing' => [ 'operation' => 'update', 'publication' => 'publish' ] ]; } );
}
foreach ( [ 'after_plan', 'after_apply' ] as $boundary ) {
    Contract_Test_Writer::reset(); $fixture = nova_contract_fixture(); $store = new Contract_Test_Store(); $server = new Contract_Test_Server( $fixture );
    $worker = handover_worker( $fixture, $store, $server );
    Handover_Writer::$$boundary = static function () use ( $server ) { $server->attempt = REPLACEMENT_ATTEMPT; };
    $next = $worker->process( $fixture['job'] );
    delivery_check( 'ready' === $next['state'] && 'validated' === $next['phase'], 'Changed authority at ' . $boundary . ' yields to the replacement.' );
    delivery_check( Contract_Test_Writer::$apply === ( 'after_plan' === $boundary ? 0 : 1 ), 'The final boundary prevents an obsolete write.' );
    if ( 'after_plan' === $boundary ) { Contract_Test_Writer::$recover_value = [ 'state' => 'not_committed', 'no_native_commit' => true, 'safe_to_apply' => true ]; }
    $next = $worker->process( delivery_resume( $next ) );
    delivery_check( 'complete' === $next['state'] && 1 === Contract_Test_Writer::$apply, 'Replacement reconciles or applies once at ' . $boundary . '.' );
    delivery_check( json_decode( end( $server->posts ), true )['attempt_id'] === REPLACEMENT_ATTEMPT, 'Only current authority gets final success.' );
}

class Rejected_Old_Receipt_Server extends Contract_Test_Server {
    public $replaced = false;
    public function request( $url, $args ) {
        if ( 'POST' === $args['method'] && ! $this->replaced ) { $this->replaced = true; $this->attempt = REPLACEMENT_ATTEMPT; return self::reply( 409, '{"error":{"code":"conflict"}}' ); }
        return parent::request( $url, $args );
    }
}
Contract_Test_Writer::reset(); $fixture = nova_contract_fixture(); $store = new Contract_Test_Store(); $server = new Rejected_Old_Receipt_Server( $fixture );
$worker = handover_worker( $fixture, $store, $server ); $next = $worker->process( $fixture['job'] );
delivery_check( 'ready' === $next['state'] && REPLACEMENT_ATTEMPT === $next['payload']['attempt_id'], 'A callback race rechecks authority and schedules replacement instead of blocking.' );
$next = $worker->process( delivery_resume( $next ) );
delivery_check( 'complete' === $next['state'] && 1 === Contract_Test_Writer::$apply, 'A rejected old callback cannot strand new work.' );

class Predecessor_Store extends Contract_Test_Store {
    public $previous = []; public $retired = []; public $deny_publication = false;
    public function predecessors( $job, $snapshot ) { return $this->previous; }
    public function retire_predecessor( $job, $evidence ) { $this->retired[] = [ $job, $evidence ]; $this->previous = []; return true; }
    public function lock( $key ) { return $this->deny_publication && 0 === strpos( $key, 'publication:' ) ? new WP_Error( 'busy' ) : parent::lock( $key ); }
}
class Previous_Delivery_Server extends Contract_Test_Server {
    public $previous_id; public $previous_status = 410;
    public function request( $url, $args ) {
        if ( strpos( $url, '/deliveries/' . $this->previous_id ) !== false ) { return self::reply( $this->previous_status, '{}' ); }
        return parent::request( $url, $args );
    }
}
foreach ( [ 'planned', 'superseded', 'applying', 'ambiguous', 'prior_attempt' ] as $phase ) {
    Contract_Test_Writer::reset();
    $fixture = nova_contract_fixture(); $store = new Predecessor_Store(); $server = new Previous_Delivery_Server( $fixture );
    $previous = $fixture['job']; $previous['id'] = 123;
    $previous['phase'] = 'ambiguous' === $phase ? 'superseded' : ( 'prior_attempt' === $phase ? 'planned' : $phase );
    $previous['payload']['content'] = $fixture['snapshot'];
    $previous['payload']['content']['version_number']--;
    $previous['payload']['content']['publication_status'] = 'draft';
    $previous['payload']['discovery']['id'] = $server->previous_id = '99999999-9999-4999-8999-999999999999';
    $previous['payload']['native_writer'] = 'fixed_mapping';
    $previous['payload']['context'] = [ 'target_post_id' => 77, 'desired_status' => 'draft' ];
    $previous['payload']['plan'] = [ 'context' => $previous['payload']['context'] ];
    if ( 'superseded' === $phase ) { $previous['payload']['retired'] = [ 'phase' => 'planned' ]; }
    if ( 'prior_attempt' === $phase ) { $previous['payload']['prior_attempts'] = [ [ 'phase' => 'applying' ] ]; }
    $store->previous = [ $previous ];
    $next = handover_worker( $fixture, $store, $server )->process( $fixture['job'] );
    $safe = in_array( $phase, [ 'planned', 'superseded' ], true );
    delivery_check( $safe === ( 'complete' === $next['state'] ) && ! Contract_Test_Writer::$recover && (int) $safe === Contract_Test_Writer::$apply,
        'Only untouched retired plans can yield to the new live update: ' . $phase );
    delivery_check( $safe ? ! empty( $store->retired[0][1]['no_native_commit'] ) : ! $store->retired, 'Retain evidence for ambiguous predecessors.' );
}
foreach ( [ 'retired', 'still_active', 'unknown_native' ] as $case ) {
    Contract_Test_Writer::reset(); $fixture = nova_contract_fixture(); $store = new Predecessor_Store(); $server = new Previous_Delivery_Server( $fixture );
    $previous = $fixture['job']; $previous['id'] = 123; $previous['payload']['content'] = $fixture['snapshot'];
    $previous['payload']['content']['version_number'] = $fixture['snapshot']['version_number'] - 1;
    $previous['payload']['discovery']['id'] = $server->previous_id = '99999999-9999-4999-8999-999999999999';
    $previous['payload']['plan'] = [ 'context' => [ 'target_post_id' => 77 ] ];
    $previous['payload']['pending_event'] = [ 'kind' => 'publication_failed' ]; $store->previous = [ $previous ];
    if ( 'still_active' === $case ) { $server->previous_status = 200; }
    if ( 'unknown_native' === $case ) { Contract_Test_Writer::$recover_value = new WP_Error( 'unknown' ); }
    $worker = handover_worker( $fixture, $store, $server ); $next = $worker->process( $fixture['job'] );
    delivery_check( ( 'retired' === $case ) === ( 'complete' === $next['state'] ), 'Newer-version handover requires retired authority and native proof: ' . $case );
    delivery_check( Contract_Test_Writer::$apply === ( 'retired' === $case ? 1 : 0 ), 'No competing/unreconciled native write: ' . $case );
    if ( 'unknown_native' === $case ) {
        $detail = $next['payload']['predecessor_error_detail'] ?? '';
        delivery_check( 'blocked' === $next['state'] && 'previous_native_unreconciled' === $next['last_error'] && false !== strpos( $detail, 'unknown' ) && false !== strpos( $detail, 'v' . $previous['version'] ), 'Show why the earlier delivery could not be reconciled.' );
        delivery_check( ! array_key_exists( 'native_error_detail', $next['payload'] ), 'The shown reason does not mark this delivery as started.' );
    }
    if ( 'retired' === $case ) { delivery_check( $store->retired[0][0]['payload']['pending_event'] === $previous['payload']['pending_event'], 'Prior pending receipt survives as history, not an outgoing event.' ); }
}
foreach ( [ 'different_url', 'same_url', 'same_url_alias', 'same_locale', 'fixed_target' ] as $case ) {
    Contract_Test_Writer::reset();
    $snapshot = nova_contract_fixture()['snapshot'];
    $snapshot['language'] = 'fr-FR';
    $snapshot['url'] = 'https://native.fixture.invalid/fr/article/';
    $fixture = nova_contract_fixture( [ 'content' => $snapshot ] );
    $fixture['configuration']['mode'] = 'fixed_target' === $case ? 'fixed_mapping' : 'stored_layout_v3';
    $store = new Predecessor_Store();
    $server = new Contract_Test_Server( $fixture );
    $other = $fixture['snapshot'];
    $other['content_item_id'] = '999';
    $other['language'] = 'same_locale' === $case ? 'FR_fr' : 'nl-NL';
    $other['url'] = 'same_url' === $case ? rtrim( $other['url'], '/' ) : 'https://native.fixture.invalid/artikel/';
    if ( 'same_url_alias' === $case ) { $other['url'] = 'https://www.native.fixture.invalid/fr/article/'; }
    $store->previous = [ [ 'site_id' => $fixture['job']['site_id'], 'phase' => 'event_pending', 'payload' => [ 'content' => $other, 'native_writer' => 'stored_layout_v3', 'pending_event' => [ 'kind' => 'publication_succeeded' ] ] ] ];
    $next = handover_worker( $fixture, $store, $server )->process( $fixture['job'] );
    if ( 'different_url' === $case ) {
        delivery_check( 'complete' === $next['state'] && 1 === Contract_Test_Writer::$apply && [] === $store->retired, 'Independent translations sharing a URL ID can proceed while the sibling remains unfinished.' );
    } else {
        delivery_check( 'other_mutation_unreconciled' === $next['last_error'] && 0 === Contract_Test_Writer::$apply, 'Keep an unfinished conflict for ' . $case );
    }
}
Contract_Test_Writer::reset(); $fixture = nova_contract_fixture(); $store = new Predecessor_Store(); $store->deny_publication = true; $server = new Contract_Test_Server( $fixture );
$worker = handover_worker( $fixture, $store, $server ); $next = $worker->process( $fixture['job'] );
delivery_check( 'target_busy' === $next['last_error'] && 0 === Contract_Test_Writer::$apply && [] === $server->posts, 'The common URL lock serializes old/new deliveries before effects.' );
echo "Backend resend worker checks: $checks passed.\n";

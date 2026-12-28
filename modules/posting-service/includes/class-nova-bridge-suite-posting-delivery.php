<?php
/** Signed ready-event intake and administrator delivery recovery. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once __DIR__ . '/class-nova-bridge-suite-option-journal.php';

final class Nova_Bridge_Suite_Posting_Delivery {
    public const CRON_HOOK = 'nova_bridge_posting_drain';
    public const MAX_EVENT_BYTES = 16384;
    public const CLOCK_SKEW_SECONDS = 300;
    public const SCHEMA_OPTION = 'nova_bridge_posting_schema_version';
    public const SCHEMA_VERSION = 4;
    public const BOOTSTRAP_OPTION = 'nova_bridge_posting_webhook_bootstrap';
    public const LAST_RUN_OPTION = 'nova_bridge_posting_last_run';
    public const CONTINUE_OPTION = 'nova_bridge_posting_continuation';
    private const CONTINUE_FAILURE = 'nova_bridge_posting_continuation_failure';
    private const CONTINUE_ERRORS = [ 'https_required', 'token_storage', 'transport_error', 'http_error', 'callback_timeout' ];
    private const REPLAY_PREFIX = 'nova_bridge_posting_wakes_';
    private const REPLAY_LIMIT = 128; // Per hash prefix, across 16 non-autoloaded options.
    /** Consecutive self-started batches before the chain hands over to the cron safety net. */
    public const MAX_HOPS = 50;
    private const CONTINUE_TTL = 120;
    private const BACKSTOP_SECONDS = 180;
    private const STALLED_SECONDS = 60;
    private const SAFE_ERRORS = [ 'authentication_required', 'site_ineligible', 'remote_identity_conflict', 'native_commit_reconciliation', 'worker_interrupted', 'target_busy', 'journal_unavailable', 'paused', 'retry_after_out_of_bounds', 'verification_result_invalid', 'mutation_result_unverified', 'other_mutation_unreconciled', 'journal_phase_invalid', 'journal_size', 'nova_posting_transport', 'nova_posting_storage', 'nova_posting_journal', 'nova_posting_journal_size', 'nova_writer_recovery_drift', 'discovery_site', 'discovery_storage', 'discovery_unavailable', 'site_disabled', 'runner_exception', 'nova_wpml_permalink_warmup', 'nova_wpml_permalink_cache_unavailable', 'nova_wpml_permalink_cache_unavailable_retry_limit' ];
    private static $schema_attempted = null;
    private static $run_queued = false;
    private static $running = false;
    private static $continue = false;
    private static $hops = 0;

    public static function bootstrap(): void {
        add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
        // Evaluate dedicated members after all init priorities have registered their post types.
        add_action( 'wp_loaded', static function () {
            if ( self::maintenance_request() ) { self::guarded_initialize(); }
        }, 1 );
        add_action( 'shutdown', [ __CLASS__, 'shutdown_run_queued' ], 20 );
        add_action( self::CRON_HOOK, [ __CLASS__, 'cron_run' ] );
        // Core only fires heartbeat_tick for logged-in requests after checking the nonce.
        // Leave the response and editor autosaves alone. Reuse an existing dashboard tick.
        add_action( 'heartbeat_tick', static function ( $response, $screen = '' ) {
            if ( 'dashboard' !== $screen || ! wp_doing_ajax() || ! is_admin() || ! current_user_can( 'manage_options' ) ) { return; }
            add_action( 'shutdown', [ __CLASS__, 'dashboard_recovery' ], 18 );
        }, 10, 2 );
    }

    /** Catch changed configuration without touching the connection lock or options cache on storefront requests. */
    public static function maintenance_request(): bool {
        return wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI )
            || ( is_admin() && ! wp_doing_ajax() && current_user_can( 'manage_options' ) );
    }

    public static function has_queued_work(): bool { return self::$run_queued; }

    /** A temporary blog switch does not load that site's deployment configuration. */
    private static function in_configured_site(): bool {
        return ! defined( 'NOVA_POSTING_CONFIG_BLOG_ID' ) || NOVA_POSTING_CONFIG_BLOG_ID === get_current_blog_id();
    }

    /** A delivery failure must not abort unrelated WordPress shutdown or cron callbacks. */
    public static function shutdown_run_queued(): void {
        try {
            self::guarded_run_queued();
        } catch ( Throwable $ignored ) {
            self::$run_queued = false;
            self::$continue = false;
            // run_queued records batch failures. Cover exceptions before the batch starts, too.
            try { self::schedule_backstop( time() + self::STALLED_SECONDS ); } catch ( Throwable $ignored ) {}
            try { error_log( 'NOVA delivery interrupted (runner_exception).' ); } catch ( Throwable $ignored ) {}
        }
    }

    // Keep the connection lock for the entire discovery/native-write/receipt batch.
    // All public entry points refresh settings under the same lock as the switch.
    public static function guarded_initialize(): void { Nova_Bridge_Suite_Posting_Connection::guard( [ __CLASS__, 'initialize' ] ); }
    public static function guarded_run_queued(): void {
        if ( ! self::$run_queued || ! self::in_configured_site() ) { return; }
        $ran = Nova_Bridge_Suite_Posting_Connection::guard( static function () {
            // A continuation can be the first request after an upgrade.
            if ( ! empty( Nova_Bridge_Suite_Posting_Settings::connection()['enabled'] ) && ! self::ensure_schema() ) {
                return new WP_Error( 'nova_posting_storage', 'Discovery storage is unavailable.' );
            }
            self::run_queued();
        } );
        // Another batch holds the connection; its own follow-up continues the queue. The
        // backstop also covers temporarily unavailable storage.
        if ( is_wp_error( $ran ) ) { self::schedule_backstop( time() + self::STALLED_SECONDS ); return; }
        // Start the next batch only after this request released the connection lock.
        if ( self::$continue ) { self::$continue = false; self::dispatch_continuation(); }
    }
    /** Reject invalid requests before taking locks. The settings may change while we wait. */
    public static function guarded_ready( $request ) {
        $raw = (string) $request->get_body();
        $stamp = (string) $request->get_header( 'x-nova-timestamp' );
        $signature = (string) $request->get_header( 'x-nova-signature' );
        $event = self::authenticate( $raw, $stamp, $signature, Nova_Bridge_Suite_Posting_Settings::connection() );
        if ( is_wp_error( $event ) ) { return $event; }
        // Use the same lock order as a connection save. Both busy and idle intake pass here.
        return Nova_Bridge_Suite_Posting_Connection::switching( static function () use ( $raw, $stamp, $signature ) {
            $connection = Nova_Bridge_Suite_Posting_Settings::connection();
            $verified = self::authenticate( $raw, $stamp, $signature, $connection );
            if ( is_wp_error( $verified ) ) { return $verified; }
            if ( empty( $connection['enabled'] ) ) { return new WP_Error( 'nova_posting_disabled', 'Delivery intake is disabled.', [ 'status' => 503 ] ); }
            return self::accept_wake( $connection, $stamp, $signature );
        }, 1 );
    }
    public static function guarded_status( $request ) { return Nova_Bridge_Suite_Posting_Connection::guard( static function () use ( $request ) { return self::status( $request ); } ); }
    public static function guarded_resume( $request ) { return Nova_Bridge_Suite_Posting_Connection::guard( static function () use ( $request ) { return self::resume( $request ); } ); }
    public static function guarded_retry_discovery( $request ) { return Nova_Bridge_Suite_Posting_Connection::guard( static function () use ( $request ) { return self::retry_discovery( $request ); } ); }

    /** Keep this compatible with the marker written before managed destinations were recorded. */
    public static function bootstrap_key( array $connection ): string {
        return hash( 'sha256', wp_json_encode( [ 'webhook-runner-v1', $connection['base_url'] ?? '', $connection['site_id'] ?? '', $connection['token'] ?? '', $connection['webhook_secret'] ?? '', ! empty( $connection['paused'] ), (int) ( $connection['actor_user_id'] ?? 0 ), (int) ( $connection['author_user_id'] ?? $connection['actor_user_id'] ?? 0 ) ] ) );
    }

    /** One catch-up per effective connection; ordinary requests never poll for deliveries. */
    public static function initialize(): void {
        // Never interpret missing credentials in a switched context as a disconnection.
        if ( ! self::in_configured_site() ) { return; }
        // Releases before 1.3.3 used a recurring drain. Only the single follow-up event remains.
        $legacy = function_exists( 'wp_get_scheduled_event' ) ? wp_get_scheduled_event( self::CRON_HOOK ) : false;
        if ( $legacy && false !== $legacy->schedule ) { wp_clear_scheduled_hook( self::CRON_HOOK ); }
        $connection = Nova_Bridge_Suite_Posting_Settings::connection();
        if ( empty( $connection['enabled'] ) ) {
            // A deployment rollback may restore the last verified legacy destination.
            if ( empty( $connection['pending_destination'] ) ) { delete_option( self::BOOTSTRAP_OPTION ); }
            if ( wp_next_scheduled( self::CRON_HOOK ) ) { wp_clear_scheduled_hook( self::CRON_HOOK ); }
            return;
        }
        if ( empty( $connection['managed_destination'] ) && ( defined( 'NOVA_POSTING_SERVICE_URL' ) || defined( 'NOVA_POSTING_SITE_ID' ) ) ) {
            Nova_Bridge_Suite_Posting_Connection::remember_managed_destination();
        }
        if ( ! self::ensure_schema() ) { return; }
        $key = self::bootstrap_key( $connection );
        if ( get_option( self::BOOTSTRAP_OPTION, '' ) === $key ) {
            self::recover_follow_up();
            return;
        }
        $store = new Nova_Bridge_Suite_Posting_Jobs();
        if ( is_wp_error( $store->lock( 'webhook-bootstrap' ) ) ) { return; }
        try {
            if ( get_option( self::BOOTSTRAP_OPTION, '' ) === $key ) { return; }
            if ( is_wp_error( ( new Nova_Bridge_Suite_Posting_Discovery( $connection, $store ) )->wake() ) ) { return; }
            update_option( self::BOOTSTRAP_OPTION, $key, false );
            self::queue_run();
        } finally { $store->unlock( 'webhook-bootstrap' ); }
    }

    private static function unfinished_run(): bool {
        $last = get_option( self::LAST_RUN_OPTION, [] );
        return 'running' === ( $last['state'] ?? '' ) || in_array( $last['follow_up'] ?? '', [ 'scheduled', 'unscheduled', 'continue' ], true );
    }

    public static function dashboard_recovery(): void {
        try {
            // A healthy or idle dashboard needs only a check of the core schedule.
            $event = wp_next_scheduled( self::CRON_HOOK );
            if ( $event && (int) $event + self::STALLED_SECONDS < time() ) {
                self::guarded_recovery( false );
            }
        } catch ( Throwable $ignored ) { /* Keep the remaining shutdown hooks running. */ }
    }

    /** A dashboard tick or a verified retry can take over an overdue event without a new wake. */
    private static function guarded_recovery( bool $retry ): void {
        if ( self::$run_queued || self::$running || ! self::in_configured_site() ) { return; }
        $result = Nova_Bridge_Suite_Posting_Connection::guard( static function () use ( $retry ) {
            if ( ! self::schema_ready() || empty( Nova_Bridge_Suite_Posting_Settings::connection()['enabled'] ) ) { return; }
            // A worker or scheduled run may have consumed this event while we waited.
            if ( ! $retry && ! wp_next_scheduled( self::CRON_HOOK ) ) { return; }
            self::recover_follow_up( true );
        } );
        if ( $retry && is_wp_error( $result ) && ! wp_next_scheduled( self::CRON_HOOK ) ) {
            self::schedule_backstop( time() + self::STALLED_SECONDS );
        }
    }

    /** Under the connection lock, recover a missing event or an apparently stalled scheduler. */
    private static function recover_follow_up( bool $opportunistic = false ): void {
        if ( self::$run_queued ) { return; }
        $event = wp_next_scheduled( self::CRON_HOOK );
        if ( $event ) {
            // A signed retry has only five minutes in total, including the initial
            // three-minute recovery delay. Allow a minute for ordinary cron first.
            $grace = $opportunistic ? self::STALLED_SECONDS : self::BACKSTOP_SECONDS;
            if ( (int) $event + $grace >= time() || ( ! $opportunistic && ( wp_doing_cron() || ! self::maintenance_request() ) ) ) { return; }
            try {
                if ( true !== wp_unschedule_event( (int) $event, self::CRON_HOOK ) ) { return; }
            } catch ( Throwable $ignored ) { return; }
        } elseif ( ! $opportunistic && ! self::unfinished_run() ) { return; }
        self::observe_expired_continuation();
        // The schedule may predate a new lease or Retry-After. Re-arm delayed work
        // without polling the feed or running a delivery on every maintenance visit.
        [ $action ] = self::plan_follow_up( 0, true );
        if ( 'due' === $action ) { self::queue_run(); }
    }

    /** Coalesce wakes within this request; the follow-up after each batch continues the queue. */
    private static function queue_run(): void { self::$run_queued = true; }

    /** Stop this request from starting another batch after plugin deactivation. */
    public static function cancel_queued_work(): void {
        self::$run_queued = false;
        self::$continue = false;
        remove_action( 'shutdown', [ __CLASS__, 'dashboard_recovery' ], 18 );
        remove_action( 'shutdown', [ __CLASS__, 'guarded_run_queued' ], 20 );
        remove_action( 'shutdown', [ __CLASS__, 'shutdown_run_queued' ], 20 );
        remove_action( self::CRON_HOOK, [ __CLASS__, 'cron_run' ] );
    }

    private static function observe_expired_continuation(): void {
        // A nonblocking HTTP transport normally cannot report a status. An unused
        // expired token is the observable signal when the loopback never arrived.
        try {
            $pending = get_option( self::CONTINUE_OPTION, [] );
            $expires = (int) ( $pending['expires'] ?? 0 );
            if ( $expires && $expires < time() && ! empty( $pending['scope'] ) ) {
                $failure = get_option( self::CONTINUE_FAILURE, [] );
                if ( (int) ( $failure['at'] ?? 0 ) < $expires - self::CONTINUE_TTL ) {
                    self::continuation_failure( 'callback_timeout', $pending['scope'] );
                }
            }
        } catch ( Throwable $ignored ) { /* Diagnostics cannot stop recovery. */ }
    }

    /** The single follow-up event runs one batch, which plans its own follow-up again. */
    public static function cron_run(): void {
        if ( ! self::in_configured_site() ) { return; }
        self::observe_expired_continuation();
        self::$hops = 0;
        self::queue_run();
        self::shutdown_run_queued();
    }

    public static function run_queued(): void {
        if ( ! self::$run_queued || self::$running ) { return; }
        self::$run_queued = false;
        self::$running = true;
        $previous = ignore_user_abort( true );
        $started = microtime( true );
        $record = [ 'run_id' => uniqid( '', true ), 'site_id' => null, 'started_at' => time(), 'duration_ms' => null, 'state' => 'running', 'completed' => false, 'successful' => null, 'response_completion_method' => 'unsupported', 'response_completion_returned' => false, 'response_completion_result' => null, 'response_completion_elapsed_ms' => null, 'jobs_claimed' => 0, 'last_job' => null, 'last_error' => '', 'discovery_http_status' => null, 'batch' => self::$hops + 1, 'follow_up' => null, 'next_run_at' => null ];
        try { $record['site_id'] = self::safe_uuid( Nova_Bridge_Suite_Posting_Settings::connection()['site_id'] ?? null ); } catch ( Throwable $ignored ) { /* Correlation is best effort. */ }
        self::save_run( $record, true );
        try {
            // WordPress has emitted its response before shutdown. Finish it before slow CMS work
            // where supported. A successful response does not guarantee the batch will finish.
            if ( function_exists( 'fastcgi_finish_request' ) ) { $record['response_completion_method'] = 'fastcgi'; }
            elseif ( function_exists( 'litespeed_finish_request' ) ) { $record['response_completion_method'] = 'litespeed'; }
            self::save_run( $record );
            if ( 'unsupported' !== $record['response_completion_method'] ) {
                $finished = 'fastcgi' === $record['response_completion_method'] ? fastcgi_finish_request() : litespeed_finish_request();
                $record['response_completion_returned'] = true;
                $record['response_completion_result'] = is_bool( $finished ) ? $finished : null;
                $record['response_completion_elapsed_ms'] = (int) round( ( microtime( true ) - $started ) * 1000 );
                self::save_run( $record );
            }
            $max_claims = empty( Nova_Bridge_Suite_Posting_Settings::connection()['url_scope_enabled'] ) ? 3 : 100;
            self::drain( static function ( array $summary ) use ( &$record, $max_claims ) {
                if ( isset( $summary['jobs_claimed'] ) ) { $record['jobs_claimed'] = max( 0, min( $max_claims, (int) $summary['jobs_claimed'] ) ); }
                if ( isset( $summary['last_job'] ) && is_array( $summary['last_job'] ) ) { $record['last_job'] = self::safe_job( $summary['last_job'] ); }
                if ( ! empty( $summary['last_error'] ) ) { $record['last_error'] = self::safe_error( $summary['last_error'] ); }
                if ( isset( $summary['discovery_http_status'] ) && $summary['discovery_http_status'] >= 100 && $summary['discovery_http_status'] <= 599 ) { $record['discovery_http_status'] = (int) $summary['discovery_http_status']; }
                self::save_run( $record );
            } );
            $record['state'] = 'finished'; $record['completed'] = true; $record['successful'] = '' === $record['last_error'];
            [ $record['follow_up'], $record['next_run_at'] ] = self::plan_follow_up( (int) $record['jobs_claimed'] );
            if ( 'scheduled' === $record['follow_up'] && ! $record['next_run_at'] ) {
                $record['follow_up'] = 'unscheduled'; $record['next_run_at'] = null; $record['successful'] = false;
                if ( '' === $record['last_error'] ) { $record['last_error'] = 'nova_posting_schedule_failed'; }
            }
        } catch ( Throwable $error ) {
            // An interrupted batch still leaves its work to the safety net.
            try {
                $recovery = self::schedule_backstop( time() + self::STALLED_SECONDS );
                $record['follow_up'] = $recovery ? 'scheduled' : 'unscheduled'; $record['next_run_at'] = $recovery ?: null;
            } catch ( Throwable $ignored ) { /* Best effort. */ }
            $record['state'] = 'interrupted'; $record['completed'] = false; $record['successful'] = false; $record['last_error'] = 'runner_exception';
            throw $error;
        } finally {
            $record['duration_ms'] = (int) round( ( microtime( true ) - $started ) * 1000 );
            self::save_run( $record );
            ignore_user_abort( (bool) $previous );
            self::$running = false;
        }
    }

    /**
     * Decide what follows this batch, under the same connection lock. Returns [ follow_up, next_run_at ]:
     * 'continue' starts the next batch in a fresh request now, 'scheduled' leaves it to the single
     * cron event at next_run_at, 'idle' means nothing is pending, 'blocked' means only an
     * administrator can continue (authentication or eligibility). Maintenance may
     * also receive 'due' to start one batch at shutdown after a missed event.
     */
    private static function plan_follow_up( int $claimed, bool $maintenance = false ): array {
        $connection = Nova_Bridge_Suite_Posting_Settings::connection();
        if ( empty( $connection['enabled'] ) ) { self::clear_backstop(); return [ 'idle', null ]; }
        $site = (string) ( $connection['site_id'] ?? '' );
        $store = new Nova_Bridge_Suite_Posting_Jobs();
        $now = time();
        $discovery = $store->discovery_state( $site );
        if ( is_wp_error( $discovery ) ) { return [ 'scheduled', self::schedule_backstop( $now + self::BACKSTOP_SECONDS ) ]; }
        $suspended = ! empty( $discovery['suspended'] );
        if ( $suspended && 403 !== (int) ( $discovery['auth_status'] ?? 0 ) ) { self::clear_backstop(); return [ 'blocked', null ]; }
        // A 403 site may still finish work that already reached the CMS, exactly like a paused connection.
        $work = $store->pending_work( $site, ! empty( $connection['paused'] ) || $suspended );
        if ( is_wp_error( $work ) ) { return [ 'scheduled', self::schedule_backstop( $now + self::BACKSTOP_SECONDS ) ]; }
        $times = [];
        if ( $work['due'] > 0 ) { $times[] = $now; } elseif ( null !== $work['next_due'] ) { $times[] = max( $now, $work['next_due'] ); }
        $discovering = ! $suspended && ( ! empty( $discovery['cycle_started'] ) || (int) ( $discovery['wake_sequence'] ?? 0 ) > (int) ( $discovery['consumed_sequence'] ?? 0 ) );
        $retry_at = (int) ( $discovery['next_attempt'] ?? 0 );
        if ( $discovering && PHP_INT_MAX !== $retry_at ) { $times[] = max( $now, $retry_at ); }
        $next = $times ? min( $times ) : null;
        if ( null === $next || $next > $now ) {
            $scheduled = null;
            if ( null === $next ) { self::clear_backstop(); }
            else { $scheduled = self::schedule_backstop( $next ); }
            // A busy-path notification may have arrived after discovery was read.
            // Its earlier event must survive both idle cleanup and a delayed retry.
            if ( ! $suspended && ( ! $scheduled || $scheduled > $now + self::STALLED_SECONDS ) ) {
                $latest = $store->discovery_state( $site );
                if ( is_wp_error( $latest ) || (int) ( $latest['wake_sequence'] ?? 0 ) > (int) ( $discovery['wake_sequence'] ?? 0 ) ) {
                    $scheduled = self::schedule_backstop( time() + self::STALLED_SECONDS );
                }
            }
            return null === $scheduled ? [ 'idle', null ] : [ 'scheduled', $scheduled ];
        }
        if ( $maintenance ) {
            self::schedule_backstop( $now + self::BACKSTOP_SECONDS );
            return [ 'due', $now ];
        }
        // Continue at once only after a batch that made progress, and only for a bounded chain;
        // otherwise the same work would spin. The backstop covers a continuation that never arrives.
        if ( $claimed > 0 && self::$hops + 1 < self::MAX_HOPS ) {
            self::$continue = true;
            if ( ! self::schedule_backstop( $now + self::BACKSTOP_SECONDS ) ) { return [ 'scheduled', 0 ]; }
            return [ 'continue', $now ];
        }
        return [ 'scheduled', self::schedule_backstop( $now + self::STALLED_SECONDS ) ];
    }

    /** Keep an earlier recovery event. An early check respects leases and re-arms for the due time. */
    private static function schedule_backstop( int $at ): int {
        try {
            $current = wp_next_scheduled( self::CRON_HOOK );
            if ( $current && (int) $current <= $at ) { return (int) $current; }
            if ( $current ) { wp_clear_scheduled_hook( self::CRON_HOOK ); }
            if ( true === wp_schedule_single_event( $at, self::CRON_HOOK ) ) { return $at; }
        } catch ( Throwable $ignored ) { /* A scheduler extension can also throw. */ }
        try {
            $retained = wp_next_scheduled( self::CRON_HOOK );
            if ( $retained ) { return (int) $retained; }
            if ( ! empty( $current ) && true === wp_schedule_single_event( (int) $current, self::CRON_HOOK ) ) { return (int) $current; }
        } catch ( Throwable $ignored ) {}
        return 0;
    }

    private static function clear_backstop(): void {
        if ( wp_next_scheduled( self::CRON_HOOK ) ) { wp_clear_scheduled_hook( self::CRON_HOOK ); }
    }

    private static function continuation_failure( string $code, string $scope ): void {
        try {
            update_option( self::CONTINUE_FAILURE, [ 'code' => $code, 'at' => time(), 'scope' => $scope ], false );
        } catch ( Throwable $ignored ) { /* Diagnostics are best effort. */ }
    }

    private static function last_continuation_failure( array $connection ): ?array {
        $failure = get_option( self::CONTINUE_FAILURE, [] );
        if ( ! is_array( $failure ) || ! in_array( $failure['code'] ?? '', self::CONTINUE_ERRORS, true )
            || ( $failure['scope'] ?? '' ) !== self::connection_scope( $connection ) ) { return null; }
        return [ 'code' => $failure['code'], 'at' => (int) ( $failure['at'] ?? 0 ) ];
    }

    /** Serialize token replacement and consumption. Never hold this lock across HTTP or delivery. */
    private static function continuation_lock( callable $callback ) {
        $store = new Nova_Bridge_Suite_Posting_Jobs();
        if ( is_wp_error( $store->lock( 'continuation', 1 ) ) ) {
            return new WP_Error( 'nova_posting_continuation_busy', 'A continuation is in progress.', [ 'status' => 409 ] );
        }
        try {
            wp_cache_delete( self::CONTINUE_OPTION, 'options' );
            wp_cache_delete( 'notoptions', 'options' );
            return $callback();
        } finally { $store->unlock( 'continuation' ); }
    }

    /** The cron backstop is already scheduled. A one-time token can start the next batch sooner. */
    private static function dispatch_continuation(): void {
        $scope = '';
        try {
            $scope = self::connection_scope( Nova_Bridge_Suite_Posting_Settings::connection() );
            $url = rest_url( 'nova-bridge/v1/posting/continue' );
            $parts = parse_url( $url );
            if ( 'https' !== strtolower( $parts['scheme'] ?? '' ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
                self::continuation_failure( 'https_required', $scope );
                return;
            }
            $token = bin2hex( random_bytes( 32 ) );
            $stored = self::continuation_lock( static function () use ( $token, $scope ) {
                return update_option( self::CONTINUE_OPTION, [ 'hash' => hash( 'sha256', $token ), 'expires' => time() + self::CONTINUE_TTL, 'hops' => self::$hops + 1, 'scope' => $scope ], false );
            } );
            if ( true !== $stored ) { self::continuation_failure( 'token_storage', $scope ); return; }
            $response = wp_remote_post( $url, [ 'blocking' => false, 'timeout' => 1, 'redirection' => 0, 'sslverify' => true, 'headers' => [ 'X-NOVA-Continue' => $token ], 'body' => '' ] );
            if ( is_wp_error( $response ) || ! is_array( $response ) ) {
                self::continuation_failure( 'transport_error', $scope );
            } elseif ( (int) ( $response['response']['code'] ?? 0 ) >= 300 ) {
                self::continuation_failure( 'http_error', $scope );
            }
        } catch ( Throwable $ignored ) { self::continuation_failure( 'transport_error', $scope ); }
    }

    private static function valid_continuation( string $token, $saved ): bool {
        return is_array( $saved ) && is_string( $saved['hash'] ?? null ) && (int) ( $saved['expires'] ?? 0 ) >= time()
            && hash_equals( $saved['hash'], hash( 'sha256', $token ) );
    }

    public static function continue_run( $request ) {
        $token = (string) $request->get_header( 'x-nova-continue' );
        $invalid = new WP_Error( 'nova_posting_invalid_continuation', 'The continuation could not be accepted.', [ 'status' => 401 ] );
        if ( ! preg_match( '/^[a-f0-9]{64}$/D', $token ) || ! self::valid_continuation( $token, get_option( self::CONTINUE_OPTION, [] ) ) ) { return $invalid; }
        return self::continuation_lock( static function () use ( $token, $invalid ) {
            $saved = get_option( self::CONTINUE_OPTION, [] );
            if ( ! self::valid_continuation( $token, $saved ) ) { return $invalid; }
            // Allow tokens issued immediately before a plugin upgrade to finish their short lifetime.
            if ( isset( $saved['scope'] ) && $saved['scope'] !== self::connection_scope( Nova_Bridge_Suite_Posting_Settings::connection() ) ) { return $invalid; }
            if ( false === delete_option( self::CONTINUE_OPTION ) ) { return $invalid; }
            self::$hops = max( 0, (int) ( $saved['hops'] ?? 0 ) );
            self::queue_run();
            return self::response( [ 'accepted' => true ], 202 );
        } );
    }

    /** Best-effort snapshot: avoid replacing a newer observed run; option reads/writes are not atomic. */
    private static function save_run( array $record, bool $start = false ): void {
        try {
            $current = get_option( self::LAST_RUN_OPTION, [] );
            if ( $start || ( is_array( $current ) && ( $current['run_id'] ?? null ) === $record['run_id'] ) ) { update_option( self::LAST_RUN_OPTION, $record, false ); }
        } catch ( Throwable $ignored ) { /* An unavailable diagnostic store cannot stop a delivery. */ }
    }

    private static function safe_error( $code ): string {
        if ( '' === $code ) { return ''; }
        if ( ! is_string( $code ) ) { return 'unclassified_error'; }
        if ( in_array( $code, [ 'nova_posting_url_scope', 'dedicated_actor_mismatch', 'nova_posting_queue_full', 'local_draft_required', 'publication_intent_mismatch', 'publication_policy_unavailable' ], true ) || in_array( $code, self::SAFE_ERRORS, true ) ) { return $code; }
        $base = substr( $code, 0, -12 );
        return substr( $code, -12 ) === '_retry_limit' && in_array( $base, self::SAFE_ERRORS, true ) ? $code : 'unclassified_error';
    }

    private static function safe_job( array $job ): array {
        $state = in_array( $job['state'] ?? null, [ 'ready', 'running', 'blocked', 'complete' ], true ) ? $job['state'] : 'unknown';
        $phase = in_array( $job['phase'] ?? null, [ 'accepted', 'attempt_check', 'validated', 'event_pending', 'received', 'configured', 'planned', 'applying', 'committed', 'skipped' ], true ) ? $job['phase'] : 'unknown';
        // The current journal stores a delivery UUID in this historical column; retain legacy decimal IDs too.
        $content_id = $job['content_id'] ?? null;
        $content_id = is_string( $content_id ) && preg_match( '/^[0-9]{1,64}$/D', $content_id ) ? $content_id : self::safe_uuid( $content_id );
        return [ 'id' => max( 0, (int) ( $job['id'] ?? 0 ) ), 'content_id' => $content_id, 'version' => max( 0, (int) ( $job['version'] ?? 0 ) ), 'delivery_id' => self::safe_uuid( $job['delivery_id'] ?? null ), 'attempt_id' => self::safe_uuid( $job['attempt_id'] ?? null ), 'state' => $state, 'phase' => $phase, 'attempts' => max( 0, (int) ( $job['attempts'] ?? 0 ) ), 'next_attempt' => max( 0, (int) ( $job['next_attempt'] ?? 0 ) ), 'error_code' => self::safe_error( $job['last_error'] ?? '' ), 'recovery_action' => self::recovery_action( $state ) ];
    }

    private static function safe_uuid( $value ): ?string {
        return is_string( $value ) && preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/Di', $value ) ? strtolower( $value ) : null;
    }

    private static function recovery_action( string $state ): string {
        if ( 'blocked' === $state ) { return 'explicit_resume'; }
        if ( 'ready' === $state ) { return 'automatic_when_due'; }
        if ( 'running' === $state ) { return 'check_run_and_lease_before_catch_up'; }
        return 'none';
    }

    private static function schema_ready(): bool {
        $version = get_option( self::SCHEMA_OPTION, 0 );
        return self::SCHEMA_VERSION === (int) $version || Nova_Bridge_Suite_Option_Journal::MODE === $version;
    }

    /** Upgrade only an enabled connection; disabled installs perform no schema work. */
    public static function ensure_schema(): bool {
        if ( self::schema_ready() ) { return true; }
        if ( null !== self::$schema_attempted ) { return self::$schema_attempted; }
        self::$schema_attempted = false;
        $store = new Nova_Bridge_Suite_Posting_Jobs();
        $locked = $store->lock( 'schema' );
        if ( is_wp_error( $locked ) ) { return false; }
        try {
            // Another request may have selected a store since our first option read.
            foreach ( [ self::SCHEMA_OPTION, 'notoptions' ] as $key ) { wp_cache_delete( $key, 'options' ); }
            if ( self::schema_ready() ) { self::$schema_attempted = true; return true; }
            global $wpdb, $EZSQL_ERROR;
            $prior_errors = count( (array) $EZSQL_ERROR );
            $version = self::SCHEMA_VERSION;
            if ( true !== $store->install() ) {
                $errors = array_slice( (array) $EZSQL_ERROR, $prior_errors );
                if ( ! Nova_Bridge_Suite_Option_Journal::eligible( $wpdb, $errors ) ) { return false; }
                $version = Nova_Bridge_Suite_Option_Journal::MODE;
            }
            update_option( self::SCHEMA_OPTION, $version, false );
            self::$schema_attempted = self::schema_ready();
            return self::$schema_attempted;
        } finally { $store->unlock( 'schema' ); }
    }

    public static function drain( ?callable $observe = null ): void {
        ( new Nova_Bridge_Suite_Posting_Worker( Nova_Bridge_Suite_Posting_Settings::connection() ) )->run( $observe );
    }

    public static function register_routes(): void {
        register_rest_route( 'nova-bridge/v1', '/posting/ready', [ 'methods' => 'POST', 'callback' => [ __CLASS__, 'guarded_ready' ], 'permission_callback' => '__return_true' ] );
        register_rest_route( 'nova-bridge/v1', '/posting/continue', [ 'methods' => 'POST', 'callback' => [ __CLASS__, 'continue_run' ], 'permission_callback' => '__return_true' ] );
        register_rest_route( 'nova-bridge/v1', '/posting/jobs', [ 'methods' => 'GET', 'callback' => [ __CLASS__, 'guarded_status' ], 'permission_callback' => [ __CLASS__, 'can_admin' ] ] );
        register_rest_route( 'nova-bridge/v1', '/posting/jobs/(?P<id>[1-9][0-9]*)/elementor-save', [ 'methods' => 'GET', 'callback' => [ __CLASS__, 'inspect_elementor' ], 'permission_callback' => [ __CLASS__, 'can_admin' ] ] );
        register_rest_route( 'nova-bridge/v1', '/posting/jobs/(?P<id>[1-9][0-9]*)/resume', [ 'methods' => 'POST', 'callback' => [ __CLASS__, 'guarded_resume' ], 'permission_callback' => [ __CLASS__, 'can_admin' ] ] );
        register_rest_route( 'nova-bridge/v1', '/posting/discovery/retry', [ 'methods' => 'POST', 'callback' => [ __CLASS__, 'guarded_retry_discovery' ], 'permission_callback' => [ __CLASS__, 'can_retry_discovery' ] ] );
    }

    public static function can_admin() {
        return current_user_can( 'manage_options' ) ? true : new WP_Error( 'nova_posting_forbidden', 'Administrator access is required.', [ 'status' => is_user_logged_in() ? 403 : 401 ] );
    }

    public static function can_retry_discovery( $request ) {
        $permission = self::can_admin();
        if ( is_wp_error( $permission ) ) { return $permission; }
        return wp_verify_nonce( (string) $request->get_header( 'x-wp-nonce' ), 'wp_rest' ) ? true : new WP_Error( 'nova_posting_nonce', 'Refresh the Mapping page before rechecking access.', [ 'status' => 403 ] );
    }

    public static function retry_discovery( $request ) {
        $permission = self::can_retry_discovery( $request ); if ( is_wp_error( $permission ) ) { return $permission; }
        $connection = Nova_Bridge_Suite_Posting_Settings::connection();
        if ( empty( $connection['enabled'] ) ) { return new WP_Error( 'nova_posting_disabled', 'The connection is disabled.', [ 'status' => 503 ] ); }
        if ( ! self::ensure_schema() ) { return new WP_Error( 'nova_posting_storage', 'Discovery storage is unavailable.', [ 'status' => 503 ] ); }
        $result = ( new Nova_Bridge_Suite_Posting_Discovery( $connection ) )->retry_authentication();
        if ( is_wp_error( $result ) ) { return $result; }
        self::queue_run();
        return self::response( [ 'recheck_scheduled' => true, 'message' => 'Discovery will authenticate again after this response. Blocked deliveries still require an explicit resume.' ] );
    }

    private static function response( array $data, int $status = 200 ) {
        $response = new WP_REST_Response( $data, $status );
        $response->header( 'Cache-Control', 'private, no-store' );
        return $response;
    }

    /** The deployed sender signs the exact UTF-8 body with timestamp + '.' + raw body. */
    public static function authenticate( string $raw, string $timestamp, string $signature, array $connection, ?int $now = null ) {
        $invalid = static function ( int $status = 401 ) { return new WP_Error( 'nova_posting_invalid_notification', 'The notification could not be accepted.', [ 'status' => $status ] ); };
        if ( strlen( $raw ) > self::MAX_EVENT_BYTES ) { return $invalid( 413 ); }
        if ( ! preg_match( '/^[0-9]{1,12}$/D', $timestamp ) || abs( ( $now ?? time() ) - (int) $timestamp ) > self::CLOCK_SKEW_SECONDS || ! preg_match( '/^sha256=[a-f0-9]{64}$/D', $signature ) || ! is_string( $connection['webhook_secret'] ?? null ) || '' === $connection['webhook_secret'] ) { return $invalid(); }
        $expected = 'sha256=' . hash_hmac( 'sha256', $timestamp . '.' . $raw, $connection['webhook_secret'] );
        if ( ! hash_equals( $expected, $signature ) ) { return $invalid(); }
        $event = json_decode( $raw, true, 16 );
        if ( ! is_array( $event ) || count( $event ) !== 4 || count( array_diff( array_keys( $event ), [ 'event', 'content_id', 'site', 'version' ] ) ) || 'content.ready' !== ( $event['event'] ?? null ) || ! is_string( $event['content_id'] ?? null ) || ! preg_match( '/^[0-9]{1,64}$/D', $event['content_id'] ) || ! is_int( $event['version'] ?? null ) || $event['version'] < 1 || ( $event['site'] ?? null ) !== ( $connection['site_id'] ?? null ) ) { return $invalid( 400 ); }
        return $event;
    }

    public static function ready( $request ) { return self::guarded_ready( $request ); }

    private static function connection_scope( array $connection ): string {
        return hash( 'sha256', wp_json_encode( [ $connection['base_url'] ?? '', $connection['site_id'] ?? '', $connection['token'] ?? '', $connection['webhook_secret'] ?? '' ] ) );
    }

    /** The verified signature binds the exact timestamp and raw body. A new signature may signal new work. */
    private static function accept_wake( array $connection, string $stamp, string $signature ) {
        $key = hash( 'sha256', self::connection_scope( $connection ) . '.' . $stamp . '.' . $signature );
        $option = self::REPLAY_PREFIX . $key[0];
        wp_cache_delete( $option, 'options' );
        $recent = get_option( $option, [] );
        $now = time();
        $recent = is_array( $recent ) ? array_filter( $recent, static function ( $expires ) use ( $now ) {
            return is_int( $expires ) && $expires >= $now;
        } ) : [];
        $accepted = [ 'accepted' => true, 'wake_accepted' => true ];
        if ( isset( $recent[$key] ) ) {
            // Do not increment the wake counter again. A lost event can leave
            // either an unconsumed hint or unfinished jobs from the previous run.
            $event = wp_next_scheduled( self::CRON_HOOK );
            if ( $event && (int) $event + self::STALLED_SECONDS < $now ) {
                self::guarded_recovery( true );
            } elseif ( ! $event && ! self::$run_queued && self::schema_ready() ) {
                $state = ( new Nova_Bridge_Suite_Posting_Jobs() )->discovery_state( (string) $connection['site_id'] );
                if ( is_wp_error( $state ) ) { return $state; }
                $pending = empty( $state['suspended'] ) && ( (int) ( $state['wake_sequence'] ?? 0 ) > (int) ( $state['consumed_sequence'] ?? 0 ) || ! empty( $state['cycle_started'] ) );
                if ( $pending || self::unfinished_run() ) {
                    $last = get_option( self::LAST_RUN_OPTION, [] );
                    if ( (int) ( $last['started_at'] ?? 0 ) + self::STALLED_SECONDS >= $now ) {
                        self::schedule_backstop( $now + self::STALLED_SECONDS );
                    } else { self::guarded_recovery( true ); }
                }
            }
            return self::response( $accepted, 202 );
        }

        $woken = Nova_Bridge_Suite_Posting_Connection::guard( static function () use ( $connection ) {
            if ( ! self::ensure_schema() ) { return new WP_Error( 'nova_posting_storage', 'Discovery storage is unavailable.', [ 'status' => 503 ] ); }
            return ( new Nova_Bridge_Suite_Posting_Discovery( $connection ) )->wake();
        } );
        $busy = is_wp_error( $woken ) && 'nova_posting_connection_busy' === $woken->get_error_code();
        if ( $busy && self::schema_ready() ) { $woken = ( new Nova_Bridge_Suite_Posting_Discovery( $connection ) )->wake(); }
        if ( is_wp_error( $woken ) ) { return $woken; }
        if ( ! $busy ) { self::queue_run(); }
        // Keep the durable wake recoverable even if PHP exits before shutdown. Never mark a failed wake.
        if ( ! self::schedule_backstop( time() + ( $busy ? self::STALLED_SECONDS : self::BACKSTOP_SECONDS ) ) ) {
            // Idle intake still runs at shutdown, as on sites with an external scheduler.
            // Do not suppress a retry when there is no recovery event.
            return $busy ? new WP_Error( 'nova_posting_storage', 'Discovery recovery could not be scheduled.', [ 'status' => 503 ] )
                : self::response( $accepted, 202 );
        }
        $recent[$key] = (int) $stamp + self::CLOCK_SKEW_SECONDS;
        // A full cache or failed marker write must never block discovery of a new delivery.
        update_option( $option, array_slice( $recent, -self::REPLAY_LIMIT, null, true ), false );
        return self::response( $accepted, 202 );
    }

    public static function status( $request ) {
        $permission = self::can_admin();
        if ( is_wp_error( $permission ) ) { return $permission; }
        $connection = Nova_Bridge_Suite_Posting_Settings::connection();
        if ( ! empty( $connection['enabled'] ) && ! self::ensure_schema() ) { return new WP_Error( 'nova_posting_storage', 'Discovery storage is unavailable.', [ 'status' => 503 ] ); }
        $store = new Nova_Bridge_Suite_Posting_Jobs();
        $exists = $store->storage_exists(); if ( is_wp_error( $exists ) ) { return $exists; }
        $jobs = $exists ? $store->summaries( $connection['site_id'] ?? '' ) : [];
        if ( is_wp_error( $jobs ) ) { return $jobs; }
        $discovery = self::schema_ready() ? $store->discovery_state( $connection['site_id'] ?? '' ) : [];
        $public_state = is_wp_error( $discovery ) ? [ 'last_error' => 'discovery_storage' ] : array_intersect_key( $discovery, array_flip( [ 'cycle_started', 'last_completed', 'next_attempt', 'failures', 'last_error', 'suspended', 'auth_status' ] ) );
        foreach ( $jobs as &$job ) {
            $job['recovery_action'] = self::recovery_action( (string) ( $job['state'] ?? '' ) );
            // Journal creation is first receipt on this installation, not the last retry/update.
            $received = (int) ( $job['created_at'] ?? 0 );
            $job['received_at'] = $received > 0 ? gmdate( 'c', $received ) : '';
            $job['received_at_label'] = $received > 0 ? wp_date( 'Y-m-d H:i:s T', $received ) : '';
            if ( ! is_string( $job['intended_url'] ?? null ) || 'null' === $job['intended_url'] ) { $job['intended_url'] = ''; }
        }
        unset( $job );
        return self::response( [ 'enabled' => ! empty( $connection['enabled'] ), 'paused' => ! empty( $connection['paused'] ), 'next_scheduled' => self::next_scheduled(), 'jobs' => $jobs, 'discovery' => $public_state, 'last_run' => get_option( self::LAST_RUN_OPTION, null ), 'last_continuation_failure' => self::last_continuation_failure( $connection ) ] );
    }

    private static function next_scheduled(): ?string {
        $next = wp_next_scheduled( self::CRON_HOOK );
        return $next ? gmdate( 'c', (int) $next ) : null;
    }

    public static function inspect_elementor( $request ) {
        $permission = self::can_admin();
        if ( is_wp_error( $permission ) ) { return $permission; }
        $connection = Nova_Bridge_Suite_Posting_Settings::connection();
        if ( ! empty( $connection['enabled'] ) && ! self::ensure_schema() ) { return new WP_Error( 'nova_posting_storage', 'Discovery storage is unavailable.', [ 'status' => 503 ] ); }
        $result = ( new Nova_Bridge_Suite_Posting_Jobs() )->inspect_elementor( (int) $request->get_param( 'id' ), $connection['site_id'] ?? '' );
        return is_wp_error( $result ) ? $result : self::response( $result );
    }

    public static function resume( $request ) {
        $permission = self::can_admin();
        if ( is_wp_error( $permission ) ) { return $permission; }
        $connection = Nova_Bridge_Suite_Posting_Settings::connection();
        if ( ! empty( $connection['enabled'] ) && ! self::ensure_schema() ) { return new WP_Error( 'nova_posting_storage', 'Discovery storage is unavailable.', [ 'status' => 503 ] ); }
        $result = ( new Nova_Bridge_Suite_Posting_Jobs() )->resume( (int) $request->get_param( 'id' ), $connection['site_id'] ?? '' );
        if ( is_wp_error( $result ) ) { return $result; }
        if ( ! empty( $connection['enabled'] ) ) { self::queue_run(); }
        return self::response( [ 'resumed' => true, 'message' => 'The saved phase is queued for retry while the connection is enabled. An uncertain mutation is reconciled before any new write.' ] );
    }
}

<?php
/** Upgrade the old runner marker with the real settings, locking and lifecycle code, using in-memory options. */
define( 'ABSPATH', __DIR__ . '/' );
use Nova_Bridge_Suite_Posting_Connection as Connection;
use Nova_Bridge_Suite_Posting_Delivery as Delivery;
use Nova_Bridge_Suite_Posting_Settings as Settings;
class WP_Error {
    public function __construct( public string $code ) {}
}
function is_wp_error( $v ) { return $v instanceof WP_Error; }
function wp_parse_url( $url ) { return parse_url( $url ); }
function wp_json_encode( $v ) { return json_encode( $v ); }
function current_user_can( $cap ) { return $GLOBALS['admin']; }
function get_current_blog_id() { return $GLOBALS['blog']; }
function remove_action( ...$args ) {}
function wp_next_scheduled( $hook ) { return false; }
function wp_clear_scheduled_hook( $hook ) {}
function wp_cache_delete( $key, $group ) {}
function add_settings_error( $option, $code, $message ) { $GLOBALS['errors'][] = $code; }
function get_settings_errors( $option ) { return $GLOBALS['errors']; }
function get_option( $key, $default = false ) { return $GLOBALS['options'][$key] ?? $default; }
function delete_option( $key ) { unset( $GLOBALS['options'][$key] ); }
function update_option( $key, $value, $autoload ) {
    if ( Settings::OPTION === $key ) {
        verify_upgrade( ! empty( $GLOBALS['locks']['connection'] ) && ! $autoload, 'Unprotected settings write.' );
        $old = get_option( $key );
        $value = Connection::protect_update( Settings::sanitize( $value ), $old );
        if ( $old === $value ) { return false; }
        ++$GLOBALS['writes'];
    }
    $GLOBALS['options'][$key] = $value;
    if ( Settings::OPTION === $key ) { Settings::updated( $old, $value, $key ); }
    return true;
}
class Nova_Bridge_Suite_Posting_Jobs {
    public function lock( $name, $wait = 0 ) { $GLOBALS['locks'][$name] = true; return true; }
    public function unlock( $name ) { unset( $GLOBALS['locks'][$name] ); }
    public function request_discovery( $site ) { $GLOBALS['wakes'][] = $site; return true; }
    public function discovery_state( $site ) {
        foreach ( [ 'connection', 'connection-switch', 'connection-authoring', 'discovery:' . $site ] as $lock ) {
            verify_upgrade( ! empty( $GLOBALS['locks'][$lock] ), 'Recovery read a checkpoint outside its lock.' );
        }
        return $GLOBALS['checkpoint'];
    }
}
function verify_upgrade( $ok, $message ) { if ( ! $ok ) { throw new RuntimeException( $message ); } }
function previous_marker( $origin, $site, $token, $secret ) {
    return hash( 'sha256', json_encode( [ 'webhook-runner-v1', $origin, $site, $token, $secret, false, 17, 17 ] ) );
}
foreach ( [ 'posting-client', 'posting-discovery', 'posting-delivery', 'posting-connection' ] as $part ) {
    require_once dirname( __DIR__ ) . '/includes/class-nova-bridge-suite-' . $part . '.php';
}
require_once dirname( __DIR__, 2 ) . '/api-mapping-context/includes/class-nova-bridge-suite-posting-settings.php';
require_once dirname( __DIR__, 3 ) . '/includes/lifecycle.php';

$admin = true;
$errors = $locks = $wakes = [];
$writes = 0;
$site = '12345678-1234-4234-8234-123456789abc';
$legacy = [ 'base_url' => 'https://old.example', 'site_id' => $site, 'token' => 'local-fixture-credential', 'webhook_secret' => 'local-fixture', 'actor_user_id' => 17, 'paused' => true ];
$options = [
    Settings::OPTION => $legacy,
    Delivery::SCHEMA_OPTION => Delivery::SCHEMA_VERSION,
    Delivery::BOOTSTRAP_OPTION => previous_marker( $legacy['base_url'], $site, $legacy['token'], $legacy['webhook_secret'] ),
];
$alias = [ 'base_url' => 'https://OLD.EXAMPLE:443/', 'site_id' => $site, 'token' => $legacy['token'], 'webhook_secret' => $legacy['webhook_secret'] ];
verify_upgrade( ! Connection::changed( $legacy, $alias ), 'A canonical alias is not a switch.' );
verify_upgrade( true === Connection::save( $alias ) && ! isset( $options[Settings::OPTION]['history_archived'] ) && ! $wakes && ! $errors, 'A dashboard alias must not archive the journal or replay discovery.' );

// Simulate the next request after removing all four constants. Old dashboard fields still exist.
$recorded = [ 'base_url' => 'https://managed.example', 'site_id' => $site ];
$options[Settings::OPTION] = $shadow = $legacy + [ 'managed_destination' => $recorded ];
$previous = Settings::connection();
verify_upgrade( ! $previous['enabled'] && empty( $previous['token'] ) && isset( $previous['pending_destination'] ), 'Do not resume with stale dashboard credentials.' );
$return = $recorded + [ 'token' => 'fresh-dashboard-token', 'webhook_secret' => 'fresh-dashboard-secret',
    'confirm_managed_switch' => Nova_WordPress_Environment::identity( $previous ) . ':' . Nova_WordPress_Environment::identity( $legacy ) ];
foreach ( [ [ 'token' => '' ], [ 'webhook_secret' => '' ], [ 'confirm_managed_switch' => 'stale' ], [ 'base_url' => 'https://other.example' ] ] as $invalid ) {
    verify_upgrade( $shadow === Settings::sanitize( $invalid + $return ), 'Reject stale, incomplete and unrelated dashboard confirmations.' );
}
$switched = Settings::sanitize( [ 'base_url' => $legacy['base_url'] ] + $return );
verify_upgrade( ! isset( $switched['managed_destination'] ) && $switched['enabled'] && Connection::changed( $previous, $switched ), 'The confirmed dashboard destination must use the normal guarded archive path.' );
verify_upgrade( true === Connection::save( $return ) && Settings::connection()['enabled'] && ! isset( $options[Settings::OPTION]['managed_destination'] )
    && ! isset( $options[Settings::OPTION]['history_archived'] ) && Settings::connection()['token'] === $return['token'], 'Returning to dashboard control at the same address keeps the journal.' );
$wakes = $errors = [];
$admin = false;
$writes = 0;
define( 'NOVA_POSTING_SERVICE_URL', 'https://posting.example/' );
$active = [ 'base_url' => NOVA_POSTING_SERVICE_URL, 'site_id' => $site ];
$options = [
    Settings::OPTION => $legacy,
    Delivery::SCHEMA_OPTION => Delivery::SCHEMA_VERSION,
    Delivery::BOOTSTRAP_OPTION => previous_marker( NOVA_POSTING_SERVICE_URL, $site, $legacy['token'], $legacy['webhook_secret'] ),
];
verify_upgrade( Settings::connection()['enabled'] && ! $writes, 'An exact old marker and partial configuration must work before maintenance.' );
$options[Delivery::BOOTSTRAP_OPTION] = previous_marker( 'https://posting.example:443', $site, $legacy['token'], $legacy['webhook_secret'] );
verify_upgrade( Settings::connection()['enabled'] && ! $writes, 'Legacy tokens, author and site still match when only a trailing slash and default port changed.' );
$options[Delivery::BOOTSTRAP_OPTION] = previous_marker( NOVA_POSTING_SERVICE_URL, $site, $legacy['token'], $legacy['webhook_secret'] );
Delivery::guarded_initialize();
Delivery::guarded_initialize();
verify_upgrade( 1 === $writes && $options[Settings::OPTION] === $legacy + [ 'managed_destination' => $active ] && ! $wakes && ! $locks, 'Maintenance should record only the public identity once, without changing credentials or repeating catch-up.' );
nova_wordpress_clear_delivery_state();
verify_upgrade( ! isset( $options[Delivery::BOOTSTRAP_OPTION] ) && Settings::connection()['enabled'], 'The baseline survives deactivation.' );
Delivery::guarded_initialize();
verify_upgrade( [ $site ] === $wakes && 1 === $writes, 'Reactivation performs exactly one catch-up.' );

$admin = true;
$options[Settings::OPTION] = array_replace( $legacy, [ 'base_url' => 'https://POSTING.EXAMPLE:443' ] );
verify_upgrade( true === Connection::save( [ 'url_scope_enabled' => '1' ] ) && $options[Settings::OPTION]['enabled'] && ! isset( $options[Settings::OPTION]['history_archived'] ) && [ $site ] === $wakes && ! $errors, 'A managed alias must not archive the journal or replay discovery.' );
$options[Settings::OPTION] = $legacy;
$marker = previous_marker( $legacy['base_url'], $site, $legacy['token'], $legacy['webhook_secret'] );
$options[Delivery::BOOTSTRAP_OPTION] = $marker;
Delivery::guarded_initialize();
$pending = Settings::connection();
verify_upgrade( ! $pending['enabled'] && $pending['pending_destination'] === $active && '' === $pending['token'] && '' === $pending['webhook_secret'] && $options[Delivery::BOOTSTRAP_OPTION] === $marker, 'An actual destination change must preserve the old evidence and stop delivery.' );
$confirmation = [ 'confirm_managed_switch' => Nova_WordPress_Environment::identity( $pending ) . ':' . Nova_WordPress_Environment::identity( $active ) ];
verify_upgrade( $legacy === Settings::sanitize( $confirmation ) && 'nova_posting_managed_switch' === end( $errors ), 'Partial constants cannot carry a dashboard credential to a new origin.' );
verify_upgrade( null === Settings::recovery_confirmation( $pending ) && is_wp_error( Connection::save( [ 'recover_managed_destination' => 'keep:' . $confirmation['confirm_managed_switch'] ] ) ), 'Partial credentials cannot authorize recovery.' );

define( 'NOVA_POSTING_SITE_ID', '12345678-1234-4234-8234-123456789abd' );
define( 'NOVA_POSTING_TOKEN', 'external-fixture-credential' );
define( 'NOVA_POSTING_WEBHOOK_SECRET', 'external-fixture' );
verify_upgrade( $legacy === Settings::sanitize( $confirmation ), 'An approval for a different proposed site cannot switch this connection.' );
$options[Settings::OPTION] = [ 'actor_user_id' => 17 ];
Delivery::guarded_initialize();
verify_upgrade( ! Settings::connection()['enabled'] && ! empty( Settings::connection()['unknown_destination'] ) && $options[Delivery::BOOTSTRAP_OPTION] === $marker, 'A conflicting old marker with no public address must not be assigned to the new destination.' );
verify_upgrade( $options[Settings::OPTION] === Settings::sanitize( $confirmation ) && 'nova_posting_unknown_destination' === end( $errors ), 'An unknown source must be restored before it can be archived.' );
$active['site_id'] = NOVA_POSTING_SITE_ID;
$options[Delivery::BOOTSTRAP_OPTION] = previous_marker( NOVA_POSTING_SERVICE_URL, NOVA_POSTING_SITE_ID, NOVA_POSTING_TOKEN, NOVA_POSTING_WEBHOOK_SECRET );
foreach ( [ $legacy, [ 'actor_user_id' => 17 ] ] as $old ) {
    $options[Settings::OPTION] = $old;
    Delivery::guarded_initialize();
    verify_upgrade( $options[Settings::OPTION] === $old + [ 'managed_destination' => $active ], 'Neither external secret is copied into the upgrade.' );
    verify_upgrade( true === Connection::save( [ 'url_scope_enabled' => '1' ] ), 'A normal guarded save at the verified destination failed.' );
    $saved = $options[Settings::OPTION];
    verify_upgrade( $saved['enabled'] && $saved['managed_destination'] === $active && ! isset( $saved['history_archived'] ) && ! isset( $saved['token'] ) && ! isset( $saved['webhook_secret'] ) && ! $locks, 'Saving the existing deployment must leave the journal active and remove shadow secrets.' );
}
$options[Settings::OPTION]['managed_destination']['site_id'] = $site;
verify_upgrade( ! Settings::connection()['enabled'], 'After adoption a runner marker cannot override an approved destination.' );
verify_upgrade( null === Settings::recovery_confirmation( Settings::connection() ), 'A real switch of an approved destination is ineligible for recovery.' );

// A credential rotation changed the runner hash before the old effective address was recorded.
$options[Settings::OPTION] = $legacy;
$options[Delivery::LAST_RUN_OPTION] = [ 'site_id' => NOVA_POSTING_SITE_ID ];
$options[Delivery::BOOTSTRAP_OPTION] = previous_marker( NOVA_POSTING_SERVICE_URL, NOVA_POSTING_SITE_ID, 'previous-fixture-token', 'previous-fixture-secret' );
$confirm = Settings::recovery_confirmation( Settings::connection() );
$recover = [ 'recover_managed_destination' => $confirm ];
$proof = [ 'last_completed' => 100, 'origin_key' => hash( 'sha256', json_encode( [ NOVA_POSTING_SITE_ID, 'https://posting.example:443' ] ) ) ];
$checkpoint = $proof;
$before = $options;
verify_upgrade( is_string( $confirm ) && is_wp_error( Connection::save( [ 'recover_managed_destination' => 'stale' ] ) ), 'A stale confirmation cannot resume another destination.' );
$admin = false;
verify_upgrade( is_wp_error( Connection::save( $recover ) ), 'Recovery requires an administrator.' );
$admin = true;
foreach ( [ [], [ 'last_completed' => 0 ] + $proof, [ 'origin_key' => 'different' ] + $proof, new WP_Error( 'storage' ) ] as $checkpoint ) {
    verify_upgrade( is_wp_error( Connection::save( $recover ) ) && $options === $before && ! $locks, 'An absent, incomplete, foreign or unreadable discovery must leave settings and queue unchanged.' );
}
$checkpoint = $proof;
$options[Delivery::LAST_RUN_OPTION] = [ 'site_id' => $site ];
verify_upgrade( is_wp_error( Connection::save( $recover ) ), 'A last run from another site contradicts the checkpoint.' );
$options = $before;
$options[Delivery::BOOTSTRAP_OPTION] = $marker;
verify_upgrade( is_wp_error( Connection::save( $recover ) ), 'A prior marker proving another active address cannot be overruled by recovery.' );
$options = $before;
verify_upgrade( 'nova_posting_already_active' === Connection::save( [ 'confirm_managed_switch' => substr( $confirm, 5 ) ] )->code && $options === $before, 'An unchanged verified destination cannot be archived as a switch.' );
$checkpoint = [ 'origin_key' => 'different' ] + $proof;
verify_upgrade( 'nova_posting_unknown_source' === Connection::save( [ 'confirm_managed_switch' => substr( $confirm, 5 ) ] )->code && $options === $before, 'Do not archive an unknown third environment under the saved address.' );
$checkpoint = $proof;
foreach ( [ $legacy, [ 'actor_user_id' => 17 ] ] as $old ) {
    $options = $before;
    $options[Settings::OPTION] = $old;
    $options[Delivery::SCHEMA_OPTION] = $old === $legacy ? Delivery::SCHEMA_VERSION : Nova_Bridge_Suite_Option_Journal::MODE;
    if ( $old !== $legacy ) {
        unset( $options[Delivery::BOOTSTRAP_OPTION] );
        verify_upgrade( ! Settings::connection()['enabled'], 'An installation with previous activity and no public address cannot be mistaken for first setup.' );
    }
    $request = [ 'recover_managed_destination' => Settings::recovery_confirmation( Settings::connection() ) ];
    $count = count( $wakes );
    verify_upgrade( true === Connection::save( $request + [ 'author_user_id' => 99, 'copy_environment_layouts' => '1' ] ), 'A confirmed unchanged legacy address should recover.' );
    verify_upgrade( Settings::connection()['enabled'] && $old + [ 'managed_destination' => $active ] === $options[Settings::OPTION] && count( $wakes ) === $count + 1 && ! $locks, 'Recovery must retain the queue, actor and byline while requesting one catch-up.' );
    verify_upgrade( is_wp_error( Connection::save( $request ) ) && count( $wakes ) === $count + 1, 'An old recovery form cannot re-authorize a recorded address.' );
}
// A network tool can temporarily switch blogs without reloading site-specific constants.
define( 'NOVA_POSTING_CONFIG_BLOG_ID', 3 );
$blog = 4;
Delivery::cancel_queued_work();
$before = $options;
Delivery::guarded_initialize();
verify_upgrade( $options === $before && ! Delivery::has_queued_work(), 'Do not remove another site’s recovery marker during a blog switch.' );
Delivery::cron_run();
verify_upgrade( $options === $before && ! Delivery::has_queued_work(), 'Do not run the mapped site’s credentials in a switched context.' );
echo "PASS managed destination upgrades, reactivation and stale switch confirmations\n";

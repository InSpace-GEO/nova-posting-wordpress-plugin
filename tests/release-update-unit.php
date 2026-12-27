<?php
/** Exercise core's hook API with offline HTTP, plugin headers and transient stubs. */
$core = getenv( 'NOVA_WP_CORE_FIXTURE' );
define( 'ABSPATH', dirname( $core ) . '/' );
define( 'WP_PLUGIN_DIR', '/plugins' );
define( 'WPMU_PLUGIN_DIR', '/mu-plugins' );
require_once $core . '/plugin.php';
require_once $core . '/class-wp-error.php';
if ( ! function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
    require_once $core . '/sodium_compat/autoload.php';
}
function wp_normalize_path( $path ) { return str_replace( '\\', '/', $path ); }
$wp_plugin_paths = [ '/plugins/nova-wordpress-plugin' => wp_normalize_path( dirname( __DIR__ ) ) ];
function get_file_data( $file, $headers ) { return $GLOBALS['headers']; }
function get_site_transient( $name ) { return 'update_plugins' === $name ? $GLOBALS['cache'] : false; }
function wp_is_stream( $path ) { return str_contains( $path, '://' ); }
function wp_delete_file( $file ) { unlink( $file ); }
function download_url( $url ) {
    $GLOBALS['downloads'][] = $url;
    if ( is_wp_error( $GLOBALS['payload'] ) ) {
        return $GLOBALS['payload'];
    }
    $file = tempnam( sys_get_temp_dir(), 'nova-test-' );
    file_put_contents( $file, $GLOBALS['payload'] );
    $GLOBALS['temp'] = $file;
    return $file;
}
function wp_safe_remote_get( $url, $args ) {
    $GLOBALS['requests'][] = [ $url, $args ];
    return $GLOBALS['release_response'];
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function wp_remote_retrieve_response_code( $value ) { return $value['code']; }
function wp_remote_retrieve_body( $value ) { return $value['body']; }
function check_update( $condition, $message ) {
    if ( ! $condition ) { throw new RuntimeException( $message ); }
}
require dirname( __DIR__ ) . '/includes/updates.php';
$repo = 'https://github.com/InSpace-GEO/nova-posting-wordpress-plugin';
$legacy = 'https://github.com/InSpace-GEO/nova-wordpress-plugin';
$plugin = 'nova-wordpress-plugin/nova-wordpress-plugin.php';
class Nova_Bridge_Suite_Posting_Delivery {
    public static $queued = false;
    public static function has_queued_work() { return self::$queued; }
}
class Nova_Bridge_Suite_Posting_Settings {
    public static $enabled = true;
    public static function connection() { return [ 'enabled' => self::$enabled, 'site_id' => 'current' ]; }
}
class Nova_Bridge_Suite_Posting_Jobs {
    public static $busy = false;
    public static $checks = 0;
    public function upgrade_busy( $site ) {
        check_update( 'current' === $site, 'Looked up another site.' );
        ++self::$checks;
        return self::$busy;
    }
}
$item = (object) [ 'plugin' => $plugin ];
$automatic = static function ( $choice = true ) use ( $item ) { return apply_filters( 'auto_update_plugin', $choice, $item ); };
check_update( null === $automatic( null ) && false === $automatic( false ), 'Changed the configured auto-update preference.' );
check_update( true === apply_filters( 'auto_update_plugin', true, (object) [ 'plugin' => 'other/other.php' ] ), 'Deferred another plugin.' );
Nova_Bridge_Suite_Posting_Settings::$enabled = false;
check_update( $automatic(), 'An unconnected site must still receive updates.' );
Nova_Bridge_Suite_Posting_Settings::$enabled = true;
Nova_Bridge_Suite_Posting_Delivery::$queued = true;
check_update( ! $automatic() && 0 === Nova_Bridge_Suite_Posting_Jobs::$checks, 'Pending shutdown must finish before an automatic update.' );
Nova_Bridge_Suite_Posting_Delivery::$queued = false;
foreach ( [ true, new WP_Error( 'offline' ) ] as $busy ) {
    Nova_Bridge_Suite_Posting_Jobs::$busy = $busy;
    check_update( false === $automatic(), 'Active or unavailable journal should defer an automatic update.' );
}
Nova_Bridge_Suite_Posting_Jobs::$busy = false;
check_update( true === $automatic(), 'No permanent auto-update veto after work finishes.' );
$headers = [ 'UpdateURI' => $repo, 'Version' => '1.0.1' ];
$requests = [];
$downloads = [];
check_update( 10 === has_filter( 'update_plugins_github.com', 'nova_wordpress_release_update' ), 'WordPress filter mismatch.' );
check_update( 'other' === nova_wordpress_release_update( 'other', $headers, 'other/other.php' ), 'Overrode another plugin.' );
check_update( false === nova_wordpress_release_update( false, [ 'UpdateURI' => 'https://github.com/example/test' ], $plugin ) && ! $requests, 'Requested an unrelated plugin.' );
$payload = 'synthetic release';
$manifest = [ 'version' => '1.0.2', 'requires' => '6.9', 'requires_php' => '8.0', 'sha256' => hash( 'sha256', $payload ) ];
$release_response = [ 'code' => 200, 'body' => json_encode( $manifest + [ 'package' => 'https://example.org/untrusted.zip' ] ) ];
$offer = apply_filters( 'update_plugins_github.com', false, $headers, $plugin, [] );
check_update( $repo . '/releases/latest/download/wordpress-update.json' === $requests[0][0], 'Wrong release manifest.' );
check_update( ! isset( $requests[0][1]['headers']['Authorization'] ), 'Unexpected credential header.' );
check_update( '1.0.2' === $offer['version'] && '6.9' === $offer['requires'] && '8.0' === $offer['requires_php'], 'Wrong update metadata.' );
check_update( $repo . '/releases/download/v1.0.2/nova-wordpress-plugin-1.0.2.zip' === $offer['package'], 'Unexpected install package.' );
check_update( $offer === nova_wordpress_release_update( false, [ 'UpdateURI' => $legacy ] + $headers, $plugin )
    && $requests[0][0] === $requests[1][0], 'Cached legacy header should use the current repository.' );
foreach ( [ '1.0.0', '1.0.1' ] as $version ) {
    $release_response['body'] = json_encode( [ 'version' => $version, 'requires' => '6.9', 'requires_php' => '8.0' ] );
    $old = nova_wordpress_release_update( false, $headers, $plugin );
    check_update( $version === $old['version'] && '' === $old['package'], 'Legacy manifest offered a downgrade.' );
}
foreach ( [ new WP_Error( 'offline', 'Offline' ), [ 'code' => 404, 'body' => '' ], [ 'code' => 200, 'body' => '{' ],
    [ 'code' => 200, 'body' => '{"version":"1.0.3-beta","requires":"6.9","requires_php":"8.0"}' ],
    [ 'code' => 200, 'body' => '{"version":"1.0.3","requires":"6.9","requires_php":"8.0"}' ],
    [ 'code' => 200, 'body' => json_encode( [ 'sha256' => 'invalid' ] + $manifest ) ],
    [ 'code' => 200, 'body' => '{"version":"1.0.3"}' ] ] as $release_response ) {
    check_update( false === nova_wordpress_release_update( false, $headers, $plugin ), 'Invalid release offered for install.' );
}

$package = $offer['package'];
$single = [ 'plugin' => $plugin, 'type' => 'plugin', 'action' => 'update' ];
$bulk = [ 'plugin' => $plugin ];
$cached = (object) ( $offer + [ 'new_version' => '1.0.2', 'plugin' => $plugin ] );
$cache = (object) [ 'response' => [ $plugin => $cached ] ];
$download = static function ( $extra, $reply = false, $url = null ) use ( $package ) {
    return apply_filters( 'upgrader_pre_download', $reply, $url ?? $package, null, $extra );
};
foreach ( [ [], [ 'plugin' => 'other/other.php' ], [ 'action' => 'install' ] + $bulk, [ 'type' => 'theme' ] + $bulk ] as $extra ) {
    check_update( 'preserved' === $download( $extra, 'preserved' ), 'Changed an unrelated download.' );
}
check_update( is_wp_error( $download( $bulk, false, 'https://example.org/other.zip' ) ) && ! $downloads, 'Unexpected package was fetched.' );
$headers['Version'] = '1.0.3';
check_update( is_wp_error( $download( $bulk ) ) && ! $downloads, 'Cached downgrade was fetched.' );
$headers['Version'] = '1.0.1';
foreach ( [ $single, $bulk ] as $extra ) {
    $file = $download( $extra );
    check_update( is_string( $file ) && $payload === file_get_contents( $file ), 'Valid update failed.' );
    check_update( $file === $download( $extra, $file ), 'A verified local download was rejected.' );
    file_put_contents( $file, 'mismatch' );
    check_update( is_wp_error( $download( $extra, $file ) ) && is_file( $file ), 'Invalid third-party download mishandled.' );
    unlink( $file );
}
$payload = 'unexpected content';
check_update( is_wp_error( $download( $bulk ) ) && ! file_exists( $temp ), 'Checksum mismatch or cleanup failed.' );
$payload = new WP_Error( 'failure', 'Offline' );
$payload->add_data( 'unverified.zip', 'softfail-filename' );
$error = $download( $single );
check_update( is_wp_error( $error ) && ! $error->get_error_data( 'softfail-filename' ), 'An unverified ZIP was passed to core.' );

// Pinning must apply even when the offer predates a configuration change.
$keys = sodium_crypto_sign_keypair();
define( 'NOVA_WORDPRESS_UPDATE_PUBLIC_KEY', base64_encode( sodium_crypto_sign_publickey( $keys ) ) );
$downloads = [];
$release_response = [ 'code' => 200, 'body' => json_encode( $manifest ) ];
check_update( false === nova_wordpress_release_update( false, $headers, $plugin ) && is_wp_error( $download( $bulk ) )
    && ! $downloads, 'Pin accepted an unsigned release.' );
$message = "nova-wordpress-plugin\n1.0.2\n6.9\n8.0\n" . $manifest['sha256'];
$manifest['signature'] = base64_encode( sodium_crypto_sign_detached( $message, sodium_crypto_sign_secretkey( $keys ) ) );
$release_response['body'] = json_encode( $manifest );
$signed = nova_wordpress_release_update( false, $headers, $plugin );
check_update( $manifest['signature'] === $signed['signature'], 'Signed release rejected.' );
$cached->signature = $signed['signature'];
$payload = 'synthetic release';
$file = $download( $bulk );
check_update( is_string( $file ), 'Signed bulk update failed.' );
unlink( $file );
unset( $cached->version );
$file = $download( $single );
check_update( is_string( $file ), 'Signed core-normalized offer failed.' );
unlink( $file );
$cached->new_version = '1.0.4';
check_update( is_wp_error( $download( $single ) ), 'Normalized version is still part of the signature.' );
$cached->version = '1.0.2';
check_update( is_wp_error( $download( $bulk ) ), 'Conflicting cached versions must be rejected.' );
$cached->new_version = '1.0.2';
foreach ( [ 'version' => '1.0.3', 'requires' => '6.8', 'requires_php' => '8.1', 'sha256' => str_repeat( 'f', 64 ), 'signature' => '!' ] as $key => $value ) {
    $release_response['body'] = json_encode( [ $key => $value ] + $manifest );
    check_update( false === nova_wordpress_release_update( false, $headers, $plugin ), 'Accepted modified ' . $key );
}
$cached->requires_php = '8.1';
check_update( is_wp_error( $download( $bulk ) ), 'Signature was not rechecked for cached metadata.' );
$cached->requires_php = '8.0';
define( 'NOVA_WORDPRESS_DISABLE_UPDATES', true );
$release_response['body'] = json_encode( $manifest );
$requests = $downloads = [];
check_update( false === nova_wordpress_release_update( false, $headers, $plugin )
    && is_wp_error( $download( $single ) ) && ! $requests && ! $downloads, 'Managed deployment accessed the network.' );
echo "PASS release routing, download integrity, pinned signatures and managed deployments\n";

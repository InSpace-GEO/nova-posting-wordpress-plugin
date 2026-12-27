<?php
/** Sign a packaged release with a base64-encoded Ed25519 secret key from stdin. */
if ( 'cli' !== PHP_SAPI ) {
    exit;
}
define( 'ABSPATH', dirname( __DIR__ ) );
require_once ABSPATH . '/includes/release-manifest.php';

if ( 2 !== $argc || ! extension_loaded( 'sodium' ) ) {
    fwrite( STDERR, "Usage: php tools/sign-release.php OUTPUT_DIRECTORY (requires ext-sodium)\n" );
    exit( 1 );
}

$path = $argv[1] . '/wordpress-update.json';
$manifest = json_decode( file_get_contents( $path ), true, 16, JSON_THROW_ON_ERROR );
if ( ! nova_wordpress_valid_manifest( $manifest ) ) {
    throw new RuntimeException( 'Invalid release manifest.' );
}
$archive = $argv[1] . '/nova-wordpress-plugin-' . $manifest['version'] . '.zip';
if ( ! is_file( $archive ) || $manifest['sha256'] !== hash_file( 'sha256', $archive ) ) {
    throw new RuntimeException( 'ZIP does not match the manifest.' );
}

$secret = base64_decode( trim( stream_get_contents( STDIN, 256 ) ), true );
if ( false === $secret || SODIUM_CRYPTO_SIGN_SECRETKEYBYTES !== strlen( $secret ) ) {
    throw new RuntimeException( 'Expected a base64-encoded Ed25519 secret key on stdin.' );
}
$key = sodium_crypto_sign_publickey_from_secretkey( $secret );
$message = nova_wordpress_release_message( $manifest );
$signature = sodium_crypto_sign_detached( $message, $secret );
sodium_memzero( $secret );
if ( ! sodium_crypto_sign_verify_detached( $signature, $message, $key ) ) {
    throw new RuntimeException( 'Release signature verification failed.' );
}
$manifest['signature'] = base64_encode( $signature );
$json = json_encode( $manifest, JSON_THROW_ON_ERROR ) . "\n";
if ( strlen( $json ) !== file_put_contents( $path, $json, LOCK_EX ) ) {
    throw new RuntimeException( 'Could not save signed manifest.' );
}
echo 'Release public key: ' . base64_encode( $key ) . "\n";

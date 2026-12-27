<?php
/** Shared metadata format for the release signer and the WordPress updater. */
defined( 'ABSPATH' ) || exit;

function nova_wordpress_valid_manifest( $manifest, bool $require_digest = true ): bool {
    foreach ( [ 'version', 'requires', 'requires_php' ] as $key ) {
        if ( ! is_string( $manifest[ $key ] ?? null ) || ! preg_match( '/^\d+\.\d+(?:\.\d+)?$/D', $manifest[ $key ] ) ) {
            return false;
        }
    }
    return ! $require_digest || ( is_string( $manifest['sha256'] ?? null ) && preg_match( '/^[a-f0-9]{64}$/D', $manifest['sha256'] ) );
}

function nova_wordpress_release_message( array $manifest ): string {
    return implode( "\n", [
        'nova-wordpress-plugin',
        $manifest['version'],
        $manifest['requires'],
        $manifest['requires_php'],
        $manifest['sha256'],
    ] );
}

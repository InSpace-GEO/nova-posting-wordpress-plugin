<?php
/** Update the installed plugin from its public, versioned GitHub release asset. */
defined( 'ABSPATH' ) || exit;
require_once __DIR__ . '/release-manifest.php';

const NOVA_WORDPRESS_UPDATE_REPO = 'https://github.com/InSpace-GEO/nova-posting-wordpress-plugin';

function nova_wordpress_updates_disabled(): bool {
    return defined( 'NOVA_WORDPRESS_DISABLE_UPDATES' ) && NOVA_WORDPRESS_DISABLE_UPDATES;
}

function nova_wordpress_package_url( string $version ): string {
    return NOVA_WORDPRESS_UPDATE_REPO . '/releases/download/v' . $version . '/nova-wordpress-plugin-' . $version . '.zip';
}

function nova_wordpress_verified_manifest( $manifest ): bool {
    if ( ! nova_wordpress_valid_manifest( $manifest ) ) {
        return false;
    }
    if ( ! defined( 'NOVA_WORDPRESS_UPDATE_PUBLIC_KEY' ) ) {
        return true;
    }
    if ( ! function_exists( 'sodium_crypto_sign_verify_detached' ) || ! is_string( NOVA_WORDPRESS_UPDATE_PUBLIC_KEY )
        || ! is_string( $manifest['signature'] ?? null ) ) {
        return false;
    }
    $key = base64_decode( NOVA_WORDPRESS_UPDATE_PUBLIC_KEY, true );
    $signature = base64_decode( $manifest['signature'], true );
    if ( false === $key || SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== strlen( $key )
        || false === $signature || SODIUM_CRYPTO_SIGN_BYTES !== strlen( $signature ) ) {
        return false;
    }
    try {
        return sodium_crypto_sign_verify_detached( $signature, nova_wordpress_release_message( $manifest ), $key );
    } catch ( Throwable $error ) {
        return false;
    }
}

function nova_wordpress_release_update( $update, $plugin_data, $plugin_file ) {
    // Older installations can retain the former header in the plugin cache.
    $repos = [ NOVA_WORDPRESS_UPDATE_REPO, 'https://github.com/InSpace-GEO/nova-wordpress-plugin' ];
    if ( plugin_basename( dirname( __DIR__ ) . '/nova-wordpress-plugin.php' ) !== $plugin_file
        || ! in_array( $plugin_data['UpdateURI'] ?? '', $repos, true ) ) {
        return $update;
    }
    if ( nova_wordpress_updates_disabled() ) {
        return false;
    }

    $release = wp_safe_remote_get( NOVA_WORDPRESS_UPDATE_REPO . '/releases/latest/download/wordpress-update.json', [
        'user-agent'          => 'NOVA-WordPress-Plugin',
        'timeout'             => 5,
        'limit_response_size' => 4096,
    ] );
    if ( is_wp_error( $release ) || 200 !== wp_remote_retrieve_response_code( $release ) ) {
        return $update;
    }
    $manifest = json_decode( wp_remote_retrieve_body( $release ), true );
    if ( ! nova_wordpress_valid_manifest( $manifest, false ) || empty( $plugin_data['Version'] ) ) {
        return $update;
    }
    $version = $manifest['version'];
    // Keep the legacy three-field format usable for WordPress's no_update list.
    $newer = version_compare( $version, $plugin_data['Version'], '>' );
    if ( $newer && ! nova_wordpress_verified_manifest( $manifest ) ) {
        return $update;
    }
    return [
        'slug'         => 'nova-wordpress-plugin',
        'version'      => $version,
        'requires'     => $manifest['requires'],
        'requires_php' => $manifest['requires_php'],
        'url'          => NOVA_WORDPRESS_UPDATE_REPO . '/releases/tag/v' . $version,
        'package'      => $newer ? nova_wordpress_package_url( $version ) : '',
        'sha256'       => $manifest['sha256'] ?? '',
        'signature'    => $manifest['signature'] ?? '',
    ];
}

add_filter( 'update_plugins_github.com', 'nova_wordpress_release_update', 10, 3 );

/** Leave manual updates and the site's saved preference alone. Core retries on its next check. */
function nova_wordpress_defer_busy_update( $update, $item ) {
    if ( true !== $update || ( $item->plugin ?? '' ) !== plugin_basename( dirname( __DIR__ ) . '/nova-wordpress-plugin.php' )
        || ! class_exists( 'Nova_Bridge_Suite_Posting_Delivery', false )
        || ! class_exists( 'Nova_Bridge_Suite_Posting_Settings', false )
        || ! class_exists( 'Nova_Bridge_Suite_Posting_Jobs', false ) ) {
        return $update;
    }
    if ( Nova_Bridge_Suite_Posting_Delivery::has_queued_work() ) { return false; }
    $connection = Nova_Bridge_Suite_Posting_Settings::connection();
    if ( empty( $connection['enabled'] ) || empty( $connection['site_id'] ) ) { return $update; }
    $busy = ( new Nova_Bridge_Suite_Posting_Jobs() )->upgrade_busy( $connection['site_id'] );
    return false === $busy;
}

add_filter( 'auto_update_plugin', 'nova_wordpress_defer_busy_update', 100, 2 );

/** Recheck the cached offer before WordPress unpacks a single or bulk update. */
function nova_wordpress_verify_download( $reply, $package, $upgrader, $extra ) {
    $file = dirname( __DIR__ ) . '/nova-wordpress-plugin.php';
    $plugin = plugin_basename( $file );
    // Bulk upgrades supply the plugin path without type or action.
    if ( $plugin !== ( $extra['plugin'] ?? '' ) || 'plugin' !== ( $extra['type'] ?? 'plugin' )
        || 'update' !== ( $extra['action'] ?? 'update' ) ) {
        return $reply;
    }
    if ( nova_wordpress_updates_disabled() ) {
        return new WP_Error( 'nova_updates_disabled', 'WordPress updates are disabled for the NOVA plugin.' );
    }

    $current = get_site_transient( 'update_plugins' );
    $offer = (array) ( $current->response[ $plugin ] ?? [] );
    // A cache integration can keep only WordPress's normalized version field.
    // Require the same digest, package URL and optional signature in either representation.
    if ( ! array_key_exists( 'version', $offer ) && isset( $offer['new_version'] ) ) {
        $offer['version'] = $offer['new_version'];
    }
    $installed = get_file_data( $file, [ 'Version' => 'Version' ] )['Version'];
    if ( ! nova_wordpress_verified_manifest( $offer ) || empty( $installed )
        || ! version_compare( $offer['version'], $installed, '>' )
        || $offer['version'] !== ( $offer['new_version'] ?? '' )
        || nova_wordpress_package_url( $offer['version'] ) !== $package ) {
        return new WP_Error( 'nova_update_invalid', 'Cannot verify this NOVA release. Refresh the WordPress update list and check the update configuration.' );
    }

    $path = false === $reply ? download_url( $package ) : $reply;
    if ( is_wp_error( $path ) ) {
        // Never allow a softfail-filename from another filter to bypass verification.
        return new WP_Error( 'nova_download_failed', $path->get_error_message() );
    }
    $digest = is_string( $path ) && ! wp_is_stream( $path ) && is_file( $path ) ? @hash_file( 'sha256', $path ) : false;
    if ( ! $digest || ! hash_equals( $offer['sha256'], $digest ) ) {
        if ( false === $reply && is_string( $path ) ) {
            wp_delete_file( $path );
        }
        return new WP_Error( 'nova_checksum_failed', 'The downloaded NOVA plugin does not match the release checksum.' );
    }
    return $path;
}

add_filter( 'upgrader_pre_download', 'nova_wordpress_verify_download', PHP_INT_MAX, 4 );

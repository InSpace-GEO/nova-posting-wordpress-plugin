<?php
/** Reconcile the public namespaces of automatically provisioned Blog and Service templates. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once __DIR__ . '/class-nova-bridge-suite-layout-url-routes.php';

final class Nova_Bridge_Suite_Owned_CPT_Routes {
    private static function key( array $connection ): string {
        return 'nova_owned_routes_' . Nova_WordPress_Environment::identity( $connection );
    }

    /** A new automatic prefix alone must not turn a saved default into a scoped layout. */
    public static function only_managed( array $connection, array $routes, string $type ): bool {
        $state = get_option( self::key( $connection ), [] );
        $found = false;
        foreach ( $routes as $key => $row ) {
            if ( $row['page_type'] !== $type ) { continue; }
            if ( ( $state['managed'][$key] ?? null ) != $row ) { return false; }
            $found = true;
        }
        return $found;
    }

    private static function path( string $path ): ?string {
        if ( false !== strpos( $path, '//' ) ) { return null; }
        $parts = [];
        foreach ( explode( '/', trim( $path, '/' ) ) as $part ) {
            if ( '' === $part ) { continue; }
            $decoded = rawurldecode( $part );
            if ( in_array( $decoded, [ '.', '..' ], true ) || ! preg_match( '/^[\pL\pM\pN._~-]+$/uD', $decoded ) ) { return null; }
            $parts[] = rawurlencode( $decoded );
        }
        $path = $parts ? '/' . implode( '/', $parts ) . '/' : '/';
        return strlen( $path ) <= 512 ? $path : null;
    }

    private static function home_path( $url ): ?string {
        $parts = is_string( $url ) ? wp_parse_url( $url ) : false;
        if ( empty( $parts['host'] ) || ! in_array( $parts['scheme'] ?? '', [ 'http', 'https' ], true )
            || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) ) { return null; }
        return self::path( $parts['path'] ?? '/' );
    }

    /** Require the same trailing native slug slot and WPML base as the creation writer. */
    private static function base( string $name, string $code ): ?string {
        global $wp_rewrite;
        $structure = 'post' === $name ? get_option( 'permalink_structure' ) : $wp_rewrite->get_extra_permastruct( $name );
        $token = 'post' === $name ? '%postname%' : '%' . $name . '%';
        if ( ! is_string( $structure ) || false !== strpos( $structure, '//' ) ) { return null; }
        $parts = explode( '/', trim( $structure, '/' ) );
        if ( array_pop( $parts ) !== $token || ! $parts ) { return null; }
        $base = implode( '/', $parts );
        if ( 'wpml' === Nova_Bridge_Suite_Stored_Layout_Language::provider() && 'post' !== $name ) {
            $slug = trim( (string) ( get_post_type_object( $name )->rewrite['slug'] ?? '' ), '/' );
            if ( '' === $slug || substr( '/' . $base, -strlen( $slug ) - 1 ) !== '/' . $slug ) { return null; }
            $localized = apply_filters( 'wpml_get_translated_slug', $slug, $name, $code, 'post' );
            if ( ! is_string( $localized ) || '' === trim( $localized, '/' ) ) { return null; }
            $base = substr( $base, 0, -strlen( $slug ) ) . trim( $localized, '/' );
        }
        $path = self::path( $base );
        return '/' === $path ? null : $path;
    }

    /** Null means discovery is incomplete. Never prune confirmed routes on a partial catalog. */
    public static function candidates( array $types, array $profiles ): ?array {
        global $wp_rewrite;
        if ( ! $types ) { return []; }
        if ( ! is_object( $wp_rewrite ) ) { return null; }
        $installation = self::home_path( get_option( 'home' ) );
        $languages = Nova_Bridge_Suite_Stored_Layout_Language::routing_languages();
        if ( ! $installation || ! is_array( $languages ) || ! $languages ) { return null; }
        $provider = Nova_Bridge_Suite_Stored_Layout_Language::provider();
        $owners = []; $rows = []; $homes = [];
        $public = get_post_types( [ 'public' => true ], 'names' );
        foreach ( $languages as $language ) {
            $home = self::home_path( $language['home'] ?? null );
            if ( ! $home || 0 !== strpos( $home, $installation ) || ! is_string( $language['code'] ?? null ) ) { return null; }
            $homes[$home] = true;
            foreach ( $public as $name ) {
                if ( in_array( $name, [ 'page', 'attachment' ], true ) ) { continue; }
                $base = self::base( $name, $language['code'] );
                if ( ! $base ) { continue; }
                $prefix = rtrim( $home, '/' ) . $base;
                $owners[$prefix][$name] = true;
                if ( ! isset( $types[$name] ) || strlen( $prefix ) > 512 || ! Nova_Bridge_Suite_Posting_Protocol::uuid( $profiles[$name] ?? null ) ) { continue; }
                if ( 'polylang' === $provider && ( ! function_exists( 'pll_is_translated_post_type' ) || ! pll_is_translated_post_type( $name ) || defined( 'POLYLANG_PRO' ) ) ) { continue; }
                if ( 'wpml' === $provider && false === apply_filters( 'wpml_is_translated_post_type', null, $name ) ) { continue; }
                $type = $types[$name]['page_type'];
                $rows[$type . ':' . $prefix] = [ 'page_type' => $type, 'path_prefix' => $prefix, 'installation_path' => $installation, 'template_id' => $profiles[$name] ];
            }
        }
        foreach ( $rows as $key => $row ) {
            if ( count( $owners[$row['path_prefix']] ) !== 1 || isset( $homes[$row['path_prefix']] ) ) { unset( $rows[$key] ); }
        }
        ksort( $rows, SORT_STRING );
        return $rows;
    }

    /** Only remove exact rows previously installed here. Never adopt a matching manual row. */
    public static function plan( array $routes, array $owned, array $wanted ): array {
        $managed = [];
        foreach ( $owned as $key => $row ) {
            if ( ! isset( $routes[$key] ) || $routes[$key] != $row ) { continue; }
            unset( $routes[$key] );
        }
        $manual = $routes;
        foreach ( $wanted as $key => $row ) {
            foreach ( $manual as $other ) {
                if ( $other['page_type'] !== $row['page_type'] ) { continue; }
                // Bare relative URLs require one installation path. A manual parent already covers this subtree.
                if ( ( $other['installation_path'] ?? null ) !== $row['installation_path'] || 0 === strpos( $row['path_prefix'], $other['path_prefix'] ) ) { continue 2; }
            }
            $managed[$key] = $routes[$key] = $row;
        }
        ksort( $routes, SORT_STRING );
        return [ $routes, $managed ];
    }

    public static function refresh( array $connection, array $types, array $profiles ): void {
        $key = self::key( $connection );
        $state = get_option( $key, [] );
        if ( ! $types && ! $state ) { return; }
        if ( ! is_array( $state ) || ! is_array( $state['managed'] ?? [] ) ) { return; }
        if ( ( $state['retry_after'] ?? 0 ) > time() ) { return; }
        try { $wanted = self::candidates( $types, $profiles ); }
        catch ( Throwable $error ) { return; }
        if ( null === $wanted || ( ! $wanted && ! $state ) ) { return; }
        $owned = $state['managed'] ?? [];
        // A temporary field sync failure is not a deactivation. Freeze just that page
        // type so a broken Service profile cannot block a Blog repair (or vice versa).
        $pending = array_column( array_diff_key( $types, $profiles ), 'page_type' );
        if ( $pending ) {
            $available = static function ( $row ) use ( $pending ) { return ! in_array( $row['page_type'], $pending, true ); };
            $wanted = array_filter( $wanted, $available );
            $owned = array_filter( $owned, $available );
        }
        $retained = array_diff_key( $state['managed'] ?? [], $owned );
        $digest = hash( 'sha256', Nova_Bridge_Suite_Writing_Adapter::canonical_json( [ $wanted, $pending ] ) );
        if ( ( $state['confirmed'] ?? null ) === $digest ) { return; }
        $client = new Nova_Bridge_Suite_Posting_Client( $connection );
        $result = self::reconcile( $client, $owned, $wanted, $accepted );
        if ( is_wp_error( $result ) ) {
            update_option( $key, [ 'managed' => $retained + ( $accepted ?? $owned ), 'retry_after' => time() + 300 ], false );
            error_log( 'NOVA CPT route synchronization failed: ' . $result->get_error_code() );
            return;
        }
        update_option( $key, [ 'managed' => $retained + $result, 'confirmed' => $digest ], false );
    }

    public static function reconcile( $client, array $owned, array $wanted, ?array &$accepted = null ) {
        $reply = $client->site_request( 'GET', '/template-defaults' );
        $defaults = Nova_Bridge_Suite_Owned_CPT_Sync::defaults( $reply );
        if ( is_wp_error( $defaults ) ) { return $defaults; }
        if ( ! array_key_exists( 'routes', $reply['body'] ) ) { return new WP_Error( 'nova_cpt_routes_unavailable', 'Template routes are unavailable.' ); }
        $routes = Nova_Bridge_Suite_Layout_URL_Routes::index( $reply['body']['routes'] );
        if ( is_wp_error( $routes ) ) { return $routes; }
        [ $next, $managed ] = self::plan( $routes, $owned, $wanted );
        if ( $next == $routes ) { return $managed; }
        if ( count( $next ) > 128 ) { return new WP_Error( 'nova_cpt_routes_limit', 'Too many template routes.' ); }
        $body = [ 'defaults' => $defaults ?: (object) [], 'routes' => array_values( $next ) ];
        $changed = $client->site_request( 'PUT', '/template-defaults', $body, [ 'If-Match' => $reply['etag'] ] );
        $saved = Nova_Bridge_Suite_Owned_CPT_Sync::defaults( $changed );
        if ( is_wp_error( $saved ) ) { return $saved; }
        $written = Nova_Bridge_Suite_Layout_URL_Routes::index( $changed['body']['routes'] ?? null );
        if ( $saved != $defaults || $written != $next ) { return new WP_Error( 'nova_cpt_routes_write', 'Unexpected route update response.' ); }
        // Retain ownership if the subsequent GET fails. A retry will compare every row again.
        $accepted = $managed;
        $readback = $client->site_request( 'GET', '/template-defaults' );
        $confirmed = Nova_Bridge_Suite_Owned_CPT_Sync::defaults( $readback );
        if ( is_wp_error( $confirmed ) ) { return $confirmed; }
        $actual = Nova_Bridge_Suite_Layout_URL_Routes::index( $readback['body']['routes'] ?? null );
        if ( $confirmed != $defaults || $actual != $next ) {
            return new WP_Error( 'nova_cpt_routes_unconfirmed', 'Posting service did not confirm the requested routes.' );
        }
        return $managed;
    }
}

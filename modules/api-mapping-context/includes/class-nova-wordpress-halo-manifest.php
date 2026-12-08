<?php
/** Theme-provided presets. WordPress registration remains the authority for field storage. */
defined( 'ABSPATH' ) || exit;

final class Nova_WordPress_Halo_Manifest {
    public const KEEP_DRAFTS_OPTION = 'nova_halo_keep_drafts';

    public static function protects_drafts(): bool {
        if ( '0' === get_option( self::KEEP_DRAFTS_OPTION, '1' ) ) { return false; }
        $entries = self::read();
        return is_array( $entries ) && ! empty( $entries );
    }

    /**
     * Save the active theme's HALO presets as editable local layouts.
     *
     * ## OPTIONS
     *
     * [--refresh]
     * : Refresh changed presets whose last saved revision came from this importer.
     *
     * [--sync]
     * : Synchronize the saved revisions using the configured NOVA connection.
     */
    public static function cli_import( $args, $options ): void {
        if ( ! current_user_can( 'manage_options' ) ) { WP_CLI::error( 'Run with --user set to a site administrator.' ); }
        $entries = self::read();
        if ( is_wp_error( $entries ) ) { WP_CLI::error( $entries->get_error_message() ); }
        if ( ! $entries ) { WP_CLI::error( 'The active theme has no halo/nova.json.' ); }
        foreach ( array_keys( $entries ) as $key ) {
            $saved = Nova_Bridge_Suite_Layout_Recipes::import_halo( $key, isset( $options['refresh'] ) );
            if ( is_wp_error( $saved ) ) { WP_CLI::error( $key . ': ' . $saved->get_error_message() ); }
            if ( ! empty( $saved['refresh_skipped'] ) ) {
                WP_CLI::warning( $key . ': skipped a manually saved layout or one without an import baseline.' );
                continue;
            }
            WP_CLI::log( sprintf( '%s: local layout %s revision %d', $key, $saved['id'], $saved['revision'] ) );
            if ( isset( $options['sync'] ) ) {
                $result = Nova_WordPress_Environment_Copy::sync_layout( $saved['id'], $saved['revision'] );
                if ( 'synced' !== $result['status'] ) { WP_CLI::error( $result['message'] ); }
                WP_CLI::log( $result['message'] );
            }
        }
    }

    public static function read() {
        $file = get_stylesheet_directory() . '/halo/nova.json';
        if ( ! is_file( $file ) ) { return []; }
        $raw = is_readable( $file ) ? file_get_contents( $file, false, null, 0, 262145 ) : false;
        $data = is_string( $raw ) && strlen( $raw ) <= 262144 ? json_decode( $raw, true ) : null;
        if ( 1 !== ( $data['version'] ?? null ) || 'core' !== ( $data['builder'] ?? null ) ||
            ! is_bool( $data['theme_prints_title'] ?? null ) || ! is_array( $data['destinations'] ?? null ) ||
            ! $data['destinations'] || array_values( $data['destinations'] ) !== $data['destinations'] || count( $data['destinations'] ) > 100 ) {
            return self::error( 'Expected a version 1 core manifest with a title setting and destinations.' );
        }
        $destinations = [];
        $routes = [];
        foreach ( $data['destinations'] as $entry ) {
            if ( ! is_array( $entry ) || ! in_array( $entry['nova_type'] ?? '', [ 'informative', 'service', 'category' ], true ) ||
                ! is_string( $entry['post_type'] ?? null ) || ! preg_match( '/^[a-z0-9_-]{1,20}$/D', $entry['post_type'] ) ||
                ! self::path( $entry['example'] ?? null ) || ! self::path( $entry['route'] ?? null ) ||
                ! is_string( $entry['template'] ?? null ) || ! preg_match( '~^(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_-]+\.php$~D', $entry['template'] ) ||
                ! is_string( $entry['body']['rules'] ?? null ) || ! is_array( $entry['fields'] ?? null ) ) {
                return self::error( 'Invalid destination, template, example, route or body rules.' );
            }
            foreach ( [ 'excerpt', 'featured_image' ] as $flag ) {
                if ( array_key_exists( $flag, $entry ) && ! is_bool( $entry[$flag] ) ) { return self::error( "Expected a boolean for $flag." ); }
            }
            $seen = [];
            foreach ( [ 'required', 'optional' ] as $group ) {
                $names = $entry['fields'][$group] ?? [];
                if ( ! is_array( $names ) || array_values( $names ) !== $names ) { return self::error( "Invalid $group field list." ); }
                foreach ( $names as $name ) {
                    if ( ! is_string( $name ) || ! preg_match( '/^[a-z0-9_]+$/D', $name ) || isset( $seen[$name] ) ) { return self::error( 'Invalid or duplicate HALO field.' ); }
                    $seen[$name] = true;
                }
            }
            $route = $entry['nova_type'] . ':' . trailingslashit( $entry['route'] );
            if ( isset( $entry['id'] ) && ( ! is_string( $entry['id'] ) || ! preg_match( '/^[a-z][a-z0-9_-]{0,79}$/D', $entry['id'] ) ) ) { return self::error( 'Use a stable destination ID starting with a lowercase letter.' ); }
            $key = $entry['id'] ?? $route;
            if ( ! is_string( $key ) || '' === $key || isset( $routes[$route] ) || isset( $destinations[$key] ) ) { return self::error( 'Each destination needs a unique identity and routing combination.' ); }
            $routes[$route] = true;
            $entry['theme_prints_title'] = $data['theme_prints_title'];
            $destinations[$key] = $entry;
        }
        return $destinations;
    }

    private static function path( $value ): bool {
        return is_string( $value ) && preg_match( '~^/(?:[\pL\pN_%.-]+/)*[\pL\pN_%.-]*$~uD', $value ) && ! str_contains( rawurldecode( $value ), '..' );
    }

    public static function error( string $message ): WP_Error {
        return new WP_Error( 'nova_halo_manifest', $message, [ 'status' => 422 ] );
    }

    /** A reference-only sample for visible editorial fields, never persisted to WordPress. */
    public static function preview_sample( array $field, $value, string $marker ) {
        if ( str_starts_with( $field['name'], 'seo_' ) ) { return null; }
        if ( 'string' === $field['type'] ) { return $marker; }
        if ( 'array' !== $field['type'] ) { return null; }
        $rows = is_array( $value ) ? $value : [];
        $row = $rows[0] ?? [];
        if ( ! is_array( $row ) ) { return null; }
        $marked = false;
        foreach ( $field['schema']['items']['properties'] ?? [] as $name => $property ) {
            if ( 'string' !== ( $property['type'] ?? '' ) ) { continue; }
            if ( in_array( $property['format'] ?? '', [ 'uri', 'url' ], true ) || preg_match( '/url|href|link$/i', $name ) ) {
                $row[$name] = $row[$name] ?? home_url( '/' );
            } elseif ( ! $marked ) {
                $row[$name] = $marker;
                $marked = true;
            } elseif ( empty( $row[$name] ) ) { $row[$name] = 'Example'; }
        }
        if ( ! $marked ) { return null; }
        $rows[0] = $row;
        return $rows;
    }

    public static function probe( int $id, string $name, string $session ): void {
        $field = Nova_WordPress_Halo_Fields::catalog( get_post_type( $id ), $id )[$name] ?? null;
        if ( ! $field ) { return; }
        $value = self::preview_sample( $field, get_post_meta( $id, $field['key'], true ), self::marker( $name, $session ) );
        if ( null === $value ) { return; }
        add_filter( 'get_post_metadata', static function ( $original, $object, $key ) use ( $id, $field, $value ) {
            return (int) $object === $id && $key === $field['key'] ? [ $value ] : $original;
        }, 99, 3 );
    }

    public static function marker( string $name, string $session ): string {
        return 'HALO preview ' . substr( hash( 'sha256', $session . ':' . $name ), 0, 12 );
    }

    public static function example( array $entry ) {
        $type = $entry['post_type'];
        $path = $entry['example'];
        $id = url_to_postid( home_url( $path ) );
        if ( ! $id ) {
            // Pretty URLs for draft examples do not resolve through WordPress rewrite rules.
            $example = get_page_by_path( trim( $path, '/' ), OBJECT, [ $type ] );
            if ( ! $example ) { $example = get_page_by_path( basename( untrailingslashit( $path ) ), OBJECT, [ $type ] ); }
            if ( $example && 'draft' === $example->post_status ) {
                require_once ABSPATH . 'wp-admin/includes/post.php';
                list( $sample, $slug ) = get_sample_permalink( $example->ID );
                $permalink = str_replace( [ '%pagename%', '%postname%' ], $slug, $sample );
                if ( untrailingslashit( $permalink ) === untrailingslashit( home_url( $path ) ) ) { $id = $example->ID; }
            }
        }
        if ( ! $id || get_post_type( $id ) !== $type || ! current_user_can( 'edit_post', $id ) ) { return self::error( "Cannot resolve editable $type example $path." ); }
        if ( ! str_starts_with( trailingslashit( $path ), trailingslashit( $entry['route'] ) ) ) { return self::error( "The example $path is outside its declared route." ); }
        $assigned = get_page_template_slug( $id );
        $candidates = $assigned ? [ $assigned ] : ( 'page' === $type ? [ 'page-' . get_post_field( 'post_name', $id ) . '.php', 'page-' . $id . '.php', 'page.php', 'singular.php', 'index.php' ] : [ 'single-' . $type . '-' . get_post_field( 'post_name', $id ) . '.php', 'single-' . $type . '.php', 'single.php', 'singular.php', 'index.php' ] );
        if ( locate_template( $candidates ) !== locate_template( $entry['template'] ) || ! locate_template( $entry['template'] ) ) { return self::error( "The active theme does not use the declared template for $path." ); }
        return (int) $id;
    }
}

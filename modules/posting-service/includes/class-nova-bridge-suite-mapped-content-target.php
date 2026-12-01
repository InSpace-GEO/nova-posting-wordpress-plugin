<?php
/** Local exact URL ownership and editorial object resolution; never fetches a URL. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once __DIR__ . '/class-nova-bridge-suite-posting-actor.php';
require_once __DIR__ . '/class-nova-wordpress-gtranslate.php';
require_once __DIR__ . '/class-nova-wordpress-delivery-host.php';
require_once __DIR__ . '/class-nova-wordpress-native-language.php';
final class Nova_Bridge_Suite_Mapped_Content_Target {
    private const BATCH = 250;
    private static $wpml_scan = null;

    /** A cold domain-per-language catalog can take longer than one webhook request to resolve. */
    public static function with_wpml_cache_budget( callable $work, float $seconds = 3.0 ) {
        global $sitepress;
        if ( ! is_callable( [ $sitepress, 'get_setting' ] ) || 2 !== (int) $sitepress->get_setting( 'language_negotiation_type' )
            || ! is_callable( [ 'WPML_Absolute_Url_Persisted', 'get_instance' ] ) || ! defined( 'WPML_Absolute_Url_Persisted::OPTION_KEY' ) ) { return $work(); }
        $cache = WPML_Absolute_Url_Persisted::get_instance();
        if ( ! is_callable( [ $cache, 'get' ] ) || ! is_callable( [ $cache, 'persist' ] ) ) { return $work(); }

        $previous = self::$wpml_scan;
        $scan = (object) [ 'cache' => $cache, 'remaining' => $seconds, 'continuation' => null ];
        self::$wpml_scan = $scan;
        try {
            $result = $work();
            return $scan->continuation ?? $result;
        } finally { self::$wpml_scan = $previous; }
    }

    private static function wpml_permalink( string $url, string $language ) {
        $scan = self::$wpml_scan;
        if ( ! $scan || null !== $scan->cache->get( $url, $language ) ) { return apply_filters( 'wpml_permalink', $url, $language, true ); }

        $start = microtime( true );
        $resolved = apply_filters( 'wpml_permalink', $url, $language, true );
        // WPML also caches false for a URL that needs no translation. Count only work its cache can retain.
        if ( null !== $scan->cache->get( $url, $language ) ) {
            $scan->remaining -= microtime( true ) - $start;
            if ( $scan->remaining <= 0 ) {
                // The worker runs after WPML's normal shutdown persistence priority. The next request repeats
                // the full ownership scan against current objects and hooks, using WPML's own permalink cache.
                $scan->cache->persist();
                $persisted = get_option( WPML_Absolute_Url_Persisted::OPTION_KEY, [] );
                $saved = isset( $persisted[$url][$language] ) && $persisted[$url][$language] === $scan->cache->get( $url, $language );
                $scan->continuation = new WP_Error( $saved ? 'nova_wpml_permalink_warmup' : 'nova_wpml_permalink_cache_unavailable', 'Continuing native permalink resolution.' );
                return $scan->continuation;
            }
        }
        return $resolved;
    }

    private static function error( string $code, string $message, int $status = 422 ): WP_Error { return new WP_Error( 'nova_mapped_' . $code, $message, [ 'status' => $status, 'error_code' => $code ] ); }
    /** Same identity rules as the mapped service; no redirects or basename aliases. */
    public static function normalize_url( $url ) {
        if ( ! is_string( $url ) || '' === $url || strlen( $url ) > 4096 || preg_match( '/[\x00-\x20\x7f\\\\]/', $url ) ) { return self::error( 'target_url', 'Supply a complete native HTTPS URL.' ); }
        $parts = wp_parse_url( $url );
        if ( ! is_array( $parts ) || strtolower( $parts['scheme'] ?? '' ) !== 'https' || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] ) ) { return self::error( 'target_url', 'The target must be an HTTPS URL without credentials or fragments.' ); }
        $port = $parts['port'] ?? 443; if ( ! is_int( $port ) || $port < 1 || $port > 65535 ) { return self::error( 'target_url', 'The target URL port is invalid.' ); }
        $origin = 'https://' . strtolower( $parts['host'] ) . ( 443 === $port ? '' : ':' . $port );
        $path = $parts['path'] ?? '/'; if ( '' === $path ) { $path = '/'; }
        if ( '/' !== $path[0] || false !== strpos( $path, '//' ) || preg_match( '/%(?![a-f0-9]{2})|%2f|%5c/i', $path ) ) { return self::error( 'target_url', 'The target path is ambiguous.' ); }
        $segments = explode( '/', $path ); $encoded = [];
        foreach ( $segments as $segment ) { $decoded = rawurldecode( $segment ); if ( in_array( $decoded, [ '.', '..' ], true ) || 1 !== preg_match( '//u', $decoded ) || preg_match( '/[\x00-\x20\x7f\\\\]/', $decoded ) ) { return self::error( 'target_url', 'The target path is invalid.' ); } $encoded[] = rawurlencode( $decoded ); }
        $path = rtrim( implode( '/', $encoded ), '/' ); if ( '' === $path ) { $path = '/'; }
        $query = []; $seen = [];
        foreach ( isset( $parts['query'] ) && '' !== $parts['query'] ? explode( '&', $parts['query'] ) : [] as $pair ) {
            $pieces = explode( '=', $pair, 2 ); $key = rawurldecode( str_replace( '+', ' ', $pieces[0] ) ); $value = rawurldecode( str_replace( '+', ' ', $pieces[1] ?? '' ) );
            if ( '' === $key || isset( $seen[$key] ) || preg_match( '/[\x00-\x1f\x7f\[\]]/', $key . $value ) || preg_match( '/%(?![a-f0-9]{2})/i', $pair ) || 1 !== preg_match( '//u', $key . $value ) ) { return self::error( 'target_url', 'The target query is ambiguous.' ); }
            $seen[$key] = true; $query[] = rawurlencode( $key ) . '=' . rawurlencode( $value );
        }
        sort( $query, SORT_STRING ); $identity = $origin . $path . ( $query ? '?' . implode( '&', $query ) : '' );
        return [ 'origin' => $origin, 'path' => $path, 'identity' => $identity ];
    }
    private static function site_home() {
        return Nova_WordPress_Delivery_Host::site_home();
    }

    private static function owned_url( $url, ?string $language_home = null ) {
        $target = self::normalize_url( $url ); if ( is_wp_error( $target ) ) { return $target; }
        // The stored home option avoids a request-language filter narrowing a shared
        // installation to just its current language's subdirectory.
        $home = $language_home ?? self::site_home(); $site = self::normalize_url( is_string( $home ) && '' !== $home ? $home : home_url( '/' ) );
        if ( is_wp_error( $site ) || $target['origin'] !== $site['origin'] || ( '/' !== $site['path'] && $target['path'] !== $site['path'] && 0 !== strpos( $target['path'], $site['path'] . '/' ) ) ) { return self::error( 'foreign_target_url', 'This URL does not belong to the connected WordPress site.', 403 ); }
        // A provider-supplied absolute home has its own existing ownership rules.
        $network = null === $language_home ? Nova_WordPress_Delivery_Host::network_route() : null;
        $verified = Nova_WordPress_Delivery_Host::verify_network_destination( $url, $network );
        return is_wp_error( $verified ) ? $verified : $target;
    }
    /** WPML's plain get_permalink can reflect the current request language. */
    public static function native_url( string $resource, string $kind, int $id ) {
        $term = 'term' === $kind; $name = substr( $resource, strpos( $resource, ':' ) + 1 ); $url = $term ? get_term_link( $id, $name ) : get_permalink( $id );
        if ( is_wp_error( $url ) || ! is_string( $url ) ) { return self::error( 'native_url', 'The native item has no canonical URL.' ); }
        if ( ! function_exists( 'pll_get_post_language' ) && function_exists( 'has_filter' ) && ( has_filter( 'wpml_element_language_details' ) || defined( 'ICL_SITEPRESS_VERSION' ) ) ) {
            $object = $term ? WP_Term::get_instance( $id, $name ) : null; $element = $term ? (int) ( $object->term_taxonomy_id ?? 0 ) : $id; $details = apply_filters( 'wpml_element_language_details', null, [ 'element_id' => $element, 'element_type' => ( $term ? 'tax_' : 'post_' ) . $name ] );
            $language = is_object( $details ) ? ( $details->language_code ?? '' ) : ( $details['language_code'] ?? '' );
            if ( ! is_string( $language ) || '' === $language ) { return false === apply_filters( $term ? 'wpml_is_translated_taxonomy' : 'wpml_is_translated_post_type', null, $name ) ? $url : self::error( 'native_language', 'The native item language could not be verified.' ); }
            if ( $term ) {
                $previous = apply_filters( 'wpml_current_language', null );
                try {
                    do_action( 'wpml_switch_language', $language );
                    if ( apply_filters( 'wpml_current_language', null ) !== $language ) {
                        return self::error( 'native_language', 'The native term language could not be activated.' );
                    }
                    $url = get_term_link( $object, $name );
                } finally { do_action( 'wpml_switch_language', $previous ); }
                if ( is_wp_error( $url ) || ! is_string( $url ) ) { return self::error( 'native_url', 'The native term has no canonical URL.' ); }
            }
            $url = self::wpml_permalink( $url, $language );
            if ( self::$wpml_scan && null !== self::$wpml_scan->continuation ) { return self::$wpml_scan->continuation; }
            if ( ! is_string( $url ) ) { return self::error( 'native_url', 'The native language URL could not be verified.' ); }
        }
        return $url;
    }
    private static function creation_language( string $language ) {
        $requested = strtolower( str_replace( '_', '-', $language ) );
        if ( ! preg_match( '/^[a-z]{2,3}(?:-[a-z0-9]{2,8})*$/D', $requested ) ) { return self::error( 'create_language_unsupported', 'Supply a verified native default language.' ); }
        if ( function_exists( 'pll_get_post_language' ) ) { return self::error( 'create_language_unsupported', 'The installed Polylang provider has no certified default-language creation context adapter yet.' ); }
        if ( function_exists( 'has_filter' ) && ( has_filter( 'wpml_element_language_details' ) || defined( 'ICL_SITEPRESS_VERSION' ) ) ) {
            $code = apply_filters( 'wpml_default_language', null ); $languages = (array) apply_filters( 'wpml_active_languages', null, [ 'skip_missing' => 0 ] ); $locale = is_string( $code ) ? ( $languages[$code]['default_locale'] ?? '' ) : '';
            if ( ! is_string( $code ) || '' === $code || ! in_array( $requested, [ strtolower( $code ), strtolower( str_replace( '_', '-', (string) $locale ) ) ], true ) ) { return self::error( 'create_language_unsupported', 'Only the verified native default language can be created by this adapter. No item was inserted.' ); }
            return [ 'provider' => 'wpml', 'code' => $code ];
        }
        $locale = Nova_WordPress_GTranslate::active() ? Nova_WordPress_GTranslate::source() : ( function_exists( 'get_locale' ) ? strtolower( str_replace( '_', '-', get_locale() ) ) : '' );
        return ( Nova_WordPress_GTranslate::active() ? Nova_WordPress_GTranslate::matches_source( $requested ) : in_array( $requested, [ $locale, explode( '-', $locale )[0] ], true ) ) ? [ 'provider' => 'core', 'code' => $locale ] : self::error( 'create_language_unsupported', 'This site cannot create content in the requested language.' );
    }
    /** Request-local native language context; no persistent settings are changed. */
    public static function with_creation_language( array $target, callable $work ) {
        if ( ! isset( $target['language'] ) ) { return $work(); }
        $context = self::creation_language( $target['language'] ); if ( is_wp_error( $context ) ) { return $context; }
        if ( $context !== ( $target['native_language'] ?? null ) ) { return self::error( 'create_language_changed', 'The verified native default language changed before creation.' ); }
        if ( 'core' === $context['provider'] ) { return $work(); }
        $previous = apply_filters( 'wpml_current_language', null );
        if ( ! is_string( $previous ) || '' === $previous ) { return self::error( 'create_language_context', 'The native language context cannot be safely restored. No item was inserted.' ); }
        try { do_action( 'wpml_switch_language', $context['code'] ); if ( apply_filters( 'wpml_current_language', null ) !== $context['code'] ) { return self::error( 'create_language_context', 'The native default language context could not be activated.' ); } return $work(); }
        finally { do_action( 'wpml_switch_language', $previous ); }
    }
    public static function verify_created_language( string $resource, string $kind, int $id, array $target ) {
        if ( ! isset( $target['language'] ) ) { return true; } $context = self::creation_language( $target['language'] ); if ( is_wp_error( $context ) || $context !== ( $target['native_language'] ?? null ) ) { return self::error( 'create_language_readback', 'The created item language authority changed.' ); }
        if ( 'core' === $context['provider'] ) { return true; }
        $term = 'term' === $kind; $name = substr( $resource, strpos( $resource, ':' ) + 1 ); $object = $term ? get_term( $id, $name ) : null; $element = $term ? (int) ( $object->term_taxonomy_id ?? 0 ) : $id;
        $details = apply_filters( 'wpml_element_language_details', null, [ 'element_id' => $element, 'element_type' => ( $term ? 'tax_' : 'post_' ) . $name ] ); $language = is_object( $details ) ? ( $details->language_code ?? null ) : ( $details['language_code'] ?? null );
        return $language === $context['code'] ? true : self::error( 'create_language_readback', 'The witnessed native item was not saved in its requested default language. No duplicate will be inserted.' );
    }
    private const POST_DATE_TOKENS = [ '%year%' => '[0-9]{4}', '%monthnum%' => '[0-9]{2}', '%day%' => '[0-9]{2}', '%hour%' => '[0-9]{2}', '%minute%' => '[0-9]{2}', '%second%' => '[0-9]{2}' ];
    /** The post permalink structure when its only tags besides %postname% are post-date tags, e.g. /%year%/%monthnum%/%day%/%postname%/. */
    public static function dated_post_structure(): ?string {
        $structure = get_option( 'permalink_structure', '' );
        if ( ! is_string( $structure ) || 1 !== substr_count( $structure, '%postname%' ) ) { return null; }
        $rest = str_replace( '%postname%', '', $structure ); $dated = false;
        foreach ( array_keys( self::POST_DATE_TOKENS ) as $token ) { if ( false !== strpos( $rest, $token ) ) { $dated = true; $rest = str_replace( $token, '', $rest ); } }
        return $dated && ! preg_match( '/%[a-zA-Z0-9_]+%/', $rest ) ? $structure : null;
    }
    /**
     * NOVA addresses a post by its undated slug URL. Under a dated structure WordPress serves that post at
     * /<date>/<slug>/, so the two identify the same item when the native path is exactly the structure filled
     * with dates and the delivery's slug. Every other resource still requires the identical URL.
     */
    public static function same_native_url( string $actual, string $wanted, string $resource ): bool {
        if ( $actual === $wanted ) { return true; }
        if ( 'post_type:post' !== $resource || null === ( $structure = self::dated_post_structure() ) ) { return false; }
        $native = self::normalize_url( $actual ); $delivery = self::normalize_url( $wanted ); $home = self::normalize_url( self::site_home() );
        if ( is_wp_error( $native ) || is_wp_error( $delivery ) || is_wp_error( $home ) || $native['origin'] !== $delivery['origin'] || isset( wp_parse_url( $wanted )['query'] ) || isset( wp_parse_url( $actual )['query'] ) ) { return false; }
        $base = '/' === $home['path'] ? '' : $home['path'];
        if ( 0 !== strpos( $delivery['path'], $base . '/' ) ) { return false; }
        $slug = substr( $delivery['path'], strlen( $base ) + 1 ); if ( '' === $slug || false !== strpos( $slug, '/' ) ) { return false; }
        $pattern = preg_quote( rtrim( '/' . ltrim( $structure, '/' ), '/' ), '#' );
        $pattern = str_replace( array_merge( array_keys( self::POST_DATE_TOKENS ), [ '%postname%' ] ), array_merge( array_values( self::POST_DATE_TOKENS ), [ preg_quote( $slug, '#' ) ] ), $pattern );
        return 1 === preg_match( '#^' . preg_quote( $base, '#' ) . $pattern . '$#D', $native['path'] );
    }
    /** Expand taxonomy segments against existing terms, inside the writer's native language context. */
    private static function post_term_route( string $structure, string $home, string $path, array $language ) {
        global $wp_rewrite;
        $tokens = [ '%category%' => 'category' ];
        foreach ( $wp_rewrite->rewritecode ?? [] as $i => $tag ) {
            if ( in_array( $tag, [ '%tag%', '%post_tag%' ], true ) && 'tag=' === ( $wp_rewrite->queryreplace[$i] ?? '' ) ) {
                $tokens[$tag] = 'post_tag';
            }
        }
        $pieces = explode( '/', trim( $structure, '/' ) );
        $patterns = []; $fields = [];
        foreach ( $pieces as $index => $piece ) {
            if ( isset( $tokens[$piece] ) ) {
                $taxonomy = $tokens[$piece];
                if ( isset( $fields[$taxonomy] ) ) { return self::error( 'create_route', 'A taxonomy occurs twice in the post permalink.' ); }
                $fields[$taxonomy] = $index;
                $patterns[] = '(?P<' . $taxonomy . '>' . ( 'category' === $taxonomy ? '[^/]+(?:/[^/]+)*' : '[^/]+' ) . ')';
            } else {
                $patterns[] = str_replace( '%postname%', '[^/]+', preg_quote( $piece, '#' ) );
            }
        }
        if ( ! $fields ) { return [ $structure, [] ]; }
        $base = self::normalize_url( $home ); if ( is_wp_error( $base ) ) { return $base; }
        $pattern = '#^' . preg_quote( rtrim( $base['path'], '/' ), '#' ) . '/' . implode( '/', $patterns ) . '$#D';
        if ( ! preg_match( $pattern, $path, $match ) ) { return self::error( 'create_route', 'The planned URL does not match the post taxonomy permalink.' ); }
        $terms = [];
        foreach ( $fields as $taxonomy => $index ) {
            $object = get_taxonomy( $taxonomy );
            if ( ! $object || ! is_object_in_taxonomy( 'post', $taxonomy ) || ! current_user_can( $object->cap->assign_terms ) ) { return self::error( 'permission', 'The publishing user cannot assign the permalink taxonomy.', 403 ); }
            $id = 0;
            foreach ( explode( '/', $match[$taxonomy] ) as $segment ) {
                $slug = sanitize_title( rawurldecode( $segment ) );
                $args = [ 'taxonomy' => $taxonomy, 'hide_empty' => false, 'slug' => $slug, 'number' => 2 ];
                if ( 'category' === $taxonomy ) { $args['parent'] = $id; }
                if ( ( $language['provider'] ?? '' ) === 'polylang' && function_exists( 'pll_is_translated_taxonomy' ) && pll_is_translated_taxonomy( $taxonomy ) ) { $args['lang'] = $language['code']; }
                $found = get_terms( $args );
                if ( ! is_array( $found ) || count( $found ) !== 1 || rawurldecode( $found[0]->slug ) !== rawurldecode( $segment ) ) {
                    return self::error( 'create_route', 'The permalink must identify one existing term at each level of its taxonomy path.' );
                }
                $id = (int) $found[0]->term_id;
            }
            $terms[$taxonomy] = $id;
            $pieces[$index] = $match[$taxonomy];
        }
        return [ '/' . implode( '/', $pieces ) . '/', $terms ];
    }

    /** Derive native routing from the site's registered permalink structure only. */
    public static function creation( string $resource, string $url, ?string $language = null, ?array $provider_context = null, bool $dated_posts = false, bool $post_terms = false ) {
        $language_home = $provider_context['home'] ?? null;
        $wanted = self::owned_url( $url, $language_home ); if ( is_wp_error( $wanted ) ) { return $wanted; }
        if ( isset( wp_parse_url( $wanted['identity'] )['query'] ) ) { return self::error( 'create_route', 'Creation requires a native pretty permalink without query parameters.' ); }
        $native_language = $provider_context; if ( null === $native_language && null !== $language ) { $native_language = self::creation_language( $language ); if ( is_wp_error( $native_language ) ) { return $native_language; } }
        global $wp_rewrite;
        $term = 0 === strpos( $resource, 'taxonomy:' ); $name = substr( $resource, strpos( $resource, ':' ) + 1 ); $object = $term ? get_taxonomy( $name ) : get_post_type_object( $name );
        if ( ! is_object( $object ) || ! is_object( $wp_rewrite ) ) { return self::error( 'create_route', 'The native endpoint permalink structure is unavailable.' ); }
        $token = $term ? '%' . $name . '%' : ( 'page' === $name ? '%pagename%' : '%postname%' );
        if ( $term || ! in_array( $name, [ 'post', 'page' ], true ) ) { $structure = $wp_rewrite->get_extra_permastruct( $name ); if ( ! $term ) { $token = '%' . $name . '%'; } }
        else { $structure = 'page' === $name ? $wp_rewrite->get_page_permastruct() : get_option( 'permalink_structure', '' ); }
        // Writers that verify with same_native_url() opt in: a dated post structure is planned at the undated
        // slug URL NOVA delivers, and the dated permalink WordPress gives that post is accepted afterwards.
        $dated = $dated_posts && ! $term && 'post' === $name && null !== self::dated_post_structure();
        if ( $dated ) { $structure = '/%postname%/'; }
        $route_terms = [];
        if ( $post_terms && 'post_type:post' === $resource && is_string( $structure ) && preg_match( '/%(category|tag|post_tag)%/', $structure ) ) {
            $route = self::post_term_route( $structure, $language_home ?? self::site_home(), $wanted['path'], $native_language ?? [] );
            if ( is_wp_error( $route ) ) { return $route; }
            [ $structure, $route_terms ] = $route;
        }
        if ( ! is_string( $structure ) || substr_count( $structure, $token ) !== 1 || preg_match( '/%[a-zA-Z0-9_]+%/', str_replace( $token, '', $structure ) ) ) { return self::error( 'create_route', 'This native permalink structure needs an explicit certified creation adapter.' ); }
        if ( isset( $provider_context['code'] ) && 'wpml' === $provider_context['provider'] && ! in_array( $name, [ 'post', 'page' ], true ) ) {
            $base = trim( (string) ( $object->rewrite['slug'] ?? '' ), '/' );
            $suffix = '/' . $base . '/' . $token;
            $path = rtrim( '/' . ltrim( $structure, '/' ), '/' );
            if ( '' !== $base && substr( $path, -strlen( $suffix ) ) === $suffix ) {
                $localized = apply_filters( 'wpml_get_translated_slug', $base, $name, $provider_context['code'], $term ? 'taxonomy' : 'post' );
                if ( ! is_string( $localized ) || '' === $localized ) { return self::error( 'create_route', 'WPML did not return the registered route base.' ); }
                $structure = substr( $path, 0, -strlen( $suffix ) ) . '/' . trim( $localized, '/' ) . '/' . $token;
            }
        }
        $route_home = $language_home ?? self::site_home();
        if ( null === $language_home && ( $native_language['provider'] ?? '' ) === 'wpml' ) { $route_home = apply_filters( 'wpml_permalink', rtrim( $route_home, '/' ) . '/', $native_language['code'], true ); }
        if ( ! is_string( $route_home ) ) { return self::error( 'create_route', 'The native default-language home URL is unavailable.' ); }
        $marker = 'nova-mapped-route-slot'; $route = self::owned_url( rtrim( $route_home, '/' ) . '/' . ltrim( str_replace( $token, $marker, $structure ), '/' ), $language_home ); if ( is_wp_error( $route ) ) { return $route; }
        $sides = explode( $marker, $route['path'] ); if ( count( $sides ) !== 2 || 0 !== strpos( $wanted['path'], $sides[0] ) || ( '' !== $sides[1] && substr( $wanted['path'], -strlen( $sides[1] ) ) !== $sides[1] ) ) { return self::error( 'create_route', 'The planned URL does not match this endpoint’s native permalink route.' ); }
        $tail = substr( $wanted['path'], strlen( $sides[0] ) ); if ( '' !== $sides[1] ) { $tail = substr( $tail, 0, -strlen( $sides[1] ) ); } $segments = explode( '/', $tail );
        $hierarchical = $term ? ! empty( $object->rewrite['hierarchical'] ) : ! empty( $object->hierarchical );
        if ( ! $tail || ( ! $hierarchical && count( $segments ) !== 1 ) ) { return self::error( 'create_route', 'The planned URL hierarchy is unsupported by this endpoint.' ); }
        foreach ( $segments as $segment ) { $slug = rawurldecode( $segment ); if ( '' === $slug || strlen( $slug ) > 180 || sanitize_title( $slug ) !== $slug ) { return self::error( 'create_slug', 'The planned URL must use canonical native slugs.' ); } }
        $slug = rawurldecode( array_pop( $segments ) ); $parent = 0;
        if ( $segments ) { $parentUrl = $wanted['origin'] . $sides[0] . implode( '/', $segments ) . $sides[1]; $resolved = self::resolve( $parentUrl, $resource, null, $language_home ); if ( is_wp_error( $resolved ) ) { return $resolved; } $parent = $resolved['reference_id']; }
        $occupied = self::resolve( $url, null, null, $language_home ); if ( ! is_wp_error( $occupied ) ) { return self::error( 'target_exists', 'The planned URL already belongs to an existing native item.' ); } if ( 'nova_mapped_target_not_found' !== $occupied->get_error_code() ) { return $occupied; }
        // Dated posts are not found by their undated URL. WordPress would rename a second post with this slug.
        if ( $dated && get_posts( [ 'post_type' => 'post', 'name' => $slug, 'post_status' => [ 'publish', 'future', 'private', 'pending' ], 'posts_per_page' => 1, 'offset' => 0, 'fields' => 'ids', 'suppress_filters' => true ] ) ) { return self::error( 'target_exists', 'A post with this slug already exists.' ); }
        return [ 'slug' => $slug, 'parent' => $parent, 'target_url' => $wanted['identity'] ] + ( $route_terms ? [ 'route_terms' => $route_terms ] : [] ) + ( null !== $language ? [ 'language' => $language, 'native_language' => $native_language ] : [] );
    }
    private static function routing_resources() {
        if ( ! current_user_can( 'manage_options' ) && ! Nova_Bridge_Suite_Posting_Actor::eligible( get_current_user_id() ) ) { return self::error( 'permission', 'The configured publishing user cannot inspect site URLs.', 403 ); }
        // URL ownership includes public objects outside the REST mapping catalog and
        // objects this actor cannot edit. Permissions are checked after collisions.
        $resources = [];
        foreach ( [ 'post_type' => get_post_types( [ 'public' => true ], 'names' ), 'taxonomy' => get_taxonomies( [ 'public' => true ] ) ] as $kind => $names ) {
            foreach ( $names as $name ) { $resources[] = [ 'type' => $kind, $kind => $name, 'id' => $kind . ':' . $name ]; }
        }
        return $resources;
    }

    /** Native slugs and IDs are candidate hints only; the complete URL decides ownership. */
    private static function url_candidates( string $url ): array {
        $parts = wp_parse_url( $url ); $values = explode( '/', trim( $parts['path'] ?? '', '/' ) );
        $query = []; parse_str( $parts['query'] ?? '', $query );
        foreach ( $query as $value ) { if ( is_string( $value ) ) { $values = array_merge( $values, explode( '/', $value ) ); } }
        $slugs = []; $ids = [];
        foreach ( $values as $value ) {
            foreach ( [ $value, rawurldecode( $value ), sanitize_title( rawurldecode( $value ) ), sanitize_title( $value, '', 'query' ) ] as $slug ) {
                if ( '' !== $slug ) { $slugs[$slug] = $slug; }
            }
            if ( ctype_digit( $value ) && (int) $value > 0 ) { $ids[(int) $value] = (int) $value; }
        }
        foreach ( [ 'page_on_front', 'page_for_posts' ] as $option ) { $id = (int) get_option( $option ); if ( $id > 0 ) { $ids[$id] = $id; } }
        $id = (int) url_to_postid( $url ); if ( $id > 0 ) { $ids[$id] = $id; }
        return [ 'slugs' => array_values( $slugs ), 'ids' => array_values( $ids ) ];
    }

    /** Custom links and embedded rewrite tokens can hide the native slug. */
    private static function filtered_links( string $kind, string $name ): bool {
        global $wp_rewrite;
        $structure = ''; $tokens = '';
        if ( 'taxonomy' === $kind ) {
            $hooks = [ 'term_link', 'pre_term_link' ];
            if ( 'category' === $name ) { $hooks[] = 'category_link'; }
            if ( 'post_tag' === $name ) { $hooks[] = 'tag_link'; }
            $structure = $wp_rewrite->get_extra_permastruct( $name );
            $tokens = preg_quote( '%' . $name . '%', '#' );
        } elseif ( 'page' === $name ) {
            $hooks = [ 'page_link', '_get_page_link' ];
            $structure = $wp_rewrite->get_page_permastruct(); $tokens = '%pagename%';
        } elseif ( 'post' === $name ) {
            $hooks = [ 'post_link', 'pre_post_link' ];
            $structure = get_option( 'permalink_structure', '' ); $tokens = '%postname%|%post_id%';
        } elseif ( 'attachment' === $name ) { $hooks = [ 'attachment_link' ]; }
        else {
            $hooks = [ 'post_type_link' ];
            $structure = $wp_rewrite->get_extra_permastruct( $name );
            $tokens = preg_quote( '%' . $name . '%', '#' );
        }
        if ( is_string( $structure ) && '' !== $structure && ! preg_match( '#(?:^|/)(?:' . $tokens . ')(?:/|$)#', $structure ) ) { return true; }
        $hooks[] = 'wpml_permalink';
        foreach ( $hooks as $hook ) { if ( false !== has_filter( $hook ) ) { return true; } }
        return false;
    }

    /** Read indexed native candidates without WP_Query pagination or language filters. */
    private static function candidate_ids( array $resource, array $candidates, int $after, bool $filtered ) {
        global $wpdb;
        $term = 'taxonomy' === $resource['type']; $name = $resource[$term ? 'taxonomy' : 'post_type'];
        $table = '`' . str_replace( '`', '``', $term ? $wpdb->terms : $wpdb->posts ) . '`';
        $column = $term ? 'item.term_id' : 'item.ID'; $slug = $term ? 'item.slug' : 'item.post_name';
        $args = [ $name, $after ];
        if ( $term ) {
            $taxonomy = '`' . str_replace( '`', '``', $wpdb->term_taxonomy ) . '`';
            $from = "$table AS item INNER JOIN $taxonomy AS taxonomy ON taxonomy.term_id=item.term_id";
            $where = 'taxonomy.taxonomy=%s AND item.term_id>%d';
        } else {
            $from = "$table AS item";
            $statuses = "'publish','draft','private','pending','future'" . ( 'attachment' === $name ? ",'inherit'" : '' );
            $where = "item.post_type=%s AND item.ID>%d AND item.post_status IN ($statuses)";
        }
        if ( ! $filtered ) {
            $selectors = [];
            if ( $candidates['slugs'] ) { $selectors[] = $slug . ' IN (' . implode( ',', array_fill( 0, count( $candidates['slugs'] ), '%s' ) ) . ')'; $args = array_merge( $args, $candidates['slugs'] ); }
            if ( $candidates['ids'] ) { $selectors[] = $column . ' IN (' . implode( ',', array_fill( 0, count( $candidates['ids'] ), '%d' ) ) . ')'; $args = array_merge( $args, $candidates['ids'] ); }
            $where .= ' AND (' . ( $selectors ? implode( ' OR ', $selectors ) : '1=0' ) . ')';
        }
        $args[] = self::BATCH;
        $ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT $column FROM $from WHERE $where ORDER BY $column ASC LIMIT %d", ...$args ) );
        return is_array( $ids ) && count( $ids ) <= self::BATCH && empty( $wpdb->last_error ) ? $ids : self::error( 'target_scan', 'Native URL candidates could not be inspected.', 503 );
    }

    /** Resolve native candidates, preserving exact hierarchy, taxonomy and language. */
    public static function resolve( string $url, ?string $resource_hint = null, ?string $language = null, ?string $language_home = null ) {
        $wanted = self::owned_url( $url, $language_home ); if ( is_wp_error( $wanted ) ) { return $wanted; }
        $matches = []; $resources = self::routing_resources();
        if ( is_wp_error( $resources ) ) { return $resources; }
        $candidates = self::url_candidates( $wanted['identity'] );
        foreach ( $resources as $resource ) {
            $term = 'taxonomy' === $resource['type']; $name = $resource[$term ? 'taxonomy' : 'post_type'];
            $filtered = self::filtered_links( $resource['type'], $name ); $after = 0;
            do {
                $ids = self::candidate_ids( $resource, $candidates, $after, $filtered );
                if ( is_wp_error( $ids ) ) { return $ids; }
                foreach ( $ids as $id ) {
                    $id = (int) $id;
                    if ( $id <= $after ) { return self::error( 'target_scan', 'Native URL candidate traversal did not advance.', 503 ); }
                    $after = $id;
                    $native = self::native_url( $resource['id'], $term ? 'term' : 'post', $id );
                    if ( is_wp_error( $native ) ) {
                        if ( self::$wpml_scan && self::$wpml_scan->continuation === $native ) { return $native; }
                        continue;
                    }
                    $identity = self::normalize_url( $native );
                    if ( is_wp_error( $identity ) || $identity['identity'] !== $wanted['identity'] ) { continue; }
                    $key = ( $term ? 'term:' : 'post:' ) . $id; $matches[$key] = [ 'resource_id' => $resource['id'], 'reference_type' => $term ? 'term' : 'post', 'reference_id' => $id, 'url' => $native ];
                    if ( count( $matches ) > 1 ) { return self::error( 'target_ambiguous', 'Several native items claim this URL. Resolve their canonical links before rewriting.', 409 ); }
                }
            } while ( count( $ids ) === self::BATCH );
        }
        if ( ! $matches ) { return self::error( 'target_not_found', 'No editable native item has this exact site URL.', 404 ); }
        $target = reset( $matches ); $target['requested_url'] = $wanted['identity'];
        if ( null !== $resource_hint && $resource_hint !== $target['resource_id'] ) { return self::error( 'target_resource_mismatch', 'The URL belongs to a different native destination.', 409 ); }
        if ( ! current_user_can( 'term' === $target['reference_type'] ? 'edit_term' : 'edit_post', $target['reference_id'] ) ) { return self::error( 'target_permission', 'The configured mapping actor cannot edit the resolved native item.', 403 ); }
        if ( null !== $language && '' !== $language ) { return self::language_target( $target, $language ); }
        return $target;
    }
    private static function language_target( array $target, string $language ) {
        $requested = strtolower( str_replace( '_', '-', $language ) );
        if ( ! preg_match( '/^[a-z]{2,3}(?:-[a-z0-9]{2,8})*$/D', $requested ) ) { return self::error( 'target_language', 'Supply a recognized BCP47 target language.' ); }
        $term = 'term' === $target['reference_type']; $name = substr( $target['resource_id'], strpos( $target['resource_id'], ':' ) + 1 ); $id = $target['reference_id'];
        if ( function_exists( 'pll_get_post_language' ) && function_exists( 'pll_get_term_language' ) ) {
            $source = $term ? pll_get_term_language( $id, 'slug' ) : pll_get_post_language( $id, 'slug' ); $codes = (array) pll_languages_list( [ 'fields' => 'slug' ] ); $locales = (array) pll_languages_list( [ 'fields' => 'locale' ] ); $code = null;
            $records = [];
            foreach ( $codes as $index => $candidate ) { $records[] = [ 'code' => (string) $candidate, 'locale' => (string) ( $locales[$index] ?? '' ) ]; }
            $code = Nova_WordPress_Native_Language::code( $requested, $records );
            if ( ! is_string( $source ) || '' === $source || null === $code ) { return self::error( 'target_language_unavailable', 'The requested language cannot be verified by the installed multilingual provider.', 409 ); }
            $translated = $source === $code ? $id : (int) ( $term ? pll_get_term( $id, $code ) : pll_get_post( $id, $code ) );
            if ( $translated < 1 || ( $term ? pll_get_term_language( $translated, 'slug' ) : pll_get_post_language( $translated, 'slug' ) ) !== $code || (int) ( $term ? pll_get_term( $translated, $source ) : pll_get_post( $translated, $source ) ) !== $id ) { return self::error( 'target_translation_missing', 'No verified native translation exists for this URL and language.', 409 ); }
        } elseif ( function_exists( 'has_filter' ) && ( has_filter( 'wpml_element_language_details' ) || defined( 'ICL_SITEPRESS_VERSION' ) ) ) {
            $element = $term ? WP_Term::get_instance( $id, $name ) : null; $elementId = $term ? (int) ( $element->term_taxonomy_id ?? 0 ) : $id; $type = ( $term ? 'tax_' : 'post_' ) . $name;
            $details = apply_filters( 'wpml_element_language_details', null, [ 'element_id' => $elementId, 'element_type' => $type ] ); $source = is_object( $details ) ? ( $details->language_code ?? '' ) : ( $details['language_code'] ?? '' ); $code = null;
            $records = [];
            foreach ( (array) apply_filters( 'wpml_active_languages', null, [ 'skip_missing' => 0 ] ) as $candidate => $data ) {
                $records[] = [ 'code' => (string) ( $data['language_code'] ?? $data['code'] ?? $candidate ), 'locale' => (string) ( $data['default_locale'] ?? '' ) ];
            }
            $code = Nova_WordPress_Native_Language::code( $requested, $records );
            if ( ! is_string( $source ) || '' === $source || null === $code ) { return self::error( 'target_language_unavailable', 'The requested language cannot be verified by the installed multilingual provider.', 409 ); }
            $translated = $source === $code ? $id : (int) apply_filters( 'wpml_object_id', $id, $name, false, $code );
            $translatedObject = $term && $translated ? WP_Term::get_instance( $translated, $name ) : null; $translatedElement = $term ? (int) ( $translatedObject->term_taxonomy_id ?? 0 ) : $translated;
            $translatedDetails = apply_filters( 'wpml_element_language_details', null, [ 'element_id' => $translatedElement, 'element_type' => $type ] ); $actualCode = is_object( $translatedDetails ) ? ( $translatedDetails->language_code ?? '' ) : ( $translatedDetails['language_code'] ?? '' );
            if ( $translated < 1 || $actualCode !== $code || (int) apply_filters( 'wpml_object_id', $translated, $name, false, $source ) !== $id ) { return self::error( 'target_translation_missing', 'No verified native translation exists for this URL and language.', 409 ); }
        } else {
            $locale = Nova_WordPress_GTranslate::active() ? Nova_WordPress_GTranslate::source() : ( function_exists( 'get_locale' ) ? strtolower( str_replace( '_', '-', get_locale() ) ) : '' );
            if ( Nova_WordPress_GTranslate::active() ? ! Nova_WordPress_GTranslate::matches_source( $requested ) : ( $requested !== $locale && $requested !== explode( '-', $locale )[0] ) ) { return self::error( 'target_language_unsupported', 'This site cannot verify a separate native item for the requested language.', 409 ); }
            return $target + [ 'language' => $language ];
        }
        if ( ! current_user_can( $term ? 'edit_term' : 'edit_post', $translated ) ) { return self::error( 'target_permission', 'The configured actor cannot edit the translated item.', 403 ); }
        $url = self::native_url( $target['resource_id'], $target['reference_type'], $translated ); if ( is_wp_error( $url ) ) { return $url; } $owned = self::owned_url( $url ); if ( is_wp_error( $owned ) ) { return $owned; }
        $target['reference_id'] = $translated; $target['url'] = $url; $target['language'] = $language; return $target;
    }
}

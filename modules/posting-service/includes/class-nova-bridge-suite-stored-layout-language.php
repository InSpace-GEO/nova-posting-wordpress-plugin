<?php
/** Resolve an authenticated delivery locale against WordPress's installed language provider. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__ . '/class-nova-wordpress-delivery-host.php';
require_once __DIR__ . '/class-nova-wordpress-native-language.php';
require_once __DIR__ . '/class-nova-bridge-suite-draft-slug.php';
require_once __DIR__ . '/class-nova-wordpress-gtranslate.php';
final class Nova_Bridge_Suite_Stored_Layout_Language {
    private static function error( string $message ): WP_Error {
        return new WP_Error( 'nova_stored_layout_language', $message, [ 'status' => 409 ] );
    }

    private static function locale( string $value ): string {
        return strtolower( str_replace( '_', '-', $value ) );
    }

    public static function provider(): string {
        // Polylang can expose compatibility hooks with the same names as WPML's.
        if ( function_exists( 'pll_get_post_language' ) ) { return 'polylang'; }
        if ( defined( 'ICL_SITEPRESS_VERSION' ) || ( function_exists( 'has_filter' ) && has_filter( 'wpml_element_language_details' ) ) ) { return 'wpml'; }
        return 'core';
    }

    private static function native_default() {
        if ( self::provider() === 'polylang' ) { return pll_default_language( 'slug' ); }
        if ( self::provider() === 'wpml' ) { return apply_filters( 'wpml_default_language', null ); }
        if ( Nova_WordPress_GTranslate::active() ) { return Nova_WordPress_GTranslate::source(); }
        $locale = get_option( 'WPLANG', null );
        if ( null === $locale ) { $locale = function_exists( 'get_locale' ) ? get_locale() : 'en_US'; }
        return is_string( $locale ) ? str_replace( '_', '-', '' === $locale ? 'en_US' : $locale ) : self::error( 'The native WordPress locale is unavailable.' );
    }

    /** These homes come exclusively from the active plugin. A delivery cannot authorize its own domain. */
    private static function languages( string $provider ) {
        $languages = [];
        if ( 'polylang' === $provider ) {
            if ( ! function_exists( 'pll_languages_list' ) || ! function_exists( 'pll_home_url' ) ) { return self::error( 'The installed Polylang language API is incomplete.' ); }
            $codes = pll_languages_list( [ 'fields' => 'slug', 'hide_empty' => 0 ] );
            $locales = pll_languages_list( [ 'fields' => 'locale', 'hide_empty' => 0 ] );
            if ( ! is_array( $codes ) || ! is_array( $locales ) || count( $codes ) !== count( $locales ) ) { return self::error( 'The Polylang language catalog is unavailable.' ); }
            $locales = array_values( $locales );
            foreach ( array_values( $codes ) as $index => $code ) {
                $languages[] = [ 'code' => $code, 'locale' => $locales[$index], 'home' => self::polylang_routing_home( $code ) ];
            }
        } else {
            $records = apply_filters( 'wpml_active_languages', null, [ 'skip_missing' => 0 ] );
            global $sitepress;
            // WPML's front-end switcher filter can be empty during REST and cron.
            if ( empty( $records ) && is_callable( [ $sitepress, 'get_active_languages' ] ) ) { $records = $sitepress->get_active_languages(); }
            foreach ( (array) $records as $key => $record ) {
                $code = $record['language_code'] ?? $record['code'] ?? $key;
                if ( ! is_string( $code ) || '' === $code ) { continue; }
                $locale = $record['default_locale'] ?? '';
                if ( '' === $locale && is_callable( [ $sitepress, 'get_locale' ] ) ) { $locale = $sitepress->get_locale( $code ); }
                // A switcher's url may point at the current article. Convert the installation home instead.
                $home = is_callable( [ $sitepress, 'language_url' ] ) ? $sitepress->language_url( $code, true ) : apply_filters( 'wpml_permalink', rtrim( Nova_WordPress_Delivery_Host::site_home(), '/' ) . '/', $code );
                $languages[] = [ 'code' => $code, 'locale' => $locale, 'home' => $home ];
            }
        }
        return $languages;
    }

    private static function polylang_routing_home( $code ) {
        $home = pll_home_url( $code );
        if ( 'page' !== get_option( 'show_on_front' ) || ! function_exists( 'PLL' ) || ! is_callable( [ PLL()->links ?? null, 'get_home_url' ] ) ) { return $home; }
        // For a translated static front page Polylang's search home is the language
        // base. Its ordinary home can instead be the permalink of the front page.
        $base = PLL()->links->get_home_url( $code, true );
        if ( $home === $base || ! is_string( $home ) || ! is_string( $base ) ) { return $home; }
        $front_id = pll_get_post( (int) get_option( 'page_on_front' ), $code );
        if ( ! $front_id || untrailingslashit( $home ) !== untrailingslashit( (string) get_permalink( $front_id ) ) ) { return $home; }
        $front = Nova_Bridge_Suite_Mapped_Content_Target::normalize_url( $home );
        $route = Nova_Bridge_Suite_Mapped_Content_Target::normalize_url( $base );
        if ( is_wp_error( $front ) || is_wp_error( $route ) || null !== wp_parse_url( $home, PHP_URL_QUERY ) || null !== wp_parse_url( $base, PHP_URL_QUERY )
            || $front['origin'] !== $route['origin'] || 0 !== strpos( $front['path'], rtrim( $route['path'], '/' ) . '/' ) ) { return $home; }
        return $base;
    }

    private static function context( string $language, string $type = '', ?string $url = null, bool $resolve_delivery_host = false, bool $allow_missing_prefix = false, array $identity = [], bool $allow_shared_wpml = false ) {
        $provider = self::provider();
        $records = self::languages( $provider );
        if ( is_wp_error( $records ) ) { return $records; }
        $contexts = [];
        $homes = [];
        foreach ( $records as $record ) {
            $home = Nova_Bridge_Suite_Mapped_Content_Target::normalize_url( $record['home'] );
            if ( is_wp_error( $home ) || null !== parse_url( $record['home'], PHP_URL_QUERY ) || ! is_string( $record['code'] ) || ! is_string( $record['locale'] ) ) { return self::error( 'This language setup requires verified pretty-permalink homes.' ); }
            $homes[] = [ 'url' => $home, 'code' => $record['code'] ];
            $contexts[$record['code']] = [ 'provider' => $provider, 'code' => $record['code'], 'locale' => $record['locale'], 'home' => $home['identity'], 'post_type' => $type, 'routing_version' => 2 ];
        }
        $native_code = Nova_WordPress_Native_Language::code( $language, $records );
        if ( null === $native_code ) { return self::error( 'The requested delivery language does not match exactly one configured language.' ); }
        $context = $contexts[$native_code];
        if ( $type !== '' ) {
            if ( 'polylang' === $provider && ( ! function_exists( 'pll_is_translated_post_type' ) || ! pll_is_translated_post_type( $type ) ) ) { return self::error( 'Polylang does not translate the mapped post type.' ); }
            if ( 'wpml' === $provider && false === apply_filters( 'wpml_is_translated_post_type', null, $type ) ) { return self::error( 'WPML does not translate the mapped post type.' ); }
        }
        if ( null !== $url ) {
            if ( $resolve_delivery_host ) {
                $url = Nova_WordPress_Delivery_Host::canonicalize( $url, $context['home'], array_column( $records, 'home' ) );
                $context['delivery_url'] = $url;
            }
            $target = Nova_Bridge_Suite_Mapped_Content_Target::normalize_url( $url );
            if ( is_wp_error( $target ) || null !== parse_url( $url, PHP_URL_QUERY ) ) { return self::error( 'The delivery requires an exact native pretty permalink.' ); }
            if ( $identity && 'polylang' === $provider ) {
                $shared = Nova_Bridge_Suite_Translation_Source::shared_polylang_url( $identity, $context, $target );
                if ( is_wp_error( $shared ) ) { return $shared; }
                if ( $shared ) {
                    $network = Nova_WordPress_Delivery_Host::network_route();
                    foreach ( [ $url, $shared ] as $address ) {
                        $verified = Nova_WordPress_Delivery_Host::verify_network_destination( $address, $network );
                        if ( is_wp_error( $verified ) ) { return $verified; }
                    }
                    return self::context( $language, $type, $shared, true );
                }
            }
            // /en/ belongs to English even when the default language also owns the root of this host.
            $owners = [];
            foreach ( $homes as $candidate ) {
                $home = $candidate['url'];
                if ( $home['origin'] !== $target['origin'] || ( '/' !== $home['path'] && $home['path'] !== $target['path'] && 0 !== strpos( $target['path'], $home['path'] . '/' ) ) ) { continue; }
                $owners[strlen( $home['path'] )][] = $candidate['code'];
            }
            if ( $allow_missing_prefix && 'polylang' === $provider && ( ! $owners || $owners[max( array_keys( $owners ) )] !== [ $context['code'] ] ) ) {
                $site = Nova_Bridge_Suite_Mapped_Content_Target::normalize_url( Nova_WordPress_Delivery_Host::site_home() );
                $home = Nova_Bridge_Suite_Mapped_Content_Target::normalize_url( $context['home'] );
                if ( ! is_wp_error( $site ) && $site['origin'] === $target['origin'] && $site['origin'] === $home['origin'] ) {
                    $base = rtrim( $site['path'], '/' ) . '/';
                    $relative = substr( $target['path'], strlen( $base ) );
                    $explicit_language = in_array( explode( '/', $relative )[0], array_column( $records, 'code' ), true );
                    if ( ! $explicit_language && ( ! $owners || max( array_keys( $owners ) ) === strlen( $site['path'] ) ) && 0 === strpos( $home['path'], $base ) && 0 === strpos( $target['path'], $base ) && '' !== $relative ) {
                        $candidate = rtrim( $context['home'], '/' ) . '/' . substr( $target['path'], strlen( $base ) ) . ( '/' === substr( $url, -1 ) ? '/' : '' );
                        $network = function_exists( 'is_multisite' ) && is_multisite() ? [ 'blog_id' => get_current_blog_id(), 'home' => $site['identity'] ] : null;
                        foreach ( [ $url, $candidate ] as $address ) {
                            $verified = Nova_WordPress_Delivery_Host::verify_network_destination( $address, $network );
                            if ( is_wp_error( $verified ) ) { return $verified; }
                        }
                        // Recheck the complete candidate, including nested language homes, without another fallback.
                        return self::context( $language, $type, $candidate, true );
                    }
                }
            }
            $owner_codes = $owners ? $owners[max( array_keys( $owners ) )] : [];
            if ( $owner_codes !== [ $context['code'] ] ) {
                if ( $allow_shared_wpml && $identity && 'wpml' === $provider && $owner_codes === [ self::native_default() ] ) {
                    $source_code = $owner_codes[0];
                    $id = Nova_Bridge_Suite_Translation_Source::shared_wpml_original( $identity, $context, $target, $source_code );
                    if ( is_wp_error( $id ) ) { return $id; }
                    if ( $id ) {
                        $candidate = self::shared_wpml_destination( $id, $contexts[$source_code], $context, $target, $linked_id );
                        if ( is_wp_error( $candidate ) ) { return $candidate; }
                        foreach ( [ $url, $candidate ] as $address ) {
                            $verified = Nova_WordPress_Delivery_Host::verify_network_destination( $address, Nova_WordPress_Delivery_Host::network_route() );
                            if ( is_wp_error( $verified ) ) { return $verified; }
                        }
                        $resolved = self::context( $language, $type, $candidate, true );
                        if ( ! is_wp_error( $resolved ) ) { $resolved['linked_draft_id'] = $linked_id; }
                        return $resolved;
                    }
                }
                return self::error( 'The destination URL does not belong to the configured home for the requested language.' );
            }
        }
        return $context;
    }

    private static function wpml_post_url( int $id, array $context ) {
        $context['post_type'] = get_post_type( $id );
        if ( ! current_user_can( 'edit_post', $id ) || self::post_language( $id, $context ) !== $context['code'] ) { return self::error( 'The shared page language or permissions changed.' ); }
        return self::in_language( $context, static function () use ( $id, $context ) {
            if ( 'publish' === get_post_status( $id ) ) { return get_permalink( $id ); }
            if ( 'draft' === get_post_status( $id ) ) {
                $sample = Nova_Bridge_Suite_Draft_Slug::permalink( $id );
                if ( $sample ) { return self::draft_url( $sample, [ 'native_language' => $context ] ); }
            }
            return self::error( 'The shared page has no verifiable native permalink.' );
        } );
    }

    private static function shared_wpml_destination( int $id, array $source, array $destination, array $requested, ?int &$linked_id ) {
        $url = self::wpml_post_url( $id, $source );
        if ( is_wp_error( $url ) ) { return $url; }
        $actual = Nova_Bridge_Suite_Mapped_Content_Target::normalize_url( $url );
        $base = rtrim( $source['home'], '/' ) . '/';
        if ( is_wp_error( $actual ) || $actual['identity'] !== $requested['identity'] || 0 !== strpos( $actual['identity'], $base ) ) { return self::error( 'The shared original no longer has the retained permalink.' ); }
        $type = get_post_type( $id );
        $linked = (int) apply_filters( 'wpml_object_id', $id, $type, false, $destination['code'] );
        if ( $linked ) {
            if ( get_post_type( $linked ) !== $type || (int) apply_filters( 'wpml_object_id', $linked, $type, false, $source['code'] ) !== $id ) { return self::error( 'WPML could not confirm the linked translation.' ); }
            $url = self::wpml_post_url( $linked, $destination );
            if ( is_wp_error( $url ) ) { return $url; }
            if ( 'publish' === get_post_status( $linked ) ) {
                // WPML can rewrite a translated page's parent during the native save.
                // Keep its existing permalink when the two hierarchies intentionally differ.
                if ( get_post_type_object( $type )->hierarchical && apply_filters( 'wpml_sync_parent_for_post_type', get_option( 'icl_sitepress_settings', [] )['sync_page_parent'] ?? false, $type ) ) {
                    $source_parent = (int) get_post( $id )->post_parent;
                    $translated_parent = $source_parent ? (int) apply_filters( 'wpml_object_id', $source_parent, $type, false, $destination['code'] ) : 0;
                    if ( $translated_parent !== (int) get_post( $linked )->post_parent ) { return self::error( 'WPML parent synchronization could change the existing translation URL. Check the linked parent pages before updating.' ); }
                }
                $resource = 'post_type:' . $type;
                $url = Nova_Bridge_Suite_Mapped_Content_Target::native_url( $resource, 'post', $linked );
                if ( is_wp_error( $url ) ) { return $url; }
                $found = self::resolve( $url, $resource, $destination['code'] );
                if ( is_wp_error( $found ) ) { return $found; }
                if ( (int) $found['reference_id'] !== $linked ) { return self::error( 'A different page claims the linked translation URL.' ); }
            }
            $linked_id = $linked;
            return $url;
        }
        $candidate = rtrim( $destination['home'], '/' ) . '/' . substr( $actual['identity'], strlen( $base ) ) . '/';
        $found = self::resolve( $candidate, 'post_type:' . $type, $destination['code'] );
        if ( ! is_wp_error( $found ) ) { return self::error( 'The proposed translation URL already belongs to an unlinked page.' ); }
        return 'nova_mapped_target_not_found' === $found->get_error_code() ? $candidate : $found;
    }

    public static function term_language_code( string $language, string $type ) {
        if ( '' === $language || ! self::is_multilingual_post_provider() ) { return ''; }
        $context = self::context( $language, $type );
        return is_wp_error( $context ) ? $context : $context['code'];
    }

    public static function language_home( string $language ) {
        if ( 'core' === self::provider() ) { return Nova_WordPress_Delivery_Host::site_home(); }
        $context = self::context( $language );
        return is_wp_error( $context ) ? $context : $context['home'];
    }

    /** Compare configured language slots, including native code/locale aliases. */
    public static function same_language_slot( string $first, string $second ): bool {
        if ( 'core' === self::provider() ) {
            if ( class_exists( 'TRP_Translate_Press' ) || function_exists( 'weglot_get_service' ) || defined( 'GTRANSLATE_VERSION' ) ) {
                return Nova_Bridge_Suite_Translation_Writer::same_language_slot( $first, $second );
            }
            return self::locale( $first ) === self::locale( $second );
        }
        $a = self::context( $first ); $b = self::context( $second );
        if ( ! is_array( $a ) || ! is_array( $b ) || $a['code'] !== $b['code'] ) { return false; }
        // Routing two deliveries to one native slot does not make their regional identities interchangeable.
        $aliases = [ self::locale( $a['code'] ), self::locale( $a['locale'] ) ];
        return self::locale( $first ) === self::locale( $second ) ||
            ( in_array( self::locale( $first ), $aliases, true ) && in_array( self::locale( $second ), $aliases, true ) );
    }

    /** Use the same language homes as native creation, including translated static front pages. */
    public static function routing_languages() {
        $provider = self::provider();
        if ( 'core' !== $provider ) { return self::languages( $provider ); }
        // Dictionary translations share the source CPT. Use provider URLs, never assume
        // that a language code is also its public directory.
        if ( class_exists( 'TRP_Translate_Press' ) ) {
            $codes = Nova_WordPress_TranslatePress::settings()['publish-languages'] ?? [];
        } elseif ( function_exists( 'weglot_get_service' ) || defined( 'WEGLOT_VERSION' ) ) {
            $codes = array_column( Nova_WordPress_Weglot::catalog()['languages'] ?? [], 'code' );
        } elseif ( Nova_WordPress_GTranslate::active() ) {
            $codes = array_column( Nova_WordPress_GTranslate::catalog()['languages'] ?? [], 'code' );
        } else {
            return [ [ 'code' => '', 'home' => get_option( 'home' ) ] ];
        }
        $languages = [];
        foreach ( $codes as $code ) {
            $languages[] = [ 'code' => $code, 'home' => Nova_Bridge_Suite_Translation_Writer::language_home( $code ) ];
        }
        return $languages;
    }

    /** A site's registered permastruct can be shared when its native languages use the same path and CPT base. */
    public static function same_route_for_languages( string $post_type, string $base ): bool {
        $provider = self::provider();
        if ( 'core' === $provider ) { return true; }
        $records = self::languages( $provider );
        if ( is_wp_error( $records ) || ! $records ) { return false; }
        $home = wp_parse_url( Nova_WordPress_Delivery_Host::site_home() );
        foreach ( $records as $record ) {
            $url = is_string( $record['home'] ) ? wp_parse_url( $record['home'] ) : null;
            if ( ! is_array( $url ) || empty( $url['host'] ) || isset( $url['query'] ) || rtrim( $url['path'] ?? '', '/' ) !== rtrim( $home['path'] ?? '', '/' ) ) { return false; }
            if ( $base && 'wpml' === $provider && $base !== apply_filters( 'wpml_get_translated_slug', $base, $post_type, $record['code'], 'post' ) ) { return false; }
            // Polylang Pro can localize arbitrary CPT bases; do not assume another language keeps the same slug.
            if ( $base && 'polylang' === $provider && count( $records ) > 1 ) { return false; }
        }
        return true;
    }

    public static function is_multilingual_post_provider(): bool {
        return 'core' !== self::provider();
    }

    public static function sibling_locales( array $target ): array {
        $context = $target['native_language'] ?? [];
        if ( empty( $context['routing_version'] ) || $context['provider'] !== self::provider() ) { return []; }
        $records = self::languages( $context['provider'] );
        if ( is_wp_error( $records ) ) { return []; }
        $locales = [];
        foreach ( $records as $record ) {
            if ( $record['code'] === $context['code'] ) { continue; }
            foreach ( [ $record['code'], $record['locale'] ] as $locale ) {
                if ( is_string( $locale ) && '' !== $locale ) { $locales[] = self::locale( $locale ); }
            }
        }
        return array_values( array_unique( $locales ) );
    }

    public static function draft_url( string $sample, array $target, int $post_id = 0 ) {
        if ( ( $target['native_language']['provider'] ?? '' ) !== 'wpml' ) { return $sample; }
        // After linking, a sample read in another language can point to the sibling's query URL.
        if ( $post_id && ! empty( $target['native_language']['routing_version'] ) ) {
            return self::wpml_post_url( $post_id, $target['native_language'] );
        }
        // Core's sample permalink may reflect the admin language even after setting the post language.
        $url = apply_filters( 'wpml_permalink', $sample, $target['native_language']['code'] );
        return is_string( $url ) && '' !== $url ? $url : self::error( 'WPML did not return a sample permalink.' );
    }

    public static function delivery_url( $url, string $language, ?array &$network = null, bool $allow_missing_prefix = false, array $identity = [], ?int &$linked_draft_id = null, bool $allow_shared_wpml = false ) {
        $network = null;
        $linked_draft_id = null;
        // The native original uses WordPress storage, but its public URL belongs to the provider's
        // source language. WordPress's interface locale may be completely different.
        if ( 'core' === self::provider() && ( class_exists( 'TRP_Translate_Press' ) || function_exists( 'weglot_get_service' ) || defined( 'GTRANSLATE_VERSION' ) ) ) {
            return Nova_Bridge_Suite_Translation_Writer::delivery_url( $url, $language );
        }
        if ( ! is_string( $url ) || '' === $url || 0 === strpos( $url, '//' ) || in_array( $url[0], [ '?', '#' ], true ) ) { return self::error( 'The delivery URL is invalid.' ); }
        $relative = ! preg_match( '/^[a-z][a-z0-9+.-]*:/i', $url );
        if ( $relative ) {
            $home = self::language_home( $language );
            if ( is_wp_error( $home ) ) { return $home; }
            $parts = Nova_Bridge_Suite_Mapped_Content_Target::normalize_url( $home );
            $installation = Nova_Bridge_Suite_Mapped_Content_Target::normalize_url( Nova_WordPress_Delivery_Host::site_home() );
            if ( is_wp_error( $parts ) || is_wp_error( $installation ) ) { return self::error( 'The native home URL is unavailable.' ); }
            $url = $parts['origin'] . ( '/' === $url[0] ? $url : rtrim( $installation['path'], '/' ) . '/' . $url );
        }
        if ( self::provider() !== 'core' ) {
            // Every grouped item has its own intended URL. Preserve strict validation for those deliveries.
            $context = isset( $identity['url_family'] )
                ? self::context( $language, '', $url, true )
                : self::context( $language, '', $url, true, $allow_missing_prefix, $identity, $allow_shared_wpml );
            if ( is_wp_error( $context ) ) { return $context; }
            $linked_draft_id = $context['linked_draft_id'] ?? null;
            $url = $context['delivery_url'];
            if ( ! $relative ) { return $url; } // This URL was authorized by the provider's own home.
        } else {
            $url = Nova_WordPress_Delivery_Host::canonicalize( $url, Nova_WordPress_Delivery_Host::site_home() );
        }
        $network = Nova_WordPress_Delivery_Host::network_route();
        return Nova_WordPress_Delivery_Host::verify_network_destination( $url, $network );
    }

    public static function resolve( string $url, ?string $resource, string $language ) {
        if ( self::provider() === 'core' ) { return Nova_Bridge_Suite_Mapped_Content_Target::resolve( $url, $resource ); }
        $context = self::context( $language, '', $url );
        if ( is_wp_error( $context ) ) { return $context; }
        // The third argument to the mapping UI's resolver finds a translation of an existing
        // URL. Here the delivery supplies the final URL already; never pick another page.
        return self::in_language( $context, static function () use ( $url, $resource, $context ) {
            return Nova_Bridge_Suite_Mapped_Content_Target::resolve( $url, $resource, null, $context['home'] );
        } );
    }

    /** A manually published WPML original is a translation sibling, never an owned write target. */
    public static function published_wpml_primary( array $family, string $type ) {
        $url = self::delivery_url( $family['primary_url'], $family['primary_language'] );
        if ( is_wp_error( $url ) ) { return $url; }
        $context = self::context( $family['primary_language'], $type, $url );
        if ( is_wp_error( $context ) ) { return $context; }
        return self::in_language( $context, static function () use ( $url, $type, $context ) {
            $id = (int) url_to_postid( $url );
            $post = $id ? get_post( $id ) : null;
            if ( ! $post || 'publish' !== $post->post_status || '' !== $post->post_password ) { return 0; }
            if ( ! current_user_can( 'edit_post', $id ) ) { return self::error( 'The publishing user cannot edit the primary page.' ); }
            $actual = Nova_Bridge_Suite_Mapped_Content_Target::normalize_url( get_permalink( $id ) );
            $wanted = Nova_Bridge_Suite_Mapped_Content_Target::normalize_url( $url );
            if ( is_wp_error( $actual ) || is_wp_error( $wanted ) || $actual['identity'] !== $wanted['identity'] ||
                $post->post_type !== $type || self::post_language( $id, $context ) !== $context['code'] ) {
                return self::error( 'The primary URL must identify the exact published page in the requested language.' );
            }
            foreach ( [ '_nova_stored_layout_owner', '_nova_owned_cpt_owner' ] as $key ) {
                if ( get_post_meta( $id, $key, true ) !== '' ) { return self::error( 'The primary page already has a retained NOVA owner. Reconcile its association before linking.' ); }
            }
            return $id;
        } );
    }

    public static function existing( string $resource, int $id, string $url, string $language = '' ) {
        $post = get_post( $id );
        if ( ! $post || $resource !== 'post_type:' . $post->post_type ) { return self::error( 'The saved layout must match the native post type.' ); }
        if ( '' === $language || 'core' === self::provider() ) { $language = self::native_default(); }
        if ( ! is_string( $language ) || '' === $language ) { return self::error( 'The native language is unavailable.' ); }
        $context = 'core' === self::provider() ? [ 'provider' => 'core', 'code' => self::locale( $language ) ] : self::context( $language, $post->post_type, $url );
        if ( is_wp_error( $context ) ) { return $context; }
        $wanted = Nova_Bridge_Suite_Mapped_Content_Target::normalize_url( $url );
        $native = self::in_language( $context, static function () use ( $resource, $id, $post ) {
            return 'draft' === ( $post->post_status ?? '' ) ? Nova_Bridge_Suite_Draft_Slug::permalink( $id ) : Nova_Bridge_Suite_Mapped_Content_Target::native_url( $resource, 'post', $id );
        } );
        if ( 'draft' === ( $post->post_status ?? '' ) && 'core' !== $context['provider'] ) { $native = self::draft_url( $native, [ 'native_language' => $context ] ); }
        $actual = is_wp_error( $native ) ? $native : Nova_Bridge_Suite_Mapped_Content_Target::normalize_url( $native );
        if ( is_wp_error( $wanted ) || is_wp_error( $actual ) || ( $actual['identity'] !== $wanted['identity'] && ! Nova_Bridge_Suite_Mapped_Content_Target::same_native_url( $actual['identity'], $wanted['identity'], $resource ) ) || null !== parse_url( $url, PHP_URL_QUERY ) ) { return self::error( 'The existing post must own the exact delivery URL.' ); }
        $target = [ 'slug' => $post->post_name, 'parent' => (int) $post->post_parent, 'target_url' => $wanted['identity'], 'language' => $language, 'native_language' => $context ];
        $verified = self::verify( $resource, $id, $target );
        return is_wp_error( $verified ) ? $verified : $target;
    }

    public static function creation( string $resource, string $url, string $language, bool $post_terms = false ) {
        if ( self::provider() === 'core' ) {
            $default = self::native_default();
            return is_wp_error( $default ) ? $default : Nova_Bridge_Suite_Mapped_Content_Target::creation( $resource, $url, $default, null, true, $post_terms );
        }
        if ( ! preg_match( '/^post_type:([a-z0-9_-]{1,20})$/D', $resource, $match ) ) { return self::error( 'Choose a registered native post destination.' ); }
        $context = self::context( $language, $match[1], $url );
        if ( is_wp_error( $context ) ) { return $context; }
        $target = self::in_language( $context, static function () use ( $context, $resource, $url, $language, $post_terms ) {
            return Nova_Bridge_Suite_Mapped_Content_Target::creation( $resource, $url, $language, $context, true, $post_terms );
        } );
        if ( ! is_wp_error( $target ) && $target['parent'] && self::post_language( $target['parent'], $context ) !== $context['code'] ) { return self::error( 'The native parent belongs to another language.' ); }
        return $target;
    }

    private static function in_language( array $context, callable $work ) {
        if ( $context['provider'] !== 'wpml' ) { return $work(); }
        $previous = apply_filters( 'wpml_current_language', null );
        if ( $previous === $context['code'] ) { return $work(); }
        try {
            do_action( 'wpml_switch_language', $context['code'] );
            if ( apply_filters( 'wpml_current_language', null ) !== $context['code'] ) { return self::error( 'WPML could not enter the requested language.' ); }
            return $work();
        } finally { do_action( 'wpml_switch_language', $previous ); }
    }

    public static function with_context( array $target, callable $work ) {
        $saved = $target['native_language'] ?? [];
        if ( ! $saved && ! isset( $target['language'] ) ) { return $work(); } // Previously frozen CPT plan.
        if ( ( $saved['provider'] ?? null ) !== self::provider() ) { return self::error( 'The native language provider changed after planning.' ); }
        if ( empty( $saved['routing_version'] ) ) {
            $default = self::native_default();
            if ( ! is_string( $default ) || self::locale( $saved['code'] ?? '' ) !== self::locale( $default ) ) { return self::error( 'The default language of this historical plan has changed.' ); }
            if ( 'polylang' !== $saved['provider'] ) { return Nova_Bridge_Suite_Mapped_Content_Target::with_creation_language( $target, $work ); }
        }
        $current = self::context( $target['language'], $saved['post_type'] ?? 'page', $target['target_url'] );
        if ( is_wp_error( $current ) || $current['code'] !== $saved['code'] || $current['home'] !== ( $saved['home'] ?? null ) || self::locale( $current['locale'] ) !== self::locale( $saved['locale'] ?? '' ) ) { return self::error( 'The planned language or its native URL changed.' ); }
        return self::in_language( $current, $work );
    }

    private static function wpml_details( int $id, string $type ): array {
        return (array) apply_filters( 'wpml_element_language_details', null, [ 'element_id' => $id, 'element_type' => 'post_' . $type ] );
    }

    private static function post_language( int $id, array $context ) {
        if ( 'polylang' === $context['provider'] ) { return pll_get_post_language( $id, 'slug' ); }
        $details = self::wpml_details( $id, $context['post_type'] ?? 'page' );
        return $details['language_code'] ?? null;
    }

    /** Used only for reservations with the same slug and parent. An unassigned reservation still conflicts. */
    public static function different_language( int $id, array $target ): bool {
        $context = $target['native_language'] ?? [];
        if ( empty( $context['routing_version'] ) || $context['provider'] !== self::provider() ) { return false; }
        $code = self::post_language( $id, $context );
        return is_string( $code ) && '' !== $code && $code !== $context['code'];
    }

    public static function assign( int $id, array $target ) {
        $context = $target['native_language'] ?? [];
        if ( ! $context || 'core' === $context['provider'] || ( 'wpml' === $context['provider'] && empty( $context['routing_version'] ) ) ) { return true; }
        return self::with_context( $target, static function () use ( $id, $target, $context ) {
            if ( ! current_user_can( 'edit_post', $id ) ) { return self::error( 'The publishing user cannot assign this reserved post language.' ); }
            if ( self::post_language( $id, $context ) !== $context['code'] ) {
                if ( 'polylang' === $context['provider'] ) { pll_set_post_language( $id, $context['code'] ); }
                else {
                    // Called only for a newly reserved post. Start its own group if there is no proven sibling yet.
                    do_action( 'wpml_set_element_language_details', [ 'element_id' => $id, 'element_type' => 'post_' . $context['post_type'], 'trid' => false, 'language_code' => $context['code'], 'source_language_code' => null ] );
                }
            }
            return self::verify( 'post_type:' . ( $context['post_type'] ?? 'page' ), $id, $target );
        } );
    }

    public static function verify( string $resource, int $id, array $target ) {
        if ( empty( $target['native_language'] ) && ! isset( $target['language'] ) ) { return true; }
        return self::with_context( $target, static function () use ( $id, $resource, $target ) {
            $context = $target['native_language'];
            if ( 'core' === $context['provider'] || ( 'wpml' === $context['provider'] && empty( $context['routing_version'] ) ) ) { return Nova_Bridge_Suite_Mapped_Content_Target::verify_created_language( $resource, 'post', $id, $target ); }
            if ( $resource !== 'post_type:' . ( $context['post_type'] ?? 'page' ) || self::post_language( $id, $context ) !== $context['code'] ) { return self::error( 'The saved post does not have the requested native language.' ); }
            return true;
        } );
    }

    /** Before reserving a new post, an empty ID checks that the sibling's requested language slot is vacant. */
    public static function check_sibling( int $id, array $target, int $sibling_id ) {
        return self::translation_pair( $id, $target, $sibling_id, false );
    }

    public static function link_sibling( int $id, array $target, int $sibling_id ) {
        if ( ! $id ) { return self::error( 'A saved native post is required to link a translation.' ); }
        return self::translation_pair( $id, $target, $sibling_id, true );
    }

    /** Attach only a verified sibling in this NOVA URL family; preserve every existing translation. */
    private static function translation_pair( int $id, array $target, int $sibling_id, bool $save ) {
        $context = $target['native_language'] ?? [];
        if ( ! $sibling_id || empty( $context['routing_version'] ) ) { return true; }
        $sibling = get_post( $sibling_id );
        if ( ! $sibling || $sibling->post_type !== $context['post_type'] || ! current_user_can( 'edit_post', $sibling_id ) || ( $id && ! current_user_can( 'edit_post', $id ) ) ) { return self::error( 'The translation sibling must be an editable post of the same type.' ); }
        $source_code = self::post_language( $sibling_id, $context );
        $code = $context['code'];
        if ( ! is_string( $source_code ) || '' === $source_code || $source_code === $code || ( $id && self::post_language( $id, $context ) !== $code ) ) { return self::error( 'The native translation pair has incompatible languages.' ); }
        if ( 'polylang' === $context['provider'] ) {
            if ( ! function_exists( 'pll_get_post_translations' ) || ! function_exists( 'pll_save_post_translations' ) ) { return self::error( 'The Polylang translation group API is unavailable.' ); }
            $group = pll_get_post_translations( $sibling_id );
            $current = $id ? pll_get_post_translations( $id ) : [];
            if ( ! is_array( $group ) || ! is_array( $current ) || ( isset( $group[$code] ) && (int) $group[$code] !== $id ) ) { return self::error( 'The translation group already identifies a different post.' ); }
            if ( (int) ( $group[$code] ?? 0 ) === $id && (int) ( $current[$source_code] ?? 0 ) === $sibling_id ) { return true; }
            foreach ( $current as $language => $member ) {
                if ( $language !== $code && (int) ( $group[$language] ?? 0 ) !== (int) $member ) { return self::error( 'The post already belongs to another translation group.' ); }
            }
            if ( ! $save ) { return true; }
            $group[$source_code] = $sibling_id;
            $group[$code] = $id;
            pll_save_post_translations( $group );
            return (int) pll_get_post( $id, $source_code ) === $sibling_id && (int) pll_get_post( $sibling_id, $code ) === $id ? true : self::error( 'Polylang did not confirm the translation group.' );
        }
        $type = $context['post_type'];
        $source = self::wpml_details( $sibling_id, $type );
        if ( empty( $source['trid'] ) ) { return self::error( 'WPML did not identify the translation group.' ); }
        $existing = (int) apply_filters( 'wpml_object_id', $sibling_id, $type, false, $code );
        if ( $existing && $existing !== $id ) { return self::error( 'The translation group already identifies a different post.' ); }
        $original = ( $source['source_language_code'] ?? null ) ?: $source_code;
        if ( ! $existing && $original === $code ) {
            $siblings = apply_filters( 'wpml_get_element_translations', null, $source['trid'], 'post_' . $type );
            if ( ! is_array( $siblings ) || count( $siblings ) !== 1 ) { return self::error( 'WPML cannot move a translation with other linked posts into a different group.' ); }
        }
        if ( ! $id ) { return true; }
        $current = self::wpml_details( $id, $type );
        if ( empty( $current['trid'] ) ) { return self::error( 'WPML did not identify the translation group.' ); }
        if ( (int) $source['trid'] === (int) $current['trid'] ) { return true; }
        $members = apply_filters( 'wpml_get_element_translations', null, $current['trid'], 'post_' . $type );
        if ( ! is_array( $members ) || count( $members ) !== 1 ) { return self::error( 'The post already belongs to another translation group.' ); }
        $link = [ 'element_id' => $id, 'element_type' => 'post_' . $type, 'trid' => (int) $source['trid'], 'language_code' => $code, 'source_language_code' => $original ];
        if ( $original === $code ) {
            // WPML can mark a lone first delivery as a translation of an original that has not arrived yet.
            // Attach that translation to the incoming original's group. Passing its own language to WPML is a no-op.
            if ( ! empty( $current['source_language_code'] ) ) { return self::error( 'WPML did not identify the incoming post as the translation groupÃ¢â‚¬â„¢s original.' ); }
            $link = [ 'element_id' => $sibling_id, 'element_type' => 'post_' . $type, 'trid' => (int) $current['trid'], 'language_code' => $source_code, 'source_language_code' => $code ];
        }
        if ( ! $save ) { return true; }
        do_action( 'wpml_set_element_language_details', $link );
        return (int) apply_filters( 'wpml_object_id', $sibling_id, $type, false, $code ) === $id && (int) apply_filters( 'wpml_object_id', $id, $type, false, $source_code ) === $sibling_id ? true : self::error( 'WPML did not confirm the translation group.' );
    }
}

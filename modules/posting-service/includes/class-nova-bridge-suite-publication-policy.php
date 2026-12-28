<?php
/** Application test URLs use drafts for native post destinations. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class Nova_Bridge_Suite_Publication_Policy {
    public static function test_url( $url ): bool {
        if ( ! is_string( $url ) || '' === $url ) { return false; }
        $path = parse_url( $url, PHP_URL_PATH );
        return is_string( $path ) && 1 === preg_match( '#/(?:lorem-ipsum-demo-informative|lorem-ipsum-demo-service|lorem-ipsum-demo-category)(?:/|$)#i', rawurldecode( $path ) );
    }

    /** Deployment choice. A malformed opt-in must never grant live publishing. */
    public static function draft_only(): bool {
        return defined( 'NOVA_POSTING_DRAFT_ONLY' ) && false !== NOVA_POSTING_DRAFT_ONLY;
    }

    public static function requires_draft( array $content ): bool {
        return self::draft_only() || 'draft' === ( $content['publication_status'] ?? null );
    }

    /** A delivery may have waited on another service while an editor published this page. */
    public static function still_draft( int $id ): bool {
        if ( function_exists( 'wp_cache_delete' ) ) { wp_cache_delete( $id, 'posts' ); }
        return 'draft' === get_post_status( $id );
    }

    /** A mapping is a fallback for older deliveries. Choosing a user never changes publication intent. */
    public static function publication( array $content, string $configured, string $existing_status = '' ): string {
        $explicit = array_key_exists( 'publication_status', $content );
        $requested = $explicit ? $content['publication_status'] : $configured;
        if ( $explicit && ! in_array( $requested, [ 'draft', 'publish' ], true ) ) { return 'unsupported'; }
        if ( $explicit && 'publish' === $requested && self::draft_only() ) { return 'unsupported'; }
        // Explicit draft updates preserve an already published native target.
        if ( $explicit && 'draft' === $requested && 'publish' === $existing_status && ! self::draft_only() && ! self::test_url( $content['url'] ?? null ) ) {
            return 'publish';
        }
        if ( 'draft' === $requested || self::draft_only() || self::test_url( $content['url'] ?? null ) ) {
            return '' === $existing_status || 'draft' === $existing_status ? 'draft' : 'unsupported';
        }
        if ( 'draft' === $existing_status && 'publish' === $requested && class_exists( 'Nova_WordPress_Halo_Manifest' )
            && Nova_WordPress_Halo_Manifest::protects_drafts() ) {
            return $explicit ? 'unsupported' : 'draft';
        }
        return $requested;
    }

    public static function allows_shared_test( $provider ): bool {
        return is_array( $provider ) && in_array( $provider['provider'] ?? '', [ 'weglot', 'gtranslate' ], true );
    }

    public static function validate_shared_test_target( array $content, string $intended, string $resolved ) {
        if ( self::test_url( $content['url'] ?? null ) && $intended !== $resolved ) {
            return new WP_Error( 'nova_translation_test_url', 'A shared-language test requires an exact match with the resolved demo URL.', [ 'status' => 409 ] );
        }
        return true;
    }

    public static function unsupported(): WP_Error {
        return new WP_Error( 'nova_test_delivery_draft_unavailable', 'This test URL requires a draft. Shared translated views have no independent draft state, so this delivery was held before public content could change.', [ 'status' => 409 ] );
    }
}

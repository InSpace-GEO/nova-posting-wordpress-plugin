<?php
/** Download and retain an image once per native publishing operation. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class Nova_Bridge_Suite_Media_Importer {
    private const LIMIT = 10485760;
    // Preserve original keys and markers so outstanding CPT operations still recover their attachments.
    private static function key( string $op, string $url ): string { return 'nova_cpt_media_' . hash( 'sha256', $op . ':' . $url ); }
    private static function marker( string $op, string $url ): string { return 'nova.cpt-media/v1:' . hash( 'sha256', $op . ':' . $url ); }
    private static function save( string $key, array $value ): bool {
        if ( null === get_option( $key, null ) ) { add_option( $key, $value, '', false ); } else { update_option( $key, $value, false ); }
        wp_cache_delete( $key, 'options' ); return get_option( $key, null ) === $value;
    }
    private static function existing( string $marker, int $known_id = 0, int $parent_id = 0 ): int {
        global $wpdb;
        if ( ! isset( $wpdb->posts ) || ! preg_match( '/^[A-Za-z0-9_]+$/D', $wpdb->posts ) ) { throw new RuntimeException( 'Media storage unavailable.' ); }
        $ids = $wpdb->get_col( $wpdb->prepare( 'SELECT ID FROM `' . $wpdb->posts . '` WHERE post_type = %s AND post_content_filtered = %s ORDER BY ID', 'attachment', $marker ) );
        if ( ! is_array( $ids ) || ! empty( $wpdb->last_error ) ) { throw new RuntimeException( 'Media recovery is ambiguous.' ); }
        if ( count( $ids ) <= 1 ) { return $ids ? (int) $ids[0] : 0; }
        // WPML can copy the complete attachment row, including our marker, to every language.
        // Only accept such siblings if WPML identifies one translation group and one original.
        $group = 0; $original = 0; $languages = [];
        foreach ( $ids as $candidate ) {
            $details = apply_filters( 'wpml_element_language_details', null, [ 'element_type' => 'attachment', 'element_id' => (int) $candidate ] );
            $trid = (int) ( $details->trid ?? 0 ); $language = $details->language_code ?? '';
            if ( ! $trid || ( $group && $trid !== $group ) || ! is_string( $language ) || '' === $language
                || isset( $languages[$language] ) || ! property_exists( $details, 'source_language_code' ) ) { throw new RuntimeException( 'Media recovery is ambiguous.' ); }
            $group = $trid; $languages[$language] = (int) $candidate;
            if ( null === $details->source_language_code ) {
                if ( $original ) { throw new RuntimeException( 'Media recovery is ambiguous.' ); }
                $original = (int) $candidate;
            }
        }
        if ( ! $original ) { throw new RuntimeException( 'Media recovery is ambiguous.' ); }
        if ( $known_id && in_array( $known_id, $languages, true ) ) { return $known_id; }
        if ( ! $known_id && $parent_id && (int) ( get_post( $original )->post_parent ?? 0 ) === $parent_id ) { return $original; }
        throw new RuntimeException( 'Media recovery is ambiguous.' );
    }
    /** Bind metadata to the primary URL, never to its position in a list. */
    public static function metadata( string $url, array $image ): array {
        return hash( 'sha256', $url ) === ( $image['url_sha256'] ?? null ) ? $image : [];
    }

    private static function upload( string $op, string $url, string $extension, string $alt, array $image, int $parent ): array {
        $hash = substr( hash( 'sha256', $op . ':' . $url ), 0, 20 );
        $label = '';
        foreach ( [ $image['title'] ?? '', $alt, $image['fallback'] ?? '' ] as $candidate ) {
            $label = sanitize_text_field( $candidate );
            if ( '' !== $label ) { break; }
        }
        $stem = trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( remove_accents( $label ) ) ), '-' );
        $stem = rtrim( substr( $stem, 0, 72 ), '-' );
        $name = ( '' === $stem ? 'nova-' . $hash : $stem . '-' . substr( $hash, 0, 10 ) ) . '.' . $extension;
        // A draft's intended slug may not be reserved yet. Keep attachments independent of titles.
        $slug = 'nova-media-' . $hash;
        if ( $slug === ( get_post( $parent )->post_name ?? '' ) || $slug === ( $image['page_slug'] ?? '' ) ) { $slug .= '-image'; }
        $data = [ 'post_name' => $slug ];
        if ( '' !== $label ) { $data['post_title'] = $label; }
        return [ $name, $data ];
    }

    /** Sites can restrict new downloads to exact HTTPS hosts or host/directory/ entries. */
    private static function source_allowed( string $url ): bool {
        if ( defined( 'NOVA_MEDIA_ALLOWED_HOSTS' ) ) {
            $allowed = NOVA_MEDIA_ALLOWED_HOSTS;
        } else {
            $allowed = apply_filters( 'nova_media_allowed_hosts', null );
            if ( null === $allowed ) { return true; }
        }
        if ( ! is_array( $allowed ) || array_values( $allowed ) !== $allowed ) { return false; }
        if ( str_contains( $url, '\\' ) || preg_match( '/[\x00-\x20\x7f]/', $url )
            || ! preg_match( '~^https://([a-z0-9.-]+)(?::443)?(/[^?#]*)?(?:\?[^#]*)?$~iD', $url, $parts ) ) { return false; }
        $host = strtolower( $parts[1] );
        if ( in_array( $host, $allowed, true ) ) { return true; }

        // Shared hosts need a literal directory boundary. Reject ambiguous paths before WordPress resolves the host.
        $path = $parts[2] ?? '';
        if ( ! preg_match( '#^/[a-zA-Z0-9._~/-]+$#D', $path ) || preg_match( '#/(?:\.{1,2})?(?:/|$)#D', $path ) ) { return false; }
        foreach ( $allowed as $prefix ) {
            if ( is_string( $prefix ) && str_ends_with( $prefix, '/' ) && str_starts_with( $host . $path, $prefix ) ) { return true; }
        }
        return false;
    }

    /** Returns the retained attachment, or zero for a known optional-media failure. */
    public static function resolve( string $op, string $url, int $post_id, ?string $alt = null, array $metadata = [] ): int {
        $image = self::metadata( $url, $metadata );
        // A mapped empty string deliberately marks the image as decorative.
        $alt = $alt ?? $image['alt'] ?? '';
        $key = self::key( $op, $url ); $marker = self::marker( $op, $url );
        $record = get_option( $key, null );
        if ( is_array( $record ) && 'skipped' === ( $record['state'] ?? '' ) ) { return 0; }
        if ( is_array( $record ) && 'complete' === ( $record['state'] ?? '' ) ) {
            $id = (int) ( $record['attachment_id'] ?? 0 );
            if ( ! $id || self::existing( $marker, $id ) !== $id || ! wp_attachment_is_image( $id ) ) { throw new RuntimeException( 'Retained image is unavailable.' ); }
            // A retry must preserve editorial changes, including intentionally cleared alt text.
            return $id;
        }
        if ( null !== $record && ( ! is_array( $record ) || 'preparing' !== ( $record['state'] ?? '' ) ) ) { throw new RuntimeException( 'Invalid media journal.' ); }
        $id = self::existing( $marker, 0, $post_id );
        if ( ! $id ) {
            if ( ! current_user_can( 'upload_files' ) ) { return self::skip( $key, $op, 'invalid_or_forbidden' ); }
            if ( ! self::source_allowed( $url ) ) { return self::skip( $key, $op, 'source_policy' ); }
            if ( ! wp_http_validate_url( $url ) || ! preg_match( '#^https?://#i', $url ) ) { return self::skip( $key, $op, 'invalid_or_forbidden' ); }
            if ( ! self::save( $key, [ 'state' => 'preparing' ] ) ) { throw new RuntimeException( 'Cannot retain media progress.' ); }
            if ( ! function_exists( 'wp_tempnam' ) ) { require_once ABSPATH . 'wp-admin/includes/file.php'; }
            if ( ! function_exists( 'media_handle_sideload' ) ) { require_once ABSPATH . 'wp-admin/includes/media.php'; }
            if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) { require_once ABSPATH . 'wp-admin/includes/image.php'; }
            $tmp = wp_tempnam( 'nova-image' );
            if ( ! $tmp ) { return self::skip( $key, $op, 'temporary_file' ); }
            try {
                $response = wp_safe_remote_get( $url, [ 'timeout' => 20, 'redirection' => 0, 'stream' => true, 'filename' => $tmp, 'limit_response_size' => self::LIMIT + 1 ] );
                $size = @filesize( $tmp );
                if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) || false === $size || $size < 1 || $size > self::LIMIT ) { return self::skip( $key, $op, 'download' ); }
                $info = @getimagesize( $tmp );
                $types = [ 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp' ];
                if ( ! is_array( $info ) || ! isset( $types[$info['mime'] ?? ''] ) || empty( $info[0] ) || empty( $info[1] ) || (float) $info[0] * (float) $info[1] > 40000000 ) { return self::skip( $key, $op, 'invalid_image' ); }
                [ $name, $data ] = self::upload( $op, $url, $types[$info['mime']], $alt, $image, $post_id );
                $file = [ 'name' => $name, 'tmp_name' => $tmp ];
                $protect = static function ( $data, $postarr, $raw ) use ( $marker ) {
                    // WPML passes a WP_Post to wp_insert_post when creating an attachment translation.
                    $input = (array) $raw;
                    if ( ( $input['post_content_filtered'] ?? null ) === $marker ) { $data['post_content_filtered'] = $marker; }
                    return $data;
                };
                add_filter( 'wp_insert_attachment_data', $protect, PHP_INT_MAX, 3 );
                try { $id = media_handle_sideload( $file, $post_id, null, $data + [ 'post_content_filtered' => $marker ] ); } finally { remove_filter( 'wp_insert_attachment_data', $protect, PHP_INT_MAX ); }
                if ( is_wp_error( $id ) || ! $id ) {
                    if ( self::existing( $marker, 0, $post_id ) ) { throw new RuntimeException( 'Media insertion needs recovery.' ); }
                    return self::skip( $key, $op, 'sideload' );
                }
                $id = (int) $id;
            } finally { if ( is_file( $tmp ) ) { @unlink( $tmp ); } }
        }
        if ( self::existing( $marker, $id ) !== $id || ! wp_attachment_is_image( $id ) ) { throw new RuntimeException( 'Image attachment could not be verified.' ); }
        if ( ! wp_get_attachment_metadata( $id ) ) {
            if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) { require_once ABSPATH . 'wp-admin/includes/image.php'; }
            $file = get_attached_file( $id ); $metadata = $file ? wp_generate_attachment_metadata( $id, $file ) : false;
            if ( ! $metadata || ! wp_update_attachment_metadata( $id, $metadata ) ) { throw new RuntimeException( 'Image metadata needs recovery.' ); }
        }
        if ( '' !== $alt && ! get_post_meta( $id, '_wp_attachment_image_alt', true ) ) {
            $clean = sanitize_text_field( $alt );
            update_post_meta( $id, '_wp_attachment_image_alt', wp_slash( $clean ) );
            if ( $clean !== get_post_meta( $id, '_wp_attachment_image_alt', true ) ) { error_log( 'NOVA could not save the image description. Publishing will continue.' ); }
        }
        if ( ! self::save( $key, [ 'state' => 'complete', 'attachment_id' => $id ] ) ) { throw new RuntimeException( 'Cannot retain media result.' ); }
        return $id;
    }
    private static function skip( string $key, string $op, string $reason ): int {
        if ( ! self::save( $key, [ 'state' => 'skipped' ] ) ) { throw new RuntimeException( 'Cannot retain media failure.' ); }
        error_log( 'NOVA skipped optional image for operation ' . $op . ': ' . $reason ); return 0;
    }
    public static function retained( string $op, string $url ): int {
        $record = get_option( self::key( $op, $url ), null );
        if ( ! is_array( $record ) ) { return 0; }
        return 'complete' === ( $record['state'] ?? '' ) ? (int) ( $record['attachment_id'] ?? 0 ) : 0;
    }
    /** Read-only recovery: an unfinished import must never look like a known skipped image. */
    public static function retained_result( string $op, string $url ): ?array {
        $record = get_option( self::key( $op, $url ), null );
        if ( null === $record || ( is_array( $record ) && 'preparing' === ( $record['state'] ?? '' ) ) ) { return null; }
        if ( ! is_array( $record ) ) { throw new RuntimeException( 'Invalid media journal.' ); }
        if ( 'skipped' === ( $record['state'] ?? '' ) ) { return [ 'state' => 'skipped', 'attachment_id' => 0 ]; }
        $id = (int) ( $record['attachment_id'] ?? 0 );
        if ( 'complete' !== ( $record['state'] ?? '' ) || ! $id || self::existing( self::marker( $op, $url ), $id ) !== $id || ! wp_attachment_is_image( $id ) ) { throw new RuntimeException( 'Retained image is unavailable.' ); }
        return [ 'state' => 'complete', 'attachment_id' => $id ];
    }
}

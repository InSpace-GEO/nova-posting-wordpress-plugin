<?php
/** Pair page-owned Brizy media with its compiled responsive markup or background rules. */
defined( 'ABSPATH' ) || exit;

final class Nova_Mapping_Brizy_Image {
    private static function uid( $value ): bool {
        return is_string( $value ) && preg_match( '/^wp-[a-f0-9]{32}\.[a-z0-9]{2,5}$/D', $value );
    }

    public static function capture( array $blocks, string $node, string $uid, bool $background ): ?array {
        if ( ! self::uid( $uid ) ) { return null; }
        $result = null;
        foreach ( $blocks as $index => $block ) {
            $html = $block['html'] ?? '';
            if ( ! str_contains( $html, $node ) ) { continue; }
            $tags = new WP_HTML_Tag_Processor( $html );
            while ( $tags->next_tag() ) {
                if ( $tags->get_attribute( 'data-brz-custom-id' ) !== $node ) { continue; }
                if ( $result ) { return null; }
                $media = [ 'uid' => $uid, 'background' => $background ];
                if ( $background ) {
                    foreach ( $tags->class_list() as $class ) {
                        if ( ! preg_match( '/^brz-css-[a-z0-9]+$/D', $class ) ) { continue; }
                        $siblings = new WP_HTML_Tag_Processor( $html );
                        if ( ! $siblings->next_tag( [ 'class_name' => $class ] ) || $siblings->next_tag( [ 'class_name' => $class ] ) ) { continue; }
                        $media['class'] = $class;
                        $copy = $block;
                        if ( self::background( $copy, $media, '' ) ) { break; }
                        unset( $media['class'] );
                    }
                    if ( empty( $media['class'] ) ) { continue; }
                } elseif ( null === self::picture( $html, $node, $uid, 'nova-image-probe' ) ) { continue; }
                $result = [ 'block' => $index, 'media' => $media ];
            }
        }
        return $result;
    }

    public static function background( array &$block, array $media, string $new ): bool {
        $matched = 0;
        $selector = '\.' . preg_quote( $media['class'], '~' ) . '(?::hover)?\s*>\s*\.brz-bg\s*>\s*\.brz-bg-image(?::after)?';
        $pattern = '~(' . $selector . '\s*\{(?:\s*content:\s*"";)?\s*background-image:\s*)url\("([^"]*[?&](?:brizy|pulsief)_media=)' . preg_quote( $media['uid'], '~' ) . '([&"][^)]*\))~';
        foreach ( array_keys( $block['assets']['freeStyles']['generic'] ?? [] ) as $i ) {
            $asset = &$block['assets']['freeStyles']['generic'][$i]['content'];
            if ( is_string( $asset['content'] ?? null ) ) {
                $asset['content'] = preg_replace_callback( $pattern, static function ( $m ) use ( $new, &$matched ) {
                    ++$matched;
                    return $m[1] . ( '' === $new ? 'none' : 'url("' . $m[2] . $new . $m[3] );
                }, $asset['content'] );
            }
            unset( $asset );
        }
        return $matched > 0;
    }

    public static function picture( string $html, string $node, string $uid, string $new ): ?string {
        $tags = new WP_HTML_Tag_Processor( $html );
        $depth = 0; $matches = 0; $urls = 0;
        while ( $tags->next_tag( [ 'tag_closers' => 'visit' ] ) ) {
            if ( 'DIV' === $tags->get_tag() ) {
                if ( $tags->is_tag_closer() ) { $depth = max( 0, $depth - 1 ); }
                elseif ( $depth ) { ++$depth; }
                elseif ( $tags->get_attribute( 'data-brz-custom-id' ) === $node && $tags->has_class( 'brz-image' ) ) { $depth = 1; ++$matches; }
            }
            if ( ! $depth || ! in_array( $tags->get_tag(), [ 'IMG','SOURCE' ], true ) ) { continue; }
            foreach ( [ 'src','srcset','data-src','data-srcset','alt','title' ] as $attr ) {
                $old = $tags->get_attribute( $attr );
                if ( ! is_string( $old ) || ! str_contains( $old, $uid ) ) { continue; }
                if ( ! in_array( $attr, [ 'alt','title' ], true ) ) { ++$urls; }
                $tags->set_attribute( $attr, str_replace( $uid, $new, $old ) );
            }
        }
        return 1 === $matches && $urls ? $tags->get_updated_html() : null;
    }

    public static function attachment( int $id ) {
        $metadata = wp_get_attachment_metadata( $id );
        $extension = strtolower( pathinfo( (string) get_attached_file( $id ), PATHINFO_EXTENSION ) );
        if ( ! wp_attachment_is_image( $id ) || empty( $metadata['width'] ) || empty( $metadata['height'] ) || ! preg_match( '/^[a-z0-9]{2,5}$/D', $extension ) ) { return null; }
        $uid = get_post_meta( $id, 'brizy_attachment_uid', true );
        if ( '' === $uid ) {
            // The editor resolves its media proxy through this attachment metadata.
            add_post_meta( $id, 'brizy_attachment_uid', 'wp-' . md5( get_current_blog_id() . ':' . $id ) . '.' . $extension, true );
            $uid = get_post_meta( $id, 'brizy_attachment_uid', true );
        }
        return self::uid( $uid ) ? [ 'uid' => $uid, 'width' => (int) $metadata['width'], 'height' => (int) $metadata['height'], 'extension' => $extension ] : null;
    }
}

<?php
/** Editable content in Elementor's typed atomic widget properties. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class Nova_Bridge_Suite_Elementor_Atomic {
    public const IMAGE_PATH = [ 'image', 'value', 'src' ];
    public const PARAGRAPH_PATH = [ 'paragraph', 'value' ];

    private static function literal( $prop, string $type ): bool {
        return is_array( $prop ) && $type === ( $prop['$$type'] ?? null ) && empty( $prop['disabled'] ) && array_key_exists( 'value', $prop );
    }

    /** Return the editorial control only for a literal, active property. */
    public static function control( array $node ): ?array {
        if ( 'widget' !== ( $node['elType'] ?? null ) ) { return null; }
        $settings = $node['settings'] ?? [];
        if ( 'e-heading' === ( $node['widgetType'] ?? null ) && ! isset( $settings['__dynamic__']['title'] ) ) {
            $prop = $settings['title'] ?? null;
            if ( self::literal( $prop, 'escaped-html' ) && is_string( $prop['value'] ) ) {
                return [ 'path' => [ 'title', 'value' ], 'kind' => 'heading', 'format' => 'text', 'value' => $prop['value'] ];
            }
        }
        if ( 'e-paragraph' === ( $node['widgetType'] ?? null ) && ! isset( $settings['__dynamic__']['paragraph'] ) ) {
            $prop = $settings['paragraph'] ?? null;
            if ( self::literal( $prop, 'escaped-html' ) && is_string( $prop['value'] ) ) {
                return [ 'path' => self::PARAGRAPH_PATH, 'kind' => 'paragraph', 'format' => 'html', 'value' => $prop['value'] ];
            }
        }
        if ( 'e-image' !== ( $node['widgetType'] ?? null ) || isset( $settings['__dynamic__']['image'] ) ) { return null; }
        $image = $settings['image'] ?? null;
        $src = $image['value']['src'] ?? null;
        if ( ! self::literal( $image, 'image' ) || ! self::literal( $src, 'image-src' ) || ! is_array( $src['value'] ) ) { return null; }
        $id = $src['value']['id'] ?? null;
        $url = $src['value']['url'] ?? null;
        if ( null === $url && self::literal( $id, 'image-attachment-id' ) && is_numeric( $id['value'] ) ) {
            $value = function_exists( 'wp_get_attachment_url' ) ? (string) wp_get_attachment_url( (int) $id['value'] ) : '';
        } elseif ( null === $id && self::literal( $url, 'url' ) && is_string( $url['value'] ) ) {
            $value = $url['value'];
        } else {
            return null;
        }
        return [ 'path' => self::IMAGE_PATH, 'kind' => 'image_url', 'format' => 'url', 'value' => $value ];
    }

    /** Atomic Paragraph strips all other tags when rendering its inline value. */
    public static function needs_body( string $html ): bool {
        return strip_tags( $html, '<b><strong><sup><sub><s><em><u><ul><ol><li><blockquote><a><del><span><br>' ) !== $html;
    }

    /** Preserve active links and unresolved dynamic destinations when expanding a paragraph. */
    private static function has_link( array $settings ): bool {
        $link = $settings['link'] ?? null;
        if ( isset( $settings['__dynamic__']['link'] ) ) { return true; }
        if ( null === $link || [] === $link || ! empty( $link['disabled'] ) ) { return false; }
        if ( ! self::literal( $link, 'link' ) || ! is_array( $link['value'] ) ) { return true; }

        $destination = $link['value']['destination'] ?? $link['value']['href'] ?? null;
        if ( null === $destination || '' === $destination || ! empty( $destination['disabled'] ) ) { return false; }
        if ( self::literal( $destination, 'url' ) ) { return '' !== $destination['value'] && null !== $destination['value']; }
        return true;
    }

    /** Keep one layout slot so bindings on its siblings still resolve after expansion. */
    public static function body( array $node, string $html ): array {
        if ( self::has_link( $node['settings'] ?? [] ) || ! empty( $node['elements'] ) ) {
            throw new InvalidArgumentException( 'Map block-level rich text to an unlinked paragraph or a Text Editor.' );
        }
        $has_shortcode = str_contains( $html, '[' ) && ! empty( $GLOBALS['shortcode_tags'] )
            && preg_match( '/' . get_shortcode_regex() . '/s', $html );
        if ( $has_shortcode || preg_match( '/<!--\s*\/?wp:/i', $html ) ) {
            throw new InvalidArgumentException( 'Supply editorial HTML without shortcodes or block directives.' );
        }
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors( true );
        try { $loaded = $document->loadHTML( '<?xml encoding="UTF-8"><html><body>' . wp_kses_post( $html ) . '</body></html>', LIBXML_NONET ); }
        finally { libxml_clear_errors(); libxml_use_internal_errors( $previous ); }
        if ( ! $loaded ) { throw new InvalidArgumentException( 'The rich-text body could not be parsed.' ); }
        $parts = []; $inline = '';
        foreach ( $document->getElementsByTagName( 'body' )->item( 0 )->childNodes as $child ) {
            $fragment = $document->saveHTML( $child );
            if ( ! in_array( $child->nodeName, [ 'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'table', 'blockquote', 'figure', 'div', 'hr', 'pre', 'section' ], true ) ) {
                $inline .= $fragment;
                continue;
            }
            if ( '' !== trim( $inline ) ) { $parts[] = $inline; }
            $inline = '';
            $parts[] = $fragment;
        }
        if ( '' !== trim( $inline ) ) { $parts[] = $inline; }
        unset( $node['widgetType'], $node['settings']['paragraph'], $node['settings']['tag'], $node['settings']['link'] );
        $node['elType'] = 'e-div-block';
        $node['elements'] = [];
        foreach ( $parts as $index => $part ) {
            $node['elements'][] = [ 'id' => substr( hash( 'sha256', $node['id'] . '/body/' . $index ), 0, 12 ), 'elType' => 'widget',
                'widgetType' => 'text-editor', 'settings' => [ 'editor' => $part ], 'elements' => [] ];
        }
        return $node;
    }

    /** Only an active Atomic Image source in the compiled document may receive an attachment. */
    public static function is_image_target( array $document, string $target ): bool {
        if ( ! preg_match( '#^(/document/(?:0|[1-9][0-9]*)(?:/elements/(?:0|[1-9][0-9]*))*)/settings/image/value/src$#D', $target, $match ) ) { return false; }
        $node = Nova_Bridge_Suite_Recipe_Engine::get( $document, $match[1] );
        $control = is_array( $node ) ? self::control( $node ) : null;
        return self::IMAGE_PATH === ( $control['path'] ?? null );
    }
}

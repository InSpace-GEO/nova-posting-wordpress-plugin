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

    /** Only an active Atomic Image source in the compiled document may receive an attachment. */
    public static function is_image_target( array $document, string $target ): bool {
        if ( ! preg_match( '#^(/document/(?:0|[1-9][0-9]*)(?:/elements/(?:0|[1-9][0-9]*))*)/settings/image/value/src$#D', $target, $match ) ) { return false; }
        $node = Nova_Bridge_Suite_Recipe_Engine::get( $document, $match[1] );
        $control = is_array( $node ) ? self::control( $node ) : null;
        return self::IMAGE_PATH === ( $control['path'] ?? null );
    }
}

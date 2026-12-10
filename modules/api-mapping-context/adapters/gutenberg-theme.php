<?php
/** Native theme containers, their inline FAQ title, and attachment-backed media. */
defined( 'ABSPATH' ) || exit;

final class Nova_Mapping_Gutenberg_Theme {
    public static function wrapper( string $name ): bool {
        return in_array( $name, [ 'theme/hero', 'theme/hero-content', 'theme/pattern-sidebar', 'theme/contact-card', 'theme/pattern-faq', 'theme/list', 'theme/list-item', 'theme/contact-team' ], true );
    }

    public static function inline_title( string $value ): bool {
        return ! preg_match( '~<(?!/?(?:b|strong|em|i|u|span|sup|sub|br)\b)~i', $value );
    }

    public static function controls( array $block ): array {
        if ( ! empty( $block['attrs']['metadata']['bindings'] ) ) { return []; }
        $name = $block['blockName'];
        if ( in_array( $name, [ 'theme/hero', 'theme/contact-card' ], true ) ) {
            $id = $block['attrs']['mediaId'] ?? null;
            if ( ! is_int( $id ) || $id <= 0 || ! wp_attachment_is_image( $id ) ) { return []; }
            $url = wp_get_attachment_url( $id );
            return $url ? [ '/attrs/mediaId' => [ 'format' => 'url', 'kind' => 'image_url', 'value' => $url ] ] : [];
        }
        if ( 'theme/list-item' !== $name || ! class_exists( 'WP_HTML_Tag_Processor' ) ) { return []; }
        $element = Nova_Mapping_Gutenberg_Otter::element( $block['innerHTML'], 'wp-block-theme-list-item__title', 'DIV' );
        if ( ! $element ) { return []; }
        $text = substr( $block['innerHTML'], $element['body'], $element['end'] - $element['body'] );
        // The title must be wholly owned by one saved chunk, before the answer's child blocks.
        $first = $block['innerContent'][0] ?? null;
        if ( ! is_string( $first ) || $element['end'] >= strlen( $first ) || Nova_Mapping_Gutenberg_Otter::dynamic( $text )
            || ! self::inline_title( $text ) ) { return []; }
        return [ '/innerHTML' => [ 'format' => 'text', 'kind' => 'question', 'value' => html_entity_decode( strip_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ), 'element' => $element ] ];
    }

    /** The theme generates its media element during render. Mark the rendered wrapper on the preview copy. */
    public static function preview_media( string $html, array $block ): string {
        $marker = $block['attrs']['novaPreviewMediaField'] ?? null;
        if ( ! is_string( $marker ) || ! preg_match( '/^[a-f0-9]{32}$/D', $marker ) ) { return $html; }
        $tag = new WP_HTML_Tag_Processor( $html );
        $class = 'wp-block-' . str_replace( '/', '-', $block['blockName'] );
        if ( ! $tag->next_tag( [ 'class_name' => $class ] ) ) { return $html; }
        $tag->set_attribute( 'data-nova-preview-image-field', $marker );
        return $tag->get_updated_html();
    }
}

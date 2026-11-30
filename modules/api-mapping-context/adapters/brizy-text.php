<?php
/** Match editor text to the same text in the element's compiled HTML. */
defined( 'ABSPATH' ) || exit;

final class Nova_Mapping_Brizy_Text {
    public static function slots( string $html, ?string $element = null ): array {
        if ( ! class_exists( 'WP_HTML_Tag_Processor' ) ) { return []; }
        require_once __DIR__ . '/gutenberg-html-tag-cursor.php';
        $tags = new Nova_Mapping_Otter_HTML_Tags( $html );
        $stack = []; $slots = []; $owners = 0; $owner_depth = null;
        while ( $tags->next_token() ) {
            $tag = $tags->get_tag();
            if ( null === $tag ) {
                if ( '#text' !== $tags->get_token_type() || ( null !== $element && null === $owner_depth ) ) { continue; }
                $text = $tags->get_modifiable_text();
                if ( '' === trim( $text ) || array_intersect( $stack, [ 'SCRIPT', 'STYLE', 'TEXTAREA', 'NOSCRIPT' ] ) ) { continue; }
                [ $start, $length ] = $tags->span();
                $slots[] = [ 'text' => $text, 'start' => $start, 'length' => $length ];
                continue;
            }
            if ( $tags->is_tag_closer() ) {
                if ( end( $stack ) !== $tag ) { return []; }
                if ( count( $stack ) === $owner_depth ) { $owner_depth = null; }
                array_pop( $stack );
            } elseif ( ! in_array( $tag, [ 'AREA','BASE','BR','COL','EMBED','HR','IMG','INPUT','LINK','META','PARAM','SOURCE','TRACK','WBR' ], true ) ) {
                $stack[] = $tag;
                if ( null !== $element && $tags->get_attribute( 'data-brz-custom-id' ) === $element ) {
                    ++$owners;
                    $owner_depth = count( $stack );
                }
            }
        }
        return $stack || ( null !== $element && 1 !== $owners ) ? [] : $slots;
    }

    public static function replace( string $html, array $slots, array $values ): string {
        foreach ( array_reverse( $slots, true ) as $index => $slot ) {
            if ( isset( $values[$index] ) && $slot['text'] !== $values[$index] ) {
                $html = substr_replace( $html, esc_html( $values[$index] ), $slot['start'], $slot['length'] );
            }
        }
        return $html;
    }
}

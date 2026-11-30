<?php
/** Match editor text to the same text in the element's compiled HTML. */
defined( 'ABSPATH' ) || exit;

final class Nova_Mapping_Brizy_Text {
    /** Remove the widget and its single-child Brizy wrapper, retaining surrounding markup verbatim. */
    public static function without_widget( string $html, string $node ): ?string {
        require_once __DIR__ . '/gutenberg-html-tag-cursor.php';
        $tags = new Nova_Mapping_Otter_HTML_Tags( $html );
        $stack = []; $range = null;
        while ( $tags->next_token() ) {
            $tag = $tags->get_tag();
            if ( ! $tag || in_array( $tag, [ 'AREA','BASE','BR','COL','EMBED','HR','IMG','INPUT','LINK','META','PARAM','SOURCE','TRACK','WBR' ], true ) ) { continue; }
            [ $start, $length ] = $tags->span();
            if ( ! $tags->is_tag_closer() ) {
                $stack[] = [ 'tag' => $tag, 'start' => $start, 'inner' => $start + $length, 'widget' => $tags->get_attribute( 'data-brz-custom-id' ) === $node, 'wrapper' => $tags->has_class( 'brz-wrapper' ) ];
                continue;
            }
            $open = array_pop( $stack );
            if ( ( $open['tag'] ?? null ) !== $tag ) { return null; }
            if ( $open['widget'] ) {
                if ( $range ) { return null; }
                $range = [ $open['start'], $start + $length ];
            } elseif ( $range && $open['wrapper'] && $open['inner'] <= $range[0] && $start >= $range[1]
                && '' === trim( substr( $html, $open['inner'], $range[0] - $open['inner'] ) . substr( $html, $range[1], $start - $range[1] ) ) ) {
                $range = [ $open['start'], $start + $length ];
            }
        }
        return ! $stack && $range ? substr_replace( $html, '', $range[0], $range[1] - $range[0] ) : null;
    }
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

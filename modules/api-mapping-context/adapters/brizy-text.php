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

    /** Keep a paragraph's native opening tag. Group only verified inline text, never embedded widgets. */
    public static function paragraphs( string $html, array $slots ): array {
        if ( ! $slots ) { return []; }
        $tags = new Nova_Mapping_Otter_HTML_Tags( $html );
        $groups = []; $start = null; $next = 0;
        while ( $tags->next_token() ) {
            $tag = $tags->get_tag();
            if ( ! in_array( $tag, [ 'P','H1','H2','H3','H4','H5','H6' ], true ) ) { continue; }
            [ $offset, $length ] = $tags->span();
            if ( ! $tags->is_tag_closer() ) { $outer = $offset; $start = $offset + $length; continue; }
            if ( null === $start || $next >= count( $slots ) || $slots[$next]['start'] < $start || $slots[$next]['start'] >= $offset ) { $start = null; continue; }
            $first = $next;
            while ( isset( $slots[$next] ) && $slots[$next]['start'] < $offset ) { ++$next; }
            $inner = substr( $html, $start, $offset - $start );
            if ( preg_match( '~<(?!/?(?:span|a|b|strong|i|em|u|s|small|sup|sub|mark|br)(?:\s|/?>))~i', $inner ) ) { return []; }
            // Retain a sole leaf's surrounding span, even when other paragraphs need grouping.
            $groups[] = 1 === $next - $first ? $slots[$first] : [ 'text' => html_entity_decode( strip_tags( $inner ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ), 'start' => $start, 'length' => $offset - $start ];
            $groups[count( $groups ) - 1]['element'] = [ $outer, $offset + $length - $outer ];
            $start = null;
        }
        return $next === count( $slots ) ? $groups : [];
    }

    public static function button_href( string $html, string $node, ?string $replacement = null ): ?string {
        require_once __DIR__ . '/gutenberg-html-tag-cursor.php';
        $tags = new Nova_Mapping_Otter_HTML_Tags( $html );
        $found = null;
        while ( $tags->next_tag( 'A' ) ) {
            if ( $tags->get_attribute( 'data-brz-custom-id' ) !== $node ) { continue; }
            $href = $tags->get_attribute( 'href' );
            if ( null !== $found || ! is_string( $href ) ) { return null; }
            $found = $href;
            if ( null !== $replacement ) { $tags->set_attribute( 'href', $replacement ); }
        }
        return null === $found || null === $replacement ? $found : $tags->get_updated_html();
    }

    public static function replace( string $html, array $slots, array $values, array $omitted = [] ): string {
        foreach ( array_reverse( $slots, true ) as $index => $slot ) {
            if ( isset( $omitted[$index] ) && isset( $slot['element'] ) ) {
                $html = substr_replace( $html, '', ...$slot['element'] );
            } elseif ( isset( $values[$index] ) && $slot['text'] !== $values[$index] ) {
                $html = substr_replace( $html, esc_html( $values[$index] ), $slot['start'], $slot['length'] );
            }
        }
        return $html;
    }
}

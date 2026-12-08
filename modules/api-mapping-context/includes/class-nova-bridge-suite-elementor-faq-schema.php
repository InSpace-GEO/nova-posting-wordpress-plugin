<?php
/** Synchronize uniquely paired native disclosures and FAQPage entries inside one HTML widget. */
defined( 'ABSPATH' ) || exit;

final class Nova_Bridge_Suite_Elementor_FAQ_Schema {
    private static function plain( string $text ): string {
        return trim( preg_replace( '/\s+/u', ' ', $text ) );
    }

    /** Read disclosure text as displayed. Reject nested or multi-summary disclosures. */
    private static function disclosure( string $html ): ?array {
        $cursor = new WP_HTML_Tag_Processor( $html );
        $parts = [ 'name' => '', 'text' => '' ];
        $summary = false; $summaries = 0; $details = 0;
        while ( $cursor->next_token() ) {
            $tag = $cursor->get_tag();
            if ( 'DETAILS' === $tag && ! $cursor->is_tag_closer() && ++$details > 1 ) { return null; }
            if ( 'SUMMARY' === $tag ) {
                $summary = ! $cursor->is_tag_closer();
                if ( $summary ) { ++$summaries; }
            }
            $key = $summary ? 'name' : 'text';
            if ( '#text' === $cursor->get_token_type() ) { $parts[$key] .= $cursor->get_modifiable_text(); }
            elseif ( in_array( $tag, [ 'BR', 'DIV', 'P', 'LI' ], true ) ) { $parts[$key] .= ' '; }
        }
        return 1 === $summaries ? array_map( [ self::class, 'plain' ], $parts ) : null;
    }

    private static function entries( $document ): array {
        $entries = [];
        foreach ( is_array( $document ) ? $document : [ $document ] as $node ) {
            if ( ! is_object( $node ) ) { continue; }
            if ( isset( $node->{'@graph'} ) && is_array( $node->{'@graph'} ) ) {
                $entries = array_merge( $entries, self::entries( $node->{'@graph'} ) );
            }
            if ( ! in_array( 'FAQPage', (array) ( $node->{'@type'} ?? [] ), true ) ) { continue; }
            $entities = $node->mainEntity ?? [];
            foreach ( is_array( $entities ) ? $entities : [ $entities ] as $entity ) {
                if ( ! is_object( $entity ) || ! in_array( 'Question', (array) ( $entity->{'@type'} ?? [] ), true ) ) { continue; }
                $answer = $entity->acceptedAnswer ?? null;
                if ( ! is_object( $answer ) || ! in_array( 'Answer', (array) ( $answer->{'@type'} ?? [] ), true ) || ! is_string( $entity->name ?? null ) || ! is_string( $answer->text ?? null ) ) { continue; }
                $entries[] = $entity;
            }
        }
        return $entries;
    }

    /** Walk decoded properties in source order. Verify every string token before replacing any bytes. */
    private static function rewrite( string $json, $document, array $edits ): string {
        preg_match_all( '~"(?:[^"\\\\]++|\\\\.)*+"~s', $json, $tokens, PREG_OFFSET_CAPTURE );
        $index = 0; $patches = []; $valid = true;
        $string = static function ( $expected, $replacement = null ) use ( &$index, &$patches, &$valid, &$tokens ) {
            [ $raw, $offset ] = $tokens[0][$index++] ?? [ '', 0 ];
            if ( json_decode( $raw ) !== $expected ) { $valid = false; return; }
            if ( null !== $replacement ) {
                $patches[] = [ $offset, strlen( $raw ), json_encode( $replacement, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) ];
            }
        };
        $walk = static function ( $node ) use ( &$walk, $string, &$edits ) {
            if ( is_string( $node ) ) { $string( $node ); return; }
            if ( is_array( $node ) ) { foreach ( $node as $child ) { $walk( $child ); } return; }
            if ( ! is_object( $node ) ) { return; }
            foreach ( $node as $key => $value ) {
                $string( (string) $key );
                $replacement = $edits[spl_object_id( $node )][$key] ?? null;
                if ( null !== $replacement ) { $string( $value, $replacement ); }
                else { $walk( $value ); }
            }
        };
        $walk( $document );
        if ( ! $valid || count( $tokens[0] ) !== $index ) { return $json; }
        foreach ( array_reverse( $patches ) as [ $offset, $length, $replacement ] ) {
            $json = substr_replace( $json, $replacement, $offset, $length );
        }
        return $json;
    }

    public static function sync( string $html, array $original, array $updated ): string {
        if ( count( $original ) !== count( $updated ) || ! $original ) { return $html; }
        $pairs = []; $changed = [];
        foreach ( $original as $i => $fragment ) {
            $old = self::disclosure( $fragment );
            if ( ! $old || '' === $old['name'] || '' === $old['text'] ) { continue; }
            $key = serialize( $old );
            $pairs[$key] = 1 + ( $pairs[$key] ?? 0 );
            if ( $fragment === $updated[$i] ) { continue; }
            $new = self::disclosure( $updated[$i] );
            if ( $new && $old !== $new ) { $changed[$key] = array_diff_assoc( $new, $old ); }
        }
        if ( ! $changed ) { return $html; }

        $scripts = []; $matches = []; $cursor = Nova_Mapping_HTML_Cursor::create_fragment( $html );
        while ( $cursor->next_token() ) {
            if ( 'SCRIPT' !== $cursor->get_tag() || $cursor->is_tag_closer() || 'application/ld+json' !== strtolower( trim( (string) $cursor->get_attribute( 'type' ) ) )
                || array_intersect( $cursor->get_breadcrumbs(), [ 'TEMPLATE', 'NOSCRIPT', 'SVG' ] ) ) { continue; }
            [ $offset, $length ] = $cursor->source_span();
            $raw = substr( $html, $offset, $length );
            // Raw-text script tokens include both tags. Keep their attributes and original line endings.
            if ( ! preg_match( '~^<script\b(?:[^>"\x27]++|"[^"]*"|\x27[^\x27]*\x27)*>(.*)</script\s*>$~isD', $raw, $match, PREG_OFFSET_CAPTURE ) ) { continue; }
            [ $json, $start ] = $match[1];
            $document = json_decode( $json );
            $entries = self::entries( $document );
            if ( ! $entries ) { continue; }
            $position = $offset + $start;
            $scripts[$position] = [ $json, $document ];
            foreach ( $entries as $entry ) {
                $key = serialize( [ 'name' => self::plain( $entry->name ), 'text' => self::plain( $entry->acceptedAnswer->text ) ] );
                if ( isset( $changed[$key] ) ) { $matches[$key][] = [ $position, $entry ]; }
            }
        }
        $edits = [];
        foreach ( $matches as $key => $candidates ) {
            if ( 1 !== $pairs[$key] || 1 !== count( $candidates ) ) { continue; }
            [ $position, $entry ] = $candidates[0];
            foreach ( $changed[$key] as $property => $value ) {
                $owner = 'name' === $property ? $entry : $entry->acceptedAnswer;
                $edits[$position][spl_object_id( $owner )][$property] = $value;
            }
        }
        krsort( $edits, SORT_NUMERIC );
        foreach ( $edits as $position => $properties ) {
            [ $json, $document ] = $scripts[$position];
            $html = substr_replace( $html, self::rewrite( $json, $document, $properties ), $position, strlen( $json ) );
        }
        return $html;
    }
}

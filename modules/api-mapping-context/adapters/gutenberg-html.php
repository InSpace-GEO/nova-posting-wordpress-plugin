<?php
/** Field-level bindings for Custom HTML and freeform fragments in Gutenberg documents. The source is never reserialized as a DOM. */
defined( 'ABSPATH' ) || exit;
require_once __DIR__ . '/gutenberg-schema.php';

final class Nova_Mapping_Gutenberg_HTML {
    public const SLOTS = 'nova_html_slots';

    // WordPress stores markup between named blocks as a null-name block, including whitespace.
    private static function is_freeform( array $block ): bool {
        return array_key_exists( 'blockName', $block ) && null === $block['blockName']
            && str_contains( $block['innerHTML'], '<' ) && ! preg_match( '/<!--\s*\/?wp:|\[\/?[a-zA-Z_][^\]]*\]/i', $block['innerHTML'] );
    }

    public static function supports( array $block ): bool {
        return 'core/html' === ( $block['blockName'] ?? '' ) || self::is_freeform( $block );
    }

    public static function capture( array $blocks, bool $group_paragraphs = false ): array {
        foreach ( $blocks as &$block ) {
            if ( ! empty( $block['innerBlocks'] ) ) { $block['innerBlocks'] = self::capture( $block['innerBlocks'], $group_paragraphs ); }
            if ( ! self::supports( $block ) ) { continue; }
            try { $plan = self::plan( $block['innerHTML'], null === $block['blockName'], $group_paragraphs ); }
            catch ( InvalidArgumentException $error ) {
                if ( null !== $block['blockName'] ) { throw $error; }
                continue; // An opaque legacy fragment must not prevent capturing its native siblings.
            }
            if ( null === $block['blockName'] && ! $plan['fields'] ) { continue; }
            $block[self::SLOTS] = [];
            foreach ( $plan['fields'] as $key => $field ) {
                // Null means no value has been mapped into this revision, even if a sample exists.
                $block[self::SLOTS][$key] = null;
            }
        }
        return $blocks;
    }

    /** Project only editorial text for other builders that store a complete HTML fragment. */
    public static function editorial_fields( string $html ): array {
        $plan = self::plan( $html, true, true );
        $fields = [];
        foreach ( $plan['fields'] as $key => $field ) {
            if ( ! in_array( $field['kind'], [ 'heading', 'body', 'question', 'answer', 'text', 'link_text' ], true ) ) { continue; }
            $owner = $plan['owners'][$key] ?? '';
            if ( 'text' === $field['kind'] && $owner ) {
                foreach ( array_keys( $plan['details'] ?? [] ) as $details ) {
                    if ( str_starts_with( $owner, $details . '/' ) ) {
                        $field['kind'] = 'answer';
                        $field['label'] = self::label( 'answer', $field['value'] );
                        break;
                    }
                }
            }
            $field['allowed_formats'] = [ $field['format'] ];
            unset( $field['paragraph_body'] );
            $fields[$key] = $field;
        }
        return $fields;
    }

    /** Apply selected text spans in reverse byte order, preserving every other source byte. */
    public static function render_editorial_fields( string $html, array $values ): string {
        $plan = self::plan( $html, true, true );
        if ( array_diff_key( $values, self::editorial_fields( $html ) ) ) {
            throw new InvalidArgumentException( 'Cannot locate the captured HTML article field.' );
        }
        $source = $html;
        $spans = $plan['spans'];
        krsort( $spans, SORT_NUMERIC );
        foreach ( $spans as $start => $span ) {
            if ( ! isset( $span['key'] ) || ! array_key_exists( $span['key'], $values ) ) { continue; }
            $raw = substr( $html, $start, $span['length'] );
            $value = self::render_span( $raw, $span, $values, $plan['fields'] );
            $html = substr_replace( $html, $value, $start, $span['length'] );
        }
        if ( $html !== $source && ! empty( $plan['details'] ) && false !== stripos( $html, 'application/ld+json' ) ) {
            require_once dirname( __DIR__ ) . '/includes/class-nova-bridge-suite-elementor-faq-schema.php';
            $fragments = static function ( string $markup, array $projection ): array {
                $rows = [];
                foreach ( array_keys( $projection['details'] ?? [] ) as $path ) {
                    [ $offset, $length ] = $projection['ranges'][$path];
                    $rows[] = substr( $markup, $offset, $length );
                }
                return $rows;
            };
            $html = Nova_Bridge_Suite_Elementor_FAQ_Schema::sync( $html, $fragments( $source, $plan ), $fragments( $html, self::plan( $html, true, true ) ) );
        }
        return $html;
    }

    /** Compare the actual WordPress source for both legacy and newly captured recipes. */
    public static function source_blocks( array $current ): array {
        foreach ( $current as &$block ) {
            unset( $block[self::SLOTS] );
            if ( ! empty( $block['innerBlocks'] ) ) {
                $block['innerBlocks'] = self::source_blocks( $block['innerBlocks'] );
            }
        }
        return $current;
    }

    public static function fields( array $block, string $path, bool $protected, bool $element_omissions = true ): array {
        $fields = [];
        $plan = self::plan( $block['innerHTML'], null === $block['blockName'], self::grouped( $block ) );
        foreach ( $plan['fields'] as $key => $field ) {
            if ( $element_omissions ) {
                $owner = $plan['owners'][$key] ?? null;
                $field['node_target'] = null === $owner ? null : $path . '/html_elements' . $owner;
            }
            if ( ! array_key_exists( $key, $block[self::SLOTS] ) ) { continue; }
            $fields[] = $field + [
                'target' => $path . '/' . self::SLOTS . '/' . $key,
                'writable' => ! $protected, 'protected' => $protected, 'manual_purpose' => true,
            ];
        }
        return $fields;
    }

    /** Preview markers are derived from the captured block, never persisted into its blueprint. */
    public static function preview_locator( array $blueprint, array $field ): ?array {
        if ( ! preg_match( '~^(/document/[0-9]+(?:/innerBlocks/[0-9]+)*)/(?:innerHTML|nova_html_slots/([a-zA-Z0-9_]+))$~D', $field['target'], $m ) ) { return null; }
        $block = Nova_Bridge_Suite_Recipe_Engine::get( $blueprint, $m[1] );
        if ( ! is_array( $block ) || ! self::supports( $block ) ) { return null; }
        if ( 'schema_value' === $field['kind'] ) {
            return [ 'strategy' => 'unbound', 'reason' => 'Structured data has no visible element on the page.' ];
        }
        return [ 'strategy' => 'custom_html', 'marker' => self::marker( $m[1], $block['innerHTML'], $m[2] ?? 'block' ), 'precision' => isset( $m[2] ) ? 'field' : 'region' ];
    }

    public static function marker( string $path, string $html, string $key ): string {
        return substr( hash( 'sha256', $path . ':' . hash( 'sha256', $html ) . ':' . $key ), 0, 32 );
    }

    /** Called only on the authorized preview copy, before WordPress renders its native blocks. */
    public static function preview_blocks( array $blocks, string $parent = '/document' ): array {
        foreach ( $blocks as $index => &$block ) {
            $path = $parent . '/' . $index;
            if ( ! empty( $block['innerBlocks'] ) ) { $block['innerBlocks'] = self::preview_blocks( $block['innerBlocks'], $path . '/innerBlocks' ); }
            if ( ! self::supports( $block ) ) { continue; }
            $html = $block['innerHTML']; $out = ''; $end = 0;
            try {
                $spans = self::plan( $html, null === $block['blockName'] )['spans'];
                // Emit paragraph markers alongside legacy token markers so both saved revisions highlight.
                foreach ( self::plan( $html, null === $block['blockName'], true )['paragraph_tags'] ?? [] as $start => $tag ) {
                    $spans[$start] = $tag;
                }
                ksort( $spans, SORT_NUMERIC );
            }
            catch ( InvalidArgumentException $ignored ) { continue; }
            if ( null === $block['blockName'] && ! $spans ) { continue; }
            foreach ( $spans as $start => $span ) {
                if ( 'schema' === $span['kind'] ) { continue; }
                $raw = substr( $html, $start, $span['length'] );
                if ( 'text' === $span['kind'] ) {
                    $raw = '<!--nova-preview:' . self::marker( $path, $html, $span['key'] ) . '-->' . $raw . '<!--/nova-preview-->';
                } else {
                    $keys = [];
                    foreach ( $span['attributes'] as $key ) { $keys[] = self::marker( $path, $html, $key ); }
                    $tag = new WP_HTML_Tag_Processor( $raw ); $tag->next_tag();
                    $tag->set_attribute( 'data-nova-preview-fields', implode( ' ', $keys ) );
                    $raw = $tag->get_updated_html();
                }
                $out .= substr( $html, $end, $start - $end ) . $raw;
                $end = $start + $span['length'];
            }
            $id = self::marker( $path, $html, 'block' );
            $block['innerHTML'] = '<!--nova-preview-block:' . $id . '-->' . $out . substr( $html, $end ) . '<!--/nova-preview-block-->';
            $block['innerContent'] = [ $block['innerHTML'] ];
        }
        return $blocks;
    }

    private static function grouped( array $block ): bool {
        foreach ( array_keys( $block[self::SLOTS] ?? [] ) as $key ) { if ( preg_match( '/^p[0-9]+$/D', $key ) ) { return true; } }
        return false;
    }

    private static function plan( string $html, bool $freeform, bool $group = false ): array {
        static $cache = [];
        $hash = (int) $freeform . (int) $group . hash( 'sha256', $html );
        if ( isset( $cache[$hash] ) ) { return $cache[$hash]; }
        if ( ! class_exists( 'WP_HTML_Processor' ) ) { throw new InvalidArgumentException( 'Custom HTML requires the WordPress HTML API.' ); }
        require_once __DIR__ . '/gutenberg-html-cursor.php';
        $cursor = Nova_Mapping_HTML_Cursor::create_fragment( $html );
        $fields = []; $spans = []; $ordinal = 0;
        while ( $cursor->next_token() ) {
            ++$ordinal;
            if ( $cursor->is_tag_closer() || 'html' !== $cursor->get_namespace() ) { continue; }
            $tag = $cursor->get_tag();
            $trail = $cursor->get_breadcrumbs();
            if ( ! $freeform && 'SCRIPT' === $tag && 'application/ld+json' === strtolower( trim( (string) $cursor->get_attribute( 'type' ) ) ) ) {
                [ $start, $length ] = $cursor->source_span();
                $doc = Nova_Mapping_Gutenberg_Schema::document( $cursor->get_modifiable_text() );
                $prefix = 's' . $ordinal . '_';
                $spans[$start] = [ 'kind' => 'schema', 'length' => $length, 'document' => $doc, 'prefix' => $prefix ];
                Nova_Mapping_Gutenberg_Schema::project( $doc, '', 'Schema', static function ( $id, $label, $value ) use ( &$fields, $prefix ) {
                    $fields[$prefix . $id] = [
                        'kind' => 'schema_value', 'label' => $label, 'format' => 'text',
                        'value' => is_string( $value ) ? $value : json_encode( $value ),
                    ];
                    return null;
                } );
                continue;
            }
            if ( array_intersect( $trail, [ 'SCRIPT', 'STYLE', 'FORM', 'TEMPLATE', 'NOSCRIPT', 'TEXTAREA', 'IFRAME', 'CODE', 'PRE', 'SELECT' ] ) ) { continue; }
            if ( '#text' === $cursor->get_token_type() ) {
                $text = trim( $cursor->get_modifiable_text() );
                if ( '' === $text || preg_match( '/\[\/?[a-zA-Z_][^\]]*\]/', $text ) ) { continue; }
                $kind = self::text_kind( $trail );
                if ( null === $kind ) { continue; }
                [ $start, $length ] = $cursor->source_span();
                $key = 't' . $ordinal;
                $fields[$key] = [ 'kind' => $kind, 'format' => 'text', 'value' => $text,
                    'label' => self::label( $kind, $text ) ];
                $spans[$start] = [ 'kind' => 'text', 'length' => $length, 'key' => $key ];
                continue;
            }
            if ( ! in_array( $tag, [ 'A', 'IMG' ], true ) ) { continue; }
            $attributes = 'A' === $tag ? [ 'href' => 'link_url' ] : [ 'src' => 'image_url', 'alt' => 'image_alt' ];
            foreach ( $attributes as $attribute => $kind ) {
                $value = $cursor->get_attribute( $attribute );
                if ( ! is_string( $value ) || ( 'alt' !== $attribute && ! self::valid_url( $value, $attribute ) ) ) { continue; }
                // A picture source or lazy-load script can override the img's src independently.
                if ( 'src' === $attribute && ( in_array( 'PICTURE', $trail, true ) || null !== $cursor->get_attribute( 'data-src' ) || null !== $cursor->get_attribute( 'data-srcset' ) ) ) { continue; }
                [ $start, $length ] = $cursor->source_span();
                $key = 'a' . $ordinal . '_' . $attribute;
                $fields[$key] = [ 'kind' => $kind, 'format' => 'alt' === $attribute ? 'text' : 'url', 'value' => $value,
                    'label' => self::label( $kind, $value ) ];
                $spans[$start]['kind'] = 'attribute';
                $spans[$start]['length'] = $length;
                $spans[$start]['attributes'][$attribute] = $key;
            }
        }
        if ( $cursor->get_last_error() || $cursor->paused_at_incomplete_token() ) {
            throw new InvalidArgumentException( 'WordPress could not fully parse a Custom HTML block. Review its markup before using this layout.' );
        }
        if ( count( $cache ) >= 64 ) { $cache = []; }
        $elements = self::elements( $html, $spans );
        $paragraph_tags = [];
        if ( $group ) {
            foreach ( $elements['ranges'] ?? [] as $owner => [ $start, $length ] ) {
                if ( 0 !== strncasecmp( substr( $html, $start, 2 ), '<p', 2 ) ) { continue; }
                $raw = substr( $html, $start, $length );
                if ( ! preg_match( '~^<p(?:\s|>)~i', $raw ) || false === stripos( $raw, '<a' ) ) { continue; }
                $tags = new Nova_Mapping_Otter_HTML_Tags( $raw );
                $inner = $close = null; $linked = $prose = false; $in_link = false;
                while ( $tags->next_token() ) {
                    $name = $tags->get_tag();
                    if ( null === $name ) {
                        if ( '#text' !== $tags->get_token_type() ) { continue 2; }
                        if ( ! $in_link && '' !== trim( $tags->get_modifiable_text() ) ) { $prose = true; }
                        continue;
                    }
                    if ( 'P' === $name ) {
                        [ $offset, $size ] = $tags->span();
                        if ( $tags->is_tag_closer() ) { $close = $offset; }
                        elseif ( null === $inner ) { $inner = $size; }
                        else { continue 2; }
                    } elseif ( 'A' === $name ) { $linked = true; $in_link = ! $tags->is_tag_closer(); }
                    elseif ( ! in_array( $name, [ 'EM','STRONG','B','I','U','SPAN','BR','SUP','SUB' ], true ) ) { continue 2; }
                }
                if ( ! $linked || ! $prose || null === $inner || null === $close || preg_match( '/\[\/?[a-zA-Z_][^\]]*\]/', $raw ) ) { continue; }
                // Only replace already-exposed prose. Paragraphs in forms or other protected markup have no such owner.
                if ( ! in_array( $owner, $elements['owners'] ?? [], true ) ) { continue; }
                $key = 'p' . $start;
                foreach ( $spans as $position => $span ) {
                    if ( $position < $start + $inner || $position >= $start + $close ) { continue; }
                    foreach ( $span['attributes'] ?? [ $span['key'] ] as $child ) { unset( $fields[$child], $elements['owners'][$child] ); }
                    unset( $spans[$position] );
                }
                $value = substr( $raw, $inner, $close - $inner );
                $fields[$key] = [ 'kind' => 'body', 'format' => 'html', 'value' => $value, 'label' => self::label( 'body', strip_tags( $value ) ) ];
                $elements['owners'][$key] = $owner;
                $spans[$start + $inner] = [ 'kind' => 'paragraph', 'length' => $close - $inner, 'key' => $key ];
                $paragraph_tags[$start] = [ 'kind' => 'attribute', 'length' => $inner, 'attributes' => [ $key ] ];
            }
            ksort( $spans, SORT_NUMERIC );
            $ordered = [];
            foreach ( $spans as $span ) {
                if ( 'schema' === $span['kind'] ) { foreach ( $fields as $key => $field ) { if ( str_starts_with( $key, $span['prefix'] ) ) { $ordered[$key] = $field; } } continue; }
                foreach ( $span['attributes'] ?? [ $span['key'] ] as $key ) { $ordered[$key] = $fields[$key]; }
            }
            $fields = $ordered;
        }
        $body_ranges = [];
        foreach ( $spans as $position => $span ) {
            $key = $span['key'] ?? '';
            $owner = $elements['owners'][$key] ?? '';
            if ( ! $owner || ! in_array( $span['kind'], [ 'text', 'paragraph' ], true ) ) { continue; }
            [ $start, $length ] = $elements['ranges'][$owner];
            $opening = substr( $html, $start, $position - $start );
            $ending = substr( $html, $position + $span['length'], $start + $length - $position - $span['length'] );
            if ( ! preg_match( '~^<p(?:\s[^<>]*)?>$~iD', $opening ) || 0 !== strcasecmp( $ending, '</p>' ) ) { continue; }
            $body_ranges[$key] = [ $start, $length ];
            $fields[$key]['allowed_formats'] = array_values( array_unique( [ $fields[$key]['format'], 'html' ] ) );
            $fields[$key]['paragraph_body'] = true;
        }
        return $cache[$hash] = [ 'fields' => $fields, 'spans' => $spans, 'paragraph_tags' => $paragraph_tags, 'body_ranges' => $body_ranges ] + $elements;
    }

    /** Locate the enclosing explicit HTML element for each mapped token. Ambiguous fragments
     * keep their value bindings but offer no element removal. Source offsets refer to the
     * original bytes throughout compilation, even after other fields have been assigned. */
    private static function elements( string $html, array $spans ): array {
        require_once __DIR__ . '/gutenberg-html-tag-cursor.php';
        $cursor = new Nova_Mapping_Otter_HTML_Tags( $html );
        $stack = []; $owners = []; $ranges = []; $details = [];
        while ( $cursor->next_token() ) {
            $tag = $cursor->get_tag();
            [ $start, $length ] = $cursor->span();
            $parent = $stack ? end( $stack ) : null;
            if ( $cursor->is_tag_closer() ) {
                if ( ! $parent || $parent['tag'] !== $tag ) { return []; }
                array_pop( $stack );
                if ( 'DETAILS' === $tag ) { $details[$parent['path']] = true; }
                $ranges[$parent['path']] = [ $parent['start'], $start + $length - $parent['start'] ];
                continue;
            }
            $path = $parent['path'] ?? '';
            if ( null !== $tag ) {
                if ( count( $stack ) >= 28 ) { return []; }
                $path .= '/' . $start;
                if ( WP_HTML_Processor::is_void( $tag ) || in_array( $tag, [ 'SCRIPT', 'STYLE', 'TEXTAREA', 'TITLE', 'IFRAME', 'XMP', 'NOEMBED', 'NOFRAMES' ], true ) ) {
                    $ranges[$path] = [ $start, $length ];
                } else {
                    $stack[] = [ 'tag' => $tag, 'path' => $path, 'start' => $start ];
                }
            }
            if ( ! isset( $spans[$start] ) || '' === $path ) { continue; }
            $span = $spans[$start];
            if ( 'schema' === $span['kind'] ) { continue; }
            foreach ( $span['attributes'] ?? [ $span['key'] ] as $key ) { $owners[$key] = $path; }
        }
        return $stack || $cursor->paused_at_incomplete_token() ? [] : [ 'owners' => $owners, 'ranges' => $ranges, 'details' => $details ];
    }

    public static function omit( array $block, string $owner ): array {
        if ( ! isset( $block[self::SLOTS] ) || ! self::supports( $block ) ) {
            throw new InvalidArgumentException( 'Choose a listed element inside the HTML fragment.' );
        }
        $plan = self::plan( $block['innerHTML'], null === $block['blockName'] );
        if ( ! in_array( $owner, $plan['owners'] ?? [], true ) ) {
            throw new InvalidArgumentException( 'Choose a listed element inside the HTML fragment.' );
        }
        $block['nova_html_omissions'][] = $owner;
        return $block;
    }

    private static function label( string $kind, string $value ): string {
        preg_match( '/^.{0,48}/us', $value, $excerpt );
        return ucfirst( str_replace( '_', ' ', $kind ) ) . ' · ' . ( $excerpt[0] ?? '' );
    }

    private static function text_kind( array $trail ): ?string {
        foreach ( [ 'A' => 'link_text', 'BUTTON' => 'button_text', 'SUMMARY' => 'question' ] as $tag => $kind ) {
            if ( in_array( $tag, $trail, true ) ) { return $kind; }
        }
        foreach ( array_reverse( $trail ) as $tag ) {
            if ( preg_match( '/^H[1-6]$/', $tag ) ) { return 'heading'; }
            if ( in_array( $tag, [ 'P', 'LI', 'FIGCAPTION', 'BLOCKQUOTE', 'DT', 'DD', 'DIV', 'SPAN', 'TD', 'TH', 'SECTION', 'ARTICLE' ], true ) ) {
                if ( 'SPAN' === $tag || 'DIV' === $tag ) { continue; }
                return in_array( 'DETAILS', $trail, true ) ? 'answer' : 'body';
            }
        }
        return array_intersect( $trail, [ 'DIV', 'SPAN' ] ) ? 'text' : null;
    }

    public static function valid_url( string $url, string $attribute ): bool {
        if ( '' === $url || preg_match( '~[\x00-\x20\x7f<>\[\]\\\\]~', $url ) || str_starts_with( $url, '//' ) ) { return false; }
        $scheme = parse_url( $url, PHP_URL_SCHEME );
        return null === $scheme || ( is_string( $scheme ) && in_array( strtolower( $scheme ), 'src' === $attribute ? [ 'https', 'http' ] : [ 'https', 'http', 'mailto', 'tel' ], true ) );
    }

    /** Only collapse a disclosure affected by an omission. Unrecognized markup is content. */
    private static function empty_disclosure( string $shell ): bool {
        $cursor = new WP_HTML_Tag_Processor( $shell );
        while ( $cursor->next_token() ) {
            if ( '#text' === $cursor->get_token_type() && '' === trim( $cursor->get_modifiable_text() ) ) { continue; }
            $tag = $cursor->get_tag();
            if ( ! in_array( $tag, [ 'DETAILS', 'SUMMARY', 'SPAN' ], true ) ) { return false; }
            if ( $cursor->is_tag_closer() ) { continue; }
            foreach ( $cursor->get_attribute_names_with_prefix( '' ) ?? [] as $name ) {
                if ( ! in_array( $name, [ 'class', 'open', 'aria-hidden' ], true ) ) { return false; }
            }
            if ( 'SPAN' === $tag && 'true' !== $cursor->get_attribute( 'aria-hidden' ) ) { return false; }
        }
        return ! $cursor->paused_at_incomplete_token();
    }

    public static function render_blocks( array $blocks ): array {
        foreach ( $blocks as &$block ) {
            if ( ! empty( $block['innerBlocks'] ) ) { $block['innerBlocks'] = self::render_blocks( $block['innerBlocks'] ); }
            if ( ! isset( $block[self::SLOTS] ) || ! self::supports( $block ) ) { continue; }
            $source = $block['innerHTML']; $values = $block[self::SLOTS];
            $plan = self::plan( $source, null === $block['blockName'], self::grouped( $block ) ); $out = ''; $end = 0;
            $spans = $plan['spans'];
            foreach ( $spans as &$span ) {
                if ( isset( $block['nova_inline_slots'][$span['key'] ?? ''] ) ) { $span['kind'] = 'body'; }
            }
            unset( $span );
            foreach ( $block['nova_body_slots'] ?? [] as $key => $_ ) {
                if ( ! isset( $plan['body_ranges'][$key] ) ) { throw new InvalidArgumentException( 'Cannot locate the mapped body paragraph.' ); }
                [ $start, $length ] = $plan['body_ranges'][$key];
                $spans[$start] = [ 'kind' => 'body', 'key' => $key, 'length' => $length ];
            }
            $affected = [];
            foreach ( $block['nova_html_omissions'] ?? [] as $owner ) {
                if ( ! isset( $plan['ranges'][$owner] ) ) { throw new InvalidArgumentException( 'Cannot locate the removed HTML element.' ); }
                [ $start, $length ] = $plan['ranges'][$owner];
                $spans[$start] = [ 'kind' => 'omit', 'length' => $length ];
                // Group removed elements under their nearest disclosure in source order.
                $ancestor = $owner;
                while ( false !== ( $slash = strrpos( $ancestor, '/' ) ) ) {
                    $ancestor = substr( $ancestor, 0, $slash );
                    if ( isset( $plan['details'][$ancestor] ) ) {
                        $affected[$ancestor][$start] = $length;
                        break;
                    }
                }
            }
            foreach ( $affected as $path => $removed ) {
                [ $start, $length ] = $plan['ranges'][$path];
                $offset = $start;
                $shell = '';
                ksort( $removed, SORT_NUMERIC );
                foreach ( $removed as $position => $size ) {
                    if ( $position < $offset ) { continue; }
                    $shell .= substr( $source, $offset, $position - $offset );
                    $offset = $position + $size;
                }
                $shell .= substr( $source, $offset, $start + $length - $offset );
                if ( self::empty_disclosure( $shell ) ) {
                    $spans[$start] = [ 'kind' => 'omit', 'length' => $length ];
                }
            }
            ksort( $spans, SORT_NUMERIC );
            foreach ( $spans as $start => $span ) {
                if ( $start < $end ) { continue; }
                if ( 'omit' === $span['kind'] ) {
                    $out .= substr( $source, $end, $start - $end );
                    $end = $start + $span['length'];
                    continue;
                }
                $original = substr( $source, $start, $span['length'] );
                $out .= substr( $source, $end, $start - $end ) . self::render_span( $original, $span, $values, $plan['fields'] );
                $end = $start + $span['length'];
            }
            $block['innerHTML'] = $out . substr( $source, $end );
            $block['innerContent'] = [ $block['innerHTML'] ];
        }
        return $blocks;
    }

    private static function render_span( string $raw, array $span, array $values, array $fields ): string {
        if ( 'body' === $span['kind'] ) { return wp_kses_post( $values[$span['key']] ); }
        if ( 'paragraph' === $span['kind'] ) {
            $value = $values[$span['key']] ?? null;
            if ( null === $value || $raw === $value ) { return $raw; }
            if ( preg_match( '/\[\/?[a-zA-Z_][^\]]*\]/', $value ) ) { throw new InvalidArgumentException( 'Shortcodes cannot be introduced into a mapped paragraph.' ); }
            $value = trim( $value );
            if ( preg_match( '~^<p>([\s\S]*)</p>$~iD', $value, $match ) ) { $value = $match[1]; }
            if ( preg_match( '~</?(?!(?:a|em|strong|b|i|u|span|br|sup|sub)\b)[a-z]~i', $value ) || wp_kses_post( $value ) !== $value ) { throw new InvalidArgumentException( 'Use inline rich text inside this paragraph.' ); }
            return $value;
        }
        if ( 'schema' === $span['kind'] ) {
            $doc = Nova_Mapping_Gutenberg_Schema::project( $span['document'], '', 'Schema', static function ( $id ) use ( $values, $span ) {
                return $values[$span['prefix'] . $id] ?? null;
            } );
            if ( null === $doc ) { return ''; }
            $token = new WP_HTML_Tag_Processor( $raw );
            $json = wp_json_encode( $doc, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_HEX_APOS | JSON_UNESCAPED_UNICODE );
            if ( ! is_string( $json ) || ! $token->next_tag() || ! $token->set_modifiable_text( $json ) ) { throw new InvalidArgumentException( 'Cannot write the mapped JSON-LD.' ); }
            return $token->get_updated_html();
        }
        if ( 'text' === $span['kind'] ) {
            $key = $span['key']; $value = $values[$key] ?? null;
            if ( null === $value || $value === $fields[$key]['value'] ) { return $raw; }
            preg_match( '/^(\s*).*?(\s*)$/sD', $raw, $space );
            return $space[1] . str_replace( '[', '&#91;', htmlspecialchars( $value, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8' ) ) . $space[2];
        }
        $tag = new WP_HTML_Tag_Processor( $raw );
        $tag->next_tag();
        foreach ( $span['attributes'] as $attribute => $key ) {
            $value = $values[$key] ?? null;
            if ( null === $value || $value === $fields[$key]['value'] ) { continue; }
            if ( 'alt' !== $attribute && '' !== $value && ! self::valid_url( $value, $attribute ) ) { throw new InvalidArgumentException( 'Supply a safe public URL for the Custom HTML field.' ); }
            if ( preg_match( '/\[\/?[a-zA-Z_][^\]]*\]/', $value ) ) { throw new InvalidArgumentException( 'Shortcodes cannot be introduced in a mapped HTML attribute.' ); }
            if ( ! $tag->set_attribute( $attribute, $value ) ) { throw new InvalidArgumentException( 'WordPress rejected a mapped HTML attribute.' ); }
            if ( 'src' === $attribute ) {
                $tag->remove_attribute( 'srcset' );
                $tag->remove_attribute( 'sizes' );
            }
        }
        return $tag->get_updated_html();
    }
}

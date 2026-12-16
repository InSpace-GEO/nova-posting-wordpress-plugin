<?php
/** Static editorial values in Kadence blocks. Layout, query and dynamic settings remain native. */
defined( 'ABSPATH' ) || exit;

final class Nova_Mapping_Gutenberg_Kadence {
    public static function controls( array $block ): array {
        $attrs = $block['attrs'];
        if ( ! class_exists( 'WP_HTML_Tag_Processor' ) || ! empty( $attrs['metadata']['bindings'] ) || ! empty( $attrs['kadenceDynamic'] ) ) { return []; }
        $html = $block['innerHTML'];
        $controls = [];
        switch ( $block['blockName'] ) {
            case 'kadence/pane':
                $title = Nova_Mapping_Gutenberg_Otter::element( $html, 'kt-blocks-accordion-title', 'SPAN' );
                if ( ! $title ) { break; }
                $markup = substr( $html, $title['body'], $title['end'] - $title['body'] );
                if ( Nova_Mapping_Gutenberg_Otter::dynamic( $markup ) ) { break; }
                // Keep formatting around a single text run, but mark the whole title in preview.
                if ( preg_match( '~\A((?:\s*<(?:strong|b|em|i|a|span)\b[^>]*>)+)([^<>]+)((?:</(?:strong|b|em|i|a|span)>\s*)+)\z~i', $markup, $run ) ) {
                    $title['body'] += strlen( $run[1] );
                    $title['end'] -= strlen( $run[3] );
                }
                $controls['/innerHTML'] = [ 'element' => $title, 'kind' => 'question', 'format' => 'text',
                    'value' => html_entity_decode( strip_tags( $markup ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ];
                break;
            case 'kadence/advancedheading':
                $element = Nova_Mapping_Gutenberg_Otter::element( $html, 'wp-block-kadence-advancedheading' );
                if ( ! $element || ! in_array( $element['tag'], [ 'H1', 'H2', 'H3', 'H4', 'H5', 'H6', 'P', 'DIV', 'SPAN' ], true ) ) { break; }
                $markup = substr( $html, $element['body'], $element['end'] - $element['body'] );
                if ( Nova_Mapping_Gutenberg_Otter::dynamic( $markup ) ) { break; }
                $heading = 'H' === $element['tag'][0];
                $controls['/innerHTML'] = [ 'element' => $element, 'kind' => $heading ? 'heading' : 'body', 'format' => $heading ? 'text' : 'html',
                    'value' => $heading ? html_entity_decode( strip_tags( $markup ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : $markup ];
                break;
            case 'kadence/singlebtn':
                if ( '' !== trim( $html ) || $block['innerBlocks'] ) { break; }
                foreach ( [ 'text' => 'button_text', 'link' => 'link_url' ] as $key => $kind ) {
                    if ( ! is_string( $attrs[$key] ?? null ) || Nova_Mapping_Gutenberg_Otter::dynamic( $attrs[$key] ) ) { continue; }
                    $controls['/attrs/' . $key] = [ 'kind' => $kind, 'format' => 'link' === $key ? 'url' : 'text',
                        'value' => 'link' === $key ? $attrs[$key] : html_entity_decode( strip_tags( $attrs[$key] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ];
                }
                break;
            case 'kadence/tabs':
                if ( ! is_array( $attrs['titles'] ?? null ) ) { break; }
                foreach ( $attrs['titles'] as $i => $title ) {
                    if ( ! is_int( $i ) || ! is_string( $title['text'] ?? null ) || ! empty( $title['onlyIcon'] ) || Nova_Mapping_Gutenberg_Otter::dynamic( $title['text'] ) ) { continue; }
                    $anchor = Nova_Mapping_Gutenberg_Otter::element( $html, 'kt-tab-title-' . ( $i + 1 ), 'A' );
                    if ( ! $anchor || ! is_string( $anchor['href'] ) || ! str_starts_with( $anchor['href'], '#' ) ) { continue; }
                    $inner = substr( $html, $anchor['body'], $anchor['end'] - $anchor['body'] );
                    $label = Nova_Mapping_Gutenberg_Otter::element( $inner, 'kt-title-text', 'SPAN' );
                    if ( ! $label || substr( $inner, $label['body'], $label['end'] - $label['body'] ) !== $title['text'] ) { continue; }
                    foreach ( [ 'start', 'body', 'end' ] as $offset ) { $label[$offset] += $anchor['body']; }
                    $controls["/attrs/titles/$i/text"] = [ 'element' => $label, 'kind' => 'tab_title', 'format' => 'text',
                        'value' => html_entity_decode( strip_tags( $title['text'] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ), 'index' => $i, 'anchor' => substr( $anchor['href'], 1 ) ];
                }
                break;
            case 'kadence/image':
                if ( ! in_array( $attrs['linkDestination'] ?? 'none', [ '', 'none' ], true ) || [ $html ] !== $block['innerContent'] ) { break; }
                require_once __DIR__ . '/gutenberg-html-tag-cursor.php';
                $tags = new Nova_Mapping_Otter_HTML_Tags( $html );
                if ( ! $tags->next_tag( 'IMG' ) || $tags->get_attribute( 'srcset' ) || $tags->get_attribute( 'sizes' ) ) { break; }
                [ $start ] = $tags->span();
                foreach ( [ 'src' => 'image_url', 'alt' => 'alt' ] as $key => $kind ) {
                    $value = $tags->get_attribute( $key );
                    if ( ! is_string( $value ) || Nova_Mapping_Gutenberg_Otter::dynamic( $value ) ) { continue; }
                    $controls['src' === $key ? '/innerHTML' : '/innerContent/0'] = [ 'kind' => $kind, 'format' => 'src' === $key ? 'url' : 'text', 'value' => $value, 'element' => [ 'start' => $start ] ];
                }
                if ( $tags->next_tag( 'IMG' ) ) { return []; }
                break;
        }
        return $controls;
    }

    public static function bind( array $block, string $target, array $control, string $format, string $value ) {
        if ( $control['value'] === $value ) { return $block; }
        if ( Nova_Mapping_Gutenberg_Otter::dynamic( $value ) ) { return new WP_Error( 'nova_recipe_kadence_value', 'Use static editorial content for the selected Kadence field.', [ 'status' => 422 ] ); }
        switch ( $block['blockName'] ) {
            case 'kadence/singlebtn':
                $block['attrs'][basename( $target )] = 'text' === $format ? esc_html( $value ) : $value;
                return $block;
            case 'kadence/tabs':
                $i = $control['index'];
                $block['attrs']['titles'][$i]['anchor'] = $control['anchor'];
                $block['attrs']['titles'][$i]['text'] = esc_html( $value );
                break;
            case 'kadence/image':
                $tags = new WP_HTML_Tag_Processor( $block['innerHTML'] );
                $tags->next_tag( 'IMG' );
                $key = 'url' === $format ? 'src' : 'alt';
                $tags->set_attribute( $key, $value );
                if ( $value !== $tags->get_attribute( $key ) ) { return new WP_Error( 'nova_recipe_kadence_image', 'WordPress could not store the image field.', [ 'status' => 422 ] ); }
                if ( 'src' === $key && isset( $block['attrs']['id'] ) ) {
                    $tags->remove_class( 'wp-image-' . $block['attrs']['id'] );
                    unset( $block['attrs']['id'] );
                    $id = attachment_url_to_postid( $value );
                    if ( $id ) { $block['attrs']['id'] = $id; $tags->add_class( 'wp-image-' . $id ); }
                }
                $attr = 'src' === $key ? 'url' : 'alt';
                if ( array_key_exists( $attr, $block['attrs'] ) ) { $block['attrs'][$attr] = $value; }
                $block['innerHTML'] = $tags->get_updated_html();
                $block['innerContent'] = [ $block['innerHTML'] ];
                return $block;
        }
        if ( 'html' === $format && 'P' === $control['element']['tag'] && preg_match( '~^\s*<p>(.*?)</p>\s*$~isD', $value, $match ) ) { $value = $match[1]; }
        return Nova_Mapping_Gutenberg_Otter::bind( $block, '/innerHTML', $control, $format, $value );
    }

    /** Reconcile saved counts and selectors only when a repeat changes the pane list. */
    public static function resize_accordion( array $block ) {
        $count = count( $block['innerBlocks'] );
        $block['attrs']['paneCount'] = $count;
        self::sync_markup( $block, "kt-accordion-has-$count-panes" );
        $seen = [];
        foreach ( $block['innerBlocks'] as $index => &$pane ) {
            if ( 'kadence/pane' !== ( $pane['blockName'] ?? '' ) ) {
                return new WP_Error( 'nova_recipe_kadence_pane', 'Repeat only Kadence panes inside an accordion.', [ 'status' => 422 ] );
            }
            $pane['attrs']['id'] = $index + 1;
            self::unique_ids( $pane, $seen, $block['attrs']['uniqueID'] ?? '' );
        }
        return $block;
    }

    private static function unique_ids( array &$node, array &$seen, string $scope ): void {
        $id = $node['attrs']['uniqueID'] ?? '';
        $old = '';
        if ( is_string( $id ) && '' !== $id && str_starts_with( $node['blockName'] ?? '', 'kadence/' ) ) {
            if ( isset( $seen[$id] ) ) {
                $old = $id;
                $hash = hash( 'sha256', "$scope:$id:" . count( $seen ) );
                $id = '_' . substr( $hash, 0, 6 ) . '-' . substr( $hash, 6, 2 );
                $node['attrs']['uniqueID'] = $id;
            }
            $seen[$id] = true;
        }
        $ordinal = 'kadence/pane' === $node['blockName'] && isset( $node['attrs']['id'] ) ? 'kt-accordion-pane-' . $node['attrs']['id'] : '';
        if ( $old || $ordinal ) { self::sync_markup( $node, $ordinal, $old ); }
        foreach ( $node['innerBlocks'] as &$child ) { self::unique_ids( $child, $seen, $scope ); }
    }

    private static function sync_markup( array &$node, string $ordinal, string $old = '' ): void {
        foreach ( $node['innerContent'] as &$chunk ) {
            if ( ! is_string( $chunk ) ) { continue; }
            $tags = new WP_HTML_Tag_Processor( $chunk );
            while ( $tags->next_tag() ) {
                foreach ( $tags->class_list() as $class ) {
                    if ( $ordinal && preg_match( '/^kt-accordion-(?:has-\d+-panes|pane-\d+)$/', $class ) ) {
                        $tags->remove_class( $class );
                        $tags->add_class( $ordinal );
                    } elseif ( $old && preg_match( '/^k[tb]-/', $class ) && str_ends_with( $class, $old ) ) {
                        $tags->remove_class( $class );
                        $tags->add_class( substr( $class, 0, -strlen( $old ) ) . $node['attrs']['uniqueID'] );
                    }
                }
                $data = $tags->get_attribute( 'data-kb-block' );
                if ( $old && is_string( $data ) && str_ends_with( $data, $old ) ) {
                    $tags->set_attribute( 'data-kb-block', substr( $data, 0, -strlen( $old ) ) . $node['attrs']['uniqueID'] );
                }
            }
            $chunk = $tags->get_updated_html();
        }
        $node['innerHTML'] = implode( '', array_filter( $node['innerContent'], 'is_string' ) );
    }

    public static function preview_button( string $html, array $block ): string {
        $markers = $block['attrs']['novaPreviewFields'] ?? [];
        if ( ! is_array( $markers ) || ! $markers ) { return $html; }
        $tags = new WP_HTML_Tag_Processor( $html );
        if ( $tags->next_tag( [ 'class_name' => 'kb-button' ] ) ) { $tags->set_attribute( 'data-nova-preview-fields', implode( ' ', $markers ) ); }
        return $tags->get_updated_html();
    }
}

<?php
/** Native Elementor prototypes and protected complete-frame compilation. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once __DIR__ . '/class-nova-bridge-suite-theme-presentation.php';
require_once __DIR__ . '/class-nova-bridge-suite-elementor-reusable.php';
require_once dirname( __DIR__ ) . '/adapters/elementor/class-document-presentation.php';
require_once dirname( __DIR__ ) . '/adapters/elementor/class-element-registry.php';
if ( ! class_exists( '\\NOVA_Mapping_Elementor\\Elementor_Service', false ) ) {
    require_once dirname( __DIR__ ) . '/adapters/elementor/class-elementor-service.php';
}
require_once __DIR__ . '/class-nova-bridge-suite-elementor-media-controls.php';
require_once __DIR__ . '/class-nova-bridge-suite-elementor-atomic.php';

require_once dirname( __DIR__ ) . '/adapters/embedded-article.php';

require_once __DIR__ . '/class-nova-bridge-suite-elementor-html-article.php';

final class Nova_Bridge_Suite_Recipe_Elementor {
    public const VERSION = 'nova-elementor-prototype-adapter-v1';
    private const ATOMIC_LAYOUTS = [ 'e-flexbox', 'e-grid', 'e-div-block', 'e-accordion', 'e-accordion-item', 'e-accordion-item-header', 'e-accordion-item-title', 'e-accordion-item-icon', 'e-accordion-item-content' ];
    private const NODE_TYPES = [ ...self::ATOMIC_LAYOUTS, 'container', 'section', 'column', 'widget' ];
    private function error( string $message ): WP_Error { return Nova_Bridge_Suite_Recipe_Engine::error( 'elementor', $message ); }
    private function safe( callable $work ) { try { return $work(); } catch ( InvalidArgumentException $error ) { return $this->error( $error->getMessage() ); } catch ( Throwable $error ) { return $this->error( 'The complete native Elementor blueprint is unavailable.' ); } }
    private function walk( array $nodes, callable $visitor, array $path = [], int $depth = 0 ): void {
        if ( $depth > 32 || ! Nova_Bridge_Suite_Recipe_Engine::list_array( $nodes ) ) { Nova_Bridge_Suite_Recipe_Engine::fail( 'Elementor child arrays must remain ordered and bounded to 32 levels.' ); }
        foreach ( $nodes as $index => $node ) {
            // Elementor omits empty settings when serializing an atomic layout element.
            if ( ( in_array( $node['elType'] ?? null, self::ATOMIC_LAYOUTS, true ) || in_array( $node['widgetType'] ?? '', [ 'e-paragraph', 'text-editor' ], true ) ) && ! array_key_exists( 'settings', $node ) ) { $node['settings'] = []; }
            if ( is_string( $node['elType'] ?? null ) && ! in_array( $node['elType'], self::NODE_TYPES, true ) ) {
                Nova_Bridge_Suite_Recipe_Engine::fail( sprintf( 'Unsupported Elementor element type "%s" at %s.', sanitize_key( $node['elType'] ), $this->pointer( array_merge( $path, [ $index ] ) ) ) );
            }
            if ( ! is_array( $node ) || ! is_string( $node['id'] ?? null ) || '' === $node['id'] || strlen( $node['id'] ) > 128 || ! in_array( $node['elType'] ?? '', self::NODE_TYPES, true ) || ! is_array( $node['settings'] ?? null ) || ( isset( $node['elements'] ) && ! is_array( $node['elements'] ) ) ) { Nova_Bridge_Suite_Recipe_Engine::fail( 'A complete native Elementor node has an identity, registered kind, settings and ordered children.' ); }
            $pointer = array_merge( $path, [ $index ] ); $visitor( $node, $pointer ); $this->walk( $node['elements'] ?? [], $visitor, array_merge( $pointer, [ 'elements' ] ), $depth + 1 );
        }
    }
    private function pointer( array $parts ): string { return '/' . implode( '/', array_map( static function ( $part ) { return str_replace( [ '~', '/' ], [ '~0', '~1' ], (string) $part ); }, $parts ) ); }
    private function document( array $native ): array { return array_key_exists( 'document', $native ) ? $native['document'] : $native; }
    public function validate_blueprint( array $blueprint ) {
        return $this->safe( function () use ( $blueprint ) {
            if ( ! Nova_Bridge_Suite_Recipe_Engine::list_array( $blueprint['document'] ?? null ) || ( isset( $blueprint['meta'] ) && ! is_array( $blueprint['meta'] ) ) || ( isset( $blueprint['template'] ) && ! is_string( $blueprint['template'] ) ) ) { Nova_Bridge_Suite_Recipe_Engine::fail( 'Elementor needs a complete document list and optional native page settings/template.' ); }
            if ( array_key_exists( 'theme_presentation', $blueprint ) ) { $check = Nova_Bridge_Suite_Theme_Presentation::validate( $blueprint['theme_presentation'] ); if ( is_wp_error( $check ) ) { return $check; } }
            if ( array_key_exists( 'document_settings', $blueprint ) ) { $check = \NOVA_Mapping_Elementor\Document_Presentation::validate( $blueprint['document_settings'] ); if ( is_wp_error( $check ) ) { return $check; } }
            Nova_Bridge_Suite_Recipe_Engine::json( $blueprint ); $ids = []; $anchors = []; $count = 0;
            $this->walk( $blueprint['document'], function ( $node ) use ( &$ids, &$anchors, &$count ) {
                if ( ++$count > 2000 || isset( $ids[ $node['id'] ] ) ) { Nova_Bridge_Suite_Recipe_Engine::fail( 'The complete Elementor tree exceeds 2000 nodes or contains duplicate native identities.' ); } $ids[ $node['id'] ] = true; Nova_Bridge_Suite_Elementor_Reusable::validate_copy( $node );
                $anchor = $node['settings']['_element_id'] ?? ''; if ( '' !== $anchor ) { if ( ! is_string( $anchor ) || preg_match( '/[\x00-\x20]/', $anchor ) || isset( $anchors[ $anchor ] ) ) { Nova_Bridge_Suite_Recipe_Engine::fail( 'Explicit native HTML anchors must be unique within the saved blueprint.' ); } $anchors[ $anchor ] = true; }
                $scan = static function ( $value, string $key = '' ) use ( &$scan, &$anchors ) { if ( is_array( $value ) ) { foreach ( $value as $name => $child ) { $scan( $child, (string) $name ); } } elseif ( is_string( $value ) && in_array( $key, [ 'title', 'editor', 'html', 'tab_title', 'tab_content' ], true ) ) { foreach ( self::html_anchors( $value ) as $anchor ) { if ( isset( $anchors[ $anchor ] ) ) { Nova_Bridge_Suite_Recipe_Engine::fail( 'Inline and native HTML anchor targets must be unambiguous within the complete document.' ); } $anchors[ $anchor ] = true; } } }; $scan( $node['settings'] );
                if ( 'nested-tabs' === ( $node['widgetType'] ?? '' ) && ( ! Nova_Bridge_Suite_Recipe_Engine::list_array( $node['settings']['tabs'] ?? null ) || count( $node['settings']['tabs'] ) !== count( $node['elements'] ?? [] ) ) ) { Nova_Bridge_Suite_Recipe_Engine::fail( 'A complete native nested-tabs document must retain one navigation record per panel.' ); }
                if ( 'nested-accordion' === ( $node['widgetType'] ?? '' ) && array_key_exists( 'items', $node['settings'] ) && ( ! Nova_Bridge_Suite_Recipe_Engine::list_array( $node['settings']['items'] ) || count( $node['settings']['items'] ) !== count( $node['elements'] ?? [] ) ) ) { Nova_Bridge_Suite_Recipe_Engine::fail( 'A complete native nested accordion must retain one question record per panel.' ); }
            } );
            return $blueprint;
        } );
    }
    private function node_for_target( array $native, string $target ): array {
        $parts = Nova_Bridge_Suite_Recipe_Engine::parts( $target ); $position = array_search( 'settings', $parts, true );
        if ( false === $position || $position < 1 ) { Nova_Bridge_Suite_Recipe_Engine::fail( 'Only declared editorial Elementor settings can be bound.' ); }
        $node = Nova_Bridge_Suite_Recipe_Engine::get( $native, $this->pointer( array_slice( $parts, 0, $position ) ), $found );
        if ( ! $found || ! is_array( $node ) || ! in_array( $node['elType'] ?? '', self::NODE_TYPES, true ) ) { Nova_Bridge_Suite_Recipe_Engine::fail( 'The binding does not resolve to an existing native element.' ); }
        return [ $node, array_slice( $parts, $position + 1 ) ];
    }
    /** A newly inserted text widget can render its provider default without storing it. */
    private static function inherited_text( array $node ): ?array {
        $widget = $node['widgetType'] ?? '';
        if ( 'widget' !== ( $node['elType'] ?? '' ) || ! in_array( $widget, [ 'e-paragraph', 'text-editor' ], true ) ) { return null; }
        $key = 'text-editor' === $widget ? 'editor' : 'paragraph';
        $settings = $node['settings'] ?? [];
        if ( array_key_exists( $key, $settings ) || isset( $settings['__dynamic__'][$key] ) || isset( $settings['__globals__'][$key] ) ) { return null; }
        $manager = class_exists( '\Elementor\Plugin' ) ? ( \Elementor\Plugin::instance()->widgets_manager ?? null ) : null;
        $type = $manager ? $manager->get_widget_types( $widget ) : null;
        if ( 'paragraph' === $key ) {
            $schema = is_callable( [ $type, 'get_props_schema' ] ) ? $type->get_props_schema() : [];
            $prop = $schema[$key] ?? null;
            $default = is_callable( [ $prop, 'get_default' ] ) ? $prop->get_default() : null;
            $value = is_array( $default ) ? ( $default['value'] ?? null ) : $default;
            return [ $key => [ '$$type' => 'escaped-html', 'value' => is_string( $value ) ? $value : '' ] ];
        }
        $control = is_callable( [ $type, 'get_controls' ] ) ? $type->get_controls( $key ) : [];
        return [ $key => is_string( $control['default'] ?? null ) ? $control['default'] : '' ];
    }

    public function validate_binding( array $native, array $binding ) {
        return $this->safe( function () use ( $native, $binding ) {
            $article = Nova_Bridge_Suite_Elementor_HTML_Article::owner( $binding['target'] );
            if ( $article ) {
                $node = Nova_Bridge_Suite_Recipe_Engine::get( $native, $article );
                foreach ( Nova_Bridge_Suite_Elementor_HTML_Article::fields( (array) $node, $article ) as $field ) {
                    if ( $field['target'] === $binding['target'] && $field['format'] === $binding['format'] ) { return true; }
                }
                return $this->error( 'Choose a captured editorial field inside the HTML widget.' );
            }
            $owner = Nova_Mapping_Embedded_Article::owner( $binding['target'] );
            if ( $owner ) {
                $check = $this->validate_binding( $native, [ 'target' => $owner, 'format' => 'html' ] );
                [ $node, $path ] = $this->node_for_target( $native, $owner );
                if ( 'text-editor' !== ( $node['widgetType'] ?? '' ) || [ 'editor' ] !== $path ) { return $this->error( 'Choose a native Text Editor article.' ); }
                return is_wp_error( $check ) ? $check : Nova_Mapping_Embedded_Article::validate( $native, $binding );
            }
            list( $node, $path ) = $this->node_for_target( $native, $binding['target'] ); $widget = $node['widgetType'] ?? ''; $settings = $node['settings'] ?? [];
            if ( Nova_Bridge_Suite_Elementor_Reusable::reference( $node ) ) { Nova_Bridge_Suite_Recipe_Engine::fail( 'This is a shared Elementor component. Create an independent copy for mapping; NOVA never edits the shared original.' ); }
            $default = self::inherited_text( $node );
            if ( $default && ( [ 'editor' ] === $path && isset( $default['editor'] ) || Nova_Bridge_Suite_Elementor_Atomic::PARAGRAPH_PATH === $path && isset( $default['paragraph'] ) ) ) {
                return in_array( $binding['format'], [ 'text', 'html' ], true ) ? true : $this->error( 'Choose text or rich text for this editor.' );
            }
            $atomic = Nova_Bridge_Suite_Elementor_Atomic::control( $node );
            if ( $atomic && $atomic['path'] === $path ) {
                if ( 'image_url' === $atomic['kind'] ) {
                    return 'url' === $binding['format'] ? true : $this->error( 'Choose a native image mapping for the Atomic Image source.' );
                }
                return in_array( $binding['format'], [ 'text', 'html' ], true ) ? true : $this->error( 'Choose text or rich text for the atomic text field.' );
            }
            $value = Nova_Bridge_Suite_Recipe_Engine::get( $native, $binding['target'], $found );
            $cursor = $settings; $dynamic = false;
            foreach ( $path as $part ) {
                if ( ! is_array( $cursor ) ) { break; }
                if ( isset( $cursor['__dynamic__'][ $part ] ) ) { $dynamic = true; break; }
                $cursor = $cursor[ $part ] ?? null;
            }
            $media = Nova_Bridge_Suite_Elementor_Media_Controls::descriptor( $node, $path );
            if ( ! $found || is_array( $value ) || $dynamic || ! empty( $media['protected'] ) ) { Nova_Bridge_Suite_Recipe_Engine::fail( 'Missing, structured and dynamic Elementor content remains protected.' ); }
            $formats = [];
            if ( $media ) { $formats = [ 'url' ]; }
            elseif ( 'heading' === $widget && [ 'title' ] === $path ) { $formats = [ 'text', 'html' ]; }
            elseif ( 'text-editor' === $widget && [ 'editor' ] === $path ) { $formats = [ 'text', 'html' ]; }
            elseif ( 'button' === $widget && [ 'text' ] === $path ) { $formats = [ 'text', 'html' ]; }
            elseif ( in_array( $widget, [ 'heading', 'button', 'image' ], true ) && [ 'link', 'url' ] === $path ) { $formats = [ 'url' ]; }
            elseif ( 'image' === $widget && [ 'image', 'url' ] === $path ) { $formats = [ 'url' ]; }
            elseif ( 'image' === $widget && [ 'image', 'alt' ] === $path && empty( $settings['image']['id'] ) ) { $formats = [ 'text' ]; }
            elseif ( 'image' === $widget && [ 'caption' ] === $path ) { $formats = [ 'text', 'html' ]; }
            elseif ( in_array( $widget, [ 'accordion', 'toggle', 'nested-tabs' ], true ) && count( $path ) === 3 && 'tabs' === $path[0] && ctype_digit( $path[1] ) && in_array( $path[2], [ 'tab_title', 'tab_content' ], true ) ) { $formats = [ 'text', 'html' ]; }
            elseif ( 'nested-accordion' === $widget && count( $path ) === 3 && 'items' === $path[0] && ctype_digit( $path[1] ) && 'item_title' === $path[2] ) { $formats = [ 'text', 'html' ]; }
            elseif ( 'icon-list' === $widget && count( $path ) === 3 && 'icon_list' === $path[0] && ctype_digit( $path[1] ) && 'text' === $path[2] ) { $formats = [ 'text', 'html' ]; }
            elseif ( 'icon-list' === $widget && count( $path ) === 4 && 'icon_list' === $path[0] && ctype_digit( $path[1] ) && [ 'link', 'url' ] === array_slice( $path, 2 ) ) { $formats = [ 'url' ]; }
            elseif ( 'table-of-contents' === $widget && [ 'title' ] === $path ) { $formats = [ 'text', 'html' ]; }
            elseif ( 'google_maps' === $widget && [ 'address' ] === $path ) { if ( ! is_string( $value ) ) { Nova_Bridge_Suite_Recipe_Engine::fail( 'The native Google Maps location must remain a text address or place name.' ); } $formats = [ 'text' ]; }
            if ( ! in_array( $binding['format'], $formats, true ) ) {
                if ( 'image' === $widget && [ 'image', 'alt' ] === $path && ! empty( $settings['image']['id'] ) ) { Nova_Bridge_Suite_Recipe_Engine::fail( 'Elementor reads alternative text from this image\'s Media Library attachment. Edit the attachment in WordPress to change it.' ); }
                if ( count( $path ) === 2 && 'alt' === $path[1] && 0 === strpos( $path[0], 'background_' ) ) { Nova_Bridge_Suite_Recipe_Engine::fail( 'Elementor renders this image as a CSS background. CSS backgrounds have no alternative-text attribute.' ); }
                if ( count( $path ) === 3 && 'background_slideshow_gallery' === $path[0] && 'url' === $path[2] ) {
                    Nova_Bridge_Suite_Recipe_Engine::fail( 'slideshow' === ( $settings['background_background'] ?? '' ) ? 'Background slideshow collection mapping is currently unsupported.' : 'This saved slideshow image is inactive with the current background type. The active background image has its own field.' );
                }
                if ( [ 'background_video_fallback', 'url' ] === $path && 'video' !== ( $settings['background_background'] ?? '' ) ) { Nova_Bridge_Suite_Recipe_Engine::fail( 'This saved video fallback image is inactive with the current background type. The active background image has its own field.' ); }
                Nova_Bridge_Suite_Recipe_Engine::fail( 'This native control is an identity, style, dynamic binding, opaque setting or incompatible content format.' );
            }
            return true;
        } );
    }
    public function validate_region( array $native, array $region ) {
        return $this->safe( function () use ( $native, $region ) {
            $parts = Nova_Bridge_Suite_Recipe_Engine::parts( $region['target'] ); $last = end( $parts );
            $list = Nova_Bridge_Suite_Recipe_Engine::get( $native, $region['target'], $found );
            if ( ! $found || ! Nova_Bridge_Suite_Recipe_Engine::list_array( $list ) || ( 'elements' !== $last && 'document' !== $last && '' !== $region['target'] && ! ( count( $parts ) === 1 && ctype_digit( $last ) ) ) ) { Nova_Bridge_Suite_Recipe_Engine::fail( 'Elementor regions replace explicit native child arrays, not arbitrary style/repeater objects.' ); }
            $parent = 'elements' === $last ? Nova_Bridge_Suite_Recipe_Engine::get( $native, $this->pointer( array_slice( $parts, 0, -1 ) ), $has_parent ) : null;
            $prototypes = [ $region['prototype'] ?? [] ]; foreach ( $region['variants'] ?? [] as $prototype ) { $prototypes[] = $prototype; }
            foreach ( $prototypes as $prototype ) {
                if ( ! Nova_Bridge_Suite_Recipe_Engine::list_array( $prototype['native'] ?? null ) ) { Nova_Bridge_Suite_Recipe_Engine::fail( 'An Elementor region needs complete ordered native prototype children.' ); }
                $this->walk( $prototype['native'], static function () {} );
                if ( is_array( $parent ) && in_array( $parent['widgetType'] ?? '', [ 'nested-tabs', 'nested-accordion' ], true ) && ( count( $prototype['native'] ) !== 1 || 'container' !== ( $prototype['native'][0]['elType'] ?? '' ) ) ) { Nova_Bridge_Suite_Recipe_Engine::fail( 'Each nested navigation iteration must generate one complete native panel container.' ); }
            }
            return true;
        } );
    }
    public function validate_plan_scope( array $native, array $bindings, array $regions ) {
        return $this->safe( function () use ( $native, $bindings, $regions ) {
            $overlap = Nova_Mapping_Embedded_Article::overlap( $bindings ); if ( is_wp_error( $overlap ) ) { return $overlap; }
            foreach ( $regions as $region ) { $parts = Nova_Bridge_Suite_Recipe_Engine::parts( $region['target'] ); if ( 'elements' !== end( $parts ) ) { continue; } $parent_pointer = $this->pointer( array_slice( $parts, 0, -1 ) ); $parent = Nova_Bridge_Suite_Recipe_Engine::get( $native, $parent_pointer, $found ); if ( ! $found || ! in_array( $parent['widgetType'] ?? '', [ 'nested-tabs', 'nested-accordion' ], true ) ) { continue; }
                $list = 'nested-tabs' === $parent['widgetType'] ? 'tabs' : 'items';
                $prefix = $parent_pointer . '/settings/' . $list . '/'; foreach ( $bindings as $binding ) { if ( 0 !== strpos( $binding['target'], $prefix ) ) { continue; } $index = explode( '/', substr( $binding['target'], strlen( $prefix ) ) )[0]; if ( ctype_digit( $index ) && (int) $index >= $region['start'] && (int) $index < $region['start'] + $region['count'] ) { return $this->error( 'A fixed navigation-label binding overlaps a generated panel range. Use the section title or question for that region, or keep the fixed panel outside the replaced range.' ); } }
            } return true;
        } );
    }
    public function instantiate( array $prototype_native, string $seed, array $context = [] ) {
        return $this->safe( function () use ( $prototype_native, $seed, $context ) {
            $native = $this->rebase( $prototype_native, $seed, true, $identity ); $context['identity_map'] = $identity['nodes']; $context['anchor_map'] = array_merge( $context['anchor_map'] ?? [], $context['canonical_anchor_map'] ?? [], $identity['anchors'] );
            $scan = static function ( $value ) use ( &$scan, &$context, $seed ) { if ( is_array( $value ) ) { foreach ( $value as $child ) { $scan( $child ); } } elseif ( is_string( $value ) ) { foreach ( self::html_anchors( $value ) as $anchor ) { if ( ! isset( $context['anchor_map'][ $anchor ] ) ) { $context['anchor_map'][ $anchor ] = 'nova-content-' . substr( hash( 'sha256', $seed . '/content-anchor/' . $anchor ), 0, 12 ); } } } };
            $scan( $context['item'] ?? [] ); return [ 'native' => $native, 'context' => $context ];
        } );
    }
    /** Resolve canonical cross-section links once per view, including nested sections. */
    public function region_context( array $items, string $seed, array $region, array $context = [] ) {
        return $this->safe( function () use ( $items, $seed, $context ) {
            $map = $context['canonical_anchor_map'] ?? []; $owners = [];
            foreach ( $items as $index => $item ) { $found = []; $scan = static function ( $value ) use ( &$scan, &$found ) { if ( is_array( $value ) ) { foreach ( $value as $child ) { $scan( $child ); } } elseif ( is_string( $value ) ) { foreach ( self::html_anchors( $value ) as $anchor ) { $found[ $anchor ] = true; } } }; $scan( $item );
                foreach ( array_keys( $found ) as $anchor ) { if ( isset( $owners[ $anchor ] ) && $owners[ $anchor ] !== $index ) { Nova_Bridge_Suite_Recipe_Engine::fail( 'Canonical section HTML contains an ambiguous repeated anchor. Use a unique anchor for each source section.' ); } $owners[ $anchor ] = $index; if ( ! isset( $map[ $anchor ] ) ) { $map[ $anchor ] = 'nova-content-' . substr( hash( 'sha256', $seed . '/canonical-anchor/' . $anchor ), 0, 12 ); } }
            }
            return [ 'canonical_anchor_map' => $map ];
        } );
    }
    public function bind( array $native, array $binding, $value, array $context = [] ) {
        return $this->safe( function () use ( $native, $binding, $value, $context ) {
            $check = $this->validate_binding( $native, $binding ); if ( is_wp_error( $check ) ) { return $check; }
            $article = Nova_Bridge_Suite_Elementor_HTML_Article::owner( $binding['target'] );
            if ( $article ) {
                $node = Nova_Bridge_Suite_Recipe_Engine::get( $native, $article );
                $node['settings'][Nova_Mapping_Embedded_Article::pending_key()][basename( $binding['target'] )] = $value;
                Nova_Bridge_Suite_Recipe_Engine::put( $native, $article, $node );
                return $native;
            }
            if ( Nova_Mapping_Embedded_Article::owner( $binding['target'] ) ) { return Nova_Mapping_Embedded_Article::bind( $native, $binding, $value ); }
            list( $node, $path ) = $this->node_for_target( $native, $binding['target'] );
            $owner = substr( $binding['target'], 0, strpos( $binding['target'], '/settings/' ) );
            $default = self::inherited_text( $node );
            if ( $default && array_key_exists( $path[0], $default ) ) {
                $node['settings'] = ( $node['settings'] ?? [] ) + $default;
                Nova_Bridge_Suite_Recipe_Engine::put( $native, $owner, $node );
            }
            if ( 'e-paragraph' === ( $node['widgetType'] ?? '' ) && 'html' === $binding['format'] && Nova_Bridge_Suite_Elementor_Atomic::needs_body( $value ) ) {
                $html = $this->html_anchor_references( $value, $context['anchor_map'] ?? [] );
                Nova_Bridge_Suite_Recipe_Engine::put( $native, $owner, Nova_Bridge_Suite_Elementor_Atomic::body( $node, $html ) );
                return $native;
            }
            $media = Nova_Bridge_Suite_Elementor_Media_Controls::descriptor( $node, $path );
            if ( 'e-image' === ( $node['widgetType'] ?? '' ) && Nova_Bridge_Suite_Elementor_Atomic::IMAGE_PATH === $path ) {
                // A direct URL binding uses Elementor's external source. Imported media is placed after compilation.
                $source = Nova_Bridge_Suite_Recipe_Engine::get( $native, $binding['target'] );
                if ( '' !== $value ) {
                    Nova_Bridge_Suite_Recipe_Native_Media::entry( [], $value );
                    $source['value']['id'] = null;
                    $source['value']['url'] = [ '$$type' => 'url', 'value' => $value ];
                }
                Nova_Bridge_Suite_Recipe_Engine::put( $native, $binding['target'], '' === $value ? null : $source );
                return $native;
            }
            $resolved = $media ? ( $context['resolved_media'][$binding['target']] ?? null ) : null;
            if ( null !== $resolved && ( ! is_array( $resolved ) || ! is_int( $resolved['id'] ?? null ) || $resolved['id'] < 1 || ! is_string( $resolved['url'] ?? null ) || ! preg_match( '#^https?://#i', $resolved['url'] ) ) ) { return $this->error( 'Resolved native media requires a retained local image attachment and URL.' ); }
            if ( $value === Nova_Bridge_Suite_Recipe_Engine::get( $native, $binding['target'] ) && empty( $context['anchor_map'] ) && null === $resolved ) { return $native; }
            if ( 'html' === $binding['format'] && ( in_array( $node['widgetType'] ?? '', [ 'heading', 'e-heading' ], true ) || [ 'text' ] === $path || in_array( end( $path ), [ 'tab_title', 'item_title' ], true ) ) && preg_match( '/<(?:h[1-6]|p|div|section|article|main|ul|ol|li|table|details|blockquote|figure)\b/i', $value ) ) { return $this->error( 'Native heading/button/navigation titles accept inline HTML; put complete paragraphs in a rich-text body slot.' ); }
            $map_address = 'google_maps' === ( $node['widgetType'] ?? '' ) && [ 'address' ] === $path;
            if ( 'text' === $binding['format'] && [ 'image', 'alt' ] !== $path && ! $map_address ) { $value = htmlspecialchars( $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ); }
            if ( 'html' === $binding['format'] ) { $value = $this->html_anchor_references( $value, $context['anchor_map'] ?? [] ); }
            if ( 'url' === $binding['format'] && 0 === strpos( $value, '#' ) && isset( $context['anchor_map'][ substr( $value, 1 ) ] ) ) { $value = '#' . $context['anchor_map'][ substr( $value, 1 ) ]; }
            $original = Nova_Bridge_Suite_Recipe_Engine::get( $native, $binding['target'] );
            if ( null !== $resolved ) { $value = $resolved['url']; }
            Nova_Bridge_Suite_Recipe_Engine::put( $native, $binding['target'], $value );
            $parts = Nova_Bridge_Suite_Recipe_Engine::parts( $binding['target'] ); $settings_at = array_search( 'settings', $parts, true );
            $settings_target = $this->pointer( array_slice( $parts, 0, $settings_at + 1 ) );
            if ( $media && ( $value !== $original || null !== $resolved ) ) {
                $media_path = $media['id_path']; array_pop( $media_path ); $media_target = $settings_target . $this->pointer( $media_path );
                $media_value = Nova_Bridge_Suite_Recipe_Engine::get( $native, $media_target ); $media_value['id'] = null !== $resolved ? $resolved['id'] : 0;
                Nova_Bridge_Suite_Recipe_Engine::put( $native, $media_target, $media_value );
            }
            if ( 'image' === ( $node['widgetType'] ?? '' ) && $value !== $original ) {
                if ( [ 'link', 'url' ] === $path ) { Nova_Bridge_Suite_Recipe_Engine::put( $native, $settings_target . '/link_to', 'custom' ); }
                elseif ( [ 'caption' ] === $path ) { Nova_Bridge_Suite_Recipe_Engine::put( $native, $settings_target . '/caption_source', 'custom' ); }
            }
            return $native;
        } );
    }
    public function replace_region( array $native, array $region, array $children, array $context = [] ) {
        return $this->safe( function () use ( $native, $region, $children, $context ) {
            $parts = Nova_Bridge_Suite_Recipe_Engine::parts( $region['target'] ); $parent_pointer = $this->pointer( array_slice( $parts, 0, -1 ) );
            $parent = 'elements' === end( $parts ) ? Nova_Bridge_Suite_Recipe_Engine::get( $native, $parent_pointer, $found ) : null;
            if ( is_array( $parent ) && in_array( $parent['widgetType'] ?? '', [ 'nested-tabs', 'nested-accordion' ], true ) ) {
                $accordion = 'nested-accordion' === $parent['widgetType']; $list = $accordion ? 'items' : 'tabs'; $title_key = $accordion ? 'item_title' : 'tab_title';
                $tabs = $accordion ? $this->accordion_items( $parent ) : ( $parent['settings'][$list] ?? [] ); if ( ! Nova_Bridge_Suite_Recipe_Engine::list_array( $tabs ) || count( $tabs ) !== count( $parent['elements'] ?? [] ) || count( $children ) !== count( $context['items'] ?? [] ) ) { Nova_Bridge_Suite_Recipe_Engine::fail( 'Nested navigation label/panel structure or generated panel cardinality is inconsistent.' ); }
                $tab_prototype = $tabs[ $region['prototype_start'] ?? $region['start'] ] ?? [ $title_key => '' ]; $new_tabs = [];
                foreach ( $children as $index => $child ) {
                    $item = $context['items'][ $index ]; $title = is_array( $item ) ? ( $item['title'] ?? $item['title_html'] ?? $item['question'] ?? '' ) : '';
                    if ( $accordion && 'repeat' === $region['kind'] ) { $title = $item['question'] ?? null; if ( ! is_string( $title ) || Nova_Bridge_Suite_Recipe_Engine::blank( $title ) ) { Nova_Bridge_Suite_Recipe_Engine::fail( 'Each repeated FAQ needs a question.' ); } }
                    if ( '' === $title ) { $title = $this->first_title( $child ); } if ( ! is_string( $title ) ) { Nova_Bridge_Suite_Recipe_Engine::fail( 'Generated tab navigation titles must be text.' ); }
                    $tab = $tab_prototype; $tab[$title_key] = trim( html_entity_decode( strip_tags( $title ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ); $tab['_id'] = substr( hash( 'sha256', ( $context['seed'] ?? '' ) . '/tab/' . $index ), 0, 7 ); if ( ! empty( $tab['element_id'] ) ) { $tab['element_id'] = 'nova-tab-' . $tab['_id']; } if ( $accordion && ! empty( $tab['element_css_id'] ) ) { $tab['element_css_id'] = 'nova-accordion-' . $tab['_id']; } $new_tabs[] = $tab;
                }
                array_splice( $tabs, $region['start'], $region['count'], $new_tabs ); $parent['settings'][$list] = $tabs; Nova_Bridge_Suite_Recipe_Engine::put( $native, $parent_pointer, $parent );
            }
            Nova_Bridge_Suite_Recipe_Engine::splice( $native, $region['target'], $region['start'], $region['count'], $children ); return $native;
        } );
    }
    public function region_content_schema( array $native, array $region, array $schema ) {
        $parts = Nova_Bridge_Suite_Recipe_Engine::parts( $region['target'] );
        if ( 'repeat' !== $region['kind'] || 'elements' !== end( $parts ) ) { return $schema; }
        $parent = Nova_Bridge_Suite_Recipe_Engine::get( $native, $this->pointer( array_slice( $parts, 0, -1 ) ) );
        if ( ! is_array( $parent ) || 'nested-accordion' !== ( $parent['widgetType'] ?? '' ) ) { return $schema; }
        return Nova_Bridge_Suite_Recipe_Engine::merge_content_schemas( $schema, [
            'type' => 'object', 'properties' => [ 'question' => [ 'type' => 'string', 'minLength' => 1, 'description' => 'FAQ question shown above its answer.', 'x-native-formats' => [ 'text' ] ] ], 'required' => [ 'question' ],
        ] );
    }
    private function accordion_items( array $node ): array {
        $items = $node['settings']['items'] ?? null;
        if ( ! array_key_exists( 'items', $node['settings'] ) && class_exists( '\\Elementor\\Plugin' ) ) {
            $widget = \Elementor\Plugin::instance()->widgets_manager->get_widget_types( 'nested-accordion' );
            $controls = is_object( $widget ) && is_callable( [ $widget, 'get_controls' ] ) ? $widget->get_controls() : [];
            $items = $controls['items']['default'] ?? null;
        }
        if ( ! Nova_Bridge_Suite_Recipe_Engine::list_array( $items ) || count( $items ) !== count( $node['elements'] ?? [] ) ) { Nova_Bridge_Suite_Recipe_Engine::fail( 'Nested accordion questions and panels must stay paired when changing its items. The complete saved items or matching Elementor defaults are required.' ); }
        return $items;
    }
    public function remove_node( array $native, string $parent_pointer, int $index ) {
        return $this->safe( function () use ( $native, $parent_pointer, $index ) {
            $parts = Nova_Bridge_Suite_Recipe_Engine::parts( $parent_pointer );
            if ( 'elements' === end( $parts ) ) {
                $owner_pointer = $this->pointer( array_slice( $parts, 0, -1 ) );
                $owner = Nova_Bridge_Suite_Recipe_Engine::get( $native, $owner_pointer );
                if ( is_array( $owner ) && 'nested-accordion' === ( $owner['widgetType'] ?? '' ) ) {
                    $items = $this->accordion_items( $owner );
                    $owner['settings']['items'] = $items;
                    Nova_Bridge_Suite_Recipe_Engine::put( $native, $owner_pointer, $owner );
                    array_splice( $items, $index, 1 );
                    Nova_Bridge_Suite_Recipe_Engine::put( $native, $owner_pointer . '/settings/items', $items );
                }
            }
            Nova_Bridge_Suite_Recipe_Engine::splice( $native, $parent_pointer, $index, 1, [] );
            return $native;
        } );
    }
    private function first_title( array $node ): string { if ( 'heading' === ( $node['widgetType'] ?? '' ) ) { return (string) ( $node['settings']['title'] ?? '' ); } foreach ( $node['elements'] ?? [] as $child ) { $title = $this->first_title( $child ); if ( '' !== $title ) { return $title; } } return ''; }
    private static function html_anchors( string $value ): array { preg_match_all( '/<[a-zA-Z][^>]*>/s', $value, $tags ); $out = []; foreach ( $tags[0] as $tag ) { preg_match_all( '/(?<![a-zA-Z0-9_:\-])id\s*=\s*(?:([\x22\x27])(.*?)\1|([^\s<>\x22\x27=]+))/is', $tag, $matches, PREG_SET_ORDER ); foreach ( $matches as $match ) { $anchor = $match[3] ?? $match[2]; if ( '' !== $anchor ) { $out[] = html_entity_decode( $anchor, ENT_QUOTES | ENT_HTML5, 'UTF-8' ); } } } return $out; }
    private function html_anchor_references( string $value, array $anchors ): string {
        if ( ! $anchors ) { return $value; }
        return preg_replace_callback( '/<[a-zA-Z][^>]*>/s', static function ( $tag ) use ( $anchors ) { return preg_replace_callback( '/(?<![a-zA-Z0-9_:\-])(id|href)\s*=\s*(?:([\x22\x27])(.*?)\2|([^\s<>\x22\x27=]+))/is', static function ( $match ) use ( $anchors ) { $value = html_entity_decode( $match[4] ?? $match[3], ENT_QUOTES | ENT_HTML5, 'UTF-8' ); $href = 'href' === strtolower( $match[1] ); $key = $href ? ( 0 === strpos( $value, '#' ) ? substr( $value, 1 ) : '' ) : $value; $quote = $match[2] ?: '"'; return isset( $anchors[ $key ] ) ? $match[1] . '=' . $quote . ( $href ? '#' : '' ) . htmlspecialchars( $anchors[ $key ], ENT_QUOTES, 'UTF-8' ) . $quote : $match[0]; }, $tag[0] ); }, $value );
    }
    private function native_selectors( string $value, array $identities ): string { return preg_replace_callback( '/(?<=elementor-element-)[a-zA-Z0-9_-]+/', static function ( $match ) use ( $identities ) { return $identities[ $match[0] ] ?? $match[0]; }, $value ); }
    private function anchor_selectors( string $css, array $anchors ): string { return preg_replace_callback( '/(^|[{}])([^{}]*)(?=\{)/s', static function ( $match ) use ( $anchors ) { $selector = $match[2]; foreach ( $anchors as $old => $new ) { $selector = preg_replace( '/#' . preg_quote( $old, '/' ) . '(?![\pL\pN_-])/u', '#' . $new, $selector ); } return $match[1] . $selector; }, $css ); }
    private function anchors_and_links( array $nodes ): array {
        $anchors = []; $links = [];
        $this->walk( $nodes, function ( $node ) use ( &$anchors, &$links ) { if ( ! empty( $node['settings']['_element_id'] ) ) { $anchors[ $node['settings']['_element_id'] ] = true; }
            $scan = static function ( $value, string $key = '' ) use ( &$scan, &$anchors, &$links ) { if ( is_array( $value ) ) { foreach ( $value as $name => $child ) { $scan( $child, (string) $name ); } } elseif ( is_string( $value ) ) { if ( 'url' === $key && 0 === strpos( $value, '#' ) ) { $links[] = substr( $value, 1 ); } if ( in_array( $key, [ 'title', 'editor', 'html', 'tab_title', 'tab_content' ], true ) ) { foreach ( self::html_anchors( $value ) as $anchor ) { $anchors[ $anchor ] = true; } preg_match_all( '/(?<![a-zA-Z0-9_:\-])href\s*=\s*([\x22\x27])#([^\x22\x27]+)\1/i', $value, $matches ); foreach ( $matches[2] as $anchor ) { $links[] = html_entity_decode( $anchor, ENT_QUOTES | ENT_HTML5, 'UTF-8' ); } } } }; $scan( $node['settings'] );
        } ); return [ 'anchors' => $anchors, 'links' => $links ];
    }
    private function rebase( array $nodes, string $seed, bool $anchors, &$identity = null, bool $preserve_shared_settings = false ): array {
        $ids = []; $anchor_map = []; $allocated = [];
        $allocate = static function ( string $identity ) use ( $seed, &$allocated ) { $salt = 0; do { $id = substr( hash( 'sha256', $seed . '/' . $identity . '/' . $salt++ ), 0, 7 ); } while ( isset( $allocated[ $id ] ) ); $allocated[ $id ] = true; return $id; };
        $this->walk( $nodes, function ( $node, $path ) use ( &$ids, &$anchor_map, $allocate, $anchors ) { if ( isset( $ids[ $node['id'] ] ) ) { Nova_Bridge_Suite_Recipe_Engine::fail( 'A prototype contains duplicate node identities.' ); } $ids[ $node['id'] ] = $allocate( 'node/' . $this->pointer( $path ) . '/' . $node['id'] ); if ( $anchors && ! empty( $node['settings']['_element_id'] ) ) { $old = $node['settings']['_element_id']; if ( isset( $anchor_map[ $old ] ) ) { Nova_Bridge_Suite_Recipe_Engine::fail( 'A prototype has ambiguous duplicate anchor targets.' ); } $anchor_map[ $old ] = 'nova-' . $allocate( 'anchor/' . $old ); } } );
        if ( $anchors ) { $scan = static function ( $value, string $key = '' ) use ( &$scan, &$anchor_map, $allocate ) { if ( is_array( $value ) ) { foreach ( $value as $name => $child ) { $scan( $child, (string) $name ); } } elseif ( is_string( $value ) && in_array( $key, [ 'title', 'editor', 'html', 'tab_title', 'tab_content' ], true ) ) { foreach ( self::html_anchors( $value ) as $anchor ) { if ( ! isset( $anchor_map[ $anchor ] ) ) { $anchor_map[ $anchor ] = 'nova-' . $allocate( 'inline-anchor/' . $anchor ); } } } }; $scan( $nodes ); }
        $rewrite = function ( $value, string $key = '', bool $list_item = false ) use ( &$rewrite, $ids, $anchor_map, $allocate, $preserve_shared_settings ) {
            if ( is_array( $value ) ) {
                if ( isset( $value['elType'], $value['id'] ) && isset( $ids[ $value['id'] ] ) ) { $value['id'] = $ids[ $value['id'] ]; }
                if ( $list_item && isset( $value['_id'] ) && is_string( $value['_id'] ) ) { $value['_id'] = $allocate( 'repeater/' . $value['_id'] . '/' . $key ); }
                $shared = $preserve_shared_settings && 'global' === ( $value['widgetType'] ?? '' ) && ! empty( $value['templateID'] ) && 'widget' === ( $value['elType'] ?? '' );
                $list = Nova_Bridge_Suite_Recipe_Engine::list_array( $value );
                foreach ( $value as $name => $child ) {
                    // Pro restores settings of a linked widget from its library on native save.
                    if ( $shared && 'settings' === $name ) { continue; }
                    $value[$name] = $rewrite( $child, (string) $name, $list );
                }
                return $value;
            }
            if ( ! is_string( $value ) ) { return $value; }
            if ( '_element_id' === $key && isset( $anchor_map[ $value ] ) ) { return $anchor_map[ $value ]; }
            if ( 'url' === $key && 0 === strpos( $value, '#' ) && isset( $anchor_map[ substr( $value, 1 ) ] ) ) { return '#' . $anchor_map[ substr( $value, 1 ) ]; }
            if ( in_array( $key, [ 'title', 'html', 'editor', 'tab_title', 'tab_content' ], true ) ) { $value = $this->html_anchor_references( $value, $anchor_map ); }
            if ( in_array( $key, [ 'custom_css', 'html', 'editor' ], true ) ) {
                $value = $this->native_selectors( $value, $ids );
                if ( 'custom_css' === $key ) { $value = $this->anchor_selectors( $value, $anchor_map ); }
            }
            return $value;
        };
        $identity = [ 'nodes' => $ids, 'anchors' => $anchor_map ]; return $rewrite( $nodes );
    }
    /** Match Element_Base/Widget_Base get_raw_data() before freezing the native payload. */
    private function provider_flags( array $nodes ): array { foreach ( $nodes as &$node ) { if ( 'widget' === $node['elType'] ) { unset( $node['isInner'] ); } elseif ( ! array_key_exists( 'isInner', $node ) ) { $node['isInner'] = false; } $node['elements'] = $this->provider_flags( $node['elements'] ?? [] ); } unset( $node ); return $nodes; }
    public function finalize( array $blueprint, string $seed, array $context = [] ) {
        return $this->safe( function () use ( $blueprint, $seed, $context ) {
            $check = $this->validate_blueprint( $blueprint ); if ( is_wp_error( $check ) ) { return $check; }
            $this->walk( $blueprint['document'], function ( $node, $parts ) use ( &$blueprint ) {
                if ( ! in_array( $node['widgetType'] ?? '', [ 'text-editor', 'html' ], true ) || ! isset( $node['settings'][Nova_Mapping_Embedded_Article::pending_key()] ) ) { return; }
                $settings = $node['settings'];
                if ( 'html' === $node['widgetType'] ) { $settings['html'] = Nova_Mapping_Gutenberg_HTML::render_editorial_fields( $settings['html'], $settings[Nova_Mapping_Embedded_Article::pending_key()] ); }
                else { $settings['editor'] = Nova_Mapping_Embedded_Article::render( $settings['editor'], $settings[Nova_Mapping_Embedded_Article::pending_key()] ); }
                unset( $settings[Nova_Mapping_Embedded_Article::pending_key()] );
                Nova_Bridge_Suite_Recipe_Engine::put( $blueprint, '/document' . $this->pointer( $parts ) . '/settings', $settings );
            } );
            if ( isset( $context['recipe']['blueprint']['document'] ) ) { $old = $this->anchors_and_links( $context['recipe']['blueprint']['document'] ); $current = $this->anchors_and_links( $blueprint['document'] ); foreach ( $current['links'] as $anchor ) { if ( isset( $old['anchors'][ $anchor ] ) && ! isset( $current['anchors'][ $anchor ] ) ) { return $this->error( 'A fixed native link still targets the removed example anchor #' . $anchor . '. Bind that navigation link to canonical content or remove the stale sample link before creating a draft.' ); } } }
            // A kept-shared component deleted since the mapping was saved is left out; the page is still written.
            $removed = []; $blueprint['document'] = Nova_Bridge_Suite_Elementor_Reusable::without_missing( $blueprint['document'], $removed );
            $blueprint['document'] = $this->provider_flags( $this->rebase( Nova_Bridge_Suite_Elementor_Reusable::native_nodes( $blueprint['document'] ), $seed . '/document', false, $identity, true ) );
            if ( isset( $blueprint['meta']['custom_css'] ) && is_string( $blueprint['meta']['custom_css'] ) ) { $blueprint['meta']['custom_css'] = $this->native_selectors( $blueprint['meta']['custom_css'], $identity['nodes'] ); }
            if ( isset( $blueprint['document_settings']['custom_css'] ) && is_string( $blueprint['document_settings']['custom_css'] ) ) { $blueprint['document_settings']['custom_css'] = $this->native_selectors( $blueprint['document_settings']['custom_css'], $identity['nodes'] ); }
            if ( isset( $blueprint['document_settings']['__retained__']['custom_css'] ) && is_string( $blueprint['document_settings']['__retained__']['custom_css'] ) ) { $blueprint['document_settings']['__retained__']['custom_css'] = $this->native_selectors( $blueprint['document_settings']['__retained__']['custom_css'], $identity['nodes'] ); }
            $check = $this->validate_blueprint( $blueprint ); if ( is_wp_error( $check ) ) { return $check; }
            $payload = [ 'elementor_data' => $blueprint['document'] ]; if ( array_key_exists( 'meta', $blueprint ) ) { $payload['elementor_page_settings'] = $blueprint['meta']; } if ( isset( $blueprint['template'] ) ) { $payload['template'] = $blueprint['template']; }
            if ( array_key_exists( 'theme_presentation', $blueprint ) ) { $payload['theme_presentation'] = $blueprint['theme_presentation']; }
            if ( array_key_exists( 'document_settings', $blueprint ) ) { $payload['elementor_document_settings'] = $blueprint['document_settings']; }
            $count = 0; $this->walk( $blueprint['document'], static function () use ( &$count ) { ++$count; } );
            $result = [ 'native_document' => $blueprint, 'writer_payload' => $payload, 'preview_html' => $this->preview( $blueprint['document'] ), 'warnings' => array_merge( [ 'Structure preview preserves content grouping; native global styles, responsive widgets and dynamic site bindings are verified in the native draft.' ], array_map( static function ( $name ) { return $name . ' no longer exists and was left out.'; }, array_values( array_unique( $removed ) ) ) ), 'summary' => [ 'nodes' => $count ], 'adapter_version' => self::VERSION ];
            if ( array_key_exists( 'owned_paths', $context ) ) { $result['identity_map'] = $identity['nodes']; }
            return $result;
        } );
    }
    private function preview( array $nodes ): string {
        $html = '';
        foreach ( $nodes as $node ) {
            $part = '';
            $settings = $node['settings'] ?? []; $widget = $node['widgetType'] ?? ''; $anchor = isset( $settings['_element_id'] ) ? ' id="' . htmlspecialchars( $settings['_element_id'], ENT_QUOTES, 'UTF-8' ) . '"' : '';
            $atomic = Nova_Bridge_Suite_Elementor_Atomic::control( $node );
            if ( 'paragraph' === ( $atomic['kind'] ?? null ) ) { $part .= '<p>' . wp_kses_post( $atomic['value'] ) . '</p>'; }
            elseif ( 'heading' === ( $atomic['kind'] ?? null ) ) {
                $tag = $settings['tag']['value'] ?? 'h2';
                if ( ! in_array( $tag, [ 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'span', 'div' ], true ) ) { $tag = 'h2'; }
                $part .= '<' . $tag . '>' . wp_kses_post( $atomic['value'] ) . '</' . $tag . '>';
            }
            elseif ( 'html' === $widget && Nova_Bridge_Suite_Elementor_HTML_Article::fields( $node, '' ) ) {
                $part .= wp_kses_post( preg_replace( '~<(script|style)\b[^>]*>.*?</\1>~is', '', $settings['html'] ) );
            }
            elseif ( 'image_url' === ( $atomic['kind'] ?? null ) ) { $part .= '<img src="' . esc_url( $atomic['value'] ) . '" alt="">'; }
            elseif ( 'heading' === $widget ) { $tag = in_array( $settings['header_size'] ?? 'h2', [ 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p' ], true ) ? ( $settings['header_size'] ?? 'h2' ) : 'h2'; $part .= '<' . $tag . $anchor . '>' . wp_kses_post( $settings['title'] ?? '' ) . '</' . $tag . '>'; }
            elseif ( 'text-editor' === $widget ) { $part .= '<div' . $anchor . '>' . wp_kses_post( $settings['editor'] ?? '' ) . '</div>'; }
            elseif ( 'button' === $widget ) { $part .= '<span class="nova-recipe-button">' . wp_kses_post( $settings['text'] ?? '' ) . '</span>'; }
            elseif ( 'image' === $widget ) { if ( isset( $settings['__dynamic__']['image'] ) ) { $part .= '<span class="nova-recipe-native-placeholder">Dynamic native image</span>'; } elseif ( ! empty( $settings['image']['url'] ) ) { $part .= '<img src="' . htmlspecialchars( $settings['image']['url'], ENT_QUOTES, 'UTF-8' ) . '" alt="' . htmlspecialchars( $settings['image']['alt'] ?? '', ENT_QUOTES, 'UTF-8' ) . '">'; } }
            elseif ( in_array( $widget, [ 'accordion', 'toggle' ], true ) ) { foreach ( $settings['tabs'] ?? [] as $tab ) { $part .= '<details><summary>' . wp_kses_post( $tab['tab_title'] ?? '' ) . '</summary>' . wp_kses_post( $tab['tab_content'] ?? '' ) . '</details>'; } }
            elseif ( 'table-of-contents' === $widget ) { $part .= '<aside class="nova-recipe-native-placeholder">Native table of contents</aside>'; }
            elseif ( 'nested-tabs' === $widget ) { foreach ( $node['elements'] ?? [] as $index => $panel ) { $part .= '<section class="nova-recipe-tab"><h4>' . htmlspecialchars( $settings['tabs'][ $index ]['tab_title'] ?? '', ENT_QUOTES, 'UTF-8' ) . '</h4>' . $this->preview( [ $panel ] ) . '</section>'; } }
            elseif ( 'nested-accordion' === $widget ) { foreach ( $node['elements'] ?? [] as $index => $panel ) { $part .= '<details><summary>' . wp_kses_post( $settings['items'][$index]['item_title'] ?? '' ) . '</summary>' . $this->preview( [ $panel ] ) . '</details>'; } }
            elseif ( 'icon-list' === $widget ) { $part .= '<ul>'; foreach ( $settings['icon_list'] ?? [] as $item ) { $part .= '<li>' . wp_kses_post( $item['text'] ?? '' ) . '</li>'; } $part .= '</ul>'; }
            elseif ( 'google_maps' === $widget ) { $part .= '<div' . $anchor . ' class="nova-recipe-native-placeholder" data-native-role="map"><strong>Google Maps location</strong><p>' . htmlspecialchars( (string) ( $settings['address'] ?? '' ), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ) . '</p></div>'; }
            elseif ( 'widget' === $node['elType'] ) { $part .= '<span class="nova-recipe-native-placeholder">Protected native ' . htmlspecialchars( $widget, ENT_QUOTES, 'UTF-8' ) . ' widget</span>'; }
            if ( ! in_array( $widget, [ 'nested-tabs', 'nested-accordion' ], true ) ) { $children = $this->preview( $node['elements'] ?? [] ); if ( 'widget' !== $node['elType'] ) { $part .= '<div' . $anchor . ' data-native-role="' . htmlspecialchars( $settings['_title'] ?? 'container', ENT_QUOTES, 'UTF-8' ) . '">' . $children . '</div>'; } else { $part .= $children; } }
            $classes = []; foreach ( [ 'desktop', 'tablet', 'mobile' ] as $device ) { if ( ! empty( $settings[ 'hide_' . $device ] ) ) { $classes[] = 'elementor-hidden-' . $device; } } $html .= $classes ? '<div class="' . implode( ' ', $classes ) . '">' . $part . '</div>' : $part;
        }
        return $html;
    }

    public function capabilities( string $post_type = 'page' ): array {
        $provider = defined( 'ELEMENTOR_VERSION' ) && class_exists( '\NOVA_Mapping_Elementor\Elementor_Service' ) && class_exists( '\Elementor\Plugin' );
        $type = function_exists( 'get_post_type_object' ) ? get_post_type_object( $post_type ) : null;
        $create = $provider && $type && current_user_can( $type->cap->create_posts ?? $type->cap->edit_posts ) && current_user_can( $type->cap->edit_posts );
        return [ 'id' => 'elementor', 'builder' => 'elementor', 'provider' => 'elementor', 'version' => defined( 'ELEMENTOR_VERSION' ) ? (string) ELEMENTOR_VERSION : '', 'available' => $provider, 'source_free' => true, 'modes' => [ 'static', 'mixed', 'rules' ], 'capture' => $provider, 'starter' => $provider, 'draft' => $create, 'create' => $create, 'preview' => true, 'native_prototypes' => true, 'responsive_projection' => true, 'reason' => $provider ? '' : 'Enable Elementor before creating a native test draft.', 'warnings' => [] ];
    }
    public function capture( int $id, bool $include_document_settings = true, array $expected_settings = [] ) {
        return $this->safe( function () use ( $id, $include_document_settings, $expected_settings ) {
            if ( ! current_user_can( 'edit_post', $id ) || ! class_exists( '\NOVA_Mapping_Elementor\Elementor_Service' ) ) { return $this->error( 'An editable native Elementor example and the Elementor runtime are required.' ); }
            $post = get_post( $id ); if ( ! $post || 'builder' !== get_post_meta( $id, '_elementor_edit_mode', true ) ) { return $this->error( 'The example does not have an unambiguous active Elementor document.' ); }
            $service = new \NOVA_Mapping_Elementor\Elementor_Service(); $payload = $service->get_page_payload( $id, [ 'include_document' => true, 'include_fields' => false, 'include_element_map' => false ] ); if ( is_wp_error( $payload ) ) { return $payload; }
            $raw = get_post_meta( $id, '_elementor_data', true ); $stored = is_array( $raw ) ? $raw : json_decode( (string) $raw, true );
            // Verify the complete stored envelope even when the provider read a legacy encoding.
            if ( ! is_array( $stored ) && in_array( $payload['document_source'] ?? '', [ 'meta:json-unslashed', 'meta:serialized' ], true ) ) {
                $stored = $service->get_document_data_from_meta( $id );
            }
            if ( ! is_array( $stored ) || Nova_Bridge_Suite_Recipe_Engine::digest( $stored ) !== Nova_Bridge_Suite_Recipe_Engine::digest( $payload['document'] ?? null ) ) { return $this->error( 'The provider reader did not return the complete stored native tree.' ); }
            $blueprint = [ 'document' => $stored ]; if ( metadata_exists( 'post', $id, '_elementor_page_settings' ) ) { $blueprint['meta'] = get_post_meta( $id, '_elementor_page_settings', true ); } $blueprint['template'] = (string) get_page_template_slug( $id );
            $theme = Nova_Bridge_Suite_Theme_Presentation::capture( $id ); if ( is_wp_error( $theme ) ) { return $theme; } if ( null !== $theme ) { $blueprint['theme_presentation'] = $theme; }
            if ( $include_document_settings ) { $settings = \NOVA_Mapping_Elementor\Document_Presentation::capture( $id, $expected_settings ); if ( is_wp_error( $settings ) ) { return $settings; } $blueprint['document_settings'] = $settings; }
            return $this->describe( $blueprint );
        } );
    }
    /** Copies receive new builder identities, while authored HTML anchors keep incoming navigation intact. */
    public function independent_elements( array $nodes, string $seed ): array { return $this->rebase( $nodes, $seed, false ); }
    public function expand_block( array $blueprint, string $target ) {
        return $this->safe( function () use ( $blueprint, $target ) { return $this->describe( Nova_Bridge_Suite_Elementor_Reusable::expand( $blueprint, $target, $this ) ); } );
    }
    public function describe( array $blueprint ) {
        return $this->safe( function () use ( $blueprint ) {
            $check = $this->validate_blueprint( $blueprint ); if ( is_wp_error( $check ) ) { return $check; }
            $fields = []; $containers = []; $ordinals = [];
            $candidate = static function ( string $target, string $label, array $children ): array { $items = []; foreach ( $children as $index => $child ) { $name = $child['settings']['_title'] ?? ''; $name = is_string( $name ) && '' !== trim( $name ) && strlen( $name ) <= 200 ? $name : ucfirst( str_replace( '-', ' ', $child['widgetType'] ?? $child['elType'] ) ); $items[] = [ 'index' => $index, 'label' => 'Item ' . ( $index + 1 ) . ' · ' . $name, 'kind' => $child['widgetType'] ?? $child['elType'] ]; } return [ 'target' => $target, 'label' => $label, 'start' => 0, 'count' => count( $children ), 'items' => $items, 'prototype' => $children ? [ $children[0] ] : [] ]; };
            if ( $blueprint['document'] ) { $containers[] = $candidate( '/document', 'Document sections', $blueprint['document'] ); }
            $this->walk( $blueprint['document'], function ( $node, $path ) use ( $blueprint, $candidate, &$fields, &$containers, &$ordinals ) {
                $base = $this->pointer( array_merge( [ 'document' ], $path ) ); $widget = $node['widgetType'] ?? $node['elType']; $ordinals[ $widget ] = ( $ordinals[ $widget ] ?? 0 ) + 1; $label = ucfirst( str_replace( '-', ' ', $widget ) ) . ' ' . $ordinals[ $widget ];
                if ( isset( $node['elements'] ) && $node['elements'] ) { $containers[] = $candidate( $base . '/elements', ( $node['settings']['_title'] ?? '' ) ?: $label, $node['elements'] ); }
                $node['settings'] += self::inherited_text( $node ) ?? [];
                $atomic = Nova_Bridge_Suite_Elementor_Atomic::control( $node );
                if ( $atomic ) {
                    $path = array_merge( [ 'settings' ], $atomic['path'] );
                    $target = $base . $this->pointer( $path );
                    $image = 'image_url' === $atomic['kind'];
                    $field = [
                        'target' => $target, 'label' => ( $image ? 'Atomic Image ' : ( 'heading' === $atomic['kind'] ? 'Atomic Heading ' : 'Atomic Paragraph ' ) ) . $ordinals[$widget],
                        'kind' => $atomic['kind'], 'format' => $atomic['format'], 'allowed_formats' => $image ? [ 'url' ] : [ 'html', 'text' ],
                        'value' => $atomic['value'], 'writable' => true, 'native_node_id' => $node['id'], 'node_target' => $base,
                        'element_type' => $widget, 'control_path' => $path,
                        'locator' => [ 'strategy' => 'elementor', 'native_node_id' => $node['id'] ],
                    ];
                    if ( $image ) { $field['native_media'] = [ 'kind' => 'elementor_atomic', 'id_target' => $target ]; }
                    $fields[] = $field;
                }
                if ( in_array( $widget, [ 'shortcode', 'html', 'code-highlight' ], true ) ) {
                    $scopes = [];
                    for ( $i = 1; $i < count( $path ); $i += 2 ) {
                        $target = '/document' . $this->pointer( array_slice( $path, 0, $i ) );
                        $parent = Nova_Bridge_Suite_Recipe_Engine::get( $blueprint, $target );
                        if ( in_array( $parent['elType'] ?? '', [ 'section', 'column', 'container', 'e-div-block', 'e-grid', 'e-flexbox' ], true ) ) {
                            $scopes[] = [ 'target' => $target, 'label' => $parent['settings']['_title'] ?? ucfirst( $parent['elType'] ) . ' · ' . $parent['id'] ];
                        }
                    }
                    $fields[] = [ 'target' => $base, 'node_target' => $base, 'label' => $label . ' · Whole widget', 'kind' => 'widget_structure', 'roles' => [],
                        'format' => 'text', 'writable' => true, 'element_type' => $widget, 'native_node_id' => $node['id'], 'control_path' => [], 'section_scopes' => $scopes ];
                }
                if ( 'html' === $widget ) { $fields = array_merge( $fields, Nova_Bridge_Suite_Elementor_HTML_Article::fields( $node, $base ) ); }
                $media_controls = Nova_Bridge_Suite_Elementor_Media_Controls::inventory( $node );
                $visit = function ( $value, array $parts ) use ( &$visit, $blueprint, $base, $label, $node, $widget, $media_controls, &$fields, &$ordinals ) {
                    // __dynamic__ and __globals__ are Elementor's internal maps of tags and global styles, not controls.
                    if ( is_array( $value ) ) { foreach ( $value as $key => $child ) { if ( [] === $parts && is_string( $key ) && 0 === strpos( $key, '__' ) ) { continue; } $visit( $child, array_merge( $parts, [ $key ] ) ); } return; }
                    $target = $base . $this->pointer( array_merge( [ 'settings' ], $parts ) ); $key = (string) end( $parts ); $map_address = 'google_maps' === $widget && [ 'address' ] === $parts;
                    if ( ( ! $map_address && ! in_array( $key, [ 'title', 'editor', 'text', 'url', 'alt', 'caption', 'tab_title', 'tab_content', 'item_title' ], true ) ) || ! is_string( $value ) ) { return; }
                    $heading_title = 'heading' === $widget && [ 'title' ] === $parts;
                    $format = 'url' === $key ? 'url' : ( ! $heading_title && in_array( $key, [ 'editor', 'tab_content', 'title', 'caption' ], true ) ? 'html' : 'text' ); $valid = $this->validate_binding( $blueprint, [ 'target' => $target, 'format' => $format ] );
                    $media = $media_controls[$this->pointer( $parts )] ?? null;
                    $safe_id = 1 === preg_match( '/^[a-zA-Z0-9_-]+$/D', $node['id'] );
                    $fields[] = [ 'target' => $target, 'label' => $map_address ? 'Google Maps ' . $ordinals[$widget] . ' · Location or address' : $label . ' · ' . ucwords( str_replace( '_', ' ', $key ) ), 'format' => $format, 'kind' => $map_address ? 'map_address' : $key, 'value' => $value, 'writable' => ! is_wp_error( $valid ), 'protected' => is_wp_error( $valid ), 'reason' => is_wp_error( $valid ) ? $valid->get_error_message() : '',
                        'native_node_id' => $node['id'], 'node_target' => $base, 'element_type' => $widget, 'control_path' => array_merge( [ 'settings' ], $parts ),
                        'locator' => [ 'strategy' => $safe_id ? 'elementor' : 'none', 'native_node_id' => $node['id'], 'anchor' => '', 'precision' => 'element', 'status' => $safe_id ? 'candidate' : 'unavailable', 'reason' => $safe_id ? '' : 'The native element identity cannot be used safely in the page preview.' ] ];
                    if ( $heading_title ) { $fields[count( $fields ) - 1]['allowed_formats'] = [ 'text', 'html' ]; }
                    if ( count( $parts ) === 3 && 'background_slideshow_gallery' === $parts[0] && 'url' === $key ) { $fields[count( $fields ) - 1]['label'] = $label . ' · Background slideshow image ' . ( (int) $parts[1] + 1 ); }
                    if ( [ 'background_video_fallback', 'url' ] === $parts ) { $fields[count( $fields ) - 1]['label'] = $label . ' · Video fallback image'; }
                    if ( count( $parts ) === 2 && 'alt' === $key && 0 === strpos( $parts[0], 'background_' ) ) { $fields[count( $fields ) - 1]['label'] = $label . ' · ' . ucwords( str_replace( '_', ' ', $parts[0] ) ) . ' alternative text'; }
                    if ( 'nested-accordion' === $widget && count( $parts ) === 3 && 'items' === $parts[0] && ctype_digit( (string) $parts[1] ) && 'item_title' === $parts[2] ) {
                        // The question is stored on the widget, but belongs to its corresponding answer panel.
                        $fields[count( $fields ) - 1]['node_target'] = $base . '/elements/' . $parts[1];
                        $fields[count( $fields ) - 1]['label'] = $label . ' · Question ' . ( (int) $parts[1] + 1 );
                        $fields[count( $fields ) - 1]['allowed_formats'] = [ 'text', 'html' ];
                    }
                    if ( $map_address ) { $fields[count( $fields ) - 1] += [ 'allowed_formats' => [ 'text' ], 'schema' => [ 'type' => 'string' ], 'constraints' => [ 'type' => 'string' ], 'required' => false ]; }
                    if ( $media ) {
                        $fields[count( $fields ) - 1]['label'] = $label . ' · ' . $media['label'];
                        $fields[count( $fields ) - 1]['kind'] = 'image_url';
                        $fields[count( $fields ) - 1]['required'] = false;
                        $fields[count( $fields ) - 1]['native_media'] = [ 'kind' => 'elementor', 'url_target' => $target, 'id_target' => $base . $this->pointer( array_merge( [ 'settings' ], $media['id_path'] ) ) ];
                    }
                }; $visit( $node['settings'], [] );
                if ( 'text-editor' === $widget && is_string( $node['settings']['editor'] ?? null )
                    && ! is_wp_error( $this->validate_binding( $blueprint, [ 'target' => $base . '/settings/editor', 'format' => 'html' ] ) ) ) {
                    $fields = array_merge( $fields, Nova_Mapping_Embedded_Article::fields( $node['settings']['editor'], $base . '/settings/editor', $node['id'] ) );
                }
                $this->describe_dynamic( $node, $base, $label, $fields );
            }, [], 0 );
            return [ 'blueprint' => $blueprint, 'fields' => $fields, 'containers' => $containers, 'reusable_blocks' => Nova_Bridge_Suite_Elementor_Reusable::inventory( $blueprint ), 'prototypes' => [], 'capabilities' => $this->capabilities(), 'warnings' => [ 'A captured native example does not declare repetition or semantic grouping. Select and review those regions explicitly.' ] ];
        } );
    }
    /** Dynamic tags that render this item's own WordPress fields, which can be mapped directly instead. */
    private const DYNAMIC_SOURCES = [ 'post-title' => [ '/native_post/title', 'title', 'Title' ], 'post-excerpt' => [ '/native_post/excerpt', 'excerpt', 'Excerpt' ], 'post-featured-image' => [ '/native_post/featured_image', 'featured image', 'Featured image' ] ];
    public static function dynamic_tag( $value ): string { return is_string( $value ) && preg_match( '/\[elementor-tag\b[^\]]*\sname="([a-zA-Z0-9_-]{1,80})"/', $value, $match ) ? $match[1] : ''; }
    private function describe_dynamic( array $node, string $base, string $label, array &$fields ): void {
        $dynamic = is_array( $node['settings']['__dynamic__'] ?? null ) ? $node['settings']['__dynamic__'] : [];
        foreach ( $dynamic as $control => $value ) {
            $tag = self::dynamic_tag( $value ); if ( ! is_string( $control ) || '' === $tag || ! preg_match( '/^[a-zA-Z0-9_-]{1,128}$/D', $control ) ) { continue; }
            $source = self::DYNAMIC_SOURCES[ $tag ] ?? null;
            $reason = $source ? 'Shows this page’s ' . $source[1] . ' through an Elementor dynamic tag. Map “' . $source[2] . '” under WordPress fields to change it.' : 'Filled by the Elementor dynamic tag “' . $tag . '”. Its source is managed outside this layout.';
            $annotate = static function ( array $field ) use ( $tag, $source, $reason ): array { $field['dynamic'] = [ 'tag' => $tag, 'source' => $source[0] ?? '' ]; $field['writable'] = false; $field['protected'] = true; $field['reason'] = $reason; return $field; };
            $matched = false;
            foreach ( $fields as $index => $field ) {
                if ( ( $field['node_target'] ?? '' ) === $base && ( $field['control_path'][1] ?? null ) === $control ) { $fields[ $index ] = $annotate( $field ); $matched = true; }
            }
            if ( $matched ) { continue; }
            $safe_id = 1 === preg_match( '/^[a-zA-Z0-9_-]+$/D', (string) $node['id'] ); $widget = $node['widgetType'] ?? $node['elType'];
            $fields[] = $annotate( [ 'target' => $base . $this->pointer( [ 'settings', $control ] ), 'label' => $label . ' · ' . ucwords( str_replace( '_', ' ', $control ) ), 'format' => 'text', 'kind' => $control, 'value' => '',
                'native_node_id' => $node['id'], 'node_target' => $base, 'element_type' => $widget, 'control_path' => [ 'settings', $control ],
                'locator' => [ 'strategy' => $safe_id ? 'elementor' : 'none', 'native_node_id' => $node['id'], 'anchor' => '', 'precision' => 'element', 'status' => $safe_id ? 'candidate' : 'unavailable', 'reason' => '' ] ] );
        }
    }
    public function starter( string $mode = 'mixed' ): array {
        $widget = static function ( $id, $type, $settings ) { return [ 'id' => $id, 'elType' => 'widget', 'widgetType' => $type, 'settings' => $settings, 'elements' => [] ]; };
        $container = static function ( $id, $children, $title ) { return [ 'id' => $id, 'elType' => 'container', 'settings' => [ '_title' => $title, 'flex_direction' => 'column', 'flex_gap' => [ 'unit' => 'px', 'column' => 20, 'row' => 20, 'isLinked' => true ] ], 'elements' => $children ]; };
        $section = $container( 'c000003', [ $widget( 'a000004', 'heading', [ 'title' => '', 'header_size' => 'h2' ] ), $widget( 'a000005', 'text-editor', [ 'editor' => '' ] ) ], 'Article section' );
        $faq = $container( 'c000006', [ $widget( 'a000007', 'heading', [ 'title' => 'Questions', 'header_size' => 'h2' ] ), $container( 'c000008', [ $widget( 'a000009', 'heading', [ 'title' => '', 'header_size' => 'h3' ] ), $widget( 'a000010', 'text-editor', [ 'editor' => '' ] ) ], 'Question and answer' ) ], 'FAQ region' );
        $blueprint = [ 'document' => [ $container( 'c000000', [ $widget( 'a000001', 'heading', [ 'title' => '', 'header_size' => 'h1' ] ), $widget( 'a000002', 'text-editor', [ 'editor' => '' ] ), $section, $faq ], 'Article' ) ] ];
        $bindings = [ [ 'target' => '/document/0/elements/0/settings/title', 'source' => '/title_html', 'format' => 'html', 'required' => true, 'label' => 'Article title' ], [ 'target' => '/document/0/elements/1/settings/editor', 'source' => '/intro_html', 'format' => 'html', 'required' => false, 'label' => 'Introduction' ] ];
        $section_binding = [ [ 'target' => '/0/elements/0/settings/title', 'source' => '/title_html', 'format' => 'html', 'required' => true, 'label' => 'Section heading' ], [ 'target' => '/0/elements/1/settings/editor', 'source' => '/body_with_children_html', 'format' => 'html', 'required' => true, 'label' => 'Section content' ] ];
        $faq_binding = [ [ 'target' => '/0/elements/0/settings/title', 'source' => '/question', 'format' => 'html', 'required' => true, 'label' => 'FAQ question' ], [ 'target' => '/0/elements/1/settings/editor', 'source' => '/answer_html', 'format' => 'html', 'required' => true, 'label' => 'FAQ answer' ] ];
        $regions = [ [ 'id' => 'article_sections', 'label' => 'Article section cards', 'target' => '/document/0/elements', 'start' => 2, 'count' => 1, 'source' => '/sections', 'kind' => 'repeat', 'empty' => 'remove', 'max_items' => 500, 'prototype' => [ 'native' => [ $section ], 'bindings' => $section_binding, 'regions' => [] ] ], [ 'id' => 'faq_frame', 'label' => 'Optional questions', 'target' => '/document/0/elements', 'start' => 3, 'count' => 1, 'source' => '/faqs', 'kind' => 'optional', 'context' => 'parent', 'empty' => 'remove', 'max_items' => 500, 'prototype' => [ 'native' => [ $faq ], 'bindings' => [], 'regions' => [ [ 'id' => 'faq_rows', 'label' => 'Question rows', 'target' => '/0/elements', 'start' => 1, 'count' => 1, 'source' => '/faqs', 'kind' => 'repeat', 'empty' => 'remove', 'max_items' => 500, 'prototype' => [ 'native' => [ $faq['elements'][1] ], 'bindings' => $faq_binding, 'regions' => [] ] ] ] ] ] ];
        if ( 'static' === $mode ) { $blueprint['document'][0]['elements'] = array_slice( $blueprint['document'][0]['elements'], 0, 2 ); $blueprint['document'][0]['elements'][] = $widget( 'a000011', 'text-editor', [ 'editor' => '' ] ); $bindings[] = [ 'target' => '/document/0/elements/2/settings/editor', 'source' => '/body', 'format' => 'html', 'required' => true, 'label' => 'Fixed article body' ]; $regions = []; }
        $artifact = $this->describe( $blueprint ); if ( is_wp_error( $artifact ) ) { return []; } $artifact['prototypes'] = [ 'section' => [ $section ], 'faq' => [ $faq['elements'][1] ] ]; $artifact['suggested_bindings'] = $bindings; $artifact['suggested_regions'] = $regions; return $artifact;
    }
    public function write_draft( array $writer_payload, array $post_fields = [] ) {
        return $this->safe( function () use ( $writer_payload, $post_fields ) {
            $type = $post_fields['post_type'] ?? 'page'; $caps = $this->capabilities( $type ); if ( ! $caps['create'] ) { return $this->error( 'Activate Elementor and use an account that can create this post type.' ); }
            if ( array_key_exists( 'theme_presentation', $writer_payload ) ) { $check = Nova_Bridge_Suite_Theme_Presentation::assert_current( $writer_payload['theme_presentation'] ); if ( is_wp_error( $check ) ) { return $check; } }
            $plugin = \Elementor\Plugin::instance(); if ( ! \NOVA_Mapping_Elementor\Element_Registry::available( $plugin ) ) { return $this->error( 'The installed native element registry is unavailable.' ); }
            $this->walk( $writer_payload['elementor_data'] ?? [], function ( $node ) use ( $plugin ) { if ( ! \NOVA_Mapping_Elementor\Element_Registry::contains( $plugin, $node['elType'], $node['widgetType'] ?? null ) ) { Nova_Bridge_Suite_Recipe_Engine::fail( 'A required native Elementor element is unavailable; no draft was inserted.' ); } } );
            $service = new \NOVA_Mapping_Elementor\Elementor_Service(); $id = $service->create_page( array_merge( $post_fields, $writer_payload, [ 'post_type' => $type, 'status' => 'draft' ] ) ); if ( is_wp_error( $id ) ) { return $id; }
            if ( array_key_exists( 'theme_presentation', $writer_payload ) ) { $applied = Nova_Bridge_Suite_Theme_Presentation::apply( (int) $id, $writer_payload['theme_presentation'] ); if ( is_wp_error( $applied ) ) { return $applied; } }
            $verified = $this->verify_saved( (int) $id, $writer_payload ); if ( is_wp_error( $verified ) ) { return $verified; }
            return [ 'id' => (int) $id, 'post_id' => (int) $id, 'status' => 'draft', 'url' => get_permalink( $id ), 'edit_url' => get_edit_post_link( $id, 'raw' ), 'native_digest' => $verified['native_digest'] ];
        } );
    }
    /** Elementor may serialize its implicit container default during native save. */
    private static function expected_saved_nodes( array $expected, array $stored ): array {
        foreach ( $expected as $index => $node ) {
            $saved = $stored[$index] ?? null;
            if ( ! is_array( $node ) || ! is_array( $saved ) ) { continue; }
            if ( in_array( $node['elType'] ?? '', self::ATOMIC_LAYOUTS, true ) && $node['elType'] === ( $saved['elType'] ?? '' ) ) {
                if ( [] === ( $node['settings'] ?? null ) && ! array_key_exists( 'settings', $saved ) ) {
                    unset( $expected[$index]['settings'] );
                }
                if ( ! array_key_exists( 'version', $node ) && '0.0' === ( $saved['version'] ?? null ) ) {
                    $expected[$index]['version'] = '0.0';
                }
            }
            if ( 'container' === ( $node['elType'] ?? '' ) && ! array_key_exists( 'isInner', $node ) && false === ( $saved['isInner'] ?? null ) ) {
                $expected[$index]['isInner'] = false;
            }
            if ( ! empty( $node['elements'] ) && is_array( $node['elements'] ) && is_array( $saved['elements'] ?? null ) ) {
                $expected[$index]['elements'] = self::expected_saved_nodes( $node['elements'], $saved['elements'] );
            }
        }
        return $expected;
    }

    private static function shape( $value ): string {
        if ( is_array( $value ) ) { return 'array (' . count( $value ) . ' entries)'; }
        if ( is_string( $value ) ) { return 'string (' . strlen( $value ) . ' bytes)'; }
        return wp_json_encode( $value );
    }

    private static function first_difference( $expected, $saved, string $path ): ?array {
        if ( is_array( $expected ) && is_array( $saved ) ) {
            foreach ( $expected + $saved as $key => $_ ) {
                $part = preg_match( '/^[a-zA-Z0-9_-]{1,80}$/D', (string) $key ) ? $key : '[field]';
                $child = $path . '/' . $part;
                if ( ! array_key_exists( $key, $expected ) ) { return [ 'path' => $child, 'expected' => 'absent', 'saved' => self::shape( $saved[$key] ) ]; }
                if ( ! array_key_exists( $key, $saved ) ) { return [ 'path' => $child, 'expected' => self::shape( $expected[$key] ), 'saved' => 'absent' ]; }
                $difference = self::first_difference( $expected[$key], $saved[$key], $child );
                if ( null !== $difference ) { return $difference; }
            }
            return null;
        }
        if ( $expected === $saved ) { return null; }
        $difference = [ 'path' => $path, 'expected' => self::shape( $expected ), 'saved' => self::shape( $saved ) ];
        if ( str_ends_with( $path, '/background_image/url' ) && is_string( $expected ) && is_string( $saved ) ) {
            $left = wp_parse_url( $expected );
            $right = wp_parse_url( $saved );
            if ( is_array( $left ) && is_array( $right ) ) {
                $changed = [];
                foreach ( array_keys( $left + $right ) as $key ) {
                    if ( ( $left[$key] ?? null ) !== ( $right[$key] ?? null ) ) { $changed[] = $key; }
                }
                $difference['changed_url_parts'] = $changed;
                foreach ( [ 'expected' => $expected, 'saved' => $saved ] as $label => $url ) {
                    $uploads = wp_get_upload_dir()['baseurl'];
                    $base = rtrim( $uploads, '/' ) . '/';
                    $without_query = substr( $url, 0, strcspn( $url, '?#' ) );
                    if ( str_starts_with( $without_query, $base ) ) {
                        $relative = substr( $without_query, strlen( $base ) );
                        if ( strlen( $relative ) <= 256 ) { $difference[$label . '_upload_path'] = $relative; }
                        $difference[$label . '_attachment_id'] = attachment_url_to_postid( $without_query ) ?: null;
                    }
                }
                foreach ( [ 'expected_scheme' => $left, 'saved_scheme' => $right ] as $label => $parts ) {
                    $scheme = strtolower( $parts['scheme'] ?? '' );
                    $difference[$label] = in_array( $scheme, [ 'http', 'https' ], true ) ? $scheme : ( '' === $scheme ? 'absent' : 'other' );
                }
                $difference['identical_after_scheme'] = 1 === preg_match( '#^https?://#i', $expected ) && 1 === preg_match( '#^https?://#i', $saved ) && substr( $expected, strpos( $expected, ':' ) ) === substr( $saved, strpos( $saved, ':' ) );
            }
        }
        return $difference;
    }

    /** Count every divergent value (a missing subtree is one difference). Limit only the examples. */
    private static function count_changes( $left, $right, string $path, string $uploads, array &$counts, array &$examples, int $limit = 20 ): void {
        if ( $left === $right ) { return; }
        if ( is_array( $left ) && is_array( $right ) ) {
            foreach ( $left + $right as $key => $_ ) {
                $part = preg_match( '/^[a-zA-Z0-9_-]{1,80}$/D', (string) $key ) ? $key : '[field]';
                $child = $path . '/' . $part;
                if ( array_key_exists( $key, $left ) && array_key_exists( $key, $right ) ) {
                    self::count_changes( $left[$key], $right[$key], $child, $uploads, $counts, $examples, $limit );
                    continue;
                }
                ++$counts['other'];
                if ( count( $examples['other'] ) < $limit ) {
                    $examples['other'][] = [ 'path' => $child, 'change' => array_key_exists( $key, $left ) ? 'missing from save' : 'extra in save' ];
                }
            }
            return;
        }
        $kind = 'other';
        $image = '~^([^?#]+)\.(webp|jpe?g|png|avif|gif)$~iD';
        if ( is_string( $left ) && is_string( $right ) && str_starts_with( $left, $uploads ) && str_starts_with( $right, $uploads ) && preg_match( $image, $left, $a ) && preg_match( $image, $right, $b ) && $a[1] === $b[1] && strtolower( $a[2] ) !== strtolower( $b[2] ) ) {
            $kind = 'upload_extension_only';
        }
        ++$counts[$kind];
        if ( count( $examples[$kind] ) < $limit ) {
            $examples[$kind][] = [ 'path' => $path, 'expected' => self::shape( $left ), 'saved' => self::shape( $right ) ];
        }
    }

    public function inspect_saved( int $id, array $payload, ?array $before = null ): array {
        $raw = get_post_meta( $id, '_elementor_data', true );
        $saved = is_string( $raw ) ? json_decode( $raw, true ) : $raw;
        $expected = $payload['elementor_data'] ?? null;
        $report = [
            'elementor_edit_mode' => get_post_meta( $id, '_elementor_edit_mode', true ),
            'divi_enabled' => 'on' === get_post_meta( $id, '_et_pb_use_builder', true ),
            'expected_root_nodes' => is_array( $expected ) ? count( $expected ) : null,
            'saved_root_nodes' => is_array( $saved ) ? count( $saved ) : null,
        ];
        if ( ! is_array( $expected ) || ! is_array( $saved ) ) { return $report + [ 'document' => 'Missing or unreadable Elementor data.' ]; }
        $verification = $this->verify_saved( $id, $payload );
        $report['native_save_verified'] = ! is_wp_error( $verification );
        if ( is_wp_error( $verification ) ) {
            $detail = [ 'error' => $verification->get_error_message() ];
            self::matches_saved_document( $expected, $saved, $payload, $id, $detail );
            $report['verification_detail'] = $detail;
        }
        $report['saved_document_matches_pre_write'] = null === $before ? null : Nova_Bridge_Suite_Recipe_Engine::digest( $before ) === Nova_Bridge_Suite_Recipe_Engine::digest( $saved );
        $expected = self::expected_saved_nodes( $expected, $saved );
        // Compare the same canonical JSON representation used by verify_saved().
        $left = Nova_Bridge_Suite_Recipe_Engine::json( $expected );
        $right = Nova_Bridge_Suite_Recipe_Engine::json( $saved );
        if ( $left === $right ) { return $report + [ 'document' => 'matches' ]; }
        $left_tree = json_decode( $left, true );
        $right_tree = json_decode( $right, true );
        $counts = [ 'upload_extension_only' => 0, 'other' => 0 ];
        $examples = [ 'upload_extension_only' => [], 'other' => [] ];
        self::count_changes( $left_tree, $right_tree, '/document', rtrim( wp_get_upload_dir()['baseurl'], '/' ) . '/', $counts, $examples );
        $report['difference_counts'] = $counts;
        $report['first_20_examples_per_kind'] = $examples;
        $difference = self::first_difference( $left_tree, $right_tree, '/document' );
        if ( isset( $difference['changed_url_parts'] ) && ! str_contains( $difference['path'], '[field]' ) ) {
            $copy = [ 'document' => $expected ];
            $value = Nova_Bridge_Suite_Recipe_Engine::get( [ 'document' => $saved ], $difference['path'], $found );
            if ( $found ) {
                Nova_Bridge_Suite_Recipe_Engine::put( $copy, $difference['path'], $value );
                $report['only_document_difference_is_reported_url'] = Nova_Bridge_Suite_Recipe_Engine::json( $copy['document'] ) === $right;
            }
        }
        if ( count( $expected ) !== count( $saved ) ) {
            $ids = static function ( array $nodes ): array {
                return array_values( array_filter( array_column( $nodes, 'id' ), static fn( $id ) => is_string( $id ) && preg_match( '/^[a-zA-Z0-9_-]{1,32}$/D', $id ) ) );
            };
            $expected_ids = $ids( $expected );
            $saved_ids = $ids( $saved );
            $report['root_ids_in_both'] = count( array_unique( array_intersect( $expected_ids, $saved_ids ) ) );
            $report['root_ids_only_in_plan'] = count( array_unique( array_diff( $expected_ids, $saved_ids ) ) );
            $report['root_ids_only_in_save'] = count( array_unique( array_diff( $saved_ids, $expected_ids ) ) );
        }
        return $report + [ 'document' => 'differs', 'first_difference' => $difference ];
    }

    /** A converted full-size image can retain its original URL in an existing Elementor document. */
    private static function same_background_attachment( array $planned, array $saved ): bool {
        $id = $planned['id'] ?? 0;
        if ( ( ! is_int( $id ) && ! is_string( $id ) ) || ! preg_match( '/^[1-9][0-9]*$/D', (string) $id ) || $id !== ( $saved['id'] ?? null ) || ! is_string( $planned['url'] ?? null ) || ! is_string( $saved['url'] ?? null ) || $planned['url'] === $saved['url'] ) { return false; }
        $meta = get_post_meta( (int) $id, 'image_optimizer_metadata', true );
        $original = $meta['original_data']['sizes']['full']['file'] ?? null;
        if ( ! is_string( $original ) || ! in_array( 'full', (array) ( $meta['sizes_optimized'] ?? [] ), true ) || wp_get_attachment_url( (int) $id ) !== $planned['url'] ) { return false; }
        $uploads = wp_get_upload_dir();
        $base = rtrim( $uploads['baseurl'], '/' ) . '/';
        return $base . $original === $saved['url'] && 0 === validate_file( $original ) && is_file( trailingslashit( $uploads['basedir'] ) . $original )
            && preg_match( '~^([^?#]+)\.jpe?g$~iD', $saved['url'], $old ) && preg_match( '~^([^?#]+)\.(?:webp|avif)$~iD', $planned['url'], $new ) && $old[1] === $new[1];
    }

    /** Normalize only editor row IDs, within the same ordered list of explicitly identified fields. */
    private static function form_row_ids( array &$planned, array $saved, array &$changed, ?string $identity, ?array &$detail = null ): void {
        if ( ! Nova_Bridge_Suite_Recipe_Engine::list_array( $planned ) || array_keys( $planned ) !== array_keys( $saved ) ) { if ( null !== $detail ) { $detail['form_row_check'][] = [ 'reason' => 'row order or count' ]; } return; }
        $seen_fields = []; $seen_old = []; $seen_new = [];
        foreach ( $planned as $i => $row ) {
            $other = $saved[$i];
            $old = $row['_id'] ?? null; $new = $other['_id'] ?? null;
            if ( ! is_string( $old ) || ! is_string( $new ) || ! preg_match( '/^[a-f0-9]{7}$/D', $old ) || ! preg_match( '/^[a-f0-9]{7}$/D', $new ) || isset( $seen_old[$old] ) || isset( $seen_new[$new] ) ) { if ( null !== $detail ) { $detail['form_row_check'][] = [ 'reason' => 'invalid or duplicate editor ID', 'row' => $i ]; } return; }
            $seen_old[$old] = $i; $seen_new[$new] = $i;
            if ( null !== $identity ) {
                $field = $row[$identity] ?? null;
                if ( ! is_string( $field ) || '' === $field || $field !== ( $other[$identity] ?? null ) || isset( $seen_fields[$field] ) ) { if ( null !== $detail ) { $detail['form_row_check'][] = [ 'reason' => 'missing, changed or duplicate field name', 'row' => $i ]; } return; }
                $seen_fields[$field] = true;
            }
        }
        foreach ( array_intersect_key( $seen_old, $seen_new ) as $key => $i ) {
            if ( $seen_new[$key] !== $i ) { if ( null !== $detail ) { $detail['form_row_check'][] = [ 'reason' => 'editor ID reused at another position', 'row' => $i ]; } return; }
        }
        foreach ( $planned as $i => &$row ) {
            if ( $row['_id'] !== $saved[$i]['_id'] ) {
                $changed[$row['_id']] = true; $changed[$saved[$i]['_id']] = true;
                $row['_id'] = $saved[$i]['_id'];
            }
            if ( 'custom_id' === $identity && is_array( $row['cfef_repeater_data'] ?? null ) && is_array( $saved[$i]['cfef_repeater_data'] ?? null ) ) {
                self::form_row_ids( $row['cfef_repeater_data'], $saved[$i]['cfef_repeater_data'], $changed, null, $detail );
            }
        }
        unset( $row );
    }

    private static function same_form_widget( array $node, array $other ): bool {
        $type = $node['widgetType'] ?? '';
        if ( $type !== ( $other['widgetType'] ?? null ) ) { return false; }
        if ( 'form' === $type ) { return true; }
        if ( 'global' !== $type || ( $node['templateID'] ?? null ) !== ( $other['templateID'] ?? null ) ) { return false; }
        $ref = Nova_Bridge_Suite_Elementor_Reusable::reference( $node );
        if ( empty( $ref['id'] ) ) { return false; }
        try {
            $library = Nova_Bridge_Suite_Elementor_Reusable::library( $ref );
            $form = $library['nodes'][0];
            if ( 'form' !== ( $form['widgetType'] ?? null ) || '' !== $library['custom_css'] || ! empty( $form['settings']['custom_css'] ) ) { return false; }
            foreach ( [ 'form_fields', 'mailchimp_fields_map' ] as $key ) {
                if ( Nova_Bridge_Suite_Recipe_Engine::digest( $form['settings'][$key] ?? null ) !== Nova_Bridge_Suite_Recipe_Engine::digest( $other['settings'][$key] ?? null ) ) { return false; }
            }
            return true;
        } catch ( InvalidArgumentException $error ) {
            return false;
        }
    }

    private static function normalize_save( array &$nodes, array $saved, array &$changed, ?array &$detail = null ): void {
        foreach ( $nodes as $i => &$node ) {
            $other = $saved[$i] ?? null;
            if ( ! is_array( $node ) || ! is_array( $other ) || ( $node['id'] ?? null ) !== ( $other['id'] ?? null ) ) { continue; }
            if ( is_array( $node['settings']['form_fields'] ?? null ) && is_array( $other['settings']['form_fields'] ?? null ) && self::same_form_widget( $node, $other ) ) {
                self::form_row_ids( $node['settings']['form_fields'], $other['settings']['form_fields'], $changed, 'custom_id', $detail );
                if ( is_array( $node['settings']['mailchimp_fields_map'] ?? null ) && is_array( $other['settings']['mailchimp_fields_map'] ?? null ) ) {
                    self::form_row_ids( $node['settings']['mailchimp_fields_map'], $other['settings']['mailchimp_fields_map'], $changed, 'remote_id', $detail );
                }
            }
            $image = $node['settings']['background_image'] ?? null;
            $other_image = $other['settings']['background_image'] ?? null;
            if ( is_array( $image ) && is_array( $other_image ) && self::same_background_attachment( $image, $other_image ) ) {
                $node['settings']['background_image']['url'] = $other_image['url'];
            } elseif ( null !== $detail && is_array( $image ) && is_array( $other_image ) && ( $image['url'] ?? null ) !== ( $other_image['url'] ?? null ) ) {
                $attachment = (int) ( $image['id'] ?? 0 );
                $meta = get_post_meta( $attachment, 'image_optimizer_metadata', true );
                $original = $meta['original_data']['sizes']['full']['file'] ?? null;
                $uploads = wp_get_upload_dir();
                $detail['background_image_checks'][] = [
                    'planned_id' => $attachment,
                    'saved_id' => (int) ( $other_image['id'] ?? 0 ),
                    'ids_match_exactly' => isset( $image['id'], $other_image['id'] ) && $image['id'] === $other_image['id'],
                    'full_size_optimized' => in_array( 'full', (array) ( $meta['sizes_optimized'] ?? [] ), true ),
                    'current_url_matches_plan' => $attachment > 0 && wp_get_attachment_url( $attachment ) === $image['url'],
                    'optimizer_original_matches_saved_url' => is_string( $original ) && trailingslashit( $uploads['baseurl'] ) . $original === ( $other_image['url'] ?? null ),
                    'original_file_exists' => is_string( $original ) && 0 === validate_file( $original ) && is_file( trailingslashit( $uploads['basedir'] ) . $original ),
                ];
            }
            if ( is_array( $node['elements'] ?? null ) && is_array( $other['elements'] ?? null ) ) { self::normalize_save( $node['elements'], $other['elements'], $changed, $detail ); }
        }
        unset( $node );
    }

    private static function matches_saved_document( array $expected, array $saved, array $payload, int $id, ?array &$detail = null ): bool {
        $expected = self::expected_saved_nodes( $expected, $saved );
        $actual = Nova_Bridge_Suite_Recipe_Engine::digest( $saved );
        if ( Nova_Bridge_Suite_Recipe_Engine::digest( $expected ) === $actual ) { return true; }
        $changed = [];
        self::normalize_save( $expected, $saved, $changed, $detail );
        if ( Nova_Bridge_Suite_Recipe_Engine::digest( $expected ) !== $actual ) {
            if ( null !== $detail ) {
                $counts = [ 'upload_extension_only' => 0, 'other' => 0 ];
                $examples = [ 'upload_extension_only' => [], 'other' => [] ];
                self::count_changes( $expected, $saved, '/document', trailingslashit( wp_get_upload_dir()['baseurl'] ), $counts, $examples, 64 );
                $detail['remaining_counts'] = $counts;
                $detail['remaining_examples'] = $examples;
            }
            return false;
        }
        if ( $changed ) {
            // A repeater ID can also be explicitly referenced by custom CSS or widget settings.
            $referenced = false;
            $payload['saved_page_settings'] = get_post_meta( $id, '_elementor_page_settings', true );
            array_walk_recursive( $payload, static function ( $value, $key ) use ( $changed, &$referenced ) {
                if ( $referenced || '_id' === $key || ! is_string( $value ) ) { return; }
                preg_match_all( '/(?<![a-zA-Z0-9_])[a-f0-9]{7}(?![a-zA-Z0-9_])/', $value, $tokens );
                foreach ( $tokens[0] as $token ) { if ( isset( $changed[$token] ) ) { $referenced = true; return; } }
            } );
            if ( $referenced ) { if ( null !== $detail ) { $detail['editor_id_referenced'] = true; } return false; }
        }
        return true;
    }

    public function verify_saved( int $id, array $writer_payload ) {
        return $this->safe( function () use ( $id, $writer_payload ) {
            if ( ! current_user_can( 'edit_post', $id ) ) { return $this->error( 'The saved native draft cannot be inspected with this permission.' ); }
            $raw = get_post_meta( $id, '_elementor_data', true ); $stored = is_array( $raw ) ? $raw : json_decode( (string) $raw, true );
            $expected = $writer_payload['elementor_data'] ?? null;
            if ( ! is_array( $stored ) || ! is_array( $expected ) || ! self::matches_saved_document( $expected, $stored, $writer_payload, $id ) || 'on' === get_post_meta( $id, '_et_pb_use_builder', true ) || 'builder' !== get_post_meta( $id, '_elementor_edit_mode', true ) ) { return $this->error( 'The complete native Elementor draft was not retained; reconcile this existing draft before retrying.' ); }
            if ( array_key_exists( 'elementor_document_settings', $writer_payload ) ) { $verified = \NOVA_Mapping_Elementor\Document_Presentation::verify( $id, $writer_payload['elementor_document_settings'] ); if ( is_wp_error( $verified ) ) { return $verified; } }
            elseif ( array_key_exists( 'elementor_page_settings', $writer_payload ) ) {
                $actual = get_post_meta( $id, '_elementor_page_settings', true ); $expected = $writer_payload['elementor_page_settings'];
                // Empty metadata may be stored as [] or returned as ''. Nonempty settings stay exact.
                if ( Nova_Bridge_Suite_Recipe_Engine::digest( '' === $actual ? [] : $actual ) !== Nova_Bridge_Suite_Recipe_Engine::digest( '' === $expected ? [] : $expected ) ) { return $this->error( 'Native Elementor page settings changed during persistence.' ); }
            }
            if ( isset( $writer_payload['template'] ) && (string) get_page_template_slug( $id ) !== $writer_payload['template'] ) { return $this->error( 'The native WordPress page template changed during persistence.' ); }
            $state = [ $stored, get_post_meta( $id, '_elementor_page_settings', true ), get_page_template_slug( $id ) ];
            if ( array_key_exists( 'elementor_document_settings', $writer_payload ) ) { $state[] = \NOVA_Mapping_Elementor\Document_Presentation::read_selected( $id, $writer_payload['elementor_document_settings'] ); }
            if ( array_key_exists( 'theme_presentation', $writer_payload ) ) { $verified = Nova_Bridge_Suite_Theme_Presentation::verify( $id, $writer_payload['theme_presentation'] ); if ( is_wp_error( $verified ) ) { return $verified; } $state[] = Nova_Bridge_Suite_Theme_Presentation::native_state( $id, $writer_payload['theme_presentation'] ); }
            return [ 'post_id' => $id, 'native_digest' => Nova_Bridge_Suite_Recipe_Engine::digest( $state ) ];
        } );
    }
}

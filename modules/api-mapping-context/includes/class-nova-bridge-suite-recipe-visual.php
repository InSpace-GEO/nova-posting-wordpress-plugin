<?php
/** Native provenance and authenticated visual context; never persists or mutates a page. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__ . '/class-nova-bridge-suite-elementor-reusable.php';
require_once __DIR__ . '/class-nova-bridge-suite-shortcode-preview.php';

final class Nova_Bridge_Suite_Recipe_Visual {
    private static function error( string $message, int $status = 409 ): WP_Error {
        return new WP_Error( 'nova_recipe_visual_source', $message, [ 'status' => $status ] );
    }
    private static function identity( array $source ): array {
        $identity = []; foreach ( [ 'resource_id', 'reference_type', 'reference_id', 'builder', 'native_digest' ] as $key ) { $identity[$key] = $source[$key] ?? null; } return $identity;
    }
    private static function receipt( array $source ): string {
        return hash_hmac( 'sha256', Nova_Bridge_Suite_Recipe_Engine::json( self::identity( $source ) ), wp_salt( 'auth' ) );
    }
    private static function entity( array $resource, int $id ) {
        $term = 'taxonomy' === $resource['type'];
        $entity = $term ? get_term( $id, $resource['taxonomy'] ) : get_post( $id );
        if ( ! $entity || is_wp_error( $entity ) || ( ! $term && $entity->post_type !== $resource['post_type'] ) || ! current_user_can( $term ? 'edit_term' : 'edit_post', $id ) ) {
            return self::error( 'This example does not belong to this destination or cannot be read with your permission.', 403 );
        }
        return $entity;
    }
    public static function resolve_url( array $resource, string $url ) {
        $parsed = wp_parse_url( trim( $url ) ); $home = wp_parse_url( home_url( '/' ) );
        if ( ! is_array( $parsed ) || ! in_array( strtolower( $parsed['scheme'] ?? '' ), [ 'http', 'https' ], true ) || isset( $parsed['user'] ) || isset( $parsed['pass'] ) || preg_replace( '/^www\./', '', strtolower( $parsed['host'] ?? '' ) ) !== preg_replace( '/^www\./', '', strtolower( $home['host'] ?? '' ) ) || ( $parsed['port'] ?? null ) !== ( $home['port'] ?? null ) ) {
            return self::error( 'Choose an example URL on this WordPress site. External URLs are not fetched.', 422 );
        }
        if ( 'taxonomy' === $resource['type'] ) {
            foreach ( $resource['targets'] ?? [] as $target ) {
                if ( ! empty( $target['url'] ) && rtrim( $target['url'], '/' ) === rtrim( trim( $url ), '/' ) ) { return (int) $target['reference_id']; }
            }
            // The example picker is paginated. Verify the candidate's complete native permalink.
            $taxonomy = $resource['taxonomy'];
            $path = rtrim( $parsed['path'] ?? '/', '/' );
            $query = [];
            parse_str( $parsed['query'] ?? '', $query );
            $object = get_taxonomy( $taxonomy );
            $slug = $object && is_string( $object->query_var ) && isset( $query[$object->query_var] )
                ? $query[$object->query_var] : rawurldecode( basename( $path ) );
            if ( is_string( $slug ) && '' !== $slug ) {
                $term = get_term_by( 'slug', $slug, $taxonomy );
                $link = $term ? get_term_link( $term ) : null;
                if ( is_string( $link ) && rtrim( $link, '/' ) === rtrim( trim( $url ), '/' ) ) { return (int) $term->term_id; }
            }
            return self::error( 'Choose this category from the example list so its exact identity is known.', 422 );
        }
        $id = function_exists( 'url_to_postid' ) ? (int) url_to_postid( trim( $url ) ) : 0;
        if ( ! $id ) { return self::error( 'That URL could not be matched to a local content item. Choose an example from the list or use its WordPress item ID.', 404 ); }
        $entity = self::entity( $resource, $id ); return is_wp_error( $entity ) ? $entity : $id;
    }
    public static function detected_builder( array $resource, int $id, bool $fixed_capture = false ) {
        if ( 'taxonomy' === $resource['type'] ) { return 'core'; }
        $detected = method_exists( 'Nova_Bridge_Suite_Recipe_Builders', 'detect_reference' ) ? Nova_Bridge_Suite_Recipe_Builders::detect_reference( $id ) : [];
        if ( is_wp_error( $detected ) ) { return $detected; }
        $detected = array_values( array_unique( (array) $detected ) );
        if ( count( $detected ) > 1 ) {
            $names = [ 'bricks' => 'Bricks', 'core' => 'WordPress content fields', 'gutenberg' => 'WordPress blocks', 'elementor' => 'Elementor', 'beaver' => 'Beaver Builder', 'divi4' => 'Divi 4', 'divi5' => 'Divi 5', 'wpbakery' => 'WPBakery', 'avada' => 'Avada', 'flatsome' => 'Flatsome', 'enfold' => 'Enfold', 'cornerstone' => 'Cornerstone', 'breakdance' => 'Breakdance' ];
            $labels = array_map( static function ( $builder ) use ( $names ) { return $names[ $builder ] ?? $builder; }, $detected );
            return new WP_Error( 'nova_recipe_builder_ambiguous', 'This example has active content from more than one builder (' . implode( ', ', $labels ) . '). Under Advanced: builder detection, choose the builder used for this page, then select Use this existing page again.', [ 'status' => 422, 'detected_builders' => $detected ] );
        }
        if ( $detected ) { return $detected[0]; }
        $post = get_post( $id );
        if ( $post && function_exists( 'has_blocks' ) && has_blocks( $post->post_content ) ) { return 'gutenberg'; }
        return class_exists( 'Nova_Bridge_Suite_Recipe_ACF' ) && ( Nova_Bridge_Suite_Recipe_ACF::has_layout( $id ) || ( $fixed_capture && Nova_Bridge_Suite_Recipe_ACF::has_classic_fields( $id ) ) ) ? 'acf' : 'core';
    }
    private static function capture( array $resource, int $id, string $builder, string $mode, array $declared_fields = [], bool $include_document_settings = true, array $expected_settings = [] ) {
        if ( 'gutenberg' === $builder ) { return Nova_Bridge_Suite_Recipe_Builders::adapter( $builder )->capture( $id, false ); }
        if ( 'core' === $builder ) { return Nova_Bridge_Suite_Recipe_Core::design( $resource, $id, $mode, $declared_fields ); }
        if ( 'acf' === $builder ) { return Nova_Bridge_Suite_Recipe_ACF::design( $resource['post_type'] ?? '', $id, 'taxonomy' === $resource['type'] ? '' : (string) get_page_template_slug( $id ), $resource['taxonomy'] ?? '', 'static' === $mode ); }
        return Nova_Bridge_Suite_Recipe_Builders::capture( $builder, $id, $include_document_settings, $expected_settings );
    }
    private static function source( array $resource, int $id, string $builder, array $blueprint ) {
        $entity = self::entity( $resource, $id ); if ( is_wp_error( $entity ) ) { return $entity; }
        $term = 'taxonomy' === $resource['type'];
        $url = $term ? ( function_exists( 'get_term_link' ) ? get_term_link( $entity ) : '' ) : get_permalink( $id );
        return [ 'resource_id' => $resource['id'], 'reference_type' => $term ? 'term' : 'post', 'reference_id' => $id, 'title' => $term ? $entity->name : $entity->post_title, 'url' => is_wp_error( $url ) ? '' : (string) $url, 'builder' => $builder, 'native_digest' => Nova_Bridge_Suite_Recipe_Engine::digest( $blueprint ) ];
    }
    public static function validate_source( array $body, array $recipe, array $resource, bool $fresh = true ) {
        $source = $body['source_reference'] ?? null;
        if ( null === $source ) { return null; }
        if ( ! is_array( $source ) || ! is_int( $source['reference_id'] ?? null ) || $source['reference_id'] < 1 || ( $source['resource_id'] ?? '' ) !== $resource['id'] || ( $source['builder'] ?? '' ) !== $recipe['builder'] || ( $source['reference_type'] ?? '' ) !== ( 'taxonomy' === $resource['type'] ? 'term' : 'post' ) || ( $source['native_digest'] ?? '' ) !== Nova_Bridge_Suite_Recipe_Engine::digest( $recipe['blueprint'] ) || ! is_string( $body['source_receipt'] ?? null ) || ! hash_equals( self::receipt( $source ), $body['source_receipt'] ) ) {
            return self::error( 'The captured example identity could not be verified. Choose that page again before saving.' );
        }
        $canonical = self::source( $resource, $source['reference_id'], $recipe['builder'], $recipe['blueprint'] ); if ( is_wp_error( $canonical ) ) { return $canonical; }
        if ( $fresh ) {
            // An older signed recipe did not include document controls in its
            // receipt. Read the same scope until the user captures it again.
            $include_settings = 'elementor' !== $recipe['builder'] || array_key_exists( 'document_settings', $recipe['blueprint'] );
            $expected_settings = 'elementor' === $recipe['builder'] ? $recipe['blueprint']['document_settings'] ?? [] : [];
            $current = self::capture( $resource, $source['reference_id'], $recipe['builder'], $recipe['mode'], $recipe['blueprint']['term_fields']['local_declarations'] ?? [], $include_settings, $expected_settings );
            if ( 'acf' === $recipe['builder'] && ! is_wp_error( $current ) && ! isset( $recipe['blueprint']['classic_editor'] ) ) { unset( $current['blueprint']['classic_editor'] ); }
            $expected = $recipe['blueprint'];
            if ( ! is_wp_error( $current ) && isset( $expected['theme_presentation'] ) ) {
                // Authenticate the full receipt above. Compare only settings that a layout can still own.
                $keys = Nova_Bridge_Suite_Theme_Presentation::layout_meta( $expected['theme_presentation']['meta'] ?? [] );
                if ( $keys ) { $expected['theme_presentation']['meta'] = $keys; }
                else { unset( $expected['theme_presentation'] ); }
                $snapshot = Nova_Bridge_Suite_Theme_Presentation::capture( $source['reference_id'], array_keys( $keys ) );
                if ( is_wp_error( $snapshot ) ) { return $snapshot; }
                if ( null !== $snapshot ) { $current['blueprint']['theme_presentation'] = $snapshot; }
            }
            // A selected UX Block is frozen independently of its reusable source.
            // Compare the original page's links/structure without re-reading those blocks;
            // the signed receipt above still authenticates the complete captured snapshot.
            if ( 'elementor' === $recipe['builder'] ) { $expected = Nova_Bridge_Suite_Elementor_Reusable::linked_blueprint( $expected ); }
            if ( 'gutenberg' === $recipe['builder'] ) {
                $expected['document'] = Nova_Mapping_Gutenberg_HTML::source_blocks( $expected['document'] );
                // Older captures did not include post-level ACF metadata. Compare only
                // the metadata keys the signed revision actually retained.
                if ( ! is_wp_error( $current ) ) { $current['blueprint']['meta'] = array_intersect_key( $current['blueprint']['meta'] ?? [], $expected['meta'] ?? [] ); }
            }
            if ( 'beaver' === $recipe['builder'] && ! is_wp_error( $current ) ) {
                require_once dirname( __DIR__ ) . '/adapters/beaver-html.php';
                $expected['document'] = Nova_Mapping_Beaver_HTML::source_nodes( $expected['document'] );
                $current['blueprint']['document'] = Nova_Mapping_Beaver_HTML::source_nodes( $current['blueprint']['document'] );
            }
            if ( 'flatsome' === $recipe['builder'] && class_exists( 'Nova_Bridge_Suite_Recipe_Flatsome' ) ) {
                $expected = Nova_Bridge_Suite_Recipe_Flatsome::linked_blueprint( $expected );
            }
            if ( is_wp_error( $current ) || Nova_Bridge_Suite_Recipe_Engine::digest( $current['blueprint'] ?? [] ) !== Nova_Bridge_Suite_Recipe_Engine::digest( $expected ) ) {
                return self::error( 'The example page or native field schema changed after capture. Capture it again and review your mappings before saving.' );
            }
        }
        return $canonical;
    }
    /**
     * The theme decides where an ACF value is printed, so the canvas finds it by its value: the one
     * element in the main content showing exactly this text, or the one image of this media file.
     */
    public static function acf_locator( array $field ): array {
        $unbound = [ 'strategy' => 'unbound', 'reason' => 'The theme decides where this custom field is rendered. Select its declared field from the inventory.' ];
        $value = $field['value'] ?? '';
        if ( ! is_string( $value ) || '' === trim( $value ) ) { return $unbound; }
        if ( 'image_url' === ( $field['kind'] ?? '' ) ) {
            return preg_match( '~^https?://~i', $value ) ? [ 'strategy' => 'value_match', 'node_id' => 'acf', 'media' => $value, 'precision' => 'field' ] : $unbound;
        }
        if ( ! in_array( $field['kind'] ?? '', [ 'text', 'textarea', 'wysiwyg', 'email', 'title' ], true ) ) { return $unbound; }
        $text = trim( preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $value ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
        $length = function_exists( 'mb_strlen' ) ? mb_strlen( $text ) : strlen( $text );
        // Very short values repeat across a page; addresses and anchors are attributes, not visible text.
        if ( $length < 3 || $length > 20000 || preg_match( '~^(?:https?://|/|#|mailto:|tel:)\S*$~i', $text ) ) { return $unbound; }
        return [ 'strategy' => 'value_match', 'node_id' => 'acf', 'text' => $text, 'precision' => 'wysiwyg' === ( $field['kind'] ?? '' ) ? 'region' : 'field' ];
    }
    public static function enrich( array $design, array $resource, int $id = 0, ?array $saved_source = null, string $saved_receipt = '' ): array {
        $builder = $design['builder']; $fields = []; $preview = []; $containers = [];
        $shortcodes = in_array( $builder, [ 'wpbakery', 'avada', 'divi4' ], true ) && is_array( $design['blueprint']['document'] ?? null );
        $shortcode_hash = $shortcodes ? Nova_Bridge_Suite_Shortcode_Preview::document_hash( $design['blueprint']['document'] ) : '';
        // An Elementor dynamic tag that renders the page title, excerpt or image shows where that page field appears.
        $dynamic_locators = [];
        foreach ( $design['fields'] ?? [] as $field ) {
            $source = $field['dynamic']['source'] ?? ''; $node = $field['native_node_id'] ?? '';
            if ( '' !== $source && ! isset( $dynamic_locators[ $source ] ) && is_string( $node ) && preg_match( '/^[a-zA-Z0-9_-]+$/D', $node ) ) {
                $dynamic_locators[ $source ] = [ 'strategy' => 'elementor', 'node_id' => $node, 'element_type' => $field['element_type'] ?? '', 'control_path' => $field['control_path'] ?? [], 'precision' => 'element' ];
            }
        }
        foreach ( $design['fields'] ?? [] as $field ) {
            $field['field_id'] = 'field_' . substr( hash( 'sha256', $builder . ':' . $field['target'] ), 0, 20 );
            $value = Nova_Bridge_Suite_Recipe_Engine::get( $design['blueprint'], $field['target'], $found );
            $field['current_value'] = array_key_exists( 'value', $field ) && is_scalar( $field['value'] ) ? $field['value'] : ( $found && is_scalar( $value ) ? $value : '' );
            $locator = $field['locator'] ?? [];
            $locator['strategy'] = $locator['strategy'] ?? ( in_array( $builder, [ 'elementor', 'beaver' ], true ) ? $builder : 'unbound' );
            $locator['node_id'] = $field['native_node_id'] ?? $locator['native_node_id'] ?? $locator['node_id'] ?? '';
            if ( 'native_anchor' === $locator['strategy'] ) { $locator['node_id'] = $locator['anchor'] ?? ''; }
            $locator['control_path'] = $field['control_path'] ?? $locator['control_path'] ?? [];
            $locator['element_type'] = $field['element_type'] ?? $locator['element_type'] ?? '';
            if ( 'core' === $builder && 'embedded_article' !== $locator['strategy'] ) {
                if ( '/document/title' === $field['target'] ) { $locator = [ 'strategy' => 'core', 'control_path' => [ 'taxonomy' === $resource['type'] ? 'name' : 'title' ], 'precision' => 'region' ]; }
                elseif ( '/document/sections/0/body' === $field['target'] ) { $locator = [ 'strategy' => 'core', 'control_path' => [ 'taxonomy' === $resource['type'] ? 'description' : 'content' ], 'precision' => 'document' ]; }
                elseif ( 'product_cat' === ( $resource['taxonomy'] ?? '' ) && 'content_below_products' === ( $field['custom_field_key'] ?? '' ) && ! empty( $field['writable'] ) ) { $locator = [ 'strategy' => 'core', 'control_path' => [ 'bottom_content' ], 'precision' => 'region' ]; }
                elseif ( 'taxonomy' === $resource['type'] && ! empty( $field['custom_field_key'] ) && ! empty( $field['writable'] ) && in_array( $field['format'], [ 'html', 'text' ], true ) ) {
                    $locator = self::acf_locator( [ 'value' => $field['current_value'], 'kind' => 'html' === $field['format'] ? 'wysiwyg' : 'text' ] );
                    if ( 'value_match' === $locator['strategy'] ) { $locator['node_id'] = 'term_field'; }
                }
                else { $locator = [ 'strategy' => 'unbound', 'reason' => 'This field has no independent element on the source page.' ]; }
            }
            if ( 'acf' === $builder || ( 'gutenberg' === $builder && isset( $field['acf_key'] ) ) ) { $locator = self::acf_locator( $field ); }
            if ( $shortcodes && is_string( $field['node_target'] ?? null ) && 0 === strpos( $field['node_target'], '/document/' ) ) {
                $marker = Nova_Bridge_Suite_Shortcode_Preview::marker( $field['node_target'], $shortcode_hash );
                $locator = [ 'strategy' => 'shortcode', 'marker' => $marker, 'node_id' => $marker, 'kind' => (string) ( $field['kind'] ?? '' ), 'element_type' => $locator['element_type'], 'control_path' => $locator['control_path'], 'precision' => 'element' ];
            }
            if ( Nova_Bridge_Suite_Recipe_Native_Media::is_native_post( $field['target'] ) ) {
                $control = [ Nova_Bridge_Suite_Recipe_Native_Media::TITLE => 'title', Nova_Bridge_Suite_Recipe_Native_Media::EXCERPT => 'excerpt', Nova_Bridge_Suite_Recipe_Native_Media::FEATURED => 'featured_image' ][ $field['target'] ];
                $locator = $dynamic_locators[ $field['target'] ] ?? [ 'strategy' => 'core', 'control_path' => [ $control ], 'precision' => 'title' === $control ? 'field' : 'region' ];
            }
            if ( empty( $locator['node_id'] ) && ! in_array( $locator['strategy'], [ 'core', 'custom_html' ], true ) ) { $locator['strategy'] = 'unbound'; }
            if ( 'gutenberg' === $builder && ( str_contains( $field['target'], '/nova_html_slots/' )
                || ( 'unbound' === $locator['strategy'] && str_ends_with( $field['target'], '/innerHTML' ) ) ) ) {
                require_once dirname( __DIR__ ) . '/adapters/gutenberg-html.php';
                $locator = Nova_Mapping_Gutenberg_HTML::preview_locator( $design['blueprint'], $field ) ?? $locator;
            }
            if ( 'beaver' === $builder && str_contains( $field['target'], '/nova_html_slots/' ) ) {
                require_once dirname( __DIR__ ) . '/adapters/beaver-html.php';
                $locator = Nova_Mapping_Beaver_HTML::locator( $design['blueprint'], $field ) ?? $locator;
            }
            $field['locator'] = $locator; $fields[] = $field;
            $preview[] = array_intersect_key( $field, array_flip( [ 'field_id', 'target', 'label', 'format', 'kind', 'example', 'writable', 'protected', 'reason', 'locator', 'current_value', 'node_target', 'section_scopes', 'can_omit_value' ] ) );
        }
        foreach ( $design['containers'] ?? [] as $container ) {
            $container['container_id'] = 'container_' . substr( hash( 'sha256', $builder . ':' . $container['target'] ), 0, 20 );
            $container['locator'] = $container['locator'] ?? [ 'strategy' => 'unbound' ];
            $container['locator']['node_id'] = $container['native_node_id'] ?? $container['locator']['native_node_id'] ?? $container['locator']['node_id'] ?? '';
            if ( 'native_anchor' === $container['locator']['strategy'] ) { $container['locator']['node_id'] = $container['locator']['anchor'] ?? ''; }
            $containers[] = $container;
        }
        $design['fields'] = $fields; $design['containers'] = $containers; $design['preview_fields'] = $preview; $design['preview_containers'] = $containers;
        $design['source_reference'] = null; $design['source_receipt'] = '';
        $design['visual_preview'] = [ 'status' => 'no_source', 'reason' => 'This is a saved native design or starter without an example page. Choose an existing page to map visually.' ];
        $source = $id ? self::source( $resource, $id, $builder, $design['blueprint'] ) : $saved_source;
        if ( is_wp_error( $source ) ) { $design['visual_preview'] = [ 'status' => 'unavailable', 'reason' => $source->get_error_message() ]; return $design; }
        if ( ! $source ) { return $design; }
        $source_receipt = $id ? self::receipt( $source ) : $saved_receipt;
        $design['source_reference'] = $source; $design['source_receipt'] = $source_receipt;
        $validated = self::validate_source( [ 'source_reference' => $source, 'source_receipt' => $source_receipt ], [ 'builder' => $builder, 'mode' => $design['recipe_preset']['mode'], 'blueprint' => $design['blueprint'] ], $resource );
        if ( is_wp_error( $validated ) ) { $design['visual_preview'] = [ 'status' => 'stale', 'reason' => $validated->get_error_message() ]; return $design; }
        $source = $validated; $design['source_reference'] = $source;
        if ( 'elementor' === $builder && Nova_Bridge_Suite_Recipe_Engine::digest( Nova_Bridge_Suite_Elementor_Reusable::linked_blueprint( $design['blueprint'] ) ) !== $source['native_digest'] ) {
            $design['visual_preview'] = [ 'status' => 'unavailable', 'reason' => 'Independent component copies can differ from the live example. Map their fields in the list below; the saved copies are used for delivery.' ];
            return $design;
        }
        if ( 'flatsome' === $builder && class_exists( 'Nova_Bridge_Suite_Recipe_Flatsome' ) && Nova_Bridge_Suite_Recipe_Engine::digest( Nova_Bridge_Suite_Recipe_Flatsome::linked_blueprint( $design['blueprint'] ) ) !== $source['native_digest'] ) {
            $design['visual_preview'] = [ 'status' => 'unavailable', 'reason' => 'Captured UX Blocks use their saved layout. Select their fields below and review a generated draft; the live example can still show different reusable block content.' ];
            return $design;
        }
        if ( ! class_exists( 'Nova_Bridge_Suite_Mapping_Preview' ) || ! $source['url'] ) { $design['visual_preview'] = [ 'status' => 'unavailable', 'reason' => 'The authenticated native page preview is unavailable. Use the complete field inventory.' ]; return $design; }
        $session = wp_generate_uuid4();
        $url = Nova_Bridge_Suite_Mapping_Preview::url( $source );
        if ( '' === $url ) {
            $design['visual_preview'] = [ 'status' => 'unavailable', 'reason' => 'WordPress could not open this example on the admin domain. Its fields are available in the list.' ];
            return $design;
        }
        // The isolated canvas relies on exact HTML markers and nonce-bearing scripts.
        // Keep Autoptimize's public-page rewriting out of this signed preview request.
        $url = add_query_arg( [ 'nova_recipe_canvas' => $session, 'nova_recipe_digest' => $source['native_digest'], 'ao_noptimize' => '1' ], $url );
        $design['visual_preview'] = [ 'status' => 'available', 'url' => $url, 'session_id' => $session, 'digest' => $source['native_digest'], 'reference_id' => $source['reference_id'], 'reference_type' => $source['reference_type'], 'reason' => 'Click content to choose its purpose. Site scripts and forms are disabled in this isolated design view; hidden or theme-controlled fields remain in the inventory.' ];
        // Theme templates can print native fields in generic modules. Supply the example's own values
        // and attachment identity; a generic excerpt/thumbnail class can belong to a related article.
        $post = 'post' === $source['reference_type'] ? get_post( $source['reference_id'] ) : null;
        $native_values = $post ? [ Nova_Bridge_Suite_Recipe_Native_Media::TITLE => (string) $post->post_title, Nova_Bridge_Suite_Recipe_Native_Media::EXCERPT => (string) $post->post_excerpt ] : [];
        $thumbnail = $post && function_exists( 'get_post_thumbnail_id' ) ? (int) get_post_thumbnail_id( $post->ID ) : 0;
        $image_url = $thumbnail && function_exists( 'wp_get_attachment_url' ) ? (string) wp_get_attachment_url( $thumbnail ) : '';
        if ( $post ) { $native_values[ Nova_Bridge_Suite_Recipe_Native_Media::FEATURED ] = $image_url; }
        foreach ( [ 'fields', 'preview_fields' ] as $list ) {
            foreach ( $design[ $list ] as &$entry ) {
                if ( isset( $native_values[ $entry['target'] ] ) ) { $entry['current_value'] = $native_values[ $entry['target'] ]; }
                if ( $post && 'core' === $entry['locator']['strategy'] ) {
                    if ( Nova_Bridge_Suite_Recipe_Native_Media::EXCERPT === $entry['target'] ) { $entry['locator']['text'] = html_entity_decode( wp_strip_all_tags( $post->post_excerpt ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ); }
                    if ( Nova_Bridge_Suite_Recipe_Native_Media::FEATURED === $entry['target'] ) { $entry['locator']['media'] = $image_url; $entry['locator']['attachment_id'] = $thumbnail; }
                }
            }
            unset( $entry );
        }
        foreach ( $design['preview_fields'] as &$field ) { $field['locator']['reference_id'] = $source['reference_id']; } unset( $field );
        foreach ( $design['preview_containers'] as &$container ) { $container['locator']['reference_id'] = $source['reference_id']; } unset( $container );
        return $design;
    }
}

<?php
/** Builder-independent projection and compilation of saved scalar layout recipes. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once dirname( __DIR__, 2 ) . '/api-mapping-context/includes/class-nova-bridge-suite-layout-page-types.php';
require_once dirname( __DIR__, 2 ) . '/api-mapping-context/includes/class-nova-bridge-suite-layout-custom-fields.php';
require_once dirname( __DIR__, 2 ) . '/api-mapping-context/includes/class-nova-wordpress-layout-seo.php';
require_once dirname( __DIR__, 2 ) . '/api-mapping-context/includes/class-nova-bridge-suite-layout-locales.php';

final class Nova_Bridge_Suite_Stored_Recipe_Layout {
    public const FORMAT = 'nova.stored-recipe/v1';
    private static function fail( string $message ): void { throw new InvalidArgumentException( $message ); }
    private static function checked( $value ) { if ( is_wp_error( $value ) ) { self::fail( $value->get_error_message() ); } return $value; }
    private static function guard( callable $work ) {
        try { self::load(); return $work(); }
        catch ( InvalidArgumentException $error ) { return new WP_Error( 'nova_stored_layout', $error->getMessage(), [ 'status' => 422 ] ); }
        catch ( Throwable $error ) { return new WP_Error( 'nova_stored_layout', 'The saved native layout could not be prepared. No content was created.', [ 'status' => 422 ] ); }
    }
    private static function load(): void {
        $directory = dirname( __DIR__, 2 ) . '/api-mapping-context/includes/';
        require_once $directory . 'class-nova-bridge-suite-recipe-engine.php';
        require_once $directory . 'class-nova-bridge-suite-recipe-elementor.php';
        require_once $directory . 'class-nova-bridge-suite-recipe-builders.php';
        require_once $directory . 'class-nova-bridge-suite-recipe-core.php';
        require_once $directory . 'class-nova-bridge-suite-recipe-acf.php';
        if ( ! class_exists( 'Nova_Bridge_Suite_Content_Transport' ) && class_exists( 'WP_REST_Posts_Controller' ) ) { require_once $directory . 'class-nova-bridge-suite-content-transport.php'; }
        if ( is_wp_error( Nova_Bridge_Suite_Recipe_Engine::adapter( 'acf' ) ) ) { Nova_Bridge_Suite_Recipe_ACF::register(); }
        // Registered extension adapters remain authoritative. Fill only missing built-ins.
        foreach ( array_merge( [ 'core' ], Nova_Bridge_Suite_Recipe_Builders::BUILDERS ) as $builder ) {
            if ( ! is_wp_error( Nova_Bridge_Suite_Recipe_Engine::adapter( $builder ) ) ) { continue; }
            $adapter = 'core' === $builder ? new Nova_Bridge_Suite_Recipe_Core() : Nova_Bridge_Suite_Recipe_Builders::adapter( $builder );
            if ( ! is_wp_error( $adapter ) ) { Nova_Bridge_Suite_Recipe_Engine::register_adapter( $builder, $adapter ); }
        }
    }
    private static function post_type( string $resource ): string {
        if ( ! preg_match( '/^post_type:([a-z0-9_-]{1,20})$/D', $resource, $match ) ) { self::fail( 'Choose a registered native post destination. Taxonomy content uses its taxonomy writer.' ); }
        return $match[1];
    }
    public static function publishing_support( string $resource, string $builder, string $mode ): array {
        try {
            self::load(); $type = self::post_type( $resource );
            if ( 'static' !== $mode ) { return [ 'supported' => false, 'reason' => 'Automatic posting currently needs fixed mapped fields. Repeated content regions remain local.' ]; }
            self::checked( Nova_Bridge_Suite_Recipe_Engine::adapter( $builder ) );
            require_once __DIR__ . '/class-nova-bridge-suite-stored-layout-provider.php';
            return Nova_Bridge_Suite_Stored_Layout_Provider::support( $builder, $type );
        } catch ( Throwable $error ) { return [ 'supported' => false, 'reason' => $error->getMessage() ]; }
    }
    private static function inventory( string $builder, array $blueprint, string $resource ): array {
        $adapter = self::checked( Nova_Bridge_Suite_Recipe_Engine::adapter( $builder ) );
        self::checked( $adapter->validate_blueprint( $blueprint ) );
        Nova_Bridge_Suite_Stored_Layout::assert_independent( $builder, $blueprint );
        if ( ! is_callable( [ $adapter, 'describe' ] ) ) { self::fail( 'This builder needs an editorial-field description before a saved layout can be synchronized.' ); }
        $description = self::checked( $adapter->describe( $blueprint ) );
        $description = Nova_Bridge_Suite_Recipe_Native_Media::describe( $description, $resource );
        return array_column( $description['fields'] ?? [], null, 'target' );
    }
    private static function seal( array $draft, string $builder, string $resource, array $blueprint, array $post_fields, array $locale_snapshot = [] ): array {
        $type = self::post_type( $resource );
        if ( ( $draft['routing']['post_type'] ?? '' ) !== $type ) { self::fail( 'The saved destination differs from its approved native routing.' ); }
        if ( 'core' === $builder && ( ( $blueprint['type'] ?? '' ) !== 'post_type' || ( $blueprint['post_type'] ?? '' ) !== $type || ( $blueprint['resource_id'] ?? '' ) !== $resource ) ) { self::fail( 'The WordPress content blueprint belongs to a different native destination.' ); }
        $adapter = self::checked( Nova_Bridge_Suite_Recipe_Engine::adapter( $builder ) );
        $inventory = self::inventory( $builder, $blueprint, $resource ); $bindings = [];
        Nova_Bridge_Suite_Layout_Custom_Fields::selections( [ 'builder' => $builder, 'blueprint' => $blueprint, 'posting_fields' => $draft['posting_fields'] ?? [] ] );
        $seo_fields = Nova_WordPress_Layout_SEO::selections( $draft );
        $effective = Nova_Bridge_Suite_Writing_Adapter::adaptation_draft( $draft );
        $faq_paths = [];
        if ( isset( $draft['best4u_faq'] ) ) {
            $faq = Nova_Mapping_Best4U_FAQ::selection( [ 'best4u_faq' => $draft['best4u_faq'], 'blueprint' => $blueprint, 'builder' => $builder ] );
            $expected = [];
            $faq_paths = Nova_Mapping_Best4U_FAQ::project( $expected, $faq );
            foreach ( $faq_paths as $path => $slot ) {
                if ( ( $draft['fields'][$path] ?? null ) !== $expected['fields'][$path] || ( $draft['target_descriptors'][$path] ?? null ) !== $expected['target_descriptors'][$path] ) { self::fail( 'The saved FAQ slots have changed.' ); }
            }
        }
        foreach ( $effective['fields'] ?? [] as $path => $field ) {
            $descriptor = $effective['target_descriptors'][$path] ?? []; $mode = $field['mode'] ?? '';
            if ( ( $descriptor['path'] ?? null ) !== $path || ! in_array( $mode, [ 'adapt', 'protected', 'leave_empty' ], true ) ) { self::fail( 'Each saved field needs its exact native descriptor and supported scalar policy.' ); }
            if ( isset( $faq_paths[$path] ) ) { $bindings[$path] = [ 'kind' => 'best4u_faq', 'mode' => $mode ] + $faq_paths[$path]; continue; }
            if ( isset( $seo_fields[$path] ) ) {
                $spec = $seo_fields[$path];
                if ( ( $descriptor['builder'] ?? '' ) !== 'seo' || ( $field['description']['value_type'] ?? '' ) !== 'text' ) { self::fail( 'The approved SEO destination changed.' ); }
                $bindings[$path] = [ 'kind' => 'custom_field', 'mode' => $mode, 'name' => $path, 'provider' => 'seo', 'key' => $spec['provider'], 'type' => $spec['field'] ];
                continue;
            }
            if ( isset( $draft['posting_fields'][$path] ) ) {
                $spec = $draft['posting_fields'][$path];
                $expected_type = 'halo' === $spec['provider'] ? Nova_WordPress_Halo_Fields::value_type( $spec ) : Nova_Bridge_Suite_Layout_Custom_Fields::value_type( $spec['type'] );
                // Frozen scalar revisions retain their original JSON-string writer.
                $legacy_list = 'repeatable' === $expected_type && 'rich_text' === $field['description']['value_type'];
                if ( ( $descriptor['builder'] ?? '' ) !== 'custom_field' || ( ! $legacy_list && $field['description']['value_type'] !== $expected_type ) ) { self::fail( 'The approved editorial custom field has changed.' ); }
                $bindings[$path] = [ 'kind' => 'custom_field', 'mode' => $mode, 'name' => $spec['name'], 'provider' => $spec['provider'], 'key' => $spec['key'], 'type' => $spec['type'] ] + ( 'halo' === $spec['provider'] ? [ 'schema' => $spec['schema'] ] : [] );
                continue;
            }
            if ( in_array( $path, [ '/title', '/excerpt' ], true ) ) { $bindings[$path] = [ 'kind' => 'post', 'column' => substr( $path, 1 ), 'mode' => $mode ]; continue; }
            $column = Nova_Bridge_Suite_Recipe_Native_Media::post_column( $path );
            if ( null !== $column ) {
                if ( ! isset( $inventory[$path] ) || ( $field['description']['value_type'] ?? '' ) !== 'text' ) { self::fail( 'The native title or excerpt destination is unavailable for this content type.' ); }
                $bindings[$path] = [ 'kind' => 'post', 'column' => $column, 'mode' => $mode ]; continue;
            }
            $native = $inventory[$path] ?? null;
            if ( ! is_array( $native ) || empty( $native['writable'] ) || ( $descriptor['builder'] ?? '' ) !== $builder ) { self::fail( 'A mapped value is not an exposed editorial field in the retained native layout.' ); }
            $value_type = $field['description']['value_type'] ?? 'text';
            $format = 'rich_text' === $value_type ? 'html' : ( 'url' === $value_type ? 'url' : 'text' );
            $binding = [ 'kind' => 'recipe', 'target' => $path, 'format' => $format, 'mode' => $mode ];
            if ( array_key_exists( 'native_media', $descriptor ) || Nova_Bridge_Suite_Recipe_Native_Media::FEATURED === $path ) {
                $media = Nova_Bridge_Suite_Recipe_Native_Media::spec( $blueprint, $binding + [ 'native_media' => $descriptor['native_media'] ?? null ], $adapter );
                $binding['kind'] = 'media'; $binding['native_media'] = $media; $bindings[$path] = $binding; continue;
            }
            self::checked( $adapter->validate_binding( $blueprint, $binding ) );
            if ( 'core' === $builder && in_array( $path, [ '/document/title', '/document/excerpt' ], true ) ) {
                $binding['kind'] = 'post'; $binding['column'] = substr( $path, strlen( '/document/' ) );
            }
            $bindings[$path] = $binding;
        }
        if ( in_array( $builder, [ 'core', 'elementor' ], true ) ) {
            $editable = array_filter( $bindings, static fn( $binding ) => 'recipe' === $binding['kind'] && 'protected' !== $binding['mode'] );
            self::checked( Nova_Mapping_Embedded_Article::overlap( $editable ) );
        }
        $layout = [ 'format' => self::FORMAT, 'builder' => $builder, 'resource_id' => $resource, 'post_type' => $type, 'blueprint' => $blueprint, 'post_fields' => $post_fields, 'bindings' => $bindings ];
        if ( ! empty( $locale_snapshot['variants'] ) || ! empty( $locale_snapshot['shared_templates'] ) || ! empty( $locale_snapshot['widget_fallbacks'] ) ) {
            $mapped = array_keys( array_filter( $bindings, static fn( $binding ) => 'protected' !== $binding['mode'] ) );
            $mapped = array_merge( $mapped, (array) ( $draft['omissions'] ?? [] ) );
            Nova_Bridge_Suite_Layout_Locales::validate( $locale_snapshot, $builder, $blueprint, $mapped );
            $layout['locale_preservation'] = $locale_snapshot;
        }
        if ( ! empty( $draft['omissions'] ) ) {
            // Older layouts have no key, which keeps their sealed digest unchanged.
            $targets = Nova_Bridge_Suite_Recipe_Engine::omission_targets( array_map( static function ( $target ) { return [ 'target' => $target ]; }, (array) $draft['omissions'] ), $builder );
            Nova_Bridge_Suite_Recipe_Engine::check_omission_fields( $inventory, $targets, array_keys( $bindings ) );
            self::checked( $adapter->validate_blueprint( Nova_Bridge_Suite_Recipe_Engine::apply_omissions( $blueprint, $targets, $adapter ) ) );
            $layout['omissions'] = $targets;
        }
        if ( isset( $draft['article'] ) ) {
            if ( 'gutenberg' !== $builder ) { self::fail( 'Article rendering requires the Gutenberg builder.' ); }
            Nova_Mapping_Gutenberg_Article::validate( $draft['article'], $blueprint, array_map( static function ( $binding ) use ( $draft ) { $binding['required'] = ! empty( $draft['fields'][$binding['target'] ?? '']['required'] ); return $binding; }, array_values( $bindings ) ), [] );
            $layout['article'] = $draft['article'];
        }
        if ( ! empty( $draft['fixed_terms'] ) ) { Nova_WordPress_Fixed_Terms::validate( $draft['fixed_terms'] ); $layout['fixed_terms'] = $draft['fixed_terms']; }
        if ( $faq_paths ) { $layout['best4u_faq'] = $faq; }
        $layout['digest'] = Nova_Bridge_Suite_Recipe_Engine::digest( $layout );
        $bounded = $draft; $bounded['stored_layout'] = $layout;
        $limit = 'beaver' === $builder ? 1048576 : 524288;
        if ( strlen( (string) wp_json_encode( $bounded ) ) > $limit ) {
            self::fail( 'The saved creation mapping exceeds ' . ( 'beaver' === $builder ? '1 MiB' : '512 KiB' ) . '. Reduce the captured layout before synchronizing.' );
        }
        return $layout;
    }
    public static function from_recipe( array $record ) {
        return self::guard( static function () use ( $record ) {
            $recipe = $record['recipe'] ?? []; $builder = $record['builder'] ?? $recipe['builder'] ?? '';
            $resource = $record['resource_id'] ?? ''; $type = self::post_type( $resource );
            if ( $builder !== ( $recipe['builder'] ?? '' ) || ( $recipe['mode'] ?? 'static' ) !== 'static' || ! is_array( $recipe['blueprint'] ?? null ) || ! is_array( $recipe['bindings'] ?? null ) || ! empty( $recipe['regions'] ) ) { self::fail( 'Automatic posting needs a complete saved layout with fixed scalar fields.' ); }
            $adapter = self::checked( Nova_Bridge_Suite_Recipe_Engine::adapter( $builder ) );
            // Project older saved Beaver captures compactly without changing their stored revision.
            if ( 'beaver' === $builder && $adapter instanceof Nova_Bridge_Suite_Recipe_Native_Adapter ) {
                $recipe['blueprint'] = $adapter->compact_blueprint( $recipe['blueprint'] );
            }
            $inventory = self::inventory( $builder, $recipe['blueprint'], $resource );
            $draft = [ 'schema_version' => 1, 'revision' => (string) ( $record['id'] ?? '' ) . ':' . (string) ( $record['revision'] ?? '' ), 'reference_type' => 'post', 'reference_id' => 0, 'signature' => Nova_Bridge_Suite_Recipe_Engine::digest( $recipe['blueprint'] ), 'catalog_mode' => 'destination', 'template' => [ 'id' => 'local-destination', 'revision' => '1' ], 'profile_page_type' => $record['posting_page_type'] ?? ( 'post' === $type ? 'informative' : 'service' ), 'label' => $record['label'] ?? 'Saved content layout', 'guidance_mode' => empty( $recipe['instructions'] ) ? 'clear' : 'set', 'guidance' => $recipe['instructions'] ?? '', 'routing' => [ 'operation' => 'create', 'publication' => 'publish', 'post_type' => $type, 'locale' => '' ], 'fields' => [], 'target_descriptors' => [], 'repeat_slots' => [], 'destination_groups' => [] ];
            $draft['fields']['/title'] = [ 'mode' => 'adapt', 'source_path' => '', 'required' => true, 'instructions' => '', 'description' => [ 'label' => 'Content title', 'purpose' => 'The native content title matching the supplied heading.', 'value_type' => 'text', 'constraints' => [] ] ];
            $draft['target_descriptors']['/title'] = [ 'path' => '/title' ];
            // Core already exposes the native title. Preserve its instructions instead of asking for a second title.
            if ( 'core' === $builder && in_array( '/document/title', array_column( $recipe['bindings'], 'target' ), true ) ) {
                unset( $draft['fields']['/title'], $draft['target_descriptors']['/title'] );
            }
            // A mapped native title replaces the implicit content title and keeps its instructions.
            if ( in_array( Nova_Bridge_Suite_Recipe_Native_Media::TITLE, array_column( $recipe['bindings'], 'target' ), true ) ) {
                unset( $draft['fields']['/title'], $draft['target_descriptors']['/title'] );
            }
            if ( ! empty( $recipe['omissions'] ) ) { $draft['omissions'] = array_column( $recipe['omissions'], 'target' ); }
            foreach ( $recipe['bindings'] as $binding ) {
                $path = $binding['target'] ?? ''; $field = $inventory[$path] ?? null;
                if ( ! is_array( $field ) || empty( $field['writable'] ) || ! in_array( $binding['format'] ?? '', [ 'text', 'html', 'url' ], true ) || isset( $draft['fields'][$path] ) ) { self::fail( 'Every creation binding must address one distinct supported native scalar field.' ); }
                if ( 'schema_value' === ( $field['kind'] ?? '' ) && ! Nova_Mapping_Gutenberg_Schema::custom_purpose( $binding ) ) { self::fail( 'Each JSON-LD value needs a named Custom purpose and guidance.' ); }
                $value_type = 'html' === $binding['format'] ? 'rich_text' : ( 'url' === $binding['format'] ? 'url' : 'text' );
                $label = isset( $binding['label'] ) && '' !== trim( $binding['label'] ) ? $binding['label'] : $field['label'];
                $draft['fields'][$path] = [ 'mode' => 'adapt', 'source_path' => '', 'required' => ! empty( $binding['required'] ) || Nova_Bridge_Suite_Recipe_Native_Media::TITLE === $path, 'instructions' => $binding['instructions'] ?? '', 'description' => [ 'label' => $label, 'purpose' => 'Content for ' . $label . ( empty( $binding['source'] ) ? '.' : ', described by ' . $binding['source'] . '.' ), 'value_type' => $value_type, 'constraints' => [] ] ];
                if ( true === ( $binding['copy_if_missing'] ?? false ) ) { $draft['fields'][$path]['copy_if_missing'] = true; }
                $draft['target_descriptors'][$path] = [ 'path' => $path, 'builder' => $builder ];
                $body_field = 'gutenberg' === $builder && 'core/paragraph' === ( $field['element_type'] ?? '' );
                if ( 'html' === $binding['format'] && ( ! empty( $field['paragraph_body'] ) || 'brizy' === $builder && in_array( 'html', $field['allowed_formats'] ?? [], true ) ) ) { $body_field = true; }
                if ( $body_field && preg_match( '/^nova_role_(rich_text|intro)_[a-f0-9]{16}$/D', $binding['id'] ?? '', $role ) ) {
                    $draft['target_descriptors'][$path]['paragraph_body'] = true;
                    if ( 'rich_text' === $role[1] ) {
                        $draft['source_hints'][$path] = [ 'content' ];
                        $draft['fields'][$path]['description']['purpose'] = 'Article body in source order, including all relevant paragraphs, subheadings and lists. Exclude the page title when mapped separately. Follow field instructions when assigning content between multiple body fields.';
                    }
                }
                if ( Nova_Bridge_Suite_Recipe_Native_Media::TITLE === $path ) { $draft['fields'][$path]['description']['purpose'] = 'The native content title (usually the page H1) matching the supplied heading.'; }
                elseif ( Nova_Bridge_Suite_Recipe_Native_Media::EXCERPT === $path ) { $draft['fields'][$path]['description']['purpose'] = 'A short plain-text summary of the content for the native excerpt.'; }
                if ( preg_match( '/^nova_role_(seo_title|meta_description)_/', $binding['id'] ?? '', $role ) ) { $draft['source_hints'][$path] = [ 'seo_title' === $role[1] ? 'title' : 'meta_description' ]; }
                $media = Nova_Bridge_Suite_Recipe_Native_Media::spec( $recipe['blueprint'], $binding, $adapter );
                if ( $media ) {
                    $draft['target_descriptors'][$path]['native_media'] = true;
                    $draft['source_hints'][$path] = [ 'image_url', 'image_urls' ];
                    $draft['fields'][$path]['description']['purpose'] = 'Image URL for ' . $label . '. Select an exact supplied image URL from image_url or image_urls. WordPress imports the selected image. When this field is optional and no suitable source exists, leave it empty to retain the saved image.';
                }
            }
            if ( array_key_exists( 'posting_page_types', $record ) ) {
                $types = Nova_Bridge_Suite_Layout_Page_Types::selected( $record );
                if ( ! $types ) { self::fail( 'The saved layout has no valid NOVA content types.' ); }
                $draft['profile_page_types'] = $types;
            }
            foreach ( Nova_Bridge_Suite_Layout_Custom_Fields::selections( $recipe ) as $path => $entry ) {
                $label = trim( $entry['label'] ?? '' ) ?: $entry['name'];
                $draft['fields'][$path] = [ 'mode' => 'adapt', 'source_path' => '', 'required' => ! empty( $entry['required'] ), 'instructions' => $entry['instructions'] ?? '', 'description' => [ 'label' => $label, 'purpose' => 'Editorial content for ' . $label . '.', 'value_type' => ( 'halo' === $entry['provider'] ? Nova_WordPress_Halo_Fields::value_type( $entry ) : Nova_Bridge_Suite_Layout_Custom_Fields::value_type( $entry['type'] ) ), 'constraints' => [] ] ];
                if ( true === ( $entry['copy_if_missing'] ?? false ) ) { $draft['fields'][$path]['copy_if_missing'] = true; }
                $draft['posting_fields'][$path] = array_intersect_key( $entry, array_flip( [ 'provider', 'key', 'name', 'type', 'schema' ] ) );
                if ( 'halo' === $entry['provider'] ) { $draft['fields'][$path]['instructions'] = Nova_WordPress_Halo_Fields::instructions( $entry ) . ' ' . ( $entry['instructions'] ?? '' ); }
                $draft['target_descriptors'][$path] = [ 'path' => $path, 'builder' => 'custom_field' ];
            }
            foreach ( Nova_WordPress_Layout_SEO::selections( $recipe ) as $path => $entry ) {
                $source = 'title' === $entry['field'] ? 'title' : 'meta_description';
                $label = $entry['label'] ?? ( 'title' === $entry['field'] ? 'SEO title' : 'Meta description' );
                $instructions = 'Use the supplied ' . $source . ' for this SEO field. Preserve its meaning; do not use the visible heading as a substitute for an available SEO title. If the source is absent, omit this optional field.';
                $draft['fields'][$path] = [ 'mode' => 'adapt', 'source_path' => '', 'required' => ! empty( $entry['required'] ), 'instructions' => $instructions . ( empty( $entry['instructions'] ) ? '' : ' Additional instructions: ' . $entry['instructions'] ), 'description' => [ 'label' => $label, 'purpose' => $label . ' for search results.', 'value_type' => 'text', 'constraints' => [] ] ];
                if ( true === ( $entry['copy_if_missing'] ?? false ) ) { $draft['fields'][$path]['copy_if_missing'] = true; }
                $draft['target_descriptors'][$path] = [ 'path' => $path, 'builder' => 'seo' ];
                $draft['source_hints'][$path] = [ $source ];
                $draft['seo_fields'][$path] = $entry;
            }
            if ( isset( $recipe['article'] ) ) { $draft['article'] = $recipe['article']; }
            if ( ! empty( $recipe['best4u_faq'] ) ) {
                $draft['best4u_faq'] = Nova_Mapping_Best4U_FAQ::selection( $recipe );
                Nova_Mapping_Best4U_FAQ::project( $draft, $draft['best4u_faq'] );
                $draft['guidance_mode'] = 'set';
                $draft['guidance'] = trim( $draft['guidance'] . ' Use only complete supplied FAQ pairs, in order. Place the first eight in FAQ slots. Retain additional pairs in the mapped article body. Do not invent questions or answers.' );
            }
            if ( ! empty( $recipe['fixed_terms'] ) ) { $draft['fixed_terms'] = $recipe['fixed_terms']; }
            $draft['stored_layout'] = self::seal( $draft, $builder, $resource, $recipe['blueprint'], [ 'title' => '', 'excerpt' => 'core' === $builder ? ( $recipe['blueprint']['document']['excerpt'] ?? '' ) : '' ], $record['locale_preservation'] ?? [] );
            return $draft;
        } );
    }
    public static function validate( array $draft ) {
        return self::guard( static function () use ( $draft ) {
            $layout = $draft['stored_layout'] ?? [];
            if ( ( $layout['format'] ?? '' ) !== self::FORMAT || ! is_string( $layout['builder'] ?? null ) || ! is_string( $layout['resource_id'] ?? null ) || ! is_array( $layout['blueprint'] ?? null ) || ! is_array( $layout['post_fields'] ?? null ) || ! is_array( $layout['bindings'] ?? null ) || ! is_string( $layout['digest'] ?? null ) ) { self::fail( 'Re-save the complete native creation layout before synchronizing.' ); }
            $unsigned = $layout; unset( $unsigned['digest'] );
            if ( ! hash_equals( Nova_Bridge_Suite_Recipe_Engine::digest( $unsigned ), $layout['digest'] ) ) { self::fail( 'The retained native layout changed after it was saved.' ); }
            $sealed = self::seal( $draft, $layout['builder'], $layout['resource_id'], $layout['blueprint'], $layout['post_fields'], $layout['locale_preservation'] ?? [] );
            if ( ! hash_equals( $sealed['digest'], $layout['digest'] ) ) { self::fail( 'The mapping fields or native destination differ from the retained layout.' ); }
            return $layout;
        } );
    }
    public static function compile( array $draft, array $destination_values, string $seed, string $locale = '', bool $capture_ownership = false ) {
        return self::guard( static function () use ( $draft, $destination_values, $seed, $locale, $capture_ownership ) {
            if ( '' === $seed ) { self::fail( 'A retained operation identity is required for native layout compilation.' ); }
            $layout = self::checked( self::validate( $draft ) ); $effective = Nova_Bridge_Suite_Writing_Adapter::adaptation_draft( $draft );
            $values = self::checked( Nova_Bridge_Suite_Writing_Adapter::validate_fitted_values( $effective, $destination_values ) );
            $adapter = self::checked( Nova_Bridge_Suite_Recipe_Engine::adapter( $layout['builder'] ) );
            $blueprint = $layout['blueprint']; $post_fields = $layout['post_fields']; $media = []; $custom = []; $vacant = []; $kept = [];
            if ( isset( $layout['locale_preservation'] ) ) { $blueprint = Nova_Bridge_Suite_Layout_Locales::apply( $layout['locale_preservation'], $locale, $blueprint, $adapter ); }
            $faq_rows = [];
            foreach ( $layout['bindings'] as $path => $binding ) {
                if ( 'best4u_faq' === $binding['kind'] ) {
                    if ( isset( $values[$path] ) ) { $faq_rows[$binding['index']][$binding['part']] = $values[$path]; }
                    continue;
                }
                if ( in_array( $binding['kind'], [ 'recipe', 'media' ], true ) ) {
                    // An optional element the delivery left empty is dropped rather than published blank.
                    $optional = 'adapt' === $binding['mode'] && empty( $effective['fields'][$path]['required'] );
                    // An unfilled optional image keeps the captured image, so on its own it neither empties nor keeps its element.
                    if ( ! $optional || ! Nova_Bridge_Suite_Recipe_Engine::blank( $values[$path] ?? null ) ) { $kept[] = $path; } elseif ( 'recipe' === $binding['kind'] ) { $vacant[] = $path; }
                }
                if ( 'protected' === $binding['mode'] ) { continue; }
                $value = 'leave_empty' === $binding['mode'] ? '' : ( $values[$path] ?? '' );
                $rich = 'rich_text' === ( $effective['fields'][$path]['description']['value_type'] ?? '' );
                if ( 'halo' !== ( $binding['provider'] ?? '' ) && ( $rich ? ( ! function_exists( 'wp_kses_post' ) || wp_kses_post( $value ) !== $value ) : preg_match( '/<[^>]*>/', $value ) ) ) { self::fail( 'Fitted content does not satisfy the saved field or WordPress HTML policy.' ); }
                if ( 'custom_field' === $binding['kind'] ) {
                    if ( array_key_exists( $path, $values ) || 'leave_empty' === $binding['mode'] ) {
                        if ( 'seo' === $binding['provider'] && '' === trim( $value ) && 'leave_empty' !== $binding['mode'] ) { continue; }
                        if ( 'halo' === $binding['provider'] && 'string' !== $binding['type'] && '' === $value ) {
                            if ( 'leave_empty' !== $binding['mode'] && empty( $effective['fields'][$path]['required'] ) ) { continue; }
                            if ( 'leave_empty' === $binding['mode'] ) { $value = [ 'array' => '[]', 'boolean' => 'false', 'integer' => '0' ][$binding['type']]; }
                        }
                        $custom[$binding['name']] = array_intersect_key( $binding, array_flip( [ 'provider', 'key', 'type', 'schema' ] ) ) + [ 'value' => $value ];
                    }
                    continue;
                }
                if ( 'media' === $binding['kind'] ) { $entry = Nova_Bridge_Suite_Recipe_Native_Media::entry( $binding['native_media'], $value, 'leave_empty' === $binding['mode'] ); if ( $entry ) { $media[$path] = $entry; } continue; }
                if ( 'post' === $binding['kind'] ) { $post_fields[$binding['column']] = $value; }
                else {
                    // Older sealed profiles retain the label and source generated by the role selector.
                    $description = $effective['fields'][$path]['description'] ?? [];
                    $binding['paragraph_body'] = ! empty( $effective['target_descriptors'][$path]['paragraph_body'] ) ||
                        ( 'Rich text' === ( $description['label'] ?? '' ) && preg_match( '~^Content for Rich text, described by /custom/rich_text_[a-f0-9]{16}\.$~D', $description['purpose'] ?? '' ) ) ||
                        ( 'Introduction' === ( $description['label'] ?? '' ) && preg_match( '~^Content for Introduction, described by /custom/introduction_[a-f0-9]{16}\.$~D', $description['purpose'] ?? '' ) );
                    $blueprint = self::checked( $adapter->bind( $blueprint, $binding, $value ) );
                }
            }
            $removed = $layout['omissions'] ?? [];
            if ( $vacant && ! in_array( $layout['builder'], [ 'core', 'acf' ], true ) ) {
                $fields = array_values( self::inventory( $layout['builder'], $layout['blueprint'], $layout['resource_id'] ) );
                $removed = Nova_Bridge_Suite_Recipe_Engine::vacant_elements( $layout['blueprint'], $fields, $vacant, $kept, $removed );
            }
            if ( $vacant && 'acf' === $layout['builder'] && method_exists( $adapter, 'vacant_rows' ) ) {
                // Repeater and flexible-content rows play the part of elements, within ACF's row minimums.
                $removed = $adapter::vacant_rows( $blueprint, $vacant, $kept, $removed );
            }
            if ( $removed ) { $blueprint = Nova_Bridge_Suite_Recipe_Engine::apply_omissions( $blueprint, $removed, $adapter ); $media = Nova_Bridge_Suite_Recipe_Engine::shift_pointers( $media, $removed ); }
            $article_warnings = [];
            if ( isset( $layout['article'] ) ) {
                $article_config = Nova_Mapping_Gutenberg_Article::after_omissions( $layout['article'], $removed );
                $article = Nova_Mapping_Gutenberg_Article::render( $blueprint, $article_config, (string) ( $post_fields['title'] ?? '' ) );
                $blueprint = $article['blueprint']; $article_warnings = $article['warnings'];
            }
            $context = [ 'recipe' => [ 'blueprint' => $layout['blueprint'] ] ];
            if ( isset( $layout['best4u_faq'] ) ) {
                ksort( $faq_rows );
                $context['recipe']['best4u_faq'] = $layout['best4u_faq'];
                $context['content']['faqs'] = array_values( $faq_rows );
            }
            if ( $capture_ownership ) {
                $context['owned_paths'] = array_column( array_filter( $layout['bindings'], static function ( $binding, $path ) use ( $values ) {
                    return 'protected' !== $binding['mode'] && array_key_exists( $path, $values );
                }, ARRAY_FILTER_USE_BOTH ), 'target' );
                $context['preserved_paths'] = array_column( array_filter( $layout['bindings'], static function ( $binding ) { return 'protected' === $binding['mode']; } ), 'target' );
                $context['mapped_paths'] = array_column( $layout['bindings'], 'target' );
            }
            $compiled = self::checked( $adapter->finalize( $blueprint, 'stored-layout:' . $seed, $context ) );
            if ( ! is_array( $compiled['writer_payload'] ?? null ) ) { self::fail( 'The builder did not produce a complete native payload.' ); }
            if ( $media ) { $compiled['writer_payload']['nova_media'] = $media; }
            $result = [ 'builder' => $layout['builder'], 'post_type' => $layout['post_type'], 'writer_payload' => $compiled['writer_payload'], 'post_fields' => $post_fields, 'layout_digest' => $layout['digest'] ];
            if ( $capture_ownership ) {
                $result['identity_map'] = $compiled['identity_map'] ?? [];
                $result['ownership_ranges'] = $compiled['ownership_ranges'] ?? null;
                $result['compiled_blueprint'] = $blueprint;
                if ( isset( $article_config ) ) { $result['article_target'] = $article_config['target']; }
            }
            if ( $article_warnings ) { $result['warnings'] = $article_warnings; }
            if ( $custom ) { $result['custom_fields'] = $custom; }
            return $result;
        } );
    }
}

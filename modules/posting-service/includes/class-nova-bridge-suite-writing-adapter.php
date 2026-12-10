<?php
/** Local destination descriptions and the existing stock-delivery projection. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class Nova_Bridge_Suite_Writing_Adapter {
    public static function error( string $code, string $message, int $status = 400 ): WP_Error {
        return new WP_Error( 'nova_writing_' . $code, $message, [ 'status' => $status ] );
    }

    public static function canonical_json( $value ): string {
        $normalize = function ( $item ) use ( &$normalize ) {
            if ( ( is_float( $item ) && ! is_finite( $item ) ) || is_resource( $item ) || is_object( $item ) ) { throw new InvalidArgumentException( 'Unsupported policy value.' ); }
            if ( is_array( $item ) ) {
                if ( [] !== $item && array_keys( $item ) !== range( 0, count( $item ) - 1 ) ) { ksort( $item, SORT_STRING ); }
                foreach ( $item as $key => $child ) { $item[ $key ] = $normalize( $child ); }
            }
            return $item;
        };
        $json = wp_json_encode( $normalize( $value ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
        if ( ! is_string( $json ) ) { throw new InvalidArgumentException( 'Profile is not valid UTF8 JSON.' ); }
        return $json;
    }

    /** The twelve source names in PublishingTemplateMapping, not generated custom fields. */
    public static function source_fields(): array {
        $types = [ 'title' => 'text', 'meta_description' => 'text', 'h1' => 'text', 'content' => 'rich_text', 'top_content' => 'rich_text', 'bottom_content' => 'rich_text', 'image_url' => 'image', 'image_urls' => 'list', 'image_alt' => 'text', 'url' => 'text', 'page_type_frontend' => 'text', 'language' => 'text' ];
        $fields = [];
        foreach ( $types as $key => $type ) { $fields[ $key ] = [ 'source_path' => $key, 'label' => ucwords( str_replace( '_', ' ', $key ) ), 'type' => $type ]; }
        return $fields;
    }

    public static function stock_catalog(): array {
        return [ 'id' => 'nova-delivery-fields-v1', 'revision' => '1', 'label' => 'Current NOVA delivery fields', 'family' => 'page', 'authoring_notes' => '', 'fields' => array_values( self::source_fields() ), 'groups' => [], 'protected_slots' => [] ];
    }

    public static function template_record( $value ): bool {
        return is_array( $value ) && Nova_Bridge_Suite_Posting_Protocol::uuid( $value['id'] ?? null ) && is_int( $value['revision'] ?? null ) && $value['revision'] > 0 && true === Nova_Bridge_Suite_Posting_Protocol::validate( $value, 'PublishingTemplate' );
    }

    public static function catalog_template( array $record ): array {
        $item = self::stock_catalog();
        $item['id'] = $record['id']; $item['revision'] = (string) $record['revision']; $item['label'] = $record['name']; $item['family'] = $record['page_type'];
        return $item;
    }

    public static function field_id( string $path ): string { return 'field_' . substr( hash( 'sha256', $path ), 0, 24 ); }
    public static function slot_uuid( $value ): bool { return is_string( $value ) && 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $value ); }

    /** Validate retained instructions. They never become unsupported API properties. */
    public static function authoring_notes( array $draft ) {
        $notes = $draft['guidance'] ?? ''; $mode = $draft['guidance_mode'] ?? ( '' === $notes ? 'inherit' : 'set' );
        if ( ! is_string( $notes ) || strlen( $notes ) > 8000 || 1 !== preg_match( '//u', $notes ) || ! in_array( $mode, [ 'inherit', 'set', 'clear' ], true ) || ( 'set' === $mode && '' === trim( $notes ) ) ) { return self::error( 'notes_size', 'Local layout instructions allow 8000 UTF-8 bytes; choose inherit, set or clear explicitly.' ); }
        if ( ! is_array( $draft['fields'] ?? [] ) || count( $draft['fields'] ?? [] ) > 500 ) { return self::error( 'description', 'Supply a bounded destination field map.' ); }
        foreach ( $draft['fields'] ?? [] as $field ) {
            if ( ! is_array( $field ) ) { return self::error( 'description', 'Each destination must have a field description.' ); }
            if ( ! is_string( $field['instructions'] ?? '' ) || strlen( $field['instructions'] ?? '' ) > 8000 || 1 !== preg_match( '//u', $field['instructions'] ?? '' ) || false !== strpos( $field['instructions'] ?? '', "\0" ) ) { return self::error( 'notes_size', 'Local field instructions allow 8000 valid UTF-8 bytes.' ); }
        }
        return [ 'guidance_mode' => $mode, 'guidance' => $notes ];
    }

    public static function is_destination_draft( array $draft ): bool {
        if ( 'destination' === ( $draft['catalog_mode'] ?? '' ) || ! empty( $draft['destination_groups'] ) ) { return true; }
        $mode = $draft['guidance_mode'] ?? ( empty( $draft['guidance'] ) ? 'inherit' : 'set' );
        $notes = 'inherit' === $mode ? ( $draft['catalog_snapshot']['authoring_notes'] ?? '' ) : ( 'clear' === $mode ? '' : ( $draft['guidance'] ?? '' ) );
        if ( is_string( $notes ) && '' !== trim( $notes ) ) { return true; }
        foreach ( $draft['fields'] ?? [] as $field ) {
            if ( 'adapt' === ( $field['mode'] ?? '' ) || ( 'mapped' === ( $field['mode'] ?? '' ) && '' !== trim( $field['instructions'] ?? '' ) ) ) { return true; }
        }
        return false;
    }

    /** Effective V3 view; the original approved draft and its digest stay immutable. */
    public static function adaptation_draft( array $draft ): array {
        if ( 'nova' !== ( $draft['catalog_mode'] ?? '' ) ) { return $draft; }
        foreach ( $draft['fields'] ?? [] as $field ) { if ( 'adapt' === ( $field['mode'] ?? '' ) ) { return $draft; } }
        $sources = self::source_fields();
        foreach ( $draft['fields'] ?? [] as $path => $field ) {
            if ( 'mapped' !== ( $field['mode'] ?? '' ) || ! isset( $sources[ $field['source_path'] ?? '' ] ) ) { continue; }
            $source = $sources[ $field['source_path'] ];
            $draft['fields'][ $path ] = array_merge( $field, [ 'mode' => 'adapt', 'source_path' => '',
                'description' => [ 'label' => $source['label'], 'purpose' => 'Content for the ' . $source['label'] . ' destination.', 'value_type' => $source['type'], 'constraints' => [] ] ] );
        }
        return $draft;
    }

    /** Shared destination description for export and the V3 publishing contract. */
    public static function destination_description( array $draft ) {
        $notes = self::authoring_notes( $draft ); if ( is_wp_error( $notes ) ) { return $notes; }
        if ( ! class_exists( 'Nova_Bridge_Suite_Mapping_Drafts' ) || ! method_exists( 'Nova_Bridge_Suite_Mapping_Drafts', 'normalize_description' ) ) { return self::error( 'description_unavailable', 'Destination description validation is unavailable.', 503 ); }
        foreach ( $draft['repeat_slots'] ?? [] as $slots ) { if ( $slots ) { return self::error( 'mixed_mapping', 'Review historical repeat bindings and describe their existing destinations before exporting the backend description.', 409 ); } }
        $fields = []; $ids = []; $selected = $draft['fields'] ?? []; ksort( $selected, SORT_STRING );
        foreach ( $selected as $path => $field ) {
            if ( 'mapped' === ( $field['mode'] ?? '' ) ) { return self::error( 'mixed_mapping', 'Convert retained direct-source bindings explicitly before exporting a destination description.', 409 ); }
            if ( 'adapt' !== ( $field['mode'] ?? '' ) ) { continue; }
            if ( ! isset( $draft['target_descriptors'][ $path ] ) || '' !== ( $field['source_path'] ?? '' ) || ( array_key_exists( 'required', $field ) && ! is_bool( $field['required'] ) ) ) { return self::error( 'destination', 'Each adapted field needs its saved native descriptor and explicit value policy.' ); }
            $description = Nova_Bridge_Suite_Mapping_Drafts::normalize_description( $field['description'] ?? null ); if ( is_wp_error( $description ) ) { return $description; }
            $id = self::field_id( $path ); if ( in_array( $id, $ids, true ) ) { return self::error( 'destination', 'Destination identities must be unique.' ); }
            $ids[ $path ] = $id;
            $item = [ 'id' => $id ] + $description + [ 'required' => $field['required'] ?? false, 'instructions' => $field['instructions'] ?? '' ];
            if ( 'text' === $item['value_type'] && true === ( $field['copy_if_missing'] ?? false ) ) { $item['copy_if_missing'] = true; }
            if ( 'repeatable' === $item['value_type'] ) {
                $native = $draft['posting_fields'][$path] ?? [];
                $members = 'halo' === ( $native['provider'] ?? '' ) ? Nova_WordPress_Halo_Fields::repeatable_members( $native ) : [];
                if ( ! $members ) { return self::error( 'repeatable_schema', 'The selected field has no supported native record schema.' ); }
                $item['members'] = $members;
                foreach ( [ 'minItems' => 'min_items', 'maxItems' => 'max_items' ] as $key => $constraint ) {
                    if ( isset( $native['schema'][$key] ) ) { $item['constraints'][$constraint] = $native['schema'][$key]; }
                }
            }
            if ( ! $item['constraints'] ) { unset( $item['constraints'] ); }
            foreach ( [ 'element', 'logical_field' ] as $key ) { if ( isset( $draft['target_descriptors'][ $path ][ $key ] ) ) { $item[ $key ] = $draft['target_descriptors'][ $path ][ $key ]; } }
            $fields[] = $item;
        }
        if ( ! $fields ) { return self::error( 'empty_description', 'Describe at least one destination for NOVA content before exporting.' ); }
        $groups = []; $seen = []; $grouped = []; $selected_groups = $draft['destination_groups'] ?? [];
        if ( ! is_array( $selected_groups ) || count( $selected_groups ) > 64 ) { return self::error( 'destination_group', 'Supply at most 64 fixed destination groups.' ); }
        foreach ( $selected_groups as $group ) {
            if ( ! is_array( $group ) || ! self::slot_uuid( $group['id'] ?? null ) || isset( $seen[ $group['id'] ] ) || ! is_string( $group['label'] ?? null ) || '' === trim( $group['label'] ) || strlen( $group['label'] ) > 200 || 1 !== preg_match( '//u', $group['label'] ) || false !== strpos( $group['label'], "\0" ) || ! is_array( $group['slots'] ?? null ) || ! $group['slots'] || count( $group['slots'] ) > 500 ) { return self::error( 'destination_group', 'Fixed groups need unique UUIDs, a label and existing slots.' ); }
            $seen[ $group['id'] ] = true; $slots = [];
            foreach ( $group['slots'] as $ordinal => $slot ) {
                if ( ! is_array( $slot ) || ! self::slot_uuid( $slot['id'] ?? null ) || isset( $seen[ $slot['id'] ] ) || ( $slot['ordinal'] ?? null ) !== $ordinal || ! is_array( $slot['fields'] ?? null ) || ! $slot['fields'] || count( $slot['fields'] ) > 500 ) { return self::error( 'destination_group', 'Existing slots require unique UUIDs, ordered ordinals and selected destinations.' ); }
                $seen[ $slot['id'] ] = true; $members = [];
                foreach ( $slot['fields'] as $path ) {
                    if ( ! is_string( $path ) || ! isset( $ids[ $path ] ) || isset( $grouped[ $path ] ) || ! in_array( $selected[ $path ]['description']['value_type'], [ 'text', 'rich_text', 'url', 'email' ], true ) ) { return self::error( 'destination_group', 'Each fixed-slot member must identify one distinct adapted scalar destination.' ); }
                    $grouped[ $path ] = true; $members[] = $ids[ $path ];
                }
                $slots[] = [ 'id' => $slot['id'], 'ordinal' => $ordinal, 'field_ids' => $members ];
            }
            $groups[] = [ 'id' => $group['id'], 'label' => $group['label'], 'capacity' => count( $slots ), 'slots' => $slots ];
        }
        $text = 'inherit' === $notes['guidance_mode'] ? ( $draft['catalog_snapshot']['authoring_notes'] ?? '' ) : $notes['guidance'];
        if ( 'clear' === $notes['guidance_mode'] ) { $text = ''; }
        if ( ! is_string( $text ) || strlen( $text ) > 8000 || 1 !== preg_match( '//u', $text ) || false !== strpos( $text, "\0" ) ) { return self::error( 'notes_size', 'Inherited layout instructions are invalid.' ); }
        $name = trim( $draft['label'] ?? '' ); if ( '' === $name ) { $name = 'WordPress publishing template'; }
        return [ 'format' => 'nova-template-description/v1', 'name' => $name, 'page_type' => $draft['profile_page_type'] ?? 'page', 'instructions' => [ 'mode' => $notes['guidance_mode'], 'text' => $text ], 'fields' => $fields, 'groups' => $groups ];
    }

    /** Local scalar validation seam. It never accepts a remote envelope or performs a write. */
    public static function validate_fitted_values( array $draft, array $values ) {
        $description = self::destination_description( $draft ); if ( is_wp_error( $description ) ) { return $description; }
        $known = array_column( $description['fields'], null, 'id' );
        if ( array_diff( array_keys( $values ), array_keys( $known ) ) ) { return self::error( 'fitted_unknown', 'The fitted result contains a destination outside this description.' ); }
        $result = [];
        foreach ( $draft['fields'] as $path => $field ) {
            if ( 'adapt' !== $field['mode'] ) { continue; }
            $id = self::field_id( $path ); $rule = $known[ $id ];
            if ( ! array_key_exists( $id, $values ) || null === $values[ $id ] ) {
                if ( $rule['required'] ) { return self::error( 'fitted_required', 'A required destination has no fitted value: ' . $rule['label'] ); }
                continue;
            }
            if ( 'repeatable' === $rule['value_type'] ) {
                $rows = $values[$id];
                if ( ! is_array( $rows ) || array_values( $rows ) !== $rows || count( $rows ) < ( $rule['constraints']['min_items'] ?? 0 ) || count( $rows ) > ( $rule['constraints']['max_items'] ?? 500 ) ) {
                    return self::error( 'fitted_rows', 'Invalid record list for ' . $rule['label'] );
                }
                $keys = array_column( $rule['members'], 'key' );
                foreach ( $rows as $index => $row ) {
                    if ( ! is_array( $row ) || array_diff( $keys, array_keys( $row ) ) || array_diff( array_keys( $row ), $keys ) ) {
                        return self::error( 'fitted_row', sprintf( 'Incomplete or unknown members in %s row %d.', $rule['label'], $index + 1 ) );
                    }
                    foreach ( $rule['members'] as $member ) {
                        $text = $row[$member['key']];
                        if ( ! is_string( $text ) || '' === trim( $text ) || ( 'text' === $member['value_type'] ? wp_strip_all_tags( $text ) !== $text : wp_kses_post( $text ) !== $text ) ) {
                            return self::error( 'fitted_member', sprintf( 'Invalid %s in %s row %d.', $member['key'], $rule['label'], $index + 1 ) );
                        }
                    }
                }
                $result[$path] = $rows;
                continue;
            }
            if ( ! in_array( $rule['value_type'], [ 'text', 'rich_text', 'url', 'email' ], true ) ) { return self::error( 'fitted_writer', 'This compound value still requires a verified typed native writer.' ); }
            $value = $values[ $id ];
            if ( ! is_string( $value ) || 1 !== preg_match( '//u', $value ) || false !== strpos( $value, "\0" ) ) { return self::error( 'fitted_type', 'A fitted scalar must contain valid UTF-8 text.' ); }
            if ( '' !== $value && ( ( 'url' === $rule['value_type'] && ! self::fitted_url( $value ) ) || ( 'email' === $rule['value_type'] && false === filter_var( $value, FILTER_VALIDATE_EMAIL ) ) ) ) { return self::error( 'fitted_type', 'A fitted URL or email is invalid.' ); }
            $text = 'rich_text' === $rule['value_type'] ? html_entity_decode( strip_tags( $value ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : $value;
            if ( isset( $rule['constraints']['max_length'] ) && preg_match_all( '/./us', $text ) > $rule['constraints']['max_length'] ) { return self::error( 'fitted_length', 'A fitted value exceeds its character limit: ' . $rule['label'] ); }
            $result[ $path ] = $value;
        }
        return $result;
    }

    public static function fitted_url( string $value ): bool {
        if ( str_starts_with( $value, '/' ) ) {
            $decoded = rawurldecode( $value );
            return 1 === preg_match( '//u', $decoded ) && ! str_starts_with( $decoded, '//' ) &&
                ! preg_match( '/[\\\\\x{0000}-\x{0020}\x{007f}-\x{009f}]/u', $decoded ) &&
                ! preg_match( '/%(?![a-fA-F0-9]{2})/', $value );
        }
        return false !== filter_var( $value, FILTER_VALIDATE_URL ) && 1 === preg_match( '#^https?://#i', $value );
    }

    /** Exact wire input. Fitting instructions go to V3; native IDs and guards stay local. */
    public static function template_input( array $draft, ?int $frozen_version = null ) {
        $notes = self::authoring_notes( $draft ); if ( is_wp_error( $notes ) ) { return $notes; }
        if ( isset( $draft['article'] ) && 3 !== $frozen_version ) { return self::article_template( $draft ); }
        // Only frozen-profile verification supplies a version. New saves select from intent.
        if ( 3 === $frozen_version || ( null === $frozen_version && self::is_destination_draft( $draft ) ) ) {
            $hints = [];
            if ( 'nova' === ( $draft['catalog_mode'] ?? '' ) ) {
                $direct = self::template_input( $draft, 1 ); if ( is_wp_error( $direct ) ) { return $direct; }
                foreach ( $direct['mapping']['fields'] as $binding ) { $hints[] = [ 'field_id' => $binding['field_id'], 'source_fields' => [ $binding['source_field'] ] ]; }
            }
            $description = self::destination_description( self::adaptation_draft( $draft ) );
            if ( is_wp_error( $description ) ) { return $description; }
            // Destination-mode authoring may provide advisory source hints. They do not
            // constrain the fitter; native targets and their meaning remain local.
            if ( isset( $draft['source_hints'] ) ) {
                if ( 'destination' !== ( $draft['catalog_mode'] ?? '' ) || ! is_array( $draft['source_hints'] ) ) { return self::error( 'source_hint', 'Source hints require a destination draft.' ); }
                $allowed = [ 'title', 'meta_description', 'h1', 'content', 'top_content', 'bottom_content', 'image_url', 'image_urls', 'image_alt', 'url' ];
                $by_path = $draft['source_hints']; ksort( $by_path, SORT_STRING );
                foreach ( $by_path as $path => $sources ) {
                    if ( ! is_string( $path ) || 'adapt' !== ( $draft['fields'][$path]['mode'] ?? '' ) || ! isset( $draft['target_descriptors'][$path] ) || ! is_array( $sources ) || ! $sources || count( $sources ) > 10 || array_values( $sources ) !== $sources ) { return self::error( 'source_hint', 'Each source hint needs an adapted destination and a list of source fields.' ); }
                    $seen_sources = [];
                    foreach ( $sources as $source ) {
                        if ( ! is_string( $source ) || ! in_array( $source, $allowed, true ) || isset( $seen_sources[$source] ) ) { return self::error( 'source_hint', 'Each hinted source must be unique and supported by V3.' ); }
                        $seen_sources[$source] = true;
                    }
                    $hints[] = [ 'field_id' => self::field_id( $path ), 'source_fields' => $sources ];
                }
            }
            foreach ( $description['fields'] as $field ) {
                if ( '' === trim( $field['purpose'] ) ) { return self::error( 'purpose_required', 'Describe the purpose of each V3 field before synchronization: ' . $field['label'] ); }
                if ( ! in_array( $field['value_type'], [ 'text', 'rich_text', 'url', 'email', 'repeatable' ], true ) ) { return self::error( 'scalar_only', 'V3 synchronization supports text, rich text, URL and email fields. Keep compound image, link and list descriptions local.', 409 ); }
            }
            $input = [ 'name' => $description['name'], 'page_type' => $description['page_type'],
                'definition' => [ 'version' => 3, 'instructions' => $description['instructions'], 'fields' => $description['fields'], 'groups' => $description['groups'] ],
                'mapping' => [ 'version' => 3 ], 'enabled' => true ];
            if ( $hints ) { $input['mapping']['source_hints'] = $hints; }
            $valid = Nova_Bridge_Suite_Posting_Protocol::validate( $input, 'PublishingTemplateInput' );
            return is_wp_error( $valid ) ? $valid : $input;
        }
        $notes = self::authoring_notes( $draft ); if ( is_wp_error( $notes ) ) { return $notes; }
        if ( 'nova' !== ( $draft['catalog_mode'] ?? '' ) ) { return self::error( 'preview', 'Choose the current NOVA delivery catalog before synchronization.', 409 ); }
        if ( 'nova-delivery-fields-v1' !== ( $draft['template']['id'] ?? '' ) && ! Nova_Bridge_Suite_Posting_Protocol::uuid( $draft['template']['id'] ?? null ) ) { return self::error( 'legacy_catalog', 'The historical writing template is retained. Select the current delivery catalog and review its source mappings before synchronizing.', 409 ); }
        foreach ( $draft['repeat_slots'] ?? [] as $slots ) { if ( $slots ) { return self::error( 'repeat_unsupported', 'Saved repeat mappings are retained locally. This posting API supplies no generated repeat members or slot contract; explicitly review them before using scalar delivery fields.', 409 ); } }
        $known = self::source_fields(); $skipped = []; $fields = []; $mapping = []; $seen = [];
        foreach ( $draft['skipped_sources'] ?? [] as $skip ) {
            if ( ! isset( $known[ $skip['source_path'] ?? '' ] ) ) { return self::error( 'source_unsupported', 'A retained skipped source is outside the current twelve-field delivery contract. Review it explicitly.', 409 ); }
            $skipped[ $skip['source_path'] ] = true;
        }
        $selected = $draft['fields'] ?? []; ksort( $selected, SORT_STRING );
        foreach ( $selected as $path => $field ) {
            if ( 'mapped' !== ( $field['mode'] ?? '' ) ) { continue; }
            $source = $field['source_path'] ?? '';
            if ( ! isset( $known[ $source ] ) || isset( $skipped[ $source ] ) ) { return self::error( 'source_unsupported', 'A selected source must belong to the current delivery contract and cannot also be skipped. Custom generated sources are not supported by this posting API.', 409 ); }
            if ( ! isset( $draft['target_descriptors'][ $path ] ) ) { return self::error( 'target_missing', 'Reconcile the missing native target before synchronization.', 409 ); }
            $seen[ $source ] = true;
            $id = self::field_id( $path );
            // Stock content is nullable. Required is a local explicit choice, never inferred from a prompt.
            $fields[] = [ 'id' => $id, 'label' => $known[ $source ]['label'], 'kind' => $known[ $source ]['type'], 'required' => true === ( $field['required'] ?? false ) ];
            $mapping[] = [ 'field_id' => $id, 'source_field' => $source ];
        }
        if ( ! $fields ) { return self::error( 'empty_mapping', 'Map at least one supported delivery field before synchronization.', 409 ); }
        $page_type = $draft['profile_page_type'] ?? $draft['catalog_snapshot']['family'] ?? 'page';
        $name = trim( $draft['label'] ?? '' ); if ( '' === $name ) { $name = 'WordPress ' . ( $draft['reference_type'] ?? 'page' ) . ' ' . ( $draft['reference_id'] ?? '' ); }
        $input = [ 'name' => $name, 'page_type' => $page_type, 'definition' => [ 'version' => 1, 'fields' => $fields ], 'mapping' => [ 'version' => 1, 'fields' => $mapping ], 'enabled' => true ];
        $valid = Nova_Bridge_Suite_Posting_Protocol::validate( $input, 'PublishingTemplateInput' );
        return is_wp_error( $valid ) ? $valid : $input;
    }

    /** A content-driven article copies the complete body before applying local element rules. */
    private static function article_template( array $draft ) {
        $description = self::destination_description( $draft ); if ( is_wp_error( $description ) ) { return $description; }
        $sources = [ $draft['article']['target'] . '/innerHTML' => 'content', '/title' => 'h1', '/native_post/title' => 'h1', '/native_post/excerpt' => 'meta_description', '/native_post/featured_image' => 'image_url' ];
        foreach ( $draft['seo_fields'] ?? [] as $path => $field ) { $sources[$path] = 'title' === $field['field'] ? 'title' : 'meta_description'; }
        foreach ( $draft['article']['sources'] ?? [] as $path => $source ) {
            if ( ( $draft['fields'][$path]['mode'] ?? '' ) !== 'adapt' ) { return self::error( 'article_source', 'An article source refers to an unselected destination.' ); }
            $sources[$path] = $source;
        }
        $fields = []; $mapping = []; $known = array_column( $description['fields'], null, 'id' ); $stock = self::source_fields();
        foreach ( $draft['fields'] as $path => $field ) {
            if ( 'adapt' !== $field['mode'] ) { continue; }
            if ( ! isset( $sources[$path] ) ) { return self::error( 'article_source', 'The article layout contains a destination without a complete source binding.' ); }
            $id = self::field_id( $path );
            $source_type = $stock[$sources[$path]]['type'] ?? '';
            $target_type = $known[$id]['value_type'];
            $compatible = $source_type === $target_type || ( 'url' === $target_type && in_array( $sources[$path], [ 'image_url', 'url' ], true ) ) || ( 'email' === $target_type && 'text' === $source_type );
            if ( ! $compatible ) { return self::error( 'article_source_type', 'Choose a NOVA source with the same content type as ' . $known[$id]['label'] . '.' ); }
            $fields[] = [ 'id' => $id, 'label' => $known[$id]['label'], 'kind' => $source_type, 'required' => $known[$id]['required'] ];
            $mapping[] = [ 'field_id' => $id, 'source_field' => $sources[$path] ];
        }
        $input = [ 'name' => $description['name'], 'page_type' => $description['page_type'], 'definition' => [ 'version' => 1, 'fields' => $fields ], 'mapping' => [ 'version' => 1, 'fields' => $mapping ], 'enabled' => true ];
        $valid = Nova_Bridge_Suite_Posting_Protocol::validate( $input, 'PublishingTemplateInput' );
        return is_wp_error( $valid ) ? $valid : $input;
    }

    public static function prepare( array $draft, array $source = [] ) {
        $input = self::template_input( $draft ); if ( is_wp_error( $input ) ) { return $input; }
        return [ 'template' => $input, 'warnings' => self::warnings( $draft ) ];
    }

    public static function warnings( array $draft ): array {
        if ( isset( $draft['article'] ) ) { return [ 'The complete article content and native heading are copied directly from NOVA. WordPress applies the saved element rules locally.' ]; }
        if ( self::is_destination_draft( $draft ) ) { return [ 'V3 uses field purposes and instructions to select existing source text. Plain-text fields can also allow new wording when suitable source wording is missing. The whole template uses fitting; existing source selections become preferences rather than exact copy bindings.', 'Only existing scalar destinations and fixed groups are supported. Required missing values or impossible constraints block fitting; optional missing values preserve the existing field.' ]; }
        $warnings = [ 'V1 copies the selected delivery fields directly, including supported nested targets. No LLM fitting is requested. Adding field or template instructions selects V3 on the next synchronization.' ];
        if ( ! empty( $draft['skipped_sources'] ) ) { $warnings[] = 'Skipped sources are omitted from this publishing mapping. NOVA may still deliver them; their generation is unchanged.'; }
        return $warnings;
    }

    /** Used by local diagnostics only; never sent to NOVA. */
    public static function policy( array $draft ): array { return $draft; }
}

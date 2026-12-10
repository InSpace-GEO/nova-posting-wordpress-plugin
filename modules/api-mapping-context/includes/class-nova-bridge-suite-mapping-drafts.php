<?php
/** Local mapping drafts. No publishing, remote synchronization or activation. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once dirname( __DIR__, 2 ) . '/posting-service/includes/class-nova-wordpress-environment.php';
require_once __DIR__ . '/class-nova-wordpress-atomic-option.php';

final class Nova_Bridge_Suite_Mapping_Drafts {

    private const MAX_BYTES = 262144;
    private const OPTION_PREFIX = 'nova_mapping_draft_';

    public static function bootstrap(): void {
        add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ], 1002 );
    }

    public static function register_routes(): void {
        register_rest_route( 'nova-bridge/v1', '/mapping/catalog', [ 'methods' => 'GET', 'callback' => [ __CLASS__, 'catalog_response' ], 'permission_callback' => [ __CLASS__, 'can_admin' ] ] );
        register_rest_route( 'nova-bridge/v1', '/mapping/draft', [
            [ 'methods' => 'GET', 'callback' => [ __CLASS__, 'get_response' ], 'permission_callback' => [ __CLASS__, 'can_admin' ] ],
            [ 'methods' => 'POST', 'callback' => [ __CLASS__, 'save_response' ], 'permission_callback' => [ __CLASS__, 'can_admin' ] ],
        ] );
    }

    public static function can_admin() {
        return current_user_can( 'manage_options' ) ? true : self::error( 'forbidden', 'Administrator access is required.', is_user_logged_in() ? 403 : 401 );
    }

    private static function error( string $code, string $message, int $status = 400 ): WP_Error {
        return new WP_Error( 'nova_mapping_draft_' . $code, $message, [ 'status' => $status ] );
    }

    private static function response( array $data ) {
        $response = rest_ensure_response( $data );
        $response->header( 'Cache-Control', 'private, no-store' );
        return $response;
    }

    public static function catalog_response( $request ) {
        $permission = self::can_admin();
        if ( is_wp_error( $permission ) ) { return $permission; }
        $mode = $request->get_param( 'mode' ) ?: 'destination';
        if ( ! in_array( $mode, [ 'destination', 'preview', 'nova' ], true ) ) { return self::error( 'mode', 'Choose destination, preview or nova catalog mode.' ); }
        return self::response( self::catalog( $mode ) );
    }

    /** A trusted server adapter supplies this normalized shape, not an assumed NOVA HTTP envelope. */
    public static function catalog( string $mode ): array {
        if ( 'destination' === $mode ) {
            return [ 'origin' => 'destination', 'templates' => [ [ 'id' => 'local-destination', 'revision' => '1', 'label' => 'Destination template description', 'family' => 'page', 'authoring_notes' => '', 'fields' => [], 'groups' => [], 'protected_slots' => [] ] ], 'api_available' => false, 'message' => 'Describe existing template destinations locally. This description is not a deployed posting-service API contract.' ];
        }
        if ( 'preview' === $mode ) { return self::preview_catalog(); }
        $unavailable = [ 'origin' => 'unavailable', 'templates' => [], 'message' => 'NOVA catalog is not connected. Existing drafts remain local and editable.' ];
        $value = apply_filters( 'nova_bridge_mapping_catalog', [ 'templates' => [] ] );
        if ( ! is_array( $value ) || ! isset( $value['templates'] ) || ! is_array( $value['templates'] ) || ! $value['templates'] || count( $value['templates'] ) > 100 ) { return $unavailable; }
        $templates = []; $identities = [];
        foreach ( $value['templates'] as $template ) {
            $normalized = self::normalize_template( $template );
            if ( false === $normalized ) { $unavailable['message'] = 'The NOVA catalog adapter returned an unsupported normalized catalog. Existing drafts are retained.'; return $unavailable; }
            $identity = wp_json_encode( [ $normalized['id'], $normalized['revision'] ] );
            if ( isset( $identities[ $identity ] ) ) { return $unavailable; }
            $identities[ $identity ] = true;
            $templates[] = $normalized;
        }
        return [ 'origin' => 'nova', 'templates' => $templates, 'api_available' => $value['api_available'] ?? true, 'message' => self::text( $value['message'] ?? '', 1000, false ) ? $value['message'] : 'Catalog supplied by the installed NOVA adapter. Saving here creates a local draft only.' ];
    }

    private static function text( $value, int $max, bool $empty = true ): bool {
        return is_string( $value ) && strlen( $value ) <= $max && ( $empty || '' !== trim( $value ) ) && 1 === preg_match( '//u', $value ) && false === strpos( $value, "\0" );
    }

    private static function source_path( $value ): bool {
        return is_string( $value ) && 1 === preg_match( '/^[a-z][a-z0-9_]{1,63}(?:\[\]\.[a-z][a-z0-9_]{1,63})?$/D', $value );
    }

    private static function key( $value ): bool {
        return is_string( $value ) && 1 === preg_match( '/^[a-z][a-z0-9_]{1,63}$/D', $value );
    }

    private static function uuid( $value ): bool {
        return is_string( $value ) && 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $value );
    }

    private static function list_array( $value ): bool {
        return is_array( $value ) && ( [] === $value || array_keys( $value ) === range( 0, count( $value ) - 1 ) );
    }

    public static function normalize_description( $value ) {
        if ( ! is_array( $value ) || array_diff( array_keys( $value ), [ 'label', 'purpose', 'value_type', 'constraints' ] ) || ! self::text( $value['label'] ?? null, 200, false ) || ! self::text( $value['purpose'] ?? '', 2000 ) || ! in_array( $value['value_type'] ?? null, [ 'text', 'rich_text', 'url', 'email', 'image', 'list', 'link', 'repeatable' ], true ) ) { return self::error( 'description', 'Describe the destination with a label, supported value type and optional purpose.' ); }
        $constraints = $value['constraints'] ?? [];
        if ( ! is_array( $constraints ) || array_diff( array_keys( $constraints ), [ 'max_length', 'min_items', 'max_items' ] ) ) { return self::error( 'constraints', 'Use only supported destination length and item constraints.' ); }
        foreach ( $constraints as $key => $limit ) {
            $minimum = 'max_length' === $key ? 1 : 0; $maximum = 'max_length' === $key ? 100000 : 500;
            if ( ( 'max_length' === $key && ! in_array( $value['value_type'], [ 'text', 'rich_text', 'url', 'email' ], true ) ) || ( 'max_length' !== $key && ! in_array( $value['value_type'], [ 'list', 'repeatable' ], true ) ) ) { return self::error( 'constraints', 'Length limits apply to scalar text; item limits apply to list destinations.' ); }
            if ( ! is_int( $limit ) || $limit < $minimum || $limit > $maximum ) { return self::error( 'constraints', 'Destination constraints must be bounded integer counts.' ); }
        }
        if ( isset( $constraints['max_items'] ) && $constraints['max_items'] < ( $constraints['min_items'] ?? 0 ) ) { return self::error( 'constraints', 'Maximum item count cannot be lower than minimum item count.' ); }
        $label = sanitize_text_field( $value['label'] );
        if ( '' === trim( $label ) ) { return self::error( 'description', 'The destination label cannot be empty.' ); }
        return [ 'label' => $label, 'purpose' => $value['purpose'] ?? '', 'value_type' => $value['value_type'], 'constraints' => $constraints ];
    }

    private static function normalize_template( $input ) {
        if ( ! is_array( $input ) ) { return false; }
        foreach ( [ 'id', 'revision', 'label', 'family' ] as $key ) { if ( ! self::text( $input[ $key ] ?? null, 200, false ) ) { return false; } }
        foreach ( [ 'fields', 'groups', 'protected_slots' ] as $key ) { if ( ! isset( $input[ $key ] ) || ! is_array( $input[ $key ] ) ) { return false; } }
        if ( count( $input['fields'] ) > 144 || count( $input['groups'] ) > 8 || count( $input['protected_slots'] ) > 16 ) { return false; }
        $result = array_intersect_key( $input, array_flip( [ 'id', 'revision', 'label', 'family' ] ) );
        if ( ! self::text( $input['authoring_notes'] ?? '', 8000 ) ) { return false; }
        $result['authoring_notes'] = $input['authoring_notes'] ?? '';
        $result['fields'] = []; $result['groups'] = []; $result['protected_slots'] = []; $sources = []; $groups = [];
        foreach ( $input['fields'] as $field ) {
            if ( ! is_array( $field ) || ! self::source_path( $field['source_path'] ?? null ) || ! self::text( $field['label'] ?? null, 200, false ) || ! in_array( $field['type'] ?? null, [ 'text', 'heading', 'rich_text', 'plain_text', 'list', 'image', 'link', 'meta' ], true ) || isset( $sources[ $field['source_path'] ] ) ) { return false; }
            $sources[ $field['source_path'] ] = true;
            $result['fields'][] = array_intersect_key( $field, array_flip( [ 'source_path', 'label', 'type' ] ) );
        }
        foreach ( $input['groups'] as $group ) {
            if ( ! is_array( $group ) || ! self::key( $group['key'] ?? null ) || isset( $groups[ $group['key'] ] ) || isset( $sources[ $group['key'] ] ) || ! self::text( $group['label'] ?? null, 200, false ) || ! is_int( $group['min'] ?? null ) || ! is_int( $group['max'] ?? null ) || $group['min'] < 0 || $group['max'] < $group['min'] || $group['max'] > 12 || ! is_array( $group['member_keys'] ?? null ) || ! $group['member_keys'] || count( $group['member_keys'] ) > 48 ) { return false; }
            $members = [];
            foreach ( $group['member_keys'] as $member ) {
                if ( ! self::key( $member ) || isset( $members[ $member ] ) || ! isset( $sources[ $group['key'] . '[].' . $member ] ) ) { return false; }
                $members[ $member ] = true;
            }
            $groups[ $group['key'] ] = $members;
            $result['groups'][] = [ 'key' => $group['key'], 'label' => $group['label'], 'min' => $group['min'], 'max' => $group['max'], 'member_keys' => array_keys( $members ) ];
        }
        foreach ( array_keys( $sources ) as $source ) {
            if ( false !== strpos( $source, '[].' ) ) { list( $group, $member ) = explode( '[].', $source, 2 ); if ( ! isset( $groups[ $group ][ $member ] ) ) { return false; } }
        }
        $protected = [];
        foreach ( $input['protected_slots'] as $slot ) {
            if ( ! is_array( $slot ) || ! self::key( $slot['key'] ?? null ) || ! self::text( $slot['label'] ?? null, 200, false ) || isset( $protected[ $slot['key'] ] ) || isset( $sources[ $slot['key'] ] ) || isset( $groups[ $slot['key'] ] ) ) { return false; }
            $protected[ $slot['key'] ] = true;
            $result['protected_slots'][] = [ 'key' => $slot['key'], 'label' => $slot['label'] ];
        }
        return $result;
    }

    private static function preview_catalog(): array {
        $common = [ 'page_heading' => [ 'Page heading', 'heading' ], 'summary' => [ 'Summary', 'rich_text' ], 'body' => [ 'Body', 'rich_text' ], 'bullets' => [ 'Bullets', 'list' ], 'hero_image' => [ 'Hero image', 'image' ], 'cta' => [ 'Call to action', 'link' ], 'seo_title' => [ 'SEO title', 'meta' ], 'seo_description' => [ 'SEO description', 'meta' ], 'slug' => [ 'Slug', 'meta' ] ];
        $families = [ 'informative' => [ 'sections', 'section', 0, 12, 'faq_block' ], 'category' => [ 'items', 'item', 0, 12, 'filters_block' ], 'service' => [ 'steps', 'step', 2, 6, 'faq_block' ] ];
        $templates = [];
        foreach ( $families as $family => $spec ) {
            $fields = [];
            foreach ( $common as $key => $details ) { $fields[] = [ 'source_path' => $key, 'label' => $details[0], 'type' => $details[1] ]; }
            $members = [ $spec[1] . '_heading', $spec[1] . '_body' ];
            $fields[] = [ 'source_path' => $spec[0] . '[].' . $members[0], 'label' => ucfirst( $spec[1] ) . ' heading', 'type' => 'heading' ];
            $fields[] = [ 'source_path' => $spec[0] . '[].' . $members[1], 'label' => ucfirst( $spec[1] ) . ' body', 'type' => 'rich_text' ];
            $templates[] = [ 'id' => 'preview-' . $family, 'revision' => 'preview-1', 'label' => ucfirst( $family ) . ' (local preview)', 'family' => $family, 'fields' => $fields, 'groups' => [ [ 'key' => $spec[0], 'label' => ucfirst( $spec[0] ), 'min' => $spec[2], 'max' => $spec[3], 'member_keys' => $members ] ], 'protected_slots' => [ [ 'key' => $spec[4], 'label' => 'faq_block' === $spec[4] ? 'FAQ block' : 'Filters block' ] ] ];
        }
        return [ 'origin' => 'preview', 'templates' => $templates, 'message' => 'Illustrative local preview based on the handover. IDs and displayed field types are not a canonical NOVA API contract. Nothing is synchronized or activated.' ];
    }

    private static function reference( array $input ) {
        $type = $input['reference_type'] ?? null; $id = $input['reference_id'] ?? null;
        if ( ! in_array( $type, [ 'post', 'term' ], true ) || ! ( is_int( $id ) || ( is_string( $id ) && ctype_digit( $id ) ) ) || (int) $id < 1 || ! self::text( $input['signature'] ?? null, 128, false ) ) { return self::error( 'reference', 'Supply a concrete reference and layout signature.' ); }
        $entity = Nova_Bridge_Suite_Strategy::entity( $type, (int) $id );
        if ( ! $entity ) { return self::error( 'reference', 'This reference is unavailable or cannot be edited.', 404 ); }
        $fingerprint = Nova_Bridge_Suite_Strategy::fingerprint( $entity );
        return [ 'entity' => $entity, 'signature' => $fingerprint['signature'], 'native_template' => $fingerprint['template'] ?? '', 'requested_signature' => $input['signature'] ];
    }

    private static function option_name( array $reference ): string {
        // Keep the previous draft discoverable when this reference's structure changes.
        return Nova_WordPress_Environment::key( self::OPTION_PREFIX . hash( 'sha256', $reference['entity']['reference_type'] . ':' . $reference['entity']['reference_id'] ) );
    }

    private static function stored( string $name ): array {
        $stored = Nova_WordPress_Atomic_Option::read( $name );
        if ( false === $stored ) { return [ 'error' => self::error( 'storage_unavailable', 'Local draft storage is temporarily unavailable. No changes were saved.', 500 ) ]; }
        $value = $stored['value'] ?? null;
        return [ 'fingerprint' => $stored['fingerprint'] ?? null, 'draft' => is_array( $value ) ? $value : null ];
    }

    private static function store( string $name, ?string $fingerprint, array $draft ) {
        $changed = Nova_WordPress_Atomic_Option::write( $name, $fingerprint, maybe_serialize( $draft ), true );
        if ( false === $changed ) { return self::error( 'storage_unavailable', 'Local draft storage is temporarily unavailable. No changes were saved.', 500 ); }
        if ( 1 !== $changed ) { return self::error( 'conflict', 'This draft changed elsewhere. Reload and reconcile your changes; nothing was overwritten.', 409 ); }
        return true;
    }

    public static function get_response( $request ) {
        $permission = self::can_admin();
        if ( is_wp_error( $permission ) ) { return $permission; }
        $reference = self::reference( [ 'reference_type' => $request->get_param( 'reference_type' ), 'reference_id' => $request->get_param( 'reference_id' ), 'signature' => $request->get_param( 'signature' ) ] );
        if ( is_wp_error( $reference ) ) { return $reference; }
        $stored = self::stored( self::option_name( $reference ) );
        if ( isset( $stored['error'] ) ) { return $stored['error']; }
        $mode = $request->get_param( 'mode' ) ?: ( $stored['draft']['catalog_mode'] ?? 'destination' );
        if ( ! in_array( $mode, [ 'destination', 'preview', 'nova' ], true ) ) { return self::error( 'mode', 'Choose destination, preview or nova catalog mode.' ); }
        return self::draft_response( $stored['draft'], $reference, self::catalog( $mode ) );
    }

    /** Synchronization reads the captured revision even when its authoring example no longer exists. */
    public static function saved_creation( string $type, int $id, string $expected_revision ) {
        if ( ! in_array( $type, [ 'post', 'term' ], true ) || $id < 1 || ! self::text( $expected_revision, 100 ) ) { return self::error( 'reference', 'Supply a concrete saved mapping reference and revision.' ); }
        $stored = self::stored( Nova_WordPress_Environment::key( self::OPTION_PREFIX . hash( 'sha256', $type . ':' . $id ) ) );
        if ( isset( $stored['error'] ) ) { return $stored['error']; }
        $draft = $stored['draft'];
        if ( ! $draft || 'create' !== ( $draft['routing']['operation'] ?? '' ) ) { return null; }
        if ( ( $draft['revision'] ?? '' ) !== $expected_revision ) { return self::error( 'conflict', 'This saved creation mapping changed. Reload its current revision before synchronization.', 409 ); }
        return $draft;
    }

    private static function descriptor( string $path, array $field, array $reference ): array {
        $result = [ 'path' => $path, 'reference_type' => $reference['entity']['reference_type'], 'reference_id' => $reference['entity']['reference_id'], 'signature' => $reference['signature'] ];
        foreach ( [ 'route', 'transport', 'request_path', 'builder', 'write_mode', 'acf_key', 'binding', 'source', 'parent_path', 'element', 'logical_field', 'label', 'type', 'format', 'native_description' ] as $key ) {
            if ( isset( $field[ $key ] ) && self::text( $field[ $key ], 'native_description' === $key ? 8000 : 2000 ) ) { $result[ $key ] = $field[ $key ]; }
        }
        if ( isset( $field['selector_data'] ) && is_array( $field['selector_data'] ) && strlen( (string) wp_json_encode( $field['selector_data'] ) ) <= 8192 ) { $result['selector_data'] = $field['selector_data']; }
        return $result;
    }

    private static function exact_template( array $catalog, array $identity ) {
        foreach ( $catalog['templates'] as $template ) { if ( $template['id'] === $identity['id'] && $template['revision'] === $identity['revision'] ) { return $template; } }
        return null;
    }

    public static function save_response( $request ) {
        $permission = self::can_admin();
        if ( is_wp_error( $permission ) ) { return $permission; }
        if ( strlen( (string) $request->get_body() ) > self::MAX_BYTES ) { return self::error( 'size', 'The draft exceeds 256 KiB.' ); }
        $input = $request->get_json_params();
        if ( ! is_array( $input ) || ! self::text( $input['expected_revision'] ?? null, 100 ) ) { return self::error( 'revision', 'Supply expected_revision; use an empty string for a new draft.' ); }
        $reference = self::reference( $input );
        if ( is_wp_error( $reference ) ) { return $reference; }
        if ( $reference['signature'] !== $reference['requested_signature'] ) { return self::error( 'reference_changed', 'The reference layout changed. Your saved draft is retained; refresh and reconcile it before saving.', 409 ); }
        $name = self::option_name( $reference ); $stored = self::stored( $name );
        if ( isset( $stored['error'] ) ) { return $stored['error']; }
        $previous = $stored['draft'];
        if ( ( $previous['revision'] ?? '' ) !== $input['expected_revision'] || ( null !== $stored['fingerprint'] && null === $previous ) ) { return self::error( 'conflict', 'This draft changed elsewhere. Reload and reconcile your changes; nothing was overwritten.', 409 ); }
        if ( $previous && $previous['signature'] !== $reference['signature'] && true !== ( $input['confirm_reference_change'] ?? false ) ) { return self::error( 'reference_changed', 'The saved draft belongs to an earlier layout. Review all targets and confirm the reference change before saving.', 409 ); }
        if ( ! in_array( $input['catalog_mode'] ?? null, [ 'destination', 'preview', 'nova' ], true ) || ! is_array( $input['template'] ?? null ) || ! self::text( $input['template']['id'] ?? null, 200, false ) || ! self::text( $input['template']['revision'] ?? null, 200, false ) ) { return self::error( 'template', 'Choose an exact template and catalog mode.' ); }
        if ( 'destination' === $input['catalog_mode'] && ( 'local-destination' !== $input['template']['id'] || '1' !== $input['template']['revision'] ) ) { return self::error( 'template', 'Destination preparation uses the local description template.' ); }
        $catalog = self::catalog( $input['catalog_mode'] );
        $identity = [ 'id' => $input['template']['id'], 'revision' => $input['template']['revision'] ];
        $template = self::exact_template( $catalog, $identity );
        if ( ! $template && ( ! $previous || $previous['template'] !== $identity || $previous['catalog_mode'] !== $input['catalog_mode'] ) ) { return self::error( 'catalog_unavailable', 'That exact template revision is unavailable. Reconnect the catalog or choose an explicit local preview before creating a draft.', 409 ); }
        foreach ( [ 'label' => 200, 'guidance' => 8000 ] as $key => $limit ) { if ( ! self::text( $input[ $key ] ?? '', $limit ) ) { return self::error( 'text', 'The draft label or instructions are invalid; layout instructions allow at most 8000 UTF-8 bytes.' ); } }
        $input['guidance_mode'] = $input['guidance_mode'] ?? ( '' === ( $input['guidance'] ?? '' ) ? 'inherit' : 'set' );
        if ( ! in_array( $input['guidance_mode'], [ 'inherit', 'set', 'clear' ], true ) || ( 'set' === $input['guidance_mode'] && '' === trim( $input['guidance'] ?? '' ) ) ) { return self::error( 'guidance_mode', 'Choose inherited instructions, nonempty replacement instructions or explicit clearing.' ); }
        $input['profile_page_type'] = $input['profile_page_type'] ?? $previous['profile_page_type'] ?? $template['family'] ?? 'page';
        if ( ! self::text( $input['profile_page_type'], 200, false ) || ! preg_match( '/^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/D', $input['profile_page_type'] ) ) { return self::error( 'page_type', 'Publishing page type must use lowercase letters, digits and single hyphens.' ); }
        // A contract migration must not erase inherited human rules with an empty new catalog.
        if ( $previous && $previous['template'] !== $identity && 'inherit' === $input['guidance_mode'] && ! empty( $previous['catalog_snapshot']['authoring_notes'] ) ) {
            $input['guidance'] = $previous['catalog_snapshot']['authoring_notes']; $input['guidance_mode'] = 'set';
        }
        $inventory = array_column( Nova_Bridge_Suite_Strategy::field_inventory( $reference['entity'] ), null, 'path' );
        $draft = self::validate_draft( $input, $previous, $reference, $inventory, $template );
        if ( is_wp_error( $draft ) ) { return $draft; }
        $draft['revision'] = wp_generate_uuid4();
        $draft['updated_at'] = gmdate( 'c' );
        $draft['status'] = 'nova' === $input['catalog_mode'] ? 'awaiting_backend' : 'local_draft';
        $draft['warnings'] = self::warnings( $draft, $reference, $inventory, $template );
        if ( strlen( (string) wp_json_encode( $draft ) ) > self::MAX_BYTES ) { return self::error( 'size', 'The normalized draft exceeds 256 KiB.' ); }
        if ( 'create' === $draft['routing']['operation'] ) {
            // Capture server-owned native structure once for this revision. Deliveries never read the example page.
            if ( ! class_exists( 'Nova_Bridge_Suite_Stored_Layout' ) ) { return self::error( 'stored_layout_unavailable', 'Stored layout creation is unavailable. No changes were saved.', 503 ); }
            $layout = Nova_Bridge_Suite_Stored_Layout::capture( $draft );
            if ( is_wp_error( $layout ) ) { return $layout; }
            $draft['stored_layout'] = $layout;
            if ( strlen( (string) wp_json_encode( $draft ) ) > 524288 ) { return self::error( 'size', 'The stored layout and mapping exceed the 512 KiB creation limit. No changes were saved.' ); }
        }
        $saved = self::store( $name, $stored['fingerprint'], $draft );
        if ( is_wp_error( $saved ) ) { return $saved; }
        return self::draft_response( $draft, $reference, $catalog );
    }

    private static function validate_draft( array $input, $previous, array $reference, array $inventory, $template ) {
        $fields = $input['fields'] ?? []; $skips = $input['skipped_sources'] ?? []; $repeats = $input['repeat_slots'] ?? []; $routing = $input['routing'] ?? []; $destinations = $input['destination_groups'] ?? [];
        if ( 'clone' === ( $routing['operation'] ?? null ) ) { return self::error( 'operation_retired', 'Select an existing-item update or create a saved layout. This mapping still requests a live page copy.', 409 ); }
        if ( ! is_array( $fields ) || count( $fields ) > 500 || ! is_array( $skips ) || count( $skips ) > 144 || ! is_array( $repeats ) || count( $repeats ) > 8 || ! is_array( $routing ) || ! in_array( $routing['operation'] ?? null, [ 'update', 'create' ], true ) || ! self::text( $routing['locale'] ?? '', 64 ) || ( '' !== ( $routing['locale'] ?? '' ) && ! preg_match( '/^[A-Za-z0-9_-]+$/D', $routing['locale'] ) ) ) { return self::error( 'shape', 'Supply bounded fields, skipped sources, fixed repeat slots and valid routing.' ); }
        if ( 'term' === $reference['entity']['reference_type'] && 'update' !== $routing['operation'] ) { return self::error( 'routing', 'Category references support update drafts only. Use a category recipe to create categories.' ); }
        $publication = $routing['publication'] ?? ( 'update' === $routing['operation'] ? 'preserve' : 'draft' );
        if ( ! in_array( $publication, [ 'preserve', 'publish', 'draft' ], true ) ) { return self::error( 'routing', 'Choose a valid publication policy.' ); }
        if ( 'create' === $routing['operation'] && 'preserve' === $publication ) { $publication = 'draft'; }
        // Instructions are bounded plain text; literal markup examples must survive for the adapter.
        $draft = [ 'schema_version' => 1, 'signature' => $reference['signature'], 'reference_type' => $reference['entity']['reference_type'], 'reference_id' => $reference['entity']['reference_id'], 'template' => [ 'id' => $input['template']['id'], 'revision' => $input['template']['revision'] ], 'catalog_mode' => $input['catalog_mode'], 'label' => sanitize_text_field( $input['label'] ?? '' ), 'guidance' => $input['guidance'] ?? '', 'fields' => [], 'skipped_sources' => [], 'repeat_slots' => [], 'routing' => [ 'operation' => $routing['operation'], 'locale' => $routing['locale'] ?? '' ], 'target_descriptors' => [] ];
        // An explicit switch retains historical source bindings for review; it never converts them.
        $snapshot = 'destination' === $input['catalog_mode'] ? ( $previous['catalog_snapshot'] ?? $template ) : ( $template ?: ( $previous['catalog_snapshot'] ?? null ) );
        $draft['guidance_mode'] = $input['guidance_mode'];
        $draft['profile_page_type'] = $input['profile_page_type'];
        $draft['catalog_snapshot'] = $snapshot;
        $draft['routing']['post_type'] = $reference['entity']['post_type'];
        $draft['routing']['publication'] = $publication;
        $draft['routing']['native_template'] = $reference['native_template'];
        // A cached definition is only an editing aid; warnings still report the live catalog unavailable.
        $known_sources = $snapshot ? array_column( $snapshot['fields'], null, 'source_path' ) : [];
        if ( ! $snapshot ) {
            foreach ( $previous['fields'] ?? [] as $old ) { if ( ! empty( $old['source_path'] ) ) { $known_sources[ $old['source_path'] ] = true; } }
            foreach ( $previous['skipped_sources'] ?? [] as $old ) { $known_sources[ $old['source_path'] ] = true; }
            foreach ( $previous['repeat_slots'] ?? [] as $group_key => $slots ) { foreach ( $slots as $slot ) { foreach ( $slot['targets'] as $member => $path ) { $known_sources[ $group_key . '[].' . $member ] = true; } } }
        }
        $discarded = [];
        if ( ! is_array( $input['discard_stale_targets'] ?? [] ) || count( $input['discard_stale_targets'] ?? [] ) > 500 ) { return self::error( 'stale_discard', 'Supply a bounded list of explicitly discarded stale targets.' ); }
        foreach ( $input['discard_stale_targets'] ?? [] as $path ) {
            if ( ! Nova_Bridge_Suite_Strategy::valid_pointer( $path ) || ! isset( $previous['target_descriptors'][ $path ] ) || isset( $inventory[ $path ] ) ) { return self::error( 'stale_discard', 'Only a previously saved target missing from the current inventory can be explicitly discarded.' ); }
            $discarded[ $path ] = true;
        }
        $used_sources = []; $used_targets = []; $protected = []; $protected_slots = [];
        $known_protected = $snapshot ? array_column( $snapshot['protected_slots'], null, 'key' ) : [];
        foreach ( $fields as $path => $field ) {
            if ( ! Nova_Bridge_Suite_Strategy::valid_pointer( $path ) || ! is_array( $field ) || ! in_array( $field['mode'] ?? null, [ 'adapt', 'mapped', 'leave_empty', 'protected' ], true ) || ! self::text( $field['instructions'] ?? '', 8000 ) ) { return self::error( 'field', 'A selected field has an invalid path, mode or instructions.' ); }
            $source = $field['source_path'] ?? '';
            if ( isset( $discarded[ $path ] ) ) { return self::error( 'stale_discard', 'A target cannot be retained and explicitly discarded in the same draft.' ); }
            $description = null;
            if ( 'adapt' === $field['mode'] ) {
                if ( 'destination' !== $input['catalog_mode'] || '' !== $source ) { return self::error( 'source', 'Adapted destinations use no stock source and belong to destination preparation.' ); }
                $description = self::normalize_description( $field['description'] ?? null );
                if ( is_wp_error( $description ) ) { return $description; }
            }
            if ( 'mapped' === $field['mode'] ) {
                if ( ! self::source_path( $source ) || ( null !== $known_sources && ! isset( $known_sources[ $source ] ) ) ) { return self::error( 'source', 'A mapping uses a source absent from the exact selected template revision.' ); }
                if ( false !== strpos( $source, '[].' ) ) { return self::error( 'repeat_source', 'Map repeat-member sources through ordered fixed existing slots, not an individual field mapping.' ); }
                $used_sources[ $source ] = true;
            } elseif ( '' !== $source ) { return self::error( 'source', 'Protected and omitted fields must not have generated source paths.' ); }
            $old = $previous['fields'][ $path ] ?? null;
            if ( ! isset( $inventory[ $path ] ) ) {
                if ( ! $old || $old['mode'] !== $field['mode'] || $old['source_path'] !== $source ) { return self::error( 'stale_target', 'A target is no longer discovered. Its saved selection must be retained until the reference is reconciled.', 409 ); }
                $descriptor = $previous['target_descriptors'][ $path ] ?? [ 'path' => $path ];
            } else {
                if ( 'mapped' === $field['mode'] && empty( $inventory[ $path ]['writable'] ) && ( ! $old || $old['mode'] !== 'mapped' || $old['source_path'] !== $source ) ) { return self::error( 'unwritable', 'This target has no discovered writer. Choose a supported target.' ); }
                $descriptor = self::descriptor( $path, $inventory[ $path ], $reference );
            }
            $draft['fields'][ $path ] = [ 'mode' => $field['mode'], 'source_path' => $source, 'instructions' => $field['instructions'] ?? '', 'binding' => $descriptor['binding'] ?? '' ];
            if ( null !== $description ) { $draft['fields'][ $path ]['description'] = $description; }
            if ( isset( $field['copy_if_missing'] ) ) {
                if ( ! is_bool( $field['copy_if_missing'] ) || ( $field['copy_if_missing'] && ( 'adapt' !== $field['mode'] || 'text' !== ( $description['value_type'] ?? '' ) ) ) ) { return self::error( 'field', 'Only adapted plain-text fields can allow new wording.' ); }
                if ( $field['copy_if_missing'] ) { $draft['fields'][$path]['copy_if_missing'] = true; }
            }
            $protected_slot = $field['protected_slot'] ?? '';
            $retained_guard = $previous['fields'][ $path ] ?? null;
            $retained_slot = $retained_guard && 'protected' === ( $retained_guard['mode'] ?? '' ) && $protected_slot === ( $retained_guard['protected_slot'] ?? null );
            if ( ! is_string( $protected_slot ) || ( '' !== $protected_slot && ( 'protected' !== $field['mode'] || ( ! isset( $known_protected[ $protected_slot ] ) && ! $retained_slot ) || isset( $protected_slots[ $protected_slot ] ) ) ) ) { return self::error( 'protected_slot', 'Each selected protected region must bind one native target. Historical guard labels may be retained locally.' ); }
            if ( array_key_exists( 'required', $field ) && ! is_bool( $field['required'] ) ) { return self::error( 'required', 'Required must be a boolean.' ); }
            $draft['fields'][ $path ]['required'] = true === ( $field['required'] ?? false );
            if ( '' !== $protected_slot ) { $draft['fields'][ $path ]['protected_slot'] = $protected_slot; $protected_slots[ $protected_slot ] = true; }
            $draft['target_descriptors'][ $path ] = $descriptor;
            $used_targets[ $path ] = true;
            if ( 'protected' === $field['mode'] ) { $protected[] = $path; }
        }
        $adapted = [];
        foreach ( $draft['fields'] as $path => $field ) {
            if ( 'adapt' !== $field['mode'] ) { continue; }
            // ponytail: pairwise checks are bounded by 500 destinations; index bindings if that limit grows.
            foreach ( $adapted as $other ) { if ( self::overlaps( $other, $draft['target_descriptors'][ $path ] ) ) { return self::error( 'destination_overlap', 'Two destination descriptions address the same native field or overlapping region. Select one destination.' ); } }
            $adapted[] = $draft['target_descriptors'][ $path ];
        }
        foreach ( $previous['fields'] ?? [] as $path => $field ) {
            if ( ! isset( $inventory[ $path ] ) && ! isset( $draft['fields'][ $path ] ) && ! isset( $discarded[ $path ] ) ) { return self::error( 'stale_drop', 'A missing saved target was removed from this request. Its mapping has been retained; reconcile the stale target explicitly.', 409 ); }
        }
        $groups = $snapshot ? array_column( $snapshot['groups'], null, 'key' ) : null;
        $slot_ids = [];
        foreach ( $repeats as $group_key => $slots ) {
            if ( ! self::key( $group_key ) || ! is_array( $slots ) || count( $slots ) > 12 || ( null !== $groups && ! isset( $groups[ $group_key ] ) ) ) { return self::error( 'repeat', 'Use a known repeat group with at most twelve existing slots.' ); }
            $group = $groups[ $group_key ] ?? null;
            if ( $group && count( $slots ) > $group['max'] ) { return self::error( 'repeat_limit', 'The selected repeat group has fewer allowed slots.' ); }
            $draft['repeat_slots'][ $group_key ] = [];
            foreach ( $slots as $ordinal => $slot ) {
                if ( ! is_array( $slot ) || ! is_string( $slot['id'] ?? null ) || ! preg_match( '/^[A-Za-z0-9_-]{1,80}$/D', $slot['id'] ) || isset( $slot_ids[ $slot['id'] ] ) || ! is_array( $slot['targets'] ?? null ) || count( $slot['targets'] ) > 48 ) { return self::error( 'repeat_slot', 'Existing slots need unique stable IDs and a member-target map.' ); }
                $old_slot = self::find_slot( $previous['repeat_slots'][ $group_key ] ?? [], $slot['id'] );
                $catalog_valid = 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $slot['id'] ) && ( $slot['ordinal'] ?? null ) === $ordinal;
                // Retain legacy drafts without silently minting historical structural identities.
                if ( ! $catalog_valid && ( ! $old_slot || ( $old_slot['ordinal'] ?? null ) !== ( $slot['ordinal'] ?? null ) ) ) { return self::error( 'repeat_slot_identity', 'New repeat slots require a lowercase UUID and matching ordinal. Replace legacy slots explicitly.' ); }
                $slot_ids[ $slot['id'] ] = true; $targets = [];
                foreach ( $slot['targets'] as $member => $path ) {
                    $source = $group_key . '[].' . $member;
                    if ( ! self::key( $member ) || ! Nova_Bridge_Suite_Strategy::valid_pointer( $path ) || isset( $used_targets[ $path ] ) || isset( $discarded[ $path ] ) || ( null !== $known_sources && ! isset( $known_sources[ $source ] ) ) ) { return self::error( 'repeat_target', 'Repeat members require distinct known targets and source paths.' ); }
                    if ( ! isset( $inventory[ $path ] ) || empty( $inventory[ $path ]['writable'] ) ) {
                        $old_slot = self::find_slot( $previous['repeat_slots'][ $group_key ] ?? [], $slot['id'] );
                        if ( ! $old_slot || ( $old_slot['targets'][ $member ] ?? null ) !== $path ) { return self::error( 'repeat_target', 'Select an existing writable native target for each repeat member.' ); }
                        $descriptor = $previous['target_descriptors'][ $path ] ?? [ 'path' => $path ];
                    } else { $descriptor = self::descriptor( $path, $inventory[ $path ], $reference ); }
                    $targets[ $member ] = $path; $used_targets[ $path ] = true; $used_sources[ $source ] = true;
                    $draft['target_descriptors'][ $path ] = $descriptor;
                }
                $draft['repeat_slots'][ $group_key ][] = [ 'id' => $slot['id'], 'targets' => $targets ];
                if ( array_key_exists( 'ordinal', $slot ) ) { $draft['repeat_slots'][ $group_key ][ count( $draft['repeat_slots'][ $group_key ] ) - 1 ]['ordinal'] = $slot['ordinal']; }
            }
        }
        foreach ( $previous['repeat_slots'] ?? [] as $group_key => $slots ) {
            foreach ( $slots as $old_slot ) {
                $slot = self::find_slot( $draft['repeat_slots'][ $group_key ] ?? [], $old_slot['id'] );
                foreach ( $old_slot['targets'] as $member => $path ) { if ( ! isset( $inventory[ $path ] ) && ! isset( $discarded[ $path ] ) && ( ! $slot || ( $slot['targets'][ $member ] ?? null ) !== $path ) ) { return self::error( 'stale_drop', 'A missing saved repeat target cannot be silently discarded.', 409 ); } }
            }
        }
        $destination_groups = self::destination_groups( $destinations, $draft, $previous, $inventory, $discarded );
        if ( is_wp_error( $destination_groups ) ) { return $destination_groups; }
        if ( 'destination' === $input['catalog_mode'] || $destination_groups ) { $draft['destination_groups'] = $destination_groups; }
        $seen_skips = [];
        foreach ( $skips as $skip ) {
            if ( ! is_array( $skip ) || ! self::source_path( $skip['source_path'] ?? null ) || ! self::text( $skip['reason'] ?? null, 8000, false ) || isset( $seen_skips[ $skip['source_path'] ] ) || isset( $used_sources[ $skip['source_path'] ] ) || ( null !== $known_sources && ! isset( $known_sources[ $skip['source_path'] ] ) ) ) { return self::error( 'skip', 'Skipped sources need a unique unmapped source and an explicit reason.' ); }
            $seen_skips[ $skip['source_path'] ] = true;
            $reason = sanitize_textarea_field( $skip['reason'] );
            if ( '' === trim( $reason ) ) { return self::error( 'skip', 'Explain why this NOVA field is skipped.' ); }
            $draft['skipped_sources'][] = [ 'source_path' => $skip['source_path'], 'reason' => $reason ];
        }
        foreach ( $protected as $protected_path ) {
            foreach ( $draft['target_descriptors'] as $path => $descriptor ) {
                $mode = $draft['fields'][ $path ]['mode'] ?? 'mapped';
                $may_write = in_array( $mode, [ 'adapt', 'mapped' ], true ) || ( 'create' === $routing['operation'] && 'leave_empty' === $mode );
                if ( $path === $protected_path || ! $may_write ) { continue; }
                if ( self::overlaps( $draft['target_descriptors'][ $protected_path ], $descriptor ) ) { return self::error( 'protected_overlap', 'A generated target overlaps a protected target or its complete-parent writer. Choose disjoint fields.' ); }
            }
        }
        return $draft;
    }

    private static function destination_groups( $groups, array $draft, $previous, array $inventory, array $discarded ) {
        if ( ! self::list_array( $groups ) || count( $groups ) > 64 || ( $groups && 'destination' !== $draft['catalog_mode'] ) ) { return self::error( 'destination_group', 'Supply bounded fixed destination groups in destination preparation.' ); }
        $result = []; $ids = []; $used = [];
        foreach ( $groups as $group ) {
            if ( ! is_array( $group ) || array_diff( array_keys( $group ), [ 'id', 'label', 'slots' ] ) || ! self::uuid( $group['id'] ?? null ) || isset( $ids[ $group['id'] ] ) || ! self::text( $group['label'] ?? null, 200, false ) || ! self::list_array( $group['slots'] ?? null ) || ! $group['slots'] || count( $group['slots'] ) > 500 ) { return self::error( 'destination_group', 'Fixed groups need unique lowercase UUIDs, labels and existing slots.' ); }
            $label = sanitize_text_field( $group['label'] );
            if ( '' === trim( $label ) ) { return self::error( 'destination_group', 'A fixed group label cannot be empty.' ); }
            $ids[ $group['id'] ] = true; $slots = [];
            foreach ( $group['slots'] as $ordinal => $slot ) {
                if ( ! is_array( $slot ) || array_diff( array_keys( $slot ), [ 'id', 'ordinal', 'fields' ] ) || ! self::uuid( $slot['id'] ?? null ) || isset( $ids[ $slot['id'] ] ) || ( $slot['ordinal'] ?? null ) !== $ordinal || ! self::list_array( $slot['fields'] ?? null ) || ! $slot['fields'] || count( $slot['fields'] ) > 500 ) { return self::error( 'destination_slot', 'Fixed slots need unique lowercase UUIDs, matching ordinals and selected fields.' ); }
                $ids[ $slot['id'] ] = true;
                foreach ( $slot['fields'] as $path ) {
                    if ( ! Nova_Bridge_Suite_Strategy::valid_pointer( $path ) || isset( $used[ $path ] ) || 'adapt' !== ( $draft['fields'][ $path ]['mode'] ?? '' ) || ! in_array( $draft['fields'][ $path ]['description']['value_type'] ?? '', [ 'text', 'rich_text', 'url', 'email' ], true ) || in_array( $inventory[ $path ]['type'] ?? $draft['target_descriptors'][ $path ]['type'] ?? '', [ 'group', 'repeater', 'flexible_content', 'object', 'array', 'link', 'image', 'gallery' ], true ) ) { return self::error( 'destination_target', 'Each fixed slot must describe distinct selected scalar destinations.' ); }
                    $used[ $path ] = true;
                }
                $slots[] = [ 'id' => $slot['id'], 'ordinal' => $ordinal, 'fields' => $slot['fields'] ];
            }
            $result[] = [ 'id' => $group['id'], 'label' => $label, 'slots' => $slots ];
        }
        foreach ( $previous['destination_groups'] ?? [] as $group ) {
            $saved_group = null;
            foreach ( $result as $candidate ) { if ( $candidate['id'] === $group['id'] ) { $saved_group = $candidate; break; } }
            foreach ( $group['slots'] as $slot ) {
                $saved_slot = self::find_slot( $saved_group['slots'] ?? [], $slot['id'] );
                foreach ( $slot['fields'] as $path ) {
                    if ( ! isset( $inventory[ $path ] ) && ! isset( $discarded[ $path ] ) && ! in_array( $path, $saved_slot['fields'] ?? [], true ) ) { return self::error( 'stale_drop', 'A missing fixed-slot destination cannot be silently discarded.', 409 ); }
                }
            }
        }
        return $result;
    }

    private static function find_slot( array $slots, string $id ) {
        foreach ( $slots as $slot ) { if ( $slot['id'] === $id ) { return $slot; } }
        return null;
    }

    private static function ancestor( string $first, string $second ): bool {
        return $first === $second || 0 === strpos( $second, rtrim( $first, '/' ) . '/' );
    }

    /** Conservative overlap checks for addresses we can resolve without executing a writer. */
    private static function overlaps( array $first, array $second ): bool {
        if ( self::ancestor( $first['path'], $second['path'] ) || self::ancestor( $second['path'], $first['path'] ) ) { return true; }
        if ( ! empty( $first['binding'] ) && $first['binding'] === ( $second['binding'] ?? '' ) ) { return true; }
        if ( ! empty( $first['acf_key'] ) && $first['acf_key'] === ( $second['acf_key'] ?? '' ) && ! ( 'existing_leaf' === ( $first['write_mode'] ?? '' ) && 'existing_leaf' === ( $second['write_mode'] ?? '' ) && ( $first['request_path'] ?? null ) !== ( $second['request_path'] ?? null ) ) ) { return true; }
        if ( ! empty( $first['selector_data'] ) || ! empty( $second['selector_data'] ) ) {
            // Builder request paths describe a mutation envelope shared by distinct widgets.
            if ( empty( $first['builder'] ) || $first['builder'] !== ( $second['builder'] ?? null ) ) { return false; }
            if ( ( $first['selector_data'] ?? null ) === ( $second['selector_data'] ?? null ) ) { return true; }
            $left = $first['selector_data']['field_key'] ?? ''; $right = $second['selector_data']['field_key'] ?? '';
            return $left && $right && ( $left === $right || 0 === strpos( $right, $left . '.' ) || 0 === strpos( $left, $right . '.' ) );
        }
        $left = $first['request_path'] ?? ''; $right = $second['request_path'] ?? '';
        if ( $left && $right && ( $first['route'] ?? null ) === ( $second['route'] ?? null ) && ( self::ancestor( $left, $right ) || self::ancestor( $right, $left ) ) ) { return true; }
        return false;
    }

    private static function warnings( array $draft, array $reference, array $inventory, $template ): array {
        $warnings = [ 'Local draft only: saving does not synchronize or publish.', 'Direct mappings synchronize as V1. Field or template fitting instructions select V3; synchronization and native approval remain separate from saving.' ];
        if ( 'create' === ( $draft['routing']['operation'] ?? '' ) ) { $warnings[] = 'This revision stores the example page structure and styling. New deliveries use that saved layout; later changes to or deletion of the example page do not change it. Saving a new revision captures the current example again.'; }
        if ( 'preview' === $draft['catalog_mode'] ) { $warnings[] = 'This draft uses illustrative preview IDs and field types. It must be reviewed against a real NOVA template before synchronization.'; }
        $destination = 'destination' === $draft['catalog_mode'];
        if ( $destination ) { $warnings[] = 'Destination descriptions and fixed capacity are preparation only. No posting-service adaptation contract or native typed writer is certified by saving them.'; }
        if ( ! $template && ! $destination ) { $warnings[] = 'The exact NOVA template revision is unavailable; source compatibility and coverage cannot be validated. Saved selections are retained.'; }
        if ( $reference['signature'] !== $draft['signature'] ) { $warnings[] = 'The reference layout has changed. Saved native targets are stale and require reconciliation.'; }
        $covered = [];
        foreach ( $draft['fields'] as $path => $field ) {
            if ( 'mapped' === $field['mode'] ) { $covered[ $field['source_path'] ] = true; }
            if ( 'adapt' === $field['mode'] && ( empty( $inventory[ $path ]['writable'] ) || in_array( $field['description']['value_type'] ?? '', [ 'image', 'list', 'link' ], true ) ) ) { $warnings[] = 'Adapted destination ' . $path . ' requires a verified native writer before publication; its description can still be prepared.'; }
            if ( 'protected' === $field['mode'] ) { $warnings[] = 'Protected target ' . $path . ' remains a local native guard; no protected-content contract is sent to NOVA.'; }
        }
        foreach ( $draft['repeat_slots'] as $key => $slots ) { foreach ( $slots as $ordinal => $slot ) { if ( ! preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $slot['id'] ) || ( $slot['ordinal'] ?? null ) !== $ordinal ) { $warnings[] = 'Legacy repeat slot identities are retained. Explicitly replace them before synchronizing a new mapping; historical slots are never backfilled.'; } foreach ( $slot['targets'] as $member => $path ) { $covered[ $key . '[].' . $member ] = true; } } }
        foreach ( $draft['target_descriptors'] as $path => $descriptor ) {
            if ( ! isset( $inventory[ $path ] ) ) { $warnings[] = 'Saved target is no longer discovered and has been retained: ' . $path; }
            elseif ( empty( $inventory[ $path ]['writable'] ) && ( ! isset( $draft['fields'][ $path ] ) || 'mapped' === $draft['fields'][ $path ]['mode'] ) ) { $warnings[] = 'Saved target currently has no writable transport: ' . $path; }
            if ( 'complete_parent' === ( $descriptor['write_mode'] ?? '' ) ) { $warnings[] = 'Nested target ' . $path . ' requires a complete-parent write; preservation is uncertified and publishing is not enabled.'; }
        }
        $skipped = [];
        foreach ( $draft['skipped_sources'] as $skip ) { $skipped[ $skip['source_path'] ] = true; }
        if ( $skipped ) { $warnings[] = 'Explicitly skipped NOVA fields: ' . implode( ', ', array_keys( $skipped ) ) . '. These are omitted from the publishing mapping; generation and the delivered source content are unchanged.'; }
        if ( $template && ! $destination ) {
            $missing = [];
            foreach ( $template['fields'] as $field ) { if ( ! isset( $covered[ $field['source_path'] ] ) && ! isset( $skipped[ $field['source_path'] ] ) ) { $missing[] = $field['source_path']; } }
            if ( $missing ) { $warnings[] = 'Unmapped NOVA fields: ' . implode( ', ', $missing ) . '. This incomplete draft can be saved locally.'; }
            foreach ( $template['groups'] as $group ) {
                $slots = $draft['repeat_slots'][ $group['key'] ] ?? [];
                if ( count( $slots ) < $group['min'] ) { $warnings[] = 'Repeat group ' . $group['key'] . ' has fewer existing slots than the template minimum. No native rows will be created.'; }
                foreach ( $slots as $slot ) { if ( array_diff( $group['member_keys'], array_keys( $slot['targets'] ) ) ) { $warnings[] = 'Repeat slot ' . $slot['id'] . ' is incomplete; assign its remaining member fields.'; } }
            }
        }
        $warnings[] = 'Type compatibility, physical storage ownership and writer safety require backend and provider validation before publication.';
        return array_values( array_unique( $warnings ) );
    }

    private static function draft_response( $draft, array $reference, array $catalog ) {
        $warnings = []; $handoff = null; $backend_description = null;
        if ( $draft ) {
            $inventory = array_column( Nova_Bridge_Suite_Strategy::field_inventory( $reference['entity'] ), null, 'path' );
            $warnings = self::warnings( $draft, $reference, $inventory, self::exact_template( $catalog, $draft['template'] ) );
            $draft['warnings'] = $warnings;
            $bindings = [];
            foreach ( $draft['fields'] as $path => $field ) { $binding = [ 'mode' => $field['mode'], 'source_path' => $field['source_path'], 'instructions' => $field['instructions'], 'required' => true === ( $field['required'] ?? false ), 'target' => $draft['target_descriptors'][ $path ] ]; if ( isset( $field['description'] ) ) { $binding['description'] = $field['description']; } $bindings[] = $binding; }
            $handoff = [ 'format' => 'nova_bridge_local_mapping_draft_v1', 'local_only' => true, 'verified' => false, 'synchronized' => false, 'activation' => 'not_requested', 'reference_type' => $draft['reference_type'], 'reference_id' => $draft['reference_id'], 'signature' => $draft['signature'], 'catalog_mode' => $draft['catalog_mode'], 'template' => $draft['template'], 'label' => $draft['label'], 'guidance' => $draft['guidance'], 'bindings' => $bindings, 'skipped_sources' => $draft['skipped_sources'], 'repeat_slots' => $draft['repeat_slots'], 'target_descriptors' => $draft['target_descriptors'], 'routing' => $draft['routing'], 'warnings' => $warnings ];
            if ( isset( $draft['destination_groups'] ) ) { $handoff['destination_groups'] = $draft['destination_groups']; }
            if ( class_exists( 'Nova_Bridge_Suite_Writing_Adapter' ) && Nova_Bridge_Suite_Writing_Adapter::is_destination_draft( $draft ) ) {
                if ( $draft['signature'] !== $reference['signature'] || $reference['requested_signature'] !== $reference['signature'] ) { $description = self::error( 'reference_changed', 'Refresh and reconcile the layout before exporting its backend description.', 409 ); }
                else { $description = Nova_Bridge_Suite_Writing_Adapter::destination_description( $draft ); }
                foreach ( $draft['fields'] as $path => $field ) { if ( 'adapt' === $field['mode'] && ! isset( $inventory[ $path ] ) ) { $description = self::error( 'stale_target', 'A described destination is no longer discovered. Reconcile it before exporting.', 409 ); break; } }
                $backend_description = is_wp_error( $description ) ? [ 'status' => 'needs_review', 'error' => [ 'code' => $description->get_error_code(), 'message' => $description->get_error_message() ] ] : [ 'status' => 'prepared_local', 'local_revision' => $draft['revision'], 'sha256' => hash( 'sha256', Nova_Bridge_Suite_Writing_Adapter::canonical_json( $description ) ), 'description' => $description ];
            }
        }
        if ( $reference['requested_signature'] !== $reference['signature'] && ! $draft ) { $warnings[] = 'The requested layout signature is stale. Refresh the reference before creating a draft.'; }
        return self::response( [ 'draft' => $draft, 'handoff' => $handoff, 'backend_description' => $backend_description, 'catalog' => $catalog, 'warnings' => $warnings, 'reference' => [ 'reference_type' => $reference['entity']['reference_type'], 'reference_id' => $reference['entity']['reference_id'], 'signature' => $reference['signature'] ] ] );
    }
}

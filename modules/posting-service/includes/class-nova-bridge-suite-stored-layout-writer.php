<?php
require_once __DIR__ . '/class-nova-bridge-suite-publication-policy.php';
require_once __DIR__ . '/class-nova-bridge-suite-posting-actor.php';
/** Source-free native publishing from an immutable layout and fitted scalar values. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once __DIR__ . '/class-nova-bridge-suite-native-lock.php';
require_once __DIR__ . '/class-nova-wordpress-environment.php';
require_once __DIR__ . '/class-nova-bridge-suite-stored-layout-provider.php';
require_once __DIR__ . '/class-nova-bridge-suite-stored-layout-language.php';
require_once __DIR__ . '/class-nova-bridge-suite-translation-source.php';
require_once __DIR__ . '/class-nova-bridge-suite-stored-custom-fields.php';
require_once __DIR__ . '/class-nova-bridge-suite-draft-slug.php';

final class Nova_Bridge_Suite_Stored_Layout_Writer_Failure extends RuntimeException {
    public $reason;
    public function __construct( string $reason, string $message ) { $this->reason = $reason; parent::__construct( $message ); }
}

final class Nova_Bridge_Suite_Stored_Layout_Writer {
    public const FORMAT = 'nova.stored-layout-document/v1';
    private const OWNER = '_nova_stored_layout_owner';
    private static function fail( string $code, string $message ): void { throw new Nova_Bridge_Suite_Stored_Layout_Writer_Failure( $code, $message ); }
    private static function guard( callable $work ) {
        try { return $work(); }
        catch ( Nova_Bridge_Suite_Stored_Layout_Writer_Failure $error ) { return new WP_Error( 'nova_layout_writer_' . $error->reason, $error->getMessage(), [ 'status' => 409, 'blocked' => true ] ); }
        catch ( Throwable $error ) { return new WP_Error( 'nova_writer_ambiguous_commit', 'The stored-layout operation was interrupted. Recover the same operation; its reserved page must not be duplicated.', [ 'status' => 409, 'blocked' => true ] ); }
    }
    private static function checked( $value ) { if ( is_wp_error( $value ) ) { self::fail( 'native', $value->get_error_message() ); } return $value; }
    private static function digest( $value ): string { return hash( 'sha256', Nova_Bridge_Suite_Writing_Adapter::canonical_json( $value ) ); }
    /** WordPress may return absent empty Elementor settings as '' instead of []. */
    private static function alternate_empty_settings( array $state ): ?array {
        if ( ! array_key_exists( 'page_settings', $state ) || ( $state['page_settings'] !== [] && $state['page_settings'] !== '' ) ) { return null; }
        $state['page_settings'] = $state['page_settings'] === [] ? '' : [];
        return $state;
    }
    private static function native_digest_matches( array $state, string $expected ): bool {
        if ( self::digest( $state ) === $expected ) { return true; }
        $alternate = self::alternate_empty_settings( $state );
        // Keep historical hashes intact: every other native field must still match.
        return null !== $alternate && self::digest( $alternate ) === $expected;
    }
    private static function same_native_state( array $state, array $expected ): bool {
        // A pre-upgrade plan may have captured the editor's transient document.
        unset( $expected['theme_presentation']['meta']['_crdt_document'] );
        if ( $state === $expected ) { return true; }
        $alternate = self::alternate_empty_settings( $state );
        return null !== $alternate && $alternate === $expected;
    }
    private static function option( string $key ) { wp_cache_delete( $key, 'options' ); return get_option( $key, null ); }
    private static function checkpoint( string $key, array $value ): void {
        if ( strlen( wp_json_encode( $value ) ) > 2097152 ) { self::fail( 'journal_size', 'The retained native operation exceeds its storage limit.' ); }
        if ( null === self::option( $key ) ) { add_option( $key, $value, '', false ); } else { update_option( $key, $value, false ); }
        if ( self::option( $key ) !== $value ) { self::fail( 'storage', 'Native progress could not be retained. Reconcile this operation before retrying.' ); }
    }
    private static function operation_key( string $id ): string { return Nova_WordPress_Environment::key( 'nova_layout_operation_' . hash( 'sha256', $id ) ); }
    private static function locale( $value ): string {
        if ( ! is_string( $value ) || ! preg_match( '/^[a-z]{2,3}(?:[-_][a-z0-9]{2,8})*$/iD', $value ) ) { self::fail( 'association', 'The retained page association needs a verified delivery language.' ); }
        return strtolower( str_replace( '_', '-', $value ) );
    }
    private static function association_key( array $identity ): string {
        $key = $identity['site_id'] . ':' . $identity['url_id'] . ':' . self::locale( $identity['language'] ?? null );
        if ( isset( $identity['demo_target_url'] ) ) { $key .= ':' . $identity['demo_target_url']; }
        return Nova_WordPress_Environment::key( 'nova_layout_page_' . hash( 'sha256', $key ) );
    }
    /** Resolve a site-relative path without changing the authenticated snapshot. */
    private static function target_url( $url, array $content, ?array &$network = null, ?int &$linked_translation_id = null ) {
        return Nova_Bridge_Suite_Stored_Layout_Language::delivery_url( $url, $content['language'], $network, true, $content, $linked_translation_id, true );
    }
    private static function decimal( $id ): bool { return is_string( $id ) && 1 === preg_match( '/^[1-9][0-9]{0,18}$/D', $id ); }
    private static function compare( string $a, string $b ): int { return strlen( $a ) <=> strlen( $b ) ?: strcmp( $a, $b ); }
    private static function compact_beaver_association( ?array $association ): ?array {
        if ( 'beaver' === ( $association['builder'] ?? '' ) && isset( $association['native_scope'] ) ) {
            $association['native_scope'] = Nova_Bridge_Suite_Stored_Layout_Provider::snapshot_scope( 'beaver', $association['native_scope'] );
        }
        return $association;
    }
    private static function association( array $identity, bool $compact_beaver_scope = false ): ?array {
        $saved = self::option( self::association_key( $identity ) ); $legacy = null === $saved;
        // Retain pre-locale records and journals; only their own locale may reuse them.
        if ( $legacy && ! isset( $identity['demo_target_url'] ) ) { $saved = self::option( Nova_WordPress_Environment::key( 'nova_layout_page_' . hash( 'sha256', $identity['site_id'] . ':' . $identity['url_id'] ) ) ); }
        if ( null !== $saved && ( ! is_array( $saved ) || ( $saved['site_id'] ?? null ) !== $identity['site_id'] || ( $saved['url_id'] ?? null ) !== $identity['url_id'] ) ) { self::fail( 'association', 'The retained page association requires reconciliation.' ); }
        if ( null !== $saved && self::locale( $saved['language'] ?? null ) !== self::locale( $identity['language'] ?? null ) ) {
            if ( $legacy ) { return null; }
            self::fail( 'association', 'The retained page association belongs to another delivery language.' );
        }
        return $compact_beaver_scope ? self::compact_beaver_association( $saved ) : $saved;
    }
    /** Draft permalinks may hide an owned reservation from canonical URL resolution. */
    private static function assert_unreserved( string $type, array $target ): void {
        if ( self::checked( Nova_Bridge_Suite_Translation_Source::reserved( $type, $target, self::FORMAT, self::OWNER ) ) ) {
            self::fail( 'ownership', 'This native path already has a reservation in the intended language.' );
        }
    }
    private static function deleted_demo( array $association, string $url ): bool {
        $id = (int) ( $association['post_id'] ?? 0 );
        if ( $id <= 0 || ! Nova_Bridge_Suite_Publication_Policy::test_url( $url ) || ! Nova_Bridge_Suite_Publication_Policy::test_url( $association['target']['target_url'] ?? '' ) ) { return false; }
        $post = get_post( $id );
        return ! $post || 'trash' === $post->post_status;
    }
    private static function target( array $content, array $configuration, string $type, ?string &$demo_target_url = null, ?array &$network = null, ?int &$linked_translation_id = null ): array {
        $url = self::checked( self::target_url( $content['url'] ?? '', $content, $network, $linked_translation_id ) );
        $resource = 'post_type:' . $type;
        unset( $content['demo_target_url'] );
        $association = self::association( $content );
        if ( Nova_Bridge_Suite_Publication_Policy::test_url( $url ) ) {
            $wanted = self::checked( Nova_Bridge_Suite_Mapped_Content_Target::normalize_url( $url ) );
            $scoped = self::association( $content + [ 'demo_target_url' => $wanted['identity'] ] );
            if ( $scoped ) {
                $demo_target_url = $wanted['identity'];
                $association = $scoped;
            }
        }
        if ( $association ) {
            if ( $linked_translation_id && $linked_translation_id !== (int) $association['post_id'] ) { self::fail( 'association', 'The linked WPML translation differs from the retained page.' ); }
            // Another mapping or content item may take the page over. Only an unfinished operation, or an
            // older or equal version of the same content item, is refused.
            $same_item = ( $association['template_id'] ?? '' ) === $configuration['template']['id'] && ( $association['content_item_id'] ?? '' ) === $content['content_item_id'];
            if ( ! in_array( $association['state'] ?? '', [ 'committed', 'retired' ], true ) || ( $same_item && self::compare( $content['content_item_version_id'], $association['content_item_version_id'] ?? '0' ) <= 0 ) ) { self::fail( 'association', 'This URL has an unfinished delivery, or a newer or equal version of this content item.' ); }
            if ( self::deleted_demo( $association, $url ) ) {
                return self::creation_target( $type, $url, $content['language'], $association );
            }
            if ( ! empty( $association['demo_removed'] ) ) { self::fail( 'target_changed', 'The removed demo is no longer eligible for replacement.' ); }
            $wanted = self::checked( Nova_Bridge_Suite_Mapped_Content_Target::normalize_url( $url ) );
            $target = $association['target'];
            if ( $wanted['identity'] !== $target['target_url'] ) {
                // NOVA may now address the page by the link WordPress gave it (reported on success), such as a dated post link.
                $current = Nova_Bridge_Suite_Mapped_Content_Target::native_url( $resource, 'post', (int) $association['post_id'] );
                $actual = is_string( $current ) ? Nova_Bridge_Suite_Mapped_Content_Target::normalize_url( $current ) : null;
                $post = get_post( (int) $association['post_id'] );
                if ( ! is_array( $actual ) || $actual['identity'] !== $wanted['identity'] || ! $post ) {
                    // The app reuses one URL record when testing the same demo slug on different endpoints.
                    $previous = self::checked( Nova_Bridge_Suite_Mapped_Content_Target::normalize_url( $target['target_url'] ) );
                    if ( $post && Nova_Bridge_Suite_Publication_Policy::test_url( $url ) && Nova_Bridge_Suite_Publication_Policy::test_url( $target['target_url'] )
                        && $previous['origin'] === $wanted['origin'] && $previous['path'] !== $wanted['path'] && basename( $previous['path'] ) === basename( $wanted['path'] ) ) {
                        $demo_target_url = $wanted['identity'];
                        return self::creation_target( $type, $url, $content['language'], null );
                    }
                    self::fail( 'url_changed', 'A retained page cannot be moved to a different delivery URL.' );
                }
                $target = [ 'slug' => $post->post_name, 'parent' => (int) $post->post_parent, 'target_url' => $wanted['identity'] ] + $target;
            }
            if ( Nova_Bridge_Suite_Stored_Layout_Language::is_multilingual_post_provider() ) {
                $target = self::checked( Nova_Bridge_Suite_Stored_Layout_Language::existing( $resource, (int) $association['post_id'], $url, $content['language'] ) );
            }
            return [ 'post_id' => (int) $association['post_id'], 'target' => $target, 'association' => $association ];
        }
        // Inspect canonical native URLs only: never infer a page from a matching leaf slug or redirect.
        $found = Nova_Bridge_Suite_Stored_Layout_Language::resolve( $url, $resource, $content['language'] );
        if ( $linked_translation_id ) {
            if ( is_wp_error( $found ) && 'nova_mapped_target_not_found' !== $found->get_error_code() ) { self::checked( $found ); }
            if ( ! is_wp_error( $found ) && (int) $found['reference_id'] !== $linked_translation_id ) { self::fail( 'target', 'A different page claims the linked translation URL.' ); }
            $found = [ 'reference_type' => 'post', 'reference_id' => $linked_translation_id ];
        }
        if ( is_wp_error( $found ) ) {
            if ( $found->get_error_code() !== 'nova_mapped_target_not_found' ) { self::checked( $found ); }
            return self::creation_target( $type, $url, $content['language'], null );
        }
        $id = (int) $found['reference_id']; $post = get_post( $id );
        if ( $found['reference_type'] !== 'post' || ! $post || $post->post_type !== $type || ! current_user_can( 'edit_post', $id ) || ! in_array( $post->post_status, [ 'draft', 'publish' ], true ) ) { self::fail( 'target', 'The exact URL must identify an editable draft or published page of the mapped type.' ); }
        // A page another NOVA delivery wrote (another URL record or environment) is replaced like any other page at this exact URL.
        return [ 'post_id' => $id, 'target' => self::checked( Nova_Bridge_Suite_Stored_Layout_Language::existing( $resource, $id, $url, $content['language'] ) ), 'association' => null ];
    }
    private static function creation_target( string $type, string $url, string $language, ?array $association ): array {
        $target = self::checked( Nova_Bridge_Suite_Stored_Layout_Language::creation( 'post_type:' . $type, $url, $language, true ) );
        self::assert_unreserved( $type, $target );
        return [ 'post_id' => 0, 'target' => $target, 'association' => $association ];
    }
    private static function locked( array $plan, callable $work ) {
        global $wpdb;
        if ( ! isset( $wpdb->posts ) || ! preg_match( '/^[A-Za-z0-9_]+$/D', $wpdb->posts ) ) { self::fail( 'storage', 'Native database storage is unavailable.' ); }
        $lock = Nova_Bridge_Suite_Native_Lock::name( $wpdb, 'nova-layout:', $wpdb->posts . ':' . $plan['site_id'] . ':' . $plan['target']['target_url'], 50 );
        if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) { self::fail( 'busy', 'Another native operation owns this URL. Retry shortly.' ); }
        try { return $work(); } finally { $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); }
    }
    private static function provider( string $type, array $payload, string $status, string $builder = 'elementor' ): array {
        $provider = self::checked( Nova_Bridge_Suite_Stored_Layout_Provider::probe( $builder, $type, $payload, $status ) );
        if ( ! is_array( $provider ) ) { self::fail( 'provider', 'The native provider did not return a stable publication identity.' ); }
        return $provider;
    }
    private static function validate_configuration( array $content, array $configuration ): array {
        $local = $configuration['local'] ?? []; $template = $configuration['template'] ?? [];
        $version = $template['definition']['version'] ?? null;
        if ( ( $configuration['mode'] ?? '' ) !== 'stored_layout_v3' || ! in_array( $version, [ 1, 3 ], true ) || ( 3 === $version && ( ( $content['kind'] ?? '' ) !== 'adaptation.delivery' || ( $content['schema_version'] ?? null ) !== 2 ) ) || self::digest( $content['configuration'] ?? null ) !== self::digest( $template ) || ( $configuration['site_id'] ?? null ) !== ( $content['site_id'] ?? null ) || ! Nova_Bridge_Suite_Posting_Protocol::uuid( $content['site_id'] ?? null ) || self::digest( $local ) !== ( $configuration['profile_digest'] ?? null ) ) { self::fail( 'configuration', 'This delivery does not match its exact approved stored-layout profile.' ); }
        if ( ! self::decimal( $content['url_id'] ?? null ) || ! self::decimal( $content['content_item_id'] ?? null ) || ! self::decimal( $content['content_item_version_id'] ?? null ) || ! is_int( $content['version_number'] ?? null ) || $content['version_number'] < 1 ) { self::fail( 'identity', 'The delivery needs its verified content and URL identities.' ); }
        // Older saved blueprints labelled creation as clone. Their payload is still source independent.
        if ( ! in_array( $local['routing']['operation'] ?? '', [ 'create', 'clone' ], true ) ) { self::fail( 'operation', 'The approved mapping is not configured to create pages from its saved layout.' ); }
        if ( ! empty( $local['routing']['locale'] ) && $local['routing']['locale'] !== ( $content['language'] ?? null ) ) { self::fail( 'locale', 'The delivery language differs from the approved mapping.' ); }
        self::checked( Nova_Bridge_Suite_Stored_Layout::validate( $local ) );
        return $local;
    }
    public static function policy( array $content, array $configuration ) {
        return self::guard( static function () use ( $content, $configuration ) {
            $local = self::validate_configuration( $content, $configuration ); $resolved = self::target( $content, $configuration, $local['stored_layout']['post_type'] );
            $publication = Nova_Bridge_Suite_Publication_Policy::publication( $content, $local['routing']['publication'] ?? 'preserve', $resolved['post_id'] ? (string) get_post_status( $resolved['post_id'] ) : '' );
            if ( ! in_array( $publication, [ 'publish', 'draft', 'preserve' ], true ) ) { self::fail( 'publication', 'The requested status conflicts with the target. A draft can only create or update a draft. Check the existing page and site restrictions.' ); }
            return [ 'mode' => 'stored_layout_v3', 'reference' => [ 'reference_type' => 'post', 'reference_id' => $resolved['post_id'] ], 'routing' => [ 'operation' => $resolved['post_id'] ? 'update' : 'create', 'publication' => 'preserve' === $publication && ! $resolved['post_id'] ? 'draft' : $publication ] ];
        } );
    }
    public static function probe_mapping( array $template, array $mapping, array $local, array $context = [] ) {
        return self::guard( static function () use ( $template, $local, $context ) {
            $actor = (int) ( $context['actor_user_id'] ?? 0 ); if ( $actor < 1 ) { self::fail( 'actor', 'Choose a valid publishing user before approving stored-layout creation.' ); }
            $previous = get_current_user_id(); wp_set_current_user( $actor );
            try {
            self::checked( Nova_Bridge_Suite_Stored_Layout::validate( $local ) );
            $stored = $local['stored_layout'];
            // Approval checks the captured artifact only. The example page may already be gone.
            $builder = $stored['builder'] ?? 'elementor';
            $payload = $stored['writer_payload'] ?? [ 'elementor_data' => $stored['blueprint']['document'] ?? [] ];
            if ( 'elementor' !== $builder ) {
                $adapter = self::checked( Nova_Bridge_Suite_Recipe_Engine::adapter( $builder ) );
                $compiled = self::checked( $adapter->finalize( $stored['blueprint'], 'publication-approval', [ 'recipe' => [ 'blueprint' => $stored['blueprint'] ] ] ) );
                $payload = $compiled['writer_payload'];
            }
            if ( isset( $stored['blueprint']['theme_presentation'] ) ) { $payload['theme_presentation'] = $stored['blueprint']['theme_presentation']; }
            $type = $stored['post_type'] ?? $local['routing']['post_type'] ?? 'page';
            $provider = self::provider( $type, $payload, 'publish' === ( $local['routing']['publication'] ?? '' ) ? 'publish' : 'draft', $builder );
            return [ 'writer_id' => self::FORMAT, 'provider' => $builder . ':' . ( $provider['elementor'] ?? $provider['provider_version'] ?? 'registered' ), 'provider_tuple' => $provider, 'evidence' => [ 'source_free' => true, 'layout_digest' => self::digest( $stored ) ] ];
            } finally { wp_set_current_user( $previous ); }
        } );
    }
    public static function plan( array $content, array $configuration, array $context ) {
        return self::guard( static function () use ( $content, $configuration, $context ) {
            $local = self::validate_configuration( $content, $configuration ); $operation = $context['operation_id'] ?? '';
            if ( ! Nova_Bridge_Suite_Posting_Protocol::uuid( $operation ) || ( isset( $context['business_result_id'] ) && $operation !== $context['business_result_id'] ) || ( isset( $context['site_id'] ) && $context['site_id'] !== $content['site_id'] ) ) { self::fail( 'operation', 'A matching durable operation identity is required.' ); }
            $values = $content['destination_values'] ?? [];
            if ( 1 === $configuration['template']['definition']['version'] ) {
                $sources = $content['content'] ?? []; if ( ! is_array( $sources ) ) { self::fail( 'values', 'Direct delivery content must be a source object.' ); }
                if ( ! isset( $content['primary_image'] ) && ! empty( $sources['image_url'] ) && is_string( $sources['image_url'] ) ) {
                    $content['primary_image'] = [ 'url_sha256' => hash( 'sha256', $sources['image_url'] ),
                        'alt' => $sources['image_alt'] ?? '', 'fallback' => $sources['h1'] ?? $sources['title'] ?? '' ];
                }
                foreach ( [ 'url', 'page_type_frontend', 'language' ] as $name ) { $sources[$name] = $content[$name] ?? null; }
                if ( isset( $local['article'] ) && in_array( 'url', array_column( $configuration['template']['mapping']['fields'], 'source_field' ), true ) ) {
                    $sources['url'] = self::checked( self::target_url( $sources['url'], $content ) );
                }
                $values = []; foreach ( $configuration['template']['mapping']['fields'] as $binding ) { if ( array_key_exists( $binding['source_field'], $sources ) && null !== $sources[$binding['source_field']] ) { $values[$binding['field_id']] = $sources[$binding['source_field']]; } }
            }
            $type = $local['stored_layout']['post_type'];
            $resolved = self::target( $content, $configuration, $type, $demo_target_url, $network, $linked_translation_id );
            $target_id = $resolved['post_id']; $association = $resolved['association']; $target = $resolved['target'];
            // Shared-URL WPML translations can route a delivery locale to a differently named native slot.
            $layout_locale = $linked_translation_id && 'elementor' === $local['stored_layout']['builder']
                ? $target['native_language']['code'] : $content['language'];
            $compiled = self::checked( Nova_Bridge_Suite_Stored_Layout::compile( Nova_Bridge_Suite_Writing_Adapter::adaptation_draft( $local ), $values, $content['site_id'] . ':' . $content['url_id'], $layout_locale ) );
            $builder = $compiled['builder'] ?? '';
            if ( isset( $context['target_post_id'] ) && $context['target_post_id'] !== $target_id ) { self::fail( 'target_changed', 'The delivery URL acquired a different native target after its policy was selected.' ); }
            $publication = Nova_Bridge_Suite_Publication_Policy::publication( $content, $local['routing']['publication'] ?? 'preserve', $target_id ? (string) get_post_status( $target_id ) : '' ); $status = 'preserve' === $publication ? ( $target_id ? get_post_status( $target_id ) : 'draft' ) : $publication;
            if ( ! in_array( $status, [ 'publish', 'draft' ], true ) ) { self::fail( 'publication', 'Stored-layout creation and replacement support draft or published pages.' ); }
            $payload = $compiled['writer_payload']; $post_fields = $compiled['post_fields'];
            if ( 'gutenberg' === $builder && isset( $content['primary_image'], $payload['native_document'] ) && ! isset( $payload['gutenberg_media_blocks'] ) ) {
                $payload['native_document'] = Nova_Bridge_Suite_Native_Media::describe_html( $payload['native_document'], $content['primary_image'] );
            }
            $title = $post_fields['title'] ?? '';
            $title_mode = $local['fields']['/title']['mode'] ?? '';
            if ( 'elementor' === $builder ) {
                // Explicit native title mappings replace the implicit /title field in saved recipes.
                $title_mode = $local['fields'][Nova_Bridge_Suite_Recipe_Native_Media::TITLE]['mode'] ?? $title_mode;
            }
            if ( ! in_array( $title_mode, [ 'adapt', 'mapped', 'protected' ], true ) ) {
                if ( 'elementor' === $builder ) {
                    $headings = []; $walk = static function ( array $nodes ) use ( &$walk, &$headings ) { foreach ( $nodes as $node ) { if ( ( $node['widgetType'] ?? '' ) === 'heading' && ( $node['settings']['header_size'] ?? '' ) === 'h1' && is_string( $node['settings']['title'] ?? null ) ) { $headings[] = sanitize_text_field( $node['settings']['title'] ); } $walk( $node['elements'] ?? [] ); } }; $walk( $payload['elementor_data'] ?? [] );
                    $title = count( array_unique( $headings ) ) === 1 ? $headings[0] : str_replace( '-', ' ', $target['slug'] );
                } elseif ( '' === trim( (string) $title ) ) { $title = $payload['title'] ?? str_replace( '-', ' ', $target['slug'] ); }
            }
            $title = sanitize_text_field( $title ); if ( '' === trim( $title ) || strlen( $title ) > 1000 ) { self::fail( 'title', 'The fitted layout needs a nonempty page title.' ); }
            $post_fields['title'] = $title; $provider = self::provider( $type, $payload, $status, $builder );
            $before = $target_id ? self::native_state( $target_id, $payload['theme_presentation'] ?? null, $payload['elementor_document_settings'] ?? null, $builder, $payload ) : null;
            if ( isset( $local['article'] ) && $before ) {
                $excerpt_path = Nova_Bridge_Suite_Recipe_Native_Media::EXCERPT;
                $excerpt_field = $local['fields'][$excerpt_path] ?? null;
                if ( ! $excerpt_field || ( 'adapt' === $excerpt_field['mode'] && ! array_key_exists( Nova_Bridge_Suite_Writing_Adapter::field_id( $excerpt_path ), $values ) ) ) {
                    $post_fields['excerpt'] = $before['excerpt'];
                }
            }
            if ( $target_id && ( $before['type'] !== $type || ! in_array( $before['status'], [ 'draft', 'publish' ], true ) || $before['slug'] !== $target['slug'] || $before['parent'] !== $target['parent'] ) ) { self::fail( 'target_changed', 'The existing page identity or status changed during planning.' ); }
            if ( $target_id && ! current_user_can( 'edit_post', $target_id ) ) { self::fail( 'permission', 'The configured actor cannot edit the retained page.' ); }
            // The page's current owner (another delivery, mapping or environment) is frozen in native_before;
            // apply refuses if the page changes after this plan, and that other operation then finds its page changed.
            // A newer authorized delivery replaces the saved layout even if content or design
            // changed since the previous publication. Freeze today's state for this operation's
            // apply/recovery checks; do not require the previous success's whole-page digest.
            $plan = [ 'format' => self::FORMAT, 'operation_id' => $operation, 'context' => $context, 'site_id' => $content['site_id'], 'template_id' => $configuration['template']['id'], 'template_revision' => $configuration['template']['revision'], 'profile_digest' => $configuration['profile_digest'], 'layout_digest' => $compiled['layout_digest'], 'post_type' => $type, 'payload' => $payload, 'post_fields' => $post_fields, 'target' => $target, 'target_post_id' => $target_id, 'desired_status' => $status, 'provider' => $provider, 'native_before' => $before, 'association_before' => $association, 'delivery_identity' => array_intersect_key( $content, array_flip( [ 'site_id', 'url_id', 'content_item_id', 'content_item_version_id', 'version_number', 'source_sha256', 'language', 'url_family' ] ) ) ];
            if ( 'draft' === $status && ! array_key_exists( 'publication_status', $content ) && 'publish' === ( $plan['native_before']['status'] ?? '' ) ) { $plan['legacy_draft'] = true; }
            if ( isset( $content['primary_image'] ) ) { $plan['primary_image'] = $content['primary_image'] + [ 'page_slug' => $plan['target']['slug'] ?? '' ]; }
            if ( ! $target_id && ! empty( $local['fixed_terms'] ) ) {
                $plan['fixed_terms'] = self::checked( Nova_WordPress_Fixed_Terms::resolve( $local['fixed_terms'], $type, $content['language'] ?? '', false, in_array( $target['native_language']['provider'] ?? '', [ 'wpml', 'polylang' ], true ) ? $target['native_language']['code'] : '' ) );
            }
            if ( ! $target_id ) {
                foreach ( $target['route_terms'] ?? [] as $taxonomy => $term_id ) {
                    if ( isset( $plan['fixed_terms'][$taxonomy] ) && ! in_array( $term_id, $plan['fixed_terms'][$taxonomy], true ) ) {
                        self::fail( 'permalink', 'The fixed term selection conflicts with the delivery permalink.' );
                    }
                    $plan['fixed_terms'][$taxonomy] ??= [ $term_id ];
                }
            }
            if ( $target_id && ! empty( $local['fixed_terms'] ) ) {
                $plan['preserve_term_taxonomies'] = array_values( array_unique( array_column( $local['fixed_terms'], 'taxonomy' ) ) );
            }
            if ( null !== $demo_target_url ) { $plan['delivery_identity']['demo_target_url'] = $demo_target_url; }
            if ( 'nova.stored-recipe/v1' === ( $local['stored_layout']['format'] ?? '' ) || 'elementor' !== $builder ) { $plan['builder'] = $builder; }
            if ( 'beaver' === $builder ) {
                // Older in-flight plans keep their full scope and original comparison behavior.
                $plan['compact_beaver_scope'] = true;
                $plan['association_before'] = self::compact_beaver_association( $association );
            }
            if ( ! empty( $compiled['custom_fields'] ) ) {
                $template = (string) ( $payload['template'] ?? $local['stored_layout']['blueprint']['template'] ?? '' );
                $plan['custom_template'] = $template;
                $plan['custom_fields'] = self::checked( Nova_Bridge_Suite_Stored_Layout_Language::with_context( $target, static function () use ( $type, $target_id, $template, $compiled ) {
                    return Nova_Bridge_Suite_Stored_Custom_Fields::prepare( $type, $target_id, $template, $compiled['custom_fields'] );
                } ) );
                $plan['custom_before'] = $target_id ? self::checked( Nova_Bridge_Suite_Stored_Custom_Fields::snapshot( $target_id, $plan['custom_fields'], true ) ) : [];
            }
            if ( null !== $network ) { $plan['network_https_route'] = $network; }
            self::checked( Nova_Bridge_Suite_Translation_Source::preflight( $plan, $target_id ) );
            $plan_limit = 'beaver' === $builder ? 1572864 : 786432;
            if ( strlen( wp_json_encode( $plan ) ) > $plan_limit ) { self::fail( 'plan_size', 'This layout exceeds the recoverable native journal size.' ); }
            $plan['plan_digest'] = self::digest( $plan ); return $plan;
        } );
    }
    private static function assert_plan( array $plan, string $operation ): void {
        $copy = $plan; unset( $copy['plan_digest'] );
        if ( ( $plan['format'] ?? '' ) !== self::FORMAT || $operation !== ( $plan['operation_id'] ?? '' ) || ! Nova_Bridge_Suite_Posting_Protocol::uuid( $operation ) || self::digest( $copy ) !== ( $plan['plan_digest'] ?? '' ) ) { self::fail( 'plan_identity', 'The retained native plan or operation identity changed.' ); }
    }
    /** An orphaned reservation still belongs to the original digest. */
    public static function can_replan( array $plan, string $operation ) {
        return self::guard( static function () use ( $plan, $operation ) {
            global $wpdb;
            self::assert_plan( $plan, $operation );
            return null === self::option( self::operation_key( $operation ) ) && empty( $wpdb->last_error ) && ! self::reserved_post( $plan );
        } );
    }
    public static function inspect_elementor( array $plan, string $operation ) {
        return self::guard( static function () use ( $plan, $operation ) {
            self::assert_plan( $plan, $operation );
            $record = get_option( self::operation_key( $operation ), null );
            if ( ! is_array( $record ) || ( $record['plan_digest'] ?? '' ) !== $plan['plan_digest'] ) {
                self::fail( 'inspection', 'The matching save journal is unavailable.' );
            }
            $id = (int) ( $record['post_id'] ?: self::reserved_post( $plan ) );
            if ( ! $id || ! get_post( $id ) || ! current_user_can( 'edit_post', $id ) ) {
                self::fail( 'inspection', 'The retained post is unavailable for inspection.' );
            }
            $media = Nova_Bridge_Suite_Native_Media::resolve( 'elementor', $id, $plan['payload'], $operation, false );
            $report = [ 'post_id' => $id, 'post_status' => get_post_status( $id ), 'language' => $plan['delivery_identity']['language'] ?? null, 'content_item_version_id' => $plan['delivery_identity']['content_item_version_id'] ?? null ];
            if ( is_wp_error( $media ) ) { return $report + [ 'media_error' => $media->get_error_message() ]; }
            $adapter = self::checked( Nova_Bridge_Suite_Recipe_Engine::adapter( 'elementor' ) );
            $before = (int) ( $plan['target_post_id'] ?? 0 ) === $id ? ( $plan['native_before']['elements'] ?? null ) : null;
            return $report + $adapter->inspect_saved( $id, $media['payload'], $before );
        } );
    }

    private static function check_network_route( array $plan ): void {
        if ( ! isset( $plan['network_https_route'] ) ) { return; }
        self::checked( Nova_WordPress_Delivery_Host::verify_network_plan( $plan ) );
    }
    private static function reservation_marker( array $plan ): string { return self::FORMAT . ':' . $plan['operation_id'] . ':' . $plan['plan_digest']; }
    private static function reserved_post( array $plan ): int {
        global $wpdb;
        $ids = $wpdb->get_col( $wpdb->prepare( 'SELECT ID FROM `' . $wpdb->posts . '` WHERE post_content_filtered = %s AND post_type = %s ORDER BY ID', self::reservation_marker( $plan ), $plan['post_type'] ) );
        if ( ! empty( $wpdb->last_error ) || ! is_array( $ids ) || count( $ids ) > 1 ) { self::fail( 'reservation_ambiguous', 'The native reservation cannot be uniquely reconciled. No second page was created.' ); }
        return $ids ? (int) $ids[0] : 0;
    }
    private static function owner( array $plan ): array { return [ 'format' => self::FORMAT, 'site_id' => $plan['site_id'], 'url_id' => $plan['delivery_identity']['url_id'], 'template_id' => $plan['template_id'], 'creation_operation' => $plan['target_post_id'] ? ( $plan['association_before']['creation_operation'] ?? $plan['operation_id'] ) : $plan['operation_id'] ]; }
    private static function native_state( int $id, ?array $theme = null, ?array $document_settings = null, string $builder = 'elementor', array $payload = [] ): array {
        clean_post_cache( $id ); $post = get_post( $id ); if ( ! $post || $post->post_status === 'trash' ) { self::fail( 'target_missing', 'The retained generated page no longer exists. It will not be recreated automatically.' ); }
        $raw = get_post_meta( $id, '_elementor_data', true ); $elements = '' === $raw ? [] : ( is_array( $raw ) ? $raw : json_decode( (string) $raw, true ) );
        if ( ! is_array( $elements ) ) { self::fail( 'native_data', 'The retained native Elementor document is unreadable.' ); }
        $state = [ 'post_id' => $id, 'type' => $post->post_type, 'status' => $post->post_status, 'title' => $post->post_title, 'excerpt' => $post->post_excerpt, 'slug' => $post->post_name, 'parent' => (int) $post->post_parent, 'author' => (int) $post->post_author, 'content' => $post->post_content, 'reservation' => $post->post_content_filtered, 'elements' => $elements, 'page_settings' => get_post_meta( $id, '_elementor_page_settings', true ), 'template' => get_page_template_slug( $id ), 'native_language' => function_exists( 'pll_get_post_language' ) ? pll_get_post_language( $id, 'slug' ) : null, 'owner' => get_post_meta( $id, self::OWNER, true ) ];
        if ( 'elementor' !== $builder ) { $state['native_builder'] = $builder; $state['native_document'] = self::checked( Nova_Bridge_Suite_Stored_Layout_Provider::snapshot( $builder, $id, $payload ) ); }
        // Older plans/associations deliberately keep their original digest scope.
        if ( ! empty( $payload['nova_featured'] ) || Nova_Bridge_Suite_Native_Media::has_featured( $payload ) ) { $state['featured_image'] = (int) get_post_thumbnail_id( $id ); }
        if ( null !== $theme ) { $state['theme_presentation'] = self::checked( Nova_Bridge_Suite_Theme_Presentation::native_state( $id, $theme ) ); }
        if ( null !== $document_settings ) { $state['document_presentation'] = self::checked( \NOVA_Mapping_Elementor\Document_Presentation::read_state( $id, $document_settings ) ); }
        return $state;
    }
    private static function plan_state( array $plan, int $id ): array { return self::native_state( $id, $plan['payload']['theme_presentation'] ?? null, $plan['payload']['elementor_document_settings'] ?? null, $plan['builder'] ?? 'elementor', $plan['payload'] ); }
    private static function retain_provider_scope( array &$association, array $plan ): void {
        if ( isset( $plan['builder'] ) || Nova_Bridge_Suite_Native_Media::has_featured( $plan['payload'] ) ) { $association['builder'] = $plan['builder'] ?? 'elementor'; $association['native_scope'] = Nova_Bridge_Suite_Stored_Layout_Provider::snapshot_scope( $association['builder'], $plan['payload'] ); }
    }
    private static function check_content( array $plan, int $id, bool $include_featured = true ): array {
        $state = self::plan_state( $plan, $id );
        if ( ! $plan['target_post_id'] && isset( $plan['context']['author_user_id'] ) && $state['author'] !== (int) $plan['context']['author_user_id'] ) { self::fail( 'author', 'The created page does not have its selected author.' ); }
        if ( $state['type'] !== $plan['post_type'] || $state['title'] !== $plan['post_fields']['title'] || $state['excerpt'] !== ( $plan['post_fields']['excerpt'] ?? '' ) || $state['slug'] !== $plan['target']['slug'] || $state['parent'] !== $plan['target']['parent'] || $state['owner'] !== self::owner( $plan ) || ( $plan['target_post_id'] && $state['author'] !== $plan['native_before']['author'] ) ) { self::fail( 'native_mismatch', 'The retained page identity or fitted fields differ from the approved plan.' ); }
        if ( ! empty( $plan['fixed_terms'] ) ) { self::checked( Nova_WordPress_Fixed_Terms::verify( $id, $plan['fixed_terms'] ) ); }
        self::checked( Nova_Bridge_Suite_Stored_Layout_Provider::verify( $plan['builder'] ?? 'elementor', $id, $plan['payload'], $plan['operation_id'], $include_featured ) );
        self::checked( Nova_Bridge_Suite_Stored_Layout_Language::verify( 'post_type:' . $plan['post_type'], $id, $plan['target'] ) );
        return $state;
    }
    /** A lost native-save response may leave only the explicit thumbnail assignment unfinished. */
    private static function pending_featured( array $plan, int $id ): bool {
        if ( ! Nova_Bridge_Suite_Native_Media::has_featured( $plan['payload'] ) ) { return false; }
        $media = Nova_Bridge_Suite_Native_Media::resolve( $plan['builder'] ?? 'elementor', $id, $plan['payload'], $plan['operation_id'], false );
        $current = (int) get_post_thumbnail_id( $id );
        if ( is_wp_error( $media ) || ! array_key_exists( 'featured', $media ) || $media['featured'] === $current || $current !== (int) ( $plan['native_before']['featured_image'] ?? 0 ) ) { return false; }
        // Never finish over human edits or merely assume a successful document save.
        try { self::check_content( $plan, $id, false ); return true; }
        catch ( Nova_Bridge_Suite_Stored_Layout_Writer_Failure $error ) { return false; }
    }
    /** Capture what the writer could overwrite on its newly reserved draft, before the first native save. */
    private static function reserved_save_digest( array $plan, int $id ): string {
        $state = self::plan_state( $plan, $id );
        $state['thumbnail_meta'] = get_post_meta( $id, '_thumbnail_id', false );
        if ( 'elementor' === ( $plan['builder'] ?? 'elementor' ) ) {
            foreach ( [ '_elementor_edit_mode', '_elementor_template_type', '_elementor_version' ] as $key ) {
                $state[$key] = get_post_meta( $id, $key, false );
            }
        }
        if ( isset( $plan['custom_fields'] ) ) {
            $state['custom_fields'] = self::checked( Nova_Bridge_Suite_Stored_Custom_Fields::snapshot( $id, $plan['custom_fields'], true ) );
        }
        return self::digest( $state );
    }
    /** Keep WordPress from restoring a default term when a mapped taxonomy should stay empty. */
    private static function save_with_term_policy( array $plan, int $id, callable $save ) {
        $assignments = $plan['fixed_terms'] ?? [];
        $defaults = [];
        foreach ( $plan['preserve_term_taxonomies'] ?? array_keys( $assignments ) as $taxonomy ) {
            $default = (int) get_option( 'category' === $taxonomy ? 'default_category' : 'default_term_' . $taxonomy );
            if ( ! $default || ! taxonomy_exists( $taxonomy ) ) { continue; }
            // For reposts, inspect the author's current assignments immediately before the native write.
            $terms = $assignments[$taxonomy] ?? self::checked( wp_get_object_terms( $id, $taxonomy, [ 'fields' => 'ids' ] ) );
            if ( [] === $terms ) { $defaults[$taxonomy] = $default; }
        }
        if ( ! $defaults ) { return $save(); }
        $remove_default = static function ( $object_id, $terms, $tt_ids, $taxonomy ) use ( $id, $defaults ) {
            if ( (int) $object_id !== $id || ! isset( $defaults[$taxonomy] ) ) { return; }
            if ( [ $defaults[$taxonomy] ] === array_map( 'intval', (array) $terms ) ) {
                self::checked( wp_remove_object_terms( $id, $defaults[$taxonomy], $taxonomy ) );
            }
        };
        add_action( 'set_object_terms', $remove_default, 10, 4 );
        try { return $save(); }
        finally { remove_action( 'set_object_terms', $remove_default, 10 ); }
    }

    private static function save_witnessed( array $plan, int $id, array $record ): bool {
        try { self::check_content( $plan, $id ); return true; }
        catch ( Nova_Bridge_Suite_Stored_Layout_Writer_Failure $error ) {
            if ( $plan['target_post_id'] ) {
                $claimed = $plan['native_before']; $claimed['owner'] = self::owner( $plan );
                if ( self::same_native_state( self::plan_state( $plan, $id ), $claimed ) ) { return false; }
            } elseif ( isset( $record['reserved_save_digest'] ) && self::reserved_post( $plan ) === $id && self::reserved_save_digest( $plan, $id ) === $record['reserved_save_digest'] ) {
                return false;
            }
            throw $error;
        }
    }
    private static function check_url( array $plan, int $id ): void {
        self::check_network_route( $plan );
        if ( 'publish' === get_post_status( $id ) ) { $url = self::checked( Nova_Bridge_Suite_Mapped_Content_Target::native_url( 'post_type:' . $plan['post_type'], 'post', $id ) ); }
        else {
            $url = Nova_Bridge_Suite_Draft_Slug::permalink( $id );
            if ( '' === $url ) { self::fail( 'permalink', 'WordPress cannot verify the draft future permalink.' ); }
            if ( isset( $plan['target']['native_language'] ) ) { $url = self::checked( Nova_Bridge_Suite_Stored_Layout_Language::draft_url( $url, $plan['target'], $id ) ); }
        }
        $actual = self::checked( Nova_Bridge_Suite_Mapped_Content_Target::normalize_url( $url ) );
        if ( $actual['identity'] !== $plan['target']['target_url'] && ! Nova_Bridge_Suite_Mapped_Content_Target::same_native_url( $actual['identity'], $plan['target']['target_url'], 'post_type:' . $plan['post_type'] ) ) { self::fail( 'permalink', 'The saved page URL differs from the delivery URL. Its ID was retained; no duplicate will be created.' ); }
    }
    private static function result( array $record ): array {
        $id = (int) $record['post_id']; $url = in_array( $record['plan']['target']['native_language']['provider'] ?? '', [ 'wpml', 'polylang' ], true ) ? $record['plan']['target']['target_url'] : get_permalink( $id );
        // A dated post lives at /<date>/<slug>/, not at the undated delivery URL; report where it really is.
        if ( 'post' === ( $record['plan']['post_type'] ?? '' ) && preg_match( '/%(year|monthnum|day|hour|minute|second)%/', (string) get_option( 'permalink_structure', '' ) ) && null !== Nova_Bridge_Suite_Mapped_Content_Target::dated_post_structure() ) {
            $native = Nova_Bridge_Suite_Mapped_Content_Target::native_url( 'post_type:post', 'post', $id ); if ( is_string( $native ) ) { $url = $native; }
        }
        return [ 'state' => 'complete', 'operation_id' => $record['plan']['operation_id'], 'post_id' => $id, 'cms_post_status' => get_post_status( $id ), 'url' => $url, 'native_digest' => $record['native_digest'] ];
    }
    private static function complete( array $plan, array $record ): array {
        $id = (int) $record['post_id']; $state = self::check_content( $plan, $id ); self::check_url( $plan, $id );
        if ( $state['status'] !== $plan['desired_status'] ) { self::fail( 'publication', 'The retained page has not reached the intended native publication state.' ); }
        self::checked( Nova_Bridge_Suite_Translation_Source::link( $plan, $id ) );
        if ( isset( $plan['custom_fields'] ) ) { self::checked( Nova_Bridge_Suite_Stored_Custom_Fields::finish( $plan, $id, [], false ) ); }
        $record['state'] = 'committed'; $record['native_digest'] = self::digest( $state ); self::checkpoint( self::operation_key( $plan['operation_id'] ), $record );
        $association = $plan['delivery_identity'] + [ 'state' => 'committed', 'post_id' => $id, 'target' => $plan['target'], 'template_id' => $plan['template_id'], 'template_revision' => $plan['template_revision'], 'profile_digest' => $plan['profile_digest'], 'layout_digest' => $plan['layout_digest'], 'native_digest' => $record['native_digest'], 'operation_id' => $plan['operation_id'], 'creation_operation' => self::owner( $plan )['creation_operation'] ];
        if ( isset( $plan['payload']['theme_presentation'] ) ) { $association['theme_presentation'] = $plan['payload']['theme_presentation']; }
        if ( isset( $plan['payload']['elementor_document_settings'] ) ) { $association['elementor_document_settings'] = $plan['payload']['elementor_document_settings']; }
        self::retain_provider_scope( $association, $plan );
        $current = self::association( $plan['delivery_identity'], ! empty( $plan['compact_beaver_scope'] ) );
        if ( $current !== $association && $current !== $plan['association_before'] && ( $current['operation_id'] ?? '' ) !== $plan['operation_id'] ) { self::fail( 'association_changed', 'Another operation acquired this page association.' ); }
        self::checkpoint( self::association_key( $plan['delivery_identity'] ), $association ); return self::result( $record );
    }
    public static function apply( array $plan, string $operation ) {
        return self::guard( static function () use ( $plan, $operation ) {
            self::assert_plan( $plan, $operation );
            return self::locked( $plan, static function () use ( $plan, $operation ) { return self::checked( Nova_Bridge_Suite_Stored_Layout_Language::with_context( $plan['target'], static function () use ( $plan, $operation ) {
                self::check_network_route( $plan );
                if ( self::provider( $plan['post_type'], $plan['payload'], $plan['desired_status'], $plan['builder'] ?? 'elementor' ) !== $plan['provider'] ) { self::fail( 'provider_changed', 'The native provider changed after planning.' ); }
                $key = self::operation_key( $operation ); $record = self::option( $key );
                if ( null !== $record && ( ! is_array( $record ) || ( $record['plan_digest'] ?? '' ) !== $plan['plan_digest'] ) ) { self::fail( 'operation_reused', 'This operation belongs to a different native plan.' ); }
                if ( $record && 'committed' === $record['state'] ) { self::verify_record( $plan, $record ); return self::complete( $plan, $record ); }
                $author = self::checked( Nova_Bridge_Suite_Posting_Actor::author_id( $plan['context'] ) );
                if ( ! $record ) { if ( self::association( $plan['delivery_identity'], ! empty( $plan['compact_beaver_scope'] ) ) !== $plan['association_before'] ) { self::fail( 'association_changed', 'The URL association changed after planning.' ); } $record = [ 'state' => 'prepared', 'plan_digest' => $plan['plan_digest'], 'plan' => $plan, 'post_id' => $plan['target_post_id'] ]; self::checkpoint( $key, $record ); }
                $association = self::association( $plan['delivery_identity'], ! empty( $plan['compact_beaver_scope'] ) );
                if ( $association !== $plan['association_before'] && ( $association['operation_id'] ?? '' ) !== $operation ) { self::fail( 'association_pending', 'Another operation owns this URL.' ); }
                if ( ! $record['post_id'] ) {
                    $found = self::reserved_post( $plan );
                    if ( $found ) { $record['post_id'] = $found; $record['state'] = 'reserved'; self::checkpoint( $key, $record ); }
                    elseif ( $record['state'] === 'creating' ) { self::fail( 'create_unknown', 'An uncertain creation has no unique reservation. Inspect it before trying again.' ); }
                    else {
                        if ( ! Nova_Bridge_Suite_Posting_Actor::can_reserve( $author, $plan['post_type'] ) ) { self::fail( 'permission', 'The execution account cannot create a draft for this author.' ); }
                        if ( $plan['association_before'] && ! self::deleted_demo( $plan['association_before'], $plan['target']['target_url'] ) ) {
                            self::fail( 'target_changed', 'The previous demo page is no longer eligible for replacement.' );
                        }
                        self::checked( Nova_Bridge_Suite_Translation_Source::preflight( $plan, 0 ) );
                        self::assert_unreserved( $plan['post_type'], $plan['target'] );
                        $fresh = self::checked( Nova_Bridge_Suite_Stored_Layout_Language::creation( 'post_type:' . $plan['post_type'], $plan['target']['target_url'], $plan['delivery_identity']['language'], true ) );
                        if ( ( $fresh['route_terms'] ?? [] ) !== ( $plan['target']['route_terms'] ?? [] ) ) { self::fail( 'permalink', 'The permalink term changed after planning.' ); }
                        self::checkpoint( self::association_key( $plan['delivery_identity'] ), $plan['delivery_identity'] + [ 'state' => 'pending', 'operation_id' => $operation, 'post_id' => 0 ] );
                        $record['state'] = 'creating'; self::checkpoint( $key, $record ); $marker = self::reservation_marker( $plan );
                        $protect = static function ( $data, $postarr, $raw ) use ( $marker ) { if ( ( $raw['post_content_filtered'] ?? null ) === $marker ) { $data['post_content_filtered'] = $marker; } return $data; };
                        add_filter( 'wp_insert_post_data', $protect, PHP_INT_MAX, 3 );
                        $reservation = [ 'post_type' => $plan['post_type'], 'post_status' => 'draft', 'post_title' => $plan['post_fields']['title'], 'post_name' => $plan['target']['slug'], 'post_parent' => $plan['target']['parent'], 'post_author' => $author, 'post_content_filtered' => $marker ];
                        if ( ! empty( $plan['fixed_terms'] ) ) { $reservation['tax_input'] = $plan['fixed_terms']; }
                        try { $id = wp_insert_post( wp_slash( $reservation ), true ); } finally { remove_filter( 'wp_insert_post_data', $protect, PHP_INT_MAX ); }
                        if ( is_wp_error( $id ) || ! $id || self::reserved_post( $plan ) !== (int) $id ) { self::fail( 'create_unknown', 'WordPress did not confirm its reserved page. Reconcile this same operation.' ); }
                        $record['post_id'] = (int) $id; $record['state'] = 'reserved'; self::checkpoint( $key, $record );
                    }
                }
                $id = (int) $record['post_id']; if ( ! current_user_can( 'edit_post', $id ) ) { self::fail( 'permission', 'The configured actor cannot edit the retained page.' ); }
                if ( 'draft' === $plan['desired_status'] && ! Nova_Bridge_Suite_Publication_Policy::still_draft( $id ) && ! Nova_Bridge_Suite_Publication_Policy::legacy_draft( $plan, $id ) ) { self::fail( 'human_changed', 'The page is no longer a draft.' ); }
                $saved = in_array( $record['state'], [ 'saving', 'fields', 'saved', 'publishing' ], true );
                if ( $plan['target_post_id'] || $saved ) { self::checked( Nova_Bridge_Suite_Translation_Source::preflight( $plan, $id ) ); }
                if ( $record['state'] === 'saving' && self::pending_featured( $plan, $id ) ) {
                    $media = self::checked( Nova_Bridge_Suite_Native_Media::resolve( $plan['builder'] ?? 'elementor', $id, $plan['payload'], $operation, false ) );
                    self::checked( Nova_Bridge_Suite_Native_Media::apply_featured( $id, $media ) );
                }
                if ( $record['state'] === 'saving' ) { $saved = self::save_witnessed( $plan, $id, $record ); }
                elseif ( $saved ) { self::check_content( $plan, $id ); }
                if ( ! $saved ) {
                    if ( isset( $plan['custom_fields'] ) ) {
                        $fields = self::checked( Nova_Bridge_Suite_Stored_Custom_Fields::prepare( $plan['post_type'], $id, $plan['custom_template'], $plan['custom_fields'] ) );
                        if ( $fields !== $plan['custom_fields'] ) { self::fail( 'custom_changed', 'The native custom-field schema changed after planning.' ); }
                        $current = self::checked( Nova_Bridge_Suite_Stored_Custom_Fields::snapshot( $id, $fields, true ) );
                        if ( $plan['target_post_id'] && $current !== $plan['custom_before'] ) { self::fail( 'custom_changed', 'A mapped custom field changed after planning.' ); }
                        if ( ! isset( $record['custom_before'] ) ) { $record['custom_before'] = $current; }
                    }
                    $state = self::plan_state( $plan, $id );
                    if ( $plan['target_post_id'] ) {
                        $before = $plan['native_before']; $claimed = $before; $claimed['owner'] = self::owner( $plan );
                        // A lost ownership-marker response may be resumed only for this exact frozen plan.
                        if ( ! self::same_native_state( $state, $before ) && ! self::same_native_state( $state, $claimed ) ) { self::fail( 'human_changed', 'The existing page changed after planning.' ); }
                        self::check_url( $plan, $id );
                    }
                    elseif ( $state['reservation'] !== self::reservation_marker( $plan ) || $state['elements'] || '' !== $state['content'] || 'draft' !== $state['status'] ) { self::fail( 'reservation_changed', 'The reserved page changed before the native layout save.' ); }
                    update_post_meta( $id, self::OWNER, self::owner( $plan ) ); if ( get_post_meta( $id, self::OWNER, true ) !== self::owner( $plan ) ) { self::fail( 'storage', 'The page ownership marker was not retained.' ); }
                    if ( ! $plan['target_post_id'] ) {
                        self::checked( Nova_Bridge_Suite_Stored_Layout_Language::assign( $id, $plan['target'] ) );
                        self::checked( Nova_Bridge_Suite_Translation_Source::preflight( $plan, $id ) );
                    }
                    else { self::checked( Nova_Bridge_Suite_Stored_Layout_Language::verify( 'post_type:' . $plan['post_type'], $id, $plan['target'] ) ); }
                    // Import after reservation, but before the native-save checkpoint. An interrupted
                    // download/sideload can resume its journal without claiming the document was saved.
                    self::checked( Nova_Bridge_Suite_Native_Media::resolve( $plan['builder'] ?? 'elementor', $id, $plan['payload'], $operation, true, $plan['primary_image'] ?? [] ) );
                    if ( 'draft' === $plan['desired_status'] && ! Nova_Bridge_Suite_Publication_Policy::still_draft( $id ) && ! Nova_Bridge_Suite_Publication_Policy::legacy_draft( $plan, $id ) ) { self::fail( 'human_changed', 'The page was published during media preparation.' ); }
                    if ( ! $plan['target_post_id'] && ! isset( $record['reserved_save_digest'] ) ) {
                        $record['reserved_save_digest'] = self::reserved_save_digest( $plan, $id );
                    }
                    $record['state'] = 'saving'; self::checkpoint( $key, $record );
                    self::checked( self::save_with_term_policy( $plan, $id, static fn() => Nova_Bridge_Suite_Stored_Layout_Provider::apply( $plan['builder'] ?? 'elementor', $id, $plan['payload'], $plan['post_fields'], $operation ) ) );
                    self::check_content( $plan, $id );
                }
                // After the verified save (and again on a resumed one): another builder must not keep rendering the replaced page.
                if ( $plan['target_post_id'] && is_callable( [ 'Nova_Bridge_Suite_Recipe_Builders', 'release_carriers' ] ) ) { Nova_Bridge_Suite_Recipe_Builders::release_carriers( $id, $plan['builder'] ?? 'elementor' ); }
                if ( isset( $plan['custom_fields'] ) ) {
                    $write = ! in_array( $record['state'], [ 'saved', 'publishing' ], true );
                    if ( $write && 'fields' !== $record['state'] ) { $record['state'] = 'fields'; self::checkpoint( $key, $record ); }
                    self::checked( Nova_Bridge_Suite_Stored_Custom_Fields::finish( $plan, $id, $record['custom_before'], $write ) );
                }
                $record['state'] = 'saved'; self::checkpoint( $key, $record ); self::check_url( $plan, $id );
                if ( get_post_status( $id ) !== $plan['desired_status'] ) {
                    if ( 'draft' === $plan['desired_status'] && ! Nova_Bridge_Suite_Publication_Policy::legacy_draft( $plan, $id ) ) { self::fail( 'human_changed', 'The page is no longer a draft. Its status was left unchanged.' ); }
                    Nova_Bridge_Suite_Draft_Slug::for_post( $id, static function () use ( $plan, $id, &$record, $key ) {
                        // A resumed plan may predate an editor moving the existing target back to draft.
                        if ( $plan['target_post_id'] && 'publish' === $plan['desired_status'] && 'draft' === get_post_status( $id )
                            && class_exists( 'Nova_WordPress_Halo_Manifest' ) && Nova_WordPress_Halo_Manifest::protects_drafts() ) {
                            self::fail( 'human_changed', 'The existing page is now protected as a draft. Review the delivery again.' );
                        }
                        if ( ! in_array( get_post_status( $id ), [ 'draft', 'publish' ], true ) || wp_unique_post_slug( $plan['target']['slug'], $id, $plan['desired_status'], $plan['post_type'], $plan['target']['parent'] ) !== $plan['target']['slug'] ) { self::fail( 'publication', 'The page status or planned slug changed before publication.' ); }
                        $record['state'] = 'publishing'; self::checkpoint( $key, $record ); self::checked( self::save_with_term_policy( $plan, $id, static fn() => wp_update_post( [ 'ID' => $id, 'post_status' => $plan['desired_status'] ], true ) ) );
                    } );
                }
                return self::complete( $plan, $record );
            } ) ); } );
        } );
    }
    private static function verify_record( array $plan, array $record ): array {
        if ( isset( $plan['custom_fields'] ) ) { self::checked( Nova_Bridge_Suite_Stored_Custom_Fields::finish( $plan, (int) $record['post_id'], [], false ) ); }
        $state = self::check_content( $plan, (int) $record['post_id'] ); self::check_url( $plan, (int) $record['post_id'] );
        $digest = $record['native_digest'] ?? '';
        $matches = self::native_digest_matches( $state, $digest );
        if ( ! $matches && isset( $state['theme_presentation'], $plan['payload']['theme_presentation']['meta']['_crdt_document'] ) ) {
            // Older commits verified this exact entry before hashing it. Reconstruct only
            // that portion of the old hash from the sealed plan, never from another post.
            $state['theme_presentation']['meta']['_crdt_document'] = $plan['payload']['theme_presentation']['meta']['_crdt_document'];
            $matches = self::native_digest_matches( $state, $digest );
        }
        if ( ! $matches || $state['status'] !== $plan['desired_status'] ) { self::fail( 'human_changed', 'The generated page changed after its verified save.' ); }
        return self::result( $record );
    }
    public static function recover( array $plan, string $operation ) {
        return self::guard( static function () use ( $plan, $operation ) {
            self::assert_plan( $plan, $operation ); return self::locked( $plan, static function () use ( $plan, $operation ) {
                self::check_network_route( $plan );
                $record = self::option( self::operation_key( $operation ) );
                if ( ! $record ) {
                    if ( $plan['target_post_id'] && isset( $plan['custom_fields'] ) && self::checked( Nova_Bridge_Suite_Stored_Custom_Fields::snapshot( $plan['target_post_id'], $plan['custom_fields'], true ) ) !== $plan['custom_before'] ) { self::fail( 'custom_changed', 'A mapped custom field changed after planning.' ); }
                    if ( $plan['target_post_id'] && self::same_native_state( self::plan_state( $plan, $plan['target_post_id'] ), $plan['native_before'] ) && self::association( $plan['delivery_identity'], ! empty( $plan['compact_beaver_scope'] ) ) === $plan['association_before'] ) { return [ 'state' => 'not_committed', 'no_native_commit' => true, 'safe_to_apply' => true ]; }
                    if ( self::reserved_post( $plan ) || $plan['target_post_id'] ) { self::fail( 'orphaned_native', 'Native evidence exists without its journal. No second page will be created.' ); }
                    return [ 'state' => 'not_committed', 'no_native_commit' => true, 'safe_to_apply' => true ];
                }
                if ( ( $record['plan_digest'] ?? '' ) !== $plan['plan_digest'] ) { self::fail( 'operation_reused', 'The retained operation belongs to a different plan.' ); }
                if ( 'committed' === $record['state'] ) { self::verify_record( $plan, $record ); return self::complete( $plan, $record ); }
                $id = (int) ( $record['post_id'] ?: self::reserved_post( $plan ) );
                if ( $id && 'saving' === $record['state'] && ( self::pending_featured( $plan, $id ) || ! self::save_witnessed( $plan, $id, $record ) ) ) {
                    return [ 'state' => 'not_committed', 'no_native_commit' => false, 'safe_to_apply' => true, 'post_id' => $id ];
                }
                if ( $id && isset( $plan['custom_fields'] ) && in_array( $record['state'], [ 'saving', 'fields' ], true ) ) {
                    // Reconcile the builder save and any partially written custom fields under the same publication lock.
                    return [ 'state' => 'not_committed', 'no_native_commit' => false, 'safe_to_apply' => true, 'post_id' => $id ];
                }
                if ( $id && in_array( $record['state'], [ 'saving', 'saved', 'publishing' ], true ) ) {
                    if ( $record['state'] !== 'saving' ) { self::check_content( $plan, $id ); }
                    if ( get_post_status( $id ) === $plan['desired_status'] ) { $record['post_id'] = $id; return self::complete( $plan, $record ); }
                }
                if ( $id ) { return [ 'state' => 'not_committed', 'no_native_commit' => false, 'safe_to_apply' => true, 'post_id' => $id ]; }
                if ( 'creating' === $record['state'] ) { self::fail( 'create_unknown', 'The original page creation remains uncertain. No duplicate was created.' ); }
                return [ 'state' => 'not_committed', 'no_native_commit' => true, 'safe_to_apply' => true ];
            } );
        } );
    }
    public static function finish( array $plan, array $result ) { return self::verify( $plan, $result ); }
    /** Remote retirement permits a newer plan to adopt a uniquely reserved page.
     * Does not finish/publish the old content or invent a successful old receipt. */
    public static function supersede( array $plan, string $operation ) {
        return self::guard( static function () use ( $plan, $operation ) {
            self::assert_plan( $plan, $operation );
            return self::locked( $plan, static function () use ( $plan, $operation ) {
                $record = self::option( self::operation_key( $operation ) );
                if ( ! $record ) { return self::recover( $plan, $operation ); }
                if ( ( $record['plan_digest'] ?? '' ) !== $plan['plan_digest'] ) { self::fail( 'operation_reused', 'The retired operation belongs to another plan.' ); }
                $id = (int) ( $record['post_id'] ?: self::reserved_post( $plan ) );
                if ( ! $id ) {
                    if ( 'creating' === $record['state'] ) { self::fail( 'create_unknown', 'An uncertain creation has no unique reservation.' ); }
                    return [ 'state' => 'not_committed', 'no_native_commit' => true ];
                }
                $current = self::association( $plan['delivery_identity'], ! empty( $plan['compact_beaver_scope'] ) );
                if ( $current !== $plan['association_before'] && ( $current['operation_id'] ?? '' ) !== $operation ) { self::fail( 'association_changed', 'Another operation owns the URL.' ); }
                $association = $plan['delivery_identity'] + [ 'state' => 'retired', 'post_id' => $id, 'target' => $plan['target'], 'template_id' => $plan['template_id'], 'operation_id' => $operation, 'creation_operation' => self::owner( $plan )['creation_operation'] ];
                // Only a checkpointed post ID proves which demo disappeared. An uncertain insert still needs reconciliation.
                if ( ! empty( $record['post_id'] ) && self::deleted_demo( $association, $plan['target']['target_url'] ) ) {
                    $post = get_post( $id );
                    $owner = $post ? get_post_meta( $id, self::OWNER, true ) : '';
                    if ( $post && ( $post->post_type !== $plan['post_type'] || ! current_user_can( 'edit_post', $id ) ||
                        ( '' !== $owner && $owner !== self::owner( $plan ) ) ||
                        ( ! $plan['target_post_id'] && $post->post_content_filtered !== self::reservation_marker( $plan ) ) ) ) {
                        self::fail( 'ownership', 'The trashed demo does not match the retained operation.' );
                    }
                    $association['demo_removed'] = true;
                    self::checkpoint( self::association_key( $plan['delivery_identity'] ), $association );
                    return [ 'state' => 'retired', 'post_id' => $id, 'demo_removed' => true ];
                }
                if ( 'committed' === $record['state'] ) { self::verify_record( $plan, $record ); }
                $state = self::plan_state( $plan, $id );
                if ( ! current_user_can( 'edit_post', $id ) || $state['type'] !== $plan['post_type'] ||
                    ( ! $plan['target_post_id'] && $state['reservation'] !== self::reservation_marker( $plan ) ) ||
                    ( $state['owner'] !== '' && $state['owner'] !== self::owner( $plan ) ) ) { self::fail( 'ownership', 'The retired page identity cannot be reconciled.' ); }
                self::check_url( $plan, $id );
                $association['native_digest'] = self::digest( $state );
                foreach ( [ 'theme_presentation', 'elementor_document_settings' ] as $key ) { if ( isset( $plan['payload'][$key] ) ) { $association[$key] = $plan['payload'][$key]; } }
                self::retain_provider_scope( $association, $plan );
                self::checkpoint( self::association_key( $plan['delivery_identity'] ), $association );
                return [ 'state' => 'retired', 'post_id' => $id, 'native_digest' => $association['native_digest'] ];
            } );
        } );
    }
    public static function verify( array $plan, array $result ) {
        return self::guard( static function () use ( $plan, $result ) { self::assert_plan( $plan, $plan['operation_id'] ); $record = self::option( self::operation_key( $plan['operation_id'] ) ); if ( ! is_array( $record ) || 'committed' !== $record['state'] || $record['plan_digest'] !== $plan['plan_digest'] || $record['post_id'] !== ( $result['post_id'] ?? null ) ) { self::fail( 'unverified', 'A verified native save is required before publication confirmation.' ); } return self::verify_record( $plan, $record ); } );
    }
}

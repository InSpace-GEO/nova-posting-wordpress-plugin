<?php
require_once __DIR__ . '/class-nova-bridge-suite-publication-policy.php';
require_once __DIR__ . '/class-nova-bridge-suite-posting-actor.php';
/** Native writer for the NOVA-owned service and blog post types. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once __DIR__ . '/class-nova-bridge-suite-native-lock.php';
require_once __DIR__ . '/class-nova-wordpress-environment.php';
require_once __DIR__ . '/class-nova-bridge-suite-owned-cpt-media.php';
require_once __DIR__ . '/class-nova-bridge-suite-owned-cpt-seo.php';
require_once __DIR__ . '/class-nova-bridge-suite-stored-layout-language.php';
require_once __DIR__ . '/class-nova-bridge-suite-translation-source.php';
final class Nova_Bridge_Suite_Owned_CPT_Writer_Failure extends RuntimeException { public $reason; public function __construct( string $reason, string $message ) { $this->reason = $reason; parent::__construct( $message ); } }
final class Nova_Bridge_Suite_Owned_CPT_Writer {
    public const FORMAT = 'nova.owned-cpt/v1';
    private const OWNER = '_nova_owned_cpt_owner';
    private static function fail( string $reason, string $message ): void { throw new Nova_Bridge_Suite_Owned_CPT_Writer_Failure( $reason, $message ); }
    private static function guard( callable $work ) { try { return $work(); } catch ( Nova_Bridge_Suite_Owned_CPT_Writer_Failure $e ) { return new WP_Error( 'nova_owned_cpt_' . $e->reason, $e->getMessage(), [ 'status' => 409, 'blocked' => true ] ); } catch ( Throwable $e ) { return new WP_Error( 'nova_writer_ambiguous_commit', 'The native operation was interrupted; reconcile this operation before retrying.', [ 'status' => 409, 'blocked' => true ] ); } }
    private static function checked( $v ) { if ( is_wp_error( $v ) ) { self::fail( 'native', $v->get_error_message() ); } return $v; }
    private static function digest( $v ): string { return hash( 'sha256', Nova_Bridge_Suite_Writing_Adapter::canonical_json( $v ) ); }
    private static function option( string $key ) { wp_cache_delete( $key, 'options' ); return get_option( $key, null ); }
    private static function checkpoint( string $key, array $value ): void { if ( strlen( wp_json_encode( $value ) ) > 2097152 ) { self::fail( 'journal_size', 'The native operation exceeds its journal limit.' ); } if ( null === self::option( $key ) ) { add_option( $key, $value, '', false ); } else { update_option( $key, $value, false ); } if ( self::option( $key ) !== $value ) { self::fail( 'storage', 'Native progress could not be retained.' ); } }
    private static function opkey( string $operation ): string { return Nova_WordPress_Environment::key( 'nova_cpt_operation_' . hash( 'sha256', $operation ) ); }
    private static function locale( $value ): string {
        if ( ! is_string( $value ) || ! preg_match( '/^[a-z]{2,3}(?:[-_][a-z0-9]{2,8})*$/iD', $value ) ) { self::fail( 'association', 'The native URL association needs a verified delivery language.' ); }
        return strtolower( str_replace( '_', '-', $value ) );
    }
    private static function legacy_key( array $identity ): string { return Nova_WordPress_Environment::key( 'nova_cpt_url_' . hash( 'sha256', $identity['site_id'] . ':' . $identity['url_id'] ) ); }
    private static function assoc_key( array $identity ): string { return Nova_WordPress_Environment::key( 'nova_cpt_url_' . hash( 'sha256', $identity['site_id'] . ':' . $identity['url_id'] . ':' . self::locale( $identity['language'] ?? null ) ) ); }
    private static function assoc( array $identity ): ?array {
        $v = self::option( self::assoc_key( $identity ) ); $legacy = null === $v;
        // Keep legacy data intact so retained operation plans can still recover it.
        if ( $legacy ) { $v = self::option( self::legacy_key( $identity ) ); }
        if ( null !== $v && ( ! is_array( $v ) || ( $v['site_id'] ?? null ) !== $identity['site_id'] || ( $v['url_id'] ?? null ) !== $identity['url_id'] ) ) { self::fail( 'association', 'The native URL association needs reconciliation.' ); }
        if ( null !== $v && self::locale( $v['language'] ?? null ) !== self::locale( $identity['language'] ?? null ) ) {
            if ( $legacy ) { return null; }
            self::fail( 'association', 'The native URL association belongs to another delivery language.' );
        }
        return $v;
    }
    /** Native ownership stays outside the frozen plan and native snapshot formats. */
    private static function ownership( int $id, array $identity, bool $claim = false ): void {
        $wanted = [ 'format' => self::FORMAT, 'site_id' => $identity['site_id'], 'url_id' => $identity['url_id'], 'language' => self::locale( $identity['language'] ?? null ) ];
        $saved = get_post_meta( $id, self::OWNER, true );
        if ( '' !== $saved && $saved !== $wanted ) { self::fail( 'ownership', 'The native item belongs to another delivery or requires ownership reconciliation.' ); }
        if ( $claim && '' === $saved ) {
            if ( ! current_user_can( 'edit_post', $id ) ) { self::fail( 'permission', 'The actor cannot retain ownership of the native item.' ); }
            update_post_meta( $id, self::OWNER, $wanted );
            if ( get_post_meta( $id, self::OWNER, true ) !== $wanted ) { self::fail( 'storage', 'The native ownership marker could not be retained.' ); }
        }
    }
    /** Draft CPT permalinks may hide a reservation from canonical URL resolution. */
    private static function assert_unreserved( string $type, array $target ): void {
        if ( self::checked( Nova_Bridge_Suite_Translation_Source::reserved( $type, $target, self::FORMAT, self::OWNER ) ) ) {
            self::fail( 'ownership', 'This native path already has a reservation in the intended language.' );
        }
    }
    private static function config( array $content, array $configuration ): array {
        $local = $configuration['local'] ?? []; $template = $configuration['template'] ?? [];
        if ( ( $configuration['mode'] ?? '' ) !== 'owned_cpt_v3' || ( $content['kind'] ?? '' ) !== 'adaptation.delivery' || ( $content['schema_version'] ?? null ) !== 2 || ( $template['definition']['version'] ?? null ) !== 3 || self::digest( $template ) !== self::digest( $content['configuration'] ?? null ) || self::digest( $local ) !== ( $configuration['profile_digest'] ?? '' ) || ( $configuration['site_id'] ?? null ) !== ( $content['site_id'] ?? null ) || ! Nova_Bridge_Suite_Posting_Protocol::uuid( $content['site_id'] ?? null ) ) { self::fail( 'configuration', 'The delivery does not match its approved native CPT profile.' ); }
        foreach ( [ 'url_id', 'content_item_id', 'content_item_version_id' ] as $key ) { if ( ! is_string( $content[$key] ?? null ) || ! preg_match( '/^[1-9][0-9]{0,18}$/D', $content[$key] ) ) { self::fail( 'identity', 'The delivery needs verified content and URL identities.' ); } }
        if ( ! is_int( $content['version_number'] ?? null ) || $content['version_number'] < 1 ) { self::fail( 'identity', 'The delivery version is invalid.' ); }
        $type = $local['routing']['post_type'] ?? ''; if ( ! is_string( $type ) || ! preg_match( '/^[a-z0-9_-]+$/D', $type ) || ( $local['resource_id'] ?? '' ) !== 'post_type:' . $type || ( $local['routing']['operation'] ?? '' ) !== 'create' || ! in_array( $local['routing']['publication'] ?? '', [ 'publish', 'draft', 'preserve' ], true ) || ! is_array( $local['fields'] ?? null ) ) { self::fail( 'configuration', 'The native CPT route is invalid.' ); }
        return $local;
    }
    /** Resolve a site-relative path without changing the authenticated snapshot. */
    private static function target_url( $url, array $content, ?array &$network = null ) {
        return Nova_Bridge_Suite_Stored_Layout_Language::delivery_url( $url, $content['language'], $network, true, $content );
    }
    private static function creation( string $resource, string $url, string $language ) {
        return Nova_Bridge_Suite_Stored_Layout_Language::is_multilingual_post_provider()
            ? Nova_Bridge_Suite_Stored_Layout_Language::creation( $resource, $url, $language )
            : Nova_Bridge_Suite_Mapped_Content_Target::creation( $resource, $url );
    }
    private static function target( array $content, array $local, ?array &$network = null ): array {
        $association = self::assoc( $content ); $type = $local['routing']['post_type']; $resource = 'post_type:' . $type;
        $url = self::checked( self::target_url( $content['url'] ?? '', $content, $network ) );
        if ( $association ) {
            self::ownership( (int) ( $association['post_id'] ?? 0 ), $content );
            if ( ! in_array( $association['state'] ?? '', [ 'committed', 'retired' ], true ) || ( $association['content_item_id'] ?? '' ) !== $content['content_item_id'] || ( $association['template_id'] ?? '' ) !== ( $content['configuration']['id'] ?? null ) || ( $association['target']['target_url'] ?? '' ) !== self::checked( Nova_Bridge_Suite_Mapped_Content_Target::normalize_url( $url ) )['identity'] ) { self::fail( 'association', 'This URL belongs to a different or unfinished native operation.' ); }
            $previous = $association['content_item_version_id'] ?? ''; $current = $content['content_item_version_id']; if ( strlen( $current ) < strlen( $previous ) || ( strlen( $current ) === strlen( $previous ) && strcmp( $current, $previous ) <= 0 ) ) { self::fail( 'version', 'This content version is not newer than the retained version.' ); }
            $target = $association['target'];
            if ( Nova_Bridge_Suite_Stored_Layout_Language::is_multilingual_post_provider() ) {
                $target = self::checked( Nova_Bridge_Suite_Stored_Layout_Language::existing( $resource, (int) $association['post_id'], $url, $content['language'] ) );
            }
            return [ 'id' => (int) $association['post_id'], 'target' => $target, 'association' => $association ];
        }
        $found = Nova_Bridge_Suite_Stored_Layout_Language::resolve( $url, $resource, $content['language'] );
        if ( is_wp_error( $found ) ) { if ( 'nova_mapped_target_not_found' !== $found->get_error_code() ) { self::checked( $found ); } $target = self::checked( self::creation( $resource, $url, $content['language'] ) ); self::assert_unreserved( $type, $target ); return [ 'id' => 0, 'target' => $target, 'association' => null ]; }
        $id = (int) $found['reference_id']; $post = get_post( $id ); if ( ! $post || $post->post_type !== $type ) { self::fail( 'target', 'The resolved native item has a different post type.' ); }
        if ( '' !== get_post_meta( $id, self::OWNER, true ) || 0 === strpos( (string) $post->post_content_filtered, self::FORMAT . ':' ) ) { self::fail( 'ownership', 'This native item already has an owner or reservation. Reconcile its association before adopting it.' ); }
        $legacy = self::option( self::legacy_key( $content ) );
        if ( is_array( $legacy ) && (int) ( $legacy['post_id'] ?? 0 ) === $id && self::locale( $legacy['language'] ?? null ) !== self::locale( $content['language'] ?? null ) ) { self::fail( 'association', 'This native item belongs to another legacy delivery language.' ); }
        $target = Nova_Bridge_Suite_Stored_Layout_Language::is_multilingual_post_provider()
            ? self::checked( Nova_Bridge_Suite_Stored_Layout_Language::existing( $resource, $id, $url, $content['language'] ) )
            : [ 'slug' => $post->post_name, 'parent' => (int) $post->post_parent, 'target_url' => $found['requested_url'] ];
        return [ 'id' => $id, 'target' => $target, 'association' => null ];
    }
    public static function policy( array $content, array $configuration ) { return self::guard( static function () use ( $content, $configuration ) { $local = self::config( $content, $configuration ); $target = self::target( $content, $local ); $publication = Nova_Bridge_Suite_Publication_Policy::publication( $content, $local['routing']['publication'], $target['id'] ? (string) get_post_status( $target['id'] ) : '' ); return [ 'mode' => 'owned_cpt_v3', 'reference' => [ 'reference_type' => 'post', 'reference_id' => $target['id'] ], 'routing' => [ 'operation' => $target['id'] ? 'update' : 'create', 'publication' => ! $target['id'] && 'preserve' === $publication ? 'draft' : $publication ] ]; } ); }
    private static function state( int $id, array $keys ): array { clean_post_cache( $id ); $p = get_post( $id ); if ( ! $p || 'trash' === $p->post_status ) { self::fail( 'target_missing', 'The native item no longer exists.' ); } $meta = []; foreach ( $keys as $key ) { $meta[$key] = get_post_meta( $id, $key, true ); } return [ 'id' => $id, 'type' => $p->post_type, 'status' => $p->post_status, 'title' => $p->post_title, 'slug' => $p->post_name, 'parent' => (int) $p->post_parent, 'marker' => $p->post_content_filtered, 'meta' => $meta ]; }
    public static function plan( array $content, array $configuration, array $context ) { return self::guard( static function () use ( $content, $configuration, $context ) {
        $local = self::config( $content, $configuration ); $op = $context['operation_id'] ?? ''; if ( ! Nova_Bridge_Suite_Posting_Protocol::uuid( $op ) || ( isset( $context['business_result_id'] ) && $context['business_result_id'] !== $op ) || ( isset( $context['site_id'] ) && $context['site_id'] !== $content['site_id'] ) ) { self::fail( 'operation', 'A durable matching operation identity is required.' ); }
        $type = $local['routing']['post_type']; $object = get_post_type_object( $type ); if ( ! $object || empty( $object->show_in_rest ) || ! current_user_can( $object->cap->create_posts ?? $object->cap->edit_posts ) ) { self::fail( 'permission', 'The native CPT or actor is unavailable.' ); }
        $values = $content['destination_values'] ?? []; if ( ! is_array( $values ) ) { self::fail( 'values', 'The fitted values are invalid.' ); } $registered = get_registered_meta_keys( 'post', $type ); $meta = []; $title = null; $targets = []; $faq = []; $takeaways = []; $images = []; $image_alt = null; $seo_title = null; $seo_description = null;
        foreach ( $local['fields'] as $field => $definition ) { $path = $definition['target'] ?? ''; if ( ! is_string( $path ) || $field !== Nova_Bridge_Suite_Writing_Adapter::field_id( $path ) || isset( $targets[$path] ) || ! in_array( $definition['value_type'] ?? '', [ 'text', 'rich_text', 'url', 'email' ], true ) ) { self::fail( 'fields', 'The approved native field definitions are invalid.' ); } $targets[$path] = true; if ( ! array_key_exists( $field, $values ) || null === $values[$field] ) { continue; } if ( ! is_string( $values[$field] ) ) { self::fail( 'values', 'Native editorial fields must contain scalar text.' ); }
            if ( '/title' === $path ) { $title = sanitize_text_field( $values[$field] ); continue; }
            if ( '/@nova/seo/title' === $path ) { $seo_title = $values[$field]; continue; }
            if ( '/@nova/seo/description' === $path ) { $seo_description = $values[$field]; continue; }
            if ( '/image_alt' === $path ) { $image_alt = sanitize_text_field( $values[$field] ); continue; }
            if ( in_array( $path, [ '/featured_media', '/meta/sp_image_1', '/meta/sp_image_2' ], true ) ) {
                if ( 'url' !== $definition['value_type'] || ( '/featured_media' !== $path && ( 'service_page' !== $type || ! isset( $registered[substr( $path, 6 )] ) || empty( $registered[substr( $path, 6 )]['show_in_rest'] ) ) ) ) { self::fail( 'fields', 'An image destination is unavailable.' ); }
                if ( '' !== trim( $values[$field] ) ) { $images[$path] = $values[$field]; }
                continue;
            }
            if ( preg_match( '#^/meta/(sp_faq|blog_faqs)/([0-7])/(question|answer)$#D', $path, $m ) ) {
                if ( ! isset( $registered[$m[1]] ) || empty( $registered[$m[1]]['show_in_rest'] ) || ( $registered[$m[1]]['type'] ?? '' ) !== 'array' ) { self::fail( 'fields', 'A native FAQ field is unavailable.' ); }
                $faq[$m[1]][(int)$m[2]][$m[3]] = $values[$field]; continue;
            }
            if ( preg_match( '#^/meta/(blog_key_takeaways)/([0-4])$#D', $path, $m ) ) {
                if ( ! isset( $registered[$m[1]] ) || empty( $registered[$m[1]]['show_in_rest'] ) || ( $registered[$m[1]]['type'] ?? '' ) !== 'array' ) { self::fail( 'fields', 'A native takeaways field is unavailable.' ); }
                $takeaways[$m[1]][(int)$m[2]] = $values[$field]; continue;
            }
            if ( ! preg_match( '#^/meta/([a-zA-Z0-9_]+)$#D', $path, $m ) || ! isset( $registered[$m[1]] ) || empty( $registered[$m[1]]['show_in_rest'] ) || ( $registered[$m[1]]['type'] ?? '' ) === 'array' ) { self::fail( 'fields', 'A native field is not registered for the CPT REST API.' ); }
            $meta[$m[1]] = sanitize_meta( $m[1], $values[$field], 'post', $type );
        }
        foreach ( $faq as $key => $slots ) { ksort( $slots ); $items = []; $incomplete = false; foreach ( $slots as $parts ) { $q = trim( $parts['question'] ?? '' ); $a = trim( $parts['answer'] ?? '' ); if ( '' !== $q && '' !== $a ) { $items[] = [ 'question' => $q, 'answer' => $a ]; } elseif ( '' !== $q || '' !== $a ) { $incomplete = true; } } if ( $incomplete ) { error_log( 'NOVA CPT writer skipped an incomplete FAQ entry for operation ' . $op ); } if ( $items ) { $meta[$key] = sanitize_meta( $key, $items, 'post', $type ); } }
        foreach ( $takeaways as $key => $slots ) { ksort( $slots ); $items = array_values( array_filter( $slots, static function ( $v ) { return '' !== trim( $v ); } ) ); if ( $items ) { $meta[$key] = sanitize_meta( $key, $items, 'post', $type ); } }
        $network = null;
        $target = self::target( $content, $local, $network ); $publication = Nova_Bridge_Suite_Publication_Policy::publication( $content, $local['routing']['publication'], $target['id'] ? (string) get_post_status( $target['id'] ) : '' ); $status = 'preserve' === $publication ? ( $target['id'] ? get_post_status( $target['id'] ) : 'draft' ) : $publication; if ( ! in_array( $status, [ 'publish', 'draft' ], true ) || ( 'publish' === $status && ! current_user_can( $object->cap->publish_posts ) ) ) { self::fail( 'publication', 'The actor cannot use the intended publication state.' ); }
        if ( $target['id'] && ! current_user_can( 'edit_post', $target['id'] ) ) { self::fail( 'permission', 'The actor cannot edit the target item.' ); } if ( null === $title && ! $target['id'] ) { $title = str_replace( '-', ' ', $target['target']['slug'] ); } if ( null !== $title && '' === trim( $title ) ) { self::fail( 'title', 'The native title cannot be empty.' ); }
        $before_keys = array_keys( $meta ); foreach ( $images as $path => $url ) { $before_keys[] = '/featured_media' === $path ? '_thumbnail_id' : substr( $path, 6 ); } $before_keys = array_values( array_unique( $before_keys ) );
        $seo = Nova_Bridge_Suite_Owned_CPT_SEO::plan( $seo_title, $seo_description );
        self::checked( Nova_Bridge_Suite_Translation_Source::preflight( [ 'target' => $target['target'], 'delivery_identity' => $content, 'post_type' => $type ], $target['id'] ) );
        $p = [ 'format' => self::FORMAT, 'operation_id' => $op, 'context' => $context, 'site_id' => $content['site_id'], 'template_id' => $configuration['template']['id'], 'template_revision' => $configuration['template']['revision'], 'post_type' => $type, 'rest_base' => $object->rest_base ?: $type, 'target' => $target['target'], 'target_post_id' => $target['id'], 'association_before' => $target['association'], 'native_before_keys' => $before_keys, 'native_before' => $target['id'] ? self::state( $target['id'], $before_keys ) : null, 'seo' => $seo, 'seo_before' => $target['id'] ? Nova_Bridge_Suite_Owned_CPT_SEO::read( $target['id'], array_keys( $seo ) ) : null, 'title' => $title, 'meta' => $meta, 'images' => $images, 'image_alt' => $image_alt, 'desired_status' => $status, 'delivery_identity' => array_intersect_key( $content, array_flip( [ 'site_id', 'url_id', 'content_item_id', 'content_item_version_id', 'version_number', 'language', 'source_sha256', 'url_family' ] ) ) ];
        if ( 'draft' === $status && ! array_key_exists( 'publication_status', $content ) && 'publish' === ( $p['native_before']['status'] ?? '' ) ) { $p['legacy_draft'] = true; }
        if ( isset( $content['primary_image'] ) ) { $p['primary_image'] = $content['primary_image'] + [ 'page_slug' => $p['target']['slug'] ?? '' ]; }
        if ( null !== $network ) { $p['network_https_route'] = $network; }
        if ( strlen( wp_json_encode( $p ) ) > 786432 ) { self::fail( 'plan_size', 'The native plan exceeds its journal limit.' ); } $p['plan_digest'] = self::digest( $p ); return $p;
    } ); }
    private static function assert_plan( array $p, string $op ): void {
        $copy = $p; unset( $copy['plan_digest'] );
        if ( ( $p['format'] ?? '' ) !== self::FORMAT || ( $p['operation_id'] ?? '' ) !== $op || ! Nova_Bridge_Suite_Posting_Protocol::uuid( $op ) || self::digest( $copy ) !== ( $p['plan_digest'] ?? '' ) ) { self::fail( 'plan', 'The retained operation plan changed.' ); }
        if ( isset( $p['network_https_route'] ) ) { self::checked( Nova_WordPress_Delivery_Host::verify_network_plan( $p ) ); }
    }
    private static function locked( array $p, callable $work ) { global $wpdb; if ( ! isset( $wpdb->posts ) || ! preg_match( '/^[A-Za-z0-9_]+$/D', $wpdb->posts ) ) { self::fail( 'storage', 'Native storage is unavailable.' ); } $key = Nova_Bridge_Suite_Native_Lock::name( $wpdb, 'nova-cpt:', $wpdb->posts . ':' . $p['target']['target_url'], 50 ); if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $key ) ) ) { self::fail( 'busy', 'Another operation owns this URL.' ); } try { return $work(); } finally { $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $key ) ); } }
    private static function marker( array $p ): string { return self::FORMAT . ':' . $p['operation_id'] . ':' . $p['plan_digest']; }
    private static function reserved( array $p ): int { global $wpdb; $ids = $wpdb->get_col( $wpdb->prepare( 'SELECT ID FROM `' . $wpdb->posts . '` WHERE post_content_filtered = %s AND post_type = %s ORDER BY ID', self::marker( $p ), $p['post_type'] ) ); if ( ! empty( $wpdb->last_error ) || ! is_array( $ids ) || count( $ids ) > 1 ) { self::fail( 'reservation', 'The native reservation is ambiguous.' ); } return $ids ? (int) $ids[0] : 0; }
    private static function expected_meta( array $p ): array {
        $meta = $p['meta'];
        foreach ( $p['images'] ?? [] as $path => $url ) {
            $attachment = Nova_Bridge_Suite_Owned_CPT_Media::retained( $p['operation_id'], $url );
            if ( $attachment ) { $meta[ '/featured_media' === $path ? '_thumbnail_id' : substr( $path, 6 ) ] = (string) $attachment; }
        }
        return $meta;
    }
    private static function check( array $p, int $id ): array {
        if ( ! $p['target_post_id'] && isset( $p['context']['author_user_id'] ) && (int) get_post( $id )->post_author !== (int) $p['context']['author_user_id'] ) { self::fail( 'author', 'The created item does not have its selected author.' ); }
 self::ownership( $id, $p['delivery_identity'] ); $meta = self::expected_meta( $p ); $s = self::state( $id, array_keys( $meta ) ); if ( $s['type'] !== $p['post_type'] || $s['slug'] !== $p['target']['slug'] || $s['parent'] !== $p['target']['parent'] || ( null !== $p['title'] && $s['title'] !== $p['title'] ) || $s['meta'] !== $meta ) { self::fail( 'native_mismatch', 'The saved native fields do not match the intended values.' ); } return $s; }
    private static function finish_seo( array $p, array $r, int $id ): void {
        $writes = $p['seo'] ?? []; if ( ! $writes ) { return; }
        if ( ! current_user_can( 'edit_post', $id ) ) { self::fail( 'permission', 'The actor cannot update SEO metadata for this item.' ); }
        $before = $r['seo_before'] ?? null; if ( ! is_array( $before ) ) { self::fail( 'seo_journal', 'SEO recovery needs its retained original values.' ); }
        $current = Nova_Bridge_Suite_Owned_CPT_SEO::read( $id, array_keys( $writes ) );
        foreach ( $writes as $key => $value ) {
            if ( ( $current[$key] ?? null ) !== ( $before[$key] ?? null ) && ( $current[$key] ?? null ) !== [ 'exists' => true, 'value' => $value ] ) { self::fail( 'human_changed', 'SEO metadata changed after the publishing plan.' ); }
        }
        self::checked( Nova_Bridge_Suite_Owned_CPT_SEO::apply( $id, $writes ) );
    }
    private static function check_url( array $p, int $id ): void {
        if ( isset( $p['target']['native_language'] ) ) {
            self::checked( Nova_Bridge_Suite_Stored_Layout_Language::verify( 'post_type:' . $p['post_type'], $id, $p['target'] ) );
        }
        if ( 'publish' === get_post_status( $id ) ) { $url = self::checked( Nova_Bridge_Suite_Mapped_Content_Target::native_url( 'post_type:' . $p['post_type'], 'post', $id ) ); } else { if ( ! function_exists( 'get_sample_permalink' ) && is_file( ABSPATH . 'wp-admin/includes/post.php' ) ) { require_once ABSPATH . 'wp-admin/includes/post.php'; } if ( ! function_exists( 'get_sample_permalink' ) ) { self::fail( 'permalink', 'Cannot verify the draft permalink.' ); } $sample = get_sample_permalink( $id ); $url = str_replace( [ '%pagename%', '%postname%', '%' . $p['post_type'] . '%' ], $sample[1] ?? '', $sample[0] ?? '' );
            if ( isset( $p['target']['native_language'] ) ) { $url = self::checked( Nova_Bridge_Suite_Stored_Layout_Language::draft_url( $url, $p['target'] ) ); } } if ( self::checked( Nova_Bridge_Suite_Mapped_Content_Target::normalize_url( $url ) )['identity'] !== $p['target']['target_url'] ) { self::fail( 'permalink', 'The saved URL differs from the planned URL.' ); } }
    private static function result( array $r ): array { return [ 'state' => 'complete', 'operation_id' => $r['plan']['operation_id'], 'post_id' => (int) $r['post_id'], 'cms_post_status' => get_post_status( $r['post_id'] ), 'url' => isset( $r['plan']['target']['native_language'] ) ? $r['plan']['target']['target_url'] : get_permalink( $r['post_id'] ), 'native_digest' => $r['native_digest'] ]; }
    private static function complete( array $p, array $r ): array { $s = self::check( $p, (int) $r['post_id'] ); self::check_url( $p, (int) $r['post_id'] ); if ( ! Nova_Bridge_Suite_Owned_CPT_SEO::matches( (int) $r['post_id'], $p['seo'] ?? [] ) ) { self::fail( 'seo_mismatch', 'The SEO metadata is not yet confirmed.' ); } if ( $s['status'] !== $p['desired_status'] ) { self::fail( 'publication', 'The native publication state differs from the plan.' ); } self::ownership( (int) $r['post_id'], $p['delivery_identity'], true ); self::checked( Nova_Bridge_Suite_Translation_Source::link( $p, (int) $r['post_id'] ) ); $r['state'] = 'committed'; $r['native_digest'] = self::digest( $s ); self::checkpoint( self::opkey( $p['operation_id'] ), $r ); $a = $p['delivery_identity'] + [ 'state' => 'committed', 'post_id' => (int) $r['post_id'], 'target' => $p['target'], 'template_id' => $p['template_id'], 'operation_id' => $p['operation_id'] ]; $current = self::assoc( $p['delivery_identity'] ); if ( $current !== $a && $current !== $p['association_before'] && ( $current['operation_id'] ?? '' ) !== $p['operation_id'] ) { self::fail( 'association', 'Another native operation acquired this URL.' ); } self::checkpoint( self::assoc_key( $p['delivery_identity'] ), $a ); return self::result( $r ); }
    public static function apply( array $p, string $op ) { return self::guard( static function () use ( $p, $op ) { self::assert_plan( $p, $op ); return self::locked( $p, static function () use ( $p, $op ) {
        $work = static function () use ( $p, $op ) {
        $type = get_post_type_object( $p['post_type'] );
        if ( ! $type || ! current_user_can( $type->cap->create_posts ?? $type->cap->edit_posts ) || ( 'publish' === $p['desired_status'] && ! current_user_can( $type->cap->publish_posts ) ) ) { self::fail( 'permission', 'The actor no longer has the native CPT permissions required by this plan.' ); }
        $key = self::opkey( $op ); $r = self::option( $key ); if ( $r && ( $r['plan_digest'] ?? '' ) !== $p['plan_digest'] ) { self::fail( 'operation', 'The operation belongs to a different plan.' ); } if ( $r && 'committed' === $r['state'] ) { self::check( $p, (int) $r['post_id'] ); return self::complete( $p, $r ); }
        $author = self::checked( Nova_Bridge_Suite_Posting_Actor::author_id( $p['context'] ) );
        if ( ! $r ) { if ( self::assoc( $p['delivery_identity'] ) !== $p['association_before'] ) { self::fail( 'association', 'The URL association changed after planning.' ); } $r = [ 'state' => 'prepared', 'plan_digest' => $p['plan_digest'], 'plan' => $p, 'post_id' => $p['target_post_id'] ]; self::checkpoint( $key, $r ); }
        $current = self::assoc( $p['delivery_identity'] ); if ( $current !== $p['association_before'] && ( $current['operation_id'] ?? '' ) !== $op ) { self::fail( 'association', 'Another native operation acquired this URL.' ); }
        if ( ! $r['post_id'] ) { $id = self::reserved( $p ); if ( $id ) { $r['post_id'] = $id; $r['state'] = 'reserved'; self::checkpoint( $key, $r ); } elseif ( 'creating' === $r['state'] ) { self::fail( 'create_unknown', 'Creation is uncertain; no duplicate was created.' ); } else {
            if ( ! Nova_Bridge_Suite_Posting_Actor::can_reserve( $author, $p['post_type'] ) ) { self::fail( 'permission', 'The execution account cannot create a draft for this author.' ); }
            self::checked( Nova_Bridge_Suite_Translation_Source::preflight( $p, 0 ) );
            self::assert_unreserved( $p['post_type'], $p['target'] ); self::checked( self::creation( 'post_type:' . $p['post_type'], $p['target']['target_url'], $p['delivery_identity']['language'] ) ); self::checkpoint( self::assoc_key( $p['delivery_identity'] ), $p['delivery_identity'] + [ 'state' => 'pending', 'operation_id' => $op, 'post_id' => 0 ] ); $r['state'] = 'creating'; self::checkpoint( $key, $r ); $marker = self::marker( $p ); $protect = static function ( $data, $postarr, $raw ) use ( $marker ) { if ( ( $raw['post_content_filtered'] ?? null ) === $marker ) { $data['post_content_filtered'] = $marker; } return $data; }; add_filter( 'wp_insert_post_data', $protect, PHP_INT_MAX, 3 ); try { $id = wp_insert_post( wp_slash( [ 'post_type' => $p['post_type'], 'post_status' => 'draft', 'post_title' => $p['title'], 'post_name' => $p['target']['slug'], 'post_parent' => $p['target']['parent'], 'post_author' => $author, 'post_content_filtered' => $marker ] ), true ); } finally { remove_filter( 'wp_insert_post_data', $protect, PHP_INT_MAX ); } if ( is_wp_error( $id ) || ! $id || self::reserved( $p ) !== (int) $id ) { self::fail( 'create_unknown', 'WordPress did not confirm the reserved item.' ); } $r['post_id'] = (int) $id; $r['state'] = 'reserved'; self::checkpoint( $key, $r );
        } }
        $id = (int) $r['post_id']; if ( ! current_user_can( 'edit_post', $id ) ) { self::fail( 'permission', 'The actor cannot edit the target item.' ); }
        if ( 'draft' === $p['desired_status'] && ! Nova_Bridge_Suite_Publication_Policy::still_draft( $id ) && ! Nova_Bridge_Suite_Publication_Policy::legacy_draft( $p, $id ) ) { self::fail( 'human_changed', 'The target is no longer a draft.' ); }
        if ( isset( $p['target']['native_language'] ) ) {
            if ( ! $p['target_post_id'] && 'reserved' === $r['state'] ) { self::checked( Nova_Bridge_Suite_Stored_Layout_Language::assign( $id, $p['target'] ) ); }
            self::checked( Nova_Bridge_Suite_Stored_Layout_Language::verify( 'post_type:' . $p['post_type'], $id, $p['target'] ) );
            self::checked( Nova_Bridge_Suite_Translation_Source::preflight( $p, $id ) );
        }
        if ( in_array( $r['state'], [ 'saving', 'saved' ], true ) ) { self::check( $p, $id ); self::finish_seo( $p, $r, $id ); } else { if ( $p['target_post_id'] && self::state( $id, $p['native_before_keys'] ?? array_keys( $p['meta'] ) ) !== $p['native_before'] ) { self::fail( 'human_changed', 'The native item changed after planning.' ); } if ( ! $p['target_post_id'] && self::state( $id, [] )['marker'] !== self::marker( $p ) ) { self::fail( 'reservation', 'The native reservation changed.' ); }
            self::check_url( $p, $id ); if ( wp_unique_post_slug( $p['target']['slug'], $id, $p['desired_status'], $p['post_type'], $p['target']['parent'] ) !== $p['target']['slug'] ) { self::fail( 'permalink', 'The native slug is no longer available.' ); }
            self::ownership( $id, $p['delivery_identity'], true );
            foreach ( $p['images'] ?? [] as $path => $url ) { Nova_Bridge_Suite_Owned_CPT_Media::resolve( $op, $url, $id, ($p['images']['/featured_media'] ?? null) === $url ? ( $p['image_alt'] ?? null ) : null, $p['primary_image'] ?? [] ); }
            if ( 'draft' === $p['desired_status'] && ! empty( $p['images'] ) && ! Nova_Bridge_Suite_Publication_Policy::still_draft( $id ) && ! Nova_Bridge_Suite_Publication_Policy::legacy_draft( $p, $id ) ) { self::fail( 'human_changed', 'The target was published during media preparation.' ); }
            $desired_meta = self::expected_meta( $p ); $featured = $desired_meta['_thumbnail_id'] ?? null; unset( $desired_meta['_thumbnail_id'] );
            $seo_before = Nova_Bridge_Suite_Owned_CPT_SEO::read( $id, array_keys( $p['seo'] ?? [] ) );
            if ( $p['target_post_id'] && $seo_before !== ( $p['seo_before'] ?? [] ) ) { self::fail( 'human_changed', 'SEO metadata changed after the publishing plan.' ); }
            $r['seo_before'] = $seo_before; $r['state'] = 'saving'; self::checkpoint( $key, $r ); $request = new WP_REST_Request( 'POST', '/wp/v2/' . $p['rest_base'] . '/' . $id ); if ( null !== $p['title'] ) { $request->set_param( 'title', $p['title'] ); } if ( $desired_meta ) { $request->set_param( 'meta', $desired_meta ); } if ( null !== $featured ) { $request->set_param( 'featured_media', (int) $featured ); } $request->set_param( 'status', $p['desired_status'] ); $response = rest_do_request( $request ); if ( is_wp_error( $response ) || ! is_object( $response ) || $response->get_status() >= 400 ) { self::fail( 'save_unknown', 'The native CPT REST save was not confirmed; reconcile the operation.' ); } self::check( $p, $id ); self::finish_seo( $p, $r, $id );
        }
        return self::complete( $p, $r );
        };
        return isset( $p['target']['native_language'] ) ? self::checked( Nova_Bridge_Suite_Stored_Layout_Language::with_context( $p['target'], $work ) ) : $work();
    } ); } ); }
    public static function recover( array $p, string $op ) { return self::guard( static function () use ( $p, $op ) { self::assert_plan( $p, $op ); return self::locked( $p, static function () use ( $p, $op ) { $r = self::option( self::opkey( $op ) ); if ( ! $r ) { if ( $p['target_post_id'] ) { self::ownership( (int) $p['target_post_id'], $p['delivery_identity'] ); } if ( self::reserved( $p ) ) { self::fail( 'orphaned', 'The native reservation has no retained journal.' ); } if ( $p['target_post_id'] && self::state( $p['target_post_id'], $p['native_before_keys'] ?? array_keys( $p['meta'] ) ) !== $p['native_before'] ) { self::fail( 'human_changed', 'The native item changed after planning.' ); } return [ 'state' => 'not_committed', 'no_native_commit' => true, 'safe_to_apply' => true ]; } if ( ( $r['plan_digest'] ?? '' ) !== $p['plan_digest'] ) { self::fail( 'operation', 'The operation belongs to a different plan.' ); } if ( 'committed' === $r['state'] ) { return self::complete( $p, $r ); } $id = (int) ( $r['post_id'] ?: self::reserved( $p ) ); if ( $id ) { self::ownership( $id, $p['delivery_identity'] ); } if ( $id && 'saving' === $r['state'] ) { self::check( $p, $id ); if ( get_post_status( $id ) === $p['desired_status'] ) { self::finish_seo( $p, $r, $id ); $r['post_id'] = $id; return self::complete( $p, $r ); } self::fail( 'save_unknown', 'The native save is incomplete and requires reconciliation.' ); } if ( $id ) { return [ 'state' => 'not_committed', 'no_native_commit' => false, 'safe_to_apply' => true, 'post_id' => $id ]; } if ( 'creating' === $r['state'] ) { self::fail( 'create_unknown', 'Creation remains uncertain; no duplicate was created.' ); } return [ 'state' => 'not_committed', 'no_native_commit' => true, 'safe_to_apply' => true ]; } ); } ); }
    public static function finish( array $p, array $r ) { return self::verify( $p, $r ); }
    /** Retain a known target for replacement without completing the old REST/SEO write. */
    public static function supersede( array $p, string $op ) {
        return self::guard( static function () use ( $p, $op ) {
            self::assert_plan( $p, $op );
            return self::locked( $p, static function () use ( $p, $op ) {
                $r = self::option( self::opkey( $op ) );
                if ( ! $r ) { return self::recover( $p, $op ); }
                if ( ( $r['plan_digest'] ?? '' ) !== $p['plan_digest'] ) { self::fail( 'operation', 'The retired operation belongs to another plan.' ); }
                if ( 'committed' === $r['state'] ) { self::checked( self::verify( $p, [ 'post_id' => (int) $r['post_id'] ] ) ); }
                $id = (int) ( $r['post_id'] ?: self::reserved( $p ) );
                if ( ! $id ) {
                    if ( 'creating' === $r['state'] ) { self::fail( 'create_unknown', 'An uncertain creation has no unique reservation.' ); }
                    return [ 'state' => 'not_committed', 'no_native_commit' => true ];
                }
                if ( ! current_user_can( 'edit_post', $id ) || ( get_post( $id )->post_type ?? null ) !== $p['post_type'] ||
                    ( ! $p['target_post_id'] && self::state( $id, [] )['marker'] !== self::marker( $p ) ) ) { self::fail( 'reservation', 'The retired native target cannot be reconciled.' ); }
                self::check_url( $p, $id ); $current = self::assoc( $p['delivery_identity'] );
                if ( $current !== $p['association_before'] && ( $current['operation_id'] ?? '' ) !== $op ) { self::fail( 'association', 'Another operation owns the URL.' ); }
                self::ownership( $id, $p['delivery_identity'], true );
                self::checkpoint( self::assoc_key( $p['delivery_identity'] ), $p['delivery_identity'] + [ 'state' => 'retired', 'post_id' => $id, 'target' => $p['target'], 'template_id' => $p['template_id'], 'operation_id' => $op ] );
                return [ 'state' => 'retired', 'post_id' => $id ];
            } );
        } );
    }
    public static function verify( array $p, array $result ) { return self::guard( static function () use ( $p, $result ) { self::assert_plan( $p, $p['operation_id'] ); $r = self::option( self::opkey( $p['operation_id'] ) ); if ( ! is_array( $r ) || 'committed' !== $r['state'] || ( $r['plan_digest'] ?? '' ) !== $p['plan_digest'] || (int) $r['post_id'] !== ( $result['post_id'] ?? 0 ) ) { self::fail( 'unverified', 'A verified native save is required.' ); } $s = self::check( $p, (int) $r['post_id'] ); self::check_url( $p, (int) $r['post_id'] ); if ( self::digest( $s ) !== $r['native_digest'] || $s['status'] !== $p['desired_status'] || ! Nova_Bridge_Suite_Owned_CPT_SEO::matches( (int) $r['post_id'], $p['seo'] ?? [] ) ) { self::fail( 'human_changed', 'The native item changed after its verified save.' ); } return self::result( $r ); } ); }
}

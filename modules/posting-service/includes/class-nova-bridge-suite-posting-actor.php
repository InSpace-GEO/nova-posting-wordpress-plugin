<?php
/** Eligible site members and the suggested author for a new connection. */
defined( 'ABSPATH' ) || exit;
require_once dirname( __DIR__, 3 ) . '/includes/editorial-post-types.php';

final class Nova_Bridge_Suite_Posting_Actor {
    public const CONNECTION_OPTION = 'nova_bridge_posting_connection';
    private const BATCH = 250;

    private static function content_types(): array {
        return array_filter( get_post_types( [ 'public' => true, 'show_ui' => true ], 'objects' ), 'nova_bridge_suite_is_editorial_post_type' );
    }

    private static function publishing_types(): array {
        return array_filter( self::content_types(), static function ( $type ) {
            // Product posts contribute to activity but have no supported native posting writer.
            return ! empty( $type->show_in_rest ) && 'product' !== $type->name && ! empty( $type->cap->edit_posts ) && ! empty( $type->cap->publish_posts );
        } );
    }

    private static function can_post( $user, array $types, bool $draft = false ): bool {
        if ( ! empty( $user->spam ) || ! empty( $user->deleted ) ) { return false; }
        foreach ( $types as $type ) {
            $caps = $type->cap;
            if ( user_can( $user, $caps->create_posts ?? $caps->edit_posts )
                && user_can( $user, $caps->edit_posts ) && ( $draft || user_can( $user, $caps->publish_posts ) ) ) { return true; }
        }
        return false;
    }

    public static function eligible( int $id ): bool {
        if ( $id < 1 ) { return false; }
        $user = get_userdata( $id );
        if ( ! $user || ( ! is_user_member_of_blog( $id, get_current_blog_id() ) && ! user_can( $user, 'manage_options' ) ) ) { return false; }
        if ( $id === self::dedicated_id() ) { return self::dedicated_eligible( $id ); }
        return self::can_post( $user, self::publishing_types() );
    }

    /** null leaves this site unchanged. Zero means an invalid configuration, never a fallback. */
    public static function configured_id(): ?int {
        if ( ! defined( 'NOVA_POSTING_ACTOR_USER_ID' ) ) { return null; }
        $id = NOVA_POSTING_ACTOR_USER_ID;
        if ( is_multisite() ) {
            if ( ! is_array( $id ) ) { return 0; }
            $site = get_current_blog_id();
            if ( ! array_key_exists( $site, $id ) ) { return null; }
            $id = $id[$site];
        }
        return self::positive_id( $id );
    }

    public static function positive_id( $id ): int {
        if ( ! is_int( $id ) && ! is_string( $id ) ) { return 0; }
        return (int) $id > 0 && (string) (int) $id === (string) $id ? (int) $id : 0;
    }

    /** A deployment pin takes precedence. A missing former pin must never turn into a local choice. */
    public static function dedicated_id( ?array $saved = null ): ?int {
        $configured = self::configured_id();
        if ( null !== $configured ) { return $configured; }
        if ( null === $saved ) {
            $saved = function_exists( 'get_option' ) ? get_option( self::CONNECTION_OPTION, [] ) : [];
        }
        if ( empty( $saved['dedicated_actor'] ) && empty( $saved['dashboard_actor'] ) ) { return null; }
        if ( empty( $saved['dedicated_actor'] ) || true !== ( $saved['dashboard_actor'] ?? false ) ) { return 0; }
        return self::positive_id( $saved['actor_user_id'] ?? 0 );
    }

    /** A dedicated actor must belong to this site, even on networks with super administrators. */
    public static function dedicated_eligible( int $id ): bool {
        return self::can_execute( $id, self::publishing_types() );
    }

    /** Reuse the author query and resolve the site's publishing types once for the whole list. */
    public static function execution_choices( array $authors, int $selected ): array {
        $types = self::publishing_types();
        $choices = [];
        foreach ( $authors as $id => $name ) {
            if ( self::can_execute( $id, $types ) ) { $choices[$id] = $name; }
        }
        // A selected member can have a dynamic publishing grant that is absent from the query.
        if ( $selected > 0 && ! isset( $authors[$selected] ) && self::can_execute( $selected, $types ) ) {
            $user = get_userdata( $selected );
            if ( $user ) { $choices[$selected] = $user->display_name; }
        }
        return $choices;
    }

    private static function can_execute( int $id, array $types ): bool {
        if ( $id < 1 || ! is_user_member_of_blog( $id, get_current_blog_id() ) ) { return false; }
        if ( is_multisite() && is_super_admin( $id ) ) { return false; }
        $user = get_userdata( $id );
        if ( ! $user ) { return false; }
        // Check effective grants, including custom roles with administrative capabilities.
        foreach ( [
            'manage_options', 'activate_plugins', 'install_plugins', 'update_plugins', 'edit_plugins',
            'edit_themes', 'edit_users', 'create_users', 'promote_users', 'delete_users', 'manage_network',
            'delete_plugins', 'update_core', 'install_themes', 'update_themes', 'delete_themes', 'switch_themes', 'edit_theme_options', 'remove_users',
            'manage_network_users', 'manage_network_plugins', 'manage_network_themes', 'manage_network_options',
        ] as $cap ) {
            if ( user_can( $user, $cap ) ) { return false; }
        }
        return self::can_post( $user, $types, true );
    }

    /** Eligibility lets a member receive work. Only a native draft can skip publication rights. */
    public static function can_deliver( int $id, string $writer, array $context, array $plan = [] ): bool {
        $native = in_array( $writer, [ 'local_rules', 'stored_layout_v3', 'owned_cpt_v3', 'fixed_mapping' ], true );
        $target = (int) ( $context['target_post_id'] ?? 0 );
        $draft = $native && 'draft' === ( $context['desired_status'] ?? null )
            && 'draft' === ( $plan['desired_status'] ?? 'draft' )
            && 'draft' === ( $plan['context']['desired_status'] ?? 'draft' );
        $user = get_userdata( $id );
        if ( ! $user ) { return false; }
        if ( $draft ) {
            return ! $target || 'draft' === get_post_status( $target );
        }
        // Native writers also check the exact new post type and fields during planning and apply.
        if ( ( $native || 'dictionary_translation' === $writer ) && ( $target || ! empty( $plan['post_type'] ) ) ) {
            $type = get_post_type_object( $target ? get_post_type( $target ) : $plan['post_type'] );
            return ! empty( $type->cap->publish_posts ) && user_can( $user, $type->cap->publish_posts );
        }
        return self::can_post( $user, self::publishing_types() );
    }

    /** A dedicated user must be able to edit a draft attributed to someone else before reserving it. */
    public static function can_reserve( int $author, string $post_type ): bool {
        $id = self::dedicated_id();
        if ( null === $id ) { return true; }
        if ( ! $id || get_current_user_id() !== $id ) { return false; }
        if ( $id === $author ) { return true; }
        $type = get_post_type_object( $post_type );
        return ! empty( $type->cap->edit_others_posts ) && current_user_can( $type->cap->edit_others_posts );
    }

    /** Attribution requires an active site member, independently of publishing capabilities. */
    public static function author_eligible( int $id ): bool {
        if ( $id < 1 || ! is_user_member_of_blog( $id, get_current_blog_id() ) ) { return false; }
        $user = get_userdata( $id );
        return $user && empty( $user->spam ) && empty( $user->deleted );
    }

    /** Older local plans attributed new content to their executing user. */
    public static function author_id( array $context ) {
        if ( ! array_key_exists( 'author_user_id', $context ) ) { return get_current_user_id(); }
        $id = (int) $context['author_user_id'];
        return self::author_eligible( $id ) ? $id : new WP_Error( 'nova_posting_author', 'The selected author is no longer an active member of this WordPress site.', [ 'status' => 403 ] );
    }

    /** Keep publisher suggestions stable. The settings selectors can also include draft writers. */
    public static function choices( int $selected = 0, bool $include_drafts = false ): array {
        $choices = [];
        $types = self::publishing_types();
        if ( ! $types ) { return []; }
        $caps = [];
        foreach ( $types as $type ) {
            $caps[] = $type->cap->publish_posts;
            if ( $include_drafts ) { $caps[] = $type->cap->edit_posts; }
        }
        $caps = array_values( array_unique( $caps ) );
        $site = get_current_blog_id();
        for ( $offset = 0; ; $offset += self::BATCH ) {
            $users = get_users( [ 'blog_id' => $site, 'capability__in' => $caps, 'fields' => 'all', 'number' => self::BATCH, 'offset' => $offset, 'orderby' => 'ID', 'order' => 'ASC' ] );
            foreach ( $users as $user ) {
                if ( self::can_post( $user, $types, $include_drafts ) ) { $choices[ (int) $user->ID ] = $user->display_name; }
            }
            if ( count( $users ) < self::BATCH ) { break; }
        }
        // Super admins and an explicitly selected user can hold permission without a stored grant.
        $extra = $selected > 0 && ! isset( $choices[ $selected ] ) ? [ get_userdata( $selected ) ] : [];
        if ( is_multisite() ) {
            foreach ( get_super_admins() as $login ) {
                $extra[] = get_user_by( 'login', $login );
            }
        }
        foreach ( $extra as $user ) {
            if ( $user && ! isset( $choices[ $user->ID ] ) && self::author_eligible( (int) $user->ID ) ) {
                $choices[ (int) $user->ID ] = $user->display_name;
            }
        }
        natcasesort( $choices );
        return $choices;
    }

    /** Count published content in bulk; ties, including empty sites, use the lowest user ID. */
    public static function default_id( ?array $choices = null ): int {
        $ids = array_keys( $choices ?? self::choices() );
        if ( ! $ids ) { return 0; }
        $types = array_keys( self::content_types() );
        sort( $ids, SORT_NUMERIC );
        $best = 0;
        $highest = -1;
        foreach ( array_chunk( $ids, self::BATCH ) as $batch ) {
            $counts = count_many_users_posts( $batch, $types, true );
            foreach ( $batch as $id ) {
                $count = (int) ( $counts[ $id ] ?? 0 );
                if ( $count > $highest ) { $best = $id; $highest = $count; }
            }
        }
        return $best;
    }
}

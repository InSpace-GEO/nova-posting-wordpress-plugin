<?php
/** Best4U and Onwise use the same named ACF options repeater. */
defined( 'ABSPATH' ) || exit;

final class Nova_Mapping_Best4U_FAQ {
    private const GROUPS = 'field_5dde800e2d17d';
    private const NAME = 'field_5dde897c2d183';
    private const COLUMNS = 'field_5dde81af2d182';
    private const ITEMS = 'field_5dde80d02d17e';
    public const QUESTION = 'field_5dde812a2d17f';
    public const ANSWER = 'field_5dde81362d180';

    private static function groups(): array {
        // Re-read after acquiring the writer lock, including inside a long-running delivery request.
        if ( function_exists( 'acf_flush_value_cache' ) ) { acf_flush_value_cache( 'options', 'faq_shortcodes' ); }
        return (array) ( get_field( self::GROUPS, 'options', false ) ?: [] );
    }

    public static function capture( string $shortcode ): ?array {
        if ( ! function_exists( 'get_field' ) || ! preg_match( '~^\[(Best4FAQ|OnwiseFAQ)\s+name=(["\x27])([^"\x27\[\]]+)\2\s*/?\]$~D', trim( $shortcode ), $match )
            || ( $GLOBALS['shortcode_tags'][$match[1]] ?? null ) !== 'onwise_faq' ) { return null; }
        $rows = array_values( array_filter( self::groups(), static fn( $row ) => ( $row[self::NAME] ?? '' ) === $match[3] ) );
        if ( 1 !== count( $rows ) || empty( $rows[0][self::ITEMS] ) ) { return null; }
        return [ 'tag' => $match[1], 'row' => $rows[0], 'items' => $rows[0][self::ITEMS] ];
    }

    public static function shortcode( int $post_id, string $node, array $faq ): string {
        $name = self::name( $post_id, $node );
        return '[' . $faq['tag'] . ' name="' . $name . '"]';
    }

    private static function name( int $id, string $node ): string {
        return 'nova-' . $id . '-' . substr( hash_hmac( 'sha256', $node, wp_salt( 'auth' ) ), 0, 16 );
    }

    private static function expected( int $id, string $node, array $faq ): array {
        return array_replace( $faq['row'], [ self::NAME => self::name( $id, $node ), self::ITEMS => $faq['items'] ] );
    }

    public static function snapshot( int $id, string $node ): array {
        if ( ! function_exists( 'get_field' ) ) { return []; }
        $name = self::name( $id, $node );
        return array_values( array_filter( self::groups(), static fn( $row ) => ( $row[self::NAME] ?? '' ) === $name ) );
    }

    public static function verify( int $id, string $node, array $faq ): bool {
        $matches = self::snapshot( $id, $node );
        return 1 === count( $matches ) && $matches[0] == self::expected( $id, $node, $faq );
    }

    public static function save( int $id, string $node, array $faq ) {
        if ( ! function_exists( 'add_row' ) || ( $GLOBALS['shortcode_tags'][$faq['tag']] ?? null ) !== 'onwise_faq' ) {
            return new WP_Error( 'nova_best4u_missing', 'Activate Best4U FAQ and ACF Pro before saving the mapped group.' );
        }
        if ( ! class_exists( 'Nova_Bridge_Suite_Native_Lock' ) ) {
            require_once dirname( __DIR__, 2 ) . '/posting-service/includes/class-nova-bridge-suite-native-lock.php';
        }
        global $wpdb;
        $lock = Nova_Bridge_Suite_Native_Lock::name( $wpdb, 'nova-faq:', $wpdb->options . ':best4u', 48 );
        if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {
            return new WP_Error( 'nova_best4u_busy', 'Another FAQ group is being saved. Retry this delivery.' );
        }
        try {
            $row = self::expected( $id, $node, $faq );
            $groups = self::groups();
            $matches = array_keys( array_filter( $groups, static fn( $group ) => ( $group[self::NAME] ?? '' ) === $row[self::NAME] ) );
            if ( count( $matches ) > 1 ) { return new WP_Error( 'nova_best4u_ambiguous', 'The destination FAQ name occurs more than once.' ); }
            if ( ! $matches ) {
                // The native repeater counts an empty row but updates only supplied subfields.
                // Replaying every existing group's values here could overwrite an unrelated edit.
                $append = array_fill( 0, count( $groups ), [] );
                $append[] = $row;
                update_field( self::GROUPS, $append, 'options' );
            }
            elseif ( ! self::verify( $id, $node, $faq ) ) {
                $index = $matches[0] + (int) acf_get_setting( 'row_index_offset' );
                update_sub_field( [ self::GROUPS, $index, self::COLUMNS ], $row[self::COLUMNS], 'options' );
                update_sub_field( [ self::GROUPS, $index, self::ITEMS ], $row[self::ITEMS], 'options' );
            }
            return self::verify( $id, $node, $faq ) ? true : new WP_Error( 'nova_best4u_readback', 'Best4U did not retain the mapped FAQ group.' );
        } finally { $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); }
    }
}

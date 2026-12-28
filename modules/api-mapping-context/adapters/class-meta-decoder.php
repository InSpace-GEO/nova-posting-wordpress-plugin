<?php
/** Read legacy serialized builder metadata without loading application classes. */
defined( 'ABSPATH' ) || exit;

final class Nova_Mapping_Meta_Decoder {
    /** A separate result flag keeps serialized false and null valid. */
    public static function decode( $raw, &$value ): bool {
        $value = null;
        if ( is_string( $raw ) && is_serialized( $raw ) ) {
            $serialized = trim( $raw );
            $raw = @unserialize( $serialized, [ 'allowed_classes' => false ] );
            if ( false === $raw && 'b:0;' !== $serialized ) { return false; }
        }

        $active = [];
        $linked = false;
        $entries = $bytes = 0;
        if ( ! self::plain_value( $raw, $active, $linked, $entries, $bytes ) ) { return false; }
        $value = $linked ? self::detached( $raw ) : $raw;
        return true;
    }

    /** A reference reused by siblings is valid. Only an ancestor reference forms a cycle. */
    private static function plain_value( $value, array &$active, bool &$linked, int &$entries, int &$bytes, int $depth = 0 ): bool {
        ++$entries;
        if ( is_string( $value ) ) { $bytes += strlen( $value ); }
        // Bound expanded references to the recipe engine's native JSON budget. Leave
        // unlinked documents on the normal adapter path without allocating another copy.
        if ( $depth > 512 || ( $linked && ( $entries > 100000 || $bytes > 8388608 ) ) ) { return false; }
        if ( ! is_array( $value ) ) {
            return null === $value || ( is_scalar( $value ) && ( ! is_float( $value ) || is_finite( $value ) ) );
        }
        foreach ( $value as $key => $child ) {
            if ( is_string( $key ) ) { $bytes += strlen( $key ); }
            $id = ReflectionReference::fromArrayElement( $value, $key )?->getId();
            if ( null !== $id ) {
                if ( isset( $active[$id] ) ) { return false; }
                $active[$id] = true;
                $linked = true;
            }
            if ( ! self::plain_value( $child, $active, $linked, $entries, $bytes, $depth + 1 ) ) { return false; }
            if ( null !== $id ) { unset( $active[$id] ); }
        }
        return true;
    }

    /** Mapping one field must never modify another field or the original metadata. */
    private static function detached( $value ) {
        if ( ! is_array( $value ) ) { return $value; }
        $copy = [];
        foreach ( $value as $key => $child ) { $copy[$key] = self::detached( $child ); }
        return $copy;
    }
}

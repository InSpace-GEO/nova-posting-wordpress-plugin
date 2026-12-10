<?php
/** Editorial slots inside an Elementor HTML widget. Keep its source intact until all bindings are known. */
defined( 'ABSPATH' ) || exit;

final class Nova_Bridge_Suite_Elementor_HTML_Article {
    public static function fields( array $node, string $base ): array {
        $settings = $node['settings'] ?? [];
        $html = $settings['html'] ?? null;
        if ( 'widget' !== ( $node['elType'] ?? '' ) || 'html' !== ( $node['widgetType'] ?? '' )
            || ! is_string( $html ) || strlen( $html ) > 2097152 || ! preg_match( '/<h[1-6]\b/i', $html )
            || isset( $settings['__dynamic__']['html'] ) || Nova_Bridge_Suite_Elementor_Reusable::reference( $node ) ) { return []; }
        try { $slots = Nova_Mapping_Gutenberg_HTML::editorial_fields( $html ); }
        catch ( InvalidArgumentException $error ) { return []; }
        $fields = [];
        foreach ( $slots as $key => $field ) {
            $field['target'] = $base . '/settings/html/nova_html_slots/' . $key;
            $field['writable'] = true;
            $field['manual_purpose'] = true;
            $field['native_node_id'] = $node['id'];
            $field['element_type'] = 'html';
            $field['locator'] = [ 'strategy' => 'elementor_article', 'precision' => 'field', 'sample' => 'html' === $field['format'] ? html_entity_decode( wp_strip_all_tags( $field['value'] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : $field['value'], 'rich' => 'html' === $field['format'] ];
            $fields[] = $field;
        }
        return $fields;
    }

    public static function owner( string $target ): ?string {
        return preg_match( '~^(/document/\d+(?:/elements/\d+)*)/settings/html/nova_html_slots/[a-zA-Z0-9_]+$~D', $target, $match ) ? $match[1] : null;
    }

}

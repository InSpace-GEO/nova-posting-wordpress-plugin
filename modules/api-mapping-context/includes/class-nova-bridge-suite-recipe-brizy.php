<?php
/** Fixed Brizy layouts retain their editor tree, compiled sections and styling. */
defined( 'ABSPATH' ) || exit;
require_once dirname( __DIR__ ) . '/adapters/brizy-text.php';
require_once dirname( __DIR__ ) . '/adapters/brizy-image.php';
require_once dirname( __DIR__ ) . '/adapters/best4u-faq.php';

final class Nova_Bridge_Suite_Recipe_Brizy {
    private function error( string $message ) { return new WP_Error( 'nova_recipe_brizy', $message, [ 'status' => 409 ] ); }
    public function metadata( string $type = 'page' ): array {
        $available = class_exists( 'Brizy_Editor_Post' );
        return [ 'id' => 'brizy', 'label' => 'Brizy / Pulsief', 'provider' => 'brizy', 'available' => $available,
            'version' => defined( 'BRIZY_VERSION' ) ? BRIZY_VERSION : '', 'capture' => true, 'starter' => false, 'source_free' => true,
            'draft' => $available && in_array( $type, [ 'page', 'post' ], true ), 'reason' => $available ? '' : 'Activate Brizy.', 'modes' => [ 'static' ] ];
    }
    public function capabilities( string $type = 'page' ): array { return $this->metadata( $type ); }
    public function starter( string $mode ) { return $this->error( 'Choose an existing Brizy page.' ); }
    public function containers( array $layout ): array { return []; }
    public function validate_region( array $layout, array $region ) { return $this->error( 'This adapter supports fixed Brizy layouts.' ); }
    public function instantiate( array $layout, string $seed, array $context = [] ) { return $this->validate_region( $layout, [] ); }
    public function replace_region( array $layout, array $region, array $children, array $context = [] ) { return $this->validate_region( $layout, $region ); }
    private function signature( array $layout ): string {
        unset( $layout['signature'] );
        return hash_hmac( 'sha256', 'nova-brizy:' . Nova_Bridge_Suite_Recipe_Engine::digest( $layout ), wp_salt( 'auth' ) );
    }
    public function validate_blueprint( array $layout ) {
        return is_string( $layout['signature'] ?? null ) && hash_equals( $this->signature( $layout ), $layout['signature'] )
            ? $layout : $this->error( 'Recapture the Brizy reference on this installation.' );
    }
    public function capture( int $id ) {
        if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'edit_post', $id ) || ! class_exists( 'Brizy_Editor_Post' ) || ! Brizy_Editor_Entity::isBrizyEnabled( $id ) ) {
            return $this->error( 'Choose an editable Brizy reference.' );
        }
        $post = Brizy_Editor_Post::get( $id );
        $layout = [ 'document' => json_decode( $post->getEditorData( true ), true ), 'sections' => json_decode( $post->getCompiledSections(), true ),
            'template' => (string) get_page_template_slug( $id ), 'version' => $post->get_compiler_version(), 'controls' => [] ];
        if ( empty( $layout['document']['items'] ) || empty( $layout['sections']['blocks'] ) || ! Nova_Bridge_Suite_Recipe_Native_Adapter::no_secrets( $layout ) ) {
            return $this->error( 'Save the reference in Brizy with a rendered section before mapping it.' );
        }
        $seen = [];
        $this->discover( $layout, $layout['document']['items'], '/document/items', $seen );
        foreach ( $seen as $node => $count ) { if ( $count > 1 ) { unset( $layout['controls'][$node] ); } }
        // Compiled block assets repeat large style manifests. Keep them losslessly inside the sealed layout.
        if ( function_exists( 'gzdeflate' ) && function_exists( 'gzinflate' ) ) {
            foreach ( $layout['sections']['blocks'] as $i => $block ) {
                if ( ! isset( $block['assets'] ) ) { continue; }
                $json = wp_json_encode( $block['assets'] );
                if ( ! is_string( $json ) || strlen( $json ) < 8192 || strlen( $json ) > 8388608 ) { continue; }
                $packed = gzdeflate( $json );
                if ( false === $packed || strlen( $packed ) * 2 >= strlen( $json ) ) { continue; }
                $layout['block_assets'][$i] = base64_encode( $packed );
                unset( $layout['sections']['blocks'][$i]['assets'] );
            }
        }
        $layout['signature'] = $this->signature( $layout );
        return [ 'builder' => 'brizy', 'blueprint' => $layout, 'suggested_bindings' => [], 'suggested_regions' => [] ] + $this->describe( $layout );
    }
    private function discover( array &$layout, array $items, string $path, array &$seen ): void {
        foreach ( $items as $index => $item ) {
            $v = $item['value'] ?? []; $type = $item['type'] ?? ''; $node = $v['_id'] ?? '';
            if ( ! is_string( $node ) || ! preg_match( '/^[a-zA-Z0-9_-]{1,100}$/D', $node ) ) { continue; }
            $seen[$node] = 1 + ( $seen[$node] ?? 0 );
            $base = "$path/$index/value";
            $image_key = 'Image' === $type ? 'imageSrc' : 'bgImageSrc';
            if ( ! empty( $v[$image_key] ) && is_string( $v[$image_key] ) && in_array( $type, [ 'Image','Column','Row','SectionItem' ], true ) ) {
                $image = Nova_Mapping_Brizy_Image::capture( $layout['sections']['blocks'], $node, $v[$image_key], 'Image' !== $type );
                if ( $image ) {
                    $ids = get_posts( [ 'post_type' => 'attachment', 'post_status' => 'inherit', 'numberposts' => 1, 'fields' => 'ids', 'meta_key' => 'brizy_attachment_uid', 'meta_value' => $v[$image_key] ] );
                    $layout['controls'][$node] = $image + [ 'path' => "$base/$image_key", 'image' => $ids ? (string) wp_get_attachment_url( $ids[0] ) : '',
                        'node_target' => "$path/$index" . ( 'Image' === $type ? '' : '/html_elements/0' ) ];
                }
            }
            if ( in_array( $type, [ 'Section','SectionItem','Row','Column','Wrapper','Cloneable','IconText' ], true ) && is_array( $v['items'] ?? null ) ) {
                $this->discover( $layout, $v['items'], "$base/items", $seen );
                continue;
            }
            $key = [ 'RichText' => 'text', 'Button' => 'text', 'WPCustomShortcode' => 'shortcode' ][$type] ?? '';
            if ( ! $key || ! is_string( $v[$key] ?? null ) ) { continue; }
            $source = $v[$key]; $faq = null;
            if ( 'shortcode' === $key ) {
                $faq = Nova_Mapping_Best4U_FAQ::capture( $source );
                if ( ! $faq ) { continue; }
                $texts = [ $source ];
            } else {
                if ( preg_match( '/\{\{|\[[a-z][\w-]*(?:\s|\])/i', $source ) ) { continue; }
                $texts = array_column( Nova_Mapping_Brizy_Text::slots( $source ), 'text' );
            }
            if ( ! $texts || ( 'Button' === $type && ( [ $source ] !== $texts || wp_strip_all_tags( $source ) !== $source ) ) ) { continue; }
            $matches = [];
            foreach ( $layout['sections']['blocks'] as $block => $section ) {
                if ( ! str_contains( $section['html'] ?? '', $node ) ) { continue; }
                $rendered = Nova_Mapping_Brizy_Text::slots( $section['html'] ?? '', $node );
                if ( array_column( $rendered, 'text' ) === $texts ) { $matches[] = $block; }
            }
            if ( 1 !== count( $matches ) ) { continue; }
            $control = [ 'path' => "$base/$key", 'block' => $matches[0], 'original' => $texts, 'text' => $texts ];
            $control['node_target'] = "$path/$index";
            $compiled = $layout['sections']['blocks'][$matches[0]]['html'];
            if ( 'Button' === $type ) {
                $control['button'] = true;
                if ( 'external' === ( $v['linkType'] ?? '' ) && is_string( $v['linkExternal'] ?? null )
                    && $v['linkExternal'] === Nova_Mapping_Brizy_Text::button_href( $compiled, $node ) ) {
                    $control['url'] = $v['linkExternal'];
                }
            } elseif ( 'RichText' === $type ) {
                $lists = (bool) preg_match( '~<(?:ul|ol)\b~i', $source );
                $groups = Nova_Mapping_Brizy_Text::paragraphs( $source, Nova_Mapping_Brizy_Text::slots( $source ), false, $lists );
                if ( $groups && ( $lists || count( $groups ) > 1 || count( $groups ) < count( $texts ) ) ) {
                    $compiled_groups = Nova_Mapping_Brizy_Text::compiled_groups( $compiled, $node, $lists );
                    $group_text = array_column( $groups, 'text' );
                    if ( $group_text === array_column( $compiled_groups, 'text' ) && array_column( $groups, 'tag' ) === array_column( $compiled_groups, 'tag' ) && array_column( $groups, 'list_index' ) === array_column( $compiled_groups, 'list_index' ) ) {
                        $control['paragraphs'] = true;
                        if ( $lists ) { $control['list_items'] = true; }
                        $control['text'] = $control['original'] = $group_text;
                    }
                }
            }
            if ( $faq ) { $control['faq'] = $faq; }
            $layout['controls'][$node] = $control;
        }
    }
    public function fields( array $layout ): array {
        $fields = [];
        foreach ( $layout['controls'] ?? [] as $id => $control ) {
            if ( 'remove' === ( $control['empty'] ?? '' ) ) { continue; }
            $section = null;
            if ( preg_match( '~^(/document/items/([0-9]+))/~', $control['path'], $match ) &&
                ( $layout['sections']['blocks'][$control['block']]['id'] ?? null ) === ( $layout['document']['items'][$match[2]]['value']['_id'] ?? '' ) ) {
                $section = [ 'target' => $match[1], 'label' => 'Section ' . ( (int) $match[2] + 1 ) ];
            }
            $add = static function ( $target, $value, $kind, $format, $index, $part ) use ( &$fields, $id, $control, $section ) {
                $fields[] = [ 'target' => $target, 'value' => $value, 'label' => ucfirst( $part ) . ' ' . ( $index + 1 ) . ' · ' . wp_html_excerpt( wp_strip_all_tags( $value ), 48, '…' ),
                    'kind' => $kind, 'format' => $format, 'writable' => true, 'native_node_id' => $id,
                    'locator' => [ 'strategy' => 'brizy', 'part' => $part, 'index' => $index, 'precision' => 'field' ] ]
                    + ( isset( $control['node_target'] ) ? [ 'node_target' => $control['node_target'] ] : [] )
                    + ( $section ? [ 'section_scopes' => [ $section ] ] : [] );
            };
            if ( isset( $control['media'] ) ) {
                $target = "/controls/$id/image";
                $add( $target, $control['image'], 'image_url', 'url', 0, $control['media']['background'] ? 'background' : 'image' );
                $fields[count( $fields ) - 1]['native_media'] = [ 'kind' => 'brizy', 'id_target' => $target ];
            } elseif ( isset( $control['faq'] ) ) {
                foreach ( $control['faq']['items'] as $i => $row ) {
                    foreach ( [ Nova_Mapping_Best4U_FAQ::QUESTION => 'question', Nova_Mapping_Best4U_FAQ::ANSWER => 'answer' ] as $key => $part ) {
                        $add( "/controls/$id/faq/items/$i/$key", (string) $row[$key], $part, 'question' === $part ? 'text' : 'html', $i, $part );
                    }
                }
            } else {
                $part = ! empty( $control['button'] ) ? 'button' : ( empty( $control['paragraphs'] ) ? 'text' : 'paragraph' );
                $source = (string) Nova_Bridge_Suite_Recipe_Engine::get( $layout, $control['path'] );
                $body_slots = 'button' === $part ? [] : Nova_Mapping_Brizy_Text::body_slots( $source, Nova_Mapping_Brizy_Text::slots( $source ), 'paragraph' === $part, ! empty( $control['list_items'] ) );
                foreach ( $control['text'] as $i => $value ) {
                    if ( isset( $control['omitted'][$i] ) ) { continue; }
                    $locator = ! empty( $control['list_items'] ) ? ( 'LI' === $body_slots[$i]['tag'] ? 'list item' : 'prose' ) : $part;
                    $add( "/controls/$id/text/$i", $value, 'button' === $part ? 'button_text' : 'text', 'text', $i, $locator );
                    if ( isset( $body_slots[$i]['list_index'] ) ) {
                        $fields[count( $fields ) - 1]['section_scopes'][] = [ 'label' => 'List', 'target' => $control['node_target'] . '/html_elements/' . ( count( $control['text'] ) + $body_slots[$i]['list_index'] ) ];
                    }
                    if ( ! empty( $body_slots[$i]['body'] ) ) { $fields[count( $fields ) - 1]['allowed_formats'] = [ 'text', 'html' ]; }
                    if ( 'paragraph' === $part && count( $control['text'] ) > 1 ) {
                        $fields[count( $fields ) - 1]['node_target'] = $control['node_target'] . '/html_elements/' . $i;
                    }
                }
                if ( isset( $control['url'] ) ) { $add( "/controls/$id/url", $control['url'], 'link_url', 'url', 0, 'link' ); }
            }
        }
        return $fields;
    }
    public function describe( array $layout ): array { return [ 'fields' => $this->fields( $layout ), 'containers' => [], 'warnings' => [] ]; }
    public function omit_html_element( array $layout, string $target ) {
        $valid = $this->validate_blueprint( $layout ); if ( is_wp_error( $valid ) ) { return $valid; }
        foreach ( $layout['controls'] as &$control ) {
            if ( empty( $control['paragraphs'] ) || dirname( $target ) !== $control['node_target'] . '/html_elements' ) { continue; }
            $index = (int) basename( $target );
            if ( ! empty( $control['list_items'] ) && $index >= count( $control['text'] ) ) {
                $source = Nova_Bridge_Suite_Recipe_Engine::get( $layout, $control['path'] );
                $slots = Nova_Mapping_Brizy_Text::paragraphs( $source, Nova_Mapping_Brizy_Text::slots( $source ), false, true );
                $first = $index - count( $control['text'] );
                if ( ( $slots[$first]['list_index'] ?? null ) !== $first ) { return $this->error( 'Choose a captured list.' ); }
                $control['removed_lists'][$first] = true;
                foreach ( $slots as $i => $slot ) { if ( ( $slot['list_index'] ?? null ) === $first ) { $control['omitted'][$i] = true; } }
                unset( $control );
                $layout['signature'] = $this->signature( $layout );
                return $layout;
            }
            if ( ! isset( $control['text'][$index] ) ) { return $this->error( 'Choose a captured Brizy paragraph.' ); }
            $control['omitted'][$index] = true;
            unset( $control );
            $layout['signature'] = $this->signature( $layout );
            return $layout;
        }
        unset( $control );
        return $this->remove_node( $layout, dirname( $target ), (int) basename( $target ) );
    }
    public function apply_image( array $layout, string $target, int $id ) {
        $valid = $this->validate_blueprint( $layout ); if ( is_wp_error( $valid ) ) { return $valid; }
        $fields = array_column( $this->fields( $layout ), null, 'target' );
        if ( ( $fields[$target]['native_media']['id_target'] ?? '' ) !== $target ) { return $this->error( 'Choose a captured Brizy image.' ); }
        $asset = $id ? Nova_Mapping_Brizy_Image::attachment( $id ) : null;
        if ( $id && ! $asset ) { return $this->error( 'The imported image has no usable Brizy media identifier.' ); }
        $node = $fields[$target]['native_node_id'];
        if ( $asset ) { $layout['controls'][$node]['replacement'] = $asset; }
        else { $layout['controls'][$node]['empty'] = 'remove'; }
        $layout['signature'] = $this->signature( $layout );
        return $layout;
    }
    public function remove_node( array $layout, string $parent, int $index ) {
        $valid = $this->validate_blueprint( $layout ); if ( is_wp_error( $valid ) ) { return $valid; }
        if ( '/document/items' === $parent ) {
            $section = $layout['document']['items'][$index]['value']['_id'] ?? null;
            $matches = array_keys( array_filter( $layout['sections']['blocks'], static fn( $block ) => $section && ( $block['id'] ?? null ) === $section ) );
            if ( 1 !== count( $matches ) ) { return $this->error( 'The selected section cannot be matched to its rendered block.' ); }
            $layout['removed_sections'][$index] = $matches[0];
            foreach ( $layout['controls'] as $node => $control ) { if ( str_starts_with( $control['path'], "$parent/$index/" ) ) { unset( $layout['controls'][$node] ); } }
            $layout['signature'] = $this->signature( $layout );
            return $layout;
        }
        foreach ( $layout['controls'] as &$control ) {
            if ( ( $control['node_target'] ?? '' ) !== "$parent/$index" ) { continue; }
            $control['empty'] = 'remove';
            unset( $control['fork'], $control );
            $layout['signature'] = $this->signature( $layout );
            return $layout;
        }
        return $this->error( 'Choose a captured Brizy element to remove.' );
    }
    public function validate_binding( array $layout, array $binding ) {
        foreach ( $this->fields( $layout ) as $field ) {
            if ( $field['target'] === $binding['target'] && in_array( $binding['format'], $field['allowed_formats'] ?? [ $field['format'] ], true )
                && ( empty( $field['native_media'] ) || true === ( $binding['native_media'] ?? false ) ) ) { return true; }
        }
        return $this->error( 'Choose a captured Brizy field with its original format.' );
    }
    public function bind( array $layout, array $binding, $value, array $context = [] ) {
        $valid = $this->validate_blueprint( $layout ); if ( is_wp_error( $valid ) ) { return $valid; }
        $valid = $this->validate_binding( $layout, $binding ); if ( is_wp_error( $valid ) ) { return $valid; }
        if ( ! is_string( $value ) || preg_match( '/\{\{|\[[a-z][\w-]*(?:\s|\])/i', $value )
            || 'text' === $binding['format'] && wp_strip_all_tags( $value ) !== $value ) { return $this->error( 'Use literal content for this Brizy field.' ); }
        Nova_Bridge_Suite_Recipe_Engine::put( $layout, $binding['target'], 'html' === $binding['format'] ? wp_kses_post( $value ) : $value );
        $parts = explode( '/', $binding['target'] );
        if ( 'text' === $parts[3] && 'html' === $binding['format'] ) { $layout['controls'][$parts[2]]['bodies'][$parts[4]] = true; }
        if ( str_contains( $binding['target'], '/faq/items/' ) ) {
            $layout['controls'][$parts[2]]['fork'] = true;
            $layout['controls'][$parts[2]]['mapped_rows'][$parts[5]] = true;
        }
        $layout['signature'] = $this->signature( $layout );
        return $layout;
    }
    public function finalize( array $layout, string $seed, array $context = [] ) {
        $valid = $this->validate_blueprint( $layout ); if ( is_wp_error( $valid ) ) { return $valid; }
        $faq_node = $context['recipe']['best4u_faq']['node'] ?? null;
        foreach ( $layout['controls'] as $node => &$entry ) {
            if ( $node === $faq_node || empty( $entry['mapped_rows'] ) ) { continue; }
            foreach ( array_keys( $entry['mapped_rows'] ) as $index ) {
                $row = $entry['faq']['items'][$index];
                if ( '' === trim( $row[Nova_Mapping_Best4U_FAQ::QUESTION] ) && '' === trim( wp_strip_all_tags( $row[Nova_Mapping_Best4U_FAQ::ANSWER] ) ) ) { unset( $entry['faq']['items'][$index] ); }
            }
            $entry['faq']['items'] = array_values( $entry['faq']['items'] );
            unset( $entry['mapped_rows'] );
            if ( ! $entry['faq']['items'] ) { $entry['empty'] = 'remove'; unset( $entry['fork'] ); }
        }
        unset( $entry );
        $layout['signature'] = $this->signature( $layout );
        if ( null !== $faq_node && 'remove' !== ( $layout['controls'][$faq_node]['empty'] ?? '' ) ) {
            $selection = $context['recipe']['best4u_faq'];
            $control = &$layout['controls'][$selection['node']];
            $rows = []; $overflow = [];
            foreach ( $context['content']['faqs'] ?? [] as $item ) {
                $q = $item['question'] ?? '';
                $a = $item['answer_html'] ?? $item['answer'] ?? '';
                if ( ! is_string( $q ) || ! is_string( $a ) ) { return $this->error( 'FAQ questions and answers must be text.' ); }
                $q = trim( $q ); $a = trim( $a );
                if ( '' === $q && '' === $a ) { continue; }
                if ( '' === $q || '' === trim( wp_strip_all_tags( $a ) ) || wp_strip_all_tags( $q ) !== $q || wp_kses_post( $a ) !== $a || preg_match( '/\{\{|\[[a-z][\w-]*(?:\s|\])/i', $q . $a ) ) { return $this->error( 'Each populated FAQ slot needs a literal question and a complete answer.' ); }
                if ( count( $rows ) === Nova_Mapping_Best4U_FAQ::CAPACITY ) { $overflow[] = $q . "\n" . wp_strip_all_tags( $a ); continue; }
                $row = $control['faq']['items'][count( $rows )] ?? $control['faq']['items'][0];
                $rows[] = array_replace( $row, [ Nova_Mapping_Best4U_FAQ::QUESTION => $q, Nova_Mapping_Best4U_FAQ::ANSWER => $a ] );
            }
            if ( $rows ) { $control['faq']['items'] = $rows; $control['fork'] = true; }
            else { $control['empty'] = $selection['empty']; if ( 'remove' === $control['empty'] ) { $control['faq']['items'] = []; } }
            unset( $control );
            if ( $overflow ) {
                $bodies = array_filter( $context['recipe']['bindings'] ?? [], static fn( $binding ) => str_starts_with( $binding['id'] ?? '', 'nova_role_rich_text_' ) && preg_match( '~^/controls/[^/]+/text/[0-9]+$~D', $binding['target'] ) );
                if ( 1 !== count( $bodies ) ) { return $this->error( 'Map one article body to retain FAQ pairs beyond the eight accordion rows.' ); }
                $path = reset( $bodies )['target'];
                $body = Nova_Bridge_Suite_Recipe_Engine::get( $layout, $path );
                Nova_Bridge_Suite_Recipe_Engine::put( $layout, $path, trim( $body . "\n\n" . implode( "\n\n", $overflow ) ) );
            }
            $layout['signature'] = $this->signature( $layout );
        }
        $preview_layout = $this->materialize( $layout, 0 ); if ( is_wp_error( $preview_layout ) ) { return $preview_layout; }
        $preview = '';
        foreach ( $this->fields( $layout ) as $field ) {
            $rich = isset( $layout['controls'][$field['native_node_id']]['bodies'][$field['locator']['index']] );
            $preview .= $rich || 'html' === $field['format'] ? wp_kses_post( $field['value'] ) : '<p>' . esc_html( $field['value'] ) . '</p>';
        }
        return [ 'native_document' => $preview_layout['document'], 'writer_payload' => [ 'brizy' => $layout ], 'preview_html' => $preview, 'warnings' => [], 'summary' => [ 'builder' => 'brizy' ] ];
    }
    private function materialize( array $layout, int $id ) {
        foreach ( $layout['block_assets'] ?? [] as $i => $packed ) {
            $bytes = base64_decode( $packed, true );
            $json = false !== $bytes && function_exists( 'gzinflate' ) ? gzinflate( $bytes, 8388608 ) : false;
            if ( ! is_string( $json ) || null === ( $assets = json_decode( $json, true ) ) ) { return $this->error( 'The captured Brizy assets could not be restored.' ); }
            $layout['sections']['blocks'][$i]['assets'] = $assets;
        }
        $removed = []; $expansions = [];
        foreach ( $layout['controls'] as $node => $control ) {
            $values = $control['text'] ?? [];
            // A concrete WordPress post ID is needed to name its independent FAQ group.
            $fork = $id > 0 && ! empty( $control['fork'] );
            $empty = $control['empty'] ?? '';
            if ( isset( $control['media'] ) && ( $control['media']['background'] || 'remove' !== $empty ) ) {
                if ( ! isset( $control['replacement'] ) && 'remove' !== $empty ) { continue; }
                $asset = $control['replacement'] ?? [];
                $uid = 'remove' === $empty ? '' : $asset['uid'];
                $block = &$layout['sections']['blocks'][$control['block']];
                if ( $control['media']['background'] ) {
                    if ( ! Nova_Mapping_Brizy_Image::background( $block, $control['media'], $uid ) ) { return $this->error( 'The captured Brizy background no longer matches its compiled styles.' ); }
                } else {
                    $updated = Nova_Mapping_Brizy_Image::picture( $block['html'], $node, $control['media']['uid'], $uid );
                    if ( null === $updated ) { return $this->error( 'The captured Brizy image no longer matches its compiled picture.' ); }
                    $block['html'] = $updated;
                }
                unset( $block );
                Nova_Bridge_Suite_Recipe_Engine::put( $layout, $control['path'], $uid );
                $prefix = substr( $control['path'], 0, -3 );
                foreach ( [ 'Width' => 'width','Height' => 'height','Extension' => 'extension' ] as $key => $source ) {
                    if ( isset( $asset[$source] ) ) { Nova_Bridge_Suite_Recipe_Engine::put( $layout, $prefix . $key, $asset[$source] ); }
                }
                continue;
            }
            if ( 'keep' === $empty && $id && Brizy_Editor_Entity::isBrizyEnabled( $id ) ) {
                $document = json_decode( Brizy_Editor_Post::get( $id )->getEditorData( true ), true );
                $current = $this->existing_shortcode( $document['items'] ?? [], $node );
                if ( null === $current ) { $empty = 'remove'; }
                elseif ( Nova_Mapping_Best4U_FAQ::capture( $current ) ) { $values = [ $current ]; }
                else { return $this->error( 'The existing FAQ widget no longer references a named FAQ.' ); }
            }
            if ( 'remove' === $empty ) {
                $path = $control['path'];
                $widget = dirname( dirname( $path ) );
                $owner = dirname( dirname( dirname( $widget ) ) );
                $parent = Nova_Bridge_Suite_Recipe_Engine::get( $layout, $owner );
                if ( 'IconText' === ( $parent['type'] ?? '' ) && [ 'Icon', 'RichText' ] === array_column( $parent['value']['items'], 'type' ) && 'RichText' === Nova_Bridge_Suite_Recipe_Engine::get( $layout, "$widget/type" ) ) {
                    $node = $parent['value']['_id'];
                    $path = "$owner/value/items";
                }
                $html = Nova_Mapping_Brizy_Text::without_widget( $layout['sections']['blocks'][$control['block']]['html'], $node );
                if ( null === $html ) { return $this->error( 'The rendered Brizy widget could not be removed independently.' ); }
                $layout['sections']['blocks'][$control['block']]['html'] = $html;
                $removed[] = $path;
                continue;
            }
            if ( $fork ) { $values = [ Nova_Mapping_Best4U_FAQ::shortcode( $id, $node, $control['faq'] ) ]; }
            if ( isset( $control['url'] ) ) {
                $path = dirname( $control['path'] ) . '/linkExternal';
                if ( $control['url'] !== Nova_Bridge_Suite_Recipe_Engine::get( $layout, $path ) ) {
                    $html = Nova_Mapping_Brizy_Text::button_href( $layout['sections']['blocks'][$control['block']]['html'], $node, $control['url'] );
                    if ( null === $html ) { return $this->error( 'The rendered button destination could not be verified.' ); }
                    $layout['sections']['blocks'][$control['block']]['html'] = $html;
                    Nova_Bridge_Suite_Recipe_Engine::put( $layout, $path, $control['url'] );
                }
            }
            $omitted = $control['omitted'] ?? [];
            $bodies = $control['bodies'] ?? [];
            if ( ! $bodies && ! $omitted && $values === $control['original'] ) { continue; }
            $html = &$layout['sections']['blocks'][$control['block']]['html'];
            $slots = Nova_Mapping_Brizy_Text::slots( $html, $node );
            $lists = ! empty( $control['list_items'] );
            $removed_lists = $control['removed_lists'] ?? [];
            if ( $lists ) { $slots = Nova_Mapping_Brizy_Text::compiled_groups( $html, $node, true ); }
            if ( $bodies ) {
                if ( ! $lists ) { $slots = Nova_Mapping_Brizy_Text::body_slots( $html, $slots, ! empty( $control['paragraphs'] ) ); }
                foreach ( array_keys( $bodies ) as $i ) { if ( empty( $slots[$i]['body'] ) ) { return $this->error( 'The compiled paragraph cannot contain the mapped body.' ); } }
            } elseif ( ! $lists && ! empty( $control['paragraphs'] ) ) { $slots = Nova_Mapping_Brizy_Text::paragraphs( $html, $slots ); }
            if ( array_column( $slots, 'text' ) !== $control['original'] ) { return $this->error( 'The Brizy preview text no longer matches its editor field.' ); }
            $html = isset( $control['faq'] ) ? substr_replace( $html, $values[0], $slots[0]['start'], $slots[0]['length'] ) : Nova_Mapping_Brizy_Text::replace( $html, $slots, $values, $omitted, $bodies, $removed_lists );
            unset( $html );
            $source = Nova_Bridge_Suite_Recipe_Engine::get( $layout, $control['path'] );
            $editor_slots = Nova_Mapping_Brizy_Text::slots( $source );
            if ( $bodies ) { $editor_slots = Nova_Mapping_Brizy_Text::body_slots( $source, $editor_slots, ! empty( $control['paragraphs'] ), $lists ); }
            elseif ( ! empty( $control['paragraphs'] ) ) { $editor_slots = Nova_Mapping_Brizy_Text::paragraphs( $source, $editor_slots, false, $lists ); }
            $new = isset( $control['faq'] ) || ! empty( $control['button'] ) ? $values[0] : Nova_Mapping_Brizy_Text::replace( $source, $editor_slots, $values, $omitted, $bodies, $removed_lists );
            Nova_Bridge_Suite_Recipe_Engine::put( $layout, $control['path'], $new );
            if ( $bodies ) {
                $widget_path = dirname( dirname( $control['path'] ) );
                $wrapper_path = dirname( dirname( dirname( $widget_path ) ) );
                $wrapper = Nova_Bridge_Suite_Recipe_Engine::get( $layout, $wrapper_path );
                $parts = Nova_Mapping_Brizy_Text::elements( $new );
                if ( 'Wrapper' !== ( $wrapper['type'] ?? '' ) || count( $wrapper['value']['items'] ) !== 1 || count( $parts ) < 2 ) { continue; }
                $compiled = &$layout['sections']['blocks'][$control['block']]['html'];
                if ( null === Nova_Mapping_Brizy_Text::without_widget( $compiled, $node, $range ) ) { return $this->error( 'The rich-text widget could not be located for expansion.' ); }
                $shell = substr( $compiled, $range[0], $range[1] - $range[0] );
                if ( ! preg_match( '~<div\b[^>]*\bdata-brz-translate-text="1"[^>]*>(.*?)</div>~is', $shell, $match, PREG_OFFSET_CAPTURE ) ) { unset( $compiled ); continue; }
                [ $inner, $offset ] = $match[1];
                $rendered = Nova_Mapping_Brizy_Text::elements( $inner );
                if ( count( $parts ) !== count( $rendered ) ) { unset( $compiled ); continue; }
                $copies = []; $html_parts = [];
                foreach ( $parts as $i => $part ) {
                    $copy = $wrapper;
                    $copy['value']['items'][0]['value']['text'] = $part;
                    $fragment = substr_replace( $shell, $rendered[$i], $offset, strlen( $inner ) );
                    if ( $i ) {
                        $widget_id = substr( hash( 'sha256', "$node:widget:$i" ), 0, 32 );
                        $wrapper_id = substr( hash( 'sha256', "$node:wrapper:$i" ), 0, 32 );
                        $fragment = str_replace( [ 'data-brz-custom-id="' . $node . '"', 'data-brz-custom-id="' . $wrapper['value']['_id'] . '"' ], [ 'data-brz-custom-id="' . $widget_id . '"', 'data-brz-custom-id="' . $wrapper_id . '"' ], $fragment );
                        $copy['value']['items'][0]['value']['_id'] = $widget_id;
                        $copy['value']['_id'] = $wrapper_id;
                    }
                    $copies[] = $copy; $html_parts[] = $fragment;
                }
                $compiled = substr_replace( $compiled, implode( '', $html_parts ), $range[0], $range[1] - $range[0] );
                unset( $compiled );
                $expansions[$wrapper_path] = $copies;
            }
        }
        // Stored JSON objects can reorder controls. Remove later numeric indexes first.
        foreach ( $removed as $path ) {
            $item = dirname( dirname( $path ) );
            $list = dirname( $item );
            $parent = dirname( dirname( $list ) );
            if ( 'Wrapper' === Nova_Bridge_Suite_Recipe_Engine::get( $layout, "$parent/type" ) && 1 === count( Nova_Bridge_Suite_Recipe_Engine::get( $layout, $list ) ) ) { $item = $parent; }
            $expansions[$item] = [];
        }
        uksort( $expansions, static fn( $a, $b ) => strnatcmp( $b, $a ) );
        foreach ( $expansions as $item => $children ) {
            Nova_Bridge_Suite_Recipe_Engine::splice( $layout, dirname( $item ), (int) basename( $item ), 1, $children );
        }
        foreach ( $layout['removed_sections'] ?? [] as $index => $block ) {
            unset( $layout['document']['items'][$index], $layout['sections']['blocks'][$block] );
        }
        if ( ! empty( $layout['removed_sections'] ) ) {
            $layout['document']['items'] = array_values( $layout['document']['items'] );
            $layout['sections']['blocks'] = array_values( $layout['sections']['blocks'] );
        }
        return $layout;
    }
    private function existing_shortcode( array $items, string $node ): ?string {
        foreach ( $items as $item ) {
            $value = $item['value'] ?? [];
            if ( ( $value['_id'] ?? '' ) === $node ) { return $value['shortcode'] ?? ''; }
            if ( isset( $value['items'] ) && is_array( $value['items'] ) ) {
                $found = $this->existing_shortcode( $value['items'], $node );
                if ( null !== $found ) { return $found; }
            }
        }
        return null;
    }
    public function publication_support( string $type ): array {
        $object = get_post_type_object( $type );
        $ok = class_exists( 'Brizy_Editor_Post' ) && in_array( $type, [ 'page','post' ], true ) && $object && current_user_can( $object->cap->edit_posts );
        return [ 'supported' => (bool) $ok, 'reason' => $ok ? '' : 'Activate Brizy and select an editable page or post.' ];
    }
    public function publication_probe( string $type, array $payload, string $status ) {
        $support = $this->publication_support( $type ); if ( ! $support['supported'] ) { return $this->error( $support['reason'] ); }
        $valid = $this->validate_blueprint( $payload['brizy'] ?? [] ); if ( is_wp_error( $valid ) ) { return $valid; }
        return [ 'provider_version' => 'brizy-v1', 'brizy' => BRIZY_VERSION ];
    }
    public function publication_snapshot( int $id, array $payload ) {
        if ( ! current_user_can( 'edit_post', $id ) ) { return $this->error( 'The destination cannot be edited.' ); }
        $post = Brizy_Editor_Post::get( $id );
        $faqs = [];
        foreach ( $payload['brizy']['controls'] ?? [] as $node => $control ) {
            if ( ! empty( $control['fork'] ) ) { $faqs[$node] = Nova_Mapping_Best4U_FAQ::snapshot( $id, $node ); }
        }
        return [ 'enabled' => Brizy_Editor_Entity::isBrizyEnabled( $id ), 'document' => json_decode( $post->getEditorData( true ), true ),
            'sections' => json_decode( $post->getCompiledSections(), true ), 'template' => (string) get_page_template_slug( $id ), 'faqs' => $faqs ];
    }
    public function publication_apply( int $id, array $payload, array $fields ) {
        $post = get_post( $id );
        if ( ! $post || ! current_user_can( 'edit_post', $id ) ) { return $this->error( 'The destination cannot be edited.' ); }
        $valid = $this->publication_probe( $post->post_type, $payload, $post->post_status ); if ( is_wp_error( $valid ) ) { return $valid; }
        $layout = $this->materialize( $payload['brizy'], $id ); if ( is_wp_error( $layout ) ) { return $layout; }
        foreach ( $layout['controls'] as $node => $control ) {
            if ( ! empty( $control['fork'] ) ) { $saved = Nova_Mapping_Best4U_FAQ::save( $id, $node, $control['faq'] ); if ( is_wp_error( $saved ) ) { return $saved; } }
        }
        try {
            $builder = Brizy_Editor_Post::get( $id );
            $builder->enable_editor();
            $builder->setEditorData( wp_json_encode( $layout['document'] ) );
            $builder->setDataVersion( $builder->getCurrentDataVersion() + 1 );
            $builder->save();
            $builder->setCompiledSections( wp_json_encode( $layout['sections'] ) );
            $builder->set_compiler_version( $layout['version'] );
            $builder->set_needs_compile( false );
            $builder->saveStorage();
            Brizy_Editor_Post::cleanClassCache();
            $builder = Brizy_Editor_Post::get( $id );
            $builder->setTitle( $fields['title'] ?? $post->post_title );
            $builder->savePost( true );
            $saved = wp_update_post( wp_slash( [ 'ID' => $id, 'post_excerpt' => $fields['excerpt'] ?? $post->post_excerpt,
                'page_template' => $layout['template'] ?: 'default' ] ), true );
            if ( is_wp_error( $saved ) ) { return $saved; }
        } catch ( Throwable $e ) { return $this->error( 'Brizy could not save the mapped document. Check the destination and retry.' ); }
        return $this->publication_verify( $id, $payload );
    }
    public function publication_verify( int $id, array $payload ) {
        $valid = $this->validate_blueprint( $payload['brizy'] ?? [] ); if ( is_wp_error( $valid ) ) { return $valid; }
        $layout = $this->materialize( $valid, $id ); if ( is_wp_error( $layout ) ) { return $layout; }
        $state = $this->publication_snapshot( $id, $payload ); if ( is_wp_error( $state ) ) { return $state; }
        foreach ( $layout['controls'] as $node => $control ) {
            if ( ! empty( $control['fork'] ) && ! Nova_Mapping_Best4U_FAQ::verify( $id, $node, $control['faq'] ) ) { return $this->error( 'The mapped FAQ is missing or has changed.' ); }
        }
        return $state['enabled'] && $state['document'] === $layout['document'] && $state['sections'] === $layout['sections'] && $state['template'] === $layout['template']
            ? true : $this->error( 'Brizy did not retain the mapped editor document and rendered sections.' );
    }
    public function verify_saved( int $id, array $payload ) { return $this->publication_verify( $id, $payload ); }
    public function write_draft( array $payload, array $fields ) {
        $type = $fields['post_type'] ?? 'page'; $valid = $this->publication_probe( $type, $payload, 'draft' ); if ( is_wp_error( $valid ) ) { return $valid; }
        $id = wp_insert_post( wp_slash( [ 'post_type' => $type, 'post_status' => 'draft', 'post_title' => $fields['title'] ?? '', 'post_author' => get_current_user_id() ] ), true );
        if ( is_wp_error( $id ) ) { return $id; }
        $result = $this->publication_apply( $id, $payload, $fields );
        return is_wp_error( $result ) ? new WP_Error( 'nova_recipe_brizy', $result->get_error_message(), [ 'status' => 409, 'post_id' => $id ] )
            : [ 'id' => $id, 'post_id' => $id, 'status' => 'draft', 'preview_url' => get_preview_post_link( $id ) ];
    }
}

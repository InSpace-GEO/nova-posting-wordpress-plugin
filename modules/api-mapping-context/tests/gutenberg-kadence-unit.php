<?php
/** Regression coverage for Kadence fields inside columns and third-party slides. */
require __DIR__ . '/gutenberg-otter-unit.php';

$source = '<!-- wp:kadence/column {"lock":{"move":false,"remove":false}} --><div>'
    . '<!-- wp:eedee/block-gutenslider --><!-- wp:eedee/block-gutenslide -->'
    . '<!-- wp:kadence/advancedheading --><p class="wp-block-kadence-advancedheading">First <em>paragraph</em></p><!-- /wp:kadence/advancedheading -->'
    . '<!-- /wp:eedee/block-gutenslide --><!-- /wp:eedee/block-gutenslider -->'
    . '<!-- wp:kadence/singlebtn {"text":"Read more","link":"#details","uniqueID":"sample"} /-->'
    . '<!-- wp:kadence/postgrid {"postsToShow":3} /--></div><!-- /wp:kadence/column -->';
$native = [ 'document' => parse_blocks( $source ), 'meta' => [], 'template' => '' ];
$fields = $gutenberg->fields( $native );
recipe_assert( [ 'body', 'button_text', 'link_url' ] === array_column( $fields, 'kind' ), 'Traverse slides and expose only static editorial controls.' );
recipe_assert( [ true, true, true ] === array_column( $fields, 'writable' ), 'Explicit false lock flags keep the column editable.' );
$locked = $native;
$locked['document'][0]['attrs']['lock']['remove'] = true;
recipe_assert( ! array_filter( array_column( $gutenberg->fields( $locked ), 'writable' ) ), 'Honor a real ancestor lock.' );
$rendered = Nova_Mapping_Gutenberg_Kadence::preview_button( '<style>.kb-button{color:red}</style><a class="kb-button">Read more</a>',
    [ 'attrs' => [ 'novaPreviewFields' => [ $fields[1]['locator']['marker'], $fields[2]['locator']['marker'] ] ] ] );
recipe_assert( str_starts_with( $rendered, '<style>.kb-button{color:red}</style><a ' ) && str_contains( $rendered, 'data-nova-preview-fields=' ), 'Mark the button when Kadence prepends inline styles.' );
$recipe = [ 'format' => 'nova-layout-recipe/v1', 'builder' => 'gutenberg', 'mode' => 'static', 'blueprint' => $native,
    'bindings' => [ [ 'target' => $fields[0]['target'], 'source' => '/body', 'format' => 'html', 'required' => true ] ], 'regions' => [] ];
$result = recipe_ok( Nova_Bridge_Suite_Recipe_Engine::compile( $recipe, [ 'body' => '<p>Updated <em>paragraph</em></p>' ], 'kadence' ), 'Write only the mapped field.' );
recipe_assert( str_replace( 'First <em>paragraph</em>', 'Updated <em>paragraph</em>', serialize_blocks( $native['document'] ) ) === $result['writer_payload']['native_document'], 'Preserve every unselected block, attribute and wrapper.' );

$accordion = '<!-- wp:kadence/accordion {"paneCount":8,"uniqueID":"sample"} --><div class="kt-accordion-has-8-panes">'
    . '<!-- wp:kadence/pane {"id":4,"uniqueID":"item"} --><div class="kt-accordion-pane-4 kt-paneitem"><button><span class="kt-blocks-accordion-title"><a><strong>First &amp; last?</strong></a></span><span class="icon"></span></button>'
    . '<!-- wp:kadence/advancedheading {"uniqueID":"body"} --><p class="kt-adv-headingbody wp-block-kadence-advancedheading" data-kb-block="kb-adv-headingbody">Original</p><!-- /wp:kadence/advancedheading -->'
    . '</div><!-- /wp:kadence/pane --></div><!-- /wp:kadence/accordion -->';
$native['document'] = parse_blocks( $accordion );
$fields = $gutenberg->fields( $native );
recipe_assert( [ 'question', 'body' ] === array_column( $fields, 'kind' ), 'Traverse the real panes regardless of the stored pane count.' );
$preview = serialize_blocks( Nova_Mapping_Gutenberg_Otter::preview( $native['document'] ) );
foreach ( $fields as $field ) {
    recipe_assert( 1 === substr_count( $preview, $field['locator']['marker'] ), 'Mark each FAQ value exactly once.' );
}
$recipe['blueprint'] = $native;
$recipe['bindings'] = [ [ 'target' => $fields[0]['target'], 'source' => '/question', 'format' => 'text', 'required' => true ] ];
$result = recipe_ok( Nova_Bridge_Suite_Recipe_Engine::compile( $recipe, [ 'question' => 'Next & final?' ], 'static' ), 'Write a pane title.' );
recipe_assert( str_replace( 'First &amp; last?', 'Next &amp; final?', serialize_blocks( $native['document'] ) ) === $result['writer_payload']['native_document'], 'Preserve the icon, pane IDs, answer and wrappers.' );
$pane = $native['document'][0]['innerBlocks'][0];
$dynamic = $pane;
$dynamic['attrs']['kadenceDynamic'] = [ 'title' => 'post_title' ];
recipe_assert( [] === Nova_Mapping_Gutenberg_Kadence::controls( $dynamic ), 'Skip dynamic pane titles.' );
$region = [ 'target' => '/document/0/innerBlocks', 'start' => 0, 'count' => 1 ];
foreach ( [ 0, 1, 4 ] as $count ) {
    $changed = recipe_ok( $gutenberg->replace_region( $native, $region, array_fill( 0, $count, $pane ) ), 'Resize the native accordion.' );
    $saved = serialize_blocks( $changed['document'] );
    $block = parse_blocks( $saved )[0];
    recipe_assert( $count === $block['attrs']['paneCount'] && str_contains( $saved, "kt-accordion-has-$count-panes" ) && count( $block['innerBlocks'] ) === $count, 'Synchronize count and child placeholders.' );
    $ids = [];
    foreach ( $block['innerBlocks'] as $i => $item ) {
        $number = $i + 1;
        recipe_assert( $item['attrs']['id'] === $number && str_contains( $item['innerHTML'], "kt-accordion-pane-$number" ), 'Synchronize pane order.' );
        $answer = $item['innerBlocks'][0];
        $id = $answer['attrs']['uniqueID'];
        recipe_assert( str_contains( $answer['innerHTML'], 'kb-adv-heading' . $id ) && str_contains( $answer['innerHTML'], 'kt-adv-heading' . $id ), 'Retain the answer style selectors.' );
        $ids[] = $id;
        $ids[] = $item['attrs']['uniqueID'];
    }
    recipe_assert( count( array_unique( $ids ) ) === 2 * $count, 'Cloned panes and answers have distinct IDs.' );
}
recipe_assert( is_wp_error( $gutenberg->replace_region( $native, $region, $pane['innerBlocks'] ) ), 'Reject non-pane accordion children.' );

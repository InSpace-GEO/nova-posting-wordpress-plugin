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

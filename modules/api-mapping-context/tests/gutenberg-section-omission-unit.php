<?php
/** Native Gutenberg section omission and heading selection in a fixed layout. */
require __DIR__ . '/gutenberg-otter-unit.php';

$heading = '<!-- wp:heading --><h2 class="wp-block-heading">Repeated heading</h2><!-- /wp:heading -->';
$card = '<!-- wp:column --><div class="wp-block-column">' . $heading . '</div><!-- /wp:column -->';
$row = '<!-- wp:columns --><div class="wp-block-columns">' . $card . $card . '</div><!-- /wp:columns -->';
$source = '<!-- wp:group --><div class="wp-block-group">' . $heading . $row . '</div><!-- /wp:group -->';
$native = [ 'document' => parse_blocks( $source ), 'meta' => [], 'template' => '' ];
$fields = $gutenberg->fields( $native );
$preview = serialize_blocks( Nova_Mapping_Gutenberg_Otter::preview( $native['document'] ) );
$markers = [];
foreach ( $fields as $field ) {
    $marker = $field['locator']['marker'];
    recipe_assert( substr_count( $preview, $marker ) === 1 && ! isset( $markers[$marker] ), 'Identical headings each highlight their own block' );
    $markers[$marker] = true;
}
$scopes = array_column( $fields[1]['section_scopes'], 'target' );
recipe_assert( count( $scopes ) === 3, 'Card heading offers the group, row and individual column' );
$recipe = [ 'format' => 'nova-layout-recipe/v1', 'builder' => 'gutenberg', 'mode' => 'static', 'blueprint' => $native, 'bindings' => [], 'regions' => [] ];
foreach ( [ 1 => 1, 2 => 2 ] as $level => $remaining ) {
    $recipe['omissions'] = [ [ 'target' => $scopes[$level] ] ];
    $compiled = recipe_ok( Nova_Bridge_Suite_Recipe_Engine::compile( $recipe, [], 'test' ), 'Compile explicit enclosing block omission' );
    $document = $compiled['writer_payload']['native_document'];
    recipe_assert( substr_count( $document, '<h2' ) === $remaining && serialize_blocks( parse_blocks( $document ) ) === $document, 'Only the requested subtree is removed' );
}
$locked = $native;
$locked['document'][0]['innerBlocks'][1]['innerBlocks'][1]['attrs']['lock'] = [ 'remove' => true ];
$fields = $gutenberg->fields( $locked );
recipe_assert( array_column( $fields[1]['section_scopes'], 'target' ) === [ $scopes[2] ], 'Can remove an unlocked sibling column but cannot remove the locked block through a parent' );

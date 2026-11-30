<?php
/** Real WordPress parser and native field inventory, no persistent WP records. */
require __DIR__ . '/custom-html-writer-unit.php';
require_once dirname( __DIR__, 2 ) . '/api-mapping-context/includes/class-nova-bridge-suite-mapping-preview.php';
require_once dirname( __DIR__, 2 ) . '/api-mapping-context/includes/class-nova-bridge-suite-recipe-visual.php';
function get_the_ID() { return $GLOBALS['preview_post_id'] ?? 0; }
$example = <<<'HTML'
<!-- wp:group --><div class="wp-block-group"><!-- wp:html --><section><h2>Course overview</h2><p>Read the <em>course guide</em> before joining.</p><a href="#schedule">View schedule</a><img src="cover.svg" alt="Course illustration"></section><!-- /wp:html --><!-- wp:html --><section id="schedule"><h2>Schedule</h2><details><summary>What is included?</summary><p id="first-answer">Both sessions.</p></details><details><summary>What is included?</summary><p id="second-answer">Personal feedback.</p></details></section><!-- /wp:html --><!-- wp:html --><script type="application/ld+json">{"@type":"Course","name":"Sample course"}</script><!-- /wp:html --></div><!-- /wp:group -->
HTML;
$blocks = parse_blocks( $example );
$bp = [ 'document' => Nova_Mapping_Gutenberg_HTML::capture( $blocks ) ];
$design = [ 'builder' => 'gutenberg', 'blueprint' => $bp, 'fields' => $adapter->fields( $bp ), 'containers' => [] ];
$design = Nova_Bridge_Suite_Recipe_Visual::enrich( $design, [ 'type' => 'post_type', 'post_type' => 'page' ] );
$callback = [ Nova_Bridge_Suite_Mapping_Preview::class, 'mark_custom_html' ];
$GLOBALS['preview_post_id'] = 14;
check( $callback( $example ) === $example, 'Normal rendering keeps the original markup.' );
$canvas = new ReflectionProperty( Nova_Bridge_Suite_Mapping_Preview::class, 'canvas' );
if ( PHP_VERSION_ID < 80100 ) { $canvas->setAccessible( true ); }
$canvas->setValue( null, [ 'referenceId' => 15, 'referenceType' => 'post' ] );
check( $callback( $example ) === $example, 'Other posts in a theme loop are not annotated.' );
$GLOBALS['preview_post_id'] = 15;
$marked = $callback( $example );
$markers = [];
foreach ( $design['preview_fields'] as $field ) {
    $locator = $field['locator'];
    if ( 'schema_value' === $field['kind'] ) {
        check( 'unbound' === $locator['strategy'] && ! isset( $locator['marker'] ), 'JSON-LD is inventory only.' );
        continue;
    }
    check( 'custom_html' === $locator['strategy'] && substr_count( $marked, $locator['marker'] ) === 1, 'Each visible slot resolves exactly once in its own nested block.' );
    $markers[] = $locator['marker'];
}
check( count( $markers ) === count( array_unique( $markers ) ), 'Repeated FAQ text has separate markers.' );
$old = [ 'document' => $blocks ];
$old_design = Nova_Bridge_Suite_Recipe_Visual::enrich( [ 'builder' => 'gutenberg', 'blueprint' => $old, 'fields' => $adapter->fields( $old ), 'containers' => [] ], [ 'type' => 'post_type', 'post_type' => 'page' ] );
foreach ( $old_design['preview_fields'] as $old_field ) {
    $locator = $old_field['locator'];
    check( 'region' === $locator['precision'] && str_contains( $marked, '<!--nova-preview-block:' . $locator['marker'] . '-->' ), 'Legacy whole-block fields retain a distinct region in the current preview.' );
}
$changed = $callback( str_replace( 'Personal feedback.', 'Changed after capture.', $example ) );
foreach ( $design['fields'] as $field ) {
    if ( 'Personal feedback.' === $field['value'] ) { check( ! str_contains( $changed, $field['locator']['marker'] ), 'An edited block cannot highlight a stale slot.' ); }
}
check( serialize_blocks( Nova_Mapping_Gutenberg_HTML::source_blocks( $bp['document'] ) ) === $example, 'No marker enters the captured native document.' );
echo "Custom HTML preview source, identity and writer isolation checks passed.\n";

$schema = '<script type="application/ld+json">{"name":"Keep this"}</script>';
$mixed = '<p class="lead">Lead</p>' . $schema . '<!-- wp:heading --><h2>FAQ</h2><!-- /wp:heading -->' . "\n" . '<p>Tail</p>';
$native = parse_blocks( $mixed );
$capture = [ 'document' => Nova_Mapping_Gutenberg_HTML::capture( $native ) ];
$indexed = array_column( $adapter->fields( $capture ), null, 'value' );
foreach ( [ 'Lead', 'Tail' ] as $text ) {
    $field = $indexed[$text];
    $locator = Nova_Mapping_Gutenberg_HTML::preview_locator( $capture, $field );
    check( substr_count( $callback( $mixed ), $locator['marker'] ) === 1, 'Freeform field has a unique preview target.' );
}
$edited = $adapter->bind( $capture, $indexed['Lead'], 'New lead' );
check( ok( $adapter->finalize( $edited, 'mixed' ) )['native_document'] === str_replace( '>Lead<', '>New lead<', $mixed ), 'Only the mapped text changes, including across freeform, schema and native blocks.' );
check( ! in_array( 'Lead', array_column( $adapter->fields( [ 'document' => $native ] ), 'value' ), true ), 'Existing recipes gain fields only on recapture.' );

$markup = '<h1>Keep heading</h1><p>Remove <a href="/go">nested link</a>.</p><img src="/hero.jpg" alt="Hero"><ul><li>One</li><li>Two</li></ul><!-- wp:heading --><h2>FAQ</h2><!-- /wp:heading -->';
$bp = [ 'document' => Nova_Mapping_Gutenberg_HTML::capture( parse_blocks( $markup ) ) ];
$fields = array_column( $adapter->fields( $bp ), null, 'value' );
check( $fields['Hero']['node_target'] === $fields['/hero.jpg']['node_target'], 'Image URL and alt text remove the same image.' );
check( str_starts_with( $fields['nested link']['node_target'], $fields['Remove']['node_target'] . '/' ), 'Nested link belongs to the enclosing paragraph.' );
$recipe = [ 'format' => Nova_Bridge_Suite_Recipe_Engine::FORMAT, 'builder' => 'gutenberg', 'mode' => 'static', 'blueprint' => $bp, 'bindings' => [], 'regions' => [] ];
foreach ( [ 'Remove', 'Hero', 'Two' ] as $value ) { $recipe['omissions'][] = [ 'target' => $fields[$value]['node_target'] ]; }
$result = ok( Nova_Bridge_Suite_Recipe_Engine::compile( $recipe, [], 'omit-elements' ) );
check( $result['native_document'] === '<h1>Keep heading</h1><ul><li>One</li></ul><!-- wp:heading --><h2>FAQ</h2><!-- /wp:heading -->', 'Multiple removals preserve the exact surrounding markup.' );
$recipe['omissions'] = [ [ 'target' => '/document/0' ] ];
check( is_wp_error( Nova_Bridge_Suite_Recipe_Engine::validate( $recipe ) ), 'Older fragment-wide removal requires reselection.' );

$grouped = [ 'document' => Nova_Mapping_Gutenberg_HTML::capture( parse_blocks( $markup ), true ) ];
$group_fields = array_column( $adapter->fields( $grouped ), null, 'value' );
$paragraph = $group_fields['Remove <a href="/go">nested link</a>.'];
check( 'html' === $paragraph['format'] && ! isset( $group_fields['nested link'], $group_fields['/go'] ), 'A newly grouped paragraph retains its inline anchor and trailing prose as one field.' );
$recipe['blueprint'] = $grouped;
$recipe['omissions'] = [ [ 'target' => $paragraph['node_target'] ] ];
check( ok( Nova_Bridge_Suite_Recipe_Engine::compile( $recipe, [], 'omit-linked-p' ) )['native_document'] === str_replace( '<p>Remove <a href="/go">nested link</a>.</p>', '', $markup ), 'Removing the paragraph removes its link and trailing punctuation together.' );
$article = '<!-- wp:html --><p>See <a href="/guide">the guide</a> for details.</p><p>Keep this paragraph.</p><!-- /wp:html -->';
$recipe['blueprint'] = [ 'document' => Nova_Mapping_Gutenberg_HTML::capture( parse_blocks( $article ), true ) ];
$article_fields = array_column( $adapter->fields( $recipe['blueprint'] ), null, 'value' );
$recipe['omissions'] = [ [ 'target' => $article_fields['See <a href="/guide">the guide</a> for details.']['node_target'] ] ];
check( ok( Nova_Bridge_Suite_Recipe_Engine::compile( $recipe, [], 'omit-linked-custom-html' ) )['native_document'] === '<!-- wp:html --><p>Keep this paragraph.</p><!-- /wp:html -->', 'A single Custom HTML article omits the linked sentence including its suffix.' );

$html = '<style>.hero{color:teal}</style><section><h2>Course</h2><p>Overview</p></section>' . $schema;
$named = '<!-- wp:html -->' . $html . '<!-- /wp:html -->';
$recipe['blueprint'] = [ 'document' => Nova_Mapping_Gutenberg_HTML::capture( parse_blocks( $named ) ) ];
$fields = array_column( $adapter->fields( $recipe['blueprint'] ), null, 'value' );
check( is_wp_error( Nova_Bridge_Suite_Recipe_Engine::validate( $recipe ) ), 'A stale whole-block omission on captured Custom HTML requires reselection.' );
unset( $recipe['omissions'] );
$control = ok( Nova_Bridge_Suite_Recipe_Engine::compile( $recipe, [], 'keep-custom-html' ) );
$recipe['omissions'] = [ [ 'target' => $fields['Overview']['node_target'] ] ];
$compiled = ok( Nova_Bridge_Suite_Recipe_Engine::compile( $recipe, [], 'omit-custom-html' ) );
check( str_contains( $control['native_document'], '<p>Overview</p>' ) && $compiled['native_document'] === str_replace( '<p>Overview</p>', '', $control['native_document'] ), 'Removing one Custom HTML element preserves siblings, styling, block delimiters and normal schema output.' );

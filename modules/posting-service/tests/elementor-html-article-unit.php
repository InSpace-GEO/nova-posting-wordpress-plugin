<?php
/** Mixed Elementor layouts retain the original HTML widget outside selected text spans. */
require __DIR__ . '/custom-html-writer-unit.php';

$adapter = ok( Nova_Bridge_Suite_Recipe_Engine::adapter( 'elementor' ) );
$source = '<style>details[open]{color:red}</style><h2>Section</h2><p>Body</p><details><summary>Question?</summary><div>Answer</div></details><script type="application/ld+json">{ "text": "Answer" }</script>';
$node = [ 'id' => 'example', 'elType' => 'widget', 'widgetType' => 'html', 'settings' => [ 'html' => $source ], 'elements' => [] ];
$layout = [ 'document' => [ [ 'id' => 'grid', 'elType' => 'e-grid', 'elements' => [ $node ] ] ] ];
$fields = array_column( ok( $adapter->describe( $layout ) )['fields'], null, 'value' );
$native = $layout;
foreach ( [ 'Answer', 'Section', 'Question?', 'Body' ] as $value ) {
    $field = $fields[$value];
    $native = ok( $adapter->bind( $native, $field, $value . ' revised' ) );
}
check( 'answer' === $fields['Answer']['kind'], 'Label the visible FAQ answer independently from schema.' );
$final = ok( $adapter->finalize( $native, 'mixed-elements' ) );
$expected = str_replace( [ '>Section<', '>Body<', '>Question?<', '>Answer<' ], [ '>Section revised<', '>Body revised<', '>Question? revised<', '>Answer revised<' ], $source );
check( $expected === $final['writer_payload']['elementor_data'][0]['elements'][0]['settings']['html'], 'Write only selected editorial spans, in any binding order.' );
$node['settings']['__dynamic__']['html'] = 'dynamic';
check( [] === Nova_Bridge_Suite_Elementor_HTML_Article::fields( $node, '/document/0' ), 'Dynamic HTML remains protected.' );

// Reordered schema, repeated question text and repeated strings in unrelated properties.
$disclosures = '<h2>FAQ</h2><details><summary>Same?</summary><div>First</div></details><details><summary>Same?</summary><div>Second</div></details>';
$entry = static fn( $answer ) => '{ "@type":"Question","name":"Same?","note":"Same?","acceptedAnswer":{"@type":"Answer","text":"' . $answer . '"}}';
$schema = '{"@graph":[{"@type":"FAQPage","mainEntity":[' . $entry( 'Second' ) . ',' . $entry( 'First' ) . ']},{"@type":"Article","name":"Same?"}]}';
$script = static fn( $json ) => '<script data-test="x>y" type="application/ld+json">' . "\r\n" . $json . "\r\n" . '</script>';
$html = $disclosures . $script( $schema );
$fields = Nova_Mapping_Gutenberg_HTML::editorial_fields( $html );
$questions = array_keys( array_filter( $fields, static fn( $field ) => 'question' === $field['kind'] ) );
$answers = array_keys( array_filter( $fields, static fn( $field ) => 'answer' === $field['kind'] ) );
$changes = [ $questions[1] => 'New?', $answers[0] => 'A & B' ];
$visible = str_replace( [ '>First<', 'Same?</summary><div>Second' ], [ '>A &amp; B<', 'New?</summary><div>Second' ], $disclosures );
$expected_schema = str_replace( [ $entry( 'Second' ), '"text":"First"' ], [ str_replace( '"name":"Same?"', '"name":"New?"', $entry( 'Second' ) ), '"text":"A & B"' ], $schema );
check( $visible . $script( $expected_schema ) === Nova_Mapping_Gutenberg_HTML::render_editorial_fields( $html, $changes ), 'Only two matched scalar tokens change, independently of array order or identical question names.' );
check( $visible . $script( $schema ) . $script( $schema ) === Nova_Mapping_Gutenberg_HTML::render_editorial_fields( $html . $script( $schema ), $changes ), 'Ambiguous schema entries are preserved.' );
check( $html === Nova_Mapping_Gutenberg_HTML::render_editorial_fields( $html, [ $answers[0] => 'First' ] ), 'A no-op preserves every byte.' );
$special = Nova_Mapping_Gutenberg_HTML::render_editorial_fields( $html, [ $answers[0] => '</script> "quoted"' ] );
check( 1 === substr_count( $special, '</script>' ) && str_contains( $special, '\u003C' ), 'New text cannot close a JSON-LD script.' );

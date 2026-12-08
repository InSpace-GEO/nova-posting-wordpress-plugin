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

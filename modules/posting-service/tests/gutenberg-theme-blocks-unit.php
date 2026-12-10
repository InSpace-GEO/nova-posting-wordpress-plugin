<?php
/** Inline FAQ text and typed image IDs are separate from layout settings and child blocks. */
require __DIR__ . '/custom-html-writer-unit.php';

function wp_attachment_is_image( $id ) { return 12 === $id; }
function wp_get_attachment_url( $id ) { return 12 === $id ? 'https://example.test/image.jpg' : false; }

$markup = '<!-- wp:theme/pattern-faq --><div><!-- wp:theme/list-item --><div><div class="wp-block-theme-list-item__title">Old question?</div><!-- wp:paragraph --><p>Answer</p><!-- /wp:paragraph --></div><!-- /wp:theme/list-item --></div><!-- /wp:theme/pattern-faq -->';
$layout = [ 'document' => parse_blocks( $markup ) ];
$fields = array_column( $adapter->fields( $layout ), null, 'kind' );
check( 'Old question?' === $fields['question']['value'] && isset( $fields['body'] ), 'Discover native answers independently beneath a custom question.' );
$bound = ok( $adapter->bind( $layout, $fields['question'], 'New & better?' ) );
check( str_replace( 'Old question?', 'New &amp; better?', $markup ) === serialize_blocks( $bound['document'] ), 'Only question bytes change across inner block boundaries.' );
check( [] === Nova_Bridge_Suite_Recipe_Engine::vacant_elements( $layout, array_values( $fields ), [ $fields['question']['target'] ], [] ), 'A missing optional question cannot discard an independently authored answer.' );
$rich = $fields['question']; $rich['format'] = 'html';
$styled = ok( $adapter->bind( $layout, $rich, '<em>Styled</em> question?' ) );
check( 'Styled question?' === array_column( $adapter->fields( $styled ), 'value', 'kind' )['question'], 'Recapture the same editable question after an inline rich-text write.' );
$layout['document'][0]['attrs']['templateLock'] = 'all';
foreach ( $adapter->fields( $layout ) as $field ) { check( ! $field['writable'], 'Ancestor template lock protects descendants.' ); }

$card = parse_blocks( '<!-- wp:theme/contact-card {"mediaId":12} /-->' )[0];
$image = $adapter->fields( [ 'document' => [ $card ] ] )[0];
check( '/document/0/attrs/mediaId' === $image['native_media']['id_target'], 'Native image placement points only to the attachment.' );
$card['attrs']['mediaId'] = 13;
check( [] === $adapter->fields( [ 'document' => [ $card ] ] ), 'A video or missing attachment stays protected.' );
$card['attrs']['mediaId'] = 12;
$card['attrs']['metadata']['bindings']['mediaId'] = [ 'source' => 'example/media' ];
check( [] === $adapter->fields( [ 'document' => [ $card ] ] ), 'Preserve dynamic media bindings.' );

<?php
/** Native draft results and configured status ceilings, independently of the remote request. */
require __DIR__ . '/publication-status-unit.php';
use Nova_Bridge_Suite_Publication_Policy as Policy;
use Nova_Bridge_Suite_Stored_Layout_Writer as Writer;
require_once dirname( __DIR__ ) . '/includes/class-nova-bridge-suite-posting-actor.php';
if ( ! function_exists( 'is_multisite' ) ) { function is_multisite() { return false; } }
$publish = [ 'publication_status' => 'publish' ];
check( 'publish' === Policy::publication( $publish, 'draft' ), 'Existing sites keep their frozen delivery policy.' );
define( 'NOVA_POSTING_ACTOR_USER_ID', 1 );
check( 'draft' === Policy::publication( $publish, 'draft' ) && 'draft' === Policy::publication( $publish, 'draft', 'draft' ), 'A dedicated actor respects a local draft ceiling.' );
check( 'publish' === Policy::publication( $publish, 'publish' ) && 'publish' === Policy::publication( $publish, 'preserve' ), 'An authorized live destination may still publish.' );
check( 'unsupported' === Policy::publication( $publish, 'draft', 'publish' ), 'Live items are held rather than edited or taken offline under a draft ceiling.' );
define( 'NOVA_POSTING_DRAFT_ONLY', true );
foreach ( [ 'publish', 'preserve', 'draft' ] as $configured ) {
    foreach ( [ $publish, [ 'publication_status' => 'draft' ], [] ] as $request ) {
        check( 'draft' === Policy::publication( $request, $configured ) && 'draft' === Policy::publication( $request, $configured, 'draft' ), 'The deployment ceiling wins with or without an explicit request.' );
        foreach ( [ 'publish', 'future', 'private', 'pending' ] as $live ) {
            check( 'unsupported' === Policy::publication( $request, $configured, $live ), 'A draft-only site must leave an existing non-draft alone.' );
        }
    }
}
check( 'unsupported' === Policy::publication( [ 'publication_status' => 'invalid' ], 'publish' ), 'The ceiling never accepts invalid publication intent.' );
reset_native();
[ $content, $configuration ] = fixture( 'core', 'page', '501', 'publish' );
$content['publication_status'] = 'publish';
$plan = ok( Writer::plan( $content, $configuration, [ 'operation_id' => op( 880 ) ] ) );
$result = ok( Writer::apply( $plan, op( 880 ) ) );
check( 'draft' === $result['cms_post_status'] && 'publish' === $content['publication_status'], 'A publish request creates a real draft without rewriting the signed snapshot.' );
echo "PASS local draft status ceiling\n";

<?php
/** Account selection does not set publication policy. A site may explicitly veto live writes. */
require __DIR__ . '/publication-status-unit.php';
use Nova_Bridge_Suite_Publication_Policy as Policy;
use Nova_Bridge_Suite_Stored_Layout_Writer as Writer;
require_once dirname( __DIR__ ) . '/includes/class-nova-bridge-suite-posting-actor.php';
if ( ! function_exists( 'is_multisite' ) ) { function is_multisite() { return false; } }
$publish = [ 'publication_status' => 'publish' ];
check( 'publish' === Policy::publication( $publish, 'draft' ), 'Existing sites keep their frozen delivery policy.' );
define( 'NOVA_POSTING_ACTOR_USER_ID', 1 );
foreach ( [ 'publish', 'preserve', 'draft' ] as $configured ) {
    check( $configured === Policy::publication( [], $configured ), 'A legacy delivery still uses the mapping default with a dedicated account.' );
    foreach ( [ '', 'draft', 'publish' ] as $existing ) {
        check( 'publish' === Policy::publication( $publish, $configured, $existing ), 'A dedicated account honors NOVA publication over the mapping default.' );
        $expected = 'publish' === $existing ? 'unsupported' : 'draft';
        check( $expected === Policy::publication( [ 'publication_status' => 'draft' ], $configured, $existing ), 'Draft safety is independent of the mapping and execution account.' );
    }
}
reset_native();
[ $content, $configuration ] = fixture( 'core', 'page', '501', 'draft' );
$content['publication_status'] = 'publish';
$plan = ok( Writer::plan( $content, $configuration, [ 'operation_id' => op( 879 ) ] ) );
$result = ok( Writer::apply( $plan, op( 879 ) ) );
check( 'publish' === $result['cms_post_status'] && 'publish' === get_post_status( $result['post_id'] ), 'A dedicated account publishes a page even when its mapping defaults to draft.' );

define( 'NOVA_POSTING_DRAFT_ONLY', true );
foreach ( [ 'publish', 'preserve', 'draft' ] as $configured ) {
    foreach ( [ $publish, [ 'publication_status' => 'draft' ], [] ] as $request ) {
        $expected = $publish === $request ? 'unsupported' : 'draft';
        check( $expected === Policy::publication( $request, $configured ) && $expected === Policy::publication( $request, $configured, 'draft' ), 'A draft-only site refuses publish requests and accepts draft and legacy deliveries as drafts.' );
        foreach ( [ 'publish', 'future', 'private', 'pending' ] as $live ) {
            check( 'unsupported' === Policy::publication( $request, $configured, $live ), 'A draft-only site must leave an existing non-draft alone.' );
        }
    }
}
check( 'unsupported' === Policy::publication( [ 'publication_status' => 'invalid' ], 'publish' ), 'The ceiling never accepts invalid publication intent.' );
reset_native();
[ $content, $configuration ] = fixture( 'core', 'page', '501', 'publish' );
$content['publication_status'] = 'publish';
$plan = Writer::plan( $content, $configuration, [ 'operation_id' => op( 880 ) ] );
check( is_wp_error( $plan ) && 0 === $inserts && 'publish' === $content['publication_status'], 'A site veto cannot turn a publish delivery into a successful draft.' );
$content['publication_status'] = 'draft';
$plan = ok( Writer::plan( $content, $configuration, [ 'operation_id' => op( 881 ) ] ) );
$result = ok( Writer::apply( $plan, op( 881 ) ) );
check( 'draft' === $result['cms_post_status'] && 'draft' === get_post_status( $result['post_id'] ), 'A draft request can still save a draft on a restricted site.' );
echo "PASS account-independent publication and draft-only restrictions\n";

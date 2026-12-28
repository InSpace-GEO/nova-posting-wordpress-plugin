<?php
/** Account selection does not set publication policy. */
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
        $expected = 'publish' === $existing ? 'publish' : 'draft';
        check( $expected === Policy::publication( [ 'publication_status' => 'draft' ], $configured, $existing ), 'Draft safety is independent of the mapping and execution account.' );
    }
}
reset_native();
[ $content, $configuration ] = fixture( 'core', 'page', '501', 'draft' );
$content['publication_status'] = 'publish';
$plan = ok( Writer::plan( $content, $configuration, [ 'operation_id' => op( 879 ) ] ) );
$result = ok( Writer::apply( $plan, op( 879 ) ) );
check( 'publish' === $result['cms_post_status'] && 'publish' === get_post_status( $result['post_id'] ), 'A dedicated account publishes a page even when its mapping defaults to draft.' );

check( 'unsupported' === Policy::publication( [ 'publication_status' => 'invalid' ], 'publish' ), 'Reject an invalid publication status.' );
reset_native();
[ $content, $configuration ] = fixture( 'core', 'page', '501', 'publish' );
$content['publication_status'] = 'publish';
$denied = [ 'publish_page' ];
$plan = Writer::plan( $content, $configuration, [ 'operation_id' => op( 880 ) ] );
check( is_wp_error( $plan ) && 0 === $inserts && 'publish' === $content['publication_status'], 'A missing publish capability cannot turn a publish delivery into a successful draft.' );
$content['publication_status'] = 'draft';
$plan = ok( Writer::plan( $content, $configuration, [ 'operation_id' => op( 881 ) ] ) );
$result = ok( Writer::apply( $plan, op( 881 ) ) );
check( 'draft' === $result['cms_post_status'] && 'draft' === get_post_status( $result['post_id'] ), 'A draft request can still save a draft on a restricted site.' );
$posts[$result['post_id']]->post_status = 'publish';
[ $update, $configuration ] = fixture( 'core', 'page', '502', 'draft' );
$update['publication_status'] = 'draft';
check( is_wp_error( Writer::plan( $update, $configuration, [ 'operation_id' => op( 882 ) ] ) ) && 1 === $inserts, 'Draft intent cannot bypass publishing permissions on an existing live page.' );
echo "PASS account-independent publication and per-delivery permissions\n";

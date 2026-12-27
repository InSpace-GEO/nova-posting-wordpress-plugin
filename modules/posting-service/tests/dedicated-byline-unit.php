<?php
/** A restricted execution user must be able to edit the draft before WordPress reserves it. */
require __DIR__ . '/stored-layout-writer-unit.php';
use Nova_Bridge_Suite_Stored_Layout_Writer as Writer;
function is_multisite() { return false; }
function get_current_blog_id() { return 1; }
function get_userdata( $id ) { return (object) [ 'ID' => $id ]; }
function is_user_member_of_blog( $id, $site ) { return 1 === $site; }
define( 'NOVA_POSTING_ACTOR_USER_ID', 1 );
reset_native();
$current_user = 1;
[ $content, $configuration ] = fixture();
$plan = ok( Writer::plan( $content, $configuration, [ 'operation_id' => op( 1 ), 'actor_user_id' => 1, 'author_user_id' => 2 ] ) );
$denied_cap = 'edit_others_pages';
check( is_wp_error( Writer::apply( $plan, op( 1 ) ) ) && ! $inserts && ! $saves, 'A different byline cannot leave an uneditable draft.' );
$denied_cap = '';
ok( Writer::apply( $plan, op( 1 ) ) );
check( 1 === $inserts && 1 === $saves, 'The same delivery succeeds after granting the page capability.' );
reset_native();
$denied_cap = 'edit_others_pages';
ok( Writer::apply( planned(), op( 1 ) ) );
check( 1 === $inserts && 1 === $saves, 'A dedicated actor can still publish its own item.' );
echo "PASS dedicated author permissions\n";

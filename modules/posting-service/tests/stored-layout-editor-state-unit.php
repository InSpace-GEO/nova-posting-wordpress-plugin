<?php
/** In-flight and committed Elementor plans captured before the editor metadata exclusion. */
require __DIR__ . '/stored-layout-writer-unit.php';
use Nova_Bridge_Suite_Stored_Layout_Writer as Writer;

function get_post_type( $id ) { return $GLOBALS['posts'][$id]->post_type ?? false; }
function editor_state_digest( $data ) { return hash( 'sha256', Nova_Bridge_Suite_Writing_Adapter::canonical_json( $data ) ); }
function prior_editor_plan( int $n, array $snapshot ): array {
    $plan = planned( $n, (string) ( 500 + $n ) );
    $plan['payload']['theme_presentation'] = $snapshot;
    if ( $plan['native_before'] ) {
        // Use the writer's native field order, then restore the historical readback.
        $read = new ReflectionMethod( Writer::class, 'plan_state' );
        $plan['native_before'] = $read->invoke( null, $plan, 10 );
        $plan['native_before']['theme_presentation'] = $snapshot;
    }
    unset( $plan['plan_digest'] );
    $plan['plan_digest'] = editor_state_digest( $plan );
    return $plan;
}

reset_native();
$snapshot = [ 'format' => 'nova.theme-presentation/v2', 'theme' => 'not-astra', 'post_type' => 'page',
    'meta' => [ '_crdt_document' => [ 'schema' => [ 'type' => 'string' ], 'present' => true, 'value' => 'old' ] ] ];
$prior = prior_editor_plan( 1, $snapshot );
$result = ok( Writer::apply( $prior, op( 1 ) ) );
$state = ( new ReflectionMethod( Writer::class, 'plan_state' ) )->invoke( null, $prior, 10 );
check( ! isset( $state['theme_presentation']['meta']['_crdt_document'] ), 'New commits omit editor state.' );
$state['theme_presentation'] = $snapshot;
$journal = 'nova_layout_operation_' . hash( 'sha256', op( 1 ) );
$result['native_digest'] = $options[$journal]['native_digest'] = editor_state_digest( $state );
$retained = $options[$journal];
$meta[10]['_crdt_document'] = 'edited';
ok( Writer::verify( $prior, $result ) );
check( $retained === $options[$journal], 'Verification does not rewrite a historical journal.' );
$before = $posts[10]->post_title;
$posts[10]->post_title = 'Human edit';
check( is_wp_error( Writer::verify( $prior, $result ) ), 'Historical verification still rejects a changed title.' );
$posts[10]->post_title = $before;
$recovered = ok( Writer::recover( $prior, op( 1 ) ) );
check( $recovered['post_id'] === 10 && $saves === 1 && $options[$journal]['plan'] === $prior, 'Recovery rechecks the same page and retains the original plan.' );
ok( Writer::verify( $prior, $recovered ) );
$next = prior_editor_plan( 2, $snapshot );
$updated = ok( Writer::apply( $next, op( 2 ) ) );
check( $updated['post_id'] === 10 && $inserts === 1 && 'edited' === $meta[10]['_crdt_document'], 'An in-flight update preserves the existing editor state.' );
ok( Writer::verify( $next, $updated ) );
echo "PASS historical editor metadata plans and verified commits.\n";

<?php
/** Retained mapped update through the default worker and the in-memory writer contract. */
define( 'NOVA_BRIDGE_SUITE_VERSION', '3.0.0' );
require __DIR__ . '/mapped-writer-contract-unit.php';
require_once __DIR__ . '/contract-fixture.php';
require_once dirname( __DIR__ ) . '/includes/class-nova-bridge-suite-receipt-json.php';
require_once dirname( __DIR__ ) . '/includes/class-nova-bridge-suite-posting-worker.php';

function wp_parse_url( $url ) { return parse_url( $url ); }
function get_post_status( $id ) { return 'draft'; }
function get_current_blog_id() { return 1; }
function is_user_member_of_blog( $id, $blog ) { return 1 === $id && 1 === $blog; }
function user_can( $user, $cap ) { return true; }
function get_post_types( $args, $output ) {
    return [ 'page' => (object) [ 'name' => 'page', 'public' => true, 'show_ui' => true, 'show_in_rest' => true, 'cap' => (object) [ 'edit_posts' => 'edit_pages', 'publish_posts' => 'publish_pages' ] ] ];
}
class Nova_Bridge_Suite_Strategy {
    public static function entity( $type, $id ) { return $GLOBALS['mapped_fixture']; }
    public static function fingerprint( $entity ) { return [ 'signature' => $entity['configuration']['local']['signature'] ]; }
    public static function field_inventory( $entity ) { return $entity['inventory']; }
}
class Mapped_Upgrade_Store {
    public $saved; public $locks = [];
    public function lock( $key ) { $this->locks[$key] = true; return true; }
    public function unlock( $key ) { unset( $this->locks[$key] ); }
    public function uncertain_target( $job ) { return false; }
    public function save( $job, $changes ) {
        if ( 'applying' === ( $changes['phase'] ?? null ) ) { return new WP_Error( 'fixture_stop_before_apply' ); }
        return $this->saved = array_merge( $job, $changes );
    }
}
class Mapped_Upgrade_Client {
    public function site_request( $method, $path ) {
        $f = $GLOBALS['mapped_delivery'];
        return [ 'status' => 200, 'raw_body' => $f['raw'], 'etag' => $f['etag'], 'attempt_id' => $f['attempt_id'] ];
    }
}
$mapped_fixture = nova_writer_fixture();
$mapped_fixture['content']['attempt_id'] = $mapped_fixture['context']['attempt_id'];
$mapped_delivery = nova_contract_fixture( $mapped_fixture );
$wpdb = new Writer_Contract_DB( $mapped_fixture['snapshot'] );
$before = $wpdb->data;
$store = new Mapped_Upgrade_Store();
$worker = new Nova_Bridge_Suite_Posting_Worker( $mapped_delivery['connection'], $store, new Mapped_Upgrade_Client() );
$context = $mapped_delivery['context'] + [ 'author_user_id' => 1, 'desired_status' => 'draft' ];
unset( $context['provider_tuple'], $context['layout_signature'] );
$current = contract_result( Nova_Bridge_Suite_Mapped_Writer::plan( $mapped_delivery['snapshot'], $mapped_delivery['configuration'], $context ) );
$plan = $current; unset( $plan['plan_digest'] ); $plan['context']['provider_tuple']['plugin'] = '1.15.4';
$plan['plan_digest'] = Nova_Bridge_Suite_Mapped_Writer::digest( $plan );
$job = $mapped_delivery['job']; $job['phase'] = 'planned'; $job['target_id'] = 7;
$job['payload'] += [ 'native_writer' => 'fixed_mapping', 'actor_user_id' => 1, 'author_user_id' => 1, 'plan' => $plan,
    'context' => $context, 'configuration' => $mapped_delivery['configuration'], 'content' => $mapped_delivery['snapshot'],
    'snapshot_raw' => $mapped_delivery['raw'], 'attempt_id' => $mapped_delivery['attempt_id'], 'delivery_etag' => $mapped_delivery['etag'] ];
$stopped = $worker->process( json_decode( json_encode( $job ), true ) );
check( is_wp_error( $stopped ) && 'fixture_stop_before_apply' === $stopped->get_error_code() && 'planned' === $store->saved['phase'] && $current === $store->saved['payload']['plan'], 'Mapped plan refresh changes only the plugin tuple and digest.' );
check( $wpdb->data === $before && ! $store->locks, 'Re-planning performs no mapped writes.' );
$wpdb->data[$wpdb->posts][7]['post_excerpt'] = 'Human edit';
$stopped = $worker->process( $job );
check( 'blocked' === $stopped['state'] && 'native_plan_changed' === $stopped['last_error'] && $plan === $stopped['payload']['plan'], 'A changed protected field prevents mapped plan refresh.' );
echo "Mapped upgrade checks passed.\n";

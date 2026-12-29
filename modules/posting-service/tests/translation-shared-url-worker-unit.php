<?php
/** Real worker, source resolver and translation writer for a GTranslate translation sent with its original's URL. */
require __DIR__ . '/delivery-unit.php';
require_once dirname( __DIR__ ) . '/includes/class-nova-bridge-suite-mapped-content-target.php';
require_once dirname( __DIR__ ) . '/includes/class-nova-bridge-suite-stored-layout-language.php';

define( 'GTRANSLATE_VERSION', '5.0.2' );
class GTranslate { public static $lang_array = [ 'en' => 'English', 'nl' => 'Dutch', 'de' => 'German' ]; }
function get_option( $key, $fallback = false ) {
    if ( 'home' === $key ) { return 'https://localized.fixture.invalid'; }
    if ( 'GTranslate' === $key ) { return [ 'default_language' => 'en', 'pro_version' => 1, 'widget_look' => 'float', 'fincl_langs' => [ 'en', 'nl', 'de' ] ]; }
    return $GLOBALS['associations'][$key] ?? $fallback;
}
function home_url( $path = '' ) { return get_option( 'home' ) . $path; }
function trailingslashit( $value ) { return rtrim( $value, '/' ) . '/'; }
function has_filter( ...$args ) { return false; }
function get_post( $id ) { return $GLOBALS['original']; }
function get_post_meta( $id, $key, $single ) { return $GLOBALS['metadata'][$id][$key] ?? ''; }
function update_post_meta( $id, $key, $value ) { $GLOBALS['metadata'][$id][$key] = $value; return true; }
function current_user_can( ...$args ) { return true; }
function wp_slash( $value ) { return $value; }
function sanitize_text_field( $value ) { return strip_tags( $value ); }
function wp_kses_post( $value ) { return $value; }
function wp_cache_delete( ...$args ) {}
class Nova_Bridge_Suite_Owned_CPT_Sync {
    public static function configuration_for_snapshot( $snapshot, $site ) { return $GLOBALS['configuration']; }
}
class Nova_Bridge_Suite_Writing_Adapter {
    public static function canonical_json( $value ) { return json_encode( $value ); }
    public static function adaptation_draft( $value ) { return $value; }
}
class Nova_Bridge_Suite_Stored_Layout {
    public static function compile( $draft, $values, $seed ) {
        return [ 'builder' => 'core', 'post_fields' => [ 'title' => $values['heading'] ], 'writer_payload' => [ 'content' => '<p>Dutch authored content.</p>' ] ];
    }
}
$wpdb = new class {
    public $posts = 'wp_posts';
    public function prepare( $sql, ...$args ) { return $sql; }
    public function get_var( $sql ) { return '1'; }
};
$checks = 0;

$original = (object) [ 'ID' => 77, 'post_type' => 'post', 'post_status' => 'publish', 'post_password' => '', 'post_title' => 'English title', 'post_excerpt' => '', 'post_content' => 'English content' ];
$fixture_permalink = home_url( '/watch-size-guide/' );
$metadata = [];
$snapshot = nova_contract_fixture()['snapshot'];
$snapshot['language'] = 'nl-NL';
$snapshot['url'] = '/watch-size-guide/'; // One NOVA URL for both languages: the English original's.
$configuration = nova_contract_fixture()['configuration'];
$configuration['mode'] = 'stored_layout_v3';
$configuration['local'] = [ 'routing' => [ 'post_type' => 'post', 'publication' => 'publish' ],
    'stored_layout' => [ 'bindings' => [ [ 'kind' => 'post', 'column' => 'title', 'mode' => 'adapt' ], [ 'kind' => 'recipe', 'mode' => 'adapt' ] ] ] ];
$configuration['profile_digest'] = hash( 'sha256', json_encode( $configuration['local'] ) );
$fixture = nova_contract_fixture( [ 'content' => $snapshot, 'configuration' => $configuration ] );
$source_key = 'nova_layout_page_' . hash( 'sha256', $snapshot['site_id'] . ':' . $snapshot['url_id'] . ':en' );
$associations = [ $source_key => [ 'site_id' => $snapshot['site_id'], 'url_id' => $snapshot['url_id'], 'post_id' => 77, 'language' => 'en', 'state' => 'committed' ] ];

// The English original's own job is still open for the same URL.
$english = [ 'content_item_id' => '124', 'language' => 'en', 'version_number' => 2 ] + $snapshot;
$open_original = [ 'id' => 2, 'site_id' => $snapshot['site_id'], 'state' => 'ready', 'phase' => 'received',
    'payload' => [ 'content' => $english, 'native_writer' => 'stored_layout_v3' ] ];
$store = new class extends Contract_Test_Store {
    public $open = [];
    public function predecessors( $job, $snapshot ) { return $this->open; }
    public function wake_translation_dependents( $original ) { return 0; }
};
$store->open = [ $open_original ];
$server = new Contract_Test_Server( $fixture );
$worker = new Nova_Bridge_Suite_Posting_Worker( $fixture['connection'], $store, new Nova_Bridge_Suite_Posting_Client( $fixture['connection'] ) );
$done = $worker->process( $fixture['job'] );
delivery_check( 'other_mutation_unreconciled' !== ( $done['last_error'] ?? '' ), 'An open original job does not hold its translation with the shared URL.' );
delivery_check( 'complete' === $done['state'] && '' === $done['last_error'], 'The translation completes: ' . json_encode( [ $done['state'], $done['last_error'], $done['payload']['failure_code'] ?? null ] ) );
$events = array_map( static function ( $bytes ) { return json_decode( $bytes, true ); }, $server->posts );
$success = $events[count( $events ) - 1];
delivery_check( 'publication_succeeded' === $success['kind'] && home_url( '/nl/watch-size-guide' ) === $success['publication']['url'], 'The translation is reported at the GTranslate URL: ' . json_encode( $success['publication'] ?? $success ) );
delivery_check( 'nl-NL' === $success['publication']['language'], 'The report keeps the delivered language.' );
delivery_check( $original->post_title === 'English title' && $original->post_content === 'English content', 'The English original is not changed.' );

// Two jobs of the same content item stay serialized, as before.
$store->open = [ [ 'payload' => [ 'content' => [ 'content_item_id' => $snapshot['content_item_id'], 'version_number' => 3 ] + $snapshot, 'native_writer' => 'dictionary_translation' ] ] + $open_original ];
$server = new Contract_Test_Server( $fixture );
$held = ( new Nova_Bridge_Suite_Posting_Worker( $fixture['connection'], $store, new Nova_Bridge_Suite_Posting_Client( $fixture['connection'] ) ) )->process( $fixture['job'] );
delivery_check( 'other_mutation_unreconciled' === $held['last_error'], 'A newer version of the same translation still holds the job.' );

// With GTranslate active, the original and its translation on one shared URL are separate destinations.
delivery_check( true === Nova_Bridge_Suite_Posting_Url_Scope::independent_translations( $english, $snapshot ), 'The two languages are separate destinations.' );

// Category translations on the shared URL pass the early check and go on to the category writer
// (its own checks are in term-translation-writer-unit.php).
$category = $configuration; $category['mode'] = 'static_recipe_v1';
$category_fixture = nova_contract_fixture( [ 'content' => $snapshot, 'configuration' => $category ] );
$GLOBALS['configuration'] = $category;
// The English category's own job is still open for the same URL: it does not hold the translation.
$store->open = [ [ 'payload' => [ 'content' => $english, 'native_writer' => 'static_recipe_v1' ] ] + $open_original ];
$server = new Contract_Test_Server( $category_fixture );
$category_job = ( new Nova_Bridge_Suite_Posting_Worker( $category_fixture['connection'], $store, new Nova_Bridge_Suite_Posting_Client( $category_fixture['connection'] ) ) )->process( $category_fixture['job'] );
delivery_check( 'failed' !== $category_job['state'] && 'nova_translation_url' !== ( $category_job['payload']['failure_code'] ?? '' ), 'A category translation with the shared URL is no longer refused early: ' . json_encode( [ $category_job['state'], $category_job['last_error'], $category_job['payload']['failure_code'] ?? null ] ) );
delivery_check( 'other_mutation_unreconciled' !== ( $category_job['last_error'] ?? '' ), 'An open original category job does not hold its translation with the shared URL.' );
// A newer version of the same category translation still holds the job.
$store->open = [ [ 'payload' => [ 'content' => [ 'version_number' => 3 ] + $snapshot, 'native_writer' => 'dictionary_term_translation' ] ] + $open_original ];
$server = new Contract_Test_Server( $category_fixture );
$held = ( new Nova_Bridge_Suite_Posting_Worker( $category_fixture['connection'], $store, new Nova_Bridge_Suite_Posting_Client( $category_fixture['connection'] ) ) )->process( $category_fixture['job'] );
delivery_check( 'other_mutation_unreconciled' === $held['last_error'], 'A newer version of the same category translation still holds the job.' );

echo "Shared-URL translation worker: $checks checks passed.\n";

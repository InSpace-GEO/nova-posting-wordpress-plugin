<?php
/** HALO aliases, typed fitting values, permission boundaries and omission semantics. */
define( 'ABSPATH', __DIR__ );
class WP_Error {
    public function __construct( public $code, public $message, public $data = [] ) {}
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function get_registered_meta_keys( $kind, $type = '' ) { return $GLOBALS['registry'][$type] ?? []; }
function current_user_can( $cap, ...$args ) { return ! in_array( $args[1] ?? '', $GLOBALS['denied'], true ); }
function get_current_user_id() { return 1; }
function get_post_type_object( $type ) { return (object) [ 'cap' => (object) [ 'create_posts' => 'edit_posts' ] ]; }
function wp_http_validate_url( $value ) { return filter_var( $value, FILTER_VALIDATE_URL ) ? $value : false; }
function wp_attachment_is_image( $id ) { return $id === 23; }
function sanitize_meta( $key, $value, $kind, $type ) { return $value; }
function rest_validate_value_from_schema( $value, $schema, $name ) {
    $valid = match ( $schema['type'] ) {
        'string' => is_string( $value ), 'boolean' => is_bool( $value ),
        'integer' => is_int( $value ), 'array' => is_array( $value ) && array_is_list( $value ), default => false,
    };
    if ( ! $valid || ( is_array( $value ) && count( $value ) > ( $schema['maxItems'] ?? 100 ) ) ) { return new WP_Error( 'invalid', $name ); }
    return true;
}
function rest_sanitize_value_from_schema( $value, $schema ) { return $value; }
function metadata_exists( $kind, $id, $key ) { return array_key_exists( $key, $GLOBALS['values'] ); }
function get_post_meta( $id, $key, $single ) { return array_key_exists( $key, $GLOBALS['values'] ) ? [ $GLOBALS['values'][$key] ] : []; }
function maybe_unserialize( $value ) { return $value; }
require __DIR__ . '/../includes/class-nova-wordpress-halo-fields.php';
use Nova_WordPress_Halo_Fields as Halo;
$checks = 0; $denied = []; $values = []; $registry = [];
function check( $condition, $message ) { ++$GLOBALS['checks']; if ( ! $condition ) { throw new RuntimeException( $message ); } }
function register_fixture( $type, $prefix ) {
    foreach ( [ 'seo_title_text' => 'string', 'seo_meta_description_text' => 'string', 'article_faq_questions' => 'array', 'display_intake_form_boolean' => 'boolean', 'optional_second_image_id' => 'integer' ] as $name => $kind ) {
        $schema = [ 'type' => $kind, 'context' => [ 'edit' ] ];
        if ( $kind === 'array' ) { $schema += [ 'maxItems' => 20, 'items' => [ 'type' => 'object', 'properties' => [ 'question' => [ 'type' => 'string' ], 'answer' => [ 'type' => 'string' ] ], 'additionalProperties' => false ] ]; }
        $GLOBALS['registry'][$type][$prefix . $name] = [ 'type' => $kind, 'single' => true, 'show_in_rest' => [ 'name' => $name, 'schema' => $schema ], 'default' => $kind === 'array' ? [] : ( $kind === 'boolean' ? false : '' ), 'auth_callback' => static fn() => true ];
    }
}
register_fixture( 'post', '_ec_' ); register_fixture( 'knowledge', '_different_' );
$fields = Halo::catalog( 'post', 10 );
check( count( $fields ) === 5, 'HALO fields discovered through REST aliases' );
check( $fields['article_faq_questions']['key'] === '_ec_article_faq_questions', 'Local storage identity retained' );
check( Halo::catalog( 'knowledge', 10 )['article_faq_questions']['key'] === '_different_article_faq_questions', 'Alternate site prefix supported' );
check( Halo::catalog( 'page', 10 ) === [], 'Unrelated post types unchanged' );
check( Halo::valid( $fields['article_faq_questions'] ), 'Typed field binding accepted' );
check( ! Halo::valid( array_replace( $fields['article_faq_questions'], [ 'key' => '_credentials/token' ] ) ), 'Arbitrary storage path rejected' );
check( Halo::check( 'post', 10, $fields['article_faq_questions'] ) === true, 'Current schema accepted' );
$changed = $fields['article_faq_questions']; $changed['schema']['maxItems'] = 30;
check( is_wp_error( Halo::check( 'post', 10, $changed ) ), 'Schema drift rejected' );
$denied = [ '_ec_article_faq_questions' ];
check( ! isset( Halo::catalog( 'post', 10 )['article_faq_questions'] ), 'Native authorization applied' );
$denied = [];
check( Halo::decode( '[{"question":"Why?","answer":"Because."}]', $fields['article_faq_questions'] )[0]['answer'] === 'Because.', 'JSON fitting list decoded' );
check( Halo::decode( '[]', $fields['article_faq_questions'] ) === [], 'Explicit empty list retained' );
check( is_wp_error( Halo::decode( 'not json', $fields['article_faq_questions'] ) ), 'Malformed fitting list rejected' );
$faq_html = Halo::decode( '<h2>Frequently asked questions</h2><h3>Why?</h3><p>Because <a href="https://example.com/">this</a>.</p><h3>How?</h3><p>Like so.</p><ul><li>One</li></ul>', $fields['article_faq_questions'] );
check( ! is_wp_error( $faq_html ) && count( $faq_html ) === 2, 'Rich-text FAQ read as a list; section heading without answer skipped' );
check( $faq_html[0]['question'] === 'Why?' && str_contains( $faq_html[0]['answer'], 'href="https://example.com/"' ), 'FAQ answer keeps its markup' );
check( str_contains( $faq_html[1]['answer'], '<ul>' ), 'FAQ answer runs until the next question' );
check( Halo::decode( '<dl><dt>Why?</dt><dd>Because.</dd></dl>', $fields['article_faq_questions'] )[0]['answer'] === 'Because.', 'Definition list read as FAQ' );
check( Halo::decode( '<p><strong>Why?</strong></p><p>Because.</p>', $fields['article_faq_questions'] )[0]['question'] === 'Why?', 'Bold question paragraph read as FAQ' );
check( Halo::decode( "```json\n[{\"question\":\"Why?\",\"answer\":\"Because.\"}]\n```", $fields['article_faq_questions'] )[0]['answer'] === 'Because.', 'Fenced JSON accepted' );
check( is_wp_error( Halo::decode( '<p>Only prose, no questions.</p>', $fields['article_faq_questions'] ) ), 'Prose without structure still rejected' );
$steps = [ 'provider' => 'halo', 'name' => 'service_process_steps', 'key' => '_ec_steps', 'type' => 'array', 'schema' => [ 'type' => 'array', 'maxItems' => 10, 'items' => [ 'type' => 'object', 'properties' => [ 'title' => [ 'type' => 'string', 'maxLength' => 120 ], 'text' => [ 'type' => 'string' ] ] ] ] ];
$parsed = Halo::decode( '<h2>How we work</h2><ol><li><strong>Intake:</strong> we discuss the brief.</li><li>Design: you review the <a href="https://example.com/">layout</a>.</li><li>We deliver the result, then stay involved for questions.</li></ol>', $steps );
check( ! is_wp_error( $parsed ) && count( $parsed ) === 3, 'Ordered list read as process steps' );
check( $parsed[0] === [ 'title' => 'Intake', 'text' => 'We discuss the brief.' ], 'Bold step name becomes the title' );
check( $parsed[1]['title'] === 'Design' && str_starts_with( $parsed[1]['text'], 'You review the <a href=' ), 'Name before a colon becomes the title' );
check( $parsed[2]['title'] === 'We deliver the result' && $parsed[2]['text'] === 'We deliver the result, then stay involved for questions.', 'A sentence step gets its first clause as title' );
check( is_wp_error( Halo::decode( 'not json either', $steps ) ), 'Plain text steps still rejected' );
$buttons = [ 'provider' => 'halo', 'name' => 'article_call_to_action_buttons', 'key' => '_ec_buttons', 'type' => 'array', 'schema' => [ 'type' => 'array', 'maxItems' => 2, 'items' => [ 'type' => 'object', 'properties' => [ 'label' => [ 'type' => 'string', 'maxLength' => 90 ], 'url' => [ 'type' => 'string' ], 'style' => [ 'type' => 'string', 'enum' => [ 'primary', 'secondary' ], 'default' => 'primary' ] ] ] ] ];
$links = Halo::decode( '<p>Call us or <a href="https://example.com/quote/">request a quote</a>, <a href="https://example.com/call/">plan a call</a> or <a href="/relative/">read</a> <a href="https://example.com/more/">more</a>.</p>', $buttons );
check( count( $links ) === 2 && $links[0] === [ 'label' => 'Request a quote', 'url' => 'https://example.com/quote/', 'style' => 'primary' ] && 'secondary' === $links[1]['style'], 'Links read as buttons, capped at maxItems, relative links skipped' );
check( Halo::decode( 'false', $fields['display_intake_form_boolean'] ) === false, 'False remains boolean false' );
check( is_wp_error( Halo::decode( '"false"', $fields['display_intake_form_boolean'] ) ), 'String boolean rejected' );
check( Halo::decode( '23', $fields['optional_second_image_id'] ) === 23, 'Accessible image ID accepted' );
check( is_wp_error( Halo::decode( '24', $fields['optional_second_image_id'] ) ), 'Invalid image ID rejected' );
check( Halo::decode( 'https://example.com/photo.jpg', $fields['optional_second_image_id'] ) === 'https://example.com/photo.jpg', 'Image URL retained until publication' );
$recipe = [ 'posting_fields' => [ $fields['article_faq_questions'], $fields['display_intake_form_boolean'] ] ];
check( Halo::compile( $recipe, [] ) === [], 'Omitted values stay omitted' );
check( Halo::compile( $recipe, [ 'halo' => [ 'article_faq_questions' => [], 'display_intake_form_boolean' => false ] ] )['display_intake_form_boolean']['value'] === false, 'Explicit empty and false survive compilation' );
$recipe['posting_fields'][0]['required'] = true;
check( is_wp_error( Halo::compile( $recipe, [] ) ), 'Required omitted field rejected' );
$schema = Halo::content_schema( $recipe, [ 'type' => 'object', 'properties' => [] ] );
check( $schema['properties']['halo']['properties']['article_faq_questions']['type'] === 'array', 'Preview uses native list schema' );
check( $schema['properties']['halo']['required'] === [ 'article_faq_questions' ], 'Required native field advertised' );
check( Halo::snapshot( 10, $fields['article_faq_questions'] )['value'] === null, 'Missing storage stays distinct from explicit empty' );
$values[$fields['seo_title_text']['key']] = 'a:1:{i:0;s:4:"text";}';
check( Halo::snapshot( 10, $fields['seo_title_text'] )['value'] === $values[$fields['seo_title_text']['key']], 'Native metadata is not unserialized twice' );
check( ! Halo::matches( [ 'value' => null ], [], $fields['article_faq_questions'], 'post' ), 'Missing FAQ does not erase theme fallback' );
check( Halo::matches( [ 'value' => null ], false, $fields['display_intake_form_boolean'], 'post' ), 'Native false default readback accepted' );
$registry['post']['duplicate'] = $registry['post']['_ec_article_faq_questions'];
check( Halo::catalog( 'post' ) === [], 'Ambiguous required alias rejected' );
echo "HALO field checks: $checks passed.\n";

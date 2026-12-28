<?php
/** Standalone connection boundary checks; no WordPress or network mutations. */
if ( defined( 'ABSPATH' ) ) { exit( 1 ); }
define( 'ABSPATH', __DIR__ );
class WP_Error { public function __construct( $code = '', $message = '' ) { $this->message = $message; } public $message; public function get_error_message() { return $this->message; } }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
class Nova_Bridge_Suite_Posting_Jobs {
    public static $unfinished = false;
    public static function has_unfinished_for_site( $site ) { return self::$unfinished; }
}
class Nova_Bridge_Suite_Posting_Delivery {
    public const BOOTSTRAP_OPTION = 'nova_bridge_posting_webhook_bootstrap';
    public const LAST_RUN_OPTION = 'nova_bridge_posting_last_run';
    public static $initializations = 0; public static $storage = true;
    public static function initialize() { ++self::$initializations; }
    public static function ensure_schema() { return self::$storage; }
}
$saved = []; $admin = true; $errors = [];
$users = [ 17 => (object) [ 'ID' => 17, 'display_name' => 'Site editor' ], 28 => (object) [ 'ID' => 28, 'display_name' => 'NOVA <author>' ] ];
function get_option( $key, $default ) { return Nova_Bridge_Suite_Posting_Settings::OPTION === $key ? $GLOBALS['saved'] : $default; }
function current_user_can( $cap ) { return $GLOBALS['admin']; }
function get_current_user_id() { return $GLOBALS['saving_admin'] ?? 17; }
function get_transient( $key ) { return $GLOBALS['transients'][$key] ?? false; }
function delete_transient( $key ) { unset( $GLOBALS['transients'][$key] ); }
function set_transient( $key, $value, $ttl ) { $GLOBALS['transients'][$key] = $value; return true; }
class Nova_Bridge_Suite_Layout_Recipes {
    public static $pending = false;
    public static function defaults() { return self::$pending ? [ 'post_type:page' => [ 'id' => 'layout', 'revision' => 1 ] ] : []; }
    public static function default_metadata( $resource ) { return [ 'label' => 'Page', 'posting_support' => [ 'supported' => true ] ]; }
}
function get_current_blog_id() { return 1; }
function is_multisite() { return $GLOBALS['network'] ?? false; }
function get_post_types( $args, $output ) {
    return [ 'post' => (object) [ 'name' => 'post', 'public' => true, 'show_ui' => true, 'show_in_rest' => true, 'cap' => (object) [ 'edit_posts' => 'edit_posts', 'create_posts' => 'edit_posts', 'publish_posts' => 'publish_posts' ] ] ];
}
function get_users( $args ) { return array_values( $GLOBALS['users'] ); }
function get_userdata( $id ) { return $GLOBALS['users'][ $id ] ?? false; }
function is_user_member_of_blog( $id, $blog_id ) { return 1 === $blog_id && isset( $GLOBALS['users'][ $id ] ); }
function user_can( $user, $cap ) {
    $id = is_object( $user ) ? $user->ID : $user;
    return isset( $GLOBALS['users'][$id] ) && ( ! in_array( $cap, [ 'manage_options', 'activate_plugins', 'install_plugins', 'update_plugins', 'edit_plugins', 'edit_themes', 'edit_users', 'create_users', 'promote_users', 'delete_users', 'manage_network', 'delete_plugins', 'update_core', 'install_themes', 'update_themes', 'delete_themes', 'switch_themes', 'edit_theme_options', 'remove_users', 'manage_network_users', 'manage_network_plugins', 'manage_network_themes', 'manage_network_options' ], true ) || 17 === $id );
}
function count_many_users_posts( $ids, $types, $public_only ) { return [ 17 => 1, 28 => 9 ]; }
function wp_parse_url( $url ) { return parse_url( $url ); }
function add_settings_error( $option, $code, $message ) { $GLOBALS['errors'][] = $code; }
function settings_errors( $option ) {}
function settings_fields( $group ) { echo '<input type="hidden" name="option_page" value="' . esc_attr( $group ) . '">'; }
function admin_url( $path ) { return 'https://wordpress.example/wp-admin/' . $path; }
function wp_nonce_field( $action, $name = '_wpnonce' ) { echo '<input name="' . $name . '" value="fixture-nonce">'; }
function submit_button( $label ) { echo '<button>' . esc_html( $label ) . '</button>'; }
function wp_print_inline_script_tag( $script ) { echo '<script>' . $script . '</script>'; }
function esc_attr( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES ); }
function esc_html( $value ) { return esc_attr( $value ); }
function esc_textarea( $value ) { return esc_html( $value ); }
function checked( $first, $second, $display ) { return $first === $second ? 'checked="checked"' : ''; }
function selected( $first, $second, $display ) { return $first === $second ? 'selected="selected"' : ''; }
function home_url( $path ) { return 'https://fixture.invalid' . $path; }
function rest_url( $path ) { return home_url( ( $GLOBALS['rest_base'] ?? '/wp-json/' ) . $path ); }
require dirname( __DIR__ ) . '/includes/class-nova-bridge-suite-posting-client.php';
require dirname( __DIR__, 2 ) . '/api-mapping-context/includes/class-nova-bridge-suite-posting-settings.php';
$checks = 0;
function check( $ok, $message ) { if ( ! $ok ) { throw new RuntimeException( $message ); } ++$GLOBALS['checks']; }
$input = [ 'base_url' => 'https://posting.example', 'site_id' => '12345678-1234-4234-8234-123456789abc', 'token' => 'nova_pk_fixture1234567890', 'webhook_secret' => 'fixture-signing-secret' ];
check( ! Nova_Bridge_Suite_Posting_Settings::connection()['enabled'], 'An unconfigured site stays idle.' );
$first = Nova_Bridge_Suite_Posting_Settings::sanitize( $input );
check( $first['enabled'] && ! $first['paused'] && 17 === $first['actor_user_id'] && 28 === $first['author_user_id'], 'A new connection retains the saving administrator for execution and the recommended account for authorship.' );
foreach ( array_keys( $input ) as $field ) {
    $saved = $first; unset( $saved[ $field ] );
    check( ! Nova_Bridge_Suite_Posting_Settings::connection()['enabled'], 'An incomplete site stays idle even if the old delivery flag is on.' );
}
$saved = array_merge( $first, [ 'enabled' => false, 'paused' => true ] );
check( Nova_Bridge_Suite_Posting_Settings::connection()['enabled'] && ! Nova_Bridge_Suite_Posting_Settings::connection()['paused'], 'Old local switches do not prevent delivery on an already configured site.' );
$saved = $first;
$blank = array_merge( $input, [ 'token' => '', 'webhook_secret' => '' ] );
$next = Nova_Bridge_Suite_Posting_Settings::sanitize( $blank );
check( $next['token'] === $saved['token'] && $next['webhook_secret'] === $saved['webhook_secret'] && 17 === $next['actor_user_id'] && 28 === $next['author_user_id'], 'Blank secret controls retain stored values and omitted actor input preserves the selection.' );
$selected = Nova_Bridge_Suite_Posting_Settings::sanitize( $blank + [ 'actor_user_id' => '17' ] );
check( 17 === $selected['actor_user_id'] && 17 === $selected['author_user_id'] && $selected['actor_user_selected'], 'An administrator can choose a different eligible user.' );
foreach ( [ '999', '28abc', -28, [ 28 ] ] as $invalid_actor ) {
    check( Nova_Bridge_Suite_Posting_Settings::sanitize( $blank + [ 'actor_user_id' => $invalid_actor ] ) === $saved && end( $errors ) === 'nova_posting_actor', 'An invalid selection cannot replace the saved actor.' );
}
$author_selected = Nova_Bridge_Suite_Posting_Settings::sanitize( $blank + [ 'author_user_id' => '28' ] );
check( 17 === $author_selected['actor_user_id'] && 28 === $author_selected['author_user_id'], 'Choosing an author retains separate administrator execution authority.' );
check( Nova_Bridge_Suite_Posting_Settings::effective_connection( [ 'actor_user_id' => 28 ] )['author_user_id'] === 28, 'Existing connections retain their original author before resaving.' );
$admin = false;
check( Nova_Bridge_Suite_Posting_Settings::sanitize( $input ) === $saved, 'Nonadministrator cannot replace connection.' );
$admin = true;
check( Nova_Bridge_Suite_Posting_Settings::sanitize( $input + [ 'receive_shared_layouts' => '1' ] )['receive_shared_layouts'] === true, 'A new receiver can prevent mapping uploads on its first connection save.' );
foreach ( [ 'http://posting.example', 'https://user:password@posting.example', 'https://posting.example/path', 'https://posting.example?token=value', 'https://posting.example/#fragment' ] as $url ) {
    check( Nova_Bridge_Suite_Posting_Settings::sanitize( array_merge( $input, [ 'base_url' => $url ] ) ) === $saved, 'Only a credential-free HTTPS origin is accepted.' );
}
check( Nova_Bridge_Suite_Posting_Settings::sanitize( array_merge( $input, [ 'site_id' => 'another-site' ] ) ) === $saved, 'Site is a UUID.' );
check( Nova_Bridge_Suite_Posting_Settings::sanitize( array_merge( $input, [ 'token' => "secret\r\nheader" ] ) ) === $saved, 'Credential cannot inject headers.' );
Nova_Bridge_Suite_Posting_Jobs::$unfinished = true;
check( Nova_Bridge_Suite_Posting_Settings::sanitize( array_merge( $input, [ 'base_url' => 'https://other.example' ] ) )['base_url'] === 'https://other.example', 'An environment switch needs no confirmation field; cancelling old work is the default.' );
Nova_Bridge_Suite_Posting_Jobs::$unfinished = new WP_Error();
check( Nova_Bridge_Suite_Posting_Settings::sanitize( array_merge( $input, [ 'site_id' => '12345678-1234-4234-8234-123456789abd' ] ) )['site_id'] === '12345678-1234-4234-8234-123456789abd', 'Site changes switch by default too.' );
Nova_Bridge_Suite_Posting_Jobs::$unfinished = false;
check( Nova_Bridge_Suite_Posting_Settings::sanitize( array_merge( $blank, [ 'base_url' => 'https://other.example', 'confirm_environment_switch' => '1' ] ) ) === $saved && end( $errors ) === 'nova_posting_destination', 'A different origin cannot reuse credentials from blank password fields.' );
$changed = Nova_Bridge_Suite_Posting_Settings::sanitize( array_merge( $input, [ 'base_url' => 'https://other.example', 'token' => 'other-fixture-token', 'webhook_secret' => 'other-fixture-secret', 'enabled' => 0, 'paused' => 1, 'confirm_environment_switch' => '1' ] ) );
check( $changed['enabled'] && ! $changed['paused'] && 'https://other.example' === $changed['base_url'] && ! isset( $changed['confirm_environment_switch'] ), 'A confirmed destination switch validates without persisting the confirmation.' );
Nova_Bridge_Suite_Posting_Jobs::$unfinished = true;
check( Nova_Bridge_Suite_Posting_Settings::sanitize( array_merge( $input, [ 'base_url' => 'https://other.example', 'confirm_environment_switch' => '1' ] ) )['base_url'] === 'https://other.example', 'Pending deliveries no longer prevent a confirmed switch.' );
check( Nova_Bridge_Suite_Posting_Settings::sanitize( array_merge( $input, [ 'base_url' => '', 'confirm_environment_switch' => '1' ] ) ) === $saved, 'An incomplete destination cannot cancel the old work.' );
check( Nova_Bridge_Suite_Posting_Settings::sanitize( array_merge( $input, [ 'token' => 'rotated-token' ] ) )['token'] === 'rotated-token', 'Credential rotation does not need switch confirmation.' );
Nova_Bridge_Suite_Posting_Settings::updated( $first, $next, Nova_Bridge_Suite_Posting_Settings::OPTION );
check( 1 === Nova_Bridge_Suite_Posting_Delivery::$initializations, 'Saving connection settings invokes webhook catch-up initialization.' );
Nova_Bridge_Suite_Posting_Settings::updated( $next, [ 'enabled' => false ], Nova_Bridge_Suite_Posting_Settings::OPTION );
check( 2 === Nova_Bridge_Suite_Posting_Delivery::$initializations, 'An incomplete connection also initializes cleanup of the old delivery cron and catch-up marker.' );
Nova_Bridge_Suite_Posting_Delivery::$storage = false;
Nova_Bridge_Suite_Posting_Settings::updated( $first, $next, Nova_Bridge_Suite_Posting_Settings::OPTION );
check( end( $errors ) === 'nova_posting_storage', 'A storage failure remains visible to the administrator saving settings.' );
check( ! $first['url_scope_enabled'] && [] === $first['url_scope_excluded_paths'], 'Existing connections have routing disabled by default.' );
$routed = Nova_Bridge_Suite_Posting_Settings::sanitize( array_merge( $blank, [ 'url_scope_enabled' => 1, 'url_scope_excluded_paths' => "/eindhoven/\n/schiphol\n/eindhoven" ] ) );
check( $routed['url_scope_enabled'] && [ '/eindhoven', '/schiphol' ] === $routed['url_scope_excluded_paths'], 'An administrator can opt into local ownership and excluded path prefixes.' );
check( $routed['site_id'] === $saved['site_id'] && $routed['token'] === $saved['token'] && $routed['webhook_secret'] === $saved['webhook_secret'], 'Routing settings do not change the shared site identity or credentials.' );
check( Nova_Bridge_Suite_Posting_Settings::sanitize( array_merge( $blank, [ 'url_scope_enabled' => 1, 'url_scope_excluded_paths' => 'https://wrong.invalid/path' ] ) ) === $saved, 'Invalid routing settings retain the previous connection.' );
function render_form() { ob_start(); Nova_Bridge_Suite_Posting_Settings::render(); return ob_get_clean(); }
$saved = $selected;
check( str_contains( render_form(), 'value="17" selected="selected"' ), 'An explicit selection wins over the recommended author after reloading.' );
unset( $saved['actor_user_selected'] );
check( 17 === Nova_Bridge_Suite_Posting_Settings::connection()['actor_user_id'] && str_contains( render_form(), 'value="28" selected="selected"' ), 'On upgrade the legacy administrator remains the runtime actor while the form recommends an author.' );
check( 17 === Nova_Bridge_Suite_Posting_Settings::sanitize( $blank )['actor_user_id'] && empty( Nova_Bridge_Suite_Posting_Settings::sanitize( $blank )['actor_user_selected'] ), 'An older client cannot implicitly change the active actor or confirm the old administrator as a selection.' );
$saved = $routed; $saved['actor_user_selected'] = true; $markup = render_form();
$partial = Nova_Bridge_Suite_Posting_Settings::sanitize( $blank );
check( $partial['url_scope_enabled'] && $partial['url_scope_excluded_paths'] === $routed['url_scope_excluded_paths'], 'A credential-only save cannot widen routing on a shared website.' );
$unchecked = Nova_Bridge_Suite_Posting_Settings::sanitize( $blank + [ 'url_scope_excluded_paths' => '/eindhoven' ] );
check( ! $unchecked['url_scope_enabled'] && [ '/eindhoven' ] === $unchecked['url_scope_excluded_paths'], 'Unchecking the visible routing setting still takes effect when its form is submitted.' );
check( 1 === preg_match( '~<details><summary>Multi-site WordPress</summary>(.*?)</details>~s', $markup, $match ) && str_contains( $match[1], '[url_scope_enabled]' ) && str_contains( $match[1], '[url_scope_excluded_paths]' ) && str_contains( $match[1], "/eindhoven\n/schiphol" ), 'The collapsed Multi-site WordPress disclosure contains both populated routing fields.' );
foreach ( [ '[paused]', '[enabled]', 'Confirm service compatibility', 'Publishing uses the WordPress permissions', $saved['token'], $saved['webhook_secret'] ] as $hidden ) {
    check( ! str_contains( $markup, $hidden ), 'Removed switches, obsolete instructions and saved credentials stay out of the form.' );
}
check( str_contains( $markup, '<dialog id="nova-switch-dialog"' ) && str_contains( $markup, 'Copy and synchronize' ) && str_contains( $markup, 'Switch without copying' ) && str_contains( $markup, 'will be cancelled' ) && ! str_contains( $markup, 'type="checkbox" name="' . Nova_Bridge_Suite_Posting_Settings::OPTION . '[confirm_environment_switch]' ) && ! str_contains( $markup, 'type="checkbox" name="' . Nova_Bridge_Suite_Posting_Settings::OPTION . '[copy_environment_layouts]' ), 'A configured connection asks about copying only in a dialog; no switch checkboxes remain in the form.' );
check( str_contains( $markup, 'data-site-id="' . $saved['site_id'] . '"' ) && str_contains( $markup, 'data-nova-switch="copy_environment_layouts"' ) && str_contains( $markup, 'data-nova-switch="sync_copied_layouts"' ), 'The dialog compares against the saved connection and sends copy and sync together.' );
check( str_contains( $markup, 'for="nova-posting-actor">Posting author</label>' ) && str_contains( $markup, 'value="28" selected="selected">NOVA &lt;author&gt;</option>' ), 'The form selects and escapes the saved posting user.' );
unset( $users[28] ); $markup = render_form();
check( str_contains( $markup, '<option value="" selected>Choose a posting author' ) && ! str_contains( $markup, 'value="17" selected' ), 'A revoked user does not silently switch accounts on render.' );
$users = []; $markup = render_form();
check( str_contains( $markup, '[author_user_id]" disabled' ) && str_contains( $markup, 'Give a user on this site an Author role' ), 'An empty candidate list explains how to resolve publishing access.' );
check( 28 === Nova_Bridge_Suite_Posting_Settings::sanitize( $blank )['author_user_id'], 'A credential-only save preserves a previously selected, now unavailable user.' );
Nova_Bridge_Suite_Layout_Recipes::$pending = true;
Nova_Bridge_Suite_Connection_Layout_Sync::after_save( [], Nova_Bridge_Suite_Posting_Settings::connection(), Nova_Bridge_Suite_Posting_Settings::connection() );
$prompt = render_form();
check( str_contains( $prompt, 'nova-sync-layouts-dialog' ) && str_contains( $prompt, 'Synchronize now' ) && str_contains( $prompt, 'Later' ), 'Saving with unsynchronized layouts offers a post-save choice.' );
check( str_contains( $prompt, '[sync_layouts_environment]' ) && str_contains( $prompt, 'data-nova-sync-layouts' ), 'The retry binds the saved connection and requires explicit synchronization.' );
check( ! str_contains( render_form(), 'id="nova-sync-layouts-dialog"' ), 'The post-save prompt is consumed once.' );
Nova_Bridge_Suite_Layout_Recipes::$pending = false;
$saved = $first;
check( str_contains( render_form(), 'Current execution account #17' ), 'Execution and attribution are shown separately.' );
$rest_base = '/cms/custom/';
check( str_contains( render_form(), '/cms/custom/nova-bridge/v1/posting/ready' ) && str_contains( render_form(), '/cms/custom/nova-bridge/v1/posting/continue' ), 'The hosting rules use both resolved endpoints.' );
$rest_base = '/?rest_route=/';
check( str_contains( render_form(), 'Never expose a shared entry point' ), 'Query-based endpoints require additional hosting review.' );
unset( $rest_base );
// The byline, administrator and execution member can all be different.
function execution_fields( $id ): array {
    check( 1 === preg_match( '~\[execution_state\]" value="([^"]+)"~', render_form(), $matches ), 'The account choice is tied to the displayed execution state.' );
    return [ 'execution_user_id' => $id, 'execution_state' => $matches[1] ];
}
$users[17] = (object) [ 'ID' => 17, 'display_name' => 'Administrator' ];
$users[28] = (object) [ 'ID' => 28, 'display_name' => 'NOVA <author>' ];
$users[31] = (object) [ 'ID' => 31, 'display_name' => 'Second publisher' ];
$markup = render_form();
check( 1 === preg_match( '~<details class="nova-execution-account"><summary>Advanced · Execution account</summary>(.*?)</details>~s', $markup, $panel ), 'The optional picker starts collapsed.' );
check( str_contains( $panel[1], '[execution_user_id]' ) && ! str_contains( $panel[1], 'value="17"' ) && str_contains( $panel[1], 'NOVA &lt;author&gt; (#28)' ), 'Only eligible choices with escaped names and distinct IDs are displayed.' );
check( ! isset( Nova_Bridge_Suite_Posting_Settings::sanitize( $blank + execution_fields( '0' ) )['dedicated_actor'] ), 'The default preserves existing execution behavior.' );
$pin = execution_fields( '28' ) + [ 'author_user_id' => '31' ];
foreach ( [ 17, '-1', '28abc', '028', true, null, [], '999', '' ] as $bad ) {
    check( $saved === Nova_Bridge_Suite_Posting_Settings::sanitize( [ 'execution_user_id' => $bad ] + $pin ), 'Invalid and privileged selections are rejected.' );
}
$admin = false;
check( Nova_Bridge_Suite_Posting_Settings::sanitize( $pin ) === $saved, 'Only a settings administrator can pin an account.' );
$admin = true;
$saved = Nova_Bridge_Suite_Posting_Settings::sanitize( $pin );
check( $saved['dashboard_actor'] && $saved['dedicated_actor'] && 28 === $saved['actor_user_id'] && 31 === $saved['author_user_id'] && $saved['enabled'], 'An administrator can pin an eligible member and a different byline.' );
check( 28 === Nova_Bridge_Suite_Posting_Actor::dedicated_id() && null === Nova_Bridge_Suite_Posting_Actor::configured_id(), 'Dashboard selection does not pretend to be a deployment setting.' );
$saving_admin = 41;
$second = Nova_Bridge_Suite_Posting_Settings::sanitize( execution_fields( '28' ) + [ 'author_user_id' => 17 ] );
check( 28 === $second['actor_user_id'] && 17 === $second['author_user_id'], 'A different administrator can change the byline without becoming the execution user.' );
check( 28 === Nova_Bridge_Suite_Posting_Settings::sanitize( [ 'author_user_id' => 17 ] )['actor_user_id'], 'Partial saves keep the execution account.' );
check( $saved === Nova_Bridge_Suite_Posting_Settings::sanitize( $pin ) && 'nova_posting_actor_changed' === end( $errors ), 'Stale forms cannot replace a newer choice.' );
check( $saved === Nova_Bridge_Suite_Posting_Settings::sanitize( execution_fields( '0' ) ), 'Clearing a pin requires confirmation.' );
$reset = Nova_Bridge_Suite_Posting_Settings::sanitize( execution_fields( '0' ) + [ 'restore_administrator' => '1' ] );
check( ! isset( $reset['dedicated_actor'] ) && ! isset( $reset['dashboard_actor'] ) && 41 === $reset['actor_user_id'], 'A deliberate reset restores only the saving administrator.' );
unset( $saving_admin, $users[28] );
check( ! Nova_Bridge_Suite_Posting_Settings::connection()['enabled'] && str_contains( render_form(), 'selected>Previous account unavailable (#28)' ), 'A removed member blocks delivery and cannot be replaced by the first option.' );
check( $saved === Nova_Bridge_Suite_Posting_Settings::sanitize( $blank ), 'A revoked member cannot silently be replaced.' );
$replacement = Nova_Bridge_Suite_Posting_Settings::sanitize( execution_fields( '31' ) );
check( 31 === $replacement['actor_user_id'] && $replacement['enabled'], 'Another eligible member can be chosen explicitly.' );
$users[28] = (object) [ 'ID' => 28, 'display_name' => 'NOVA <author>' ];
unset( $users[31] );
$saved = $first;
define( 'NOVA_POSTING_TOKEN', $input['token'] );
$partial = Nova_Bridge_Suite_Posting_Settings::sanitize( [ 'token' => 'forged', 'webhook_secret' => '' ] );
check( ! isset( $partial['token'] ) && $partial['webhook_secret'] === $first['webhook_secret'] && $partial['enabled'], 'Partial management keeps unrelated blank password controls unchanged.' );
check( $saved === Nova_Bridge_Suite_Posting_Settings::sanitize( [ 'base_url' => 'https://other.example', 'webhook_secret' => 'other' ] ) && 'nova_posting_managed_switch' === end( $errors ), 'An external token cannot follow a form change of destination.' );
check( $saved === Nova_Bridge_Suite_Posting_Settings::sanitize( [ 'site_id' => '' ] ) && 'nova_posting_config' === end( $errors ), 'Incomplete connections leave the original credential in place.' );
define( 'NOVA_POSTING_SERVICE_URL', $input['base_url'] );
define( 'NOVA_POSTING_SITE_ID', strtoupper( $input['site_id'] ) );
define( 'NOVA_POSTING_WEBHOOK_SECRET', $input['webhook_secret'] );
$markup = render_form();
check( ! str_contains( $markup, $input['token'] ) && ! str_contains( $markup, $input['webhook_secret'] ) && 4 === substr_count( $markup, 'Managed by <code>' ), 'All configured fields show ownership without revealing secrets.' );
foreach ( array_keys( $input ) as $key ) {
    check( ! str_contains( $markup, 'name="' . Nova_Bridge_Suite_Posting_Settings::OPTION . '[' . $key . ']"' ), 'Managed values never post.' );
}
check( $saved === Nova_Bridge_Suite_Posting_Settings::sanitize( [] ), 'Registration leaves existing credentials alone.' );
$clean = Nova_Bridge_Suite_Posting_Settings::sanitize( array_fill_keys( array_keys( $input ), 'forged' ) + [ 'url_scope_enabled' => '1' ] );
check( ! isset( $clean['token'] ) && ! isset( $clean['webhook_secret'] ) && $clean['base_url'] === $input['base_url'] && $clean['site_id'] === $input['site_id'] && $clean['enabled'] && $clean['url_scope_enabled'], 'Saving a complete managed connection removes stored secrets and retains the approved journal destination.' );
check( [ 'base_url' => $input['base_url'], 'site_id' => $input['site_id'] ] === $clean['managed_destination'], 'The approved baseline contains only public destination values.' );
$saved = array_replace( $first, [ 'base_url' => 'https://POSTING.EXAMPLE:443/' ] );
check( Nova_Bridge_Suite_Posting_Settings::connection()['enabled'], 'Host case and default port aliases are the same environment.' );
$saved = array_merge( $first, [ 'base_url' => 'https://old.example' ] );
$pending = Nova_Bridge_Suite_Posting_Settings::connection();
check( ! $pending['enabled'] && 'https://old.example' === $pending['base_url'] && '' === $pending['token'] && '' === $pending['webhook_secret'], 'A changed managed destination suspends delivery before a save can bind the prior journal to new credentials.' );
check( str_contains( render_form(), '[confirm_managed_switch]' ) && str_contains( render_form(), 'value="https://posting.example"' ), 'The administrator sees the proposed managed destination.' );
$recovery_markup = render_form();
check( str_contains( $recovery_markup, '[recover_managed_destination]' ) && str_contains( $recovery_markup, '_nova_recover_nonce' ) && str_contains( $recovery_markup, 'Verify and resume existing connection' ) && ! str_contains( $recovery_markup, $input['token'] ) && ! str_contains( $recovery_markup, $input['webhook_secret'] ), 'Legacy recovery uses a separate action with no credentials in the form.' );
$saved['managed_destination'] = [ 'base_url' => $saved['base_url'], 'site_id' => $saved['site_id'] ];
check( ! str_contains( render_form(), '[recover_managed_destination]' ) && str_contains( render_form(), '[confirm_managed_switch]' ), 'An approved baseline leaves only the explicit switch workflow.' );
unset( $saved['managed_destination'] );
check( $saved === Nova_Bridge_Suite_Posting_Settings::sanitize( $blank ) && 'nova_posting_managed_switch' === end( $errors ), 'Saving unrelated settings cannot approve cancellation.' );
check( $saved === Nova_Bridge_Suite_Posting_Settings::sanitize( $blank + [ 'confirm_managed_switch' => '1' ] ), 'A generic confirmation cannot authorize switching.' );
check( 1 === preg_match( '/\[confirm_managed_switch\]" value="([^"]+)"/', render_form(), $approval ), 'The confirmation value identifies the displayed switch.' );
$confirm = [ 'confirm_managed_switch' => $approval[1] ];
$approved = Nova_Bridge_Suite_Posting_Settings::sanitize( $blank + $confirm );
check( $approved['enabled'] && $approved['base_url'] === $input['base_url'] && ! isset( $approved['token'] ) && ! isset( $approved['webhook_secret'] ), 'Explicit approval exposes the real change to the guarded archive path.' );
$saved['base_url'] = 'https://different.example';
check( $saved === Nova_Bridge_Suite_Posting_Settings::sanitize( $blank + $confirm ), 'A stale tab cannot cancel a different active connection.' );
$saved['base_url'] = $input['base_url'];
check( $saved === Nova_Bridge_Suite_Posting_Settings::sanitize( $blank + $confirm ), 'A resolved switch cannot be confirmed again.' );
$saved['site_id'] = '12345678-1234-4234-8234-123456789abd';
check( ! Nova_Bridge_Suite_Posting_Settings::connection()['enabled'] && $saved === Nova_Bridge_Suite_Posting_Settings::sanitize( $blank ), 'A different managed site ID needs the same approval.' );
$saved = [];
check( ! Nova_Bridge_Suite_Posting_Settings::connection()['enabled'], 'An otherwise complete connection with no saved actor stays idle until a posting user is chosen.' );
$saved = [ 'actor_user_id' => 17 ];
$effective = Nova_Bridge_Suite_Posting_Settings::connection();
check( $effective['enabled'] && $effective['site_id'] === $input['site_id'] && [ 'actor_user_id' => 17 ] === $saved, 'A complete wp-config connection with a saved actor is recognized without persisting its credentials.' );
require dirname( __DIR__ ) . '/includes/class-nova-bridge-suite-posting-connection.php';
$saving = new ReflectionProperty( Nova_Bridge_Suite_Posting_Connection::class, 'saving' );
if ( PHP_VERSION_ID < 80100 ) { $saving->setAccessible( true ); }
$saving->setValue( null, true );
$trusted = $changed + [ 'history_archived' => true ];
check( Nova_Bridge_Suite_Posting_Settings::sanitize( $trusted ) === $trusted, 'WordPress resanitization preserves the guarded save and its private archive marker.' );
$saving->setValue( null, false );
$users = [ 17 => (object) [ 'ID' => 17, 'display_name' => 'Administrator' ], 28 => (object) [ 'ID' => 28, 'display_name' => 'Site editor' ] ];
$saved = [ 'actor_user_id' => 28, 'author_user_id' => 17, 'dedicated_actor' => true ];
check( ! Nova_Bridge_Suite_Posting_Settings::connection()['enabled'] && str_contains( render_form(), '[restore_administrator]' ), 'A missing dedicated setting stops delivery and offers an explicit return to default execution.' );
check( Nova_Bridge_Suite_Posting_Settings::sanitize( $blank ) === $saved, 'An ordinary save cannot restore administrator privileges.' );
$restored = Nova_Bridge_Suite_Posting_Settings::sanitize( $blank + [ 'restore_administrator' => '1' ] );
check( ! isset( $restored['dedicated_actor'] ) && 17 === $restored['actor_user_id'], 'The administrator can explicitly return to default execution after removing the configuration.' );
$saved = [ 'actor_user_id' => 17 ];
$pre_config = execution_fields( '28' );
define( 'NOVA_POSTING_ACTOR_USER_ID', 28 );
check( Nova_Bridge_Suite_Posting_Settings::sanitize( $pre_config ) === $saved && 'nova_posting_actor_changed' === end( $errors ), 'An old form cannot accidentally authorize a new deployment pin.' );
check( ! str_contains( render_form(), '[execution_user_id]' ) && str_contains( render_form(), 'id="nova-execution-user" readonly' ), 'Deployment management replaces the editable field.' );
check( $saved === Nova_Bridge_Suite_Posting_Connection::protect_update( $replacement, $saved ), 'Direct option changes cannot pin an account.' );
$managed = Nova_Bridge_Suite_Posting_Settings::sanitize( [ 'execution_user_id' => 17, 'dashboard_actor' => true ] + $blank );
check( 28 === $managed['actor_user_id'] && ! isset( $managed['dashboard_actor'] ), 'Injected form keys cannot override a managed ID or mark it as a local selection.' );
check( $managed === Nova_Bridge_Suite_Posting_Connection::protect_update( $saved, $managed ), 'Direct option changes cannot remove a pin.' );
check( ! Nova_Bridge_Suite_Posting_Settings::connection()['enabled'] && str_contains( render_form(), 'authorize execution account #28' ) && str_contains( render_form(), 'value="17" selected' ), 'Configuration alone cannot switch a legacy connection or change the suggested byline.' );
check( $saved === Nova_Bridge_Suite_Posting_Settings::sanitize( [] ), 'An empty registration is not authorization.' );
$admin = false;
check( '' === render_form() && $saved === Nova_Bridge_Suite_Posting_Settings::sanitize( $blank ), 'Only administrators can view or authorize the configured user.' );
$admin = true;
$saved = Nova_Bridge_Suite_Posting_Settings::sanitize( $blank );
check( 28 === $saved['actor_user_id'] && 17 === $saved['author_user_id'] && $saved['dedicated_actor'] && $saved['enabled'], 'The saved execution account is restricted and the legacy byline is unchanged.' );
check( str_contains( render_form(), 'Dedicated execution account #28 is eligible' ), 'The admin sees the eligible execution ID separately from the byline.' );
$again = Nova_Bridge_Suite_Posting_Settings::sanitize( $blank + [ 'author_user_id' => 28, 'restore_administrator' => '1' ] );
check( 28 === $again['actor_user_id'] && 28 === $again['author_user_id'] && $again['dedicated_actor'], 'A later administrator save cannot override the deployment configuration.' );
$network = true;
check( ! Nova_Bridge_Suite_Posting_Settings::connection()['enabled'], 'A global scalar cannot act on a network.' );
$network = false;
unset( $users[28] );
check( ! Nova_Bridge_Suite_Posting_Settings::connection()['enabled'] && $saved === Nova_Bridge_Suite_Posting_Settings::sanitize( $blank ), 'Removing the actor blocks execution and does not restore an administrator.' );
define( 'NOVA_POSTING_CONFIG_BLOG_ID', 2 );
$other = Nova_Bridge_Suite_Posting_Settings::connection();
check( ! $other['enabled'] && '' === $other['token'] && '' === $other['webhook_secret'] && '' === $other['site_id'] && $saved === Nova_Bridge_Suite_Posting_Settings::sanitize( $blank ), 'Switched blog cannot use or save another site’s managed credentials.' );
echo "PASS {$checks} posting connection checks\n";

<?php
/** Reproduce admin plugin load before WordPress rebuilds the request superglobal. */
define( 'ABSPATH', __DIR__ . '/' );
require getenv( 'NOVA_WP_CORE_FIXTURE' ) . '/plugin.php';
require dirname( __DIR__, 3 ) . '/includes/class-nova-bridge-suite-wpml-support.php';
use Nova_Bridge_Suite_WPML_Support as Languages;

function is_admin() { return $GLOBALS['admin']; }
function admin_scope( $screen, array $query, array $form, bool $writing, bool $admin = true, bool $network_load = false ) {
    $GLOBALS['wp_filter'] = [];
    foreach ( [ 'bootstrapped', 'runtime_bootstrapped', 'option_localization_bootstrapped' ] as $key ) {
        $property = new ReflectionProperty( Languages::class, $key );
        if ( PHP_VERSION_ID < 80100 ) { $property->setAccessible( true ); }
        $property->setValue( null, false );
    }
    $GLOBALS['admin'] = $admin;
    if ( $network_load ) { unset( $GLOBALS['pagenow'] ); } else { $GLOBALS['pagenow'] = $screen; }
    $_GET = $query;
    $_POST = $form;
    $_REQUEST = [ 'action' => 'unrelated' ];
    $_SERVER['SCRIPT_NAME'] = '/subdir/wp-admin/' . $screen;
    $_SERVER['REQUEST_METHOD'] = $form ? 'POST' : 'GET';
    Languages::bootstrap();
    foreach ( [ 'wpml_config_array', 'pll_get_post_types', 'pll_translate_post_meta' ] as $hook ) {
        if ( ! has_filter( $hook ) ) { throw new RuntimeException( 'Runtime language hooks must stay available on ' . $screen ); }
    }
    foreach ( [ 'pre_option_quarantined_cpt_bodyclean_label_author', 'allowed_options', 'pre_update_option' ] as $hook ) {
        if ( $writing === has_filter( $hook ) ) { throw new RuntimeException( 'Unexpected localization scope on ' . $screen . ' for ' . json_encode( $query + $form ) ); }
    }
}

foreach ( [ 'post', 'page' ] as $type ) {
    admin_scope( 'post.php', [], [ 'action' => 'editpost', 'post_type' => $type, 'post_ID' => 3 ], true );
    admin_scope( 'post.php', [], [ 'action' => 'post', 'post_type' => $type ], true );
    admin_scope( 'post.php', [ 'post' => 3, 'action' => 'edit' ], [], false );
    foreach ( [ 'delete', 'trash', 'untrash' ] as $action ) {
        admin_scope( 'post.php', [ 'action' => $action, 'post' => 3 ], [], true );
        admin_scope( 'edit.php', [ 'action' => $action, 'post_type' => $type, 'post' => [ 3, 4 ] ], [], true );
    }
    admin_scope( 'edit.php', [ 'action' => 'edit', 'post_type' => $type, 'post' => [ 3, 4 ] ], [], true );
    admin_scope( 'admin-ajax.php', [], [ 'action' => 'inline-save', 'post_type' => $type ], true );
}
admin_scope( 'post.php', [], [ 'action' => 'editpost' ], true, true, true );
admin_scope( 'post.php', [ 'action' => 'edit' ], [ 'action' => 'editpost' ], true );
admin_scope( 'post.php', [], [ 'deletepost' => 'Delete' ], true );
admin_scope( 'edit.php', [ 'delete_all' => 'Empty trash' ], [], true );
admin_scope( 'admin-ajax.php', [], [ 'action' => 'heartbeat', 'data' => [ 'wp_autosave' => [ 'post_id' => 3 ] ] ], true );
admin_scope( 'admin-ajax.php', [], [ 'action' => 'heartbeat' ], false );
admin_scope( 'admin-ajax.php', [], [ 'action' => 'inline-save-tax' ], false );
admin_scope( 'options.php', [], [ 'action' => 'update', 'option_page' => 'service-cpt' ], false );
admin_scope( 'options.php', [], [ 'action' => 'editpost' ], false );
admin_scope( 'edit.php', [ 'page' => 'settings', 'action' => 'edit' ], [], false );
admin_scope( 'edit.php', [ 'filter_action' => 'Filter', 'action' => 'delete' ], [], false );
admin_scope( 'post.php', [], [ 'action' => [ 'invalid' ] ], false );
admin_scope( 'post.php', [], [ 'action' => 'editpost' ], false, false );
admin_scope( 'index.php', [], [ 'action' => 'trash' ], false, false );
echo "PASS localized admin content writes, post/page screens, settings and visitor forms\n";

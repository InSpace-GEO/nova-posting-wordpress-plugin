<?php
/** WordPress invokes this file without booting the plugin. Clean only the current site. */
defined( 'WP_UNINSTALL_PLUGIN' ) && defined( 'ABSPATH' ) || exit;

// An inactive copy of Bridge Suite can still own the same credentials and delivery history.
$installed = array_merge( array_keys( get_plugins() ), array_keys( get_mu_plugins() ) );
if ( in_array( 'nova-bridge-suite.php', array_map( 'basename', $installed ), true )
    || ( defined( 'NOVA_BRIDGE_SUITE_PLUGIN_FILE' ) && 'nova-wordpress-plugin.php' !== basename( NOVA_BRIDGE_SUITE_PLUGIN_FILE ) ) ) {
    return;
}

require_once __DIR__ . '/includes/lifecycle.php';
nova_wordpress_clear_delivery_state();
delete_option( 'nova_wordpress_plugin_version' );
delete_option( 'nova_bridge_posting_continuation_failure' );
foreach ( str_split( '0123456789abcdef' ) as $bucket ) {
    delete_option( 'nova_bridge_posting_wakes_' . $bucket );
}

// Preserve the journal storage selector, connection identity, mappings, receipts and content.
if ( defined( 'NOVA_WORDPRESS_DELETE_SECRETS_ON_UNINSTALL' ) && true === NOVA_WORDPRESS_DELETE_SECRETS_ON_UNINSTALL ) {
    $connection = get_option( 'nova_bridge_posting_connection', null );
    if ( is_array( $connection ) ) {
        unset( $connection['token'], $connection['webhook_secret'] );
        update_option( 'nova_bridge_posting_connection', $connection, false );
    }
}

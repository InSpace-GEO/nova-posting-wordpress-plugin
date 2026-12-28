<?php
/** Cleanup shared by the deactivation hook and WordPress's standalone uninstaller. */
defined( 'ABSPATH' ) || exit;

function nova_wordpress_clear_delivery_state(): void {
    wp_clear_scheduled_hook( 'nova_bridge_posting_drain' );
    delete_option( 'nova_bridge_posting_continuation' );
    // Let a reactivated connection perform its normal catch-up.
    delete_option( 'nova_bridge_posting_webhook_bootstrap' );
}

function nova_wordpress_deactivate_site( bool $network_wide, bool $current ): void {
    $site = (array) get_option( 'active_plugins', [] );
    $network = is_multisite() ? array_keys( (array) get_site_option( 'active_sitewide_plugins', [] ) ) : [];
    $active = array_map( 'basename', array_merge( $site, $network ) );
    $plugin = plugin_basename( dirname( __DIR__ ) . '/nova-wordpress-plugin.php' );
    // The hook runs before WordPress saves the changed active plugin list.
    if ( in_array( 'nova-bridge-suite.php', $active, true ) || in_array( $plugin, $network_wide ? $site : $network, true ) ) {
        return;
    }

    if ( $current && method_exists( 'Nova_Bridge_Suite_Posting_Delivery', 'cancel_queued_work' ) ) {
        // A batch queued during initialization could otherwise schedule a new drain at shutdown.
        Nova_Bridge_Suite_Posting_Delivery::cancel_queued_work();
    }
    nova_wordpress_clear_delivery_state();

    // switch_to_blog() changes options but does not reload the other site's plugins.
    // Avoid the request's cached module conflicts and never bootstrap a CPT during cleanup.
    $settings = get_option( 'nova_wordpress_plugin_modules', null );
    if ( null === $settings ) {
        $settings = get_option( 'nova_bridge_settings', [] );
    }
    $blog = ! empty( $settings['custom_post_types'] ) && ! in_array( 'quarantined-cpt.php', $active, true );
    $service = ! empty( $settings['service_page_cpt'] ) && ! in_array( 'service-page-cpt.php', $active, true );
    if ( $blog ) {
        delete_option( 'quarantined_cpt_rewrite_ready' );
        delete_option( 'quarantined_cpt_bodyclean_rewrite_signature' );
    }
    if ( $blog || $service ) {
        // Core regenerates the cache from the remaining registrations on the next request.
        delete_option( 'rewrite_rules' );
    }
}

function nova_wordpress_deactivate_modules( bool $network_wide = false ): void {
    if ( ! $network_wide || ! is_multisite() ) {
        nova_wordpress_deactivate_site( false, true );
        return;
    }

    // Bound the walk to the current network's site count at the start of deactivation.
    $query = [ 'network_id' => get_current_network_id(), 'deleted' => 0 ];
    $count = (int) get_sites( $query + [ 'count' => true ] );
    $origin = get_current_blog_id();
    for ( $offset = 0; $offset < $count; $offset += 100 ) {
        $sites = get_sites( $query + [ 'fields' => 'ids', 'number' => 100, 'offset' => $offset, 'orderby' => 'id', 'order' => 'ASC' ] );
        foreach ( $sites as $id ) {
            $current = $origin === (int) $id;
            if ( ! $current ) {
                switch_to_blog( (int) $id );
            }
            try {
                nova_wordpress_deactivate_site( true, $current );
            } finally {
                if ( ! $current ) {
                    restore_current_blog();
                }
            }
        }
    }
}

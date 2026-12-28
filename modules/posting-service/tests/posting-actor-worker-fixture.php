<?php
/** Site user API used by standalone delivery worker tests. */
function get_current_blog_id() { return 1; }
function is_user_member_of_blog( $id, $blog_id ) { return $blog_id === 1 && in_array( $id, [ 1, 2 ], true ); }
function get_userdata( $id ) { return (object) [ 'ID' => $id ]; }
function get_post_types( $args, $output ) {
    $types = [ 'page' => (object) [ 'name' => 'page', 'public' => true, 'show_ui' => true, 'show_in_rest' => true, 'cap' => (object) [ 'edit_posts' => 'edit_pages', 'create_posts' => 'edit_pages', 'publish_posts' => 'publish_pages' ] ] ];
    $types += $GLOBALS['extra_post_types'] ?? [];
    return 'names' === $output ? array_keys( $types ) : $types;
}
function user_can( $user, $cap ) {
    if ( 'publish_pages' === $cap && $user->ID === ( $GLOBALS['no_publish_actor'] ?? 0 ) ) { return false; }
    if ( in_array( $cap, [ 'manage_options', 'activate_plugins', 'install_plugins', 'update_plugins', 'edit_plugins', 'edit_themes', 'edit_users', 'create_users', 'promote_users', 'delete_users', 'manage_network', 'delete_plugins', 'update_core', 'install_themes', 'update_themes', 'delete_themes', 'switch_themes', 'edit_theme_options', 'remove_users', 'manage_network_users', 'manage_network_plugins', 'manage_network_themes', 'manage_network_options' ], true ) && $user->ID === ( $GLOBALS['restricted_member'] ?? 0 ) ) { return false; }
    return $user->ID !== ( $GLOBALS['revoked_actor'] ?? 0 );
}

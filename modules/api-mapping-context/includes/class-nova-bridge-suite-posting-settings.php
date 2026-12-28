<?php
/** Private connection settings for the site's posting-service plugin credential. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once dirname( __DIR__, 2 ) . '/posting-service/includes/class-nova-bridge-suite-posting-url-scope.php';
require_once dirname( __DIR__, 2 ) . '/posting-service/includes/class-nova-bridge-suite-posting-actor.php';
require_once dirname( __DIR__, 2 ) . '/posting-service/includes/class-nova-bridge-suite-connection-layout-sync.php';

final class Nova_Bridge_Suite_Posting_Settings {
    public const OPTION = Nova_Bridge_Suite_Posting_Actor::CONNECTION_OPTION;
    private const CONFIG = [ 'base_url' => 'NOVA_POSTING_SERVICE_URL', 'site_id' => 'NOVA_POSTING_SITE_ID', 'token' => 'NOVA_POSTING_TOKEN', 'webhook_secret' => 'NOVA_POSTING_WEBHOOK_SECRET' ];
    private const GROUP = 'nova_bridge_posting_connection_settings';

    public static function bootstrap(): void {
        add_action( 'admin_init', [ __CLASS__, 'register' ] );
        add_action( 'admin_post_nova_posting_save', [ __CLASS__, 'save_form' ] );
        add_filter( 'rest_dispatch_request', [ 'Nova_Bridge_Suite_Posting_Connection', 'dispatch' ], 10, 4 );
        add_filter( 'pre_update_option_' . self::OPTION, [ 'Nova_Bridge_Suite_Posting_Connection', 'protect_update' ], 10, 2 );
        add_action( 'update_option_' . self::OPTION, [ __CLASS__, 'updated' ], 10, 3 );
    }

    public static function register(): void {
        register_setting( self::GROUP, self::OPTION, [ 'type' => 'array', 'show_in_rest' => false, 'sanitize_callback' => [ __CLASS__, 'sanitize' ] ] );
        add_option( self::OPTION, [], '', 'no' );
    }

    public static function connection(): array {
        $value = get_option( self::OPTION, [] );
        return self::effective_connection( is_array( $value ) ? $value : [] );
    }

    /** These spellings cover earlier URL formatting without ever accepting a different origin. */
    public static function legacy_origins( string $origin ): array {
        $plain = rtrim( $origin, '/' );
        $canonical = preg_replace( '/:443$/D', '', strtolower( $plain ) );
        $origins = [ $plain, $canonical ];
        if ( ! isset( wp_parse_url( $canonical )['port'] ) ) { $origins[] = $canonical . ':443'; }
        return array_unique( array_merge( $origins, array_map( static fn( $alias ) => $alias . '/', $origins ) ) );
    }

    /** Older releases overrode stale dashboard fields without recording the active destination. */
    public static function matches_legacy_runner( array $value ): ?bool {
        if ( isset( $value['managed_destination'] ) || ! class_exists( 'Nova_Bridge_Suite_Posting_Delivery' ) ) { return null; }
        $marker = get_option( Nova_Bridge_Suite_Posting_Delivery::BOOTSTRAP_OPTION, '' );
        if ( ! is_string( $marker ) || '' === $marker ) { return null; }
        $value['paused'] = false;
        $value['site_id'] = is_string( $value['site_id'] ?? null ) ? strtolower( $value['site_id'] ) : '';
        if ( ! is_string( $value['base_url'] ?? null ) || '' === $value['base_url'] || '' === $value['site_id'] ) { return false; }
        foreach ( self::legacy_origins( $value['base_url'] ) as $origin ) {
            $value['base_url'] = $origin;
            if ( hash_equals( $marker, Nova_Bridge_Suite_Posting_Delivery::bootstrap_key( $value ) ) ) { return true; }
        }
        return false;
    }

    /** Never apply a confirmation submitted from a tab opened before another change. */
    private static function switch_confirmation( array $settings ): string {
        return Nova_WordPress_Environment::identity( $settings ) . ':' . Nova_WordPress_Environment::identity( $settings['pending_destination'] );
    }

    private static function dashboard_return( array $settings ): bool {
        return ! empty( $settings['managed_destination'] ) && ! empty( $settings['pending_destination'] )
            && ! array_filter( self::CONFIG, 'defined' );
    }

    /** This action can verify only a previously unrecorded destination with both credentials supplied externally. */
    public static function recovery_confirmation( array $settings ): ?string {
        if ( empty( $settings['pending_destination'] ) || isset( $settings['managed_destination'] )
            || count( array_filter( self::CONFIG, 'defined' ) ) !== count( self::CONFIG ) ) { return null; }
        return 'keep:' . self::switch_confirmation( $settings );
    }

    public static function effective_connection( array $value ): array {
        $value += [ 'base_url' => '', 'site_id' => '', 'token' => '', 'webhook_secret' => '', 'actor_user_id' => 0, 'actor_user_selected' => false, 'url_scope_enabled' => false, 'url_scope_excluded_paths' => [] ];
        $out_of_scope = defined( 'NOVA_POSTING_CONFIG_BLOG_ID' ) && NOVA_POSTING_CONFIG_BLOG_ID !== get_current_blog_id();
        $approved = $value['managed_destination'] ?? $value;
        $saved_origin = is_string( $approved['base_url'] ?? null ) ? $approved['base_url'] : '';
        $saved_site = is_string( $approved['site_id'] ?? null ) ? strtolower( $approved['site_id'] ) : '';
        foreach ( self::CONFIG as $key => $constant ) {
            if ( defined( $constant ) ) { $value[ $key ] = is_string( constant( $constant ) ) ? constant( $constant ) : ''; }
        }
        $value['base_url'] = is_string( $value['base_url'] ) ? $value['base_url'] : '';
        $value['site_id'] = is_string( $value['site_id'] ) ? strtolower( $value['site_id'] ) : '';
        $value['paused'] = false;
        // Preserve the exact service URL in the runner marker, while comparing canonical identities.
        $changed_origin = '' !== $saved_origin && $saved_origin !== $value['base_url']
            && Nova_WordPress_Environment::identity( $approved ) !== Nova_WordPress_Environment::identity( $value );
        $changed = $changed_origin || ( '' !== $saved_site && $saved_site !== $value['site_id'] );
        $missing = ( '' === $saved_site && defined( 'NOVA_POSTING_SITE_ID' ) ) || ( '' === $saved_origin && defined( 'NOVA_POSTING_SERVICE_URL' ) );
        $matched = ! $out_of_scope && ( $changed || $missing ) ? self::matches_legacy_runner( $value ) : null;
        if ( ! $out_of_scope && $missing && null === $matched && class_exists( 'Nova_Bridge_Suite_Posting_Delivery' )
            && ! empty( get_option( Nova_Bridge_Suite_Posting_Delivery::LAST_RUN_OPTION, [] )['site_id'] ) ) {
            // Deactivation may clear the marker. A previous run still distinguishes this from first setup.
            $matched = false;
        }
        if ( ! $out_of_scope && ( ( $changed && ! $matched ) || ( $missing && false === $matched ) ) ) {
            // A prior runner with no public address cannot be archived under a guessed identity.
            if ( $missing ) { $value['unknown_destination'] = true; }
            $value['pending_destination'] = [ 'base_url' => $value['base_url'], 'site_id' => $value['site_id'] ];
            $value['base_url'] = $saved_origin;
            $value['site_id'] = $saved_site;
            $value['token'] = '';
            $value['webhook_secret'] = '';
        }
        // A per-site loader may have initialized constants before another plugin switched blogs.
        if ( $out_of_scope ) {
            $value['base_url'] = $value['site_id'] = $value['token'] = $value['webhook_secret'] = '';
            unset( $value['pending_destination'] );
        }
        $dedicated = Nova_Bridge_Suite_Posting_Actor::dedicated_id( $value );
        $value['actor_user_id'] = (int) $value['actor_user_id'];
        $value['author_user_id'] = (int) ( $value['author_user_id'] ?? $value['actor_user_id'] );
        // Changing the deployment configuration cannot silently switch the account on a live connection.
        if ( null !== $dedicated || ! empty( $value['dedicated_actor'] ) ) {
            if ( empty( $value['dedicated_actor'] ) || $dedicated !== $value['actor_user_id'] || ! Nova_Bridge_Suite_Posting_Actor::dedicated_eligible( $dedicated ) ) {
                $value['actor_user_id'] = 0;
            }
        }
        // Keep the connector's existing interface. Local switches from earlier releases no longer control delivery.
        $value['enabled'] = $value['actor_user_id'] > 0 && $value['author_user_id'] > 0 && is_string( $value['webhook_secret'] ) && '' !== $value['webhook_secret'] && null === ( new Nova_Bridge_Suite_Posting_Client( $value ) )->connection_error();
        $value['url_scope_enabled'] = ! empty( $value['url_scope_enabled'] );
        $value['receive_shared_layouts'] = ! empty( $value['receive_shared_layouts'] );
        return $value;
    }

    public static function updated( $old, $next, $option ): void {
        if ( class_exists( 'Nova_Bridge_Suite_Posting_Connection' ) && Nova_Bridge_Suite_Posting_Connection::saving() ) { return; }
        if ( class_exists( 'Nova_Bridge_Suite_Posting_Delivery' ) ) {
            if ( class_exists( 'Nova_Bridge_Suite_Posting_Connection' ) ) { Nova_Bridge_Suite_Posting_Delivery::guarded_initialize(); }
            else { Nova_Bridge_Suite_Posting_Delivery::initialize(); }
            if ( ! empty( $next['enabled'] ) && ! Nova_Bridge_Suite_Posting_Delivery::ensure_schema() ) { add_settings_error( self::OPTION, 'nova_posting_storage', 'Delivery storage could not be initialized. New deliveries remain unavailable.' ); }
            return;
        }
        if ( ! empty( $next['enabled'] ) && class_exists( 'Nova_Bridge_Suite_Posting_Jobs' ) ) {
            $installed = ( new Nova_Bridge_Suite_Posting_Jobs() )->install();
            if ( true !== $installed ) { add_settings_error( self::OPTION, 'nova_posting_storage', 'Delivery storage could not be initialized. New deliveries remain unavailable.' ); }
        }
    }

    /** A form opened before a change of execution account must be reloaded before authorizing a save. */
    private static function execution_state( array $saved ): string {
        $source = ! empty( $saved['dashboard_actor'] ) ? 'dashboard' : ( ! empty( $saved['dedicated_actor'] ) ? 'managed' : 'default' );
        return get_current_blog_id() . ':' . $source . ':' . (int) ( $saved['actor_user_id'] ?? 0 ) . ':' . ( Nova_Bridge_Suite_Posting_Actor::configured_id() ?? '-' );
    }

    /** The author and legacy actor_user_id fields only choose the byline. */
    private static function select_execution_account( array $old, array $input, array &$next ): bool {
        $managed = Nova_Bridge_Suite_Posting_Actor::configured_id();
        $selecting = null === $managed && array_key_exists( 'execution_user_id', $input );
        if ( ( $selecting || array_key_exists( 'execution_state', $input ) )
            && ( $input['execution_state'] ?? null ) !== self::execution_state( $old ) ) {
            add_settings_error( self::OPTION, 'nova_posting_actor_changed', 'The execution account settings changed. Reload the connection and check the account before saving.' );
            return false;
        }

        $dedicated = $managed;
        if ( $selecting ) {
            $choice = $input['execution_user_id'];
            if ( ! in_array( $choice, [ '0', 0 ], true ) ) {
                $dedicated = Nova_Bridge_Suite_Posting_Actor::positive_id( $choice );
            }
        } elseif ( null === $managed && ! empty( $old['dashboard_actor'] ) ) {
            // Partial updates must keep the saved account even when the administrator changes the byline.
            $dedicated = Nova_Bridge_Suite_Posting_Actor::dedicated_id( $old );
        }
        if ( null !== $dedicated ) {
            if ( ! Nova_Bridge_Suite_Posting_Actor::dedicated_eligible( $dedicated ) ) {
                add_settings_error( self::OPTION, 'nova_posting_dedicated_actor', 'Choose an eligible content writer on this site without administrative privileges.' );
                return false;
            }
            $next['author_user_id'] = $next['author_user_id'] ?? $old['actor_user_id'] ?? 0;
            $next['actor_user_id'] = $dedicated;
            $next['dedicated_actor'] = true;
            if ( null === $managed ) { $next['dashboard_actor'] = true; }
            else { unset( $next['dashboard_actor'] ); }
        } elseif ( ! empty( $old['dedicated_actor'] ) || ! empty( $old['dashboard_actor'] ) ) {
            if ( '1' !== ( $input['restore_administrator'] ?? '' ) ) {
                add_settings_error( self::OPTION, 'nova_posting_dedicated_actor', 'Choose a dedicated execution account or explicitly confirm the return to administrator permissions under Advanced.' );
                return false;
            }
            unset( $next['dedicated_actor'], $next['dashboard_actor'] );
            $next['actor_user_id'] = get_current_user_id();
        }
        return true;
    }

    public static function sanitize( $input ): array {
        $old = get_option( self::OPTION, [] );
        $old = is_array( $old ) ? $old : [];
        if ( ! is_array( $input ) ) { return $old; }
        // register() can sanitize an empty add_option() on admin_init. It never authorizes a switch.
        if ( ! $input || ( defined( 'NOVA_POSTING_CONFIG_BLOG_ID' ) && NOVA_POSTING_CONFIG_BLOG_ID !== get_current_blog_id() ) ) { return $old; }
        // update_option sanitizes again. The guarded save has already validated this value;
        // preserve its private archive marker rather than rebuilding it from the old option.
        if ( class_exists( 'Nova_Bridge_Suite_Posting_Connection' ) && Nova_Bridge_Suite_Posting_Connection::saving() ) { return $input; }
        if ( ! current_user_can( 'manage_options' ) ) { return $old; }
        $next = $old;
        unset( $next['managed_destination'] );
        // Never accept a shadow value from a form or echo a deployment secret into this option.
        $managed = array_filter( self::CONFIG, 'defined' );
        foreach ( $managed as $key => $constant ) {
            unset( $input[$key], $next[$key] );
            // The public origin and site ID identify the journal to archive on a future switch.
            if ( 'base_url' === $key || 'site_id' === $key ) {
                $next[$key] = is_string( constant( $constant ) ) ? constant( $constant ) : '';
            }
        }
        if ( array_key_exists( 'receive_shared_layouts', $input ) ) {
            $next['receive_shared_layouts'] = in_array( $input['receive_shared_layouts'], [ '1', 1, true ], true );
        }
        $next += [ 'url_scope_enabled' => false, 'url_scope_excluded_paths' => [] ];
        foreach ( [ 'base_url', 'site_id' ] as $key ) {
            if ( isset( $input[ $key ] ) && is_string( $input[ $key ] ) ) { $next[ $key ] = trim( $input[ $key ] ); }
        }
        $next['base_url'] = rtrim( $next['base_url'] ?? '', '/' );
        $next['site_id'] = strtolower( $next['site_id'] ?? '' );
        $parts = wp_parse_url( $next['base_url'] );
        if ( $next['base_url'] && ( ! is_array( $parts ) || ( $parts['scheme'] ?? '' ) !== 'https' || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) || ! in_array( $parts['path'] ?? '', [ '', '/' ], true ) ) ) {
            add_settings_error( self::OPTION, 'nova_posting_url', 'Enter the HTTPS service origin without a path, credentials, query parameters or a fragment.' );
            return $old;
        }
        if ( ! empty( $next['site_id'] ) && ! preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/iD', $next['site_id'] ) ) {
            add_settings_error( self::OPTION, 'nova_posting_site', 'Enter the publishing site UUID issued by NOVA.' );
            return $old;
        }
        // Blank password controls retain the saved secret; secrets are never echoed.
        foreach ( [ 'token', 'webhook_secret' ] as $key ) {
            if ( isset( $input[ $key ] ) && is_string( $input[ $key ] ) && '' !== trim( $input[ $key ] ) ) {
                $secret = trim( $input[ $key ] );
                if ( strlen( $secret ) > 4096 || preg_match( '/[\x00-\x20\x7f]/', $secret ) ) {
                    add_settings_error( self::OPTION, 'nova_posting_secret', 'Credentials must be a single token without whitespace.' );
                    return $old;
                }
                $next[ $key ] = $secret;
            }
        }
        $author_key = array_key_exists( 'author_user_id', $input ) ? 'author_user_id' : 'actor_user_id';
        if ( array_key_exists( $author_key, $input ) ) {
            $author = filter_var( $input[ $author_key ], FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 1 ] ] );
            if ( false === $author || ! Nova_Bridge_Suite_Posting_Actor::author_eligible( $author ) ) {
                add_settings_error( self::OPTION, 'nova_posting_actor', 'Choose an active author on this WordPress site.' );
                return $old;
            }
            $next['author_user_id'] = $author;
            // The default execution account is the administrator authorizing this save.
            $next['actor_user_id'] = get_current_user_id();
            $next['actor_user_selected'] = true;
        } elseif ( empty( $old['actor_user_id'] ) && ! empty( $input ) ) {
            $next['author_user_id'] = Nova_Bridge_Suite_Posting_Actor::default_id();
            $next['actor_user_id'] = get_current_user_id();
        }
        if ( ! self::select_execution_account( $old, $input, $next ) ) { return $old; }
        // The form always posts the textarea, including when the routing checkbox is unchecked.
        if ( array_key_exists( 'url_scope_excluded_paths', $input ) ) {
            $exclusions = Nova_Bridge_Suite_Posting_Url_Scope::exclusions( $input['url_scope_excluded_paths'] );
            if ( is_wp_error( $exclusions ) ) {
                add_settings_error( self::OPTION, 'nova_posting_url_scope', $exclusions->get_error_message() );
                return $old;
            }
            $next['url_scope_excluded_paths'] = $exclusions;
            $next['url_scope_enabled'] = ! empty( $input['url_scope_enabled'] );
        } elseif ( array_key_exists( 'url_scope_enabled', $input ) ) {
            $next['url_scope_enabled'] = ! empty( $input['url_scope_enabled'] );
        }
        $previous = self::effective_connection( $old );
        if ( ! empty( $previous['unknown_destination'] ) ) {
            add_settings_error( self::OPTION, 'nova_posting_unknown_destination', 'Restore the last working connection in site configuration before changing destinations.' );
            return $old;
        }
        $connection = self::effective_connection( $next );
        // The switch dialog compares canonical origins. Keep the existing spelling for archive lookups.
        if ( $previous['enabled'] && $previous['base_url'] !== $connection['base_url'] && Nova_WordPress_Environment::identity( $previous ) === Nova_WordPress_Environment::identity( $connection ) ) {
            $next['base_url'] = $connection['base_url'] = $previous['base_url'];
        }
        if ( ! empty( $previous['pending_destination'] ) || isset( $input['confirm_managed_switch'] ) ) {
            $dashboard = self::dashboard_return( $previous );
            if ( $dashboard ) {
                // Never reuse credentials retained from the installation before management.
                foreach ( self::CONFIG as $field => $constant ) {
                    if ( ! is_string( $input[$field] ?? null ) || '' === trim( $input[$field] ) ) {
                        add_settings_error( self::OPTION, 'nova_posting_destination', 'Enter both credentials and the complete dashboard destination.' );
                        return $old;
                    }
                }
                $allowed = [ Nova_WordPress_Environment::identity( $previous ), Nova_WordPress_Environment::identity( $previous['pending_destination'] ) ];
                if ( ! $connection['enabled'] || ! in_array( Nova_WordPress_Environment::identity( $connection ), $allowed, true ) ) {
                    add_settings_error( self::OPTION, 'nova_posting_destination', 'Confirm the last managed destination or the displayed dashboard destination before making other changes.' );
                    return $old;
                }
            }
            if ( empty( $previous['pending_destination'] ) || ( ! $dashboard && count( $managed ) !== count( self::CONFIG ) )
                || self::switch_confirmation( $previous ) !== ( $input['confirm_managed_switch'] ?? '' ) ) {
                add_settings_error( self::OPTION, 'nova_posting_managed_switch', 'Reload the form and confirm the displayed connection. Managed switches require all four configuration values.' );
                return $old;
            }
        }
        if ( $managed ) {
            $secret = $connection['webhook_secret'];
            if ( '' === $secret || strlen( $secret ) > 4096 || preg_match( '/[\x00-\x20\x7f]/', $secret )
                || null !== ( new Nova_Bridge_Suite_Posting_Client( $connection ) )->connection_error() ) {
                add_settings_error( self::OPTION, 'nova_posting_config', 'Check the managed settings and complete the connection before saving. Existing values have been kept.' );
                return $old;
            }
            $next['managed_destination'] = [ 'base_url' => $connection['base_url'], 'site_id' => $connection['site_id'] ];
        }
        $origin_changed = $previous['base_url'] !== $connection['base_url'];
        $site_changed = $previous['site_id'] !== $connection['site_id'];
        if ( ( $origin_changed || $site_changed ) && '' !== $previous['site_id'] ) {
            // Cancelling and archiving the previous connection's work is the default; the result is reported after saving.
            if ( ! $connection['enabled'] ) {
                add_settings_error( self::OPTION, 'nova_posting_switch_incomplete', 'Enter the complete new connection and choose a posting user before switching.' );
                return $old;
            }
        }
        if ( ( $origin_changed && '' !== $previous['base_url'] ) || ( $site_changed && '' !== $previous['site_id'] ) ) {
            if ( empty( $previous['pending_destination'] ) && ( isset( $managed['token'] ) || isset( $managed['webhook_secret'] ) ) ) {
                add_settings_error( self::OPTION, 'nova_posting_managed_switch', 'Change the destination and its managed credentials together in site configuration.' );
                return $old;
            }
            foreach ( [ 'token' => 'NOVA_POSTING_TOKEN', 'webhook_secret' => 'NOVA_POSTING_WEBHOOK_SECRET' ] as $key => $constant ) {
                if ( ! defined( $constant ) && ! empty( $old[ $key ] ) && ( ! is_string( $input[ $key ] ?? null ) || '' === trim( $input[ $key ] ) ) ) {
                    add_settings_error( self::OPTION, 'nova_posting_destination', 'Enter the credentials issued for the new service or site. Your existing connection has been kept.' );
                    return $old;
                }
            }
        }
        $next['enabled'] = $connection['enabled'];
        $next['paused'] = false;
        return $next;
    }

    public static function save_form(): void {
        if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Administrator access is required.', '', [ 'response' => 403 ] ); }
        $input = isset( $_POST[self::OPTION] ) && is_array( $_POST[self::OPTION] ) ? wp_unslash( $_POST[self::OPTION] ) : [];
        if ( array_key_exists( 'recover_managed_destination', $input ) ) { check_admin_referer( 'nova_posting_recover_destination', '_nova_recover_nonce' ); }
        else { check_admin_referer( 'nova_posting_save' ); }
        $result = Nova_Bridge_Suite_Posting_Connection::save( $input );
        if ( is_wp_error( $result ) ) { add_settings_error( self::OPTION, $result->get_error_code(), $result->get_error_message() ); }
        elseif ( ! get_settings_errors( self::OPTION ) ) { add_settings_error( self::OPTION, 'nova_posting_saved', 'NOVA connection saved.', 'success' ); }
        set_transient( 'settings_errors', get_settings_errors(), 30 );
        wp_safe_redirect( add_query_arg( 'settings-updated', 'true', wp_get_referer() ?: admin_url( 'options-general.php' ) ) );
        exit;
    }

    /** Asked only when the service URL or website identifier changes; credential updates submit directly. */
    private static function render_switch_dialog(): void {
        $field = static function ( string $key ) { return '<input type="hidden" name="' . esc_attr( self::OPTION . '[' . $key . ']' ) . '" value="0" data-nova-switch="' . esc_attr( $key ) . '">'; };
        echo $field( 'copy_environment_layouts' ) . $field( 'sync_copied_layouts' );
        echo '<dialog id="nova-switch-dialog" aria-labelledby="nova-switch-title" style="max-width:32rem;padding:1.5rem;border:1px solid #c3c4c7;border-radius:8px">';
        echo '<h2 id="nova-switch-title" style="margin-top:0">Switch NOVA connection?</h2>';
        echo '<p>Copy your current layouts and mappings to the new connection and synchronize them?</p>';
        echo '<p class="description">Pending deliveries from the current connection will be cancelled. Their history is kept in an archive.</p>';
        echo '<p style="display:flex;gap:.5rem;flex-wrap:wrap;margin-bottom:0"><button type="button" class="button button-primary" data-nova-choice="copy">Copy and synchronize</button><button type="button" class="button" data-nova-choice="empty">Switch without copying</button><button type="button" class="button-link" data-nova-choice="cancel">Cancel</button></p>';
        echo '</dialog>';
        $script = <<<'JS'
(function () {
    var form = document.getElementById( 'nova-connection-form' ), dialog = document.getElementById( 'nova-switch-dialog' );
    if ( ! form || ! dialog || typeof dialog.showModal !== 'function' ) { return; }
    var chosen = false;
    function origin( value ) { return String( value || '' ).trim().replace( /\/+$/, '' ).toLowerCase().replace( /:443$/, '' ); }
    function changed() {
        var url = form.querySelector( '#nova-posting-base_url' ), site = form.querySelector( '#nova-posting-site_id' );
        return !! url && !! site && ( origin( url.value ) !== origin( form.dataset.baseUrl ) || site.value.trim().toLowerCase() !== String( form.dataset.siteId ).toLowerCase() );
    }
    function set( copy ) { form.querySelectorAll( '[data-nova-switch]' ).forEach( function ( input ) { input.value = copy ? '1' : '0'; } ); }
    form.addEventListener( 'submit', function ( event ) {
        if ( chosen || ! changed() ) { return; }
        event.preventDefault(); dialog.showModal();
    } );
    dialog.addEventListener( 'click', function ( event ) {
        var choice = event.target.getAttribute && event.target.getAttribute( 'data-nova-choice' );
        if ( ! choice ) { return; }
        dialog.close();
        if ( 'cancel' === choice ) { return; }
        set( 'copy' === choice ); chosen = true;
        if ( form.requestSubmit ) { form.requestSubmit(); } else { form.submit(); }
    } );
}());
JS;
        wp_print_inline_script_tag( $script );
    }

    private static function render_sync_dialog( array $settings ): void {
        if ( ! Nova_Bridge_Suite_Connection_Layout_Sync::take_prompt( $settings ) ) { return; }
        echo '<input type="hidden" name="' . esc_attr( self::OPTION . '[sync_layouts_environment]' ) . '" value="' . esc_attr( Nova_WordPress_Environment::identity( $settings ) ) . '">';
        echo '<input type="hidden" name="' . esc_attr( self::OPTION . '[sync_saved_layouts]' ) . '" value="0" data-nova-sync-layouts>';
        echo '<dialog id="nova-sync-layouts-dialog" aria-labelledby="nova-sync-layouts-title" style="max-width:32rem;padding:1.5rem;border:1px solid #c3c4c7;border-radius:8px"><h2 id="nova-sync-layouts-title" style="margin-top:0">Synchronize saved mappings?</h2><p>Your NOVA connection is saved. Some local mappings are not synchronized with posting service. Synchronize them now?</p><p style="display:flex;gap:.5rem;flex-wrap:wrap;margin-bottom:0"><button type="button" class="button button-primary" data-nova-sync-choice="sync">Synchronize now</button><button type="button" class="button" data-nova-sync-choice="later">Later</button></p></dialog>';
        $script = <<<'JS'
(function () {
    var form = document.getElementById( 'nova-connection-form' ), dialog = document.getElementById( 'nova-sync-layouts-dialog' );
    if ( ! form || ! dialog || typeof dialog.showModal !== 'function' ) { return; }
    dialog.showModal();
    dialog.addEventListener( 'click', function ( event ) {
        var choice = event.target.getAttribute && event.target.getAttribute( 'data-nova-sync-choice' );
        if ( ! choice ) { return; }
        dialog.close();
        if ( 'sync' !== choice ) { return; }
        form.querySelector( '[data-nova-sync-layouts]' ).value = '1';
        if ( form.requestSubmit ) { form.requestSubmit(); } else { form.submit(); }
    } );
}());
JS;
        wp_print_inline_script_tag( $script );
    }

    private static function render_execution_account( array $saved, array $settings, array $users ): void {
        $managed = Nova_Bridge_Suite_Posting_Actor::configured_id();
        $id = Nova_Bridge_Suite_Posting_Actor::dedicated_id( $saved );
        $restricted = null !== $id;
        $unavailable = $restricted && ! $settings['actor_user_id'];
        $pin = null !== $managed ? $managed : (int) ( $saved['actor_user_id'] ?? 0 );
        $state = self::execution_state( $saved );
        echo '<input type="hidden" name="' . esc_attr( self::OPTION ) . '[execution_state]" value="' . esc_attr( $state ) . '">';
        echo '<details class="nova-execution-account"' . ( $unavailable ? ' open' : '' ) . '><summary>Advanced · Execution account</summary>';
        echo '<p id="nova-execution-help">NOVA uses this account’s WordPress permissions for automated deliveries. Finish pending deliveries before changing accounts.</p>';
        if ( null !== $managed ) {
            $user = $managed && is_user_member_of_blog( $managed, get_current_blog_id() ) ? get_userdata( $managed ) : false;
            $name = $user ? $user->display_name . ' (#' . $managed . ')' : ( $managed ? 'Unavailable account #' . $managed : 'Invalid account' );
            echo '<p><label for="nova-execution-user">Execution account</label><br><input type="text" class="regular-text" id="nova-execution-user" readonly value="' . esc_attr( $name ) . '">';
            echo '<br><span class="description">Managed by <code>NOVA_POSTING_ACTOR_USER_ID</code> in site configuration.</span></p>';
        } else {
            $choices = Nova_Bridge_Suite_Posting_Actor::execution_choices( $users, $restricted ? $pin : 0 );
            $choice = $unavailable ? -1 : ( $restricted ? $pin : 0 );
            echo '<p><label for="nova-execution-user">Execution account</label><br><select id="nova-execution-user" aria-describedby="nova-execution-help" name="' . esc_attr( self::OPTION ) . '[execution_user_id]">';
            echo '<option value="0" ' . selected( 0, $choice, false ) . '>Administrator who saves the connection (default)</option>';
            if ( $unavailable ) {
                echo '<option value="" selected>Previous account unavailable' . ( $pin ? ' (#' . $pin . ')' : '' ) . '</option>';
            }
            foreach ( $choices as $user_id => $name ) {
                echo '<option value="' . (int) $user_id . '" ' . selected( $user_id, $choice, false ) . '>' . esc_html( $name . ' (#' . $user_id . ')' ) . '</option>';
            }
            $hint = $choices ? 'Choose a non-administrative writer. NOVA requests the status. Publishing and updating live pages require publishing rights. For a writer limited to their own drafts, select the same posting author.' : 'No eligible account found. Add a non-administrative writer to this site.';
            echo '</select><br><span class="description">' . esc_html( $hint ) . '</span></p>';
            if ( $restricted ) {
                echo '<p><label><input type="checkbox" name="' . esc_attr( self::OPTION ) . '[restore_administrator]" value="1"> If I choose the default, I confirm that NOVA may use my administrator permissions.</label></p>';
            }
        }
        if ( ! $restricted && $pin ) {
            echo '<p>Current execution account #' . $pin . '.</p>';
        } elseif ( $unavailable && null === $managed ) {
            echo '<p>Delivery disabled. Restore the previous account or choose an execution account and save the connection.</p>';
        } elseif ( $unavailable && Nova_Bridge_Suite_Posting_Actor::dedicated_eligible( $managed ) ) {
            echo '<p>Delivery disabled. Save this connection to authorize execution account #' . $managed . '.</p>';
        } elseif ( $unavailable ) {
            echo '<p>Delivery disabled. Check NOVA_POSTING_ACTOR_USER_ID, site membership and writing permissions. The account must not have administrative privileges.</p>';
        } elseif ( $restricted ) {
            echo '<p>Dedicated execution account #' . $id . ' is eligible. Individual destinations still check permissions.</p>';
        }
        echo '</details>';
    }

    public static function render(): void {
        if ( ! current_user_can( 'manage_options' ) ) { return; }
        $saved = get_option( self::OPTION, [] );
        $saved = is_array( $saved ) ? $saved : [];
        $settings = self::effective_connection( $saved );
        echo '<details class="nova-mapping-advanced nova-connection-form" open><summary>Connection details</summary><p>Use the connection details issued for this website in NOVA site administration. This shared connection is separate from either layout approach.</p>';
        // After the save redirect WordPress already prints these notices on Settings pages.
        if ( empty( $_GET['settings-updated'] ) ) { settings_errors( self::OPTION ); }
        if ( ! empty( $settings['pending_destination'] ) ) {
            $target = $settings['pending_destination'];
            echo '<p>Delivery paused. The configured destination is <code>' . esc_html( $target['base_url'] ) . '</code> for site <code>' . esc_html( $target['site_id'] ) . '</code>.</p>';
            $recovery = self::recovery_confirmation( $settings );
            if ( null !== $recovery ) {
                echo '<form method="post" action="' . esc_attr( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="nova_posting_save">';
                wp_nonce_field( 'nova_posting_recover_destination', '_nova_recover_nonce' );
                echo '<p><strong>Keeping the existing destination?</strong> Check the service address and site ID against your last working deployment. NOVA will verify both against completed discovery before resuming the existing queue. No pending work will be cancelled.</p>';
                echo '<label><input required type="checkbox" name="' . esc_attr( self::OPTION ) . '[recover_managed_destination]" value="' . esc_attr( $recovery ) . '"> I verified that this is the same service and site as before the upgrade.</label>';
                echo '<p><button type="submit" class="button button-primary">Verify and resume existing connection</button></p>';
                echo '</form>';
            } elseif ( self::dashboard_return( $settings ) ) {
                echo '<p>Site configuration was removed. Enter both dashboard credentials. Use the last managed address and site ID to keep the current queue, or confirm the displayed dashboard destination to switch.</p>';
            } elseif ( count( array_filter( self::CONFIG, 'defined' ) ) !== count( self::CONFIG ) ) {
                echo '<p>Restore the last working configuration, or configure the full service URL, site ID, access token and signing secret together before retrying.</p>';
            }
        }
        echo '<form id="nova-connection-form" method="post" action="' . esc_attr( admin_url( 'admin-post.php' ) ) . '" data-base-url="' . esc_attr( (string) $settings['base_url'] ) . '" data-site-id="' . esc_attr( (string) $settings['site_id'] ) . '"><input type="hidden" name="action" value="nova_posting_save">';
        wp_nonce_field( 'nova_posting_save' );
        if ( ! empty( $settings['unknown_destination'] ) ) {
            echo '<p>The previous public destination is missing. To change destinations, restore the previous configuration and verify it first.</p>';
        } elseif ( ! empty( $settings['pending_destination'] ) ) {
            echo '<p><strong>Changing destinations?</strong> The saved service is <code>' . esc_html( $settings['base_url'] ) . '</code> for site <code>' . esc_html( $settings['site_id'] ) . '</code>. Reconcile its pending work before switching.</p>';
            $label = self::dashboard_return( $settings )
                ? 'Return to dashboard credentials. I understand that changing destinations archives previous deliveries and cancels pending work.'
                : 'Switch to the destination below and archive previous deliveries, cancelling pending work';
            echo '<p><label><input required type="checkbox" name="' . esc_attr( self::OPTION ) . '[confirm_managed_switch]" value="' . esc_attr( self::switch_confirmation( $settings ) ) . '"> ' . esc_html( $label ) . '</label></p>';
        }
        foreach ( [ 'base_url' => 'NOVA service URL', 'site_id' => 'Website identifier (UUID)', 'token' => 'Website access token', 'webhook_secret' => 'Notification signing secret' ] as $key => $label ) {
            $secret = in_array( $key, [ 'token', 'webhook_secret' ], true );
            $constant = self::CONFIG[$key];
            $attribute = defined( $constant ) ? 'readonly' : 'name="' . esc_attr( self::OPTION . '[' . $key . ']' ) . '"';
            echo '<p><label for="nova-posting-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label><br><input class="regular-text" id="nova-posting-' . esc_attr( $key ) . '" ' . $attribute . ' type="' . ( $secret ? 'password' : 'text' ) . '" value="' . ( $secret ? '' : esc_attr( (string) ( $settings['pending_destination'][$key] ?? $settings[$key] ) ) ) . '" autocomplete="' . ( $secret ? 'new-password' : 'off' ) . '">';
            if ( defined( $constant ) ) {
                echo '<br><span class="description">Managed by <code>' . esc_html( $constant ) . '</code>. ' . ( $secret ? 'Saving a valid connection removes the local secret.' : 'The approved destination is recorded with delivery history.' ) . '</span>';
            } elseif ( $secret ) { echo '<br><span class="description">' . ( ! empty( $settings[ $key ] ) ? 'A credential is configured. Leave blank to keep it.' : 'No credential configured.' ) . '</span>'; }
            echo '</p>';
        }
        $restricted = null !== Nova_Bridge_Suite_Posting_Actor::dedicated_id( $saved );
        $keep_author = $settings['actor_user_selected'] || ( $restricted && $settings['author_user_id'] );
        // Keep the existing publisher-based suggestion while listing writers for draft work.
        $actor = $keep_author ? $settings['author_user_id'] : Nova_Bridge_Suite_Posting_Actor::default_id();
        $users = Nova_Bridge_Suite_Posting_Actor::choices( $keep_author ? $actor : 0, true );
        echo '<p><label for="nova-posting-actor">Posting author</label><br><select id="nova-posting-actor" name="' . esc_attr( self::OPTION ) . '[author_user_id]"' . ( $users ? ' required' : ' disabled' ) . '>';
        if ( ! isset( $users[ $actor ] ) ) {
            echo '<option value="" selected>' . ( $users ? 'Choose a posting author' : 'No available author' ) . '</option>';
        }
        foreach ( $users as $id => $name ) {
            echo '<option value="' . esc_attr( $id ) . '" ' . selected( $id, $actor, false ) . '>' . esc_html( $name ) . '</option>';
        }
        $help = 'Choose the byline for newly created content. Manage delivery permissions under Advanced.';
        echo '</select><br><span class="description">' . ( $users ? $help : 'Give a user on this site an Author role, then select that account here.' ) . '</span></p>';
        self::render_execution_account( $saved, $settings, $users );
        if ( '' !== $settings['site_id'] ) { self::render_switch_dialog(); }
        self::render_sync_dialog( $settings );
        submit_button( 'Save NOVA connection' );
        echo '<details><summary>Multi-site WordPress</summary><p><label><input type="checkbox" name="' . esc_attr( self::OPTION ) . '[url_scope_enabled]" value="1" ' . checked( $settings['url_scope_enabled'], true, false ) . '> Only process deliveries belonging to this WordPress installation</label><br><span class="description">Use this when several installations share a NOVA website identifier. This installation handles deliveries under <code>' . esc_html( get_option( 'home', home_url( '/' ) ) ) . '</code>.</span></p>';
        $imported = is_callable( [ 'Nova_Bridge_Suite_Shared_Layouts', 'has_imports' ] ) && Nova_Bridge_Suite_Shared_Layouts::has_imports( $settings, $settings['site_id'] );
        echo '<input type="hidden" name="' . esc_attr( self::OPTION ) . '[receive_shared_layouts]" value="0">';
        echo '<p><label><input type="checkbox" name="' . esc_attr( self::OPTION ) . '[receive_shared_layouts]" value="1" ' . checked( $imported || $settings['receive_shared_layouts'], true, false ) . ( $imported ? ' disabled' : '' ) . '> Only receive shared layouts on this installation</label><br><span class="description">';
        echo $imported ? 'This connection uses imported layouts. Make mapping changes on the installation that exports them.' : 'Select this before connecting a new receiving installation to prevent automatic template uploads. Importing a layout also enables this protection.';
        echo '</span></p>';
        echo '<p><label for="nova-posting-excluded-paths">Excluded paths, one per line</label><br><textarea class="large-text" rows="4" id="nova-posting-excluded-paths" name="' . esc_attr( self::OPTION ) . '[url_scope_excluded_paths]">' . esc_textarea( implode( "\n", (array) $settings['url_scope_excluded_paths'] ) ) . '</textarea><br><span class="description">Enter paths served by other installations, such as /eindhoven. Each path includes its subpaths.</span></p></details>';
        echo '</form></details><details class="nova-mapping-advanced"><summary>Delivery status and technical details</summary>';
        foreach ( [ 'ready' => 'Ready notification URL', 'continue' => 'Continuation URL' ] as $route => $label ) {
            $url = rest_url( 'nova-bridge/v1/posting/' . $route );
            echo '<p>' . esc_html( $label ) . ': <code>' . esc_html( $url ) . '</code> (POST)</p>';
            if ( 'https' !== ( wp_parse_url( $url )['scheme'] ?? '' ) || str_contains( $url, '?' ) ) {
                echo '<p>Check HTTPS and WordPress permalinks before configuring path-based access. Never expose a shared entry point.</p>';
            }
        }
        echo '<div id="nova-posting-status"></div></details>';
    }
}

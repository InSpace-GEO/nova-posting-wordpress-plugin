# Configure a managed installation

The same plugin supports dashboard settings and deployment configuration. Use different credentials for each site and environment. Deploy the site profile before connecting or accepting a webhook. Configure secrets through the host's secret store. Keep them out of source control, deployment output and support tickets.

## Setup

1. On upgrades, stop new deliveries and reconcile in-flight work first. Keep a restorable backup and a verified package of the previous version. If you already manage the destination externally, save the existing connection once at its current destination after upgrading. This establishes a baseline before changing environments.
2. In your WordPress configuration, supply `NOVA_POSTING_SERVICE_URL` (HTTPS origin), `NOVA_POSTING_SITE_ID` (UUID), `NOVA_POSTING_TOKEN` and `NOVA_POSTING_WEBHOOK_SECRET` as strings before the plugin loads. Use the same values across all PHP workers and scheduled processes for this site. Never share credentials between environments. On multisite use a must-use plugin to resolve the current blog before ordinary plugins load. Define `NOVA_POSTING_CONFIG_BLOG_ID` as the integer result of `get_current_blog_id()` alongside its credentials. Delivery is disabled while another blog is selected in that request. Run scheduled work in the correct site context. Use the per-blog map for the execution account.
3. Set up a [dedicated execution account](dedicated-execution-account.md) and [approved image sources](media-source-policy.md). Review [update management](release-integrity.md). Each control is independent.
4. Save the connection as a WordPress administrator. Managed fields are read-only and the form ignores submitted overrides. The save keeps the approved origin and site ID for delivery reconciliation and removes local copies of externally managed secrets from the connection option. Existing backups may retain earlier credentials. Rotate them after migration. An installation using dashboard credentials continues to store them in WordPress.
5. A changed managed destination suspends deliveries when it differs from the saved identity. Supply all four values for the new environment, reconcile the original queue, then explicitly confirm the switch. Saving archives the previous history and cancels pending work. A secret rotation at the same destination does not require that switch. Never change just the destination while retaining a different site's secrets.

## Existing configuration overrides

On the first upgrade, keep the current service, site, credentials, execution account and byline unchanged. Let an authorized dashboard, cron or WP-CLI request run with that configuration before rotating credentials. If the previous runner marker matches the effective connection, NOVA can remember its public service address and site ID without replacing saved secrets, archiving work or switching accounts. An ordinary dashboard-only connection needs no migration.

Host capitalization, the default HTTPS port and a trailing slash identify the same service. If the saved and configured destinations disagree, NOVA checks the previous runner marker. A secret rotation before the upgrade or a missing marker can prevent this check. On a network, run maintenance on each site with that site's configuration before deactivating the network plugin.

### Recover an unchanged destination

1. Open **Settings → NOVA Settings → Connection details**. Compare the configured service address and website UUID with the last working deployment. Keep deliveries paused if either differs. Never confirm a switch just to restart a queue.
2. Restore the previous working configuration when available. If credentials have rotated, configure all four values for the same destination externally, using the current credentials issued for that site. Reload the page. A partial override cannot reuse a dashboard credential during recovery.
3. If delivery remains paused and the address and UUID are unchanged, confirm the checkbox under **Keeping the existing destination?** and choose **Verify and resume existing connection**. This option is available only for legacy connections without a recorded managed destination. NOVA checks that the latest run belongs to the configured site and that a completed discovery recorded that same site and service. It rejects conflicting evidence, including a runner marker confirming a different saved connection.
4. On success, NOVA records the public address and UUID and resumes the same queue. This preserves existing settings, layouts, publishing accounts and delivery history. Review delivery status and any outstanding jobs. A separate normal save removes old local copies of managed credentials.
5. If verification fails, the queue remains paused. Restore the matching configuration and WordPress backup together, or ask your administrator to reconcile the original destination and journal. Keep secrets out of support requests. A site UUID alone cannot establish the previous service.

### Switch to a new destination

First verify the original deployment and reconcile its queue. Then configure all four values for the new environment, reload the form and compare the saved and proposed destinations. The switch confirmation applies only to the displayed pair. A confirmed switch archives the previous history and cancels pending work. If the journal already identifies the proposed destination, use the verification procedure above before attempting a switch.

### Existing modules

Upgrades also preserve existing Blog and Service archive ownership and WooCommerce category REST behavior. The optional deployment setting `define( 'NOVA_WORDPRESS_LEGACY_PRODUCT_CAT_REST', false );` removes NOVA's legacy request for category REST access on sites with Rich Text disabled. Check dependent integrations and category field mappings before opting out. This is also useful on network subsites without a per-site activation record.

## Sites behind an access gateway

Open **Settings → NOVA Settings → Delivery status and technical details**. Compare the registered webhook with the ready URL. Use the two resolved URLs on that installation. Check the scheme, path, REST prefix and subdirectory. A shared front controller with a query-string route requires a different gateway rule or permalink configuration.

For normal delivery, allow the signed POST to `nova-bridge/v1/posting/ready` and the site's own token-authenticated POST to `nova-bridge/v1/posting/continue`. At the gateway restrict any login exception to the exact HTTPS host, method and two paths. Preserve the NOVA headers, reject redirects and leave the rest of the site protected. Never put passwords in URLs. Administration and layout editing still require authenticated WordPress access. Check optional image and translation requests separately.

Use a trusted certificate on the loopback route. Verify that a system scheduler can run due WordPress events even when the site is behind a login. Test a multi-batch delivery with both callbacks, an invalid request and scheduled recovery. Inspect the result in WordPress and in the native editor. Sanitize access logs and omit tokens, request bodies and signatures.

## Deactivation and removal

Deactivation clears the scheduled drain, continuation and catch-up marker for the deactivated installation. When a managed routing module was active, WordPress rebuilds its rewrite cache on the next request. If another active installation still owns the same site, the plugin leaves that owner's state intact.

WordPress removal clears temporary delivery markers on the current site. The plugin preserves content, layouts, connection settings and delivery evidence that another installation may need. With no Bridge Suite installed, setting `NOVA_WORDPRESS_DELETE_SECRETS_ON_UNINSTALL` to boolean `true` requests removal of the local token and webhook secret during WordPress uninstall. Deactivation alone preserves both. A deployment that removes files directly may skip WordPress uninstall. Revoke retired credentials separately and remove them from deployment configuration. Review each site independently on a network.

## Rollback

Pause new work and verify the journal before rollback. Keep the approved origin and site ID unchanged. Restore the verified package and compatible configuration together. Older versions can lack execution-account enforcement, image restrictions or update checks. Keep delivery paused until those boundaries have been verified again. Keep the journal intact, including blocked operations and [recovery history](delivery-journal.md).

## Returning to dashboard credentials

After removing all four connection constants, reload the connection form. If the stored dashboard destination differs, delivery stays paused. Enter the complete URL, site ID and both credentials again. Confirm the last managed destination to retain its queue, or confirm the displayed dashboard destination to switch. A switch archives the previous history and cancels pending work. A partially managed connection cannot authorize this transition.

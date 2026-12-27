# Dedicated execution account

An administrator configures NOVA. The **Posting author** determines the byline on new items. An optional dedicated account supplies WordPress permissions for automated delivery. Existing connections keep their current behavior unless you opt in.

## Set up on a test site

1. Pause incoming deliveries in NOVA. Finish or reconcile outstanding work before changing accounts. Record the current execution user and byline.
2. Choose a local WordPress member without administrative grants. Verify its effective capabilities. Start with an Editor when the site only requires ordinary posts and pages. This role can edit other people's content too. The plugin does not create roles, grant capabilities or limit this account to content created by NOVA.
3. Configure the local WordPress user ID in the deployment configuration. Replace the sample IDs with values for this environment. On a single site use `define( 'NOVA_POSTING_ACTOR_USER_ID', 42 );`. On WordPress multisite use a map from blog ID to local member ID, such as `define( 'NOVA_POSTING_ACTOR_USER_ID', [ 3 => 42, 7 => 56 ] );`. A scalar on multisite disables delivery. Unlisted sites that never opted in retain their previous behavior.
4. As an administrator open **Settings → NOVA Settings**, confirm the byline and save the connection. Verify the execution account ID shown in **Connection details**. Defining or changing the ID suspends delivery until an administrator saves the connection. An ordinary later save retains the configured ID.
5. Test each destination with the real site configuration before resuming normal delivery. Check new drafts, publication, an update to another author's published item, media, assigned terms, custom fields and the native editor. Confirm the WordPress user during the write separately from the visible byline. Repeat a delivery and confirm a single item with the same ID. Deny a required permission and check that no privileged account takes over. Check for skipped media and retained drafts after failures.

## Publication policy

A dedicated execution account respects the local draft ceiling on native post mappings. A delivery requesting publication cannot promote a draft in that configuration. For a site-wide review workflow, define `NOVA_POSTING_DRAFT_ONLY` as the boolean `true` before the plugin loads. Use a dedicated member and start with this setting on a test site. Keep it enabled in production when every change requires editorial approval.

With the site-wide restriction enabled, the worker can create a native draft and update an existing draft. It holds deliveries targeting live or scheduled items, taxonomy terms and shared translation destinations without an independent draft state. This prevents a live edit, including when a previously prepared plan is resumed. No live post is taken offline. A successful delivery can mean that a draft was saved. Review the actual post status and any held deliveries. The setting does not restrict edits made separately in the WordPress editor.

Pause delivery and reconcile unfinished work before changing policy. To allow live changes, deliberately set the constant to boolean `false`, verify the approved mappings and test the effective member's permissions. A dedicated account continues to respect a draft mapping. Existing connections without either control keep their original publication behavior.

## Limits and recovery

The worker requires create, edit and publish capabilities for at least one supported editorial post type, including for a draft delivery. Individual post types, existing items, builders, fields and translation providers apply further checks. A successful eligibility check cannot guarantee a complete publication. The static WooCommerce category writer requires `manage_options`, and TranslatePress may require it too. Exclude incompatible operations from dedicated delivery.

An invalid ID, removal from the site, loss of eligibility or an administrative grant (settings, plugin installation, activation, updates, plugin or theme editing, user management or network management) disables the dedicated account. Retained work under a different account blocks with `dedicated_actor_mismatch`. The plugin preserves that operation and its original identity. Review the existing item and delivery journal before retrying. Do not send a replacement solely to clear a mismatch.

After a dedicated account has been saved, removing its configuration disables delivery. Restore the original ID to resume that configuration. To deliberately return to the default, pause and reconcile work, remove the configuration for the site, confirm administrator execution in **Connection details**, then save. Verify the resulting behavior before resuming. Older plugin versions lack these checks. Review the saved account and pending work before any rollback.

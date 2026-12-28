# Dedicated execution account

An administrator configures NOVA. The **Posting author** determines the byline on new items. An optional dedicated account supplies WordPress permissions for automated delivery. Existing connections keep their current behavior unless you opt in.

## Set up on a test site

1. Pause incoming deliveries in NOVA. Finish or reconcile outstanding work before changing accounts. Record the current execution user and byline.
2. Choose a local WordPress member without administrative grants. Verify its effective capabilities. Start with an Editor when the site only requires ordinary posts and pages. This role can edit other people's content too. The plugin does not create roles, grant capabilities or limit this account to content created by NOVA.
3. As an administrator open **Settings → NOVA Settings → NOVA connection → Connection details**. Confirm the byline under **Posting author**. Expand **Advanced · Execution account** and choose the member who should perform automated writes. The default continues to use the administrator who saves the connection.
4. Click **Save NOVA connection**. Reopen the advanced section to check the execution account ID. A later administrator save keeps the chosen member. If another administrator changes the selection while your form is open, reload it before saving.
5. Test each destination with the real site configuration before resuming normal delivery. Check new drafts, publication, an update to another author's published item, media, assigned terms, custom fields and the native editor. Confirm the WordPress user during the write separately from the visible byline. Repeat a delivery and confirm a single item with the same ID. Deny a required permission and check that no privileged account takes over. Check for skipped media and retained drafts after failures.

## Enforcing an account in site configuration

Set `NOVA_POSTING_ACTOR_USER_ID` before plugins load to make the execution account read-only in WordPress. For example, on a single site use `define( 'NOVA_POSTING_ACTOR_USER_ID', 42 );`. On multisite supply a map of blog IDs to local member IDs, such as `define( 'NOVA_POSTING_ACTOR_USER_ID', [ 3 => 42, 7 => 56 ] );`. Use the actual IDs for each environment. A scalar on multisite disables delivery. Unlisted blogs can use their own dashboard selection.

Configuration takes precedence over the dashboard. A different configured ID pauses delivery until an administrator confirms it with **Save NOVA connection**. An invalid configured ID keeps delivery disabled. The plugin checks membership and permissions again during delivery.

## Publication policy

NOVA sends `publication_status` with the delivery. The same rules apply to the default administrator, a member selected in WordPress and a member set in site configuration. The mapping supplies a default only for an older delivery that omits its status.

| NOVA requests | New item | Existing draft | Published page |
|---|---|---|---|
| `draft` | Create a draft | Update the draft | Update the live page in place if authorized |
| `publish` | Publish if authorized | Publish if authorized | Update the live page if authorized |

Changes to an already published page are immediately public, even for a draft delivery. No separate copy is created. A draft planned before an editor publishes the page cannot use this exception. Draft requests fail for scheduled, pending or private posts, categories and shared translations without an independent draft state. Reserved application demo URLs for native posts continue to create drafts. HALO protection for existing drafts can refuse publication.

To prohibit live changes across a site, define `NOVA_POSTING_DRAFT_ONLY` as boolean `true` before the plugin loads. Explicit publish requests then fail before writing. Older requests without a status can create or update drafts only. This restriction applies to NOVA deliveries. It does not change the member's WordPress role.

Before upgrading, finish or reconcile work already in progress. Review optional Elementor content rules for unmapped deliveries. A first delivery with an explicit publish request can now go live after verification. Without a status those rules continue to create drafts and preserve the status on later updates. Check old plans held for a status mismatch before resending. Test draft creation, draft updates, publication and refusal of a draft on a live target in each environment.

## Limits and recovery

The worker requires create, edit and publish capabilities for at least one supported editorial post type, including for a draft delivery. Individual post types, existing items, builders, fields and translation providers apply further checks. A successful eligibility check cannot guarantee a complete publication. The static WooCommerce category writer requires `manage_options`, and TranslatePress may require it too. Exclude incompatible operations from dedicated delivery.

An invalid ID, removal from the site, loss of eligibility or an administrative grant (settings, plugin installation, activation, updates, plugin or theme editing, user management or network management) disables the dedicated account. Retained work under a different account blocks with `dedicated_actor_mismatch`. The plugin preserves that operation and its original identity. Review the existing item and delivery journal before retrying. Do not send a replacement solely to clear a mismatch.

Removing a confirmed configuration pin pauses delivery. Restore the original configuration or explicitly choose and save a dashboard account. To return to the default, pause and reconcile work, remove the configuration for the site if present, choose **Administrator who saves the connection (default)**, check the confirmation box and save. Verify the resulting behavior before resuming. Older plugin versions lack these checks. Review the saved account and pending work before any rollback.

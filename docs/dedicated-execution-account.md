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

Changes to an already published page are immediately public, even for a draft delivery. No separate copy is created. A draft planned before an editor publishes the page cannot use this exception. WooCommerce product categories have no draft state. Authorized deliveries create or update a public category even when marked as drafts, including test deliveries. Draft requests still fail for scheduled, pending or private posts, product tags and shared post translations without an independent draft state. Reserved application demo URLs for native posts continue to create drafts. HALO protection for existing drafts can refuse publication.

Before upgrading, finish or reconcile work already in progress. Review optional Elementor content rules for unmapped deliveries. New and upgraded profiles create drafts on first delivery by default. To allow immediate publication, select “Allow NOVA to publish a new unmapped article on its first delivery” in the local content rules and save the delivery preference. This requires an explicit publish request and permission to publish that post type. Without a status those rules continue to create drafts and preserve the status on later updates. Check old plans held for a status mismatch before resending. Test draft creation, draft updates, publication and updates to live pages in each environment.

## Accounts without publishing rights

Select a dedicated member who can create and edit the relevant content type. Use the same member as Posting author unless the account can edit other authors' content. A Contributor can be suitable for basic text posts. Pages, uploads and custom fields can require additional permissions.

WordPress checks the resolved action for each delivery. A writer without publishing rights can create or edit an authorized draft. Publishing, updating a live URL (even when NOVA sends `draft`) and writing to shared public destinations require publishing rights. A denied delivery fails without an administrator taking over or a publish request being converted to a draft. If permissions change during an interrupted write, check the retained operation before retrying.

If you tested an earlier preview with a site-wide draft restriction, that switch no longer applies. Before upgrading the preview, choose a member without publishing capabilities if live updates must remain blocked. Review the member's permissions for every relevant post type.

## WooCommerce product categories

On a publishing site, give the execution account the capabilities registered for managing and editing `product_cat` terms, typically `manage_product_terms` and `edit_product_terms`. The plugin grants nothing automatically. The member must also pass the ordinary publishing account checks. Check permission for the specific term and mapped fields. WordPress setup, mapping approval and the manual term API still require `manage_options`. The exception is limited to automated product category delivery. Product tags and other taxonomies retain their previous requirements.

Protected metadata such as mapped SEOPress fields may require separate field-level authorization. Verify the approved fields with the selected member on a test site. Avoid granting blanket metadata or settings permissions.

## Limits and recovery

The default connection retains its publishing account requirement. Dedicated writers must have create and edit capabilities for at least one supported editorial post type. Individual post types, existing items, builders, fields and translation providers apply further checks. TranslatePress may require `manage_options`. Test each integration with the selected account.

An invalid ID, removal from the site, loss of eligibility or an administrative grant (settings, plugin installation, activation, updates, plugin or theme editing, user management or network management) disables the dedicated account. Retained work under a different account blocks with `dedicated_actor_mismatch`. The plugin preserves that operation and its original identity. Review the existing item and delivery journal before retrying. Do not send a replacement solely to clear a mismatch.

Removing a confirmed configuration pin pauses delivery. Restore the original configuration or explicitly choose and save a dashboard account. To return to the default, pause and reconcile work, remove the configuration for the site if present, choose **Administrator who saves the connection (default)**, check the confirmation box and save. Verify the resulting behavior before resuming. Older plugin versions lack these checks. Review the saved account and pending work before any rollback.

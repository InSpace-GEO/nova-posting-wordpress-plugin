# Delivery queue capacity

The plugin can accept more than 10,000 deliveries over the life of an installation. Each ready, running or blocked delivery uses one slot. Completion releases that slot. The same rules apply to the dedicated job table and the WordPress options fallback.

At 10,000 unfinished deliveries, the plugin defers new work and requests to reopen completed attempts. Discovery reports `nova_posting_queue_full`, retains the last saved cursor and retries the page after a delay. Existing jobs can still run, recover or resume. An acknowledged publication remains complete on replay. A conflicting identity still requires reconciliation.

If the queue stays full, check the worker and review blocked deliveries. Resolve the cause before resuming them. Deleting journal rows can cause duplicate publication or loss of recovery evidence.

## Storage planning

The plugin retains original delivery identities, snapshots and acknowledgements for replay, recovery and diagnostics. Switching connections still archives the previous history. There is no automatic expiration or fixed total storage budget. Include journal growth in database and backup capacity planning.

The dedicated table has an index on job state. On installations using the options fallback, delivery lookups use the unique option name. Below 10,000 retained jobs, the option names alone establish available capacity. At and above that threshold, admitting new or reopened work also requires checking the state in each job option. For high-volume installations, prefer the dedicated table at setup. Do not change the storage setting manually on an existing installation.

## Retained plans across upgrades

The worker can refresh a saved, unstarted plan after the plugin version increases. This applies to fixed mappings, stored layouts and local rules. The original plan must still verify, the authenticated delivery, attempt, operation, byline and execution user must match, and there must be no evidence that a native operation began. The worker rebuilds the plan from the retained settings under the target lock. Every field except the plugin version and plan digest must match. The worker saves that replacement before applying it.

A change to the page, its layout, the builder or WordPress can still stop the delivery. Keep its original operation and review the local journal and target. Work already applying or committed uses the original recovery path. Do not delete the receipt or create another delivery to work around an uncertain save. A rollback to a lower version does not refresh plans.

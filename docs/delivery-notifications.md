# Delivery notifications and recovery

## What a 202 means

The ready endpoint verifies the timestamp, exact signed body, event shape and site before trying a database lock. It checks them again after refreshing the connection under the switch lock. Invalid notifications cannot start a batch or invalidate the shared options cache. A connection change can result in a retryable 409.

An accepted notification wakes the authenticated discovery feed. A 202 acknowledges the wake only. Publication has its own journal and receipts. The plugin also schedules a recovery event in case PHP exits before shutdown. When a batch already owns the worker lock, the wake is recorded alongside it and the scheduled event covers the handoff.

An exact retry with a saved marker normally returns the same 202 without another wake. The comparison uses a hash of the verified signature, timestamp and connection scope. Two different bodies signed in the same second are distinct. A new timestamp and signature for the same content and version can also wake discovery. This preserves delayed deliveries, retries and later versions.

The timestamp must be within five minutes of the site clock. An accepted marker remains eligible until the signed timestamp plus five minutes, including when the sender clock is ahead. Each WordPress installation uses its own non-autoloaded options. There are at most 16 buckets of 128 hashes and expiry times. Expired entries are ignored and pruned on the next write to their bucket. There is no cleanup on ordinary page loads.

Replay suppression limits redundant work. If a bucket fills, the oldest marker can be evicted early. A failed marker write can also allow an extra discovery request. The delivery journal still governs whether a write can run. Failed durable wake or recovery scheduling attempts leave no new marker, so the sender can retry.

## When a scheduled batch stalls

An earlier recovery event takes priority over an unrelated delayed job. If the scheduler refuses a new event while the worker is idle, the durable wake can still run at shutdown and return 202. When the worker is busy and no handoff can be scheduled, the sender receives a retryable error.

If a recovery event is more than one minute overdue, the plugin can use two existing types of request to check for due work.

* An exact, still-valid signed retry can retire the overdue event without incrementing the discovery wake counter. It can also repair a missing event for an unconsumed wake or unfinished run. A retry within a minute of the previous batch starting first tries to restore the missing event.
* An existing WordPress Dashboard Heartbeat from a user with `manage_options` checks the schedule at shutdown. A healthy or idle schedule needs no worker lock or journal lookup. Public pages, editor autosaves, other AJAX calls and logged-out Heartbeats cannot trigger this recovery. The plugin starts no additional browser timer.

A regular administrator visit or WP-CLI process can also recover an event more than three minutes overdue. Maintenance requests can recheck missing follow-ups. Recovery uses the normal connection lock and checks the journal before queuing one due batch at shutdown. Future retries and leases keep their deadlines. Suspended discovery still needs explicit recovery.

### Upgrading to 1.17.0

Ordinary frontend requests no longer run NOVA delivery checks or synchronize Blog and Service templates directly. Keep WP-Cron running for unattended delivery. On low-traffic sites or when `DISABLE_WP_CRON` is enabled, have the host run `wp cron event run --due-now` regularly from the WordPress directory for the correct site. Incoming notifications and administrator activity may start processing, but unfinished batches can stall if HTTPS continuations fail and no scheduler runs.

On staging, send more than three items and confirm the last item completes without opening wp-admin. Repeat with HTTPS loopbacks unavailable and verify that scheduled events finish the batch.

## Checking follow-up requests

After a batch makes progress, the plugin can start the next batch through a nonblocking HTTPS request to the site's REST API. It verifies TLS certificates, follows no redirects and never sends the token over plain HTTP. The token expires after two minutes. Only its hash is stored. Token replacement and consumption are serialized and the lock is released before HTTP. A single WP-Cron event normally covers a missing request after three minutes.

The **Publishing and recovery** panel shows the most recent continuation issue and its observation time, even if the jobs list is empty. This is historical information. An administrator can also inspect `last_continuation_failure` on `GET /wp-json/nova-bridge/v1/posting/jobs`. The field contains a code and a Unix timestamp, or is null. It excludes tokens, URLs, response bodies and exception messages.

| Code | What to check |
| --- | --- |
| `https_required` | Check the site's HTTPS REST URL. On HTTP-only sites, verify that scheduled recovery runs. |
| `token_storage` | Check database availability and lock contention. |
| `transport_error` | Check Site Health loopback requests, DNS and TLS certificates. |
| `http_error` | Check REST redirects, access restrictions and firewall responses. |
| `callback_timeout` | A recovery check found an expired unused token. Check loopbacks and scheduler timing. |

Nonblocking HTTP normally provides no final status. A timeout does not identify a particular cause. If progress stalls, verify that WP-Cron or the host's external scheduler runs due events and review the job state before using any recovery control.

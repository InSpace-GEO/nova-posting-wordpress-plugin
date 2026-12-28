# Updating NOVA

## Sites using WordPress updates

Keep the plugin active at `nova-wordpress-plugin/nova-wordpress-plugin.php`. WordPress continues to control when an update is installed. No new site configuration is required for ordinary updates.

The updater retrieves `wordpress-update.json` over HTTPS from [the canonical repository](https://github.com/InSpace-GEO/nova-posting-wordpress-plugin/releases/latest/download/wordpress-update.json). It constructs the ZIP URL from the version and fixed asset name. It accepts a newer release only with a SHA-256 digest. Before WordPress unpacks a single or bulk update, the updater rechecks the cached release, installed version and downloaded bytes. On failure, refresh the WordPress update list and check the published assets and any configured public key.

A matching digest protects against a corrupted or mismatched ZIP. An attacker who can replace both release assets can also replace the digest. For independent publisher verification, use a pinned key or manage releases in a separate deployment pipeline.

### Updating during a delivery

When this version is already running, it can defer a WordPress automatic update if the current site has a queued batch, a leased worker, an imminent planned or applying write, or a pending local commit. The check includes retries due in the next five minutes. It also defers if it cannot read the active journal. It does not change the stored auto-update preference. WordPress decides when to check again. Investigate repeated deferrals. Blocked history alone does not prevent updates.

This is a point-in-time check on the current site. It cannot cover another site's queue on a network, an older updater installing this version for the first time, or a job starting after the check. For a managed or manual rollout, pause new deliveries and check each site's queue before replacing files. Review any unresolved native operation before proceeding. See [retained plans](delivery-journal.md).

### Optional publisher verification

Once releases are signed, obtain the approved base64 Ed25519 public key through an independent channel and configure it in `wp-config.php` before plugins load.

```php
define( 'NOVA_WORDPRESS_UPDATE_PUBLIC_KEY', '<approved base64 public key>' );
```

With a pin configured, the updater requires a valid signature over the plugin identity, version, minimum WordPress and PHP versions and ZIP digest. Missing signatures, a wrong pin or an unavailable verifier block updates, including cached downloads. Monitor the expected version independently. Coordinate key rotation through deployment configuration before switching signing keys.

The checks run when the plugin is loaded. They cannot protect earlier releases, inactive plugins, contexts that skip the plugin, manual replacement of files or an already compromised WordPress process. Verify the initial upgrade independently where required.

## Sites using Composer or an external deployment pipeline

Configure `define( 'NOVA_WORDPRESS_DISABLE_UPDATES', true );` in `wp-config.php` before plugins load. This disables NOVA's GitHub checks and blocks installation of an existing cached offer through the plugin's WordPress update hooks. Other plugins are unaffected. A stale notice can persist until WordPress refreshes its update list.

Use the [canonical Git repository](https://github.com/InSpace-GEO/nova-posting-wordpress-plugin) as a Composer VCS repository. Require `inspace-geo/nova-wordpress-plugin` at a reviewed release tag that includes `composer.json`. Configure your site's `composer/installers` path to retain the installed plugin directory. Review and commit the resolved reference in the site's lockfile, then deploy that lockfile through the normal build pipeline. Verify the source and build artifacts in that pipeline. The WordPress ZIP checks apply only to downloads through the plugin's updater.

## Publishing

1. Build the ZIP and manifest together with `python tools/package.py OUTPUT_DIRECTORY`. The package step regenerates an unsigned manifest, so repeat signing after any rebuild.
2. For signed releases, run `php tools/sign-release.php OUTPUT_DIRECTORY` with PHP's sodium extension. Supply a base64-encoded libsodium Ed25519 secret key from a protected secret store through standard input. Keep the key outside the repository and release assets. The tool checks the ZIP digest and verifies its signature before updating the manifest. Compare the printed public key with the independently approved pin.
3. Publish the exact pair. Preserve the old slug and asset names. Keep the former GitHub repository name reserved for existing installations that [depend on a redirect](https://docs.github.com/en/repositories/creating-and-managing-repositories/renaming-a-repository). Verify both assets anonymously through both repository names.
4. On staging, exercise an upgrade from the previous release, then a second upgrade with the new updater active. Check manual and automatic updates, bulk updates, a tampered ZIP, a wrong pin and a managed installation. Keep a verified previous package available for an explicit rollback.

Legacy readers ignore the extra fields. A legacy three-field manifest remains valid for reporting an unchanged or older release. Future releases must include `sha256`, and sites with a configured pin also need `signature`.

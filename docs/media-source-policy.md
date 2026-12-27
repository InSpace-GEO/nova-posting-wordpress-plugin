# Limit delivery image downloads

The optional `nova_media_allowed_hosts` filter runs when NOVA needs to download a new image into the WordPress Media Library. The default `null` keeps the existing URL checks, including support for HTTP. An empty list blocks all new imports. The filter leaves other WordPress HTTP requests and image links embedded in page content alone.

For a fixed deployment policy, set `define( 'NOVA_MEDIA_ALLOWED_HOSTS', [ 'images.example.test', 'storage.example.test/site-images/generated/' ] );` in WordPress configuration before loading plugins. This setting takes precedence over the filter. An empty array blocks new downloads. The setting affects every site using that configuration. For a network with different sources per site, use a filter with a policy per blog ID instead.

Alternatively, add a site-specific filter in a must-use plugin. Replace these examples with the image sources verified for that environment.

```php
<?php
add_filter( 'nova_media_allowed_hosts', static function () {
    return [
        'images.example.test',
        'storage.example.test/site-images/generated/',
    ];
} );
```

- List exact lowercase hosts without a scheme. Each host entry permits any path on that host. Subdomains need separate entries. Only HTTPS on the default port is accepted.
- On a shared storage host, list only the host with the required directory prefix, including the final slash. A bare host entry would permit every bucket. Directory matching is case sensitive. Use plain paths containing letters, digits, dots, underscores, hyphens and tildes. Encoded paths, empty segments and dot segments are rejected for directory rules. Query parameters may accompany a matching URL.
- WordPress URL validation, upload permissions, the redirect ban, file limits and image checks still apply.

Test a permitted image and a denied image on separate deliveries. A denied image is recorded as skipped before DNS lookup. The log shows the operation identifier and `source_policy` without the URL. Check the actual attachment and rendered page because an optional image can be skipped while the post succeeds.

Changing the filter affects future downloads. Retries reuse retained attachments and respect earlier skips for the same operation and URL. To test a revised rule, use a fresh operation. Removing both controls restores the default for new downloads.

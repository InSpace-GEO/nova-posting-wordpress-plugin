# HALO theme presets

Put `halo/nova.json` in the active WordPress theme, including the child theme when one is active.

```json
{
  "version": 1,
  "builder": "core",
  "theme_prints_title": true,
  "destinations": [{
    "id": "articles",
    "nova_type": "informative",
    "post_type": "post",
    "template": "single.php",
    "route": "/blog/",
    "example": "/blog/example/",
    "body": {"rules": "Use H2 chapter headings. Put FAQs in the dedicated field."},
    "excerpt": true,
    "featured_image": true,
    "fields": {
      "required": ["seo_title_text", "seo_meta_description_text"],
      "optional": ["article_faq_questions"]
    }
  }]
}
```

In **Layouts → Create a content template**, select a theme destination and choose **Open editable preset**. Import requires a matching editable example, native permalink base, PHP template, and registered writable fields. The core layout maps the whole article into the WordPress body. Field lists use the public HALO REST names. Required fields must receive a value on delivery. The optional destination ID identifies the layout across imports. When omitted, the plugin uses the NOVA type and route.

Import saves locally. Reopening an imported preset returns the latest saved revision, including manual edits. Choose **Refresh unedited preset** or add `--refresh` to import changed manifest settings as a new revision. Refresh skips presets saved manually and older presets without an import baseline. With `--refresh --sync`, skipped presets are also skipped during synchronization. For visible editorial fields, **Locate in preview** can render a temporary sample on the authenticated reference page to distinguish duplicate values or reveal an empty FAQ. A field shown only in metadata has no visible page element.

For unattended setup, run `wp nova halo import --user=<administrator>`. The same command with `--sync` synchronizes each saved revision once the NOVA connection is configured. Both commands can be rerun after fixing a destination. To configure through an integration, run in an authenticated WordPress administrator context and call `Nova_Bridge_Suite_Posting_Connection::save()` with the connection form fields `base_url`, `site_id`, `token`, `webhook_secret`, and `author_user_id`. WordPress uses the current administrator as the publishing actor and the selected author for the byline. Keep credentials outside the theme manifest.

FAQ rows map a question and answer. Service steps map a title and text. Compatible posting-service versions deliver these fields as ordered records. Synchronize a new layout revision after upgrading both sides and regenerate pending content against that revision. An omitted optional list preserves its existing WordPress value.

When the active theme supplies a valid manifest, NOVA keeps an existing draft in draft while updating its content, including when a delivery requests publication. An administrator can turn off **Keep existing drafts in draft when NOVA updates them** in **Layouts → Create a content template**. New posts follow their configured publication policy.

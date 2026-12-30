=== NOVA WordPress Plugin ===
Stable tag: 1.18.3
Requires at least: 6.9
Requires PHP: 8.0
License: Proprietary

Map existing layouts and publish NOVA deliveries to WordPress. Includes optional NOVA Blog, NOVA Service Pages and WooCommerce category rich text.

== Installation ==
Upload the installable ZIP from the release in WordPress. Deactivate NOVA Bridge Suite before activating the new plugin. Open Settings > NOVA Settings to configure layouts, the connection and optional modules.

== Upgrading to 1.17.0 ==

For unattended delivery, keep WP-Cron running. If traffic is low or DISABLE_WP_CRON is enabled, schedule a recurring job such as wp cron event run --due-now for this site. Ordinary page views no longer run NOVA delivery checks directly. Without scheduled events, unfinished batches can stall when HTTPS continuations fail.

== Changelog ==

= 1.18.3 =
* Restore field discovery and standard authenticated content routes for eligible third-party post types such as blog when the NOVA Blog module is inactive. Existing NOVA Blog registrations and post URLs stay unchanged.

= 1.18.2 =
* Publish Norwegian translations on sites where the translation plugin names Norwegian Bokmål (nb, for example TranslatePress nb_NO). NOVA sends Norwegian as no-NO, which failed with nova_translation_language_unknown. A site that names Norwegian "no" keeps its existing match.
* Show why an earlier delivery could not be reconciled. A delivery blocked with previous_native_unreconciled now lists the earlier delivery and its error under Last issue in the NOVA connection delivery list. Delivery behaviour is unchanged.

= 1.18.1 =
* Publish GTranslate and TranslatePress post and category translations that NOVA sends with the original's URL. The translation now lands on the provider's language URL (for example /nl/... or /en/...) instead of failing with a language URL error. This also covers a translation and its original being delivered at the same time.
* A category translation without a URL group uses the original category at exactly that URL; it waits if that category does not exist yet. Weglot and sites without a translation plugin are unchanged.

= 1.18.0 =
* Publish saved Divi 4 layouts. NOVA can now create and update pages from a Divi 4 shortcode template, like WPBakery and Avada. Pages open in the Divi builder and Divi's cached CSS is refreshed after each save. Divi 5 layouts are unchanged.

= 1.17.1 =
* Restore public WooCommerce product category creation and updates when NOVA requests a draft. This includes test deliveries. WooCommerce product categories have no draft state. Existing permission checks still apply.

= 1.17.0 =
* Select a dedicated writer without publishing rights for drafts. WordPress checks each delivery and rejects unauthorized live updates, including draft requests targeting published pages.
* Automated WooCommerce product category delivery can use the registered taxonomy permissions without settings access. Manual administration remains restricted.
* Choose a dedicated writer under Advanced in Connection details, independently of the posting author. Site configuration can lock this choice. Existing connections keep their default behavior.
* Use the status requested by NOVA with any execution account. Mapping defaults apply to deliveries without a status. Local Elementor rules still create a draft for a new unmapped article unless an administrator enables first-delivery publishing for that profile and NOVA requests publication.
* Authorized draft deliveries update already published native pages in place and keep them public. Shared translations and categories without a separate draft reject draft requests.
* Manage credentials and image sources through site configuration. View both delivery URLs on the settings page.
* Prevent duplicate signed notifications from starting redundant work. Report failed continuation attempts and keep scheduled recovery.
* Completed work no longer counts against the delivery queue limit. Recovery records stay available.
* Keep existing Page routes available when enabling Blog or Service. New Blog setups use the blog base. Preserve existing implicit Blog routes.
* On new installations, only the enabled WooCommerce module requests category REST access. Upgrades keep previous category routes unless configured otherwise.
* Skip localized settings during content writes and recover from interrupted shutdown batches.
* Clean up delivery scheduling and rewrite caches on deactivation. Keep existing content, mappings and recovery history. Resolve PHP 8.4 notices in the Blog module.
* Restrict secondary decoding of stored layout data. Update from the current repository and verify new release packages.
* Install from a version tag with Composer and keep the existing WordPress plugin directory.
* Ordinary page visits no longer start delivery checks or synchronize NOVA Blog and Service templates. Connection saves, administrator requests, scheduled tasks, WP-CLI and incoming deliveries still support background processing.

= 1.16.0 =
* New media imports use available image labels for descriptive filenames and titles, including mapped alt text on older deliveries. Attachment slugs stay separate from page titles.
* Compatible deliveries can supply extra primary_image details automatically. Explicit mappings and existing media are preserved. A blocked alt-text update no longer interrupts publishing.

= 1.15.5 =
* Publish Elementor layouts that keep a page setting styled by CSS, such as Hide Title, from background deliveries.

= 1.15.4 =
* Save and sync Enfold layouts on Enfold 5.0 and older, which do not report their theme version to the plugin.

= 1.15.3 =
* Choose FAQ answer for paragraphs stored in Kadence Advanced Text blocks.
* New FAQ question and answer mappings are optional by default unless the site requires the field. Saved mappings keep their existing settings.

= 1.15.2 =
* Map Kadence accordion questions and answers, select collapsed content in the preview and repeat panes for FAQ lists.

= 1.15.1 =
* Route new content to NOVA Blog and NOVA Service Pages by their permalink bases, including on multilingual sites. Keep existing defaults and manual routes.
* Keep saved layouts usable when WordPress collaboration settings change and preserve each page's own editor data.
* Restore Astra layout controls when publishing Elementor pages in the background. Preserve title visibility when the layout leaves it unmapped.

= 1.15.0 =
* Added native HALO support for layout mapping and publishing.

= 1.14.7 =
* New installations can receive deliveries using WordPress options when the database account cannot create plugin tables.

= 1.14.6 =
* Map newly inserted Elementor text widgets and preserve rich text in Atomic Paragraphs.
* Keep or remove HTML and shortcode widgets or their enclosing sections in fixed layouts.
* Select the WordPress block body when an example also has Elementor data.

= 1.14.5 =
* Map content inside supported Gutenberg theme wrappers, individual FAQ questions and attachment images in hero and contact-card blocks.

= 1.14.4 =
* Map Atomic Heading titles and editorial fields inside Elementor HTML widgets on pages that use Atomic Grid, Div Block and Accordion layouts.
* Mapped FAQ questions and answers also update uniquely matching FAQPage structured data in the same widget.

= 1.14.3 =
* Select and highlight Atomic Images and Atomic Paragraphs inside Elementor Flexboxes, map their content, and write the mapped image and paragraph to drafts.

= 1.14.2 =
* Capture Elementor Flexbox layouts, map supported widgets inside them, and retain the Flexbox when writing a draft.

= 1.14.1 =
* Fresh fixed-layout captures can map Classic Editor content and supported ACF fields together, including nested rows.
* The mapping preview restores lazy-loaded background images when the theme uses an empty SVG placeholder.

= 1.14.0 =
* Map Kadence Advanced Text, button labels and links, tab titles, and image URLs and alt text. The mapping preview exposes fields inside Kadence tabs and Gutenslider slides.

= 1.13.9 =
* Save fixed categories with a shared Polylang slug and assign the linked term for each post language. Unrelated terms that share the slug still block saving.

= 1.13.8 =
* Use linked WPML translations for shared Elementor widgets. When a translation is missing, keep the original widget or choose a replacement for that language.
* Update existing translated pages for shared-URL deliveries and preserve localized Elementor content.

= 1.13.7 =
* Select native Gutenberg headings in the reference preview. In fixed layouts, choose an enclosing Group, Columns row, or Column to remove from new pages.

= 1.13.6 =
* Choose whether to keep or remove individual Gutenberg reference tables on new pages. Existing layouts keep their tables.

= 1.13.5 =
* Publication writers use the verified HTTPS site address when WordPress stores an HTTP home. Product categories retain their registered permalink base.
* ACF textareas and rich-text editors now offer the built-in Meta description purpose while retaining existing HTML mappings.
* Select highlighted ACF content in article headers and on layouts with transparent navigation menus.
* Fixed ACF layouts can leave optional text, rich text, email, URL, date and time fields empty on new posts.

= 1.13.4 =
* Fresh Brizy captures let you map a complete paragraph beside a list and remove one bullet or the entire list independently.
* Rich-text mappings can retain article formatting in Brizy and Gutenberg Custom HTML paragraphs. Brizy supports enclosing section omission, removes icons with omitted checklist items, and skips fully empty mapped FAQ rows.

= 1.13.3 =
* Fresh Brizy captures group formatted paragraph text into one field, expose button destinations, and support mapping picture widgets and column backgrounds. Existing saved text-fragment mappings keep their original targets.
* Omit a captured paragraph, button or picture from new pages, or remove a background while keeping its column.

= 1.13.2 =
* Layout capture finds nested Brizy widgets and highlights their mapped fields in the preview.
* Newly captured Gutenberg Custom HTML paragraphs containing links can be mapped as a single rich-text field or omitted individually.

= 1.13.1 =
* Polylang can use the content language when a delivery is missing its language directory. Translations sharing a NOVA URL can use the permalink of their linked WordPress translation. Items in a URL group continue to use their individual localized URLs.

= 1.13.0 =
* Fixed-layout mapping recognizes page-owned Brizy rich text and preserves the surrounding links and typography when writing text. Blog templates can highlight native title, excerpt and content widgets individually.
* Map existing questions and answers inside Best4U or Onwise FAQ shortcode widgets. Each mapped destination receives its own named FAQ group in the FAQ editor.
* Whole-widget FAQ mapping fills up to eight supplied pairs. Choose whether an empty delivery removes or preserves the widget. Map an article body for additional pairs.

= 1.12.4 =
* Polylang sites with a translated static homepage can now publish to sibling URLs in the same language directory. Deliveries to a different language directory are still rejected.

= 1.12.3 =
* Multisite publishing now accepts a stored HTTP home address when WordPress serves the same registered site over HTTPS. Deliveries and retries check which site owns the destination.

= 1.12.2 =
* WPML translations can link to a manually published original when the delivery identifies its primary URL. Existing translation links are checked before writing.

= 1.12.1 =
* Elementor publishing now keeps the mapped WordPress page title when heading widgets display a dynamic page title. Existing saved mappings work without re-saving.

= 1.12.0 =
* Map the lead image URL, alternative text, enclosing link and article body independently in supported WordPress HTML articles and Elementor Text Editor widgets. Existing whole-content mappings remain available.
* Capture complete Elementor layouts stored as legacy escaped JSON or serialized lists.

= 1.11.7 =
* Fixed category and tag selections on WPML sites where translated terms use different slugs. The layout picker and preview show the selected language, and new posts receive the linked term for their delivery language.

= 1.11.6 =
* On WPML sites that use a different domain for each language, stored-layout deliveries can continue slow permalink lookups across worker requests before writing.

= 1.11.5 =
* Send a newer stored-layout test delivery after trashing or deleting the page created by an unfinished delivery.

= 1.11.4 =
* WPML and Polylang can publish a regional delivery under its base language when the site has a single language slot for that language. Exact configured locales take precedence.

= 1.11.3 =
* Gutenberg paragraphs mapped as Introduction now accept multiple paragraphs and preserve inline formatting. Existing saved Introduction mappings work without re-saving the layout.

= 1.11.2 =
* Single-site installations with an HTTP Site Address can publish relative delivery paths when WordPress reports the same host and installation path over HTTPS.

= 1.11.1 =
* Deliveries mapped to WooCommerce product categories publish the category even when the delivery requests a draft. This includes test deliveries and updates to existing categories.

= 1.11.0 =
* Use the GTranslate original language when publishing to a WordPress site whose administrative locale differs.
* Publish supplied localized copy at the verified original's hosted language subdirectory. Supported mappings include Core, Gutenberg, Elementor, scalar custom fields, and WooCommerce categories and product tags. GTranslate can translate the original when NOVA supplies no localization.

= 1.10.1 =
* New posts can use an existing category from the requested permalink, including nested categories. Registered tag permalinks are also supported. The writer checks fixed term assignments and verifies the WordPress URL before publication.

= 1.10.0 =
* Choose fixed categories, tags and custom taxonomy terms for new posts in a saved layout. Existing posts keep their assignments on subsequent deliveries.
* Review linked translations, omit individual languages and configure locale overrides. Missing term translations are skipped.

= 1.9.9 =
* Remove empty Custom HTML FAQ accordions when their mapped content is omitted.

= 1.9.8 =

* Open category archives by permalink, inspect additional rich-text editors, and highlight unique category headings and mapped text across themes.

= 1.9.7 =

* Send the same test slug to different endpoint paths and keep a separate demo draft for each destination.

= 1.9.6 =

* Send a fresh test post after trashing or permanently deleting a generated demo, including when the new demo uses a different permalink route.

= 1.9.5 =

* Map the label and destination of each button in a WordPress Buttons block. Selecting either field highlights its button in the layout preview.

= 1.9.4 =

* Choose “Omit this field from new pages” for an optional text, textarea, rich-text, URL or email field inside a Gutenberg ACF block. New pages leave that field empty and preserve its sibling fields.

= 1.9.3 =

* In a static Gutenberg layout, select a field inside an ACF block and choose an enclosing repeater row or flexible-content section to remove from new pages. Preview the affected fields before applying the removal.

= 1.9.2 =

* Remove individual elements inside Gutenberg Custom HTML blocks. If a saved removal affected the whole block, clear it, select the intended element again, then save and sync the layout.

= 1.9.1 =

* Remove individual elements from freeform HTML in mixed Gutenberg posts. Re-select removals saved for a whole freeform fragment in 1.9.0.

= 1.9.0 =

* Recapture mixed Gutenberg articles to map text, images and links in freeform HTML directly from the reference preview.

= 1.8.2 =

* Static Gutenberg Rich text paragraph fields can expand into native article blocks in place, including inside ACF layouts.

= 1.8.1 =

* A new stored-layout test delivery creates a fresh draft when its previous demo page is in the Trash.

= 1.8.0 =
* Capture and publish fixed Bricks layouts with native text, images, button links and Bricksable multi-heading fields.
* The reference preview can locate nested Gutenberg content when an ACF renderer omits preview markers.

= 1.7.1 =
* Capture, preview and write native Gutenberg content nested inside ACF layout blocks. Recapture an existing reference to map its newly available fields.

= 1.7.0 =
* Capture and publish WPBakery layouts with Bridge Core shortcodes and preserve Bridge title, sidebar and page presentation settings.
* Map Bridge title-area text and highlight workflow and accordion controls on the native reference preview.
* Show animated Bridge workflows in the static mapping preview and check shortcode dependencies before writing.

= 1.6.0 =
* Map and preview Otter headings, button labels and links, accordion titles, icon-list text and supported WordPress blocks nested in Otter layouts.
* Save mapped Otter layouts as native WordPress blocks with their original styling and structure.
* Recognize WPBakery layouts with block comments inside text elements and support encoded UpSolution button links.

= 1.5.19 =
* Separate the posting author from the administrator-authorized execution account.
* Allow standard Author accounts as the byline on new posts and pages.
* Retain author and execution identities through delivery retries and recovery.
* Save Posting author once as an administrator to enable separate execution on an existing connection.

= 1.5.18 =
* Resolve exact native URLs on large sites using targeted slug and ID lookups.
* Include public post types and taxonomies independently of REST exposure.
* Preserve hierarchy, language and collision checks for custom permalink filters and structures.
* Show publication failures clearly in the delivery status table.

= 1.5.17 =
* Accept safe root-relative links in fitted URL fields and native scalar URL destinations.
* Preserve relative link paths, query strings and fragments exactly while rejecting unsafe URL forms.

= 1.5.16 =
* Preserve an existing page's status when a delivery requests a draft.
* Preserve existing demo-page status on deliveries with explicit publication status, while creating new demo pages as drafts.
* Retain the existing demo behavior for deliveries without explicit publication status.

= 1.5.15 =
* Accept the optional publication status supplied by posting-service 0.12.0.
* Apply the requested draft or published status to native posts while retaining published pages on later draft requests.
* Preserve configured publishing behavior for deliveries without an explicit status.
* Hold draft requests for destinations that cannot store an independent draft.

= 1.5.14 =
* Respect ACF conditional visibility when validating saved layouts and publishing native content.
* Handle hidden parent groups and conditions controlled by ancestor fields while preserving stored values.
* Keep visible required fields enforced and include native ACF rejection details.
* Validate conditional text controls against the values that will be stored.

= 1.5.13 =
* Add a title-display setting to Dynamic Gutenberg templates, enabled for new templates.
* Omit a repeated opening H1 when the theme displays the page title, while preserving section headings.
* Keep different opening headings and additional title media for review.
* Preserve existing saved template behavior until the setting is explicitly enabled and saved.

= 1.5.12 =
* Keep one publishing default when replacing a sole destination with a fixed URL prefix.
* Normalize relative page URLs before mapping them into Dynamic fields.
* Allow sample values for required HALO fields in Dynamic previews and review drafts.

= 1.5.11 =
* Restore featured-image, excerpt and additional scalar field controls in Dynamic Gutenberg templates.
* Keep SEO metadata and inline image descriptions available alongside content-driven blocks.
* Preserve an existing excerpt when a Dynamic delivery omits its source value.
* Replace an approved default for the same WordPress destination without reporting a conflicting root URL.

= 1.5.10 =
* Create content-driven Gutenberg pages with native paragraphs, headings, lists, tables, quotes, images and separators.
* Configure element styling through visual NOVA-to-Gutenberg mapping rows and familiar block icons.
* Start new setups with Static template and use Dynamic template for content-driven Gutenberg rules.
* Preview articles with the active theme's styles, global settings, fonts and custom CSS.
* Preserve existing saved field mappings, repeated regions, publishing revisions and retry behavior.

= 1.5.9 =
* Map nested content in ACF Gutenberg blocks and their post-level descriptions and FAQ fields.
* Highlight ACF content in the reference preview, including scroll-animated introductions and collapsed FAQ answers.
* Enforce native ACF field validation and refresh cached field values after native writes.
* Preserve unselected content, design settings, field references and older saved layouts.

= 1.5.8 =
* Allow stored-layout publishing when another unpublished draft has the same slug.
* Recover retained drafts after a permalink check failed, including handover to a newer delivery version.
* Preserve other drafts and continue checking published, scheduled, private and pending URL conflicts.

= 1.5.7 =
* Protect delivered locale fields from repeat Weglot translation, including native excerpts and mixed Elementor widgets.
* Keep preserved source content eligible for automatic translation and retain existing localized values during updates.

= 1.5.6 =
* Reuse existing product tags for supported purchase-URL aliases.
* Expose native Yoast taxonomy titles and descriptions for category and product-tag mappings.
* Create missing Weglot originals for ungrouped deliveries using stable URL identities, including resumed jobs.
* Preserve authored localized titles in shared Elementor H1 widgets.

= 1.5.5 =
* Derive newly generated Weglot originals' slugs from their original-language titles.
* Retain URL-group source associations across localized and reported URL changes.
* Reuse the registered original across sibling deliveries and retries after slug resolution.

= 1.5.4 =
* Apply the mapped taxonomy's registered permalink base to category deliveries that supply an unprefixed slug.
* Resolve source and localized taxonomy URLs before creation or update, and report the actual destination URL.

= 1.5.3 =
* Create a missing Weglot original from translated deliveries using Weglot's translation API and the saved WordPress layout.
* Support source creation for pages, mapped post types, WooCommerce categories and product tags, with recoverable native writes and shared locale associations.
* Reuse existing originals and retain draft previews, localized custom fields and resolved language URLs.

= 1.5.2 =
* Allow Weglot test translations to use the original post's draft status and editor preview.
* Wake dependent Weglot test translations when their original draft is saved, and report the verified draft status.
* Allow translated WooCommerce category and product-tag tests with a verified original and matching localized URL.

= 1.5.1 =
* Map Elementor nested-accordion questions and answers, including optional FAQ rows and repeated panels.
* Keep questions paired with their answers when empty optional rows are removed.
* Reveal animated content in Elementor Canvas previews and make collapsed FAQ answers selectable.
* Map individual Elementor icon-list text and links, and clarify background-image and Media Library alternative-text controls.

= 1.5.0 =
* Map SiteJob/HALO article and service fields using their registered REST names and schemas.
* Preview and publish typed FAQs, buttons, references, supplementary content, form visibility and secondary images.
* Verify field permissions, schema changes and native saved values while preserving omitted fields.

= 1.4.15 =
* Keep shared Beaver Builder components linked to the matching Polylang or WPML language template when publishing localized pages.
* Show linked language templates and missing translations in the layout mapper, with provider-managed translations for TranslatePress and Weglot.
* Validate shared template availability before publishing and protect shared controls from per-page content bindings.

= 1.4.14 =
* Preserve existing localized category and product-tag descriptions when the field is left unmapped.
* Clarify destination-content preservation and hide internal metadata from the mapping editor.

= 1.4.13 =
* Protect localized category and product-tag fields inside Elementor product archive templates from secondary translation.
* Preserve translation of product cards, navigation and other page regions.

= 1.4.12 =
* Publish mapped Elementor images and featured images in Weglot's per-language views.
* Retain localized image imports for retry recovery and verify their saved attachment IDs and URLs.

= 1.4.11 =
* Map WooCommerce product tags to the Category content type, including native text, scalar custom fields, SEO fields and translated content.
* Publish mapped WooCommerce category and product-tag translations through Weglot and TranslatePress.
* Preserve native WPML taxonomy identities and language context during category/tag updates and readback.
* Resolve earlier published originals from the exact primary URL in an authenticated NOVA URL group, with native identity and ownership checks.
* Return the provider-generated category URL in publication receipts and retain localized field values during retry recovery.

= 1.4.10 =
* Publish Weglot and TranslatePress content at the verified original's provider-generated localized URL when its slug differs from NOVA's intended URL.
* Retain the resolved URL throughout native writing and recovery, enforce the installation's publishing scope, and return the actual URL through the existing publication report.

= 1.4.9 =
* Publish native WooCommerce category deliveries at application demo URLs, including category updates and retry recovery.
* Keep application demo posts and pages in draft and retain the existing handling for shared translated views.

= 1.4.8 =
* Synchronize fixed WooCommerce category templates with selected native content, declared SEO metadata and scalar ACF/SCF companion fields.
* Publish those category mappings through the shared destination-fitting contract, with verified creation, existing-category updates and retry recovery.
* Preserve unselected metadata and custom fields, and report the saved category revision's actual publishing support and synchronization status.
* Use native category rich-text sanitization and complete ACF runtime definitions during validation and readback.

= 1.4.7 =
* Fix false concurrent-edit warnings when saving layouts, mapping drafts, endpoint mappings or content rules on sites with legacy database encoding or different PHP serialization settings.

= 1.4.6 =
* Map individual headings and descriptions inside PowerPack Info List modules for Beaver Builder.
* Select the exact list-item field in the mapping preview while preserving icons, typography and other item settings.

= 1.4.5 =
* Save localized values for preserved fields from linked Polylang and WPML reference pages and select them for the delivery locale.
* Show saved locale availability and reference fallbacks in the mapping editor. TranslatePress and Weglot retain their provider-managed translations.
* Allow a manual locale value for a preserved field when no linked localized reference supplies one.
* Offer to synchronize pending local mappings after saving the NOVA connection, with independent connection and mapping results.
* Keep application demo URL deliveries in draft, including matching parent paths. Hold test destinations that have no independent draft state.
* Refresh the updated Beaver page's generated CSS and JavaScript, including draft and preview assets.

= 1.4.4 =
* Allow local delivery journals up to 4 MiB so large existing-page layout updates retain their complete recovery state.

= 1.4.3 =
* Map individual text, link and image fields inside Beaver Builder HTML modules while preserving their surrounding markup.
* Highlight those fields in the mapping preview.
* Support complete Beaver creation mappings up to 1 MiB and update plans up to 1.5 MiB within the existing journal storage limit.
* Preserve native typography arrays when saving Beaver layouts.

= 1.4.2 =
* Avoid duplicating Beaver Builder node settings in captured layouts.
* Compact older saved Beaver layouts when synchronizing, preserving their design and existing saved revisions.
* Avoid repeating full Beaver layouts in update recovery records.

= 1.4.1 =
* Enable publishing and synchronizing captured Beaver Builder layouts as creation defaults.
* Save and verify native Beaver layouts on the retained destination page, with recovery that avoids duplicate pages.

= 1.4.0 =
* Link related localized pages across different NOVA URL IDs through WPML and Polylang, including translations on each URL.
* Resolve the shared original for localized TranslatePress and Weglot content while retaining each delivery's authored content.
* Resume waiting localized deliveries when their original has been published.

= 1.3.4 =
* Creation mappings can keep shared Elementor components (global widgets, saved templates, template shortcodes) linked instead of requiring an independent copy. New pages show the current library version.
* Ordinary Shortcode widgets in a creation layout are kept as fixed content.
* A shared component deleted after the mapping was saved is left out of new pages instead of failing the delivery.

= 1.3.3 =
* After a wake, keep processing deliveries in batches of three until none are due, instead of stopping after the first batch.
* Run retries at their due time, with one scheduled follow-up as a safety net when a batch cannot start the next one.
* Record a wake that arrives while a batch is running instead of refusing it; wakes during a connection switch are still refused.
* Show the next scheduled batch in the delivery status.

= 1.3.2 =
* Fix Beaver Builder detection when WordPress retains a block-based editor copy.
* Allow mapping headings, text and links with empty Beaver Themer connections.
* Clarify why fields with active connections remain protected.

= 1.3.1 =
* Add BeTheme / BeBuilder layout mapping, native writing and preview support.
* Improve Salient / WPBakery headers, images, styles and shared-content checks.
* Fix excerpt and featured-image previews and improve mixed-builder detection.
* Show delivery timestamps, intended URLs and clearer WordPress error details.

= 1.3.0 =
* Publishing status: when a delivery is published, NOVA now receives the URL WordPress actually gave the page or post, read from WordPress itself, with its status (final once published, provisional for drafts, pending and scheduled posts). NOVA can then show and track the real address, for example a dated post link (/2026/11/11/my-post/) instead of the planned /blog/my-post/, and localized WPML, Polylang, TranslatePress and Weglot URLs. The report is optional: if WordPress cannot give a usable absolute URL, or only a query such as ?p=123 identifies the page, it is left out and success is reported as before. Requires the matching posting-service release, which is deployed.
* Content-rule (Elementor) posts now follow the site's own post permalinks, including date and category structures: the slug comes from the delivery URL's last segment and WordPress decides the final link, which is reported back. Plain ?p= permalinks are still refused, and a path owned by an unrelated page still stops the delivery.
* Layout deliveries now overwrite the page at their exact URL, whatever is on it: a page another page builder renders (Elementor, Divi, WPBakery, Avada, Beaver Builder, Breakdance, Cornerstone, Enfold), a block body that differs from the captured one, or a page another NOVA delivery, mapping or content item wrote earlier. The other builder's settings are moved aside (kept in the page's _nova_replaced_builder_meta field) so the new layout is what renders. Still required: the exact URL, the mapped post type, a draft or published page, and a publishing user who can edit it. An unfinished delivery to the same URL, or an older version of the same content item, is still refused.
* A page NOVA wrote now also accepts a later delivery at the link WordPress gave it (for example the dated link reported back above), instead of failing with "A retained page cannot be moved to a different delivery URL".

= 1.2.14 =
* Fixed ACF/SCF layouts: an optional select, radio or button-group field that a delivery leaves empty (for example a heading-level setting the content does not fill) stopped the page with "... contains an unknown choice". It is now saved empty, as ACF itself allows for a field that is not required. A required field still needs one of its choices, and an unknown choice is still refused; that message now names the value and the allowed choices.

= 1.2.13 =
* Fixed posts on sites whose post permalinks contain the date (for example /%year%/%monthnum%/%day%/%postname%/): a delivery mapped to WordPress posts stopped before writing with "This native permalink structure needs an explicit certified creation adapter". The post is now created with the delivery's slug, WordPress gives it its dated link, and that link is accepted as the delivery URL and reported back. A post that already uses the slug stops the delivery instead of being duplicated. Pages, custom post types, categories and sites without dated post links are unchanged.
* Publishing status: a delivery that failed in WordPress now shows WordPress's own message after the code (for example "nova_layout_writer_native: ..."), so the failing check is visible without server access.

= 1.2.12 =
* Fixed ACF/SCF layouts: a repeater or flexible-content row whose mapped optional fields a delivery leaves empty is now left out of the new page instead of being published empty, as builder elements already were. A row left showing nothing once its own rows are gone is left out too; style settings (choices, toggles, colours) on their own do not keep a row. ACF's row minimums are kept: when a field's minimum, a required field or a layout's minimum needs the row, it is published with its empty values. Mapped images in later rows stay with their own row; in builder layouts, images after a removed element now also keep their element.

= 1.2.11 =
* Custom fields: ACF/SCF field groups shown on pages with the "Default template" now also apply to new pages. ACF reads the template of a not-yet-created item as missing rather than empty, so its default-template rule did not match, and capturing a page as an example stopped with "The example and new-item ACF schemas differ". A new item is now matched with the default template WordPress gives it; named templates are unchanged.

= 1.2.10 =
* Custom fields: works with ACF 6.8.11 and later. That release refuses WordPress's custom-field permission on every key that stores an ACF field, for every user, so WordPress's own Custom Fields box cannot bypass ACF. NOVA asked exactly that permission before reading or writing ACF fields, so capturing an ACF example failed with "WordPress refuses the field ..." and ACF values in deliveries were refused. NOVA now checks the same permission with only that ACF guard set aside, as ACF does for its own saves. Field permission filters, protected keys and other plugins' capability rules still apply.

= 1.2.9 =
* Custom fields: when WordPress refuses an ACF/SCF field while a post or category is captured as an example, or while saved fields are verified, the message now names the field and why: a permission filter or registered permission callback for that field, the field being marked as protected, or a capability filter on the site. Where WordPress can tell, it also names the plugin or theme that added the rule. Permissions themselves are unchanged.

= 1.2.8 =
* Custom fields: an administrator can again use an existing post or category as the example for an ACF/SCF layout, and deliveries to those layouts are verified. ACF stores a hidden reference key (such as `_content`) next to each field, and WordPress refuses those protected keys to every role, so the setup stopped with "You cannot inspect the complete metadata for this custom-field example." Permission is now checked on the field itself, as it already was for fixed component layouts and ordinary field writes.

= 1.2.7 =
* Layout preview: posts shown through a Beaver Themer singular layout now outline their title and content. The content is found in Themer's Post Content module, and a title printed by the theme or a heading module matches the stored title even when WordPress curls its quotes and dashes or the title contains HTML entities.

= 1.2.6 =
* Deliveries: WordPress installations that share one MySQL server (separate databases, common on shared hosting) no longer block each other. MySQL named locks are shared by the whole server, and every installation computed the same lock names, so when one notification reached several installations at once only one accepted it and the others answered 409 nova_posting_connection_busy. Lock names now include the installation's database name. Requests to the same installation are still serialized as before.

= 1.2.5 =
* Layout preview: posts and pages shown through a Divi Theme Builder template no longer appear blank. Their template sections that wait for Divi's entrance animation are now shown, and the post content is outlined in Divi's Post Content module (and Elementor Pro's Post Content widget) when the theme has no standard content wrapper.

= 1.2.4 =
* ACF layout preview: selecting a field now highlights it on the example page, and clicking content on the page selects its field. Because the theme decides where each value is printed, a field is found by its value: the one element in the page content showing exactly that text, or the one image of that media file (in any generated size, including background images). Values shown more than once, very short values, links and page links are not guessed and stay in the field list.

= 1.2.3 =
* ACF layouts: a group, repeater or flexible content field is no longer hidden because one of its sub-fields is a page link or another type without dedicated handling. Page-built themes that put their whole page in a flexible "content builder" can now be read, mapped and published. Page links are read and written natively and keep their example target in a layout. Other sub-field types (for example clones, users or icon pickers) are carried over unchanged and are never filled from content. Password sub-fields still keep their container out.
* ACF layouts: sub-fields that share a name inside one row are treated as the single stored value they are. Sub-fields with the same name but a different type still keep their container out.
* ACF layouts: a required sub-field that the field's conditional logic hides (for example a button address when the button points at a page) no longer has to be filled.
* Layouts saved before 1.2.3 keep publishing exactly as before. Recapture a layout to include fields that were previously hidden.

= 1.2.2 =
* Fixed builder layouts: when a delivery leaves an optional field empty, its element is now left out of the new page instead of being published empty. A section or container left with nothing to show (apart from separators and spacers) is left out too, for example an FAQ section whose questions were not filled. A grid column stays in place, empty, while its row still shows other content, so the remaining columns keep their widths. Required fields, and elements that still show any filled field, are never removed. An optional image left empty keeps the example image as before.

= 1.2.1 =
* WPBakery: themes that register their own image picker, such as Salient, now expose those images for mapping and import, along with links stored as plain text fields and heading text stored as an attribute.
* Avada: map images in Image Frames, section and column backgrounds, content boxes and other elements that store a media-library image; deliveries import the supplied image. The text inside Avada elements such as content boxes can be mapped. Fixed Avada layouts can now publish deliveries.
* Layout preview: content that themes keep hidden until their scripts run now appears, including animation wrappers, elements hidden with visibility, image layers built by scripts, and pages whose body classes mention a slider. Verified with Salient, Avada and Divi 4.

= 1.2.0 =
* WPBakery: map images stored in the media library and the text, rich content and links of elements added by themes and add-ons. Fixed WPBakery layouts can now publish deliveries. Design settings stay protected.
* The layout preview outlines the selected WPBakery, Avada or Divi 4 element and shows content that the site normally reveals with scripts, including entrance animations and lazy-loaded images.
* Map the page Title and Excerpt in fixed post layouts, including titles that the theme prints outside the page content. Unmapped titles keep their previous behaviour.
* Elementor widgets that show the page title, excerpt or featured image through a dynamic tag point to the field to map. Each dynamic control is listed once.
* Choose Remove this element from new pages to leave an example element out of generated pages.

= 1.1.8 =
Switch posting environments without finishing old test deliveries. Changing the service URL or website identifier cancels pending deliveries and keeps the previous delivery history in a separate private archive; a notice reports what was cancelled. A dialog offers to copy the current layouts and mappings to the new connection and synchronize them. Each service URL and website identifier has separate layouts, mappings, revisions and publishing approvals; returning to a previous connection restores its configuration without replaying old deliveries. Existing remote defaults on the new service are never replaced automatically. Existing WordPress content is kept. Credential updates within the same connection retain layouts and queued work. Layout screens stay usable while deliveries run. Reload an open editor after changing connections.

= 1.1.7 =
* Map SEO titles and meta descriptions for detected Yoast SEO, Rank Math, SEOPress, All in One SEO, The SEO Framework, SmartCrawl, Slim SEO and Squirrly SEO plugins. New layouts select both automatically. Open SEO metadata to deselect them or add instructions; existing saved selections stay unchanged.
* Choose NOVA's SEO title and meta description as field purposes when mapping other native content fields.
* Initialize the protected mapping preview even when a custom theme omits WordPress script hooks.
* Open the original example in a new tab using the arrow beside its title.
* Show a clear message when the preview cannot initialize.
= 1.1.6 =
Capture and publish fixed ACF component layouts, including groups, flexible content, repeated columns and image fields. Deliveries keep the captured component order and unselected design settings, and can create or update native posts without the original example. Existing mappings stay unchanged; capture a fresh layout to use the nested ACF fields.
The mapping preview can scroll through full-height theme containers without enabling site scripts. Supported scroll-reveal content remains visible while hidden menus and responsive variants stay hidden.

= 1.1.5 =
Elementor Global widgets and saved templates can remain shared in a creation layout. Their fields are protected and clearly identified. Choose Create independent copy for mapping to give each delivered page its own captured content and styling without editing the shared original. Known Elementor template shortcodes can be captured the same way.
Shared-layout imports verify reusable Elementor components by their contents before selecting local IDs. Missing or circular references report which component needs attention.

= 1.1.4 =
Use one saved layout for multiple NOVA content types, such as Service and Category creating normal WordPress pages. Existing URL routing and retained delivery revisions remain supported.
Design settings and additional content fields are grouped separately. Recognized design settings no longer appear as new editorial choices. Collapse either section without disabling mappings; optional field instructions are tucked away. Previously mapped design settings remain unchanged until you explicitly choose to copy the example setting.

= 1.1.3 =
Deliveries can use the site's hostname with or without www. WordPress publishes at its configured address. The layout preview highlights selected Custom HTML fields on optimized pages and preserves selection for previously saved block mappings.

= 1.1.2 =
Selecting a Custom HTML field highlights its text, link, or image in the mapping preview. Click the preview to select the matching field, even when the same question appears twice. Selecting an answer opens its FAQ section. The editor identifies structured data fields that have no visible element.

= 1.1.1 =
Capture a fresh Gutenberg Custom HTML layout to map individual headings, text, links, images and FAQ fields while preserving the surrounding markup and styling. Existing layout revisions keep their original bindings.
Map individual JSON-LD values using a named Custom purpose and guidance. New captures omit unmapped schema on generated pages.
Layouts can use distinct WordPress permalink paths to direct the same NOVA page type to different destinations, such as Pages and a custom post type.

= 1.1.0 =
Export approved layouts and their revisions from one WordPress installation and import them on others using the same NOVA site ID. Receiving installations can publish without changing the shared mappings.
Fix title-only drafts when WPML creates translations of a featured image during delivery.

= 1.0.7 =
Map a Cornerstone page or post from an existing example. Deliveries apply the saved layout through Cornerstone so the result remains editable in the builder.

= 1.0.6 =
Save and sync directly from Content rules. Selecting the same example again can resume its mapping. New layouts select eligible page design settings by default, with bulk controls for changing the selection.
The layout editor no longer offers a draft made from sample text. New editorial mappings omit the WordPress Footnotes blockâ€™s storage field.

= 1.0.5 =
Select editorial ACF and registered WordPress text fields when mapping a fixed layout. Each language can receive its own field values with WPML, Polylang, TranslatePress and Weglot. WPML can link a single translation delivered before its original.

= 1.0.4 =
WordPress uses the NOVA article language when publishing to WPML or Polylang. Translations that share a NOVA URL ID can create and update their own posts. On TranslatePress and Weglot, a translated delivery uses the published original for that NOVA URL.

= 1.0.3 =
Elementor Loop Carousel and Loop Grid widgets can keep their query and their published Loop Item template when syncing a saved layout. If this reference blocked an earlier sync, reopen the layout and choose Sync saved revision.

= 1.0.2 =
Choose the WordPress user who publishes deliveries. Multi-site routing settings are grouped together. Layout setup now goes directly from field mapping to Save & review.
Compatible delivery is automatic for a configured connection. If you want to keep a site paused, pause it in the NOVA app before upgrading.

= 1.0.1 =
Capture a Divi 5 layout, map its content fields, and create a native test draft from the saved layout.
Receive future updates through the WordPress dashboard while the plugin is active. Sites on 1.0.0 must upload this ZIP once.

= 1.0.0 =
First standalone API Mapping release with internal builder adapters and native WordPress publishing.

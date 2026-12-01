# Publishing Articles in Jyavani CMS

This runbook is the starting point for humans and AI agents that need to publish
Articles, upload images, assign categories, configure featured media, and, when
the optional capability is installed, publish translated content.

It describes generic Jyavani Core behavior. A downstream site's `AGENTS.md`,
publishing runbook, author/category policy, brand rules, deployment procedure,
and active-plugin contracts take precedence where they are more specific.

## Operating Principles

- Inspect the target repository and runtime before changing content. Do not
  assume two Jyavani installations have the same theme, settings, plugins,
  users, categories, paths, or database IDs.
- Use the dashboard for ordinary editorial work. Jyavani has no generic public
  Article-creation API and no generic Media Library import CLI.
- Treat direct SQL and filesystem writes as implementation-coupled automation,
  not as the normal CMS interface. Use them only when a downstream repository
  explicitly documents and reviews a transactional importer.
- Publish to a local or development environment first. Production publication
  requires an environment-specific backup, a fresh preflight, and explicit
  approval under the downstream deployment policy.
- Never move a development database into production to publish Articles.
- Resolve users, categories, media, and routes from stable identities at the
  target environment. Never copy numeric IDs between environments.
- Preserve source documents and record source hashes. A source office document
  is editorial input, not publishable HTML.

## New-Session Checklist

Before preparing content, read and inspect:

1. `AGENTS.md` and any downstream agent contract.
2. This file and any site-specific publishing runbook.
3. `schema/default.sql` for the current storage shape.
4. `dashboard/admin/posts/add.php` and `dashboard/admin/posts/save.php` for the
   current Article mutation behavior.
5. `dashboard/admin/upload_image.php` and `cfg/helpers/media_helpers.php` for
   the current Media Library behavior.
6. `cfg/helpers/cms_content.php` for allowed Article HTML.
7. `cfg/helpers/permalink_helpers.php` and
   `cfg/helpers/content_route_helpers.php` for public URLs.
8. The active theme's `main/single/post.php` and `main/list/post.php` templates.
9. Active plugins. Content translation is optional and is not implied by Core's
   locale helpers or UI translations.

Also inspect the actual runtime values for:

- project root and public root;
- site URL and site timezone;
- default content locale and enabled alternate locales;
- active theme;
- Article and category collection paths;
- permalink structure;
- intended author identity;
- intended category hierarchy;
- relevant permissions;
- production deployment and backup procedure.

Stop and ask for clarification when the requested author, category, locale,
publication date, source facts, or production target cannot be resolved
unambiguously.

## Capability Detection

Do not infer content translation from `get_supported_locales()`,
`content_default_language`, `ui_translations`, or locale-aware route helpers.
Those are Core capabilities and do not create translated Articles.

The current generic Core checkout does not include a Content Translation
plugin. The examples in this guide apply only to a compatible installed package
whose own versioned documentation confirms the same contract. After active
plugins have loaded, an integration may use capability checks such as:

```php
$hasContentTranslation =
    function_exists('plugin_is_active')
    && plugin_is_active('content-translation')
    && function_exists('ct_save_translation')
    && function_exists('ct_save_translation_locked');
```

Those function and plugin names describe the known compatible package, not a
Jyavani Core API. Inspect the installed package before relying on them.

If the plugin is absent:

- publish only the canonical Core Article;
- do not create guessed translation tables;
- do not promise translated URLs, `hreflang`, localized categories, or
  localized media;
- report that multilingual publication requires the optional plugin and site
  configuration.

Do not install or activate a plugin solely to complete a content task unless the
user explicitly approves that separate system change.

## Source Inventory

For each source batch:

1. List every source file without inferring subjects from filenames such as
   `Article (1).docx`.
2. Record a SHA-256 hash for every source document.
3. Convert each office document in its own private temporary directory so
   similarly named images cannot overwrite each other.
4. Read all text in source order and inspect every embedded image visually.
5. Record dates, weekdays, locations, people, roles, institutions, quotations,
   links, contacts, requirements, and claimed outcomes.
6. Verify calendar dates, official names, URLs, and obvious contradictions.
7. Separate facts in the source from editorial assumptions. Do not promote a
   discussion, proposal, or opportunity into a signed agreement or completed
   outcome.

Keep the original source files unchanged. Remove office styles, empty spacer
paragraphs, duplicate headings, embedded source-image markup, and byline text
that the CMS already supplies from author metadata.

## Preparing Article Content

Prepare the following for the canonical Article:

- plain title, normally no more than 191 characters;
- useful slug, preferably lowercase ASCII kebab-case and no more than 191
  characters;
- factual meta description when `enable_custom_meta=1`, ideally 150 to 160
  characters and never longer than the editor/schema limit; otherwise Core uses
  a generated excerpt and that output must be reviewed;
- semantic HTML body;
- publication status;
- author;
- zero or more categories;
- featured Media Library item;
- optional body images or figures;
- optional publication or schedule time.

Recommended body elements are:

```html
<p></p>
<h2></h2>
<h3></h3>
<ul><li></li></ul>
<ol><li></li></ol>
<blockquote><p></p></blockquote>
<figure><img src="" alt="" width="" height=""><figcaption></figcaption></figure>
<table></table>
```

The page template owns the Article `<h1>`, so do not place another `<h1>` in the
body. Content must contain meaningful text; an image-only body fails the normal
Article validation.

For restricted editors, `cms_sanitize_restricted_html()` is authoritative. It
removes scripts, styles, iframes, forms, event handlers, inline styles, unsafe
URLs, and unsupported attributes. Do not build required presentation around
markup that the sanitizer removes.

Use `target="_blank" rel="noopener noreferrer"` only when opening a new context
is useful. Use ordinary `mailto:` and `tel:` links where appropriate.

Do not duplicate the featured image in the Article body unless the editorial
design explicitly requires repetition. The active theme normally renders the
featured item separately.

## Article Status and Time

Core stores only these Article statuses:

- `draft`
- `published`
- `private`

Scheduled is a derived editor state. A scheduled Article is stored as `draft`
with a future `publish_at_utc`. Scheduling must be enabled and the production
scheduler must run `tools/publish-scheduled.php` once per minute.

`created_at` and `updated_at` are site-local wall-clock values. Fields ending in
`_utc` are UTC instants. Do not reinterpret or bulk-convert legacy Article
timestamps. They can affect archives and date-based permalinks.

For ordinary publication, prefer creating a draft, reviewing the rendered page,
then publishing. Immediate publication by automation must be intentional and
must emit the same authorization, hooks, audit, and publication-edge behavior as
the normal workflow.

## Authors

The Article owner is `posts.created_by`. The standard Add Article workflow
always assigns the currently authenticated actor and does not offer author
selection during creation. If a different author is required, create the draft
as the actor, then have an authorized user change `Created By` in the edit
workflow with `core.posts.change_owner`; otherwise stop and request the correct
publishing identity.

Resolve the intended author by a stable site-owned identity such as username or
email under the site's policy, then verify that the user:

- exists exactly once;
- is not deleted;
- is not locked;
- has the expected display identity;
- is permitted for the requested operation.

Do not hard-code an author ID from another environment. Changing an existing
Article owner requires the corresponding scoped permission.

## Categories

Categories are hierarchical through `categories.parent_id`; Article assignments
live in `post_categories`.

For a requested nested category, resolve the complete hierarchy by stable slugs,
for example `parent-slug/child-slug`. Verify that every category is live and that
the acting user may read/use it. Assign only the intended category records and
do not assume numeric IDs match across environments.

Use `get_category_permalink()` for public URLs. Category collection prefixes are
settings, not constants. Do not manually concatenate `/category/` paths.

When editing an existing Article through custom automation, preserve category
relationships that the actor is not authorized to read or remove.

## Image Preparation

Source images should be prepared for the web before upload when editorial
quality or file size requires it. A practical photographic baseline is:

```bash
magick input.jpg \
  -auto-orient \
  -strip \
  -resize '1600x1600>' \
  -quality 82 \
  -define webp:method=6 \
  descriptive-name.webp
```

This is an editorial baseline, not a Core storage requirement. Preserve aspect
ratio, never upscale, and inspect logos, faces, gradients, and text at 100%.
Increase quality only when visible artifacts require it.

Verify the final bytes:

```bash
identify -format '%f %wx%h %b\n' descriptive-name.webp
sha256sum descriptive-name.webp
```

Use descriptive filenames, media titles, concise captions, and meaningful alt
text. Alt text should describe useful visible information and should not infer
the identity of people solely from appearance.

## Uploading to the Media Library

The supported interactive path is the dashboard Media Manager or the Article
editor's Media Library picker.

The normal auto-save Media Library upload behavior includes:

1. authenticated user and CSRF validation;
2. `core.media.upload` authorization;
3. private staging;
4. byte-based image inspection rather than trusting the extension;
5. MIME, dimensions, pixel count, size, and SHA-256 calculation;
6. optional plugin preprocessing;
7. duplicate serialization by final hash;
8. public or private storage-policy resolution;
9. transaction and pre-publication hooks;
10. atomic file publication and Media row creation;
11. lifecycle and audit behavior;
12. compensating cleanup on failure.

Supported image bytes are JPEG, PNG, WebP, and AVIF when the runtime supports
the relevant image type. The server rejects unsupported or malformed content.

For a normal public Article image, the persisted Media item must resolve as:

```text
visibility   = public
storage_disk = public
access_scope = public
```

The ordinary auto-save public relationship is:

```text
filesystem:  {PUBLIC_PATH}/static/img/YYYY/MM/generated-name.webp
public URL:   /static/img/YYYY/MM/generated-name.webp
storage_path: YYYY/MM/generated-name.webp
```

Do not put `/static/img/` inside `storage_path`.

The upload endpoint also has a temporary public-upload mode that creates no
Media row and returns a session-bound cleanup token. The normal Media Manager
and picker use auto-save. Do not use a temporary upload as managed featured
media. A consumer may retain its URL as an unmanaged reference, but Core does
not promote it into a Media row through the token. The token authorizes exact
cleanup only.

Private media is not a valid public featured image. Authorized editors may see
or select protected items, but anonymous frontend rendering intentionally does
not expose them.

## Featured Images and Thumbnails

An Article featured image uses both:

```text
posts.thumbnail_media_id = media.id
posts.thumbnail          = the Media client URL
```

The media ID is the preferred identity; the URL remains a compatibility
projection. Core attempts to validate that the selected live media is readable
by the actor and that the submitted URL matches it, but an invalid or mismatched
selection can degrade to a URL-only thumbnail rather than rejecting the save.
After every save, verify that both fields still identify the same live public
Media item. Do not accept URL-only fallback as a managed featured image.

The active theme decides the final markup. Core normally exposes the resolved
featured-media title, alt, caption, dimensions, and URL. The same image can feed
Open Graph and Twitter metadata.

Before purging media, remove or replace every featured and body reference.
Purge clears `thumbnail_media_id` but can leave the compatibility
`posts.thumbnail` URL behind; that stale URL may become a broken legacy featured
image after the bytes are removed.

When a YouTube URL is present, the active theme may prioritize video display
over the featured image. Inspect the active theme rather than assuming layout.

## Body Images and Galleries

Core supports body images as semantic Article HTML. Use Media Library URLs and
store intrinsic `width` and `height` where possible.

Core does not currently provide an active generic Article-gallery editor or
renderer backed by `post_media_items`. The table is reserved/dormant in generic
Core. A gallery is therefore normally repeated `<figure>` markup, unless the
active theme or a plugin documents a stronger contract.

Do not invent theme classes in a generic importer. If a downstream theme owns a
gallery class or JavaScript enhancement, follow that downstream contract and
verify clean fallback HTML without JavaScript.

Body image linkage is URL-based. Trashing media moves its bytes and can break a
body image until restored. Purging media does not scan and rewrite arbitrary
Article HTML.

## Dashboard Publication Workflow

For ordinary editorial work:

1. Upload and review images in Media Library.
2. Create or verify the required category hierarchy.
3. Use the actor's own authorized identity, then open Articles and add a new
   Article. Never share credentials or impersonate another author.
4. If displayed attribution must differ from the actor, save as Draft and use
   the authorized edit workflow to change `Created By`.
5. Enter title and useful slug.
6. Select categories.
7. Select the featured Media Library item.
8. Enter semantic body content in Rich Editor or Code Editor.
9. When `enable_custom_meta=1`, add the meta description. Otherwise review the
   generated excerpt description. Configure the optional sidebar setting.
10. Save as Draft.
11. Review the authenticated frontend preview and active-theme presentation.
    Draft and private preview resolution is currently available to any
    authenticated account that knows the URL, not only an account with scoped
    `core.posts.read`; keep sensitive drafts in a controlled development
    environment.
12. Check the candidate permalink. Stop if it redirects unexpectedly, returns a
    404, resolves to another entity, or is shadowed by a configured Core,
    collection, plugin, authentication, physical, or reserved route. The stock
    Article editor checks post-slug duplication but not every route family.
13. Publish or schedule only after review.

The browser editor API (`window.JyavaniEditor`) edits the draft buffer only. It
does not grant authorization or bypass server-side validation and persistence.

## Multilingual Publication

Jyavani Core distinguishes the dashboard UI language from the default content
language, but Core alone does not create translated Articles.

When a compatible Content Translation package is installed, active, and its
current documentation confirms this model:

- the default content locale is the canonical source;
- canonical content remains one Core `posts` row;
- alternate locales are companion translation records for that stable post ID;
- translation status, slug, title, body, and SEO description are independent;
- alternate URLs normally use `/{locale}/{localized-slug}/`;
- localized canonical URLs, collections, categories, media metadata, sitemaps,
  and `hreflang` are plugin-owned behavior.

For three-language publication:

1. Confirm the configured default content locale. Do not assume it is English.
2. Confirm the two alternate locales are enabled.
3. Confirm the actor has locale-edit and publish grants.
4. Prepare the same factual structure for every locale.
5. Preserve protected product, institution, and brand names.
6. Use independently useful locale slugs. Transliterate non-ASCII slug letters
   where the site's editorial policy requires ASCII.
7. Keep names, dates, quantities, links, requirements, quotations, and outcomes
   factually aligned across locales.
8. Save translations through the plugin editor or its reviewed locked mutation
   path. Do not write plugin tables ad hoc.
9. Publish only complete translations with conflict-free locale slugs.
10. Verify localized title, `<html lang>`, description, canonical URL,
    `hreflang`, categories, media, collections, search, and sitemaps.

For the known compatible package, `ct_save_translation()` is a low-level plugin
helper. Its existence does not remove the need for authorization, slug
reservation, optimistic state, media, and route checks. Interactive or
concurrent integrations should use the installed plugin's documented
locked/editor workflow. A site-specific one-time importer must document how it
reproduces the required checks and transaction boundaries.

If localized featured media is required, use the plugin's localized-media
contract. Do not duplicate image files merely to translate alt text or captions.

## Automation Rules

There is no supported shortcut that consists only of copying an image and
inserting rows. That bypasses authorization, byte validation, hooks, audit,
lifecycle events, route conflicts, and cleanup.

A downstream one-time importer is acceptable only when its repository explicitly
defines the contract. At minimum it must:

1. refuse non-CLI execution;
2. accept an environment-specific project root;
3. bootstrap Core and active plugins;
4. default to a non-mutating dry-run and require `--apply`;
5. hash and validate exact source documents and prepared assets;
6. resolve author and categories by stable identities;
7. reject slug, route, media, hash, and destination conflicts;
8. sanitize and validate every content payload;
9. stage files privately and verify final bytes;
10. reauthorize and recheck mutable identities under locks;
11. use one transaction for related content state;
12. invoke required media, content, audit, translation, and lifecycle hooks;
13. publish files atomically;
14. roll back database state and remove only files created by that attempt;
15. print safe IDs, slugs, and hashes without credentials or private data;
16. reject reruns instead of silently overwriting editorial changes.

Because Core has no generic media-import CLI today, implementing a reusable CLI
uploader is a software-development task. It must reproduce the protocol in
`dashboard/admin/upload_image.php` and `cfg/helpers/media_helpers.php`; it must
not include the HTTP endpoint with forged `$_FILES` or use a raw copy/insert.

## Local Verification

Verify database and filesystem state:

- exactly one live canonical Article per source;
- correct type and status;
- correct author identity;
- intended categories assigned once;
- valid metadata JSON and expected description;
- correct featured media ID and URL;
- public media policy, MIME, extension, dimensions, bytes, hash, and path;
- expected translation rows only when the optional plugin is active;
- no unexpected managed routes;
- no duplicate featured image in body content.

Verify every public locale URL in a real browser:

- HTTP 200 for published representations;
- exact title and correct `<html lang>`;
- nonempty description;
- canonical URL;
- expected `hreflang` only when translation support is active;
- Open Graph and Twitter image;
- author and category links;
- featured image dimensions and nonempty alt text;
- body facts, dates, links, lists, tables, and quotations;
- complete body images and captions;
- Article and category collections contain the Article;
- no JavaScript errors, failed requests, or HTTP errors;
- no horizontal overflow, clipped title, distorted image, or obscured action;
- acceptable presentation at desktop and mobile widths.

Run relevant contracts. A useful generic baseline is:

```bash
php tests/content_route_contract.php
php tests/content_workflow_extension_contract.php
php tests/frontend_entity_view_contract.php
php tests/theme_multilingual_contract.php
php tests/media_extension_contract.php
php tests/core_behavior_contract.php
```

Run the optional plugin's own tests when it is installed. Also run any
downstream theme and publishing contracts.

## Production Promotion

Production content publication is separate from a source-code deployment.

After explicit approval:

1. Confirm the reviewed source, payload, script, and media hashes.
2. Stage any importer and assets in a private directory outside the public root.
3. Verify transferred hashes.
4. Create and verify a protected production database backup.
5. Record the current error-log byte offset without truncating the log.
6. Run a production dry-run that resolves production identities and conflicts.
7. Review the dry-run output.
8. Apply once.
9. Record production content and media IDs.
10. Verify database, files, all locale URLs, media responses, collections,
    metadata, desktop/mobile rendering, and only newly appended error-log bytes.
11. Remove private temporary importer files after successful verification.
12. Retain the rollback backup according to deployment policy.

Never publish production content by importing a development database. Never
expose a temporary importer through the web.

## Failure and Rollback

- A dry-run failure means no mutation should occur. Resolve the conflict; do not
  weaken validation.
- A failed transaction must remove only stages and final files created by that
  attempt.
- Never delete an existing conflicting post, category, media row, route, or file
  merely to make an importer pass.
- Do not rerun an importer after a successful commit. Updates require a separate
  optimistic, row-locked workflow.
- Treat the verified pre-publication database backup as a recovery source, not
  as an automatic rollback command. Normal rollback requires an
  operation-specific plan and an exact inventory of content and media created by
  the operation. A full database restore is allowed only through an explicitly
  coordinated maintenance/recovery procedure because it can revert unrelated
  production changes. Do not improvise broad deletes.

## Authoritative References

- Article schema: `schema/default.sql`
- Article creation: `dashboard/admin/posts/add.php`
- Article updates: `dashboard/admin/posts/save.php`
- Category creation/editing: `dashboard/admin/categories/`
- Media upload: `dashboard/admin/upload_image.php`
- Media policy and projection: `cfg/helpers/media_helpers.php`
- Media lifecycle: `cfg/helpers/asset_lifecycle.php`
- Resource lifecycle: `cfg/helpers/resource_lifecycle.php`
- Content sanitizer: `cfg/helpers/cms_content.php`
- Scheduling: `cfg/helpers/content_scheduler.php`
- Permalinks: `cfg/helpers/permalink_helpers.php`
- Canonical routes: `cfg/helpers/content_route_helpers.php`
- Category URLs: `cfg/helpers/collection_helpers.php`
- SEO output: `app/layout.php`
- Public Article controller: `app/controllers/PostController.php`
- Default Article template: `public/views/themes/default/main/single/post.php`
- Extension contracts: `cms.md`
- Repository architecture and policy: `AGENTS.md`

When implementation and this guide differ, inspect the current schema and
runtime implementation, then update this guide as part of the same reviewed
change.

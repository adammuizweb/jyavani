# Theme Authoring Guide for Jyavani CMS Customize

This document is a companion to `AGENTS.md` for theme developers who want to support the visual **Customize** editor (`admin/themes/customize`).

## Quick start

A theme that supports Customize needs three things:

1. A `theme.json` manifest with a `layout` block.
2. Template files that call `theme_zone_render_position()` with fallback HTML.
3. Optionally, `layout.defaults` gadgets that pre-fill the layout when the user clicks **Load Default Layout**.

## Distribution compatibility

Themes built specifically for this PHP distribution may add this atomic profile to `theme.json`:

```json
{
  "technology": {
    "schema": 1,
    "distribution_id": "org.jyavani.php",
    "implementation_id": "org.jyavani.php.themes",
    "api": "^1.0.0"
  }
}
```

Omitting `technology` preserves legacy PHP-theme compatibility. If the object is present, all four keys are required and Core validates them during Store discovery, installation, update, activation, assignment, entrypoint loading, and rendering. Do not copy this PHP profile into a package for another Jyavani distribution; implementation-specific packages are distributed separately even when they share design and product identity.

## Installed PHP source

Site Owners with `core.themes.manage` can inspect registered-theme PHP from **Theme Manager > Inspect / Edit Source**. Core edits existing PHP files only; it does not create, rename, or delete files and does not edit assets or `theme.json`. Default/system themes are read-only.

Every save is syntax-checked and atomically replaces the existing file after stale hash and physical identity checks. The displaced bytes become a private revision, and restore creates another undo revision. PHP lint is not a sandbox or security review: saved PHP executes as server-side code, while unsaved PHP is never executed or previewed. Export or fork local changes before a Store update because updates replace the complete theme and never merge or reapply local PHP.

## Context-aware frontend assets

Legacy themes need no changes: Core continues to load Anime, Quill public CSS, global fonts, and Swiper, and string entries in `styles` and `scripts` remain global. Modern themes can opt into a smaller context-specific payload.

Theme-owned files stay under `public/views/themes/{folder}/assets/`. The separate `public/static/assets/` namespace contains shared Core frontend dependencies, while `public/static/js/` contains stable Core application/editor scripts and must not be treated as default-theme source. Moving a Core public URL requires an explicit compatibility decision because plugin dependency IDs and external themes may consume it.

```json
{
  "core_assets": {
    "default": ["anime", "quill", "fonts", "swiper"],
    "contexts": {
      "main.homepage": []
    }
  },
  "styles": [
    "assets/css/style.css",
    {
      "src": "assets/css/blocks.css",
      "exclude_contexts": ["main.homepage"]
    }
  ],
  "scripts": [
    "assets/js/site.js",
    {
      "src": "assets/js/codeblocks.js",
      "contexts": ["single.*"]
    }
  ],
  "preloads": [
    {
      "href": "assets/img/hero-960.webp",
      "as": "image",
      "contexts": ["main.homepage"],
      "fetchpriority": "high",
      "imagesizes": "100vw",
      "imagesrcset": [
        {"href": "assets/img/hero-480.webp", "descriptor": "480w"},
        {"href": "assets/img/hero-960.webp", "descriptor": "960w"}
      ]
    }
  ]
}
```

- Valid Core dependency IDs are `anime`, `quill`, `fonts`, and `swiper`.
- A missing `core_assets` key preserves the legacy set. An empty list disables all four dependencies.
- The default system theme declares all four dependencies explicitly; changing that list requires testing every public slot that the theme can render.
- Core uses the union required by all relevant themes. A legacy theme without `core_assets` retains the full set, so themes that opt out completely should also use `"standalone": true`.
- `contexts` and `exclude_contexts` accept exact slot contexts or a trailing wildcard such as `single.*`.
- Theme CSS and JavaScript URLs receive a filesystem modification version automatically.
- Preload paths must resolve to files inside the declaring theme. Preloads intentionally use the original URL so they match image markup exactly.

## Minimal example

```json
{
  "folder": "starter",
  "name": "Starter Theme",
  "version": "1.0.0",
  "color_mode": "both",
  "layout": {
    "header": {
      "label": "Header",
      "columns": 3,
      "positions": {
        "logo":     { "label": "Logo" },
        "nav":      { "label": "Navigasi" },
        "controls": { "label": "Controller" }
      },
      "defaults": {
        "logo": { "type": "tz_html", "title": "", "config": { "html": "<a href='/'>Starter</a>" } },
        "nav":  { "type": "tz_nav_menu", "title": "", "config": { "menu": "primary" } }
      }
    },
    "footer": {
      "label": "Footer",
      "positions": {
        "copyright": { "label": "Copyright", "row": 1, "align": "center" }
      },
      "defaults": {
        "copyright": { "type": "tz_html", "title": "", "config": { "html": "&copy; 2026 Starter Theme" } }
      }
    }
  }
}
```

Template (`header.php`):

```php
<header class="site-header">
  <div class="header-row">
    <?php if (function_exists('theme_zone_has_position') && theme_zone_has_position($pdo, 'header', 'logo')): ?>
      <div class="header-logo"><?= theme_zone_render_position($pdo, 'header', 'logo') ?></div>
    <?php else: ?>
      <a href="/" class="header-logo">Starter</a>
    <?php endif; ?>

    <?php if (function_exists('theme_zone_has_position') && theme_zone_has_position($pdo, 'header', 'nav')): ?>
      <nav class="header-nav"><?= theme_zone_render_position($pdo, 'header', 'nav') ?></nav>
    <?php else: ?>
      <nav class="header-nav"><!-- fallback menu --></nav>
    <?php endif; ?>

    <?php if (function_exists('theme_zone_has_position') && theme_zone_has_position($pdo, 'header', 'controls')): ?>
      <div class="header-controls"><?= theme_zone_render_position($pdo, 'header', 'controls') ?></div>
    <?php else: ?>
      <div class="header-controls"><!-- fallback controls --></div>
    <?php endif; ?>
  </div>
</header>
```

## Zone and position naming conventions

| Zone | Typical positions | Where to render |
|------|-------------------|-----------------|
| `header` | `logo`, `nav`, `controls` | `header.php` |
| `footer` | `about`, `pages`, `social`, `copyright`, etc. | `footer.php` |
| `single.post` | `before_content`, `after_content` | `main/single/post.php` |
| `single.page` | `before_content`, `after_content` | `main/single/page.php` |
| `list.post` | `before_loop`, `after_loop` | `main/list/post.php` |
| `list.category` | `before_loop`, `after_loop` | `main/list/category.php` |
| `main.homepage` | `before`, `after` | `main/homepage.php` |
| `main.search` | `before_loop`, `after_loop` | `main/search.php` |
| `main.404` | `before`, `after` | `main/404.php` |

Zones and positions are fully flexible — these names are conventions only. The admin canvas is generated from whatever you declare in `theme.json`.

## Partial discovery

PHP files inside the theme's `main/` tree are automatically discovered as partials. A top-level file gets the slug `main.{filename}`; nested paths drop the `main` prefix and become dotted slugs, so `main/list/post.php` becomes `list.post`. Files starting with `_` are ignored.

When a partial is selected in Customize, the editor exposes positions from either:

1. `theme.json` → `layout.{partial-slug}.positions`, or
2. Default positions derived from the partial name (`before`/`after` for static pages, `before_loop`/`after_loop` for list pages).

Best practice: declare partial positions explicitly in `theme.json` so labels and rows are consistent.

Discovery helpers are `theme_zone_discover_partials(string $folder): array` and
`theme_zone_partial_positions(string $slug): array`.

## Rendering helpers

All helpers live in `cfg/helpers/theme_zones.php`.

```php
// True if the position has at least one active gadget.
theme_zone_has_position(PDO $pdo, string $zone, string $position, ?string $folder = null): bool

// Render all gadgets for a position as a single HTML string.
theme_zone_render_position(PDO $pdo, string $zone, string $position, ?string $folder = null): string

// Render an entire zone (all positions) grouped by row.
theme_zone_render(PDO $pdo, string $zone, ?string $folder = null): string
```

Use `theme_zone_has_position()` to decide whether to output fallback HTML.

## Date and time rendering

Use the configured site-time display helpers for human-readable theme output:

```php
app_display_date($post['created_at']);
app_display_time($post['created_at']);
app_display_datetime($post['created_at']);
```

`tz_post_meta` follows the same `date_format` and `time_format` settings. Custom date formats accept `d`, `j`, `m`, `n`, `F`, `M`, `Y`, `y`, `l`, and `D`; custom time formats accept `H`, `G`, `h`, `g`, `i`, `s`, `a`, `A`, `T`, and `P`. Spaces and `- . , / : ( )` are supported separators. Textual names follow the active locale when PHP Intl is available.

These settings are presentation-only. Do not apply them to database values, editor inputs, HTML `datetime` attributes, APIs, sitemaps, archive routing, or `%year%`/`%monthnum%`/`%day%` permalink tokens.

## Custom theme post hooks

Custom posts with `type = theme` can be rendered directly by slug or assigned to a
slot. The Core exposes generic hooks so extensions can adapt their data without
changing the assignment model or renderer.

```php
// Direct theme post, before variables, template rendering, and layout metadata.
apply_filters('theme_post_data', array $themePost, ?PDO $pdo): array

// Custom theme post assigned to a slot, before render_custom_post_template().
apply_filters('theme_slot_post_data', array $themePost, string $slotKey, ?PDO $pdo, array $context): array

// Theme editor, after Theme Settings and before the CodeMirror content editor.
do_action('theme_editor_before_content', array $themePost, PDO $pdo): void
```

Filters must return a post array. A slot filter must only adapt the assigned theme
post; it must not replace page-level metadata for the request. This keeps direct
theme pages, assigned partials, preview tools, localization, and future extensions
independent from one another.

## Public page cache

The optional, single-host cache works with Core alone. See [server setup](SERVER_SETUP.md#cache-halaman-publik) for enabling it, CLI maintenance and rollback. The database remains authoritative. Core stores the finished public HTML and separate JSON metadata under private `cfg/var/public-cache/`. A public image alias can instead store a validated file mapping; the file must still exist with the expected ETag and public visibility, disk and scope.

After access gates and security headers, an eligible `GET` or `HEAD` may finish **before PDO, sessions, plugins or theme code**. Only a successful anonymous `GET` can create a new entry. Cache keys distinguish canonical paths, including locale prefixes, on one configured origin. Cookies, authorization, query strings, noncanonical paths, custom dashboard/login/registration prefixes, private routes, previews, development lock, archive mode and debug mode bypass the cache. The HTML checks reject incomplete output, private response headers and common token/form markers. They cannot detect arbitrary personalization.

### Extension contract

Only declare compatibility after reviewing all public output, write paths and required per-request side effects. The page must be interchangeable across anonymous visitors regardless of IP, browser, headers or location. A render-time veto **cannot** inspect an existing hit. Never serve two variants at the same eligible path. Exclude the entire path, move variations to separate URLs or use an independently authorized live component.

```php
// In the plugin bootstrap, after auditing this exact plugin.
add_filter('public_cache_compatible', static function (array $plugins): array {
    $plugins[] = 'example-catalog'; // installed plugin slug
    return $plugins;
});

// While rendering a public item:
if (function_exists('jy_cache_add_dependency')) {
    jy_cache_add_dependency('catalog:item:' . (int)$itemId);
    jy_cache_limit_ttl(900);
}

// After authorization, BEFORE the first write, including in CLI jobs:
if (function_exists('jy_cache_invalidate')) {
    jy_cache_invalidate('catalog:item:' . (int)$itemId, 'collection');
}
```

- Use stable tags on **every** dependent output, including translations and embedded widgets. Up to 128 distinct tags per render, each 1–128 characters, starting with a letter and then letters, digits, `:`, `.`, `_` or `-`. `jy_cache_content($post)` checks status, deletion and `meta.cache_disabled` and tags the post. `jy_cache_disable()` vetoes the entire render. TTL limits only shorten freshness, not the configured outage grace.
- Call `jy_cache_invalidate()` without arguments if access, routes or unknown dependencies could change. Invalidation revokes both fresh and stale copies; it does not eagerly rebuild them. Let failures abort the write. A shared writer lock lasts until request/process exit, and a changed revision rejects late publication. Use short-lived CLI processes. Rollbacks may cause extra misses. Core also fences general dashboard mutations conservatively.
- `public_cache_allowed($allowed, $path, $pdo)` must return strict `true` to permit storage. Preserve earlier vetoes. `public_cache_warm_paths($paths, $stage, $rows, $pdo)` may append local clean paths for the current discovery batch (`roots`, `posts`, `categories`, `routes`). No redirect following or cross-origin warming.
- `jy_cache_fragment($liveHtml, $publicPlaceholder)` replaces exact markup **only in the saved copy**. Use unique markup, at most 20 registrations, and placeholders containing no personal data or submission credentials. The live endpoint must check access and current publication independently, send `no-store`, issue fresh tokens, and handle outages. For signed handles, bind the canonical path, locale, resource and `jy_cache_fragment_generation()`; verify against `jy_cache_fragment_generation(false)` on the endpoint and reject null or mismatched generations. Any invalidation retires fragment-bearing entries.
- Call `jy_cache_media_alias($pdo, $row)` only after validating a public alias and its target. Revoke mappings before alias, storage or access changes. Direct external SQL/file changes require explicit operational invalidation.

`public_cache_invalidated($event)` notifies loaded observers after local revocation, outside the cache state lock. Schema 1 has `reason` (`configuration` or `invalidation`), `all` (boolean), `tags` (empty for a global reset), `enabled` and an opaque `generation`. All fragment handles expire even on a targeted change. Notifications can precede the database commit and may repeat or be followed by rollback. Only record pending work here; do not rebuild, perform network calls, take transaction ownership or recursively invalidate. Listener failures cannot undo local revocation. The offline CLI purge does not load plugins. A worker can compare `jy_cache_fragment_generation(false)` with its last observed generation and discard cached data on a mismatch or null.

`frontend_entity_viewed` and other render-time PHP hooks do not fire on `HIT` or `STALE`. Use consent-aware client-side reporting or access logs for those requests. Cached counters and lists are snapshots; live submissions still require their backend.

## Frontend entity view hook

Core emits one synchronous action after a public entity and its canonical route
have resolved, but before template rendering:

```php
do_action('frontend_entity_viewed', array $entity, array $context, PDO $pdo): void
```

The entity contains `kind` (`post` or `category`), `type` (`article`, `page`,
`theme`, or `category`), and a positive integer `id`. Schema-1 context contains
`route`, `status` (`published`), `is_public` (`true`), nullable root-relative
`canonical_url`, positive `page` (`1` for singles), and `request_method`.
Current routes are `single.post`, `single.page`, `single.theme`, and
`list.category`, the canonical Core slot for a resolved category collection.

The action is not emitted for redirects, 404s, previews, unpublished or deleted
content, collection index rows, or Article/Page list items. It is fail-fast like
`do_action()`; listeners must not render output and should keep request work
bounded.

### Single content output (2.4.1)

Register `frontend_before_content` and `frontend_after_content` actions with the same `($entity, $context, $pdo)` arguments as `frontend_entity_viewed`. Echo escaped HTML. The layout calls each once around the complete main content template inside the main column of a published Article, Page or direct Theme Content GET. These are not body filters: a template may include its own title, metadata and zones. Lists, embedded slots and Core previews do not dispatch these actions. Listener exceptions discard that listener's output and veto cache publication. The hooks do not authorize subsequent requests.

```php
add_action('frontend_after_content', static function (array $entity, array $context, PDO $pdo): void {
    echo '<div data-public-item="' . (int)$entity['id'] . '"></div>';
});
```

Cache hits replay the HTML without executing PHP. For live components, output a public placeholder and fetch data and submission tokens separately, rechecking access on each request.

## Content workflow hooks

Plugins that maintain article- or page-owned companion rows can join Core's
transaction before a source mutation commits:

```php
do_action('admin_post_before_add_commit', int $postId, PDO $pdo, array $input): void
do_action('admin_post_before_edit_commit', int $postId, PDO $pdo, array $input): void
do_action('admin_posts_bulk_before_mutation', string $action, array $lockedPosts, PDO $pdo, array $input): void
do_action('admin_page_before_add_commit', int $postId, PDO $pdo, array $input): void
do_action('admin_page_before_edit_commit', int $postId, PDO $pdo, array $input): void
do_action('admin_pages_bulk_before_mutation', string $action, array $lockedPages, PDO $pdo, array $input): void
do_action('admin_theme_before_add_commit', int $postId, PDO $pdo, array $input): void
do_action('admin_theme_before_edit_commit', int $postId, PDO $pdo, array $input): void
do_action('admin_themes_bulk_before_mutation', string $action, array $lockedThemes, PDO $pdo, array $input): void
```

These actions execute after Core has normalized their input and locked the
permissions and resource rows needed by that mutation, but before the transaction
commits or performs the selected bulk mutation. A listener may write companion
state or throw; thrown errors propagate so Core rolls back the whole transaction.
Listeners must not commit, roll back, or start another transaction, and must
preserve Core's global-first lock order.

Article, Page and Theme Content add/edit pre-commit actions include the final `created_at`
and `updated_at` in `$input` (site-local SQL strings). Use these normalized
values for companion rows rather than reading the request's date controls.

Theme Content uses `core.theme_content.publish` for non-draft edits, publishing,
scheduling and status changes. Migration 040 copies existing update scopes, with
an own-scope fallback for create-only roles. Owner transfers and manual dates
require `core.theme_content.change_owner` and `core.theme_content.change_dates`;
these start with administrator grants. The existing Site Owner restriction on
executable reference navigation still applies.

For localized Article/Page lists, `post_list_date_alias` receives `('', $context)`.
Return a single join alias from `post_list_join` with at most one row per post and
`created_at` and `updated_at` columns. Display, sort, date filters, counts and
pagination then share those dates, falling back to the source when absent.

After a stored Article status crosses from `draft` or `private` to `published`,
or a new Article is created as `published`, Core emits one post-commit event:

```php
do_action('content_status_published', array $event, PDO $pdo): void
```

The exact schema-1 event contains `event_id`, `occurred_at`, `content_type`
(`article`), `content_id`, nullable `actor_id`, `source`, nullable
`previous_status`, and the resulting `status_revision`. Direct creation uses a
null previous status; scheduler publication uses a null actor. Core emits the
same contract for editor, bulk, status Undo, and scheduled publication paths.
Saving an already-published Article and restoring a published Article from trash
do not represent a status edge and do not emit it.

Observers run independently only after the Core transaction commits. Exceptions
are logged, later observers still run, and Core rolls back a transaction left
open by an observer before invoking the next one. Delivery is best-effort within
the publishing process; extensions that require durable external delivery must
claim the event in their own ledger or outbox. An observer failure never changes
the successful publication result.

## Action audit events

Core records successful Article and Page dashboard actions in the append-only
`audit_events` stream. Plugins can join the same stream with
`audit_log_record()` when they make a user-visible persistent change. The API
requires a caller-owned transaction, never changes transaction ownership, and
throws when validation or persistence fails so the resource mutation and its
audit evidence commit or roll back together. The Site Owner can disable
dashboard-user action recording from **Settings > Audit Log > Logging settings**;
in that state an otherwise valid actor-bearing call returns `0` without writing.

Scheduled Article and Page publication is recorded by Core with the `System`
actor and `core.scheduler` source in the same transaction as publication.

```php
$pdo->beginTransaction();
try {
    // Lock, authorize, and mutate the plugin-owned resource first.
    $operationId = audit_log_operation_id();
    audit_log_record($pdo, [
        'provider' => 'quiz',
        'event_key' => 'attempt.score_changed',
        'actor_user_id' => $userId,
        'resource_type' => 'quiz_attempt',
        'resource_id' => (string)$attemptId,
        'resource_label' => $attemptLabel,
        'source' => 'plugin.quiz',
        'operation_id' => $operationId,
        'changes' => audit_log_changes(
            ['score' => $oldScore],
            ['score' => $newScore]
        ),
        'metadata' => [],
    ]);
    $pdo->commit();
} catch (Throwable $error) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    throw $error;
}
```

Use one operation ID for every resource changed by one bounded bulk request.
Provider, event, resource, and source names use lowercase letters, numbers,
dots, underscores, and hyphens. Do not pass `$_POST`, cookies, headers, session
data, credentials, or full editor bodies. Audit JSON is recursively bounded;
credential-like keys are redacted, and `audit_log_changes()` accepts an array
of additional fields to redact. Core records only the validated dashboard route
and URL path, never the query string, trusts only the direct peer address, and
stores only a SHA-256 user-agent hash. Authenticated browser events also carry
a session correlation ID derived from a private random application-session key.
The correlation ID is not the PHP session ID or cookie and cannot authenticate
a request. It remains stable when PHP rotates its transport session ID; System
and CLI events have no session correlation ID.

This is an action audit contract, not page-view analytics. Opening a plugin
screen is not a semantic mutation. A plugin must emit events such as
`attempt.deleted` or `attempt.score_changed` only after the corresponding
authorized database change succeeds.

### Choosing an audit boundary

The [Core action matrix](docs/audit-coverage.md) maps entry points, exceptions
and test evidence. Plugins own their semantic events: authorize, lock, mutate,
then compare explicit projections of the old and persisted state. If
`audit_log_changes()` returns `[]`, skip the write. Share one operation ID
across affected items and use a stable provider and source. Never pass raw
request or lifecycle snapshots. For a background job use a null actor and
identify the worker in `source`. No new plugin dependency is required.

`audit_transaction($pdo, $write)` can wrap an otherwise autocommit write. It
propagates exceptions and only commits or rolls back transactions it opened.
An enclosing caller must roll back on failure. For already published files,
`audit_published($pdo, $record)` opens an independent transaction and returns
false with a generic diagnostic on failure; do not retry publication. The
`audit_mutation_fields()` projections are Core-owned, not a plugin registry.

## Access logging

Access logging is a separate, higher-volume stream in `access_events`. The Site
Owner controls dashboard navigation logging and 30/90/180/365-day retention
from **Settings > Audit Log > Logging settings**. Dashboard action recording
defaults to on to preserve the existing audit contract; navigation recording
defaults to off.

Core records only successful authenticated top-level dashboard `GET` document
renders after authorization and complete route rendering. AJAX, polling, iframe,
prefetch, asset, redirect, error, API, and file-stream requests are excluded.
Query strings and form data are never stored. Core uses only the direct peer IP
address and stores a bounded readable user-agent value for Site Owner review,
alongside a SHA-256 hash retained for internal correlation. Recorder failures
are logged server-side and never replace or break an otherwise successful page
response. Authenticated access events use the same privacy-safe session
correlation ID as action events, allowing activity by one account to be grouped
by login session without exposing the session credential.
Core does not record public page views; public analytics belong to a dedicated
analytics extension.

Access retention does not delete action audit events. Expired access rows are
pruned in bounded batches after settings changes and periodically as new access
events arrive, even when navigation recording is disabled. Deployments may also run
`php tools/prune-access-log.php` from a daily cron job for deterministic cleanup.

Plugins that store an aggregate `posts.status` may expose the content source
status to the editor and its locked permission check through:

```php
apply_filters('admin_post_editor_status', string $status, array $post, PDO $pdo): string
apply_filters('admin_page_editor_status', string $status, array $post, PDO $pdo): string
```

The result must be `draft`, `published`, or `private`. Invalid locked results fail
the save operation. Scheduling remains compatible with that contract: Core stores
a scheduled Article, Page, or Theme Content row as `draft` with `publish_at_utc`, exposes `scheduled` only
as a dashboard/editor status, and passes normalized mutation payloads. Locked
Article/Page bulk rows preserve the extension-filtered source value in `status`,
expose the database value as `stored_status`, and expose the scheduling-aware UI
value as `editor_status`.

New schedules are opt-in through the autoloaded `content_scheduling_enabled`
setting. When disabled, Core omits Scheduled and Publish At from add/edit forms
and rejects a forged `scheduled` mutation. Existing queued rows remain visible
and the worker may finish them so disabling the editor control cannot strand
already accepted work.

The CLI worker locks each due row and first runs a fail-fast transactional action:

```php
do_action('content_scheduler_before_publish', array $item, PDO $pdo): void
```

Listeners may atomically update companion workflow state or throw to leave the
item scheduled for retry. They must not commit, roll back, or start another
transaction. After the Core publication commits, the worker runs this observer
independently:

```php
do_action('content_scheduler_published', array $item, PDO $pdo): void
```

`$item` contains `id`, `type`, `title`, and the intended `publish_at_utc`. Listener
failures are logged after publication and do not stop later listeners. Production
must run `php tools/publish-scheduled.php` once per minute as documented in
`SERVER_SETUP.md`.

For scheduled Articles, Core dispatches `content_status_published` first. The
legacy scheduler observer remains available for Article, Page, and Theme Content
integrations that need the complete scheduled item.

Site-owned constraints can also add validation errors before
Site Settings are persisted:

```php
apply_filters(
    'site_settings_validation_errors',
    list<string> $errors,
    PDO $pdo,
    array $input,
    array $context
): list<string>
```

Validation is monotonic: Core preserves every existing error and only accepts
additional string errors from filters.

Extensions can render companion controls directly below the Core Post and Page
list path fields inside the same Site Settings section:

```php
do_action('site_settings_after_collection_paths', PDO $pdo, array $input): void
```

The controls participate in the encompassing Site Settings form. Extensions
remain responsible for authorization, validation, persistence, and safe
redisplay of submitted values.

Dashboard article, page, and Theme Template lists expose `post_list_join` to
both count and row queries. Plugins may align localized filters through the
status and search filters; Theme Template rows additionally expose a final
representation filter:

```php
apply_filters('post_list_status_expression', string $expression, array $context): string
apply_filters('post_list_search_condition', string $condition, array $context): string
apply_filters('post_list_rows', list<array> $rows, array $context): list<array>
```

Expressions may use aliases contributed by `post_list_join`; malformed values
containing statement separators are ignored. The status expression controls the
displayed row status and edit/bulk authorization as well as status filtering.

The same lists and the Category list expose one shared action in the list
header, before Core create and trash actions:

```php
do_action('admin_content_list_filters', array $context, PDO $pdo): void
```

Context schema 1 contains `type` (`article`, `page`, `theme`, or `category`),
`actor_id`, `page`, `filter_form_id`, and `search`. Content contexts also expose
`status`; Category context exposes `parent_id` and `author_id`. The action is
outside both the GET filter form and POST bulk form. Form-associated controls
must use `filter_form_id` to remain part of the list's GET submission.
Extensions own their rendered controls and must use bounded scalar query values,
escape markup, and independently enforce read and mutation permissions.
Submitted controls are retained by Core pagination and row `return_to` URLs.
Category identity, hierarchy, canonical filtering, and mutation authorization
remain Core-owned.

Published Article, Page, and Theme Content rows also expose validated
non-destructive actions between Core Edit/View and Delete:

```php
apply_filters(
    'admin_content_row_actions',
    list<array> $items,
    array $row,
    array $context,
    PDO $pdo
): list<array>
```

Each item is `['key' => string, 'label' => string, 'url' => string, 'title' =>
string, 'icon' => optional string]`. An icon names a bounded Core Lucide icon;
Core renders the trusted asset and ignores descriptors with malformed icon names.
Keys must be unique lowercase tokens and URLs must target a valid dashboard
`?page=...` route below the runtime `ADMIN_BASE_PATH`; Core escapes all rendered
values and ignores malformed items. On narrow screens, Core presents every row
action consistently with its icon above its centered label. Context schema 1 contains
`content_type` (`article`, `page`, or `theme`), `actor_id`, normalized `status`,
`is_public`, validated root-relative same-site `public_url`, `return_to`,
`can_update`, and `can_delete`. Extensions must independently require their own permission and
should not create public-URL actions when `is_public` is false.

The same lists and Categories expose a presentation-only filter for the Core
Edit link:

```php
apply_filters('admin_content_core_edit_action_visible', true, array $row, array $context, PDO $pdo): bool
```

Returning strict `false` hides only the canonical Edit link for that row. It
does not revoke access to the editor, grant access to another action, or hide a
read-only View link. Context schema 1 contains `content_type` (`article`,
`page`, `theme`, or `category`), `actor_id`, `return_to`, and `can_update`.

Category administration remains canonical and owner-scoped. Extensions may
adapt display fields and row actions without replacing category identity or
hierarchy:

```php
apply_filters('admin_category_list_rows', list<array> $categories, array $context, PDO $pdo): list<array>
do_action('admin_category_row_actions', array $category, array $context, PDO $pdo): void
do_action('admin_category_before_add_commit', int $categoryId, PDO $pdo, array $input): void
do_action('admin_category_before_edit_commit', int $categoryId, PDO $pdo, array $input): void
do_action('admin_category_before_trash_commit', int $categoryId, PDO $pdo): void
do_action('admin_category_before_restore_commit', int $categoryId, PDO $pdo): void
do_action('admin_category_before_purge_commit', int $categoryId, array $category, PDO $pdo): void
```

List filters may alter `name` and `description` or provide a safe root-relative
`display_url`; Core retains canonical IDs, slugs, parents, owners, and mutation
permissions. Lifecycle actions run for both single and bulk mutations. Pre-commit
listener errors roll back the complete Core mutation.

Default sitemap SQL can be restricted through:

```php
apply_filters(
    'sitemap_query_clauses',
    array $clauses, // ['where' => list<string>, 'params' => array<string,int|string>]
    PDO $pdo,
    array $context // type and table_alias ('p')
): array
```

The same clauses are applied to sitemap counts and rows. Parameter names must be
plugin-namespaced and may not replace Core bindings. Malformed output is ignored
as a complete value; filters must return the complete `where`/`params` structure.

`/sitemap.xml` always includes `/content_list.xml`. That fixed sitemap is a valid
`urlset` containing the enabled Post list and Page list landing URLs configured
in Site Settings, independently of whether either collection currently has any
items. Collection landing URLs are not repeated in paginated item sitemaps.
Extensions may alter the complete entry list through:

```php
apply_filters(
    'sitemap_content_list_entries',
    array $entries, // list of ['loc' => absolute same-origin URL]
    PDO $pdo,
    string $domain
): array
```

A non-array result preserves Core defaults. Core inspects and emits at most
50,000 entries, accepts only string `loc` values up to 2,048 bytes using absolute
same-origin HTTP(S) URLs, and rejects credentials, fragments, control bytes, and
malformed XML text. Canonically equivalent URLs are emitted once and all output
is XML-escaped. `/content_list.xml` is an exact Core-owned and content-reserved
route; extensions and canonical content paths cannot claim it.

## Active theme entry point

An installed theme may provide `theme.php` at its root. Core resolves that fixed
filename inside the active theme's validated directory and loads it once per
request after active plugins. Public requests load it before frontend `init`;
dashboard requests load it only after authentication, `core.dashboard.access`,
and admin-locale setup. Theme installation itself still performs no theme-owned
schema migration or arbitrary manifest command.

The entry point is intended for request-local registration only: Theme Sections,
custom theme slots, Theme Zone gadget filters, and related hooks. It receives
`$pdo`, `$theme_folder`, and `$theme_root`. It must not emit output or write
persistent setup data. Core discards accidental output. If loading throws, Core
logs the failure, restores its supported hook/section/slot registries, and
continues without that theme's registrations.

```php
<?php
register_theme_section('home.hero', [
    'label' => __('Hero'),
    'description' => __('Homepage introduction.'),
    'repeatable' => false,
]);

add_filter('theme_zone_widget_types', function (array $types): array {
    $types['tz_notice'] = [
        'label' => __('Notice'),
        'desc' => __('Theme-owned notice block.'),
        'default_config' => ['message' => ''],
    ];
    return $types;
});
```

Only the active theme is executed. Themes remain trusted PHP packages because
their selected templates already execute on the frontend; the dashboard does
not load this code before authorization.

### Canonical homepage composition

First-party themes expose each substantial homepage block as a reusable Theme
Section instead of keeping visual blocks and queries in one monolithic
`main/homepage.php`. The canonical structure is:

```text
theme.php
main/homepage.php
partials/shortcodes/section/
├── _home.php
├── home.hero.php
└── home.latest.php
```

- `theme.php` registers semantic `home.*` definitions. Homepage blocks are
  normally non-repeatable.
- `_home.php` owns request-cached non-Preset queries, shared derived data, and
  narrowly namespaced rendering helpers. Reusable post-list queries and their
  selected Collection Layout belong in Shortcode Presets. The helper must work
  when a section is rendered before the homepage and when no PDO connection is
  available.
- Each public renderer owns one complete semantic block and can be rendered in
  isolation by the section editor or `[[widget:theme_section name="home.hero"]]`.
- `main/homepage.php` only composes `render_theme_section()` calls, empty-state
  decisions, and declared Theme Zone positions in their visual order.
- Theme Zones remain user-managed insertion points around reusable sections;
  they are not a substitute for the sections themselves.

Theme authors can edit registered files at
`?page=admin/shortcodes/index&tab=layouts&scope=section`. Extraction must retain
the previous design, localization, URL/media helpers, Customizer behavior,
empty states, and Theme Zone ordering. No plugin or database migration is
required.

For a reusable post list, the Preset database record owns the persisted query
and selects one global or active-theme-owned Collection Layout. A Theme Section
owns only its semantic wrapper by default and calls
`render_shortcode_preset($pdo, $preset, [], $context)`. Trusted PHP may use the
API's bounded request-local overrides for an intentional context; those values
do not mutate or transfer ownership of the saved Preset. Use separate Presets
when variants need independent management. A sidebar **Published Preset** item
stores only a published Preset slug and follows
`sidebar item -> Preset -> Collection Layout`; it is visible only when the
active theme renders that sidebar zone.

## Theme slot context hook

Plugins can augment the prepared context for every available theme slot at the
central `render_slot()` boundary:

```php
apply_filters(
    'theme_slot_context',
    array $context,
    string $slotKey,
    ?string $folder,
    ?PDO $pdo
): array
```

The filter runs exactly once per rendered slot, including `header` and
`main.homepage`, after Core resolves an available render target and before it
renders the theme file or assigned custom theme post. `$folder` is the selected
theme folder for a theme file and `null` for a custom theme post. Add
plugin-namespaced context keys and return the complete context array.

The context array is passed to each filter callback by value. If the chain throws
or returns a non-array value, Core discards the returned array and continues with
the pre-filter array value. This is not a deep transactional rollback: objects
inside both arrays remain shared references, and Core cannot undo object mutation
or other callback side effects. Plugins must treat nested objects as immutable if
they require value fallback to remain unchanged.

After filtering, Core overwrites the reserved `pdo`, `__jy_theme_folder`,
`__jy_theme_source_folder`, and `__jy_slot_key` keys with canonical values before
either renderer runs. For custom theme posts, both folder values are `null`;
`__jy_slot_key` and `pdo` still identify the current render. For fallback theme
files, `__jy_theme_folder` and the `$folder` filter argument identify the selected
theme, while `__jy_theme_source_folder` identifies the theme that supplies the
actual fallback file. Caller or plugin values cannot spoof these reserved values.

Normal public and dashboard requests already hold the request-lifetime shared
theme lifecycle reader while this filter and the template execute. The hook does
not acquire, release, or upgrade lifecycle locks.

## Theme operation hooks

Core uses a shared-reader/exclusive-writer contract for installed executable trees. Every normal public or dashboard request takes a shared reader on `0-theme-lifecycle` after the theme lock helper loads and holds it until shutdown, covering plugin bootstrap/routes and theme rendering. Install and update writers release their own request reader, acquire `0-theme-lifecycle` exclusively before exact folder locks, and revalidate state after acquisition. The shared lock is never upgraded in place, and same-request exclusive re-entry still fails fast. Update extensions contribute schema-1 issues through `theme_update_preflight($state, $folder, $cachedUpdate, $completeInstalledManifest, $pdo)`. An issue has a bounded ID, label/message, literal `blocking` and `resolved` flags, and optional state token, choices, safe relative links, and scalar details. Core, not listeners, computes whether the update is allowed and reruns the filter under the lock immediately before mutation.

Theme Manager deletion exposes `theme_delete_preflight($state, $themeRow, $completePhysicalManifest, $context, $pdo)` after the exact registered row is locked and before assignments or theme records change. State is exactly `['allowed' => bool, 'message' => string]`. A denial cannot be reversed or replaced by later listeners; malformed output, listener exceptions, and transaction-ownership changes fail closed. The schema-1 context identifies the operation, actor, Theme Manager source, and physical-file deletion request. Extensions should use this hook to protect externally managed themes while keeping their check read-only and bounded.

Locks are shared by a trusted deployment group: `theme-operation-locks` is setgid mode `02770`, lock files are `0660`, and every cooperating PHP/CLI worker must run with that group. Successful operations emit `theme_install_completed($folder, $completeManifest)` or `theme_update_completed($folder, $oldVersion, $newVersion, $completeManifest)` while still locked. Installed-theme cards emit `theme_manager_theme_actions($themeRow, $completePhysicalManifest, $context)`. The installed PHP Source Editor emits `theme_source_editor_actions($themeRow, $context, $pdo)` for owner-labelled navigation and `theme_source_editor_context($themeRow, $context, $pdo)` beneath the selected file heading; both receive selected-file identity and bounded exact slot keys. Extensions must escape every label, URL, and contextual value in their trusted HTML output and authorize their own destination routes. Context panels are limited to text and dashboard-local links; Core discards output containing form controls so save and revision controls remain Core-only. These observers use isolated dispatch, so one failing listener is logged without suppressing later listeners.

Theme Customize emits isolated `theme_customize_actions($themeRow, $context, $pdo)` output above its canvas and `theme_zone_item_summary($item, $context, $pdo)` below each gadget editor. Persistent summary output is limited to escaped text and dashboard-local links; Core discards output containing form controls so it cannot corrupt the surrounding gadget save form. The existing isolated `theme_zone_item_editor_actions` hook remains available inside an expanded gadget and receives `summary_available` so extensions can avoid duplicate controls. Customize contexts identify the authorized actor, exact registered theme or gadget, surface, and a dashboard-local return URL; extensions still own destination authorization and output escaping.

Theme Assign exposes one contextual Edit action for each slot choice. Registered-theme actions consume the exact canonical slot template and opaque ID returned by `ThemeSourceService::inventory()`; an absent file has no fabricated fallback link. Custom Theme Template actions use the existing post editor with an integer ID and validated return URL. Visible selects synchronize one canonical hidden assignment value, and the sticky action bar reflects whether those values differ from their loaded baseline.

Package updates publish without optional runtime extensions or platform-specific calls. Under the global exclusive lock, Core moves the exact old tree to a unique same-parent `.package-publication-recovery-*` path, moves the complete stage into place, and verifies old and new identities. The retained old path supports exact rollback through the same guarded two-rename strategy and is deleted only after post-publication work succeeds. If a process is killed between renames, the known-good old tree may remain at that named path while the target is absent. The next operation detects the residual and fails closed without deleting it; manual inspection and restoration are required. Shared readers prevent cooperating requests from observing the ordinary two-rename gap.

Plugin deactivation and deletion/uninstall expose `plugin_state_change_preflight($state, $name, $operation)`. The state contains only a literal boolean `allowed` and a bounded safe `message`; malformed output and listener exceptions deny the operation. Single and bulk Plugin Manager operations call the same central plugin functions and cannot bypass this filter.

Sidebar zones participate in the generic resource lifecycle through the `sidebar_item` and `sidebar_zone` providers. Explicit item deletion, rows omitted by a zone save, and child cleanup during zone deletion all emit fail-fast `delete` snapshots while Core owns the transaction and locked rows. Zone deletion emits child-item lifecycle work before the zone event; any listener exception rolls the complete mutation back.

## Plugin dashboard navigation icons

Plugin navigation remains declarative and route-authorized. Each `admin.nav[]`
item may set `icon` to a bounded Core Lucide name used as a fallback. A custom
`icon_asset` must be a safe relative SVG, PNG, WebP, or AVIF destination under
`static/plugins/{plugin-name}/` and must exactly match a destination declared by
the same manifest in `static.copy[]`:

```json
{
  "admin": {
    "nav": [{
      "label": "Example",
      "page": "admin/tools/example",
      "parent": "tools",
      "icon": "zap",
      "icon_asset": "static/plugins/example/sidebar.svg"
    }]
  },
  "static": {
    "copy": [{
      "from": "assets/sidebar.svg",
      "to": "static/plugins/example/sidebar.svg"
    }]
  }
}
```

Core derives the public URL, appends the plugin version as a cache key, verifies
the published file at render time, and falls back to `icon` when the asset is
missing. It renders plugin-owned artwork as a CSS mask so dashboard state colors
remain consistent; plugin SVG bytes are never inserted as trusted inline markup.
Arbitrary external, data, Core-owned, cross-plugin, executable, query-bearing,
fragment-bearing, absolute, and traversal paths are invalid. The top-level
`plugin.json.icon` remains separate package/Plugin Manager artwork. All copied
icons are immutable package assets covered by Store release hashes, Site Health,
atomic update rollback, and uninstall cleanup.

## Plugin database migrations

Plugin packages may contain a top-level `migrations/` directory. Core accepts only safe regular files named `{exactly four positive digits}-{slug}.sql` or `.php`, orders them numerically, and records each completed file in `plugin_migrations` with its exact plugin name, filename, SHA-256 checksum, and applying plugin version. Applied files must be the complete discovered prefix: a missing, changed, or newly backfilled historical file fails preflight. Core preserves each original ledger checksum while allowing only an otherwise identical whole-file LF/CRLF checkout conversion; mixed line endings, lone carriage returns, and content changes fail closed. Gaps are allowed but permanently consume lower sequence positions once a later file is applied. No migration path, callback, SQL, or command is accepted from `plugin.json`.

SQL migrations are split into ordinary statements without PDO multi-statement mode. To make parsing independent of MySQL `sql_mode`, Core lexically rejects raw backslashes and executable/version-comment or optimizer-hint tokens anywhere in the file, including literals and otherwise inert comments. It also rejects `DELIMITER`, every `SET` statement, transaction/XA control, table locks, and `USE`. PHP migrations must return a `Closure(PDO $pdo): void`; a static closure is recommended but not required. The runner rejects caller-owned transactions and MySQL connections with autocommit disabled. After execution it re-discovers and rehashes the complete migration tree. Immediately before ledger insertion it verifies that no transaction is open and both PDO autocommit and MySQL `@@SESSION.autocommit` remain enabled; leaked state is restored before the file fails. MySQL and MariaDB DDL may commit implicitly, so all migrations must be replay-safe and forward-compatible. A failed file is not tracked, later files do not run, and database effects may survive.

Install, update, and activation run migrations only while Core holds the global exclusive lifecycle lock and the exact plugin lock. Fresh installs are published disabled before migration. Updates validate staged history before publication, retain the exact old file tree during migration, and temporarily disable an enabled plugin when pending migrations exist. Install and update revalidate the complete history after every `install.sh` run. Update reactivation failure restores both the exact old plugin tree and old declared static assets. Any failure after migration starts leaves the plugin inactive even if old files are restored; a successful operation restores its prior enabled state.

Keep-data deletion preserves the ledger because schema/data remain. Complete uninstall first checks for publication recovery artifacts, then requires the plugin to be active and recorded as successfully loaded by `plugin_load_active()` in the current request. This proves that cleanup registered through the existing `plugin_uninstall` hook API is present; a disabled or not-yet-loaded plugin fails before ledger, database, or file mutation with instructions to activate first or keep data. Core then makes the plugin inactive, clears its ledger while both lifecycle locks are held, and executes every registered cleanup hook in isolation. It verifies and, where possible, recovers transaction and MySQL/PDO autocommit state after every callback and again before deletion. A plugin with no cleanup hooks may still complete uninstall. Any callback failure leaves files installed and inactive with history already cleared, so later activation/reinstall reruns schema setup rather than skipping it. Cleanup must therefore be idempotent. After successful cleanup, Core atomically renames the complete executable tree to a same-parent non-discoverable recovery path before recursive deletion. A cleanup failure can therefore leave only an inactive live tree or a named recovery artifact that blocks reinstall, never a discoverable partial tree. For optional MySQL verification against a disposable database, set `JY_TEST_MYSQL_DSN`, `JY_TEST_MYSQL_USER`, and `JY_TEST_MYSQL_PASSWORD`, then run `php tests/plugin_migration_mysql_contract.php`.

## Collection route contract

Collection routes use the active Website Settings at request time. Core never
stores a configured collection prefix in a controller or plugin. For example,
the category route always resolves the current `category_path` setting through
`get_category_routes()` and `get_category_base()`.
Configured collection bases may contain nested segments, such as
`isi/kategori`; Core matches the complete configured base before parsing the
remaining route.

After routing resolves a collection, it stores a normalized context with
`collection_set_route_context()`. Extensions may inspect or adapt this semantic
context through `collection_route_context`; they must not parse `REQUEST_URI`
again. The initial context includes the route name, normalized path, configured
base, slug, page, and query.

Core provides extension points that preserve data ownership:

```php
apply_filters('collection_item', array $item, string $type, array $context): array
apply_filters('collection_rows', array $rows, array $context): array
apply_filters('collection_url', string $url, string $type, array $context): string
apply_filters('collection_query_clauses', array $clauses, array $context): array
```

The filters are presentation and URL extension points. They must not change the
database identity or relationships used by the controller, such as category IDs,
parentage, or post-category membership. URL helpers such as
`get_category_permalink()` and `collection_paginated_url()` read the current
settings and are the required path for Core-rendered category links.

`collection_query_clauses` is used before both the count and row queries. It
accepts only prepared `where` fragments and uniquely named `params`, so an
extension can apply the same visibility policy to pagination and results. Core
owns the base query, joins, ordering, and pagination; extensions must not alter
those concerns through this hook.

`collection_category_breadcrumbs()` builds category breadcrumb records through
the same `collection_item` contract. The Category editor also exposes
`category_editor_after_fields` after source fields have loaded, allowing an
extension to add related controls without changing category CRUD.

Content URL builders finish through `content_permalink`, receiving the generated
URL, the source content row, and its type (`post` or `page`). Extensions may
return an alias URL without changing permalink structures or content identity.

After all Core content routes fail to resolve, extensions may return a redirect
target through `unresolved_content_redirect_url`, which receives the empty
target, normalized request path, and `PDO` connection. A returned root-relative
or absolute URL may include its own query string; Core safely appends the current
request query with `&` rather than adding a second `?`.

## Canonical Content Routes

Articles, pages, and Theme Templates may have an optional nested public path in
`content_routes`, separate from their editor-facing internal slug. Theme
Template editors manage this through **Public path**; assignment-only partials
leave it empty.

- Paths use lowercase ASCII slug segments such as `academic/biomedical`.
- One canonical path is allowed per content record and locale.
- Changing a canonical path retains the previous path as a permanent redirect.
- Internal slug requests redirect to the canonical public path.
- Collection, authentication, plugin, physical, and other reserved routes cannot
  be claimed by content.
- Only published routed Theme Templates appear in the Theme sitemap and Menu
  Manager source list.

Core helpers are defined in `cfg/helpers/content_route_helpers.php`. Use
`content_route_set_canonical()` rather than writing route rows directly so path
history, collision checks, and transaction behavior remain consistent.

## Defaults and Load Default Layout

The `defaults` block pre-fills gadgets when the admin clicks **Load Default Layout**. This is useful for:

- Shipping a theme with a sensible out-of-the-box layout.
- Resetting a layout to the theme author's intent.

Format for a single gadget:

```json
"defaults": {
  "position_slug": {
    "type": "tz_html",
    "title": "",
    "config": { "html": "..." }
  }
}
```

Format for multiple gadgets in the same position:

```json
"defaults": {
  "position_slug": [
    { "type": "tz_html", "title": "", "config": { "html": "..." } },
    { "type": "tz_search", "title": "", "config": {} }
  ]
}
```

Gadgets are created as active rows in `theme_zone_items` scoped to the current theme (`theme_folder`).

## Legacy post-aware gadgets

Two registered legacy gadgets depend on `$GLOBALS['jy_current_post']` being set. They remain available to stored layouts but are no longer offered by Add Gadget:

- `tz_post_author`
- `tz_post_meta`

Set the global before rendering single post/page zones:

```php
<?php $GLOBALS['jy_current_post'] = $post; ?>
<?= theme_zone_render_position($pdo, 'single.post', 'after_content') ?>
```

## Custom gadgets

Register custom gadgets with filters so they appear in the admin dropdown and render on the frontend:
Core includes Article List (`tz_articles`) with optional author/category filters and Theme Content List (`tz_theme_content`) with stable ID-based selection. Always inspect `theme_zone_widget_types()` and each definition's `addable` flag rather than relying on a copied count.

```php
add_filter('theme_zone_widget_types', function(array $types): array {
    $types['tz_hello'] = [
        'label' => __('Hello World'),
        'desc'  => __('Simple hello gadget.'),
        'default_config' => ['message' => 'Hello'],
    ];
    return $types;
});

add_filter('theme_zone_render_widget', function(string $html, string $type, array $config, PDO $pdo): string {
    if ($type !== 'tz_hello') return $html;
    $msg = htmlspecialchars((string)($config['message'] ?? 'Hello'), ENT_QUOTES, 'UTF-8');
    return '<p class="tz-hello">' . $msg . '</p>';
}, 10);
```

## Builder integration

Builder plugins can extend Customize without modifying core.

### Register a custom gadget

```php
add_filter('theme_zone_widget_types', function(array $types): array {
    $types['tz_my_block'] = [
        'label' => __('My Block'),
        'desc'  => __('Custom block from my plugin.'),
        'default_config' => ['foo' => 'bar'],
    ];
    return $types;
});
```

### Render a custom gadget

```php
add_filter('theme_zone_render_widget', function(string $html, string $type, array $config, PDO $pdo): string {
    if ($type !== 'tz_my_block') return $html;
    return '<div class="tz-my-block">' . htmlspecialchars((string)($config['foo'] ?? '')) . '</div>';
}, 10);
```

### Preview zones via PHP helpers

Builder plugins running inside the dashboard should render zones directly with PHP helpers (no public HTTP endpoint):

```php
// Render a whole zone or a single position
$html = theme_zone_render($pdo, 'header');
$html = theme_zone_render_position($pdo, 'single.post', 'after_content');

// Set post context for post-aware gadgets
$GLOBALS['jy_current_post'] = $post;
$html = theme_zone_render_position($pdo, 'single.post', 'after_content');
```

### PHP helpers

```php
// Render a whole zone or a single position
theme_zone_render($pdo, 'header');
theme_zone_render_position($pdo, 'single.post', 'after_content');

// Check if a position has gadgets
theme_zone_has_position($pdo, 'header', 'logo');

// Render a single gadget type by config
theme_zone_render_widget($pdo, 'tz_html', ['html' => '<p>Hello</p>']);
```

## Testing

After changing theme structure or `theme.json`, run the standalone PHP contract suite and manually verify the Customize interactions listed below in a browser.

Key regression areas:

- Customize page loads without errors.
- Drag-and-drop between positions updates ordering.
- Add/configure/delete gadgets for each built-in type.
- **Load Default Layout** creates expected gadgets from `theme.json`.
- Switching themes does not leak gadgets from the previous theme.

## See also

- `AGENTS.md` → Theme Zones section for architecture details.
- `public/views/themes/default/theme.json` for a canonical production example.
- `cfg/helpers/theme_zones.php` for all rendering helpers.
## Content Authorization And Attribution

Core content resources use separate scoped read and mutation permissions. A user may receive `any` read access while retaining only `own` mutation access; list and editor interfaces must therefore treat readability and mutability as independent decisions. Use `authorization_editor_context()` for a single owned resource and continue to enforce the action-specific mutation permission under a row lock at write time.

The shared `posts` table records original ownership in `created_by` and the authenticated actor responsible for the latest surviving Core mutation in `updated_by`. Creates initialize both fields. Content edits, relationship-only touches, soft deletion, and restoration update `updated_by`; permanent deletion needs no surviving attribution.

## Media Extension Contract

Core passes a validated schema-2 context with `surface`, `consumer`, nullable `resource_id`, `field`, `content_locale`, and `selection_mode` (`immediate` or `review`) through the media picker and its `media:insert` browser payload. Callers may pass the same keys as `openMediaSelector({context: {...}})`; invalid or oversized values normalize to safe defaults.

- `media_data` filters the client-safe media projection and receives the raw row, context, and PDO connection. Add namespaced values under `extensions`; storage paths and owner data are never projected.
- `media_mutation_metadata` adds bounded, JSON-safe extension metadata to `create` and `update` lifecycle events; it receives the operation, locked/created row, normalized namespaced extension input, and PDO connection.
- `featured_media` filters the resolved live media (or legacy `posts.thumbnail` URL fallback) before controller data reaches single and collection themes.
- `dashboard/admin/modal_img/single_modal.php` owns the image detail layout. `admin/media/single.php` forwards Library requests to it. Upload and Gallery keep their picker mounted while reviewing an editor draft. Standalone picker details are read-only.
- `media_admin_detail_before_fields` and `media_admin_detail_after_fields` receive the raw row, safe media data, context, and PDO connection in the Library. Scope extensions to the enclosing `form[data-media-detail="library"]` and its named controls or `[data-media-field]` groups. A successful save emits `jyavani:media:saved` on that form with the server response; `media:updated` remains the library-wide notification.
- **Save Metadata** explicitly updates the shared Library from upload review or Gallery Detail. **Use image** and **Back** never submit a Library update. The save checks read/update scope, CSRF and the image revision again inside the transaction. Only changed title, alt and caption values are accepted; credit, access and links remain Library-only. Extensions can append state or veto with `media_picker_metadata_revision($state, $row, $context, $pdo, $lock)`, supply namespaced fields with the placement adapter's `libraryFields`, and build validated Library input via `media_picker_metadata_input($input, $patch, $extensions, $row, $context, $pdo)`. The picker emits `jyavani:media:metadata-saved` with the refreshed projection without inserting the image.
- `media_admin_upload_fields` renders controls inside the full and modal upload extension container. Successful controls must use `media_extension[owner][field]` names; Core accepts at most 100 controls, 20 values per control, 4 KiB per value, and 64 KiB total, and never accepts these controls as Core-owned upload keys.
- The editor exposes draft fields, file information and placement actions. `media_placement_fields` gets the validated context (`field` is `featured` or `content`) and PDO. Edit an existing image by clicking it in Quill, choosing its occurrence under **Images in this content**, or using **Edit image** (Alt+Enter) at its CodeMirror tag. Edits and removals apply to the current draft, never the library record.
- Older images without IDs are resolved on edit only. Core checks for one exact live local media URL or asks `media_placement_path_id($id, $path, $context, $pdo)` for a registered alias. Core rechecks read access and public visibility. Ambiguous, external and unknown URLs support draft attributes only. Never fetch a supplied URL or guess ownership by filename.
- For URL-only Article and Page thumbnails, the editor offers a candidate only for a unique readable public file matching the exact storage path and configured site origin. Opening the form or cancelling the picker does not link the file. Applying metadata and saving revalidates the match under the content transaction, keeping the original URL. Explicit Gallery selection remains available for ambiguous URLs.
- Adapters can set `detail.placement` on `jyavani:media:prepare` with `validate(media)` (return a localized rejection message or an empty string) and `configure({pane, media, draft, edit, url, editing})` (return a function that reads extra placement values). `edit` holds only occurrence values; `draft` includes library defaults. Optional `overrides` bits (title 1, alt 2, caption 4) persist as `data-media-overrides` on inline images. Render additional fields through `media_placement_fields($mediaContext, $pdo)`. For featured images, use `[data-featured-placement]` inside the owning form and consume `jyavani:media:featured`. Preserve explicit empty overrides and recheck permissions during the content save.
- Both dashboard uploaders send `duplicate_policy=reuse` by default. An identical final hash, matching visibility, disk, scope, download policy and read permission select the existing image without writing submitted metadata. **Create a new copy if this image already exists** sends `duplicate_policy=copy` for that batch. A new copy runs the normal authorized create lifecycle and gets a separate ID and path. `uploadDraft.copy` identifies this choice to placement adapters.
- `media_upload_processing_fields` filters a map of owner names to lists of scalar field names consumed only by preprocessing. The original extension data still reaches the processor. For immediate-mode clients without an explicit duplicate policy, undeclared or array-valued fields retain the normal metadata guard; declared processing options alone do not block authorized, access-matched reuse of identical final bytes.
- `openMediaSelector({form, context})` dispatches `jyavani:media:prepare` on the form. An editor adapter can request `selection_mode: 'review'` and supply an async `detail.review(selection)` returning a placement or `null` on cancel. `media_picker_placement_only($only, $context, $pdo)` opts review pickers into a selection-only gallery. A single public upload can advance to the adapter automatically. `uploadDraft` carries the incoming filename (`name`) and server-confirmed reuse flag (`duplicate`) for each upload. The returned media record remains authoritative. Programmatic intent is not authorization. An editor may throw `ContentEditorValidationException` with a translated user-safe message before commit.
- Primary and mounted Article/Page editors share a live **Images in this content** list. It counts draft occurrences, including legacy images without IDs, and opens on the first insertion. Selecting or uploading a file without inserting it does not change the count. The list is local to its editor and is removed when that editor is destroyed.
- `media_admin_list_rows` may remove, reorder, or decorate rows already authorized by Core. Core discards unknown/duplicate identities and restores ownership, URL, storage, visibility, scope, deletion, and download fields before client projection.
- The full Media List applies `media_admin_list_context($context, $actorId, $pdo)` before loading rows, renders `media_admin_list_filters($context, $pdo)` in its controls, and uses the validated context for `media_admin_list_rows`, `media_data`, and `media_admin_list_badges`. Context filters may select a `content_locale`; Core restores every other protected context key. The list keeps one canonical `media.id` row and carries `media_content_locale` through fragment refreshes and details.
- `media_upload_preprocess($stagePath, $descriptor, $context, $extensionInput)` is a fail-fast action for transforming newly uploaded image bytes. It runs only after request authorization, CSRF validation, `is_uploaded_file()`, and movement into a Core-owned mode-`0600` workspace under `private_files`, but before the final hash, content-hash lock, duplicate lookup, final filename/path derivation, or publication. No PDO, final path, target path, or final URL is exposed. Descriptor schema 1 contains exactly `schema`, `original_name`, `mime`, `ext`, `size`, `width`, `height`, and `sha256`; all image fields describe the initial staged bytes and are derived by Core rather than from client metadata. Context uses the schema-2 media context above, and extension input is the same bounded namespaced map used by media mutations.
- Processors that rewrite bytes must call `media_upload_atomic_rewrite(string $stagePath, callable $writer, int $maxBytes = 20971520, int $maxPixels = 100000000): array`. The writer receives an input path that it must treat as read-only and an already-created mode-`0600` output path in the same directory. Return `false` to retain the input. Core validates regular non-symlink one-link input and output files, actual size, decoded dimensions and pixel count, JPEG/PNG/WebP/AVIF type, canonical MIME/extension, and SHA-256; it detects input mutation, restores the original on writer failure or invalid output, atomically replaces only after successful validation, and removes temporary output/backup files. The returned array contains canonical `mime`, `ext`, `size`, `width`, `height`, and `sha256` for the retained or replacement bytes.
- A processor may reject an upload by throwing `MediaUploadRejected` with a non-empty control-free message of at most 500 bytes and a `400`-`499` status. Core may return that message and status to the client. Every other listener failure is logged, stops later processors, preserves the private stage, and returns the generic translatable preprocessing error.
- After all processors return, Core re-inspects the transformed bytes and treats those bytes as the sole authority for final MIME, extension, size, dimensions, SHA-256, deduplication, and filename. Publication uses a separately copied and verified mode-`0600` stage in the target directory followed by an atomic final rename. Workspace, publication stage, and content-hash lock cleanup is attempted on duplicates, handled failures, and fatal shutdown.
- `media_create_before_publication` is a fail-fast preflight action inside the authorization-locked transaction. It receives a bounded candidate without filesystem paths, validated context, normalized extension input, and `ResourceLifecycleDatabase`; Core has staged the bytes privately but has not renamed them to the final path or inserted a visible row.
- Media `create` and `update` use the same `resource_lifecycle_*` event phases as `trash`, `restore`, and `purge`, under caller-owned transactions and row/authorization locks. Create lifecycle capture follows atomic file publication and row insertion but precedes commit; `resource_lifecycle_before_commit` remains transactional and `resource_lifecycle_committed` runs only after commit. Listener failures before commit roll back the row and remove staged or published bytes.

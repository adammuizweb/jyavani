# Jyavani CMS

[![PHP 8.1+](https://img.shields.io/badge/PHP-8.1%2B-777BB4?logo=php&logoColor=white)](https://www.php.net/)
[![MySQL 5.7+](https://img.shields.io/badge/MySQL-5.7%2B-4479A1?logo=mysql&logoColor=white)](https://www.mysql.com/)
[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE)

Jyavani is a lightweight, extensible content management system written in native PHP. It provides an editorial dashboard, flexible content routing, private media, themes, visual layout zones, and removable plugins without requiring a PHP framework, Composer, or a frontend build pipeline.

The current release and platform requirements are the source of truth in [`VERSION`](VERSION) and [`version.json`](version.json).

## Philosophy

Jyavani begins with a practical observation: PHP and MySQL are available across an unusually broad range of hosting services, including modest shared environments. They provide a mature and widely understood foundation on which a complete website can be operated without first requiring a dedicated application server, a separate database service, or a complex deployment toolchain.

Other runtimes, including Node.js, Go, Python, Rust, and Java, offer excellent capabilities and may be the right foundation for many systems. Their availability and operational requirements, however, are not equally consistent across basic hosting plans. Connecting an application to an additional external database service can also turn an otherwise simple installation into a configuration task that is difficult for someone without an infrastructure background.

Jyavani therefore treats broad availability and operational simplicity as deliberate design constraints. It uses native PHP and PDO, keeps MySQL or MariaDB as its primary data store, and requires no Composer runtime or frontend build pipeline. The intention is to place complexity inside the system where it can be designed, reviewed, and maintained, rather than passing that complexity to every person who wants to use it.

That accessibility defines the starting point, not the limit. Jyavani is designed to adapt to the person operating it: a first-time user can begin with a conventional installation, while an experienced developer or organization can extend its themes, plugins, permissions, deployment controls, and infrastructure according to deeper requirements.

Jyavani is a continuing work, guided by a commitment to do each part carefully and conscientiously, including the parts few people will ever see. Its course is to keep doing that work with integrity and to trust that, in time, it will find the people and purposes it can genuinely serve.

## Highlights

- Articles, pages, reusable theme templates, drafts, scheduled publication, published and private content, hierarchical categories, archives, search, authors, and XML sitemaps.
- Adiwira editorial dashboard with database-backed roles, action-specific permissions and scopes, a separately protected Site Owner identity, configurable authentication/admin paths, CSRF protection, session hardening, and login throttling. The legacy `author`, `editor`, and `admin` values remain compatibility identities rather than the authorization policy.
- Media and file management with protected storage outside the web root and signed, time-limited access for private PDFs.
- Slot-based themes with fallback resolution, customizer fields, menus, sidebars, widgets, shortcodes, and drag-and-drop Theme Zones.
- Canonical nested content routes, redirect history, configurable collection paths, and custom permalink support.
- UI internationalization for English, Indonesian, and German, with separate dashboard and default-content locale settings.
- Configurable IANA site timezone and localized human-readable date/time formats, while preserving existing wall-clock timestamps and date-based permalinks.
- Plugin and theme upload, activation, dependency checks, store discovery, update checks, and integrity-aware update flows.
- Site Owner-only installed-theme PHP inspection and existing-file editing with stale identity checks, linting, atomic replacement, private revisions, protected exports, and Store-update drift protection.
- Site Health verifies Store plugin and theme package files against canonical exact-version HTTPS release manifests. A deployment may optionally trust otherwise local extensions through one environment-pinned signed manifest.
- Optional PWA, offline, web-manifest, and browser-push behavior can be supplied by plugins. These are not core Jyavani CMS features.

## Requirements

- PHP 8.1 or newer with PDO MySQL, `mbstring`, and `zip`/`ZipArchive`.
- MySQL 5.7 or newer, or a compatible MariaDB release, using `utf8mb4`.
- nginx, Apache with `mod_rewrite`, or another server that routes non-static requests to `public/router.php`.
- HTTPS for production deployments.
- Write access for the PHP process to runtime, upload, and update targets. Use owner/group permissions rather than world-writable modes.

Outbound HTTPS access is needed for Store browsing, release-manifest verification, and remote updates. The `curl` extension is used when available, with the bounded PHP stream transport as fallback. The `pcntl` extension is only needed by one local contract test.

Site Health trusts canonical Store release hashes only for the exact installed version. As an optional deployment-owned alternative for extensions without canonical Store metadata, `SITE_HEALTH_DEPLOYMENT_MANIFEST_PATH` may name one absolute private envelope path, `SITE_HEALTH_DEPLOYMENT_PUBLIC_KEY` may pin its strict-base64 raw 32-byte Ed25519 public key, and `SITE_HEALTH_DEPLOYMENT_SOURCE_REVISION` must identify the exact deployed 40-lowercase-hex revision. Configure all three or none. The private key never belongs on the CMS host. The schema-1 envelope signs canonical payload bytes containing that source revision and sorted plugin/theme file maps; mismatched revisions, invalid configuration, signatures, schemas, paths, or unavailable sodium support remain `unverified`. Canonical Store metadata always retains precedence, including when its slug, version, or release baseline is invalid.

Extension release identity is file-only: every regular package file must appear in the manifest, but ordinary empty directories are ignored because the release contract has no directory map. Updater-preserved `.store.json` is outside package identity and is ignored only when it is a bounded, readable regular file containing a JSON object; it never establishes trust. Unsafe or invalid metadata prevents a clean result. `.git` is always prohibited from a clean Store tree, including an empty `.git` directory.

Plugins may declare up to eight runtime-generated public image directories under their own `static/plugins/{folder}/` namespace. Those generated JPEG, PNG, GIF, WebP, or AVIF files are bounded and verified by regular-file, executable-name, extension, size, and MIME rules rather than immutable release hashes. The declaration never relaxes exact verification for packaged plugin code or copied static assets.

For a Site Owner with settings access, opening the dashboard asynchronously refreshes a missing, different-Core-version, or older-than-one-hour Site Health report. The browser trigger is throttled, while the server rechecks freshness under the nonblocking scan lock before doing work. Manual full scans remain available for immediate verification.

The Site Health dashboard widget is required for authorized Site Owners. It is included in new and migrated layouts, cannot be hidden by the widget arranger, and labels non-clean Core counts as integrity findings rather than vulnerabilities.

## Installation

For production, start from a tagged release or a clean checkout:

```bash
git clone https://github.com/adammuizweb/jyavani.git
cd jyavani
```

1. Configure the virtual host document root as the repository's `public/` directory. Never expose the repository root, `cfg/`, `dashboard/`, or `private_files/` directly.
2. Configure rewrite/fallback handling. Working nginx and environment examples are documented in [`SERVER_SETUP.md`](SERVER_SETUP.md); Apache rules are included in [`public/.htaccess`](public/.htaccess).
3. Give the PHP process controlled write access to `cfg/`, `cfg/var/`, `private_files/`, and upload destinations. Core files must also be writable if dashboard-managed updates will be used.
4. Open `/pondasi/` and complete the one-time database, canonical Site URL, and administrator setup. The installer creates `cfg/.env`, generates secrets, loads the schema, and seeds dashboard translations. Set `APP_SITE_URL` in that environment when one database is shared or copied across deployment domains.
5. Remove `public/pondasi/` after installation and verify HTTPS/session settings.
6. In **Site Settings → Timezone**, confirm the site timezone and preferred date/time display formats. The compatibility defaults are `Asia/Jakarta`, `F j, Y`, and `H:i`; changing the timezone does not shift existing Core timestamps.
7. If editors need scheduling, configure the scheduled-publication CLI runner described in [`SERVER_SETUP.md`](SERVER_SETUP.md), then enable **Scheduled publishing** at the bottom of **Site Settings → Timezone**.

Do not commit `cfg/.env`, credentials, generated secrets, private uploads, sessions, or runtime backups. For manual deployments, [`cfg/env-sample`](cfg/env-sample) documents supported settings without usable secrets.

Non-production environments can enable Core's pre-bootstrap access gate with `DEV_LOCK_ENABLED=1` and an environment-owned `DEV_LOCK_PASSWORD_HASH`. Generate the hash offline with PHP's `password_hash()` and keep both the password and hash out of Git. Locked requests return HTTP 503 with no-store and `noindex` directives before database or plugin bootstrap; production should leave the feature disabled.

For local evaluation only, PHP's development server can use the same front controller:

```bash
php -S 127.0.0.1:8080 -t public public/router.php
```

Then visit `http://127.0.0.1:8080/pondasi/`.

## Architecture

Jyavani uses plain PHP entrypoints and PDO. A request enters `public/router.php`, loads core configuration and helpers, initializes the active theme and plugins, and dispatches to static controllers in `app/controllers/`. The dashboard PHP remains outside the public web root and is reached only through its configured router path.

```text
app/             Application bootstrap, layout, and frontend controllers
cfg/             Environment loading, database/session setup, and helpers
dashboard/       Adiwira dashboard pages and authentication entrypoints
plugins/         Plugin registry and installed plugin directories
private_files/   Protected media and files outside the web root
public/          The only web root: router, public entrypoints, assets, and themes
schema/          Fresh-install schema, translation seeds, and migrations
tests/           Standalone PHP contract tests
tools/           i18n checks, manifest generation, packaging, and permissions tools
```

Public assets have explicit ownership boundaries:

- `public/views/themes/default/assets/` belongs to the Core-managed system theme. Other themes own the assets inside their own theme folders.
- `public/static/assets/` contains shared Core frontend dependencies, not default-theme source.
- `public/static/js/` is the stable Core application/editor JavaScript namespace and includes extension-facing dependency URLs such as `editor/core-api.js`.
- `public/static/dashboard/` and `public/static/components/` contain the Adiwira shell and reusable Core UI components.
- `public/static/plugins/{name}/` is reserved for lifecycle-managed plugin publications; dated `public/static/img/YYYY/` and `public/static/files/` paths contain site-owned uploads.

Do not move a tracked public asset merely to make the directory tree look more uniform. Its URL may be a theme, plugin, or extension contract. Remove an obsolete asset only after checking source, stored data, and public callers, then regenerate the Core manifest.

## Extending Jyavani

### Plugins

A plugin lives in `plugins/{slug}/`, declares metadata and requirements in `plugin.json`, and may provide a `plugin.php` entrypoint. Active plugins can register actions and filters, frontend routes, shortcodes, dashboard pages/navigation, CSS or JavaScript assets, and Theme Zone gadgets. Requirements can constrain Jyavani, PHP, PHP extensions, and other plugins; dependency entrypoints are loaded in dependency order. Plugins may declare owned `permissions[]` and bind an admin page to an unscoped declared `permission`; `roles` on that page only seed compatibility defaults. A page may instead require `site_owner`, but cannot combine both guards. A navigation item may pair a Core Lucide fallback `icon` with a plugin-owned `icon_asset` that exactly matches a `static.copy` destination under `static/plugins/{slug}/`; Core renders it as a color-adaptive mask and never trusts plugin SVG markup inline.

Frontend routes use `register_frontend_route($path, $handler, $options)`. Register routes directly while `plugin.php` loads or from `plugins_loaded`; Core seals the registry afterward so frontend dispatch and dashboard content-route validation share the same definitions. Existing two-argument calls register a prefix route for every HTTP method. Optional `match` (`prefix` or `exact`), `methods`, integer `priority`, and `phase` (`normal` or `pre_core`) keys support exact root endpoints, method constraints, deterministic ordering, and an explicit site-defining route phase. The default `normal` phase runs after managed Core routes. The opt-in `pre_core` phase runs after path filters and an optional site router but before managed Core routes; protected service-worker and crawler-policy routes still win. An exact normal-phase root route intentionally replaces the Core homepage and is also honored by direct `public/index.php` requests. Repeating an identical registration in one phase is safe, but a later conflicting registration in that phase is rejected with a diagnostic.

The hook API is defined in [`cfg/helpers/hooks.php`](cfg/helpers/hooks.php): `add_action()`, `do_action()`, `add_filter()`, `apply_filters()`, `remove_action()`, and `remove_filter()`. Plugin packages may declare controlled static asset copies only in their own public namespace. Package/listing icons and copied navigation icons are immutable plugin release assets, not generated media. Installation scripts use a fixed `install.sh` convention with bounded runtime and output rather than manifest-provided shell commands.

Store plugins may ship append-only database migrations in `migrations/`, using exactly four positive digits such as `0001-create-tables.sql` or `0002-seed.php`. New files must sort after every applied sequence; skipped numbers cannot be backfilled later. SQL files contain ordinary semicolon-terminated statements; PHP files must return a `Closure` that accepts `PDO`. Core discovers this fixed directory automatically during install, update, and activation. Migration commands and paths are never read from `plugin.json`.

Applied filenames, content, and original SHA-256 ledger values are immutable. Never edit, rename, or remove an applied migration. Preflight accepts exact bytes or an otherwise identical whole-file LF/CRLF checkout conversion; mixed line endings, lone carriage returns, and every content change fail closed without rewriting the ledger. SQL migration files reject raw backslashes and executable-comment tokens even when they occur inside literals or ordinary comments, plus `DELIMITER`, `SET`, transaction/XA control, table locks, and `USE`; use PHP migrations when carefully bounded dynamic behavior is unavoidable. Core rehashes the complete migration tree after each file executes and before ledger insertion. MySQL and MariaDB DDL can commit implicitly, so migrations must be idempotent, forward-only, and compatible with the previous plugin version. Core revalidates history after `install.sh`. On failure Core stops immediately and keeps the plugin inactive, but database changes may remain.

Keep-data uninstall retains migration history. Complete uninstall is available only while the plugin is active and its entrypoint has loaded successfully in the current request, ensuring its existing `plugin_uninstall` hooks are registered. Disabled plugins must be activated first or removed with data retained. Recovery artifacts block the operation before ledger clearing. Core marks the plugin inactive under lock, clears history, then verifies and recovers transaction/autocommit state after every isolated cleanup hook. Listener errors leave the plugin installed and inactive with history cleared, ensuring activation or reinstall cannot silently skip schema setup. Final file deletion first moves the complete tree to a same-parent non-discoverable recovery path, so partial recursive cleanup cannot expose a broken plugin. An optional disposable-MySQL contract can be run with `JY_TEST_MYSQL_DSN`, `JY_TEST_MYSQL_USER`, and `JY_TEST_MYSQL_PASSWORD`.

### Content Editor API

Article and Page editors present their modes as tabs. Arrow keys, Home and End
move focus; Enter or Space selects a tab. The selected toolbar stays below the
dashboard header within the current editor. CodeMirror has undo, redo, indent,
outdent, line wrapping and cursor position controls. The hidden `editor_mode`
inputs retain the existing form and change-event contract for integrations.

To add a visual editor tab, append a mode and label in `editor_mode_options`
and render a matching `id="{mode}-area"` in `editor_mode_after_areas` after
checking access. A panel that only links to another editor can declare
`data-editor-launcher`: the captured draft and Save shortcut then stay under
Core control. Other extension modes continue to own their submission. A new
record may not yet have an ID; only link to the stored record after creation.

Article, Page and Theme Content add/edit use the shared schema-1 form components in
[`editor_form.php`](cfg/helpers/editor_form.php). Plugin routes can compose the same
controls inside their own form. Choose a unique prefix per instance, pass only allowed
statuses and render date controls only after checking the resource's date permission:

```php
$profile = content_editor_profile('article', 'edit', 'example-localized');
$profile['title_required'] = false; // Allow incomplete drafts.
echo content_editor_render_settings($profile, $translation);
echo content_editor_render_mount(['id' => 'example-body', 'value' => $translation['content']]);
echo content_editor_render_publish_row($profile, $translation['status'],
    $canPublish ? ['draft', 'published'] : ['draft']);
if ($canChangeDates) echo content_editor_render_dates($profile, $translation);
```

Profiles accept `article`, `page` or `theme` and `add` or `edit`. The optional third
argument to `content_editor_render_settings` is a trusted callback which **echoes**
additional escaped controls inside the settings panel. `content_editor_render_dates`
accepts stored site-local SQL values and an optional array of submitted `datetime-local`
strings. The controls default to automatic and are omitted from submission until the
editor selects **Set manually**. `content_editor_date_overrides($_POST)` rejects
invalid values. Require the scoped `change_dates` permission for nonempty overrides,
including a check under lock. `content_editor_resolve_dates($overrides, $lockedRow)`
keeps the original creation time (including seconds) and uses current site time for
modification. Omit the row on creation. Overrides apply to the current save, not to
future editor sessions. Return `content_editor_date_controls($savedRow)` as `dates`
to refresh the controls. Components do not authorize or persist data.

Adiwira initializes `[data-adiwira-accordion]` panels with a direct toggle button
whose `aria-controls` matches the direct `.adam-accordion-body` ID. Set `data-open="0"`
to start closed and `data-storage-key` to opt into persistence. Call
`ADIWIRA.mountAccordions(container)` after inserting new controls dynamically.

Use `content_editor_render_meta($profile, $description)` for SEO text and
`content_editor_render_sidebar($profile, $position, $enabled)` for sidebar overrides.
`content_editor_metadata_values($storedMeta, $submitted)` accepts Core metadata as
JSON or an array and returns `meta_description` and `sidebar_override`. An explicit
blank clears the old value. The disabled sidebar control preserves the normalized
position in a hidden field.

For Article/Page featured images, declare the `content-thumbnail` JavaScript
dependency and pass a unique third argument to `content_editor_profile()` in plugin
forms. `content_editor_render_thumbnail($profile, $values, $allowUrl, $locale)` uses
`thumbnail` and `thumbnail_media_id` in the containing form, and its optional `id`
for the picker context. Supply the content locale, not the dashboard language.
Use one featured image per form. `ADIWIRA.thumbnail.initThumbnail(container)` mounts
dynamically inserted controls. The endpoint must validate media access, identity
and URL policy independently of the rendered controls.

Article and Page add/edit forms expose the same Quill/CodeMirror shell and the versioned `window.JyavaniEditor` browser API. Plugin assets can call `JyavaniEditor.ready()`, register an engine-neutral action with `registerButton()`, and use the returned handle for `getContent()`, `setContent()`, `getSelection()`, `setSelection()`, `insert()`, `getMode()`, `setMode()`, `sync()`, `isDirty()`, `focus()`, and `getRevision()`. A selection includes its editor mode and revision; asynchronous tools should pass that selection back as `range`, causing stale results to fail with `EDITOR_REVISION_CONFLICT` rather than overwrite newer edits.

Core emits `jyavani:editor:ready`, `jyavani:editor:change`, and `jyavani:editor:modechange` DOM events and equivalent subscriptions through `JyavaniEditor.on()`. Server-rendered integrations may use `content_editor_before`, `content_editor_actions`, and `content_editor_after`; each receives the normalized schema-1 editor context, the resource array, and PDO. Generated content remains a draft-buffer mutation: normal Article/Page save authorization and HTML sanitization remain authoritative. Provider credentials, prompts, remote requests, usage records, and generated-content policy belong to plugins, not Core.

CodeMirror surfaces may additionally publish bounded editor references through `register_editor_reference_provider()`. A provider receives PDO and the page-owned context, then returns either a doubled-bracket `widget` matcher or a single-bracket `shortcode` matcher, one attribute name, and server-authorized dashboard-local destinations. Core validates provider shape and URLs before exposing them to the browser. CodeMirror decorates matching values without changing saved content; hover shows source context, while Ctrl/Cmd-click, Enter, or F12 opens the destination in a new tab. Reference metadata never grants authority, and destination routes must independently enforce permissions. Article, Page, and Theme Content editors publish registered references; Theme Content uses the contract to connect `theme_section` references to the active-theme renderer editor or an explicit active-theme override flow.

Custom dashboard routes can declare the `content-editor` JavaScript dependency, render a scoped shell with `content_editor_render_mount()`, and call `JyavaniEditor.mount(root, options)`. The returned schema-2 handle uses the same Quill toolbar, table integration, CodeMirror configuration, complex-HTML policy, selections, and revision conflicts as Core. It additionally exposes scoped `registerButton()`, `on()`, `snapshot()`, `markSaved()`, `isComplex()`, and `destroy()` methods. Repeated mounts on the same root return the same handle.

Choose `modes` when rendering the shell. Omit it for the existing dual editor.
The first mode is the default unless `initial_mode` selects another listed mode.

| PHP `modes` | Plugin `dependencies.js` entry | Behavior |
| --- | --- | --- |
| `['quill', 'codemirror']` | `content-editor` | Switchable; complex HTML opens in CodeMirror. |
| `['quill']` | `content-editor-quill` | Rich text only; incompatible initial content fails with `EDITOR_LOSSY_MODE_CHANGE` before conversion. |
| `['codemirror']` | `content-editor-codemirror` | Code only; the named textarea is the source of truth and remains usable without JavaScript. |

Single-engine mounts only initialize the selected engine. The dashboard loads vendors
from the current page and declared dependencies. Plugins may limit their editor
dependencies using `dependencies.editor_routes`, a nonempty list of their own
`admin.pages` routes. A route-scoped `content-editor` also provides `mountForm`.
Without `editor_routes`, global dependencies and legacy plugin page support
are preserved. The `admin_editor_engines` filter receives `([], $page)` and can add
`quill` or `codemirror` to a Core page. Test `JyavaniEditor.capabilities.singleEngine` for
support and use `editor.getModes()` on the returned handle. Switching to an absent
mode rejects with `EDITOR_MODE_UNAVAILABLE`. A code-only mount does not require the
Quill HTML policy and treats nonempty content as potentially complex. Use dual mode
for arbitrary translated HTML that may need the code editor. For PHP fragments,
Theme Content passes `codeMode: 'php'` with the CodeMirror clike and PHP modes loaded.
The optional `references` configuration must come from `editor_reference_configuration()`
after the caller has checked access. It is scoped to the mount and removed on destroy.

```php
<?= content_editor_render_mount([
    'id' => 'plugin-editor',
    'name' => 'content',
    'value' => $content,
    'initial_mode' => 'quill',
    'direction' => 'ltr',
    'label' => __('Content'),
]) ?>
```

```js
const editor = JyavaniEditor.mount('#plugin-editor', {
  context: { owner: 'plugin.example', resourceType: 'translation', operation: 'edit' },
  mediaContext: { surface: 'admin.plugin.example', field: 'content' },
  adapters: {
    pickMedia(request) {
      return request.defaults.pickMedia(request).then(media => validateForPlugin(media));
    }
  },
  confirmLossy({ content }) {
    return showPluginConfirmation(content);
  }
});

// Declare content-editor with editor_routes and set a same-origin POST action.
const lifecycle = JyavaniEditor.mountForm(form, {
  editor,
  success: data => data?.ok === true,
  values: data => ({ slug: data.slug, state: data.state, ...data.dates })
});
```

`mountForm` handles Ctrl/Cmd+S, optional `data-editor-confirm`, duplicate submissions,
loading feedback and server responses. Set `data-editor-submit="native"` for ordinary
browser POST instead of AJAX. `values` maps server-confirmed strings to named fields;
edits made during the request remain dirty. Call `lifecycle.destroy()` before removing
the form and `editor.destroy()` for its editor. For a custom transport, capture the
form immediately after `editor.snapshot()` and call `editor.markSaved(submitted)` and
`guard?.markSaved(guardSnapshot, canonicalValues, form)` only on success. Context and
`canUpdate` are descriptive metadata, never authorization. The endpoint must enforce
CSRF, resource identity, permissions, locale/media policy, concurrency and sanitization.

### Mail API

Feature plugins send email through Core rather than depending on an SMTP plugin:

```php
$result = jy_mail_send($pdo, [
    'to' => ['person@example.com'],
    'subject' => 'Notification',
    'body' => 'The operation completed.',
    'content_type' => 'text/plain',
]);
```

Core validates structured recipients and sender identity, rejects caller-provided raw headers, selects the configured transport, and returns a redacted result. The built-in `native` transport delegates to PHP `mail()` and the hosting mail infrastructure. An SMTP or provider plugin can register an optional transport with `jy_mail_register_transport()`; callers continue using `jy_mail_send()` and do not depend on that plugin directly. Outgoing identity, transport selection, redacted logging, and test delivery are managed under **Settings > Email** by the Site Owner.

### Themes

Themes live in `public/views/themes/{folder}/` and are described by `theme.json`. Templates map to slots such as `header`, `footer`, `main.homepage`, `list.post`, and `single.post`; resolution falls back from an assigned theme to the active theme and then the default theme.

The Theme Manager exposes Core's installed PHP source inspector/editor to Site Owners with `core.themes.manage`. Default/system themes remain read-only. Core supports existing PHP files only, never executes unsaved source, and requires explicit acknowledgement before editing active, assigned, or Store-managed themes. Saves preserve the exact displaced bytes as private revisions and mark the persisted Site Health report stale; Store updates require export/fork or a state-token-bound destructive replacement when local PHP differs.

Themes may declare:

- Context-aware styles, scripts, core asset dependencies, and preloads.
- Customizer sections and fields stored independently per theme.
- Layout zones, positions, and default gadgets for the visual Customize editor.
- Store metadata for folder-keyed update discovery.

Use `theme_zone_has_position()` and `theme_zone_render_position()` with fallback markup so templates remain usable before a layout is configured. See the [Theme Authoring Guide](cms.md) and the production [`default/theme.json`](public/views/themes/default/theme.json).

## Product And Distribution Contracts

Jyavani is the stable product identity (`org.jyavani`); this repository is the PHP/MySQL distribution (`org.jyavani.php`, implementation `org.jyavani.php.mysql`). `version.json` is the authoritative release descriptor, and **Settings > System Information** exposes its bounded identity and runtime facts to Site Owners.

The implementation-neutral platform vocabulary, capability model, semantic events, strict distribution descriptor, extension package profile, and create-only Portable Archive v1 specification live under [`schema/platform/`](schema/platform/). Portable Archive is a Phase 0 contract only: this release does not include an exporter, importer, persistent portable UUID migration, executable extension transfer, credentials, or sessions.

Plugin and theme manifests may declare an atomic `technology` object containing schema `1`, the target distribution ID, implementation-specific extension or theme ID, and an API version constraint. Metadata-free packages remain legacy PHP packages. Once `technology` is present, Core validates it fail-closed through Store discovery, installation, update, activation or assignment, and executable loading.

## Dashboard Home Notices

Core and plugins can add validated, dismissible banners below the dashboard home heading with the `dashboard_home_notices` filter:

```php
add_filter('dashboard_home_notices', function (array $items, array $context, PDO $pdo): array {
    $items[] = [
        'id' => 'example.finish-setup',
        'revision' => '1',
        'type' => 'warning',
        'title' => __('Finish setup'),
        'message' => __('Connect the service before publishing content.'),
        'action' => [
            'label' => __('Open settings'),
            'url' => $context['admin_base_path'] . '/?page=plugin/example/settings',
        ],
        'dismissible' => true,
    ];
    return $items;
}, 10);
```

Types are `info`, `success`, `warning`, and `error`; notices may use the bounded Core icon set documented in `AGENTS.md`. Text is escaped and action URLs must be root-relative or HTTPS. Dismissal is browser-local and scoped to the current user, notice ID, and revision; increment the revision to show updated content again. Plugins remain responsible for permission checks before appending a notice.

## Development And Tests

There is no Composer install or asset compilation step. Run commands from the repository root.

```bash
# Syntax-check tracked PHP files
git ls-files '*.php' -z | xargs -0 -n1 php -l

# Run the standalone PHP contract suite
for test in tests/*_contract.php; do php "$test" || exit 1; done

# Review likely untranslated dashboard strings
php tools/check-dashboard-i18n.php
```

When adding dashboard text, use `__()` or `_e()` and update `schema/translations.sql`. Follow the existing strict-types, static-controller, PDO, plain-template, and escaping conventions described in [`AGENTS.md`](AGENTS.md).

## Updates And Releases

Back up the database and site-specific files before every update, test on a staging copy, and keep `cfg/.env`, `cfg/var/`, `private_files/`, uploaded public media, installed plugins, and installed themes out of replacement operations.

The dashboard updater validates manifest paths and SHA-256 hashes before changing files, rejects duplicate or symbolic-link archive entries, creates timestamped backups under `cfg/var/backup-*`, preserves site-owned paths, and attempts rollback if an apply operation fails. These controls complement, rather than replace, an independent deployment backup.

Maintainers should keep `VERSION`, `version.json`, and the generated manifest version aligned, run the contract suite, and build release candidates with:

```bash
php tools/build-package.php /path/to/candidate.zip
```

The builder regenerates `tools/cms-manifest.json`, verifies package hashes and entry counts, and publishes the output atomically. `php tools/generate-manifest.php` only regenerates the manifest. Do not publish from a dirty or unreviewed tree, and verify the final download metadata and checksum before announcing a release.

## Security

Please do not disclose suspected vulnerabilities in a public issue. Report them privately through [GitHub Security Advisories](https://github.com/adammuizweb/jyavani/security/advisories/new) with affected versions, reproduction steps, impact, and any suggested mitigation. General bugs belong in the [issue tracker](https://github.com/adammuizweb/jyavani/issues).

Deploy with HTTPS, `APP_DEBUG=0`, a non-public project root, restrictive file permissions, and unique session/private-file secrets. Review third-party plugin and theme code before installation; extensions execute within the PHP application process.

## Contributing

Issues and pull requests are welcome. Before submitting a change, keep it focused, run relevant contract tests and PHP linting, add or update regression coverage, preserve public extension contracts, and include translations for new dashboard strings. Use the [issue tracker](https://github.com/adammuizweb/jyavani/issues) for proposals and the [pull request page](https://github.com/adammuizweb/jyavani/pulls) for code contributions.

## License

Jyavani CMS is released under the [MIT License](LICENSE). Copyright (c) 2026 Adam Muiz.

## Links

- [Website](https://jyavani.org)
- [Source repository](https://github.com/adammuizweb/jyavani)
- [Releases](https://github.com/adammuizweb/jyavani/releases)
- [Issues](https://github.com/adammuizweb/jyavani/issues)
- [Server setup](SERVER_SETUP.md)
- [Theme authoring](cms.md)

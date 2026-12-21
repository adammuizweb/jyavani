# AGENTS.md — Jyavani CMS

Native PHP CMS by Adam Muiz. Dashboard theme is named "Adiwira". No framework or Composer runtime is required; release tooling lives in `tools/`.

## v2.0 — Hidden Admin (Admin PHP Outside `public/`)

The admin PHP files live at `dashboard/` (project root, alongside `app/`, `cfg/`, `public/`, `schema/`), completely outside the web root. No `/dashboard/` or `/adiwira/` directory exists in `public/`. Controllers, layout, and bootstrap files are in `app/` — also outside web root. Theme files (PHP + CSS/JS) are in `public/views/` so static assets are web-servable.

**How it works:**
- Admin PHP files at `dashboard/` (project root, outside web root)
- `ADMIN_BASE_PATH` constant (defined in `dashboard/bootstrap.php`) — used for all internal URLs
- `/static/dashboard/css/` + `/static/dashboard/js/` — served from `public/static/dashboard/`
- `/static/components/`, `/static/vendor/`, `/static/js/` — served from `public/static/`
- `get_admin_path($pdo)` helper in `auth_helpers.php` — reads `admin_path` setting
- Router catch in `router.php` — catches custom admin paths and serves from `dashboard/`
- Path guard in `dashboard/index.php` — 404s if request URI doesn't match configured admin_path
- `FRONTEND_404_PATH` constant — all admin 404s render `app/frontend_404.php`
- JS global `window.ADMIN_PATH` (set in `app/layout.php`) — used by static JS files for AJAX calls

## Entrypoints

- **Frontend:** `public/router.php` (front controller, bootstraps everything)
- **Admin:** `dashboard/index.php` (via router catch only — no physical path in web root)
- **Layout:** `app/layout.php` (slot-based theme rendering)

## Boot order

```
public/router.php
  → app/bootstrap_core.php           (env, DB, helpers, session, locale bootstrap)
  → cfg/config.php                   (.env via env.php, DB via db.php → $pdo,
                                      helpers in cfg/helpers/, session via session.php)
  → app/bootstrap_theme.php          (theme helper, widget helper, asset_url)
  → route matching
```

**Welcome guard:** If `cfg/.env` doesn't exist (fresh install), `bootstrap_core.php` shows a standalone HTML welcome page with a link to `/pondasi/` — no 500 error.

**Locale bootstrap:** After DB is available, `bootstrap_core.php` reads two settings:
- `site_language` — language for the admin dashboard UI (stored in `__APP_ADMIN_LOCALE`).
- `content_default_language` — default language for site content/URLs (stored in `__APP_DEFAULT_LOCALE` and returned by `default_locale()`). Falls back to `site_language` if not set.

It then calls `set_locale($contentDefault)` so the public frontend uses the content default, while `dashboard/index.php` re-applies `site_language` for admin users.

`$pdo` is created in `cfg/db.php` and is available as `$pdo` global + `$GLOBALS['pdo']`. All controllers receive it as parameter.

## Routing (`public/router.php`)

| Prefix | Controller | Notes |
|---|---|---|
| (empty) | `index.php` | Homepage |
| `{login_path}` | `dashboard/auth/login/index.php` | Custom login path (configurable in settings) |
| `{register_path}` | `dashboard/auth/register/index.php` | Custom register path (configurable in settings) |
| `{admin_path}` | `dashboard/index.php` (via router) | Custom admin path (configurable in settings; default: `dashboard`) |
| `/private/media/` | `PrivateMediaController` | Private image serving via PHP stream |
| `/private/file/`, `/private/pdf/` | `PrivateFileController` | Private file serving + PDF.js viewer |
| `/author/` | `AuthorController` | |
| `{category_path}` | `CategoryController` | Configurable nested category collection path |
| `/YYYY/` | `ArchiveController` | Year/month archive |
| `sitemap*.xml`, `/content_list.xml` | `SitemapController` | Sitemap index, paginated content-item maps, and the fixed collection-landing urlset |
| `{posts_list_path}` or compatibility alias `/posts/` | `PostController::listArticles()` | Configurable article collection path |
| `{pages_list_path}` | `PageController::listPages()` | Configurable page collection path |
| fallback slug | `PostController::dispatchBySlug()` | Single post/page by slug |

All controllers are in `app/controllers/`, all are static methods.

**Login/register path matching:** The router uses `auth_path_matches()` from `cfg/helpers/auth_helpers.php` which compares the normalized request URI against the configured path. Paths can be anything like `masuk`, `login`, `pintu/rahasia/masuk`. Since admin files are outside `public/`, nginx/Apache always falls through to the router, which includes the fixed internal entrypoint under `dashboard/auth/`. Internal filenames never determine the configured public URL.

## Admin (`dashboard/` — outside web root)

- Entry: `dashboard/index.php` — path guard (matches `admin_path` setting) + session check + DB status check
- Admin pages: `dashboard/admin/` — each requires `_guard.php` and applies the action-specific dynamic permission/scope or Site Owner guard. Legacy role guards remain only where the current endpoint contract requires them.
- Admin layout: `dashboard/theme/adiwira/layout.php` (requires `DASHBOARD_CONTEXT` defined)
- Admin pages can be loaded via AJAX (no layout) or navigation (with layout); `adiwira_is_navigate_request()` detects this
- `ADMIN_BASE_PATH` constant — used for all internal navigation links (`$base = ADMIN_BASE_PATH;` replaces old `dirname(SCRIPT_NAME)`)
- `get_admin_path($pdo)` helper — reads `admin_path` setting, used in login/register pages for redirects
- `FRONTEND_404_PATH` constant — resolves to `app/frontend_404.php` for all admin 404s
- Static assets at `/static/dashboard/` + `/static/` (absolute paths, no `$base_url` prefix)

### Details panel extension contract

The resizable right-side dashboard panel is a stable extension surface. Plugins must register its hooks from their normal bootstrap entrypoint, not from a page template. Panel hooks run only after dashboard identity and `core.dashboard.access` checks; they do not grant access to a page or resource.

`admin_details_context` filters the schema-1 context before any other panel hook. It may append extension-owned keys, but Core restores these protected keys after filtering: `schema`, `page`, `page_valid`, `mode`, `entity_id`, `user_id`, `request_method`, `admin_base_path`, `is_plugin_page`, `plugin`, and `plugin_title`. The filter receives `($context, $pdo)`.

Other extension points:

- `admin_details_visible` filters a strict boolean and receives `($visible, $context, $pdo)`. Returning `false` removes the panel, toggle, and layout column for that request.
- `admin_details_core_content` filters the complete Core HTML string and receives `($html, $context, $pdo)`. Return `''` to suppress only Core content.
- `admin_details_before($context, $pdo)` renders before Core content.
- `admin_details($context, $pdo)` is the backward-compatible primary content action after Core content.
- `admin_details_after($context, $pdo)` renders after the primary action.

Context and visibility filters run before page dispatch so the header can omit disabled panel chrome; they must not emit resource data. Render actions run after successful page dispatch. Panel filters and actions isolate listener exceptions, discard partial output from failed render listeners, log failures, and continue with remaining listeners. Plugins remain responsible for authorization checks and escaping their own output. Example:

```php
add_filter('admin_details_core_content', function (string $html, array $context, PDO $pdo): string {
    return $context['page'] === 'plugin/example/report' ? '' : $html;
}, 10);

add_action('admin_details', function (array $context, PDO $pdo): void {
    if ($context['page'] !== 'plugin/example/report') return;
    echo '<section class="example-details"><h3>' . h(__('Report details')) . '</h3></section>';
});
```

### Asset detail action contract

Media and File detail pages and their modal variants expose validated non-destructive links through the `admin_asset_detail_actions` filter. The filter receives `($items, $context, $pdo)`. Context schema 1 contains `resource`, `surface`, `id`, `title`, `filename`, `visibility`, `storage_disk`, `access_scope`, `is_public`, `public_url`, and `actor_id`. `public_url` is non-null only when visibility, storage disk, and access scope are all public and the URL is a safe root-relative path.

Return a list of items containing `key`, `label`, `url`, and optional `title`. Core accepts at most eight unique, bounded actions whose URL targets a valid route under the configured dashboard path. The filter does not grant access; plugins must check their own permissions before returning an action.

### Dashboard home notice contract

Core and plugins add structured banners below the dashboard home heading through the `dashboard_home_notices` filter. The filter receives `($items, $context, $pdo)`. Context schema 1 contains `surface` (`dashboard.home`), `user_id`, `is_site_owner`, `can_manage_layout`, `admin_base_path`, and `locale`.

Append list items with a stable namespaced `id`, `message`, optional `title`, `type` (`info`, `success`, `warning`, or `error`), optional Core icon (`bell`, `circle-check`, `alert-triangle`, `circle-x`, or `shield-check`), optional `revision`, optional `dismissible` boolean, and an optional action containing `label` plus a root-relative or HTTPS `url`. Core escapes all text, validates links, keeps at most twelve unique notices, isolates listener failures, and does not allow a filter to remove Core-seeded notices. Dismissal is stored in the browser per user, notice ID, and revision; increment `revision` when changed content must be shown again. The hook grants no authority, so listeners must perform their own permission checks.

```php
add_filter('dashboard_home_notices', function (array $items, array $context, PDO $pdo): array {
    if (!current_user_can($pdo, 'plugin.example.settings.manage')) return $items;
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

## Auth & Session (`cfg/session.php`)

- `is_logged_in()` — checks `$_SESSION['user_id']` + fingerprint (UA hash)
- `ensure_session_started(false)` — resume only, no auto-create
- `login_user($id, $email)` — creates session, regenerates ID, sets cookie
- `logout_user()` — clears + destroys session on multiple paths
- Authenticated sessions are registered in `user_sessions` by the privacy-safe correlation hash; PHP transport session IDs are never persisted.
- Registry validation runs before cookie refresh or session-ID rotation. Missing, revoked, expired, or unavailable registry state fails closed and clears the local session.
- `core.sessions.manage` is scoped; users manage their own sessions, while authorized administrators can manage permitted targets. Only a Site Owner can manage another Site Owner's sessions.
- Session management UI is at `dashboard/admin/sessions/index.php`; password changes, account locks, and account deletion revoke affected sessions transactionally.
- `users.role` retains the compatibility hierarchy `author` < `editor` < `admin`; current authorization is determined by database-backed role assignments, permission grants/scopes, and the separate Site Owner identity.
- Session cookie config is in `.env`: `SESSION_NAME`, `SESSION_COOKIE_DOMAIN`, `FORCE_HTTPS`, `SESSION_ALLOW_INSECURE_COOKIES`
- With `FORCE_HTTPS=1` + nginx `fastcgi_param HTTPS on` (see `SERVER_SETUP.md`)
- CSRF: stateless HMAC for public endpoints, session-backed for admin; `csrf_token()` / `csrf_check()`

### Login/Register pages

- **Login:** `dashboard/auth/login/index.php` (outside web root) — standalone HTML page, configurable brute-force protection, adaptive reCAPTCHA, and blocked IP/email detection. Guard checks `login_path` against the request URI.
- **Register:** `dashboard/auth/register/index.php` (outside web root) — standalone HTML page, can be disabled entirely (`registration_enabled`), supports optional admin approval (`is_locked`), and uses the shared reCAPTCHA verifier. Guard checks `register_path`.
- Both use `get_admin_path($pdo)` for redirects after login/register.
- Login customization filters: `jy_login_title`, `jy_login_logo_url`, and `jy_login_logo_link`.
- The login favicon uses the site's `favicon_url` setting. A missing or blank value falls back to the filtered login logo. The browser determines the image type.
- Login extension actions in render order: `jy_login_head`, `jy_login_before_main`, `jy_login_before_form`, `jy_login_form`, `jy_login_after_form`, `jy_login_footer`, and `jy_login_after_main`. Each receives the active `PDO` instance.
- The two main actions run inside the body immediately before and after `<main id="site-main">`. Extensions can render a header, navigation or footer there. Core keeps its standalone layout by default. Cover this contract with `php tests/login_render_contract.php`.

### Settings (`settings/auth.php`)

- Registration on/off, approval required, reCAPTCHA toggle
- reCAPTCHA sitekey/secret stored in DB (fallback to `.env` if empty)
- Brute-force: max attempts + block duration
- `login_path`, `register_path`, `admin_path` — fully custom relative paths
- Login attempts table with pagination and delete (modal, admin only)

## Theme system

- The Core-managed system theme lives in `public/views/themes/default/`; additional themes such as `adam` are installed and updated through the Theme Store
- Slot-based rendering: `assignments` table maps `slot_key` → theme_id or custom_post_id
- `render_slot($pdo, 'slot_key', ...)` → `resolve_template()` → slot-to-file mapping + variable interpolation
- Slots: `header`, `footer`, `sidebar`, `main.homepage`, `list.post`, `single.post`, etc.
- `$context_for_layout` variable determines which main slot renders
- Fallback chain: assigned theme → active theme → `default` theme
- Widgets search: active theme → default theme → `public/views/widget/`
- **Theme Zones**: Blogspot-style visual layout editor. Themes declare `layout` in `theme.json` with zones (`header`/`footer`) and positions (e.g. header: `logo`, `nav`, `controls`). Header/footer theme files call `theme_zone_render_position()` and fall back to hardcoded HTML when a position has no gadgets. Admin `Customize` shows the layout grid; gadgets can be added, configured, reordered, and removed per position. The authoritative built-in gadget registry is `theme_zone_default_widget_types()` in `cfg/helpers/theme_zones.php`.
- An active theme may provide a fixed `theme.php` entry point for request-local registrations such as Theme Sections, custom slots, and Theme Zone gadget filters. Core loads it once after active plugins on public requests and only after dashboard authorization on admin requests; no database migration or manifest command is involved.

### Public asset ownership

- Theme-specific browser files belong under `public/views/themes/{folder}/assets/`; the `default` folder is Core-owned and other theme folders are package-owned.
- `public/static/assets/` is the shared Core frontend namespace for dependencies such as animations, public code-block handling, and bundled fonts. It is not an alternate default-theme asset directory.
- `public/static/js/` is the stable Core application/editor namespace. Its editor and selector URLs are consumed by dashboard pages and allowlisted plugin dependency IDs, so do not move them into `static/assets/` as a cosmetic cleanup.
- `public/static/dashboard/`, `public/static/components/`, and the standard `public/static/vendor/` trees are Core-owned. Plugins publish only under `public/static/plugins/{name}/` through `static.copy`.
- Dated `public/static/img/YYYY/`, `public/static/files/`, and generated sitemaps are site-owned. Undated branding and fallback images under `public/static/img/` are Core-managed unless a deployment manifest explicitly owns them.
- Before deleting a Core public asset, search source, theme/plugin manifests, tests, stored database values, and available access logs. Regenerate `tools/cms-manifest.json` after an intentional removal; the previous release ZIP remains immutable until a new release is authorized.

### Theme Customizer (v2.3.13)

- Theme declares editable sections in `theme.json`:
  ```json
  "customizer": {
    "sections": {
      "header": {
        "label": "Header",
        "fields": {
          "logo": {"type": "image", "label": "Logo image"},
          "nav_menu": {"type": "menu", "label": "Navigation menu"},
          "show_theme": {"type": "toggle", "label": "Show theme selector"},
          "show_lang": {"type": "toggle", "label": "Show language selector"},
          "show_search": {"type": "toggle", "label": "Show search box"}
        }
      },
      "footer": {
        "label": "Footer",
        "fields": {
          "footer_text": {"type": "textarea", "label": "Footer / copyright text"},
          "footer_menu": {"type": "menu", "label": "Footer menu"},
          "footer_sidebar_zone": {"type": "sidebar_zone", "label": "Footer sidebar zone"},
          "show_social": {"type": "toggle", "label": "Show social icons"}
        }
      }
    }
  }
  ```
- Supported field types: `image` (URL + preview), `menu` (dropdown from Menu Manager), `sidebar_zone` (dropdown from Sidebar Settings), `textarea`, `text`, `toggle`.
- Values stored per-theme in settings key `theme_mods_{folder}` (JSON).
- Helpers (`cfg/helpers/theme_customizer.php`): `theme_mod($key, $default)`, `theme_mods_all()`, `theme_mods_save()`, `theme_customizer_fields($folder)`.
- Admin page: `admin/themes/customize` — polished per-section cards, live logo preview, dropdowns reuse Menu Manager and Sidebar Settings. Link "Customize" under Themes (admin only).
- Themes that declare `customizer.sections.main.fields` without a `layout` receive a settings-only panel; Core skips Theme Zone partial discovery and gadget/sidebar controls for that mode.
- Themes consume via `theme_mod('logo')`, `theme_mod('nav_menu')`, `theme_mod('show_search', true)`, `theme_mod('footer_text')`, `theme_mod('footer_sidebar_zone')`, etc. Defaults must preserve original behavior when no mods set.
- Legacy flat format (`customizer: {"logo": true, "nav_menu": true, "controls": [...]}`) is auto-converted to sections for backward compatibility.
- `theme_customize_actions($themeRow, $context, $pdo)` renders isolated theme-level workflow guidance above the Customize canvas. `theme_zone_item_summary($item, $context, $pdo)` renders a persistent summary below each gadget editor, while `theme_zone_item_editor_actions` remains the expanded-editor fallback. Persistent summaries may contain escaped text and dashboard-local links but no form controls; Core rejects form/input/button/select/textarea markup so the surrounding gadget save form remains valid. These hooks grant no authority; extensions must reauthorize and bind navigation to the exact registered theme or gadget identity.

### Theme Zones (v2.3.17)

- Blogspot-style visual layout editor for themes. Admin page: `admin/themes/customize`.
- Themes declare `layout` in `theme.json` with zones, positions, and optional `defaults` (gadgets to pre-fill when clicking **Load Default Layout**).
- Table: `theme_zone_items` (`theme_folder`, `zone_slug`, `position`, `type`, `title`, `config`, `ordering`, `active`). Each theme has its own isolated gadget rows; switching themes does not leak gadgets across themes.
- Migration `010-theme-zone-theme-folder.sql` adds `theme_folder` column and backfills existing rows with the active theme.
- Helper: `cfg/helpers/theme_zones.php` — `theme_zone_items()`, `theme_zone_layout()`, `theme_zone_discover_partials()`, `theme_zone_partial_positions()`, `theme_zone_render()`, `theme_zone_render_position()`, `theme_zone_has_position()`, `theme_zone_add_item()`, `theme_zone_delete_item()`, `theme_zone_set_order()`, `theme_zone_toggle_item()`, plus `theme_zone_render_title()`, `theme_zone_content_align()`, `theme_zone_universal_defaults()`.
- Built-in gadgets are declared by `theme_zone_default_widget_types()`; plugins may add more through `theme_zone_widget_types`. All registered gadgets support universal title/alignment settings (`_title_tag`, `_align_title`, `_align_content`).
- Admin UI shows a full-page canvas: Header band → Main row (partial selector + Sidebar) → Footer band. Partials are discovered automatically from `main/**/*.php`. Supports drag & drop between positions, multi-row positions, and gadget configuration.
- Theme template files check `theme_zone_has_position()` and use `theme_zone_render_position()`; positions without gadgets fall back to the theme's original hardcoded HTML.
- Migrations: `schema/migrations/008-theme-zones.sql` + `009-theme-zone-position.sql` + `010-theme-zone-theme-folder.sql` (also in `schema/default.sql`).

The `themes` table has `store_url` and `store_slug` columns for update checking against a remote store:

- `read_theme_manifest($folder)` includes `store` block from `theme.json` (returns `store_url` + `store_slug`)
- `register_theme_in_db($pdo, $folder, $manifest)` stores `store_url`/`store_slug` from manifest's `store` key
- `register_all_themes_from_fs($pdo)` auto-registers all themes from filesystem
- Theme update flow: Check Updates → `register_all_themes_from_fs()` → `ThemeStoreClient::checkUpdates()` fetches `{store.url}/{store.slug}/version.json` → banners by folder name → applyUpdate()
- `install_theme_from_zip($pdo, $zip, $overwrite)` includes `store` in `manifestForDb`
- Theme updates keyed by **folder name** (not manifest name or store slug)

### Theme operation and update extension contract

- Normal public and dashboard requests acquire a shared reader on `THEME_LIFECYCLE_LOCK_KEY` (`0-theme-lifecycle`) immediately after the lock helpers load and retain it through request shutdown. This covers plugin discovery/bootstrap/routes and theme executable discovery/rendering. Lifecycle writers acquire that global key exclusively first, followed by exact affected folder keys, and release in `finally`. A request upgrading to a writer releases only its own shared reader before taking the global exclusive lock; it never upgrades `flock` in place, and the reader resumes after the writer set is released. Exclusive re-entry by the same request still fails fast. Use `theme_lifecycle_lock_keys([$folder])` with `theme_operation_acquire()` only at top-level operations. Lock filenames are SHA-256 hashes of validated exact basenames, allowing safe legacy folder names without path interpolation.
- Use `cfg/helpers/runtime_storage.php` for runtime modes and file creation. Keep all workers on one lock path and model: `single` (one owner, `0700/0600`) or `group` (trusted writers, `02770/0660`, checked effective group if setgid is unavailable). Never bypass locking, silently replace a lock inode or widen permissions recursively. Test both models, restricted PHP and rejection paths with `php tests/runtime_storage_contract.php`. See `SERVER_SETUP.md`.
- `theme_update_preflight` receives `($state, $folder, $cachedUpdate, $completeInstalledManifest, $pdo)`. State schema 1 contains `issues` and caller `decisions`; Core validates the complete result and allows an update only when no blocking unresolved issue remains.
- `theme_delete_preflight` receives `($state, $themeRow, $completePhysicalManifest, $context, $pdo)` after Core locks the exact registered theme row and before assignments or theme records change. State is exactly `['allowed' => bool, 'message' => string]`; denial is monotonic, malformed output or exceptions fail closed, and listeners must not change transaction ownership. Context schema 1 includes the operation, actor, Theme Manager source, and whether physical-file deletion was requested.
- `theme_install_completed($folder, $completeManifest)` and `theme_update_completed($folder, $oldVersion, $newVersion, $completeManifest)` run while the operation lock is held. Listener exceptions are logged and do not reverse a successful operation.
- `theme_manager_theme_actions($themeRow, $completePhysicalManifest, $context)` renders extension-owned actions in each installed theme card. Context includes folder/state flags, cached update metadata, user ID, admin base path, and return URL. Each extension must render one owner-labelled action group rather than loose buttons; Core uses blue, while extensions own a distinct accessible label and visual identity.
- Theme update decisions are untrusted bounded maps. Extensions must bind choices to the issue's 64-hex `state_token`; apply always reruns preflight under lock and has no bypass.
- Lifecycle observers use `do_action_isolated()` so every listener runs even if an earlier listener throws. The helper returns structured errors for caller logging.
- `plugin_state_change_preflight($state, $name, $operation)` is enforced centrally by plugin disable and delete/uninstall operations. State is exactly `['allowed' => bool, 'message' => string]`; malformed output or exceptions deny the operation and populate `plugin_last_error()`.
- Theme and plugin updates build validated private trees beside the live directory and publish portably while holding the global exclusive lifecycle lock. Publication renames the exact old tree to a unique same-parent `.package-publication-recovery-*` path, renames the complete stage to the target, verifies both identities, and retains the old path until all post-publication work succeeds. Rollback uses the same guarded two-rename sequence and exact identity checks. Shared request readers and other writers remain blocked, so cooperating requests observe only a complete old or complete new executable tree.
- A process killed between the two renames can leave the target temporarily absent and the known-good old tree in the clearly named recovery path. The next lifecycle publication detects any such path and fails closed without deleting it; an operator must inspect and restore or archive the exact tree manually. This narrow process-kill residual is the only missing-target window for cooperating deployments. Fresh plugin installs still persist disabled state before their single-rename publication.

### Installed theme PHP source editor

- `cfg/helpers/theme_source.php` exposes `ThemeSourceService` through `theme_source_service(PDO $pdo)`. It inventories and reads registered-theme PHP, edits existing files only, stores durable revisions/baselines, exports protected source, and never executes unsaved PHP.
- Dashboard source routes are Site Owner-only and also require `core.themes.manage`. Default/system themes are read-only. Active, assigned, and Store-managed themes require explicit risk acknowledgement.
- Browser requests use opaque file IDs and target tokens, never filesystem paths. Mutations take global-first lifecycle locks followed by the private source lock, lint a same-directory durable stage, preserve safe metadata, atomically replace, invalidate OPcache and Site Health, then emit isolated `theme_source_changed($event, $pdo)`.
- Theme Assign builds each registered-theme slot Edit link from `ThemeSourceService::inventory()` and the exact canonical slot template; it never recreates opaque IDs or links a missing selected-theme file to an implicit fallback owner. Custom Theme Template links use integer post IDs and a validated return to Assign. Assignment choices remain drafts until the sticky Apply bar is submitted.
- `theme_source_edit_policy($state, $themeRow, $context, $pdo)` is monotonic and fail-closed. State is exactly `['allowed' => bool, 'message' => string]`; context schema 1 names the operation and source identity. `theme_source_editor_actions($themeRow, $context, $pdo)` adds isolated Site Owner editor actions, while `theme_source_editor_context($themeRow, $context, $pdo)` renders contextual information beneath the selected file heading. Both receive bounded exact `slot_keys` for the selected source. Extensions render owner-labelled `theme-source-action-group` markup, escape every label, URL, and contextual value they emit, and reauthorize their destination independently. Context panels may contain text and dashboard-local links but no form controls; source save/revision controls remain Core-only.
- Core baselines live under private `cfg/var/theme-source/`. Install/update completion captures a baseline. Existing canonical Store themes use exact-version release hashes for lazy capture when available, so observed drift is not blessed. Store updates block on changed or unverified PHP until a state-token-bound destructive replacement is selected; Core never merges or reapplies local executable changes.
- Legacy Theme Builder records under `cfg/var/theme-builder/.baselines` and `.revisions` are not imported because their schemas and root identities are plugin-owned. Core leaves them untouched for Theme Builder to read or export; they are not shown in Core revision history.

## Theme Authoring Guide (Customize / Theme Zones)

This guide is for theme developers who want to support the visual Customize editor (`admin/themes/customize`).

### File structure

```
public/views/themes/{folder}/
├── theme.json          # manifest + layout contract
├── theme.php           # optional request-local registrations; must not render output
├── assets/
│   ├── css/style.css
│   └── js/script.js
├── header.php          # zone: header
├── footer.php          # zone: footer
├── sidebar.php         # optional sidebar
├── partials/
│   └── shortcodes/
│       └── section/    # reusable Theme Section renderers
└── main/
│   ├── homepage.php    # partial: main.homepage
│   ├── search.php      # partial: main.search
│   ├── 404.php         # partial: main.404
│   ├── single/
│   │   ├── post.php    # partial: single.post
│   │   └── page.php    # partial: single.page
│   ├── list/
│   │   ├── post.php    # partial: list.post
│   │   ├── category.php # partial: list.category
│   │   └── ...
│   └── index/
│       └── category.php # partial: index.category
```

### `theme.json` layout contract

The `layout` key tells the Customize editor which zones/positions exist and how to render the admin canvas. It does **not** store user data — user data lives in `theme_zone_items`.

```json
{
  "folder": "mytheme",
  "name": "My Theme",
  "layout": {
    "header": {
      "label": "Header",
      "columns": 3,
      "positions": {
        "logo":    { "label": "Logo" },
        "nav":     { "label": "Navigasi" },
        "controls":{ "label": "Controller" }
      },
      "defaults": { ... }
    },
    "footer": {
      "label": "Footer",
      "positions": {
        "about":     { "label": "About/Logo", "row": 1, "align": "left" },
        "pages":     { "label": "Pages",      "row": 1, "align": "center" },
        "social":    { "label": "Social",     "row": 1, "align": "center" },
        "copyright": { "label": "Copyright",  "row": 2, "align": "center" }
      },
      "defaults": { ... }
    },
    "single.post": {
      "label": "Single Post",
      "columns": 1,
      "positions": {
        "before_content": { "label": "Sebelum Konten" },
        "after_content":  { "label": "Sesudah Konten" }
      }
    },
    "list.post": {
      "label": "Post List",
      "columns": 1,
      "positions": {
        "before_loop": { "label": "Sebelum Daftar" },
        "after_loop":  { "label": "Sesudah Daftar" }
      }
    }
  }
}
```

Position options:

| Key | Type | Default | Description |
|-----|------|---------|-------------|
| `label` | string | — | Label shown in the admin canvas. |
| `row` | int | `1` | Row grouping for multi-row zones (e.g. footer row 1 + row 2). |
| `align` | `left`\|`center`\|`right` | `center` | Frontend alignment hint for the position cell. |
| `grid` | string | — | (legacy header only) CSS grid area like `1 / 2`. Prefer `columns` + `row`. |

Zone-level options:

| Key | Description |
|-----|-------------|
| `columns` | Number of columns in the admin canvas (1–5). Visual only; templates are free to use any CSS. |
| `defaults` | Gadgets pre-filled when user clicks **Load Default Layout**. Format: `{ "position": { "type": "tz_html", "title": "...", "config": {...} }` or array for multiple gadgets per position. |

### Rendering zones in templates

Always check `theme_zone_has_position()` first, then render with `theme_zone_render_position()`. Provide fallback HTML so the theme still works when a position has no gadgets or when the active theme has no `layout` declared.

```php
<?php if (function_exists('theme_zone_has_position') && theme_zone_has_position($pdo, 'header', 'logo')): ?>
  <?= theme_zone_render_position($pdo, 'header', 'logo') ?>
<?php else: ?>
  <!-- fallback hardcoded logo -->
  <a href="/" class="brand">My Theme</a>
<?php endif; ?>
```

For full zones (all positions in one call):

```php
<?= function_exists('theme_zone_render') ? theme_zone_render($pdo, 'header') : '' ?>
```

### Partials discovery

Any PHP file inside `main/` becomes a partial selectable in Customize. Examples:

| File | Partial slug | Positions (if not declared in `theme.json`) |
|------|--------------|---------------------------------------------|
| `main/homepage.php` | `main.homepage` | `before`, `after` |
| `main/search.php` | `main.search` | `before_loop`, `after_loop` |
| `main/single/post.php` | `single.post` | `before_content`, `after_content` |
| `main/list/post.php` | `list.post` | `before_loop`, `after_loop` |
| `main/index/category.php` | `index.category` | `before_loop`, `after_loop` |

Files starting with `_` are ignored. Subfolders become dotted slugs (`dir.file` → `dir.file`).

### Legacy post-aware gadgets

`tz_post_author` and `tz_post_meta` remain registered for stored layouts but are not offered for new additions. They read `$GLOBALS['jy_current_post']`; templates rendering legacy rows must set it before rendering the zone:

```php
<?php $GLOBALS['jy_current_post'] = $post; ?>
<?= theme_zone_render_position($pdo, 'single.post', 'after_content') ?>
```

If the global is not set, these gadgets render empty string.

### Built-in gadget reference

| Gadget | Purpose | Key config keys |
|--------|---------|-----------------|
| `tz_html` | Raw HTML / CodeMirror editor. | `html` |
| `tz_richtext` | WYSIWYG via Quill. | `html` |
| `tz_image` | Image with media picker. | `src`, `alt`, `link`, `max_width` |
| `tz_nav_menu` | Menu from Menu Manager. | `menu`, `menu_class`, `depth`, `ul_attr` |
| `tz_search` | Search form. | `placeholder`, `button` |
| `tz_theme_toggle` | Light/dark toggle. | — |
| `tz_pages` | List of published pages. | `pages[]`, `list_class` |
| `tz_articles` | Published article list with optional source filters. | `author_id`, `category_id`, `limit`, `list_class` |
| `tz_theme_content` | Selected published Theme Content links. | `items[]`, `list_class` |
| `tz_social` | Social icon links. | `enabled[]`, `links` |
| `tz_sidebar_zone` | Embed a Sidebar zone. | `zone` |
| `tz_post_author` | Legacy author box retained for stored layouts. | `show_avatar` |
| `tz_post_meta` | Legacy date/read-time row retained for stored layouts. | `show_date`, `show_updated`, `show_read_time` |

All gadgets support universal settings: `_title_tag` (`div`/`h1`–`h6`), `_align_title` (`left`/`center`/`right`), `_align_content` (`left`/`center`/`right`). Definitions with `addable: false` remain renderable and editable for stored layouts but are omitted from Add Gadget and rejected by its mutation handler.

### Adding custom gadgets (plugin/theme)

Themes place these filters in their optional root `theme.php`; plugins place them in `plugin.php`. Core loads only the active theme's entry point, so its gadgets appear in Customize and on the frontend without a companion plugin. The entry point receives `$pdo`, `$theme_folder`, and `$theme_root`, must not emit output, and must not perform schema migration or persistent setup.

Use filters so the gadget appears in the Customize "Add gadget" dropdown and renders correctly.

```php
// Register gadget type
add_filter('theme_zone_widget_types', function(array $types): array {
    $types['tz_hello'] = [
        'label' => __('Hello World'),
        'desc'  => __('Simple hello gadget.'),
        'default_config' => ['message' => 'Hello'],
    ];
    return $types;
});

// Render gadget. add_filter() accepts only hook, callback, and optional priority.
add_filter('theme_zone_render_widget', function(string $html, string $type, array $config, PDO $pdo): string {
    if ($type !== 'tz_hello') return $html;
    $msg = htmlspecialchars((string)($config['message'] ?? 'Hello'), ENT_QUOTES, 'UTF-8');
    return '<p class="tz-hello">' . $msg . '</p>';
}, 10);
```

If a gadget is registered with `sidebar_widget_types`/`render_sidebar_widget` filters, it will also work in sidebar zones.

Sidebar widgets may expose bounded per-instance controls in Sidebar Settings by
adding `config_fields` to their `sidebar_widget_types` definition. Core accepts
at most twelve `number` or `select` fields, validates submitted values, and
preserves extension-owned config keys that are not browser-editable. Labels and
option text must already be localized by the registering extension.

```php
'default_config' => ['period' => '30', 'limit' => 5],
'config_fields' => [
    'period' => ['label' => __('Period'), 'control' => 'select', 'options' => ['1' => __('Today'), '30' => __('30 days')]],
    'limit' => ['label' => __('Item limit'), 'control' => 'number', 'min' => 1, 'max' => 20],
],
```

### Reusable Theme Sections

Canonical themes must expose each substantial homepage block as a Theme Section. Register semantic `home.*` names from the root `theme.php`, keep one renderer per name in `partials/shortcodes/section/{name}.php`, and make `main/homepage.php` a thin composition layer that calls `render_theme_section()`. Theme Zones remain insertion points around those blocks; they do not replace the reusable sections.

```php
// theme.php
register_theme_section('home.hero', [
    'label' => __('Homepage Hero'),
    'repeatable' => false,
]);

// main/homepage.php
echo render_theme_section('home.hero', [], $pdo, ['slot' => 'main.homepage']);
```

Put non-Preset theme queries and shared derived data in an underscore-prefixed helper such as `partials/shortcodes/section/_home.php`, cache them for the request, and require that helper from each renderer. Reusable post-list queries belong in Shortcode Presets instead. The helper must support section previews and shortcode rendering independently of homepage composition. Files beginning with `_` are implementation details and are not editable sections.

Registered renderers are editable at `?page=admin/shortcodes/index&tab=layouts&scope=section` and reusable in content with `[[widget:theme_section name="home.hero"]]`. Preserve the theme's empty states, localization, URL helpers, media fallback, Customizer values, and existing Theme Zone order when extracting a monolithic homepage.

Published Shortcode Presets are the supported data layer for reusable post-list sections. The database record owns the persisted query and selected Collection Layout. Call `render_shortcode_preset($pdo, 'preset-slug', [], $context)` from the Theme Section renderer by default. Trusted PHP may pass bounded request-local overrides for an intentional context; overrides do not mutate or transfer ownership of the saved Preset, and independently managed variants should use separate Presets. The dashboard's Preset **Build Section** action and **Post List Section** starter generate the no-override composition; do not duplicate the preset query inside the section.

Collection Layout discovery returns the runtime file's `global` or `theme` ownership so the Site Owner editor can recompute its directory without accepting filesystem paths from the browser. Preset and Collection Layout previews render in a script-free sandboxed document with active-theme manifest styles. Themes and plugins may append context-specific stylesheet URLs through `shortcode_collection_preview_styles($styles, $themeFolder, $pdo, $context)`; context includes `layout`, `source`, `surface`, preview mode, available preset identity, and resolved layout ownership.

### Builder integration (theme-builder / jyavani-builder / form-builder)

Theme Zones expose two filter-based extension points so builder plugins can register their own gadgets. Builder plugins running inside the dashboard should call the PHP helpers directly instead of using a public HTTP API.

**Gadget registry filter:** `theme_zone_widget_types`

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

**Gadget renderer filter:** `theme_zone_render_widget`

```php
add_filter('theme_zone_render_widget', function(string $html, string $type, array $config, PDO $pdo): string {
    if ($type !== 'tz_my_block') return $html;
    return '<div class="tz-my-block">' . htmlspecialchars((string)($config['foo'] ?? '')) . '</div>';
}, 10);
```

Built-in gadgets render through the same filter chain at priority 10. Use a higher priority to override a built-in renderer, or lower priority to provide a fallback.

PHP helpers available anywhere after bootstrap:

- `theme_zone_render(PDO $pdo, string $zone, ?string $folder = null): string`
- `theme_zone_render_position(PDO $pdo, string $zone, string $position, ?string $folder = null): string`
- `theme_zone_has_position(PDO $pdo, string $zone, string $position, ?string $folder = null): bool`
- `theme_zone_widget_types(): array`
- `theme_zone_render_widget(PDO $pdo, string $type, array $config): string`

### Best practices

1. **Never hardcode user-editable content.** Put it in `theme_zone_items` (via `layout.defaults` or let users add gadgets). Hardcode only the HTML skeleton (rows, columns, containers).
2. **Always provide fallback HTML.** If a position has no gadgets, the theme must still render correctly.
3. **Use `theme.json` `align` for footer cells**, but apply the actual CSS in your theme. The value is just a hint; your template decides how to use it.
4. **Keep `columns` as a visual hint** for the admin canvas; do not let it force your frontend CSS grid.
5. **Test `layout.defaults`** by clicking **Load Default Layout** on a fresh install or after deleting all gadgets.
6. **Run the PHP contract suite and browser checks** after changing theme structure.

## Content & Shortcodes

Before publishing Articles, uploading featured media, assigning categories, or
preparing multilingual content, read and follow [`PUBLISHING.md`](PUBLISHING.md).
It defines the generic local-first editorial workflow, Media Library and
thumbnail contract, optional Content Translation capability detection,
verification requirements, and production safety boundary. A downstream site's
more specific publishing contract takes precedence.

- Posts/pages share `posts` table; `type` column: `article`, `page`, `theme`, `sc_preset`
- A Shortcode Preset is the reusable database record: it owns the persisted content query and selects one Collection Layout.
- A Collection Layout is only the PHP renderer for a Preset result list. Layouts are either global Core/site files or active-theme-owned files; they are not independently selectable sidebar widgets.
- A Theme Section is a semantic, theme-owned page partial. It may compose a published Preset through `render_shortcode_preset()` and owns the surrounding wrapper. Bounded trusted runtime overrides affect only that render call and do not change the Preset's stored query, selected Collection Layout, or ownership.
- The sidebar `Published Preset` widget stores a published Preset slug. Runtime rendering follows `sidebar item -> Preset -> Collection Layout`; whether it is visible still depends on the active theme rendering that sidebar zone.
- Stored status: `draft`, `published`, `private`. Article/Page scheduling is represented by stored `draft` plus non-null `publish_at_utc`; dashboard UI exposes the derived `scheduled` status only when the opt-in `content_scheduling_enabled` setting allows new schedules. Lists retain visibility of existing scheduled rows.
- Hierarchical categories via `categories.parent_id`
- Shortcodes in post content are expanded at render time:
  - `[[widget:name key=val]]` → `widget_expand_shortcodes()`
  - `[post_cat_shortcode category="..." layout="cards"]` → `post_cat_shortcode_expand()`
  - `[private_pdf id="123"]` → `private_file_shortcode_expand()`
  - `[video id="789"]` → `video_shortcode_expand()`

## Private files

- Media images: `private_files/media/{year}/{month}/{file}` served by `PrivateMediaController`
- Other files: `private_files/files/{path}` served by `PrivateFileController`
- Both stream via PHP (`fopen`/`fread`), not nginx static serving
- Access: an asset is public only when visibility, disk, and scope are all public. Protected `editorial`/`admin` scope currently uses authenticated legacy role hierarchy checks.
- Private PDFs require signed time-limited token (`t` param) for raw streaming
- Uploads go through `dashboard/admin/upload_image.php` and `upload_file.php`

## Database

### Time system

- `site_timezone` is the configurable IANA timezone used for local input, display, legacy wall-clock `DATETIME` values, PHP's default timezone, and the primary MySQL session. Its compatibility default is `Asia/Jakarta`.
- `cfg/helpers/time_helpers.php` loads before `cfg/db.php`; `app_time_bootstrap()` reads the setting directly, configures PHP, and sets the MySQL session to the named zone or its current numeric offset when MySQL timezone tables are unavailable.
- Existing Core date columns remain literal site-local wall-clock values. Never bulk-convert them or reinterpret them as UTC; doing so can alter archives and date-based permalinks.
- `date_format` and `time_format` control human-readable display only. Use `app_display_date()`, `app_display_time()`, or `app_display_datetime()` for Core UI; never use these settings for database values, HTML datetime attributes, APIs, sitemaps, archive routing, or permalink tokens.
- Custom display formats accept only the documented bounded PHP-style token subsets. Textual day/month names follow the active UI/content locale when Intl is available.
- New instant-bearing fields, including scheduler fields, must use a `_utc` suffix with `DATETIME`/`DATETIME(6)`, explicit UTC writes such as `app_now_utc_mysql()`, comparisons against `UTC_TIMESTAMP()`, and display conversion through `app_utc_mysql_to_site()`.
- Do not use bare `CURRENT_TIMESTAMP`, `NOW()`, or legacy local formatters for a `_utc` field. Long-running workers must refresh their database session timezone before each processing cycle.
- Plugins that create independent PDO connections must call `app_db_set_session_timezone()`; shared Core PDO connections are already configured.
- `tools/publish-scheduled.php` publishes due Article, Page, and Theme Content rows in bounded batches. Configure it as a once-per-minute cron job before enabling scheduling in Site Settings; concurrent runs use conditional updates so only one worker publishes each row. Disabling the editor setting does not strand previously scheduled rows.

### Schema files

| File | Purpose |
|---|---|
| `schema/default.sql` | Fresh-install Core schema with the current table shape |
| `schema/translations.sql` | UI translation seed data for supported non-source locales |
| `schema/migrations/` | Forward migrations for existing installations; the migration ledger determines pending files |

### Core tables

Treat `schema/default.sql` as the authoritative fresh-install table inventory; do not maintain a duplicate table list here.

- Soft-delete resources with `is_deleted` are `users`, `categories`, `posts`, `media`, and `file`.
- `users` has `is_locked` for manual ban

## i18n (Internationalization)

### System (`cfg/helpers/lang_helpers.php`)

- `__($key, ...$vars)` — lookup `ui_translations` by key + current locale, supports sprintf vars. Short-circuits for `en` (no DB lookup).
- `_e($key, ...$vars)` — echo version of `__()`
- `set_locale($locale)` — set current locale for request
- `get_supported_locales()` — returns `$supported_locales` array

### Supported locales

Defined in `$supported_locales` (`cfg/helpers/lang_helpers.php`):
- `en` — English (source, no DB lookup)
- `id` — Indonesian
- `de` — German (LC_TIME: `de_DE.UTF-8`)

### Locale bootstrap

`app/bootstrap_core.php`:
1. Reads `site_language` from DB settings (admin UI locale)
2. Reads `content_default_language` from DB settings (frontend content default), falling back to `site_language`
3. Sets `__APP_ADMIN_LOCALE` (used by `admin_ui_locale()`) and `__APP_DEFAULT_LOCALE` (used by `default_locale()`)
4. Calls `set_locale($contentDefault)` for the public frontend
5. `dashboard/index.php` re-applies `set_locale(admin_ui_locale())` so the admin dashboard stays in `site_language`
6. Calls `setlocale(LC_TIME, ...)` for legacy compatibility; configured display formatting uses `IntlDateFormatter` when available.

Helper functions:
- `default_locale()` — returns the configured content default (`__APP_DEFAULT_LOCALE`).
- `admin_ui_locale()` — returns the configured admin UI language (`__APP_ADMIN_LOCALE`).
- `content_default_locale()` — same as `default_locale()`, but wrapped with the `content_default_locale` filter so plugins can override it.

`<html lang>` is rendered via the `html_lang_attribute` filter:
- Public layout (`app/layout.php`) uses `apply_filters('html_lang_attribute', content_default_locale())`.
- Admin layout (`dashboard/theme/adiwira/layout.php`) uses `apply_filters('html_lang_attribute', admin_ui_locale())`.

Because `default_locale()` is now the content default, plugins like Content Translation treat `content_default_language` as the base language: default-locale URLs have no prefix, and every other supported locale becomes a translation target. The admin dashboard language remains independent.

### Admin language selector

`dashboard/admin/settings/site.php` has a language dropdown. POST handler saves to `site_language` setting. `<html lang>` attribute is dynamic across all admin + frontend layouts.

### Schema

`ui_translations` table: `id`, `scope` (default=`default`), `locale`, `key`, `value`, `updated_at`. `translations.sql` seeds `id` and `de` rows.

### Auto-importing seed data for existing sites

`app/bootstrap_core.php` calls `ensure_ui_translations_seeded($pdo)` on every request (defined in `cfg/helpers/lang_helpers.php`). It hashes `schema/translations.sql` and stores the hash in `settings.ui_translations_seed_hash`. When the file changes or the setting is missing, it re-imports the seed using `INSERT IGNORE`, so:

- Sites that were installed before `translations.sql` existed get the seed automatically.
- New strings added to `translations.sql` appear on existing sites after the file is updated.
- User-edited translations are never overwritten (INSERT IGNORE only adds missing rows).

### Rule: every new user-facing string must be translatable

All new dashboard UI text — labels, headings, button text, placeholders, `title`/`aria-label`/`alt` attributes, `<option>` labels, status badges, empty states, flash messages, and JS toast/dialog strings — must go through `__()` / `_e()`. For strings used in JavaScript, emit them via `<?= json_encode(__('Source text')) ?>`.

When adding a new string:
1. Use an English source text as the key, e.g. `__('Save failed')`.
2. Add the English key plus an Indonesian translation to `schema/translations.sql`. Add a German translation if you can; otherwise add the English source as the German value as a placeholder.
3. Run `php -l` on the changed file and re-test the page with the admin language set to `id` and `de`.

Common examples that should NOT be hard-coded:
- Status labels (`Draft`, `Published`, `Private`). Wrap the output of `ucfirst($status)` with `__()`.
- Modal dropzone text, storage mode labels, access scope options.
- Theme manager headings/buttons and theme-browser labels.
- File/media manager toast prefixes and fallback messages.

### Content editor API

Article and Page add/edit screens share the Quill/CodeMirror shell and publish the versioned `window.JyavaniEditor` extension contract from `public/static/js/editor/core-api.js`. Plugins must use `JyavaniEditor.ready()` and the returned engine-neutral handle instead of depending on `window.ADIWIRA.quill`, `window.ADIWIRA.codemirror`, `window.__adam_quill_instance`, or editor DOM IDs. The handle owns content synchronization, selection, insertion, safe mode changes, dirty snapshots, and revision conflicts for asynchronous operations. Plugin buttons register through `JyavaniEditor.registerButton()`; server-rendered companion UI can use `content_editor_before`, `content_editor_actions`, and `content_editor_after` with the schema-1 context.

Custom plugin routes declare the `content-editor` JavaScript dependency, render a scoped shell through `content_editor_render_mount()`, and explicitly call `JyavaniEditor.mount()`. Mounted schema-2 handles additionally expose scoped actions/events, `snapshot()`, `markSaved()`, `isComplex()`, and `destroy()`, plus contextual media/file adapters. Mounts own only draft-buffer behavior: plugin forms, CSRF, authorization, optimistic state, locale/media policy, persistence, and save-time sanitization remain plugin-owned. Context and `canUpdate` are descriptive browser values and never grant authority. Placeholder text remains translatable through `window.QUILL_PLACEHOLDER`.

CodeMirror pages may expose server-resolved navigation with `register_editor_reference_provider()`. Providers return bounded doubled-bracket `widget` or single-bracket `shortcode` matchers, one attribute name, and dashboard-local destinations; Core validates and normalizes them before browser use. Decorations never modify saved source and never grant authority. Destination routes must reauthorize. Article, Page, and Theme Content editors publish registered references, while executable Theme Content references remain visible only to actors already authorized for that editor. Navigation opens a new tab so unsaved source remains in place.

Rich Editor tables are native Quill line/container structures rather than atomic embeds. The insertion dialog sets the initial bounded row/column counts and first-row header state; cell content is edited directly with supported toolbar formats. Selection inside a table exposes contextual row/column/settings actions, Tab and Shift+Tab navigate cells, and Enter creates an in-cell line break without creating another cell. Heading and ordered/bullet list controls apply line-scoped table formats without replacing the cell blot. Resizing through Table settings preserves retained cells and confirms before removing nonempty cells. Mounted editors must continue to call `JyavaniQuillTable.destroy(quill)` during teardown; a destroyed Quill instance is terminal and is not configured again.

## Project structure

- `app/` — controllers, layout, bootstrap, frontend 404 (outside web root)
- `cfg/` — config, helpers, sessions, .env (outside web root)
- `dashboard/` — admin PHP files (outside web root)
- `public/` — web root (entrypoints + static assets + `views/` with themes)
- `private_files/` — user uploads (outside web root)
- `schema/` — SQL schema + migrations
- `plugins/` — plugin registry + installed plugins
- `tools/` — build tools

## Hooks System (`cfg/helpers/hooks.php`)

WordPress-style hook system:

| Function | Description |
|---|---|
| `add_action(string $hook, callable $callback, int $priority = 10)` | Register action hook |
| `do_action(string $hook, mixed ...$args)` | Execute action hooks |
| `add_filter(string $hook, callable $callback, int $priority = 10)` | Register filter hook |
| `apply_filters(string $hook, mixed $value, mixed ...$args)` | Execute filters, return modified value |
| `remove_action(string $hook, callable $callback, int $priority = 10)` | Remove action |
| `remove_filter(string $hook, callable $callback, int $priority = 10)` | Remove filter |

Used for bin items (`apply_filters('bin_items', ...)`), allowing plugins to extend admin bin pages.

**Frontend entity view hook:**
- `frontend_entity_viewed($entity, $context, $pdo)` fires once after canonical and public-visibility checks and before rendering a published Article, Page, direct Theme Content route, or resolved Category collection. Entity fields are `kind`, `type`, and positive integer `id`; schema-1 context contains `route`, `status`, `is_public`, nullable root-relative `canonical_url`, positive `page`, and `request_method`. It does not fire for redirects, 404s, previews, unpublished/deleted resources, category-index rows, or list items.

**Admin lifecycle hooks** (for plugins like Content Translation):
- `admin_post_after_add($post_id, $pdo, $_POST)` — after a new article is saved.
- `admin_post_after_edit($post_id, $pdo, $_POST)` — after an article is updated.
- `admin_post_after_delete($post_id, $pdo)` — after an article is moved to trash.
- `admin_page_after_add($page_id, $pdo, $_POST)`, `admin_page_after_edit($page_id, $pdo, $_POST)`, `admin_page_after_delete($page_id, $pdo)` — same for pages.
- `content_scheduler_published($item, $pdo)` — isolated observer after the CLI scheduler atomically publishes due Article, Page, or Theme Content. `$item` contains the content `id`, `type`, `title`, and intended `publish_at_utc`.
- `content_scheduler_before_publish($item, $pdo)` — fail-fast action while the scheduler owns the locked content row and transaction. Listeners may update companion workflow state or throw to leave the content scheduled for retry, but must not change transaction ownership.

Fired from `dashboard/admin/posts/{add,save,delete}.php` and `dashboard/admin/pages/{add,save,delete}.php`.

### Resource lifecycle contract

`cfg/helpers/resource_lifecycle.php` provides transaction-aware mutation events for resources with a registered provider:

| Function | Description |
|---|---|
| `register_resource_lifecycle_provider($resource, $provider)` | Register one first-wins snapshot provider. Core providers load before plugins. |
| `resource_lifecycle_capture($pdo, $resource, $operation, $lockedItems, $context)` | Build the immutable pre-mutation snapshot and run the fail-fast `resource_lifecycle_before_mutation` action. |
| `resource_lifecycle_before_commit($pdo, $event, $changes)` | Add intended after-state/results and run the fail-fast `resource_lifecycle_before_commit` action. |
| `resource_lifecycle_after_commit($pdo, $event)` | Run `resource_lifecycle_committed` listeners independently after commit and return listener errors. |

The same 64-hex `event_id` is retained across all phases. Events include resource, operation, actor, source, full before/after item snapshots, structurally validated filesystem artifact descriptors, result metadata, and warnings. Listeners receive `ResourceLifecycleDatabase`, which exposes transaction-safe `SELECT`, `INSERT`, `UPDATE`, and `DELETE` operations but no transaction-control methods. Pre-mutation and pre-commit listeners run while the caller owns the transaction and throwing aborts the mutation. Committed observers are best-effort, and transactions accidentally left by an observer are rolled back before the next observer runs.

Providers normalize state that Core has already locked. They must not use an ambient PDO connection, control transactions, or acquire locks in a conflicting order. The facade reduces accidental transaction misuse but is not a sandbox for active PHP plugins, which are trusted code. Generic lifecycle helpers never move/delete files or own transactions. Core providers include Media and File mutations plus `sidebar_item` and `sidebar_zone` deletion. Sidebar item deletion uses the same lifecycle for explicit removal, save-omitted rows, and child cleanup during zone deletion; a zone event follows its child-item event in the same caller-owned transaction. Managed artifact paths for Media and File are exposed only after the existing containment and symlink checks pass, and filesystem identities are revalidated immediately before mutation.

## Plugin System

Third-party features installed as removable plugins via `plugins/{name}/plugin.json`.

Frontend routes registered with `register_frontend_route()` use the `normal`
phase by default, after managed Core routes. A site-defining plugin may opt into
`phase: pre_core`; that phase runs after `router_path` filters and the optional
site router but before managed Core routes. `/sw.js` and the active
`/robots.txt` policy remain protected Core routes. Route conflicts are isolated
per phase, and direct `public/index.php` entry honors only the exact normal-phase
root route.

### State file

`cfg/var/plugins-disabled.json` (via `PLUGIN_DISABLED_JSON` constant) — JSON array of disabled plugin names (instead of checking filesystem). Created automatically if missing.

### Registry API (`plugins/index.php`)

| Function | Returns | Description |
|---|---|---|
| `plugin_manifest(string $name)` | `?array` | Read a single plugin's `plugin.json` |
| `plugins_all()` | `array` | All plugins (enabled & disabled) |
| `plugins_active()` | `array` | Only enabled plugins (cached per-request) |
| `plugin_enable(string $name, ?PDO $pdo = null)` | `bool` | Run pending migrations, then enable a plugin |
| `plugin_disable(string $name)` | `bool` | Disable a plugin (adds to disabled.json) |
| `plugin_is_active(string $name)` | `bool` | Check if plugin is enabled |
| `plugin_admin_routes()` | `array` | Routes from active plugins |
| `plugin_nav_items()` | `array` | Nav items from active plugins |
| `plugin_assets()` | `array` | CSS/JS assets from active plugins |
| `plugin_resolve_route(string $route)` | `?array` | Find a specific route |
| `plugin_include_file(string $file)` | `bool` | `require` a plugin file |
| `plugin_delete(string $name)` | `bool` | Remove plugin files while retaining data and migration history |
| `plugin_uninstall(string $name, bool $keepData = true, ?PDO $pdo = null)` | `bool` | Keep data/history or perform fail-closed complete cleanup |
| `plugin_checks(string $name)` | `array` | Run setup checks for a plugin |

### Plugin Manifest (`plugin.json`) — Key Fields

- `name` (req): unique identifier, alphanumeric + dash/underscore
- `permissions[]`: plugin-owned `plugin.{name}.{resource}.{action}` keys with label, scope support, delegability, and optional compatibility `default_roles`
- `admin.pages[]` (req): `route`, `file`, `title`, `hidden`, and either a declared unscoped `permission` or `site_owner`; `roles` only seeds compatibility grants for a permission. Optional `response` is `html` (default), `json`, or `download`; non-HTML routes dispatch before dashboard layout output.
- `admin.nav[]`: `label`, `page`, and `parent` (`"pages"`, `"settings"`, or `"tools"`). `icon` is a bounded Core Lucide fallback name. Optional `icon_asset` is a plugin-owned published image and must exactly match one same-plugin `static.copy[].to` destination.
- `static.copy[]`: `from` is relative to the plugin directory; `to` must stay under `static/plugins/{name}/`. Sources and destinations are validated before publication, copied atomically, and removed or restored with plugin lifecycle operations.
- Top-level `icon` is the package/Plugin Manager artwork and is separate from `admin.nav[].icon` and `icon_asset`.
- `assets.css` / `assets.js`: URLs loaded on admin pages
- `requires.plugins`: object mapping required plugin slugs to semver constraints, e.g. `{"content-api": "^1.2.0"}`. Required plugins must be installed, active, compatible, and loadable before the dependent can activate.
- `technology`: optional atomic implementation profile with `schema: 1`, `distribution_id: org.jyavani.php`, `implementation_id: org.jyavani.php.extensions`, and an `api` constraint. Absence means a legacy PHP package; present malformed, partial, incompatible, or Store/package-divergent metadata fails closed.

### Plugin Uploader

Located at `dashboard/admin/plugins/upload.php`. Accessed via `?page=admin/plugins/upload` or the "+ Upload Plugin" button on the Plugin Manager page.

**Upload flow:**
1. Drop or select `.zip` file (max 50MB)
2. Server validates `plugin.json` exists with valid `name`
3. Extracts to `plugins/{name}/`
4. Runs append-only SQL/PHP files from the fixed `migrations/` directory while the plugin is inactive
5. Copies files declared in `static.copy[]` only into `public/static/plugins/{name}/` (for example, xterm assets under `public/static/plugins/terminal/`)
6. Runs the fixed `install.sh` convention with a bounded timeout/output capture; manifests cannot provide shell commands
7. Enables the plugin only for activation actions; install-only may stage an inactive plugin before its plugin dependencies are available
8. Redirects to Plugin Manager with success toast

**Two-button UI on Plugin Store:** `Install` (extract + disable) vs `Install & Activate` (extract + enable). Install-only mode calls `plugin_disable($name)` after extraction.

`plugin_publish_staged_install_already_locked(array $prepared, bool $activate, ?PDO $pdo = null)` retains its original first two arguments for extension compatibility. Core callers pass PDO explicitly as the third argument; legacy callers fall back to `$GLOBALS['pdo']` and fail closed if it is unavailable.

Core always serves `/sw.js` through `public/router.php`. Core owns `install`/`activate` lifecycle handlers (`skipWaiting` and `clients.claim`), while active plugins append handlers through the `service_worker_script` filter. With no contributions, the lifecycle-only worker replaces stale plugin workers.

The `install.sh` runner defaults to 120 seconds and 64 KiB captured output. Deployments can set `PLUGIN_INSTALL_TIMEOUT_SECONDS` and `PLUGIN_INSTALL_OUTPUT_LIMIT`; Core hard-caps these at 900 seconds and 1 MiB. On supported Unix hosts Core starts a fixed `setsid` process group and terminates the full group on timeout; other hosts retain direct-process termination as a portability fallback.

### Plugin migrations

- Files use one canonical positive four-digit sequence such as `migrations/0001-description.sql` or `.php`; new files cannot backfill below an applied sequence. Core never accepts migration paths or commands from `plugin.json`.
- PHP files return a `Closure(PDO $pdo): void`. SQL files use ordinary semicolon-terminated statements and lexically reject raw backslashes or executable-comment tokens anywhere, plus `DELIMITER`, `SET`, transaction/XA commands, table locks, and `USE`.
- `plugin_migrations_plan_already_locked()` validates immutable prefix history; `plugin_migrations_run_pending_already_locked()` executes and tracks pending files; `plugin_migrations_assert_complete_already_locked()` revalidates after `install.sh`; `plugin_migrations_forget_already_locked()` clears history before complete uninstall cleanup. All require the global exclusive lifecycle lock and exact plugin lock.
- Applied filenames and migration content never change or disappear. Core preserves the original SHA-256 ledger and accepts only exact bytes or a whole-file LF/CRLF checkout conversion; mixed endings, lone carriage returns, and all other byte changes fail closed. A closed Core-owned compatibility registry may bind an explicitly reviewed historical checksum to one exact plugin, migration filename, and canonical checksum; packages cannot declare aliases, the canonical target must still match, and accepted ledger values are not rewritten. Migrations are forward-only, idempotent, and compatible with the prior plugin version because MySQL/MariaDB DDL may survive failure and file rollback.
- Install, update, and enable stop on the first failure and leave the plugin inactive. Keep-data uninstall retains history. Complete uninstall requires the plugin to be active and successfully loaded in the current request so existing `plugin_uninstall` hooks are registered; it then marks inactive, clears history, and verifies PDO state after every isolated hook. Disabled plugins must be activated first or removed while keeping data. There are no down migrations.

### Plugin Browser (Store)

`dashboard/admin/plugins/browse.php` — fetches plugin list from remote store API. Uses `PluginStoreController` (in `app/controllers/`) for:
- `checkUpdates($pdo)` — compare installed vs store versions
- `applyUpdate($pdo, $name, $progressToken)` — download + backup + extract
- `readProgress($token)` / `clearProgress($token)` — AJAX progress polling

### Integration Points

- `dashboard/index.php` — loads `plugins/index.php` after bootstrap; plugin routes checked before direct file router
- `dashboard/theme/adiwira/part/main.php` — plugin pages resolved before DASH_PATH file lookup via `plugin_resolve_route()`
- `dashboard/theme/adiwira/part/aside.php` — renders authorized plugin nav items for `parent: "pages"`, `"settings"`, and `"tools"`; plugins declare navigation and owned icon assets in `plugin.json` rather than editing Core aside markup
- Plugin Manager at `dashboard/admin/plugins/index.php` (core admin page, not a plugin)
- Bin pages use `apply_filters('bin_items', ...)` hook for plugin-extendable trash listing

### Example: Terminal Plugin

`plugins/terminal/` — multi-tab WebSocket PTY terminal:
- `plugin.json` declares `static.copy` under `static/plugins/terminal/`, `parent: "tools"` for nav, and may pair a Core fallback `icon` with a declared plugin-owned `icon_asset`
- `install.sh` handles npm install + systemd service
- `uninstall.sh` removes service + files

## Development

### Product, Distribution, and Portability

- The stable product ID is `org.jyavani`; this repository implements distribution `org.jyavani.php` as `org.jyavani.php.mysql`. Do not use labels, slugs, database IDs, or presentation URLs as cross-distribution identity.
- `version.json` owns release, product, distribution, capability, extension/theme implementation, and platform contract metadata. `VERSION`, generated `cms-manifest.json`, embedded package metadata, and remote update metadata must agree exactly for aware packages.
- `schema/platform/PLATFORM.md` defines the implementation-neutral domain vocabulary and semantic event envelope. The JSON Schemas in that directory are strict Draft 2020-12 contracts with synthetic conformance fixtures.
- Portable Archive v1 is currently a create-only Phase 0 specification using archive-local identities. Do not add runtime export/import, persistent portable UUIDs, executable code transfer, credentials, sessions, or cross-distribution Store assumptions without a separately approved implementation phase.
- Extension `technology` metadata is all-or-none. Metadata-free plugin/theme packages remain legacy PHP packages; aware packages must bind this distribution, their correct implementation API, and matching Store/package declarations at every executable lifecycle boundary.
- Run `php tests/product_distribution_contract.php`, `php tests/platform_portability_contract.php`, and `php tests/extension_technology_contract.php` after changing platform identity or portability contracts.

### Site Health and Core Integrity

- The Site Owner-only page is `dashboard/admin/settings/health.php`. One manual full scan covers PHP runtime support/advisory floors, Core integrity, extension inventory/filesystem safety, and site-owned media/file safety while keeping runtime assessment, ownership, and trust results separate.
- `cfg/helpers/cms_manifest.php` is the shared Core ownership, preservation, path mapping, bounded manifest-read, and manifest-validation policy used by packaging, updates, and integrity checks.
- `cfg/helpers/core_integrity.php` resolves a canonical HTTPS manifest for the exact installed version, falls back to the installed manifest as explicitly untrusted, hashes stable regular-file descriptors under the shared lifecycle reader, inventories unexpected managed artifacts, and atomically persists a bounded private report.
- Deployments may declare expected non-executable public assets and local `tools/` files in preserved `cfg/site-files.json` using schema `1` and an exact logical-path to SHA-256 map. Matching files remain outside Core ownership; hash changes, unsafe file types, malformed manifests, Core runtime paths, and public executable files fail closed.
- Deployments may optionally configure the all-or-none set `SITE_HEALTH_DEPLOYMENT_MANIFEST_PATH` (an absolute private regular-file path), `SITE_HEALTH_DEPLOYMENT_PUBLIC_KEY` (strict base64 for a raw 32-byte Ed25519 public key), and `SITE_HEALTH_DEPLOYMENT_SOURCE_REVISION` (the exact deployed 40-lowercase-hex revision). The schema-1 envelope contains canonical JSON payload bytes and a detached signature over `Jyavani deployment extension manifest\0v1\0` plus those exact bytes. Payloads bind an optional opaque deployment identifier, that exact runtime source revision, and sorted unique plugin/theme entries with installed version and exact sorted file maps. Keep the private key off the CMS host. Missing configuration preserves normal behavior only when all three values are empty; partial/invalid configuration, revision mismatch, invalid signatures, malformed payloads, or missing sodium fail closed to unverified for otherwise local extensions.
- Status precedence is `infected`, `contaminated`, `modified`, `unverified`, `clean`, except manifest-dependent conclusions cannot override `unverified` when the baseline is not trusted. Modified or contaminated does not by itself prove malware.
- Site Health is a detection control, not an antivirus, repair tool, or security guarantee. Its disclaimer and explicit unscanned scope are mandatory. Detailed design and limits are in `/var/www/md/security/cms-core/core-integrity.md`.
- PHP runtime assessment compares the exact web SAPI `PHP_VERSION` with branch-specific upstream advisory floors and support windows. `meets_floor` covers only the listed advisories; `update_required` means below the upstream floor rather than proven vulnerable because vendor backports are not observable from the version string. Runtime status does not rewrite the persisted file-integrity aggregate, but actionable runtime status takes precedence in the primary presentation badge.
- `cfg/helpers/site_health.php` orchestrates the shared-lock scan. Canonical Store plugins and non-system themes are hashed against the exact installed-version release manifest; that baseline takes precedence. Extensions without a canonical Store baseline may use a matching signed local deployment entry. Extension identity is file-only, so ordinary empty directories are ignored. A bounded regular JSON-object `.store.json` is updater-preserved metadata outside package identity and grants no trust; `.git` is always prohibited. Plugins may declare at most eight `site_health.generated_public_image_directories`, all confined to `static/plugins/{folder}/`; only bounded regular non-executable images with an allowlisted extension and matching MIME bypass immutable release hashes. Invalid declarations and unsafe generated files fail closed, while packaged code and copied static assets remain exact-hash verified. Hook usage does not modify Core. Media/files report `scanned` when bounded executable, symlink, special-file, and image-MIME checks complete without a finding; this is not a malware-free guarantee.
- Authorized Site Owner dashboard loads asynchronously request a scan when the validated report is missing, belongs to another Core or PHP runtime version/SAPI, crosses a configured PHP support boundary, or is at least one hour old. Browser throttling limits repeated attempts, and `site_health_run_and_store_if_stale()` rechecks freshness only after obtaining the nonblocking scan lock. Dashboard home and Site Health reload after a successful background refresh; other admin forms do not. The dashboard render path remains read-only, and the automatic scan endpoint releases the PHP session before hashing. The synchronous manual page retains its session because it renders a fresh CSRF token after the scan.
- The Site Health home widget is required whenever the current Site Owner has `core.settings.manage`. Default and legacy layouts append it on the right, the renderer omits its Hide control, and layout saves preserve it. Its count describes integrity findings, not confirmed vulnerabilities.
- Run `php tests/core_integrity_contract.php` and `php tests/site_health_contract.php` after scanner, manifest, updater, Site Health UI, ownership-boundary, or report-schema changes.

- Keep Core repository-neutral: source, docs, tests, commits, releases, and PR
  metadata must not name private clients, employers, or office projects. Use
  generic terms such as `downstream consumer` and keep integration-specific
  fixtures in the consuming repository.
- Read the current version from `VERSION` and `version.json`; do not rely on a version copied into documentation.
- Run the standalone PHP contract suite after changes and perform deployment-specific browser verification where needed.
- Error display controlled by `APP_DEBUG=1` in `.env`
- The pre-bootstrap development gate is Core-managed and configured via the exclusive Site Owner selection in Site Settings → Access or deployment overrides (`DEV_LOCK_ENABLED`, `DEV_LOCK_PASSWORD_HASH`). Both public entrypoints enforce it before database/plugin bootstrap. Enabled gates return HTTP 503 with `noindex` and no-store headers until an isolated authenticated session unlocks them; never hardcode or commit the password/hash.
- `.env` file is `cfg/.env`; template at `cfg/env-sample`
- `reset_admin_cache()` must be called after enabling a plugin for nav to appear (deletes `cfg/var/theme_cache.json`)
- **Installer:** `public/pondasi/index.php` — one-time web installer (like WordPress). Step 1: DB config → creates DB, runs `default.sql`. Step 2: admin user + site settings. After `default.sql`, imports `translations.sql` for seed data. Installer defaults are centralized in schema and helpers rather than duplicated ad hoc. Run on fresh install, then delete `pondasi/` folder. The default admin, login, and registration paths are `dashboard`, `login`, and `register`; the router serves their PHP entrypoints from outside the web root.
- Optional demo installation is sourced from schema-2 `schema/demo-content/manifest.json` and generated into `schema/demo.sql`. Pondasi binds `@jyavani_demo_owner_id` to the actual initial Site Owner, keeps foreign-key checks active, and publishes demo assets without replacing different existing files. The canonical onboarding example connects `demo_home_posts` to the default theme's registered `home.preset-posts` renderer; keep that identity synchronized and verify it with `php tools/build-demo-content.php --check`, `php tests/demo_content_contract.php`, and `php tests/default_theme_home_sections_contract.php`.
- **Release workflow:** `/var/www/md/update.md` defines version bump semantics, candidate build, commit, push, canonical package publication, and endpoint verification.
- **Build tools:** `tools/build-package.php [output-path]` regenerates the manifest and builds a verified ZIP atomically; `tools/generate-manifest.php` only regenerates `tools/cms-manifest.json`.
- **Server setup guide** at `SERVER_SETUP.md`
- `PUBLIC_PATH` is resolved once in `cfg/config.php` after `.env` loading. Blank values trigger conventional web-root detection; explicit values must be an existing absolute directory. Updater manifests still use canonical `public/...` paths.
- `e()` is `htmlspecialchars()` (from `cfg/helpers/null_helpers.php`)
- Timezone behavior follows the Database > Time system contract above.
- `.gitignore` excludes: `.env`, `private_files/`, `cfg/var/sessions/`, `public/static/img/{year}/`

## Audit Logging Requirements

- Review every new or changed persistent mutation, including secondary dialogs,
  APIs, permission reconciliation, bulk/undo, file publication and CLI workers.
  Update `docs/audit-coverage.md` in the same change with the semantic action,
  entry point, event, test evidence or explicit exclusion and reason.
- Use the Core `audit_log_record()` stream and its projection helpers. Never
  record SQL, request bodies, full rows, source, credentials, session IDs or
  private content. Compare allowlisted locked state to the persisted result;
  suppress no-ops and validate authorization before changing state.
- Emit before commit on the same PDO connection. Preserve security-log IDs and
  access-log policy. Share an operation ID across a bulk change and its effects;
  do not log both a service and a controller for the same effect. For a published
  filesystem change, document compensation or best-effort audit failure handling.
- Add a runtime regression test with success, attribution, privacy, disabled
  logging, rejection, rollback and replay as applicable. Run the standalone PHP
  suite, including `tests/audit_coverage_contract.php` and the audit MySQL
  contract with an explicit disposable `JY_TEST_MYSQL_DSN`. A scanner match
  alone cannot establish runtime coverage.

## Conventions

- Controllers: static methods receiving `PDO $pdo`
- Helpers: loose functions in `cfg/helpers/`, loaded automatically
- Views: plain PHP templates with inline echo, no template engine
- No namespaces — all code in global namespace
- Strict types: `declare(strict_types=1);` on most files
- Admin AJAX endpoints return JSON via `adiwira_json()`

## Helpers (`cfg/helpers/`)

`sessions.php` and `lang_helpers.php` are loaded inline (not via config.php loop):

| Helper | Description |
|---|---|
| `auth_helpers.php` | Login/register path matching, brute force |
| `author_helpers.php` | Author metadata display |
| `cms_content.php` | Content formatting, excerpt, read time |
| `debug_helpers.php` | Debug/dump utilities |
| `editor_helpers.php` | Editor toolbar configuration |
| **`hooks.php`** | Action/filter hook system (add_action, apply_filters, etc.) |
| **`lang_helpers.php`** | i18n: `__()`, `_e()`, `set_locale()`, `get_supported_locales()` |
| `menu_helper.php` | Menu rendering |
| `null_helpers.php` | `e()` = `htmlspecialchars()`, null-safe utilities |
| `permalink_helpers.php` | Custom permalink structures |
| `private_file_shortcodes.php` | `[private_pdf]` shortcode |
| `redirct_helpers.php` | Redirect helpers (note: typo in filename preserved) |
| `role_helpers.php` | Role checking utilities |
| `settings_helpers.php` | Settings CRUD |
| `shortcode_builder.php` | Shortcode registration |
| `sidebar_helper.php` | Sidebar zone rendering |
| `success_redirect.php` | Flash messages |
| `theme_helper.php` | Theme resolution, slot rendering, manifest, store integration |
| `time_helpers.php` | Time ago, time formatting |
| `url_helpers.php` | URL building |
| `video_shortcodes.php` | `[video]` shortcode |
| `widget_helper.php` | Widget rendering |
| `widget_shortcodes_p.php` | `[[widget:...]]` shortcode expansion |

### Key auth helpers (`cfg/helpers/auth_helpers.php`)

- `auth_path_matches(string $path): bool` — compares request URI against configured path
- `auth_verify_recaptcha(string $secret, string $response, string $ip): bool` — bounded fail-closed verification shared by login and registration
- `auth_login_user_by_email(PDO $pdo, string $email): ?array` — loads the login identity and account state
- `get_login_path(PDO $pdo): string` — reads `login_path` with fallback to `login`
- `get_register_path(PDO $pdo): string` — reads `register_path` with fallback to `register`
- `get_admin_path(PDO $pdo): string` — reads `admin_path` with fallback to `dashboard`
- `is_blocked($attempt): bool` — checks if IP/email is blocked
- `get_login_attempt(PDO $pdo, $email, $ip): ?array`
- `record_failed_attempt(PDO $pdo, $email, $ip, int $maxAttempts = 5, int $blockMinutes = 15): int` — records configurable brute-force state while retaining legacy defaults
- `reset_login_attempts(PDO $pdo, $email, $ip): void`

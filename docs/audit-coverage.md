# Core action audit coverage

## Policy and review boundary

`audit_events` is the action stream. `access_events` tracks navigation under its
own switch and retention. `authorization_audit_log` is independent evidence and
provides IDs for undo; never substitute an action ID for one of those IDs.
Keep the current policy: disabled dashboard actions suppress actor-bearing events,
not system jobs. **Recommendation for a separate policy decision:** always retain
minimal evidence of logging-policy changes, ownership, grants, session revocations,
access gates, executable publication, permanent deletion and reset even when
dashboard action logging is off. Define retention, administrator disclosure and
access restrictions before changing that behavior.

Baseline: 2.4.6, plus local editor, settings and asset work. Review identified
missing action projections in taxonomy, user/role administration, dashboard,
navigation, sidebar, theme content, customization, layouts and cache. A security
row alone does not constitute action coverage.

## Counting and evidence

One unit is one distinct **resource + semantic operation** (the event key).
Changing multiple fields, operating on N resources, a second endpoint, CLI
versus web, or an undo implemented as the same restore with an `undo` flag
does not increase the denominator. Count every key once. `H` = present at
2.4.6 HEAD; `W` = added in the initial uncommitted working tree; `N` = new
here. These are implementation baselines, not claims that every variant was
already correct. In particular the initial File editor did not cover modal
saves and the asset Undo adapter rejected correctly keyed records.

**2.4.6 development review:** 127 distinct actions. HEAD: 36/127 (28.3%);
initial working tree: 52/127 (40.9%); current implementation: 127/127
mapped keys (+75). Evidence: 107 browser/HTTP, 8 database integration and
12 helper/runtime. These totals describe the inventory below, not an assurance
that all possible mutations have been discovered or all variants tested.

`B` = event observed via disposable browser/HTTP + MariaDB; `M` = database
integration contract; `R` = runtime helper/SQLite contract; `S` = source
review only for the event. A test code applies to the keys in that row,
not every combination of routes, permissions and failures. All rows below
are implemented unless marked `gap`. Endpoint names omit `.php` and are
relative to `dashboard/admin/`; `h:` = `cfg/helpers/`, `/` = repository root.
In the Keys column prepend the resource and a dot to each suffix.

| Resource | Endpoints / functions | Action | Keys | Since | Test | Exception / limits |
|---|---|---|---|---|---|---|
| dashboard | save_dashboard_layout | Shared widget order, hide, show, placement | layout_changed | N | B | Stale revision rejected; local dismissal is browser state |
| article | posts/add posts/save posts/edit | Create, edit, schedule, dates and featured media | created updated | H | B | Save ignores automatic timestamp churn; no separate revision store |
| article | posts/bulk_action h:content_scheduler /tools/publish-scheduled | Status, schedule publication, owner, dates and category set | status_changed owner_changed dates_changed categories_changed | H | B | Scheduler also R; status_revision is concurrency state |
| article | posts/delete bin/article/bulk_action bin/article/restore bin/article/delete_permanent bin/undo_trash content/undo_bulk_status | Trash, restore, purge and both undo paths | trashed restored purged trash_undone status_change_undone | H | B | Bulk shares one operation |
| page | pages/add pages/save pages/edit | Create, edit, schedule and featured media | created updated | H | B | As for articles |
| page | pages/bulk_action h:content_scheduler | Status, scheduled publication, owner, dates | status_changed owner_changed dates_changed | H | B | Scheduler also R |
| page | pages/delete bin/page/bulk_action bin/page/restore bin/page/delete_permanent bin/undo_trash content/undo_bulk_status | Trash, restore, purge and undo | trashed restored purged trash_undone status_change_undone | H | B | Same semantics for bulk |
| category | categories/add categories/edit categories/bulk_action | Create, edit and reparent | created updated parent_changed | N | B | Editor parent changes use updated |
| category | categories/delete bin/category/bulk_action bin/category/restore bin/category/delete_permanent bin/undo_trash | Trash, restore, purge, undo | trashed restored purged trash_undone | N | B | Purge includes detach |
| media | upload_image media/save | Upload, metadata, links, access and download controls | uploaded metadata_updated | W | B | Duplicate reuse without mutation excluded |
| file | upload_file file/save modal_file/save | Upload, metadata and access | uploaded metadata_updated | W | B | Modal added here |
| media | media/delete media/delete_bulk assets/undo_trash bin/_asset_action bin/media/bulk_action bin/media/restore bin/media/delete_permanent h:asset_lifecycle | Quarantine, restore/undo, permanent removal | trashed restored purged | W | B | Lifecycle ID and security linkage added here |
| file | file/delete file/delete_bulk assets/undo_trash bin/_asset_action bin/file/bulk_action bin/file/restore bin/file/delete_permanent h:asset_lifecycle | Quarantine, restore/undo, permanent removal | trashed restored purged | W | B | As for media |
| menu | menus/save menus/delete | Create, rename, choose default, delete | created updated default_changed deleted | N | B | Outgoing default also recorded |
| menu_item | menus/items_save menus/delete | Add, edit, move, order, hide, remove | created updated deleted | N | B | URL and label comparison only |
| sidebar_zone | sidebar/save sidebar/delete h:sidebar_helper | Add, rename, remove | created updated deleted | N | B | Child deletion grouped |
| sidebar_zone | sidebar/save | Select primary | primary_changed | N | B | Previous and next primary |
| widget | sidebar/index h:sidebar_helper | Add, edit, reorder, toggle, omitted/explicit/cascade delete | created updated deleted | N | B | Config redacted; deletion uses lifecycle locks |
| theme_content | themes/add themes/save themes/edit | Template creation, edits, scheduling, attribution | created updated | N | B | Body/metadata comparison only |
| theme_content | themes/bulk_action themes/delete bin/theme/bulk_action bin/theme/restore bin/theme/delete_permanent bin/undo_trash content/undo_bulk_status h:content_scheduler | Status, scheduled publication, trash, restore, purge, undo | status_changed trashed restored purged trash_undone status_change_undone | N | B | Scheduler also R |
| content_route | h:content_route_helpers | Set canonical, add alias, remove locale routes | canonical_changed alias_added deleted | N | M | Paths redacted; identity is post ID |
| theme | themes/assign themes/upload themes/browse themes/update_apply h:theme_helper /app/controllers/ThemeStoreClient | ZIP and Store install, switch, update, remove | installed activated deactivated updated deleted | H | R | Registration deletion is not confirmation of physical cleanup |
| theme | themes/assign h:theme_helper | Explicit filesystem discovery and registration | registered | N | B | Automatic metadata refresh excluded |
| theme | themes/assign h:theme_helper | Apply/reset/change slot, bulk and delete fallback | assignment_changed | N | B | Uses slot key as resource ID; also M |
| theme | themes/customize h:theme_customizer | Save per-theme options | customized | N | B | Opaque values compared only |
| theme_widget | themes/customize h:theme_zones | Add/defaults, edit/move/reorder/toggle, delete | created updated deleted | N | B | Default batch shares operation |
| theme_source | themes/source_save themes/source_restore h:theme_source | Publish edited PHP or restore revision | updated restored | N | R | Opaque file ID; real file replacement and SQLite audit in theme_source_editor_contract |
| plugin | plugins/index plugins/upload plugins/browse plugins/update_apply /app/controllers/PluginStoreController /plugins/index | Install, activate, deactivate, update, remove/uninstall | installed activated deactivated updated deleted | H | R | Includes migrations/static copy; bulk operation grouping added here |
| plugin_permission | /plugins/index | Reconcile manifest permissions and role scopes | synced | N | M | System diff; tested projection, not full extension installation |
| preset | shortcodes/edit shortcodes/save shortcodes/bulk_action shortcodes/delete | Create, edit/query/provider adoption, status, soft delete | created updated status_changed trashed | N | B | No separate preset restore endpoint |
| layout | shortcodes/layout shortcodes/save_layout shortcodes/delete_layout shortcodes/bulk_layout_action shortcodes/_layout_manager | Collection/Section source create, replace, quarantine | created updated deleted | N | B | Global Collection tested, not every source owner |
| user | users/save users/bulk_action users/toggle_lock users/delete h:authorization | Create, edit/credentials, role membership, lock, unlock/approve, trash | created updated role_changed locked unlocked deleted | N | B | Role and session effects grouped |
| user | users/undo_delete users/undo_bulk_delete bin/users/bulk_action bin/users/restore bin/users/delete_permanent | Restore, purge, undo | restored purged delete_undone | N | B | Bulk Undo exercised |
| user | users/site_owner h:authorization | Grant or revoke owner | ownership_changed | N | B | Security log retained |
| user | /tools/promote-site-owner h:authorization | CLI owner recovery | ownership_recovered | N | M | Recovery function with null actor |
| user | profile/index h:authorization | Self deletion | self_deleted | N | B | Legacy security key preserved |
| role | users/roles/index | Add, edit, grants/scopes, remove | created updated deleted | N | B | Grant count plus redacted change marker |
| profile | profile/index | Identity, avatar, bio, contact and password | updated | W | B | Profile bio exercised; never store credential values |
| auth | /dashboard/auth/login/index /dashboard/logout /cfg/session h:auth_sessions | Login registry establishment and logout revocation | login logout | N | B | Session creation is not proof of cookie delivery |
| auth | sessions/index h:auth_sessions | Revoke one session | session_revoked | H | B | Security revocation takes priority over audit availability |
| auth | sessions/index profile/index h:auth_sessions | Revoke account sessions | sessions_revoked | H | B | Observed on lock of a logged-in user |
| auth | /dashboard/auth/register/index | Public registration and initial role | registered | N | B | No authenticated actor yet; source public.register |
| auth | settings/auth | Delete a login-attempt record | attempt_deleted | N | B | ID only |
| auth | settings/auth | Login, registration, challenge and rate-limit configuration | settings_changed | W | B | Secret and paths redacted |
| site | settings/site h:permalink_helpers | General, language, SEO (including default social image), routes, time, schedules, icon | settings_changed | W | B | Site title exercised |
| site_access | settings/site /app/access_settings | Public, archive and maintenance gate | settings_changed | W | B | Archive/public round trip; compare-and-restore file compensation |
| email | settings/email | Delivery configuration | settings_changed | W | B | Addresses redacted |
| sidebar | settings/sidebar | Visibility, position, controller overrides | settings_changed | W | B | Overrides redacted |
| audit | settings/audit | Action/navigation toggles and retention | settings_changed | H | B | Switch evaluated after save; disabling suppresses itself |
| cache | settings/cache /tools/public-cache h:public_cache_store h:public_cache_queue | Configure, clear, warm all/expired, clear queue | settings_changed cleared warm_queued expired_queued queue_cleared | N | B | Web exercised; CLI purge exception below |
| cms | update/update_apply update/_update_actions update/_update_helpers | Official/local Core update and reinstall | updated reinstalled | H | M | Default theme release is a separate effect |
| cms | update/_reset_service update/_update_actions | Hard reset presentation and access defaults | reset | N | M | Aggregate action; filesystem disable list precedes SQL and is stubbed in test |
| update | update/process h:update_operation /cfg/config | First accepted cancellation request | cancellation_requested | N | B | Synthetic progress record, not confirmation that worker stopped; no progress token |

## Excluded work and boundaries

| Endpoints / services | Reason |
|---|---|
| /app/bootstrap_core /public/pondasi/index /cfg/installer_demo h:migration_helper h:lang_helpers | Fresh install, seed, schema DDL, automatic translations and migration ledgers run before a reliable action schema/actor. Setup ownership uses independent authorization evidence. |
| /public/router /public/index /dashboard/index _guard /app/dev_lock h:auth_helpers h:access_log /tools/prune-access-log | Routing, ephemeral sessions, CSRF, failure counters, registry touch/expiry, derived compatibility role, access pruning and rate limits are security/access or bookkeeping. Explicit login, revocation and administrative attempts deletion are above. |
| media/add file/add h:media_helpers h:resource_lifecycle h:package_archive h:theme_sections | Forms, temporary uploads/cleanup, staging, moves, generated assets and recovery are subordinate work. No independent replace endpoint; committed resource changes belong to the responsible action. |
| h:settings_helpers h:audit_log h:audit_mutations | Low-level storage APIs have no independent actor/intent. Extensions own their settings, translations, data, API routes and event projections; use the existing plugin contract in `cms.md`. |
| settings/health site_health_scan_ajax check_updates_ajax themes/update_preflight themes/source_export shortcodes/preview_layout settings/email_test h:core_integrity h:site_health h:update_metadata_http /app/controllers/UpdateStatusController | Scans, status checks, generated reports, temporary exports, previews and test delivery do not change managed resources. No email body/recipient, path or report capture. |
| h:public_cache /tools/public-cache | Automatic hit/miss state, invalidation, worker progress, warming artifacts and GC are derived. Standalone CLI purge works offline without a CMS connection; only dashboard purge and bootstrapped CLI queue commands are audited. |
| h:permission_helper h:runtime_storage /tools/fix-permissions /tools/build-demo-content /tools/build-package /tools/check-dashboard-i18n /tools/generate-manifest | Runtime directory preparation, temporary capability probes and offline developer/build utilities have no application actor or guaranteed database. The permission model is deployment configuration. |

## Test and failure contract

Use `php tests/audit_coverage_contract.php` and the standalone PHP suite with
`JY_TEST_MYSQL_DSN` pointing only at a disposable database. The guard checks
matrix uniqueness, known paths and PHP mutation candidates (including multiline
SQL and filesystem calls). It cannot prove semantic correctness, resolve all
dynamic SQL, hooks or detect every new action inside a reviewed file. Review
new branches and aliases manually. It is not runtime evidence.

`tests/audit_log_contract.php` exercises the API, redaction, switches, grouping
and extension projections. `tests/audit_mutations_mysql_contract.php` uses
temporary tables, failed audit insertion, no-ops, actor and permission checks,
undo IDs, nested rollback and publication failure. `tests/content_scheduling_contract.php`
covers publication, retry, rollback and system attribution. `tests/cms_update_contract.php`
uses the disposable database for updater failure compensation. Browser evidence
comes from a writable tracked-files copy, fresh schema, synthetic owner and
author, a loopback PHP server and Playwright Chromium. Compare ordered events
before/after each HTTP action, not just the response status. Repeat saves,
reject a stale layout, a category cycle and an unauthorized menu, disable the
switch, inspect private markers and check undo with nonsequential asset IDs.
These samples do not exhaust every negative case on every endpoint.

SQL events are written in the owning transaction. Lifecycle snapshots are
never serialized. Assets keep recoverable moves until commit. Irreversible
plugin, layout, theme-source and cache publication uses a dedicated transaction
after success; a failed audit writes a generic operational diagnostic, not a
retry or an invented rollback. Crashes between publication and audit can leave
a gap. Cache snapshots can race a concurrent worker. Reset can leave plugins
disabled if later SQL fails. Session revocation remains best effort for audit.
Existing protected actor snapshots (label/email), direct peer address, path
without query, user-agent hash and opaque correlation IDs remain subject to
Site Owner access. Only allowlisted diffs are projected into changes.

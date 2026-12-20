<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$failures = [];
$checks = 0;
$check = static function (bool $condition, string $message) use (&$failures, &$checks): void {
    $checks++;
    echo ($condition ? 'PASS' : 'FAIL') . ' ' . $message . PHP_EOL;
    if (!$condition) $failures[] = $message;
};

$forms = [
    'dashboard/admin/posts/add.php' => 'post-add-form',
    'dashboard/admin/posts/edit.php' => 'post-edit-form',
    'dashboard/admin/pages/add.php' => 'page-add-form',
    'dashboard/admin/pages/edit.php' => 'page-edit-form',
    'dashboard/admin/themes/add.php' => 'theme-add-form',
    'dashboard/admin/themes/edit.php' => 'theme-edit-form',
    'dashboard/admin/categories/add.php' => 'category-add-form',
    'dashboard/admin/categories/edit.php' => 'category-edit-form',
    'dashboard/admin/modal_img/single_modal.php' => 'media-edit-form',
    'dashboard/admin/file/single.php' => 'file-edit-form',
    'dashboard/admin/modal_file/single_modal.php' => 'mdlib-file-edit-form',
    'dashboard/admin/settings/site.php' => 'site-settings-form',
    'dashboard/admin/settings/email.php' => 'email-settings-form',
    'dashboard/admin/settings/auth.php' => 'auth-settings-form',
    'dashboard/admin/settings/sidebar.php' => 'sidebar-settings-form',
    'dashboard/admin/profile/index.php' => 'profile-save-form',
    'dashboard/admin/profile/index.php#delete-account' => 'profile-delete-form',
    'dashboard/admin/users/save.php' => 'user-save-form',
    'dashboard/admin/users/roles/index.php' => 'authzRoleForm',
    'dashboard/admin/users/roles/index.php#create-role' => 'authzCreateForm',
    'dashboard/admin/themes/assign.php' => 'theme-assign-form',
    'dashboard/admin/themes/customize.php' => 'tc-main-form',
    'dashboard/admin/sidebar/index.php' => 'sidebar-create-zone-form',
    'dashboard/admin/sidebar/index.php#edit-zone' => 'sidebar-edit-zone-form',
    'dashboard/admin/sidebar/index.php#add-widget' => 'sidebar-add-widget-form',
    'dashboard/admin/sidebar/index.php#widgets' => 'sidebar-widgets-form',
    'dashboard/admin/menus/index.php' => 'menu-items-draft-form',
    'dashboard/admin/menus/index.php#edit-item' => 'menuItemEditForm',
    'dashboard/admin/menus/index.php#add-item' => 'menu-add-item-form',
    'dashboard/admin/menus/index.php#create-menu' => 'menu-create-form',
    'dashboard/admin/menus/index.php#rename-menu' => 'menu-rename-form',
    'dashboard/admin/shortcodes/edit.php' => 'sc-form',
    'dashboard/admin/shortcodes/layout.php' => 'layout-form',
];

foreach ($forms as $path => $id) {
    $sourcePath = explode('#', $path, 2)[0];
    $source = (string)file_get_contents($root . '/' . $sourcePath);
    $idPosition = strpos($source, 'id="' . $id . '"');
    $formMarkup = $idPosition !== false ? substr($source, max(0, $idPosition - 100), 1400) : '';
    $check($idPosition !== false && str_contains($formMarkup, 'data-unsaved-guard'),
        $id . ' opts into the shared unsaved-change guard');
}

$emailSettings = (string)file_get_contents($root . '/dashboard/admin/settings/email.php');
$emailTestPosition = strpos($emailSettings, 'id="email-test-form"');
$emailTestMarkup = $emailTestPosition !== false ? substr($emailSettings, $emailTestPosition, 300) : '';
$check($emailTestPosition !== false && !str_contains($emailTestMarkup, 'data-unsaved-guard'),
    'Send Test Email remains an action form rather than an independently guarded settings form');
$check(str_contains($emailSettings, "data-unsaved-guard-initial-dirty' : ''")
    && str_contains((string)file_get_contents($root . '/dashboard/admin/settings/auth.php'), "data-unsaved-guard-initial-dirty' : ''")
    && str_contains((string)file_get_contents($root . '/dashboard/admin/settings/sidebar.php'), "data-unsaved-guard-initial-dirty' : ''"),
    'Email, Auth, and Sidebar settings preserve guard state after server-side validation errors');
$sidebarSettings = (string)file_get_contents($root . '/dashboard/admin/settings/sidebar.php');
$check(strpos($sidebarSettings, '$current_enabled = $enabled;') < strpos($sidebarSettings, "if (!in_array(\$enabled")
    && strpos($sidebarSettings, '$current_overrides = $new_overrides;') < strpos($sidebarSettings, "if (!in_array(\$enabled"),
    'Sidebar Settings redisplays submitted global and controller values after a rejected save');
$profileSettings = (string)file_get_contents($root . '/dashboard/admin/profile/index.php');
$userEditor = (string)file_get_contents($root . '/dashboard/admin/users/save.php');
$check(str_contains($profileSettings, "'save_profile' && \$errors")
    && str_contains($userEditor, "data-unsaved-guard-initial-dirty' : ''"),
    'Profile and User add/edit forms remain dirty after server-side validation errors');
$check(str_contains($profileSettings, "imgInput.dispatchEvent(new Event('change', { bubbles: true }))")
    && str_contains($profileSettings, 'changeProfileImage(m.url)')
    && str_contains($profileSettings, 'changeProfileImage(data.url)')
    && str_contains($profileSettings, "changeProfileImage('')")
    && str_contains($profileSettings, "formData.append('csrf_token', profileSaveForm.elements.csrf_token.value)"),
    'gallery, upload and clear notify the floating save control without forcing a permanent dirty state');
$currentPasswordPosition = strpos($profileSettings, 'name="current_password"');
$currentPasswordMarkup = $currentPasswordPosition !== false ? substr($profileSettings, $currentPasswordPosition, 220) : '';
$newPasswordPosition = strpos($profileSettings, 'name="password"');
$newPasswordMarkup = $newPasswordPosition !== false ? substr($profileSettings, $newPasswordPosition, 220) : '';
$check(str_contains($currentPasswordMarkup, 'data-unsaved-guard-ignore')
    && !str_contains($newPasswordMarkup, 'data-unsaved-guard-ignore'),
    'Profile ignores autofilled reauthentication proof without ignoring a new password draft');
$check(str_contains($profileSettings, 'name="del_password"')
    && str_contains(substr($profileSettings, (int)strpos($profileSettings, 'name="del_password"'), 220), 'autocomplete="off"'),
    'Profile discourages autofill for the guarded account-deletion password draft');
$check(str_contains($profileSettings, 'guard.confirmDiscardForm(profileDeleteForm)')
    && str_contains($profileSettings, 'profileDeleteForm?.reset()')
    && str_contains($profileSettings, 'guard.markSaved(null, null, profileDeleteForm)'),
    'Profile account-deletion modal confirms and clears an abandoned password draft');
$check(str_contains($profileSettings, 'guard.confirmDiscardForm(profileSaveForm)')
    && substr_count($profileSettings, 'guard.allowNavigation()') >= 2
    && str_contains($userEditor, 'guard.allowNavigation()'),
    'approved Profile save/delete and User save actions bypass only their intentional navigation');
$roleManager = (string)file_get_contents($root . '/dashboard/admin/users/roles/index.php');
$check(str_contains($roleManager, "\$hasPreservedUnsavedState ? ' data-unsaved-guard-initial-dirty'")
    && !str_contains($roleManager, "window.addEventListener('beforeunload'")
    && !str_contains($roleManager, "document.querySelectorAll('[data-role-nav]').forEach"),
    'Role editor preserves rejected values and delegates navigation and unload protection to the shared guard');
$check(str_contains($roleManager, 'guard.confirmDiscardForm(createForm)')
    && str_contains($roleManager, 'createForm?.reset()')
    && str_contains($roleManager, 'guard.markSaved(null, null, createForm)'),
    'Create Role modal confirms before closing and resets its discarded draft baseline');
$check(str_contains($roleManager, 'guard.confirmDiscardForm(form)')
    && substr_count($roleManager, 'guard.allowNavigation()') >= 2
    && str_contains($roleManager, 'createForm.submit()')
    && str_contains($roleManager, 'deleteForm?.submit()'),
    'Create and delete role actions protect active drafts and bypass only intentional navigation');
$themeAssignments = (string)file_get_contents($root . '/dashboard/admin/themes/assign.php');
$check(str_contains($themeAssignments, 'function confirmAssignmentDiscard()')
    && str_contains($themeAssignments, 'guard.confirmDiscardForm(assignForm)')
    && str_contains($themeAssignments, 'function submitIntentional(form)')
    && str_contains($themeAssignments, 'submitIntentional(assignForm)'),
    'Per-slot assignment save uses the shared guard and bypasses only its approved submission');
$check(str_contains($themeAssignments, 'data-assignment-bar')
    && str_contains($themeAssignments, 'function assignmentIsDirty()')
    && str_contains($themeAssignments, 'guard.isDirty(assignForm)')
    && str_contains($themeAssignments, 'input.value !== input.defaultValue')
    && str_contains($themeAssignments, 'assignmentApply.disabled = !dirty')
    && str_contains($themeAssignments, 'warningPlaceholder.replaceChildren()')
    && !str_contains($themeAssignments, 'themeEdit.onclick')
    && !str_contains($themeAssignments, 'postEdit.onclick'),
    'sticky assignment actions reflect exact hidden-input dirty state while Edit links retain shared navigation protection and custom selection clears stale warnings');
$check(substr_count($themeAssignments, 'submitAfterAssignmentDiscard(form)') >= 4
    && str_contains($themeAssignments, "qsa('.js-theme-manager-page-action')")
    && str_contains($themeAssignments, 'confirmAssignmentDiscard().then(function(confirmed)')
    && str_contains($themeAssignments, 'if (confirmed) beginThemeUpdate(folder);'),
    'Theme management actions protect active per-slot assignment drafts');
$themeCustomizer = (string)file_get_contents($root . '/dashboard/admin/themes/customize.php');
$check(substr_count($themeCustomizer, 'data-unsaved-guard') >= 5
    && str_contains($themeCustomizer, 'class="tz-draft-form" id="tz-form-')
    && str_contains($themeCustomizer, 'class="tz-add-form tz-draft-form"')
    && str_contains($themeCustomizer, 'class="tz-draft-form" id="tc-main-form"'),
    'Core Customize main, widget, and add-gadget editors use the shared guard');
$check(str_contains($themeCustomizer, 'function firstDirtyDraft(excluded)')
    && str_contains($themeCustomizer, 'guard.isDirty(form)')
    && str_contains($themeCustomizer, 'confirmDraftDiscard(otherDraft)')
    && str_contains($themeCustomizer, 'submitIntentional(form)'),
    'Customize saves protect other active drafts and bypass only the approved submission');
$check(substr_count($themeCustomizer, 'submitActionAfterDraftDiscard(form)') >= 3
    && str_contains($themeCustomizer, 'window.tzDeleteWidget')
    && str_contains($themeCustomizer, 'window.tzLoadDefaults'),
    'Customize delete and default-layout actions protect all active drafts');

$layout = (string)file_get_contents($root . '/dashboard/theme/adiwira/layout.php');
$confirmScript = strpos($layout, '/static/components/confirm/confirm.js');
$guardScript = strpos($layout, '/static/dashboard/js/unsaved-guard.js');
$check($confirmScript !== false && $guardScript !== false && $confirmScript < $guardScript,
    'the dashboard loads the shared guard after the Core confirmation component');
$check(str_contains($layout, "'badge' => __('Confirmation required')")
    && str_contains($layout, "'title' => __('Unsaved changes')")
    && str_contains($layout, "'message' => __('Discard unsaved changes?')")
    && str_contains($layout, "'confirm' => __('Discard changes')")
    && str_contains($layout, "'cancel' => __('Keep editing')"),
    'guard modal labels use existing translated Core strings');

$guard = (string)file_get_contents($root . '/public/static/dashboard/js/unsaved-guard.js');
$siteSettings = (string)file_get_contents($root . '/dashboard/admin/settings/site.php');
$authSettings = (string)file_get_contents($root . '/dashboard/admin/settings/auth.php');
$auditSettings = (string)file_get_contents($root . '/dashboard/admin/settings/audit.php');
$dashboardCss = (string)file_get_contents($root . '/public/static/dashboard/css/style.css');
$check(str_contains($siteSettings, 'data-unsaved-floating-save')
    && str_contains($authSettings, 'data-unsaved-floating-save')
     && str_contains($auditSettings, 'data-unsaved-floating-save')
     && str_contains($auditSettings, 'settings-floating-actions')
     && str_contains($siteSettings, 'data-unsaved-clean-title="<?= e(__(\'No changes to save\')) ?>"')
     && str_contains($siteSettings, "svg_ico('arrow-left')")
     && str_contains($guard, 'function syncFloatingSave(form)')
     && str_contains($guard, "form.addEventListener('input', scheduleFloatingSave)")
     && str_contains($guard, "form.addEventListener('change', scheduleFloatingSave)")
     && str_contains($guard, "button.classList.toggle('is-visible', dirty)")
     && str_contains($guard, 'button.disabled = !dirty')
      && str_contains($guard, "button.closest('.settings-floating-save-tip')")
     && str_contains($dashboardCss, ".settings-floating-actions{\n  position:sticky;")
     && str_contains($dashboardCss, 'justify-content:flex-end;')
     && str_contains($dashboardCss, 'border-radius:12px;')
     && str_contains($dashboardCss, 'min-width:118px;')
     && str_contains($dashboardCss, 'opacity:.52;')
     && str_contains($dashboardCss, '.settings-floating-save.is-ready.is-visible{'),
     'Site and Auth Settings keep a floating Save action disabled until dirty');
$check(str_contains($guard, 'Array.from(form.elements || [])')
    && str_contains($guard, "new Set(['csrf_token', 'save_nonce', 'return_to', 'id', 'ajax'])")
    && str_contains($guard, 'control.disabled')
    && str_contains($guard, "control.hasAttribute('data-unsaved-guard-ignore')")
    && str_contains($guard, "name === 'content' && hasManagedContentEditor")
    && str_contains($guard, "type === 'checkbox' || type === 'radio'")
    && str_contains($guard, "type === 'select-multiple'")
    && str_contains($guard, "type === 'file'"),
    'state snapshots cover successful form controls while excluding server-only fields');
$check(str_contains($guard, "form.hasAttribute('data-unsaved-guard-initial-dirty')")
    && str_contains($guard, 'state.forcedDirty.add(form)')
    && str_contains($guard, 'state.forcedDirty.delete(target)'),
    'server-rejected form values remain dirty until a successful save');
$check(str_contains($guard, 'window.__adam_quill_instance.root.innerHTML')
    && str_contains($guard, 'editQuill.getInstance()')
    && str_contains($guard, 'helper.getInstance()')
    && str_contains($guard, "input[name=\"editor_mode\"]:checked")
    && str_contains($guard, 'if (selectedMode) return String(canonical.value);'),
    'snapshots read add/edit Quill, CodeMirror, and extension-owned canonical editor state');
$check(str_contains($guard, "document.addEventListener('click', handleClick)")
    && str_contains($guard, 'event.defaultPrevented')
    && str_contains($guard, 'event.metaKey || event.ctrlKey || event.shiftKey || event.altKey')
    && str_contains($guard, "link.hasAttribute('download')")
    && str_contains($guard, ".startsWith('#')")
    && str_contains($guard, "target !== '_self'"),
    'delegated navigation guard preserves handled, modified, download, hash, and new-context links');
$confirm = (string)file_get_contents($root . '/public/static/components/confirm/confirm.js');
$translations = (string)file_get_contents($root . '/schema/translations.sql');
$check(str_contains($guard, "badgeText: labels.badge || 'Confirmation required'")
    && str_contains($confirm, 'opts.badgeText')
    && str_contains($translations, "('default', 'Confirmation required', 'Perlu konfirmasi', 'id')")
    && str_contains($translations, "('default', 'Confirmation required', 'Bestätigung erforderlich', 'de')"),
    'the confirmation badge uses English source text with Indonesian and German seeds');
$check(str_contains($layout, 'window.newNotifConfirmI18n =')
    && str_contains($layout, "'warningBadge' => __('Confirmation required')")
    && str_contains($confirm, 'window.newNotifConfirmI18n || {}')
    && str_contains($confirm, "labels.warningBadge || 'Confirmation required'")
    && !str_contains($confirm, 'Perlu konfirmasi')
    && !str_contains($confirm, 'Lanjutkan aksi ini?'),
    'shared confirmation defaults follow the active admin locale instead of hard-coded Indonesian text');
$check(str_contains($guard, 'window.NewNotifConfirm.warning(options)')
    && str_contains($guard, "focus: 'cancel'")
    && str_contains($guard, 'event.preventDefault();')
    && str_contains($guard, 'if (state.confirming) return Promise.resolve(false);')
    && str_contains($guard, 'confirmDiscardForm().then(function (confirmed)')
    && str_contains($guard, 'window.location.assign(url.href)'),
    'current-tab navigation uses one accessible Core warning modal and blocks repeated clicks before leaving');
$check(str_contains($confirm, 'ev.stopImmediatePropagation();'),
    'Escape dismisses only the active confirmation without closing its parent asset modal');
$check(str_contains($translations, "('default', 'Insert this file without saving its metadata changes?', 'Sisipkan file ini tanpa menyimpan perubahan metadatanya?', 'id')")
    && str_contains($translations, "('default', 'Insert this file without saving its metadata changes?', 'Diese Datei einfügen, ohne die Metadatenänderungen zu speichern?', 'de')")
    && str_contains($translations, "('default', 'Insert without saving', 'Sisipkan tanpa menyimpan', 'id')")
    && str_contains($translations, "('default', 'Insert without saving', 'Ohne Speichern einfügen', 'de')"),
    'File Insert warning has Indonesian and German translation seeds');
$check(str_contains($guard, "window.addEventListener('beforeunload', handleBeforeUnload)")
    && str_contains($guard, 'event.preventDefault()')
    && str_contains($guard, "event.returnValue = ''"),
    'tab close, browser close, reload, and document history use the native beforeunload guard');
$check(str_contains($guard, "form.addEventListener('submit', handleNativeSubmit)")
    && str_contains($guard, 'if (event.defaultPrevented) return;')
    && str_contains($guard, 'setTimeout(function () { state.bypass = false; }, 1000);'),
    'only uncancelled native submissions temporarily bypass the unload warning');
$check(str_contains($guard, 'setTimeout(mount, 0);'),
    'the initial baseline waits for existing DOMContentLoaded editor initializers');
$check(str_contains($guard, 'state.forms.push(form)')
    && str_contains($guard, 'baselines: new WeakMap()')
    && str_contains($guard, 'new MutationObserver(function (mutations)')
    && str_contains($guard, "node.matches('form[data-unsaved-guard]')")
    && str_contains($guard, 'function pruneForms()')
    && str_contains($guard, 'if (!state.form || state.form.isConnected) return;')
    && str_contains($guard, 'function unregister(form)'),
    'the guard registers dynamic modal forms and restores previously active guarded forms');

$ajaxSave = (string)file_get_contents($root . '/public/static/js/edit/ajax_save.js');
$check(str_contains($ajaxSave, "form.querySelector('input[name=\"editor_mode\"]:checked')")
    && str_contains($ajaxSave, 'event.defaultPrevented || !ownsMode()')
    && str_contains($ajaxSave, 'form.requestSubmit();'),
    'the Core AJAX saver leaves extension-owned editor modes and native submit synchronization intact');
$postEdit = (string)file_get_contents($root . '/dashboard/admin/posts/edit.php');
$pageEdit = (string)file_get_contents($root . '/dashboard/admin/pages/edit.php');
$check(str_contains($postEdit, 'JyavaniEditor.mountForm(') && str_contains($pageEdit, 'JyavaniEditor.mountForm(')
    && !str_contains($postEdit . $pageEdit, 'function submitAjax('), 'Post and Page have a single save owner');
$categoryAdd = (string)file_get_contents($root . '/dashboard/admin/categories/add.php');
$categoryEdit = (string)file_get_contents($root . '/dashboard/admin/categories/edit.php');
$check(str_contains($categoryAdd, 'confirmed = true;')
    && str_contains($categoryAdd, 'setTimeout(function(){ form.requestSubmit(); }, 0);')
    && !str_contains($categoryAdd, 'form.submit();')
    && str_contains($categoryEdit, 'confirmed = true;')
    && str_contains($categoryEdit, 'setTimeout(function(){ form.requestSubmit(); }, 0);')
    && !str_contains($categoryEdit, 'form.submit();'),
    'Category save confirmation redispatches outside the original submit task so the guard can allow approved navigation');
$check(str_contains($ajaxSave, 'guard?.capture(form)')
    && str_contains($ajaxSave, 'field.value === body.get(name)')
    && str_contains($ajaxSave, 'guard.markSaved(submitted, canonical, form)')
    && str_contains($guard, 'function rebaseSnapshot(snapshotValue, canonicalValues)'),
    'AJAX success rebases the submitted state while preserving newer edits and canonical slug state');
$themeEdit = (string)file_get_contents($root . '/dashboard/admin/themes/edit.php');
$check(str_contains($themeEdit, 'JyavaniEditor.mountForm(form, { editor })') && str_contains($ajaxSave, 'data.new_save_nonce'),
    'Theme AJAX success also rebases submitted state and preserves edits made during the request');
$layoutEditor = (string)file_get_contents($root . '/dashboard/admin/shortcodes/layout.php');
$check(str_contains($layoutEditor, 'var submittedSnapshot = unsavedGuard')
    && str_contains($layoutEditor, 'unsavedGuard.capture(form)')
    && str_contains($layoutEditor, 'hiddenName.value === submittedName')
    && str_contains($layoutEditor, 'unsavedGuard.markSaved(submittedSnapshot, canonicalName ? { layout_name: canonicalName } : null, form);'),
    'Layout AJAX success rebases submitted PHP and the canonical layout name while preserving newer edits');

$mediaIndex = (string)file_get_contents($root . '/dashboard/admin/media/index.php');
$fileIndex = (string)file_get_contents($root . '/dashboard/admin/file/index.php');
$mediaModal = (string)file_get_contents($root . '/dashboard/admin/modal_img/single_modal.php');
$fileModal = (string)file_get_contents($root . '/dashboard/admin/modal_file/single_modal.php');
$fileSingle = (string)file_get_contents($root . '/dashboard/admin/file/single.php');
$modalHelpers = (string)file_get_contents($root . '/public/static/js/add/modal-helpers.js');
$mediaSave = (string)file_get_contents($root . '/public/static/components/media-detail/media-detail.js');
$check(str_contains($mediaIndex, 'JyavaniMediaDetail.save(') && !str_contains($mediaModal, 'JyavaniMediaDetail.save(')
    && str_contains($mediaSave, "form.dataset.mediaDetail !== 'library'")
    && str_contains($mediaSave, 'guard?.capture(form)') && str_contains($mediaSave, 'guard?.markSaved(submittedSnapshot, null, form)')
    && str_contains($fileIndex, 'guard.capture(form)') && str_contains($fileIndex, 'guard.markSaved(submittedSnapshot, null, form)')
    && str_contains($fileModal, 'guard.capture(form)') && str_contains($fileModal, 'guard.markSaved(submittedSnapshot, null, form)')
    && str_contains($fileSingle, 'guard.capture(form)') && str_contains($fileSingle, 'guard.markSaved(submittedSnapshot, null, form)'),
    'Media and File single AJAX saves rebase the submitted form while preserving newer edits');
$check(str_contains($mediaIndex, 'guard.confirmDiscardForm(form)')
    && str_contains($mediaIndex, 'if (e.target === modalBackdrop)')
    && str_contains($mediaIndex, 'window.adamModalClose();')
    && str_contains($fileIndex, 'guard.confirmDiscardForm(form)')
    && str_contains($modalHelpers, 'guard.confirmDiscardForm(form)')
    && str_contains($mediaModal, 'data-media-detail="gallery"') && !str_contains($mediaModal, 'mdlib-media-edit-form')
    && str_contains($fileModal, "__('Insert this file without saving its metadata changes?')")
    && str_contains($fileModal, "__('Insert without saving')")
    && str_contains((string)file_get_contents($root . '/dashboard/admin/modal_file/index.php'), 'guard.confirmDiscardForm(form)'),
    'single detail close, Back, and Insert paths confirm before discarding dirty metadata');

$sidebarManager = (string)file_get_contents($root . '/dashboard/admin/sidebar/index.php');
$check(str_contains($sidebarManager, 'guard.confirmDiscardForm(form)')
    && str_contains($sidebarManager, 'form.reset();')
    && str_contains($sidebarManager, 'guard.markSaved(null, null, form)'),
    'Create Zone close confirms before discarding and resets its guarded draft baseline');
$check(str_contains($sidebarManager, 'function firstDirtyForm(excluded)')
    && str_contains($sidebarManager, 'guard.isDirty(form)')
    && str_contains($sidebarManager, 'guard.confirmDiscardForm(dirtyForm)')
    && str_contains($sidebarManager, "submitActionForm(document.getElementById('sidebar-primary-form'), null)"),
    'Sidebar actions confirm before discarding a different dirty zone or gadget form');
$check(substr_count($sidebarManager, 'bindNavigationSelect(') >= 3
    && str_contains($sidebarManager, 'guard.confirmDiscardForm()')
    && str_contains($sidebarManager, 'select.value = originalValue;'),
    'zone and translation selectors guard programmatic navigation and restore cancelled selections');
$check(str_contains($sidebarManager, 'function deleteWidget(btn, id)')
    && str_contains($sidebarManager, 'if (confirmed) submitDelete();')
    && str_contains($sidebarManager, 'guard.allowNavigation();'),
    'widget deletion confirms before abandoning unsaved gadget settings');

$menuManager = (string)file_get_contents($root . '/dashboard/admin/menus/index.php');
$check(str_contains($menuManager, 'name="menu_items_json"')
    && substr_count($menuManager, 'syncItemsDraft();') >= 7
    && str_contains($menuManager, 'itemsDraftState.value = JSON.stringify(collectItems())'),
    'Menu Manager mirrors add, edit, visibility, hierarchy, removal, and drag changes into a guarded tree snapshot');
$check(str_contains($menuManager, 'guard.confirmDiscardForm(itemEditForm)')
    && str_contains($menuManager, 'currentData.translations = itemEditForm._originalData.translations')
    && str_contains($menuManager, 'closeItemEditor(true)'),
    'menu item editor confirms cancellation and restores only its staged editable fields');
$check(str_contains($menuManager, 'id="menuItemEditModal"')
    && str_contains($menuManager, 'role="dialog" aria-modal="true"')
    && str_contains($menuManager, 'itemEditModal.hidden = false')
    && str_contains($menuManager, "document.body.style.overflow = 'hidden'")
    && str_contains($menuManager, "document.getElementById('editItemLabel').focus()")
    && str_contains($menuManager, 'itemEditForm._returnFocus.focus()'),
    'menu item editing uses an accessible modal with scroll lock and deterministic focus restoration');
$check(str_contains($menuManager, 'event.target === itemEditModal')
    && str_contains($menuManager, "if (event.key === 'Escape')")
    && str_contains($menuManager, "if (event.key === 'Tab')")
    && str_contains($menuManager, 'requestCloseItemEditor();'),
    'menu item modal backdrop, Escape, and keyboard focus remain inside the guarded dialog flow');
$check(str_contains($menuManager, 'var submittedSnapshot = guard')
    && str_contains($menuManager, 'guard.capture(itemsDraftForm)')
    && str_contains($menuManager, "menusGrid.setAttribute('inert', '')")
    && str_contains($menuManager, 'guard.markSaved(submittedSnapshot, null, itemsDraftForm)')
    && str_contains($menuManager, 'guard.allowNavigation();'),
    'Menu item AJAX save freezes editing and rebases the submitted tree before its intentional reload');
$check(str_contains($menuManager, 'function confirmOtherDrafts(excluded)')
    && str_contains($menuManager, 'submitActionForm(createMenuForm, createMenuForm')
    && str_contains($menuManager, "submitActionForm(document.getElementById('menu-default-form'), null")
    && str_contains($menuManager, 'guard.confirmDiscardForm()')
    && str_contains($menuManager, 'guard.confirmDiscardForm(createMenuForm)')
    && str_contains($menuManager, "menuSelect.value = menusGrid && menusGrid.classList.contains('is-create-mode') ? createMenuOption : originalMenu;"),
    'menu create, rename, default, delete, and menu switching protect other active drafts');
$check(str_contains($menuManager, 'function closeRenameModal()')
    && str_contains($menuManager, 'renameMenuForm.reset()')
    && str_contains($menuManager, 'markFormSaved(renameMenuForm)')
    && str_contains($menuManager, 'event.target === renameModal'),
    'Rename Menu backdrop, Cancel, and Escape use the guarded close path');

if ($failures !== []) {
    fwrite(STDERR, count($failures) . " unsaved content guard contract check(s) failed.\n");
    exit(1);
}

echo "Unsaved content guard contract passed ({$checks} checks).\n";

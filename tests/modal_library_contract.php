<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$files = [
    'image' => (string)file_get_contents($root . '/dashboard/admin/modal_img/list_modal.php'),
    'file' => (string)file_get_contents($root . '/dashboard/admin/modal_file/list_modal.php'),
    'file_index' => (string)file_get_contents($root . '/dashboard/admin/modal_file/index.php'),
    'file_add_modal' => (string)file_get_contents($root . '/dashboard/admin/modal_file/add_modal.php'),
    'media_list' => (string)file_get_contents($root . '/dashboard/admin/media/list.php'),
    'file_list' => (string)file_get_contents($root . '/dashboard/admin/file/list.php'),
    'media_index' => (string)file_get_contents($root . '/dashboard/admin/media/index.php'),
    'manager_file_index' => (string)file_get_contents($root . '/dashboard/admin/file/index.php'),
    'media_single' => (string)file_get_contents($root . '/dashboard/admin/media/single.php'),
    'file_single' => (string)file_get_contents($root . '/dashboard/admin/file/single.php'),
    'modal_media_single' => (string)file_get_contents($root . '/dashboard/admin/modal_img/single_modal.php'),
    'modal_file_single' => (string)file_get_contents($root . '/dashboard/admin/modal_file/single_modal.php'),
    'media_index_modal' => (string)file_get_contents($root . '/dashboard/admin/modal_img/index.php'),
    'media_add_modal' => (string)file_get_contents($root . '/dashboard/admin/modal_img/add_modal.php'),
    'media_add' => (string)file_get_contents($root . '/dashboard/admin/media/add.php'),
    'file_add' => (string)file_get_contents($root . '/dashboard/admin/file/add.php'),
    'media_selector' => (string)file_get_contents($root . '/public/static/js/add/media-selector.js'),
    'file_selector' => (string)file_get_contents($root . '/public/static/js/add/file-selector.js'),
    'modal_helpers' => (string)file_get_contents($root . '/public/static/js/add/modal-helpers.js'),
    'css' => (string)file_get_contents($root . '/public/static/dashboard/css/style.css'),
    'translations' => (string)file_get_contents($root . '/schema/translations.sql'),
];
$failures = [];
$check = static function (bool $passed, string $message) use (&$failures): void {
    echo ($passed ? 'PASS' : 'FAIL') . ' ' . $message . PHP_EOL;
    if (!$passed) $failures[] = $message;
};

foreach (['image', 'file'] as $type) {
    $check(str_contains($files[$type], '$perPageOptions = [20, 50, 100, 200]'), $type . ' modal exposes the supported page sizes');
    $check(str_contains($files[$type], ": 20;"), $type . ' modal defaults to 20 items');
    $check(str_contains($files[$type], 'id="mdlib-per-page"'), $type . ' modal renders a page-size selector');
    $check(str_contains($files[$type], 'mdlib-list-skeleton'), $type . ' modal uses skeleton loading');
}
$check(str_contains($files['image'], 'loading="lazy" decoding="async"'), 'image thumbnails use native lazy loading');
$check(str_contains($files['image'], 'AbortController'), 'image list cancels stale requests');
$check(str_contains($files['file_index'], 'fileListSkeleton()'), 'hosted file modal uses card skeletons');
$check(str_contains($files['file_index'], 'return loadList(true, url || lastListUrl);'), 'hosted file modal retains the current list URL');
$check(str_contains($files['file_index'], 'document.createDocumentFragment()')
    && str_contains($files['file_index'], 'host.replaceChildren(lastListFragment)'), 'failed file refreshes restore the live list DOM and its handlers');
$check(substr_count($files['file_index'], 'requestId !== listRequestSequence') >= 2, 'hosted file modal ignores stale successes and errors');
$viewPosition = strpos($files['file_index'], "host.setAttribute('data-view', 'list');");
$fetchPosition = strpos($files['file_index'], 'const replaced = await fetchIntoLibrary');
$check($viewPosition !== false && $fetchPosition !== false && $viewPosition > $fetchPosition, 'file modal marks list view only after a successful response');
$check(str_contains($files['css'], '.mdlib-list-skeleton--image') && str_contains($files['css'], '.mdlib-list-skeleton--file'), 'shared stylesheet defines both skeleton layouts');
$check(str_contains($files['css'], '.mdlib-pager button'), 'file pager buttons share pager styling');
$check(preg_match('/\.mdlib-pic\{(?=[^}]*display:flex)(?=[^}]*flex-direction:column)(?=[^}]*min-width:0)[^}]*\}/s', $files['css']) === 1
    && preg_match('/\.mdlib-pic-sub\{[^}]*overflow-wrap:anywhere/s', $files['css']) === 1
    && preg_match('/\.mdlib-pic-actions\{[^}]*margin-top:auto/s', $files['css']) === 1,
    'image modal cards contain long filenames and pin actions to the card footer');
$check(preg_match('/\.mdlib-meta\{(?=[^}]*display:flex)(?=[^}]*flex-direction:column)(?=[^}]*align-self:stretch)[^}]*\}/s', $files['css']) === 1
    && preg_match('/\.mdlib-card \.mdlib-actions\{[^}]*margin-top:auto/s', $files['css']) === 1,
    'file modal cards pin actions below variable badge content');

foreach (['media_list', 'file_list'] as $type) {
    $check(str_contains($files[$type], '$perPageOptions = [20, 50, 100, 200]'), $type . ' manager exposes supported page sizes');
    $check(str_contains($files[$type], "?? 20"), $type . ' manager defaults to 20 items');
    $check(str_contains($files[$type], 'id="media-per-page"'), $type . ' manager renders a page-size selector');
    $check(str_contains($files[$type], "_e('Previous')") && str_contains($files[$type], "_e('Next')"), $type . ' manager pager includes previous and next controls');
    $check(str_contains($files[$type], 'media-list-range'), $type . ' manager reports the visible result range');
}
$check(str_contains($files['media_index'], "'&per_page=' + encodeURIComponent(perPage)"), 'media manager preserves page size during AJAX refresh');
$check(str_contains($files['manager_file_index'], "'&per_page=' + encodeURIComponent(perPage)"), 'file manager preserves page size during AJAX refresh');
$check(str_contains($files['media_index'], 'AbortController') && str_contains($files['manager_file_index'], 'AbortController'), 'manager lists cancel stale AJAX refreshes');
$check(!str_contains($files['manager_file_index'], "if ('<?= \$initialTab ?>' === 'list')"),
    'File Manager keeps the server-rendered initial list stable instead of replacing an opened row menu');
$check(!str_contains($files['manager_file_index'], "if (target === 'list') {\n        await refreshFileListPanel"),
    'File Manager tab switching keeps the server-rendered list stable instead of replacing an opened row menu');
$check(str_contains($files['media_list'], 'window.mediaUi.refreshListPanel({ silent: silent, q: q, page: p, perPage: perPage })'), 'media list delegates hosted refreshes to one request coordinator');
$component = file_get_contents($root . '/cfg/helpers/media_detail.php');
$check(str_contains($files['media_single'], '../modal_img/single_modal.php') && !str_contains($files['media_single'], '<form')
    && str_contains($files['modal_media_single'], 'media_detail_file('), 'Library delegates to the single image detail template');
$files['modal_media_single'] .= $component;
foreach (['file_single', 'modal_media_single', 'modal_file_single'] as $type) {
    $check(str_contains($files[$type], 'asset-detail'), $type . ' uses the enhanced detail workspace');
    $check(str_contains($files[$type], 'asset-detail-open'), $type . ' exposes a prominent open action');
}
$fileFormStart = strpos($files['file_single'], '<form id="file-edit-form"');
$fileFormEnd = strpos($files['file_single'], '</form>', $fileFormStart ?: 0);
$fileSaveButton = strpos($files['file_single'], 'id="file-save-btn"');
$check($fileFormStart !== false && $fileFormEnd !== false && $fileSaveButton !== false && $fileSaveButton < $fileFormEnd, 'file manager actions remain inside the metadata form');
$copySurfaces = $files['file_single'] . $files['media_single'] . $files['modal_file_single'] . $files['modal_media_single'];
$check(str_contains($files['file_single'], 'id="file-url" readonly value="<?= htmlspecialchars($copyUrl')
    && str_contains($files['modal_media_single'], 'media_detail_absolute_url((string)$data[\'url\'], $pdo)')
    && str_contains($files['modal_file_single'], 'id="mdlib-file-url" type="text" readonly value="<?= htmlspecialchars($copyUrl')
    && str_contains($component, 'data-file-url data-media-url type="text" readonly value="<?= e($url)')
    && !str_contains($copySurfaces, 'url-prefix')
    && !str_contains($copySurfaces, 'id="file-url-path"')
    && !str_contains($copySurfaces, 'id="media-url-path"')
    && !str_contains($copySurfaces, 'id="mdlib-url-path"'),
    'all asset detail surfaces expose one complete URL field instead of split domain and path controls');
$check(str_contains($files['manager_file_index'], "scope.querySelector('#file-url')")
    && str_contains($files['media_index'], "scope.querySelector('#media-url')")
    && str_contains($files['modal_file_single'], "getElementById('mdlib-file-url')")
    && str_contains($files['modal_media_single'], "pane.querySelector('[data-file-url]')")
    && !str_contains($files['manager_file_index'] . $files['media_index'] . $files['modal_media_single'], "prefix.replace(/\\/$/, '')"),
    'asset copy handlers copy the displayed complete URL without reconstructing it in JavaScript');
$check(strpos($files['file_single'], "_e('File URL')") < strpos($files['file_single'], "_e('Metadata')")
    && str_contains($files['css'], 'grid-template-columns:minmax(0,1fr)'),
    'file manager places File URL above Metadata in one column');
$check(substr_count($files['media_single'] . $files['modal_media_single'] . $files['file_single'] . $files['modal_file_single'],
    'asset_detail_actions_render($pdo, $detailActionContext)') === 3,
    'all asset detail surfaces render the shared extension action contract');
$check(str_contains($files['css'], '.btn{') && preg_match('/\.btn\{[^}]*text-decoration:\s*none/s', $files['css']) === 1,
    'File Library anchor buttons do not inherit browser underlines');
$check(str_contains($files['modal_file_single'], 'querySelector(\'[name="access_scope"]\')')
    && str_contains($files['modal_file_single'], 'querySelector(\'input[name="is_downloadable"]\')'), 'file modal insert reads current editable access values');
$check(substr_count($files['file_single'] . $files['modal_file_single'], 'class="asset-scope-readonly"') === 2
    && substr_count($files['file_single'] . $files['modal_file_single'], 'class="field-help__tooltip" role="tooltip"') === 2
    && substr_count($files['file_single'] . $files['modal_file_single'], 'name="access_scope" value="public"') === 2
    && substr_count($files['file_single'] . $files['modal_file_single'], 'role="textbox" aria-readonly="true"') === 2
    && substr_count($files['file_single'] . $files['modal_file_single'], "aria-label=\"<?= htmlspecialchars(__('Access Scope')") === 2
    && !str_contains($files['file_single'] . $files['modal_file_single'], "\$visibility === 'public' ? 'disabled' : ''")
    && substr_count($files['file_single'] . $files['modal_file_single'], '<option value="public"') === 0,
    'public File scope is read-only with accessible guidance while private scope exposes only persistable choices');
$check(str_contains($files['modal_file_single'], 'for="mdlib-file-access-scope"')
    && str_contains($files['modal_file_single'], 'id="mdlib-file-access-scope" class="mdlib-input" name="access_scope"'),
    'private File modal scope select has an explicit accessible label');
$check(substr_count($files['file_list'] . $files['file'],
    "\$showAccessScope = !(\$visibility === 'public' && \$accessScope === 'public')") === 2
    && str_contains($files['modal_file_single'], "\$showAccessScope = !(\$visibility === 'public' && \$accessScope === 'public')")
    && str_contains($files['file_single'], "\$showAccessScope = !(\$visibility === 'public' && \$accessScope === 'public')")
    && str_contains($files['file_add_modal'], "const showAccessScope = !(visibility === 'public' && scope === 'public')")
    && str_contains($files['file_add_modal'], "\${showAccessScope ? '<span class=\"mdlib-pill\">'")
    && str_contains($files['file_add_modal'], 'const scopeLabels = {')
    && str_contains($files['file_add_modal'], "const modeLabel = finalVisibility === 'private' ? <?= json_encode(__('Private')) ?> : <?= json_encode(__('Public')) ?>")
    && str_contains((string)file_get_contents($root . '/dashboard/admin/file/add.php'), 'const scopeLabels = {'),
    'File list, detail, and upload-result surfaces suppress only the redundant public access-scope label');
$check(str_contains($files['translations'], "('default', 'Public file always has public access scope. For private, re-upload in Private mode.', 'File publik selalu memiliki ruang lingkup akses publik. Untuk privat, unggah ulang dalam mode Pribadi.', 'id')")
    && str_contains($files['translations'], "('default', 'Public file always has public access scope. For private, re-upload in Private mode.', 'Öffentliche Dateien haben immer einen öffentlichen Zugriffsbereich. Wenn Sie privat sind, laden Sie es erneut im privaten Modus hoch.', 'de')"),
    'public File scope guidance has Indonesian and German translations');
$check(str_contains($files['modal_file_single'], "__('Insert this file without saving its metadata changes?')")
    && str_contains($files['modal_file_single'], "__('Insert without saving')"), 'file modal explains that Insert does not persist dirty metadata');
$check(str_contains($files['css'], '.asset-detail-card') && str_contains($files['css'], '.media-list-footer'), 'shared stylesheet defines detail and list pagination enhancements');
$check(!preg_match('/\.panel:hover(?:\s*,[^\{]*)?\{[^}]*\btransform\s*:/s', $files['css']),
    'dashboard panels do not transform fixed descendant menus while hovered');
$check(str_contains($files['file_add_modal'], 'id="mdlib-access-scope" class="mdlib-select"')
    && str_contains($files['media_add_modal'], 'id="mdlib-access-scope" class="mdlib-select"')
    && str_contains($files['media_add'], 'id="media-visibility" class="inp"')
    && str_contains($files['media_add'], 'id="media-access-scope" class="inp"')
    && str_contains($files['file_add'], 'id="file-visibility" class="inp"')
    && str_contains($files['file_add'], 'id="file-access-scope" class="inp"'),
    'asset manager and modal upload selectors use shared theme controls');
$check(str_contains($files['media_list'], 'id="visibility-filter" class="inp"')
    && str_contains($files['file_list'], 'id="visibility-filter" class="inp"')
    && str_contains($files['media_list'], 'asset-list-badge')
    && str_contains($files['file_list'], 'asset-list-badge')
    && !str_contains($files['media_list'] . $files['file_list'], 'background:#fee2e2'),
    'asset manager filters and badges avoid native or fixed light styling');
$check(str_contains($files['file_list'], 'class="file-actions-cell"')
    && str_contains($files['file_list'], 'class="adam-actions__trigger"')
    && str_contains($files['file_list'], 'class="adam-actions__menu" role="menu" hidden')
    && str_contains($files['file_list'], 'role="menuitem" class="btn-open"')
    && str_contains($files['file_list'], "svg_ico(\$isPrivate ? 'eye' : 'download')"),
    'File Manager groups Open and Download or View in the reusable Core overflow menu');
$check(substr_count($files['media_index_modal'] . $files['file_index'], '/static/dashboard/css/style.css?v=') === 2
    && substr_count($files['media_index_modal'] . $files['file_index'], 'class="theme-<?=h($modalTheme)?>"') === 2
    && substr_count($files['media_index_modal'] . $files['file_index'], '<body class="ad-body">') === 2,
    'standalone asset modals load dashboard theme tokens and honor the saved theme');
$check(str_contains($files['css'], '@media (max-width:720px)')
    && str_contains($files['css'], 'padding:max(12px, env(safe-area-inset-top))')
    && str_contains($files['css'], 'max-height:calc(100dvh - 24px) !important;')
    && str_contains($files['css'], '#adam-modal-box > .adam-modal-close{')
    && str_contains($files['css'], 'width:44px !important;')
    && str_contains($files['css'], 'border-radius:14px !important;')
    && str_contains($files['css'], 'overscroll-behavior:contain;'),
    'mobile asset modals retain a visible backdrop around a compact shell with an accessible close target');
$check(str_contains($files['file_index'], '<?php if (!$embedded): ?>')
    && substr_count($files['file_index'], 'id="mdlib-close-btn"') === 1
    && str_contains($files['media_index_modal'], 'class="mdlib-toprow mdlib-toprow--media"')
    && substr_count($files['manager_file_index'] . $files['media_index'], 'class="adam-modal-close"') === 2
    && str_contains($files['modal_helpers'], "closeBtn.className = 'adam-modal-close'"),
    'all four asset surfaces expose one consistent outer close control without duplicate modal chrome');
$check(str_contains($files['modal_helpers'], "document.documentElement.style.overflow = 'hidden'")
    && str_contains($files['modal_helpers'], "document.body.style.overflow = 'hidden'")
    && str_contains($files['modal_helpers'], 'bd.__documentOverflow')
    && str_contains($files['modal_helpers'], 'bd.__bodyOverflow'),
    'shared asset modal shell locks and restores background scrolling');
$check(str_contains($files['manager_file_index'], 'modalBackdrop.__documentOverflow')
    && str_contains($files['manager_file_index'], 'modalBackdrop.__bodyOverflow')
    && str_contains($files['media_index'], 'modalBackdrop.__documentOverflow')
    && str_contains($files['media_index'], 'modalBackdrop.__bodyOverflow'),
    'manager detail modals preserve the prior background scroll state');
$check(str_contains($files['modal_helpers'], 'opts.timeoutMs || 30000')
    && str_contains($files['modal_helpers'], "dispatchEvent(new CustomEvent('adam-modal:error'")
    && str_contains($files['media_selector'], 'onError: fail')
    && str_contains($files['file_selector'], 'onError: fail'), 'modal picker fetches have a bounded timeout and reject callers on load failure');
$check(str_contains($files['media_index_modal'], 'session_write_close()')
    && str_contains($files['file_index'], 'session_write_close()')
    && str_contains($files['image'], 'session_write_close()')
    && str_contains($files['file'], 'session_write_close()'), 'read-only modal rendering releases the authenticated session lock before expensive queries');
$check(str_contains($files['media_index_modal'], 'adiwira_is_navigate_request()')
    && str_contains($files['file_index'], 'adiwira_is_navigate_request()')
    && !str_contains($files['file_index'], "realpath((string)(\$_SERVER['SCRIPT_FILENAME']")
    && str_contains($files['modal_helpers'], 'fetch(url, {'),
    'media and file modals allow authenticated fetch injection while masking direct document navigation');
$check(str_contains($files['media_add_modal'], "!defined('DASHBOARD_CONTEXT') && !defined('ADAM_THEME')")
    && str_contains($files['file_add_modal'], "!defined('DASHBOARD_CONTEXT') && !defined('ADAM_THEME')")
    && !str_contains($files['file_add_modal'], "realpath((string)(\$_SERVER['SCRIPT_FILENAME']")
    && substr_count($files['file_add_modal'], 'adiwira_require_editorial($pdo, false)') === 1,
    'embedded upload partials do not re-authenticate after their parent modal releases the session');

if ($failures !== []) {
    fwrite(STDERR, count($failures) . " modal library contract check(s) failed.\n");
    exit(1);
}
echo "RESULT: ALL PASS\n";

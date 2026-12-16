<?php
declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/cfg/helpers/hooks.php';
require_once $root . '/cfg/helpers/editor_helpers.php';
function __(string $text): string { return $text; }
$forms = [
    'Article add' => (string)file_get_contents($root . '/dashboard/admin/posts/add.php'),
    'Article edit' => (string)file_get_contents($root . '/dashboard/admin/posts/edit.php'),
    'Page add' => (string)file_get_contents($root . '/dashboard/admin/pages/add.php'),
    'Page edit' => (string)file_get_contents($root . '/dashboard/admin/pages/edit.php'),
];
$api = (string)file_get_contents($root . '/public/static/js/editor/core-api.js');
$save = (string)file_get_contents($root . '/public/static/js/edit/ajax_save.js');
$mode = (string)file_get_contents($root . '/public/static/js/edit/editor_mode.js');
$quill = (string)file_get_contents($root . '/public/static/js/edit/quill.js');
$codemirror = (string)file_get_contents($root . '/public/static/js/edit/codemirror.js');
$guard = (string)file_get_contents($root . '/public/static/dashboard/js/unsaved-guard.js');
$css = (string)file_get_contents($root . '/public/static/dashboard/css/style.css');
$readme = (string)file_get_contents($root . '/README.md');
$failures = [];
$checks = 0;
$check = static function (bool $condition, string $message) use (&$failures, &$checks): void {
    $checks++;
    echo ($condition ? 'PASS' : 'FAIL') . ' ' . $message . PHP_EOL;
    if (!$condition) $failures[] = $message;
};

foreach ($forms as $label => $source) {
    $check(str_contains($source, 'data-content-editor')
        && str_contains($source, 'data-primary-editor')
        && str_contains($source, 'content_editor_mode_options(')
        && str_contains($source, 'id="content-textarea" data-editor-canonical')
        && str_contains($source, 'id="quill-area"')
        && str_contains($source, 'id="codemirror-area"')
        && str_contains($source, 'content_editor_render_bar(')
        && str_contains($source, '/static/js/edit/codemirror.js')
        && str_contains($source, "filemtime(PUBLIC_PATH . '/static/js/edit/codemirror.js')")
        && str_contains($source, '/static/js/edit/quill.js')
        && str_contains($source, '/static/js/edit/editor_mode.js')
        && str_contains($source, '/static/js/edit/main-init.js'),
        $label . ' exposes the shared dual-editor shell and canonical field');
    $check(str_contains($source, 'data-jyavani-editor-actions')
        && str_contains($source, "do_action('content_editor_before'")
        && str_contains($source, "do_action('content_editor_actions'")
        && str_contains($source, "do_action('content_editor_after'"),
        $label . ' exposes editor UI extension surfaces');
    $check(str_contains($source, 'window.JyavaniEditorContext')
        && str_contains($source, '/static/js/editor/core-api.js')
        && str_contains($source, "filemtime(PUBLIC_PATH . '/static/js/editor/core-api.js')"),
        $label . ' publishes bounded context and cache-busts the public editor API');
    $check(str_contains($source, 'editor_reference_configuration($pdo')
        && str_contains($source, "'surface' => 'content'")
        && str_contains($source, 'window.ADIWIRA_EDITOR_REFERENCES = <?= json_encode($editorReferences')
        && str_contains($source, 'jy-editor-reference-help'),
        $label . ' publishes authorized editor references to CodeMirror');
}

$check(str_contains($api, 'window.JyavaniEditor = {')
    && str_contains($api, 'version: VERSION')
    && str_contains($api, 'ready: ready')
    && str_contains($api, 'current: function ()')
    && str_contains($api, 'registerButton: registerButton')
    && str_contains($api, 'on: on'),
    'Core publishes the versioned JyavaniEditor registry');
$check(str_contains($api, 'getMode: getMode')
    && str_contains($api, 'setMode: setMode')
    && str_contains($api, 'getContent: getContent')
    && str_contains($api, 'setContent: setContent')
    && str_contains($api, 'getSelection: getSelection')
    && str_contains($api, 'setSelection: setSelection')
    && str_contains($api, 'insert: insert')
    && str_contains($api, 'sync: sync')
    && str_contains($api, 'getRevision: function'),
    'editor handles abstract content, mode, selection, synchronization, and revision');
$check(str_contains($api, "error.code = 'EDITOR_REVISION_CONFLICT'")
    && str_contains($api, "error.code = 'EDITOR_LOSSY_MODE_CHANGE'")
    && str_contains($api, "modeError.code = 'EDITOR_SELECTION_MODE_MISMATCH'")
    && str_contains($api, 'options.ifRevision = selection.revision')
    && str_contains($api, 'function announceModeChange()')
    && str_contains($api, 'announcedMode = mode;')
    && str_contains($api, "revision++;\n    emit('modechange'")
    && substr_count($api, "emit('modechange'") === 1,
    'async replacements fail closed on stale revisions, lossy modes, and mismatched selections');
$check(str_contains($mode, 'quillApi.isHtmlComplex')
    && str_contains($quill, 'function isHtmlComplex(html)')
    && str_contains($quill, "'ul', 'ol', 'li', 'a', 'img', 'span', 'table'")
    && str_contains($quill, "quillStyleProperties = new Set(['color', 'background-color'])")
    && str_contains($quill, 'tableCellInlineTags = new Set')
    && str_contains($quill, 'function isTableCellContentSupported(cell)')
    && str_contains($quill, "tag === 'ol' || tag === 'ul'")
    && substr_count($quill, '!isTableCellContentSupported(element)') === 2
    && !str_contains($mode, 'setTimeout(syncQuillToCM')
    && !str_contains($mode, 'setTimeout(syncCMToQuill'),
    'mode changes preserve formatted table cells while rejecting unsupported nested block structures');
$article = content_editor_profile('article', 'add');
$page = content_editor_profile('page', 'edit');
$theme = content_editor_profile('theme', 'edit');
$check(array_keys(content_editor_mode_options($article, [], '')[0]) === ['quill', 'codemirror']
    && content_editor_mode_options($page, [], '', true)[1] === 'codemirror',
    'standard editor modes support a code-first fallback for complex content');
add_filter('editor_mode_options', static fn(array $modes, array $resource): array => $modes + ['custom' => 'Extension']);
$check(str_contains($mode, "initialMode === 'quill' || initialMode === 'codemirror'")
    && content_editor_mode_options($article, [], 'custom')[1] === 'custom'
    && content_editor_mode_options($page, [], 'custom', true)[1] === 'custom'
    && array_keys(content_editor_mode_options($theme, [], 'custom')[0]) === ['codemirror'],
    'extension-owned editor modes survive rejected submissions and stay out of Theme Content');
$bar = content_editor_render_bar('post-edit', ['quill' => 'Quill', 'codemirror' => 'CodeMirror', 'custom' => '<Custom>'], 'custom');
$check(substr_count($bar, 'role="tab"') === 3 && substr_count($bar, 'aria-selected="true"') === 1
    && str_contains($bar, 'aria-controls="custom-area"') && str_contains($bar, '&lt;Custom&gt;')
    && str_contains($bar, 'name="editor_mode" id="editor-custom" value="custom" data-editor-mode="custom" checked'),
    'one selected tab retains extension mode submission and escapes its label');
$check(str_contains($quill, "const destructiveTags = new Set(['script', 'style', 'iframe'")
    && str_contains($quill, 'if (!quillTags.has(tag))')
    && str_contains($quill, 'element.textContent = tableCellPlainText(element)')
    && str_contains($quill, "return isHtmlComplex(stripped) ? escapeXml(template.content.textContent || '') : stripped;")
    && str_contains($quill, 'if (!quill) {')
    && str_contains($mode, 'if (!approved || value !== capture()) return;')
    && str_contains($mode, 'dashboard.quill.stripComplexHtml(value)'),
    'confirmed complex-content conversion uses the Quill allowlist and one mode-transition owner');
$check(str_contains($quill, "const alt = m.alt && String(m.alt).trim() !== '' ? String(m.alt) : String(m.title || '')")
    && str_contains($quill, "'<figure>' + imageHtml + '<figcaption>'")
    && str_contains($quill, 'data-caption'),
    'the shared Quill media handler preserves title fallback and visible captions');
$check(str_contains($quill, 'function isSafeProtectedRoot(element)')
    && str_contains($quill, "ProtectedHtml.blotName = 'protected-html'")
    && str_contains($quill, "instance.clipboard.addMatcher('FIGURE'")
    && str_contains($quill, 'function getHTML(instance)')
    && str_contains($api, 'policy.configureInstance(quill)')
    && substr_count($api, 'policy.getHTML(quill)') >= 1,
    'safe figure galleries use an atomic Quill representation and canonical wrapper-free export');
$check(str_contains($quill, "quill.update('api')")
    && str_contains($quill, "'data-caption', 'data-media-id', 'data-media-usage', 'data-media-slug', 'data-media-removed'")
    && str_contains($quill, 'attrMap.get(src)?.shift()')
    && str_contains($quill, "div.querySelectorAll('img')")
    && !str_contains($quill, "div.querySelectorAll('img[data-caption]')"),
    'Core media mutations advance editor revisions and restore supported image metadata');
$check(str_contains($api, "document.dispatchEvent(new CustomEvent('jyavani:editor:' + name")
    && str_contains($api, "emit('ready'")
    && str_contains($api, "emit('change'")
    && str_contains($api, "emit('modechange'"),
    'the public editor API emits stable lifecycle events');
$check(str_contains($quill, 'if (window.ADIWIRA.quill) return;')
    && str_contains($codemirror, 'if (window.ADIWIRA.codemirror) return;'),
    'editor engine adapters remain stable when plugin dependencies repeat page-owned scripts');
$check(str_contains($codemirror, 'function setReferences(config)')
    && str_contains($codemirror, 'refreshReferences: rebuildReferences')
    && str_contains($codemirror, 'cm.markText(')
    && str_contains($codemirror, 'marker.clear()')
    && str_contains($codemirror, "cm.on('change', onChange)")
    && str_contains($codemirror, "cm.off('change', onChange)")
    && str_contains($codemirror, 'referenceByteLength(key) > maxBytes')
    && str_contains($codemirror, 'function trimReferenceValue(value)')
    && str_contains($codemirror, '\\u0000\\u0009-\\u000B\\u000D\\u0020')
    && substr_count($codemirror, '[\\x09-\\x0D\\x20]') >= 3
    && !str_contains($codemirror, 'widget:([a-z0-9_-]+)\\s*')
    && !str_contains($codemirror, '.trimStart()')
    && !str_contains($codemirror, 'theme_section')
    && !str_contains($codemirror, 'admin/shortcodes/layout'),
    'CodeMirror exposes bounded generic references and invalidates stale decorations immediately');
$check(str_contains($codemirror, "provider.syntax !== 'widget' && provider.syntax !== 'shortcode'")
    && str_contains($codemirror, 'function shortcodeReferenceRanges(value, provider)')
    && str_contains($codemirror, "value[shortcodeMatch.index - 1] === '['")
    && str_contains($codemirror, "value[shortcodePattern.lastIndex] === ']'")
    && str_contains($codemirror, "provider.syntax === 'shortcode'")
    && str_contains($codemirror, 'referenceRanges(value, provider).forEach'),
    'CodeMirror supports bounded single-bracket shortcodes without matching widget syntax');
$check(str_contains($codemirror, "'F12': function(cm)")
    && str_contains($codemirror, 'event.ctrlKey')
    && str_contains($codemirror, 'event.metaKey')
    && str_contains($codemirror, "event.key !== 'Enter'")
    && str_contains($codemirror, "window.open(url, '_blank', 'noopener')")
    && str_contains($codemirror, 'event.preventDefault()'),
    'editor references support intentional mouse and keyboard navigation in a new tab');
$check(str_contains($codemirror, "'aria-label': accessibleDetails")
    && str_contains($codemirror, "'aria-haspopup': 'dialog'")
    && str_contains($codemirror, "'aria-controls': popoverId")
    && str_contains($codemirror, 'referencePopover.id = popoverId'),
    'reference markers expose their complete hover-card context to assistive technology');
$check(str_contains($api, "form.addEventListener('submit', sync, true)")
    && str_contains($save, 'api.current()') && str_contains($save, 'editor.sync()'),
    'native and AJAX saves synchronize through the editor-neutral API');
$check(str_contains($guard, 'function markDirty(form)')
    && str_contains($guard, 'markDirty: markDirty'),
    'the unsaved-change guard provides a public dirty-state bridge');
$check(str_contains($css, '.jy-editor-actions{')
    && str_contains($css, '.jy-editor-action{')
    && str_contains($css, '.jy-editor-code-wrap{'),
    'shared editor actions and CodeMirror shell are dashboard themed');
$check(str_contains($css, '.jy-editor-reference{')
    && str_contains($css, '.jy-editor-reference-popover{')
    && str_contains($css, '.jy-editor-reference-popover a{'),
    'dashboard styles provide visible reference markers and an actionable hover card');
$check(str_contains($css, '--adam-sticky-header-offset: 64px;')
    && str_contains($css, ".adam-quill .ql-toolbar.ql-snow{")
    && str_contains($css, 'top: var(--adam-sticky-header-offset);')
    && str_contains($css, ".adam-quill .ql-snow .ql-tooltip{\n  z-index: 1151;")
    && str_contains($quill, "bounds: '#quill-area'"),
    'Quill link tooltips stay within the editor and stack above its sticky toolbar');
$check(str_contains($readme, '### Content Editor API')
    && str_contains($readme, 'window.JyavaniEditor'),
    'the public plugin contract is documented');

if ($failures !== []) {
    fwrite(STDERR, count($failures) . " content editor extension contract check(s) failed.\n");
    exit(1);
}

echo "Content editor extension contract passed ({$checks} checks).\n";

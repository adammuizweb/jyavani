<?php
declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/cfg/helpers/editor_helpers.php';
require_once $root . '/cfg/helpers/time_helpers.php';
function __(string $text): string { return $text; }
function svg_ico(string $name): string { return '<svg></svg>'; }
$failures = [];
$checks = 0;
$check = static function (bool $condition, string $message) use (&$failures, &$checks): void {
    $checks++;
    echo ($condition ? 'PASS' : 'FAIL') . ' ' . $message . PHP_EOL;
    if (!$condition) $failures[] = $message;
};

$forms = [
    'dashboard/admin/posts/add.php' => 'post-add',
    'dashboard/admin/posts/edit.php' => 'post-edit',
    'dashboard/admin/pages/add.php' => 'page-add',
    'dashboard/admin/pages/edit.php' => 'page-edit',
    'dashboard/admin/themes/add.php' => 'theme-add',
    'dashboard/admin/themes/edit.php' => 'theme-edit',
];

foreach ($forms as $path => $prefix) {
    $source = (string)file_get_contents($root . '/' . $path);
    [$type, $operation] = explode('-', $prefix);
    if ($type === 'post') $type = 'article';
    $profile = content_editor_profile($type, $operation);
    $settings = content_editor_render_settings($profile, ['title' => 'Example "title"', 'slug' => 'a<b'], static function () {
        echo '<input name="extra">';
    });
    $check(str_contains($source, "content_editor_profile('$type', '$operation')")
        && str_contains($source, 'content_editor_render_settings(')
        && str_contains($settings, 'value="Example &quot;title&quot;"')
        && str_contains($settings, 'value="a&lt;b"')
        && str_contains($settings, 'name="extra"'), $prefix . ' uses escaped settings and preserves resource fields');
    $check(str_contains($settings, 'name="title"')
        && str_contains($settings, 'field-required')
        && str_contains($settings, '(Required)')
        && str_contains($settings, ' required aria-required="true"'),
        $prefix . ' marks Title as visually and semantically required');

    $check(str_contains($source, 'data-required-editor-label')
        && str_contains($source, "_e('Content")
        && str_contains($source, "_e('Required')"),
        $prefix . ' marks Content as required');

    $tooltipId = $prefix . '-slug-help';
    $slugId = $prefix . '-slug';
    $tooltipText = str_starts_with($prefix, 'theme-')
        ? 'An internal slug is a stable identifier for this theme partial. The public path below controls its web address.'
        : 'A slug is the URL-friendly part of the web address. Leave it empty to generate one automatically from the title.';
    $check(str_contains($settings, '<label for="' . $slugId . '">')
        && str_contains($settings, 'id="' . $slugId . '"')
        && str_contains($settings, 'name="slug"')
        && str_contains($settings, 'class="field-help__trigger"')
        && str_contains($settings, 'aria-describedby="' . $tooltipId . '"')
        && str_contains($settings, 'aria-controls="' . $tooltipId . '"')
        && str_contains($settings, 'aria-expanded="false"')
        && str_contains($settings, 'id="' . $tooltipId . '"')
        && str_contains($settings, 'role="tooltip"')
        && str_contains($settings, 'aria-label="What is a slug?"')
        && str_contains($settings, $tooltipText),
        $prefix . ' provides accessible novice-friendly slug help');

    $contentLabelId = $prefix . '-content-label';
    $labelClass = $type === 'theme' ? 'field-label' : 'sr-only';
    $check(str_contains($source, 'id="' . $contentLabelId . '" class="' . $labelClass . '" data-required-editor-label'),
        $prefix . ' identifies the required Content label for the active editor');
    $check(str_contains($source, 'if ($canChangeDates) echo content_editor_render_dates('),
        $prefix . ' keeps editable date fields limited to authorized users');
}

$dates = content_editor_render_dates(content_editor_profile('article', 'edit'), [
    'created_at' => '2040-02-01 09:30:15', 'updated_at' => '2040-02-02 10:00:00',
], ['updated_at' => '']);
$check(str_contains($dates, 'name="created_at" value="2040-02-01T09:30"')
    && str_contains($dates, 'name="updated_at" value=""')
    && content_editor_parse_date('2040-02-01T09:30') === '2040-02-01 09:30:00'
    && content_editor_parse_date('2040-02-30T09:30') === null,
    'date controls round-trip local time, preserve cleared fields and reject invalid dates');
$stored = ['created_at' => '2001-02-03 11:12:37', 'updated_at' => '2001-02-03 11:13:45'];
$auto = content_editor_resolve_dates(content_editor_date_overrides([]), $stored);
$manual = content_editor_resolve_dates(content_editor_date_overrides(['updated_at' => '2040-01-01T14:22']), $stored);
$check($auto['created_at'] === $stored['created_at'] && $auto['updated_at'] !== $stored['updated_at']
    && $manual['created_at'] === $stored['created_at'] && $manual['updated_at'] === '2040-01-01 14:22:00',
    'automatic saves preserve creation seconds and advance modification unless overridden');
foreach (['2040-02-30T09:30', '0000-01-01T10:00', ['invalid']] as $invalid) {
    try {
        content_editor_date_overrides(['created_at' => $invalid]);
        $check(false, 'invalid date accepted');
    } catch (InvalidArgumentException) {
        $check(true, 'malformed date overrides rejected');
    }
}

$usesSharedInput = static function (string $source, string $name): bool {
    $position = strpos($source, 'name="' . $name . '"');
    if ($position === false) return false;
    return preg_match('/class="[^"]*\binp\b[^"]*"/', substr($source, max(0, $position - 120), 700)) === 1;
};

foreach ([
    'post-edit' => 'dashboard/admin/posts/edit.php',
    'page-edit' => 'dashboard/admin/pages/edit.php',
] as $label => $path) {
    $source = (string)file_get_contents($root . '/' . $path);
    $check($usesSharedInput($source, 'created_by')
        && $usesSharedInput($dates, 'created_at')
        && $usesSharedInput($dates, 'updated_at')
        && substr_count($dates, 'class="field-note"') === 2
        && str_contains($source, 'class="field-note"'),
        $label . ' metadata controls and guidance use shared theme classes');
}

$pageAdd = (string)file_get_contents($root . '/dashboard/admin/pages/add.php');
$newDates = content_editor_render_dates(content_editor_profile('page', 'add'), []);
$check($usesSharedInput($newDates, 'created_at')
    && $usesSharedInput($newDates, 'updated_at') && substr_count($newDates, 'value=""') === 2,
    'page-add date metadata controls use the shared theme class');

foreach (['article', 'page', 'theme'] as $type) {
    $profile = content_editor_profile($type, 'edit');
    $markup = content_editor_render_meta($profile, '</textarea><b>Test</b>');
    $check($usesSharedInput($markup, 'meta_description') && str_contains($markup, 'maxlength="320"')
        && str_contains($markup, '&lt;/textarea&gt;') && !str_contains($markup, '<b>')
        && str_contains($markup, 'class="field-note"') === ($type !== 'theme'),
        "$type uses a bounded, escaped metadata control with profile-specific guidance");
}

$css = (string)file_get_contents($root . '/public/static/dashboard/css/style.css');
$check(str_contains($css, '.field-required{')
    && str_contains($css, '.field-help__trigger:focus-visible{')
    && str_contains($css, '.field-help[data-open="true"] .field-help__tooltip{')
    && str_contains($css, '.field-help__tooltip.field-help__tooltip--portal{')
    && str_contains($css, 'z-index:2147483647;'),
    'required indicators and slug help support dashboard theming, hover, and keyboard focus');

$guidance = (string)file_get_contents($root . '/public/static/dashboard/js/field-guidance.js');
$check(str_contains($guidance, "event.key !== 'Escape'")
    && str_contains($guidance, "document.addEventListener('mouseover'")
    && str_contains($guidance, "document.addEventListener('mouseout'")
    && str_contains($guidance, "editor.setAttribute('aria-labelledby', label.id)")
    && str_contains($guidance, "editor.setAttribute('aria-required', 'true')")
    && str_contains($guidance, 'document.body.appendChild(tooltip)')
    && str_contains($guidance, 'tooltip.__fieldHelpOwner = help')
    && str_contains($guidance, 'scheduleHelpClose(portal.__fieldHelpOwner)')
    && str_contains($guidance, 'const tooltipWidth = tooltip.offsetWidth;')
    && str_contains($guidance, 'window.innerWidth - tooltipWidth - edge')
    && str_contains($guidance, 'new MutationObserver(labelRequiredEditors)'),
    'field guidance supports Escape, interactive portaled tooltips, and asynchronously initialized editors');

$translations = (string)file_get_contents($root . '/schema/translations.sql');
foreach ([
    "('default', 'Required', 'Wajib', 'id')",
    "('default', 'Required', 'Erforderlich', 'de')",
    "('default', 'What is a slug?', 'Apa itu slug?', 'id')",
    "('default', 'What is a slug?', 'Was ist ein Slug?', 'de')",
    "('default', 'A slug is the URL-friendly part of the web address. Leave it empty to generate one automatically from the title.', 'Slug adalah bagian alamat web yang ramah URL. Biarkan kosong untuk membuatnya otomatis dari judul.', 'id')",
    "('default', 'A slug is the URL-friendly part of the web address. Leave it empty to generate one automatically from the title.', 'Ein Slug ist der URL-freundliche Teil der Webadresse. Lassen Sie das Feld leer, um ihn automatisch aus dem Titel zu erstellen.', 'de')",
    "('default', 'An internal slug is a stable identifier for this theme partial. The public path below controls its web address.', 'Slug internal adalah pengenal tetap untuk partial tema ini. Jalur publik di bawah mengatur alamat webnya.', 'id')",
    "('default', 'An internal slug is a stable identifier for this theme partial. The public path below controls its web address.', 'Ein interner Slug ist eine stabile Kennung für dieses Theme-Partial. Der öffentliche Pfad darunter bestimmt seine Webadresse.', 'de')",
] as $row) {
    $check(substr_count($translations, $row) === 1, 'translation seed exists exactly once: ' . $row);
}

if ($failures !== []) {
    fwrite(STDERR, count($failures) . " content editor guidance contract check(s) failed.\n");
    exit(1);
}

echo "Content editor guidance contract passed ({$checks} checks).\n";

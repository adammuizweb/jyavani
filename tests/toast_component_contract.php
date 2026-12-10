<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$script = (string)file_get_contents($root . '/public/static/components/toast/toast.js');
$style = (string)file_get_contents($root . '/public/static/components/toast/toast.css');
$layout = (string)file_get_contents($root . '/dashboard/theme/adiwira/layout.php');
$failures = [];
$checks = 0;
$check = static function (bool $condition, string $message) use (&$failures, &$checks): void {
    $checks++;
    echo ($condition ? 'PASS' : 'FAIL') . ' ' . $message . PHP_EOL;
    if (!$condition) $failures[] = $message;
};

$check(str_contains($script, "typeof rawAction.onClick === 'function'")
    && str_contains($script, "request ? function(){ return runRequestAction(request); }")
    && str_contains($script, "label: String(rawAction.label).trim()"), 'toast actions require a label and a callback or request');
$check(str_contains($script, "credentials: 'same-origin'")
    && str_contains($script, "'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8'")
    && str_contains($script, 'data.ok !== true'), 'declarative actions POST same-origin form data and require an explicit success response');
$check(str_contains($script, 'error.terminal = response.status === 409')
    && str_contains($script, 'if (terminal)')
    && str_contains($script, 'removeToast(toast);'), 'expired or conflicting Undo actions close instead of remaining retryable');
$check(str_contains($script, "const labels = window.newNotifToastI18n || {};")
    && substr_count($script, "const labels = window.newNotifToastI18n || {};") === 2
    && str_contains($script, "success: { title: labels.success || 'Success', duration: 4000 }")
    && str_contains($script, "warning: { title: labels.warning || 'Warning', duration: 6000 }")
    && str_contains($script, "info:    { title: labels.info || 'Information', duration: 4000 }")
    && str_contains($script, "error:   { title: labels.error || 'Error', duration: 0 }")
    && str_contains($script, "function show(input, type, duration){\n    ensureRoot();\n\n    const opts = normalize(input, type, duration);\n    const labels = window.newNotifToastI18n || {};")
    && str_contains($script, "escapeHtml(labels.close || 'Close notification')")
    && str_contains($layout, 'window.newNotifToastI18n')
    && str_contains($layout, "'success' => __('Success')")
    && str_contains($layout, "'warning' => __('Warning')")
    && str_contains($layout, "'info' => __('Information')")
    && str_contains($layout, "'error' => __('Error')")
    && str_contains($layout, "'close' => __('Close notification')")
    && str_contains($layout, '/static/components/toast/toast.js?v=')
    && str_contains($script, 'let finalDuration = action ? 8000')
    && str_contains($script, 'Number(rawDuration) >= 0'), 'toast types and Undo actions use the agreed dismissal policy');
$check(str_contains($script, 'lucide-undo-2')
    && str_contains($script, 'newnotif-toast__action')
    && strpos($script, "'  ' + action") < strpos($script, 'newnotif-toast__icon')
    && strpos($script, 'newnotif-toast__icon') < strpos($script, 'newnotif-toast__content'), 'total Undo renders before the status icon and notification text');
foreach (['lucide-circle-check', 'lucide-alert-triangle', 'lucide-info', 'lucide-circle-x'] as $icon) {
    $check(str_contains($script, $icon), $icon . ' is available as a Lucide status icon');
}
$check(str_contains($script, "toast.addEventListener('mouseenter'")
    && str_contains($script, "toast.addEventListener('focusin'")
    && str_contains($style, '.newnotif-toast.is-paused'), 'hover and keyboard focus pause dismissal and progress');
$check(str_contains($script, "document.addEventListener('visibilitychange', handleVisibilityChange)")
    && str_contains($script, "document.removeEventListener('visibilitychange', handleVisibilityChange)")
    && str_contains($script, "document.visibilityState === 'hidden'"), 'background tabs pause dismissal without leaking document listeners');
$check(str_contains($script, "actionBtn.setAttribute('aria-busy', 'true')")
    && str_contains($script, "Promise.resolve(result).then"), 'asynchronous actions expose and guard their pending state');
$check(str_contains($style, '@media (prefers-reduced-motion: reduce)')
    && str_contains($style, '.newnotif-toast__action:focus-visible'), 'action styling supports keyboard focus and reduced motion');
$check(str_contains($style, '.newnotif-toast.has-action .newnotif-toast__inner')
    && str_contains($style, 'grid-template-columns:auto auto minmax(0, 1fr) auto')
    && str_contains($style, 'border-radius:999px')
    && str_contains($style, 'flex-direction:column')
    && str_contains($script, 'aria-label="'), 'action Toast renders circular icon-and-label Undo separately from status and text');
$check(str_contains($style, '--newnotif-action: #2563eb')
    && str_contains($style, 'width:46px')
    && str_contains($style, 'background:color-mix(in srgb, var(--newnotif-action) 10%, var(--adam-card))')
    && str_contains($style, '.newnotif-toast__action-track')
    && str_contains($style, '.newnotif-toast__action-value')
    && str_contains($style, 'animation:newnotif-toast-action-progress linear forwards')
    && str_contains($style, '.newnotif-toast__progress > span'), 'Undo uses a countdown outline independent from the Toast progress bar and status');
$check(str_contains($style, 'html.theme-dark .newnotif-toast')
    && str_contains($style, '--newnotif-action: #22d3ee')
    && str_contains($style, '--newnotif-action-hover: #06b6d4')
    && str_contains($style, 'html:not(.theme-light):not(.theme-dark) .newnotif-toast'), 'Undo switches from blue to aqua for explicit and automatic dark themes');

if ($failures !== []) {
    fwrite(STDERR, count($failures) . " toast component contract check(s) failed.\n");
    exit(1);
}
echo "Toast component contract passed ({$checks} checks).\n";

<?php
declare(strict_types=1);

require_once __DIR__ . '/../_deny.php';
if (!defined('DASHBOARD_CONTEXT') && !defined('ADAM_THEME')) adiwira_admin_404();
require_once __DIR__ . '/../_guard.php';

[$uid] = adiwira_require_permission($pdo, 'core.settings.manage', false);
adiwira_require_site_owner($pdo, false);

$metadata = null;
$metadataError = false;
try {
    $metadata = jyavani_installed_product_metadata();
} catch (Throwable $error) {
    $metadataError = true;
    error_log('[system-information] Jyavani product metadata is invalid.');
}

$safeFact = static function (mixed $value, int $max = 200): string {
    if (!is_string($value)) return __('Unavailable');
    $value = trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value) ?? '');
    return $value !== '' ? substr($value, 0, $max) : __('Unavailable');
};
$databaseDriver = __('Unavailable');
$databaseVersion = __('Unavailable');
try {
    $databaseDriver = $safeFact($pdo->getAttribute(PDO::ATTR_DRIVER_NAME), 40);
    $databaseVersion = $safeFact($pdo->getAttribute(PDO::ATTR_SERVER_VERSION), 120);
} catch (Throwable $error) {
}
$serverSoftware = $safeFact($_SERVER['SERVER_SOFTWARE'] ?? null);
$distribution = is_array($metadata['distribution'] ?? null) ? $metadata['distribution'] : [];
$runtime = is_array($distribution['runtime'] ?? null) ? $distribution['runtime'] : [];
$extensionSystem = is_array($distribution['extension_system'] ?? null) ? $distribution['extension_system'] : [];
$themeSystem = is_array($distribution['theme_system'] ?? null) ? $distribution['theme_system'] : [];
$safeList = static function (mixed $value) use ($safeFact): string {
    if (!is_array($value)) return __('Unavailable');
    $items = [];
    foreach (array_slice($value, 0, 20) as $item) {
        $item = $safeFact($item, 80);
        if ($item !== __('Unavailable')) $items[] = $item;
    }
    return $items !== [] ? implode(', ', $items) : __('Unavailable');
};
$productName = $safeFact($metadata['product']['name'] ?? 'Jyavani');
$version = $safeFact($metadata['version'] ?? null, 80);
$platformContract = $safeFact($distribution['platform_contract'] ?? null, 80);
$databaseSummary = trim($databaseDriver . ' ' . $databaseVersion);
$productFacts = [
    [__('Product'), $productName, false],
    [__('Product ID'), $safeFact($metadata['product']['id'] ?? null), true],
    [__('Distribution'), $safeFact($distribution['name'] ?? null), false],
    [__('Distribution ID'), $safeFact($distribution['distribution_id'] ?? null), true],
    [__('Implementation ID'), $safeFact($distribution['implementation_id'] ?? null), true],
    [__('Version'), $version, false],
    [__('Edition'), $safeFact($metadata['edition'] ?? null), false],
    [__('Build'), $safeFact($metadata['build'] ?? null), false],
    [__('Platform contract'), $platformContract, true],
];
$contractFacts = [
    [__('Runtime'), $safeFact($runtime['runtime'] ?? null), false],
    [__('Data stores'), $safeList($runtime['data_stores'] ?? null), false],
    [__('Extension implementation'), $safeFact($extensionSystem['implementation_id'] ?? null), true],
    [__('Extension API'), $safeList($extensionSystem['api_versions'] ?? null), false],
    [__('Theme implementation'), $safeFact($themeSystem['implementation_id'] ?? null), true],
    [__('Theme API'), $safeList($themeSystem['api_versions'] ?? null), false],
    [__('Portable Archive'), $safeFact($metadata['contracts']['portable_archive'] ?? null), false],
];
$runtimeFacts = [
    [__('Server'), $serverSoftware, false],
    [__('PHP Version'), PHP_VERSION, false],
    [__('Server API'), PHP_SAPI, true],
    [__('Operating system'), PHP_OS_FAMILY, false],
    [__('Database driver'), $databaseDriver, true],
    [__('Database server'), $databaseVersion, false],
    [__('Admin Path'), ADMIN_BASE_PATH, true],
];
$capabilities = array_values(array_filter(
    array_slice(is_array($distribution['capabilities'] ?? null) ? $distribution['capabilities'] : [], 0, 50),
    'is_array'
));
$capabilityIcons = [
    'native' => 'circle-check',
    'adapted' => 'refresh-cw',
    'partial' => 'alert-triangle',
    'unsupported' => 'circle-x',
];
$base = ADMIN_BASE_PATH;
?>
<style>
.system-info{max-width:1120px;margin:18px auto;color:var(--adam-text,#0f172a)}
.system-info__topline{display:flex;align-items:center;margin-bottom:10px}.system-info__back{display:inline-flex;align-items:center;gap:6px;color:var(--adam-muted,#64748b);font-size:.83rem;font-weight:750;text-decoration:none}.system-info__back:hover{color:var(--adam-primary,#ef3f28)}.system-info__back svg{width:15px;height:15px}
.system-info__hero{position:relative;overflow:hidden;padding:28px;border:1px solid color-mix(in srgb,var(--adam-primary,#ef3f28) 18%,var(--adam-border,#e2e8f0));border-radius:22px;background:radial-gradient(circle at 88% 0,color-mix(in srgb,var(--adam-primary,#ef3f28) 14%,transparent),transparent 32%),linear-gradient(135deg,var(--adam-card,#fff) 18%,var(--adam-surface-3,#f8fafc));box-shadow:0 20px 55px rgba(15,23,42,.08)}
.system-info__hero:before{content:"";position:absolute;inset:0;background-image:linear-gradient(color-mix(in srgb,var(--adam-border,#e2e8f0) 32%,transparent) 1px,transparent 1px),linear-gradient(90deg,color-mix(in srgb,var(--adam-border,#e2e8f0) 32%,transparent) 1px,transparent 1px);background-size:28px 28px;mask-image:linear-gradient(90deg,transparent 20%,#000);opacity:.5;pointer-events:none}.system-info__hero:after{content:"";position:absolute;right:-74px;top:-105px;width:250px;height:250px;border:1px solid color-mix(in srgb,var(--adam-primary,#ef3f28) 18%,transparent);border-radius:50%;pointer-events:none}
.system-info__hero-main{position:relative;z-index:1;display:flex;align-items:flex-start;justify-content:space-between;gap:24px}.system-info__identity{display:flex;align-items:flex-start;gap:15px}.system-info__hero-icon{display:grid;place-items:center;width:54px;height:54px;flex:0 0 54px;border:1px solid color-mix(in srgb,var(--adam-primary,#ef3f28) 18%,transparent);border-radius:17px;background:var(--adam-primary-soft,#fff1ed);color:var(--adam-primary,#ef3f28);box-shadow:inset 0 1px 0 rgba(255,255,255,.45)}.system-info__hero-icon svg{width:27px;height:27px}.system-info__eyebrow{display:block;margin-bottom:4px;color:var(--adam-primary,#ef3f28);font-size:.68rem;font-weight:850;letter-spacing:.11em;text-transform:uppercase}.system-info h1{margin:0;font-size:1.75rem;letter-spacing:-.03em}.system-info__lead{max-width:650px;margin:.45rem 0 0;color:var(--adam-muted,#64748b);line-height:1.6}
.system-info__hero-side{display:grid;justify-items:end;gap:12px}.system-info__badges,.system-info__actions{display:flex;justify-content:flex-end;gap:8px;flex-wrap:wrap}.system-info__badge{display:inline-flex;align-items:center;gap:6px;padding:6px 10px;border:1px solid var(--adam-border,#e2e8f0);border-radius:999px;background:color-mix(in srgb,var(--adam-card,#fff) 82%,transparent);color:var(--adam-text-3,#334155);font-size:.72rem;font-weight:800}.system-info__badge--version{border-color:color-mix(in srgb,var(--adam-primary,#ef3f28) 30%,var(--adam-border,#e2e8f0));color:var(--adam-primary,#ef3f28)}.system-info__action{display:inline-flex;align-items:center;gap:7px;min-height:39px;padding:7px 12px;border:1px solid var(--adam-border,#e2e8f0);border-radius:11px;background:var(--adam-card,#fff);color:var(--adam-text,#0f172a);font-size:.8rem;font-weight:750;text-decoration:none;box-shadow:0 5px 14px rgba(15,23,42,.05);transition:transform .18s ease,border-color .18s ease,color .18s ease}.system-info__action svg{width:16px;height:16px}.system-info__action:hover{transform:translateY(-1px);border-color:var(--adam-primary,#ef3f28);color:var(--adam-primary,#ef3f28)}.system-info__action:focus-visible{outline:3px solid color-mix(in srgb,var(--adam-primary,#ef3f28) 28%,transparent);outline-offset:2px}
.system-info__snapshot{position:relative;z-index:1;display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:9px;margin-top:23px}.system-info__snapshot-item{min-width:0;padding:12px 13px;border:1px solid color-mix(in srgb,var(--adam-border,#e2e8f0) 85%,transparent);border-radius:13px;background:color-mix(in srgb,var(--adam-card,#fff) 84%,transparent);backdrop-filter:blur(7px)}.system-info__snapshot-item small,.system-info__snapshot-item strong{display:block}.system-info__snapshot-item small{color:var(--adam-muted,#64748b);font-size:.67rem;font-weight:700}.system-info__snapshot-item strong{overflow:hidden;margin-top:4px;font-size:.84rem;text-overflow:ellipsis;white-space:nowrap}.system-info__snapshot-item code{font-size:.78rem}
.system-info__warning{display:flex;align-items:center;gap:9px;margin-top:14px;padding:12px 14px;border:1px solid var(--adam-danger-light,#fecaca);border-radius:12px;color:var(--adam-danger,#b91c1c);background:var(--adam-danger-soft,#fef2f2)}.system-info__warning svg{width:18px;height:18px;flex:0 0 18px}
.system-info__grid{display:grid;grid-template-columns:repeat(12,minmax(0,1fr));align-items:start;gap:16px;margin-top:16px}.system-info__card{position:relative;overflow:hidden;padding:20px;border:1px solid var(--adam-border,#e2e8f0);border-radius:17px;background:var(--adam-card,#fff);box-shadow:0 9px 26px rgba(15,23,42,.05)}.system-info__card--product,.system-info__card--contracts{grid-column:span 7}.system-info__card--runtime,.system-info__card--capabilities{grid-column:span 5}.system-info__card:before{content:"";position:absolute;inset:0 auto 0 0;width:3px;background:var(--system-accent,#64748b)}.system-info__card--product{--system-accent:#7c3aed}.system-info__card--runtime{--system-accent:#0f766e}.system-info__card--contracts{--system-accent:#2563eb}.system-info__card--capabilities{--system-accent:#d97706}
.system-info__card-head{display:flex;align-items:flex-start;gap:11px;margin-bottom:15px}.system-info__card-icon{display:grid;place-items:center;width:36px;height:36px;flex:0 0 36px;border-radius:11px;background:color-mix(in srgb,var(--system-accent) 11%,transparent);color:var(--system-accent)}.system-info__card-icon svg{width:18px;height:18px}.system-info__card h2{margin:0;font-size:1.03rem;letter-spacing:-.01em}.system-info__card-copy{margin:4px 0 0;color:var(--adam-muted,#64748b);font-size:.77rem;line-height:1.45}
.system-info__facts{margin:0;display:grid}.system-info__fact{display:grid;grid-template-columns:minmax(125px,.72fr) minmax(0,1.28fr);gap:14px;padding:10px 0;border-top:1px solid var(--adam-border,#e2e8f0)}.system-info__fact:first-child{padding-top:0;border-top:0}.system-info__fact:last-child{padding-bottom:0}.system-info__fact dt{color:var(--adam-muted,#64748b);font-size:.78rem}.system-info__fact dd{min-width:0;margin:0;color:var(--adam-text-3,#334155);font-size:.83rem;font-weight:650;overflow-wrap:anywhere}.system-info__fact code{font-size:.77rem;font-weight:600}
.system-info__capabilities{display:grid;gap:8px}.system-info__capability{--capability-color:#64748b;display:grid;grid-template-columns:34px minmax(0,1fr) auto;align-items:center;gap:10px;padding:10px 11px;border:1px solid color-mix(in srgb,var(--capability-color) 20%,var(--adam-border,#e2e8f0));border-radius:11px;background:color-mix(in srgb,var(--capability-color) 5%,var(--adam-card,#fff))}.system-info__capability--native{--capability-color:#15803d}.system-info__capability--adapted{--capability-color:#2563eb}.system-info__capability--partial{--capability-color:#d97706}.system-info__capability--unsupported{--capability-color:#b91c1c}.system-info__capability-icon{display:grid;place-items:center;width:32px;height:32px;border-radius:9px;background:color-mix(in srgb,var(--capability-color) 12%,transparent);color:var(--capability-color)}.system-info__capability-icon svg{width:16px;height:16px}.system-info__capability code{min-width:0;font-size:.75rem;overflow-wrap:anywhere}.system-info__status{padding:5px 8px;border-radius:999px;background:color-mix(in srgb,var(--capability-color) 12%,transparent);color:var(--capability-color);font-size:.66rem;font-weight:850;letter-spacing:.035em;text-transform:uppercase;white-space:nowrap}.system-info__empty{padding:22px 14px;border:1px dashed var(--adam-border,#e2e8f0);border-radius:11px;color:var(--adam-muted,#64748b);font-size:.82rem;text-align:center}
html.theme-dark .system-info__hero,html.theme-dark .system-info__card{box-shadow:0 14px 34px rgba(0,0,0,.18)}
@media(max-width:900px){.system-info__hero-main{flex-direction:column}.system-info__hero-side{width:100%;justify-items:start}.system-info__badges,.system-info__actions{justify-content:flex-start}.system-info__snapshot{grid-template-columns:repeat(2,minmax(0,1fr))}.system-info__card--product,.system-info__card--runtime,.system-info__card--contracts,.system-info__card--capabilities{grid-column:span 12}}
@media(max-width:560px){.system-info__hero{padding:21px}.system-info__identity{gap:11px}.system-info__hero-icon{width:46px;height:46px;flex-basis:46px;border-radius:14px}.system-info h1{font-size:1.46rem}.system-info__actions{display:grid;width:100%;grid-template-columns:1fr}.system-info__action{justify-content:center}.system-info__snapshot{grid-template-columns:1fr 1fr}.system-info__card{padding:17px}.system-info__fact{grid-template-columns:1fr;gap:4px}.system-info__capability{grid-template-columns:32px minmax(0,1fr)}.system-info__status{grid-column:2;justify-self:start}}
@media(max-width:390px){.system-info__snapshot{grid-template-columns:1fr}}
@media(prefers-reduced-motion:reduce){.system-info__action{transition:none}.system-info__action:hover{transform:none}}
</style>
<section class="system-info">
  <div class="system-info__topline"><a class="system-info__back" href="<?=h($base)?>/?page=admin/settings/index"><?=svg_ico('arrow-left')?> <?=_e('Settings')?></a></div>
  <header class="system-info__hero">
    <div class="system-info__hero-main">
      <div class="system-info__identity">
        <span class="system-info__hero-icon" aria-hidden="true"><?=svg_ico('monitor')?></span>
        <div><span class="system-info__eyebrow"><?=_e('Platform overview')?></span><h1><?=_e('System Information')?></h1><p class="system-info__lead"><?=_e('Review this Jyavani distribution, its implementation contracts, and the observed server runtime.')?></p></div>
      </div>
      <div class="system-info__hero-side">
        <div class="system-info__badges"><span class="system-info__badge"><?=svg_ico('shield-check')?> <?=_e('Site Owner')?></span><span class="system-info__badge system-info__badge--version"><?=h($version)?></span></div>
        <div class="system-info__actions">
          <a class="system-info__action" href="<?=h($base . '/?page=admin/settings/health')?>"><?=svg_ico('shield-check')?> <?=h(__('Site Health'))?></a>
          <?php if (current_user_can($pdo, 'core.updates.manage')): ?><a class="system-info__action" href="<?=h($base . '/?page=admin/update/index')?>"><?=svg_ico('refresh-cw')?> <?=h(__('Update Manager'))?></a><?php endif; ?>
        </div>
      </div>
    </div>
    <div class="system-info__snapshot" aria-label="<?=h(__('Observed runtime'))?>">
      <div class="system-info__snapshot-item"><small><?=_e('Version')?></small><strong><?=h($version)?></strong></div>
      <div class="system-info__snapshot-item"><small><?=_e('PHP Version')?></small><strong><?=h(PHP_VERSION)?></strong></div>
      <div class="system-info__snapshot-item"><small><?=_e('Database server')?></small><strong title="<?=h($databaseSummary)?>"><?=h($databaseSummary)?></strong></div>
      <div class="system-info__snapshot-item"><small><?=_e('Platform contract')?></small><strong><code><?=h($platformContract)?></code></strong></div>
    </div>
  </header>

  <?php if ($metadataError): ?><div class="system-info__warning" role="alert"><?=svg_ico('alert-triangle')?> <?=h(__('Jyavani release metadata is unavailable or invalid.'))?></div><?php endif; ?>

  <div class="system-info__grid">
    <article class="system-info__card system-info__card--product">
      <div class="system-info__card-head"><span class="system-info__card-icon" aria-hidden="true"><?=svg_ico('box')?></span><div><h2><?=h(__('Product and distribution'))?></h2><p class="system-info__card-copy"><?=_e('Release identity and distribution metadata for this installation.')?></p></div></div>
      <dl class="system-info__facts">
        <?php foreach ($productFacts as [$label, $value, $code]): ?><div class="system-info__fact"><dt><?=h($label)?></dt><dd><?php if ($code): ?><code><?=h($value)?></code><?php else: ?><?=h($value)?><?php endif; ?></dd></div><?php endforeach; ?>
      </dl>
    </article>

    <article class="system-info__card system-info__card--runtime">
      <div class="system-info__card-head"><span class="system-info__card-icon" aria-hidden="true"><?=svg_ico('server')?></span><div><h2><?=h(__('Observed runtime'))?></h2><p class="system-info__card-copy"><?=_e('Values observed from the current web request and database connection.')?></p></div></div>
      <dl class="system-info__facts">
        <?php foreach ($runtimeFacts as [$label, $value, $code]): ?><div class="system-info__fact"><dt><?=h($label)?></dt><dd><?php if ($code): ?><code><?=h($value)?></code><?php else: ?><?=h($value)?><?php endif; ?></dd></div><?php endforeach; ?>
      </dl>
    </article>

    <article class="system-info__card system-info__card--contracts">
      <div class="system-info__card-head"><span class="system-info__card-icon" aria-hidden="true"><?=svg_ico('code')?></span><div><h2><?=h(__('Implementation contracts'))?></h2><p class="system-info__card-copy"><?=_e('Runtime and API compatibility declared by this distribution.')?></p></div></div>
      <dl class="system-info__facts">
        <?php foreach ($contractFacts as [$label, $value, $code]): ?><div class="system-info__fact"><dt><?=h($label)?></dt><dd><?php if ($code): ?><code><?=h($value)?></code><?php else: ?><?=h($value)?><?php endif; ?></dd></div><?php endforeach; ?>
      </dl>
    </article>

    <article class="system-info__card system-info__card--capabilities">
      <div class="system-info__card-head"><span class="system-info__card-icon" aria-hidden="true"><?=svg_ico('puzzle')?></span><div><h2><?=h(__('Distribution capabilities'))?></h2><p class="system-info__card-copy"><?=_e('Feature support advertised by this distribution.')?></p></div></div>
      <?php if ($capabilities !== []): ?><div class="system-info__capabilities">
        <?php foreach ($capabilities as $capability): $status = (string)($capability['status'] ?? 'unsupported'); if (!isset($capabilityIcons[$status])) $status = 'unsupported'; ?>
          <div class="system-info__capability system-info__capability--<?=h($status)?>"><span class="system-info__capability-icon" aria-hidden="true"><?=svg_ico($capabilityIcons[$status])?></span><code><?=h($safeFact($capability['id'] ?? null))?></code><span class="system-info__status"><?=h(__($status))?></span></div>
        <?php endforeach; ?>
      </div><?php else: ?><div class="system-info__empty"><?=_e('No distribution capabilities were declared.')?></div><?php endif; ?>
    </article>
  </div>
</section>

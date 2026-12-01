<?php
declare(strict_types=1);

require_once __DIR__ . '/../_deny.php';

if (!defined('DASHBOARD_CONTEXT') && !defined('ADAM_THEME')) {
    adiwira_admin_404();
}

require_once __DIR__ . '/../_guard.php';
require_once __DIR__ . '/../_notify.php';
require_once __DIR__ . '/_layout_manager.php';

[$uid, $role] = adiwira_require_site_owner($pdo, false);

$base = ADMIN_BASE_PATH;
$layoutScope = is_string($_REQUEST['scope'] ?? null) ? $_REQUEST['scope'] : 'collection';
if (!in_array($layoutScope, ['collection', 'section'], true)) $layoutScope = 'collection';
$isSectionScope = $layoutScope === 'section';
$layoutSource = !$isSectionScope && is_string($_REQUEST['source'] ?? null) ? $_REQUEST['source'] : 'global';
if (!in_array($layoutSource, ['global', 'theme'], true)) $layoutSource = 'global';
$layoutThemeFolder = !$isSectionScope && is_string($_REQUEST['theme_folder'] ?? null)
    ? trim($_REQUEST['theme_folder'])
    : '';
$layoutsReturn = $base . '/?' . http_build_query([
    'page' => 'admin/shortcodes/index',
    'tab' => 'layouts',
    'scope' => $layoutScope,
]);
$return_to = function_exists('adiwira_safe_return_to')
    ? adiwira_safe_return_to($_REQUEST['return_to'] ?? null, $layoutsReturn)
    : $layoutsReturn;

$layoutDir = $isSectionScope
    ? (function_exists('theme_section_theme_directory') ? theme_section_theme_directory($pdo, true) : null)
    : shortcode_layout_directory($pdo, 'collection', $layoutSource, $layoutThemeFolder);
if (!$layoutDir || !is_dir($layoutDir)) {
    echo '<section class="adam-card"><p>' . __('Layout directory not found.') . '</p></section>';
    return;
}

$fileInput = $_GET['file'] ?? $_POST['file'] ?? '';
$fileName = is_string($fileInput) ? $fileInput : '';
$isNew = $fileName === '';
$filePath = '';

if (!$isNew) {
    $cleanName = shortcode_layout_file_is_valid($fileName, $layoutScope) ? $fileName : '';
    if ($cleanName === '') {
        echo '<section class="adam-card"><p>' . __('Invalid file path.') . '</p></section>';
        return;
    }
    if ($isSectionScope && (!function_exists('theme_section_name_is_valid') || !theme_section_name_is_valid(pathinfo($cleanName, PATHINFO_FILENAME)))) {
        echo '<section class="adam-card"><p>' . __('Invalid section name.') . '</p></section>';
        return;
    }
    $realPath = shortcode_layout_resolve_file($layoutDir, $cleanName, $layoutScope);
    if (!$realPath) {
        echo '<section class="adam-card"><p>' . __('Layout file not found:') . ' ' . htmlspecialchars($cleanName, ENT_QUOTES, 'UTF-8') . '</p></section>';
        return;
    }
    $fileName = $cleanName;
    $filePath = $realPath;
}

$pref_content = '';
$pref_layout_name = '';
if ($isNew) {
    $pref_layout_name = is_string($_GET['name'] ?? null) ? trim($_GET['name']) : '';
} else {
    $pref_content = file_get_contents($filePath);
    $pref_layout_name = pathinfo($fileName, PATHINFO_FILENAME);
}

$save_nonce = bin2hex(random_bytes(12));
$_SESSION['sc_layout_nonce'] = $save_nonce;

$preset_list_url = $base . '/?page=admin/shortcodes/index&tab=presets';

// --- Connected Presets (presets that use THIS layout) ---
$connectedPresets = [];
$allPresets = [];
$sectionPresets = [];
$requestedPresetSlug = is_string($_GET['preset'] ?? null) ? strtolower(trim($_GET['preset'])) : '';
$selectedSectionPresetSlug = '';
$requestedSectionPresetFound = false;
if ($isSectionScope) {
    try {
        $stmt = $pdo->prepare("SELECT id, title, slug FROM posts WHERE type = 'sc_preset' AND status = 'published' AND is_deleted = 0 ORDER BY title ASC, id ASC");
        $stmt->execute();
        $sectionPresets = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($sectionPresets as $preset) {
            $slug = (string)($preset['slug'] ?? '');
            if ($selectedSectionPresetSlug === '') $selectedSectionPresetSlug = $slug;
            if ($requestedPresetSlug !== '' && hash_equals($requestedPresetSlug, $slug)) {
                $selectedSectionPresetSlug = $slug;
                $requestedSectionPresetFound = true;
            }
        }
    } catch (Throwable $e) {
        error_log('[shortcode-layout] Could not load section presets: ' . $e->getMessage());
    }
} elseif (!$isNew) {
    try {
        $stmt = $pdo->prepare("SELECT id, title, slug, meta FROM posts WHERE type = 'sc_preset' AND is_deleted = 0 ORDER BY title ASC");
        $stmt->execute();
        $allPresets = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($allPresets as $p) {
            $meta = json_decode((string)($p['meta'] ?? '{}'), true);
            if (is_array($meta) && ($meta['layout'] ?? '') === $pref_layout_name) {
                $connectedPresets[] = $p;
            }
        }
    } catch (Throwable $e) {}
} elseif (!$isSectionScope) {
    try {
        $stmt = $pdo->prepare("SELECT id, title, slug FROM posts WHERE type = 'sc_preset' AND is_deleted = 0 ORDER BY title ASC");
        $stmt->execute();
        $allPresets = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {}
}

// --- Starter Templates ---
$tplClean = '';

$tplSection = '<?php
$title = trim((string)($attrs[\'title\'] ?? __(\'Section title\')));
$summary = trim((string)($attrs[\'summary\'] ?? __(\'Section summary\')));
?>
<section class="theme-section" data-theme-section="<?= $esc($section) ?>">
  <?php if ($title !== \'\'): ?>
    <h2><?= $esc($title) ?></h2>
  <?php endif; ?>
  <?php if ($summary !== \'\'): ?>
    <p><?= $esc($summary) ?></p>
  <?php endif; ?>
</section>';

$sectionPresetSnippets = [];
foreach ($sectionPresets as $preset) {
    $slug = (string)($preset['slug'] ?? '');
    if (!shortcode_preset_slug_is_valid($slug)) continue;
    $sectionPresetSnippets[$slug] = '<?php if ($pdo instanceof PDO): ?>
  <?= render_shortcode_preset($pdo, ' . var_export($slug, true) . ', [], $context) ?>
<?php endif; ?>';
}

$tplSectionPostList = $selectedSectionPresetSlug === '' ? '' : '<?php
$title = trim((string)($attrs[\'title\'] ?? __(\'Latest posts\')));
?>
<section class="theme-section theme-section--post-list" data-theme-section="<?= $esc($section) ?>">
  <?php if ($title !== \'\'): ?>
    <h2><?= $esc($title) ?></h2>
  <?php endif; ?>
  <?php if ($pdo instanceof PDO): ?>
    <?= render_shortcode_preset($pdo, ' . var_export($selectedSectionPresetSlug, true) . ', [], $context) ?>
  <?php endif; ?>
</section>';

$snippetSectionTitle = '<?php $title = trim((string)($attrs[\'title\'] ?? \'\')); ?>
<?php if ($title !== \'\'): ?>
  <h2><?= $esc($title) ?></h2>
<?php endif; ?>';

$snippetSectionSummary = '<?php $summary = trim((string)($attrs[\'summary\'] ?? \'\')); ?>
<?php if ($summary !== \'\'): ?>
  <p><?= $esc($summary) ?></p>
<?php endif; ?>';

$snippetSectionLink = '<?php
$url = $safe_url($attrs[\'url\'] ?? \'\');
$label = trim((string)($attrs[\'link_label\'] ?? __(\'Learn more\')));
?>
<?php if ($url !== \'\'): ?>
  <a href="<?= $esc($url) ?>"><?= $esc($label) ?></a>
<?php endif; ?>';

$tplList = <<<'PHP'
<?php if ($wrap): ?>
<div class="pcat pcat--<?= $esc($layout) ?><?= $class_prefix !== '' ? ' ' . $esc($class_prefix) : '' ?>">
<?php endif; ?>
  <div class="pcat__track pcat-list-stack">
    <?php foreach ($items as $index => $it): ?>
      <?php
        $title = $esc($it['title'] ?? '');
        $url = $esc($it['url'] ?? '#');
        $thumb = trim((string)($it['thumb'] ?? ''));
        $desc = $esc($it['desc'] ?? '');
        $dateIso = $esc($it['date_iso'] ?? '');
        $date = $esc($it['date_label'] ?? '');
        $position = str_pad((string)($index + 1), 2, '0', STR_PAD_LEFT);
      ?>
      <article class="pcat__item">
        <a class="pcat__card" href="<?= $url ?>" aria-label="<?= $title ?>">
          <div class="pcat__media">
            <?php if ($thumb !== ''): ?>
              <img class="pcat__img" src="<?= $esc($thumb) ?>" alt="" loading="lazy" decoding="async">
            <?php else: ?>
              <div class="pcat__img pcat__img--placeholder" aria-hidden="true"><span><?= $position ?></span></div>
            <?php endif; ?>
          </div>
          <div class="pcat__body">
            <?php if ($kicker !== '' || ($dateIso !== '' && $date !== '')): ?>
              <div class="pcat__meta">
                <?php if ($kicker !== ''): ?>
                  <span class="pcat__kicker"><?= $esc($kicker) ?></span>
                <?php endif; ?>
                <?php if ($dateIso !== '' && $date !== ''): ?>
                  <time class="pcat__date" datetime="<?= $dateIso ?>"><?= $date ?></time>
                <?php endif; ?>
              </div>
            <?php endif; ?>
            <h3 class="pcat__title"><?= $title ?></h3>
            <?php if ($desc !== ''): ?>
              <p class="pcat__desc"><?= $desc ?></p>
            <?php endif; ?>
          </div>
          <span class="pcat__cue" aria-hidden="true">&rarr;</span>
        </a>
      </article>
    <?php endforeach; ?>
  </div>
<?php if ($wrap): ?>
</div>
<?php endif; ?>

<style>
  .pcat-list-stack{
    border-top:1px solid var(--border,#dbe2e8);
  }
  .pcat-list-stack .pcat__item{
    min-width:0;
    border-bottom:1px solid var(--border,#dbe2e8);
  }
  .pcat-list-stack .pcat__card{
    display:grid;
    grid-template-columns:minmax(8rem,12.5rem) minmax(0,1fr) 2.5rem;
    align-items:center;
    gap:clamp(.9rem,2.5vw,1.5rem);
    padding:1rem 0;
    color:var(--text,#172033);
    text-decoration:none;
  }
  .pcat-list-stack .pcat__media{
    aspect-ratio:4/3;
    overflow:hidden;
    border-radius:var(--radius-lg,14px);
    background:var(--surface-hover,#eef3f5);
  }
  .pcat-list-stack .pcat__img{
    display:block;
    width:100%;
    height:100%;
    object-fit:cover;
    transition:transform .35s ease;
  }
  .pcat-list-stack .pcat__img--placeholder{
    display:grid;
    place-items:end start;
    padding:.75rem;
    background:linear-gradient(145deg,color-mix(in srgb,var(--accent,#00a89e) 22%,transparent),color-mix(in srgb,var(--text,#172033) 9%,transparent));
  }
  .pcat-list-stack .pcat__img--placeholder span{
    color:color-mix(in srgb,var(--text,#172033) 38%,transparent);
    font-size:clamp(1.5rem,4vw,2.5rem);
    font-weight:800;
    line-height:1;
  }
  .pcat-list-stack .pcat__body{
    display:grid;
    gap:.45rem;
    min-width:0;
  }
  .pcat-list-stack .pcat__meta{
    display:flex;
    align-items:center;
    gap:.65rem;
    color:var(--muted,#64748b);
    font-size:.72rem;
  }
  .pcat-list-stack .pcat__kicker{
    color:var(--accent,#00a89e);
    font-weight:800;
    letter-spacing:.08em;
    text-transform:uppercase;
  }
  .pcat-list-stack .pcat__date:not(:first-child)::before{
    content:"";
    display:inline-block;
    width:3px;
    height:3px;
    margin:0 .65rem .15em 0;
    border-radius:50%;
    background:currentColor;
  }
  .pcat-list-stack .pcat__title{
    display:-webkit-box;
    margin:0;
    overflow:hidden;
    font-size:clamp(1.05rem,2.2vw,1.4rem);
    font-weight:800;
    line-height:1.22;
    text-wrap:balance;
    transition:color .18s ease;
    -webkit-box-orient:vertical;
    -webkit-line-clamp:2;
  }
  .pcat-list-stack .pcat__desc{
    display:-webkit-box;
    margin:0;
    overflow:hidden;
    color:var(--muted,#64748b);
    font-size:.9rem;
    line-height:1.5;
    -webkit-box-orient:vertical;
    -webkit-line-clamp:2;
  }
  .pcat-list-stack .pcat__cue{
    display:grid;
    place-items:center;
    width:2.25rem;
    height:2.25rem;
    border:1px solid var(--border,#dbe2e8);
    border-radius:50%;
    color:var(--accent,#00a89e);
    font-size:1.1rem;
    transition:background .18s ease,color .18s ease,transform .18s ease;
  }
  .pcat-list-stack .pcat__card:hover .pcat__img{ transform:scale(1.04); }
  .pcat-list-stack .pcat__card:hover .pcat__title{ color:var(--accent,#00a89e); }
  .pcat-list-stack .pcat__card:hover .pcat__cue{
    background:var(--accent,#00a89e);
    color:#fff;
    transform:translateX(3px);
  }
  .pcat-list-stack .pcat__card:focus-visible{
    border-radius:.25rem;
    outline:2px solid var(--accent,#00a89e);
    outline-offset:3px;
  }
  @media (max-width:600px){
    .pcat-list-stack .pcat__card{
      grid-template-columns:6.5rem minmax(0,1fr);
      gap:.85rem;
      padding:.85rem 0;
    }
    .pcat-list-stack .pcat__cue{ display:none; }
    .pcat-list-stack .pcat__desc{ -webkit-line-clamp:2; }
  }
</style>
PHP;

$tplCards = '<?php if ($wrap): ?>
<div class="pcat pcat--<?= $esc($layout) ?><?= $class_prefix !== \'\' ? \' \' . $esc($class_prefix) : \'\' ?>">
<?php endif; ?>
  <div class="pcat__track pcat-card-grid">
    <?php foreach ($items as $it): ?>
      <?php
        $title = $esc($it[\'title\'] ?? \'\');
        $url = $esc($it[\'url\'] ?? \'#\');
        $thumb = trim((string)($it[\'thumb\'] ?? \'\'));
        $desc = $esc($it[\'desc\'] ?? \'\');
        $dateIso = $esc($it[\'date_iso\'] ?? \'\');
        $date = $esc($it[\'date_label\'] ?? \'\');
      ?>
      <article class="pcat__item">
        <a class="pcat__card" href="<?= $url ?>" aria-label="<?= $title ?>">
          <div class="pcat__media">
            <?php if ($thumb !== \'\'): ?>
              <img class="pcat__img" src="<?= $esc($thumb) ?>" alt="" loading="lazy" decoding="async">
            <?php else: ?>
              <div class="pcat__img pcat__img--placeholder" aria-hidden="true"></div>
            <?php endif; ?>
          </div>
          <div class="pcat__body">
            <?php if ($kicker !== \'\'): ?>
              <div class="pcat__kicker"><?= $esc($kicker) ?></div>
            <?php endif; ?>
            <h3 class="pcat__title"><?= $title ?></h3>
            <?php if ($desc !== \'\'): ?>
              <p class="pcat__desc"><?= $desc ?></p>
            <?php endif; ?>
            <?php if ($dateIso !== \'\' && $date !== \'\'): ?>
              <time class="pcat__date" datetime="<?= $dateIso ?>"><?= $date ?></time>
            <?php endif; ?>
          </div>
        </a>
      </article>
    <?php endforeach; ?>
  </div>
<?php if ($wrap): ?>
</div>
<?php endif; ?>

<style>
  .pcat-card-grid{
    display:grid;
    grid-template-columns:repeat(auto-fill,minmax(min(240px,100%),1fr));
    gap:1rem;
  }
  .pcat-card-grid .pcat__item{ min-width:0; }
  .pcat-card-grid .pcat__card{
    display:grid;
    grid-template-rows:180px 1fr;
    height:100%;
    overflow:hidden;
    border:1px solid var(--border,#e6eef2);
    border-radius:var(--radius-lg,16px);
    background:var(--bg,#fff);
    color:var(--text,#0b1220);
    box-shadow:0 8px 26px rgba(2,6,23,.08);
    text-decoration:none;
    transition:transform .18s ease,box-shadow .18s ease;
  }
  .pcat-card-grid .pcat__card:hover{
    transform:translateY(-3px);
    box-shadow:0 14px 38px rgba(2,6,23,.13);
  }
  .pcat-card-grid .pcat__media{
    overflow:hidden;
    background:var(--surface-hover,#f1f5f9);
  }
  .pcat-card-grid .pcat__img{
    display:block;
    width:100%;
    height:100%;
    object-fit:cover;
    transition:transform .4s ease;
  }
  .pcat-card-grid .pcat__card:hover .pcat__img{ transform:scale(1.05); }
  .pcat-card-grid .pcat__img--placeholder{
    background:linear-gradient(135deg,var(--accent,#00a89e),#0f766e);
    opacity:.2;
  }
  .pcat-card-grid .pcat__body{
    display:grid;
    align-content:start;
    gap:.5rem;
    padding:1rem;
  }
  .pcat-card-grid .pcat__kicker{
    color:var(--accent,#00a89e);
    font-size:.7rem;
    font-weight:800;
    letter-spacing:.07em;
    text-transform:uppercase;
  }
  .pcat-card-grid .pcat__title{
    display:-webkit-box;
    margin:0;
    overflow:hidden;
    font-size:1.05rem;
    font-weight:800;
    line-height:1.25;
    -webkit-box-orient:vertical;
    -webkit-line-clamp:2;
  }
  .pcat-card-grid .pcat__desc{
    display:-webkit-box;
    margin:0;
    overflow:hidden;
    color:var(--muted,#64748b);
    font-size:.88rem;
    line-height:1.45;
    -webkit-box-orient:vertical;
    -webkit-line-clamp:3;
  }
  .pcat-card-grid .pcat__date{
    color:var(--muted,#64748b);
    font-size:.78rem;
  }
  .pcat-card-grid .pcat__card:focus-visible{
    outline:2px solid var(--accent,#00a89e);
    outline-offset:2px;
  }
  @media (max-width:520px){
    .pcat-card-grid{ grid-template-columns:1fr; }
  }
</style>';

$tplCard2 = '<?php if ($wrap): ?>
<div class="pcat pcat--<?= $esc($layout) ?><?= $class_prefix !== \'\' ? \' \' . $esc($class_prefix) : \'\' ?>">
<?php endif; ?>
  <div class="pcat__track" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:.75rem;">
    <?php foreach ($items as $it): ?>
      <?php
        $title = $esc($it[\'title\'] ?? \'\');
        $url = $esc($it[\'url\'] ?? \'#\');
        $thumb = trim((string)($it[\'thumb\'] ?? \'\'));
        $desc = $esc($it[\'desc\'] ?? \'\');
      ?>
      <article class="pcat__item">
        <a class="pcat__card" href="<?= $url ?>" style="display:flex;flex-direction:column;gap:.5rem;text-decoration:none;color:inherit;border:1px solid var(--adam-border-soft,#ddd);border-radius:8px;overflow:hidden;">
          <div class="pcat__media" style="position:relative;padding-top:56.25%;overflow:hidden;">
            <?php if ($thumb !== \'\'): ?>
              <img class="pcat__img" src="<?= $esc($thumb) ?>" alt="" loading="lazy" style="position:absolute;top:0;left:0;width:100%;height:100%;object-fit:cover;">
            <?php else: ?>
              <div class="pcat__img pcat__img--placeholder" style="position:absolute;top:0;left:0;width:100%;height:100%;background:linear-gradient(135deg,var(--adam-accent,#4361ee),#7c3aed);opacity:.15;"></div>
            <?php endif; ?>
          </div>
          <div class="pcat__body" style="padding:.6rem .75rem .75rem;">
            <h3 class="pcat__title" style="margin:0 0 .3rem;font-size:1rem;"><?= $title ?></h3>
            <?php if ($desc !== \'\'): ?>
              <p class="pcat__desc" style="margin:0;font-size:.85rem;color:var(--adam-muted,#888);"><?= $desc ?></p>
            <?php endif; ?>
          </div>
        </a>
      </article>
    <?php endforeach; ?>
  </div>
<?php if ($wrap): ?>
</div>
<?php endif; ?>';

$tplSlider = <<<'PHP'
<?php
$sliderDesktop = max(1, min(4, (int)($attrs['show'] ?? 3)));
$sliderTablet = max(1, min($sliderDesktop, (int)($attrs['show_tablet'] ?? 2)));
$sliderMobile = max(1, min($sliderTablet, (int)($attrs['show_mobile'] ?? 1)));
$sliderTrackId = $instance_id . '-track';
?>
<?php if ($wrap): ?>
<div class="pcat pcat--<?= $esc($layout) ?><?= $class_prefix !== '' ? ' ' . $esc($class_prefix) : '' ?>">
<?php endif; ?>
  <section
    class="pcat-slider-starter"
    id="<?= $esc($instance_id) ?>"
    data-pcat-pagination-slider="core"
    style="--pcat-slider-cols:<?= $sliderDesktop ?>;--pcat-slider-cols-tablet:<?= $sliderTablet ?>;--pcat-slider-cols-mobile:<?= $sliderMobile ?>"
  >
    <div class="pcat-slider-starter__viewport" data-pcat-slider-viewport aria-roledescription="carousel">
      <div class="pcat__track pcat-slider-starter__track" id="<?= $esc($sliderTrackId) ?>" data-pcat-slider-track>
        <?php foreach ($items as $it): ?>
          <?php
            $title = $esc($it['title'] ?? '');
            $url = $esc($it['url'] ?? '#');
            $thumb = trim((string)($it['thumb'] ?? ''));
            $desc = $esc($it['desc'] ?? '');
            $dateIso = $esc($it['date_iso'] ?? '');
            $date = $esc($it['date_label'] ?? '');
          ?>
          <article class="pcat__item pcat-slider-starter__item">
            <a class="pcat__card" href="<?= $url ?>" aria-label="<?= $title ?>">
              <div class="pcat__media">
                <?php if ($thumb !== ''): ?>
                  <img class="pcat__img" src="<?= $esc($thumb) ?>" alt="" loading="lazy" decoding="async">
                <?php else: ?>
                  <div class="pcat__img pcat__img--placeholder" aria-hidden="true"></div>
                <?php endif; ?>
              </div>
              <div class="pcat__body">
                <?php if ($kicker !== ''): ?>
                  <div class="pcat__kicker"><?= $esc($kicker) ?></div>
                <?php endif; ?>
                <h3 class="pcat__title"><?= $title ?></h3>
                <?php if ($desc !== ''): ?>
                  <p class="pcat__desc"><?= $desc ?></p>
                <?php endif; ?>
                <?php if ($dateIso !== '' && $date !== ''): ?>
                  <time class="pcat__date" datetime="<?= $dateIso ?>"><?= $date ?></time>
                <?php endif; ?>
              </div>
            </a>
          </article>
        <?php endforeach; ?>
      </div>
    </div>
    <div class="pcat-slider-starter__nav">
      <button class="pcat__prev" type="button" data-pcat-slider-prev aria-controls="<?= $esc($sliderTrackId) ?>" aria-label="<?= $esc(__('Previous')) ?>">&larr;</button>
      <button class="pcat__next" type="button" data-pcat-slider-next aria-controls="<?= $esc($sliderTrackId) ?>" aria-label="<?= $esc(__('Next')) ?>">&rarr;</button>
    </div>
  </section>
<?php if ($wrap): ?>
</div>
<?php endif; ?>

<style>
  .pcat-slider-starter{
    --pcat-slider-gap:clamp(.8rem,2vw,1.25rem);
    position:relative;
    min-width:0;
    container-type:inline-size;
  }
  .pcat-slider-starter__viewport{
    overflow-x:auto;
    scroll-snap-type:x mandatory;
    scrollbar-width:thin;
  }
  .pcat-slider-starter.is-pcat-slider-ready .pcat-slider-starter__viewport{ overflow:hidden; }
  .pcat-slider-starter__track{
    display:grid;
    grid-auto-flow:column;
    grid-auto-columns:calc((100% - (var(--pcat-slider-cols) - 1) * var(--pcat-slider-gap)) / var(--pcat-slider-cols));
    gap:var(--pcat-slider-gap);
    transition:transform .32s ease;
    will-change:transform;
  }
  .pcat-slider-starter__item{
    min-width:0;
    scroll-snap-align:start;
  }
  .pcat-slider-starter .pcat__card{
    display:grid;
    grid-template-rows:clamp(9rem,22vw,12rem) 1fr;
    height:100%;
    overflow:hidden;
    border:1px solid var(--border,#dbe2e8);
    border-radius:var(--radius-lg,16px);
    background:var(--bg,#fff);
    color:var(--text,#172033);
    text-decoration:none;
    box-shadow:0 8px 24px rgba(15,23,42,.08);
  }
  .pcat-slider-starter .pcat__media{ overflow:hidden; }
  .pcat-slider-starter .pcat__img{
    display:block;
    width:100%;
    height:100%;
    object-fit:cover;
    transition:transform .35s ease;
  }
  .pcat-slider-starter .pcat__img--placeholder{
    background:linear-gradient(135deg,var(--accent,#00a89e),#155e75);
    opacity:.2;
  }
  .pcat-slider-starter .pcat__body{
    display:grid;
    align-content:start;
    gap:.5rem;
    padding:1rem;
  }
  .pcat-slider-starter .pcat__kicker{
    color:var(--accent,#00a89e);
    font-size:.7rem;
    font-weight:800;
    letter-spacing:.08em;
    text-transform:uppercase;
  }
  .pcat-slider-starter .pcat__title{
    display:-webkit-box;
    margin:0;
    overflow:hidden;
    font-size:1.05rem;
    font-weight:800;
    line-height:1.25;
    -webkit-box-orient:vertical;
    -webkit-line-clamp:2;
  }
  .pcat-slider-starter .pcat__desc{
    display:-webkit-box;
    margin:0;
    overflow:hidden;
    color:var(--muted,#64748b);
    font-size:.86rem;
    line-height:1.5;
    -webkit-box-orient:vertical;
    -webkit-line-clamp:2;
  }
  .pcat-slider-starter .pcat__date{
    color:var(--muted,#64748b);
    font-size:.75rem;
  }
  .pcat-slider-starter .pcat__card:hover .pcat__img{ transform:scale(1.04); }
  .pcat-slider-starter .pcat__card:focus-visible{
    outline:2px solid var(--accent,#00a89e);
    outline-offset:-2px;
  }
  .pcat-slider-starter__nav{
    display:none;
    justify-content:flex-end;
    gap:.5rem;
    margin-top:.85rem;
  }
  .pcat-slider-starter.is-pcat-slider-ready .pcat-slider-starter__nav,
  .pcat-pagination-root.is-pcat-slider-pagination-ready .pcat-slider-starter__nav{ display:flex; }
  .pcat-slider-starter.is-pcat-slider-static .pcat-slider-starter__nav{ display:none; }
  .pcat-slider-starter__nav button{
    display:grid;
    place-items:center;
    width:2.5rem;
    height:2.5rem;
    border:1px solid var(--border,#dbe2e8);
    border-radius:50%;
    background:var(--bg,#fff);
    color:var(--text,#172033);
    cursor:pointer;
    font-size:1rem;
    transition:background .18s ease,border-color .18s ease,color .18s ease;
  }
  .pcat-slider-starter__nav button:hover:not(:disabled),
  .pcat-slider-starter__nav button:focus-visible{
    border-color:var(--accent,#00a89e);
    background:var(--accent,#00a89e);
    color:#fff;
  }
  .pcat-slider-starter__nav button:disabled{ cursor:not-allowed;opacity:.35; }
  @container (max-width:700px){
    .pcat-slider-starter{ --pcat-slider-cols:var(--pcat-slider-cols-tablet); }
  }
  @container (max-width:460px){
    .pcat-slider-starter{ --pcat-slider-cols:var(--pcat-slider-cols-mobile); }
  }
  @media (prefers-reduced-motion:reduce){
    .pcat-slider-starter__track,
    .pcat-slider-starter .pcat__img{ transition:none; }
  }
</style>
PHP;

$snippetForeach = '<?php foreach ($items as $it): ?>
  <?php
    $title = $esc($it[\'title\'] ?? \'\');
    $url = $esc($it[\'url\'] ?? \'#\');
  ?>
  <article class="pcat__item">
    <a class="pcat__card" href="<?= $url ?>">
      <h3><?= $title ?></h3>
    </a>
  </article>
<?php endforeach; ?>';

$snippetThumb = '<?php $thumb = trim((string)($it[\'thumb\'] ?? \'\')); ?>
<?php if ($thumb !== \'\'): ?>
  <img class="pcat__img" src="<?= $esc($thumb) ?>" alt="" loading="lazy">
<?php else: ?>
  <div class="pcat__img pcat__img--placeholder"></div>
<?php endif; ?>';

$snippetExcerpt = '<?php $desc = $esc($it[\'desc\'] ?? \'\'); ?>
<?php if ($desc !== \'\'): ?>
  <p class="pcat__desc"><?= $desc ?></p>
<?php endif; ?>';

$snippetDate = '<time class="pcat__date" datetime="<?= $esc($it[\'date_iso\'] ?? \'\') ?>"><?= $esc($it[\'date_label\'] ?? \'\') ?></time>';

$snippetKicker = '<?php if ($kicker !== \'\'): ?>
  <div class="pcat__kicker"><?= $esc($kicker) ?></div>
<?php endif; ?>';

$snippetSlider = '<div class="pcat__nav">
  <button class="pcat__prev" data-slider-prev>‹</button>
  <button class="pcat__next" data-slider-next>›</button>
</div>';

$snippetWrapper = '<?php if ($wrap): ?>
<div class="pcat pcat--<?= $esc($layout) ?><?= $class_prefix !== \'\' ? \' \' . $esc($class_prefix) : \'\' ?>">
<?php endif; ?>

  <!-- your content here -->

<?php if ($wrap): ?>
</div>
<?php endif; ?>';
?>
<style>
.lyo-wrap {
  display:flex;flex-direction:column;gap:1rem;
}
.lyo-header {
  display:flex;align-items:center;justify-content:space-between;gap:.75rem;flex-wrap:wrap;
}
.lyo-header h2 {
  margin:0;font-size:1.1rem;display:flex;align-items:center;gap:6px;
}
.lyo-header-left {
  display:flex;align-items:center;gap:.75rem;
}
.lyo-header-right {
  display:flex;align-items:center;gap:.5rem;
}
.lyo-name-input {
  background:var(--adam-input-bg,var(--adam-bg,#fff));color:var(--adam-text,#333);
  border:1px solid var(--adam-border-soft,var(--adam-border,#ddd));
  border-radius:6px;padding:.4rem .6rem;font-size:.85rem;width:180px;
}
.lyo-name-input:focus { outline:2px solid var(--adam-accent,#4361ee);outline-offset:-1px; }

.lyo-templates {
  display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:.75rem;
}
.lyo-tpl-card {
  cursor:pointer;border:2px solid var(--adam-border-soft,var(--adam-border,#ddd));
  border-radius:8px;padding:1rem;text-align:center;
  background:var(--adam-surface-2,var(--adam-card,#fff));
  transition:border-color .15s,box-shadow .15s;
}
.lyo-tpl-card:hover {
  border-color:var(--adam-accent,#4361ee);box-shadow:0 2px 12px rgba(67,97,238,.12);
}
.lyo-tpl-card.selected {
  border-color:var(--adam-accent,#4361ee);background:var(--adam-surface-3,#f0f4ff);
}
.lyo-tpl-icon {
  margin-bottom:.4rem;display:flex;justify-content:center;
}
.lyo-tpl-icon .lucide-icon { width:30px;height:30px; }
.lyo-tpl-title {
  font-weight:600;font-size:.9rem;margin-bottom:.2rem;
}
.lyo-tpl-desc {
  font-size:.78rem;color:var(--adam-muted,#888);line-height:1.4;
}

.lyo-editor-area {
  display:flex;gap:0;border:1px solid var(--adam-border-soft,var(--adam-border,#ddd));
  border-radius:8px;overflow:hidden;height:clamp(520px,68vh,760px);min-height:520px;
}
.lyo-editor-pane {
  flex:1 1 55%;min-width:0;display:flex;flex-direction:column;
  border-right:1px solid var(--adam-border-soft,var(--adam-border,#ddd));
}
.lyo-preview-pane {
  flex:1 1 45%;min-width:0;display:flex;flex-direction:column;
}
.lyo-pane-header {
  display:flex;align-items:center;justify-content:space-between;
  padding:.4rem .75rem;font-size:.8rem;font-weight:600;
  background:var(--adam-surface-2,var(--adam-card,#fafafa));
  border-bottom:1px solid var(--adam-border-soft,var(--adam-border,#ddd));
  color:var(--adam-muted,#888);
}
.lyo-pane-meta { display:flex;align-items:center;gap:6px;min-width:0; }
.lyo-pane-toggle {
  flex:0 0 auto;width:26px;height:26px;padding:0;border:1px solid var(--adam-border-soft,var(--adam-border,#ddd));
  border-radius:4px;background:var(--adam-surface-3,var(--adam-card,#fff));color:var(--adam-text,#333);
  cursor:pointer;font-size:1rem;line-height:1;
}
.lyo-pane-toggle:hover { border-color:var(--adam-accent,#4361ee);color:var(--adam-accent,#4361ee); }
.lyo-editor-pane.is-minimized,.lyo-preview-pane.is-minimized { flex:0 0 44px; }
.lyo-editor-pane.is-minimized .lyo-pane-header,.lyo-preview-pane.is-minimized .lyo-pane-header {
  height:100%;box-sizing:border-box;padding:.5rem;justify-content:center;align-items:flex-start;border-bottom:0;
}
.lyo-editor-pane.is-minimized .lyo-pane-title,.lyo-preview-pane.is-minimized .lyo-pane-title,
.lyo-editor-pane.is-minimized .lyo-pane-meta > :not(.lyo-pane-toggle),.lyo-preview-pane.is-minimized .lyo-pane-meta > :not(.lyo-pane-toggle),
.lyo-editor-pane.is-minimized .lyo-pane-body,.lyo-preview-pane.is-minimized .lyo-pane-body,
.lyo-preview-pane.is-minimized .lyo-error-banner { display:none; }
.lyo-pane-body {
  flex:1;min-height:0;overflow:auto;position:relative;
}
.lyo-pane-body .CodeMirror {
  height:100% !important;min-height:0;
}
#preview-content { box-sizing:border-box;height:100%;padding:1rem; }
.lyo-section-preview-frame {
  display:block;width:100%;height:100%;min-height:0;border:0;background:#fff;
}

.lyo-toolbar {
  display:flex;flex-wrap:wrap;gap:4px;padding:.4rem .75rem;
  background:var(--adam-surface-2,var(--adam-card,#fafafa));
  border:1px solid var(--adam-border-soft,var(--adam-border,#ddd));
  border-radius:8px;
}
.lyo-toolbar button {
  font-size:.78rem;padding:.25rem .55rem;border:1px solid var(--adam-border-soft,var(--adam-border,#ddd));
  border-radius:4px;background:var(--adam-surface-3,var(--adam-card,#fff));
  color:var(--adam-text,#333);cursor:pointer;white-space:nowrap;
  display:inline-flex;align-items:center;gap:4px;
  transition:background .12s,border-color .12s;
}
.lyo-toolbar button:hover {
  background:var(--adam-accent,#4361ee);color:#fff;border-color:var(--adam-accent,#4361ee);
}
.lyo-toolbar button.danger:hover {
  background:#e74c3c;border-color:#e74c3c;
}

.lyo-variables {
  border:1px solid var(--adam-border-soft,var(--adam-border,#ddd));
  border-radius:8px;overflow:hidden;
}
.lyo-var-toggle {
  display:flex;align-items:center;justify-content:space-between;
  width:100%;padding:.6rem .9rem;font-size:.85rem;font-weight:600;
  background:var(--adam-surface-2,var(--adam-card,#fafafa));
  border:none;cursor:pointer;color:var(--adam-text,#333);text-align:left;
}
.lyo-var-toggle:hover { background:var(--adam-surface-3,#f0f0f0); }
.lyo-var-toggle .chevron { transition:transform .2s;display:inline-block; }
.lyo-var-toggle.open .chevron { transform:rotate(90deg); }
.lyo-var-body { padding:.75rem;display:none; }
.lyo-var-body.open { display:block; }
.lyo-var-table { width:100%;border-collapse:collapse;font-size:.82rem; }
.lyo-var-table th,.lyo-var-table td {
  padding:.35rem .6rem;border-bottom:1px solid var(--adam-border-soft,var(--adam-border,#ddd));
  text-align:left;vertical-align:top;
}
.lyo-var-table th { font-weight:600;color:var(--adam-muted,#888);font-size:.78rem;text-transform:uppercase; }

.lyo-error-banner {
  padding:.5rem .75rem;font-size:.82rem;
  background:#fef0ef;color:#c0392b;border-bottom:1px solid #f5c6cb;
  display:none;align-items:center;gap:.4rem;
}

@media (max-width:768px) {
  .lyo-editor-area { flex-direction:column;height:auto;min-height:0; }
  .lyo-editor-pane,.lyo-preview-pane { flex:0 0 480px; }
  .lyo-editor-pane { border-right:none;border-bottom:1px solid var(--adam-border-soft,var(--adam-border,#ddd)); }
  .lyo-editor-pane.is-minimized,.lyo-preview-pane.is-minimized { flex:0 0 44px; }
  .lyo-editor-pane.is-minimized .lyo-pane-header,.lyo-preview-pane.is-minimized .lyo-pane-header {
    align-items:center;justify-content:flex-end;
  }
}
</style>

<section class="adam-card">
  <div class="lyo-wrap">

    <div class="lyo-header">
      <div class="lyo-header-left">
        <h2><?= svg_ico($isNew ? 'file' : 'pen', '', ['style' => 'width:18px;height:18px']) ?> <?= $isNew
            ? ($isSectionScope ? __('New Theme Section') : __('New Layout'))
            : ($isSectionScope ? __('Edit Theme Section:') : __('Edit Layout:')) . ' ' . htmlspecialchars($fileName, ENT_QUOTES, 'UTF-8') ?></h2>
        <?php if ($isNew): ?>
          <input type="text" id="lyo-name" class="lyo-name-input" placeholder="<?= $isSectionScope ? __('Section name (for example: page.hero)') : __('Layout name (slug)') ?>" value="<?= htmlspecialchars($pref_layout_name, ENT_QUOTES, 'UTF-8') ?>" autofocus>
        <?php endif; ?>
      </div>
      <div class="lyo-header-right">
        <button type="button" class="adam-button" id="btn-save"><?= svg_ico('save', '', ['style' => 'width:15px;height:15px;vertical-align:middle;margin-right:4px']) ?> <?= $isNew ? __('Save') : __('Save Changes') ?></button>
        <a href="<?= htmlspecialchars($return_to, ENT_QUOTES, 'UTF-8') ?>" class="adam-cancle"><?=_e('Cancel')?></a>
      </div>
    </div>

    <form method="post" id="layout-form" action="<?= htmlspecialchars($base . '/admin/shortcodes/save_layout.php', ENT_QUOTES, 'UTF-8') ?>" data-unsaved-guard>
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="save_nonce" value="<?= htmlspecialchars($save_nonce, ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="return_to" value="<?= htmlspecialchars($return_to, ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="scope" value="<?= htmlspecialchars($layoutScope, ENT_QUOTES, 'UTF-8') ?>">
      <?php if (!$isSectionScope): ?>
        <input type="hidden" name="source" value="<?= htmlspecialchars($layoutSource, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="theme_folder" value="<?= htmlspecialchars($layoutThemeFolder, ENT_QUOTES, 'UTF-8') ?>">
      <?php endif; ?>
      <?php if (!$isNew): ?>
        <input type="hidden" name="file" value="<?= htmlspecialchars($fileName, ENT_QUOTES, 'UTF-8') ?>">
      <?php endif; ?>
      <input type="hidden" name="layout_name" id="hidden-layout-name" value="<?= htmlspecialchars($pref_layout_name, ENT_QUOTES, 'UTF-8') ?>">
      <textarea id="content-textarea" name="content" style="display:none;"><?= htmlspecialchars($pref_content, ENT_QUOTES, 'UTF-8') ?></textarea>
    </form>
    <p id="layout-save-feedback" role="status" aria-live="polite" tabindex="-1" style="display:none;margin:0;color:var(--adam-danger,#b42318);"></p>

    <?php
    $editorQuery = [
        'page' => 'admin/shortcodes/layout',
        'scope' => $layoutScope,
    ];
    if (!$isSectionScope) {
        $editorQuery['source'] = $layoutSource;
        if ($layoutSource === 'theme') $editorQuery['theme_folder'] = $layoutThemeFolder;
    }
    if (!$isNew) $editorQuery['file'] = $fileName;
    // Plugins can add contextual controls without taking ownership of the editor.
    do_action('shortcode_layout_editor_after_header', [
        'scope' => $layoutScope,
        'source' => $layoutSource,
        'theme_folder' => $layoutThemeFolder,
        'is_new' => $isNew,
        'file' => $fileName,
        'name' => $pref_layout_name,
        'path' => $filePath,
        'return_to' => $return_to,
        'editor_url' => $base . '/?' . http_build_query($editorQuery),
    ], $pdo);
    ?>

<?php if ($isNew): ?>
    <div style="font-size:.85rem;font-weight:600;color:var(--adam-muted,#888);margin-bottom:-.5rem;"><?=_e('Choose starting template:')?></div>
    <div id="lyo-starter" class="lyo-templates">
      <div class="lyo-tpl-card<?= $isSectionScope && $requestedSectionPresetFound && $tplSectionPostList !== '' ? '' : ' selected' ?>" data-template="0">
        <span class="lyo-tpl-icon"><?= svg_ico('file') ?></span>
        <div class="lyo-tpl-title"><?=_e('Blank')?></div>
        <div class="lyo-tpl-desc"><?=_e('Start from a blank page')?></div>
      </div>
      <?php if ($isSectionScope): ?>
      <div class="lyo-tpl-card" data-template="1">
        <span class="lyo-tpl-icon"><?= svg_ico('panel-top') ?></span>
        <div class="lyo-tpl-title"><?=_e('Semantic Section')?></div>
        <div class="lyo-tpl-desc"><?=_e('Title and summary from shortcode attributes')?></div>
      </div>
      <?php if ($tplSectionPostList !== ''): ?>
      <div class="lyo-tpl-card<?= $requestedSectionPresetFound ? ' selected' : '' ?>" data-template="2">
        <span class="lyo-tpl-icon"><?= svg_ico('list') ?></span>
        <div class="lyo-tpl-title"><?=_e('Post List Section')?></div>
        <div class="lyo-tpl-desc"><?=_e('Wrap a published preset as a reusable Theme Section')?></div>
      </div>
      <?php endif; ?>
      <?php else: ?>
      <div class="lyo-tpl-card" data-template="1">
        <span class="lyo-tpl-icon"><?= svg_ico('list') ?></span>
        <div class="lyo-tpl-title"><?=_e('Simple List')?></div>
        <div class="lyo-tpl-desc"><?=_e('Vertical article list with excerpt + date')?></div>
      </div>
      <div class="lyo-tpl-card" data-template="2">
        <span class="lyo-tpl-icon"><?= svg_ico('grid-3x3') ?></span>
        <div class="lyo-tpl-title"><?=_e('Card Grid')?></div>
        <div class="lyo-tpl-desc"><?=_e('Card grid with thumbnail, excerpt & date')?></div>
      </div>
      <div class="lyo-tpl-card" data-template="3">
        <span class="lyo-tpl-icon"><?= svg_ico('box') ?></span>
        <div class="lyo-tpl-title"><?=_e('Card Accent')?></div>
        <div class="lyo-tpl-desc"><?=_e('Vertical card with gradient accent')?></div>
      </div>
      <div class="lyo-tpl-card" data-template="4">
        <span class="lyo-tpl-icon"><?= svg_ico('columns-2') ?></span>
        <div class="lyo-tpl-title"><?=_e('Slider')?></div>
        <div class="lyo-tpl-desc"><?=_e('Horizontal carousel with navigation')?></div>
      </div>
      <?php endif; ?>
    </div>
<?php endif; ?>

    <?php if (!$isNew && !empty($connectedPresets)): ?>
    <div style="display:flex;align-items:center;gap:.5rem;padding:.5rem .75rem;background:var(--adam-surface-3);border-radius:8px;font-size:.85rem;">
      <span style="display:inline-flex;align-items:center;gap:4px;"><?= svg_ico('link', '', ['style' => 'width:15px;height:15px']) ?> <strong><?=_e('Connected Presets:')?></strong></span>
      <?php foreach ($connectedPresets as $cp): ?>
        <a href="<?= h($base . '/?page=admin/shortcodes/edit&id=' . (int)$cp['id']) ?>" class="adam-link" style="font-size:.82rem;display:inline-flex;align-items:center;gap:3px;">
          <?= svg_ico('box', '', ['style' => 'width:13px;height:13px']) ?> <?= h((string)($cp['title'] ?? $cp['slug'] ?? '')) ?>
        </a><?= $cp !== end($connectedPresets) ? '<span style="color:var(--adam-muted,#888);font-size:.7rem;">|</span>' : '' ?>
      <?php endforeach; ?>
      <span style="font-size:.78rem;color:var(--adam-muted,#888);margin-left:auto;"><?= sprintf(__('This layout is used by %d preset(s)'), count($connectedPresets)) ?></span>
    </div>
    <?php endif; ?>

    <?php if ($isSectionScope): ?>
    <div style="display:flex;align-items:center;gap:.5rem;padding:.5rem .75rem;background:var(--adam-surface-3);border-radius:8px;font-size:.85rem;flex-wrap:wrap;">
      <span style="display:inline-flex;align-items:center;gap:4px;"><?= svg_ico('list', '', ['style' => 'width:15px;height:15px']) ?> <strong><?=_e('Post list preset:')?></strong></span>
      <?php if ($sectionPresets !== []): ?>
      <select id="section-preset-select" style="font-size:.82rem;padding:.25rem .5rem;border:1px solid var(--adam-border-soft,#ddd);border-radius:4px;background:var(--adam-bg,#fff);color:var(--adam-text,#333);">
        <?php foreach ($sectionPresets as $preset):
          $presetSlug = (string)($preset['slug'] ?? '');
        ?>
          <option value="<?= h($presetSlug) ?>" <?= $presetSlug === $selectedSectionPresetSlug ? 'selected' : '' ?>><?= h((string)($preset['title'] ?? $presetSlug)) ?> (<?= h($presetSlug) ?>)</option>
        <?php endforeach; ?>
      </select>
      <button type="button" id="insert-section-preset" class="adam-button" style="font-size:.78rem;padding:.25rem .65rem;"><?=_e('Insert Preset')?></button>
      <span style="font-size:.78rem;color:var(--adam-muted,#888);"><?=_e('The preset supplies the post query and Collection Layout; this Theme Section supplies the reusable page wrapper.')?></span>
      <?php else: ?>
      <span style="font-size:.78rem;color:var(--adam-muted,#888);"><?=_e('Create and publish a preset first.')?></span>
      <?php endif; ?>
      <a href="<?= h($preset_list_url) ?>" class="adam-link" style="font-size:.78rem;margin-left:auto;"><?=_e('Manage Presets')?></a>
    </div>
    <?php endif; ?>

    <?php if (!$isSectionScope && (empty($allPresets) || (isset($connectedPresets) && empty($connectedPresets)))): ?>
    <?php if (!empty($allPresets)): ?>
    <div style="display:flex;align-items:center;gap:.5rem;padding:.5rem .75rem;background:var(--adam-surface-3);border-radius:8px;font-size:.85rem;">
      <span style="display:inline-flex;align-items:center;gap:4px;"><?= svg_ico('link', '', ['style' => 'width:15px;height:15px']) ?> <strong><?=_e('Preview with real data:')?></strong></span>
      <select id="preview-preset-select" style="font-size:.82rem;padding:.25rem .5rem;border:1px solid var(--adam-border-soft,#ddd);border-radius:4px;background:var(--adam-bg,#fff);color:var(--adam-text,#333);">
        <option value=""><?=_e('— Choose a preset —')?></option>
        <?php foreach ($allPresets as $p): ?>
          <option value="<?= (int)$p['id'] ?>"><?= h((string)($p['title'] ?? $p['slug'] ?? '')) ?></option>
        <?php endforeach; ?>
      </select>
      <span style="font-size:.78rem;color:var(--adam-muted,#888);"><?=_e('Choose a preset to see the layout with real content from the DB')?></span>
      <button type="button" id="preview-preset-btn" style="font-size:.78rem;padding:.2rem .6rem;border:1px solid var(--adam-accent,#4361ee);border-radius:4px;background:var(--adam-accent,#4361ee);color:#fff;cursor:pointer;"><?=_e('Preview')?></button>
    </div>
    <?php endif; ?>
    <?php endif; ?>

    <div style="display:flex;align-items:flex-start;gap:.5rem;padding:.6rem .75rem;background:var(--adam-surface-2);border-radius:8px;font-size:.85rem;line-height:1.5;">
      <div style="flex-shrink:0;"><?= svg_ico('book-open', '', ['style' => 'width:18px;height:18px']) ?></div>
      <div>
        <?php if ($isSectionScope): ?>
        <?=_e('<strong>Theme Sections</strong> render reusable page sections from <code>[[widget:theme_section name=&quot;page.hero&quot;]]</code>.')?><br>
        <?=_e('For reusable post lists, render a published Preset with <code>render_shortcode_preset()</code>. The Preset keeps the query and Collection Layout configuration; the Theme Section owns the surrounding markup.')?><br>
        <?=_e('This renderer belongs to the active theme. Core automatically falls back to the default theme, then the global section directory.')?><br>
        <?=_e('Live Preview loads active-theme styles in an isolated frame. Interactive theme scripts do not run in preview.')?>
        <?php else: ?>
        <?=_e('<strong>How Preset &amp; Layout work together:</strong>')?><br>
        <?=_e('<strong>Preset</strong> = content filter (category, count, order, etc.) + layout choice.')?><br>
        <?=_e('<strong>Layout</strong> = the PHP file that controls the post&rsquo;s <em>visual appearance</em>.')?><br>
        <?= sprintf(__('On the %sedit preset%s page, you pick which layout to use.'), '<a href="' . h($preset_list_url) . '" class="adam-link--full">', '</a>') ?>
        <?=_e('The same layout can be reused by many presets — so create one layout and use it in any preset.')?>
        <?php endif; ?>
      </div>
    </div>

    <div class="lyo-toolbar" id="lyo-toolbar">
      <?php if ($isSectionScope): ?>
      <button data-snippet="0" title="<?=_e('Insert section title')?>"><?=_e('Title')?></button>
      <button data-snippet="1" title="<?=_e('Insert section summary')?>"><?=_e('Summary')?></button>
      <button data-snippet="2" title="<?=_e('Insert section link')?>"><?=_e('Link')?></button>
      <?php else: ?>
      <button data-snippet="0" title="<?=_e('Insert foreach loop')?>"><?= svg_ico('redo-2', '', ['style' => 'width:14px;height:14px']) ?> <?=_e('Loop Items')?></button>
      <button data-snippet="1" title="<?=_e('Insert thumbnail block')?>"><?= svg_ico('image', '', ['style' => 'width:14px;height:14px']) ?> <?=_e('Thumbnail')?></button>
      <button data-snippet="2" title="<?=_e('Insert excerpt')?>"><?= svg_ico('file-text', '', ['style' => 'width:14px;height:14px']) ?> <?=_e('Excerpt')?></button>
      <button data-snippet="3" title="<?=_e('Insert date')?>"><?= svg_ico('history', '', ['style' => 'width:14px;height:14px']) ?> <?=_e('Date')?></button>
      <button data-snippet="4" title="<?=_e('Insert kicker')?>"><?= svg_ico('tag', '', ['style' => 'width:14px;height:14px']) ?> <?=_e('Kicker')?></button>
      <button data-snippet="5" title="<?=_e('Insert slider nav buttons')?>"><?= svg_ico('columns-2', '', ['style' => 'width:14px;height:14px']) ?> <?=_e('Slider Nav')?></button>
      <button data-snippet="6" title="<?=_e('Insert wrapper div')?>"><?= svg_ico('box', '', ['style' => 'width:14px;height:14px']) ?> <?=_e('Wrapper')?></button>
      <?php endif; ?>
      <span style="flex:1"></span>
      <button data-snippet="clear" class="danger" style="border-color:#e74c3c;color:#e74c3c;" title="<?=_e('Clear editor')?>"><?= svg_ico('trash-2', '', ['style' => 'width:14px;height:14px']) ?> <?=_e('Clear')?></button>
    </div>

    <div class="lyo-editor-area">
      <div class="lyo-editor-pane" id="lyo-editor-pane">
        <div class="lyo-pane-header">
          <span class="lyo-pane-title"><?= svg_ico('code', '', ['style' => 'width:15px;height:15px;vertical-align:middle;margin-right:4px']) ?> <?=_e('Code Editor')?></span>
          <span class="lyo-pane-meta">
            <span style="font-weight:400;font-size:.75rem;color:var(--adam-muted,#888);"><?=_e('PHP + HTML — click a component to insert code')?></span>
            <button type="button" class="lyo-pane-toggle" data-pane-toggle="lyo-editor-pane" aria-expanded="true" aria-label="<?= htmlspecialchars(__('Code Editor'), ENT_QUOTES, 'UTF-8') ?>" title="<?= htmlspecialchars(__('Code Editor'), ENT_QUOTES, 'UTF-8') ?>">-</button>
          </span>
        </div>
        <div class="lyo-pane-body">
          <textarea id="cm-textarea" style="width:100%;min-height:440px;padding:.5rem;border:none;resize:none;font-family:monospace;font-size:.85rem;background:var(--adam-bg,#fff);color:var(--adam-text,#333);"><?= htmlspecialchars($pref_content, ENT_QUOTES, 'UTF-8') ?></textarea>
        </div>
      </div>
      <div class="lyo-preview-pane" id="lyo-preview-pane">
        <div class="lyo-pane-header">
          <span class="lyo-pane-title"><?= svg_ico('eye', '', ['style' => 'width:15px;height:15px;vertical-align:middle;margin-right:4px']) ?> <?=_e('Live Preview')?></span>
          <span class="lyo-pane-meta">
            <span id="preview-mode" style="font-weight:400;font-size:.7rem;background:var(--adam-surface-3);padding:.1rem .4rem;border-radius:3px;color:var(--adam-muted,#888);">dummy</span>
            <span id="preview-status" style="font-weight:400;font-size:.75rem;color:var(--adam-muted,#888);"><?=_e('typing...')?></span>
            <button type="button" class="lyo-pane-toggle" data-pane-toggle="lyo-preview-pane" aria-expanded="true" aria-label="<?= htmlspecialchars(__('Live Preview'), ENT_QUOTES, 'UTF-8') ?>" title="<?= htmlspecialchars(__('Live Preview'), ENT_QUOTES, 'UTF-8') ?>">-</button>
          </span>
        </div>
        <div class="lyo-error-banner" id="preview-error"></div>
        <div class="lyo-pane-body">
          <div id="preview-content"><?= $isNew ? '<div style="color:var(--adam-muted,#888);text-align:center;padding:3rem 1rem;font-size:.9rem;">' . __('Choose a starter template above, then edit the code — preview appears automatically.') . '</div>' : '<div style="color:var(--adam-muted,#888);text-align:center;padding:3rem 1rem;font-size:.9rem;">' . __('Loading preview...') . '</div>' ?></div>
        </div>
      </div>
    </div>

    <div class="lyo-variables">
      <button type="button" class="lyo-var-toggle" id="lyo-var-toggle">
        <span style="display:inline-flex;align-items:center;gap:5px;"><?= svg_ico('book-open', '', ['style' => 'width:15px;height:15px']) ?> <?=_e('Template Variables')?></span>
        <?= svg_ico('chevron-right', 'chevron', ['style' => 'width:15px;height:15px']) ?>
      </button>
      <div class="lyo-var-body" id="lyo-var-body">
        <table class="lyo-var-table">
          <thead>
            <tr><th style="width:150px;"><?=_e('Variable')?></th><th style="width:80px;"><?=_e('Type')?></th><th><?=_e('Description')?></th></tr>
          </thead>
          <tbody>
            <?php if ($isSectionScope): ?>
            <tr><td><code>$section</code></td><td><code>string</code></td><td><?=_e('Validated section identifier, matching the renderer file name')?></td></tr>
            <tr><td><code>$attrs</code></td><td><code>array</code></td><td><?=_e('Merged registered defaults and shortcode attributes')?></td></tr>
            <tr><td><code>$context</code></td><td><code>array</code></td><td><?=_e('Current page or post rendering context')?></td></tr>
            <tr><td><code>$definition</code></td><td><code>array</code></td><td><?=_e('Registered section label, description, defaults, and fallback')?></td></tr>
            <tr><td><code>$pdo</code></td><td><code>PDO|null</code></td><td><?=_e('Current database connection')?></td></tr>
            <tr><td><code>$esc()</code></td><td><code>callable</code></td><td><?=_e('HTML escaping function: <code>$esc($text)</code> — required for all user content output')?></td></tr>
            <tr><td><code>$safe_url()</code></td><td><code>callable</code></td><td><?=_e('URL sanitizer for links from shortcode attributes')?></td></tr>
            <tr><td><code>render_shortcode_preset()</code></td><td><code>function</code></td><td><?=_e('Render a published Preset through its saved Collection Layout')?></td></tr>
            <?php else: ?>
            <tr><td><code>$items</code></td><td><code>array</code></td><td><?=_e('Array of post/page data. Each item has: <code>title</code>, <code>url</code>, <code>thumb</code>, <code>desc</code>, <code>date_label</code>, <code>date_iso</code>, <code>kind</code>, <code>raw</code>')?></td></tr>
            <tr><td><code>$attrs</code></td><td><code>array</code></td><td><?=_e('Filter attributes: <code>source</code>, <code>type</code>, <code>category</code>, <code>limit</code>, <code>offset</code>, <code>order_by</code>, <code>excerpt_len</code>, etc.')?></td></tr>
            <tr><td><code>$layout</code></td><td><code>string</code></td><td><?=_e('Layout name — same as the file name (e.g. <code>cards</code>, <code>list</code>)')?></td></tr>
            <tr><td><code>$kicker</code></td><td><code>string</code></td><td><?=_e('Small heading text from the effective Preset attributes (e.g. <code>LATEST NEWS</code>)')?></td></tr>
            <tr><td><code>$class_prefix</code></td><td><code>string</code></td><td><?=_e('Extra CSS prefix from the preset for styling customization')?></td></tr>
            <tr><td><code>$wrap</code></td><td><code>bool</code></td><td><?=_e('Wrap with <code>&lt;div class="pcat"&gt;</code> (<code>true</code>/<code>false</code>)')?></td></tr>
            <tr><td><code>$esc()</code></td><td><code>callable</code></td><td><?=_e('HTML escaping function: <code>$esc($text)</code> — required for all user content output')?></td></tr>
            <tr><td><code>$slider_enabled</code></td><td><code>bool</code></td><td><?=_e('Whether slider/carousel mode is active')?></td></tr>
            <tr><td><code>$instance_id</code></td><td><code>string</code></td><td><?=_e('Unique ID per instance, useful for HTML <code>id</code>')?></td></tr>
            <tr><td><code>$limit_visible</code></td><td><code>int</code></td><td><?=_e('Number of visible items (for slider / lazy load)')?></td></tr>
            <?php endif; ?>
          </tbody>
        </table>
        <div style="margin-top:.6rem;font-size:.8rem;color:var(--adam-muted,#888);background:var(--adam-surface-3);padding:.5rem .7rem;border-radius:4px;">
          <strong style="display:inline-flex;align-items:center;gap:4px;"><?= svg_ico('file', '', ['style' => 'width:14px;height:14px']) ?> <?=_e('Layout file:')?></strong> <code><?php
            if ($isSectionScope) echo 'views/themes/' . htmlspecialchars(get_active_theme_folder($pdo), ENT_QUOTES, 'UTF-8') . '/partials/shortcodes/section/';
            elseif ($layoutSource === 'theme') echo 'views/themes/' . htmlspecialchars($layoutThemeFolder, ENT_QUOTES, 'UTF-8') . '/partials/shortcodes/post_cat/';
            else echo 'views/partials/shortcodes/post_cat/';
          ?><span id="lyo-layout-path-name"><?= htmlspecialchars($isNew ? '{' . __('name') . '}' : $pref_layout_name, ENT_QUOTES, 'UTF-8') ?></span>.php</code>
        </div>
      </div>
    </div>

  </div>
</section>

<input type="hidden" id="editor-codemirror" checked>

<script src="/static/js/edit/codemirror.js?v=<?= (int)(@filemtime(PUBLIC_PATH . '/static/js/edit/codemirror.js') ?: 0) ?>"></script>
<script>
var DEFAULT_TEMPLATES = <?= json_encode($isSectionScope ? [$tplClean, $tplSection, $tplSectionPostList] : [$tplClean, $tplList, $tplCards, $tplCard2, $tplSlider]) ?>;
var SNIPPETS = <?= json_encode($isSectionScope ? [$snippetSectionTitle, $snippetSectionSummary, $snippetSectionLink] : [$snippetForeach, $snippetThumb, $snippetExcerpt, $snippetDate, $snippetKicker, $snippetSlider, $snippetWrapper]) ?>;
var SECTION_PRESET_SNIPPETS = <?= json_encode($sectionPresetSnippets, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>;

(function(){
  var form = document.getElementById('layout-form');
  var btn = document.getElementById('btn-save');
  var contentField = document.getElementById('content-textarea');
  var cmTextarea = document.getElementById('cm-textarea');
  var previewContent = document.getElementById('preview-content');
  var previewError = document.getElementById('preview-error');
  var previewStatus = document.getElementById('preview-status');
  var previewMode = document.getElementById('preview-mode');
  var varToggle = document.getElementById('lyo-var-toggle');
  var varBody = document.getElementById('lyo-var-body');
  var lyoName = document.getElementById('lyo-name');
  var hiddenName = document.getElementById('hidden-layout-name');
  var presetSelect = document.getElementById('preview-preset-select');
  var presetBtn = document.getElementById('preview-preset-btn');
  var sectionPresetSelect = document.getElementById('section-preset-select');
  var sectionPresetButton = document.getElementById('insert-section-preset');
  var saveFeedback = document.getElementById('layout-save-feedback');

  var nonceField = document.querySelector('[name="save_nonce"]');
  var isNew = <?= $isNew ? 'true' : 'false' ?>;
  var previewTimer = null;
  var previewRunning = false;
  var currentPresetId = 0;

  function saveNotice(type, title, message) {
    if (window.NewNotifToast && typeof window.NewNotifToast.show === 'function') {
      window.NewNotifToast.show({ type: type, title: title, message: message });
      return;
    }
    if (saveFeedback) {
      saveFeedback.textContent = message;
      saveFeedback.style.display = 'block';
      saveFeedback.focus();
    }
  }

  function getEditorValue() {
    if (window.ADIWIRA && window.ADIWIRA.cm && typeof window.ADIWIRA.cm.getValue === 'function') {
      return window.ADIWIRA.cm.getValue();
    }
    var cmHelper = window.ADIWIRA && window.ADIWIRA.codemirror;
    if (cmHelper && typeof cmHelper.getInstance === 'function') {
      var cm = cmHelper.getInstance();
      if (cm && typeof cm.getValue === 'function') return cm.getValue();
    }
    return cmTextarea ? cmTextarea.value : '';
  }

  function setEditorValue(val) {
    if (window.ADIWIRA && window.ADIWIRA.cm && typeof window.ADIWIRA.cm.setValue === 'function') {
      window.ADIWIRA.cm.setValue(val);
    } else {
      var cmHelper = window.ADIWIRA && window.ADIWIRA.codemirror;
      if (cmHelper && typeof cmHelper.getInstance === 'function') {
        var cm = cmHelper.getInstance();
        if (cm && typeof cm.setValue === 'function') { cm.setValue(val); return; }
      }
      cmTextarea.value = val;
    }
    triggerPreview();
  }

  function insertAtCursor(text) {
    if (window.ADIWIRA && window.ADIWIRA.cm && typeof window.ADIWIRA.cm.replaceSelection === 'function') {
      window.ADIWIRA.cm.replaceSelection(text);
      triggerPreview();
      return;
    }
    var cmHelper = window.ADIWIRA && window.ADIWIRA.codemirror;
    if (cmHelper && typeof cmHelper.getInstance === 'function') {
      var inst = cmHelper.getInstance();
      if (inst && typeof inst.replaceSelection === 'function') {
        inst.replaceSelection(text);
        triggerPreview();
        return;
      }
    }
    var ta = cmTextarea;
    var start = ta.selectionStart;
    var end = ta.selectionEnd;
    ta.value = ta.value.substring(0, start) + text + ta.value.substring(end);
    ta.selectionStart = ta.selectionEnd = start + text.length;
    ta.focus();
    triggerPreview();
  }

  function triggerPreview() {
    if (previewTimer) clearTimeout(previewTimer);
    previewTimer = setTimeout(doPreview, 600);
  }

  function doPreview() {
    if (previewRunning) return;
    var code = getEditorValue();
    if (!code || code.trim() === '') {
      previewContent.innerHTML = '<div style="color:var(--adam-muted,#888);text-align:center;padding:3rem 1rem;font-size:.9rem;">        <?=_e('Editor is empty — write some layout code to see the preview.')?></div>';
      previewError.style.display = 'none';
      previewStatus.textContent = 'menunggu input...';
      return;
    }

    previewRunning = true;
    previewStatus.textContent = 'merender...';

    var fd = new FormData();
    fd.append('content', code);
    fd.append('csrf_token', <?= json_encode(csrf_token()) ?>);
    fd.append('scope', <?= json_encode($layoutScope) ?>);
    fd.append('section_name', lyoName ? lyoName.value : <?= json_encode($pref_layout_name) ?>);
    fd.append('layout_name', lyoName ? lyoName.value : <?= json_encode($pref_layout_name) ?>);
    fd.append('layout_source', <?= json_encode($layoutSource) ?>);
    fd.append('theme_folder', <?= json_encode($layoutThemeFolder) ?>);
    if (currentPresetId > 0) fd.append('preset_id', String(currentPresetId));

    fetch('<?= $base ?>/admin/shortcodes/preview_layout.php', {
      method: 'POST',
      body: fd,
      headers: { 'X-Requested-With': 'XMLHttpRequest' }
    })
    .then(function(r) { return r.json(); })
    .then(function(data) {
      if (data.ok) {
        if (typeof data.document === 'string') {
          previewContent.innerHTML = '';
          var frame = document.createElement('iframe');
          frame.className = 'lyo-section-preview-frame';
          frame.setAttribute('sandbox', 'allow-same-origin');
          frame.setAttribute('title', data.mode === 'section'
            ? <?= json_encode(__('Theme Section Preview')) ?>
            : <?= json_encode(__('Collection Layout Preview')) ?>);
          frame.srcdoc = data.document;
          previewContent.appendChild(frame);
        } else {
          previewContent.innerHTML = data.html;
        }
        previewError.style.display = 'none';
        if (data.mode === 'preset') {
          previewMode.textContent = presetSelect ? presetSelect.options[presetSelect.selectedIndex].text : 'preset';
          previewStatus.textContent = <?=json_encode(__('Ready'))?>;
        } else {
          previewMode.textContent = data.mode === 'section' ? <?= json_encode(__('Theme Section')) ?> : 'dummy';
          previewStatus.textContent = <?=json_encode(__('Ready'))?>;
        }
      } else {
        previewContent.innerHTML = data.html || '<div style="color:#e74c3c;padding:1rem;">' + <?=json_encode(__('Preview error'))?> + '</div>';
        if (data.error) {
          previewError.style.display = 'flex';
          previewError.textContent = data.error;
        } else {
          previewError.style.display = 'none';
        }
        previewStatus.textContent = <?=json_encode(__('Error'))?>;
      }
    })
    .catch(function(err) {
      previewContent.innerHTML = '<div style="color:#e74c3c;padding:1rem;"><?=__('Failed to reach server:')?> ' + err.message + '</div>';
      previewError.style.display = 'none';
      previewStatus.textContent = <?=json_encode(__('Error'))?>;
    })
    .finally(function() {
      previewRunning = false;
    });
  }

  function syncContent() {
    contentField.value = getEditorValue();
  }

  <?php if ($isNew): ?>
  function loadTemplate(idx) {
    var code = DEFAULT_TEMPLATES[idx] || '';
    setEditorValue(code);
    if (lyoName && !lyoName.value) {
      var names = <?= json_encode($isSectionScope ? ['', '', ''] : ['', 'list', 'cards', 'card2', 'sliderpage']) ?>;
      if (names[idx]) lyoName.value = names[idx];
    }
  }

  var tplCards = document.querySelectorAll('.lyo-tpl-card');
  tplCards.forEach(function(card) {
    card.addEventListener('click', function() {
      tplCards.forEach(function(c) { c.classList.remove('selected'); });
      this.classList.add('selected');
      loadTemplate(parseInt(this.getAttribute('data-template')));
    });
  });

  if (lyoName) {
    lyoName.addEventListener('input', function() {
      if (hiddenName) hiddenName.value = this.value;
    });
  }

  var selectedCard = document.querySelector('.lyo-tpl-card.selected');
  if (selectedCard) {
    loadTemplate(parseInt(selectedCard.getAttribute('data-template')));
  }
  <?php else: ?>
  setTimeout(triggerPreview, 300);
  <?php endif; ?>

  document.querySelectorAll('#lyo-toolbar button[data-snippet]').forEach(function(btn) {
    btn.addEventListener('click', function() {
      var key = this.getAttribute('data-snippet');
      if (key === 'clear') {
        setEditorValue('');
        return;
      }
      var snippet = SNIPPETS[parseInt(key)];
      if (snippet) insertAtCursor(snippet);
    });
  });

  if (sectionPresetButton && sectionPresetSelect) {
    sectionPresetButton.addEventListener('click', function() {
      var slug = sectionPresetSelect.value;
      var snippet = SECTION_PRESET_SNIPPETS[slug] || '';
      if (snippet) insertAtCursor(snippet);
    });
  }

  if (varToggle) {
    varToggle.addEventListener('click', function() {
      this.classList.toggle('open');
      varBody.classList.toggle('open');
    });
  }

  function setPaneMinimized(pane, minimized) {
    if (!pane) return;
    pane.classList.toggle('is-minimized', minimized);
    var toggle = pane.querySelector('[data-pane-toggle]');
    if (toggle) {
      toggle.textContent = minimized ? '+' : '-';
      toggle.setAttribute('aria-expanded', minimized ? 'false' : 'true');
    }
    if (!minimized) {
      var cmHelper = window.ADIWIRA && window.ADIWIRA.codemirror;
      var cm = cmHelper && typeof cmHelper.getInstance === 'function' ? cmHelper.getInstance() : null;
      if (cm && typeof cm.refresh === 'function') window.setTimeout(function(){ cm.refresh(); }, 0);
    }
  }

  document.querySelectorAll('[data-pane-toggle]').forEach(function(toggle) {
    toggle.addEventListener('click', function() {
      var pane = document.getElementById(this.getAttribute('data-pane-toggle'));
      if (!pane) return;
      var minimize = !pane.classList.contains('is-minimized');
      if (minimize) {
        var sibling = pane.parentElement ? pane.parentElement.querySelector('.is-minimized') : null;
        if (sibling && sibling !== pane) setPaneMinimized(sibling, false);
      }
      setPaneMinimized(pane, minimize);
    });
  });

  if (presetBtn && presetSelect) {
    presetBtn.addEventListener('click', function() {
      var val = parseInt(presetSelect.value);
      if (!val) {
        if (window.NewNotifToast && typeof window.NewNotifToast.show === 'function') {
          window.NewNotifToast.show({ type: 'warning', title: <?=json_encode(__('Choose a Preset'))?>, message: <?=json_encode(__('Choose a preset from the dropdown first.'))?> });
        }
        return;
      }
      currentPresetId = val;
      triggerPreview();
    });
    presetSelect.addEventListener('change', function() {
      var val = parseInt(this.value);
      if (!val) {
        currentPresetId = 0;
        triggerPreview();
      }
    });
  }

  async function submitAjax(){
    syncContent();
    var unsavedGuard = window.ADIWIRA && window.ADIWIRA.unsavedGuard;
    var submittedSnapshot = unsavedGuard && typeof unsavedGuard.capture === 'function'
      ? unsavedGuard.capture(form)
      : null;
    var submittedName = hiddenName ? hiddenName.value : undefined;
    var oldMarkup = btn ? btn.innerHTML : '';
    if (btn) { btn.disabled = true; btn.textContent = <?= json_encode(__('Saving...')) ?>; }

    try {
      var res = await fetch(form.action, {
        method: 'POST',
        body: new FormData(form),
        headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
      });
      var data = await res.json().catch(function(){
        return { ok: false, errors: [<?= json_encode(__('The server returned an invalid response.')) ?>] };
      });

      if (!res.ok || !data.ok) {
        var errors = Array.isArray(data.errors) && data.errors.length
          ? data.errors : [data.error || data.message || '<?=__('Failed to save.')?>'];
        errors.filter(Boolean).forEach(function(msg){
          saveNotice('error', <?= json_encode(__('Failed')) ?>, String(msg));
        });
        return;
      }

      if (data.new_save_nonce && nonceField) {
        nonceField.value = data.new_save_nonce;
      }

      var canonicalName = data.file ? String(data.file).replace(/\.php$/, '') : null;
      if (canonicalName && hiddenName && hiddenName.value === submittedName) {
        hiddenName.value = canonicalName;
        if (lyoName && lyoName.value === submittedName) lyoName.value = canonicalName;
      }
      if (unsavedGuard && typeof unsavedGuard.markSaved === 'function') {
        unsavedGuard.markSaved(submittedSnapshot, canonicalName ? { layout_name: canonicalName } : null, form);
      }

      if (window.NewNotifToast && typeof window.NewNotifToast.show === 'function') {
        window.NewNotifToast.show({ type: 'success', title: <?= json_encode(__('Success')) ?>, message: data.message || <?= json_encode(__('Layout saved successfully.')) ?> });
      }

      if (data.redirect) {
        window.location.href = data.redirect;
      }
    } catch (err) {
      saveNotice('error', <?= json_encode(__('Network')) ?>, <?= json_encode(__('Something happened.')) ?> + ' ' + err.message);
    } finally {
      if (btn) {
        btn.disabled = false;
        btn.innerHTML = oldMarkup;
      }
    }
  }

  if (form) {
    form.addEventListener('submit', function(ev){
      ev.preventDefault();
      syncContent();
      if (window.NewNotifConfirm && typeof window.NewNotifConfirm.warning === 'function') {
        window.NewNotifConfirm.warning({
          title: '<?=__('Save layout')?>',
          message: '<?=__('Changes will be saved. Continue?')?>',
          confirmText: <?= json_encode(__('Yes, save')) ?>,
          cancelText: <?= json_encode(__('Cancel')) ?>
        }).then(function(ok){
          if (!ok) return;
          submitAjax();
        });
      } else {
        if (!window.confirm('<?=__('Save changes to this layout?')?>')) return;
        submitAjax();
      }
    });
  }

  if (btn) {
    btn.addEventListener('click', function(ev) {
      ev.preventDefault();
      if (form) form.requestSubmit();
    });
  }

  document.addEventListener('keydown', function(e){
    if ((e.ctrlKey || e.metaKey) && e.key === 's') {
      e.preventDefault();
      if (form) form.requestSubmit();
    }
  });

  var cmTextareaEl = document.getElementById('cm-textarea');
  if (cmTextareaEl) {
    cmTextareaEl.addEventListener('input', triggerPreview);
  }

  var cmCheck = setInterval(function() {
    var cm = null;
    if (window.ADIWIRA && window.ADIWIRA.cm && typeof window.ADIWIRA.cm.on === 'function') {
      cm = window.ADIWIRA.cm;
    } else {
      var ch = window.ADIWIRA && window.ADIWIRA.codemirror;
      if (ch && typeof ch.getInstance === 'function') {
        cm = ch.getInstance();
      }
    }
    if (cm && typeof cm.on === 'function') {
      cm.on('change', function() { triggerPreview(); });
      clearInterval(cmCheck);
      triggerPreview();
    }
  }, 200);
})();
</script>

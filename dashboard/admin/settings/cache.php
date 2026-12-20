<?php
declare(strict_types=1);

require_once __DIR__ . '/../_deny.php';
if (!defined('DASHBOARD_CONTEXT') && !defined('ADAM_THEME')) adiwira_admin_404();
require_once __DIR__ . '/../_guard.php';
[$cacheActorId] = adiwira_require_permission($pdo,'core.settings.manage',false);
require_once BACKEND_PATH.'/helpers/public_cache_queue.php';

$cacheUrl = ADMIN_BASE_PATH.'/?page=admin/settings/cache';
$cacheUnits = ['minutes'=>__('Minutes'),'hours'=>__('Hours'),'days'=>__('Days'),'weeks'=>__('Weeks'),'months'=>__('Months'),'years'=>__('Years')];
$cacheScopes = ['home'=>__('Home'),'article'=>__('Articles'),'page'=>__('Pages'),'theme'=>__('Theme templates'),
    'collection'=>__('Collections'),'category'=>__('Categories'),'archive'=>__('Archive'),'author'=>__('Author'),'media'=>__('Public image aliases')];
$cacheOrigin = app_site_origin_configuration($pdo);
$cacheReserved = jy_cache_reserved($pdo);
$cacheChecks = jy_cache_unreviewed($pdo);
$cacheOwner = (authorization_actor($pdo,$cacheActorId)['is_site_owner']??false)===true;
$cacheMessage = $cacheError = '';
try {
    $cacheStore = new PublicCacheStore(BACKEND_PATH);
    $cacheConfig = $cacheStore->json('config') + PublicCacheStore::DEFAULTS;
    if (($_SERVER['REQUEST_METHOD']??'')==='POST') {
        if (!adiwira_csrf_validate(is_string($_POST['csrf_token']??null)?$_POST['csrf_token']:'')) {
            $cacheError = __('Invalid CSRF token.');
        } else {
            $operation = $_POST['cache_action']??'';
            $auditBefore = audit_cache_state($cacheStore, $operation);
            if ($operation==='save') {
                $options = $_POST['cache']??[];
                if (!is_array($options) || !$cacheOrigin['valid']) throw new InvalidArgumentException();
                $options['enabled'] = isset($options['enabled']);
                $options['scopes'] ??= [];
                $options['exclude'] = preg_split('/\s+/',trim((string)($options['exclude']??'')),-1,PREG_SPLIT_NO_EMPTY);
                $options['reviewed'] = $cacheOwner ? array_values(array_intersect($cacheChecks,(array)($options['reviewed']??[]))) : $cacheConfig['reviewed'];
                if ($options['enabled'] && (!$options['scopes'] || array_diff($cacheChecks,$options['reviewed']))) {
                    $cacheError = __('Select at least one scope and complete the compatibility review.');
                } else {
                    // Drain older web requests before enabling: a mutation begun
                    // while caching was off would not hold a cache writer fence.
                    $locks = $options['enabled'] && !$cacheConfig['enabled']
                        ? theme_operation_acquire(theme_lifecycle_lock_keys(), LOCK_EX, microtime(true)+5) : [];
                    try {
                        $cacheStore->configure($options,$cacheOrigin['origin'],$cacheReserved);
                    } finally {
                        if ($locks) theme_operation_release($locks);
                    }
                    $cacheMessage = __('Cache settings saved.');
                }
            } elseif ($operation==='purge') {
                $cacheStore->invalidate();
                $cacheStore->locked(LOCK_EX,function () use ($cacheStore) {
                    $cacheStore->save('queue',[]);
                    $cacheStore->collect($cacheStore->json('config'));
                });
                $cacheMessage = __('Cache cleared.');
            } elseif (in_array($operation,['expired','warm','clear'],true)) {
                (new PublicCacheQueue($cacheStore,$pdo))->schedule($operation);
                $cacheMessage = $operation==='clear' ? __('Queue cleared.') : __('Queued for the next worker run.');
            } else throw new InvalidArgumentException();
            if ($cacheMessage !== '') audit_cache_published($pdo, $cacheActorId, $cacheStore, $operation, $auditBefore);
        }
    }
} catch (InvalidArgumentException|TypeError $e) {
    $cacheError = __('Check the site URL, duration, limits and excluded paths.');
} catch (Throwable $e) { $cacheError = __('Cache storage unavailable. Check runtime permissions.'); }
try {
    $cacheConfig = $cacheStore->json('config') + PublicCacheStore::DEFAULTS;
    $cacheUsage = $cacheStore->json('usage') + ['count'=>0,'bytes'=>0,'last'=>0];
    $cacheStats = $cacheStore->counters();
    $cacheJob = $cacheStore->json('queue');
} catch (Throwable $e) {
    echo '<p role="alert">'.h(__('Cache storage unavailable. Check runtime permissions.')).'</p>';
    return;
}
$cacheHits = $cacheStats['HIT']+$cacheStats['STALE'];
$cacheTotal = $cacheHits+$cacheStats['MISS'];
$cacheRunning = $cacheJob && ($cacheJob['stage']!=='done' || $cacheJob['paths']);
$cachePending = array_diff($cacheChecks,$cacheConfig['reviewed']);
$cacheBlocked = $cachePending || app_debug_enabled()
    || ($cacheConfig['origin']??'')!==$cacheOrigin['origin'] || ($cacheConfig['reserved']??[])!==$cacheReserved
    || jy_dev_lock_enabled_value(jy_dev_lock_environment_value('DEV_LOCK_ENABLED'))!==false
    || jy_dev_lock_enabled_value(jy_dev_lock_environment_value('ARCHIVE_MODE_ENABLED'))!==false;
$cacheActive = $cacheConfig['enabled'] && !$cacheBlocked;
$cacheHelp = static function (string $key, string $label, string $description): void {
    $id = 'cache-help-'.$key;
    ?>
    <span class="field-help">
      <button type="button" class="field-help__trigger" aria-label="<?=h(sprintf(__('Help: %s'),$label))?>"
              aria-describedby="<?=h($id)?>" aria-controls="<?=h($id)?>" aria-expanded="false">?</button>
      <span class="field-help__tooltip" id="<?=h($id)?>" role="tooltip"><?=h($description)?></span>
    </span>
    <?php
};
$cacheNumber = static function ($value, int $decimals = 0): string {
    $decimalComma = in_array(get_locale(), ['id','de'], true);
    return number_format($value, $decimals, $decimalComma ? ',' : '.', $decimalComma ? '.' : ',');
};
$cacheMetrics = [
    'copies' => ['copy', __('Cached URLs'), $cacheNumber($cacheUsage['count']),
        sprintf(__('Limit: %s'),$cacheNumber($cacheConfig['limit'])),
        __('Each saved page or public image alias counts once per URL. Two language URLs count as two. Old copies count until cleanup.')],
    'storage' => ['server', __('Storage used'), $cacheNumber($cacheUsage['bytes']/1048576, $cacheUsage['bytes'] ? 2 : 0).' MB',
        sprintf(__('Limit: %s'),$cacheNumber($cacheConfig['mb']).' MB'),
        __('Disk space used by saved pages and their metadata. Image aliases store a reference, not a second image.')],
    'hits' => ['zap', __('Hit rate'), $cacheTotal ? $cacheNumber(100*$cacheHits/$cacheTotal,1).'%' : '—',
        $cacheTotal ? sprintf(__('%s of %s requests'),$cacheNumber($cacheHits),$cacheNumber($cacheTotal)) : __('No requests yet'),
        __('Share of eligible requests served from cache, including expired copies. If 8 of 10 use a saved copy, the rate is 80%. Bypassed requests do not count.')],
    'stale' => ['history', __('Fallback uses'), $cacheNumber($cacheStats['STALE']), __('Expired copies served'),
        __('How often an expired copy was served during a refresh or database outage. Five visits to one expired page can count five times.')],
];
$cacheLimits = [
    'mb' => [__('Storage limit (MB)'),65536,__('Maximum disk space for copies. At the limit, new URLs load normally without being saved. Clear unused copies or raise the limit.')],
    'limit' => [__('Maximum cached URLs'),500000,__('A second limit on the number of saved URLs, even if disk space is available. Include translations and public image aliases in your estimate.')],
    'batch' => [__('Requests per batch'),100,__('How many URLs one scheduled run can visit. Start with 10. Lower this if the site slows down during preloading.')],
];
$cacheActions = [
    'warm' => ['play',__('Warm cache'),__('Queue visits to public URLs so copies are ready before visitors arrive. Fresh copies are reused. Requires the scheduled command.')],
    'expired' => ['refresh-cw',__('Refresh expired'),__('Queue only expired copies for renewal. Fresh copies are left alone. Requires the scheduled command.')],
];
if ($cacheRunning) $cacheActions['clear'] = ['x',__('Stop queue'),__('Cancel pending visits without deleting saved copies. A visit already in progress may finish.')];
$cacheActions['purge'] = ['trash-2',__('Clear cache'),__('Remove all saved copies and stop the queue immediately. Site content, settings and request counters are kept. The next visits rebuild the cache if enabled.')];
?>
<section class="jy-cache">
  <div class="jy-cache-heading">
    <h2 class="page-heading"><?=h(__('Server-side cache'))?></h2>
    <span class="jy-cache-state" data-state="<?=$cacheActive?'active':($cacheConfig['enabled']?'paused':'off')?>">
      <?=h($cacheActive ? __('Active') : ($cacheConfig['enabled'] ? __('Paused') : __('Inactive')))?></span>
  </div>
  <p><?=h(__('Serve saved public pages to anonymous visitors. Dashboard, login, previews and private content stay dynamic.'))?></p>
  <?php if ($cacheError): ?><p role="alert" class="jy-cache-notice"><?=h($cacheError)?></p><?php endif; ?>
  <?php if ($cacheMessage): ?><p role="status" class="jy-cache-notice"><?=svg_ico('circle-check')?> <?=h($cacheMessage)?></p><?php endif; ?>
  <?php if ($cacheConfig['enabled'] && $cacheBlocked): ?><p class="jy-cache-notice"><?=h(__('Cache paused. Check access mode, debug mode, site URL and compatibility.'))?></p><?php endif; ?>

  <dl class="jy-cache-stats">
    <?php foreach ($cacheMetrics as $key=>[$icon,$label,$value,$caption,$description]): ?>
      <div class="jy-cache-<?=$key?>">
        <dt><?=svg_ico($icon)?> <?=h($label)?> <?php $cacheHelp($key,$label,$description); ?></dt>
        <dd><?=h($value)?><small><?=h($caption)?></small></dd>
      </div>
    <?php endforeach; ?>
  </dl>

  <form method="post" action="<?=h($cacheUrl)?>" class="jy-cache-card" data-unsaved-guard>
    <input type="hidden" name="csrf_token" value="<?=h(csrf_token())?>">
    <input type="hidden" name="cache_action" value="save">
    <div class="jy-cache-options">
      <div class="jy-cache-main">
        <div class="jy-cache-line jy-cache-enable">
          <label for="cache-enabled"><?=h(__('Enable public page cache'))?></label>
          <?php $cacheHelp('enabled',__('Enable public page cache'),__('After saving, the first eligible visit creates a copy. Later visits can use it without a database connection. Requests with cookies or URL parameters skip the cache.')); ?>
          <input id="cache-enabled" type="checkbox" role="switch" name="cache[enabled]" value="1" <?=$cacheConfig['enabled']?'checked':''?>>
        </div>
        <div class="jy-cache-fields">
          <div>
            <div class="jy-cache-line"><label for="cache-duration"><?=h(__('Cache lifetime'))?></label>
              <?php $cacheHelp('duration',__('Cache lifetime'),__('How long a copy stays fresh. With 24 hours, the first visit after a day refreshes it. Publishing a change can replace it sooner. A month is 30 days, a year is 365 days.')); ?>
            </div>
            <div class="jy-cache-duration">
              <input class="inp" type="number" required min="1" max="5256000" id="cache-duration" name="cache[duration]" value="<?=(int)$cacheConfig['duration']?>">
              <select class="inp" name="cache[unit]" aria-label="<?=h(__('Time unit'))?>" aria-describedby="cache-help-duration">
                <?php foreach ($cacheUnits as $key=>$label): ?><option value="<?=$key?>" <?=$cacheConfig['unit']===$key?'selected':''?>><?=h($label)?></option><?php endforeach; ?>
              </select>
            </div>
          </div>
          <div>
            <div class="jy-cache-line"><label for="cache-grace"><?=h(__('Fallback after expiry (days)'))?></label>
              <?php $cacheHelp('grace',__('Fallback after expiry (days)'),__('With a lifetime of 24 hours and 7 fallback days, a copy stays fresh for one day and is available for emergencies for seven more days.')); ?>
            </div>
            <input class="inp" id="cache-grace" type="number" name="cache[grace]" min="0" max="365" required value="<?=(int)$cacheConfig['grace']?>">
          </div>
        </div>
        <p><?=h(__('Expired copies can be served during refresh or database outages. Set 0 to disable. Revoked copies are never reused.'))?></p>
        <details>
          <summary><?=svg_ico('globe')?> <?=h(__('Pages and exclusions'))?> <?=svg_ico('chevron-down')?></summary>
          <div class="jy-cache-line"><?=h(__('Page types'))?>
            <?php $cacheHelp('scopes',__('Page types'),__('Choose which public URLs may be saved. Collections are lists of articles or pages. Image aliases are alternate URLs for public images. Unchecked types stay dynamic.')); ?>
          </div>
          <div class="jy-cache-scopes">
            <?php foreach ($cacheScopes as $key=>$label): ?>
              <label class="jy-cache-check"><input class="adam-choice" type="checkbox" name="cache[scopes][]" value="<?=$key?>" <?=in_array($key,$cacheConfig['scopes'],true)?'checked':''?>> <?=h($label)?></label>
            <?php endforeach; ?>
          </div>
          <div class="jy-cache-line"><label for="cache-exclude"><?=h(__('Excluded path prefixes, one per line'))?></label>
            <?php $cacheHelp('exclude',__('Excluded path prefixes, one per line'),__('Use paths without the domain. For example, /account/ also excludes /account/orders/. Include the final slash. Leave blank for no extra exclusions.')); ?>
          </div>
          <textarea id="cache-exclude" class="inp" rows="2" name="cache[exclude]" placeholder="/account/"><?=h(implode("\n",$cacheConfig['exclude']))?></textarea>
        </details>
        <details>
          <summary><?=svg_ico('server')?> <?=h(__('Storage and batch limits'))?> <?=svg_ico('chevron-down')?></summary>
          <?php foreach ($cacheLimits as $key=>[$label,$max,$description]): ?>
            <div class="jy-cache-line jy-cache-limit">
              <label for="cache-<?=$key?>"><?=h($label)?></label><?php $cacheHelp($key,$label,$description); ?>
              <input class="inp" id="cache-<?=$key?>" type="number" name="cache[<?=$key?>]" required min="1" max="<?=$max?>" value="<?=(int)$cacheConfig[$key]?>">
            </div>
          <?php endforeach; ?>
        </details>
      </div>
      <?php if ($cacheChecks): ?>
        <div class="jy-cache-review">
          <h3><?=svg_ico('shield-check')?> <?=h(__('Compatibility review'))?>
            <?php $cacheHelp('review',__('Compatibility review'),__('These components do not declare cache support. Check for personal data, shopping carts and forms before approval. Review new versions again.')); ?>
          </h3>
          <strong><?=h($cachePending ? sprintf(__('Pending approval: %s'),count($cachePending)) : __('Review complete'))?></strong>
          <p><?=h(__('Only the site owner can approve extensions without a cache declaration. Approve only if anonymous visitors receive identical public content and all changes invalidate it.'))?></p>
          <?php foreach ($cacheChecks as $component):
              [$type,$package] = array_pad(explode(':',$component,2),2,'');
              [$slug,$version] = array_pad(explode('@',$package,2),2,'');
              $name = $type==='site-router' ? __('Site router') : ucwords(str_replace(['-','_'],' ',$slug));
          ?>
            <label class="jy-cache-check">
              <input type="checkbox" class="adam-choice" name="cache[reviewed][]" value="<?=h($component)?>" <?=in_array($component,$cacheConfig['reviewed'],true)?'checked':''?> <?=$cacheOwner?'':'disabled'?>>
              <span><?=h($name)?></span>
              <?php if ($package!==''): ?><small><?=h($type==='theme'?__('Theme'):__('Plugin'))?> <?=h($version)?></small><?php endif; ?>
            </label>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
    <div class="jy-cache-save">
      <p><?=h(__('Saving retires existing copies and stops the queue. New visits rebuild the cache when enabled.'))?></p>
      <button class="adam-button" type="submit"><?=svg_ico('save')?> <?=h(__('Save changes'))?></button>
    </div>
  </form>

  <form class="jy-cache-card jy-cache-maintenance" method="post" action="<?=h($cacheUrl)?>">
    <input type="hidden" name="csrf_token" value="<?=h(csrf_token())?>">
    <div class="jy-cache-heading">
      <h3><?=svg_ico('refresh-cw')?> <?=h(__('Cache maintenance'))?></h3>
      <small><?=h(__('Last copy saved'))?>: <?=$cacheUsage['last'] ? h(app_display_datetime(app_utc_mysql_to_site(gmdate('Y-m-d H:i:s',$cacheUsage['last'])))) : '—'?></small>
    </div>
    <?php if ($cacheJob): ?>
      <div class="jy-cache-job">
        <strong><?=h($cacheRunning?__('Queued'):__('Completed'))?></strong>
        <?php foreach (['processed'=>__('Processed'),'skipped'=>__('Skipped'),'failed'=>__('Errors')] as $key=>$label): ?>
          <span><?=h($label)?>: <?=(int)$cacheJob[$key]?></span>
        <?php endforeach; ?>
        <?php $cacheHelp('queue',__('Cache maintenance'),__('Processed counts successful cache visits. Skipped includes URLs that could not be cached. Errors count failed attempts, including retries. Reload to see progress.')); ?>
      </div>
    <?php endif; ?>
    <p><?=h($cacheActive ? __('Preloading and refreshing require a scheduled command. Clearing takes effect immediately.') : __('Activate the cache to preload pages or refresh expired copies.'))?></p>
    <div class="jy-cache-actions">
      <?php foreach ($cacheActions as $key=>[$icon,$label,$description]): ?>
        <div class="jy-cache-line">
          <button type="submit" class="btn" name="cache_action" value="<?=$key?>" <?=in_array($key,['warm','expired'],true) && (!$cacheActive || $cacheRunning)?'disabled':''?>><?=svg_ico($icon)?> <?=h($label)?></button>
          <?php $cacheHelp($key,$label,$description); ?>
        </div>
      <?php endforeach; ?>
    </div>
    <details>
      <summary><?=svg_ico('code')?> <?=h(__('Scheduled command (cron)'))?> <?=svg_ico('chevron-down')?></summary>
      <p><?=h(__('Pages are cached on demand. To process queued batches, run this command every minute from the site directory.'))?></p>
      <code>php tools/public-cache.php run <?=h($cacheOrigin['origin'])?></code>
    </details>
  </form>
</section>

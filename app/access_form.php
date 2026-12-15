<?php
declare(strict_types=1);

require_once __DIR__.'/archive_mode.php';
require_once __DIR__.'/access_settings.php';
$isArchive = $accessPage==='archive';
$mode = $isArchive ? 'archive' : 'dev';
$heading = $isArchive ? __('Archive Mode') : __('Dev Lock');
$path = jy_access_path(dirname(__DIR__));
$data = jy_access_read($path);
$active = $data['mode']===$mode;
$other = !$active && $data['mode']!=='public';
$blocked = $other || !empty($GLOBALS['jy_access_managed']);
$self = ADMIN_BASE_PATH.'/?page=admin/settings/'.$accessPage;
$error = '';
$revision = hash('sha256',json_encode($data));
$field = static fn(string $key): string => is_string($_POST[$key]??null) ? $_POST[$key] : '';
if (($_SERVER['REQUEST_METHOD']??'')==='POST') {
    if ($blocked || !adiwira_csrf_validate($field('csrf_token')) || !hash_equals($revision,$field('revision'))) {
        $error = __('Reload the page and try again.');
    } else {
        $next = $data;
        $enabled = $field('enabled')==='1';
        $next['mode'] = $enabled ? $mode : 'public';
        try {
            if ($isArchive) {
                $routes = [];
                foreach (preg_split('/\R/',trim($field('routes'))) as $line) {
                    if (trim($line)==='') continue;
                    $pair = preg_split('/\s+/',trim($line),2);
                    if (count($pair)!==2 || isset($routes[$pair[0]]) || $pair[0]==='/') throw new InvalidArgumentException();
                    $routes[$pair[0]] = $pair[1]==='410' ? 410 : $pair[1];
                }
                $files = array_values(array_filter(array_map('trim',preg_split('/\R/',$field('files'))),'strlen'));
                $next['redirect'] = trim($field('redirect'));
                $next['routes'] = json_encode((object)$routes,JSON_THROW_ON_ERROR);
                $next['files'] = json_encode($files,JSON_THROW_ON_ERROR);
                jy_archive_policy($next['redirect'],$next['routes'],$next['files']);
            } elseif (!$enabled) {
                $next['hash']='';
            } elseif (!$active || $field('password')!=='' || $field('confirm')!=='') {
                $pass=$field('password');
                if (strlen($pass)<12 || strlen($pass)>72 || str_contains($pass,"\0") || !hash_equals($pass,$field('confirm'))) {
                    throw new InvalidArgumentException();
                }
                $next['hash']=password_hash($pass,PASSWORD_DEFAULT);
            }
            jy_access_save($path,$data,$next);
            adiwira_redirect_with_flash($self,'success',__('Access settings saved.'));
            return;
        } catch (InvalidArgumentException $e) {
            $error=$isArchive ? __('Check the paths and HTTPS destinations.') : __('Passwords must match and contain 12 to 72 bytes.');
        } catch (Throwable $e) {
            $error=__('Could not save access settings. Check private storage permissions.');
        }
    }
}
$lines=[];
foreach(json_decode($data['routes'],true) as $src=>$dest)$lines[]=$src.' '.$dest;
?>
<style>
.jy-access{max-width:800px;margin:24px auto;line-height:1.55}.jy-access fieldset{background:var(--adam-card,transparent);border:1px solid var(--adam-border-2,#8885);padding:clamp(16px,4vw,32px);border-radius:16px;min-width:0}
.jy-access label{display:block;font-weight:600;margin:18px 0 6px}.jy-access input:not([type=checkbox]),.jy-access textarea{width:100%;padding:12px;border:1px solid var(--adam-border-2,#8886);background:transparent;color:inherit;border-radius:8px;font:inherit;box-sizing:border-box}
.jy-access textarea{font:14px/1.6 monospace;resize:vertical}.jy-access button{padding:11px 20px;margin-top:22px;border-radius:9px;background:#4141bd;color:white;border:0;font-weight:bold;cursor:pointer}
.jy-access .switch{display:flex;align-items:center;gap:12px;margin:0;font-size:17px}.jy-access input[type=checkbox]{width:20px;height:20px;accent-color:#5252cc}.jy-access [role=alert]{border-left:4px solid #e69c27;padding:12px}.jy-access small{opacity:.85}
</style>
<form class="jy-access" method="post" action="<?=h($self)?>" autocomplete="off">
<h1><?=h($heading)?></h1>
<p><?=h($isArchive?__('Only the Site Owner can browse the archive. Sign in at the usual login URL.'):__('Visitors must unlock the site before login. Use a separate password.'))?></p>
<?php if($blocked): ?><p role="alert"><?=h($other?__('Turn off the other access mode first.'):__('Access is controlled by the server environment.'))?></p><?php endif ?>
<?php if($error): ?><p role="alert"><?=h($error)?></p><?php endif ?>
<fieldset <?=$blocked?'disabled':''?>>
<input type="hidden" name="csrf_token" value="<?=h(csrf_token())?>">
<input type="hidden" name="revision" value="<?=h($revision)?>">
<label class="switch"><input type="checkbox" name="enabled" value="1" <?=$active?'checked':''?>><?=h($heading)?></label>
<?php if($isArchive): ?>
<label for="destination"><?=h(__('Homepage redirect (optional)'))?></label>
<input type="url" id="destination" name="redirect" placeholder="https://example.org/" value="<?=h($error?$field('redirect'):$data['redirect'])?>">
<label for="routes"><?=h(__('Permanent redirects and retired URLs'))?></label>
<small><?=h(__('One path and HTTPS destination per line. Use 410 to retire a URL.'))?></small>
<textarea id="routes" name="routes" rows="4" placeholder="/old/ https://example.org/new/&#10;/retired/ 410"><?=h($error?$field('routes'):implode("\n",$lines))?></textarea>
<label for="files"><?=h(__('Public files (one exact path per line)'))?></label>
<textarea id="files" name="files" rows="3" placeholder="/static/files/2026/01/report.pdf"><?=h($error?$field('files'):implode("\n",json_decode($data['files'],true)))?></textarea>
<?php else: ?>
<label for="gatepass"><?=h(__('Access password'))?></label>
<small><?=h(__('Use 12 to 72 bytes. Leave both fields empty to keep the current password.'))?></small>
<input type="password" id="gatepass" name="password" autocomplete="new-password">
<label for="gateconfirm"><?=h(__('Confirm password'))?></label>
<input type="password" id="gateconfirm" name="confirm" autocomplete="new-password">
<?php endif ?>
<p><small><?=h(__('Direct uploads require server protection. Verify access in a private window.'))?></small></p>
<button type="submit"><?=h(__('Save Changes'))?></button>
</fieldset>
</form>

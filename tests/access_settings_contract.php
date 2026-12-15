<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/access_settings.php';
require dirname(__DIR__).'/app/dev_lock.php';
$dir=sys_get_temp_dir().'/jy-access-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
$file=$dir.'/site-access.json';
function access_check(bool $ok): void {
    if (!$ok) throw new RuntimeException('Unexpected access policy');
}
try {
    $public=jy_access_read($file);
    access_check($public['mode']==='public');
    $archive=array_replace($public,['mode'=>'archive','redirect'=>'https://example.org/']);
    jy_access_save($file,$public,$archive);
    access_check(jy_access_read($file)===$archive);
    access_check((fileperms($file)&0777)===0600);
    $rejected=false;
    try { jy_access_save($file,$public,$public); } catch (RuntimeException $e) { $rejected=true; }
    access_check($rejected && jy_access_read($file)===$archive);
    jy_access_save($file,$archive,$public);
    access_check(jy_access_read($file)===$public);
    $revision = hash('sha256', json_encode($public));
    $dev = jy_access_selection($public, ['mode'=>'dev','revision'=>$revision,'password'=>'temporary-test','confirm'=>'temporary-test']);
    access_check($dev['mode']==='dev' && password_verify('temporary-test', $dev['hash']));
    require_once dirname(__DIR__).'/app/archive_mode.php';
    $closed = jy_access_selection($dev, ['mode'=>'archive','behavior'=>'soft','revision'=>hash('sha256',json_encode($dev)), 'routes'=>'','files'=>'','redirect'=>'']);
    access_check($closed['mode']==='archive' && $closed['hash']==='');
    access_check($closed['behavior']==='soft' && $public['behavior']==='hard');
    $legacy = $archive;
    unset($legacy['behavior']);
    file_put_contents($file, json_encode($legacy));
    access_check(jy_access_read($file)['behavior']==='hard');
    foreach ([['mode'=>'archive','behavior'=>'both','routes'=>'','files'=>'','redirect'=>''], ['mode'=>['dev','archive']], ['mode'=>'both'], ['mode'=>'public','enabled'=>'1'],
              ['mode'=>'public','password'=>'test'], ['mode'=>'public','revision'=>'stale']] as $invalid) {
        $rejected = false;
        try { jy_access_selection($public, $invalid + ['revision'=>$revision]); }
        catch (RuntimeException $e) { $rejected = true; }
        access_check($rejected);
    }
    foreach(['archive','dev_lock'] as $page){
        $code=file_get_contents(dirname(__DIR__).'/dashboard/admin/settings/'.$page.'.php');
        access_check(str_contains($code,'adiwira_require_site_owner(') && str_contains($code,'core.settings.manage'));
    }
    echo "Access settings contract passed.\n";
} finally {
    foreach([$file,$file.'.lock'] as $f) if(is_file($f))unlink($f);
    rmdir($dir);
}

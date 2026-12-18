<?php
declare(strict_types=1);

// Exercise the real early reader over HTTP with a deliberately unreachable
// MySQL socket. No working installation, credentials or database are needed.
$root = dirname(__DIR__);
require_once $root.'/cfg/helpers/public_cache.php';
$tmp = sys_get_temp_dir().'/jy-cache-http-'.bin2hex(random_bytes(8));
mkdir($tmp,0700);
$listener = stream_socket_server('tcp://127.0.0.1:0');
$address = stream_socket_get_name($listener,false);
fclose($listener);
$origin = 'http://'.$address;
$process = null;
try {
    $store = new PublicCacheStore($tmp);
    $store->configure(['enabled'=>true,'grace'=>1],$origin,['/control/','/login/','/register/']);
    $config = $store->json('config');
    $router = <<<'PHP'
    <?php
    define('JY_PUBLIC_REQUEST',true);
    define('BACKEND_PATH',__DIR__);
    define('PUBLIC_PATH',__DIR__);
    define('VIEWS_BASE',ROOT.'/public/views/themes');
    require ROOT.'/app/dev_lock.php';
    require ROOT.'/cfg/helpers/debug_helpers.php';
    require ROOT.'/cfg/helpers/public_cache.php';
    require ROOT.'/cfg/helpers/url_helpers.php';
    require ROOT.'/cfg/helpers/hooks.php';
    function env($key,$default=null) {return ['DB_HOST'=>'localhost','DB_NAME'=>'unused','DB_USER'=>'unused'][$key]??$default;}
    function plugins_active(){ return []; }
    function get_admin_path($pdo){return '/control';}
    function get_login_path($pdo){return 'login';}
    function get_register_path($pdo){return 'register';}
    putenv('APP_SITE_URL=ORIGIN');
    app_configure_security_headers();
    PublicPageCache::begin();
    if (!is_file(__DIR__.'/online')) require ROOT.'/cfg/db.php';
    $pdo = new PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE themes(folder_name TEXT,is_active INTEGER); CREATE TABLE assignments(theme_id INTEGER)');
    $cache=PublicPageCache::$request;
    if (!$cache) { echo 'dynamic'; exit; }
    frontend_entity_viewed_notify($pdo,['id'=>3,'type'=>'page','status'=>'published'],'post','page','single.page','/news/');
    $cache->startLayout('single.page',$pdo);
    if (in_array($_SERVER['REQUEST_URI'],['/expired/','/retired/'],true)) jy_cache_limit_ttl(1);
    if ($_SERVER['REQUEST_URI']==='/retired/' && is_file(__DIR__.'/changed')) jy_cache_disable();
    if ($_SERVER['REQUEST_URI']==='/fragment/') jy_cache_fragment('<form method="post">csrf_token</form>','<span>load separately</span>');
    if ($_SERVER['REQUEST_URI']==='/cookie/') setcookie('test','1');
    echo '<!doctype html><html><body>Public example';
    if ($_SERVER['REQUEST_URI']==='/fragment/') echo '<form method="post">csrf_token</form>';
    echo '</body></html>';
    $cache->finish();
    PHP;
    $router = str_replace(['ROOT','ORIGIN'],[var_export($root,true),$origin],$router);
    file_put_contents($tmp.'/router.php',$router);
    touch($tmp.'/online');
    $process = proc_open([PHP_BINARY,'-d','pdo_mysql.default_socket='.$tmp.'/offline.sock','-S',$address,'router.php'],
        [['file','/dev/null','r'],['file','/dev/null','w'],['file',$tmp.'/server.log','a']],$pipes,$tmp,
        ['APP_DEBUG'=>'0','DEV_LOCK_ENABLED'=>'0','ARCHIVE_MODE_ENABLED'=>'0']);
    $fetch = static function (string $path,string $state,int $code=200,array $headers=[],bool $head=false) use ($origin): string {
        $ch = curl_init($origin.$path);
        curl_setopt_array($ch,[CURLOPT_NOBODY=>$head,CURLOPT_HTTPHEADER=>$headers,CURLOPT_RETURNTRANSFER=>true,
            CURLOPT_HEADER=>true,CURLOPT_TIMEOUT=>5,CURLOPT_PROXY=>'']);
        $raw=curl_exec($ch);
        if (!is_string($raw)) throw new RuntimeException('Fixture unavailable');
        [$headText,$body] = explode("\r\n\r\n",$raw,2);
        if (curl_getinfo($ch,CURLINFO_RESPONSE_CODE)!==$code || !str_contains($headText,'X-Content-Type-Options: nosniff')
            || (in_array($state,['HIT','MISS','STALE'],true) && !str_contains($headText,'Cache-Control: private, no-store'))
            || ($state==='' ? str_contains($headText,'X-Jyavani-Cache:') : !str_contains($headText,'X-Jyavani-Cache: '.$state))) {
            throw new RuntimeException("Unexpected HTTP response for $path ($state, $code): ".curl_getinfo($ch,CURLINFO_RESPONSE_CODE));
        }
        return $body;
    };
    for ($i=0;$i<50;$i++) {
        if ($socket=@stream_socket_client('tcp://'.$address,$errno,$errstr,0.1)) { fclose($socket); break; }
        usleep(20000);
    }
    $fetch('/expired/','MISS');
    $fetch('/retired/','MISS');
    $expected = $fetch('/news/','MISS');
    $fetch('/news/?preview=1','');
    $fetch('/news/','',200,['Cookie: test=1']);
    $fetch('/news/','',200,['Authorization: Bearer test']);
    $fetch('/news/','',200,['Cache-Control: no-store']);
    $fetch('/control/','');
    $fetch('/cookie/','BYPASS');
    $live = $fetch('/fragment/','MISS');
    $shared = $fetch('/fragment/','HIT');
    if (!str_contains($live,'csrf_token') || str_contains($shared,'csrf_token') || !str_contains($shared,'load separately')) throw new RuntimeException('Fragment leak');
    sleep(1);
    $refresh = $store->lock('render-'.substr(hash('sha256','/expired/'),0,3),LOCK_EX);
    $fetch('/expired/','STALE');
    fclose($refresh);
    touch($tmp.'/changed');
    $fetch('/retired/','BYPASS');
    unlink($tmp.'/online');
    $fetch('/retired/','BYPASS',503);
    if ($fetch('/news/','HIT')!==$expected || $fetch('/news/','HIT',200,[],true)!=='') throw new RuntimeException('Hit mismatch');
    if ($fetch('/expired/','STALE')!==$expected) throw new RuntimeException('Expired content mismatch');
    $fetch('/cold/','BYPASS',503);
    $fetch('/cookie/','BYPASS',503);
    $store->invalidate(['other:1']);
    $fetch('/fragment/','BYPASS',503);
    $fetch('/news/','HIT');
    $store->invalidate(['post:3']);
    $fetch('/news/','BYPASS',503);
    $fetch('/expired/','BYPASS',503);
    echo "PASS HTTP hit, bypass, fragment, offline fallback, 503 and revocation\n";
} finally {
    if (is_resource($process)) { proc_terminate($process); proc_close($process); }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $file) {
        if ($file->isDir() && !$file->isLink()) rmdir($file->getPathname()); else unlink($file->getPathname());
    }
    rmdir($tmp);
}

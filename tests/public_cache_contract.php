<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/cfg/helpers/public_cache.php';
require_once dirname(__DIR__).'/cfg/helpers/public_cache_queue.php';
require_once dirname(__DIR__).'/cfg/helpers/url_helpers.php';
require_once dirname(__DIR__).'/cfg/helpers/hooks.php';

$tmp = sys_get_temp_dir().'/jy-cache-test-'.bin2hex(random_bytes(8));
mkdir($tmp,0700);
$checks = 0;
function checkCache(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
    ++$GLOBALS['checks'];
}

try {
    $s = new PublicCacheStore($tmp);
    $events = [];
    add_action('public_cache_invalidated', static function (array $event) use ($s, &$events) {
        $lock = $s->lock('state', LOCK_SH|LOCK_NB);
        if (!$lock) throw new RuntimeException('Notification inside cache lock');
        $current = $s->json('config');
        if ($event['generation']!==$current['epoch'].':'.$current['revision']) throw new RuntimeException('Generation not published');
        $events[] = $event;
    });
    $origin = 'https://example.test';
    $reserved = ['/control/','/sign-in/','/join/'];
    $server = ['HTTPS'=>'on','HTTP_HOST'=>'example.test','REQUEST_METHOD'=>'GET','REQUEST_URI'=>'/news/'];
    checkCache(!PublicPageCache::eligible($s->json('config'),$server),'Disabled by default');
    $s->configure(['enabled'=>true,'duration'=>2,'unit'=>'weeks','grace'=>1,'exclude'=>['/account/'],'limit'=>2],$origin,$reserved);
    $c = $s->json('config');
    checkCache(count($events)===1 && $events[0]['reason']==='configuration' && $events[0]['all'],'Configuration notifies after publication');
    checkCache(PublicPageCache::eligible($c,$server),'Anonymous request');
    checkCache(PublicPageCache::eligible($c,['REQUEST_METHOD'=>'HEAD']+$server),'HEAD');
    foreach (['/control/','/control/nested/','/sign-in/','/join/','/private/file/','/account/profile/',
        '/a//b/','/../','//example.test/','/news/?preview=1','/news/%2f/','/news/index.php','/a\\b/'] as $path) {
        checkCache(!PublicPageCache::eligible($c,['REQUEST_URI'=>$path]+$server),'Excluded path '.$path);
    }
    foreach (['HTTP_HOST'=>'other.test','REQUEST_METHOD'=>'POST','HTTPS'=>'off','QUERY_STRING'=>'s=test',
        'HTTP_COOKIE'=>'theme=dark','HTTP_AUTHORIZATION'=>'test','PHP_AUTH_USER'=>'user','HTTP_X_REQUESTED_WITH'=>'XMLHttpRequest',
        'HTTP_X_FORWARDED_HOST'=>'other.test','HTTP_X_FORWARDED_PROTO'=>'http','HTTP_RANGE'=>'bytes=1-3'] as $k=>$value) {
        checkCache(!PublicPageCache::eligible($c,[$k=>$value]+$server),'Bypass '.$k);
    }
    $html='<!doctype html><html><body><form method="get"></form></body></html>';
    checkCache(PublicPageCache::safeHtml($html,['Content-Type: text/html; charset=UTF-8']),'GET search form');
    foreach (['Set-Cookie: test=1','Cache-Control: private','Cache-Control: no-store','Vary: Cookie','Content-Type: application/json','Location: /other/'] as $header) {
        checkCache(!PublicPageCache::safeHtml($html,[$header]),'Unsafe response header '.$header);
    }
    foreach (['csrf_token','<form method="post">','<form>','<form method="post" data-method="get">',
        '<button formmethod="post">','<input type=password>','/private/file/','<script nonce="abc">'] as $token) {
        checkCache(!PublicPageCache::safeHtml(str_replace('<body>','<body>'.$token,$html),[]),'Personalized content '.$token);
    }
    checkCache(!PublicPageCache::safeHtml(substr($html,0,-10),[]),'Incomplete render');
    $record = ['path'=>'/news/','scope'=>'article','tags'=>['post:1','menu:main']];
    checkCache($s->publish($c,$record,$html),'Initial publication');
    $m = $s->lookup($c,'/news/',time());
    checkCache($m['html']===$html && $m['expires']-$m['generated']===14*86400,'Lifetime and body');
    checkCache($s->lookup($c,'/news/',$m['expires'])!==null && $s->lookup($c,'/news/',$m['until'])===null,'Grace boundary');
    $s->invalidate(['post:2']);
    checkCache(count($events)===2 && !$events[1]['all'] && $events[1]['tags']===['post:2'],'Targeted invalidation notifies only on revocation');
    $next = $s->json('config');
    checkCache($s->lookup($next,'/news/',time())!==null,'Unrelated item stays warm');
    checkCache(!$s->publish($c,$record,'late'),'Renderer cannot publish across mutation');
    $writer = $s->lock('writers',LOCK_SH);
    checkCache(!$s->publish($next,$record,'during transaction'),'No publication during uncommitted write');
    fclose($writer);
    $s->invalidate(['menu:main']);
    $c = $s->json('config');
    checkCache(!$s->lookup($c,'/news/',time()) && !$s->lookup($c,'/news/',$m['expires']+10),'No stale fallback after revocation');
    checkCache($s->publish($c,$record,$html) && $s->publish($c,['path'=>'/id/news/']+$record,'translated'),'Independent localized pages');
    checkCache(!$s->publish($c,['path'=>'/third/']+$record,'full'),'Entry limit');
    $key=hash('sha256','/news/');
    $base=$s->dir.'/'.substr($key,0,2).'/'.$key;
    file_put_contents($base.'.html','corrupt');
    checkCache($s->lookup($c,'/news/',time())===null,'Digest mismatch');
    unlink($base.'.html');
    file_put_contents($tmp.'/other',$html);
    symlink($tmp.'/other',$base.'.html');
    checkCache($s->lookup($c,'/news/',time())===null,'Never serve a symlink');
    $s->invalidate();
    checkCache(end($events)['all'] && end($events)['tags']===[] && end($events)['reason']==='invalidation','Global purge notification');
    $c=$s->json('config');
    checkCache($s->collect($c)['count']===0 && file_get_contents($tmp.'/other')===$html,'Purge stays in cache tree');
    file_put_contents($base.'.html','incomplete');
    $s->collect($c);
    checkCache(!file_exists($base.'.html'),'GC reclaims orphaned body');
    $broken=$c;
    unset($broken['tags']);
    $s->save('config',$broken);
    $rejected=false;
    try { $s->json('config'); } catch (RuntimeException $e) { $rejected=true; }
    checkCache($rejected,'Never serve when the revocation ledger is missing');
    $s->save('config',$c);
    $r = PublicPageCache::$request = new PublicPageCache($s,$c,'/news/');
    jy_cache_content(['id'=>1,'status'=>'published','meta'=>'{"cache_disabled":true}']);
    checkCache($r->disabled,'Explicit opt-out');
    $r = PublicPageCache::$request = new PublicPageCache($s,$c,'/news/');
    jy_cache_content(['id'=>1,'status'=>'private']);
    checkCache($r->disabled,'Private content veto');
    $r = PublicPageCache::$request = new PublicPageCache($s,$c,'/news/');
    jy_cache_limit_ttl(60); jy_cache_limit_ttl(300);
    checkCache($r->ttl===60,'Extensions cannot relax another deadline');
    $s->counters('HIT'); $s->counters('MISS');
    checkCache($s->counters()===['HIT'=>1,'MISS'=>1,'STALE'=>0,'BYPASS'=>0],'Aggregate counters');
    $queue = new PublicCacheQueue($s,new class extends PDO { public function __construct() {} });
    $queue->schedule('warm');
    checkCache($s->json('queue')['stage']==='roots','Enqueuing does not hydrate the site');
    $rejected=false;
    try { $queue->run('https://other.test'); } catch (RuntimeException $e) { $rejected=true; }
    checkCache($rejected,'Worker origin pin');
    $queue->schedule('clear');
    checkCache(!$s->json('queue'),'Queue cancellation');
    foreach ([['grace'=>-1],['duration'=>11,'unit'=>'years'],['unit'=>'seconds'],['batch'=>101],['scopes'=>['login']],['exclude'=>['//host/']]] as $bad) {
        $rejected=false;
        try { PublicCacheStore::options($bad); } catch (InvalidArgumentException $e) { $rejected=true; }
        checkCache($rejected,'Invalid configuration');
    }
    echo "Public cache: $checks checks passed.\n";
} finally {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp,FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        if ($f->isLink() || $f->isFile()) unlink($f->getPathname()); else rmdir($f->getPathname());
    }
    rmdir($tmp);
}

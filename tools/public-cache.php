<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
$cmd = $argv[1]??'status';
if (!in_array($cmd,['status','purge','warm','expired','run','gc','stop'],true) || ($cmd==='run' && !isset($argv[2]))) {
    fwrite(STDERR,"Usage: php tools/public-cache.php status|purge|warm|expired|gc|stop|run https://your-site.example\n");
    exit(2);
}
$root = dirname(__DIR__);
define('BACKEND_PATH',getenv('BACKEND_PATH') ?: $root.'/cfg');
if (is_file(BACKEND_PATH.'/.env')) {
    require_once BACKEND_PATH.'/env.php';
    load_env(BACKEND_PATH.'/.env');
}
require_once BACKEND_PATH.'/helpers/public_cache.php';
require_once BACKEND_PATH.'/helpers/public_cache_queue.php';
try {
    $store = new PublicCacheStore(BACKEND_PATH);
    if ($cmd==='purge') { $store->invalidate(); $store->locked(LOCK_EX,fn()=>$store->save('queue',[])); }
    if (in_array($cmd,['gc','purge'],true)) $store->locked(LOCK_EX,fn()=>$store->collect($store->json('config')));
    if (in_array($cmd,['warm','expired','run','stop'],true)) {
        require $root.'/app/bootstrap_core.php';
        theme_lifecycle_reader_start();
        require $root.'/plugins/index.php';
        plugin_load_active();
        theme_load_active_entrypoint($pdo);
        $queue = new PublicCacheQueue($store,$pdo);
        if ($cmd==='run') {
            $queue->run($argv[2]);
            $store->sweep();
        }
        else {
            $action = $cmd === 'stop' ? 'clear' : $cmd;
            $before = audit_cache_state($store, $action);
            $queue->schedule($action);
            audit_cache_published($pdo, null, $store, $action, $before);
        }
    }
    $job = $store->json('queue');
    echo json_encode(['enabled'=>$store->json('config')['enabled']??false,'usage'=>$store->json('usage'),
        'counters'=>$store->counters(),'pending'=>count($job['paths']??[]),'job'=>array_diff_key($job,['paths'=>1,'id'=>1])],JSON_THROW_ON_ERROR),"\n";
} catch (Throwable $e) {
    fwrite(STDERR,"Cache operation failed. Check permissions, site origin and worker status.\n"); exit(1);
}

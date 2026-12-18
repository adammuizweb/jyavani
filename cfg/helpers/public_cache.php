<?php
declare(strict_types=1);
require_once __DIR__.'/public_cache_store.php';

/** No plugin callbacks or database lookups are allowed on the early read path. */
final class PublicPageCache
{
    public static ?self $request = null;
    public array $tags = [];
    public ?string $scope = null;
    public bool $disabled = false;
    public ?int $ttl = null;
    private array $fragments = [];
    private $renderLock;
    private ?int $level = null;
    private bool $expired = false;
    private bool $published = false;
    private const CONTEXT = ['home'=>'home','single.post'=>'article','single.page'=>'page','theme'=>'theme',
        'list.post'=>'collection','list.page'=>'collection','list.category'=>'category','index.category'=>'category',
        'archive'=>'archive','authors'=>'author','posts'=>'author'];

    public function __construct(public readonly PublicCacheStore $store, public readonly array $config,
        public readonly string $path) {}

    public static function eligible(array $c, array $s): bool
    {
        if (($c['enabled']??false)!==true || !in_array($s['REQUEST_METHOD']??'', ['GET','HEAD'],true)) return false;
        $path = $s['REQUEST_URI']??'';
        if (!PublicCacheStore::validPath($path) || ($s['QUERY_STRING']??'')!==''
            || str_contains(strtolower($s['HTTP_CACHE_CONTROL']??''),'no-store')) return false;
        foreach (['HTTP_COOKIE','HTTP_AUTHORIZATION','REDIRECT_HTTP_AUTHORIZATION','PHP_AUTH_USER','REMOTE_USER',
            'HTTP_X_REQUESTED_WITH','HTTP_X_HTTP_METHOD_OVERRIDE','HTTP_X_ORIGINAL_URL','HTTP_X_REWRITE_URL',
            'HTTP_X_FORWARDED_HOST','HTTP_FORWARDED','HTTP_TRANSFER_ENCODING','CONTENT_LENGTH','HTTP_RANGE'] as $key) {
            if (isset($s[$key]) && $s[$key]!=='' && !($key==='CONTENT_LENGTH' && (string)$s[$key]==='0')) return false;
        }
        $https = !in_array(strtolower((string)($s['HTTPS']??'')),['','off','0'],true);
        $origin = ($https?'https://':'http://').strtolower((string)($s['HTTP_HOST']??''));
        if ($origin!==($c['origin']??null) || !is_array($c['reserved']??null)) return false;
        if (isset($s['HTTP_X_FORWARDED_PROTO']) && $s['HTTP_X_FORWARDED_PROTO']!==($https?'https':'http')) return false;
        foreach (array_merge(['/private/','/static/','/pondasi/','/api/'],$c['reserved'],$c['exclude']) as $prefix) {
            if (str_starts_with(strtolower($path),strtolower($prefix))) return false;
        }
        return true;
    }

    public static function begin(): void
    {
        if (PHP_SAPI==='cli' || !defined('JY_PUBLIC_REQUEST') || defined('UPDATE_PROCESS_CONTROL_REQUEST')
            || defined('JY_ARCHIVE_ASSET_CHECK') || !defined('BACKEND_PATH') || app_debug_enabled()
            || !is_file(BACKEND_PATH.'/var/public-cache/config.json') || !empty($_COOKIE) || $_GET || $_POST
            || session_status()===PHP_SESSION_ACTIVE || headers_sent() || ob_get_length()
            || jy_dev_lock_enabled_value(jy_dev_lock_environment_value('DEV_LOCK_ENABLED'))!==false
            || jy_dev_lock_enabled_value(jy_dev_lock_environment_value('ARCHIVE_MODE_ENABLED'))!==false) return;
        try {
            $store = new PublicCacheStore(BACKEND_PATH);
            $c = $store->json('config');
            if (!self::eligible($c,$_SERVER)) return;
            // Share the normal lifecycle lock, even on a hit. It precedes cache locks.
            require_once __DIR__.'/theme_helper.php';
            theme_lifecycle_reader_start();
            $r = new self($store,$c,$_SERVER['REQUEST_URI']);
            if ($r->serve(false)) exit;
            $name = 'render-'.substr(hash('sha256',$r->path),0,3);
            $r->renderLock = $store->lock($name, LOCK_EX|LOCK_NB);
            if (!$r->renderLock) {
                if ($r->serve(true)) exit;
                // A cold concurrent request waits briefly for the first renderer.
                for ($i=0; $i<20 && !$r->renderLock; ++$i) {
                    usleep(25000);
                    $r->renderLock = $store->lock($name, LOCK_EX|LOCK_NB);
                }
            }
            if ($r->renderLock && $r->serve(false)) exit;
            $gate = $store->lock('writers',LOCK_EX|LOCK_NB);
            if (!$gate || !$r->renderLock || $c!==$store->json('config')) $r->disabled = true;
            self::$request = $r;
            if ($r->expired && !$r->disabled) register_shutdown_function([$r, 'retireExpired']);
            header('X-Jyavani-Cache: BYPASS');
        } catch (Throwable $e) { self::$request = null; error_log('[public-cache] Read unavailable'); }
    }

    private function metric(string $event): void
    {
        try { $this->store->counters($event); } catch (Throwable $e) { /* statistics are best effort */ }
        if (!headers_sent()) header('X-Jyavani-Cache: '.$event);
    }

    private function serve(bool $allowExpired): bool
    {
        return $this->store->locked(LOCK_SH, function () use ($allowExpired) {
            $c = $this->store->json('config');
            if (!self::eligible($c,$_SERVER) || $c!==$this->config) return false;
            $now = time();
            $m = $this->store->lookup($c,$this->path,$now);
            if (!$m || ($m['release']??null)!==self::release()) return false;
            $stale = $m['expires'] <= $now;
            if ($stale && !$allowExpired) { $this->expired = true; return false; }
            $status = $stale ? 'STALE' : 'HIT';
            if ($m['scope']==='media') {
                require_once __DIR__.'/asset_lifecycle.php';
                require_once __DIR__.'/media_helpers.php';
                $row = $m['media']??[];
                if (!is_array($row) || !($d=media_public_file_descriptor($row)) || $d['etag']!==($m['etag']??null)) return false;
                $this->metric($status);
                return media_serve_public_file($row);
            }
            $this->metric($status);
            header('Content-Type: text/html; charset=utf-8');
            header('Cache-Control: private, no-store');
            foreach ($m['headers']??[] as $line) {
                if (is_string($line) && preg_match('/\A(?:X-Robots-Tag|Content-Language|Link): [^\r\n]+\z/i',$line)) header($line,false);
            }
            if ($_SERVER['REQUEST_METHOD']==='GET') echo $m['html'];
            return true;
        });
    }

    private static function release(): string
    {
        $root = dirname(__DIR__,2);
        $bits = [getenv('SITE_HEALTH_DEPLOYMENT_SOURCE_REVISION'),getenv('APP_SITE_URL'),PUBLIC_PATH];
        foreach ([$root.'/VERSION',BACKEND_PATH.'/var/plugins-disabled.json',BACKEND_PATH.'/var/site-access.json'] as $path) {
            $bits[] = is_file($path) ? hash_file('sha256',$path) : '';
        }
        return hash('sha256',implode("\0",$bits));
    }

    public function offline(): never
    {
        $this->expired = false;
        try { if ($this->serve(true)) exit; } catch (Throwable $e) { /* unavailable */ }
        http_response_code(503);
        header('Cache-Control: no-store');
        header('Retry-After: 60');
        if ($_SERVER['REQUEST_METHOD']!=='HEAD') echo 'Service temporarily unavailable. Please try again shortly.';
        exit;
    }

    /** A resolved redirect, deletion or newly dynamic page must not resurface
     * during a later outage. A failed DB connection never reaches this path. */
    public function retireExpired(): void
    {
        if (!$this->expired || $this->published || http_response_code()>=500 || $_SERVER['REQUEST_METHOD']!=='GET') return;
        try { $this->store->forget($this->path, $this->config); }
        catch (Throwable $e) { error_log('[public-cache] Failed to retire expired page'); }
    }

    public function permit(PDO $pdo): bool
    {
        if ($this->disabled || !empty($GLOBALS['_plugin_load_diagnostics']) || !empty($GLOBALS['_plugin_requirement_diagnostics']) || !empty($GLOBALS['__jy_theme_entrypoint_errors'])
            || app_site_origin($pdo)!==$this->config['origin'] || !empty($_SESSION['user_id']) || session_status()===PHP_SESSION_ACTIVE) return false;
        if ($this->config['reserved']!==jy_cache_reserved($pdo)) return false;
        $unreviewed = jy_cache_unreviewed($pdo);
        if (array_diff($unreviewed,$this->config['reviewed'])) return false;
        return apply_filters('public_cache_allowed',true,$this->path,$pdo)===true && !$this->disabled;
    }

    public function startLayout(string $context, PDO $pdo): void
    {
        $scope = self::CONTEXT[$context]??null;
        if (!$scope || !in_array($scope,$this->config['scopes'],true) || $_SERVER['REQUEST_METHOD']!=='GET'
            || $this->level!==null || headers_sent() || ob_get_length() || defined('DASHBOARD_CONTEXT')) return;
        if (in_array($scope,['article','page','theme'],true) && $scope!==$this->scope) return;
        try {
            if (!$this->permit($pdo)) { $this->metric('BYPASS'); return; }
        } catch (Throwable $error) { jy_cache_disable(); return; }
        $this->scope = $scope;
        if (!in_array($scope,['article','page'],true)) jy_cache_add_dependency('collection');
        ob_start();
        $this->level = ob_get_level();
    }

    public static function safeHtml(string $html, array $headers): bool
    {
        if (strlen($html)>PublicCacheStore::MAX_HTML || strncasecmp(ltrim($html),'<!doctype html>',15)!==0
            || strcasecmp(substr(rtrim($html),-7),'</html>')!==0) return false;
        foreach ($headers as $line) {
            if (preg_match('/^(?:Set-Cookie|Set-Cookie2|Vary|Location|WWW-Authenticate|Content-Disposition|Content-Encoding|Content-Range|Refresh|Pragma|Content-Security-Policy):/i',$line)
                || preg_match('/^Cache-Control:.*(?:private|no-cache|no-store|must-revalidate|max-age=0)/i',$line)
                || (stripos($line,'Content-Type:')===0 && !preg_match('~^Content-Type:\s*text/html(?:;|$)~i',$line))) return false;
        }
        return preg_match('~(?:csrf|\bnonce\s*=|/private/|<input\b[^>]*\stype\s*=\s*[\x22\x27]?(?:password|file)|<form\b(?![^>]*\smethod\s*=\s*[\x22\x27]?get\b)|\bformmethod\s*=\s*[\x22\x27]?post\b)~i',$html)===0;
    }

    public function fragment(string $live, string $placeholder): void
    {
        if ($live==='' || $placeholder==='' || count($this->fragments)>=20) { $this->disabled=true; return; }
        $this->fragments[$live]=$placeholder;
    }

    public function finish(): void
    {
        if (!$this->level || ob_get_level()!==$this->level) return;
        $html = ob_get_clean();
        $this->level = null;
        try {
            $headers = headers_list();
            // The visitor who triggered the render still receives the original
            // response. Only the disk copy is stripped of dynamic fragments.
            $shared = $this->fragments ? strtr($html,$this->fragments) : $html;
            if ($this->fragments && !headers_sent()) header('Cache-Control: private, no-store');
            if (!$this->disabled && !headers_sent() && http_response_code()===200 && session_status()!==PHP_SESSION_ACTIVE
                && self::safeHtml($shared,$headers)) {
                $saved = $this->store->publish($this->config, [
                    'path'=>$this->path,'scope'=>$this->scope,'tags'=>array_keys($this->tags),'ttl'=>$this->ttl,
                    'fragments'=>$this->fragments!==[],
                    'release'=>self::release(),'headers'=>array_values(preg_grep('/^(?:X-Robots-Tag|Content-Language|Link): /i',$headers)),
                ],$shared);
                $this->published = $saved;
                $this->metric($saved?'MISS':'BYPASS');
                if ($saved) header('Cache-Control: private, no-store');
            } else $this->metric('BYPASS');
        } catch (Throwable $e) { error_log('[public-cache] Could not store page'); }
        echo $html;
    }

    public function rememberMedia(PDO $pdo, array $row): void
    {
        try {
            if ($_SERVER['REQUEST_METHOD']!=='GET' || http_response_code()!==200 || headers_sent()
                || preg_grep('/^(?:Set-Cookie|Vary|Location|Cache-Control|Pragma):/i',headers_list())
                || !in_array('media',$this->config['scopes'],true) || !$this->permit($pdo) || !($d=media_public_file_descriptor($row))) return;
            $safe = array_intersect_key($row,array_flip(['visibility','storage_disk','access_scope','is_deleted','storage_path']));
            $ok = $this->store->publish($this->config,['path'=>$this->path,'scope'=>'media','release'=>self::release(),
                'tags'=>['media','media:'.(int)$row['id']],'media'=>$safe,'etag'=>$d['etag']],null);
            $this->published = $ok;
            $this->metric($ok?'MISS':'BYPASS');
        } catch (Throwable $e) { error_log('[public-cache] Could not store media mapping'); }
    }
}

function jy_cache_disable(): void
{
    if (PublicPageCache::$request) PublicPageCache::$request->disabled = true;
}

function jy_cache_reserved(PDO $pdo): array
{
    return array_map(static fn($p)=>'/'.trim($p,'/').'/',[get_admin_path($pdo),get_login_path($pdo),get_register_path($pdo)]);
}

function jy_cache_content(array $post): void
{
    if (!PublicPageCache::$request) return;
    if (($post['status']??'')!=='published' || !empty($post['is_deleted']) || empty($post['id'])) {
        jy_cache_disable();
        return;
    }
    $meta = $post['meta']??[];
    if (is_string($meta)) $meta=json_decode($meta,true);
    if (!empty($meta['cache_disabled'])) jy_cache_disable();
    jy_cache_add_dependency('post:'.(int)$post['id']);
}

function jy_cache_editor_control(array $post): void
{
    if (!defined('BACKEND_PATH') || !is_file(BACKEND_PATH.'/var/public-cache/config.json')) return;
    try {
        $store = new PublicCacheStore(BACKEND_PATH);
        if (empty($store->json('config')['enabled'])) return;
    } catch (Throwable $error) { return; }
    $meta = $post['meta']??[];
    if (is_string($meta)) $meta=json_decode($meta,true);
    echo '<input type="hidden" name="cache_policy_present" value="1">';
    echo '<label class="jy-cache-check"><input class="adam-choice" type="checkbox" name="cache_disabled" value="1"'
        .(!empty($meta['cache_disabled'])?' checked':'').'> '.h(__('Exclude this content from the public cache')).'</label>';
}

function jy_cache_editor_meta(array $meta, array $input): array
{
    if (($input['cache_policy_present']??null)==='1') {
        if (($input['cache_disabled']??null)==='1') $meta['cache_disabled']=true;
        else unset($meta['cache_disabled']);
    }
    return $meta;
}

function jy_cache_fragment(string $live, string $placeholder): void
{
    PublicPageCache::$request?->fragment($live,$placeholder);
}

/** Signed fragment handles expire on any purge or content mutation. This
 * also works for the live endpoint, which deliberately bypasses page reads. */
function jy_cache_fragment_generation(bool $rendering = true): ?string
{
    if ($rendering) {
        $request = PublicPageCache::$request;
        if (!$request || $request->disabled) return null;
        $c = $request->config;
    } else {
        if (!defined('BACKEND_PATH') || !is_file(BACKEND_PATH.'/var/public-cache/config.json')) return null;
        try { $c = (new PublicCacheStore(BACKEND_PATH))->json('config'); }
        catch (Throwable $error) { return null; }
    }
    return !empty($c['enabled']) ? $c['epoch'].':'.$c['revision'] : null;
}

function jy_cache_media_alias(PDO $pdo, array $row): void
{
    PublicPageCache::$request?->rememberMedia($pdo,$row);
}

function jy_cache_add_dependency(string $tag): void
{
    $r = PublicPageCache::$request;
    if (!$r) return;
    if (isset($r->tags[$tag])) return;
    if (!preg_match('/\A[a-z][a-z0-9:._-]{0,127}\z/i',$tag) || count($r->tags)>=128) { jy_cache_disable(); return; }
    $r->tags[$tag] = true;
}

function jy_cache_limit_ttl(int $seconds): void
{
    $r = PublicPageCache::$request;
    if (!$r) return;
    if ($seconds<1) { jy_cache_disable(); return; }
    $r->ttl = min($r->ttl??PHP_INT_MAX,$seconds);
}

function jy_cache_theme_key(string $folder): string
{
    if (!preg_match('/\A[a-z0-9][a-z0-9._-]*\z/i',$folder)) throw new InvalidArgumentException('theme');
    $manifest = read_theme_manifest(path_candidate(VIEWS_BASE,$folder,''));
    return 'theme:'.$folder.'@'.($manifest['version'] ?: 'unversioned');
}

function jy_cache_unreviewed(PDO $pdo): array
{
    $trusted = apply_filters('public_cache_compatible',[]);
    $components = [];
    $theme = get_active_theme_folder($pdo);
    foreach (array_unique([$theme,...get_relevant_theme_folders($pdo)]) as $folder) {
        if ($folder!=='default') $components[] = jy_cache_theme_key($folder);
    }
    foreach (plugins_active() as $name=>$manifest) {
        if (!in_array($name,(array)$trusted,true)) $components[] = 'plugin:'.$name.'@'.($manifest['version']??'');
    }
    if (is_file(BACKEND_PATH.'/site-router.php')) $components[] = 'site-router';
    return $components;
}

/** Call before the first write. Never permit an old render to repopulate after revocation. */
function jy_cache_invalidate(string ...$tags): void
{
    static $fence;
    if (!defined('BACKEND_PATH') || !is_file(BACKEND_PATH.'/var/public-cache/config.json')) return;
    $store = new PublicCacheStore(BACKEND_PATH);
    if (empty($store->json('config')['enabled'])) return;
    $fence ??= $store->lock('writers', LOCK_SH);
    jy_cache_disable();
    $store->invalidate($tags);
}

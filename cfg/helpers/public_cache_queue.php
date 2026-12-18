<?php
declare(strict_types=1);

/** Persist a cursor and one small page of work, never the entire site's URL list. */
final class PublicCacheQueue
{
    public function __construct(private PublicCacheStore $store, private PDO $pdo) {}

    public function schedule(string $mode, ?string $path = null): void
    {
        if (!in_array($mode,['warm','expired','clear','single'],true)) throw new InvalidArgumentException('mode');
        $this->store->locked(LOCK_EX, function () use ($mode,$path) {
            $c = $this->store->json('config');
            if (empty($c['enabled'])) throw new RuntimeException('Cache is off');
            $paths = [];
            if ($mode==='single') {
                if (!$path || !PublicCacheStore::validPath($path)) throw new InvalidArgumentException('path');
                $paths[] = $path;
            }
            $job = $mode==='clear' ? [] : [
                'id'=>bin2hex(random_bytes(12)), 'mode'=>$mode, 'paths'=>$paths,
                'stage'=>match ($mode) {'warm'=>'roots','expired'=>'expired',default=>'done'},
                'cursor'=>0, 'processed'=>0, 'skipped'=>0, 'failed'=>0,
            ];
            $this->store->save('queue',$job);
        });
    }

    private function discover(array &$job): array
    {
        $paths = [];
        $stage = $job['stage'];
        $cursor = (int)$job['cursor'];
        if ($stage==='roots') {
            $paths = ['/',get_posts_list_base($this->pdo),get_pages_list_base($this->pdo),get_category_index_permalink($this->pdo)];
            $job['stage']='posts';
        } elseif ($stage==='expired') {
            $c = $this->store->json('config');
            for ($i=0;$i<8 && $job['cursor']<256;$i++) {
                foreach ($this->store->inventory($job['cursor']++) as $m) {
                    if ($m && $m['expires']<=time() && PublicCacheStore::valid($c,$m)) $paths[]=$m['path'];
                }
                if (count($paths)>=$c['batch']) break;
            }
            if ($job['cursor']>=256) $job['stage']='done';
        } elseif (in_array($stage,['posts','categories','routes'],true)) {
            $query = match ($stage) {
                'posts'=>"SELECT id,slug,created_at,type,status,meta FROM posts WHERE id>? AND type IN ('article','page','theme') AND status='published' AND is_deleted=0",
                'categories'=>'SELECT id,slug,parent_id FROM categories WHERE id>? AND is_deleted=0',
                'routes'=>"SELECT r.id,r.path,r.locale FROM content_routes r JOIN posts p ON p.id=r.post_id WHERE r.id>? AND r.is_canonical=1 AND p.status='published' AND p.is_deleted=0",
            };
            $stmt = $this->pdo->prepare($query.' ORDER BY '.($stage==='routes'?'r.id':'id').' LIMIT 25');
            $stmt->execute([$cursor]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                $job['cursor']=(int)$row['id'];
                $paths[] = match ($stage) {
                    'posts'=>$row['type']==='page' ? get_page_permalink($row) : get_post_permalink($row),
                    'categories'=>get_category_permalink($this->pdo,$row),
                    'routes'=>content_route_public_path($row['path'],$row['locale']),
                };
            }
            $paths = apply_filters('public_cache_warm_paths',$paths,$stage,$rows,$this->pdo);
            if (count($rows)<25) {
                $job['stage']=['posts'=>'categories','categories'=>'routes','routes'=>'done'][$stage];
                $job['cursor']=0;
            }
        }
        if ($stage==='roots') $paths = apply_filters('public_cache_warm_paths',$paths,$stage,[],$this->pdo);
        return array_values(array_unique(array_filter((array)$paths, static fn($p)=>is_string($p) && PublicCacheStore::validPath($p))));
    }

    /** The operator pins the origin on the CLI. No HTTP client runs in the dashboard. */
    public function run(string $origin): array
    {
        $worker = $this->store->lock('worker', LOCK_EX|LOCK_NB);
        if (!$worker) throw new RuntimeException('Worker busy');
        $c = $this->store->json('config');
        if (empty($c['enabled']) || app_normalize_site_url($origin)!==$origin || $origin!==$c['origin']
            || app_site_origin($this->pdo)!==$origin || !function_exists('curl_init')) throw new RuntimeException('Check origin, cURL and cache settings');
        $job = $this->store->json('queue');
        if (!$job || ($job['stage']==='done' && !$job['paths'])) return $job;
        $started = microtime(true);
        $server = ['HTTP_HOST'=>explode('://',$origin,2)[1], 'HTTPS'=>str_starts_with($origin,'https:')?'on':'off','REQUEST_METHOD'=>'GET'];
        for ($i=0;$i<$c['batch'] && microtime(true)-$started<40;$i++) {
            if (!$job['paths']) {
                if ($job['stage']==='done') break;
                $job['paths']=$this->discover($job);
                if (!$job['paths']) break;
            }
            if ($this->store->json('config')!==$c) break;
            if (($this->store->json('queue')['id']??null)!==$job['id']) return [];
            $path = array_shift($job['paths']);
            if (!PublicPageCache::eligible($c,$server+['REQUEST_URI'=>$path])) { ++$job['skipped']; continue; }
            $curl = curl_init($origin.$path);
            $state = '';
            curl_setopt_array($curl,[CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTP|CURLPROTO_HTTPS,
                CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>10,CURLOPT_USERAGENT=>'Jyavani-Cache-Warmer',
                CURLOPT_WRITEFUNCTION=>static fn($ch,$chunk)=>strlen($chunk),
                CURLOPT_HEADERFUNCTION=>static function ($ch,$line) use (&$state) {
                    if (stripos($line,'X-Jyavani-Cache:')===0) $state=trim(explode(':',$line,2)[1]);
                    return strlen($line);
                }]);
            $ok = curl_exec($curl);
            $code = curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
            if (!$ok || $code>=500) {
                ++$job['failed'];
                $job['attempts'] = ($job['attempts']??0)+1;
                if ($job['attempts']<3) array_unshift($job['paths'],$path);
                else { ++$job['skipped']; $job['attempts']=0; }
                break;
            }
            $job['attempts']=0;
            if ($code===200 && in_array($state,['HIT','MISS'],true)) ++$job['processed'];
            else ++$job['skipped'];
            usleep(100000);
        }
        $this->store->locked(LOCK_EX,function () use ($job) {
            if (($this->store->json('queue')['id']??null)===$job['id']) $this->store->save('queue',$job);
        });
        return $job;
    }
}

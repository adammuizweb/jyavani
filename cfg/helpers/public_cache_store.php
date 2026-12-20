<?php
declare(strict_types=1);
require_once __DIR__ . '/runtime_storage.php';

/** Private, single-host storage. Files contain data only; never include them as PHP. */
final class PublicCacheStore
{
    public const UNITS = ['minutes'=>60, 'hours'=>3600, 'days'=>86400, 'weeks'=>604800, 'months'=>2592000, 'years'=>31536000];
    public const SCOPES = ['home','article','page','theme','collection','category','archive','author','media'];
    public const DEFAULTS = ['enabled'=>false, 'duration'=>24, 'unit'=>'hours', 'grace'=>7,
        'mb'=>1024, 'limit'=>10000, 'batch'=>10, 'scopes'=>self::SCOPES, 'exclude'=>[], 'reviewed'=>[]];
    public const MAX_HTML = 4194304;
    public readonly string $dir;

    public function __construct(string $backend)
    {
        $root = realpath($backend);
        if (!$root || is_link($backend) || is_link($root.'/var')) throw new RuntimeException('Unsafe runtime path');
        $this->dir = $root.'/var/public-cache';
        $this->directory($this->dir);
    }

    private function directory(string $dir): void
    {
        if (is_link($dir) || (is_dir($dir) && (realpath($dir) !== $dir || (fileperms($dir) & 0007)))
            || !runtime_private_directory($dir) || realpath($dir) !== $dir) {
            throw new RuntimeException('Cache needs a private runtime directory');
        }
    }

    public static function options(array $input): array
    {
        $c = array_intersect_key($input, self::DEFAULTS) + self::DEFAULTS;
        foreach (['duration'=>[1,5256000],'grace'=>[0,365],'mb'=>[1,65536],'limit'=>[1,500000],'batch'=>[1,100]] as $k=>[$min,$max]) {
            $c[$k] = filter_var($c[$k], FILTER_VALIDATE_INT, ['options'=>['min_range'=>$min,'max_range'=>$max]]);
            if ($c[$k] === false) throw new InvalidArgumentException($k);
        }
        if (!is_bool($c['enabled']) || !is_string($c['unit']) || !isset(self::UNITS[$c['unit']])
            || $c['duration'] * self::UNITS[$c['unit']] > 315360000) throw new InvalidArgumentException('duration');
        foreach (['scopes','exclude','reviewed'] as $k) {
            if (!is_array($c[$k]) || !array_is_list($c[$k]) || count($c[$k]) > 128) throw new InvalidArgumentException($k);
            foreach ($c[$k] as $v) if (!is_string($v) || strlen($v)>512) throw new InvalidArgumentException($k);
        }
        if (array_diff($c['scopes'], self::SCOPES)) throw new InvalidArgumentException('scope');
        foreach ($c['exclude'] as $path) if (!self::validPath($path)) throw new InvalidArgumentException('path');
        return $c;
    }

    public static function validPath(string $path): bool
    {
        return strlen($path)<=512 && preg_match('~\A/(?:[a-zA-Z0-9_-]+/)*\z~D', $path) === 1;
    }

    /** Only fixed lock names or a bounded set of hashed stripes are used. */
    public function lock(string $name, int $flags)
    {
        if (!preg_match('/\A[a-z0-9-]{1,32}\z/', $name)) throw new InvalidArgumentException('lock');
        $path = $this->dir.'/'.$name.'.lock';
        if (is_link($path)) throw new RuntimeException('Unsafe lock');
        $f = is_file($path) ? false : runtime_create_file($path, runtime_private_mode(0660));
        if (!$f && !is_link($path) && is_file($path)) $f = @fopen($path, 'r+b');
        if (!$f) throw new RuntimeException('Cannot open cache lock');
        $s = fstat($f);
        $named = @lstat($path);
        if (!$s || !$named || $s['ino'] !== $named['ino'] || $s['dev'] !== $named['dev']
            || !runtime_file_matches($s, $this->dir) || !function_exists('flock')) {
            fclose($f); throw new RuntimeException('Invalid cache lock');
        }
        if (flock($f, $flags)) return $f;
        fclose($f);
        if ($flags & LOCK_NB) return null;
        throw new RuntimeException('Cannot acquire cache lock');
    }

    public function locked(int $mode, callable $fn): mixed
    {
        $lock = $this->lock('state', $mode);
        try { return $fn(); } finally { fclose($lock); }
    }

    private function read(string $path, int $max): ?string
    {
        clearstatcache(true, $path);
        $s = @lstat($path);
        if (!$s || ($s['mode'] & 0170000)!==0100000 || $s['nlink']!==1 || $s['size']>$max || realpath($path)!==$path) return null;
        $raw = @file_get_contents($path, false, null, 0, $max+1);
        return is_string($raw) && strlen($raw)===$s['size'] ? $raw : null;
    }

    private function write(string $path, string $raw): void
    {
        $dir = dirname($path);
        $this->directory($dir);
        $tmp = $dir.'/.tmp-'.bin2hex(random_bytes(12));
        try {
            $f = runtime_create_file($tmp, runtime_private_mode(0660));
            if (!$f) throw new RuntimeException('Cannot stage cache file');
            try { $ok = @fwrite($f,$raw)===strlen($raw) && fflush($f); } finally { fclose($f); }
            if (!$ok || !@rename($tmp,$path)) {
                throw new RuntimeException('Cannot publish cache file');
            }
        } finally { if (is_file($tmp)) @unlink($tmp); }
    }

    public function json(string $name): array
    {
        if (!in_array($name,['config','queue','usage'],true)) throw new InvalidArgumentException('name');
        $raw = $this->read($this->dir.'/'.$name.'.json', 2097152);
        if ($raw===null) {
            if (@lstat($this->dir.'/'.$name.'.json')) throw new RuntimeException('Unreadable cache state');
            return [];
        }
        $data = json_decode($raw,true,10,JSON_THROW_ON_ERROR);
        if (!is_array($data)) throw new RuntimeException('Invalid cache state');
        if ($name==='config') {
            if (self::options($data)!==array_intersect_key($data,self::DEFAULTS)
                || !is_string($data['epoch']??null) || !preg_match('/\A[a-f0-9]{32}\z/',$data['epoch'])
                || !is_string($data['origin']??null) || !is_array($data['reserved']??null) || count($data['reserved'])!==3
                || !is_int($data['revision']??null) || $data['revision']<0 || !is_array($data['tags']??null)) {
                throw new RuntimeException('Invalid cache configuration');
            }
            foreach ($data['reserved'] as $prefix) {
                if (!is_string($prefix) || !str_starts_with($prefix,'/') || !str_ends_with($prefix,'/')) throw new RuntimeException('Invalid reserved path');
            }
            foreach ($data['tags'] as $revision) {
                if (!is_int($revision) || $revision<1 || $revision>$data['revision']) throw new RuntimeException('Invalid cache revision');
            }
        }
        return $data;
    }

    public function save(string $name, array $data): void
    {
        if (!in_array($name,['config','queue','usage'],true)) throw new InvalidArgumentException('name');
        $raw = json_encode($data, JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
        if (strlen($raw)>2097152) throw new RuntimeException('Cache state too large');
        $this->write($this->dir.'/'.$name.'.json',$raw);
    }

    public function configure(array $options, string $origin, array $reserved): void
    {
        $c = self::options($options);
        $c += ['origin'=>$origin, 'reserved'=>$reserved, 'epoch'=>bin2hex(random_bytes(16)), 'revision'=>0, 'tags'=>[]];
        $this->locked(LOCK_EX, function () use ($c) {
            $this->save('config',$c);
            $this->save('queue',[]);
            // Keep counting revoked files against the disk budget until GC.
            // This also prevents an overwrite from subtracting bytes twice.
        });
        $this->notifyInvalidation($c, [], 'configuration');
    }

    /** Notify already loaded observers outside the state lock, never during a hit. */
    private function notifyInvalidation(array $config, array $tags, string $reason): void
    {
        static $notifying = false;
        if ($notifying || !function_exists('do_action_isolated')) return;
        $notifying = true;
        try {
            $errors = do_action_isolated('public_cache_invalidated', [
                'schema'=>1, 'reason'=>$reason, 'all'=>!$tags, 'tags'=>array_values(array_unique($tags)),
                'enabled'=>$config['enabled'], 'generation'=>$config['epoch'].':'.$config['revision'],
            ]);
            if ($errors) error_log('[public-cache] Invalidation observer failed');
        } finally {
            $notifying = false;
        }
    }

    /** Invalidation is O(number of changed tags). Never allow stale across a fence. */
    public function invalidate(array $tags = []): void
    {
        $event = $this->locked(LOCK_EX, function () use ($tags) {
            $c = $this->json('config');
            if (empty($c['enabled'])) return;
            ++$c['revision'];
            foreach ($tags as $tag) {
                if (!is_string($tag) || !preg_match('/\A[a-z0-9][a-z0-9:._-]{0,127}\z/i',$tag)) throw new InvalidArgumentException('tag');
                $c['tags'][$tag] = $c['revision'];
            }
            if (!$tags || count($c['tags'])>512) {
                $c['epoch'] = bin2hex(random_bytes(16));
                $c['tags'] = [];
                $tags = [];
            }
            $this->save('config',$c);
            return [$c,$tags];
        });
        if ($event) $this->notifyInvalidation($event[0], $event[1], 'invalidation');
    }

    private function base(string $path): string
    {
        $key = hash('sha256',$path);
        return $this->dir.'/'.substr($key,0,2).'/'.$key;
    }

    private function meta(string $base): ?array
    {
        $raw = $this->read($base.'.json',32768);
        $m = $raw===null ? null : json_decode($raw,true,8);
        return is_array($m) && is_string($m['path']??null) && self::validPath($m['path']) && $this->base($m['path'])===$base
            && is_array($m['tags']??null) && array_is_list($m['tags']) && is_int($m['generated']??null)
            && is_int($m['expires']??null) && is_int($m['until']??null) && $m['generated']<$m['expires'] && $m['expires']<=$m['until']
            && is_int($m['revision']??null) && is_string($m['scope']??null) ? $m : null;
    }

    public static function valid(array $c, array $m): bool
    {
        if (empty($c['enabled']) || ($m['epoch']??null)!==$c['epoch'] || !in_array($m['scope'],$c['scopes'],true)) return false;
        if ($m['revision']<0 || $m['revision']>$c['revision']) return false;
        if (!empty($m['fragments']) && $m['revision']!==$c['revision']) return false;
        foreach ($m['tags'] as $tag) if (!is_string($tag) || ($c['tags'][$tag]??0)>$m['revision']) return false;
        return true;
    }

    /** Caller holds the state lock. A mismatched pair after a crash is a miss. */
    public function lookup(array $c, string $path, int $now): ?array
    {
        $base = $this->base($path);
        $m = $this->meta($base);
        if (!$m || !self::valid($c,$m) || $m['until'] <= $now) return null;
        if ($m['scope']==='media') return $m;
        $html = $this->read($base.'.html', self::MAX_HTML);
        if (!$html || hash('sha256',$html)!==($m['digest']??null)) return null;
        $m['html']=$html;
        return $m;
    }

    public function publish(array $snapshot, array $record, ?string $html): bool
    {
        if (!self::validPath($record['path']) || strlen($html??'')>self::MAX_HTML) return false;
        return $this->locked(LOCK_EX, function () use ($snapshot,$record,$html) {
            // Writers hold a shared fence from BEFORE mutation through commit/rollback.
            // Do not wait while holding state: this also prevents a lock-order cycle.
            $gate = $this->lock('writers', LOCK_EX|LOCK_NB);
            if (!$gate || $this->json('config')!==$snapshot) return false;
            $c = $snapshot;
            $base = $this->base($record['path']);
            $now = time();
            $expires = $now + min($record['ttl']??PHP_INT_MAX, $c['duration']*self::UNITS[$c['unit']]);
            $m = ['epoch'=>$c['epoch'],'revision'=>$c['revision'],'generated'=>$now,
                'expires'=>$expires,'until'=>$expires+86400*$c['grace'],'digest'=>hash('sha256',$html??'')]+$record;
            if (!self::valid($c,$m)) return false;
            $raw = json_encode($m,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
            if (strlen($raw)>32768) return false;
            $bytes = strlen($raw)+strlen($html??'');
            $usage = $this->json('usage') + ['bytes'=>0,'count'=>0];
            $old = $this->size($base);
            if ($usage['bytes']-$old+$bytes > $c['mb']*1048576 || (!$old && $usage['count'] >= $c['limit'])) return false;
            $usage['bytes'] += $bytes-$old;
            if (!$old) ++$usage['count'];
            $usage['last'] = $now;
            $this->save('usage',$usage);
            if ($html!==null) $this->write($base.'.html',$html);
            elseif (is_file($base.'.html')) @unlink($base.'.html');
            $this->write($base.'.json',$raw);
            return true;
        });
    }

    private function size(string $base): int
    {
        clearstatcache();
        return (int)@filesize($base.'.json')+(int)@filesize($base.'.html');
    }

    /** A worker reclaims one shard at a time without locking the site for a full scan. */
    public function sweep(): void
    {
        $this->locked(LOCK_EX, function () {
            $c = $this->json('config');
            $usage = $this->json('usage') + ['bytes'=>0,'count'=>0,'shard'=>0];
            $shard = (int)$usage['shard'];
            $usage['shard'] = ($shard+1)%256;
            foreach ($this->inventory($shard) as $base=>$m) {
                if ($m && self::valid($c,$m) && $m['until']>time()) continue;
                $bytes = $this->size($base);
                if (!@unlink($base.'.json') && file_exists($base.'.json')) continue;
                @unlink($base.'.html');
                $usage['bytes'] = max(0,$usage['bytes']-$bytes);
                $usage['count'] = max(0,$usage['count']-1);
            }
            $this->save('usage',$usage);
        });
    }

    public function forget(string $path, array $snapshot): void
    {
        $this->locked(LOCK_EX,function () use ($path,$snapshot) {
            if ($this->json('config')!==$snapshot) return;
            $base = $this->base($path);
            if (realpath(dirname($base))!==dirname($base)) return;
            $bytes = $this->size($base);
            if (!$bytes) return;
            if (!@unlink($base.'.json')) throw new RuntimeException('Could not remove cache record');
            @unlink($base.'.html');
            $usage = $this->json('usage');
            $usage['bytes'] = max(0,($usage['bytes']??0)-$bytes);
            $usage['count'] = max(0,($usage['count']??0)-1);
            $this->save('usage',$usage);
        });
    }

    /** Only maintenance and explicit admin requests scan the inventory. */
    public function inventory(?int $shard = null): Generator
    {
        $pattern = $shard===null ? '[a-f0-9][a-f0-9]' : sprintf('%02x',$shard);
        foreach (glob($this->dir.'/'.$pattern,GLOB_ONLYDIR) ?: [] as $dir) {
            if (realpath($dir)!==$dir) continue;
            foreach (glob($dir.'/*') ?: [] as $file) {
                if (!preg_match('/^[a-f0-9]{64}\.(json|html)$/D',basename($file))) continue;
                $base = substr($file,0,-5);
                // A crash between the two renames can leave a body without metadata.
                if (str_ends_with($file,'.html') && @lstat($base.'.json')) continue;
                yield $base => $this->meta($base);
            }
        }
    }

    public function collect(array $c): array
    {
        $now = time();
        $usage = ['bytes'=>0,'count'=>0,'expired'=>0,'last'=>0];
        foreach ($this->inventory() as $base=>$m) {
            if (!$m || !self::valid($c,$m) || $m['until'] <= $now || ($m['scope']!=='media' && !is_file($base.'.html'))) {
                @unlink($base.'.json'); @unlink($base.'.html');
                continue;
            }
            $usage['bytes'] += $this->size($base);
            ++$usage['count'];
            if ($m['expires'] <= $now) ++$usage['expired'];
            $usage['last'] = max($usage['last'],$m['generated']);
        }
        $this->save('usage',$usage);
        return $usage;
    }

    /** Fixed number of anonymous counter shards; no visitor IDs, URLs or DB writes. */
    public function counters(?string $event = null): array
    {
        $total = ['HIT'=>0,'MISS'=>0,'STALE'=>0,'BYPASS'=>0];
        foreach ($event===null ? range(0,15) : [getmypid()%16] as $i) {
            $f = $this->lock('stats-'.$i, $event===null ? LOCK_SH : LOCK_EX|LOCK_NB);
            if (!$f) continue;
            $values = json_decode(fread($f,1024),true);
            foreach ($total as $key=>$_) $total[$key] += (int)($values[$key]??0);
            if ($event!==null) {
                ++$total[$event]; rewind($f); ftruncate($f,0); fwrite($f,json_encode($total));
            }
            fclose($f);
        }
        return $total;
    }
}

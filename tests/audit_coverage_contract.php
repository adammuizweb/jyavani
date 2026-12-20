<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$matrix = file($root . '/docs/audit-coverage.md', FILE_IGNORE_NEW_LINES);
$paths = $events = $errors = [];
$counts = ['H' => 0, 'W' => 0, 'N' => 0];
$tests = ['B' => 0, 'M' => 0, 'R' => 0, 'S' => 0];
foreach ($matrix as $line) {
    if (!str_starts_with($line, '| ') || str_contains($line, 'Endpoints /')) continue;
    $columns = array_map('trim', explode('|', trim($line, '|')));
    if (count($columns) === 7) {
        [$resource, $owners, $operation, $keys, $baseline, $test, $note] = $columns;
        if (!isset($counts[$baseline], $tests[$test]) || in_array('', $columns, true)) {
            $errors[] = "Incomplete evidence for $resource: $operation";
            continue;
        }
        foreach (explode(' ', $keys) as $suffix) {
            $key = "$resource.$suffix";
            if (isset($events[$key]) || !preg_match('/^[a-z_]+\.[a-z_]+$/D', $key)) $errors[] = "Duplicate or invalid $key";
            $events[$key] = true;
            $counts[$baseline]++;
            $tests[$test]++;
        }
    } elseif (count($columns) === 2 && $columns[1] !== '') {
        [$owners] = $columns;
    } else {
        $errors[] = 'Malformed audit matrix row';
        continue;
    }
    foreach (explode(' ', $owners) as $owner) {
        $path = match (true) {
            str_starts_with($owner, '/') => substr($owner, 1),
            str_starts_with($owner, 'h:') => 'cfg/helpers/' . substr($owner, 2),
            default => 'dashboard/admin/' . $owner,
        } . '.php';
        if (!is_file("$root/$path")) $errors[] = "Stale audit mapping: $path";
        $paths[$path] = true;
    }
}

// Inspect Core-owned PHP, including new files in non-Git source copies. Never
// descend into installed extensions, generated runtime or uploaded assets.
$candidate = <<<'REGEX'
~\$_(?:POST|FILES)\b|php://input|\b(?:insert\s+(?:ignore\s+)?into|replace\s+into|delete\s+from|update\s+`?\w+`?\s+set|(?:create|drop|truncate|alter)\s+table)\b|\b(?:settings_set|file_put_contents|move_uploaded_file|rename|unlink|copy|mkdir|rmdir|fwrite|touch|chmod|beginTransaction|audit_mutation|audit_log_record|audit_row_changes|audit_editor_change|audit_published|asset_lifecycle_(?:restore|trash|purge))\s*\(~i
REGEX;
$literalAction = <<<'REGEX'
~\b(?:audit_mutation|audit_log_content_event)\s*\(\s*\$\w+\s*,\s*(?:(?:\$\w+|null)\s*,\s*)?'([a-z_]+)'\s*,\s*'([a-z_]+)'~
REGEX;
$files = array_merge(glob("$root/plugins/index.php"), glob("$root/public/*.php"));
$ignored = [];
if (is_dir("$root/.git") || is_file("$root/.git")) {
    $process = proc_open(['git', 'ls-files', '-z', '--ignored', '--others', '--exclude-standard', '--', 'tools/*.php'],
        [1 => ['pipe', 'w']], $pipes, $root);
    if (!$process) throw new RuntimeException('Unable to identify local tools.');
    $ignored = array_flip(explode("\0", stream_get_contents($pipes[1])));
    fclose($pipes[1]);
    if (proc_close($process) !== 0) throw new RuntimeException('Unable to identify local tools.');
}
foreach (['cfg', 'app', 'dashboard', 'tools', 'public/pondasi', 'public/views/themes/default', 'public/views/widget'] as $dir) {
    if (!is_dir("$root/$dir")) continue;
    $tree = new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator("$root/$dir", FilesystemIterator::SKIP_DOTS),
        static fn(SplFileInfo $entry): bool => !$entry->isLink() && !in_array($entry->getFilename(), ['var', 'node_modules', 'vendor'], true));
    foreach (new RecursiveIteratorIterator($tree) as $entry) {
        if ($entry->getExtension() === 'php') $files[] = $entry->getPathname();
    }
}
$candidates = 0;
foreach ($files as $file) {
    $path = substr($file, strlen($root) + 1);
    if (isset($ignored[$path]) || is_link($file)) continue;
    $php = '';
    foreach (token_get_all(file_get_contents($file)) as $token) {
        if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML], true)) continue;
        $php .= is_array($token) ? $token[1] : $token;
    }
    if (!preg_match($candidate, $php)) continue;
    $candidates++;
    if (!isset($paths[$path])) $errors[] = "Review mutation candidate: $path";
    if (preg_match_all($literalAction, $php, $calls, PREG_SET_ORDER)) {
        foreach ($calls as [, $resource, $suffix]) {
            if (!isset($events["$resource.$suffix"])) $errors[] = "Missing semantic action: $resource.$suffix ($path)";
        }
    }
    if (preg_match_all("/'event_key'\\s*=>\\s*'([a-z_]+\\.[a-z_]+)'(?!\\s*\\.)/", $php, $matches)) {
        foreach ($matches[1] as $key) {
            if (!isset($events[$key]) && $key !== 'dashboard.page_viewed') $errors[] = "Missing event: $key ($path)";
        }
    }
}
if (!$events || !$candidates) $errors[] = 'Empty audit coverage review';
foreach ($errors as $error) fwrite(STDERR, "FAIL $error\n");
echo count($events) . ' semantic actions, ' . $candidates . ' candidate files; ' . json_encode([$counts, $tests]) . "\n";
exit($errors ? 1 : 0);

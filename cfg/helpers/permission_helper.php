<?php
declare(strict_types=1);
require_once __DIR__ . '/runtime_storage.php';

function ensure_writable_runtime(): void
{
    $varDir = defined('BACKEND_PATH') ? rtrim(BACKEND_PATH, '/\\') . '/var' : null;
    if ($varDir === null || !is_dir($varDir) || is_link($varDir)) {
        return;
    }

    // Never recursively change modes of existing state, uploads or session files.
    if (!runtime_private_directory($varDir, false)) {
        error_log('[runtime-storage] Check private runtime directory permissions.');
        return;
    }

    $subDirs = [
        $varDir . '/terminal-tokens',
        $varDir . '/uploads',
        $varDir . '/plugin-backups',
        $varDir . '/theme-backups',
    ];
    foreach ($subDirs as $dir) {
        if (!is_dir($dir)) {
            continue;
        }
        if (!runtime_private_directory($dir, false)) error_log('[runtime-storage] Check runtime subdirectory permissions.');
    }
}

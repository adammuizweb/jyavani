<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/cfg/helpers/extension_release_manifest.php';

foreach (['plugin', 'theme'] as $type) {
    $canonical = 'https://jyavani.org/' . $type . '-store';
    $legacy = 'https://jyavani.com/' . $type . '-store/';
    if (extension_store_base_url($type, $legacy) !== $canonical
        || extension_store_base_url($type, $canonical) !== $canonical
        || extension_store_base_url($type, 'https://store.example/catalog/') !== 'https://store.example/catalog') {
        throw new RuntimeException('Unexpected Store selection for ' . $type);
    }
}

foreach ([
    ['plugin', '/plugin-store/static/example/icon.png'],
    ['plugin', '/plugin-store/static/example/logo%20dark.svg?v=1.2.3'],
    ['theme', '/theme-store/preview/42/0123456789abcdef/'],
    ['theme', '/theme-store/screenshot/example/'],
] as [$type, $path]) {
    foreach (['https://jyavani.org', 'https://jyavani.com'] as $origin) {
        if (extension_store_artwork_url($type, 'example', $origin . $path) !== 'https://jyavani.org' . $path) {
            throw new RuntimeException('Unexpected artwork URL for ' . $path);
        }
    }
}

foreach (['http://jyavani.com', 'https://jyavani.com.example', 'https://user@jyavani.org', 'https://jyavani.org:443'] as $origin) {
    if (extension_store_artwork_url('plugin', 'example', $origin . '/plugin-store/static/example/icon.svg') !== '') {
        throw new RuntimeException('Unexpected artwork origin');
    }
}
foreach (['/plugin-store/static/other/icon.png', '/plugin-store/static/example/nested%2Ficon.png',
          '/plugin-store/download/example/', '/theme-store/screenshot/other/', '/theme-store/preview/42/'] as $path) {
    foreach (['plugin', 'theme'] as $type) {
        if (extension_store_artwork_url($type, 'example', 'https://jyavani.org' . $path) !== '') {
            throw new RuntimeException('Unexpected artwork path: ' . $path);
        }
    }
}
if (extension_store_plugin_link('https://jyavani.com/plugin/example/') !== 'https://jyavani.org/plugin/example/'
    || extension_store_plugin_link('https://jyavani.com/services/') !== 'https://jyavani.com/services/') {
    throw new RuntimeException('Only official listing links should migrate');
}
echo "Store artwork and domain compatibility passed.\n";

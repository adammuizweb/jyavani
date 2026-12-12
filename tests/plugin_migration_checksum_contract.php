<?php
declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/cfg/helpers/migration_helper.php';

$fixture = tempnam(sys_get_temp_dir(), 'jy-migration-checksum-');
if (!is_string($fixture)) throw new RuntimeException('Unable to create checksum fixture.');

$failures = [];
$check = static function (bool $condition, string $message) use (&$failures): void {
    echo ($condition ? 'PASS' : 'FAIL') . ' ' . $message . PHP_EOL;
    if (!$condition) $failures[] = $message;
};
$file = static fn(string $path): array => [
    'path' => $path,
    'checksum' => (string)hash_file('sha256', $path),
];

try {
    $lf = "<?php\nreturn static function (): void {};\n";
    $crlf = str_replace("\n", "\r\n", $lf);
    file_put_contents($fixture, $lf);
    $lfFile = $file($fixture);
    $check(plugin_migration_checksum_matches_file(hash('sha256', $lf), $lfFile),
        'migration history accepts an exact checksum');
    $check(plugin_migration_checksum_matches_file(hash('sha256', $crlf), $lfFile),
        'migration history accepts an otherwise identical historical CRLF checkout');

    file_put_contents($fixture, $crlf);
    $crlfFile = $file($fixture);
    $check(plugin_migration_checksum_matches_file(hash('sha256', $lf), $crlfFile),
        'migration history accepts an otherwise identical historical LF checkout');

    file_put_contents($fixture, "<?php\r\nreturn 1;\n");
    $check(!plugin_migration_checksum_matches_file(hash('sha256', "<?php\nreturn 1;\n"), $file($fixture)),
        'mixed line endings cannot bypass immutable migration history');
    file_put_contents($fixture, "<?php\rreturn 1;\r");
    $check(!plugin_migration_checksum_matches_file(hash('sha256', "<?php\nreturn 1;\n"), $file($fixture)),
        'lone carriage returns cannot bypass immutable migration history');
    file_put_contents($fixture, "<?php\nreturn 2;\n");
    $check(!plugin_migration_checksum_matches_file(hash('sha256', "<?php\nreturn 1;\n"), $file($fixture)),
        'content changes remain rejected when line endings are canonical');
    $check(!plugin_migration_checksum_matches_file(str_repeat('A', 64), $file($fixture)),
        'malformed ledger checksums fail closed');

    $canonical = 'd44244dabc1c48552c28e3dd608f10127dd09f78b1f6c651a00375682a11df66';
    $historical = [
        '7adb9a762955c60ab314acbb221f51b24e4d9c9d1bb926080e742a273c59403d',
        'c825e16c4cbcdecf1b89d5ce7c652202d1a781a04f098da0724f5ee21a84b90d',
        '89298843a9423373a0a43e1eceee5b6848d7b3bb611756a0926f10e496a210eb',
        '35cebd797e1fc711989155fdcdb3b7486bdf1bd208b00fb14af39d22af0ee81b',
        '63b8e6e8de3c347b95817bc4a4e389c21b690363e9689ca1c05fb8d32e3fef66',
        '529e22f37f7517e14406b149cf15ad4f2a1cb2e99edfdac6b1303135408e32a6',
        '8abf68ee7a5716e6085f16f40625d10a9ddb5bd59e0c558fce980c8985c13c26',
        'a54e907405d1edcf2bc318814b33cb325e67d18757eb7edf2d7ba77903122704',
    ];
    $canonicalFile = ['path' => $fixture, 'checksum' => $canonical];
    $aliasesResolve = true;
    foreach ($historical as $checksum) {
        $aliasesResolve = $aliasesResolve
            && plugin_migration_checksum_alias_target('form-builder', '0005-remove-field-close-form-date.php', $checksum) === $canonical
            && plugin_migration_checksum_matches_history('form-builder', '0005-remove-field-close-form-date.php', $checksum, $canonicalFile);
    }
    $check($aliasesResolve, 'published Form Builder migration checksums resolve only to the canonical repair target');
    $check(plugin_migration_checksum_alias_target('other-plugin', '0005-remove-field-close-form-date.php', $historical[0]) === null
        && plugin_migration_checksum_alias_target('form-builder', '0005-other.php', $historical[0]) === null
        && plugin_migration_checksum_alias_target('form-builder', '0005-remove-field-close-form-date.php', str_repeat('0', 64)) === null
        && plugin_migration_checksum_alias_target('form-builder', '0005-remove-field-close-form-date.php', strtoupper($historical[0])) === null,
        'migration checksum aliases require the exact plugin, filename, and lowercase historical checksum');
    $check(!plugin_migration_checksum_matches_history('form-builder', '0005-remove-field-close-form-date.php', $historical[0], $file($fixture)),
        'an allowlisted historical checksum cannot bless noncanonical current migration content');
} finally {
    @unlink($fixture);
}

if ($failures !== []) {
    fwrite(STDERR, count($failures) . " plugin migration checksum checks failed.\n");
    exit(1);
}

echo "Plugin migration checksum contract passed.\n";

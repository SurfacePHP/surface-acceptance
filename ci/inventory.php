<?php
declare(strict_types=1);

require 'upstream/scripts/source-policy.php';
ensure(hash_file('sha256', 'sources.json') === '43702577384cd90f00b05e8a794583436182bc1c205889ce0c446389011b627a'
    && hash_file('sha256', 'baseline.json') === 'be12200de616bed67594cd7305b43d1f654e0f516d5418eaa9262f729064aea7',
    'Unexpected source or version manifest');
$expected = [];
foreach (readJson('sources.json')->components as $entry) {
    foreach ($entry->files as $path => $hash) {
        $expected["$entry->directory/$path"] = $hash;
    }
}
ensure(count($expected) === 505, 'Incomplete inventory');
$purchase = '.surface/dev-plugins/in-app-purchases/native/windows/lib.rs';
ensure($expected[$purchase] === '777564eb599d7a166a7be9f1795c8f9d32122c77260bd6c38dec3669d316ac25', 'Wrong Store baseline');
$expected[$purchase] = '13a1e574e6697327e8ac06e4a6fd9fad174eaf380664250162882297672358e7';
foreach (explode("\0", rtrim(shell_exec('git ls-files -z'), "\0")) as $file) {
    ensure(is_file($file) && !is_link($file), "Unexpected entry $file");
    if (str_starts_with($file, '.surface/')) {
        ensure(($expected[$file] ?? null) === hash_file('sha256', $file), "Different source: $file");
        unset($expected[$file]);
    }
    checkSourceName($file);
    checkSourceText($file, file_get_contents($file));
    if (str_ends_with($file, '.aar')) checkSourceZip($file);
}
ensure(!$expected, 'Missing source inputs');
echo "PASS 382 plugin sources and 123 test files\n";

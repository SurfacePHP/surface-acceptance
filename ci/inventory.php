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
foreach ([
    'fixture-http.php' => '38876312e7f79e27ca996e8c8cb2df288b0a29ffc4fe9d86534c185d672398c7',
    'media.php' => '850f55ae037827352cf11a6731caad293412f13a2464844840205160951b32a2',
    'providers.php' => 'b77f5b6b5eb9d44b68bd972bbced585a94407d54b4a7f7f053195998f429d0a4',
    'build-lab.php' => '53e5b9bfd2fc20f0e1f5fa0fd519bd6017c4731a92f7b864b108644d8742fec8',
    'test-probe.php' => 'dfc0ff1aac22ab3d07b7a6e760666166bd761512fb8d1f7c9c583ffb2823575d',
    'prepare-lab.php' => 'affc7ca100cabe0fbd9e6d86bc23d80c92b224204834fcb02cd5b82f2a76d95f',
    'acceptance.php' => '0867c29c7c5ac27b7572eb065e04866a8c11a89559effacf2a0c219ac979c3dd',
    'webauthn/source.php' => '946260a5bc4591f4756d2f8d3fac7b8d4b81df52e0990fa980bef4b7c9c2c932',
    'lab-preview.php' => '1c84ae77a900bb4a524499122931941ed4f4cf96018845f5620fc75ec41bd789',
    'preview-android.php' => '38f8a20a6b157227054275767e159742c2eed1075369d7082386064746d8b67d',
    'mobile-services.php' => '827a4c2c7b89c83150aea6047115043c03f9daa8c50d50025f2a8e40705d885a',
] as $name => $pin) {
    $expected[".surface/v1/private/$name"] = $pin;
}
$stable = 'ci/stable-files.sha256';
ensure(hash_file('sha256', $stable) === 'c384b1c5f7e36742b856e349879909709283f8f8dbfc8da099c1cb34ba551be0',
    'Wrong stable inputs');
$changes = file($stable, FILE_IGNORE_NEW_LINES);
ensure(count($changes) === 57, 'Incomplete stable inventory');
foreach ($changes as $change) {
    [$hash, $file] = explode('  ', $change, 2);
    ensure(isset($expected[$file]) && preg_match('/^[0-9a-f]{64}$/D', $hash), "Unknown change: $file");
    $expected[$file] = $hash;
}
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

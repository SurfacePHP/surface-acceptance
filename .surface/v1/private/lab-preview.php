<?php

declare(strict_types=1);

require_once __DIR__ . '/build-lab.php';
require_once ROOT . '/tests/android-pairing-suite.php';

function previewEvidence(string $work, string $dest, string $log, int $code, array &$report): void
{
    $token = trim(file_get_contents("$work/token"));
    ensure(preg_match('/^[a-zA-Z0-9_-]{43}$/D', $token) === 1, 'Invalid preview token');
    $log = str_replace($token, '[redacted]', $log);
    file_put_contents("$dest/test.log", $log);
    $report['exit'] = $code;
    $steps = ['0-store', '1-load', '2-incoming', '3-privacy', '4-panels', '5-media', '6-reject', '7-retry'];
    if ($code === 0) {
        $installed = readJson("$work/shots/installed.json");
        ensure($installed->apkSha256 === $report['apk'] && $installed->id === LAB_ID && $installed->versionPinned,
            'Wrong installed Lab launcher');
        $report['installed'] = $installed;
    }
    foreach (['ready', 'reloaded', 'reset', 'returned', ...$steps] as $step) {
        $shot = "$work/shots/$step.png";
        if (is_file($shot) && ($code === 0 || str_contains($log, '0-store verified'))) {
            ensure(!is_link($shot) && getimagesize($shot)[2] === IMAGETYPE_PNG && copy($shot, "$dest/$step.png"),
                'Invalid preview screenshot');
            $report['screens'][$step] = hash_file('sha256', "$dest/$step.png");
        }
    }
    ensure($code === 0 && count($report['screens']) === 12 && str_contains($log, 'retry and teardown passed')
        && array_all($steps, fn($step) => substr_count($log, "$step verified") === 1), 'Incomplete preview observations');
    $report['status'] = 'PASS';
}

if (realpath($argv[0]) !== __FILE__) {
    return;
}
umask(0077);
isolatedProbe();
interruptAcceptance();
ensure($argc === 5, 'Use CLI PROJECT BUILD OUTPUT');
[, $cli, $app, $dir, $out] = $argv;
$apk = "$dir/lab-dev.apk";
$manifest = readJson("$dir/results.json");
[$original] = labVersions($app, false);
[$packages] = labVersions("$dir/project", true);
$build = androidReceipt($apk, LAB_ID);
ensure($build->status === 'PASS' && $original == (array) $manifest->initial && $packages == (array) $manifest->packages
    && hash_file('sha256', $cli) === $manifest->sdkSha256
    && hash_file('sha256', __DIR__ . '/build-lab.php') === $manifest->runnerSha256
    && !is_link($out) && !file_exists($out) && realpath(dirname($out)) === dirname($out), 'Unexpected Lab preview inputs');
directory($out);
$entry = __DIR__ . '/runtime/preview/app.php';
$runner = __DIR__ . '/preview-android.php';
$report = ['platform' => php_uname(), 'command' => $argv, 'runner' => hash_file('sha256', __FILE__),
    'test' => hash_file('sha256', $runner), 'app' => hash_file('sha256', $entry), 'sdk' => $manifest->sdkSha256,
    'apk' => $build->apkSha256, 'packages' => $packages, 'status' => 'FAIL', 'screens' => []];
$work = temporary(sys_get_temp_dir(), 'surface-lab-preview-');
try {
    pairingPreview($cli, $work, "$dir/project", $entry, function ($settings) use ($work, $runner, $apk, $out, &$report) {
        $tests = realpath(ROOT . '/tests');
        // pairingPreview copies the entry, Composer manifest and vendor tree.
        // The Lab entry also uses the shared probe UI from this SDK revision.
        $helper = "$tests/runtime/operations.php";
        $dest = "$work/preview/operations.php";
        $report['helperSha256'] = hash_file('sha256', $helper);
        ensure(!file_exists($dest) && !is_link($dest) && copy($helper, $dest)
            && hash_file('sha256', $dest) === $report['helperSha256']
            && hash_file('sha256', "$work/preview/app.php") === $report['app']
            && is_file("$work/preview/vendor/autoload.php"), 'Incomplete preview project');
        $env = ['SURFACE_TESTS' => $tests, 'SURFACE_ANDROID_TEST_WORK' => "$work/emulator",
            'SURFACE_ANDROID_TEST_ARTIFACTS' => "$work/shots", 'SURFACE_ANDROID_EPHEMERAL' => '1'] + $settings + getenv();
        $cmd = ['argv' => ['bash', "$tests/run-android-emulator.sh", 'suite', PHP_BINARY, $runner, $apk], 'cwd' => $work];
        $text = captureAcceptance($cmd, $work, $env, 2100);
        if ($cmd['exit'] !== 0) {
            preg_match_all('/^[0-7]-[a-z]+ verified$/m', $text, $matches);
            $log = file_get_contents("$work/server.log");
            $markers = array_filter(['Fatal error', 'Uncaught', 'Failed opening required', 'Parse error',
                'Permission denied', 'worker exited', 'Address already in use'], fn($key) => stripos($log, $key) !== false);
            fwrite(STDERR, 'Preview FAIL steps=' . count($matches[0]) . ' server=' . implode(',', $markers) . "\n");
        }
        previewEvidence($work, $out, $text, $cmd['exit'], $report);
        return 0;
    });
} finally {
    removeTree($work);
    writeJson("$out/results.json", $report);
}
echo "PASS: Lab Dev Client, installed APK, eight preview actions, reload and teardown\n";

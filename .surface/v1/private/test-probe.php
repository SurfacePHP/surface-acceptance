<?php

declare(strict_types=1);

require __DIR__ . '/acceptance.php';
require __DIR__ . '/lab-preview.php';
require __DIR__ . '/build-native.php';
require_once ROOT . '/tests/support.php';

umask(0077);
isolatedProbe();
ensure($argc === 2, 'Supply a supplemental catalog');
$base = realpath($argv[1]);
$work = workspace('probe-test');
$cli = "$work/surface";
file_put_contents($cli, "#!/bin/sh\nexit 99\n");
chmod($cli, 0700);
$version = readJson(ROOT . '/scripts/component-versions.json')->sdk;
file_put_contents("$work/sdk-version", $version);
if (getenv('V1_RC') === 'integration') {
    $revision = trim(output(['git', '--no-replace-objects', 'rev-parse', 'HEAD'], ROOT));
    $marker = "$work/integration-commit";
    rejectProbe(fn() => probeInputs($cli, $base), 'Missing integration identity');
    file_put_contents($marker, str_repeat('a', 40) . "\n");
    rejectProbe(fn() => probeInputs($cli, $base), 'Different private rehearsal');
    file_put_contents($marker, "$revision\n");
    $pins = readJson(dirname($base) . '/versions.json');
    directory("$work/catalog");
    copy("$base/catalog.json", "$work/catalog/catalog.json");
    foreach (['distributable' => true, 'channel' => 'prerelease', 'catalogSha256' => str_repeat('b', 64)] as $key => $value) {
        writeJson("$work/versions.json", [$key => $value] + (array) $pins);
        rejectProbe(fn() => probeInputs($cli, "$work/catalog"), 'Different private rehearsal');
    }
    $pins->source->tree = str_repeat('a', 40);
    writeJson("$work/versions.json", $pins);
    rejectProbe(fn() => probeInputs($cli, "$work/catalog"), 'Different Lab checkout');
    putenv('V1_RC=6');
    try {
        rejectProbe(fn() => probeInputs($cli, $base), 'Unexpected integration inputs');
    } finally {
        putenv('V1_RC=integration');
    }
    echo "PASS: rejected seven mismatched integration inputs\n";
}
if (in_array(getenv('V1_RC'), ['7', 'stable'], true)) {
    file_put_contents("$work/integration-commit", str_repeat('a', 40) . "\n");
    rejectProbe(fn() => probeInputs($cli, $base), 'Unexpected integration inputs');
    unlink("$work/integration-commit");
    directory("$work/catalog");
    copy("$base/catalog.json", "$work/catalog/catalog.json");
    rejectProbe(fn() => probeInputs($cli, "$work/catalog"), 'Different candidate rehearsal');
    $pins = readJson(dirname($base) . '/versions.json');
    foreach (['distributable' => true, 'sdk' => '1.0.0-rc.6', 'catalogSha256' => str_repeat('b', 64)] as $key => $value) {
        writeJson("$work/versions.json", [$key => $value] + (array) $pins);
        rejectProbe(fn() => probeInputs($cli, "$work/catalog"), 'Different candidate rehearsal');
    }
    foreach (['revision', 'tree'] as $key) {
        $pins = readJson(dirname($base) . '/versions.json');
        $pins->source->$key = str_repeat('a', 40);
        writeJson("$work/versions.json", $pins);
        rejectProbe(fn() => probeInputs($cli, "$work/catalog"), 'Different Lab checkout');
    }
    echo "PASS: rejected seven mismatched candidate inputs\n";
}
[$actual, $pins] = probeInputs($cli, $base);
$all = array_values(array_unique(array_merge(...array_values(PROBE_GROUPS))));
sort($all);
ensure($version === $actual && $all === array_keys($pins), 'Missing supplemental profile');
function rejectProbe(Closure $action, string $message): void
{
    try {
        $action();
    } catch (RuntimeException $error) {
        ensure(str_contains($error->getMessage(), $message), 'Unexpected failure: ' . $error->getMessage());
        return;
    }
    throw new LogicException("Unexpected success: $message");
}
$root = "$work/Пример";
directory("$root/vendor/composer");
directory("$root/.surface/local/packages");
$rows = [];
$rate = new RcStream();
foreach ($all as $slug) {
    $entry = $pins[$slug];
    $name = "surfacephp/$slug";
    $file = "$slug-$entry->version.zip";
    ensure($rate->digest("$base/packages/$file") === $entry->sha256, 'Wrong archive');
    $to = "$root/.surface/local/packages/$file";
    ensure(copy("$base/packages/$file", $to), 'Cannot copy fixture');
    $zip = apkFile($to);
    foreach (rcZipMembers($zip, true) as $path => [$index]) {
        $target = "$root/vendor/$name/$path";
        directory(dirname($target));
        $data = $zip->getFromIndex($index);
        ensure(is_string($data) && file_put_contents($target, $data) === strlen($data), 'Short copy');
    }
    $zip->close();
    $rows[] = ['name' => $name, 'version' => $entry->version];
}
foreach (['composer.lock', 'vendor/composer/installed.json'] as $file) {
    writeJson("$root/$file", ['packages' => $rows]);
}
[$result] = probeInstallation($root, $all, $pins);
ensure(count($result['composer']) === 16 && count($result['packages']) === 16, 'Wrong fixture inventory');
file_put_contents("$root/vendor/surfacephp/sqlite/unexpected.txt", 'changed');
rejectProbe(fn() => probeInstallation($root, $all, $pins), 'Incorrect installed files: sqlite');
unlink("$root/vendor/surfacephp/sqlite/unexpected.txt");
file_put_contents("$root/.surface/local/packages/other.zip", 'changed');
rejectProbe(fn() => probeInstallation($root, $all, $pins), 'Unexpected mirror');
unlink("$root/.surface/local/packages/other.zip");
writeJson("$root/composer.lock", ['packages' => [...$rows, $rows[0]]]);
rejectProbe(fn() => probeInstallation($root, $all, $pins), 'Wrong package selection in composer.lock');
$args = ['test', $cli, $base, "$work/report", '--platform', 'windows', '--platform', 'ios', '--package', 'sqlite'];
rejectProbe(fn() => supplementalArgs([...$args, '--package', 'sqlite']), 'Duplicate value');
rejectProbe(fn() => supplementalArgs([...$args, '--platform', 'other']), 'Unsupported target');
rejectProbe(fn() => new SupplementalSuite($cli, $base, "$work/bad", $work, supplementalArgs([...$args, '--lab-only'])),
    'Lab requires');
$suite = new SupplementalSuite($cli, $base, "$work/report", $work, supplementalArgs($args));
ensure($suite->execute() === 1, 'Blocked suite returned success');
$report = readJson("$work/report/results.json");
ensure($report->cases->windows->status === 'BLOCKED' && !isset($report->counts->PASS)
    && count((array) $report->cases) === 2, 'Missing unavailable cases');
echo "PASS: 16 supplemental archive fixtures, 9 groups, altered installs, arguments and incomplete host coverage\n";
foreach (['linux' => 9, 'windows' => 11, 'macos' => 12] as $os => $count) {
    $plan = nativePlan("$root/vendor/surfacephp", $os);
    ensure(count($plan) === $count && count(array_unique(array_column($plan, 2))) === $count,
        "Incorrect $os library plan: " . count($plan));
    ensure(nativePlan("$root/vendor/surfacephp", $os, 'sqlite') === ['sqlite' => $plan['sqlite']], 'Failed single build selection');
    echo "PASS: $os plan for $count private libraries\n";
}

// Build the expected Lab registry from the same manifests as the caller.
$lab = [];
foreach ($all as $slug) {
    $lab[] = readJson("$root/vendor/surfacephp/$slug/composer.json");
}
foreach (readJson(ROOT . '/scripts/component-versions.json')->plugins as $slug => $pin) {
    $path = function_exists('publicPluginPath') ? publicPluginPath($slug) : "plugins/$slug";
    $manifest = readJson(ROOT . "/$path/composer.json");
    $manifest->version = $pin;
    $lab[] = $manifest;
}
foreach (labSources(readJson(ROOT . '/scripts/component-versions.json')->sdk) as $name => $file) {
    copy($file, "$root/$name");
}
$routes = labRoutes($version);
foreach ([3, 4, 5] as $prior) {
    ensure(labRoutes("1.0.0-rc.$prior") === LAB_ROUTES && count(LAB_ROUTES) === 8, 'Changed historical preview routes');
}
writeJson("$root/composer.json", ['extra' => ['surfacephp' => ['devClient' => $routes]]]);
writeJson("$root/vendor/composer/installed.json", ['packages' => $lab]);
[$full] = labVersions($root, false);
if (in_array(getenv('V1_RC'), ['6', '7', 'integration', 'stable'], true)) {
    $invalid = $routes;
    $invalid['audio_recorder'][] = 'start';
    writeJson("$root/composer.json", ['extra' => ['surfacephp' => ['devClient' => $invalid]]]);
    rejectProbe(fn() => labVersions($root, false), 'Unexpected Dev Client routes');
    writeJson("$root/composer.json", ['extra' => ['surfacephp' => ['devClient' => $routes]]]);
    foreach (['portable.php', 'catalog.php'] as $file) {
        rename("$root/$file", "$root/$file.bak");
        rejectProbe(fn() => labVersions($root, false), 'Stale Lab project');
        rename("$root/$file.bak", "$root/$file");
    }
}
$excluded = labExcluded(readJson(ROOT . '/scripts/component-versions.json')->sdk);
if ($excluded) {
    rejectProbe(fn() => labVersions($root, true), 'Wrong Lab dependencies');
} elseif (count($full) === 100) {
    foreach (array_keys(LAB_MISSING) as $name) {
        $partial = array_values(array_filter($lab, fn($entry) => $entry->name !== $name));
        writeJson("$root/vendor/composer/installed.json", ['packages' => $partial]);
        rejectProbe(fn() => labVersions($root, true), 'Wrong Lab dependencies');
    }
}
$mobile = array_values(array_filter($lab, fn($entry) => !isset($excluded[$entry->name])));
writeJson("$root/vendor/composer/installed.json", ['packages' => $mobile]);
[$versions, $entries] = labVersions($root, true);
[$registry, $perms] = labRegistry($entries);
$duplicate = array_find($entries, fn($entry) => isset($entry->extra->surfacephp->android));
rejectProbe(fn() => labRegistry([...$entries, $duplicate]), 'Duplicate Android bridge');
$dump = implode("\n", array_map(fn($name) => "uses-permission: name='$name'", $perms));
ensure(count(labPermissions($dump, $perms)) === count($perms), 'Wrong Android permission set');
rejectProbe(fn() => labPermissions('', $perms), 'Missing manifest permissions');
rejectProbe(fn() => labPermissions("$dump\nuses-permission: name='android.permission.READ_CONTACTS'", $perms),
    'Unexpected broad Android permission');
$prefix = 'assets/surface-app/app/';
labPayload([$prefix . 'dev.php'], true);
labPayload([$prefix . 'project/app.php'], false);
rejectProbe(fn() => labPayload([$prefix . 'dev.php'], false), 'Mixed Lab launchers');
rejectProbe(fn() => labPayload([$prefix . 'project/app.php'], true), 'Mixed Lab launchers');
labPayload(['assets/surface-app/cacert.crt'], true);
foreach ([true, false] as $dev) {
    labPayload(array_keys(LAB_STRIPE_CERTS), $dev, LAB_STRIPE_CERTS);
    foreach (LAB_STRIPE_CERTS as $path => $pin) {
        rejectProbe(fn() => labPayload([$path], $dev), 'Unsafe Lab payload');
        rejectProbe(fn() => labPayload([$path], $dev, [$path => str_repeat('0', 64)]), 'Unsafe Lab payload');
        rejectProbe(fn() => labPayload(["copy/$path"], $dev, ["copy/$path" => $pin]), 'Unsafe Lab payload');
    }
}
foreach (['assets/probe-ca.txt', 'assets/leaf.key', 'assets/surface-app/root.pem', 'res/raw/debug.p12',
    'assets/surface-app/root.crt', 'assets/surface-app/app/project/cacert.crt', 'res/raw/test.CER', 'assets/leaf.der'] as $file) {
    rejectProbe(fn() => labPayload([$file], true), 'Unsafe Lab payload');
    rejectProbe(fn() => labPayload([$file], false), 'Unsafe Lab payload');
}
foreach (['.env.local', 'google-services.json', 'a/file.jks', 'old-pair.txt', '.surface/lab/token'] as $file) {
    rejectProbe(fn() => labPayload([$prefix . "project/$file"], false), 'Unsafe Lab payload');
}
echo 'PASS: Lab ', count($full), ' full, ', count($versions), ' mobile, ', count($registry),
    " Android bridges; rejected duplicate, permissions and unsafe inputs\n";

$test = "$work/preview";
directory("$test/shots");
directory("$test/out");
$secret = str_repeat('z', 43);
file_put_contents("$test/token", $secret);
$log = "Token $secret\n";
$preview = ['apk' => str_repeat('a', 64), 'screens' => [], 'status' => 'FAIL'];
writeJson("$test/shots/installed.json", ['id' => LAB_ID, 'apkSha256' => $preview['apk'], 'versionPinned' => true]);
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true);
foreach (['ready', 'reloaded', 'reset', 'returned', '0-store', '1-load', '2-incoming', '3-privacy', '4-panels',
    '5-media', '6-reject', '7-retry'] as $step) {
    file_put_contents("$test/shots/$step.png", $png);
    if (str_contains($step, '-')) {
        $log .= "$step verified\n";
    }
}
$log .= "retry and teardown passed\n";
rejectProbe(fn() => previewEvidence($test, "$test/out", $log, 1, $preview), 'Incomplete preview observations');
rejectProbe(fn() => previewEvidence($test, "$test/out", "$log\n3-privacy verified", 0, $preview), 'Incomplete preview observations');
previewEvidence($test, "$test/out", $log, 0, $preview);
ensure($preview['status'] === 'PASS' && !str_contains(file_get_contents("$test/out/test.log"), $secret),
    'Preview checks failed');
unlink("$test/shots/reset.png");
$partial = ['apk' => $preview['apk'], 'screens' => []];
rejectProbe(fn() => previewEvidence($test, "$test/out", $log, 0, $partial), 'Incomplete preview observations');
echo "PASS: synthetic preview, 12 screenshots, redaction, failed exit, duplicate step and missing evidence\n";

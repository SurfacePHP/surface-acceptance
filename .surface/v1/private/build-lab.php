<?php

declare(strict_types=1);

require_once __DIR__ . '/probe.php';
require_once __DIR__ . '/prepare-lab.php';

const LAB_ID = 'dev.surfacephp.lab50';
const LAB_ADS = 'ca-app-pub-3940256099942544~3347511713';
const LAB_MISSING = ['surfacephp/archive' => 'ext-zip', 'surfacephp/websocket' => 'ext-openssl'];

function labExcluded(string $version): array
{
    return match ($version) {
        '1.0.0-rc.4', '1.0.0-rc.5' => LAB_MISSING,
        '1.0.0-rc.3', '1.0.0-rc.6', '1.0.0-rc.7', '1.0.0' => [],
    };
}

function labVersions(string $project, bool $mobile): array
{
    $pins = readJson(ROOT . '/scripts/component-versions.json');
    $expected = [];
    foreach ([(array) $pins->plugins, (array) readJson(__DIR__ . '/components.json')] as $group) {
        foreach ($group as $key => $version) {
            $expected['surfacephp/' . basename($key)] = $version;
        }
    }
    if ($mobile) {
        $expected = array_diff_key($expected, labExcluded($pins->sdk));
    }
    $entries = readJson("$project/vendor/composer/installed.json")->packages;
    $versions = array_column($entries, 'version', 'name');
    $count = match ($pins->sdk) {
        '1.0.0-rc.3' => 50,
        '1.0.0-rc.4' => $mobile ? 67 : 69,
        '1.0.0-rc.5' => $mobile ? 98 : 100,
        '1.0.0-rc.6', '1.0.0-rc.7', '1.0.0' => 100,
    };
    ensure(count($entries) === $count
        && $versions == $expected, 'Wrong Lab dependencies');
    foreach (labSources($pins->sdk) as $file => $source) {
        ensure(is_file("$project/$file") && !is_link("$project/$file")
            && file_get_contents("$project/$file") === file_get_contents($source), 'Stale Lab project');
    }
    ensure((array) readJson("$project/composer.json")->extra->surfacephp->devClient == labRoutes($pins->sdk),
        'Unexpected Dev Client routes');
    return [$versions, $entries];
}

function labRegistry(array $entries): array
{
    $registry = $required = [];
    foreach ($entries as $entry) {
        $meta = $entry->extra->surfacephp ?? null;
        if (isset($meta->android)) {
            ensure(!isset($registry[$meta->plugin]), 'Duplicate Android bridge');
            $registry[$meta->plugin] = $meta->android->class;
            array_push($required, ...($meta->android->permissions ?? []));
        }
    }
    ensure(count($registry) === (count($entries) === 50 ? 38 : 47), 'Wrong number of Lab bridges');
    return [$registry, array_unique($required)];
}

function labPermissions(string $dump, array $required): array
{
    preg_match_all("/uses-permission: name='([^']+)'/", $dump, $matches);
    $permissions = array_values(array_unique($matches[1]));
    sort($permissions);
    ensure(!array_diff($required, $permissions), 'Missing manifest permissions');
    foreach (['READ_CONTACTS', 'WRITE_CONTACTS', 'READ_PHONE_STATE', 'READ_EXTERNAL_STORAGE', 'WRITE_EXTERNAL_STORAGE'] as $name) {
        ensure(!in_array("android.permission.$name", $permissions, true), 'Unexpected broad Android permission');
    }
    return $permissions;
}

// Public directory server certificates from stripe-android v23.26.0,
// 3ds2sdk/src/main/assets. These are not general-purpose TLS trust anchors.
const LAB_STRIPE_CERTS = [
    'assets/ds-amex.pem' => 'b25ca74e3c9ed1c2899b1a3c261f6b2d886427223511aa13bb1174b961231ffa',
    'assets/ds-cartesbancaires.pem' => '8d760877861fbe06a4377b40b707bca62e44a87ddc93b174fedc97d1671c3f7f',
    'assets/ds-discover.cer' => '0e38cb4e26223837f614e92c3f4971b635c8753af2cb1de8b26cd8c8f57ac494',
    'assets/ds-mastercard.crt' => '6d473a354af95c77581dfa511a415547c0332c5191b3d8088b3c963e304ba6a9',
    'assets/ds-visa.crt' => '07b2cda1d97749f57123e7a86b92cd36b2b9d02a499f15dcd27dfcc1116f1e33',
];

function labPayload(array $files, bool $dev, array $hashes = []): void
{
    $base = 'assets/surface-app/app/';
    foreach ($files as $file) {
        if (isset(LAB_STRIPE_CERTS[$file])) {
            ensure(($hashes[$file] ?? null) === LAB_STRIPE_CERTS[$file], "Unsafe Lab payload: $file");
            continue;
        }
        ensure($file === 'assets/surface-app/cacert.crt'
            || !preg_match('~(?:^|/)(?:probe-ca\.txt|[^/]+\.(?:crt|cer|der|pem|key|p8|p12|pfx|jks|keystore))$~iD', $file),
            "Unsafe Lab payload: $file");
        if (!str_starts_with($file, $base)) {
            continue;
        }
        ensure(!preg_match('~(^|/)(\.env[^/]*|\.surface|services\.json|google-services\.json|[^/]+-(?:pair\.txt|qr\.png)|'
            . '[^/]+\.(aar|jar|keystore|key|jks))(/|$)~i', $file), 'Unsafe Lab payload');
        ensure($dev ? !str_starts_with($file, $base . 'project/') : $file !== $base . 'dev.php', 'Mixed Lab launchers');
    }
}

function inspectLab(string $apk, string $sdk, string $app, array $env, array $entries, bool $dev, Closure $run): array
{
    $tools = ($env['ANDROID_SDK_ROOT'] ?? $env['ANDROID_HOME']) . '/build-tools/36.0.0';
    $run(["$tools/apksigner", 'verify', $apk]);
    $dump = fn($what, ...$args) => $run(["$tools/aapt", 'dump', $what, $apk, ...$args]);
    $badging = $dump('badging');
    $version = verifyBadging($badging, $env);
    ensure(str_contains(explode("\n", $badging)[0], "compileSdkVersion='36'"), 'Wrong Android SDK');
    $tree = $dump('xmltree', 'AndroidManifest.xml');
    foreach ([LAB_ADS, 'dev.surfacephp.plugins.background_tasks.DeferredJob', 'dev.surfacephp.plugins.firebase.Messages',
        'dev.surfacephp.plugins.mediaplayer.MediaPlayer$Playback', 'dev.surfacephp.plugins.stripe.CheckoutActivity',
        'dev.surfacephp.plugins.sharetarget.ReceiveActivity'] as $marker) {
        ensure(str_contains($tree, $marker), "Missing component: $marker");
    }
    [$registry, $required] = labRegistry($entries);
    $permissions = labPermissions($dump('permissions'), $required);
    $zip = apkFile($apk);
    $rate = new RcStream();
    try {
        $files = apkEntries($zip);
        $hashes = [];
        foreach (rcZipMembers($zip) as $path => [$index, , , $dir]) {
            if (!$dir) {
                $hashes[$path] = rcZipDigest($zip, $index, $rate);
            }
        }
        labPayload(array_keys($files), $dev, $hashes);
        ensure(!array_diff_key(LAB_STRIPE_CERTS, $hashes), 'Missing Stripe 3DS2 certificates');
        $version['stripeCertificates'] = LAB_STRIPE_CERTS;
        $version['compressedRuntimeSha256'] = verifyRuntime($zip, templateRuntime("$sdk/android"));
        if (count($entries) === 100) {
            rcMobileResources($hashes, 'assets/');
            foreach (RC_MOBILE_RESOURCES as $name => $digest) {
                ensure($rate->digest("$sdk/android/assets/$name") === $digest, "Different Lab SDK input: $name");
            }
            if (!$dev) {
                $tests = array_map(fn($slug) => "$slug/tests/api.php", array_keys(require ROOT . '/packages/portable.php'));
                foreach (['archive/src/Archive.php', 'websocket/src/WebSocket.php', ...$tests] as $name) {
                    $file = "vendor/surfacephp/$name";
                    ensure(($hashes["assets/surface-app/app/project/$file"] ?? '') === $rate->digest("$app/$file"),
                        "Missing Lab package: $name");
                }
            }
        }
        ensure(json_decode($zip->getFromName('assets/surface-plugins.json'), true, flags: JSON_THROW_ON_ERROR) == $registry,
            'Unexpected Lab registry');
        $version['dexCount'] = verifyDex($zip, array_values($registry), true);
        $base = 'assets/surface-app/app/';
        if ($dev) {
            $entry = $zip->getFromName($base . 'dev.php');
            ensure(str_contains($entry, 'DevClient::run(') && !str_contains($entry, "'poll'")
                && $hashes['assets/surface-app/src/DevClient.php'] === $rate->digest("$sdk/sdk/src/DevClient.php"),
                'Unexpected built-in launcher');
            $routes = labRoutes($env['SURFACE_ANDROID_VERSION_NAME']);
            $installed = [];
            foreach ($entries as $package) {
                $name = $package->extra->surfacephp->plugin ?? null;
                if ($name !== null) {
                    ensure(!array_key_exists($name, $installed), "Duplicate Lab plugin: $name");
                    $installed[$name] = $routes[$name] ?? null;
                }
            }
            ksort($installed);
            ensure(!array_diff_key($routes, $installed) && str_ends_with($entry, ', ' . var_export($installed, true) . ");\n"),
                'Different preview route table');
        } else {
            foreach ([...array_keys(labSources($env['SURFACE_ANDROID_VERSION_NAME'])), 'vendor/composer/installed.json'] as $name) {
                ensure($hashes[$base . "project/$name"] === $rate->digest("$app/$name"), "Different bundled $name");
            }
        }
        $libraries = [];
        foreach (['arm64-v8a', 'x86_64'] as $arch) {
            $libs = [];
            foreach ($hashes as $file => $hash) {
                if (dirname($file) === "lib/$arch") {
                    $libs[basename($file)] = $hash;
                }
            }
            ksort($libs);
            ensure(!array_diff(['libphp.so', 'libnsh.so', 'libsurface_plugin_device.so', 'libmlkit_google_ocr_pipeline.so'],
                array_keys($libs)) && count(preg_grep('/^libsurface_plugin_/', array_keys($libs))) === 1,
                "Incorrect native libraries: $arch");
            $libraries[$arch] = $libs;
        }
    } finally {
        $zip->close();
    }
    return $version + compact('registry', 'permissions', 'libraries') + [
        'id' => LAB_ID, 'apkSha256' => $rate->digest($apk), 'services' => substr_count($tree, 'E: service '),
        'manifest' => ['name' => LAB_ID, 'versionCode' => $env['SURFACE_ANDROID_VERSION_CODE'],
            'versionName' => $env['SURFACE_ANDROID_VERSION_NAME'], 'compileSdkVersion' => '36'], 'status' => 'PASS',
    ];
}

if (realpath($argv[0]) !== __FILE__) {
    return;
}
umask(0077);
isolatedProbe();
interruptAcceptance();
ensure($argc === 4 || ($argc === 6 && $argv[4] === '--code' && preg_match('/^[1-9]\d{0,9}$/D', $argv[5])
    && (int) $argv[5] <= 2100000000), 'Use CLI PROJECT OUTPUT [--code CODE]');
$cli = realpath($argv[1]);
$app = realpath($argv[2]);
$out = $argv[3];
$sdk = dirname($cli);
$version = trim(file_get_contents("$sdk/sdk-version"));
ensure(is_executable($cli) && $version === readJson(ROOT . '/scripts/component-versions.json')->sdk
    && !file_exists($out) && !is_link($out) && realpath(dirname($out)) === dirname($out), 'Invalid SDK or destination');
[$initial] = labVersions($app, false);
$home = "$out/home";
directory($home);
$env = ['HOME' => $home, 'XDG_CACHE_HOME' => "$home/.cache", 'LANG' => 'C.UTF-8', 'COMPOSER_DISABLE_NETWORK' => '1',
    'SURFACE_ANDROID_APP_ID' => LAB_ID, 'SURFACE_ANDROID_LABEL' => 'Surface Lab 50', 'SURFACE_ADMOB_APP_ID' => LAB_ADS]
    + androidSettings($version) + array_intersect_key(getenv(), array_flip(['PATH', 'TMPDIR', 'ANDROID_HOME',
        'ANDROID_SDK_ROOT', 'JAVA_HOME', 'GRADLE', 'GRADLE_USER_HOME', 'SURFACE_LOCAL_RELEASE',
        'SURFACE_PLUGIN_CATALOG', 'SURFACE_PLUGIN_CATALOG_SHA256']));
$env['GRADLE_OPTS'] = '-Dorg.gradle.daemon=false -Dorg.gradle.jvmargs=-Xmx4096m';
$env['JAVA_TOOL_OPTIONS'] = '-XX:ActiveProcessorCount=2 -XX:+ExitOnOutOfMemoryError';
if ($argc === 6) {
    $env['SURFACE_ANDROID_VERSION_CODE'] = $argv[5];
}
$fixture = __DIR__ . '/fixtures.json';
$report = ['platform' => php_uname(), 'command' => $argv, 'sdk' => $version, 'sdkSha256' => hash_file('sha256', $cli),
    'runnerSha256' => hash_file('sha256', __FILE__), 'settingsSha256' => hash_file('sha256', $fixture),
    'projectSha256' => hash_file('sha256', "$app/app.php"), 'initial' => $initial, 'cases' => []];
$run = static function (array $argv, ?string $cwd = null, ?string $expected = null) use (&$report, $env, $home, $out): string {
    $cmd = ['argv' => $argv, 'cwd' => $cwd ?? $home];
    try {
        $text = captureAcceptance($cmd, $out, $env, 720);
        ensure($expected === null ? $cmd['exit'] === 0 : ($cmd['exit'] > 0 && str_contains($text, $expected)),
            'Unexpected Lab command result: ' . substr($text, -450));
        return $text;
    } finally {
        $report['commands'][] = $cmd;
    }
};
// Only modify a disposable copy, so the full project remains usable on desktop.
if (labExcluded($version)) {
    $message = 'Unavailable in the stock android native PHP runtime: surfacephp/archive requires ext-zip; '
        . 'surfacephp/websocket requires ext-openssl';
    $run([$cli, 'check', $app, '--platform', 'android'], expected: $message);
    $report['negative'] = ['level' => 'analysis/negative', 'message' => $message, 'excluded' => LAB_MISSING];
}
$project = "$out/project";
directory($project);
foreach (['composer.json', 'composer.lock', ...array_keys(labSources($version)), 'start.php', 'verify-key.php'] as $file) {
    ensure(copy("$app/$file", "$project/$file"), 'Missing Lab input');
}
$run([$cli, 'plugin', 'sync'], $project);
if (labExcluded($version)) {
    $run([$cli, 'plugin', 'remove', ...array_keys(labExcluded($version))], $project);
}
[$report['packages'], $entries] = labVersions($project, true);
$config = "$home/input.json";
try {
    $input = readJson($fixture)->android->firebase->input;
    file_put_contents($config, str_replace('%APPLICATION_ID%', LAB_ID, json_encode($input, JSON_THROW_ON_ERROR)));
    $run(['env', "LD_LIBRARY_PATH=$sdk/lib", "$sdk/php.bin", '-n', "$project/vendor/surfacephp/firebase/bin/firebase-config",
        $config, LAB_ID], $project);
} finally {
    if (is_file($config)) {
        unlink($config);
    }
}
$run([$cli, 'check', $project, '--platform', 'android']);
foreach (['lab', 'lab-dev'] as $name) {
    $apk = "$out/$name.apk";
    $dev = $name === 'lab-dev';
    try {
        $run([$cli, 'build', $project, $apk, '--platform', 'android', ...($dev ? ['--dev'] : [])]);
        $report['cases'][$name] = inspectLab($apk, $sdk, $project, $env, $entries, $dev, $run);
    } catch (Throwable $e) {
        $report['cases'][$name] = ['status' => 'FAIL', 'reason' => $e->getMessage()];
        $reason = preg_replace('/\s+/', ' ', $e->getMessage());
        if (preg_match('/token|secret|credential|pairing|authorization|password|keyfile|api.key/i', $reason)) {
            $reason = 'Sensitive diagnostic omitted';
        }
        fwrite(STDERR, "$name FAIL " . basename($e->getFile()) . ':' . $e->getLine() . " $reason\n");
        if ($e instanceof AcceptanceInterrupted) {
            throw $e;
        }
    } finally {
        writeJson("$out/results.json", $report);
    }
    echo "$name ", $report['cases'][$name]['status'], "\n";
}
exit((int) in_array('FAIL', array_column($report['cases'], 'status'), true));

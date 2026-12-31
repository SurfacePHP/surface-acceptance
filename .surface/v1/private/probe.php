<?php

declare(strict_types=1);

require_once __DIR__ . '/webauthn/source.php';
require_once ROOT . '/tests/acceptance-process.php';
require_once ROOT . '/tests/android-libraries.php';

const PROBE_GROUPS = [
    'persistence' => ['sqlite', 'offline-sync'],
    'incoming' => ['deep-links', 'share-target'],
    'providers' => ['crash-reporting', 'social-auth', 'stripe', 'passkeys'],
    'media' => ['media-pipeline', 'media-player'],
    'panels' => ['live-activities', 'widgets'],
    'places' => ['geofencing', 'document-scanner'],
    'cloud' => ['firebase', 'crash-reporting'],
    'identity' => ['passkeys', 'social-auth'],
    'payments' => ['in-app-purchases', 'stripe'],
];

function isolatedProbe(): void
{
    $scope = '/sys/fs/cgroup' . trim(explode(':', file_get_contents('/proc/self/cgroup'), 3)[2]);
    ensure(getenv('V1_SCOPE') === $scope && str_contains($scope, '/surface-local-')
        && preg_match('/^\d+: lo:/D', trim(output(['ip', '-o', 'link', 'show'])))
        && substr_count(output(['ip', '-o', 'link', 'show']), "\n") === 1
        && trim(output(['ip', 'route'])) === '', 'Use guard and isolated loopback');
}

function probeInputs(string $cli, string $catalog): array
{
    labBuildIdentity($cli, $catalog);
    $version = trim(file_get_contents(dirname($cli) . '/sdk-version'));
    $extra = readJson("$catalog/catalog.json");
    $manifest = readJson(__DIR__ . '/components.json');
    ensure(is_executable($cli) && $version === readJson(ROOT . '/scripts/component-versions.json')->sdk
        && $extra->sdk === $version && $extra->schema === 1 && count((array) $extra->packages) === 16
        && count((array) $manifest) === 16, 'Wrong SDK or supplemental catalog');
    $pins = [];
    foreach ($manifest as $dir => $pin) {
        $slug = basename($dir);
        $entry = $extra->packages->{"surfacephp/$slug"};
        ensure(!isset($pins[$slug]) && $entry->version === $pin && preg_match('/^[a-f0-9]{64}$/D', $entry->sha256),
            "Unexpected supplemental package: $slug");
        $pins[$slug] = $entry;
    }
    ksort($pins);
    return [$version, $pins];
}

function probeInstallation(string $project, array $wanted, array $pins, ?string $fixture = null): array
{
    $rate = new RcStream();
    $expected = $packages = [];
    foreach ($wanted as $slug) {
        $pin = $pins[$slug];
        $expected[$name = "surfacephp/$slug"] = $pin->version;
        $packages["$slug-$pin->version.zip"] = $pin->sha256;
        $file = "$project/.surface/local/packages/$slug-$pin->version.zip";
        ensure(!is_link($file) && $rate->digest($file) === $pin->sha256, "Changed package: $slug");
        $archive = apkFile($file);
        $files = [];
        try {
            foreach (rcZipMembers($archive, true) as $path => [$index]) {
                $files[$path] = rcZipDigest($archive, $index, $rate);
            }
        } finally {
            $archive->close();
        }
        ksort($files);
        ensure(rcInventory("$project/vendor/$name", $rate) === $files, "Incorrect installed files: $slug");
    }
    ksort($packages);
    ensure(rcInventory("$project/.surface/local/packages", $rate) === $packages, 'Unexpected mirror');
    if ($fixture !== null) {
        $expected["fixture/$fixture"] = '1.0.0';
    }
    foreach (['composer.lock', 'vendor/composer/installed.json'] as $file) {
        $entries = readJson("$project/$file")->packages;
        $composer = array_column($entries, 'version', 'name');
        ensure(count($entries) === count($expected) && $composer == $expected, "Wrong package selection in $file");
    }
    return [compact('composer', 'packages'), $entries];
}

function buildProbe(string $cli, string $catalog, string $work, string $name, array $targets,
    array $settings = [], ?string $samples = null): array
{
    isolatedProbe();
    ensure(isset(PROBE_GROUPS[$name]) && $targets && !array_diff($targets, ['linux', 'android'])
        && !file_exists($work) && !is_link($work) && realpath(dirname($work)) === dirname($work), 'Invalid build arguments');
    [$version, $pins] = probeInputs($cli, $catalog);
    $wanted = PROBE_GROUPS[$name];
    $helper = ['places' => 'test-places', 'cloud' => 'test-cloud'][$name] ?? null;
    if ($name === 'media' && $samples !== null && $targets === ['android']) {
        $helper = 'test-media';
    }
    ensure(!$helper || $targets === ['android'], 'A mobile fixture requires a dedicated APK');
    $project = "$work/Проект Ω";
    $sdk = dirname($cli);
    $app = "dev.surfacephp.$name";
    directory("$work/home");
    $env = [
        'HOME' => "$work/home", 'LANG' => 'C.UTF-8', 'XDG_CACHE_HOME' => "$work/home/.cache",
        'COMPOSER_DISABLE_NETWORK' => '1', 'SURFACE_PLUGIN_CATALOG' => $catalog,
        'SURFACE_PLUGIN_CATALOG_SHA256' => hash_file('sha256', "$catalog/catalog.json"),
        'SURFACE_APP_ID' => $app, 'SURFACE_ANDROID_APP_ID' => $app, 'SURFACE_ANDROID_LABEL' => 'Surface ' . ucfirst($name),
        'SURFACE_ADMOB_APP_ID' => 'ca-app-pub-3940256099942544~3347511713',
    ] + androidSettings($version) + array_intersect_key(getenv(), array_flip([
        'ANDROID_HOME', 'ANDROID_SDK_ROOT', 'JAVA_HOME', 'GRADLE', 'GRADLE_USER_HOME', 'TMPDIR', 'PATH', 'SURFACE_LOCAL_RELEASE',
    ])) + $settings;
    if ($name === 'incoming') {
        $env['SURFACE_DEEP_LINKS_HOST'] = 'login.example.invalid';
    }
    $result = compact('version', 'app', 'name') + ['cli' => hash_file('sha256', $cli), 'commands' => []];
    $run = static function (array $argv, ?string $cwd = null) use (&$result, $work, $env): string {
        $cmd = ['argv' => $argv, 'cwd' => $cwd ?? $work];
        try {
            $text = captureAcceptance($cmd, $work, $env, 720);
            ensure($cmd['exit'] === 0, 'Failed build step: ' . substr($text, -500));
            return $text;
        } finally {
            $result['commands'][] = $cmd;
        }
    };
    $run([$cli, 'new', $project]);
    $run([$cli, 'plugin', 'add', ...$wanted], $project);
    $php = ['env', "LD_LIBRARY_PATH=$sdk/lib", 'COMPOSER_ROOT_VERSION=dev-main', "$sdk/php.bin", '-n'];
    if ($helper) {
        $src = __DIR__ . "/fixtures/$helper";
        $package = "fixture/$helper";
        ensure(readJson("$src/composer.json")->name === $package, 'Unexpected helper');
        copyTree($src, "$work/$helper");
        $manifest = readJson("$project/composer.json");
        array_unshift($manifest->repositories, ['type' => 'path', 'url' => "../$helper",
            'options' => ['symlink' => false, 'reference' => 'config', 'versions' => [$package => '1.0.0']]]);
        $manifest->require->$package = '1.0.0';
        writeJson("$project/composer.json", $manifest);
        $run([...$php, "$sdk/composer.phar", 'update', $package, '--no-scripts', '--no-plugins', '--no-cache', '--no-audit'], $project);
        $result['testHelper'] = rcInventory($src, new RcStream());
    }
    ensure(copy(__DIR__ . "/runtime/$name/app.php", "$project/app.php"), 'Missing fixture');
    $result['sourceSha256'] = hash_file('sha256', "$project/app.php");
    if ($name !== 'persistence') {
        ensure(copy(ROOT . '/tests/runtime/operations.php', "$project/operations.php"), 'Missing operation helper');
        $result['helperSha256'] = hash_file('sha256', "$project/operations.php");
    }
    if ($samples !== null) {
        directory("$project/fixtures");
        foreach (new FilesystemIterator($samples) as $entry) {
            $file = $entry->getFilename();
            ensure($entry->isFile() && !$entry->isLink() && in_array($entry->getExtension(), ['jpg', 'png', 'mp4'], true)
                && copy($entry->getPathname(), "$project/fixtures/$file"), 'Unexpected sample input');
        }
        $result['fixtures'] = rcInventory("$project/fixtures", new RcStream());
        ensure($result['fixtures'] !== [], 'No samples');
    }
    [$installed, $entries] = probeInstallation($project, $wanted, $pins, $helper);
    $result += $installed;
    if (in_array('linux', $targets, true)) {
        $bundle = "$work/bundle";
        $run([$cli, 'check', $project]);
        $run([$cli, 'build', $project, $bundle]);
        $run(["$bundle/surface", '--check']);
        $rate = new RcStream();
        $result['linux'] = $rate->digest("$bundle/surface.bin");
        $expected = $libraries = [];
        foreach (glob("$bundle/lib/plugins/*.so") as $file) {
            ensure(!is_link($file), 'Linked library');
            $libraries[basename($file)] = $rate->digest($file);
        }
        foreach ($wanted as $slug) {
            foreach ($pins[$slug]->native as $key => $digest) {
                if (str_starts_with($key, 'linux/')) {
                    $expected[basename($key)] = $digest;
                }
            }
        }
        ensure($expected && $expected == $libraries && $result['sourceSha256'] === $rate->digest("$bundle/app/app.php"),
            'Different exported libraries or fixture');
        $result['libraries'] = $libraries;
    }
    if (in_array('android', $targets, true)) {
        if (in_array('firebase', $wanted, true)) {
            $input = readJson(__DIR__ . '/fixtures.json')->android->firebase->input;
            $file = "$work/config.json";
            file_put_contents($file, str_replace('%APPLICATION_ID%', $app, json_encode($input, JSON_THROW_ON_ERROR)));
            try {
                $run([...$php, "$project/vendor/surfacephp/firebase/bin/firebase-config", $file, $app], $project);
                $result['syntheticConfig'] = hash_file('sha256', $file);
            } finally {
                unlink($file);
            }
        }
        $apk = "$work/$name.apk";
        $tools = ($env['ANDROID_SDK_ROOT'] ?? $env['ANDROID_HOME']) . '/build-tools/36.0.0';
        $run([$cli, 'check', $project, '--platform', 'android']);
        $run([$cli, 'build', $project, $apk, '--platform', 'android']);
        $run(["$tools/apksigner", 'verify', $apk]);
        $result += verifyBadging($run(["$tools/aapt", 'dump', 'badging', $apk]), $env);
        $zip = apkFile($apk);
        try {
            $result['compressedRuntimeSha256'] = verifyRuntime($zip, templateRuntime("$sdk/android"));
            $registry = [];
            foreach ($entries as $entry) {
                $meta = $entry->extra->surfacephp ?? null;
                if (isset($meta->android)) {
                    ensure(!isset($registry[$meta->plugin]), 'Duplicate Java registration');
                    $registry[$meta->plugin] = $meta->android->class;
                }
            }
            ensure(json_decode($zip->getFromName('assets/surface-plugins.json'), true, flags: JSON_THROW_ON_ERROR) == $registry,
                'Unexpected Java registry');
            $result['registry'] = (object) $registry;
            $result['dexCount'] = verifyDex($zip, array_values($registry), isset($registry['qr_scanner']));
            foreach (['app.php', 'vendor/composer/installed.json', ...array_map(fn($key) => "fixtures/$key",
                array_keys($result['fixtures'] ?? []))] as $file) {
                ensure($zip->getFromName("assets/surface-app/app/project/$file") === file_get_contents("$project/$file"),
                    "Changed APK payload: $file");
            }
            ensure(!array_diff(RUNTIME_LIBS, array_keys(apkEntries($zip))), 'Missing dual-ABI runtime');
        } finally {
            $zip->close();
        }
        $result['android'] = (new RcStream())->digest($apk);
    }
    writeJson("$work/results.json", $result);
    return $result;
}

if (realpath($argv[0]) === __FILE__) {
    umask(0077);
    interruptAcceptance();
    ensure($argc >= 5 && $argc % 2 === 1, 'Use CLI CATALOG OUTPUT PROFILE [--platform TARGET]...');
    $targets = [];
    for ($i = 5; $i < $argc; $i += 2) {
        ensure($argv[$i] === '--platform', 'Unexpected argument');
        $targets[] = $argv[$i + 1];
    }
    buildProbe(realpath($argv[1]), realpath($argv[2]), $argv[3], $argv[4], $targets ?: ['linux', 'android']);
}

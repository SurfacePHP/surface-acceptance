<?php

declare(strict_types=1);

require __DIR__ . '/webauthn/install.php';

const LAB_ROUTES = [
    'crash_reporting' => ['enable', 'capture', 'disable'],
    'deep_links' => ['next'],
    'document_scanner' => ['scan'],
    'geofencing' => ['add', 'remove', 'drain'],
    'live_activities' => ['start', 'update', 'end'],
    'media_player' => ['play', 'seek', 'pause', 'resume', 'stop', 'status'],
    'sqlite' => ['batch', 'get', 'page'],
    'widgets' => ['update', 'pin'],
];

function labRoutes(string $version): array
{
    // Only the safe operations exercised by the added menu entries. Paths
    // stay on the device and are tested exclusively in the standalone app.
    return !in_array($version, ['1.0.0-rc.6', '1.0.0-rc.7', '1.0.0'], true) ? LAB_ROUTES : LAB_ROUTES + [
        'audio_recorder' => ['status'],
        'battery' => ['status'],
        'geocoding' => ['available'],
        'image_cropper' => ['crop'],
        'in_app_review' => ['backend'],
        'printing' => ['available'],
        'sensors' => ['available'],
    ];
}

function labSources(string $version): array
{
    $files = [];
    foreach (['app.php', 'automatic.php', 'extended.php'] as $name) {
        $files[$name] = __DIR__ . "/lab/$name";
    }
    if (in_array($version, ['1.0.0-rc.6', '1.0.0-rc.7', '1.0.0'], true)) {
        $files['catalog.php'] = __DIR__ . '/lab/catalog.php';
        $files['portable.php'] = ROOT . '/packages/portable.php';
    }
    return $files;
}

function prepareLab(string $sdk, string $catalog, string $dest): void
{
    ensure(is_file($sdk) && is_executable($sdk) && !is_link($dest) && !file_exists($dest)
        && realpath(dirname($dest)) === dirname($dest) && !in_array(basename($dest), ['.', '..'], true),
        'Use the installed CLI and a new absolute destination');
    labBuildIdentity($sdk, $catalog);
    $versions = readJson(ROOT . '/scripts/component-versions.json');
    $extra = readJson("$catalog/catalog.json");
    $expected = [];
    foreach ($versions->plugins as $slug => $version) {
        $expected["surfacephp/$slug"] = $version;
    }
    $public = match ($versions->sdk) {
        '1.0.0-rc.3' => 34,
        '1.0.0-rc.4' => 53,
        '1.0.0-rc.5', '1.0.0-rc.6', '1.0.0-rc.7', '1.0.0' => 84,
    };
    $total = $public + 16;
    ensure(count($expected) === $public && count((array) $extra->packages) === 16 && $extra->sdk === $versions->sdk,
        "Expected $public public plugins and 16 additional plugins");
    foreach (readJson(__DIR__ . '/components.json') as $dir => $version) {
        $name = 'surfacephp/' . basename($dir);
        ensure(!isset($expected[$name]) && $extra->packages->$name->version === $version, "Wrong pin for $name");
        $expected[$name] = $version;
    }
    $env = [
        'SURFACE_PLUGIN_CATALOG' => $catalog,
        'SURFACE_PLUGIN_CATALOG_SHA256' => hash_file('sha256', "$catalog/catalog.json"),
        'COMPOSER_DISABLE_NETWORK' => '1',
    ] + getenv();
    unset($env['SURFACE_PLUGIN_CACHE'], $env['SURFACE_SOURCE_ROOT']);
    $available = [];
    foreach (explode("\n", trim(output([$sdk, 'plugin', 'list'], null, $env))) as $line) {
        [$name, $version] = preg_split('/\s+/', trim($line));
        ensure(!isset($available[$name]), 'Duplicate plugin');
        $available[$name] = $version;
    }
    unset($available['surfacephp/dev-client']);
    ensure(count($available) === $total && $available == $expected, 'Different plugin inventory');
    $work = temporary(dirname($dest), '.lab-');
    try {
        $app = "$work/app";
        output([$sdk, 'new', $app], null, $env);
        foreach (['verify-key.php', 'start.php'] as $name) {
            copy(__DIR__ . "/lab/$name", "$app/$name");
        }
        foreach (labSources($versions->sdk) as $name => $file) {
            ensure(copy($file, "$app/$name"), "Cannot prepare $name");
        }
        $root = readJson("$app/composer.json");
        $root->extra ??= new stdClass();
        $root->extra->surfacephp ??= new stdClass();
        $root->extra->surfacephp->devClient = labRoutes($versions->sdk);
        writeJson("$app/composer.json", $root);
        output([$sdk, 'plugin', 'add', ...array_keys($available)], $app, $env);
        $installed = readJson("$app/vendor/composer/installed.json")->packages;
        ensure(count($installed) === $total && array_column($installed, 'version', 'name') == $available,
            'Unexpected installed dependencies');
        $count = 0;
        $rate = new RcStream();
        foreach ($available as $name => $version) {
            $file = "$app/.surface/local/packages/" . basename($name) . "-$version.zip";
            checkSourceZip($file, pace: $rate->pace(...));
            $zip = new ZipArchive();
            ensure($zip->open($file, ZipArchive::RDONLY | ZipArchive::CHECKCONS) === true, 'Bad archive');
            foreach (rcZipMembers($zip, true) as $entry => [$index]) {
                $path = "$app/vendor/$name/$entry";
                ensure(is_file($path) && realpath($path) === $path && $rate->digest($path) === rcZipDigest($zip, $index, $rate),
                    "Stale Lab copy: $name/$entry");
                ++$count;
            }
            $zip->close();
            echo "$name $version ", $rate->digest($file), "\n";
        }
        directory("$app/.surface/lab");
        installLabVerifier($app);
        ensure(!is_link($dest) && !file_exists($dest) && rename($app, $dest), 'Cannot activate Lab');
        echo "Clean Lab: $total packages, $count matching files, 30 host-only dependencies\n";
    } finally {
        removeTree($work);
    }
}

if (realpath($argv[0]) === __FILE__) {
    umask(0077);
    ensure(getenv('V1_SCOPE') && $argc === 4 && trim(output(['ip', 'route'])) === '',
        'Use guard and isolated loopback: CLI CATALOG OUTPUT');
    prepareLab(realpath($argv[1]), realpath($argv[2]), $argv[3]);
}

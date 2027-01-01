<?php
declare(strict_types=1);

require 'upstream/scripts/build.php';
require 'ci/stable-packages.php';
if (($argv[1] ?? '') === '--packages') {
    $seen = [];
    foreach (['main' => 85, 'extra' => 16] as $dir => $count) {
        $index = readJson("$dir/catalog/catalog.json");
        ensure($index->sdk === '1.0.0' && count((array) $index->packages) === $count, 'Unexpected catalog');
        foreach ($index->packages as $name => $entry) {
            $file = "$dir/catalog/packages/" . basename($name) . '-1.0.0.zip';
            ensure($entry->version === '1.0.0' && !isset($seen[$name]) && hash_file('sha256', $file) === $entry->sha256,
                "Wrong stable package: $name");
            if ($dir === 'extra') ensure(stablePackages()[$name] === $entry->sha256, 'Archive changed');
            $seen[$name] = true;
        }
    }
    ensure(count($seen) === 101 && isset($seen['surfacephp/dev-client']), 'Incomplete release');
    exit;
}
$plan = (array) readJson('ci/branches.json');
ensure(count($plan) === 53, 'Expected 50 plugins and three tools');
foreach ($plan as $name => $revision) {
    ensure(preg_match('/^[a-z][a-z0-9-]+$/D', $name) === 1, 'Unexpected repo');
    $path = match ($name) {
        'go' => 'apps/surface-go',
        'dev-client' => 'tools/local-dev-client',
        'plugin-skeleton' => 'tools/plugin-skeleton',
        default => isset(stablePackages()["surfacephp/$name"]) ? ".surface/dev-plugins/$name" : "plugins/$name",
    };
    $dir = str_starts_with($path, '.surface/') ? '.' : 'upstream';
    $trees[$name] = trim(output(['git', 'rev-parse', "HEAD:$path"], $dir));
}
$plan['surface'] = getenv('SDK_SHA');
$trees['surface'] = getenv('SDK_TREE');
$plan['studio'] = 'b53bc56022ef494719c41b98dd7a07a7c6dc7c35';
$trees['studio'] = 'ddceeea9f5286e20851a5695e2d39a73c652e99f';
foreach ($plan as $name => $revision) {
    $remote = json_decode(output(['gh', 'api', "repos/SurfacePHP/$name/branches/release%2F1.0.0"]), flags: JSON_THROW_ON_ERROR);
    ensure($remote->name === 'release/1.0.0' && $remote->commit->sha === $revision
        && $remote->commit->commit->tree->sha === $trees[$name], "Different branch: $name");
    echo "Verified $name $revision $trees[$name]\n";
}

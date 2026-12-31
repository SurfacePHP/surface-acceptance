<?php

declare(strict_types=1);

require_once __DIR__ . '/probe.php';

function nativePlan(string $root, string $os, ?string $only = null): array
{
    $items = [];
    $names = [];
    foreach (glob("$root/*/composer.json") as $file) {
        $dir = dirname($file);
        $slug = basename($dir);
        if ($only !== null && $slug !== $only) {
            continue;
        }
        ensure(preg_match('/^[a-z][a-z0-9-]+$/D', $slug) && !is_link($dir) && !is_link($file)
            && readJson($file)->name === "surfacephp/$slug", "Invalid plugin manifest: $slug");
        $names[] = $slug;
        $src = "$dir/native/$os";
        $manifest = is_file("$src/Cargo.toml") ? "$src/Cargo.toml" : "$dir/Cargo.toml";
        $id = 'surface_plugin_' . str_replace('-', '_', $slug);
        $library = match ($os) {
            'linux' => "lib$id.so",
            'windows' => "$id.dll",
            'macos' => "lib$id.dylib",
        };
        if (is_file($manifest)) {
            ensure(!is_link($manifest) && is_file(dirname($manifest) . '/Cargo.lock'), "Unlocked crate: $slug");
            $items[$slug] = ['cargo', $manifest, $library];
        } elseif ($os === 'macos' && is_file("$src/build.sh")) {
            $items[$slug] = ['bash', "$src/build.sh", $library];
        } else {
            echo "$slug no desktop library on $os\n";
        }
    }
    ensure($names !== [], 'No matching source packages');
    return $items;
}

if (realpath($argv[0]) !== __FILE__) {
    return;
}
umask(0077);
ensure($argc >= 4, 'Use SOURCE CACHE TARGET [--package SLUG] [--os OS] [--plan]');
[$source, $cache, $target] = array_splice($argv, 1, 3);
$args = options(['package', 'os'], ['plan']);
$host = match (PHP_OS_FAMILY) {
    'Linux' => 'linux', 'Windows' => 'windows', 'Darwin' => 'macos',
};
if ($host === 'linux') {
    isolatedProbe();
}
$os = $args['os'] ?? $host;
ensure(!isset($args[0]) && in_array($os, ['linux', 'windows', 'macos'], true)
    && (isset($args['plan']) || $host === $os), 'Build on the target OS');
$plan = nativePlan(realpath($source), $os, $args['package'] ?? null);
if (isset($args['plan'])) {
    echo json_encode($plan, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), "\n";
    return;
}
$dest = $cache . '/' . match ($os) {
    'linux' => 'linux', 'windows' => 'windows/x64', 'macos' => 'macos/' . php_uname('m'),
};
directory($dest);
directory($target);
$failed = [];
$rate = new RcStream();
foreach ($plan as $slug => [$tool, $input, $library]) {
    $stage = temporary($dest, '.library-');
    $file = "$stage/$library";
    try {
        if ($tool === 'cargo') {
            run(['cargo', 'build', '--release', '--offline', '--locked', '-j', '1', '--manifest-path', $input,
                '--target-dir', $target]);
            $built = "$target/release/$library";
            ensure(!is_link($built) && copy($built, $file) && $rate->digest($file) === $rate->digest($built), 'Copy failed');
        } else {
            run(['bash', $input, $file]);
        }
        ensure(is_file($file) && !is_link($file) && filesize($file) > 0 && !is_link("$dest/$library")
            && rename($file, "$dest/$library"), 'Invalid build output');
        echo "$slug $dest/$library ", $rate->digest("$dest/$library"), "\n";
    } catch (RuntimeException $error) {
        $failed[] = $slug;
        fwrite(STDERR, "$slug: {$error->getMessage()}\n");
    } finally {
        removeTree($stage);
    }
}
ensure(!$failed, 'Failed: ' . implode(', ', $failed));

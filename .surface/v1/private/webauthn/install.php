<?php

declare(strict_types=1);

require_once __DIR__ . '/source.php';

// Local preview only. This directory must never be part of the mobile bundle.
function installLabVerifier(string $project): void
{
    $lab = "$project/.surface/lab";
    $dest = "$lab/webauthn";
    ensure(realpath($lab) === $lab && !is_link($dest) && !file_exists($dest), 'Expected fresh lab storage');
    $work = temporary($lab, '.verifier-');
    try {
        foreach ([
            'composer.json' => '411a306c8d33d504232736f50837da338fbaedf59e1dee76addd0e4c9d704884',
            'composer.lock' => 'a559ed878e91b0ce6d0ca0419fd764bb29bd0d295b4316b56dec55bb1d30b154',
        ] as $name => $digest) {
            copy(__DIR__ . "/$name", "$work/$name");
            ensure(hash_file('sha256', "$work/$name") === $digest, "Changed verifier dependency input: $name");
        }
        $cache = dirname(__DIR__, 2) . '/work/verifier-cache';
        $inventory = rcInventory($cache, new RcStream(2));
        // Composer creates this fixed access-denial file when initializing a new cache.
        if (isset($inventory['.htaccess'])) {
            ensure($inventory['.htaccess'] === hash('sha256', 'Deny from all'), 'Unexpected cache policy');
            unset($inventory['.htaccess']);
        }
        ensure(hash('sha256', json_encode($inventory, JSON_THROW_ON_ERROR)) ===
            '022a2e0fb297dc9c38643d8a003805beaad20c9917245cddd30284bab12e8d12', 'Unexpected verifier dependency archive');
        $env = [
            'HOME' => $work, 'COMPOSER_HOME' => "$work/home", 'COMPOSER_DISABLE_NETWORK' => '1',
            'COMPOSER_CACHE_DIR' => $cache, 'COMPOSER_CACHE_READ_ONLY' => '1', 'COMPOSER_ALLOW_SUPERUSER' => '0',
            'PATH' => getenv('PATH'), 'LANG' => 'C.UTF-8', 'TMPDIR' => sys_get_temp_dir(), 'V1_RC' => getenv('V1_RC') ?: '3',
        ];
        output(['composer', 'install', '--no-dev', '--prefer-dist', '--no-plugins', '--no-scripts', '--no-interaction',
            '--no-progress', '--quiet'], $work, $env);
        $locked = readJson("$work/composer.lock")->packages;
        $installed = readJson("$work/vendor/composer/installed.json")->packages;
        $pins = static function (array $items): array {
            $map = [];
            foreach ($items as $item) {
                ensure(!isset($map[$item->name]) && $item->dist->type === 'zip', 'Unexpected verifier package');
                $map[$item->name] = [$item->version, $item->dist->reference];
            }
            ksort($map);
            return $map;
        };
        ensure(count($locked) === 30 && $pins($installed) === $pins($locked), 'Verifier install differs from lock');
        foreach (filesIn("$work/vendor") as $name => $path) {
            checkSourceName($name);
            checkSourceText("vendor/$name", file_get_contents($path));
        }
        if (is_dir("$work/home")) {
            removeTree("$work/home");
        }
        echo output([PHP_BINARY, __DIR__ . '/test.php', "$work/vendor"], $work, $env);
        ensure(!file_exists($dest) && !is_link($dest) && rename($work, $dest), 'Cannot activate verifier');
    } finally {
        if (is_dir($work)) {
            removeTree($work);
        }
    }
}

if (realpath($argv[0]) === __FILE__) {
    umask(0077);
    ensure(getenv('V1_SCOPE') && $argc === 2 && trim(output(['ip', 'route'])) === '', 'Use guard and isolated loopback');
    installLabVerifier(realpath($argv[1]));
}

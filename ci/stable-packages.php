<?php
declare(strict_types=1);

function stablePackages(): array
{
    $file = __DIR__ . '/stable-packages.tsv';
    if (hash_file('sha256', $file) !== '0389d0771543c51c43e75758df10a46985ac956c5e03151a364c0b16d375928a') {
        throw new RuntimeException('Unexpected stable package list');
    }
    $packages = [];
    foreach (file($file, FILE_IGNORE_NEW_LINES) as $line) {
        [$name, $digest] = explode("\t", $line);
        $packages[$name] = $digest;
    }
    if (count($packages) !== 16) throw new RuntimeException('Unexpected stable inventory');
    return $packages;
}

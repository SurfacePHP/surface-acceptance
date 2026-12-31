<?php

declare(strict_types=1);

require_once __DIR__ . '/source.php';

umask(0077);
ensure((bool) getenv('V1_SCOPE'), 'Use guard');
ensure(hash_file('sha256', __DIR__ . '/composer.lock') === 'a559ed878e91b0ce6d0ca0419fd764bb29bd0d295b4316b56dec55bb1d30b154',
    'Review the dependency lock before downloading');
$root = dirname(__DIR__, 2) . '/work/verifier-cache';
$original = (getenv('XDG_CACHE_HOME') ?: getenv('HOME') . '/.cache') . '/composer';
$rate = new RcStream(2);
$files = [];
foreach (readJson(__DIR__ . '/composer.lock')->packages as $package) {
    $dist = $package->dist;
    ensure($dist->type === 'zip' && preg_match('~^https://api\.github\.com/repos/[\w.-]+/[\w.-]+/zipball/([a-f0-9]{40})$~D',
        $dist->url, $matches) && $matches[1] === $dist->reference, 'Unexpected public archive');
    $name = rcPath("files/$package->name/" . sha1($dist->url) . '.zip');
    $file = "$root/$name";
    directory(dirname($file));
    ensure(realpath(dirname($file)) === dirname($file) && !is_link($file), 'Unsafe cache output');
    if (!file_exists($file)) {
        $stage = temporary($root, '.download-');
        try {
            if (is_file("$original/$name") && !is_link("$original/$name")) {
                copy("$original/$name", "$stage/archive");
            } else {
                echo "Downloading pinned $package->name $package->version\n";
                output(['curl', '-q', '--proto', '=https', '--fail', '--silent', '--show-error', '--location',
                    '--max-time', '80', '--limit-rate', '2M', '--max-filesize', '8388608', '-o', "$stage/archive", $dist->url]);
            }
            ensure(rename("$stage/archive", $file), 'Failed to store archive');
        } finally {
            removeTree($stage);
        }
    }
    $zip = new ZipArchive();
    ensure($zip->open($file, ZipArchive::RDONLY | ZipArchive::CHECKCONS) === true
        && $zip->getArchiveComment() === $dist->reference, "Wrong Git reference for $package->name");
    foreach (rcZipMembers($zip) as $entry => $_) {
        checkSourceName($entry);
    }
    $zip->close();
    $files[$name] = $rate->digest($file);
}
ensure(count($files) === 30, 'Missing verifier dependencies');
ksort($files);
echo "30 cached public dependencies; inventory SHA-256 ", hash('sha256', json_encode($files, JSON_THROW_ON_ERROR)), "\n";

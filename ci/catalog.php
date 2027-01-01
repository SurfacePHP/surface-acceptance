<?php
declare(strict_types=1);

require 'upstream/scripts/rc-archive.php';
require 'upstream/scripts/package-catalog.php';
$pins = readJson('baseline.json');
$catalog = readJson('extra/catalog/catalog.json');
ensure($pins->source->revision === 'b56b2f6223578cdedd7217a1212dbe4ea1cadd62'
    && $pins->source->tree === '31aeddf0af85e50ce2a2d057a1be8098863c8720'
    && $pins->distributable === false && $pins->channel === 'integration'
    && $pins->sdk === '1.0.0-rc.6' && $catalog->sdk === '1.0.0'
    && count((array) $catalog->packages) === 16, 'Unexpected inputs');
$pins->source = ['revision' => getenv('SDK_SHA'), 'tree' => getenv('SDK_TREE')];
$pins->channel = 'stable';
$pins->sdk = $catalog->sdk;
require 'ci/stable-packages.php';
$hashes = stablePackages();
$libraries = [];
foreach (readJson('sources.json')->components as $source) {
    if ($source->directory === '.surface/v1/private') continue;
    $name = $source->package;
    $entry = $catalog->packages->$name;
    $archive = 'extra/catalog/packages/' . basename($name) . "-$entry->version.zip";
    $expected = $hashes[$name];
    $oldVersion = $pins->packages->$name;
    ensure($oldVersion === '1.0.0-rc.2', 'Unexpected prior version');
    $pins->packages->$name = '1.0.0';
    if ($name === 'surfacephp/in-app-purchases') {
        // Reproduce the original package and compare the changed archive member by member.
        $old = 'original/.surface/dev-plugins/in-app-purchases';
        mkdir('original/catalog/packages', 0700, true);
        run(['git', 'archive', '-o', 'original/base.tar', 'be37d93f8765ed3822b1165653cce1032eca8325', $source->directory]);
        run(['tar', '-xf', 'original/base.tar', '-C', 'original']);
        $base = catalogPackage('original/catalog', basename($name), $old, $oldVersion, null);
        ensure($base['sha256'] === $source->artifactSha256, 'Different purchase baseline');
        $before = new ZipArchive();
        $after = new ZipArchive();
        ensure($before->open("original/catalog/packages/in-app-purchases-$oldVersion.zip") === true && $after->open($archive) === true
            && $before->numFiles === $after->numFiles, 'Different purchase inventory');
        $changed = [];
        for ($i = 0; $i < $before->numFiles; ++$i) {
            $path = $before->getNameIndex($i);
            ensure($path === $after->getNameIndex($i), 'Different purchase file');
            if ($before->getFromIndex($i) !== $after->getFromIndex($i)) {
                $changed[] = $path;
                $text = file_get_contents("$source->directory/$path");
                if ($path === 'composer.json') {
                    $data = json_decode($text, flags: JSON_THROW_ON_ERROR);
                    $data->version = '1.0.0';
                    $text = catalogJson($data);
                } elseif ($path !== 'native/windows/lib.rs') {
                    ensure(in_array(basename($path), ['README.md', 'Cargo.lock', 'Cargo.toml'], true)
                        && str_replace($oldVersion, '1.0.0', $before->getFromIndex($i)) === $text, 'Unexpected change');
                }
                ensure($after->getFromIndex($i) === $text, 'Different packaged code');
            }
        }
        ensure(in_array('native/windows/lib.rs', $changed, true) && in_array('composer.json', $changed, true),
            'Missing purchase change');
        $before->close();
        $after->close();
        $pins->storeFix = $expected;
        echo "Verified Windows Store change: $expected\n";
    }
    ensure($entry->version === $pins->packages->$name && $entry->sha256 === $expected
        && hash_file('sha256', $archive) === $entry->sha256, "Package differs: $name");
    foreach ($entry->native as $path => $sha) {
        ensure(!isset($libraries[$path]) && hash_file('sha256', "native/$path") === $sha, "Library differs: $path");
        $libraries[$path] = $sha;
    }
}
ksort($libraries);
ensure(count($libraries) === 20 && rcInventory('extra/catalog/native', new RcStream()) === $libraries,
    'Incomplete library inventory');
$pins->scope = 'Hosted stable acceptance only';
$pins->baselineCatalog = $pins->catalogSha256;
$pins->catalogSha256 = hash_file('sha256', 'extra/catalog/catalog.json');
$pins->nativeRun = getenv('NATIVE_RUN');
$pins->nativeRevision = getenv('NATIVE_SHA');
echo "PASS 16 stable ZIPs, checked Store fix, 20 hosted libraries: $pins->catalogSha256\n";
if (($argv[1] ?? '') === '--compare-archives') {
    ensure($pins->catalogSha256 === '2288211db49a83ab6d56814381bc586e69f41ae1db18be4a2c187ee5971df701',
        'Unexpected rehearsal catalog');
    exit;
}
$confirmation = readJson('confirmation.json');
$pins->confirmation = hash_file('sha256', 'confirmation.json');
$pins->linuxKit = $confirmation->results->{'linux-x64'}->origin->artifact;
writeJson('extra/versions.json', $pins);

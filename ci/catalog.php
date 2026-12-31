<?php
declare(strict_types=1);

require 'upstream/scripts/rc-archive.php';
require 'upstream/scripts/package-catalog.php';
$pins = readJson('baseline.json');
$catalog = readJson('extra/catalog/catalog.json');
ensure($pins->source->revision === 'b56b2f6223578cdedd7217a1212dbe4ea1cadd62'
    && $pins->source->tree === '31aeddf0af85e50ce2a2d057a1be8098863c8720'
    && $pins->distributable === false && $pins->channel === 'integration'
    && $pins->sdk === '1.0.0-rc.6' && $catalog->sdk === '1.0.0-rc.7'
    && count((array) $catalog->packages) === 16, 'Unexpected inputs');
$pins->source = ['revision' => getenv('SDK_SHA'), 'tree' => getenv('SDK_TREE')];
$pins->channel = 'prerelease';
$pins->sdk = $catalog->sdk;
$libraries = [];
foreach (readJson('sources.json')->components as $source) {
    if ($source->directory === '.surface/v1/private') continue;
    $name = $source->package;
    $entry = $catalog->packages->$name;
    $archive = 'extra/catalog/packages/' . basename($name) . "-$entry->version.zip";
    $expected = $source->artifactSha256;
    if ($name === 'surfacephp/in-app-purchases') {
        // Reproduce the original package and compare the changed archive member by member.
        $old = 'original/.surface/dev-plugins/in-app-purchases';
        mkdir('original/catalog/packages', 0700, true);
        run(['git', 'archive', '-o', 'original/base.tar', 'be37d93f8765ed3822b1165653cce1032eca8325', $source->directory]);
        run(['tar', '-xf', 'original/base.tar', '-C', 'original']);
        $base = catalogPackage('original/catalog', basename($name), $old, $entry->version, null);
        ensure($base['sha256'] === $expected, 'Different purchase baseline');
        $before = new ZipArchive();
        $after = new ZipArchive();
        ensure($before->open('original/catalog/packages/' . basename($archive)) === true && $after->open($archive) === true
            && $before->numFiles === $after->numFiles, 'Different purchase inventory');
        $changed = [];
        for ($i = 0; $i < $before->numFiles; ++$i) {
            $path = $before->getNameIndex($i);
            ensure($path === $after->getNameIndex($i), 'Different purchase file');
            if ($before->getFromIndex($i) !== $after->getFromIndex($i)) {
                $changed[] = $path;
                ensure($after->getFromIndex($i) === file_get_contents("$source->directory/$path"), 'Different packaged code');
            }
        }
        ensure($changed === ['native/windows/lib.rs'], 'Unexpected purchase change');
        $before->close();
        $after->close();
        $pins->storeFix = $expected = hash_file('sha256', $archive);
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
$pins->scope = 'Hosted RC.7 tests only';
$pins->baselineCatalog = $pins->catalogSha256;
$pins->catalogSha256 = hash_file('sha256', 'extra/catalog/catalog.json');
$pins->nativeRun = getenv('NATIVE_RUN');
$pins->nativeRevision = getenv('NATIVE_SHA');
$confirmation = readJson('confirmation.json');
$pins->confirmation = hash_file('sha256', 'confirmation.json');
$pins->linuxKit = $confirmation->results->{'linux-x64'}->origin->artifact;
writeJson('extra/versions.json', $pins);
echo "PASS 15 unchanged ZIPs, one checked Store fix, 20 hosted libraries: $pins->catalogSha256\n";

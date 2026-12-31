<?php
declare(strict_types=1);

require 'upstream/tests/windows-wine.php';
$public = windowsReleaseAssets(realpath('sdk'), realpath('candidate/release'));
$libraries = array_map(static fn($row) => $row[1], $public);
$results = [];
foreach (readJson('extra/catalog/catalog.json')->packages as $package => $entry) {
    $slug = basename($package);
    ensure(hash_file('sha256', "extra/catalog/packages/$slug-$entry->version.zip") === $entry->sha256, 'Wrong package');
    foreach ($entry->native as $path => $librarySha256) {
        if (!str_starts_with($path, 'windows/')) continue;
        $library = 'surface_plugin_' . str_replace('-', '_', $slug) . '.dll';
        $file = "extra/catalog/native/$path";
        ensure($path === "windows/x64/$library" && !isset($libraries[$library])
            && hash_file('sha256', $file) === $librarySha256, 'Unexpected Windows library');
        $libraries[$library] = $librarySha256;
        if ($argv[1] === 'prepare') {
            directory('assets/windows/x64');
            ensure(copy($file, "assets/$path"), 'Cannot stage library');
            $exports = output(['llvm-readobj', '--coff-exports', $file]);
            ensure(str_contains($exports, 'Format: COFF-x86-64') &&
                array_all(['id', 'abi_version', 'call', 'free'], static fn($op) =>
                    preg_match_all("/^\\s*Name: surface_plugin_$op$/m", $exports) === 1), 'Missing exports');
            $results["windows/$slug"] = compact('library', 'librarySha256') + ['status' => 'PASS', 'level' => 'COFF exports'];
        }
    }
}
ensure(count($libraries) === 34, 'Expected 23 public and 11 supplemental DLLs');
if ($argv[1] === 'prepare') {
    writeJson('assets/results.json', compact('results'));
    exit;
}
$report = readJson('report/results.json');
ensure($argv[1] === 'verify' && $report->level === 'Wine compatibility layer' && $report->status === 'PASS'
    && count((array) $report->commands) === 50 && (array) $report->libraries == $libraries
    && $report->example->catalog === getenv('CATALOG') && $report->vcRuntime->installerSha256 === VC_SHA
    && $report->abiExtra === hash_file('sha256', '.surface/v1/private/wine-abi.php'), 'Wine evidence mismatch');
foreach (['Write', 'Retry', 'Read', 'Cleanup'] as $i => $step) {
    ensure($report->commands->{"example-$i-$step"}->status === 'PASS', 'Missing transaction');
}
$expected = ['Biometric service unavailable, retry verified',
    'WebAuthn provider unavailable, both methods and retry verified', 'Additional ABI checks passed'];
foreach ($libraries as $name => $hash) $expected[] = substr($name, strlen('surface_plugin_'), -4) . " PASS $hash";
$lines = file('report/abi.log', FILE_IGNORE_NEW_LINES);
sort($lines);
sort($expected);
ensure($lines === $expected, 'Unexpected ABI results');
echo "PASS Wine: 50 commands, 34 DLLs, WebAuthn absence and retry, 4 transaction steps\n";

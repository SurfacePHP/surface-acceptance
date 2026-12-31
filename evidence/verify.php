<?php
declare(strict_types=1);

const SDK = 'b56b2f6223578cdedd7217a1212dbe4ea1cadd62';
const TREE = '31aeddf0af85e50ce2a2d057a1be8098863c8720';
const CATALOG = 'fb17d6878738ed7d3c8e6596481a1323d1bf20cddf3b7d6176218166ec796513';
const NATIVE = '8f16cf12c0184e5b3a2a816f2d1835b4aa923f7c';
const GROUPS = [
    'persistence' => ['sqlite', 'offline-sync'], 'incoming' => ['deep-links', 'share-target'],
    'providers' => ['crash-reporting', 'social-auth', 'stripe', 'passkeys'],
    'media' => ['media-pipeline', 'media-player'], 'panels' => ['live-activities', 'widgets'],
    'places' => ['geofencing', 'document-scanner'], 'cloud' => ['firebase', 'crash-reporting'],
    'identity' => ['passkeys', 'social-auth'], 'payments' => ['in-app-purchases', 'stripe'],
];

function check(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException($label);
}

function api(string $endpoint, bool $binary = false): mixed
{
    $proc = proc_open(['gh', 'api', "repos/SurfacePHP/surface-acceptance/actions/$endpoint"],
        [STDIN, ['pipe', 'w'], STDERR], $pipes);
    $data = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    check(proc_close($proc) === 0, "GitHub failed: $endpoint");
    return $binary ? $data : json_decode($data, flags: JSON_THROW_ON_ERROR);
}

function readEntry(ZipArchive $zip, string $name): object
{
    $data = $zip->getFromName($name, 8 << 20);
    check(is_string($data) && strlen($data) < (8 << 20), "Invalid report: $name");
    return json_decode($data, flags: JSON_THROW_ON_ERROR);
}

$run = (int) getenv('INSTALLED');
$revision = getenv('REVISION');
$origin = api("runs/$run");
check($origin->head_sha === $revision && $origin->head_branch === 'ci/v1-integration'
    && $origin->path === '.github/workflows/installed.yml' && $origin->event === 'push'
    && $origin->head_repository->id === 1519477048 && $origin->conclusion === 'success', 'Wrong installer run');
$jobs = api("runs/$run/jobs?per_page=100");
$uploads = api("runs/$run/artifacts?per_page=100");
check($jobs->total_count === 15 && count($jobs->jobs) === 15, 'Expected catalog and 14 jobs');
$suites = ['apple', 'kit', 'cross', 'linux', 'linux-lab', 'android-lab'];
foreach (array_keys(GROUPS) as $name) if ($name !== 'providers') $suites[] = "android-$name";
$proof = ['sdk' => SDK, 'tree' => TREE, 'distributable' => false, 'catalog' => CATALOG, 'native' => NATIVE,
    'run' => $run, 'revision' => $revision, 'verifier' => getenv('GITHUB_SHA'), 'jobs' => []];
$versions = (array) json_decode(file_get_contents('baseline.json'), flags: JSON_THROW_ON_ERROR)->packages;
$packages = array_map('basename', array_keys($versions));
sort($packages);
$sdkHash = null;
foreach ($jobs->jobs as $job) {
    check($job->head_sha === $revision && $job->runner_id > 0 && $job->conclusion === 'success'
        && $job->run_id === $run && $job->run_attempt > 0, "Wrong job: $job->name");
    if ($job->name === 'catalog') {
        $proof['catalogJob'] = $job->id;
        continue;
    }
    check(preg_match('/^installed \(([a-z-]+)\)$/D', $job->name, $m) === 1, 'Unexpected suite');
    $suite = $m[1];
    check(in_array($suite, $suites, true) && !isset($proof['jobs'][$suite]), "Duplicate or unknown $suite");
    $name = "observations-$suite-$revision-$job->run_attempt";
    $matches = array_values(array_filter($uploads->artifacts, fn($item) => $item->name === $name));
    check(count($matches) === 1 && !$matches[0]->expired && $matches[0]->workflow_run->head_sha === $revision,
        "Missing report for $suite");
    $artifact = $matches[0];
    $data = api("artifacts/$artifact->id/zip", true);
    check(strlen($data) === $artifact->size_in_bytes && 'sha256:' . hash('sha256', $data) === $artifact->digest, 'Bad artifact');
    file_put_contents('receipt.zip', $data);
    $zip = new ZipArchive();
    check($zip->open('receipt.zip', ZipArchive::RDONLY | ZipArchive::CHECKCONS) === true, 'Bad ZIP');
    $id = readEntry($zip, 'identity.json');
    check($id->suite === $suite && $id->workflow === $revision && $id->run === (string) $run
        && $id->attempt === (string) $job->run_attempt && $id->source->revision === SDK && $id->source->tree === TREE
        && $id->nativeRevision === NATIVE && $id->nativeRun === '52970976938' && $id->catalogSha256 === CATALOG
        && $id->storeFix === '68783263a44e247731ef05d8026c0971995707712e7c2f2b556244f2ed8b7121'
        && $id->distributable === false && (array) $id->packages === $versions, "Mixed inputs: $suite");
    $row = ['job' => $job->id, 'attempt' => $job->run_attempt, 'artifact' => $artifact->id, 'digest' => $artifact->digest];
    if ($suite === 'kit') {
        $kit = readEntry($zip, 'kit/report.json');
        check($kit->files === 47 && $kit->name === 'SurfacePHP-plugins-integration-' . SDK . '-linux-x64.zip', 'Wrong kit');
        foreach (['combined' => 100, 'sqlite' => 1] as $group => $selected) {
            $result = readEntry($zip, "$group/results.json");
            check((array) $result->counts === ['PASS' => 6] && $result->tests->install->selected === $selected
                && $result->catalogs[1]->sha256 === CATALOG, 'Kit installation differs');
        }
        $row['kit'] = $kit;
    } elseif ($suite === 'cross') {
        $result = readEntry($zip, 'cross/results.json');
        check((array) $result->counts === ['PASS' => 108] && $result->tests->install->plugins === 100
            && $result->tests->install->selected === 16 && $result->catalogs[1]->sha256 === CATALOG, 'Cross checks');
        $row['checks'] = 108;
    } else {
        $result = readEntry($zip, "$suite/results.json");
        $sdkHash ??= $result->sdk;
        check($result->revision === SDK && $result->sdk === $sdkHash && $result->catalog === CATALOG
            && !$result->distributable && $result->runnerSha256 === hash_file('sha256', '.surface/v1/private/acceptance.php')
            && $result->probeSha256 === hash_file('sha256', '.surface/v1/private/probe.php'), "Driver mismatch: $suite");
        $expected = match ($suite) {
            'apple' => ['ios-callbacks', 'macos-callbacks'],
            'linux' => ['linux-persistence', 'linux-incoming', 'linux-providers', 'linux-media'],
            'linux-lab' => ['lab-linux'], 'android-lab' => ['lab-android'], default => [$suite],
        };
        check($result->counts->PASS === count($expected), "Wrong number of cases: $suite");
        foreach ($expected as $case) {
            $item = $result->cases->$case;
            [$os, $group] = explode('-', $case, 2);
            check($item->status === 'PASS' && $item->observations > 0 && $item->commands
                && array_all($item->commands, fn($cmd) => $cmd->exit === 0 && !isset($cmd->interrupted)),
                "Incomplete: $case");
            if ($os === 'lab') {
                check($item->packages === $packages && $item->observations === 2 && count((array) $item->build->packages) === 100,
                    "Wrong Lab: $case");
                if ($group === 'android') {
                    foreach ($item->build->cases as $app => $apk) {
                        check($apk->status === 'PASS' && count((array) $apk->registry) === 47, 'Unexpected APK');
                        $row['apks'][$app] = $apk->apkSha256;
                    }
                    check(count(array_unique($row['apks'])) === 2, 'Expected distinct APKs');
                    $installed = readEntry($zip, 'android-lab/lab-android/installed.json');
                    $preview = readEntry($zip, 'android-lab/lab-android/preview/results.json');
                    check($installed->versionPinned && $installed->apkSha256 === $row['apks']['lab']
                        && $preview->status === 'PASS' && $preview->exit === 0
                        && $preview->apk === $row['apks']['lab-dev'] && $preview->installed->versionPinned
                        && $preview->installed->apkSha256 === $preview->apk && $preview->sdk === $sdkHash
                        && $preview->helperSha256 === '133af8d27d1b5a8bcefde228f0f668fdf6225858e382c21edbe3325c16e745a5'
                        && $preview->app === hash_file('sha256', '.surface/v1/private/runtime/preview/app.php')
                        && $preview->test === hash_file('sha256', '.surface/v1/private/preview-android.php')
                        && $preview->runner === hash_file('sha256', '.surface/v1/private/lab-preview.php')
                        && count((array) $preview->screens) === 12, 'Incomplete Android preview');
                    foreach ($preview->screens as $step => $digest) {
                        check($item->evidence->{"lab-android/preview/$step.png"} === $digest, 'Preview screenshot mismatch');
                    }
                } else {
                    check(count(preg_grep('~^lib/plugins/.*\.so$~', array_keys((array) $item->build->files))) === 32, 'Lab SOs');
                }
            } elseif ($group === 'callbacks') {
                $callbacks = readEntry($zip, "$suite/$case/callbacks.json");
                check($item->level === 'unit/mock' && $item->observations === ($os === 'ios' ? 15 : 6)
                    && $callbacks->target === $os && count((array) $callbacks->cases) === $item->observations, 'Callbacks');
                foreach ($item->packages as $slug) {
                    check($callbacks->cases->$slug->status === 'PASS' && $callbacks->cases->$slug->source === $item->sources->$slug,
                        "Different callback: $slug");
                }
            } else {
                check($item->packages === GROUPS[$group] && $item->level === ($os === 'android' ? 'emulator' :
                    ($group === 'providers' ? 'runtime/mock' : 'runtime')), "Different coverage: $case");
            }
            $row['cases'][$case] = ['level' => $item->level, 'packages' => $item->packages, 'observations' => $item->observations];
            echo "$case $item->level $item->observations\n";
        }
    }
    $proof['jobs'][$suite] = $row;
    $zip->close();
}
check(isset($proof['catalogJob']) && count($proof['jobs']) === 14 && count($packages) === 16, 'Incomplete verification');
ksort($proof['jobs']);
file_put_contents('verified.json', json_encode($proof, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
echo "PASS: 14 installed suites on one SDK, catalog and driver revision\n";

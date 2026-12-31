<?php
declare(strict_types=1);

const SDK = '1ca4312a69437faea96267d8e4ee6148bde33ff9';
const TREE = '2bc4e12ea7a74a0fefc1b0fc4a6d16b473f23d85';
const CATALOG = '68e9521e1ffa1c5a260a94f331caadbaa8a3deaf0bec2e3105383c2bfdf74ed5';
const NATIVE = '8f16cf12c0184e5b3a2a816f2d1835b4aa923f7c';
const PLUGIN_TREE = '54bbf983443b6b85c6b5d59bccb4cec517b31962';
const STORE_ZIP = '68783263a44e247731ef05d8026c0971995707712e7c2f2b556244f2ed8b7121';
const STORE_SOURCE = '13a1e574e6697327e8ac06e4a6fd9fad174eaf380664250162882297672358e7';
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

function artifactZip(array $artifacts, string $name, int $run, string $revision): array
{
    $matches = array_values(array_filter($artifacts, fn($item) => $item->name === $name));
    check(count($matches) === 1 && !$matches[0]->expired && $matches[0]->workflow_run->head_sha === $revision
        && $matches[0]->workflow_run->id === $run, "Missing or mismatched artifact: $name");
    $artifact = $matches[0];
    $data = api("artifacts/$artifact->id/zip", true);
    check(strlen($data) === $artifact->size_in_bytes && 'sha256:' . hash('sha256', $data) === $artifact->digest,
        "Bad digest: $name");
    check(file_put_contents('receipt.zip', $data) === strlen($data), 'Cannot write receipt');
    $zip = new ZipArchive();
    check($zip->open('receipt.zip', ZipArchive::RDONLY | ZipArchive::CHECKCONS) === true, "Bad ZIP: $name");
    return [$zip, $artifact];
}

function catalogProof(ZipArchive $zip, array $versions): array
{
    check($zip->numFiles === 1 && $zip->getNameIndex(0) === 'extra.tar', 'Unexpected catalog wrapper');
    $tar = $zip->getFromIndex(0);
    check(is_string($tar) && file_put_contents('extra.tar', $tar) === strlen($tar), 'Missing catalog');
    $archive = new PharData('extra.tar');
    $index = $archive['extra/catalog/catalog.json']->getContent();
    check(hash('sha256', $index) === CATALOG, 'Different catalog');
    $catalog = json_decode($index, flags: JSON_THROW_ON_ERROR);
    $pins = json_decode($archive['extra/versions.json']->getContent(), flags: JSON_THROW_ON_ERROR);
    check($catalog->sdk === $pins->sdk && $pins->sdk === '1.0.0-rc.7' && $pins->catalogSha256 === CATALOG
        && $pins->source->tree === TREE && $pins->channel === 'prerelease'
        && preg_match('/^[a-f0-9]{64}$/D', $pins->confirmation)
        && preg_match('/^sha256:[a-f0-9]{64}$/D', $pins->linuxKit->digest)
        && $pins->storeFix === STORE_ZIP && $pins->nativeRevision === NATIVE && $pins->source->revision === SDK
        && $pins->distributable === false && (array) $pins->packages === $versions, 'Wrong catalog metadata');
    $sources = json_decode(file_get_contents('sources.json'), flags: JSON_THROW_ON_ERROR);
    $hashes = $native = [];
    foreach ($sources->components as $source) {
        if ($source->directory === '.surface/v1/private') continue;
        $name = $source->package;
        $entry = $catalog->packages->$name;
        $slug = basename($name);
        $bytes = $archive["extra/catalog/packages/$slug-$entry->version.zip"]->getContent();
        $hashes[$name] = $slug === 'in-app-purchases' ? STORE_ZIP : $source->artifactSha256;
        check($entry->version === $versions[$name] && $entry->sha256 === $hashes[$name]
            && hash('sha256', $bytes) === $entry->sha256, "Changed package $name");
        if ($slug === 'in-app-purchases') {
            file_put_contents('store.zip', $bytes);
            $store = new ZipArchive();
            $path = 'native/windows/lib.rs';
            check($store->open('store.zip', ZipArchive::RDONLY | ZipArchive::CHECKCONS) === true
                && hash_file('sha256', "$source->directory/$path") === STORE_SOURCE
                && $store->getFromName($path) === file_get_contents("$source->directory/$path"), 'Wrong Store source');
            $store->close();
        }
        foreach ($entry->native as $path => $digest) {
            check(!isset($native[$path]) && hash('sha256', $archive["extra/catalog/native/$path"]->getContent()) === $digest,
                "Changed library $path");
            $native[$path] = $digest;
        }
    }
    check(count($hashes) === 16 && count($native) === 20 && count((array) $catalog->packages) === 16
        && iterator_count(new RecursiveIteratorIterator($archive)) === 38, 'Wrong catalog inventory');
    echo "PASS: 16 package archives, 20 libraries and Windows Store source\n";
    return ['tree' => PLUGIN_TREE, 'storeSource' => STORE_SOURCE, 'archives' => $hashes, 'libraries' => $native,
        'confirmation' => $pins->confirmation, 'linuxKit' => $pins->linuxKit];
}

$run = (int) getenv('INSTALLED');
$revision = getenv('REVISION');
$origin = api("runs/$run");
check($origin->head_sha === $revision && $origin->head_branch === 'ci/rc/1.0.0-rc.7'
    && $origin->path === '.github/workflows/installed.yml' && $origin->event === 'workflow_dispatch'
    && $origin->head_repository->id === 1519477048 && $origin->conclusion === 'success', 'Wrong installer run');
$uploads = api("runs/$run/artifacts?per_page=100");
// GitHub gives previously successful jobs new IDs on partial reruns. Only a
// real execution produced an upload; match each copy to its preceding job.
$executions = $failures = $seen = [];
check($origin->run_attempt >= 1 && $origin->run_attempt <= 10, 'Unexpected attempt count');
for ($attempt = 1; $attempt <= $origin->run_attempt; ++$attempt) {
    $jobs = api("runs/$run/attempts/$attempt/jobs?per_page=100");
    check($jobs->total_count === 15 && count($jobs->jobs) === 15, 'Expected catalog and 14 jobs');
    $names = [];
    foreach ($jobs->jobs as $job) {
        $name = $job->name;
        $prior = $executions[$name] ?? null;
        check(!isset($names[$name]) && !isset($seen[$job->id]) && $job->id > 0
            && $job->head_sha === $revision && $job->head_branch === $origin->head_branch
            && $job->run_id === $run && $job->run_attempt === $attempt && $job->status === 'completed'
            && $job->labels === ['ubuntu-24.04'] && $job->runner_group_name === 'GitHub Actions'
            && $job->runner_id > 0 && $job->started_at <= $job->completed_at, "Wrong job: $name");
        $names[$name] = $seen[$job->id] = true;
        if ($job->runner_group_id === null) {
            check($prior && $job->created_at > $job->completed_at && $job->conclusion === 'success'
                && $prior->conclusion === 'success' && $job->runner_id === $prior->runner_id
                && $job->runner_name === $prior->runner_name && $job->steps == $prior->steps
                && $job->started_at === $prior->started_at && $job->completed_at === $prior->completed_at,
                "Different execution copied: $name");
            continue;
        }
        check($job->runner_group_id === 0 && $job->created_at <= $job->started_at
            && (!$prior || ($prior->conclusion === 'failure' && $prior->completed_at < $job->created_at)),
            "Unexpected rerun: $name");
        $executions[$name] = $job;
        if ($job->conclusion === 'failure') {
            $failures[] = ['name' => $name, 'attempt' => $attempt, 'job' => $job->id];
        }
    }
    check(count($executions) === 15, 'Changed job list');
}
$suites = ['apple', 'kit', 'cross', 'linux', 'linux-lab', 'android-lab'];
foreach (array_keys(GROUPS) as $name) if ($name !== 'providers') $suites[] = "android-$name";
$proof = ['sdk' => SDK, 'tree' => TREE, 'distributable' => false, 'catalog' => CATALOG, 'native' => NATIVE,
    'run' => $run, 'revision' => $revision, 'verifier' => getenv('GITHUB_SHA'), 'failedAttempts' => $failures, 'jobs' => []];
$versions = (array) json_decode(file_get_contents('baseline.json'), flags: JSON_THROW_ON_ERROR)->packages;
check(trim(shell_exec('git rev-parse HEAD:.surface/dev-plugins')) === PLUGIN_TREE, 'Different plugin sources');
[$zip, $catalogArtifact] = artifactZip($uploads->artifacts, "supplemental-$revision-$run", $run, $revision);
$proof['plugins'] = catalogProof($zip, $versions) + ['artifact' => $catalogArtifact->id, 'digest' => $catalogArtifact->digest];
$zip->close();
$packages = array_map('basename', array_keys($versions));
sort($packages);
$sdkHash = null;
foreach ($executions as $job) {
    check($job->head_sha === $revision && $job->runner_id > 0 && $job->conclusion === 'success'
        && $job->run_id === $run && $job->run_attempt > 0, "Wrong job: $job->name");
    if ($job->name === 'catalog') {
        $proof['catalogJob'] = $job->id;
        continue;
    }
    foreach (['Fetch exact SDK or clean installation kit', 'Provision disposable runner',
        'Run without network, capabilities or credentials', 'Retain test summaries'] as $step) {
        check(count(array_filter($job->steps, fn($s) => $s->name === $step && $s->conclusion === 'success')) === 1,
            "Missing step: $job->name / $step");
    }
    check(preg_match('/^installed \(([a-z-]+)\)$/D', $job->name, $m) === 1, 'Unexpected suite');
    $suite = $m[1];
    check(in_array($suite, $suites, true) && !isset($proof['jobs'][$suite]), "Duplicate or unknown $suite");
    $name = "observations-$suite-$revision-$job->run_attempt";
    [$zip, $artifact] = artifactZip($uploads->artifacts, $name, $run, $revision);
    $id = readEntry($zip, 'identity.json');
    check($id->suite === $suite && $id->workflow === $revision && $id->run === (string) $run
        && $id->attempt === (string) $job->run_attempt && $id->source->revision === SDK && $id->source->tree === TREE
        && $id->nativeRevision === NATIVE && $id->nativeRun === '52970976938' && $id->catalogSha256 === CATALOG
        && $id->storeFix === STORE_ZIP && $id->channel === 'prerelease' && $id->sdk === '1.0.0-rc.7'
        && $id->confirmation === $proof['plugins']['confirmation'] && $id->linuxKit == $proof['plugins']['linuxKit']
        && $id->distributable === false && (array) $id->packages === $versions, "Mixed inputs: $suite");
    $row = ['job' => $job->id, 'attempt' => $job->run_attempt, 'artifact' => $artifact->id, 'digest' => $artifact->digest];
    if ($suite === 'kit') {
        $kit = readEntry($zip, 'kit/report.json');
        check($kit->files === 47 && $kit->name === 'SurfacePHP-plugins-1.0.0-rc.7-linux-x64.zip', 'Wrong kit');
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
            && $result->distributable === false && $result->channel === 'prerelease' && $result->version === $id->sdk
            && $result->runnerSha256 === hash_file('sha256', '.surface/v1/private/acceptance.php')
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
                        check($apk->status === 'PASS' && count((array) $apk->registry) === 47
                            && count((array) $apk->stripeCertificates) === 5 && $apk->versionName === $id->sdk,
                            'Unexpected APK');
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
                foreach ($item->packages as $slug) {
                    $package = "surfacephp/$slug";
                    $file = "$slug-{$versions[$package]}.zip";
                    check($item->build->cli === $sdkHash && $item->build->composer->$package === $versions[$package]
                        && $item->build->packages->$file === $proof['plugins']['archives'][$package], "Different build: $case");
                }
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
$proof['installedCli'] = $sdkHash;
file_put_contents('verified.json', json_encode($proof, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
echo "PASS: 14 installed suites on one SDK, catalog and driver revision\n";

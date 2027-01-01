<?php

declare(strict_types=1);

// The public runner passes a clean environment. Identify the release from
// the disposable installation and the resource scope from the kernel.
if (realpath($argv[0]) === __FILE__ && isset($argv[1])) {
    $release = trim(file_get_contents(dirname($argv[1]) . '/sdk-version'));
    if (!getenv('V1_RC') && preg_match('/^1\.0\.0-rc\.([3-7])$/D', $release, $match)) {
        putenv('V1_RC=' . (is_file(dirname($argv[1]) . '/integration-commit') ? 'integration' : $match[1]));
    }
    if (!getenv('V1_SCOPE')) {
        putenv('V1_SCOPE=/sys/fs/cgroup' . trim(explode(':', file_get_contents('/proc/self/cgroup'), 3)[2]));
    }
}
require_once __DIR__ . '/probe.php';
require_once __DIR__ . '/prepare-lab.php';

const SUPPLEMENTAL_TARGETS = [
    'linux' => ['persistence', 'incoming', 'providers', 'media'],
    'android' => ['persistence', 'incoming', 'panels', 'places', 'identity', 'cloud', 'payments', 'media'],
];

function supplementalArgs(array $argv): array
{
    ensure(count($argv) >= 6, 'Use CLI CATALOG REPORT --platform TARGET [--package SLUG] [--lab-only]');
    $args = ['platform' => [], 'package' => [], 'lab-only' => false];
    for ($i = 4; $i < count($argv); ++$i) {
        $flag = $argv[$i];
        if ($flag === '--lab-only') {
            ensure(!$args['lab-only'], 'Duplicate Lab flag');
            $args['lab-only'] = true;
            continue;
        }
        ensure(in_array($flag, ['--platform', '--package', '--objc-prefix', '--installed'], true)
            && isset($argv[$i + 1]) && !str_starts_with($argv[$i + 1], '-'), "Invalid option: $flag");
        $key = substr($flag, 2);
        $value = $argv[++$i];
        if (in_array($key, ['platform', 'package'], true)) {
            ensure(!in_array($value, $args[$key], true), "Duplicate value: $value");
            $args[$key][] = $value;
        } else {
            ensure(!isset($args[$key]) && is_dir($value), "Invalid directory: $flag");
            $args[$key] = realpath($value);
        }
    }
    ensure($args['platform'] && !array_diff($args['platform'], ['linux', 'android', 'windows', 'ios', 'macos']),
        'Unsupported target');
    return $args;
}

final class SupplementalSuite
{
    private array $report;
    private array $env;
    private array $pins;
    private array $names;
    private string $current;
    private string $tests;

    public function __construct(private string $cli, private string $catalog, private string $out,
        private string $work, private array $args)
    {
        [$version, $this->pins] = probeInputs($cli, $catalog);
        $this->names = $args['package'] ?: array_keys($this->pins);
        sort($this->names);
        ensure($this->names && !array_diff($this->names, array_keys($this->pins)), 'Unknown supplemental selection');
        if ($args['lab-only']) {
            ensure(count($args['platform']) === 1 && isset(SUPPLEMENTAL_TARGETS[$args['platform'][0]])
                && $this->names === array_keys($this->pins), 'Lab requires one supported target and all supplemental packages');
        }
        ensure(!file_exists($out) && !is_link($out) && realpath(dirname($out)) === dirname($out), 'Need a fresh report');
        mkdir($out, 0700);
        $this->tests = realpath(ROOT . '/tests');
        $this->report = [
            'command' => $_SERVER['argv'], 'host' => php_uname(), 'version' => $version,
            'runnerSha256' => hash_file('sha256', __FILE__), 'probeSha256' => hash_file('sha256', __DIR__ . '/probe.php'),
            'processRunnerSha256' => hash_file('sha256', "$this->tests/acceptance-process.php"),
            'androidBuildSha256' => hash_file('sha256', "$this->tests/android-libraries.php"),
            'installedRunnerSha256' => hash_file('sha256', "$this->tests/android.php"),
            'sdk' => hash_file('sha256', $cli), 'catalog' => hash_file('sha256', "$catalog/catalog.json"),
            'packages' => $this->names, 'cases' => [],
        ];
        if (in_array(getenv('V1_RC'), ['7', 'integration', 'stable'], true)) {
            $this->report += ['channel' => getenv('V1_RC') === '7' ? 'prerelease' : getenv('V1_RC'), 'distributable' => false,
                'revision' => labBuildIdentity($cli, $catalog)];
        }
        $this->env = [
            'SURFACE_TESTS' => $this->tests, 'SURFACE_SDK' => $cli, 'COMPOSER_DISABLE_NETWORK' => '1',
            'SURFACE_ANDROID_EPHEMERAL' => '1', 'SURFACE_GRADLE_OFFLINE' => '1', 'SURFACE_PLUGIN_CATALOG' => $catalog,
            'SURFACE_PLUGIN_CATALOG_SHA256' => $this->report['catalog'],
        ] + getenv();
        foreach (['SURFACE_PLUGIN_CACHE', 'SURFACE_RUNTIME', 'SURFACE_ANDROID_CAMERA_IMAGE', 'SURFACE_ANDROID_SMALL_DISPLAY'] as $key) {
            unset($this->env[$key]);
        }
    }

    private function save(): void
    {
        $this->report['counts'] = array_count_values(array_column($this->report['cases'], 'status'));
        writeJson("$this->out/results.tmp", $this->report);
        ensure(rename("$this->out/results.tmp", "$this->out/results.json"), 'Cannot save report');
    }

    private function run(array $argv, int $timeout = 900, array $env = []): void
    {
        $commands = &$this->report['cases'][$this->current]['commands'];
        $log = $this->current . '-' . count($commands) . '.log';
        $files = [];
        foreach ($argv as $file) {
            if (preg_match('/\.(php|sh|apk)$/D', $file) && is_file($file)) {
                $files[$file] = hash_file('sha256', $file);
            }
        }
        $commands[] = compact('argv', 'log', 'files') + ['cwd' => realpath(ROOT)];
        $cmd = &$commands[array_key_last($commands)];
        $this->save();
        try {
            captureAcceptance($cmd, $this->out, $env + $this->env, $timeout);
            ensure($cmd['exit'] === 0, "$log exit {$cmd['exit']}");
        } finally {
            $this->save();
        }
    }

    private function observe(string $name, array $packages, string $level, string $expected, Closure $action): void
    {
        $this->current = $name;
        $row = &$this->report['cases'][$name];
        $row = compact('name', 'level', 'packages', 'expected') + ['commands' => [], 'status' => 'NOT_RUN'];
        $this->save();
        $start = hrtime(true);
        try {
            $data = $action();
            ensure($row['commands'] && ($data['observations'] ?? 0) > 0, 'No observed results');
            $row += $data;
            $row['status'] = 'PASS';
        } catch (Throwable $error) {
            $row['status'] = $error instanceof AcceptanceBlocked ? 'BLOCKED' : 'FAIL';
            $row['reason'] = substr($error->getMessage(), 0, 600);
            if ($error instanceof AcceptanceInterrupted) {
                throw $error;
            }
        } finally {
            $row['seconds'] = round((hrtime(true) - $start) / 1e9, 2);
            $row['evidence'] = [];
            $folder = "$this->out/$name";
            if (is_dir($folder) && !is_link($folder)) {
                $rate = new RcStream();
                foreach (filesIn($folder) as $file => $path) {
                    ensure(!is_link($path), 'Unexpected evidence link');
                    $row['evidence']["$name/$file"] = $rate->digest($path);
                }
            }
            ksort($row['evidence']);
            $this->save();
            echo "$name {$row['status']} ", $row['reason'] ?? '', "\n";
        }
    }

    private function emulator(array $args, bool $small = false): void
    {
        $env = ['SURFACE_ANDROID_TEST_WORK' => "$this->work/avd-$this->current"];
        if ($small) {
            $env['SURFACE_ANDROID_SMALL_DISPLAY'] = '1';
        }
        $this->run(['bash', "$this->tests/run-android-emulator.sh", 'suite', PHP_BINARY, ...$args], 2400, $env);
    }

    private function driver(string $name): string
    {
        $file = __DIR__ . "/$name.php";
        if (!is_file($file)) {
            throw new AcceptanceBlocked("Missing local driver: $name");
        }
        return $file;
    }

    private function verifyBuild(object $build, string $group): void
    {
        ensure($build->cli === $this->report['sdk'] && $build->name === $group, 'Mismatched SDK or fixture');
        foreach (PROBE_GROUPS[$group] as $slug) {
            $pin = $this->pins[$slug];
            ensure($build->composer->{"surfacephp/$slug"} === $pin->version
                && $build->packages->{"$slug-$pin->version.zip"} === $pin->sha256, "Wrong package: $slug");
        }
    }

    private function probe(string $target, string $group): array
    {
        $folder = "$this->work/$this->current";
        $evidence = "$this->out/$this->current";
        if ($target === 'linux' && in_array($group, ['media', 'providers'], true)) {
            $this->run([PHP_BINARY, $this->driver($group), $this->cli, $this->catalog, $evidence], 1280);
            $result = readJson("$evidence/results.json");
            $this->verifyBuild($result->build, $group);
            ensure(array_all((array) $result->cases, fn($case) => $case->status === 'PASS'), 'Failed service case');
            return ['observations' => count((array) $result->cases), 'build' => $result->build];
        }
        if ($target === 'android' && $group === 'media') {
            $this->run([PHP_BINARY, $this->driver('mobile-media'), $this->cli, $this->catalog, $evidence], 2400,
                ['SURFACE_ANDROID_TEST_WORK' => "$this->work/media-emulator", 'SURFACE_ANDROID_SMALL_DISPLAY' => '1']);
            $result = readJson("$evidence/results.json");
            $build = readJson("$evidence/build.json");
            $this->verifyBuild($build, $group);
            ensure($result->installed->apkSha256 === $build->android && $result->apk === $build->android
                && $result->status === 'PASS' && (array) $result->files && (array) $result->streams, 'Missing playback');
            return ['observations' => count($result->steps), 'build' => $build];
        }
        $this->run([PHP_BINARY, $this->driver('probe'), $this->cli, $this->catalog, $folder, $group, '--platform', $target], 1800);
        $build = readJson("$folder/results.json");
        $this->verifyBuild($build, $group);
        if ($target === 'linux') {
            removeTree("$folder/Проект Ω");
            $this->run([PHP_BINARY, $this->driver($group), ...($group === 'persistence' ? ['linux'] : []), "$folder/bundle", $evidence]);
        } elseif ($group === 'persistence') {
            $apk = "$folder/persistence.apk";
            ensure(hash_file('sha256', $apk) === $build->android, 'Changed persistence APK');
            $this->emulator([$this->driver('persistence'), 'android', $apk, $evidence]);
        } else {
            $args = [$this->driver('mobile-probe'), $group, $folder, $evidence];
            if ($group === 'incoming') {
                $sender = "$this->work/sender.apk";
                $this->run(['bash', __DIR__ . '/sender/build.sh', $sender]);
                $args[] = $sender;
            }
            $this->emulator($args, $group !== 'incoming');
        }
        $result = readJson("$evidence/results.json");
        if ($target === 'linux' && $group === 'incoming') {
            ensure(array_all((array) $result->cases, fn($case) => $case->status === 'PASS'), 'Incoming failures');
            $observations = count((array) $result->cases);
        } else {
            ensure($result->status === 'PASS', 'Probe did not complete');
            if ($target === 'android') {
                ensure($result->apk === $build->android && $result->installed->apkSha256 === $build->android, 'Changed APK');
            }
            $observations = count($group === 'persistence' ? $result->requests : $result->steps);
        }
        return compact('observations', 'build');
    }

    private function lab(string $target): array
    {
        $project = "$this->work/lab-$target";
        $folder = "$project-build";
        $out = "$this->out/lab-$target";
        $this->run([PHP_BINARY, $this->driver('prepare-lab'), $this->cli, $this->catalog, $project]);
        if ($target === 'android') {
            $this->run([PHP_BINARY, $this->driver('build-lab'), $this->cli, $project, $folder], 2400);
            $build = readJson("$folder/results.json");
            $this->emulator([$this->driver('lab-android'), "$folder/lab.apk", $out,
                in_array($this->report['version'], ['1.0.0-rc.6', '1.0.0-rc.7', '1.0.0'], true) ? '100' : '50']);
            $this->run([PHP_BINARY, $this->driver('lab-preview'), $this->cli, $project, $folder, "$out/preview"], 2400);
            ensure(readJson("$out/installed.json")->apkSha256 === $build->cases->lab->apkSha256, 'Different installed Lab');
            ensure(readJson("$out/preview/results.json")->status === 'PASS', 'Lab preview failed');
            return compact('build') + ['observations' => 2];
        }
        $this->run([$this->cli, 'build', $project, $folder]);
        $rows = readJson("$folder/app/vendor/composer/installed.json")->packages;
        $packages = array_column($rows, 'version', 'name');
        $expected = [];
        foreach (readJson(ROOT . '/scripts/component-versions.json')->plugins as $slug => $version) {
            $expected["surfacephp/$slug"] = $version;
        }
        foreach ($this->pins as $slug => $pin) {
            $expected["surfacephp/$slug"] = $pin->version;
        }
        ensure(count($rows) === count($expected) && $packages == $expected && !file_exists("$folder/app/.surface/lab"),
            'Incorrect Lab package set or leaked host verifier');
        $files = [];
        $rate = new RcStream();
        foreach (labSources($this->report['version']) as $name => $source) {
            $files["app/$name"] = $rate->digest("$folder/app/$name");
            ensure($files["app/$name"] === $rate->digest($source), "Different bundled Lab input: $name");
        }
        foreach (['surface.bin',
            ...array_map(fn($path) => 'lib/plugins/' . basename($path), glob("$folder/lib/plugins/*.so"))] as $file) {
            $files[$file] = $rate->digest("$folder/$file");
        }
        removeTree($project);
        $this->run([PHP_BINARY, $this->driver('lab-gui'), $folder, $out]);
        $keys = array_keys((array) readJson("$out/report.json"));
        sort($keys);
        ensure($keys === ['sqlite', 'sync'], 'Missing Lab restart observations');
        return ['build' => compact('packages', 'files'), 'observations' => count($keys)];
    }

    private function apple(string $target): void
    {
        $tests = __DIR__ . '/apple-mocks';
        $fixtures = $target === 'macos' ? "$tests/macos" : $tests;
        $relative = $target === 'macos' ? 'native/macos/plugin.m' : 'native/apple-mobile/Plugin.m';
        $selected = [];
        $name = "$target-callbacks";
        foreach ($this->names as $slug) {
            $pin = $this->pins[$slug];
            $file = "$this->catalog/packages/$slug-$pin->version.zip";
            ensure(hash_file('sha256', $file) === $pin->sha256, "Unexpected package: $slug");
            $zip = apkFile($file);
            try {
                $index = $zip->locateName($relative);
                if ($index === false) {
                    $this->report['cases']["$name-$slug"] = ['status' => 'N/A', 'level' => 'analysis',
                        'packages' => [$slug], 'reason' => "No Objective-C callback bridge for $target"];
                } else {
                    $selected[$slug] = rcZipDigest($zip, $index, new RcStream());
                }
            } finally {
                $zip->close();
            }
        }
        if (!$selected) {
            return;
        }
        $this->observe($name, array_keys($selected), 'unit/mock', 'Installed callbacks with synthetic providers',
            function () use ($target, $name, $selected, $tests, $fixtures, $relative) {
                if (!isset($this->args['installed'], $this->args['objc-prefix'])) {
                    throw new AcceptanceBlocked('Missing installed sources or Objective-C test runtime');
                }
                $installed = $this->args['installed'];
                $report = "$this->out/$name/callbacks.json";
                $cmd = [PHP_BINARY, "$this->tests/apple-callbacks.php", '--target', $target, '--prefix', $this->args['objc-prefix'],
                    '--plugins', $installed, '--tests', $tests, '--report', $report];
                foreach ($selected as $slug => $hash) {
                    if (!is_file("$fixtures/$slug.m")) {
                        throw new AcceptanceBlocked("No callback fixture: $slug");
                    }
                    ensure(hash_file('sha256', "$installed/$slug/$relative") === $hash, 'Mismatched installed callback');
                    array_push($cmd, '--package', $slug);
                }
                $this->run($cmd);
                $result = readJson($report);
                ensure($result->target === $target && $result->level === 'unit/mock'
                    && count((array) $result->cases) === count($selected), 'Missing callback results');
                foreach ($selected as $slug => $hash) {
                    $case = $result->cases->$slug;
                    ensure($case->status === 'PASS' && $case->source === $hash, 'Wrong callback result');
                }
                return ['sources' => $selected, 'observations' => count($selected)];
            });
    }

    public function execute(): int
    {
        foreach ($this->args['platform'] as $target) {
            if (in_array($target, ['macos', 'ios'], true)) {
                $this->apple($target);
                continue;
            }
            if (!isset(SUPPLEMENTAL_TARGETS[$target])) {
                $this->observe($target, $this->names, 'runtime', 'Native results',
                    fn() => throw new AcceptanceBlocked('Missing supplemental runtime host'));
                continue;
            }
            if (!$this->args['lab-only']) {
                $covered = [];
                foreach (SUPPLEMENTAL_TARGETS[$target] as $group) {
                    $packages = PROBE_GROUPS[$group];
                    array_push($covered, ...$packages);
                    if (array_intersect($this->names, $packages)) {
                        $level = $target === 'android' ? 'emulator' : ($group === 'providers' ? 'runtime/mock' : 'runtime');
                        $this->observe("$target-$group", $packages, $level, "Standalone fixture: $group",
                            fn() => $this->probe($target, $group));
                    }
                }
                foreach (array_diff($this->names, $covered) as $slug) {
                    $this->report['cases']["$target-$slug"] = ['packages' => [$slug], 'status' => 'N/A',
                        'level' => 'analysis', 'reason' => 'No implementation in the platform matrix'];
                }
            }
            if ($this->names === array_keys($this->pins)) {
                $this->observe("lab-$target", $this->names, $target === 'android' ? 'emulator' : 'runtime',
                    'Lab restart and persistence' . ($target === 'android' ? ', QR and reload' : ''), fn() => $this->lab($target));
            }
        }
        $this->save();
        return (int) (!$this->report['cases'] || array_diff(array_keys($this->report['counts']), ['PASS', 'N/A']));
    }
}

if (realpath($argv[0]) === __FILE__) {
    umask(0077);
    isolatedProbe();
    interruptAcceptance();
    $args = supplementalArgs($argv);
    $work = temporary(sys_get_temp_dir(), 'surface-additional-');
    try {
        $status = (new SupplementalSuite(realpath($argv[1]), realpath($argv[2]), $argv[3], $work, $args))->execute();
    } finally {
        removeTree($work);
    }
    exit($status);
}

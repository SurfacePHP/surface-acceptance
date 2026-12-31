<?php

declare(strict_types=1);

require_once __DIR__ . '/media.php';

function mediaSink(string $out): Closure
{
    return static function ($client, $method, $path, $headers, $body) use ($out): void {
        $name = substr($path, 1);
        ensure($method === 'POST' && isset(MEDIA_OUTPUT[$name]) && strlen($body) > 0 && strlen($body) < 8 * 1024 * 1024
            && $headers['content-type'] === (str_ends_with($name, '.jpg') ? 'image/jpeg' : 'video/mp4'), 'Bad media upload');
        $stream = fopen("$out/files/$name", 'xb');
        ensure(fwrite($stream, $body) === strlen($body) && fclose($stream), 'Truncated media upload');
        file_put_contents("$out/uploads", "$name\n", FILE_APPEND);
        fixtureReply($client, 'ok', type: 'text/plain');
    };
}

function mediaTestSdk(string $home, string $sdk): array
{
    $target = "$home/SDK";
    $rate = new RcStream();
    foreach (filesIn($sdk) as $name => $file) {
        $dest = "$target/$name";
        directory(dirname($dest));
        $stream = fopen($file, 'rb');
        try {
            rcWriteMember($stream, $dest, filesize($file), fileperms($file) & 0777, $rate);
        } finally {
            fclose($stream);
        }
    }
    $name = 'android/res/xml/surface_network_security.xml';
    $xml = "$target/$name";
    $config = file_get_contents($xml);
    ensure(substr_count($config, '</network-security-config>') === 1 && !str_contains($config, 'cleartextTrafficPermitted="true"'),
        'Unexpected SDK network policy');
    $cert = "$target/android/res/raw/media_test_ca.pem";
    directory(dirname($cert));
    ensure(!file_exists($cert) && copy("$home/ca.pem", $cert), 'Unexpected test certificate');
    $policy = <<<'XML'
        <domain-config cleartextTrafficPermitted="false">
            <domain>127.0.0.1</domain>
            <trust-anchors><certificates src="@raw/media_test_ca" /></trust-anchors>
        </domain-config>
        </network-security-config>
        XML;
    file_put_contents($xml, str_replace('</network-security-config>', $policy, $config));
    ensure(file_get_contents("$sdk/$name") === $config, 'Changed original network policy');
    return ['originalConfig' => hash('sha256', $config), 'config' => $rate->digest($xml), 'ca' => $rate->digest($cert)];
}

if (realpath($argv[0]) !== __FILE__) {
    return;
}
umask(0077);
isolatedProbe();
interruptAcceptance();
ensure(getenv('SURFACE_ANDROID_EPHEMERAL') === '1' && getenv('SURFACE_ANDROID_TEST_WORK')
    && ($argc === 4 || ($argc === 6 && $argv[4] === '--profile' && in_array($argv[5], ['all', 'pipeline', 'playback'], true))),
    'Use the isolated emulator with CLI CATALOG OUTPUT [--profile all|pipeline|playback]');
$cli = realpath($argv[1]);
$catalog = realpath($argv[2]);
$out = $argv[3];
$profile = $argv[5] ?? 'all';
ensure(!is_link($out) && !file_exists($out) && realpath(dirname($out)) === dirname($out), 'Expected new output directory');
directory("$out/files");
$home = temporary(realpath(sys_get_temp_dir()), 'surface-media3-');
try {
    $server = fixtureServer($home);
    $samples = mediaSamples($home, 62);
    $config = mediaTestSdk($home, dirname($cli));
    $build = "$home/probe";
    $info = buildProbe("$home/SDK/" . basename($cli), $catalog, $build, 'media', ['android'], samples: "$home/source");
    $apk = apkFile("$build/media.apk");
    try {
        $pem = file_get_contents("$home/ca.pem");
        $anchors = [];
        foreach (apkEntries($apk) as $file => $index) {
            ensure(!preg_match('/\.(key|csr|p12)$/iD', $file), 'Unexpected key in APK');
            if (str_starts_with($file, 'res/') && $apk->statIndex($index)['size'] === strlen($pem)
                && $apk->getFromIndex($index) === $pem) {
                $anchors[] = $file;
            }
        }
        ensure(count($anchors) === 1, 'Expected exactly one test CA');
    } finally {
        $apk->close();
    }
    writeJson("$out/build.json", $info + $config + ['testScope' => 'Emulator only: temporary trust anchor for HTTPS 127.0.0.1',
        'caResource' => $anchors[0], 'samples' => $samples, 'catalog' => hash_file('sha256', "$catalog/catalog.json"),
        'probe' => hash_file('sha256', __FILE__), 'validation' => hash_file('sha256', __DIR__ . '/media.php')]);
    removeTree("$home/SDK");
    removeTree("$build/Проект Ω");
    $sink = stream_socket_server('tcp://127.0.0.1:0');
    $run = static function () use ($server, $sink, $home, $profile, $out, $build) {
        $tests = realpath(ROOT . '/tests');
        $cmd = ['argv' => ['bash', "$tests/run-android-emulator.sh", 'suite', PHP_BINARY, __DIR__ . '/mobile-probe.php',
            'media', $build, $out, fixturePort($server), fixturePort($sink), $profile], 'cwd' => $home, 'log' => 'device.log'];
        captureAcceptance($cmd, $out, ['SURFACE_TESTS' => $tests] + getenv(), 1800);
        return $cmd['exit'];
    };
    $errors = [];
    try {
        $exit = withFixture($server, "$home/player", mediaHandler($home),
            fn() => withFixture($sink, "$home/sink", mediaSink($out), $run, false));
    } catch (AcceptanceInterrupted $error) {
        throw $error;
    } catch (Throwable $error) {
        $exit = 1;
        $errors[] = $error->getMessage();
    }
    $report = is_file("$out/results.json") ? (array) readJson("$out/results.json") : [];
    $report['streams'] = is_file("$home/events") ? file("$home/events", FILE_IGNORE_NEW_LINES) : [];
    $report['posts'] = is_file("$out/uploads") ? file("$out/uploads", FILE_IGNORE_NEW_LINES) : [];
    $report['serverErrors'] = $errors;
    $report['files'] = [];
    if ($profile !== 'playback') {
        foreach ($report['posts'] as $name) {
            try {
                $report['files'][] = inspectMedia("$out/files/$name", $name);
            } catch (Throwable $error) {
                $errors[] = "$name: " . $error->getMessage();
            }
        }
        if (array_diff(array_keys(MEDIA_OUTPUT), $report['posts'])) {
            $errors[] = 'Missing conversion outputs';
        }
    }
    if ($profile !== 'pipeline' && array_diff(['movie.mp4', 'bad.mp4', 'index.m3u8', 'part00.ts', 'part01.ts'], $report['streams'])) {
        $errors[] = 'Missing HTTPS MP4 or HLS requests';
    }
    if ($exit || $errors || ($report['status'] ?? null) !== 'PASS' || ($report['installed']->apkSha256 ?? null) !== $info['android']) {
        $report['status'] = 'FAIL';
        $report['validationErrors'] = $errors;
    }
    writeJson("$out/results.json", $report);
    echo 'Media3: ', $report['status'], ', uploads ', count($report['posts']), ', requests ', count($report['streams']), "\n";
} finally {
    if (isset($sink)) {
        fclose($sink);
    }
    if (isset($server)) {
        fclose($server);
    }
    removeTree($home);
}
exit((int) ($report['status'] !== 'PASS'));

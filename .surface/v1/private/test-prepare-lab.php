<?php

declare(strict_types=1);

require_once __DIR__ . '/build-lab.php';
require_once ROOT . '/tests/support.php';

umask(0077);
ensure(getenv('V1_SCOPE') && trim(output(['ip', 'route'])) === ''
    && ($argc === 3 || ($argc === 5 && $argv[3] === '--jvm' && is_file($argv[4]))),
    'Use isolated loopback with the public release folder and private catalog [--jvm ANDROID_JSON_JAR]');
$release = realpath($argv[1]);
$catalog = realpath($argv[2]);
$project = getenv('V1_RC') === 'integration' ? realpath(ROOT) : dirname(__DIR__, 3);
$temp = workspace('lab-cli');
$sdk = "$temp/cli";
directory("$sdk/templates");
foreach (['cli.php', 'plugins.php', 'local-plugins.php', 'preview-server.php', 'preview-worker.php', 'watch-project.php'] as $file) {
    copy(ROOT . "/scripts/$file", "$sdk/$file");
}
foreach (['composer.json', 'app.php'] as $file) {
    copy(ROOT . "/templates/$file", "$sdk/templates/$file");
}
copy(ROOT . '/scripts/surface-cli.sh', "$sdk/surface");
chmod("$sdk/surface", 0700);
symlink(PHP_BINARY, "$sdk/php.bin");
foreach (['autoload.php', 'composer.lock', ...array_map(fn($path) => "src/$path", array_keys(iterator_to_array(filesIn(ROOT . '/src'))))] as $file) {
    ensure(hash_file('sha256', ROOT . "/$file") === hash_file('sha256', "$project/$file"), "SDK differs: $file");
}
symlink($project, "$sdk/sdk");
file_put_contents("$sdk/sdk-version", readJson(ROOT . '/scripts/component-versions.json')->sdk);
if (getenv('V1_RC') === 'integration') {
    $revision = trim(output(['git', '--no-replace-objects', 'rev-parse', 'HEAD'], ROOT));
    $receipt = readJson(dirname($release) . '/receipt.json');
    ensure($receipt->sha === $revision && $receipt->channel === 'integration' && $receipt->distributable === false
        && $receipt->files->{'catalog/catalog.json'} === hash_file('sha256', "$release/catalog/catalog.json"),
        'Different public rehearsal');
    file_put_contents("$sdk/integration-commit", "$revision\n");
}
file_put_contents("$sdk/catalog.sha256", hash_file('sha256', "$release/catalog/catalog.json"));
putenv("SURFACE_LOCAL_RELEASE=$release");
putenv("SURFACE_SDK=$sdk/surface");
putenv('TMPDIR=/dev/shm');
$dir = workspace('lab-session');
$app = "$dir/Preview Ω";
prepareLab("$sdk/surface", $catalog, $app);
if (in_array(getenv('V1_RC'), ['5', '6', 'integration'], true)) {
    echo output([PHP_BINARY, ROOT . '/packages/exercise.php', $app]);
}
if (in_array(getenv('V1_RC'), ['6', 'integration'], true)) {
    [$full] = labVersions($app, false);
    [$mobile, $entries] = labVersions($app, true);
    [$registry] = labRegistry($entries);
    ensure(count($full) === 100 && $full === $mobile && count($registry) === 47
        && !array_diff_key(labRoutes('1.0.0-rc.6'), $registry), 'Incomplete Lab mobile registry');
    echo "PASS Lab manifests: 100 full, 100 mobile, 47 Android bridges\n";
    echo output([PHP_BINARY, __DIR__ . '/test-lab-catalog.php', $app, "$sdk/sdk/autoload.php"]);
}
$lab = "$app/.surface/lab";
ensure(readJson("$app/composer.json")->extra->surfacephp->devClient == (object) labRoutes(trim(file_get_contents("$sdk/sdk-version"))),
    'Changed host routes');
echo output([PHP_BINARY, __DIR__ . '/webauthn/test.php', "$lab/webauthn/vendor"]);
foreach (['usb', 'android', 'ios'] as $mode) {
    $process = proc_open([PHP_BINARY, "$app/start.php", $mode],
        [STDIN, ['pipe', 'w'], STDERR], $pipes, $app);
    try {
        $pair = "$lab/$mode-pair.txt";
        $qr = "$lab/$mode-qr.png";
        until(fn() => is_file($pair) && filesize($pair) > 43 || !proc_get_status($process)['running'], 'Lab readiness', 16);
        ensure(is_file($pair) && (fileperms($pair) & 0777) === 0600, 'Missing private pairing file');
        [$url, $token] = file($pair, FILE_IGNORE_NEW_LINES);
        ensure(strlen($token) === 43 && str_starts_with($url, 'http://127.0.0.1:') && is_file($qr)
            && (fileperms($qr) & 0777) === 0600 && file_get_contents($qr, length: 8) === "\x89PNG\r\n\x1a\n",
            'Invalid session');
        $uri = 'surfacego://connect?' . http_build_query(['server' => $url, 'token' => $token]);
        ensure(hash_equals($uri, trim(output(['zbarimg', '--nodbus', '--quiet', '--raw', $qr]))), 'Wrong pairing QR');
        ensure(trim(fgets($pipes[1])) === "$mode: $url • Surface Lab ready • $pair", 'Unexpected preview output');
    } finally {
        stopTest($process);
    }
    ensure(!file_exists($pair) && !file_exists($qr), 'Leaked pairing data');
    echo "PASS $mode: loopback preview, private pairing and cleanup\n";
}
if ($argc === 5) {
    $installed = "$app/vendor/surfacephp";
    $output = output([PHP_BINARY, __DIR__ . '/jvm/suite.php', 'all', realpath($argv[4]), '--source', $installed]);
    echo $output;
    preg_match_all('/^(\d+) calls, \1 completions, 0 failed scenarios$/m', $output, $counts);
    ensure($counts[1] === ['84', '36', '64', '41'] && preg_match_all('/^PASS /m', $output) === 40,
        'Incomplete installed JVM checks');
    echo "PASS installed callbacks: 40 scenarios, 225 completions\n";
}

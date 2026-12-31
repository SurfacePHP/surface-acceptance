<?php
declare(strict_types=1);

use Surface\App;

require __DIR__ . '/webauthn/source.php';
require_once ROOT . '/tests/support.php';
ensure(getenv('V1_SCOPE') && in_array(getenv('V1_RC'), ['6', 'integration'], true)
    && trim(output(['ip', 'route'])) === '' && $argc === 3,
    'Use guarded RC.6 Lab with isolated loopback');
$appDir = realpath($argv[1]);
$home = workspace('lab-catalog');
foreach (['HOME', 'XDG_CACHE_HOME', 'SURFACE_DATA_DIR'] as $key) {
    directory("$home/$key");
    putenv("$key=$home/$key");
}
putenv('LAB_OS');
putenv('SURFACE_PREVIEW_HOST');
putenv("SURFACE_AUTOLOAD=$argv[2]");

// This process checks the PHP workflow only. No requests go to hardware.
function labFixturePng(string $pixel = "\0\xff\0\xff"): string
{
    $chunk = static fn($type, $data) => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
    return "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', 1, 1, 8, 6, 0, 0, 0))
        .$chunk('IDAT', gzcompress("\0".$pixel)).$chunk('IEND', '');
}

function surface_native_call(string $plugin, string $operation, string $payload): string
{
    if ($plugin === 'battery' && isset($GLOBALS['labBatteryQueue'])) {
        $queue = &$GLOBALS['labBatteryQueue'];
        ensure($queue !== [], 'Unexpected repeat battery request');
        [$expected, $reply] = array_shift($queue);
        ensure($operation === $expected && ($operation !== 'poll'
            || json_decode($payload, true, flags: JSON_THROW_ON_ERROR) === ['request' => 'lab-pending']),
            'Unexpected battery request or handle');
        return json_encode($reply, JSON_THROW_ON_ERROR);
    }
    $value = match ("$plugin/$operation") {
        'device/info' => ['platform' => 'linux', 'architecture' => 'x86_64', 'family' => 'desktop'],
        'battery/status' => ['percent' => 73, 'charging' => true],
        'sensors/available' => ['accelerometer' => true, 'gyroscope' => false],
        'geocoding/available' => false,
        'printing/available' => true,
        'in_app_review/backend' => 'storekit',
        'audio_recorder/status' => ['state' => 'idle', 'granted' => false],
        'image_cropper/crop' => base64_encode(labFixturePng()),
        default => throw new LogicException("Unexpected Lab request: $plugin/$operation"),
    };
    return json_encode(['ok' => true, 'value' => $value], JSON_THROW_ON_ERROR);
}

require "$appDir/app.php";
$green = labFixturePng();
labGreenPixel(base64_encode($green));
foreach ([substr($green, 0, 24), substr($green, 0, -12), $green.'x', substr_replace($green, '!', 30, 1),
    labFixturePng("\xff\0\0\xff"), labFixturePng("\0\xff\0\0")] as $invalid) {
    try {
        labGreenPixel(base64_encode($invalid));
        throw new LogicException('Invalid crop accepted');
    } catch (RuntimeException $error) {
        ensure($error->getMessage() === 'Результат отличается от ожидаемого', 'Unexpected crop failure');
    }
}
echo "PASS simulated PNG: green pixel, six invalid crops rejected\n";
$routes = (array) readJson("$appDir/composer.json")->extra->surfacephp->devClient;
$preview = new Surface\PreviewPlugins($routes);
$allows = ['audio_recorder' => 'status', 'battery' => 'status', 'geocoding' => 'available',
    'image_cropper' => 'crop', 'in_app_review' => 'backend', 'printing' => 'available', 'sensors' => 'available'];
$denies = ['audio_recorder' => 'start', 'battery' => 'poll', 'geocoding' => 'search', 'image_cropper' => 'poll',
    'in_app_review' => 'request', 'printing' => 'pdf', 'sensors' => 'read', 'path_provider' => 'directories'];
foreach ([[true, $allows], [false, $denies], [false, ['audio_recorder' => 'permission']]] as [$allow, $operations]) {
    foreach ($operations as $plugin => $operation) {
        $id = "$plugin-$operation";
        $reply = [];
        $snapshot = (object) ['calls' => [(object) ['method' => 'Preview.plugin', 'id' => $id,
            'arguments' => [$plugin, $operation, new stdClass()]]]];
        $preview->process($snapshot, static function (array $answer) use (&$reply) {
            $reply[] = $answer;
        });
        Surface\NativeRequest::tick();
        ensure(!$snapshot->calls && count($reply) === 1 && $reply[0]['id'] === $id && $reply[0]['ok'] === $allow
            && ($allow || str_contains($reply[0]['error'], "does not support $plugin.$operation.")), "Wrong route: $id");
    }
}
echo "PASS simulated preview: seven routes, nine denied operations\n";
$cases = array_merge(...array_values(labCatalog()));
$expected = array_map('basename', array_keys((array) readJson(ROOT . '/packages/versions.json')));
ensure(count($cases) === 50 && !array_diff($expected, array_keys($cases))
    && count(array_merge(...array_values(labGroups()))) === 100, 'Lab catalog differs from the SDK');
function testMenu(string $snapshot, int $expected): void
{
    preg_match_all('/"id"\s*:\s*"test-([a-z0-9-]+)"/', $snapshot, $ids);
    ensure(count($ids[1]) === $expected && count(array_unique($ids[1])) === $expected, 'Wrong number of visible checks');
}
testMenu(App::snapshot(), 100);
testMenu(App::dispatch('standard', 'click'), 33);
testMenu(App::dispatch('standard', 'click'), 100);
foreach ([1, 2] as $pass) {
    foreach ($cases as $slug => [$label]) {
        App::dispatch("test-$slug", 'click');
        $screen = json_decode(App::dispatch('do-run', 'click'), flags: JSON_THROW_ON_ERROR);
        if (Surface\NativeRequest::hasPending()) {
            ensure(App::tick() !== null && !Surface\NativeRequest::hasPending(), "Incomplete callback: $slug");
        }
        if ($slug === 'app-info') {
            ensure(count($screen->calls) === 1 && $screen->calls[0]->method === 'App.info', 'Wrong app info request');
            App::dispatch('', '__service_result', ['id' => $screen->calls[0]->id, 'ok' => true,
                'value' => $pass === 1 ? ['development' => false, 'name' => 'Lab', 'version' => '1.2.3'] : null]);
            ensure($message->value === ($pass === 1 ? 'Lab · 1.2.3' : 'Данные приложения недоступны'), 'Wrong info');
        }
        ensure(!$busy->value && $message->value !== '' && !str_starts_with($message->value, 'Ошибка:')
            && !str_contains($message->value, 'Пропусти'), "Failed $slug: ".$message->value);
        App::dispatch('back', 'click');
    }
    testMenu(App::snapshot(), 100);
    ensure(!is_file(reportPath('linux')), 'Manual grades must not be generated by automatic tests');
    echo "PASS Lab PHP $pass: 100/33/100, 50 additional actions, simulated native services, no grades\n";
}
App::dispatch('test-app-info', 'click');
$first = json_decode(App::dispatch('do-run', 'click'), flags: JSON_THROW_ON_ERROR)->calls[0]->id;
App::dispatch('back', 'click');
App::dispatch('test-app-info', 'click');
$second = json_decode(App::dispatch('do-run', 'click'), flags: JSON_THROW_ON_ERROR)->calls[0]->id;
App::dispatch('', '__service_result', ['id' => $first, 'ok' => false, 'error' => 'stale']);
ensure($busy->value && !str_contains($message->value, 'stale'), 'Late callback changed a new screen');
App::dispatch('', '__service_result', ['id' => $second, 'ok' => true, 'value' => ['development' => 'bad']]);
ensure(!$busy->value && $message->value === 'Ошибка: Invalid App.info response.', 'Malformed metadata accepted');
$retry = json_decode(App::dispatch('do-run', 'click'), flags: JSON_THROW_ON_ERROR)->calls[0]->id;
App::dispatch('', '__service_result', ['id' => $retry, 'ok' => true, 'value' => ['development' => false, 'id' => 'Lab', 'build' => 7]]);
ensure(!$busy->value && $message->value === 'Lab · Build 7' && !is_file(reportPath('linux')), 'App Info retry failed');
echo "PASS simulated App Info: late completion, malformed response and retry\n";
try {
    App::dispatch('', '__service_result', ['id' => $retry, 'ok' => true, 'value' => null]);
    throw new LogicException('Accepted duplicate App Info callback');
} catch (InvalidArgumentException $error) {
    ensure(str_contains($error->getMessage(), 'already completed'), 'Wrong duplicate completion failure');
}
App::dispatch('back', 'click');
$labBatteryQueue = [
    ['status', ['ok' => true, 'value' => ['request' => 'lab-pending']]],
    ['poll', ['ok' => true, 'value' => ['done' => false]]],
    ['poll', ['ok' => true, 'value' => ['done' => true, 'value' => ['percent' => 64, 'charging' => false]]]],
    ['status', ['ok' => false, 'error' => 'unavailable']],
    ['status', ['ok' => true, 'value' => ['percent' => 101, 'charging' => false]]],
    ['status', ['ok' => true, 'value' => ['percent' => 0, 'charging' => true]]],
];
App::dispatch('test-battery', 'click');
App::dispatch('do-run', 'click');
ensure($busy->value && App::tick() === null && Surface\NativeRequest::hasPending(), 'Premature battery completion');
App::dispatch('back', 'click');
App::dispatch('test-battery', 'click');
ensure(App::tick() !== null && !$busy->value && $message->value === '' && !Surface\NativeRequest::hasPending(),
    'Stale native request changed a new screen');
foreach (['unavailable', 'Результат отличается', '0%'] as $expected) {
    App::dispatch('do-run', 'click');
    App::tick();
    ensure(!$busy->value && str_contains($message->value, $expected)
        && ($expected === '0%' ? $message->value === '0%' : str_starts_with($message->value, 'Ошибка:')),
        "Unexpected battery result: $message->value");
}
ensure(!$labBatteryQueue && !Surface\NativeRequest::hasPending() && !is_file(reportPath('linux')), 'Unfinished Lab lifecycle');
echo "PASS simulated battery: pending, late callback, unavailable, invalid reading and retry at 0%\n";

<?php

declare(strict_types=1);

require (getenv('SURFACE_TESTS') ?: getcwd() . '/tests') . '/android.php';
ensure(
    getenv('SURFACE_ANDROID_EPHEMERAL') === '1' && getenv('ANDROID_SERIAL') === 'emulator-5560'
    && getenv('ADB_SERVER_PORT') === '5038' && getenv('SURFACE_ANDROID_TEST_WORK'), 'Expected disposable AVD',
);
[, $profile, $folder, $evidence] = $argv;
$expected = readJson("$folder/results.json");
$apk = "$folder/$profile.apk";
ensure(
    $expected->name === $profile && $expected->app === "dev.surfacephp.$profile"
    && hash_file('sha256', $apk) === $expected->android, 'Unexpected test APK',
);
android($expected->app, $evidence);
ensure(deviceShell('getprop', 'ro.kernel.qemu') === '1', 'Expected emulator');
$report = [
    'device' => deviceShell('getprop', 'ro.build.fingerprint'), 'apk' => $expected->android,
    'display' => [deviceShell('wm', 'size'), deviceShell('wm', 'density')],
    'packages' => $expected->packages,
    'app' => $expected->sourceSha256, 'runner' => hash_file('sha256', __FILE__), 'steps' => [],
];

function step(string $label, ?string $expect = null, int $timeout = 20, bool $tap = true): void
{
    global $report;
    $expect ??= "$label verified";
    $i = count($report['steps']);
    if ($tap) {
        $button = appButton($label);
        ensure(str_contains(focus(), PACKAGE), 'App lost focus before ' . $label);
        if (PACKAGE === 'dev.surfacephp.media') {
            // The PiP floats above the right side of the full-width buttons.
            preg_match_all('/-?\d+/', $button['bounds'], $values);
            [$left, $top, $right, $bottom] = array_map('intval', $values[0]);
            ensure($right > $left && $bottom > $top, 'Empty playback control');
            tap($left + ($right - $left) / 6, ($top + $bottom) / 2);
        } else {
            tapNode($button);
        }
    }
    until(static function () use ($expect): bool {
        foreach (nodes() as $node) {
            if ($node['package'] !== PACKAGE) continue;
            ensure(!str_starts_with($node['text'], 'Failed:'), $node['text']);
            if ($node['text'] === $expect) return true;
        }
        return false;
    }, $expect, $timeout);
    $file = capture("$i-$label");
    $report['steps'][] = ['action' => $label, 'expected' => $expect, 'result' => $expect,
        'image' => basename($file), 'sha256' => hash_file('sha256', $file)];
    echo "$i $expect\n";
    writeJson(ARTIFACTS . '/results.json', $report);
}

function mediaPlaying(string $name, bool $playing): void
{
    until(static function () use ($name, $playing) {
        $sessions = deviceShell('dumpsys', 'media_session');
        file_put_contents(ARTIFACTS . "/session-$name.txt", $sessions);
        $package = preg_quote(PACKAGE, '/');
        $state = $playing ? '(?:PLAYING\()?3' : '(?:PAUSED\()?2';
        return preg_match("/package=$package\\s(?:(?!\\n\\s*package=).)*?state=$state\\b/s", $sessions) === 1;
    }, "Session: $name", 22);
}

function emulatorFrame(string $name): string
{
    // Read the composited display from the isolated emulator. On API 35
    // screencap can block in Binder for the length of a SurfaceView movie.
    $destination = realpath(ARTIFACTS) . '/display';
    directory($destination);
    ensure(glob("$destination/*.png") === [], 'Stale display capture');
    $result = output(['timeout', '8s', ...ADB, 'emu', 'screenrecord', 'screenshot', $destination]);
    ensure(trim($result) === 'OK', 'Emulator capture failed');
    $files = glob("$destination/*.png");
    ensure(count($files) === 1 && getimagesize($files[0])[2] === IMAGETYPE_PNG, 'Missing emulator frame');
    $image = ARTIFACTS . "/$name.png";
    ensure(rename($files[0], $image), 'Cannot store frame');
    return $image;
}

function mediaVideo(string $action, bool $pip): void
{
    global $report;
    $screen = 'MediaPlayer$Video';
    tapNode(appButton($action));
    until(static fn() => str_contains(focus(), $screen), 'Video activity', 12);
    mediaPlaying($action, true);
    $picture = until(static fn() => testPattern(emulatorFrame("video-$action")), 'Visible test pattern', 12);
    $report['video'][$action] = $picture;
    if ($pip) {
        pressKey('HOME');
        until(static function () use ($screen): bool {
            $tasks = deviceShell('dumpsys', 'activity', 'activities');
            file_put_contents(ARTIFACTS . '/tasks.txt', $tasks);
            return array_any(preg_split('/\n\s*\* Task\{/', $tasks), static fn($task) =>
                str_contains(explode("\n", $task)[0], 'mode=pinned')
                && str_contains($task, PACKAGE) && str_contains($task, $screen));
        }, 'Media3 picture in picture', 12);
        mediaPlaying('pip', true);
        $report['pip'] = until(static function () use ($screen) {
            $tasks = deviceShell('dumpsys', 'activity', 'activities');
            foreach (preg_split('/\n\s*\* Task\{/', $tasks) as $task) {
                if (str_contains(explode("\n", $task)[0], 'mode=pinned') && str_contains($task, PACKAGE)
                    && str_contains($task, $screen)
                    && preg_match('/mBounds=Rect\((\d+), (\d+) - (\d+), (\d+)\)/', $task, $coords)) {
                    file_put_contents(ARTIFACTS . '/pip-activity.txt', $task);
                    return testPattern(emulatorFrame('pip'), array_map('intval', array_slice($coords, 1)));
                }
            }
            return null;
        }, 'Video bands inside pinned window', 15);
        deviceShell('am', 'start', '-W', '-n', ACTIVITY);
    } else {
        pressKey('BACK');
    }
    until(static fn() => str_contains(focus(), 'SurfaceActivity'), 'Return to player controls', 12);
    step($action, tap: false);
    step('Pause');
    mediaPlaying("$action-paused", false);
    step('Seek');
    step('BadSeek');
    step('Resume');
    mediaPlaying("$action-resumed", true);
    step('Stop');
    until(static function () use ($screen, $action) {
        $services = deviceShell('dumpsys', 'activity', 'services', PACKAGE);
        $activities = deviceShell('dumpsys', 'activity', 'activities', PACKAGE);
        file_put_contents(ARTIFACTS . "/stopped-$action.txt", "$services\n$activities");
        // A destroyed activity may remain in mLastPausedActivity with t-1.
        // Check all actual task members, the running service and the session.
        $sessions = deviceShell('dumpsys', 'media_session');
        file_put_contents(ARTIFACTS . "/after-$action.txt", $sessions);
        return !str_contains($services, 'MediaPlayer$Playback')
            && !preg_match('/(?:Hist\s+#\d+:|topResumedActivity=).*' . preg_quote($screen, '/') . '/', $activities)
            && !str_contains($sessions, 'package=' . PACKAGE);
    }, 'Player and video screen released', 10);
    step('Idle');
}

function mobileMedia(string $stream, string $upload, string $profile): void
{
    global $report;
    ensure(ctype_digit($stream) && ctype_digit($upload), 'Loopback ports required');
    adb('reverse', 'tcp:18725', "tcp:$stream");
    adb('reverse', 'tcp:18726', "tcp:$upload");
    $problems = [];
    try {
        launch();
        step('Invalid');
        if ($profile !== 'playback') {
            foreach (['Damage', 'WrongType', 'Photo', 'Rotate', 'Video', 'Portrait', 'Track', 'Release'] as $action) {
                try {
                    step($action, timeout: 55);
                } catch (Throwable $e) {
                    $problems[$action] = $e->getMessage();
                    capture("failed-$action");
                    echo "$action: {$e->getMessage()}\n";
                    launch();
                }
            }
        }
        if ($profile !== 'pipeline') {
            launch();
            step('Idle');
            try {
                step('BadPlay');
            } catch (Throwable $e) {
                $problems['BadPlay'] = $e->getMessage();
                capture('failed-BadPlay');
                launch();
            }
            step('Broken', timeout: 35);
            foreach (['Play', 'HLS'] as $action) {
                try {
                    mediaVideo($action, $action === 'HLS');
                } catch (Throwable $e) {
                    $problems[$action] = $e->getMessage();
                    capture("failed-$action");
                    echo "$action: {$e->getMessage()}\n";
                    launch();
                }
            }
            launch();
            step('Idle');
        }
        $report['problems'] = $problems;
        ensure(!$problems, 'One or more media actions failed');
    } finally {
        file_put_contents(ARTIFACTS . '/media.log', adb('logcat', '-d', '-s', 'SurfacePHP:I',
            'AndroidRuntime:E', 'ExoPlayerImplInternal:E', 'MediaCodec:E', 'Transformer:E', 'ActivityTaskManager:I'));
        adb('reverse', '--remove', 'tcp:18725');
        adb('reverse', '--remove', 'tcp:18726');
    }
}

function testControl(string $id, string $package = PACKAGE): array
{
    return until(static function () use ($id, $package) {
        foreach (nodes() as $node) {
            if ($node['package'] === $package && $node['enabled'] === 'true' &&
                    (basename($node['resource-id']) === $id || $node['text'] === $id)) {
                return $node;
            }
        }
        return null;
    }, "$package: $id", 12);
}

function turnOffNetwork(): void
{
    deviceShell('cmd', 'connectivity', 'airplane-mode', 'enable');
    until(static function () {
        deviceShell('svc', 'wifi', 'disable');
        deviceShell('svc', 'data', 'disable');
        return isolated();
    }, 'No active network', 35);
}

function isolated(): bool
{
    $wifi = deviceShell('settings', 'get', 'global', 'wifi_on');
    $airplane = deviceShell('settings', 'get', 'global', 'airplane_mode_on');
    $active = preg_match('/Active default network:\s*[0-9]+/', deviceShell('dumpsys', 'connectivity'));
    $routes = [];
    foreach (['-4', '-6'] as $family) {
        preg_match_all('/^default\s.*$/m', deviceShell('ip', $family, 'route', 'show', 'table', 'all'), $matches);
        array_push($routes, ...$matches[0]);
    }
    file_put_contents(ARTIFACTS . '/network.jsonl', json_encode(compact('wifi', 'airplane', 'active', 'routes')) . "\n",
        FILE_APPEND);
    return $airplane === '1' && $wifi === '0' && !$active
        && array_all($routes, static fn($line) => str_starts_with($line, 'default dev dummy0 '));
}

function sendShare(string $kind, bool $accept = true): void
{
    $result = deviceShell('am', 'start', '-W', '-n', 'dev.surfacephp.sender/.Send', '--es', 'kind', $kind);
    ensure(!str_contains($result, 'Error'), 'Cannot launch sender');
    $node = testControl($accept ? 'button1' : 'button2');
    capture("confirm-$kind-" . ($accept ? 'accept' : 'cancel'));
    tapNode($node);
    until(static fn() => !str_contains(focus(), 'ReceiveActivity'), 'Close receiver', 12);
    if (!$accept || $kind === 'broken') {
        deviceShell('am', 'start', '-W', '-n', ACTIVITY);
    } else {
        until(static fn() => str_contains(focus(), 'SurfaceActivity'), 'Receiver reopened app', 15);
    }
}

function incoming(string $sender): void
{
    global $report;
    $report['sender'] = hash_file('sha256', $sender);
    adb('install', $sender);
    launch();
    step('Invalid');
    step('Empty');
    step('None');
    $state = deviceShell('pm', 'get-app-links', PACKAGE);
    file_put_contents(ARTIFACTS . '/app-links.txt', $state);
    ensure(str_contains($state, 'login.example.invalid:') && !str_contains($state, ': verified'), 'Expected unverified host');
    foreach ([
        'https://login.example.invalid/open/inbox' => 'Empty',
        'dev.surfacephp.incoming://open@other.invalid/login' => 'Empty',
        'dev.surfacephp.incoming://open/login?state=sample&code=a%2Bb' => 'Link',
    ] as $uri => $action) {
        $entry = PACKAGE . '/dev.surfacephp.plugins.deeplinks.DeepLinks$Entry';
        $result = deviceShell('am', 'start', '-W', '-a', 'android.intent.action.VIEW', '-d', escapeshellarg($uri),
            ...($action === 'Link' ? ['-p', PACKAGE] : ['-n', escapeshellarg($entry)]));
        ensure(!str_contains($result, 'Error'), 'Deep link dispatch failed');
        step($action);
        if ($action === 'Empty') step('Invalid');
    }
    pressKey('HOME');
    deviceShell('am', 'start', '-W', '-n', ACTIVITY);
    step('Empty');
    // Separate emulator-only verification state from the actual network verifier.
    // No certificate association file is published by this test.
    $host = 'login.example.invalid';
    $https = "https://$host/open/inbox";
    deviceShell('pm', 'set-app-links', '--package', PACKAGE, '1', $host);
    $state = deviceShell('pm', 'get-app-links', '--user', '0', PACKAGE);
    file_put_contents(ARTIFACTS . '/fixture-verified.txt', $state);
    ensure(str_contains($state, "$host: verified"), 'Cannot set disposable verifier state');
    $report['association'] = 'Emulator-only PackageManager state; live Digital Asset Links not exercised';
    foreach ([[$https, 'HTTPS'], ["https://$host/other", 'Empty'], ["https://$host:444/open/inbox", 'Empty'],
        ['https://wrong.invalid/open/inbox', 'Empty'], [$https, 'HTTPS']] as [$uri, $step]) {
        $result = deviceShell('am', 'start', '-W', '-a', 'android.intent.action.VIEW', '-d', escapeshellarg($uri),
            ...($step === 'HTTPS' ? ['-p', PACKAGE] : ['-n', escapeshellarg($entry)]));
        ensure(!str_contains($result, 'Error'), 'HTTPS intent failed');
        step($step);
        if ($step === 'Empty') step('Invalid');
    }
    deviceShell('pm', 'set-app-links-allowed', '--user', '0', '--package', PACKAGE, 'false');
    deviceShell('am', 'start', '-W', '-a', 'android.intent.action.VIEW', '-d', escapeshellarg($https),
        '-n', escapeshellarg($entry));
    step('Empty');
    deviceShell('pm', 'set-app-links-allowed', '--user', '0', '--package', PACKAGE, 'true');
    deviceShell('pm', 'set-app-links', '--package', PACKAGE, '0', $host);
    sendShare('text', false);
    step('None');
    sendShare('broken');
    step('Invalid');
    step('None');
    sendShare('text');
    step('Text');
    sendShare('pair');
    launch();
    step('Text');
    step('Remove');
    step('Pair');
    sendShare('single');
    launch();
    step('Pair');
    step('Remove');
    step('Single');
    step('Remove');
    launch();
    step('None');
}

$installed = [];
try {
    turnOffNetwork();
    adb('logcat', '-c');
    // APKs may carry an idsig. Wait for a complete upload before starting the
    // app or changing radios; incremental installs keep a live ADB connection.
    ensure(str_contains(adb('install', '--no-incremental', '--no-streaming', $apk), 'Success'), 'APK install failed');
    $installed[] = PACKAGE;
    $report['installed'] = installedAndroidBuild($apk);
    turnOffNetwork();
    switch ($profile) {
        case 'identity':
        case 'cloud':
        case 'payments':
            require __DIR__ . '/mobile-services.php';
            $report['checks'] = hash_file('sha256', __DIR__ . '/mobile-services.php');
            if ($profile === 'payments') {
                require __DIR__ . '/mobile-payments.php';
                $report['payments'] = hash_file('sha256', __DIR__ . '/mobile-payments.php');
            }
            $profile();
            break;
        case 'panels':
            require __DIR__ . '/mobile-panels.php';
            $report['checks'] = hash_file('sha256', __DIR__ . '/mobile-panels.php');
            panels();
            break;
        case 'places':
            require __DIR__ . '/mobile-places.php';
            $report['checks'] = hash_file('sha256', __DIR__ . '/mobile-places.php');
            places();
            break;
        case 'media':
            require __DIR__ . '/video-pattern.php';
            $report['pattern'] = hash_file('sha256', __DIR__ . '/video-pattern.php');
            mobileMedia($argv[4], $argv[5], $argv[6]);
            break;
        case 'incoming':
            $installed[] = 'dev.surfacephp.sender';
            incoming($argv[4]);
            break;
        default:
            throw new RuntimeException('Unknown profile');
    }
    ensure(isolated(), 'Network became available');
    $crashes = adb('logcat', '-b', 'crash', '-d');
    file_put_contents(ARTIFACTS . '/crashes.txt', $crashes);
    foreach ($installed as $app) ensure(!str_contains($crashes, $app), 'Application crash');
    $report['status'] = 'PASS';
} catch (Throwable $e) {
    $report['status'] = 'FAIL';
    $report['reason'] = $e->getMessage();
    capture('failure');
    writeJson(ARTIFACTS . '/failure.json', nodes());
    if ($profile === 'panels') {
        $report['focus'] = focus();
        file_put_contents(ARTIFACTS . '/crashes.txt', adb('logcat', '-b', 'crash', '-d'));
        file_put_contents(ARTIFACTS . '/lifecycle.txt', adb('logcat', '-b', 'events', '-d', '-s',
            'wm_create_activity', 'wm_resume_activity', 'wm_pause_activity', 'wm_finish_activity', 'am_proc_died'));
    }
    throw $e;
} finally {
    writeJson(ARTIFACTS . '/results.json', $report);
    foreach ($installed as $app) {
        deviceShell('am', 'force-stop', $app);
        if (str_contains(deviceShell('pm', 'list', 'packages', $app), "package:$app")) adb('uninstall', $app);
    }
}

<?php

declare(strict_types=1);

$tests = getenv('SURFACE_TESTS') ?: getcwd() . '/tests';
require "$tests/support.php";
[, $platform, $binary, $evidence] = $argv;
ensure(in_array($platform, ['linux', 'android'], true), 'Expected linux or android');
$binary = realpath($binary);
$work = workspace('sync-test');
directory($evidence);
$state = "$work/service.json";
$socket = stream_socket_server('tcp://127.0.0.1:0');
$address = stream_socket_get_name($socket, false);
[, $port] = explode(':', $address);
fclose($socket);
$log = fopen("$evidence/service.log", 'x');
$service = proc_open([PHP_BINARY, '-n', '-S', $address, __DIR__ . '/sync-service.php'], [STDIN, $log, $log],
    $pipes, $work, ['HOME' => $work, 'SURFACE_FIXTURE_STATE' => $state]);
$results = [];
try {
    until(static fn() => @fsockopen('127.0.0.1', (int) $port), 'Local HTTP fixture', 5);
    ensure(proc_get_status($service)['running'], 'Service failed to bind');
    if ($platform === 'linux') {
        require "$tests/display.php";
        $ui = new TestDisplay($evidence);
        $ui->env = [
            'PATH' => getenv('PATH'), 'HOME' => $work, 'LANG' => 'C.UTF-8',
            'DBUS_SESSION_BUS_ADDRESS' => 'disabled:', 'XDG_CONFIG_HOME' => "$work/config",
            'SURFACE_DATA_DIR' => "$work/data", 'SURFACE_SYNC_TEST_PORT' => $port, 'SURFACE_SYNC_TEST_TRIGGER' => '1',
        ] + array_intersect_key($ui->env, array_flip([
            'DISPLAY', 'SURFACE_TEST_DISPLAY', 'XAUTHORITY', 'GDK_BACKEND', 'XDG_CACHE_HOME', 'XDG_DATA_HOME',
            'GDK_DISABLE', 'GSK_RENDERER',
        ]));
        $results['rendererOverrides'] = array_intersect_key($ui->env, array_flip(['GDK_DISABLE', 'GSK_RENDERER']));
        $program = $binary . '/surface';
        $results['executable'] = hash_file('sha256', "$binary/surface.bin");
        $results['app'] = hash_file('sha256', "$binary/app/app.php");
        $results['sqlite'] = hash_file('sha256', "$binary/lib/plugins/libsurface_plugin_sqlite.so");
        $results['sync'] = hash_file('sha256', "$binary/app/vendor/surfacephp/offline-sync/src/OfflineSync.php");
    } else {
        require "$tests/android.php";
        ensure(
            getenv('SURFACE_ANDROID_EPHEMERAL') === '1' && getenv('ANDROID_SERIAL') === 'emulator-5560'
            && getenv('ADB_SERVER_PORT') === '5038' && getenv('SURFACE_ANDROID_TEST_WORK'), 'Use disposable suite mode',
        );
        android('dev.surfacephp.persistence', $evidence);
        ensure(deviceShell('getprop', 'ro.kernel.qemu') === '1', 'Test emulator required');
        $results['device'] = deviceShell('getprop', 'ro.build.fingerprint');
        $results['apk'] = hash_file('sha256', $binary);
        deviceShell('svc', 'wifi', 'disable');
        deviceShell('svc', 'data', 'disable');
        adb('install', $binary);
        $results['installed'] = installedAndroidBuild($binary);
        adb('reverse', '--no-rebind', 'tcp:18719', "tcp:$port");
        $reverse = true;
    }
    foreach (['Committed and queued', 'Rollback and retry verified', 'Restart and cleanup verified'] as $i => $message) {
        $step = $i + 1;
        if ($platform === 'linux') {
            $ui->start([$program], 'Persistence', "run-$step");
            $ui->visible("ready-$step", "Persistence test $step");
            $ui->command('click', 115, 78);
            $ui->visible("done-$step", $message);
            $ui->close();
            $db = new PDO("sqlite:$work/data/surface-documents.db");
            if ($step === 1) {
                $db->exec("CREATE TRIGGER reject_row BEFORE INSERT ON docs WHEN NEW.id='reject' "
                    . "BEGIN SELECT RAISE(ABORT, 'synthetic failure'); END");
            }
            $expected = [2, 1, 0][$i];
            ensure($db->query('SELECT count(*) FROM docs')->fetchColumn() === $expected, 'Wrong persisted row count');
            ensure($db->query('PRAGMA integrity_check')->fetchColumn() === 'ok', 'SQLite integrity check failed');
            $results['sqliteChecks'][] = ['rows' => $expected, 'integrity' => 'ok'];
            $db = null;
        } else {
            launch();
            capture("ready-$step");
            tapNode(appButton('Continue'));
            until(static function () use ($step, $message) {
                $labels = array_column(nodes(), 'text');
                capture("done-$step");
                return in_array($message, $labels, true) && in_array("Persistence test $step", $labels, true);
            }, $message, 20);
        }
        echo "$step $message\n";
        foreach (["ready-$step", "done-$step"] as $screen) {
            $results['images'][$screen] = hash_file('sha256', "$evidence/$screen.png");
        }
        $results['steps'][] = $message;
    }
    $server = json_decode(file_get_contents($state), true, flags: JSON_THROW_ON_ERROR);
    $ids = array_keys($server['committed']);
    ensure(count($ids) === 3 && $server['attempts'] === 5 && $server['values'] === [], 'Duplicate or missing edit');
    ensure(array_column($server['requests'], 'ids') === [[$ids[0]], [$ids[0]], [$ids[1]], [$ids[2]], []],
        'Mutation ID or ordering mismatch');
    ensure(array_column($server['requests'], 'cursor') === [null, null, 'c1', 'c2', 'c3'], 'Wrong retry cursor');
    $results['requests'] = $server['requests'];
    $results['status'] = 'PASS';
    echo "Three processes, injected rollback, HTTP retry, three unique edits, no duplicates\n";
} finally {
    stopTest($service);
    if (isset($reverse)) {
        deviceShell('am', 'force-stop', PACKAGE);
        adb('reverse', '--remove', 'tcp:18719');
    }
    $results['status'] ??= 'FAIL';
    $results['fixture'] = hash_file('sha256', __DIR__ . '/sync-service.php');
    $results['test'] = hash_file('sha256', __FILE__);
    file_put_contents("$evidence/results.json", json_encode($results, JSON_PRETTY_PRINT));
}

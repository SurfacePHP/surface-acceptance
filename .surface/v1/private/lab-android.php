<?php

declare(strict_types=1);

require (getenv('SURFACE_TESTS') ?: getcwd() . '/tests') . '/android.php';
ensure(getenv('SURFACE_ANDROID_EPHEMERAL') === '1' && getenv('ANDROID_SERIAL') === 'emulator-5560'
    && getenv('ADB_SERVER_PORT') === '5038', 'Disposable emulator required');
android('dev.surfacephp.lab50', $argv[2]);
ensure(deviceShell('getprop', 'ro.kernel.qemu') === '1', 'Test emulator required');
deviceShell('svc', 'wifi', 'disable');
deviceShell('svc', 'data', 'disable');
adb('logcat', '-c');
adb('install', '-r', realpath($argv[1]));
writeJson(ARTIFACTS . '/installed.json', installedAndroidBuild($argv[1]));
deviceShell('pm', 'clear', PACKAGE);

function labText(string $name, string $phrase, bool $button = false): void
{
    $entry = until(static function () use ($name, $phrase, $button) {
        foreach (nodes() as $row) {
            if ($row['package'] !== PACKAGE || $button && ($row['clickable'] !== 'true' || $row['enabled'] !== 'true')) {
                continue;
            }
            if (str_contains($row['text'], $phrase) || str_contains($row['content-desc'], $phrase)) {
                return $row;
            }
        }
        if (!$button && mb_stripos(textOf(screen($name, 'rus+eng')), $phrase) !== false) {
            return true;
        }
        return null;
    }, "Missing $phrase", 30);
    capture($name);
    if ($button) {
        tapNode($entry);
    }
    echo "$name $phrase\n";
}

try {
    launch();
    labText('android', 'Android');
    labText('home', 'Начать', true);
    labText('sqlite', 'Запустить проверку', true);
    labText('match', 'Запись совпала и удалена');
    labText('sqlite-grade', 'Прошло', true);
    labText('offline', 'Запустить проверку', true);
    labText('ack', 'Очередь подтверждена и очищена');
    labText('sync-grade', 'Прошло', true);
    labText('third', 'Обработка фото');
    pressKey('HOME');
    deviceShell('am', 'start', '-W', '-n', ACTIVITY);
    labText('foreground', 'Обработка фото');
    launch();
    labText('restored', 'Продолжить');
    $count = $argv[3] ?? '50';
    ensure(in_array($count, ['50', '100'], true), 'Wrong Lab profile');
    labText('count', "2 / $count");
    labText('results', 'Результаты', true);
    labText('file', 'Файл отчёта');
    ensure(!str_contains(adb('logcat', '-b', 'crash', '-d'), PACKAGE), 'Lab crash');
    echo "SQLite, offline sync, lifecycle, report and restart passed on Android\n";
} finally {
    deviceShell('am', 'force-stop', PACKAGE);
}

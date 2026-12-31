<?php

declare(strict_types=1);

require (getenv('SURFACE_TESTS') ?: getcwd() . '/tests') . '/android.php';
ensure(getenv('SURFACE_ANDROID_EPHEMERAL') === '1' && getenv('ANDROID_SERIAL') === 'emulator-5560'
    && getenv('ADB_SERVER_PORT') === '5038' && getenv('SURFACE_ANDROID_TEST_WORK') && getenv('SURFACE_PAIRING_WORK'),
    'Use the disposable Lab preview runner');
android('dev.surfacephp.lab50', getenv('SURFACE_ANDROID_TEST_ARTIFACTS'));
ensure(deviceShell('getprop', 'ro.kernel.qemu') === '1', 'Test emulator required');
foreach (['wifi', 'data'] as $radio) {
    deviceShell('svc', $radio, 'disable');
}
adb('logcat', '-c');
adb('install', '-r', $argv[1]);
writeJson(ARTIFACTS . '/installed.json', installedAndroidBuild($argv[1]));
deviceShell('pm', 'clear', PACKAGE);
adb('reverse', 'tcp:8765', 'tcp:8765');
function previewStatus(string $text, string $shot): void
{
    until(static function () use ($text, $shot) {
        foreach (nodes() as $node) {
            if ($node['package'] !== PACKAGE) continue;
            foreach ([$node['text'], $node['content-desc']] as $label) {
                if (str_starts_with($label, 'Failed:')) {
                    throw new RuntimeException("Preview assertion failed at $shot");
                }
                if ($label === $text) {
                    capture($shot);
                    return true;
                }
            }
        }
        return str_contains(textOf(screen($shot)), $text);
    }, "Missing $text at $shot", 30);
}
try {
    deviceShell('pm', 'grant', PACKAGE, 'android.permission.CAMERA');
    deviceShell('pm', 'grant', PACKAGE, 'android.permission.POST_NOTIFICATIONS');
    launch();
    tapNode(appButton('Scan QR code'));
    waitText('Confirm connection', 'confirmation');
    tapNode(appButton('Connect'));
    previewStatus('Ready', 'ready');
    $entry = getenv('SURFACE_PAIRING_WORK') . '/preview/app.php';
    $source = file_get_contents($entry);
    $updated = str_replace('Store', 'Stored', $source);
    foreach (['Store', 'Load', 'Incoming', 'Privacy', 'Panels', 'Media', 'Reject', 'Retry'] as $i => $label) {
        $shot = $i . '-' . strtolower($label);
        if ($label === 'Load') {
            ensure($updated !== $source && file_put_contents($entry, $updated) === strlen($updated), 'Update failed');
            // Read the enabled button's exact accessibility label. Full-screen
            // OCR skips white text on the filled button on the API 35 image.
            appButton('Stored');
            capture('reloaded');
            previewStatus('Ready', 'reset');
        }
        tapNode(appButton($label));
        previewStatus("$label verified", $shot);
        echo "$shot verified\n";
    }
    waitText('Home', 'return', 'Home');
    appButton('Enter server manually');
    capture('returned');
    ensure(!str_contains(adb('logcat', '-b', 'crash', '-d'), PACKAGE), 'Preview crashed');
    echo "Extra preview routes, reload, negative calls, retry and teardown passed\n";
} finally {
    deviceShell('am', 'force-stop', PACKAGE);
    adb('reverse', '--remove', 'tcp:8765');
}

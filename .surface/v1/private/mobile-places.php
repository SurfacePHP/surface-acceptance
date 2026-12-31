<?php

declare(strict_types=1);

/** Keep provider availability separate from PHP and permission assertions. */
function placeAction(string $action, array $allowed, int $timeout = 40): string
{
    global $report;
    $control = appButton($action);
    ensure(str_contains(focus(), PACKAGE), 'Expected foreground application');
    $started = microtime(true);
    tapNode($control);
    $cancelled = false;
    $text = until(static function () use ($action, &$cancelled) {
        $ui = nodes();
        if (!$cancelled && in_array($action, ['Scan', 'OCR', 'Pages', 'Letters'], true)
            && array_any($ui, static fn($n) => $n['package'] === 'com.google.android.gms')) {
            capture("scanner-$action");
            $cancelled = true;
            pressKey('BACK');
            return null;
        }
        foreach ($ui as $n) {
            if ($n['package'] !== PACKAGE) continue;
            ensure(!str_starts_with($n['text'], 'Failed:'), $n['text']);
            if (str_starts_with($n['text'], "$action ")) return $n['text'];
        }
        return null;
    }, "$action result", $timeout);
    $state = substr($text, strlen($action) + 1);
    ensure(in_array($state, $allowed, true), "Unexpected $action result: $state");
    if ($state === 'cancelled') ensure($cancelled, 'No scan dialog to cancel');
    $report['provider'][] = ['action' => $action, 'result' => $state, 'dialog' => $cancelled,
        'seconds' => round(microtime(true) - $started, 3)];
    step($action, $text, tap: false);
    return $state;
}

function places(): void
{
    global $report;
    $gms = deviceShell('dumpsys', 'package', 'com.google.android.gms');
    preg_match('/versionName=([^\n]+)/', $gms, $version);
    $report['gms'] = $version[1] ?? 'missing';
    launch();
    step('Invalid');
    step('Denied');
    step('Empty');
    foreach (['ACCESS_COARSE_LOCATION', 'ACCESS_FINE_LOCATION'] as $permission) {
        deviceShell('pm', 'grant', PACKAGE, "android.permission.$permission");
    }
    step('Denied');
    deviceShell('pm', 'grant', PACKAGE, 'android.permission.ACCESS_BACKGROUND_LOCATION');
    deviceShell('cmd', 'location', 'set-location-enabled', 'true');
    step('Recognize', timeout: 35);
    foreach (['Scan', 'OCR'] as $scan) {
        placeAction($scan, ['cancelled', 'scanner_unavailable', 'scanner_timeout'], 55);
    }
    foreach (['Pages', 'Letters'] as $action) {
        placeAction($action, ['verified'], 55);
    }
    $report['scannerFixture'] = 'Two synthetic JPEG page URIs, live on-device ML Kit, simulated module result';
    step('Invalid');
    step('Empty');
    deviceShell('appops', 'set', PACKAGE, 'android:mock_location', 'allow');
    step('Begin');
    $outcomes = ['verified', 'fence_failed', 'monitoring_unavailable', 'monitoring_timeout'];
    $added = placeAction('Add', $outcomes);
    ensure($added === 'verified', 'Expected Play Services to register the synthetic region');
    step('Route');
    pressKey('HOME');
    until(static function () {
        $log = adb('logcat', '-d', '-s', 'TestMotion:I', 'GeofencerStateMachine:V', 'AndroidRuntime:E');
        file_put_contents(ARTIFACTS . '/route.log', $log);
        ensure(!str_contains($log, 'Mock location unavailable'), 'Failed to send mock location');
        return str_contains($log, 'Route completed');
    }, 'Location route', 85, 1000000);
    ensure(!str_contains(focus(), PACKAGE), 'App returned before background route finished');
    $report['mockLocation'] = 'FusedLocationProviderClient; emulator background, 24 synthetic fixes';
    deviceShell('am', 'start', '-W', '-n', ACTIVITY);
    step('End');
    deviceShell('appops', 'set', PACKAGE, 'android:mock_location', 'default');
    $problem = null;
    try {
        $report['transitions'] = placeAction('Events', ['enter exit']);
    } catch (Throwable $error) {
        $problem = $error;
        $report['transitionError'] = $error->getMessage();
        capture('events-failed');
    }
    step('Empty');
    $removed = placeAction('Remove', $outcomes);
    if ($added === 'verified') ensure($removed === 'verified', 'Cannot remove registered fence');
    launch();
    step('Empty');
    $again = placeAction('Add', $outcomes);
    $removed = placeAction('Remove', $outcomes);
    if ($again === 'verified') ensure($removed === 'verified', 'Cannot remove re-registered fence');
    step('Empty');
    if ($problem) throw $problem;
}

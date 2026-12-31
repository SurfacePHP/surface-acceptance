<?php

declare(strict_types=1);

/** Record the actual reason code, including unavailable services on the offline AVD. */
function serviceResult(string $action, array $expected, bool $dismiss = false, int $timeout = 45): string
{
    global $report;
    ensure(isolated(), 'Online provider tests are not authorized');
    $index = count($report['steps']);
    $started = microtime(true);
    $dialogs = [];
    tapNode(appButton($action));
    $outcome = until(static function () use ($action, $index, &$dialogs, $dismiss) {
        $ui = nodes();
        if (!$ui) return null;
        foreach ($ui as $node) {
            if ($node['package'] !== PACKAGE) continue;
            ensure(!str_starts_with($node['text'], 'Failed:'), $node['text']);
            if (str_starts_with($node['text'], "$action ")) return substr($node['text'], strlen($action) + 1);
        }
        $window = focus();
        if ($dismiss && count($dialogs) < 3 && !str_contains($window, 'SurfaceActivity')
            && preg_match('/(com\\.google\\.android\\.|com\\.android\\.credential|com\\.stripe\\.|CredentialSelector)/', $window)) {
            $image = capture("dialog-$index-" . count($dialogs));
            $dialogs[] = ['image' => basename($image), 'sha256' => hash_file('sha256', $image), 'focus' => $window];
            // Never select a user, accept a credential, or confirm a payment.
            pressKey('BACK');
        }
        return null;
    }, "$action result", $timeout);
    $seconds = round(microtime(true) - $started, 3);
    $report['provider'][] = compact('action', 'outcome', 'dialogs', 'seconds');
    ensure(in_array($outcome, $expected, true), "Unexpected $action status: $outcome");
    step($action, "$action $outcome", tap: false);
    return $outcome;
}

function cloudPermissionLine(string $dump, bool $granted): string
{
    $dump = str_replace("\r\n", "\n", $dump);
    // Other dumpsys sections (for example domain verification) also have user headings.
    // Only the package's installed-user section owns runtime permissions.
    if (preg_match('/^Packages:\h*$/m', $dump)) {
        ensure(preg_match_all('/^Packages:\h*\n((?:\h[^\n]*\n|\n)*)/m', "$dump\n", $sections) === 1,
            'Expected a single package section');
        $dump = $sections[1][0];
    }
    preg_match_all('/^\h*(?:Package \[[^\]\n]+\]|User \d+:|runtime permissions:|android\.permission\.POST_NOTIFICATIONS: granted=(?:true|false))/m', $dump, $matched);
    $summary = implode(' ', array_map('trim', $matched[0]));
    ensure(preg_match_all('/^\h*Package \[([^\]\r\n]+)\]/m', $dump, $packages) === 1
        && $packages[1] === ['dev.surfacephp.cloud']
        && preg_match_all('/^\h*User (\d+):/m', $dump, $users) === 1 && $users[1] === ['0']
        && preg_match_all('/^\h*android\.permission\.POST_NOTIFICATIONS: granted=([^\r\n]+)$/m', $dump, $lines) === 1
        && preg_match('/Package \[dev\.surfacephp\.cloud\] User 0: runtime permissions: android\.permission\.POST_NOTIFICATIONS: granted=(true|false)$/D', $summary),
        "Expected one notification permission for the test user: $summary");
    $line = trim($lines[0][0]);
    ensure(preg_match('/^android\.permission\.POST_NOTIFICATIONS: granted=(true|false)(?:, flags=\[[^\]]*\])?$/D', $line, $m)
        && ($m[1] === 'true') === $granted, 'Wrong notification permission state');
    return $line;
}

function recordCloudPermission(string $phase, bool $granted): void
{
    global $report;
    ensure(PACKAGE === 'dev.surfacephp.cloud' && isolated(), 'Unexpected test package or network');
    $line = cloudPermissionLine(deviceShell('dumpsys', 'package', PACKAGE), $granted);
    $report['notification'][$phase] = $line;
}

function cloud(): void
{
    global $report;
    launch();
    step('Defaults');
    step('Invalid');
    step('Report', timeout: 45);
    foreach (['Deny' => 'permission_deny_button', 'Allow' => 'permission_allow_button'] as $action => $id) {
        tapNode(appButton($action));
        $button = until(static fn() => array_find(nodes(), static fn($node) =>
            str_contains($node['package'], 'permissioncontroller') && basename($node['resource-id']) === $id
            && $node['enabled'] === 'true'), $id, 15);
        $report['permission'][$action] = hash_file('sha256', capture("prompt-$action"));
        tapNode($button);
        step($action, tap: false);
        recordCloudPermission($action, $action === 'Allow');
    }
    step('Granted');
    step('Queue');
    launch();
    step('Receive');
    $report['message'] = 'Synthetic RemoteMessage passed to the packaged FCM handler; local queue read after restart';
    $delete = ['verified', 'unregistration_failed', 'unregistration_timeout', 'firebase_unavailable'];
    serviceResult('Delete', $delete, timeout: 75);
    step('Defaults');
    serviceResult('Register', ['registration_failed', 'registration_timeout', 'firebase_unavailable'], timeout: 75);
    serviceResult('Delete', $delete, timeout: 75);
    launch();
    step('Defaults');
    step('Granted');
    recordCloudPermission('Restart', true);
    step('Report', timeout: 45);
}

function identity(): void
{
    $allowed = [
        'Enroll' => ['registration_failed', 'credential_manager_unavailable', 'cancelled'],
        'Known' => ['authentication_failed', 'credential_manager_unavailable', 'cancelled', 'no_credential'],
        'Google' => ['sign_in_failed', 'cancelled', 'no_credential'],
    ];
    $allowed['Discover'] = $allowed['Known'];
    launch();
    step('Invalid');
    step('Apple');
    foreach (['Known', 'Enroll', 'Google', 'Discover'] as $action) serviceResult($action, $allowed[$action], true);
    pressKey('HOME');
    deviceShell('am', 'start', '-W', '-n', ACTIVITY);
    step('Invalid');
    serviceResult('Google', $allowed['Google'], true);
    launch();
    serviceResult('Enroll', $allowed['Enroll'], true);
    serviceResult('Known', $allowed['Known'], true);
    step('Apple');
}

<?php

declare(strict_types=1);

/** Inspect only the active notification list. Android also logs recently removed records. */
function ongoing(string $name, ?string $title, ?int $percent = null): ?string
{
    global $report;
    $tag = until(static function () use ($name, $title, $percent) {
        $dump = deviceShell('dumpsys', 'notification', '--noredact');
        if (!str_contains($dump, 'Notification List:')) return null;
        $list = explode('Notification List:', $dump, 2)[1];
        $entries = [];
        foreach (preg_split('/\n\s*NotificationRecord\(/', $list) as $block) {
            $first = explode("\n", $block, 2)[0];
            if (str_contains($first, 'pkg=' . PACKAGE . ' ') && str_contains($first, 'tag=surface-live:')) {
                $entries[] = substr($block, 0, 4800);
            }
        }
        writeJson(ARTIFACTS . "/ongoing-$name.json", $entries);
        if ($title === null) return $entries === [] ? 'none' : null;
        if (count($entries) !== 1) return null;
        $entry = $entries[0];
        if (!str_contains($entry, $title)
            || !preg_match('/android\.progressMax=(?:Integer )?\(?100\b/', $entry)
            || !preg_match('/android\.progress=(?:Integer )?\(?' . $percent . '\b/', $entry)
            || !preg_match('/tag=surface-live:([a-f0-9-]{36})/', $entry, $id)) {
            return null;
        }
        return $id[1];
    }, "Active progress $name", 10, 400000);
    $report['progress'][$name] = compact('tag', 'title', 'percent');
    return $title === null ? null : $tag;
}

function showProgress(string $name, string $title, bool $open): void
{
    global $report;
    deviceShell('cmd', 'statusbar', 'expand-notifications');
    try {
        $entry = until(static fn() => array_find(nodes(), static fn($n) => $n['package'] === 'com.android.systemui'
            && $n['text'] === $title), "Visible notification: $title", 12);
        $report['shade'][$name] = hash_file('sha256', capture("shade-$name"));
        if ($open) {
            tapNode($entry);
            until(static fn() => str_contains(focus(), PACKAGE), 'Notification tap reopened the panel', 12);
        }
    } finally {
        deviceShell('cmd', 'statusbar', 'collapse');
    }
}

function widgetPrompt(bool $confirm): void
{
    global $report;
    $name = $confirm ? 'confirm' : 'cancel';
    tapNode(appButton('Pin'));
    $control = until(static function () use ($name) {
        $ui = nodes();
        writeJson(ARTIFACTS . "/pin-$name.json", $ui);
        foreach ($ui as $n) {
            if (str_contains($n['package'], 'launcher') && $n['enabled'] === 'true'
                && (in_array(basename($n['resource-id']), ['add_button', 'accept', 'button1'], true)
                    || in_array(strtolower($n['text']), ['add', 'add automatically', 'add to home screen'], true))) {
                return $n;
            }
        }
        return null;
    }, 'Widget pin dialog', 12);
    $report['dialogs'][$name] = hash_file('sha256', capture("pin-$name"));
    if ($confirm) tapNode($control);
    else pressKey('BACK');
    until(static fn() => !str_contains(focus(), 'PinItemRequest') && !str_contains(focus(), 'AddItemActivity'),
        'Close widget prompt', 10);
    if (!str_contains(focus(), PACKAGE)) deviceShell('am', 'start', '-W', '-n', ACTIVITY);
    step('Pin', tap: false);
}

function homeWidget(string $name, string $title, string $body, bool $tap = true): void
{
    global $report;
    pressKey('HOME');
    $found = until(static function () use ($name, $title, $body) {
        $ui = nodes();
        writeJson(ARTIFACTS . "/home-$name.json", $ui);
        $label = array_find($ui, static fn($n) => $n['text'] === $title);
        if (!$label || !in_array($body, array_column($ui, 'text'), true)) return null;
        if (!$body && array_intersect(['One task', 'Two tasks'], array_column($ui, 'text'))) return null;
        return $label;
    }, 'Visible widget text: ' . $title, 12);
    $report['home'][$name] = ['title' => $title, 'body' => $body,
        'sha256' => hash_file('sha256', capture("home-$name"))];
    if ($tap) {
        tapNode($found);
        until(static fn() => str_contains(focus(), PACKAGE), 'Widget launched application', 12);
    }
}

function panels(): void
{
    global $report;
    // A cold Pixel Launcher can still be finishing setup after sys.boot_completed.
    // Wait for its home screen before opening the application that will pin a tile.
    pressKey('HOME');
    $report['launcher'] = until(static function () {
        $focus = focus();
        if (!str_contains(strtolower($focus), 'launcher')) return null;
        $home = array_find(nodes(), static fn($n) => str_contains($n['package'], 'launcher')
            && str_ends_with($n['resource-id'], '/workspace'));
        return $home && focus() === $focus ? $home['package'] : null;
    }, 'Home screen ready', 40);
    launch();
    $start = appButton('Invalid');
    ensure(str_contains(focus(), PACKAGE), 'Panel not focused at startup');
    $report['initial'] = ['bounds' => $start['bounds'], 'sha256' => hash_file('sha256', capture('initial'))];
    step('Invalid');
    step('Disabled');
    ongoing('disabled', null);
    deviceShell('pm', 'grant', PACKAGE, 'android.permission.POST_NOTIFICATIONS');
    step('Start');
    $id = ongoing('started', 'Surface parcel', 25);
    showProgress('start', 'Surface parcel', false);
    step('Update');
    pressKey('HOME');
    ensure(ongoing('updated', 'Surface transit', 75) === $id, 'Notification identity changed');
    showProgress('update', 'Surface transit', true);
    step('End');
    ongoing('ended', null);
    step('Expired');
    step('Start');
    ensure(ongoing('retry', 'Surface parcel', 25) !== $id, 'Notification ID reused');
    step('End');
    ongoing('removed', null);
    step('Initial');
    widgetPrompt(false);
    step('Initial');
    widgetPrompt(true);
    homeWidget('first', 'Surface Tile', 'Two tasks');
    step('Change');
    homeWidget('second', 'Surface Tile', 'One task');
    launch();
    step('Clear');
    homeWidget('cleared', 'Completed', '', false);
}

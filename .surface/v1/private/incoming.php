<?php

declare(strict_types=1);

$tests = getenv('SURFACE_TESTS') ?: getcwd() . '/tests';
require "$tests/display.php";
[, $bundle, $evidence] = $argv;
$bundle = realpath($bundle);
$program = "$bundle/surface";
ensure(is_executable($program), 'Build the incoming test binary first');
ensure(trim(file_get_contents("$bundle/app-id")) === 'dev.surfacephp.incoming', 'Incorrect application ID');
$display = new TestDisplay($evidence);
$work = $display->dir;
$bin = "$work/bin";
mkdir($bin, 0700);
foreach (['bash', 'dirname'] as $tool) {
    symlink("/usr/bin/$tool", "$bin/$tool");
}
file_put_contents("$bin/zenity", <<<'SHELL'
#!/bin/bash
set -eu
[[ "$1" == --question && "$2" == --no-markup && "$3" == --text && "$4" == *"$HOME/"* ]] || exit 5
echo consent >> "$HOME/prompts"
case "$MODE" in
    accept) exit 0 ;;
    cancel) exit "${ZENITY_CANCEL:-1}" ;;
    fail) exit "${ZENITY_ERROR:-5}" ;;
    timeout) [[ " $* " == *" --timeout=300 "* ]] && exit "$ZENITY_TIMEOUT"; exit 6 ;;
    pending) echo $$ > "$HOME/confirmation"; exec /usr/bin/sleep 60 ;;
    real-*) exec /usr/bin/zenity --title='Import confirmation' "$@" ;;
    *) exit 7 ;;
esac
SHELL);
chmod("$bin/zenity", 0700);
$env = [
    'PATH' => $bin, 'HOME' => $work, 'LANG' => 'C.UTF-8', 'DBUS_SESSION_BUS_ADDRESS' => 'disabled:',
    'XDG_CONFIG_HOME' => "$work/config", 'GSETTINGS_BACKEND' => 'memory', 'GTK_A11Y' => 'none',
    'SURFACE_DATA_DIR' => "$work/data", 'GTK_USE_PORTAL' => '0', 'GIO_USE_VFS' => 'local',
    'XDG_RUNTIME_DIR' => "$work/xdg",
] + array_intersect_key($display->env, array_flip([
    'DISPLAY', 'SURFACE_TEST_DISPLAY', 'XAUTHORITY', 'GDK_BACKEND', 'XDG_CACHE_HOME', 'XDG_DATA_HOME',
]));
mkdir("$work/xdg", 0700);
$inbox = "$work/data/surface-plugin-share-target-linux";
$a = "$work/Alpha Ω.txt";
$b = "$work/Bravo.txt";
$link = "$work/link";
$big = "$work/large";
file_put_contents($a, "Surface Alpha\n");
file_put_contents($b, "Surface Bravo\n");
symlink($a, $link);
$fp = fopen($big, 'x');
ftruncate($fp, 32 * 1024 * 1024 + 1);
fclose($fp);
$results = ['host' => php_uname(), 'cases' => []];
foreach ([__FILE__, "$bundle/surface.bin", "$bundle/app/app.php", "$bundle/app/operations.php",
    ...glob("$bundle/lib/plugins/*.so")] as $path) {
    $results['hashes'][basename($path)] = hash_file('sha256', $path);
}
$incoming = static function (string $name, string $action, array $args = [], string $mode = 'accept')
    use ($program, $work, $evidence, $display, $env, &$results): void {
    $display->env = $env + ['SURFACE_OPERATION_PROBE' => $action, 'MODE' => $mode];
    $cmd = [$program, ...$args];
    $before = @file_get_contents("$work/prompts") ?: '';
    try {
        if ($args) {
            if (str_starts_with($mode, 'real-')) {
                $display->start($cmd, 'Import confirmation', $name);
                $display->shot("$name-dialog");
                $display->command('key', $mode === 'real-accept' ? 'enter' : 'escape');
                $display->focus('SurfacePHP');
            } else {
                $display->start($cmd, 'SurfacePHP', $name);
            }
            $display->visible($name, "$action verified");
            if ($mode === 'pending') {
                $pid = (int) file_get_contents("$work/confirmation");
                ensure($pid > 1 && is_dir("/proc/$pid"), 'Expected a live confirmation helper');
            }
            $display->close();
            if ($mode === 'pending') {
                until(static fn() => !is_dir("/proc/$pid"), 'Confirmation helper shutdown', 2);
            }
        } else {
            $response = output([$program, '--check'], $work, $display->env);
            ensure(json_decode($response, true, flags: JSON_THROW_ON_ERROR)['root']['props']['text'] === "$action verified",
                'Unexpected snapshot');
        }
        $after = @file_get_contents("$work/prompts") ?: '';
        ensure($after === $before . (($args[0] ?? null) === '--surface-share' ? "consent\n" : ''), 'Unexpected prompt count');
        $results['cases'][$name] = ['status' => 'PASS', 'result' => "$action verified"];
    } catch (Throwable $e) {
        $display->stop();
        $results['cases'][$name] = ['status' => 'FAIL', 'reason' => $e->getMessage()];
    }
    echo "$name " . $results['cases'][$name]['status'] . "\n";
    writeJson("$evidence/results.json", $results);
};
$incoming('callback', 'Invalid');
$incoming('link', 'Link', ['dev.surfacephp.incoming://open/login?state=sample&code=a%2Bb']);
$incoming('authority', 'Empty', ['dev.surfacephp.incoming://open@other.invalid/login']);
$incoming('port', 'Empty', ['dev.surfacephp.incoming://open:9000/login']);
$incoming('no-replay', 'Empty');
$incoming('cancel', 'None', ['--surface-share', $a], 'cancel');
$incoming('failed', 'Failed', ['--surface-share', $a], 'fail');
$incoming('timeout', 'Timeout', ['--surface-share', $a], 'timeout');
$incoming('pending-close', 'Pending', ['--surface-share', $a], 'pending');
$incoming('dialog-cancel', 'None', ['--surface-share', $a], 'real-cancel');
$incoming('missing', 'Missing', ['--surface-share', $a, "$work/absent"]);
$incoming('large', 'Large', ['--surface-share', $big]);
$incoming('link-file', 'Unsafe', ['--surface-share', $link]);
$incoming('empty', 'None');
ensure(is_dir($inbox) && !glob("$inbox/.import-*") && !glob("$inbox/*"), 'Unexpected import residue');
$stale = "$inbox/.import-" . str_repeat('d', 32);
mkdir($stale, 0700);
file_put_contents("$stale/0.bin", "stale");
$incoming('pair', 'Pair', ['--surface-share', $a, $b], 'real-accept');
ensure(!is_dir($stale), 'Abandoned import retained after retry');
$incoming('queue', 'Pair', ['--surface-share', $a]);
for ($i = 3; $i <= 8; ++$i) {
    $incoming("queue-$i", 'Pair', ['--surface-share', $a]);
}
$incoming('limit', 'Busy', ['--surface-share', $b]);
ensure(count(glob("$inbox/*")) === 8, 'Inbox capacity');
unlink($a);
unlink($b);
$incoming('persisted', 'Pair');
$incoming('remove', 'Remove');
$incoming('next', 'Single');
for ($i = 2; $i < 8; ++$i) {
    $incoming("remove-$i", 'Remove');
}
$incoming('remove-last', 'Remove');
$incoming('cleared', 'None');
ensure(!glob("$inbox/.import-*") && !glob("$inbox/*"), 'Inbox files retained');
ensure(!in_array('FAIL', array_column($results['cases'], 'status'), true), 'Incoming checks failed');

<?php

declare(strict_types=1);

require_once __DIR__ . '/fixture-http.php';

const PROBE_NONCE = 'ZmFrZS1ub25jZS1mb3ItdGVzdHMtMDE';
const PROBE_CLIENT = '123-fixture.apps.googleusercontent.com';
const SERVICE_CASES = [
    'invalid' => 'php',
    'key' => 'missing ok none two nouser multiple flags bad-signature short wrong-id wrong timeout cancel pending',
    'report' => 'untrusted badca ok mismatch redirect deny invalid large pending disable timeout',
    'google' => 'missing bad-origin bad-json link untrusted badca hostname same short invalid large redirect deny browser '
        . 'wrong empty cancelled failed unknown delayed retry pending timeout',
    'apple' => 'ok wrong failed drop pending-poll',
    'stripe' => 'missing wallet untrusted badca same short redirect failed cancelled unknown drop delayed retry pending-poll',
];

function serviceHandler(string $home, string $name): Closure
{
    [$op, $mode] = explode(':', $name);
    $prefix = '/surface/' . ($op === 'stripe' ? 'stripe' : 'social-auth');
    $launch = str_repeat('a', 43);
    $poll = str_repeat('b', 43);
    $event = fn($value) => file_put_contents("$home/events", "$value\n", FILE_APPEND);
    return static function ($client, $method, $path, $headers, $data) use ($home, $op, $mode, $prefix, $launch, $poll, $event) {
        static $opened = false, $polls = 0, $ids = [];
        $send = fn($value, $code = 200) => fixtureReply($client, json_encode($value, JSON_THROW_ON_ERROR),
            $code, headers: $code === 302 ? "Location: /unexpected\r\n" : '');
        $auth = $headers['authorization'] ?? null;
        if ($method === 'GET') {
            ensure(!$auth && $path === "$prefix/open/$launch", 'Unexpected browser destination');
            $opened = true;
            $event('open');
            return $send(['confirmed' => true]);
        }
        ensure($method === 'POST' && strlen($data) < 8192 && $headers['content-type'] === 'application/json',
            'Unexpected request format');
        $body = json_decode($data, flags: JSON_THROW_ON_ERROR);
        if ($op === 'report') {
            ensure($path === '/api/42/store/?sentry_version=7&sentry_key=demo' && !$auth, 'Wrong error endpoint');
            ensure(count((array) $body) === 4 && $body->level === 'error' && $body->platform === 'php'
                && preg_match('/^PHP RuntimeException at app\.php:\d+$/D', $body->message)
                && preg_match('/^[a-f0-9]{32}$/D', $body->event_id) && !isset($ids[$body->event_id]), 'Unsafe event');
            $ids[$body->event_id] = true;
            $event('capture');
            if ($mode === 'ok' || count($ids) > 1) {
                file_put_contents("$home/last-id", $body->event_id);
                return $send(['id' => $body->event_id]);
            }
            if ($mode === 'mismatch') {
                return $send(['id' => 'not-the-event']);
            }
        } elseif ($path === "$prefix/start") {
            $args = ['nonce' => PROBE_NONCE];
            if ($op === 'google') {
                $args['clientId'] = PROBE_CLIENT;
            }
            if ($op === 'stripe') {
                $args = ['merchant' => 'Local Shop Ω', 'country' => 'US', 'publishableKey' => 'pk_test_demo',
                    'clientSecret' => 'pi_demo_secret_fixture'];
            }
            ensure(!$auth && count((array) $body) === 2 && $body->operation === ($op === 'stripe' ? 'present' : $op)
                && $body->arguments == (object) $args, 'Unexpected start payload');
            $opened = false;
            $event('start');
        } else {
            ensure($path === "$prefix/status" && $auth === "Bearer $poll" && $body == new stdClass() && $opened, 'Wrong poll');
            $event('status');
            ++$polls;
            if ($mode === 'pending-poll') {
                return fixturePending($client, $home);
            }
            if ($mode === 'drop') {
                return;
            }
            if (in_array($mode, ['failed', 'cancelled', 'unknown'], true)) {
                return $send(['state' => $mode]);
            }
            if ($mode === 'expired' || ($mode === 'delayed' && $polls === 1)) {
                return $send(['state' => 'pending']);
            }
            if ($mode === 'retry' && $polls === 1) {
                return $send(['state' => 'cancelled']);
            }
            $result = ['state' => 'completed'];
            if ($op !== 'stripe') {
                $result += ['provider' => $mode === 'wrong' ? 'different' : $op,
                    'idToken' => $mode === 'empty' ? ' ' : "synthetic.$op.result"];
            }
            return $send($result);
        }
        return match ($mode) {
            'pending', 'timeout', 'disable' => fixturePending($client, $home),
            'redirect' => $send(new stdClass(), 302),
            'deny' => $send(new stdClass(), 403),
            'invalid' => fixtureReply($client, 'invalid'),
            'large' => $send(['value' => str_repeat('x', 66000)]),
            default => $send(['launch' => $mode === 'short' ? '../x' : $launch, 'poll' => $mode === 'same' ? $launch : $poll]),
        };
    };
}

function serviceSetup(string $cli, string $catalog, string $work, string $home, string $origin): array
{
    $inputs = ['SURFACE_PASSKEYS_RP_ID' => 'login.example.invalid'];
    $expected = ['passkeys' => ['rpId' => 'login.example.invalid']];
    foreach (['social_auth', 'stripe', 'crash_reporting'] as $key) {
        $prefix = 'SURFACE_' . strtoupper($key);
        $inputs[$prefix . '_CA_FILE'] = "$home/ca.pem";
        $expected[$key] = ['ca' => file_get_contents("$home/ca.pem")];
        if ($key !== 'crash_reporting') {
            $inputs[$prefix . '_ORIGIN'] = "$origin/";
            $expected[$key]['origin'] = $origin;
        }
    }
    $build = buildProbe($cli, $catalog, $work, 'providers', ['linux'], $inputs);
    $plugins = "$work/bundle/lib/plugins";
    $actual = [];
    foreach (glob("$plugins/*.settings.json") as $file) {
        $actual[basename($file, '.settings.json')] = (array) readJson($file);
    }
    ensure($actual == $expected && count($build['libraries']) === 4, 'Unexpected provider settings');
    foreach (filesIn("$work/bundle") as $name => $_) {
        ensure(!preg_match('/\.(pem|key|csr)$/iD', $name), 'Leaked certificate file');
    }
    $fake = "$home/libfido2.so.1";
    testProcess(['cc', '-Werror', '-Wall', '-Wextra', '-shared', '-fPIC', '-Wl,-soname,libfido2.so.1',
        '-o', $fake, __DIR__ . '/fido-fixture.c'], 30);
    [, $listing, $errors] = testProcess(['ldd', '-r', "$plugins/libsurface_plugin_passkeys.so"], 10,
        env: ['LD_LIBRARY_PATH' => $home, 'PATH' => '/usr/bin']);
    ensure(str_contains($listing, "libfido2.so.1 => $fake") && !str_contains($listing . $errors, 'undefined symbol'),
        'Wrong FIDO2 test dependency');
    directory("$home/bin");
    foreach (['bash', 'dirname'] as $exe) {
        symlink("/usr/bin/$exe", "$home/bin/$exe");
    }
    file_put_contents("$home/bin/xdg-open", '#!' . PHP_BINARY . "\n" . <<<'PHP'
        <?php
        $origin = 'https://127.0.0.1:' . getenv('TEST_PORT');
        if ($argc !== 2 || !str_starts_with($argv[1], "$origin/surface/")) exit(2);
        if (str_ends_with(getenv('SURFACE_OPERATION_PROBE'), ':browser')) exit(3);
        $ctx = stream_context_create(['ssl' => ['cafile' => getenv('HOME') . '/ca.pem'],
            'http' => ['follow_location' => 0, 'timeout' => 4]]);
        exit((int) (@file_get_contents($argv[1], false, $ctx) !== '{"confirmed":true}'));
        PHP);
    chmod("$home/bin/xdg-open", 0700);
    return [$build, $expected];
}

function serviceCase($server, string $bundle, string $home, string $name, array $settings): array
{
    [$op, $mode] = explode(':', $name);
    $plugin = ['key' => 'passkeys', 'report' => 'crash_reporting', 'stripe' => 'stripe'][$op] ?? 'social_auth';
    $file = "$bundle/lib/plugins/$plugin.settings.json";
    $saved = file_get_contents($file);
    $value = $settings[$plugin];
    foreach (['waiting', 'closed', 'devices', 'last-id', 'events', 'server.error'] as $path) {
        if (is_file("$home/$path")) {
            unlink("$home/$path");
        }
    }
    $env = ['HOME' => $home, 'PATH' => "$home/bin", 'LANG' => 'C.UTF-8', 'TEST_PORT' => fixturePort($server),
        'SURFACE_OPERATION_PROBE' => $name, 'SURFACE_DATA_DIR' => "$home/data", 'SURFACE_SOCIAL_AUTH_ORIGIN' => 'http://invalid',
        'SURFACE_STRIPE_ORIGIN' => 'http://invalid', 'SURFACE_PASSKEYS_RP_ID' => 'wrong.invalid'];
    if ($op === 'key') {
        $env['LD_PRELOAD'] = "$home/libfido2.so.1";
        file_put_contents("$home/key-mode", $mode);
    }
    try {
        switch ($mode) {
            case 'missing':
            case 'link':
                unlink($file);
                if ($mode === 'link') {
                    symlink("$home/ca.pem", $file);
                }
                break;
            case 'bad-json': file_put_contents($file, '{'); break;
            case 'badca': $value['ca'] = 'no certificate'; break;
            case 'untrusted': unset($value['ca']); break;
            case 'hostname': $value['origin'] = str_replace('127.0.0.1', 'localhost', $value['origin']); break;
            case 'bad-origin': $value['origin'] .= '/unwanted'; break;
        }
        if ($value !== $settings[$plugin]) {
            // Removing the only CA must still produce a settings object.
            writeJson($file, (object) $value);
        }
        $start = hrtime(true);
        [$exit, $out, $err] = withFixture($server, "$home/server", serviceHandler($home, $name),
            fn() => testProcess(["$bundle/surface", '--check'], $mode === 'expired' ? 330 : 28, $home, $env, false),
            expectRejection: in_array($mode, ['untrusted', 'hostname'], true));
        $seconds = round((hrtime(true) - $start) / 1e9, 3);
    } finally {
        if (is_file($file) || is_link($file)) {
            unlink($file);
        }
        file_put_contents($file, $saved);
    }
    foreach (['MUST NEVER BE SENT', str_repeat('a', 43), str_repeat('b', 43), 'pi_demo_secret_fixture', PROBE_NONCE] as $word) {
        ensure(!str_contains($out . $err, $word), 'Sensitive data in host output');
    }
    $result = "$name verified";
    preg_match('/Failed: [a-zA-Z0-9 \\\\_-]{1,96}/', $err, $failure);
    ensure($exit === 0 && json_decode($out, flags: JSON_THROW_ON_ERROR)->root->props->text === $result,
        "Wrong snapshot (exit $exit) " . ($failure[0] ?? ''));
    $events = is_file("$home/events") ? file("$home/events", FILE_IGNORE_NEW_LINES) : [];
    if ($op === 'key') {
        $events = is_file("$home/devices") ? file("$home/devices", FILE_IGNORE_NEW_LINES) : [];
        $counts = array_count_values($events);
        ensure(($counts['init'] ?? 0) === ($counts['released'] ?? 0), 'Reader not released');
        if ($mode === 'pending') {
            ensure(is_file("$home/closed"), 'Reader operation not cancelled');
        } elseif ($mode === 'missing') {
            ensure(!$events, 'Missing RP opened reader');
        } else {
            ensure($counts['init'] === ($mode === 'ok' ? 3 : 4)
                && !array_diff(['register', 'allow-list', 'discover'], $events), 'Missing selector or retry');
        }
    } elseif ($op === 'invalid' || in_array($mode, ['missing', 'bad-origin', 'link', 'bad-json', 'wallet',
        'untrusted', 'badca', 'hostname'], true)) {
        ensure(!$events, 'Untrusted request received');
    } elseif ($op === 'report') {
        ensure($events === array_fill(0, in_array($mode, ['ok', 'pending'], true) ? 1 : 2, 'capture'), 'Wrong event count');
    } elseif (in_array($mode, ['short', 'same', 'deny', 'invalid', 'large', 'redirect', 'browser', 'timeout', 'pending'], true)) {
        ensure($events === ['start'], 'Unexpected browser handoff');
    } else {
        $flow = ['start', 'open', 'status'];
        if ($mode === 'expired') {
            ensure(array_slice($events, 0, 3) === $flow && array_values(array_unique(array_slice($events, 3))) === ['status']
                && $seconds >= 298, 'Incorrect five-minute deadline');
        } else {
            ensure($events === match ($mode) {
                'retry' => [...$flow, ...$flow], 'delayed' => [...$flow, 'status'], default => $flow,
            }, 'Wrong handoff sequence');
        }
    }
    if ($op !== 'key' && in_array($mode, ['pending', 'pending-poll', 'disable', 'timeout'], true)) {
        ensure(is_file("$home/closed"), 'TLS connection retained');
    }
    ensure(!str_starts_with($mode, 'pending') || $seconds < 5, 'Slow shutdown');
    ensure($mode !== 'timeout' || $op === 'key' || ($seconds >= 14 && $seconds <= 19), 'Unexpected HTTP deadline');
    return compact('seconds', 'result', 'events') + ['status' => 'PASS'];
}

if (realpath($argv[0]) !== __FILE__) {
    return;
}
umask(0077);
isolatedProbe();
interruptAcceptance();
ensure(posix_setrlimit(POSIX_RLIMIT_CORE, 0, 0) && $argc >= 4, 'Use CLI CATALOG OUTPUT [--group NAME|--case NAME] [--deadline]');
[, $cli, $catalog, $out] = $argv;
$groups = [];
foreach (SERVICE_CASES as $op => $list) {
    $groups[$op] = array_map(fn($mode) => "$op:$mode", explode(' ', $list));
}
$all = array_merge(...array_values($groups));
$names = [];
for ($i = 4; $i < $argc; ++$i) {
    $flag = $argv[$i];
    if ($flag === '--deadline') {
        ensure(!isset($deadline), 'Duplicate deadline flag');
        $deadline = true;
    } elseif ($flag === '--group' && isset($groups[$argv[$i + 1] ?? ''])) {
        array_push($names, ...$groups[$argv[++$i]]);
    } else {
        ensure($flag === '--case' && in_array($argv[$i + 1] ?? '', $all, true), 'Invalid provider case');
        $names[] = $argv[++$i];
    }
}
$names = $names ?: $all;
if (isset($deadline)) {
    $names[] = 'stripe:expired';
}
ensure(count(array_unique($names)) === count($names) && !file_exists($out) && !is_link($out), 'Duplicate case or output');
directory($out);
$root = temporary(realpath(sys_get_temp_dir()), 'surface-services-');
try {
    $home = "$root/home";
    directory($home);
    $server = fixtureServer($home);
    $work = "$root/Applications";
    $bundle = "$work/bundle";
    [$build, $settings] = serviceSetup(realpath($cli), realpath($catalog), $work, $home, 'https://127.0.0.1:' . fixturePort($server));
    $rate = new RcStream();
    $report = ['host' => php_uname(), 'level' => 'standalone plus synthetic providers',
        'build' => $build, 'catalog' => $rate->digest("$catalog/catalog.json"), 'cases' => []];
    foreach ([__FILE__, __DIR__ . '/fixture-http.php', __DIR__ . '/fido-fixture.c', __DIR__ . '/probe.php',
        "$home/libfido2.so.1", "$bundle/app/app.php", "$bundle/app/operations.php", "$bundle/surface.bin",
        ...glob("$bundle/lib/plugins/*.so")] as $file) {
        $report['sha256'][basename($file)] = $rate->digest($file);
    }
    foreach ($names as $name) {
        try {
            $row = serviceCase($server, $bundle, $home, $name, $settings);
        } catch (AcceptanceInterrupted $error) {
            throw $error;
        } catch (Throwable $error) {
            $row = ['status' => 'FAIL', 'reason' => $error->getMessage()];
        }
        $report['cases'][$name] = $row;
        echo "$name {$row['status']} ", $row['reason'] ?? '', "\n";
        writeJson("$out/results.json", $report);
    }
} finally {
    if (isset($server)) {
        fclose($server);
    }
    removeTree($root);
}
exit((int) in_array('FAIL', array_column($report['cases'], 'status'), true));

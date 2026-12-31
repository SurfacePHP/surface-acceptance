<?php

declare(strict_types=1);

require_once __DIR__ . '/fixture-http.php';

const MEDIA_OUTPUT = [
    'retry.jpg' => [160, 80], 'low.jpg' => [240, 120], 'high.jpg' => [240, 120], 'original.jpg' => [640, 320],
    'rotated.jpg' => [80, 160], 'silent.mp4' => [320, 180], 'portrait.mp4' => [720, 1280], 'track.mp4' => [320, 180],
];
const MEDIA_CASES = 'Invalid Damage WrongType Photo Rotate Video Portrait Track Missing Empty Forged Full Unclaimed Pending Crash '
    . 'Idle Relative NoMpv BadMpv BadCA Untrusted Hostname Corrupt Denied Play HLS Replace Loading Exit Stall';

function mediaFF(string $cwd, string ...$args): void
{
    testProcess(['ffmpeg', '-nostdin', '-v', 'error', '-filter_threads', '1', '-threads', '1', ...$args], 45, $cwd);
}

function mediaSamples(string $home, int $seconds = 12): array
{
    $src = "$home/source";
    $stream = "$home/stream";
    directory($src);
    directory($stream);
    mediaFF($src, '-f', 'lavfi', '-i', 'testsrc2=size=640x320', '-frames:v', '1', '-threads', '1', 'Кадр Ω.png');
    mediaFF($src, '-i', 'Кадр Ω.png', '-q:v', '2', '-frames:v', '1', '-threads', '1', 'rotate.jpg');
    $jpg = file_get_contents("$src/rotate.jpg");
    $exif = "Exif\0\0II" . pack('vVvvvVvV', 42, 8, 1, 0x112, 3, 1, 6, 0) . "\0\0";
    file_put_contents("$src/rotate.jpg", substr($jpg, 0, 2) . "\xff\xe1" . pack('n', strlen($exif) + 2) . $exif . substr($jpg, 2));
    file_put_contents("$src/broken.jpg", substr($jpg, 0, 48));
    foreach (['silent' => '320x180', 'portrait' => '810x1440'] as $name => $size) {
        mediaFF($src, '-f', 'lavfi', '-i', "testsrc2=size=$size:rate=12:duration=1", '-an', '-c:v', 'libx264',
            '-preset', 'ultrafast', '-threads', '1', '-pix_fmt', 'yuv420p', '-metadata', 'title=PRIVATE_FIXTURE',
            '-metadata', 'comment=PRIVATE_FIXTURE', "$name.mp4");
    }
    mediaFF($src, '-i', 'silent.mp4', '-f', 'lavfi', '-i', 'anullsrc=r=48000:cl=stereo:d=1',
        '-map', '0:v', '-map', '1:a', '-c:v', 'copy', '-c:a', 'aac', 'track.mp4');
    mediaFF($stream, '-f', 'lavfi', '-i', "testsrc2=size=320x180:rate=12:duration=$seconds", '-an',
        '-c:v', 'libx264', '-threads', '1', '-preset', 'ultrafast', '-crf', '30', '-g', '12',
        '-pix_fmt', 'yuv420p', '-movflags', '+faststart', 'movie.mp4');
    mediaFF($stream, '-i', 'movie.mp4', '-c', 'copy', '-hls_time', '2', '-hls_list_size', '0',
        '-hls_playlist_type', 'vod', '-hls_segment_filename', 'part%02d.ts', 'index.m3u8');
    $rate = new RcStream();
    return rcInventory($src, $rate) + rcInventory($stream, $rate);
}

function inspectMedia(string $file, string $name): array
{
    ensure(isset(MEDIA_OUTPUT[$name]) && is_file($file) && !is_link($file), 'Unknown output');
    $data = file_get_contents($file);
    ensure(!str_contains($data, 'PRIVATE_FIXTURE'), 'Private metadata survived');
    [, $json] = testProcess(['ffprobe', '-v', 'error', '-threads', '1', '-show_streams', '-show_format',
        '-count_frames', '-of', 'json', $file], 15);
    $info = json_decode($json, flags: JSON_THROW_ON_ERROR);
    mediaFF(dirname($file), '-xerror', '-i', $file, '-threads', '1', '-f', 'null', '-');
    $audio = null;
    $tracks = array_column($info->streams, null, 'codec_type');
    ensure(count($info->streams) === ($name === 'track.mp4' ? 2 : 1) && isset($tracks['video']), 'Wrong media streams');
    if ($name === 'track.mp4') {
        $a = $tracks['audio'];
        ensure($a->codec_name === 'aac' && $a->channels === 2 && (int) $a->sample_rate === 48000
            && (float) $a->duration > 0.8 && (float) $a->duration < 1.2 && (int) $a->nb_read_frames >= 40,
            'Missing or truncated AAC track');
        $audio = array_intersect_key((array) $a, array_flip(['codec_name', 'sample_rate', 'channels', 'duration', 'nb_read_frames']));
    }
    $v = $tracks['video'];
    $video = str_ends_with($name, '.mp4');
    $codec = $v->codec_name;
    $frames = (int) $v->nb_read_frames;
    $rotation = array_column($v->side_data_list ?? [], 'rotation')[0] ?? 0;
    [$width, $height] = $rotation % 180 ? [$v->height, $v->width] : [$v->width, $v->height];
    ensure($codec === ($video ? 'h264' : 'mjpeg') && [$width, $height] === MEDIA_OUTPUT[$name], "Wrong codec or size: $name");
    ensure($video ? ($frames >= 10 && $frames <= 13 && (float) $info->format->duration > 0.8
        && (float) $info->format->duration < 1.2) : ($frames === 1 && !str_contains($data, "Exif\0\0")), "Wrong duration or EXIF: $name");
    return compact('name', 'codec', 'width', 'height', 'rotation', 'frames', 'audio')
        + ['bytes' => strlen($data), 'sha256' => hash('sha256', $data)];
}

function mediaHandler(string $home): Closure
{
    return static function ($client, $method, $path, $headers) use ($home): void {
        $name = substr($path, 1);
        ensure($method === 'GET' && preg_match('/^(?:(?:movie|bad|denied|stall)\.mp4|index\.m3u8|part\d+\.ts)$/D', $name),
            'Unexpected stream request');
        file_put_contents("$home/events", "$name\n", FILE_APPEND);
        if ($name === 'stall.mp4') {
            fixturePending($client, $home, 28);
            return;
        }
        if ($name === 'denied.mp4') {
            fixtureReply($client, '', 403);
            return;
        }
        $data = $name === 'bad.mp4' ? 'broken' : file_get_contents("$home/stream/$name");
        $start = 0;
        $end = strlen($data) - 1;
        $extra = "Accept-Ranges: bytes\r\n";
        $partial = isset($headers['range']);
        if ($partial) {
            ensure(preg_match('/^bytes=(\d+)-(\d*)$/D', $headers['range'], $parts) === 1, 'Unexpected range');
            $start = (int) $parts[1];
            $end = $parts[2] === '' ? $end : min($end, (int) $parts[2]);
            if ($start > $end) {
                fixtureReply($client, '', 416);
                return;
            }
            $extra .= "Content-Range: bytes $start-$end/" . strlen($data) . "\r\n";
        }
        $mime = ['mp4' => 'video/mp4', 'ts' => 'video/mp2t', 'm3u8' => 'application/vnd.apple.mpegurl'];
        try {
            fixtureReply($client, substr($data, $start, $end - $start + 1), $partial ? 206 : 200,
                $mime[pathinfo($name, PATHINFO_EXTENSION)], $extra);
        } catch (RuntimeException $error) {
            if (!preg_match('/broken pipe|connection reset|SSL.*EOF/i', $error->getMessage())) {
                throw $error;
            }
        }
    };
}

function mediaConverter(string $home): void
{
    foreach (['bin', 'missing'] as $dir) {
        directory("$home/$dir");
        foreach (['bash', 'dirname'] as $exe) {
            symlink("/usr/bin/$exe", "$home/$dir/$exe");
        }
    }
    file_put_contents("$home/bin/ffmpeg", '#!' . PHP_BINARY . "\n" . <<<'PHP'
        <?php
        $home = getenv('HOME');
        $mode = getenv('SURFACE_OPERATION_PROBE');
        // The plugin passes an anonymous file on stdout. Reopening its procfs
        // path through PHP can create a separate file named "... (deleted)".
        if (end($argv) !== '/proc/self/fd/1' || !stream_is_local(STDOUT)) exit(2);
        $emit = static function (string $data): void {
            if (fwrite(STDOUT, $data) !== strlen($data) || !fflush(STDOUT)) exit(3);
        };
        file_put_contents("$home/converter.pid", (string) getmypid());
        if ($mode === 'Forged') $emit('not a JPEG');
        if ($mode === 'Unclaimed') $emit(file_get_contents("$home/source/rotate.jpg"));
        if (in_array($mode, ['Pending', 'Crash', 'Deadline', 'Full'], true)) {
            $emit('partial');
            if ($mode === 'Full') exit(1);
            sleep($mode === 'Deadline' ? 580 : 16);
            exit(1);
        }
        PHP);
    chmod("$home/bin/ffmpeg", 0700);
}

function mediaRun(string $home, string $bundle, string $action, string $log, array $env): void
{
    $proc = proc_open(['/usr/bin/setsid', '--', "$bundle/surface", '--check'], [['file', '/dev/null', 'r'],
        ['file', "$home/out", 'w'], ['file', $log, 'xb']], $pipes, $home, $env);
    try {
        if ($action === 'Crash') {
            until(fn() => is_file("$home/kill-ready"), 'Crash case ready', 6, 25000);
            ensure(proc_terminate($proc, SIGKILL), 'Failed crash simulation');
        }
        $status = until(static function () use ($proc) {
            $state = proc_get_status($proc);
            return $state['running'] ? null : $state;
        }, 'Standalone media operation', $action === 'Deadline' ? 580 : 33, 25000);
        preg_match('/Failed: [a-zA-Z0-9 \\\\_-]{1,96}/', file_get_contents($log), $failure);
        ensure($action === 'Crash' ? ($status['signaled'] && $status['termsig'] === SIGKILL)
            : ($status['exitcode'] === 0 && readJson("$home/out")->root->props->text === "$action verified"),
            "Wrong media exit or snapshot (exit {$status['exitcode']}, signal {$status['termsig']}) " . ($failure[0] ?? ''));
    } finally {
        if (proc_get_status($proc)['running']) {
            proc_terminate($proc, SIGKILL);
        }
        proc_close($proc);
        if (is_file("$home/converter.pid")) {
            $pid = (int) file_get_contents("$home/converter.pid");
            $ours = fn() => $pid > 1 && in_array("$home/bin/ffmpeg", explode("\0", (string) testCommandLine($pid)), true);
            try {
                until(fn() => !$ours(), 'Converter teardown', 1.5, 25000);
            } catch (RuntimeException $error) {
                if ($ours()) {
                    posix_kill($pid, SIGKILL);
                }
                throw $error;
            }
        }
    }
}

function mediaCase($server, string $action, string $home, string $bundle, string $out, array $env): array
{
    foreach (['converter.pid', 'files.jsonl', 'kill-ready', 'waiting', 'closed', 'events', 'server.error'] as $file) {
        if (is_file("$home/$file")) {
            unlink("$home/$file");
        }
    }
    $data = "$home/App Ω $action";
    copyTree("$home/source", $data);
    directory("$data/folder");
    symlink("$home/source/Кадр Ω.png", "$data/outside.png");
    $inputs = [];
    foreach (glob("$data/*") as $path) {
        if (is_file($path)) {
            $inputs[basename($path)] = hash_file('sha256', $path);
        }
    }
    $env += ['SURFACE_DATA_DIR' => $data, 'SURFACE_OPERATION_PROBE' => $action, 'TMPDIR' => $home,
        'MEDIA_PORT' => fixturePort($server)];
    if (in_array($action, ['Empty', 'Forged', 'Full', 'Unclaimed', 'Pending', 'Crash', 'Deadline', 'Missing'], true)) {
        $env['PATH'] = $home . ($action === 'Missing' ? '/missing' : '/bin');
    }
    $mpv = ['NoMpv' => "$home/missing.so", 'Relative' => 'mpv.so', 'BadMpv' => '/usr/lib/libc.so.6'];
    if (isset($mpv[$action])) {
        $env['SURFACE_MPV_LIBRARY'] = $mpv[$action];
    }
    $settings = "$bundle/lib/plugins/media_player.settings.json";
    $saved = file_get_contents($settings);
    $log = "$out/$action.log";
    try {
        if ($action === 'Untrusted') {
            unlink($settings);
        } elseif ($action === 'BadCA') {
            writeJson($settings, ['ca' => 'invalid']);
        }
        $start = hrtime(true);
        withFixture($server, "$home/server", mediaHandler($home), fn() => mediaRun($home, $bundle, $action, $log, $env),
            expectRejection: in_array($action, ['Untrusted', 'Hostname'], true));
        $seconds = round((hrtime(true) - $start) / 1e9, 3);
    } finally {
        file_put_contents($settings, $saved);
    }
    $events = is_file("$home/events") ? file("$home/events", FILE_IGNORE_NEW_LINES) : [];
    ensure(!str_contains(file_get_contents($log), 'PRIVATE_FIXTURE') && !glob("$home/surface-media-ca-*"), 'Media metadata or CA leak');
    ensure($action !== 'Deadline' || ($seconds > 539 && $seconds < 550), 'Converter deadline');
    ensure(!in_array($action, ['Crash', 'Pending', 'Unclaimed', 'Loading'], true) || $seconds < 5, 'Slow shutdown');
    ensure(!in_array($action, ['Loading', 'Stall'], true) || is_file("$home/closed"), 'Pending connection retained');
    ensure($action !== 'Stall' || ($seconds > 9 && $seconds < 20), 'Stream deadline');
    ensure(!in_array($action, ['Play', 'Replace', 'Exit'], true) || in_array('movie.mp4', $events, true), 'Missing MP4 request');
    ensure(!in_array($action, ['HLS', 'Replace'], true) || (in_array('index.m3u8', $events, true)
        && count(array_unique(preg_grep('/\.ts$/D', $events))) >= 2), 'Insufficient HLS segments');
    ensure(!in_array($action, ['Hostname', 'Untrusted', 'BadCA'], true) || !$events, 'Untrusted request');
    foreach (['Corrupt' => 'bad.mp4', 'Denied' => 'denied.mp4'] as $case => $file) {
        ensure($action !== $case || in_array($file, $events, true), 'Did not reach service');
    }
    $expected = $inputs;
    $files = [];
    if (is_file("$home/files.jsonl")) {
        foreach (file("$home/files.jsonl") as $line) {
            $row = json_decode($line, flags: JSON_THROW_ON_ERROR);
            $path = "$data/$row->file";
            ensure(basename($path) === $row->file && !isset($expected[$row->file]) && filesize($path) === $row->size,
                'Wrong media output');
            $expected[$row->file] = $row->sha256;
            $files[] = inspectMedia($path, $row->kind);
        }
    }
    $actual = [];
    foreach (new FilesystemIterator($data) as $file) {
        if ($file->isFile()) {
            $actual[$file->getFilename()] = hash_file('sha256', $file->getPathname());
        } else {
            ensure($file->getFilename() === 'folder' && !$file->isLink() && !(new FilesystemIterator($file->getPathname()))->valid(),
                'Unclaimed media directory');
        }
    }
    ensure($actual == $expected, 'Changed source or leaked output');
    return compact('seconds', 'events', 'files') + ['status' => 'PASS', 'logSha256' => hash_file('sha256', $log)];
}

function mediaDisplay(string $home, Closure $action): void
{
    $lock = fopen(sys_get_temp_dir() . '/surface-media-' . posix_getuid() . '.lock', 'c');
    ensure(flock($lock, LOCK_EX | LOCK_NB), 'Another display setup is active');
    $id = array_find(range(170, 199), fn($i) => !file_exists("/tmp/.X11-unix/X$i") && !file_exists("/tmp/.X$i-lock"));
    ensure($id !== null, 'No free test display');
    $auth = "$home/Xauth";
    touch($auth);
    chmod($auth, 0600);
    $env = ['HOME' => $home, 'PATH' => '/usr/bin', 'DISPLAY' => ":$id", 'XAUTHORITY' => $auth,
        'LP_NUM_THREADS' => '1', 'GALLIUM_DRIVER' => 'llvmpipe', 'MESA_SHADER_CACHE_DISABLE' => 'true',
        'XDG_RUNTIME_DIR' => $home, 'LIBGL_ALWAYS_SOFTWARE' => '1', 'LANG' => 'C.UTF-8', 'DBUS_SESSION_BUS_ADDRESS' => 'disabled:'];
    $proc = proc_open(['xauth', '-f', $auth, 'source', '-'], [['pipe', 'r'], STDOUT, STDERR], $pipes, $home, $env);
    fwrite($pipes[0], "add :$id . " . bin2hex(random_bytes(16)) . "\n");
    fclose($pipes[0]);
    ensure(proc_close($proc) === 0, 'Cannot set display authorization');
    $x = proc_open([getenv('SURFACE_TEST_XVFB') ?: 'Xvfb', ":$id", '-screen', '0', '800x600x24',
        '-auth', $auth, '-nolisten', 'tcp', '-noreset', '-extension', 'GLX'], [STDIN, STDOUT, STDERR], $pipes, $home, $env);
    try {
        until(fn() => file_exists("/tmp/.X11-unix/X$id") && proc_get_status($x)['running'], 'Private display', 6);
        fclose($lock);
        $action($env);
    } finally {
        stopTest($x);
    }
}

if (realpath($argv[0]) !== __FILE__) {
    return;
}
umask(0077);
isolatedProbe();
interruptAcceptance();
ensure(posix_setrlimit(POSIX_RLIMIT_CORE, 0, 0) && $argc >= 4, 'Use CLI CATALOG OUTPUT [--case NAME] [--deadline]');
[, $cli, $catalog, $out] = $argv;
$cases = [];
for ($i = 4; $i < $argc; ++$i) {
    if ($argv[$i] === '--deadline') {
        ensure(!isset($deadline), 'Repeated deadline');
        $deadline = true;
    } else {
        ensure($argv[$i] === '--case' && in_array($argv[$i + 1] ?? '', explode(' ', MEDIA_CASES . ' Deadline'), true),
            'Unexpected media case');
        $cases[] = $argv[++$i];
    }
}
$cases = $cases ?: explode(' ', MEDIA_CASES);
if (isset($deadline)) {
    $cases[] = 'Deadline';
}
ensure(count($cases) === count(array_unique($cases)) && !is_link($out) && !file_exists($out), 'Duplicate case or output');
directory($out);
$home = temporary(realpath(sys_get_temp_dir()), 'surface-media-');
try {
    $server = fixtureServer($home);
    $samples = mediaSamples($home);
    mediaConverter($home);
    $work = "$home/build";
    $build = buildProbe(realpath($cli), realpath($catalog), $work, 'media', ['linux'],
        ['SURFACE_MEDIA_PLAYER_CA_FILE' => "$home/ca.pem"]);
    removeTree("$work/Проект Ω");
    $bundle = "$work/bundle";
    $plugins = "$bundle/lib/plugins";
    ensure(readJson("$plugins/media_player.settings.json")->ca === file_get_contents("$home/ca.pem"), 'Wrong player CA');
    $rate = new RcStream();
    $report = compact('samples', 'build') + ['host' => php_uname(), 'level' => 'Standalone, private X11 and local TLS',
        'ffmpeg' => explode("\n", output(['ffmpeg', '-version']))[0], 'mpv' => explode("\n", output(['mpv', '--version']))[0],
        'settings' => true, 'catalog' => $rate->digest("$catalog/catalog.json"), 'cases' => []];
    foreach ([__FILE__, __DIR__ . '/fixture-http.php', __DIR__ . '/probe.php', "$bundle/surface.bin",
        ...glob("$plugins/*.so")] as $file) {
        $report['sha256'][basename($file)] = $rate->digest($file);
    }
    mediaDisplay($home, function ($env) use (&$report, $server, $cases, $home, $bundle, $out) {
        foreach ($cases as $action) {
            try {
                $row = mediaCase($server, $action, $home, $bundle, $out, $env);
            } catch (AcceptanceInterrupted $error) {
                throw $error;
            } catch (Throwable $error) {
                $row = ['status' => 'FAIL', 'reason' => $error->getMessage()];
            }
            $report['cases'][$action] = $row;
            echo "$action {$row['status']} ", $row['reason'] ?? '', "\n";
            writeJson("$out/results.json", $report);
        }
    });
} finally {
    if (isset($server)) {
        fclose($server);
    }
    removeTree($home);
}
exit((int) in_array('FAIL', array_column($report['cases'], 'status'), true));

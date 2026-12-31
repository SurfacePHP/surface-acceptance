<?php

declare(strict_types=1);

require __DIR__ . '/providers.php';
require __DIR__ . '/mobile-media.php';

umask(0077);
isolatedProbe();
$home = workspace('local-services');
$server = fixtureServer($home);
$origin = 'https://127.0.0.1:' . fixturePort($server);
$get = static function ($path, $body = null, $headers = []) use ($origin, $home) {
    $opts = ['method' => $body === null ? 'GET' : 'POST', 'timeout' => 6, 'follow_location' => 0,
        'header' => ['Connection: close', ...$headers]];
    if ($body !== null) {
        $opts['content'] = json_encode($body, JSON_THROW_ON_ERROR);
        $opts['header'][] = 'Content-Type: application/json';
    }
    return file_get_contents($origin . $path, false, stream_context_create([
        'ssl' => ['cafile' => "$home/ca.pem"], 'http' => $opts,
    ]));
};
withFixture($server, "$home/state", serviceHandler($home, 'google:retry'), function () use ($get) {
    foreach (['cancelled', 'completed'] as $state) {
        $prefix = '/surface/social-auth';
        $request = ['operation' => 'google', 'arguments' => ['nonce' => PROBE_NONCE, 'clientId' => PROBE_CLIENT]];
        $codes = json_decode($get("$prefix/start", $request), flags: JSON_THROW_ON_ERROR);
        ensure($codes->launch !== $codes->poll && $get("$prefix/open/$codes->launch") === '{"confirmed":true}', 'Bad handoff');
        $result = json_decode($get("$prefix/status", new stdClass(), ["Authorization: Bearer $codes->poll"]), flags: JSON_THROW_ON_ERROR);
        ensure($result->state === $state, 'Wrong provider state');
    }
});
ensure(file("$home/events", FILE_IGNORE_NEW_LINES) === ['start', 'open', 'status', 'start', 'open', 'status'], 'Missing retry');
withFixture($server, "$home/state", serviceHandler($home, 'report:mismatch'), function () use ($get) {
    foreach (['a', 'b'] as $letter) {
        $id = str_repeat($letter, 32);
        $answer = json_decode($get('/api/42/store/?sentry_version=7&sentry_key=demo', ['platform' => 'php',
            'message' => 'PHP RuntimeException at app.php:10', 'level' => 'error', 'event_id' => $id]), flags: JSON_THROW_ON_ERROR);
        ensure($answer->id === ($letter === 'a' ? 'not-the-event' : $id), 'Wrong capture receipt');
    }
});
directory("$home/stream");
file_put_contents("$home/stream/movie.mp4", '1234567890');
withFixture($server, "$home/state", mediaHandler($home), function () use ($get) {
    ensure($get('/movie.mp4', null, ['Range: bytes=2-5']) === '3456'
        && $get('/movie.mp4', null, ['Range: bytes=6-']) === '7890' && $get('/bad.mp4') === 'broken', 'Bad ranges');
});
fclose($server);
$sink = stream_socket_server('tcp://127.0.0.1:0');
directory("$home/files");
withFixture($sink, "$home/state", mediaSink($home), function () use ($sink) {
    $url = 'http://127.0.0.1:' . fixturePort($sink) . '/retry.jpg';
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => 'Content-Type: image/jpeg',
        'content' => 'fixture', 'timeout' => 4, 'follow_location' => 0]]);
    ensure(file_get_contents($url, false, $ctx) === 'ok', 'Wrong sink reply');
}, false);
fclose($sink);
ensure(file_get_contents("$home/files/retry.jpg") === 'fixture', 'Truncated output');
echo "PASS: loopback TLS, browser handoff, cancellation, retry, event mismatch, byte ranges and upload\n";
if ($argv[1] ?? false) {
    ensure($argv[1] === '--samples', 'Expected --samples');
    removeTree("$home/stream");
    $files = mediaSamples($home, 6);
    ensure(isset($files['part00.ts'], $files['part01.ts'], $files['track.mp4'], $files['index.m3u8']), 'Missing sample');
    mediaFF($home, '-i', 'source/rotate.jpg', '-vf', 'scale=80:160', '-map_metadata', '-1', '-threads', '1', 'rotated.jpg');
    mediaFF($home, '-i', 'source/track.mp4', '-map_metadata', '-1', '-c', 'copy', 'track.mp4');
    inspectMedia("$home/rotated.jpg", 'rotated.jpg');
    inspectMedia("$home/track.mp4", 'track.mp4');
    echo "PASS: FFmpeg sample generation, HLS segments, rotated JPEG and silent AAC stream\n";
}

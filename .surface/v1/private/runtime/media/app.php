<?php

declare(strict_types=1);

use Surface\MediaPipeline\MediaPipeline as Pipeline;
use Surface\MediaPlayer\MediaPlayer as Player;
use Surface\Native;
use Surface\Storage;

require getenv('SURFACE_AUTOLOAD');
require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/operations.php';

function mediaInput(string $name): string
{
    $dir = (new Storage('dev.surfacephp.media'))->directory();
    if (is_file(__DIR__ . '/fixtures/' . $name)) {
        verifyResult(copy(__DIR__ . '/fixtures/' . $name, "$dir/$name"), 'Cannot copy sample');
    }
    return "$dir/$name";
}

function mediaCheck(array $item, string $source, string $kind): void
{
    $path = $item['path'];
    clearstatcache();
    $image = str_ends_with($kind, '.jpg');
    verifyResult(is_string($path) && $path !== $source && is_file($path) && !is_link($path)
        && filesize($path) > 0 && $item['bytes'] === filesize($path)
        && $item['mime'] === ($image ? 'image/jpeg' : 'video/mp4'), 'Wrong file result');
    $bytes = file_get_contents($path);
    verifyResult($image ? str_starts_with($bytes, "\xFF\xD8\xFF") && str_ends_with($bytes, "\xFF\xD9")
        : substr($bytes, 4, 4) === 'ftyp' && str_contains($bytes, 'mdat') && str_contains($bytes, 'moov'), 'File format');
    if (getenv('SURFACE_OPERATION_PROBE')) {
        verifyResult(dirname($path) === dirname($source) && (fileperms($path) & 0777) === 0600, 'Output privacy');
        $entry = json_encode(['kind' => $kind, 'file' => basename($path), 'size' => $item['bytes'],
            'sha256' => hash('sha256', $bytes)], JSON_THROW_ON_ERROR);
        file_put_contents(getenv('HOME') . '/files.jsonl', $entry . "\n", FILE_APPEND);
    } else {
        // Only the generated samples are returned to the local test harness.
        $context = stream_context_create(['http' => ['method' => 'POST',
            'header' => "Content-Type: {$item['mime']}\r\nConnection: close",
            'content' => $bytes, 'timeout' => 10, 'follow_location' => 0]]);
        verifyResult(@file_get_contents("http://127.0.0.1:18726/$kind", false, $context) === 'ok', 'Output transport');
        verifyResult(unlink($path), 'Output cleanup');
    }
}

function convertSample(string $action): Generator
{
    $png = mediaInput('Кадр Ω.png');
    $bad = mediaInput('broken.jpg');
    $video = mediaInput('silent.mp4');
    $photo = static fn() => Pipeline::photo($png, 160);
    switch ($action) {
        case 'Damage':
            yield from expectNativeError(static fn() => Pipeline::photo($bad));
            yield from expectNativeError(static fn() => Pipeline::video($bad));
            yield from expectNativeError(static fn() => Pipeline::photo($png . '.missing'));
            yield from expectNativeError(static fn() => Pipeline::video(__FILE__));
            if (getenv('SURFACE_OPERATION_PROBE')) {
                yield from expectNativeError(static fn() => Pipeline::photo(mediaInput('outside.png')));
                yield from expectNativeError(static fn() => Pipeline::photo(mediaInput('folder')));
            }
            mediaCheck(yield $photo(), $png, 'retry.jpg');
            break;
        case 'WrongType':
            yield from expectNativeError(static fn() => Pipeline::video($png));
            yield from expectNativeError(static fn() => Pipeline::photo($video));
            break;
        case 'Photo':
            $hash = hash_file('sha256', $png);
            $a = yield Pipeline::photo($png, 240, 12);
            $b = yield Pipeline::photo($png, 240, 98);
            verifyResult($a['path'] !== $b['path'] && $a['bytes'] < $b['bytes'], 'JPEG quality');
            mediaCheck($a, $png, 'low.jpg');
            mediaCheck($b, $png, 'high.jpg');
            mediaCheck(yield Pipeline::photo($png, 4096, 100), $png, 'original.jpg');
            verifyResult(hash_file('sha256', $png) === $hash, 'Source overwritten');
            break;
        case 'Rotate':
            $jpg = mediaInput('rotate.jpg');
            mediaCheck(yield Pipeline::photo($jpg, 160), $jpg, 'rotated.jpg');
            break;
        case 'Video':
            $hash = hash_file('sha256', $video);
            $started = Pipeline::video($video, 1080);
            yield from expectNativeError($photo, 'busy');
            $converted = yield $started;
            verifyResult($started->poll() && $started->result() === $converted, 'Result lost');
            mediaCheck($converted, $video, 'silent.mp4');
            verifyResult(hash_file('sha256', $video) === $hash, 'Source changed');
            break;
        case 'Portrait':
            $source = mediaInput('portrait.mp4');
            mediaCheck(yield Pipeline::video($source), $source, 'portrait.mp4');
            break;
        case 'Track':
            $source = mediaInput('track.mp4');
            mediaCheck(yield Pipeline::video($source), $source, 'track.mp4');
            break;
        case 'Release':
            $ok = yield Native::request('test_media', 'photo', ['path' => $png, 'maxEdge' => 240, 'quality' => 80]);
            $closed = yield Native::request('test_media', 'video', ['path' => $video, 'resolution' => 720]);
            $stopped = yield Native::request('test_media', 'play',
                ['url' => 'https://127.0.0.1:18725/movie.mp4', 'video' => false]);
            verifyResult($ok && $closed && $stopped && (yield Player::status()) === null, 'Teardown failed');
            break;
        case 'Missing':
        case 'Empty':
        case 'Forged':
        case 'Full':
        case 'Deadline':
            yield from expectNativeError($photo, match ($action) {
                'Missing' => 'FFmpeg unavailable', 'Empty' => 'empty output', 'Forged' => 'invalid output',
                'Full' => 'conversion failed', 'Deadline' => 'timed out',
            });
            break;
        case 'Unclaimed':
        case 'Pending':
        case 'Crash':
            $request = $photo();
            $start = microtime(true);
            while (!file_exists(getenv('HOME') . '/converter.pid')) {
                verifyResult(microtime(true) - $start < 5, 'Converter did not start');
                usleep(10000);
            }
            if ($action === 'Unclaimed') {
                usleep(450000);
            } else {
                verifyResult(!$request->poll(), 'Conversion was not pending');
                yield from expectNativeError($photo, 'busy');
                if ($action === 'Crash') {
                    touch(getenv('HOME') . '/kill-ready');
                    sleep(25);
                }
            }
            break;
        default: throw new LogicException('Unknown conversion');
    }
}

function playerState(string $target, int $minimum = 0): Generator
{
    $start = microtime(true);
    do {
        $state = yield Player::status();
        if ($target === 'stopped' && $state === null) return null;
        if ($state !== null) {
            verifyResult(is_bool($state['playing']) && is_bool($state['failed'])
                && is_int($state['milliseconds']) && $state['milliseconds'] >= 0, 'Invalid playback state');
            if ($target === 'failed' && $state['failed'] && !$state['playing']) return $state;
            if ($target !== 'failed') verifyResult(!$state['failed'], 'Stream failed');
            if (in_array($target, ['playing', 'paused'], true) && $state['playing'] === ($target === 'playing')
                && $state['milliseconds'] >= $minimum) return $state;
        }
        if (getenv('SURFACE_OPERATION_PROBE')) usleep(20000);
    } while (microtime(true) - $start < ($target === 'failed' ? 22 : 10));
    throw new LogicException("Never $target");
}

function controlPlayer(string $action): Generator
{
    $port = getenv('MEDIA_PORT') ?: '18725';
    verifyResult(ctype_digit($port) && (int) $port < 65536, 'Invalid port');
    $base = "https://127.0.0.1:$port";
    $url = "$base/movie.mp4";
    switch ($action) {
        case 'Idle':
            verifyResult((yield Player::status()) === null, 'Playback leaked');
            yield from expectNativeError(Player::pause(...), 'playback_unavailable');
            yield from expectNativeError(Player::resume(...), 'playback_unavailable');
            yield from expectNativeError(static fn() => Player::seek(25), 'playback_unavailable');
            yield Player::stop();
            yield Player::stop();
            break;
        case 'NoMpv':
        case 'Relative':
        case 'BadMpv':
        case 'BadCA':
            yield from expectNativeError(static fn() => Player::play($url), match ($action) {
                'NoMpv' => 'missing_libmpv', 'Relative' => 'absolute_library_path_required',
                'BadMpv' => 'incompatible_libmpv', 'BadCA' => 'invalid_ca',
            });
            verifyResult((yield Player::status()) === null, 'Unexpected player');
            break;
        case 'Untrusted':
        case 'Hostname':
        case 'Stall':
        case 'Corrupt':
        case 'Denied':
        case 'Broken':
            yield Player::play(match ($action) {
                'Hostname' => str_replace('127.0.0.1', 'localhost', $url),
                'Corrupt', 'Broken' => "$base/bad.mp4", 'Denied' => "$base/denied.mp4",
                'Stall' => "$base/stall.mp4", default => $url,
            }, video: $action !== 'Broken');
            yield from playerState('failed');
            yield Player::stop();
            yield from playerState('stopped');
            break;
        case 'Play':
        case 'HLS':
        case 'Replace':
        case 'Exit':
            yield Player::play($action === 'HLS' ? "$base/index.m3u8" : $url, video: true);
            if (!getenv('SURFACE_OPERATION_PROBE')) break;
            yield from playerState('playing', 120);
            if ($action === 'Exit') break;
            if ($action === 'Replace') {
                yield Player::play("$base/index.m3u8", video: true);
                yield from playerState('playing', 120);
            }
            yield Player::pause();
            $paused = yield from playerState('paused');
            usleep(180000);
            $again = yield from playerState('paused');
            verifyResult(abs($paused['milliseconds'] - $again['milliseconds']) < 120, 'Pause drift');
            yield Player::seek(3400);
            $seek = yield from playerState('paused', 3000);
            verifyResult($seek['milliseconds'] < 4300, 'Seek target');
            yield Player::resume();
            yield from playerState('playing', $seek['milliseconds'] + 120);
            yield Player::stop();
            yield Player::stop();
            yield from playerState('stopped');
            break;
        case 'Pause':
            yield Player::pause();
            yield from playerState('paused');
            break;
        case 'BadSeek':
            yield from expectNativeError(static fn() => Native::request('media_player', 'seek', ['milliseconds' => -1]));
            yield from expectNativeError(static fn() => Native::request('media_player', 'seek', ['milliseconds' => '1']));
            yield from playerState('paused');
            break;
        case 'BadPlay':
            foreach ([
                ['url' => 'https://127.0.0.1:0/movie.mp4', 'video' => false],
                ['url' => $url, 'video' => 123],
                ['url' => $url . '\\invalid', 'video' => false],
            ] as $args) {
                yield from expectNativeError(static fn() => Native::request('media_player', 'play', $args));
            }
            yield from playerState('stopped');
            break;
        case 'Seek':
            yield Player::seek(3400);
            $seek = yield from playerState('paused', 3200);
            verifyResult($seek['milliseconds'] <= 3600, 'Wrong seek target');
            break;
        case 'Resume':
            yield Player::resume();
            yield from playerState('playing', 3600);
            break;
        case 'Stop':
            yield Player::stop();
            yield from playerState('stopped');
            yield Player::stop();
            break;
        case 'Loading':
            yield Player::play("$base/stall.mp4", video: true);
            $deadline = microtime(true) + 4;
            while (!is_file(getenv('HOME') . '/waiting')) {
                verifyResult(microtime(true) < $deadline, 'Expected pending HTTPS');
                usleep(10000);
            }
            break;
        default: throw new LogicException('Unknown playback action');
    }
}

function media(string $action): Generator
{
    if ($action === 'Invalid') {
        foreach ([
            static fn() => Pipeline::photo('relative'), static fn() => Pipeline::photo("/bad\0path"),
            static fn() => Pipeline::photo('/image', 63), static fn() => Pipeline::photo('/image', 4097),
            static fn() => Pipeline::photo('/image', quality: 101), static fn() => Pipeline::video('/clip', 480),
            static fn() => Player::play('file:///tmp/file'), static fn() => Player::play('http://127.0.0.1'),
            static fn() => Player::play('https://name:pass@localhost'), static fn() => Player::seek(-1),
            static fn() => Player::play('https://localhost/' . str_repeat('a', 4096)),
        ] as $attempt) {
            try {
                $attempt();
                throw new LogicException('Invalid media accepted');
            } catch (InvalidArgumentException) {
            }
        }
        yield from expectNativeError(static fn() => Native::request('media_player', 'play',
            ['url' => 'file:///tmp/bad', 'video' => true]));
        yield from expectNativeError(static fn() => Native::request('media_pipeline', 'photo',
            ['path' => mediaInput('Кадр Ω.png'), 'maxEdge' => 12, 'quality' => 20]));
    } elseif (in_array($action, ['Damage', 'WrongType', 'Photo', 'Rotate', 'Video', 'Portrait', 'Track', 'Release', 'Missing', 'Empty',
        'Forged', 'Full', 'Deadline', 'Pending', 'Unclaimed', 'Crash'], true)) {
        yield from convertSample($action);
    } else {
        yield from controlPlayer($action);
    }
    return "$action verified";
}

$action = getenv('SURFACE_OPERATION_PROBE');
$mobile = ['Invalid', 'Damage', 'Photo', 'Rotate', 'Video', 'Portrait', 'Track', 'WrongType', 'Idle', 'Broken', 'Play',
    'Pause', 'Seek', 'Resume', 'Stop', 'HLS', 'BadSeek', 'BadPlay', 'Release'];
probePanel('Media tests', $action ? [$action] : $mobile, media(...), $action === 'Deadline' ? 565 : 40);

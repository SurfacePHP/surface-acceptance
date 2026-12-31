<?php

declare(strict_types=1);

use Surface\DeepLinks\DeepLinks;
use Surface\ShareTarget\ShareTarget;

require getenv('SURFACE_AUTOLOAD');
require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/operations.php';

function invalidCallback(Closure $callback): void
{
    try {
        $callback();
    } catch (InvalidArgumentException) {
        return;
    }
    throw new LogicException('Invalid callback accepted');
}

function received(string $action): Generator
{
    $base = 'dev.surfacephp.incoming://open/login';
    $fixture = "$base?state=sample&code=a%2Bb";
    switch ($action) {
        case 'Link':
            $url = yield DeepLinks::next();
            verifyResult($url === $fixture, 'Wrong URL');
            verifyResult(DeepLinks::authorizationCode($url, $base, 'sample') === 'a+b', 'Wrong code');
            verifyResult((yield DeepLinks::next()) === null, 'Duplicate URL');
            break;
        case 'Empty':
            verifyResult((yield DeepLinks::next()) === null && (yield DeepLinks::next()) === null, 'Unexpected link');
            break;
        case 'HTTPS':
            verifyResult((yield DeepLinks::next()) === 'https://login.example.invalid/open/inbox', 'Wrong HTTPS URL');
            verifyResult((yield DeepLinks::next()) === null, 'Duplicate HTTPS URL');
            break;
        case 'Invalid':
            foreach ([
                $fixture . '&state=sample', $fixture . '&%63ode=a', $fixture . '&error=invalid',
                "$base?code=a", "$base?state=sample&code=", "$base?state=other&code=a", $fixture . '#',
                "$base/other?state=sample&code=a", "$base?state=sample&code=%", "$base?state=sample&code=a%0D%0A",
                $fixture . str_repeat('s', 8192),
            ] as $url) {
                invalidCallback(static fn() => DeepLinks::authorizationCode($url, $base, 'sample'));
            }
            invalidCallback(static fn() => ShareTarget::remove('../invalid'));
            verifyResult(DeepLinks::authorizationCode($fixture, $base, 'sample') === 'a+b', 'Valid retry failed');
            break;
        case 'None':
            verifyResult((yield ShareTarget::peek()) === null && (yield ShareTarget::peek()) === null, 'Unexpected share');
            break;
        case 'Pending':
            $request = ShareTarget::peek();
            verifyResult(!$request->poll(), 'Expected pending confirmation');
            yield from expectNativeError(ShareTarget::peek(...), 'busy');
            verifyResult(!$request->poll(), 'Unexpected confirmation');
            break;
        case 'Missing':
        case 'Large':
        case 'Unsafe':
        case 'Busy':
        case 'Failed':
        case 'Timeout':
            yield from expectNativeError(ShareTarget::peek(...), match ($action) {
                'Large' => '32 MiB', 'Unsafe' => 'regular file', 'Busy' => 'inbox full',
                'Failed' => 'confirmation failed', 'Timeout' => 'timed out', default => '',
            });
            verifyResult(((yield ShareTarget::peek()) === null) === ($action !== 'Busy'), 'Partial import or bad retry');
            break;
        case 'Text':
        case 'Single':
        case 'Pair':
        case 'Remove':
            $item = yield ShareTarget::peek();
            verifyResult(is_array($item) && preg_match('/\A[0-9a-f]{32}\z/', $item['id'])
                && $item === (yield ShareTarget::peek()), 'Inconsistent inbox');
            if ($action === 'Remove') {
                verifyResult((yield ShareTarget::remove($item['id'])) === true, 'Removal failed');
                clearstatcache();
                foreach ($item['files'] as $file) {
                    verifyResult(!file_exists($file['path']), 'File retained');
                }
                verifyResult((yield ShareTarget::remove($item['id'])) === true, 'Removal retry failed');
                $next = yield ShareTarget::peek();
                verifyResult(!$next || $next['id'] !== $item['id'], 'Share retained');
                break;
            }
            if ($action === 'Text') {
                verifyResult($item['text'] === 'https://sample.invalid/share' && $item['files'] === [], 'Shared text');
                break;
            }
            verifyResult($item['text'] === null && count($item['files']) === ($action === 'Single' ? 1 : 2), 'Share shape');
            foreach ($item['files'] as $i => $file) {
                $expected = ["Surface Alpha\n", "Surface Bravo\n"][$i];
                $path = $file['path'];
                verifyResult(is_file($path) && !is_link($path) && basename(dirname($path)) === $item['id']
                    && $file['bytes'] === strlen($expected) && file_get_contents($path) === $expected, 'Shared data');
                if (getenv('SURFACE_OPERATION_PROBE')) {
                    verifyResult((fileperms($path) & 0777) === 0600 && (fileperms(dirname($path)) & 0777) === 0700,
                        'Wrong file permissions');
                } else {
                    verifyResult($file['mime'] === 'text/plain', 'Wrong shared MIME type');
                }
            }
            break;
        default:
            throw new LogicException('Unknown action');
    }
    return "$action verified";
}

$action = getenv('SURFACE_OPERATION_PROBE');
$actions = $action ? [$action] : ['Link', 'Empty', 'Invalid', 'None', 'Text', 'Single', 'Pair', 'Remove', 'HTTPS'];
probePanel('Inbox probe', $actions, received(...));

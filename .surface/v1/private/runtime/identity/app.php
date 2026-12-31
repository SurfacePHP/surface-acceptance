<?php

declare(strict_types=1);

use Surface\Native;
use Surface\NativePluginException;
use Surface\Passkeys\Passkeys;
use Surface\SocialAuth\SocialAuth;

require getenv('SURFACE_AUTOLOAD');
require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/operations.php';

function identity(string $action): Generator
{
    $challenge = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $domain = 'login.example.invalid';
    $client = '123-fixture.apps.googleusercontent.com';
    if ($action === 'Invalid') {
        foreach ([
            static fn() => Passkeys::register($domain, 'Demo', $challenge, '', 'demo', 'Fixture'),
            static fn() => Passkeys::authenticate($domain, $challenge, ['!']),
            static fn() => Passkeys::authenticate('https://wrong.invalid', $challenge),
            static fn() => SocialAuth::google('invalid', $challenge),
            static fn() => SocialAuth::apple('bad'),
        ] as $bad) {
            try {
                $bad();
                throw new LogicException('Invalid input accepted');
            } catch (InvalidArgumentException) {
            }
        }
        foreach (['register', 'authenticate'] as $op) {
            yield from expectNativeError(static fn() => Native::request('passkeys', $op, ['challenge' => $challenge]),
                'invalid_request');
        }
        yield from expectNativeError(static fn() => Native::request('social_auth', 'google', ['clientId' => $client]),
            'invalid_request');
        return 'Invalid verified';
    }
    if ($action === 'Apple') {
        yield from expectNativeError(static fn() => SocialAuth::apple($challenge), 'unsupported_provider');
        return 'Apple verified';
    }
    $request = match ($action) {
        'Google' => SocialAuth::google($client, $challenge),
        'Enroll' => Passkeys::register($domain, 'Fixture', $challenge, 'AQ', 'demo', 'Example'),
        'Known' => Passkeys::authenticate($domain, $challenge, ['AQ']),
        'Discover' => Passkeys::authenticate($domain, $challenge),
    };
    try {
        yield $request;
        throw new LogicException('Unexpected offline credential');
    } catch (NativePluginException $error) {
        return "$action $error->reason";
    }
}

probePanel('Credential Manager', ['Invalid', 'Apple', 'Google', 'Enroll', 'Known', 'Discover'], identity(...));

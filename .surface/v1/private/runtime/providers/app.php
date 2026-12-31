<?php

declare(strict_types=1);

use Surface\App;
use Surface\CrashReporting\CrashReporting as Reports;
use Surface\Native;
use Surface\NativePluginException;
use Surface\Passkeys\Passkeys;
use Surface\SocialAuth\SocialAuth;
use Surface\Stripe\Stripe;
use Surface\Text;

require getenv('SURFACE_AUTOLOAD');
require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/operations.php';

const TEST_RP = 'login.example.invalid';
const TEST_NONCE = 'ZmFrZS1ub25jZS1mb3ItdGVzdHMtMDE';
const TEST_CLIENT = '123-fixture.apps.googleusercontent.com';
const TEST_MERCHANT = 'Local Shop Ω';

function validPayment(): Surface\NativeRequest
{
    return Stripe::present('pk_test_demo', 'pi_demo_secret_fixture', TEST_MERCHANT, 'US');
}

function ensureRejected(Closure $start): void
{
    try {
        $start();
        throw new LogicException('Invalid input accepted');
    } catch (InvalidArgumentException) {
    }
}

function marker(string $file): void
{
    $stop = microtime(true) + 5.0;
    while (!is_file(getenv('HOME') . '/' . $file)) {
        verifyResult(microtime(true) < $stop, 'Fixture did not receive request');
        usleep(10000);
    }
}

function reportProbe(string $mode): Generator
{
    $port = getenv('TEST_PORT');
    verifyResult(ctype_digit($port) && (int) $port <= 65535, 'Local test port required');
    $dsn = "https://demo@127.0.0.1:$port/42";
    $capture = static fn() => Reports::capture(new RuntimeException('MUST NEVER BE SENT'));
    verifyResult((yield Reports::disable()) === true, 'Initial disable');
    yield from expectNativeError($capture, 'reporting disabled');
    verifyResult((yield Reports::enable($dsn)) === true && (yield Reports::enable($dsn)) === true, 'Enable twice');
    yield from expectNativeError(static fn() => Reports::enable($dsn . '1'), 'disable reporting');
    if (in_array($mode, ['pending', 'disable'], true)) {
        $pending = $capture();
        marker('waiting');
        verifyResult(!$pending->poll(), 'Capture should still be pending');
        yield from expectNativeError($capture, 'busy');
        if ($mode === 'pending') return;
        verifyResult((yield Reports::disable()) === true, 'Pending disable');
        yield from expectNativeError(static fn() => $pending, 'unknown request');
        yield from expectNativeError($capture, 'reporting disabled');
        marker('closed');
        verifyResult((yield Reports::enable($dsn)) === true, 'Restart after cancellation');
    } elseif ($mode !== 'ok') {
        yield from expectNativeError($capture, match ($mode) {
            'mismatch' => 'delivery not confirmed', 'invalid', 'large' => 'invalid response',
            'redirect' => 'unexpected service response', 'badca' => 'invalid CA',
            default => 'service unavailable',
        });
        if (in_array($mode, ['untrusted', 'badca'], true)) return;
    }
    $id = yield $capture();
    verifyResult(is_string($id) && preg_match('/^[a-f0-9]{32}$/D', $id)
        && $id === file_get_contents(getenv('HOME') . '/last-id'), 'Wrong event ID');
    verifyResult((yield Reports::disable()) === true && (yield Reports::disable()) === true, 'Disable twice');
    yield from expectNativeError($capture, 'reporting disabled');
}

function loginProbe(string $op, string $mode): Generator
{
    $start = match ($op) {
        'google' => static fn() => SocialAuth::google(TEST_CLIENT, TEST_NONCE),
        'apple' => static fn() => SocialAuth::apple(TEST_NONCE),
        'stripe' => validPayment(...),
    };
    if ($mode === 'wallet') {
        yield from expectNativeError(static fn() => Stripe::present('pk_test_demo', 'pi_demo_secret_fixture',
            TEST_MERCHANT, 'US', 'merchant.example.invalid'), 'native wallet unsupported');
        return;
    }
    if ($mode === 'pending' || $mode === 'pending-poll') {
        $first = $start();
        yield from expectNativeError($start, 'busy');
        marker('waiting');
        verifyResult(!$first->poll(), 'Expected pending operation');
        return;
    }
    if (in_array($mode, ['ok', 'delayed', 'retry'], true)) {
        if ($mode === 'retry') yield from expectNativeError($start, 'cancelled');
        $pending = $start();
        verifyResult(!$pending->poll(), 'Operation completed without browser interaction');
        yield from expectNativeError($start, 'busy');
        $value = yield $pending;
        if ($op === 'stripe') {
            verifyResult($value === 'completed', 'Unexpected payment status');
        } else {
            verifyResult(count($value) === 2 && $value['provider'] === $op
                && $value['idToken'] === "synthetic.$op.result", 'Unexpected provider response');
        }
        verifyResult($pending->poll() && $pending->result() === $value, 'Result changed after completion');
        return;
    }
    $reason = match ($mode) {
        'missing' => 'build the app with', 'untrusted', 'deny', 'timeout', 'hostname' => 'service unavailable',
        'bad-origin' => 'HTTPS origin', 'bad-json', 'link' => 'invalid plugin settings', 'badca' => 'invalid CA',
        'invalid', 'large' => 'invalid response', 'redirect' => 'unexpected service response',
        'same' => 'must differ', 'short' => 'invalid session', 'browser' => 'browser unavailable',
        'wrong' => 'wrong provider', 'empty' => 'missing token', 'cancelled' => 'cancelled',
        'failed' => $op === 'stripe' ? 'payment_failed' : 'authorization_failed',
        'unknown', 'drop', 'expired' => 'status_unknown',
    };
    yield from expectNativeError($start, $reason);
}

function b64url(string $raw): string
{
    return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
}

function keyProbe(string $mode): Generator
{
    // Never talk to a real authenticator. Require the fixture in this process.
    $lib = getenv('HOME') . '/libfido2.so.1';
    verifyResult(is_file($lib) && getenv('LD_PRELOAD') === $lib
        && str_contains(file_get_contents('/proc/self/maps'), "$lib\n"), 'FIDO2 double missing');
    $register = static fn() => Passkeys::register(TEST_RP, 'Demo', TEST_NONCE, b64url('user'), 'User', 'Demo User');
    $get = static fn() => Passkeys::authenticate(TEST_RP, TEST_NONCE, [b64url('test')]);
    if ($mode === 'missing') {
        yield from expectNativeError($get, 'build the app with');
        return;
    }
    yield from expectNativeError(static fn() => Passkeys::authenticate('other.example.invalid', TEST_NONCE),
        'untrusted relying party');
    if ($mode === 'pending') {
        $request = $get();
        marker('waiting');
        verifyResult(!$request->poll(), 'Expected pending assertion');
        yield from expectNativeError($register, 'busy');
        return;
    }
    if ($mode !== 'ok') {
        $failure = match ($mode) {
            'none', 'two', 'nouser', 'multiple' => 'unavailable',
            'timeout' => 'timed out', 'cancel' => 'cancelled', 'flags' => 'verification required',
            'wrong' => 'unexpected credential', 'wrong-id' => 'invalid registration',
            'short' => 'invalid registration', 'bad-signature' => 'unavailable',
        };
        yield from expectNativeError(in_array($mode, ['short', 'wrong-id'], true) ? $register : $get, $failure);
        file_put_contents(getenv('HOME') . '/key-mode', 'ok');
    }
    foreach ([$register, $get, static fn() => Passkeys::authenticate(TEST_RP, TEST_NONCE)] as $index => $start) {
        $credential = yield $start();
        verifyResult($credential['id'] === b64url('test') && $credential['rawId'] === $credential['id']
            && $credential['type'] === 'public-key', 'Wrong credential');
        $response = $credential['response'];
        $client = json_decode(base64_decode(strtr($response['clientDataJSON'], '-_', '+/'), true),
            true, flags: JSON_THROW_ON_ERROR);
        verifyResult($client['challenge'] === TEST_NONCE && $client['origin'] === 'https://' . TEST_RP
            && !$client['crossOrigin'] && $client['type'] === ($index ? 'webauthn.get' : 'webauthn.create'),
            'Client data mismatch');
        if (!$index) {
            $attestation = base64_decode(strtr($response['attestationObject'], '-_', '+/'), true);
            verifyResult(str_contains($attestation, 'none') && str_ends_with($attestation,
                str_repeat("\0", 16) . "\0\4test\xa0"), 'Identifying data retained');
        } else {
            verifyResult($response['signature'] === b64url('fixture') && $response['userHandle'] === b64url('user')
                && $response['authenticatorData'] === b64url(str_repeat("\0", 32) . "\5\0\0\0\0"), 'Assertion fields');
        }
    }
}

function providers(string $name): Generator
{
    [$op, $mode] = explode(':', $name, 2);
    switch ($op) {
        case 'invalid':
            ensureRejected(static fn() => Reports::enable('http://example.invalid/1'));
            ensureRejected(static fn() => SocialAuth::google('bad', TEST_NONCE));
            ensureRejected(static fn() => SocialAuth::apple('bad'));
            ensureRejected(static fn() => Stripe::present('invalid', 'invalid', 'Demo'));
            ensureRejected(static fn() => Stripe::present('pk_test_demo', 'pi_demo_secret_fixture', "\x01"));
            ensureRejected(static fn() => Passkeys::authenticate(TEST_RP, 'bad'));
            ensureRejected(static fn() => Passkeys::register(TEST_RP, 'Demo', TEST_NONCE, '!!', 'a', 'b'));
            yield from expectNativeError(static fn() => Native::request('stripe', 'present', ['publishableKey' => 'bad']),
                'invalid payment');
            yield from expectNativeError(static fn() => Native::request('social_auth', 'apple',
                ['nonce' => TEST_NONCE, 'extra' => 'unexpected']), 'invalid authorization');
            break;
        case 'report': yield from reportProbe($mode); break;
        case 'key': yield from keyProbe($mode); break;
        case 'google':
        case 'apple':
        case 'stripe': yield from loginProbe($op, $mode); break;
        default: throw new LogicException('Unknown test operation');
    }
    return "$name verified";
}

if ($scenario = getenv('SURFACE_OPERATION_PROBE')) {
    probePanel('Private services', [$scenario], providers(...), 320);
} else {
    App::run(new Text('help', 'Run the local fixture to exercise providers.'));
}

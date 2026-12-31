<?php

declare(strict_types=1);

use Surface\CrashReporting\CrashReporting as Reports;
use Surface\Firebase\Firebase;
use Surface\Native;
use Surface\NativePluginException;

require getenv('SURFACE_AUTOLOAD');
require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/operations.php';

function cloud(string $action): Generator
{
    $dsn = 'https://public@127.0.0.1:18731/10';
    $capture = static fn() => Reports::capture(new RuntimeException('DO NOT INCLUDE THIS MESSAGE'));
    $check = static fn($op, $args = []) => Native::request('test_cloud', $op, $args);
    switch ($action) {
        case 'Defaults':
            verifyResult((yield $check('defaults')) === true, 'Unexpected auto-init');
            yield from expectNativeError($capture, 'reporting_unavailable');
            verifyResult((yield $check('ignored')) === true && (yield Firebase::nextEvent()) === null, 'Opt-in');
            break;
        case 'Report':
            verifyResult((yield Reports::enable($dsn)) === true && (yield Reports::enable($dsn)) === true, 'Enable');
            verifyResult((yield $check('observe')) === true, 'Missing observer');
            yield from expectNativeError(static fn() => Reports::enable($dsn . '1'), 'reporting_unavailable');
            $id = yield $capture();
            verifyResult(is_string($id) && preg_match('/^[0-9a-f]{32}$/D', $id) && $id !== str_repeat('0', 32),
                'Missing event ID');
            verifyResult((yield $check('observed', ['id' => $id])) === true, 'Event not redacted');
            verifyResult((yield Reports::disable()) === true && (yield Reports::disable()) === true, 'Disable');
            yield from expectNativeError($capture, 'reporting_unavailable');
            break;
        case 'Invalid':
            foreach (['http://public@example.invalid/2', 'https://abc@site.invalid:65536/1', 'https://a@bad..host/1'] as $url) {
                try {
                    Reports::enable($url);
                    throw new LogicException('Invalid DSN accepted');
                } catch (InvalidArgumentException) {
                }
                yield from expectNativeError(static fn() => Native::request('crash_reporting', 'enable', ['dsn' => $url]),
                    'reporting_unavailable');
            }
            yield from expectNativeError(static fn() => Native::request('firebase', 'unknown'), 'unknown_operation');
            break;
        case 'Deny':
        case 'Allow':
        case 'Granted':
            verifyResult((yield Firebase::requestPermission()) === ($action !== 'Deny'), 'OS permission result');
            break;
        case 'Queue':
            verifyResult((yield Firebase::nextEvent()) === null && (yield $check('queue')) === true, 'Queue');
            break;
        case 'Receive':
            $event = yield Firebase::nextEvent();
            verifyResult($event['type'] === 'message' && $event['sentAt'] === 1700000000000
                && $event['data'] === ['example' => 'Fixture Ω'] && $event['id'] === 'test-notification', 'Message');
            verifyResult((yield Firebase::nextEvent()) === null, 'Replayed event');
            verifyResult((yield $check('queue')) === true, 'Second message');
            break;
        case 'Delete':
            try {
                $ok = yield Firebase::unregister();
                verifyResult($ok === true, 'Deletion result');
                $outcome = 'verified';
            } catch (NativePluginException $e) {
                verifyResult(in_array($e->reason, ['unregistration_failed', 'firebase_unavailable', 'unregistration_timeout'], true),
                    'Unexpected deletion failure');
                $outcome = $e->reason;
            }
            verifyResult((yield $check('ignored')) === true && (yield Firebase::nextEvent()) === null, 'Pending logout event');
            verifyResult((yield $check('defaults')) === true, 'Auto-init remained enabled');
            return "$action $outcome";
        case 'Register':
            try {
                yield Firebase::register();
                throw new LogicException('Token from synthetic offline config');
            } catch (NativePluginException $e) {
                verifyResult(in_array($e->reason, ['registration_failed', 'firebase_unavailable', 'registration_timeout'], true),
                    'Unexpected registration failure');
                verifyResult((yield $check('defaults')) === true, 'Auto-init after failure');
                return "$action $e->reason";
            }
        default: throw new LogicException('Unexpected operation');
    }
    return "$action verified";
}

probePanel('Cloud', ['Defaults', 'Invalid', 'Report', 'Deny', 'Allow', 'Granted', 'Queue', 'Receive',
    'Delete', 'Register'], cloud(...));

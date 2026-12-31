<?php

declare(strict_types=1);

use Surface\CrashReporting\CrashReporting;
use Surface\DeepLinks\DeepLinks;
use Surface\Firebase\Firebase;
use Surface\Geofencing\Geofencing;
use Surface\LiveActivities\LiveActivities;
use Surface\MediaPipeline\MediaPipeline;
use Surface\MediaPlayer\MediaPlayer;
use Surface\Native;
use Surface\OfflineSync\OfflineSync;
use Surface\Screenshots\Screenshots;
use Surface\ShareTarget\ShareTarget;
use Surface\SQLite\SQLite;
use Surface\Storage;
use Surface\Widgets\Widgets;

require getenv('SURFACE_AUTOLOAD');
require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/operations.php';

function previewChecks(string $action): Generator
{
    $name = 'PreviewFixture';
    $item = ['language' => 'Українська Ω', 'items' => [1, true, null]];
    $row = ['id' => 'one', 'value' => $item];
    switch ($action) {
        case 'Store':
            verifyResult((yield SQLite::page($name)) === [], 'Dirty test environment');
            verifyResult((yield SQLite::batch($name, ['one' => $item])) === 1, 'Insert');
            verifyResult((yield SQLite::get($name, 'one')) == $row, 'Record');
            $queue = new OfflineSync(new Storage('dev.surfacephp.previewfixture'), 'desktop');
            $queue->put('one', $item);
            verifyResult($queue->pending() === 1, 'Missing worker queue');
            break;
        case 'Load':
            $queue = new OfflineSync(new Storage('dev.surfacephp.previewfixture'), 'desktop');
            verifyResult($queue->get('one') === $item && $queue->pending() === 1, 'Worker storage');
            verifyResult((yield SQLite::page($name)) == [$row], 'Page after reload');
            $ack = static fn($cursor, $mutations) => [
                'ack' => array_column($mutations, 'id'), 'cursor' => '1', 'changes' => [],
            ];
            verifyResult($queue->sync($ack) === 1 && $queue->pending() === 0, 'Worker acknowledgement');
            verifyResult((yield SQLite::batch($name, ['one' => null])) === 1, 'Delete');
            verifyResult((yield SQLite::get($name, 'one')) === null, 'Read after delete');
            break;
        case 'Incoming':
            verifyResult((yield DeepLinks::next()) === null, 'Unexpected link');
            verifyResult((yield ShareTarget::peek()) === null, 'Unexpected share');
            verifyResult((yield Geofencing::drain()) === [], 'Unexpected region');
            yield from expectNativeError(static fn() => Geofencing::add('fixture', 52.52, 13.405, 150),
                'background_location_required');
            yield from expectNativeError(static fn() => Native::request('document_scanner', 'scan',
                ['pages' => 7, 'ocr' => false]), 'invalid_scan');
            break;
        case 'Privacy':
            verifyResult((yield Firebase::requestPermission()) === true, 'Notification permission');
            verifyResult((yield Firebase::nextEvent()) === null, 'Unexpected cloud message');
            verifyResult((yield CrashReporting::disable()) === true, 'Disable reporting');
            yield from expectNativeError(static fn() => CrashReporting::capture(new RuntimeException('Ignored')),
                'reporting_unavailable');
            break;
        case 'Panels':
            verifyResult((yield Widgets::update('Preview fixture', 'Demo')) === 0, 'Widget count');
            $id = yield LiveActivities::start('Preview fixture', 0.25);
            verifyResult(is_string($id) && preg_match('/^[0-9a-f-]{36}$/D', $id), 'Activity ID');
            verifyResult((yield LiveActivities::update($id, 'Preview updated', 0.75)) === $id, 'Update');
            verifyResult((yield LiveActivities::end($id)) === $id, 'End');
            yield from expectNativeError(static fn() => LiveActivities::update($id, 'Expired', 1), 'invalid_activity');
            break;
        case 'Media':
            verifyResult((yield MediaPlayer::status()) === null, 'Unexpected playback');
            $png = yield Screenshots::capture();
            verifyResult(is_string($png) && str_ends_with($png, '.png'), 'Screenshot');
            $jpeg = (array) (yield MediaPipeline::photo($png, 240));
            verifyResult($jpeg['mime'] === 'image/jpeg' && $jpeg['bytes'] > 100 && $jpeg['path'] !== $png, 'JPEG');
            break;
        case 'Reject':
        case 'Retry':
            foreach ([
                ['in_app_purchases', 'product', ['id' => true, 'type' => 'subs'], 'invalid_product'],
                ['passkeys', 'authenticate', ['challenge' => ''], 'invalid_request'],
                ['social_auth', 'google', ['clientId' => ''], 'invalid_request'],
                ['stripe', 'present', ['publishableKey' => 'invalid'], 'requires a test publishable key'],
                ['stripe', 'present', ['publishableKey' => 'pk_test_fixture'], 'invalid_request'],
                ['sqlite', 'unknown', [], 'does not support sqlite.unknown'],
                ['sqlite', 'poll', ['request' => 'missing'], 'does not support sqlite.poll'],
            ] as [$plugin, $operation, $payload, $reason]) {
                yield from expectNativeError(static fn() => Native::request($plugin, $operation, $payload), $reason);
            }
            verifyResult((yield SQLite::page($name)) === [], 'Retry after rejection');
            break;
        default:
            throw new LogicException('Unexpected action');
    }
    return "$action verified";
}

probePanel('Preview checks', ['Store', 'Load', 'Incoming', 'Privacy', 'Panels', 'Media', 'Reject', 'Retry'], previewChecks(...));

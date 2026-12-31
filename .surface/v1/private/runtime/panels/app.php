<?php

declare(strict_types=1);

use Surface\LiveActivities\LiveActivities as Live;
use Surface\Native;
use Surface\Storage;
use Surface\Widgets\Widgets;

require getenv('SURFACE_AUTOLOAD');
require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/operations.php';

function panelAction(string $action): Generator
{
    $store = new Storage('dev.surfacephp.panels');
    $getId = static fn() => $store->read('active.txt');
    switch ($action) {
        case 'Invalid':
            foreach ([
                static fn() => Live::start(' '),
                static fn() => Live::start(str_repeat('x', 161)),
                static fn() => Live::start('Invalid', -0.1),
                static fn() => Live::update('abc', 'Invalid', 1.1),
                static fn() => Live::update('abc', 'Invalid', NAN),
                static fn() => Live::end('../absent'),
                static fn() => Widgets::update(' ', 'ignored'),
                static fn() => Widgets::update(str_repeat('a', 121), ''),
                static fn() => Widgets::update('ok', str_repeat('x', 1025)),
            ] as $bad) {
                try {
                    $bad();
                    throw new LogicException('Accepted invalid input');
                } catch (InvalidArgumentException) {
                }
            }
            yield from expectNativeError(static fn() => Live::update('not_a_uuid', 'Bad activity', 1), 'invalid_activity');
            yield from expectNativeError(static fn() => Native::request('widgets', 'update',
                ['title' => '', 'body' => 'invalid']));
            break;
        case 'Disabled':
            yield from expectNativeError(static fn() => Live::start('Disabled', 0.25), 'notifications_disabled');
            break;
        case 'Start':
            $id = yield Live::start('Surface parcel', 0.25);
            verifyResult(is_string($id) && preg_match('/\A[0-9a-f-]{36}\z/', $id)
                && (!$store->exists('active.txt') || $getId() !== $id), 'Wrong or reused ID');
            $store->write('active.txt', $id);
            break;
        case 'Update':
            verifyResult((yield Live::update($getId(), 'Surface transit', 0.75)) === $getId(), 'Wrong update ID');
            break;
        case 'End':
            verifyResult((yield Live::end($getId())) === $getId(), 'End failed');
            verifyResult((yield Live::end($getId())) === $getId(), 'Repeated end failed');
            break;
        case 'Expired':
            yield from expectNativeError(static fn() => Live::update($getId(), 'Lost parcel', 1), 'invalid_activity');
            break;
        case 'Initial':
            verifyResult((yield Widgets::update('Surface Tile', 'Two tasks')) === 0, 'Unexpected widget');
            break;
        case 'Pin':
            verifyResult((yield Widgets::pin()) === true, 'Pin request unavailable');
            break;
        case 'Change':
            verifyResult((yield Widgets::update('Surface Tile', 'One task')) === 1, 'Missing widget');
            break;
        case 'Clear':
            verifyResult((yield Widgets::update('Completed', '')) === 1, 'Widget lost');
            break;
        default:
            throw new LogicException('Unknown panel operation');
    }
    return "$action verified";
}

probePanel('Panels', ['Invalid', 'Disabled', 'Start', 'Update', 'End', 'Expired', 'Initial', 'Pin', 'Change', 'Clear'],
    panelAction(...));

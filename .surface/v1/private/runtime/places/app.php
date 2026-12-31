<?php

declare(strict_types=1);

use Surface\DocumentScanner\DocumentScanner;
use Surface\Geofencing\Geofencing;
use Surface\Native;
use Surface\NativePluginException;

require getenv('SURFACE_AUTOLOAD');
require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/operations.php';

function places(string $action): Generator
{
    $add = static fn() => Geofencing::add('sample', 52.52, 13.405, 150);
    switch ($action) {
        case 'Invalid':
            foreach ([
                static fn() => DocumentScanner::scan(0), static fn() => DocumentScanner::scan(6),
                static fn() => Geofencing::remove(''),
                static fn() => Geofencing::remove(str_repeat('A', 65)),
                static fn() => Geofencing::add('sample', NAN, 0),
                static fn() => Geofencing::add('sample', 0, INF),
                static fn() => Geofencing::add('sample', -90.01, 0),
                static fn() => Geofencing::add('sample', 0, 180.1),
                static fn() => Geofencing::add('sample', 0, 0, 99),
                static fn() => Geofencing::add('sample', 0, 0, 100001),
            ] as $bad) {
                try {
                    $bad();
                    throw new LogicException('Accepted invalid input');
                } catch (InvalidArgumentException) {
                }
            }
            yield from expectNativeError(static fn() => Native::request('geofencing', 'remove', ['id' => '../invalid']),
                'invalid_fence');
            yield from expectNativeError(static fn() => Native::request('document_scanner', 'scan',
                ['pages' => 7, 'ocr' => false]), 'invalid_scan');
            break;
        case 'Denied':
            yield from expectNativeError($add, 'background_location_required');
            break;
        case 'Begin':
        case 'Route':
        case 'End':
        case 'Recognize':
            $ok = yield Native::request('test_places', strtolower($action));
            verifyResult($ok === true, "Test input failed: $action");
            break;
        case 'Empty':
            verifyResult((yield Geofencing::drain()) === [] && (yield Geofencing::drain()) === [], 'Spurious event');
            break;
        case 'Add':
        case 'Remove':
            try {
                $result = yield $action === 'Add' ? $add() : Geofencing::remove('sample');
                verifyResult($result === true, 'Unexpected registration status');
            } catch (NativePluginException $error) {
                verifyResult(in_array($error->reason, ['fence_failed', 'monitoring_unavailable', 'monitoring_timeout'], true),
                    'Unexpected fence error');
                return "$action $error->reason";
            }
            break;
        case 'Events':
            $events = yield Geofencing::drain();
            verifyResult(is_array($events) && count($events) >= 1 && count($events) <= 100, 'No events');
            foreach ($events as $event) {
                verifyResult($event['id'] === 'sample' && in_array($event['event'], ['enter', 'exit'], true)
                    && is_int($event['time']) && abs((int)(microtime(true) * 1000) - $event['time']) < 600000
                    && count($event) === 3, 'Invalid event');
            }
            verifyResult((yield Geofencing::drain()) === [], 'Duplicate event');
            return 'Events ' . implode(' ', array_column($events, 'event'));
        case 'Pages':
        case 'Letters':
            $ocr = $action === 'Letters';
            $pages = yield Native::request('test_places', 'fixture', ['pages' => 2, 'ocr' => $ocr]);
            verifyResult(is_array($pages) && count($pages) === 2 && $pages[0]['uri'] !== $pages[1]['uri'], 'Pages');
            foreach ($pages as $i => $page) {
                $info = getimagesize($page['uri']);
                verifyResult($info && [$info[0], $info[1], $info[2]] === [1000, 360, IMAGETYPE_JPEG], 'Unreadable page');
                verifyResult(trim($page['text']) === ($ocr ? ['SURFACE', 'SECOND'][$i] : ''), 'OCR page order');
            }
            verifyResult((yield Native::request('test_places', 'clear')) === true, 'Fixture cleanup');
            clearstatcache();
            foreach ($pages as $page) verifyResult(!file_exists($page['uri']), 'Stale page');
            break;
        case 'Scan':
        case 'OCR':
            $scan = DocumentScanner::scan(2, $action === 'OCR');
            try {
                $result = yield $scan;
            } catch (NativePluginException $error) {
                verifyResult(in_array($error->reason, ['scanner_unavailable', 'scanner_timeout'], true),
                    'Unexpected scanner failure');
                return "$action $error->reason";
            }
            if ($result === null) return "$action cancelled";
            verifyResult(count($result) > 0 && count($result) <= 2, 'Wrong page count');
            foreach ($result as $page) {
                verifyResult(in_array(parse_url($page['uri'], PHP_URL_SCHEME), ['content', 'file'], true) && is_string($page['text'])
                    && ($action === 'OCR' ? str_contains($page['text'], 'SURFACE') : $page['text'] === ''),
                    'Wrong page');
            }
            break;
        default:
            throw new LogicException('Unknown places operation');
    }
    return "$action verified";
}

probePanel('Places', ['Invalid', 'Denied', 'Empty', 'Add', 'Remove', 'Events', 'Scan', 'OCR',
    'Begin', 'Route', 'End', 'Recognize', 'Pages', 'Letters'], places(...));

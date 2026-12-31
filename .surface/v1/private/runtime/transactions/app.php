<?php

declare(strict_types=1);

use Surface\Native;
use Surface\OfflineSync\OfflineSync;
use Surface\SQLite\SQLite;
use Surface\Storage;

require getenv('SURFACE_AUTOLOAD');
require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/operations.php';

function transactions(string $action): Generator
{
    $store = new Storage('dev.surfacephp.testexample');
    $sync = new OfflineSync($store, 'example:account');
    $item = ['title' => 'Пример Ω', 'index' => 10];
    $row = ['id' => 'a', 'value' => $item];
    // Persist the server ledger separately so that the first reply can be lost.
    $exchange = static function (?string $cursor, array $changes) use ($store): array {
        $commits = $store->exists('ledger.json')
            ? json_decode($store->read('ledger.json'), true, flags: JSON_THROW_ON_ERROR) : [];
        $old = count($commits);
        foreach ($changes as $entry) {
            $id = $entry['id'];
            verifyResult(!isset($commits[$id]) || $commits[$id] === $entry, 'Changed retry');
            $commits[$id] = $entry;
        }
        $store->write('ledger.json', json_encode($commits, JSON_THROW_ON_ERROR));
        if ($old === 0) throw new RuntimeException('Lost reply');
        return ['ack' => array_column($changes, 'id'), 'changes' => [], 'cursor' => (string) count($commits)];
    };
    switch ($action) {
        case 'Write':
            verifyResult((yield SQLite::page('demo')) === [], 'Unexpected initial data');
            verifyResult((yield SQLite::batch('demo', ['a' => $item, 'b' => ['n' => 2]])) === 2, 'Write count');
            $sync->put('a', $item);
            try {
                $sync->sync($exchange);
                throw new LogicException('Expected a lost reply');
            } catch (RuntimeException $e) {
                verifyResult($e->getMessage() === 'Lost reply', 'Unexpected queue error');
            }
            verifyResult($sync->pending() === 1, 'Lost pending edit');
            break;
        case 'Retry':
            verifyResult((yield SQLite::get('demo', 'a')) == $row && $sync->get('a') === $item, 'Reload');
            verifyResult((yield SQLite::page('demo', 'a', 1)) == [['id' => 'b', 'value' => ['n' => 2]]], 'Cursor');
            yield from expectNativeError(static fn() => Native::request('sqlite', 'batch', [
                'collection' => 'demo', 'rows' => [['id' => 'a', 'value' => null], ['id' => 'invalid']],
            ]), 'database_error');
            verifyResult((yield SQLite::get('demo', 'a')) == $row, 'Partial commit');
            $batch = $sync->batch();
            $reply = $exchange($batch['cursor'], $batch['mutations']);
            verifyResult($reply['cursor'] === '1' && count($batch['mutations']) === 1, 'Duplicate commit');
            $sync->apply($batch, $reply);
            verifyResult($sync->pending() === 0, 'Lost acknowledgement');
            break;
        case 'Read':
            verifyResult($sync->pending() === 0 && $sync->get('a') === $item, 'Queue after restart');
            verifyResult((yield SQLite::get('demo', 'a')) == $row, 'Rollback after restart');
            verifyResult((yield SQLite::batch('demo', ['a' => null, 'b' => null])) === 2, 'Delete count');
            $sync->delete('a');
            verifyResult($sync->sync($exchange) === 1 && $sync->batch()['cursor'] === '2', 'Delete sync');
            break;
        case 'Cleanup':
            verifyResult((yield SQLite::page('demo')) === [] && $sync->get('a') === null && $sync->pending() === 0,
                'Deleted state after restart');
            break;
        default:
            throw new LogicException('Unknown step');
    }
    return "$action verified";
}

probePanel('Local data', ['Write', 'Retry', 'Read', 'Cleanup'], transactions(...));

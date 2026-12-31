<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\StreamHandler;
use Surface\App;
use Surface\Button;
use Surface\Column;
use Surface\Native;
use Surface\NativePluginException;
use Surface\OfflineSync\OfflineSync;
use Surface\Signal;
use Surface\SQLite\SQLite;
use Surface\Storage;
use Surface\Text;

require getenv('SURFACE_AUTOLOAD');
require __DIR__ . '/vendor/autoload.php';

function verify(bool $condition, string $why): void
{
    if (!$condition) {
        throw new RuntimeException($why);
    }
}

/** The controlled test service drops the first reply after committing it. */
function transport(): Closure
{
    $port = getenv('SURFACE_SYNC_TEST_PORT') ?: '18719';
    verify(ctype_digit($port) && (int) $port <= 65535, 'Invalid test port');
    $client = new Client([
        'handler' => new StreamHandler(), 'stream' => true, 'timeout' => 3, 'proxy' => '',
        'allow_redirects' => false, 'http_errors' => false,
    ]);
    return OfflineSync::http($client, "http://127.0.0.1:$port/sync", fn() => 'synthetic');
}

function checkPersistence(Storage $store, int $step): Generator
{
    $notes = new OfflineSync($store, 'demo:1/notes');
    $exchange = transport();
    $demo = ['n' => 7, 'request' => 'Привет', 'values' => [true, null, 'Ω']];
    $row = ['id' => 'a', 'value' => $demo];
    $items = ['b' => ['title' => 'second'], 'a' => $demo];
    if ($step === 1) {
        verify((yield SQLite::get('notes', 'a')) === null && $notes->pending() === 0, 'Expected a new store');
        foreach ([
            static fn() => SQLite::batch('notes', []),
            static fn() => SQLite::batch('notes', ['bad' => [str_repeat('x', 32768)]]),
            static fn() => SQLite::page('notes', '', 51),
            static fn() => SQLite::get('notes', 'bad/id'),
            static fn() => $notes->batch(0),
            static fn() => $notes->put('', []),
        ] as $invalid) {
            try {
                $invalid();
                throw new LogicException('Invalid input accepted');
            } catch (InvalidArgumentException) {
            }
        }
        verify((yield SQLite::batch('notes', $items)) === 2, 'Wrong insert count');
        verify((yield SQLite::get('other', 'a')) === null, 'Leaked collection');
        $page = yield SQLite::page('notes', '', 1);
        verify(count($page) === 1 && $page[0] == $row, 'Invalid first page');
        $next = yield SQLite::page('notes', $page[0]['id'], 1);
        verify($next === [['id' => 'b', 'value' => $items['b']]], 'Invalid cursor');
        $mutation = $notes->put('a', $demo);
        $store->write('mutation.txt', $mutation);
        $connect = $notes->onConnectivity($exchange);
        verify($connect(false) === 0 && $notes->pending() === 1, 'Sent while offline');
        try {
            $connect(true);
            throw new LogicException('Expected a missing reply');
        } catch (RuntimeException $error) {
            verify($error->getMessage() === 'Sync failed: HTTP 204', 'Unexpected transport error');
        }
        verify($connect(true) === 0, 'Repeated same-state event retried the request');
        verify($notes->pending() === 1 && $notes->get('a') === $demo, 'Lost pending changes');
        return 'Committed and queued';
    }
    verify((yield SQLite::get('notes', 'a')) == $row, 'Missing committed data');
    if ($step === 2) {
        // The public wrapper refuses malformed rows. Inject one through the
        // bridge to force a failure *after* the backend deletes the first row.
        try {
            yield Native::request('sqlite', 'batch', [
                'collection' => 'notes',
                'rows' => [['id' => 'a', 'value' => null], ['id' => 'bad']],
            ]);
            throw new LogicException('Malformed batch accepted');
        } catch (NativePluginException $error) {
            verify($error->reason === 'database_error', 'Wrong native error');
        }
        if (getenv('SURFACE_SYNC_TEST_TRIGGER') === '1') {
            try {
                yield SQLite::batch('notes', ['a' => null, 'reject' => ['ok' => false]]);
                throw new LogicException('Test constraint ignored');
            } catch (NativePluginException $error) {
                verify($error->reason === 'database_error', 'Wrong rollback error');
            }
        }
        verify((yield SQLite::get('notes', 'a')) == $row, 'Partial commit');
        $batch = $notes->batch();
        $id = $store->read('mutation.txt');
        verify($notes->pending() === 1 && $batch['mutations'][0]['id'] === $id, 'Changed retry ID');
        verify((new OfflineSync($store, 'demo:2/notes'))->get('a') === null, 'Leaked account');
        $connect = $notes->onConnectivity(function ($cursor, $edits) use ($notes, $batch, $exchange, &$reply): array {
            $reply = $exchange($cursor, $edits);
            verify($reply['committed'] === 1 && $reply['attempts'] === 2, 'Duplicate commit');
            try {
                $notes->apply($batch, ['ack' => []] + $reply);
                throw new LogicException('Missing acknowledgement accepted');
            } catch (UnexpectedValueException) {
                verify($notes->batch() === $batch, 'Queue changed on reject');
            }
            $notes->put('a', ['n' => 8]);
            return $reply;
        });
        verify($connect(false) === 0 && $connect(true) === 1 && $connect(true) === 0, 'Bad reconnect');
        verify($notes->pending() === 1 && $notes->get('a') === ['n' => 8], 'Concurrent edit lost');
        try {
            $notes->apply($batch, $reply);
            throw new LogicException('Duplicate response accepted');
        } catch (RuntimeException $error) {
            verify(str_contains($error->getMessage(), 'Stale'), 'Wrong conflict error');
        }
        verify($notes->sync($exchange) === 1 && $notes->pending() === 0, 'Resync failed');
        verify((yield SQLite::batch('notes', ['b' => null])) === 1, 'Delete failed');
        return 'Rollback and retry verified';
    }
    verify((yield SQLite::get('notes', 'b')) === null && count(yield SQLite::page('notes')) === 1, 'Delete not durable');
    verify($notes->pending() === 0 && $notes->get('a') === ['n' => 8], 'Lost acknowledgement');
    $notes->delete('a');
    verify($notes->get('a') === null && $notes->sync($exchange) === 1, 'Tombstone failed');
    verify($notes->sync($exchange) === 0 && $notes->get('a') === null, 'Empty pull failed');
    verify((yield SQLite::batch('notes', ['a' => null])) === 1, 'Final delete failed');
    verify((yield SQLite::page('notes')) === [], 'Database not empty');
    return 'Restart and cleanup verified';
}

function advance(Generator $steps, Closure $done, mixed $value = null, ?Throwable $error = null): void
{
    try {
        $next = $error ? $steps->throw($error) : (func_num_args() === 2 ? $steps->current() : $steps->send($value));
        if (!$steps->valid()) {
            $done($steps->getReturn(), true);
            return;
        }
        $next->then(
            static fn($result) => advance($steps, $done, $result),
            static fn(Throwable $e) => advance($steps, $done, null, $e),
        );
    } catch (Throwable $failure) {
        $done($failure->getMessage(), false);
    }
}

$storage = new Storage('dev.surfacephp.persistence');
$step = $storage->exists('step.txt') ? (int) $storage->read('step.txt') : 1;
$status = new Signal('Ready', key: false);
$run = static function () use ($status, $step, $storage): void {
    if ($status->value !== 'Ready') {
        return;
    }
    $status->value = 'Pending';
    advance(checkPersistence($storage, $step), static function (string $message, bool $ok) use ($status, $step, $storage): void {
        if ($ok) {
            $storage->write('step.txt', (string) ($step % 3 + 1));
        }
        $status->value = $message;
    });
};
App::run(static fn() => new Column('root', [
    new Text('title', "Persistence test $step", fontSize: 20),
    new Button('step', 'Continue', $run),
    new Text('status', $status->value, fontSize: 18),
], spacing: 12, padding: 24), 'Persistence', 430, 220);

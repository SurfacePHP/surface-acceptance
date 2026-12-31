<?php

declare(strict_types=1);

// Loopback fixture, one disposable scope. Persist each batch before replying.
if (PHP_SAPI !== 'cli-server' || $_SERVER['REMOTE_ADDR'] !== '127.0.0.1' || $_SERVER['REQUEST_METHOD'] !== 'POST'
    || $_SERVER['REQUEST_URI'] !== '/sync' || ($_SERVER['CONTENT_LENGTH'] ?? 0) > 8192
    || ($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer synthetic'
    || ($_SERVER['CONTENT_TYPE'] ?? '') !== 'application/json') {
    http_response_code(400);
    exit;
}
$file = getenv('SURFACE_FIXTURE_STATE');
$data = is_file($file) ? json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR) : [
    'attempts' => 0, 'committed' => [], 'requests' => [], 'values' => [],
];
$input = json_decode(file_get_contents('php://input'), true, flags: JSON_THROW_ON_ERROR);
$batch = $input['mutations'];
if (!is_array($batch) || count($batch) > 1 || array_keys($input) !== ['cursor', 'mutations']) {
    http_response_code(422);
    exit;
}
$ids = [];
foreach ($batch as $edit) {
    $id = $edit['id'];
    if (!preg_match('/^[a-f0-9]{32}$/D', $id) || $edit['key'] !== 'a') {
        http_response_code(400);
        exit;
    }
    $ids[] = $id;
    if (isset($data['committed'][$id])) {
        if ($data['committed'][$id] !== $edit) {
            http_response_code(409);
            exit;
        }
        continue;
    }
    $data['committed'][$id] = $edit;
    if ($edit['value'] === null) {
        unset($data['values'][$edit['key']]);
    } else {
        $data['values'][$edit['key']] = $edit['value'];
    }
}
$data['attempts']++;
$data['requests'][] = ['cursor' => $input['cursor'], 'ids' => $ids];
file_put_contents($file, json_encode($data, JSON_THROW_ON_ERROR), LOCK_EX);
if ($data['attempts'] === 1) {
    http_response_code(204);
    exit;
}
header('Content-Type: application/json');
$body = json_encode([
    'cursor' => 'c' . count($data['committed']), 'ack' => $ids, 'changes' => $batch,
    'attempts' => $data['attempts'], 'committed' => count($data['committed']),
], JSON_THROW_ON_ERROR);
header('Content-Length: ' . strlen($body));
echo $body;

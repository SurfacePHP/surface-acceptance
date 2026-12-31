<?php

declare(strict_types=1);

// Do not print the bearer token, the QR payload or the preview server's output.
umask(0077);
chdir(__DIR__);
$mode = $argv[1] ?? 'android';
$host = $argv[2] ?? '127.0.0.1';
$port = match ($mode) {
    'android' => 8765,
    'ios' => 8766,
    'usb' => 8767,
    default => throw new InvalidArgumentException('Use android, ios or usb'),
};
if ($argc > 3 || !filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
    || ($mode === 'usb' && $host !== '127.0.0.1')) {
    throw new InvalidArgumentException('Use an IPv4 address. USB requires localhost.');
}
$store = __DIR__ . '/.surface/lab';
if (!is_file('vendor/autoload.php') || realpath($store) !== $store
    || ($mode === 'usb' && !is_file("$store/webauthn/vendor/autoload.php"))) {
    throw new RuntimeException('Run prepare-lab.php first');
}
function labTool(string $name): ?string
{
    foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
        if (str_starts_with($dir, '/') && is_file("$dir/$name") && is_executable("$dir/$name")) {
            return "$dir/$name";
        }
    }
    return null;
}
$sdk = getenv('SURFACE_SDK') ?: labTool('surface');
if (!$sdk || !is_file($sdk) || !is_executable($sdk)) {
    throw new RuntimeException('Set SURFACE_SDK to the installed CLI');
}
$pair = "$store/$mode-pair.txt";
$qr = "$store/$mode-qr.png";
foreach ([$pair, $qr] as $file) {
    if (file_exists($file) || is_link($file)) {
        throw new RuntimeException('Pairing files already exist. Check for another running session.');
    }
}
$child = proc_open([$sdk, 'go', '.', '--host', $host, '--port', (string) $port],
    [STDIN, ['pipe', 'w'], STDERR], $pipes, __DIR__, ['LAB_OS' => $mode] + getenv());
$written = [];
try {
    if (function_exists('pcntl_async_signals')) {
        pcntl_async_signals(true);
        foreach ([SIGTERM, SIGINT, SIGHUP] as $signal) {
            pcntl_signal($signal, static fn() => proc_terminate($child));
        }
    }
    stream_set_timeout($pipes[1], 12);
    $url = "http://$host:$port";
    if (trim((string) fgets($pipes[1], 256)) !== "Surface Go: $url"
        || !preg_match('/^Pairing token: ([A-Za-z0-9_-]{43})$/D', trim((string) fgets($pipes[1], 256)), $match)) {
        throw new RuntimeException('Surface Go did not start');
    }
    $token = $match[1];
    $ctx = stream_context_create(['http' => [
        'method' => 'POST', 'timeout' => 8, 'follow_location' => 0,
        'header' => ["Authorization: Bearer $token", 'Content-Type: application/json', 'Connection: close'],
        'content' => '{"action":"snapshot"}',
    ]]);
    $reply = json_decode(file_get_contents("$url/preview", false, $ctx), flags: JSON_THROW_ON_ERROR);
    if (($reply->ok ?? false) !== true || ($reply->snapshot->root->id ?? null) !== 'lab') {
        throw new RuntimeException('Preview snapshot failed');
    }
    if ($encoder = labTool('qrencode')) {
        $image = fopen($qr, 'xb');
        if (!$image) {
            throw new RuntimeException('Cannot store QR');
        }
        $written[] = $qr;
        $proc = proc_open([$encoder, '-s', '10', '-o', '-'], [['pipe', 'r'], $image, STDERR], $streams);
        fwrite($streams[0], 'surfacego://connect?' . http_build_query(['server' => $url, 'token' => $token]));
        fclose($streams[0]);
        fclose($image);
        if (proc_close($proc) !== 0) {
            throw new RuntimeException('QR generation failed');
        }
    }
    $out = fopen($pair, 'xb');
    if (!$out) {
        throw new RuntimeException('Cannot store credentials');
    }
    $written[] = $pair;
    $text = "$url\n$token\n";
    if (fwrite($out, $text) !== strlen($text) || !fclose($out)) {
        throw new RuntimeException('Short pairing file');
    }
    echo "$mode: $url • Surface Lab ready • $pair\n";
    while (!feof($pipes[1])) {
        $read = [$pipes[1]];
        $write = $except = null;
        if (@stream_select($read, $write, $except, 1) === 1) {
            fread($pipes[1], 8192);
        }
    }
} finally {
    fclose($pipes[1]);
    proc_terminate($child);
    $exit = proc_close($child);
    foreach ($written as $file) {
        unlink($file);
    }
}
exit($exit === 0 ? 0 : 1);

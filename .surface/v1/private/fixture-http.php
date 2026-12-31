<?php

declare(strict_types=1);

require_once __DIR__ . '/probe.php';
require_once ROOT . '/tests/process.php';
require_once ROOT . '/tests/support.php';

// Disposable certificate and local listener. No trust-store changes.
function fixtureServer(string $home)
{
    isolatedProbe();
    ensure(realpath($home) === $home && !(new FilesystemIterator($home))->valid(), 'Use an empty fixture home');
    $openssl = static fn(...$args) => testProcess(['openssl', ...$args], 25, $home);
    $openssl('req', '-x509', '-newkey', 'rsa:2048', '-noenc', '-sha256', '-days', '1', '-subj',
        '/CN=Private test authority', '-keyout', 'ca.key', '-out', 'ca.pem',
        '-addext', 'basicConstraints=critical,CA:TRUE', '-addext', 'keyUsage=critical,keyCertSign,cRLSign',
        '-addext', 'subjectKeyIdentifier=hash');
    $openssl('req', '-newkey', 'rsa:2048', '-noenc', '-sha256', '-subj', '/CN=127.0.0.1',
        '-keyout', 'host.key', '-out', 'host.csr');
    file_put_contents("$home/ext", "subjectAltName=IP:127.0.0.1\nbasicConstraints=critical,CA:FALSE\n"
        . "keyUsage=critical,digitalSignature,keyEncipherment\nextendedKeyUsage=serverAuth\n"
        . "subjectKeyIdentifier=hash\nauthorityKeyIdentifier=keyid:always\n");
    $openssl('x509', '-req', '-in', 'host.csr', '-CA', 'ca.pem', '-CAkey', 'ca.key', '-CAcreateserial',
        '-out', 'host.pem', '-extfile', 'ext', '-sha256', '-days', '1');
    unlink("$home/ca.key");
    $context = stream_context_create(['ssl' => ['local_cert' => "$home/host.pem", 'local_pk' => "$home/host.key"]]);
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $reason,
        STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
    ensure(is_resource($server), 'Failed to start fixture server');
    return $server;
}

function fixturePort($server): string
{
    return explode(':', stream_socket_get_name($server, false))[1];
}

function fixtureRequest($client): array
{
    stream_set_timeout($client, 8);
    ensure(preg_match('~^(GET|POST) (/[^\s]+) HTTP/1\.[01]\r\n$~D', (string) fgets($client, 4096), $line) === 1,
        'Malformed HTTP request');
    $headers = [];
    while (($header = fgets($client, 8192)) !== "\r\n") {
        ensure(count($headers) < 80 && preg_match('/^([a-z0-9-]+):[ \t]*(.*)\r\n$/iD', (string) $header, $match) === 1,
            'Malformed HTTP header');
        $key = strtolower($match[1]);
        ensure(!isset($headers[$key]), 'Repeated HTTP header');
        $headers[$key] = $match[2];
    }
    ensure(!isset($headers['transfer-encoding']), 'Unexpected transfer coding');
    $length = $headers['content-length'] ?? ($line[1] === 'GET' ? '0' : '');
    ensure(ctype_digit($length) && (int) $length <= 16 * 1024 * 1024, 'Unexpected request size');
    $body = stream_get_contents($client, (int) $length);
    ensure(strlen($body) === (int) $length, 'Truncated request');
    return [$line[1], $line[2], $headers, $body];
}

function fixtureReply($client, string $body, int $status = 200, string $type = 'application/json', string $headers = ''): void
{
    $label = [200 => 'OK', 206 => 'Partial Content', 302 => 'Found', 403 => 'Forbidden',
        416 => 'Range Not Satisfiable'][$status];
    $bytes = "HTTP/1.1 $status $label\r\nContent-Type: $type\r\nConnection: close\r\n$headers"
        . 'Content-Length: ' . strlen($body) . "\r\n\r\n$body";
    for ($offset = 0; $offset < strlen($bytes); $offset += $n) {
        $n = fwrite($client, substr($bytes, $offset, 65536));
        ensure($n > 0, 'HTTP reply interrupted');
    }
}

function fixturePending($client, string $home, int $timeout = 21): void
{
    touch("$home/waiting");
    stream_set_timeout($client, $timeout);
    $data = @fread($client, 1);
    ensure(($data === '' || $data === false) && feof($client) && !stream_get_meta_data($client)['timed_out'],
        'Connection did not close');
    touch("$home/closed");
}

// Each case gets its own child so requests cannot leak into the next case.
function withFixture($server, string $state, Closure $handle, Closure $action, bool $tls = true,
    bool $expectRejection = false): mixed
{
    ensure(!$expectRejection || $tls, 'Certificate rejection requires TLS');
    $pid = pcntl_fork();
    ensure($pid >= 0, 'Cannot start fixture worker');
    if ($pid === 0) {
        // Avoid the parent's workspace shutdown handlers.
        pcntl_signal(SIGTERM, SIG_DFL);
        pcntl_signal(SIGINT, SIG_DFL);
        $status = 0;
        try {
            while (!file_exists("$state.stop") && posix_getppid() !== 1) {
                $read = [$server];
                $write = $except = null;
                if (!stream_select($read, $write, $except, 0, 50000)) {
                    continue;
                }
                $client = stream_socket_accept($server, 2);
                try {
                    stream_set_timeout($client, 6);
                    if ($tls && @stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLS_SERVER) !== true) {
                        continue; // Expected for an untrusted test CA or wrong hostname.
                    }
                    if ($expectRejection) {
                        // A client can verify the peer after the server completes its handshake.
                        // Require EOF before even one byte of HTTP data, including a partial request.
                        $data = @fread($client, 1);
                        ensure(($data === '' || $data === false) && feof($client)
                            && !stream_get_meta_data($client)['timed_out'], 'Expected close before HTTP');
                        continue;
                    }
                    $handle($client, ...fixtureRequest($client));
                } finally {
                    fclose($client);
                }
            }
        } catch (Throwable $error) {
            $status = 1;
            $frame = $error->getTrace()[0] ?? [];
            file_put_contents("$state.error", $error::class . ':' . basename($error->getFile()) . ':' . $error->getLine()
                . ' via ' . basename($frame['file'] ?? '') . ':' . ($frame['line'] ?? 0));
        }
        pcntl_exec($status === 0 ? '/usr/bin/true' : '/usr/bin/false', [], []);
        exit(1);
    }
    try {
        $value = $action();
    } finally {
        touch("$state.stop");
        $end = hrtime(true) + 3e9;
        while (($waited = pcntl_waitpid($pid, $status, WNOHANG)) === 0 && hrtime(true) < $end) {
            usleep(20000);
        }
        if ($waited === 0) {
            posix_kill($pid, SIGTERM);
            pcntl_waitpid($pid, $status);
        }
        unlink("$state.stop");
    }
    ensure($waited === $pid && pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0,
        'Fixture failure: ' . (is_file("$state.error") ? file_get_contents("$state.error") : 'worker stopped'));
    return $value;
}

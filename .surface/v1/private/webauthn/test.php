<?php

declare(strict_types=1);

require_once __DIR__ . '/source.php';
require ROOT . '/tests/support.php';
require dirname(__DIR__) . '/lab/verify-key.php';
$vendor = realpath($argv[1] ?? __DIR__ . '/vendor');
ensure($vendor && is_file("$vendor/autoload.php"), 'Pass an installed verifier vendor directory');
require "$vendor/autoload.php";

function rejected(Closure $call): void
{
    try {
        $call();
    } catch (Throwable) {
        return;
    }
    throw new RuntimeException('Accepted an invalid credential');
}

$root = workspace('lab-auth');
directory("$root/.surface/lab/webauthn");
symlink($vendor, "$root/.surface/lab/webauthn/vendor");
foreach (['extended.php', 'verify-key.php'] as $file) {
    copy(dirname(__DIR__) . "/lab/$file", "$root/$file");
}
require "$root/extended.php";
$rp = 'lab.invalid';
$cert = hash('sha256', 'synthetic signing certificate');
putenv("LAB_RP_ID=$rp");
putenv("LAB_CERT_SHA256=$cert");
$b64 = fn(string $value) => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
$origin = 'android:apk-key-hash:' . $b64(hex2bin($cert));
$id = random_bytes(32);
$user = $b64(random_bytes(32));
$challenge = $b64(random_bytes(32));
$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
$ec = openssl_pkey_get_details($key)['ec'];
$cose = "\xa5\x01\x02\x03\x26\x20\x01\x21\x58\x20" . str_pad($ec['x'], 32, "\0", STR_PAD_LEFT)
    . "\x22\x58\x20" . str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
$make = static function (bool $create, array $options = []) use ($rp, $origin, $id, $challenge, $user, $b64, $key, $cose): array {
    $client = json_encode(['type' => $create ? 'webauthn.create' : 'webauthn.get',
        'origin' => $options['origin'] ?? $origin, 'challenge' => $options['challenge'] ?? $challenge,
        'crossOrigin' => $options['cross'] ?? false], JSON_THROW_ON_ERROR);
    $auth = hash('sha256', $options['rp'] ?? $rp, true) . chr(($options['flags'] ?? 5) | ($create ? 64 : 0))
        . pack('N', $options['count'] ?? ($create ? 1 : 2));
    $response = ['clientDataJSON' => $b64($client)];
    if ($create) {
        $auth .= str_repeat("\0", 16) . pack('n', strlen($id)) . $id . $cose;
        $response['attestationObject'] = $b64("\xa3\x63fmt\x64none\x67attStmt\xa0\x68authData\x58" . chr(strlen($auth)) . $auth);
    } else {
        ensure(openssl_sign($auth . hash('sha256', $client, true), $signature, $key, OPENSSL_ALGO_SHA256), 'Cannot sign test data');
        $response += ['authenticatorData' => $b64($auth), 'signature' => $b64($signature),
            'userHandle' => $options['user'] ?? $user];
    }
    $rawId = $b64($options['id'] ?? $id);
    return ['id' => $rawId, 'rawId' => $rawId, 'type' => 'public-key', 'response' => $response];
};
$credential = $make(true);
$previous = null;
$registration = compact('credential', 'challenge', 'previous', 'user');
$saved = verifyCredential($registration, $rp, $cert);
ensure($saved['id'] === $b64($id) && $saved['key'] === $b64($cose) && $saved['counter'] === 1, 'Wrong registration');
ensure(verifyLabKey($credential, $challenge, null, $user) === $saved, 'Different subprocess registration');
$challenge = $b64(random_bytes(32));
$login = verifyLabKey($make(false, ['challenge' => $challenge]), $challenge, $saved);
ensure($login === ['verified' => true, 'counter' => 2], 'Login failed');
$file = "$root/record";
storeLabKey($file, $saved);
$next = ['counter' => 2] + $saved;
storeLabKey($file, $next, $saved);
rejected(fn() => storeLabKey($file, $saved, $saved));
ensure((array) readJson($file) === $next, 'Stale caller changed key state');
rejected(fn() => verifyLabKey($make(false, ['challenge' => $challenge]), $challenge, $next));
$negative = 0;
foreach ([true, false] as $create) {
    $previous = $create ? null : $saved;
    $bad = [['flags' => 1], ['flags' => 4], ['rp' => 'other.invalid'], ['origin' => 'https://lab.invalid'],
        ['cross' => true], ['id' => random_bytes(32)], ['challenge' => $b64(random_bytes(32))]];
    if (!$create) {
        array_push($bad, ['count' => 0], ['count' => 1], ['user' => $b64(random_bytes(32))]);
    }
    foreach ($bad as $options) {
        $credential = $make($create, $options + ['challenge' => $challenge]);
        $data = compact('credential', 'previous', 'challenge', 'user');
        rejected(fn() => verifyCredential($data, $rp, $cert));
        ++$negative;
    }
}
$credential = $make(false, ['challenge' => $challenge]);
$credential['response']['signature'] = $b64(random_bytes(64));
rejected(fn() => verifyLabKey($credential, $challenge, $saved));
rejected(fn() => verifyCredential($registration, $rp, str_repeat('0', 64)));
echo 'PASS: synthetic USB WebAuthn registration and assertion, ', $negative + 4, " rejection cases\n";

<?php

declare(strict_types=1);

// The isolated Wine installation has no WebAuthn service. Never request a
// credential if the platform has gained support since the last run.
return static function (string $api, string $directory): bool {
    expectDll(!is_file('C:\windows\system32\webauthn.dll'), 'Requires an absent WebAuthn provider');
    $config = "$directory/passkeys.settings.json";
    $rp = 'login.example.invalid';
    expectDll(putenv("SURFACE_PLUGIN_DIR=$directory"), 'Cannot set test plugin directory');
    expectDll(!file_exists($config) && file_put_contents($config, json_encode(['rpId' => $rp])) > 0, 'Settings failed');
    try {
        $ffi = FFI::cdef($api, "$directory/surface_plugin_passkeys.dll");
        $challenge = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $login = ['rpId' => $rp, 'challenge' => $challenge, 'allowCredentials' => []];
        $enroll = ['rp' => ['id' => $rp, 'name' => 'Test'], 'challenge' => $challenge,
            'user' => ['id' => 'AQ', 'name' => 'user', 'displayName' => 'User']];
        foreach ([['authenticate', $login], ['register', $enroll], ['authenticate', $login]] as [$op, $args]) {
            $reply = waitForDll($ffi, $op, $args);
            rejected($reply);
            expectDll($reply['error'] === 'Windows WebAuthn unavailable', 'Incorrect unavailable result');
        }
        echo "WebAuthn provider unavailable, both methods and retry verified\n";
    } finally {
        unlink($config);
        putenv('SURFACE_PLUGIN_DIR');
    }
    return true;
};

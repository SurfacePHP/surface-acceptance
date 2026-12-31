<?php

declare(strict_types=1);

use ParagonIE\ConstantTime\Base64UrlSafe;
use Symfony\Component\Uid\Uuid;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;
use Webauthn\TrustPath\EmptyTrustPath;

function labCheck(bool $condition): void
{
    if (!$condition) {
        throw new UnexpectedValueException('Invalid lab credential');
    }
}

function labBytes(string $value, int $min, int $max): string
{
    $bytes = Base64UrlSafe::decodeNoPadding($value);
    labCheck(strlen($bytes) >= $min && strlen($bytes) <= $max && Base64UrlSafe::encodeUnpadded($bytes) === $value);
    return $bytes;
}

function verifyCredential(array $data, string $rp, string $cert): array
{
    labCheck(preg_match('/^[0-9a-f]{64}$/iD', $cert) === 1 && strtolower($rp) === $rp
        && str_contains($rp, '.') && !str_ends_with($rp, '.') && !filter_var($rp, FILTER_VALIDATE_IP)
        && (bool) filter_var($rp, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME));
    labCheck(array_key_exists('previous', $data));
    $challenge = labBytes($data['challenge'], 32, 32);
    $origin = 'android:apk-key-hash:' . Base64UrlSafe::encodeUnpadded(hex2bin($cert));
    $support = new AttestationStatementSupportManager();
    $factory = new CeremonyStepManagerFactory();
    $factory->setAttestationStatementSupportManager($support);
    $factory->setAllowedOrigins([$origin]);
    $serializer = (new WebauthnSerializerFactory($support))->create();
    $credential = $serializer->deserialize(json_encode($data['credential'], JSON_THROW_ON_ERROR), PublicKeyCredential::class, 'json');
    $response = $credential->response;
    labCheck(!$response->clientDataJSON->crossOrigin && $response->clientDataJSON->origin === $origin);
    $id = labBytes($data['credential']['id'], 1, 1023);
    labCheck(hash_equals($id, $credential->rawId));
    $old = $data['previous'];
    if ($old === null) {
        labCheck($response instanceof AuthenticatorAttestationResponse);
        $user = labBytes($data['user'], 32, 32);
        $options = new PublicKeyCredentialCreationOptions(
            new PublicKeyCredentialRpEntity('Surface Lab 50', $rp),
            new PublicKeyCredentialUserEntity('lab-test', $user, 'Surface Lab Test'),
            $challenge, [new PublicKeyCredentialParameters('public-key', -7)],
            new AuthenticatorSelectionCriteria(userVerification: 'required', residentKey: 'required'), 'none'
        );
        $record = (new AuthenticatorAttestationResponseValidator($factory->creationCeremony()))->check($response, $options, $rp);
        labCheck(hash_equals($record->publicKeyCredentialId, $id) && $record->attestationType === 'none');
        return [
            'id' => Base64UrlSafe::encodeUnpadded($id),
            'key' => Base64UrlSafe::encodeUnpadded($record->credentialPublicKey),
            'counter' => $record->counter,
            'user' => $data['user'],
            'backupEligible' => $record->backupEligible,
            'origin' => $origin,
            'rp' => $rp,
        ];
    }
    labCheck($response instanceof AuthenticatorAssertionResponse && is_array($old) && $old['rp'] === $rp
        && $old['origin'] === $origin && hash_equals(labBytes($old['id'], 1, 1023), $id)
        && is_int($old['counter']) && $old['counter'] >= 0 && $old['counter'] <= 0xffffffff && is_bool($old['backupEligible']));
    $record = new CredentialRecord($id, 'public-key', [], 'none', new EmptyTrustPath(), Uuid::fromBinary(str_repeat("\0", 16)),
        labBytes($old['key'], 1, 4096), labBytes($old['user'], 32, 32), $old['counter'], backupEligible: $old['backupEligible']);
    $options = new PublicKeyCredentialRequestOptions($challenge, $rp, userVerification: 'required');
    $checked = (new AuthenticatorAssertionResponseValidator($factory->requestCeremony()))->check(
        $record, $response, $options, $rp, null
    );
    return ['verified' => true, 'counter' => $checked->counter];
}

if (PHP_SAPI === 'cli' && realpath($argv[0]) === __FILE__) {
    try {
        require __DIR__ . '/.surface/lab/webauthn/vendor/autoload.php';
        $raw = stream_get_contents(STDIN, 131073);
        labCheck(strlen($raw) <= 131072);
        $result = verifyCredential(json_decode($raw, true, 16, JSON_THROW_ON_ERROR), getenv('LAB_RP_ID'), getenv('LAB_CERT_SHA256'));
        echo json_encode($result, JSON_THROW_ON_ERROR), "\n";
    } catch (Throwable) {
        exit(1);
    }
}

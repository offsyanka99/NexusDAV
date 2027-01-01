<?php

namespace Tests\Support;

use CBOR\ByteStringObject;
use CBOR\MapObject;
use CBOR\NegativeIntegerObject;
use CBOR\TextStringObject;
use CBOR\UnsignedIntegerObject;
use OpenSSLAsymmetricKey;
use RuntimeException;
use stdClass;

/**
 * A software passkey (ES256, attestation "none") that answers the JSON
 * options of App\Services\Auth\Passkeys the way a browser does, with the
 * JSON form of the PublicKeyCredential (toJSON()).
 */
final class FakeAuthenticator
{
    public string $credentialId;

    public string $userHandle = '';

    public int $counter = 0;

    private OpenSSLAsymmetricKey $key;

    public function __construct(public string $origin = 'http://localhost:8080')
    {
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);

        if (! $key instanceof OpenSSLAsymmetricKey) {
            throw new RuntimeException('No EC key.');
        }

        $this->key = $key;
        $this->credentialId = random_bytes(32);
    }

    /**
     * The answer of navigator.credentials.create() to $optionsJson.
     */
    public function create(string $optionsJson, bool $verified = true): string
    {
        $options = json_decode($optionsJson, true, flags: JSON_THROW_ON_ERROR);
        $this->userHandle = self::decode($options['user']['id']);

        $clientData = $this->clientData('webauthn.create', $options['challenge']);
        $details = openssl_pkey_get_details($this->key);

        if (! is_array($details)) {
            throw new RuntimeException('No EC key details.');
        }

        $publicKey = MapObject::create()
            ->add(UnsignedIntegerObject::create(1), UnsignedIntegerObject::create(2))
            ->add(UnsignedIntegerObject::create(3), NegativeIntegerObject::create(-7))
            ->add(NegativeIntegerObject::create(-1), UnsignedIntegerObject::create(1))
            ->add(NegativeIntegerObject::create(-2), ByteStringObject::create(str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT)))
            ->add(NegativeIntegerObject::create(-3), ByteStringObject::create(str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT)));

        // User present, user verified (unless not), attested credential data.
        $flags = 0x01 | ($verified ? 0x04 : 0) | 0x40;
        $authData = hash('sha256', $options['rp']['id'], true).chr($flags).pack('N', $this->counter)
            .str_repeat("\0", 16).pack('n', strlen($this->credentialId)).$this->credentialId.$publicKey;

        $attestation = MapObject::create()
            ->add(TextStringObject::create('fmt'), TextStringObject::create('none'))
            ->add(TextStringObject::create('attStmt'), MapObject::create())
            ->add(TextStringObject::create('authData'), ByteStringObject::create($authData));

        return json_encode([
            'id' => self::encode($this->credentialId),
            'rawId' => self::encode($this->credentialId),
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => self::encode($clientData),
                'attestationObject' => self::encode((string) $attestation),
                'transports' => ['internal'],
            ],
            'clientExtensionResults' => new stdClass,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * The answer of navigator.credentials.get() to $optionsJson.
     */
    public function get(string $optionsJson, ?string $origin = null): string
    {
        $options = json_decode($optionsJson, true, flags: JSON_THROW_ON_ERROR);
        $clientData = $this->clientData('webauthn.get', $options['challenge'], $origin);
        $authData = hash('sha256', $options['rpId'], true).chr(0x01 | 0x04).pack('N', ++$this->counter);

        openssl_sign($authData.hash('sha256', $clientData, true), $signature, $this->key, OPENSSL_ALGO_SHA256);

        return json_encode([
            'id' => self::encode($this->credentialId),
            'rawId' => self::encode($this->credentialId),
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => self::encode($clientData),
                'authenticatorData' => self::encode($authData),
                'signature' => self::encode((string) $signature),
                'userHandle' => self::encode($this->userHandle),
            ],
            'clientExtensionResults' => new stdClass,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    private function clientData(string $type, string $challenge, ?string $origin = null): string
    {
        return json_encode([
            'type' => $type,
            'challenge' => $challenge,
            'origin' => $origin ?? $this->origin,
            'crossOrigin' => false,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    public static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function decode(string $value): string
    {
        return (string) base64_decode(strtr($value, '-_', '+/'), true);
    }
}

<?php

namespace App\Services\Auth;

use App\Models\Passkey;
use App\Models\User;
use Cose\Algorithms;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\Serializer\Encoder\JsonEncode;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\SerializerInterface;
use Throwable;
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
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;

/**
 * Passkeys for the two panels' sign-in (WebAuthn). The relying party is
 * the host of APP_URL, and only the APP_URL origin is accepted. The
 * authenticator must verify the user (PIN, fingerprint or face), so a
 * passkey is two factors and the sign-in skips the authenticator-app code.
 * The challenge lives in the session and works once.
 *
 * Nothing the browser sends is logged: a refusal carries a fixed message.
 */
final class Passkeys
{
    public const MAX_PER_USER = 20;

    public const NAME_MAX_LENGTH = 100;

    /**
     * How long the browser may wait for the authenticator, in milliseconds.
     */
    public const TIMEOUT_MS = 180_000;

    private const SESSION_CREATE = 'nexusdav.passkey.create';

    private const SESSION_REQUEST = 'nexusdav.passkey.request';

    private ?SerializerInterface $serializer = null;

    /**
     * The options for navigator.credentials.create(), as JSON. The user's
     * passkeys are excluded, so an authenticator that holds one says so.
     */
    public function creationOptions(User $user): string
    {
        $exclude = $user->passkeys()->get()
            ->map(fn (Passkey $passkey): ?CredentialRecord => $this->record($passkey))
            ->filter()
            ->map(fn (CredentialRecord $record): PublicKeyCredentialDescriptor => PublicKeyCredentialDescriptor::create(
                PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY,
                $record->publicKeyCredentialId,
                $record->transports,
            ))
            ->values()
            ->all();

        $options = PublicKeyCredentialCreationOptions::create(
            PublicKeyCredentialRpEntity::create($this->rpId()),
            PublicKeyCredentialUserEntity::create($user->username, $this->userHandle($user), $user->getFilamentName()),
            random_bytes(32),
            [
                PublicKeyCredentialParameters::createPk(Algorithms::COSE_ALGORITHM_ES256),
                PublicKeyCredentialParameters::createPk(Algorithms::COSE_ALGORITHM_RS256),
            ],
            AuthenticatorSelectionCriteria::create(
                null,
                AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_REQUIRED,
                AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_REQUIRED,
            ),
            PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
            $exclude,
            self::TIMEOUT_MS,
        );

        $json = $this->json($options);

        session()->put(self::SESSION_CREATE, [
            'user' => $user->getKey(),
            'options' => $json,
            'expires' => now()->addMilliseconds(self::TIMEOUT_MS)->getTimestamp(),
        ]);

        return $json;
    }

    /**
     * Checks what navigator.credentials.create() returned for the options of
     * creationOptions() and stores the passkey.
     *
     * @throws PasskeyRejected
     */
    public function register(User $user, string $name, string $response): Passkey
    {
        $options = $this->pending(self::SESSION_CREATE, $user->getKey(), PublicKeyCredentialCreationOptions::class);

        if (! $options instanceof PublicKeyCredentialCreationOptions) {
            throw new PasskeyRejected(__('The passkey request expired. Try again.'), failure: false);
        }

        if ($user->passkeys()->count() >= self::MAX_PER_USER) {
            throw new PasskeyRejected(__('You have the most passkeys allowed (:count). Delete one first.', ['count' => self::MAX_PER_USER]));
        }

        $credential = $this->credential($response);

        if (! $credential?->response instanceof AuthenticatorAttestationResponse) {
            throw new PasskeyRejected(__('The passkey was not accepted.'));
        }

        try {
            $record = AuthenticatorAttestationResponseValidator::create($this->ceremonies()->creationCeremony())
                ->check($credential->response, $options, $this->rpId());
        } catch (Throwable) {
            throw new PasskeyRejected(__('The passkey was not accepted.'));
        }

        $name = trim($name);

        try {
            // A savepoint, so a duplicate on PostgreSQL does not abort the
            // caller's transaction.
            return DB::transaction(fn () => $user->passkeys()->create([
                'name' => mb_substr($name === '' ? __('Passkey') : $name, 0, self::NAME_MAX_LENGTH),
                'credential_hash' => self::hash($record->publicKeyCredentialId),
                'user_handle' => self::encode($record->userHandle),
                'credential' => $this->json($record),
            ]));
        } catch (UniqueConstraintViolationException) {
            throw new PasskeyRejected(__('This passkey is already added.'));
        }
    }

    /**
     * The options for navigator.credentials.get(), as JSON. No credential is
     * listed: the authenticator offers the passkeys it holds for this host,
     * so the page does not ask for a username first.
     */
    public function requestOptions(): string
    {
        $options = PublicKeyCredentialRequestOptions::create(
            random_bytes(32),
            $this->rpId(),
            [],
            PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_REQUIRED,
            self::TIMEOUT_MS,
        );

        $json = $this->json($options);

        session()->put(self::SESSION_REQUEST, [
            'user' => null,
            'options' => $json,
            'expires' => now()->addMilliseconds(self::TIMEOUT_MS)->getTimestamp(),
        ]);

        return $json;
    }

    /**
     * The account of the passkey that signed what navigator.credentials.get()
     * returned for the options of requestOptions(). Its counter and last use
     * are saved. Whether the account may sign in is the caller's check.
     *
     * @throws PasskeyRejected
     */
    public function verify(string $response): User
    {
        $options = $this->pending(self::SESSION_REQUEST, null, PublicKeyCredentialRequestOptions::class);

        if (! $options instanceof PublicKeyCredentialRequestOptions) {
            throw new PasskeyRejected(__('The passkey request expired. Try again.'), failure: false);
        }

        $credential = $this->credential($response);
        $assertion = $credential?->response;

        if ($credential === null || ! $assertion instanceof AuthenticatorAssertionResponse) {
            throw new PasskeyRejected(__('The passkey was not accepted.'));
        }

        $passkey = Passkey::query()->where('credential_hash', self::hash($credential->rawId))->first();
        $user = $passkey?->user;

        if (! $passkey instanceof Passkey || ! $user instanceof User) {
            throw new PasskeyRejected(__('This passkey is not known here. It may have been deleted.'));
        }

        $record = $this->record($passkey);

        try {
            if ($record === null) {
                throw new RuntimeException('The stored passkey could not be read.');
            }

            $updated = AuthenticatorAssertionResponseValidator::create($this->ceremonies()->requestCeremony())
                ->check($record, $assertion, $options, $this->rpId(), null);
        } catch (Throwable) {
            throw new PasskeyRejected(__('The passkey was not accepted.'), $user->getKey());
        }

        $passkey->forceFill([
            'credential' => $this->json($updated),
            'last_used_at' => now(),
        ])->save();

        return $user;
    }

    public function rename(User $user, int $id, string $name): void
    {
        $name = trim($name);

        if ($name === '') {
            return;
        }

        $user->passkeys()->whereKey($id)->update(['name' => mb_substr($name, 0, self::NAME_MAX_LENGTH)]);
    }

    public function delete(User $user, int $id): bool
    {
        return $user->passkeys()->whereKey($id)->delete() > 0;
    }

    public function deleteAll(User $user): int
    {
        return $user->passkeys()->delete();
    }

    /**
     * The RP ID: the host of APP_URL.
     */
    public function rpId(): string
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);

        return is_string($host) && $host !== '' ? strtolower($host) : 'localhost';
    }

    /**
     * The one origin a passkey ceremony may come from: APP_URL without its path.
     */
    public function origin(): string
    {
        $url = parse_url((string) config('app.url'));
        $scheme = strtolower(is_array($url) && isset($url['scheme']) ? $url['scheme'] : 'https');
        $port = is_array($url) && isset($url['port']) ? ':'.$url['port'] : '';

        return $scheme.'://'.$this->rpId().$port;
    }

    /**
     * One handle for all of a user's passkeys, random, so it says nothing
     * about the account. Raw bytes.
     */
    private function userHandle(User $user): string
    {
        $handle = $user->passkeys()->value('user_handle');
        $decoded = is_string($handle) ? self::decode($handle) : '';

        return $decoded !== '' ? $decoded : random_bytes(32);
    }

    /**
     * The options stored under $key, taken out of the session so they work
     * once; null when they expired or were made for another user.
     *
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @return T|null
     */
    private function pending(string $key, mixed $userId, string $class): ?object
    {
        $state = session()->pull($key);

        if (! is_array($state) || ! is_string($state['options'] ?? null) || (int) ($state['expires'] ?? 0) < now()->getTimestamp()) {
            return null;
        }

        if (($state['user'] ?? null) !== $userId) {
            return null;
        }

        try {
            $options = $this->serializer()->deserialize($state['options'], $class, 'json');
        } catch (Throwable) {
            return null;
        }

        return $options instanceof $class ? $options : null;
    }

    private function credential(string $response): ?PublicKeyCredential
    {
        if ($response === '' || strlen($response) > 64 * 1024) {
            return null;
        }

        try {
            return $this->serializer()->deserialize($response, PublicKeyCredential::class, 'json');
        } catch (Throwable) {
            return null;
        }
    }

    private function record(Passkey $passkey): ?CredentialRecord
    {
        try {
            return $this->serializer()->deserialize($passkey->credential, CredentialRecord::class, 'json');
        } catch (Throwable $exception) {
            Log::warning('Passkey record unreadable', ['passkey' => $passkey->getKey(), 'error' => $exception::class]);

            return null;
        }
    }

    private function json(object $value): string
    {
        return $this->serializer()->serialize($value, 'json', [
            AbstractObjectNormalizer::SKIP_NULL_VALUES => true,
            JsonEncode::OPTIONS => JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        ]);
    }

    private function ceremonies(): CeremonyStepManagerFactory
    {
        $factory = new CeremonyStepManagerFactory;
        $factory->setAllowedOrigins([$this->origin()]);

        return $factory;
    }

    private function serializer(): SerializerInterface
    {
        return $this->serializer ??= (new WebauthnSerializerFactory(AttestationStatementSupportManager::create()))->create();
    }

    public static function hash(string $credentialId): string
    {
        return hash('sha256', $credentialId);
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function decode(string $value): string
    {
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        return is_string($decoded) ? $decoded : '';
    }
}

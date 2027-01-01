<?php

namespace App\Services;

use App\Models\AppPassword;
use App\Models\User;
use App\Services\Dav\BusyDatabase;
use App\Services\Push\PushSubscriptions;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

final class AppPasswordService
{
    public const SEPARATOR = '.';

    public const FAILURE_SHAPE = 'shape';

    public const FAILURE_MISSING = 'missing';

    public const FAILURE_MISMATCH = 'mismatch';

    public const FAILURE_REVOKED = 'revoked';

    public const FAILURE_EXPIRED = 'expired';

    private const LAST_USED_INTERVAL_SECONDS = 60;

    /**
     * Usable (not revoked, not expired) app passwords per user, so no account
     * can grow the table without limit.
     */
    public const MAX_PER_USER = 100;

    /**
     * Issue a token and store only the SHA-256 hash of its secret.
     *
     * The plaintext is returned once and is not written to the database.
     * High-entropy tokens are looked up by public id, so a slow password hash is unnecessary.
     *
     * The scopes, the access and the kind are fixed for the life of the password.
     *
     * @param  array<array-key, mixed>  $scopes
     * @return array{app_password: AppPassword, token: string}
     */
    public function issue(User $user, string $name, DateTimeInterface|string|null $expiresAt = null, array $scopes = AppPassword::SCOPES, bool $readOnly = false, string $kind = AppPassword::KIND_DAV): array
    {
        $name = trim($name);

        if ($name === '' || mb_strlen($name) > 255) {
            throw new InvalidArgumentException('App password name must be between 1 and 255 characters.');
        }

        if (! in_array($kind, [AppPassword::KIND_DAV, AppPassword::KIND_AGENT], true)) {
            throw new InvalidArgumentException('Unknown app password kind.');
        }

        if ($scopes === []) {
            throw new InvalidArgumentException('Choose at least one of calendars, contacts and files.');
        }

        if (array_filter($scopes, static fn (mixed $scope): bool => ! in_array($scope, AppPassword::SCOPES, true)) !== []) {
            throw new InvalidArgumentException('An app password can only be limited to calendars, contacts and files.');
        }

        $publicId = $this->newPublicId();
        $secret = $this->newSecret();

        // The user row lock keeps two requests from both passing the limit.
        $appPassword = DB::transaction(function () use ($user, $name, $scopes, $expiresAt, $publicId, $secret, $readOnly, $kind): AppPassword {
            User::query()->whereKey($user->getKey())->lockForUpdate()->first();

            $usable = AppPassword::query()
                ->where('user_id', $user->getKey())
                ->whereNull('revoked_at')
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->count();

            if ($usable >= self::MAX_PER_USER) {
                throw new InvalidArgumentException('A user can have at most 100 app passwords in use. Revoke one first.');
            }

            return AppPassword::query()->create([
                'user_id' => $user->getKey(),
                'name' => $name,
                'public_id' => $publicId,
                'token_hash' => $this->hashSecret($secret),
                'scopes' => implode(',', array_values(array_intersect(AppPassword::SCOPES, $scopes))),
                'read_only' => $readOnly,
                'kind' => $kind,
                'expires_at' => $this->expiresAt($expiresAt),
            ]);
        });

        return [
            'app_password' => $appPassword,
            'token' => $publicId.self::SEPARATOR.$secret,
        ];
    }

    public function findByPublicId(string $publicId): ?AppPassword
    {
        return AppPassword::query()->where('public_id', $publicId)->first();
    }

    /**
     * Public id of a token-shaped string. No database lookup.
     */
    public function tokenPublicId(string $token): ?string
    {
        $parts = $this->splitToken($token);

        return $parts === null ? null : $parts[0];
    }

    /**
     * Look up the public id, then compare the secret with hash_equals.
     * Revoked and expired tokens do not match. Revoked is reported first.
     *
     * $failure is null when the token matches. Otherwise it is one of
     * FAILURE_SHAPE (no lookup), FAILURE_MISSING, FAILURE_MISMATCH,
     * FAILURE_REVOKED, or FAILURE_EXPIRED.
     */
    public function verify(string $token, ?string &$failure = null): ?AppPassword
    {
        $failure = null;
        $parts = $this->splitToken($token);

        if ($parts === null) {
            $failure = self::FAILURE_SHAPE;

            return null;
        }

        [$publicId, $secret] = $parts;
        $appPassword = $this->findByPublicId($publicId);

        if (! $appPassword instanceof AppPassword) {
            $failure = self::FAILURE_MISSING;

            return null;
        }

        $known = $this->hashSecret($secret);

        if (strlen($appPassword->token_hash) !== strlen($known) || ! hash_equals($appPassword->token_hash, $known)) {
            $failure = self::FAILURE_MISMATCH;

            return null;
        }

        if ($appPassword->revoked_at !== null) {
            $failure = self::FAILURE_REVOKED;

            return null;
        }

        if ($appPassword->expires_at?->isPast()) {
            $failure = self::FAILURE_EXPIRED;

            return null;
        }

        return $appPassword;
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private function splitToken(string $token): ?array
    {
        $parts = explode(self::SEPARATOR, $token, 2);

        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return null;
        }

        return [$parts[0], $parts[1]];
    }

    /**
     * Keep the row and refuse the token from now on.
     */
    public function revoke(AppPassword $appPassword): void
    {
        if ($appPassword->revoked_at !== null) {
            return;
        }

        $appPassword->forceFill(['revoked_at' => now()])->save();

        // Push subscriptions registered with it stop with it.
        app(PushSubscriptions::class)->forgetAppPassword((int) $appPassword->getKey());
    }

    /**
     * Record use at most once per LAST_USED_INTERVAL_SECONDS. This is only
     * bookkeeping: a busy database skips it instead of failing the request
     * that signed in, and the next request records it.
     */
    public function markUsed(AppPassword $appPassword): void
    {
        $now = now();
        $cutoff = $now->copy()->subSeconds(self::LAST_USED_INTERVAL_SECONDS);

        try {
            $updated = AppPassword::query()
                ->whereKey($appPassword->getKey())
                ->where(function ($query) use ($cutoff): void {
                    $query->whereNull('last_used_at')
                        ->orWhere('last_used_at', '<=', $cutoff);
                })
                ->update(['last_used_at' => $now]);
        } catch (Throwable $exception) {
            if (! BusyDatabase::caused($exception)) {
                throw $exception;
            }

            Log::info('Database busy, app password last use not recorded', ['app_password_id' => $appPassword->getKey()]);

            return;
        }

        if ($updated > 0) {
            $appPassword->refresh();
        }
    }

    public function hashSecret(string $secret): string
    {
        return hash('sha256', $secret);
    }

    private function expiresAt(DateTimeInterface|string|null $expiresAt): ?Carbon
    {
        if ($expiresAt instanceof Carbon) {
            return $expiresAt;
        }

        if ($expiresAt instanceof DateTimeInterface) {
            return Carbon::instance($expiresAt);
        }

        if (! is_string($expiresAt) || trim($expiresAt) === '') {
            return null;
        }

        return Carbon::parse($expiresAt);
    }

    private function newSecret(): string
    {
        return $this->base64Url(random_bytes(32));
    }

    private function newPublicId(): string
    {
        return $this->base64Url(random_bytes(9));
    }

    private function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}

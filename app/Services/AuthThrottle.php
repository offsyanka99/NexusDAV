<?php

namespace App\Services;

use App\Models\User;
use App\Services\Mail\AccountMail;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;

/**
 * Brute-force limit keyed by IP and the attempted username, plus a limit on
 * failures per client address across all usernames. The per-address limit
 * needs real client addresses, so it is off when every peer is trusted ("*"):
 * behind a proxy every client would then share the proxy's address. The
 * panels' main-password sign-in also has a limit per account, from any
 * address (PR 120); DAV does not use it, so a locked web sign-in does not
 * stop the user's devices.
 */
final class AuthThrottle
{
    /**
     * The window of the per-account limit.
     */
    public const ACCOUNT_DECAY_SECONDS = 3600;

    /**
     * Sources of the "Forgot password?" and set-password pages.
     */
    public const SOURCE_PASSWORD_LINK = 'password-link';

    public const SOURCE_PASSWORD_SET = 'password-set';

    /**
     * The admin's password before a factory reset (L-5).
     */
    public const SOURCE_FACTORY_RESET = 'factory-reset';

    public function tooMany(string $source, string $username): bool
    {
        return RateLimiter::tooManyAttempts($this->key($source, $username), $this->maxAttempts());
    }

    public function hit(string $source, string $username): void
    {
        RateLimiter::hit($this->key($source, $username), $this->decaySeconds());
    }

    /**
     * A sign-in was refused because $limiterKey is over its limit. The first
     * refusal of each block mails the account named by $login, when there
     * is one (PR 96); its email and its username count as one block. The
     * answer to the client does not change.
     */
    public function refused(string $source, string $limiterKey, string $login): void
    {
        $user = $this->lockoutUser($login);

        if ($user !== null) {
            $this->mailLockout($user, $limiterKey, 'nexusdav-lockout-mail:'.$this->key($source, $user->username));
        }
    }

    /**
     * The account is over its own limit: one mail per block, whatever the
     * number of addresses that hit it.
     */
    public function refusedForAccount(string $username): void
    {
        $user = $this->lockoutUser($username);

        if ($user !== null) {
            $this->mailLockout($user, $this->accountKey($username), 'nexusdav-lockout-mail:'.$this->accountKey($user->username));
        }
    }

    /**
     * Failures for one account from any address, on both panels. $username
     * is the account's username, or the typed login when there is no account.
     */
    public function tooManyForAccount(string $username): bool
    {
        return RateLimiter::tooManyAttempts($this->accountKey($username), $this->maxAttemptsPerAccount());
    }

    public function hitAccount(string $username): void
    {
        if (trim($username) !== '') {
            RateLimiter::hit($this->accountKey($username), self::ACCOUNT_DECAY_SECONDS);
        }
    }

    public function accountKey(string $username): string
    {
        return 'nexusdav-auth-account:'.hash('sha256', mb_strtolower(trim($username)));
    }

    public function maxAttemptsPerAccount(): int
    {
        return max(1, (int) config('nexusdav.rate_limit.max_attempts_per_account', 30));
    }

    private function lockoutUser(string $login): ?User
    {
        if (! (bool) config('nexusdav.mail.lockout')) {
            return null;
        }

        $login = mb_strtolower(trim($login));
        $user = $login === '' ? null : User::query()
            ->where(str_contains($login, '@') ? 'email' : 'username', $login)
            ->first();

        return $user instanceof User ? $user : null;
    }

    private function mailLockout(User $user, string $limiterKey, string $mailKey): void
    {
        $seconds = max(1, RateLimiter::availableIn($limiterKey));

        if (Cache::add($mailKey, true, $seconds)) {
            app(AccountMail::class)->lockedOut($user, $seconds);
        }
    }

    public function key(string $source, string $username): string
    {
        $username = mb_strtolower(trim($username));

        return 'nexusdav-auth:'.hash('sha256', $source.'|'.$this->clientIp().'|'.$username);
    }

    /**
     * Failures from this client address, across all usernames and both login paths.
     */
    public function tooManyFromAddress(): bool
    {
        if (! $this->addressIsReal()) {
            return false;
        }

        return RateLimiter::tooManyAttempts($this->addressKey(), $this->maxAttemptsPerAddress());
    }

    public function hitAddress(): void
    {
        if (! $this->addressIsReal()) {
            return;
        }

        RateLimiter::hit($this->addressKey(), $this->decaySeconds());
    }

    public function secondsUntilAddressAvailable(): int
    {
        return RateLimiter::availableIn($this->addressKey());
    }

    /**
     * The client address can be told apart from other clients' addresses:
     * TRUSTED_PROXIES is an explicit list, not "*".
     */
    public function addressIsReal(): bool
    {
        return ! self::trustsEveryPeer();
    }

    /**
     * TRUSTED_PROXIES when it is unset: the loopback only. Another container
     * or machine on the same network must not name the client address unless
     * it is listed.
     */
    public const DEFAULT_TRUSTED_PROXIES = '127.0.0.1,::1';

    public static function trustsEveryPeer(): bool
    {
        $value = config('nexusdav.trusted_proxies');

        if (! is_string($value)) {
            return false;
        }

        foreach (array_map(trim(...), explode(',', $value)) as $proxy) {
            if (in_array($proxy, ['*', '**', '0.0.0.0/0', '::/0'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * TRUSTED_PROXIES=* trusts every peer, so X-Forwarded-For is attacker input.
     * Only an explicitly listed proxy may supply the client address.
     */
    public function clientIp(): string
    {
        $request = request();
        $peer = (string) $request->server->get('REMOTE_ADDR');

        if (! $this->peerIsExplicitProxy($peer)) {
            return $peer;
        }

        $forwarded = $request->ip();

        return is_string($forwarded) && $forwarded !== '' ? $forwarded : $peer;
    }

    public function maxAttempts(): int
    {
        return (int) config('nexusdav.rate_limit.max_attempts', 5);
    }

    public function decaySeconds(): int
    {
        return (int) config('nexusdav.rate_limit.decay_seconds', 60);
    }

    public function maxAttemptsPerAddress(): int
    {
        return max(1, (int) config('nexusdav.rate_limit.max_attempts_per_address', 20));
    }

    private function addressKey(): string
    {
        return 'nexusdav-auth-address:'.hash('sha256', $this->clientIp());
    }

    private function peerIsExplicitProxy(string $peer): bool
    {
        // Laravel resolves "*" to the calling address, so the trusted list alone cannot tell.
        if ($peer === '' || self::trustsEveryPeer()) {
            return false;
        }

        $proxies = array_values(array_filter(
            SymfonyRequest::getTrustedProxies(),
            static fn (string $proxy): bool => ! in_array($proxy, ['*', '0.0.0.0/0', '::/0'], true),
        ));

        if ($proxies === []) {
            return false;
        }

        return IpUtils::checkIp($peer, $proxies);
    }
}

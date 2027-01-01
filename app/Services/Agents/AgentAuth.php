<?php

namespace App\Services\Agents;

use App\Models\AppPassword;
use App\Models\DiagnosticEvent;
use App\Models\User;
use App\Services\AppPasswordService;
use App\Services\AuthThrottle;
use App\Services\DiagnosticEventWriter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Bearer sign-in of the AI agent endpoint (/mcp) with an agent token: an
 * app password of kind agent, never a DAV app password or the main password.
 * Failures count in AuthThrottle (per address, and per token id) and are
 * stored for Diagnostics by reason only, never with the token.
 */
final class AgentAuth
{
    public const UNKNOWN = 'bad secret';

    public const REVOKED = 'revoked';

    public const EXPIRED = 'expired';

    public const USER_DISABLED = 'user disabled';

    public const DAV_PASSWORD = 'dav password used';

    /**
     * Why the last attempt failed; null after a success or a throttled refusal.
     */
    public ?string $failure = null;

    public bool $throttled = false;

    /**
     * Seconds until a throttled client may try again.
     */
    public int $retryAfter = 0;

    public function __construct(
        private AppPasswordService $passwords,
        private AuthThrottle $throttle,
        private DiagnosticEventWriter $events,
    ) {}

    public function authenticate(Request $request): ?AgentSession
    {
        $this->failure = null;
        $this->throttled = false;
        $this->retryAfter = 0;
        $header = (string) $request->headers->get('Authorization', '');

        if (preg_match('/^Bearer\s+(\S+)\s*$/i', $header, $match) !== 1) {
            return null;
        }

        $token = $match[1];
        $publicId = $this->passwords->tokenPublicId($token) ?? '';

        if ($this->throttle->tooManyFromAddress() || $this->throttle->tooMany(DiagnosticEvent::SOURCE_AGENT, $publicId)) {
            $this->throttled = true;
            $this->retryAfter = max(1, $this->throttle->secondsUntilAddressAvailable(), RateLimiter::availableIn($this->throttle->key(DiagnosticEvent::SOURCE_AGENT, $publicId)));

            return null;
        }

        $failure = null;
        $password = $this->passwords->verify($token, $failure);
        $user = $password instanceof AppPassword ? User::query()->find($password->user_id) : null;

        $this->failure = match (true) {
            ! $password instanceof AppPassword => match ($failure) {
                AppPasswordService::FAILURE_REVOKED => self::REVOKED,
                AppPasswordService::FAILURE_EXPIRED => self::EXPIRED,
                default => self::UNKNOWN,
            },
            ! $password->isAgent() => self::DAV_PASSWORD,
            ! $user instanceof User || ! $user->is_active => self::USER_DISABLED,
            default => null,
        };

        if ($this->failure !== null || ! $password instanceof AppPassword || ! $user instanceof User) {
            $this->events->recordAuthFailure(
                DiagnosticEvent::SOURCE_AGENT,
                $this->throttle->clientIp(),
                $user instanceof User ? $user->username : '',
                $publicId === '' ? null : $publicId,
                $request->getMethod(),
                '/'.ltrim($request->path(), '/'),
                401,
                (string) $this->failure,
            );
            $this->throttle->hit(DiagnosticEvent::SOURCE_AGENT, $publicId);
            $this->throttle->hitAddress();

            return null;
        }

        $this->passwords->markUsed($password);

        return new AgentSession($user, $password, $password->grantedScopes(), (bool) $password->read_only);
    }
}

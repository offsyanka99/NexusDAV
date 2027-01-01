<?php

namespace App\Services\Agents;

use App\Models\AppPassword;
use App\Models\User;

/**
 * Who an agent request signed in as: the user, the token and what it may
 * open. Built by AgentAuth only.
 */
final class AgentSession
{
    /**
     * @param  list<string>  $scopes
     */
    public function __construct(
        public readonly User $user,
        public readonly AppPassword $token,
        public readonly array $scopes,
        public readonly bool $readOnly,
    ) {}

    public function can(string $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }
}

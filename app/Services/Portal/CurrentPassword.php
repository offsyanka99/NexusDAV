<?php

namespace App\Services\Portal;

use App\Models\DiagnosticEvent;
use App\Models\User;
use App\Services\AuthThrottle;
use Illuminate\Support\Facades\Hash;
use SensitiveParameter;

/**
 * The signed-in user's main password, asked again before a change that
 * outlives the session: Change password and Generate app password (review,
 * issue 4). A wrong answer counts toward the portal sign-in limit of the
 * account, so the field cannot be used to guess the password.
 */
final class CurrentPassword
{
    public function __construct(private AuthThrottle $throttle) {}

    public function matches(User $user, #[SensitiveParameter] string $password): bool
    {
        if ($this->throttle->tooMany(DiagnosticEvent::SOURCE_PORTAL, $user->username)) {
            return false;
        }

        if (Hash::check($password, $user->getAuthPassword())) {
            return true;
        }

        $this->throttle->hit(DiagnosticEvent::SOURCE_PORTAL, $user->username);

        return false;
    }
}

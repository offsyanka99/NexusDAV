<?php

namespace App\Services\Portal;

use App\Models\DiagnosticEvent;
use App\Models\User;
use App\Services\AuthThrottle;
use Illuminate\Support\Facades\Hash;
use SensitiveParameter;

/**
 * The signed-in user's main password, asked again before a change that
 * outlives the session: Change password, Generate app password and the
 * two-factor dialogs (review, issue 4; PR 107). A wrong answer counts toward
 * the sign-in limit of the account on that panel, so the field cannot be
 * used to guess the password.
 */
final class CurrentPassword
{
    public function __construct(private AuthThrottle $throttle) {}

    public function matches(User $user, #[SensitiveParameter] string $password, string $source = DiagnosticEvent::SOURCE_PORTAL): bool
    {
        // The admin sign-in counts by email, the portal's by username.
        $login = $source === DiagnosticEvent::SOURCE_ADMIN ? (string) $user->email : $user->username;

        if ($this->throttle->tooMany($source, $login)) {
            return false;
        }

        if (Hash::check($password, $user->getAuthPassword())) {
            return true;
        }

        $this->throttle->hit($source, $login);

        return false;
    }
}

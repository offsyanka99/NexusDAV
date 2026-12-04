<?php

namespace App\Filament\Auth;

use App\Models\User;
use App\Services\UserService;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Auth\Http\Responses\Contracts\PasswordResetResponse;
use Filament\Auth\Pages\PasswordReset\ResetPassword;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use SensitiveParameter;

/**
 * The page a password link opens (PR 96). The link works once and for 60
 * minutes (the password broker). The password goes through UserService,
 * so it has the same rules as everywhere else, and every panel session of
 * the account ends. App passwords are not touched.
 */
class SetPassword extends ResetPassword
{
    /**
     * A signed-in user may open the link too: it is how someone who forgot
     * the current password changes it.
     */
    public function mount(?string $email = null, #[SensitiveParameter] ?string $token = null): void
    {
        $queryToken = request()->query('token');
        $queryEmail = request()->query('email');

        $this->token = $token ?? (is_string($queryToken) ? $queryToken : null);

        $this->form->fill([
            'email' => $email ?? (is_string($queryEmail) ? $queryEmail : null),
        ]);
    }

    public function resetPassword(): ?PasswordResetResponse
    {
        try {
            $this->rateLimit(2);
        } catch (TooManyRequestsException $exception) {
            $this->getRateLimitedNotification($exception)?->send();

            return null;
        }

        if ($this->isResetPasswordRateLimited($this->email)) {
            return null;
        }

        $data = $this->form->getState();
        $password = is_string($data['password'] ?? null) ? $data['password'] : '';
        $panel = (string) Filament::getCurrentOrDefaultPanel()->getId();
        $allowed = true;

        $status = Password::broker(Filament::getAuthPasswordBroker())->reset(
            ['email' => (string) $this->email, 'password' => $password, 'token' => (string) $this->token],
            function (CanResetPassword $user) use ($password, $panel, &$allowed): void {
                if (! $user instanceof User || ! $user->canSetPasswordOn($panel)) {
                    $allowed = false;

                    return;
                }

                app(UserService::class)->update($user, ['password' => $password]);
                $this->endSessions($user);

                event(new PasswordReset($user));
                Log::info('Password set from an email link', ['username' => $user->username]);
            },
        );

        if (! $allowed) {
            $status = Password::INVALID_USER;
        }

        if ($status === Password::PASSWORD_RESET) {
            Notification::make()
                ->title(__($status))
                ->success()
                ->send();

            return app(PasswordResetResponse::class);
        }

        Notification::make()
            ->title(__($status === Password::INVALID_USER ? Password::INVALID_TOKEN : $status))
            ->danger()
            ->send();

        return null;
    }

    protected function getPasswordFormComponent(): Component
    {
        $component = parent::getPasswordFormComponent();

        if ($component instanceof TextInput) {
            $component
                ->minLength(UserService::MIN_PASSWORD_LENGTH)
                ->helperText(__('At least :count characters.', ['count' => UserService::MIN_PASSWORD_LENGTH]));
        }

        return $component;
    }

    /**
     * Every panel session of the account ends. A session that is still in
     * use no longer matches the password either (AuthenticateSession).
     */
    private function endSessions(User $user): void
    {
        if (config('session.driver') === 'database') {
            DB::table((string) config('session.table', 'sessions'))
                ->where('user_id', $user->getKey())
                ->delete();
        }
    }
}

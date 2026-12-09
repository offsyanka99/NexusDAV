<?php

namespace App\Filament\Auth;

use App\Models\User;
use App\Services\AuthThrottle;
use App\Services\DiagnosticEventWriter;
use App\Services\Mail\AccountMail;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Auth\Pages\PasswordReset\RequestPasswordReset;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Timebox;

/**
 * "Forgot password?" on both panels (PR 96). The link goes out through
 * AccountMail, in the user's language. The page answers the same way, in
 * the same time, whether or not the address has an account that may use
 * this panel. With email off, it says so and sends nothing. Requests are
 * limited per address and typed email by AuthThrottle (PR 120), and a
 * refusal is on Diagnostics.
 */
class RequestPasswordLink extends RequestPasswordReset
{
    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Text::make(__('Email is not set up on this server. Ask your administrator to set a new password.'))
                    ->visible(fn (): bool => ! app(AccountMail::class)->enabled()),
                $this->getEmailFormComponent(),
            ]);
    }

    public function request(): void
    {
        if (! app(AccountMail::class)->enabled()) {
            Notification::make()
                ->warning()
                ->title(__('Email is not set up on this server'))
                ->body(__('Ask your administrator to set a new password.'))
                ->send();

            return;
        }

        $throttle = app(AuthThrottle::class);
        $typed = is_string($this->data['email'] ?? null) ? $this->data['email'] : '';

        if ($throttle->tooManyFromAddress() || $throttle->tooMany(AuthThrottle::SOURCE_PASSWORD_LINK, $typed)) {
            app(DiagnosticEventWriter::class)->recordPasswordPageLimit(AuthThrottle::SOURCE_PASSWORD_LINK, $typed);
            $this->getRateLimitedNotification(new TooManyRequestsException(
                static::class,
                'request',
                request()->ip(),
                max(RateLimiter::availableIn($throttle->key(AuthThrottle::SOURCE_PASSWORD_LINK, $typed)), $throttle->secondsUntilAddressAvailable()),
            ))?->send();

            return;
        }

        $throttle->hit(AuthThrottle::SOURCE_PASSWORD_LINK, $typed);

        $data = $this->form->getState();
        $email = mb_strtolower(trim(is_string($data['email'] ?? null) ? $data['email'] : ''));
        $panel = (string) Filament::getCurrentOrDefaultPanel()->getId();

        app(Timebox::class)->call(function () use ($email, $panel): void {
            $user = User::query()->where('email', $email)->first();

            if ($user instanceof User) {
                app(AccountMail::class)->sendPasswordLink($user, $panel);
            }
        }, (int) config('auth.timebox_duration', 200_000));

        $this->getSentNotification(Password::RESET_LINK_SENT)?->send();

        $this->form->fill();
    }
}

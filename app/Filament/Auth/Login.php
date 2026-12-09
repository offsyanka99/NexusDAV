<?php

namespace App\Filament\Auth;

use App\Models\DiagnosticEvent;
use App\Models\User;
use App\Services\AuthThrottle;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

class Login extends BaseLogin
{
    /**
     * Set when credentials already matched and the panel still refused the account.
     */
    private bool $panelRefused = false;

    /**
     * The panel sends an idle user here with ?timeout=1. The message stays
     * until it is closed, like an error.
     */
    public function mount(): void
    {
        parent::mount();

        if (request()->query('timeout')) {
            Notification::make()
                ->warning()
                ->title(__('Session ended'))
                ->body(__('You were signed out because of inactivity. Sign in again to continue.'))
                ->persistent()
                ->send();
        }
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                $this->getEmailFormComponent(),
                $this->getPasswordFormComponent(),
            ]);
    }

    protected function getEmailFormComponent(): Component
    {
        return TextInput::make('email')
            ->label(__('Email'))
            ->email()
            ->required()
            ->autocomplete()
            ->autofocus();
    }

    protected function getPasswordFormComponent(): Component
    {
        return TextInput::make('password')
            ->label(__('Password'))
            ->hint(filament()->hasPasswordReset() ? new HtmlString(Blade::render('<x-filament::link :href="filament()->getRequestPasswordResetUrl()" tabindex="-1"> {{ __(\'filament-panels::auth/pages/login.actions.request_password_reset.label\') }}</x-filament::link>')) : null)
            ->password()
            ->revealable(filament()->arePasswordsRevealable())
            ->autocomplete('current-password')
            ->required();
    }

    /**
     * Filament gives the two-factor challenge its own limit and no Failed
     * event (PR 107). Here each code submission also counts toward the
     * account's sign-in limit, and a wrong code is a failed login with the
     * reason "bad code", so it reaches the address limit and Diagnostics. A
     * secret that cannot be decrypted refuses the sign-in like a wrong password.
     */
    public function authenticate(): ?LoginResponse
    {
        $challenge = $this->isSubmittingMultiFactorChallenge();

        if ($challenge) {
            try {
                $this->rateLimit(5);
            } catch (TooManyRequestsException $exception) {
                $this->getRateLimitedNotification($exception)?->send();

                return null;
            }
        }

        try {
            return parent::authenticate();
        } catch (DecryptException) {
            $this->userUndertakingMultiFactorAuthentication = null;

            $this->throwFailureValidationException();
        } catch (ValidationException $exception) {
            if ($challenge && $this->isCodeFailure($exception)) {
                request()->attributes->set('nexusdav.panel_auth_failure', 'code');

                parent::fireFailedEvent(Filament::auth(), $this->getUserUndertakingMultiFactorAuthentication(), []);
            }

            throw $exception;
        }
    }

    private function isCodeFailure(ValidationException $exception): bool
    {
        foreach (array_keys($exception->errors()) as $key) {
            if (str_starts_with((string) $key, 'data.multiFactor.')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Filament's key is the client IP alone, which lets one address lock every account.
     * The per-address limit counts failures only, across all usernames. The
     * per-account limit counts failures from every address (PR 120).
     */
    protected function rateLimit($maxAttempts, $decaySeconds = 60, $method = null, $component = null)
    {
        $throttle = app(AuthThrottle::class);

        if ($throttle->tooManyFromAddress()) {
            throw new TooManyRequestsException(
                static::class,
                'authenticate',
                request()->ip(),
                $throttle->secondsUntilAddressAvailable(),
            );
        }

        $account = $this->typedUsername();

        if ($account !== '' && $throttle->tooManyForAccount($account)) {
            $throttle->refusedForAccount($account);

            throw new TooManyRequestsException(
                static::class,
                'authenticate',
                request()->ip(),
                RateLimiter::availableIn($throttle->accountKey($account)),
            );
        }

        try {
            parent::rateLimit(
                $throttle->maxAttempts(),
                $throttle->decaySeconds(),
                $method,
                $component,
            );
        } catch (TooManyRequestsException $exception) {
            $login = $this->data['email'] ?? '';
            $throttle->refused($this->throttleSource(), (string) $this->getRateLimitKey($method, $component), is_string($login) ? $login : '');

            throw $exception;
        }
    }

    protected function getRateLimitKey($method, $component = null)
    {
        $email = $this->data['email'] ?? '';

        return app(AuthThrottle::class)->key(
            $this->throttleSource(),
            is_string($email) ? $email : '',
        );
    }

    /**
     * The AuthThrottle source and the Diagnostics source of this sign-in page.
     */
    protected function throttleSource(): string
    {
        return DiagnosticEvent::SOURCE_ADMIN;
    }

    /**
     * The username of the typed login. An email is looked up, so the email
     * and the username of one account count once; an unknown login stays
     * as typed.
     */
    protected function typedUsername(): string
    {
        $login = $this->data['email'] ?? null;
        $login = is_string($login) ? mb_strtolower(trim($login)) : '';

        if (str_contains($login, '@')) {
            $username = User::query()->where('email', $login)->value('username');

            return is_string($username) ? $username : $login;
        }

        return $login;
    }

    /**
     * Emails are stored in lower case, so the typed address matches in any case.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function getCredentialsFromFormData(#[SensitiveParameter] array $data): array
    {
        $credentials = parent::getCredentialsFromFormData($data);

        if (is_string($credentials['email'] ?? null)) {
            $credentials['email'] = mb_strtolower(trim($credentials['email']));
        }

        return $credentials;
    }

    protected function isUserAllowedToAccessPanel(Authenticatable $user): bool
    {
        $allowed = parent::isUserAllowedToAccessPanel($user);
        $this->panelRefused = ! $allowed;

        return $allowed;
    }

    /**
     * Filament emits one Failed event for a bad password and for a panel refusal.
     *
     * @param  array<string, mixed>  $credentials
     */
    protected function fireFailedEvent(Guard $guard, ?Authenticatable $user, #[SensitiveParameter] array $credentials): void
    {
        request()->attributes->set(
            'nexusdav.panel_auth_failure',
            $this->panelRefused ? 'panel' : 'credentials',
        );

        parent::fireFailedEvent($guard, $user, $credentials);
    }
}

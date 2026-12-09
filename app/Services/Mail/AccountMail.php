<?php

namespace App\Services\Mail;

use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use SensitiveParameter;

/**
 * Mail about the account itself (PR 96): password links, sign-in notices
 * and lockout notices. Each goes to the account's own address, in the
 * user's language, through the queue. At most PER_HOUR of them reach one
 * user in an hour; the rest are counted in the log and not sent.
 */
class AccountMail
{
    public const PER_HOUR = 10;

    public const PASSWORD_LINK = 'password-link';

    public const NEW_ACCOUNT = 'new-account';

    public const SIGN_IN = 'sign-in';

    public const LOCKOUT = 'lockout';

    public function __construct(private OutboundMail $mail, private MailTemplates $templates) {}

    public function enabled(): bool
    {
        return $this->mail->enabled();
    }

    /**
     * Makes a new password link of $panel for the user and mails it. False
     * when nothing was sent: email is off, the user may not set a password
     * there, a link went out in the last minute, or the hourly cap.
     */
    public function sendPasswordLink(User $user, string $panel, bool $newAccount = false): bool
    {
        if (! $this->enabled() || ! $user->canSetPasswordOn($panel)) {
            return false;
        }

        $sent = false;

        Password::broker()->sendResetLink(
            ['email' => (string) $user->email],
            function (CanResetPassword $user, #[SensitiveParameter] string $token) use ($panel, $newAccount, &$sent): void {
                if ($user instanceof User) {
                    $sent = $this->passwordLink($user, self::resetUrl($panel, $token, $user), $newAccount);
                }
            },
        );

        if ($sent) {
            Log::info('Password link sent', ['username' => $user->username]);
        }

        return $sent;
    }

    /**
     * The signed link on APP_URL, never on the host or scheme of the request:
     * a forged Host or X-Forwarded-Host would otherwise send the token there.
     */
    private static function resetUrl(string $panel, #[SensitiveParameter] string $token, User $user): string
    {
        $root = rtrim((string) config('app.url'), '/');
        $scheme = parse_url($root, PHP_URL_SCHEME);
        URL::useOrigin($root);
        URL::forceScheme(is_string($scheme) ? $scheme : null);

        try {
            return Filament::getPanel($panel)->getResetPasswordUrl($token, $user);
        } finally {
            URL::useOrigin(null);
            URL::forceScheme(null);
        }
    }

    /**
     * A link that sets a new password. $newAccount words it for a user who
     * has no password yet.
     */
    public function passwordLink(User $user, string $url, bool $newAccount = false): bool
    {
        $locale = $user->resolvedLocale();
        $replace = ['username' => $user->username, 'minutes' => $this->linkMinutes()];

        if ($newAccount) {
            return $this->send($user, self::NEW_ACCOUNT, __('Your NexusDAV account', [], $locale), self::paragraphs(
                __('An account was made for you on NexusDAV. Your username is :username.', $replace, $locale),
                __('To choose your password, open this link within :minutes minutes:', $replace, $locale),
                $url,
                __('The link works once. When it has expired, use "Forgot password?" on the sign-in page.', [], $locale),
            ), MailTemplates::NEW_ACCOUNT, $replace + ['url' => $url]);
        }

        return $this->send($user, self::PASSWORD_LINK, __('Reset your NexusDAV password', [], $locale), self::paragraphs(
            __('A new password was asked for the NexusDAV account :username.', $replace, $locale),
            __('To choose it, open this link within :minutes minutes:', $replace, $locale),
            $url,
            __('The link works once. If you did not ask for it, ignore this message: your password stays as it is.', [], $locale),
        ), MailTemplates::PASSWORD_RESET, $replace + ['url' => $url]);
    }

    /**
     * After a sign-in to the admin panel or the portal, while the switch is on.
     */
    public function signedIn(User $user, string $panel): bool
    {
        if (! (bool) config('nexusdav.mail.login')) {
            return false;
        }

        $locale = $user->resolvedLocale();
        $zone = $user->resolvedTimezone();
        $replace = [
            'username' => $user->username,
            'panel' => MailTemplates::panelWord($panel, $locale),
            'time' => now()->setTimezone($zone)->format('Y-m-d H:i'),
            'zone' => $zone,
        ];

        return $this->send($user, self::SIGN_IN, __('New sign-in to NexusDAV', [], $locale), self::paragraphs(
            __('The account :username signed in to the :panel on :time (:zone).', $replace, $locale),
            __('If this was not you, change your password and tell your administrator.', [], $locale),
        ), MailTemplates::SIGN_IN, $replace);
    }

    /**
     * Sign-ins to the account are blocked for $seconds after too many wrong
     * passwords, while the switch is on.
     */
    public function lockedOut(User $user, int $seconds): bool
    {
        if (! (bool) config('nexusdav.mail.lockout')) {
            return false;
        }

        $locale = $user->resolvedLocale();
        $replace = ['username' => $user->username, 'minutes' => max(1, (int) ceil($seconds / 60))];

        return $this->send($user, self::LOCKOUT, __('Sign-ins to your NexusDAV account are blocked for now', [], $locale), self::paragraphs(
            __('Too many wrong passwords were tried for the account :username. Sign-ins from that place are blocked for :minutes minutes.', $replace, $locale),
            __('If this was not you, someone may be guessing your password. Choose a long password, and tell your administrator.', [], $locale),
        ), MailTemplates::LOCKOUT, $replace);
    }

    private static function paragraphs(string ...$paragraphs): string
    {
        return implode("\n\n", $paragraphs);
    }

    /**
     * @param  array<string, string|int>  $values  for the template of the mail
     */
    private function send(User $user, string $type, string $subject, string $text, string $template, array $values): bool
    {
        if (! $this->mail->enabled() || $user->email === '') {
            return false;
        }

        $key = (string) $user->getKey();

        if (! MailLimits::allow('account', $key, self::PER_HOUR)) {
            Log::notice('Mail not sent: hourly limit of account mail', [
                'type' => $type,
                'username' => $user->username,
                'over' => MailLimits::over('account', $key, self::PER_HOUR),
            ]);

            return false;
        }

        return $this->mail->queue($this->templates->apply(new MailMessage($type, $user->email, $subject, $text), $template, $user->resolvedLocale(), $values));
    }

    private function linkMinutes(): int
    {
        return (int) config('auth.passwords.'.config('auth.defaults.passwords', 'users').'.expire', 60);
    }
}

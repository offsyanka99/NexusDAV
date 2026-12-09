<?php

namespace App\Services\Mail;

use App\Jobs\SendMail;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;

/**
 * Outbound email (PR 95): one SMTP account from the Configuration page or
 * the environment. The transport is built from the settings each time, so a
 * saved change applies to the next mail with no restart. A mail is a queued
 * job (SendMail); nothing is queued while email is off or not set up.
 *
 * Errors shown or logged never carry the host, the username, the password
 * or the server's answer: the page names the kind of failure, the log the
 * exception class.
 */
class OutboundMail
{
    public const CONNECT = 'connect';

    public const SIGN_IN = 'sign-in';

    public const ADDRESS = 'address';

    /**
     * Seconds the Dashboard's Check waits for the SMTP server.
     */
    public const CHECK_TIMEOUT = 5;

    private const LAST_SENT = 'nexusdav:mail:last-sent';

    /**
     * @return array<string, string>
     */
    public static function encryptions(): array
    {
        return [
            'starttls' => __('STARTTLS'),
            'tls' => __('TLS'),
            'none' => __('None'),
        ];
    }

    /**
     * Whether a password would cross the network unencrypted: no encryption
     * to a server that is not this machine.
     */
    public static function sendsPasswordInClear(string $encryption, string $host): bool
    {
        $host = strtolower(trim($host, " \t\n\r\0\x0B[]"));

        if ($encryption !== 'none' || $host === '' || $host === 'localhost' || $host === '::1') {
            return false;
        }

        return ! (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && str_starts_with($host, '127.'));
    }

    /**
     * On, with a server and a From address.
     */
    public function enabled(): bool
    {
        return (bool) config('nexusdav.mail.enabled') && $this->host() !== '' && $this->fromAddress() !== '';
    }

    /**
     * Queues the mail after the current transaction commits. False, and
     * nothing queued, while email is off.
     */
    public function queue(MailMessage $message): bool
    {
        if (! $this->enabled()) {
            return false;
        }

        SendMail::dispatch($message)->afterCommit();

        return true;
    }

    /**
     * @throws TransportExceptionInterface
     */
    public function send(MailMessage $message): void
    {
        $this->transport()->send($message->toEmail($this->from()));
    }

    /**
     * Opens the connection and signs in, and sends nothing. Null when it
     * works, otherwise CONNECT or SIGN_IN.
     */
    public function check(): ?string
    {
        $transport = $this->transport(self::CHECK_TIMEOUT);

        try {
            $this->open($transport);
        } catch (TransportExceptionInterface $exception) {
            Log::warning('Mail check failed', ['error' => class_basename($exception)]);

            return $this->openFailure($exception);
        } finally {
            $this->close($transport);
        }

        return null;
    }

    /**
     * Sends a test message to the user now, not through the queue, so the
     * page can say what went wrong. Null when it was sent, otherwise
     * CONNECT, SIGN_IN or ADDRESS.
     */
    public function sendTest(User $user): ?string
    {
        $locale = $user->resolvedLocale();
        $message = new MailMessage(
            'test',
            (string) $user->email,
            __('NexusDAV test message', [], $locale),
            __('This is a test message from NexusDAV at :url. Outbound email works.', ['url' => config('app.url')], $locale),
        );
        $transport = $this->transport();

        try {
            $this->open($transport);
        } catch (TransportExceptionInterface $exception) {
            $this->close($transport);
            Log::warning('Mail not sent', ['type' => $message->type, 'domain' => $message->domain(), 'error' => class_basename($exception)]);

            return $this->openFailure($exception);
        }

        try {
            $transport->send($message->toEmail($this->from()));
        } catch (TransportExceptionInterface $exception) {
            Log::warning('Mail not sent', ['type' => $message->type, 'domain' => $message->domain(), 'error' => class_basename($exception)]);

            return in_array($exception->getCode(), [530, 534, 535], true) ? self::SIGN_IN : self::ADDRESS;
        } finally {
            $this->close($transport);
        }

        Log::info('Mail sent', ['type' => $message->type, 'domain' => $message->domain()]);
        self::recordSent();

        return null;
    }

    /**
     * Kept in the cache, which the worker and the app share, for the
     * Dashboard's Email entry.
     */
    public static function recordSent(): void
    {
        Cache::forever(self::LAST_SENT, now()->getTimestamp());
    }

    public function lastSent(): ?CarbonImmutable
    {
        $time = Cache::get(self::LAST_SENT);

        return is_int($time) ? CarbonImmutable::createFromTimestamp($time) : null;
    }

    public function transport(?int $timeout = null): TransportInterface
    {
        $encryption = (string) config('nexusdav.mail.smtp.encryption', 'starttls');
        $username = (string) config('nexusdav.mail.smtp.username', '');

        return app(MailManager::class)->createSymfonyTransport([
            'transport' => 'smtp',
            'scheme' => $encryption === 'tls' ? 'smtps' : 'smtp',
            'host' => $this->host(),
            'port' => (int) config('nexusdav.mail.smtp.port', 587),
            'username' => $username !== '' ? $username : null,
            'password' => $username !== '' ? (string) config('nexusdav.mail.smtp.password', '') : null,
            'timeout' => $timeout ?? (int) config('nexusdav.mail.smtp.timeout', 15),
            'auto_tls' => $encryption === 'starttls',
            'require_tls' => $encryption === 'starttls',
        ]);
    }

    public function from(): Address
    {
        return new Address($this->fromAddress(), (string) config('nexusdav.mail.from.name', ''));
    }

    private function host(): string
    {
        return trim((string) config('nexusdav.mail.smtp.host', ''));
    }

    private function fromAddress(): string
    {
        return trim((string) config('nexusdav.mail.from.address', ''));
    }

    private function open(TransportInterface $transport): void
    {
        if ($transport instanceof SmtpTransport) {
            $transport->start();
        }
    }

    private function close(TransportInterface $transport): void
    {
        if ($transport instanceof SmtpTransport) {
            try {
                $transport->stop();
            } catch (TransportExceptionInterface) {
                // The connection is gone already.
            }
        }
    }

    private function openFailure(TransportExceptionInterface $exception): string
    {
        return str_starts_with($exception->getMessage(), 'Failed to authenticate') || in_array($exception->getCode(), [530, 534, 535], true)
            ? self::SIGN_IN
            : self::CONNECT;
    }
}

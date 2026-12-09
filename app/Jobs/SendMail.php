<?php

namespace App\Jobs;

use App\Exceptions\MailNotSentException;
use App\Services\Mail\MailMessage;
use App\Services\Mail\OutboundMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

/**
 * Sends one mail through OutboundMail, with the settings of the moment it
 * runs. A failure is tried again after 1, 5, 15 and 60 minutes, then the
 * job goes to failed_jobs. The log carries the type, the recipient's domain
 * and the exception class, never the address, the text or the server's
 * answer. The queued job is encrypted with APP_KEY, because the message
 * (address, subject, text, password link) is in it.
 */
class SendMail implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    public int $timeout = 60;

    public function __construct(public MailMessage $message) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 300, 900, 3600];
    }

    public function handle(OutboundMail $mail): void
    {
        $context = ['type' => $this->message->type, 'domain' => $this->message->domain()];

        if (! $mail->enabled()) {
            Log::info('Mail dropped: outbound email is off', $context);

            return;
        }

        try {
            $mail->send($this->message);
        } catch (TransportExceptionInterface $exception) {
            Log::warning('Mail not sent', $context + ['error' => class_basename($exception), 'attempt' => $this->attempts()]);

            throw new MailNotSentException(class_basename($exception));
        }

        Log::info('Mail sent', $context);
        OutboundMail::recordSent();
    }
}

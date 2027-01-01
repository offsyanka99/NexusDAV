<?php

namespace App\Services\Mail;

use App\Models\User;
use App\Services\Portal\Exceptions\NotSent;
use App\Services\Portal\StoredItem;
use Illuminate\Support\Facades\Log;

/**
 * A contact, a task or a note a user sends by email from the portal: the
 * item as stored, attached as a .vcf or .ics file, with an optional message
 * from the user. It goes out from the server's address, with the user's
 * email as Reply-To, in the user's language. At most PER_HOUR mails an hour
 * for one user, refused ones counted too; the log has the recipient's
 * domain only.
 */
class ItemMail
{
    public const TYPE = 'item';

    public const CONTACT = 'contact';

    public const TASK = 'task';

    public const NOTE = 'note';

    public const PER_HOUR = 20;

    public const MAX_BYTES = 10 * 1024 * 1024;

    public const MESSAGE_LENGTH = 2000;

    public function __construct(private OutboundMail $mail) {}

    public function enabled(): bool
    {
        return $this->mail->enabled();
    }

    /**
     * Queues the mail; a refusal throws NotSent.
     *
     * @param  self::CONTACT|self::TASK|self::NOTE  $kind
     *
     * @throws NotSent
     */
    public function send(User $user, string $kind, StoredItem $item, string $name, string $to, string $message = ''): void
    {
        $to = trim($to);

        if (! $this->enabled()) {
            throw new NotSent('Email is off on this server.');
        }

        if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            throw new NotSent('Enter a valid email address.');
        }

        if (strlen($item->data) > self::MAX_BYTES) {
            throw new NotSent('The item is larger than 10 MB, too large to send by email.');
        }

        $key = (string) $user->getKey();

        if (! MailLimits::allow(self::TYPE, $key, self::PER_HOUR)) {
            Log::notice('Mail not sent: hourly limit of items sent by email', [
                'type' => self::TYPE,
                'username' => $user->username,
                'over' => MailLimits::over(self::TYPE, $key, self::PER_HOUR),
            ]);

            throw new NotSent('You can send at most 20 items by email an hour. Try again later.');
        }

        $locale = $user->resolvedLocale();
        $replace = ['sender' => self::oneLine($user->getFilamentName()), 'name' => self::oneLine($name)];
        $subject = match ($kind) {
            self::CONTACT => __(':sender sent you the contact ":name"', $replace, $locale),
            self::TASK => __(':sender sent you the task ":name"', $replace, $locale),
            self::NOTE => __(':sender sent you the note ":name"', $replace, $locale),
        };
        $hint = match ($kind) {
            self::CONTACT => __('The contact is attached as a vCard file (.vcf). Open it to add it to your contacts.', [], $locale),
            self::TASK => __('The task is attached as an iCalendar file (.ics). Open it to add it to your tasks.', [], $locale),
            self::NOTE => __('The note is attached as an iCalendar file (.ics).', [], $locale),
        };
        $message = mb_substr(trim(str_replace("\r\n", "\n", mb_scrub($message, 'UTF-8'))), 0, self::MESSAGE_LENGTH);
        $replyTo = filter_var((string) $user->email, FILTER_VALIDATE_EMAIL) === false ? null : (string) $user->email;

        $mail = new MailMessage(self::TYPE, $to, $subject, implode("\n\n", array_filter([$subject.'.', $message, $hint], static fn (string $part): bool => $part !== '')), $replyTo);
        $mail->attachment = $item->data;
        $mail->attachmentName = self::fileName($name, $kind).($kind === self::CONTACT ? '.vcf' : '.ics');
        $mail->attachmentType = $kind === self::CONTACT ? 'text/vcard' : 'text/calendar';

        if (! $this->mail->queue($mail)) {
            throw new NotSent('Email is off on this server.');
        }
    }

    private static function oneLine(string $text): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', mb_scrub($text, 'UTF-8'))), 0, 200);
    }

    /**
     * The item's name as a file name: no path or reserved characters, at
     * most 80 characters; the kind when nothing is left.
     */
    private static function fileName(string $name, string $kind): string
    {
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F\/\\\\:*?"<>|]+/u', ' ', mb_scrub($name, 'UTF-8')));
        $name = trim(mb_substr((string) preg_replace('/\s+/u', ' ', $name), 0, 80), ' .');

        return $name !== '' ? $name : $kind;
    }
}

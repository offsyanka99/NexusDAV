<?php

namespace App\Services\Mail;

use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Header\Headers;
use Symfony\Component\Mime\Part\Multipart\AlternativePart;
use Symfony\Component\Mime\Part\TextPart;

/**
 * One mail, as the queue keeps it until the worker sends it. Plain text,
 * an HTML part when an email template filled it (PR 114), and for an
 * invitation (PR 98) an iCalendar part with its iTIP method beside it, or
 * one attached file (a contact, task or note sent from the portal).
 * `type` names the kind of mail for the log and Diagnostics, which show it
 * with the recipient's domain and never the address or the text.
 */
final class MailMessage
{
    // Not promoted, so a job queued before PR 114 still unserializes.
    public ?string $html = null;

    // The same for the attachment. Not sent with an invitation's iCalendar part.
    public ?string $attachment = null;

    public string $attachmentName = '';

    public string $attachmentType = 'application/octet-stream';

    public function __construct(
        public string $type,
        public string $to,
        public string $subject,
        public string $text,
        public ?string $replyTo = null,
        public ?string $calendar = null,
        public string $method = 'REQUEST',
    ) {}

    public function domain(): string
    {
        return self::domainOf($this->to);
    }

    public static function domainOf(string $address): string
    {
        $at = strrpos($address, '@');

        return $at === false ? '' : strtolower(substr($address, $at + 1));
    }

    public function toEmail(Address $from): Email
    {
        $email = (new Email)
            ->from($from)
            ->to($this->to)
            ->subject($this->subject)
            ->text($this->text);

        if ($this->replyTo !== null && $this->replyTo !== '') {
            $email->replyTo($this->replyTo);
        }

        if ($this->html !== null && $this->calendar === null) {
            $email->html($this->html);
        }

        if ($this->attachment !== null && $this->calendar === null) {
            $email->attach($this->attachment, $this->attachmentName, $this->attachmentType);
        }

        if ($this->calendar !== null) {
            // multipart/alternative with text/calendar; method=… is what
            // calendar clients and webmail read as an invitation.
            $calendar = new class($this->calendar, $this->method) extends TextPart
            {
                public function __construct(string $body, private string $method)
                {
                    parent::__construct($body, 'utf-8', 'calendar');
                }

                public function getPreparedHeaders(): Headers
                {
                    $headers = parent::getPreparedHeaders();
                    $headers->setHeaderParameter('Content-Type', 'method', $this->method);

                    return $headers;
                }
            };

            $email->setBody($this->html === null
                ? new AlternativePart(new TextPart($this->text), $calendar)
                : new AlternativePart(new TextPart($this->text), new TextPart($this->html, 'utf-8', 'html'), $calendar));
        }

        return $email;
    }
}

<?php

namespace App\Services\Mail;

use App\Models\AddressBook;
use App\Models\CalendarInstance;
use App\Models\User;
use App\Services\Dav\SharingService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The notice a user gets when a calendar or an address book is newly shared
 * with them (PR 97), from the portal or the admin panel. It is queued after
 * the share is saved, so mail off or a failed job never undoes the share.
 * A change of access or a removal sends nothing. At most PER_HOUR notices
 * an hour go out for one owner's collections; the rest are counted in the
 * log and not sent.
 */
class ShareMail
{
    public const TYPE = 'share';

    public const PER_HOUR = 50;

    public function __construct(private OutboundMail $mail, private MailTemplates $templates) {}

    public function enabled(): bool
    {
        return $this->mail->enabled();
    }

    public function shared(CalendarInstance|AddressBook $collection, User $sharee, int $access): bool
    {
        $principal = (string) $collection->getAttribute('principaluri');
        $owner = str_starts_with($principal, 'principals/')
            ? User::query()->where('username', substr($principal, strlen('principals/')))->first()
            : null;

        if (! $this->enabled() || ! $owner instanceof User || ! $sharee->is_active || $sharee->email === '') {
            return false;
        }

        $key = 'nexusdav-share-mail:'.$owner->getKey();

        if (RateLimiter::tooManyAttempts($key, self::PER_HOUR)) {
            RateLimiter::hit($key, 3600);
            Log::notice('Mail not sent: hourly limit of share notices', [
                'type' => self::TYPE,
                'username' => $owner->username,
                'over' => RateLimiter::attempts($key) - self::PER_HOUR,
            ]);

            return false;
        }

        RateLimiter::hit($key, 3600);

        $locale = $sharee->resolvedLocale();
        $name = trim((string) $collection->getAttribute('displayname'));
        $replace = [
            'owner' => $owner->display_name.' ('.$owner->username.')',
            'name' => $name !== '' ? $name : (string) $collection->getAttribute('uri'),
        ];
        $calendar = $collection instanceof CalendarInstance;
        $readOnly = $access !== SharingService::READ_WRITE;

        $sentence = match (true) {
            $calendar && $readOnly => __(':owner shared the calendar ":name" with you, read only.', $replace, $locale),
            $calendar => __(':owner shared the calendar ":name" with you, read and write.', $replace, $locale),
            $readOnly => __(':owner shared the address book ":name" with you, read only.', $replace, $locale),
            default => __(':owner shared the address book ":name" with you, read and write.', $replace, $locale),
        };

        $message = new MailMessage(
            self::TYPE,
            $sharee->email,
            $calendar
                ? __('A calendar was shared with you', [], $locale)
                : __('An address book was shared with you', [], $locale),
            $sentence."\n\n".($calendar
                ? __('The calendar shows up on your devices at their next sync.', [], $locale)
                : __('The address book shows up on your devices at their next sync.', [], $locale)),
        );

        return $this->mail->queue($this->templates->apply($message, MailTemplates::SHARE, $locale, $replace + [
            'kind' => MailTemplates::kindWord($calendar, $locale),
            'access' => MailTemplates::accessWord($readOnly, $locale),
        ]));
    }
}

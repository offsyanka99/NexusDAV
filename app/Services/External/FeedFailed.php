<?php

namespace App\Services\External;

use App\Services\Portal\Exceptions\PortalException;

/**
 * A feed that could not be fetched or read. The code is one of the fixed
 * reasons below (or "status NNN"), never what the remote server sent, so
 * it can be stored in external_calendars.last_error and logged.
 */
final class FeedFailed extends PortalException
{
    public const NOT_HTTPS = 'not https';

    public const PRIVATE_NETWORK = 'private network';

    public const INVALID_HOST = 'invalid host';

    public const UNRESOLVED = 'unresolved';

    public const UNREACHABLE = 'unreachable';

    public const TOO_LARGE = 'too large';

    public const NOT_CALENDAR = 'not a calendar';

    public const TOO_MANY_EVENTS = 'too many events';

    public const TOO_MANY_REDIRECTS = 'too many redirects';

    public const UNREADABLE_ADDRESS = 'address unreadable';

    public function __construct(public readonly string $reason)
    {
        parent::__construct('External calendar feed failed: '.$reason);
    }

    public static function status(int $status): self
    {
        return new self('status '.$status);
    }

    public function title(): string
    {
        return __('The feed could not be fetched');
    }

    public function body(): string
    {
        return self::describe($this->reason);
    }

    /**
     * The reason in the user's language.
     */
    public static function describe(string $reason): string
    {
        if (preg_match('/^status (\d{3})$/', $reason, $match) === 1) {
            return __('The server answered with status :status.', ['status' => $match[1]]);
        }

        return match ($reason) {
            self::NOT_HTTPS => __('The address is not an https or webcal URL.'),
            self::PRIVATE_NETWORK => __('The address is on a private or reserved network.'),
            self::INVALID_HOST => __('The address has an invalid host name.'),
            self::UNRESOLVED => __('The host name does not resolve.'),
            self::UNREACHABLE => __('The server could not be reached.'),
            self::TOO_LARGE => __('The feed is larger than :size MB.', ['size' => intdiv(FeedFetcher::MAX_BYTES, 1048576)]),
            self::NOT_CALENDAR => __('The address does not return an iCalendar feed.'),
            self::TOO_MANY_EVENTS => __('The feed has more than :count events.', ['count' => FeedEvents::MAX_EVENTS]),
            self::TOO_MANY_REDIRECTS => __('The address redirects too many times.'),
            self::UNREADABLE_ADDRESS => __('The address can no longer be read because the app key changed. Enter it again.'),
            default => __('The feed could not be fetched'),
        };
    }
}

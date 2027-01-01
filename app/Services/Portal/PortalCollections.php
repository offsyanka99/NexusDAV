<?php

namespace App\Services\Portal;

use App\Models\User;
use App\Services\Dav\AddressBookBackend;
use App\Services\Dav\CalendarBackend;
use App\Services\Portal\Exceptions\NotFound;
use App\Support\Principals;
use Illuminate\Support\Facades\DB;
use Sabre\CalDAV\Xml\Property\SupportedCalendarComponentSet;
use Sabre\CardDAV\Plugin as CardDavPlugin;

/**
 * The calendars and address books a user sees in the portal, read through
 * the same backends as DAV: owned ones and received shares, with Sharing off
 * leaving the shares out, and the Tasks and Notes switches applied to each
 * calendar's components. CalDAV or CardDAV off hides that type.
 *
 * Every lookup by id checks the user again (Decision 10): another user's id
 * and a missing id are both NotFound.
 */
final class PortalCollections
{
    /**
     * The calendar info key a holiday calendar carries.
     */
    public const HOLIDAY = CalendarBackend::HOLIDAY;

    public const BIRTHDAY = CalendarBackend::BIRTHDAY;

    public const EXTERNAL = CalendarBackend::EXTERNAL;

    private const COMPONENTS = '{urn:ietf:params:xml:ns:caldav}supported-calendar-component-set';

    private const TIMEZONE = '{urn:ietf:params:xml:ns:caldav}calendar-timezone';

    /**
     * @return list<CollectionRef>
     */
    public function calendars(User $user): array
    {
        if (! $this->enabled('caldav')) {
            return [];
        }

        $refs = [];

        $infos = app(CalendarBackend::class)->getCalendarsForUser($user->principal_uri);
        $owners = $this->owners(
            array_map(static fn (array $info): int => (int) $info['id'][0], array_filter($infos, static fn (array $info): bool => (int) ($info['share-access'] ?? CollectionRef::OWNER) !== CollectionRef::OWNER)),
            true,
        );

        foreach ($infos as $info) {
            $components = $info[self::COMPONENTS] ?? null;
            $access = (int) ($info['share-access'] ?? CollectionRef::OWNER);
            $holiday = ($info[self::HOLIDAY] ?? false) === true;
            $birthday = ($info[self::BIRTHDAY] ?? false) === true;
            $external = ($info[self::EXTERNAL] ?? false) === true;

            $refs[] = new CollectionRef(
                type: CollectionRef::CALENDAR,
                id: (int) $info['id'][0],
                instanceId: (int) $info['id'][1],
                principalUri: $user->principal_uri,
                uri: (string) $info['uri'],
                name: $this->text($info['{DAV:}displayname'] ?? null) ?? (string) $info['uri'],
                color: $this->text($info['{http://apple.com/ns/ical/}calendar-color'] ?? null),
                description: $this->text($info['{urn:ietf:params:xml:ns:caldav}calendar-description'] ?? null),
                components: $components instanceof SupportedCalendarComponentSet
                    ? array_values(array_filter($components->getValue(), 'is_string'))
                    : ['VEVENT'],
                access: $access,
                holiday: $holiday,
                readOnlyReasons: self::reasons($access, $holiday, $birthday, $external),
                ownerName: $access === CollectionRef::OWNER ? null : ($owners[(int) $info['id'][0]] ?? null),
                birthday: $birthday,
                timezone: self::timezone($info[self::TIMEZONE] ?? null),
                external: $external,
            );
        }

        return $refs;
    }

    /**
     * The TZID of a calendar-timezone VCALENDAR, when PHP knows the zone.
     */
    public static function timezone(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/^TZID:([^\r\n]+)/m', $value, $match) !== 1) {
            return null;
        }

        $tzid = trim($match[1]);

        return in_array($tzid, timezone_identifiers_list(), true) ? $tzid : null;
    }

    /**
     * @return list<CollectionRef>
     */
    public function addressBooks(User $user): array
    {
        if (! $this->enabled('carddav')) {
            return [];
        }

        $refs = [];

        $infos = app(AddressBookBackend::class)->getAddressBooksForUser($user->principal_uri);
        $owners = $this->owners(
            array_map(static fn (array $info): int => (int) $info['id'], array_filter($infos, static fn (array $info): bool => (int) ($info['share-access'] ?? CollectionRef::OWNER) !== CollectionRef::OWNER)),
            false,
        );

        foreach ($infos as $info) {
            $access = (int) ($info['share-access'] ?? CollectionRef::OWNER);

            $refs[] = new CollectionRef(
                type: CollectionRef::ADDRESS_BOOK,
                id: (int) $info['id'],
                instanceId: isset($info['share-instance-id']) ? (int) $info['share-instance-id'] : null,
                principalUri: $user->principal_uri,
                uri: (string) $info['uri'],
                name: $this->text($info['{DAV:}displayname'] ?? null) ?? (string) $info['uri'],
                color: null,
                description: $this->text($info['{'.CardDavPlugin::NS_CARDDAV.'}addressbook-description'] ?? null),
                components: [],
                access: $access,
                holiday: false,
                readOnlyReasons: self::reasons($access, false),
                ownerName: $access === CollectionRef::OWNER ? null : ($owners[(int) $info['id']] ?? null),
            );
        }

        return $refs;
    }

    /**
     * @return list<CollectionRef>
     */
    public function all(User $user): array
    {
        return [...$this->calendars($user), ...$this->addressBooks($user)];
    }

    /**
     * The user's calendar or address book with this id, read again now.
     */
    public function find(User $user, string $type, int $id): CollectionRef
    {
        $refs = match ($type) {
            CollectionRef::CALENDAR => $this->calendars($user),
            CollectionRef::ADDRESS_BOOK => $this->addressBooks($user),
            default => [],
        };

        foreach ($refs as $ref) {
            if ($ref->id === $id) {
                return $ref;
            }
        }

        throw new NotFound;
    }

    /**
     * Why the user may not change the collection; empty when they may. The
     * one rule every store and page follows. A switched-off component is not
     * a reason: a calendar always takes events, and the stores refuse a task
     * or note the calendar does not take.
     *
     * @return list<string>
     */
    public function readOnlyReasons(CollectionRef $ref): array
    {
        return self::reasons($ref->access, $ref->holiday, $ref->birthday, $ref->external);
    }

    /**
     * @return list<string>
     */
    private static function reasons(int $access, bool $holiday, bool $birthday = false, bool $external = false): array
    {
        $reasons = [];

        // Only the owner and a read-write share may write; any other value
        // (sabre's 0 or 4, or a read share) is read-only.
        if ($access !== CollectionRef::OWNER && $access !== CollectionRef::READ_WRITE) {
            $reasons[] = CollectionRef::REASON_READ_ONLY_SHARE;
        }

        if ($holiday) {
            $reasons[] = CollectionRef::REASON_HOLIDAY;
        }

        if ($birthday) {
            $reasons[] = CollectionRef::REASON_BIRTHDAY;
        }

        if ($external) {
            $reasons[] = CollectionRef::REASON_EXTERNAL;
        }

        return $reasons;
    }

    /**
     * The owners of shared collections: the display name (else the username)
     * of each collection's owner, by the collection's id.
     *
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    private function owners(array $ids, bool $calendars): array
    {
        if ($ids === []) {
            return [];
        }

        $principals = $calendars
            ? DB::table('calendarinstances')->whereIn('calendarid', $ids)->where('access', CollectionRef::OWNER)->pluck('principaluri', 'calendarid')
            : DB::table('addressbooks')->whereIn('id', $ids)->pluck('principaluri', 'id');
        $names = User::query()
            ->whereIn('username', $principals->map(static fn (mixed $principal): string => Principals::username((string) $principal) ?? '')->unique()->values()->all())
            ->get(['username', 'display_name'])
            ->mapWithKeys(static fn (User $owner): array => [$owner->username => filled($owner->display_name) ? $owner->display_name : $owner->username]);
        $owners = [];

        foreach ($principals as $id => $principal) {
            $username = Principals::username((string) $principal) ?? '';
            $owners[(int) $id] = (string) ($names[$username] ?? $username);
        }

        return $owners;
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private function enabled(string $feature): bool
    {
        return filter_var(config('nexusdav.features.'.$feature, true), FILTER_VALIDATE_BOOLEAN);
    }
}

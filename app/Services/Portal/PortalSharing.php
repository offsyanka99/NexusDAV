<?php

namespace App\Services\Portal;

use App\Models\AddressBook;
use App\Models\AddressBookInstance;
use App\Models\CalendarInstance;
use App\Models\User;
use App\Services\Dav\SharingService;
use App\Services\Mail\ShareMail;
use App\Services\Portal\Exceptions\InvalidItem;
use App\Services\Portal\Exceptions\NotFound;
use App\Services\Portal\Exceptions\TooManySearches;
use App\Support\Principals;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;

/**
 * Sharing in the portal (PR 54; address books reuse it in PR 58). Every call
 * looks the collection up again for the signed-in user (Decision 10): only
 * its owner may share it, and only a sharee may leave it. The writes go
 * through SharingService, with the same rules as the admin panel: read only
 * or read and write, never with the owner, a holiday calendar read only.
 * Nothing here runs while Sharing is off.
 */
final class PortalSharing
{
    public const SEARCH_MIN = 2;

    public const SEARCH_LIMIT = 10;

    /**
     * Searches a user may make a minute.
     */
    public const SEARCHES_PER_MINUTE = 30;

    /**
     * People added in one Share action.
     */
    public const SHARE_LIMIT = 20;

    /**
     * How long the people a search offered can be added (review, issue 1).
     */
    private const OFFER_SECONDS = 1800;

    public function __construct(
        private PortalCollections $collections,
        private SharingService $sharing,
        private ShareMail $shareMail,
    ) {}

    /**
     * How a person is named in the Share dialog.
     */
    public static function label(User $user): string
    {
        return $user->display_name.' ('.$user->username.')';
    }

    public static function enabled(): bool
    {
        return (bool) config('nexusdav.features.sharing', true);
    }

    /**
     * Active users found by display name, username or email (Decision 4),
     * from SEARCH_MIN characters, at most SEARCH_LIMIT, never the user
     * themself nor someone the collection is already shared with.
     *
     * @return Collection<int, User>
     */
    public function search(User $user, string $type, int $id, string $term): Collection
    {
        $owned = $this->owned($user, $type, $id);
        $taken = array_map(static fn (array $share): int => (int) $share['user']->getKey(), $this->shares($owned));

        return $this->findUsers($user, $type.':'.$id, $taken, $term);
    }

    /**
     * The search of every Share dialog, for what $scope names (a collection,
     * or a file in FileShares), leaving out the people in $taken.
     *
     * @param  list<int>  $taken
     * @return Collection<int, User>
     */
    public function findUsers(User $user, string $scope, array $taken, string $term): Collection
    {
        $term = trim($term);

        if (mb_strlen($term) < self::SEARCH_MIN) {
            return new Collection;
        }

        $this->throttle($user);
        $needle = mb_strtolower($term);
        $found = new Collection;

        // Compared in PHP: SQLite's lower() and LIKE fold ASCII only, and a
        // display name may be Cyrillic.
        foreach (User::query()->where('is_active', true)->whereKeyNot([$user->getKey(), ...$taken])->orderBy('display_name')->orderBy('username')->lazy(500) as $candidate) {
            foreach ([$candidate->display_name, $candidate->username, $candidate->email] as $value) {
                if (str_contains(mb_strtolower($value), $needle)) {
                    $found->push($candidate);

                    break;
                }
            }

            if ($found->count() >= self::SEARCH_LIMIT) {
                break;
            }
        }

        $offerKey = $this->offerKey($user, $scope);
        $offered = Cache::get($offerKey, []);
        $ids = [...(is_array($offered) ? $offered : []), ...$found->map(static fn (User $found): int => (int) $found->getKey())->all()];
        Cache::put($offerKey, array_values(array_unique(array_slice($ids, -200))), self::OFFER_SECONDS);

        return $found;
    }

    /**
     * The people a search of this user offered for this collection lately:
     * the only ones the Share field names and share() adds. An id the
     * browser sends without a search is neither named nor shared with.
     *
     * @param  list<int>  $userIds
     * @return Collection<int, User>
     */
    public function offered(User $user, string $type, int $id, array $userIds): Collection
    {
        return $this->offeredUsers($user, $type.':'.$id, $userIds);
    }

    /**
     * @param  list<int>  $userIds
     * @return Collection<int, User>
     */
    public function offeredUsers(User $user, string $scope, array $userIds): Collection
    {
        $offered = Cache::get($this->offerKey($user, $scope), []);
        $allowed = array_values(array_intersect(array_map('intval', $userIds), is_array($offered) ? array_map('intval', $offered) : []));

        return $allowed === [] ? new Collection : User::query()->whereKey($allowed)->where('is_active', true)->get();
    }

    /**
     * The people the user's collection is shared with, oldest share first.
     *
     * @return list<array{user: User, access: int}>
     */
    public function sharees(User $user, string $type, int $id): array
    {
        return $this->shares($this->owned($user, $type, $id));
    }

    /**
     * @param  list<int>  $userIds
     */
    public function share(User $user, string $type, int $id, array $userIds, int $access): int
    {
        $owned = $this->owned($user, $type, $id);
        $userIds = array_values(array_unique(array_map('intval', $userIds)));

        if (count($userIds) > self::SHARE_LIMIT) {
            throw new InvalidItem('Add at most 20 people at a time.');
        }

        $this->throttle($user);
        $sharees = $this->offered($user, $type, $id, $userIds)->keyBy(static fn (User $sharee): int => (int) $sharee->getKey());

        // Checked before the first share, so a refused id adds no one.
        foreach ($userIds as $userId) {
            if (! $sharees->has($userId)) {
                throw new InvalidItem('That user cannot be chosen.');
            }

            $this->sharee($user, $userId);
        }

        $count = 0;

        foreach ($userIds as $userId) {
            $sharee = $sharees->get($userId);

            if ($this->accessOf($owned, $sharee) !== null) {
                continue;
            }

            $this->call(fn () => $this->sharing->share($owned, $sharee, $access));
            $this->shareMail->shared($owned, $sharee, $access);
            $count++;
        }

        return $count;
    }

    public function changeAccess(User $user, string $type, int $id, int $userId, int $access): void
    {
        $owned = $this->owned($user, $type, $id);
        $this->call(fn () => $this->sharing->changeAccess($owned, $this->sharee($user, $userId, false), $access));
    }

    public function unshare(User $user, string $type, int $id, int $userId): void
    {
        $owned = $this->owned($user, $type, $id);

        if (! $this->sharing->unshare($owned, $this->sharee($user, $userId, false))) {
            throw new NotFound;
        }
    }

    /**
     * Removes the user's own share of someone else's collection, as when a
     * client deletes it. The owner's data and the other shares stay.
     */
    public function leave(User $user, string $type, int $id): void
    {
        $ref = $this->find($user, $type, $id);

        if ($ref->isOwner()) {
            throw new NotFound;
        }

        $owner = $this->ownerCollection($ref);

        if ($owner === null || ! $this->sharing->unshare($owner, $user)) {
            throw new NotFound;
        }
    }

    /**
     * The owner's calendar instance or address book, for SharingService.
     */
    public function owned(User $user, string $type, int $id): CalendarInstance|AddressBook
    {
        $ref = $this->find($user, $type, $id);

        if (! $ref->isOwner()) {
            throw new NotFound;
        }

        return $this->ownerCollection($ref) ?? throw new NotFound;
    }

    private function find(User $user, string $type, int $id): CollectionRef
    {
        if (! self::enabled()) {
            throw new NotFound;
        }

        return $this->collections->find($user, $type, $id);
    }

    private function ownerCollection(CollectionRef $ref): CalendarInstance|AddressBook|null
    {
        if ($ref->isCalendar()) {
            return CalendarInstance::query()->where('calendarid', $ref->id)->where('access', CalendarInstance::OWNER)->first();
        }

        return AddressBook::query()->find($ref->id);
    }

    /**
     * @return list<array{user: User, access: int}>
     */
    private function shares(CalendarInstance|AddressBook $owned): array
    {
        $shares = $this->sharing->sharees($owned);
        $users = User::query()
            ->whereIn('username', $shares->map(static fn (CalendarInstance|AddressBookInstance $share): string => Principals::username((string) $share->principaluri) ?? '')->all())
            ->get()
            ->keyBy('username');
        $list = [];

        foreach ($shares as $share) {
            $sharee = $users->get(Principals::username((string) $share->principaluri) ?? '');

            if ($sharee instanceof User) {
                $list[] = ['user' => $sharee, 'access' => (int) $share->getAttribute('access')];
            }
        }

        return $list;
    }

    private function accessOf(CalendarInstance|AddressBook $owned, User $sharee): ?int
    {
        foreach ($this->shares($owned) as $share) {
            if ($share['user']->is($sharee)) {
                return $share['access'];
            }
        }

        return null;
    }

    /**
     * Searches and Share actions count toward one limit per user.
     */
    public function throttle(User $user): void
    {
        $key = 'portal-share-search:'.$user->getKey();

        if (RateLimiter::tooManyAttempts($key, self::SEARCHES_PER_MINUTE)) {
            throw new TooManySearches;
        }

        RateLimiter::hit($key, 60);
    }

    private function offerKey(User $user, string $scope): string
    {
        return 'portal-share-offered:'.$user->getKey().':'.$scope;
    }

    /**
     * A new sharee must be active; an existing one may have been disabled
     * since, and can still be changed or removed.
     */
    private function sharee(User $user, int $userId, bool $mustBeActive = true): User
    {
        $sharee = User::query()->find($userId);

        if (! $sharee instanceof User || $sharee->is($user) || ($mustBeActive && ! $sharee->is_active)) {
            throw new InvalidItem('That user cannot be chosen.');
        }

        return $sharee;
    }

    /**
     * SharingService's refusals as the portal's InvalidItem.
     */
    private function call(callable $write): void
    {
        try {
            $write();
        } catch (InvalidArgumentException $exception) {
            throw new InvalidItem($exception->getMessage());
        }
    }
}

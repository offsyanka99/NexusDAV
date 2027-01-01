<?php

namespace App\Services\Portal;

use App\Models\FileShare;
use App\Models\User;
use App\Services\Dav\DavServerFactory;
use App\Services\Dav\PathTree;
use App\Services\Dav\SharingService;
use App\Services\Mail\ShareMail;
use App\Services\Portal\Exceptions\InvalidItem;
use App\Services\Portal\Exceptions\NotFound;
use App\Services\Portal\Exceptions\PortalException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Normalizer;

/**
 * Files and folders a user shares with other users in the portal. Only the
 * owner shares, from their own home; a sharee opens the share in the portal
 * only (Shared with me), never through WebDAV or an agent. Every call looks
 * the share up again for the signed-in user: a share that is not theirs is
 * NotFound, like one that does not exist.
 *
 * A file is shared read only. A folder is read only or read and write:
 * then the sharee may upload, make folders, rename and delete inside it,
 * but not the folder itself. Their writes are the owner's, through
 * FileStore: the owner's quota, locks, Trash and WebDAV-Push.
 *
 * A share keeps the path in the owner's home and follows a rename or a
 * move of the entry or a folder above it (moved()); it goes when the entry
 * is deleted (deleted()), from the portal, an agent or a WebDAV client.
 */
final class FileShares
{
    public function __construct(
        private FileHomePaths $paths,
        private FileStore $files,
        private PortalSharing $sharing,
        private ShareMail $shareMail,
    ) {}

    public static function enabled(): bool
    {
        return PortalSharing::enabled() && filter_var(config('nexusdav.features.files', false), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * The access a file or a folder may be shared with.
     *
     * @return list<int>
     */
    public static function accessLevels(bool $folder): array
    {
        return $folder ? [SharingService::READ, SharingService::READ_WRITE] : [SharingService::READ];
    }

    /**
     * The people the owner's entry is shared with, oldest share first.
     *
     * @return list<array{user: User, access: int}>
     */
    public function sharees(User $owner, string $path): array
    {
        $entry = $this->owned($owner, $path);
        $list = [];

        foreach ($this->rows($owner, $entry['relative'])->with('sharee')->orderBy('id')->get() as $share) {
            if ($share->sharee instanceof User) {
                $list[] = ['user' => $share->sharee, 'access' => $share->access];
            }
        }

        return $list;
    }

    /**
     * Active users for the Share dialog, as PortalSharing finds them for a
     * calendar, without the owner and the people it is shared with.
     *
     * @return Collection<int, User>
     */
    public function search(User $owner, string $path, string $term): Collection
    {
        $entry = $this->owned($owner, $path);
        $taken = array_map('intval', $this->rows($owner, $entry['relative'])->pluck('sharee_id')->all());

        return $this->sharing->findUsers($owner, self::scope($entry['relative']), $taken, $term);
    }

    /**
     * @param  list<int>  $userIds
     * @return Collection<int, User>
     */
    public function offered(User $owner, string $path, array $userIds): Collection
    {
        $entry = $this->owned($owner, $path);

        return $this->sharing->offeredUsers($owner, self::scope($entry['relative']), $userIds);
    }

    /**
     * Shares the entry with the people a search offered. Returns how many
     * were added; someone it is shared with already is left as is.
     *
     * @param  list<int>  $userIds
     */
    public function share(User $owner, string $path, array $userIds, int $access): int
    {
        $entry = $this->owned($owner, $path);
        $userIds = array_values(array_unique(array_map('intval', $userIds)));

        if (count($userIds) > PortalSharing::SHARE_LIMIT) {
            throw new InvalidItem('Add at most 20 people at a time.');
        }

        $this->checkAccess($entry['folder'], $access);
        $this->sharing->throttle($owner);
        $sharees = $this->sharing->offeredUsers($owner, self::scope($entry['relative']), $userIds)
            ->keyBy(static fn (User $sharee): int => (int) $sharee->getKey());

        // Checked before the first share, so a refused id adds no one.
        foreach ($userIds as $userId) {
            $sharee = $sharees->get($userId);

            if (! $sharee instanceof User || $sharee->is($owner)) {
                throw new InvalidItem('That user cannot be chosen.');
            }
        }

        $taken = array_map('intval', $this->rows($owner, $entry['relative'])->pluck('sharee_id')->all());
        $count = 0;

        foreach ($userIds as $userId) {
            if (in_array($userId, $taken, true)) {
                continue;
            }

            try {
                FileShare::query()->create([
                    'owner_id' => (int) $owner->getKey(),
                    'sharee_id' => $userId,
                    'path' => $entry['relative'],
                    'access' => $access,
                ]);
            } catch (UniqueConstraintViolationException) {
                continue; // Shared by another request meanwhile.
            }

            $this->shareMail->fileShared($owner, $sharees->get($userId), basename($entry['relative']), $entry['folder'], $access);
            $count++;
        }

        return $count;
    }

    public function changeAccess(User $owner, string $path, int $userId, int $access): void
    {
        $entry = $this->owned($owner, $path);
        $this->checkAccess($entry['folder'], $access);
        $share = $this->rows($owner, $entry['relative'])->where('sharee_id', $userId)->first() ?? throw new NotFound;
        $share->update(['access' => $access]);
    }

    public function unshare(User $owner, string $path, int $userId): void
    {
        $entry = $this->owned($owner, $path);

        if ($this->rows($owner, $entry['relative'])->where('sharee_id', $userId)->delete() === 0) {
            throw new NotFound;
        }
    }

    /**
     * How many people the owner's entry is shared with; 0 while sharing is off.
     */
    public function count(User $owner, string $path): int
    {
        if (! self::enabled()) {
            return 0;
        }

        return $this->rows($owner, $path)->count();
    }

    /**
     * The shares the user received whose file or folder is still there,
     * oldest first.
     *
     * @return list<array{share: FileShare, owner: User, entry: FileEntry}>
     */
    public function received(User $user): array
    {
        if (! self::enabled()) {
            return [];
        }

        $list = [];

        foreach (FileShare::query()->where('sharee_id', $user->getKey())->with('owner')->orderBy('id')->get() as $share) {
            $owner = $share->owner;

            if (! $owner instanceof User) {
                continue;
            }

            try {
                $entry = $this->files->entryAt($owner, $share->path);
            } catch (PortalException) {
                continue;
            }

            if ($entry->path === '') {
                continue;
            }

            $list[] = ['share' => $share, 'owner' => $owner, 'entry' => $entry];
        }

        return $list;
    }

    /**
     * A share the user received, or NotFound.
     */
    public function find(User $user, int $shareId): FileShare
    {
        if (! self::enabled()) {
            throw new NotFound;
        }

        $share = FileShare::query()->whereKey($shareId)->where('sharee_id', $user->getKey())->with('owner')->first();

        if (! $share instanceof FileShare || ! $share->owner instanceof User) {
            throw new NotFound;
        }

        return $share;
    }

    /**
     * The owner and the path in the owner's home for $path inside a share
     * the user received ("" is the shared entry itself). A path that tries
     * to leave the share is NotFound; a write to a read-only share is
     * refused.
     *
     * @return array{owner: User, path: string, root: string, share: FileShare}
     */
    public function resolve(User $user, int $shareId, string $path, bool $write): array
    {
        $share = $this->find($user, $shareId);
        $segments = $this->paths->segments($path);

        if ($write && $share->access !== SharingService::READ_WRITE) {
            throw new InvalidItem('The folder is shared with you read only.');
        }

        /** @var User $owner */
        $owner = $share->owner;

        if ($segments !== [] && ! is_dir($this->paths->existing($owner, $share->path)['absolute'])) {
            throw new NotFound;
        }

        return [
            'owner' => $owner,
            'path' => $segments === [] ? $share->path : $this->paths->join($share->path, implode('/', $segments)),
            'root' => $share->path,
            'share' => $share,
        ];
    }

    /**
     * The path inside the share of a path in the owner's home.
     */
    public static function inside(string $root, string $path): string
    {
        return $path === $root ? '' : substr($path, strlen($root) + 1);
    }

    /**
     * Removes the user's own share; the owner's file or folder stays.
     */
    public function leave(User $user, int $shareId): void
    {
        $this->find($user, $shareId)->delete();
    }

    /**
     * The shares of an entry and everything in it follow a rename or a move
     * in the owner's home. Shares still stored for the new path, whose
     * entry went some way these hooks did not see, are dropped first.
     */
    public function moved(User $owner, string $from, string $to): void
    {
        if ($from === '' || $to === '' || $from === $to) {
            return;
        }

        DB::transaction(function () use ($owner, $from, $to): void {
            $this->deleted($owner, $to);

            foreach (FileShare::query()->whereKey($this->treeIds($owner, $from))->get() as $share) {
                $share->path = $to.substr($share->path, strlen($from));
                $share->save();
            }
        });
    }

    /**
     * The shares of a deleted entry and of everything in it go; "" is the
     * whole home.
     */
    public function deleted(User $owner, string $path): void
    {
        $query = FileShare::query()->where('owner_id', $owner->getKey());

        if ($path !== '') {
            $query->whereKey($this->treeIds($owner, $path));
        }

        $query->delete();
    }

    /**
     * A WebDAV MOVE (sabre's afterMove), with paths such as files/ada/Photos.
     */
    public function davMoved(string $from, string $to): void
    {
        $source = self::davEntry($from);
        $target = self::davEntry($to);

        if ($source === null) {
            return;
        }

        $owner = User::query()->where('username', $source[0])->first();

        if (! $owner instanceof User) {
            return;
        }

        if ($target === null || $target[0] !== $source[0]) {
            $this->deleted($owner, $source[1]);

            return;
        }

        $this->moved($owner, $source[1], $target[1]);
    }

    /**
     * A WebDAV DELETE, or a destination a MOVE replaced (sabre's afterUnbind).
     */
    public function davDeleted(string $path): void
    {
        $entry = self::davEntry($path);
        $owner = $entry === null ? null : User::query()->where('username', $entry[0])->first();

        if ($owner instanceof User) {
            $this->deleted($owner, $entry[1]);
        }
    }

    /**
     * The username and the path in the home of a DAV path under files/;
     * null for any other path.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function davEntry(string $path): ?array
    {
        $path = trim($path, '/');

        if (! DavServerFactory::underFiles($path) || $path === 'files') {
            return null;
        }

        [$username, $relative] = explode('/', substr($path, strlen('files/')), 2) + [1 => ''];
        $normal = Normalizer::normalize($relative, Normalizer::FORM_C);

        return [$username, is_string($normal) ? $normal : $relative];
    }

    /**
     * An entry of the owner's home other than the home itself.
     *
     * @return array{relative: string, folder: bool}
     */
    private function owned(User $owner, string $path): array
    {
        if (! self::enabled()) {
            throw new NotFound;
        }

        $entry = $this->paths->existingChild($owner, $path);

        return ['relative' => $entry['relative'], 'folder' => is_dir($entry['absolute'])];
    }

    /**
     * @return Builder<FileShare>
     */
    private function rows(User $owner, string $path): Builder
    {
        return FileShare::query()->where('owner_id', $owner->getKey())->where('path_hash', FileShare::hashPath($path));
    }

    /**
     * @return list<int>
     */
    private function treeIds(User $owner, string $path): array
    {
        return PathTree::ids(DB::table('file_shares')->where('owner_id', $owner->getKey()), 'path', $path);
    }

    private function checkAccess(bool $folder, int $access): void
    {
        if (! in_array($access, [SharingService::READ, SharingService::READ_WRITE], true)) {
            throw new InvalidItem('Choose read only or read and write.');
        }

        if (! in_array($access, self::accessLevels($folder), true)) {
            throw new InvalidItem('A file is shared read only.');
        }
    }

    private static function scope(string $path): string
    {
        return 'file:'.hash('sha256', $path);
    }
}

<?php

namespace App\Services;

use App\Models\User;
use App\Services\Dav\FileStorage;
use App\Services\Dav\FileTrash;
use App\Services\Dav\StorageCounting;
use Illuminate\Support\Facades\Log;
use Sabre\DAV\Exception\InsufficientStorage;

/**
 * A user's storage quota for Files (users.quota_bytes; null or 0 is no
 * limit). The use is the user's row in file_usage (FileUsage): the files of
 * the home and of the Trash, both inside the quota (PR 122). A write
 * reserves its bytes in one statement before a byte is written, so two
 * writes at the same moment cannot both take the last room, and gives back
 * what it did not use. When the room is missing, the oldest Trash entries
 * are deleted until the write fits; when even an empty Trash would not be
 * enough, it is refused with 507. A change that shrinks the use is always
 * made.
 *
 * Before the user's first whole count, one is made in the request; when it
 * does not finish in time the write is refused with 507 and Retry-After
 * (StorageCounting) and the worker goes on counting.
 */
class FileQuota
{
    public const FULL = 'Your storage quota is full.';

    public function __construct(private FileUsage $usage) {}

    public static function limit(User $user): ?int
    {
        $quota = $user->quota_bytes;

        return is_int($quota) && $quota > 0 ? $quota : null;
    }

    /**
     * Refuses $incoming more bytes for the user before a portal upload or
     * copy starts. The Trash is left out: it makes room when the write is
     * made (reserve()).
     */
    public function ensureRoom(User $user, int $incoming): void
    {
        $limit = self::limit($user);

        if ($limit === null || $incoming <= 0) {
            return;
        }

        if ($this->counted($user)['bytes'] + $incoming > $limit) {
            throw new InsufficientStorage(self::FULL);
        }
    }

    /**
     * Adds a change to the user's use before it is made on disk. One that
     * grows the files of the home, or the home and the Trash together, is
     * checked against the quota; a restore from the Trash (bytes moved out
     * of the Trash) is checked but deletes no Trash entry.
     */
    public function reserve(string $username, int $bytes, int $files = 0, int $trashBytes = 0, int $trashFiles = 0): void
    {
        $user = $bytes !== 0 || $files !== 0 || $trashBytes !== 0 || $trashFiles !== 0 ? self::user($username) : null;

        if ($user === null) {
            return;
        }

        $limit = self::limit($user);
        $growth = $bytes + $trashBytes;

        if ($limit === null || ($bytes <= 0 && $growth <= 0)) {
            $this->usage->changeUser($user, $bytes, $files, $trashBytes, $trashFiles);

            return;
        }

        $counted = $this->counted($user);
        $attempt = fn (): bool => $this->usage->changeUser($user, $bytes, $files, $trashBytes, $trashFiles, $limit);

        if ($attempt()) {
            return;
        }

        // Only when an empty Trash would make room: otherwise nothing is deleted for a write that is refused anyway.
        if ($growth > 0 && $limit >= $counted['bytes'] + $growth && $this->makeRoom($user, $attempt)) {
            return;
        }

        throw new InsufficientStorage(self::FULL);
    }

    /**
     * Adds a change that is made already, or gives back a reservation that
     * was not used; never refused.
     */
    public function record(string $username, int $bytes, int $files, int $trashBytes = 0, int $trashFiles = 0): void
    {
        $user = $bytes !== 0 || $files !== 0 || $trashBytes !== 0 || $trashFiles !== 0 ? self::user($username) : null;

        if ($user !== null) {
            $this->usage->changeUser($user, $bytes, $files, $trashBytes, $trashFiles);
        }
    }

    /**
     * Used and available bytes for a WebDAV client (quota-used-bytes,
     * quota-available-bytes), the Trash included; null without a quota or
     * before the first count.
     *
     * @return array{0: int, 1: int}|null
     */
    public function davInfo(string $username, ?int $volumeFree): ?array
    {
        $user = self::user($username);
        $limit = $user === null ? null : self::limit($user);

        if ($user === null || $limit === null) {
            return null;
        }

        $counted = $this->usage->countedForUser($user);

        if ($counted === null) {
            return null;
        }

        $used = $counted['bytes'] + $counted['trash_bytes'];
        $available = max(0, $limit - $used);

        return [$used, $volumeFree === null ? $available : min($available, $volumeFree)];
    }

    /**
     * The user's counted use. Without a whole count one is made now within
     * the user budget; when it does not finish, StorageCounting while the
     * worker goes on.
     *
     * @return array{bytes: int, files: int, trash_bytes: int, trash_files: int, counted_at: int, complete: bool}
     */
    private function counted(User $user): array
    {
        $counted = $this->usage->countedForUser($user);

        if ($counted !== null) {
            return $counted;
        }

        $this->usage->settleUser($user);

        if (! $this->usage->isCountingUser($user)) {
            $counted = $this->usage->scanUser($user);

            if ($counted !== null && $counted['complete']) {
                return $counted;
            }

            $this->usage->queueUserCount($user);
        }

        throw new StorageCounting;
    }

    /**
     * Deletes the user's oldest Trash entries until $attempt makes the
     * change. False when it still cannot with the Trash empty.
     *
     * @param  \Closure(): bool  $attempt
     */
    private function makeRoom(User $user, \Closure $attempt): bool
    {
        $username = (string) $user->username;
        $trash = new FileTrash(app(FileStorage::class));
        $deleted = 0;

        try {
            foreach (array_reverse($trash->list($username)) as $item) {
                $trash->forget($username, $item->id);
                $deleted++;

                if ($attempt()) {
                    return true;
                }
            }

            return false;
        } finally {
            if ($deleted > 0) {
                Log::info('Trash entries deleted to make room within the storage quota', ['username' => $username, 'entries' => $deleted]);
            }
        }
    }

    private static function user(string $username): ?User
    {
        return User::query()->where('username', $username)->first();
    }
}

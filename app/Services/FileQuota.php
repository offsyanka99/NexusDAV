<?php

namespace App\Services;

use App\Models\User;
use Sabre\DAV\Exception\InsufficientStorage;

/**
 * A user's storage quota for Files (users.quota_bytes; null or 0 is no
 * limit). Use is the last count of the user's files plus the changes
 * FileStorage recorded since, so a write is checked without walking the
 * home. A write that would go over the quota is refused with 507; one that
 * shrinks the files is always allowed. Two writes at the same moment can
 * both pass, so the quota may be passed by one write.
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
     * Refuses $incoming more bytes for the user.
     */
    public function ensureRoom(User $user, int $incoming): void
    {
        $limit = self::limit($user);

        if ($limit === null || $incoming <= 0) {
            return;
        }

        if ($this->used($user) + $incoming > $limit) {
            throw new InsufficientStorage(self::FULL);
        }
    }

    public function ensureRoomFor(string $username, int $incoming): void
    {
        $user = $incoming > 0 ? self::user($username) : null;

        if ($user !== null) {
            $this->ensureRoom($user, $incoming);
        }
    }

    public function record(string $username, int $bytes, int $files): void
    {
        $user = $bytes !== 0 || $files !== 0 ? self::user($username) : null;

        if ($user !== null) {
            $this->usage->recordUserChange($user, $bytes, $files);
        }
    }

    /**
     * The bytes the user's files take. Without a count yet, one is made now
     * within the user budget.
     */
    public function used(User $user): int
    {
        $current = $this->usage->currentForUser($user);

        if ($current === null && $this->usage->scanUser($user) !== null) {
            $current = $this->usage->currentForUser($user);
        }

        return $current['bytes'] ?? 0;
    }

    /**
     * Used and available bytes for a WebDAV client (quota-used-bytes,
     * quota-available-bytes); null without a quota or before the first count.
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

        $current = $this->usage->currentForUser($user);

        if ($current === null) {
            return null;
        }

        $available = max(0, $limit - $current['bytes']);

        return [$current['bytes'], $volumeFree === null ? $available : min($available, $volumeFree)];
    }

    private static function user(string $username): ?User
    {
        return User::query()->where('username', $username)->first();
    }
}

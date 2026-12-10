<?php

namespace App\Services\Backup;

use RuntimeException;

/**
 * A backup or a restore that stopped for a reason the admin can act on. The
 * message is English and names no path or value.
 */
final class BackupFailed extends RuntimeException
{
    public const NO_SPACE = 'Less free space than Keep this much free space would be left on the volume.';

    public const FILES_UNAVAILABLE = 'The file storage is not available: its volume is not mounted, or holds the files of another server.';

    /**
     * @param  bool  $changed  a restore had already replaced the database
     */
    public function __construct(string $message, public readonly bool $changed = false)
    {
        parent::__construct($message);
    }
}

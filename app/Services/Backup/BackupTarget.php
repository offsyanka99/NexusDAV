<?php

namespace App\Services\Backup;

/**
 * Where a copy of each backup archive goes (PR 112). Every failure is a
 * BackupTargetFailed with a fixed reason.
 */
interface BackupTarget
{
    /**
     * folder, webdav or sftp, for the log.
     */
    public function kind(): string;

    /**
     * Writes the file as <name>.part, then renames it to <name>, so a copy
     * with its final name is whole.
     *
     * @throws BackupTargetFailed
     */
    public function put(string $local, string $name): void;

    /**
     * The names of the files in the target folder.
     *
     * @return list<string>
     *
     * @throws BackupTargetFailed
     */
    public function names(): array;

    /**
     * @throws BackupTargetFailed
     */
    public function delete(string $name): void;
}

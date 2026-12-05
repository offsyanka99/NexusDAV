<?php

namespace App\Services\Backup;

use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\PhpseclibV3\UnableToAuthenticate;
use League\Flysystem\PhpseclibV3\UnableToConnectToSftpHost;
use League\Flysystem\PhpseclibV3\UnableToEstablishAuthenticityOfHost;
use Throwable;

/**
 * A folder on an SFTP server, signed in with a password. The host key is
 * pinned (SftpConnector).
 */
final class SftpTarget implements BackupTarget
{
    public function __construct(private FilesystemOperator $filesystem) {}

    public function kind(): string
    {
        return 'sftp';
    }

    public function put(string $local, string $name): void
    {
        $handle = @fopen($local, 'rb');

        if ($handle === false) {
            throw new BackupTargetFailed(BackupTargetFailed::REFUSED);
        }

        try {
            $this->filesystem->writeStream($name.'.part', $handle, ['visibility' => 'private']);
            $this->filesystem->move($name.'.part', $name);
        } catch (Throwable $exception) {
            throw self::failure($exception);
        } finally {
            is_resource($handle) && fclose($handle);
        }
    }

    public function names(): array
    {
        try {
            $names = [];

            foreach ($this->filesystem->listContents('', false) as $item) {
                if ($item instanceof FileAttributes) {
                    $names[] = basename($item->path());
                }
            }

            return $names;
        } catch (Throwable $exception) {
            throw self::failure($exception);
        }
    }

    public function delete(string $name): void
    {
        try {
            $this->filesystem->delete($name);
        } catch (Throwable $exception) {
            throw self::failure($exception);
        }
    }

    private static function failure(Throwable $exception): BackupTargetFailed
    {
        for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
            $reason = match (true) {
                $cause instanceof BackupTargetFailed => $cause->getMessage(),
                $cause instanceof UnableToEstablishAuthenticityOfHost => BackupTargetFailed::HOST_KEY_CHANGED,
                $cause instanceof UnableToAuthenticate => BackupTargetFailed::SIGN_IN,
                $cause instanceof UnableToConnectToSftpHost => BackupTargetFailed::NOT_REACHABLE,
                default => null,
            };

            if ($reason !== null) {
                return new BackupTargetFailed($reason);
            }
        }

        return new BackupTargetFailed(BackupTargetFailed::REFUSED);
    }
}

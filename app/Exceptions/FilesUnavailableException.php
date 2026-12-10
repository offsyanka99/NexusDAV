<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * The file storage folder does not hold this server's files (FilesVolume),
 * so a factory reset or a user deletion was refused: the files would stay
 * behind, for a new user with the same name. Nothing was changed.
 */
final class FilesUnavailableException extends RuntimeException
{
    public const MESSAGE = 'The file storage is not available. Nothing was deleted.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }
}

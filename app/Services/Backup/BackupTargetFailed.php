<?php

namespace App\Services\Backup;

use RuntimeException;

/**
 * A copy to the backup target that did not happen (PR 112). The message is
 * one of the reasons below, never a URL, path, username or server message.
 */
final class BackupTargetFailed extends RuntimeException
{
    public const NOT_ALLOWED = 'not allowed';

    public const NOT_REACHABLE = 'not reachable';

    public const TIMED_OUT = 'timed out';

    public const SIGN_IN = 'sign-in refused';

    public const NO_SPACE = 'no space';

    public const FOLDER_MISSING = 'folder missing';

    public const HOST_KEY_CHANGED = 'host key changed';

    public const HOST_KEY_UNKNOWN = 'host key not checked';

    public const REFUSED = 'refused by the target';

    public static function label(string $reason): string
    {
        return match ($reason) {
            self::NOT_ALLOWED => __('not allowed'),
            self::NOT_REACHABLE => __('not reachable'),
            self::TIMED_OUT => __('timed out'),
            self::SIGN_IN => __('sign-in refused'),
            self::NO_SPACE => __('no space'),
            self::FOLDER_MISSING => __('folder missing'),
            self::HOST_KEY_CHANGED => __('host key changed'),
            self::HOST_KEY_UNKNOWN => __('host key not checked'),
            default => __('refused by the target'),
        };
    }
}

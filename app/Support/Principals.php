<?php

namespace App\Support;

/**
 * A user's principal URI is "principals/{username}".
 */
final class Principals
{
    public const PREFIX = 'principals/';

    /**
     * The username in a principal URI, or null when it is not one.
     */
    public static function username(string $principalUri): ?string
    {
        if (! str_starts_with($principalUri, self::PREFIX)) {
            return null;
        }

        $username = substr($principalUri, strlen(self::PREFIX));

        return $username === '' ? null : $username;
    }
}

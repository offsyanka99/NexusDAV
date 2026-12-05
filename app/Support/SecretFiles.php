<?php

namespace App\Support;

use RuntimeException;

/**
 * Docker secrets (PR 108): for each secret NAME, NAME_FILE is a path whose
 * contents become NAME for this process when NAME is unset or empty, as in
 * the official database images. NAME_FILE is then removed, so a second
 * bootstrap and a child process see NAME alone. Runs after the environment
 * is loaded and before the configuration is read (bootstrap/app.php), in
 * the app and the worker. Nothing is written to .env, and no message
 * carries a file's contents.
 */
final class SecretFiles
{
    public const NAMES = ['ADMIN_PASSWORD', 'DB_PASSWORD', 'NEXUSDAV_SMTP_PASSWORD', 'NEXUSDAV_METRICS_TOKEN', 'NEXUSDAV_BACKUP_TARGET_PASSWORD'];

    /**
     * SHA-256 of each value this process took from a file, by NAME.
     *
     * @var array<string, string>
     */
    private static array $loaded = [];

    /**
     * @param  list<string>  $names
     *
     * @throws RuntimeException when both are set, or the file is missing, unreadable or empty
     */
    public static function load(array $names = self::NAMES): void
    {
        foreach ($names as $name) {
            $path = self::get($name.'_FILE');

            if ($path === null) {
                continue;
            }

            $current = self::get($name);

            // A .env read again in the same process brings NAME_FILE back next to the value taken from it.
            if ($current !== null && isset(self::$loaded[$name]) && hash_equals(self::$loaded[$name], hash('sha256', $current))) {
                self::remove($name.'_FILE');

                continue;
            }

            if ($current !== null) {
                throw new RuntimeException("Both {$name} and {$name}_FILE are set. Set only one of them.");
            }

            $contents = self::read($path);

            if ($contents === null) {
                throw new RuntimeException("{$name}_FILE points to {$path}, which is missing, unreadable or empty.");
            }

            putenv($name.'='.$contents);
            $_ENV[$name] = $contents;
            $_SERVER[$name] = $contents;
            self::remove($name.'_FILE');
            self::$loaded[$name] = hash('sha256', $contents);
        }
    }

    private static function remove(string $name): void
    {
        putenv($name);
        unset($_ENV[$name], $_SERVER[$name]);
    }

    private static function get(string $name): ?string
    {
        $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * The contents without one trailing newline, or null when there is nothing to use.
     */
    private static function read(string $path): ?string
    {
        if (! is_file($path) || ! is_readable($path)) {
            return null;
        }

        $contents = @file_get_contents($path);

        if (! is_string($contents)) {
            return null;
        }

        $contents = (string) preg_replace('/\r?\n\z/', '', $contents);

        return $contents === '' ? null : $contents;
    }
}

<?php

namespace App\Logging;

use Error;
use Exception;
use Illuminate\Log\Logger;
use Monolog\Logger as Monolog;
use Monolog\LogRecord;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;
use Throwable;

/**
 * A log channel tap (config/logging.php) that removes item contents from
 * messages and exceptions before they are written (AGENTS.md, rule 5):
 * PostgreSQL's DETAIL line, which quotes the values of a refused row, and
 * paths under the file storage root, which are users' file names.
 *
 * An exception is replaced by a copy with the redacted message, so its class,
 * code, file, line and trace stay in the log.
 */
final class RedactDetails
{
    private const MAX_DEPTH = 5;

    public function __invoke(Logger $logger): void
    {
        $monolog = $logger->getLogger();

        if ($monolog instanceof Monolog) {
            $monolog->pushProcessor(fn (LogRecord $record): LogRecord => self::record($record));
        }
    }

    public static function record(LogRecord $record): LogRecord
    {
        return $record->with(message: self::text($record->message), context: self::values($record->context, 0));
    }

    public static function text(string $text): string
    {
        $text = (string) preg_replace('/\s*\bDETAIL:.*?(?=\s\((?:Connection|SQL): |\z)/s', '', $text);

        foreach (self::roots() as $root) {
            $text = (string) preg_replace('#'.preg_quote($root, '#').'(?:/[^\n"\']*?)?(?=\)?: |["\']|\n|\z)#', '(…)', $text);
        }

        return $text;
    }

    public static function exception(Throwable $exception, int $depth = 0): Throwable
    {
        $previous = $exception->getPrevious();
        $safePrevious = $previous !== null && $depth < self::MAX_DEPTH ? self::exception($previous, $depth + 1) : $previous;
        $message = self::text($exception->getMessage());

        if ($message === $exception->getMessage() && $safePrevious === $previous) {
            return $exception;
        }

        try {
            return self::copy($exception, $message, $safePrevious);
        } catch (Throwable) {
            return new RuntimeException($exception::class.': '.$message, (int) $exception->getCode(), $safePrevious);
        }
    }

    /**
     * @param  array<mixed>  $values
     * @return array<mixed>
     */
    private static function values(array $values, int $depth): array
    {
        foreach ($values as $key => $value) {
            $values[$key] = match (true) {
                is_string($value) => self::text($value),
                $value instanceof Throwable => self::exception($value),
                is_array($value) && $depth < self::MAX_DEPTH => self::values($value, $depth + 1),
                default => $value,
            };
        }

        return $values;
    }

    private static function copy(Throwable $exception, string $message, ?Throwable $previous): Throwable
    {
        $class = new ReflectionClass($exception);
        $copy = $class->newInstanceWithoutConstructor();

        for ($level = $class; $level !== false; $level = $level->getParentClass()) {
            foreach ($level->getProperties() as $property) {
                if ($property->isStatic() || $property->getDeclaringClass()->name !== $level->name || ! $property->isInitialized($exception)) {
                    continue;
                }

                $property->setValue($copy, $property->getValue($exception));
            }
        }

        $base = $exception instanceof Exception ? Exception::class : Error::class;
        (new ReflectionProperty($base, 'message'))->setValue($copy, $message);
        (new ReflectionProperty($base, 'previous'))->setValue($copy, $previous);
        (new ReflectionProperty($base, 'string'))->setValue($copy, '');

        return $copy;
    }

    /**
     * @return list<string>
     */
    private static function roots(): array
    {
        try {
            $root = function_exists('config') ? config('nexusdav.files.path') : null;
        } catch (Throwable) {
            return [];
        }

        if (! is_string($root) || trim($root, '/') === '') {
            return [];
        }

        $root = rtrim($root, '/');
        $real = realpath($root);

        $roots = array_unique(array_filter([$root, $real === false ? '' : rtrim($real, '/')], fn (string $path): bool => trim($path, '/') !== ''));
        // The longer first, so one root inside the other is not cut in half.
        usort($roots, fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $roots;
    }
}

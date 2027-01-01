<?php

namespace App\Services\Agents;

use Carbon\CarbonImmutable;
use DateTimeZone;
use Throwable;

/**
 * The arguments of one tool call, read with a type and a limit each. A
 * wrong value is a ToolError that names the argument, never its value.
 */
final class Args
{
    /**
     * @param  array<string, mixed>  $values
     */
    public function __construct(private array $values) {}

    public function has(string $name): bool
    {
        return array_key_exists($name, $this->values) && $this->values[$name] !== null;
    }

    public function string(string $name, int $max = 255, bool $required = false): ?string
    {
        $value = $this->values[$name] ?? null;

        if ($value === null) {
            return $required ? throw new ToolError('The argument '.$name.' is required.') : null;
        }

        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            throw new ToolError('The argument '.$name.' must be a string.');
        }

        $value = (string) $value;

        if (mb_strlen($value) > $max) {
            throw new ToolError('The argument '.$name.' is longer than '.$max.' characters.');
        }

        if ($required && trim($value) === '') {
            throw new ToolError('The argument '.$name.' is required.');
        }

        return $value;
    }

    public function requiredString(string $name, int $max = 255): string
    {
        return (string) $this->string($name, $max, true);
    }

    public function int(string $name, ?int $default = null, int $min = PHP_INT_MIN, int $max = PHP_INT_MAX): ?int
    {
        $value = $this->values[$name] ?? null;

        if ($value === null) {
            return $default;
        }

        if (is_string($value) && preg_match('/^-?\d{1,18}$/', trim($value)) === 1) {
            $value = (int) trim($value);
        }

        if (! is_int($value)) {
            throw new ToolError('The argument '.$name.' must be a whole number.');
        }

        if ($value < $min || $value > $max) {
            throw new ToolError('The argument '.$name.' must be between '.$min.' and '.$max.'.');
        }

        return $value;
    }

    public function requiredInt(string $name): int
    {
        return $this->int($name) ?? throw new ToolError('The argument '.$name.' is required.');
    }

    public function bool(string $name, ?bool $default = null): ?bool
    {
        $value = $this->values[$name] ?? null;

        if ($value === null) {
            return $default;
        }

        if (is_bool($value)) {
            return $value;
        }

        $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        return $parsed ?? throw new ToolError('The argument '.$name.' must be true or false.');
    }

    /**
     * @return list<int>|null
     */
    public function ints(string $name, int $max = 100): ?array
    {
        $value = $this->values[$name] ?? null;

        if ($value === null) {
            return null;
        }

        if (! is_array($value) || count($value) > $max) {
            throw new ToolError('The argument '.$name.' must be a list of at most '.$max.' ids.');
        }

        $ids = [];

        foreach ($value as $one) {
            if (is_string($one) && ctype_digit($one)) {
                $one = (int) $one;
            }

            if (! is_int($one)) {
                throw new ToolError('The argument '.$name.' must be a list of ids.');
            }

            $ids[] = $one;
        }

        return $ids;
    }

    /**
     * A list of objects, such as the emails of a contact.
     *
     * @return list<array<string, mixed>>|null
     */
    public function objects(string $name, int $max = 50): ?array
    {
        $value = $this->values[$name] ?? null;

        if ($value === null) {
            return null;
        }

        if (! is_array($value) || ! array_is_list($value) || count($value) > $max) {
            throw new ToolError('The argument '.$name.' must be a list of at most '.$max.' entries.');
        }

        $entries = [];

        foreach ($value as $entry) {
            if (is_string($entry)) {
                $entry = ['value' => $entry];
            }

            if (! is_array($entry)) {
                throw new ToolError('The argument '.$name.' must be a list of objects.');
            }

            $entries[] = $entry;
        }

        return $entries;
    }

    /**
     * A date "YYYY-MM-DD" (a date-time's date is taken).
     */
    public function date(string $name, bool $required = false): ?CarbonImmutable
    {
        $value = $this->string($name, 40, $required);

        if ($value === null || trim($value) === '') {
            return null;
        }

        if (preg_match('/^(\d{4}-\d{2}-\d{2})/', trim($value), $match) !== 1) {
            throw new ToolError('The argument '.$name.' must be a date, YYYY-MM-DD.');
        }

        $date = CarbonImmutable::createFromFormat('!Y-m-d', $match[1], 'UTC');

        if (! $date instanceof CarbonImmutable || $date->format('Y-m-d') !== $match[1] || $date->year < 1900 || $date->year > 2999) {
            throw new ToolError('The argument '.$name.' must be a date, YYYY-MM-DD.');
        }

        return $date;
    }

    /**
     * An ISO 8601 date and time. Without an offset it is a time in $zone.
     */
    public function moment(string $name, string $zone, bool $required = false): ?CarbonImmutable
    {
        $value = $this->string($name, 40, $required);

        if ($value === null || trim($value) === '') {
            return null;
        }

        $value = trim($value);

        if (preg_match('/^\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?)?(Z|[+-]\d{2}:?\d{2})?$/i', $value) !== 1) {
            throw new ToolError('The argument '.$name.' must be an ISO 8601 date and time, such as 2027-01-15T09:30.');
        }

        try {
            $moment = CarbonImmutable::parse($value, new DateTimeZone($zone));
        } catch (Throwable) {
            throw new ToolError('The argument '.$name.' must be an ISO 8601 date and time, such as 2027-01-15T09:30.');
        }

        if ($moment->year < 1900 || $moment->year > 2999) {
            throw new ToolError('The argument '.$name.' is out of range.');
        }

        return $moment;
    }

    /**
     * Whether the value of a moment argument has a time of day.
     */
    public function hasTime(string $name): bool
    {
        $value = $this->values[$name] ?? null;

        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/i', trim($value)) === 1;
    }

    /**
     * An IANA time zone name, or null.
     */
    public function timezone(string $name): ?string
    {
        $value = $this->string($name, 64);

        if ($value === null || trim($value) === '') {
            return null;
        }

        if (! in_array(trim($value), timezone_identifiers_list(), true)) {
            throw new ToolError('The argument '.$name.' must be an IANA time zone, such as Europe/Berlin.');
        }

        return trim($value);
    }
}

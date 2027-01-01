<?php

namespace App\Services\Agents;

use App\Services\Portal\CollectionRef;
use App\Services\Portal\FileEntry;
use Carbon\CarbonImmutable;

/**
 * How the agent tools write collections, times and files in their results.
 * Times are ISO 8601 in the user's zone; an all-day span is its first and
 * last day.
 */
final class AgentOutput
{
    public static function moment(CarbonImmutable $moment, string $timezone): string
    {
        return $moment->setTimezone($timezone)->format('Y-m-d\TH:i:sP');
    }

    /**
     * @return array{all_day: bool, start: string, end: string}
     */
    public static function span(CarbonImmutable $start, CarbonImmutable $end, bool $allDay, string $timezone): array
    {
        if ($allDay) {
            return ['all_day' => true, 'start' => $start->format('Y-m-d'), 'end' => $end->subDay()->max($start)->format('Y-m-d')];
        }

        return ['all_day' => false, 'start' => self::moment($start, $timezone), 'end' => self::moment($end, $timezone)];
    }

    /**
     * @return array<string, mixed>
     */
    public static function collection(CollectionRef $ref): array
    {
        return [
            'id' => $ref->id,
            'name' => $ref->name,
            'description' => $ref->description,
            'writable' => $ref->isWritable(),
            'shared_by' => $ref->ownerName,
            'read_only_reasons' => $ref->readOnlyReasons,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function file(FileEntry $entry, string $timezone): array
    {
        return [
            'name' => $entry->name,
            'path' => $entry->path,
            'folder' => $entry->folder,
            'size' => $entry->size,
            'modified' => self::moment(CarbonImmutable::createFromTimestamp($entry->modified), $timezone),
        ];
    }
}

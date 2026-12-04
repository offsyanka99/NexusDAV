<?php

namespace App\Services\Portal;

use App\Services\Portal\Exceptions\InvalidItem;
use Closure;
use Sabre\VObject\Component;
use Sabre\VObject\Component\VCalendar;

/**
 * Turns a saved event, task or note form into what the store writes, for a
 * single item or a series and the scope the user chose (PR 78).
 */
final class SeriesEdit
{
    /**
     * @param  Closure(ItemEditor): void  $apply  writes the form's fields
     * @param  Closure(Component, array<string, mixed>|null): bool  $rule  writes the repeat rule, unless the form shows it as it was
     * @return array{data: string, next: ?VCalendar, dropped: int, whole: bool}
     */
    public static function edit(RecurringSeries $series, string $scope, ?string $key, Closure $apply, Closure $rule): array
    {
        if (! $series->isRecurring()) {
            $editor = ItemEditor::forCalendar($series->calendar);
            $apply($editor);
            $rule($editor->component(), null);
            $editor->touch();

            return ['data' => $editor->serialize(), 'next' => null, 'dropped' => 0, 'whole' => true];
        }

        $scope = self::scope($series, $scope, $key);
        $next = null;
        $dropped = 0;

        if ($scope === RecurringSeries::ONE && $key !== null) {
            $series->editOne($key, $apply);
        } elseif ($scope === RecurringSeries::FOLLOWING && $key !== null) {
            [$next, $dropped] = $series->split($key, $apply, $rule);
        } else {
            $dropped = $series->editAll($key, $apply, $rule);
        }

        return [
            'data' => ItemEditor::forCalendar($series->calendar)->serialize(),
            'next' => $next,
            'dropped' => $dropped,
            'whole' => $scope === RecurringSeries::ALL,
        ];
    }

    /**
     * What a delete leaves: null when the whole object goes, else the
     * object without the occurrence(s).
     */
    public static function delete(RecurringSeries $series, string $scope, ?string $key): ?string
    {
        if (! $series->isRecurring()) {
            return null;
        }

        $scope = self::scope($series, $scope, $key);

        if ($key === null || $scope === RecurringSeries::ALL) {
            return null;
        }

        $left = $scope === RecurringSeries::ONE ? $series->deleteOne($key) : $series->deleteFollowing($key);

        return $left ? ItemEditor::forCalendar($series->calendar)->serialize() : null;
    }

    /**
     * The scope that applies: "this and the following" from the first
     * occurrence is the whole series; without an occurrence only the whole
     * series can change; an object holding only overrides changes one.
     */
    public static function scope(RecurringSeries $series, string $scope, ?string $key): string
    {
        if ($key !== null && ! $series->isOccurrence($key)) {
            throw new InvalidItem('That occurrence is not part of the series.');
        }

        if (! $series->hasSeries()) {
            return $key !== null ? RecurringSeries::ONE : throw new InvalidItem('This series has no main item. Change it in another app.');
        }

        if ($key === null || ! in_array($scope, RecurringSeries::SCOPES, true)) {
            return RecurringSeries::ALL;
        }

        return $scope === RecurringSeries::FOLLOWING && $series->isFirst($key) ? RecurringSeries::ALL : $scope;
    }
}

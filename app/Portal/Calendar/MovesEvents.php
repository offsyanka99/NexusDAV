<?php

namespace App\Portal\Calendar;

use App\Portal\PortalTime;
use App\Services\Portal\CalendarItemStore;
use App\Services\Portal\EventFields;
use App\Services\Portal\Exceptions\NotFound;
use App\Services\Portal\ItemEditor;
use App\Services\Portal\Occurrence;
use App\Services\Portal\PortalLog;
use App\Services\Portal\RecurringSeries;
use App\Services\Portal\SeriesEdit;
use App\Services\Portal\StoredItem;
use DateTimeZone;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Sabre\VObject\Component as VComponent;
use Throwable;

/**
 * Drag, resize and the arrow keys in the Calendar grid (PR 79).
 */
trait MovesEvents
{
    /**
     * Minutes a drag or an arrow key moves an event by.
     */
    public const MOVE_STEP = 15;

    /**
     * @param  array<string, mixed>  $arguments
     */
    abstract private function item(array $arguments): StoredItem;

    abstract private function series(StoredItem $item): RecurringSeries;

    /**
     * @param  array<string, mixed>  $arguments
     */
    abstract private function occurrenceKey(RecurringSeries $series, array $arguments): ?string;

    /**
     * @return array<string, mixed>
     */
    abstract private function eventValues(VComponent $event, string $timezone, ?string $calendarColor): array;

    /**
     * @param  array<string, mixed>  $arguments
     */
    abstract private function isSeries(array $arguments): bool;

    abstract private function warnUnsentInvitations(): void;

    /**
     * A drop, a resize or a move with the keys in the grid (PR 79): the
     * occurrence moves by whole days and minutes, or only its end moves.
     * A single event is saved at once; an occurrence of a series first asks
     * which occurrences the change is for.
     */
    public function moveEventAction(): Action
    {
        return Action::make('moveEvent')
            ->modalHeading(__('Move event'))
            ->modalSubmitActionLabel(__('Save'))
            ->modalWidth(Width::Medium)
            ->modalHidden(fn (array $arguments): bool => ! $this->isSeries($arguments))
            ->fillForm(function (array $arguments): array {
                try {
                    $series = $this->series($this->item($arguments));

                    return RepeatForm::values($series, $this->occurrenceKey($series, $arguments), PortalTime::timezone($this->user()));
                } catch (Throwable) {
                    return [];
                }
            })
            ->schema(fn (array $arguments): array => $this->isSeries($arguments) ? [
                Hidden::make('series'),
                Hidden::make('recurring'),
                Hidden::make('occurrence'),
                RepeatForm::scope(),
            ] : [])
            ->action(function (array $data, array $arguments): void {
                $user = $this->user();

                try {
                    $moved = $this->moveBy($arguments, (string) ($data['scope'] ?? RecurringSeries::ALL));
                } catch (Throwable $exception) {
                    $this->refusal($exception);

                    return;
                }

                if ($moved) {
                    PortalLog::info('Portal event changed', ['username' => $user->username]);
                    Notification::make()->success()->title(__('Event saved'))->send();
                    $this->warnUnsentInvitations();
                }
            });
    }

    /**
     * What the grid sends back to moveEvent for an occurrence it moved.
     *
     * @return array<string, mixed>
     */
    public static function moveArguments(Occurrence $occurrence): array
    {
        return [
            'calendar' => $occurrence->calendar->id,
            'uri' => $occurrence->uri,
            'recurrence' => $occurrence->recurrenceId,
            'etag' => $occurrence->etag,
        ];
    }

    /**
     * The occurrence moved by the days and minutes of the grid, or its end
     * moved by `end` minutes (at least MOVE_STEP minutes long), and saved
     * against the ETag the grid read. Wall-clock days, so a move across
     * the change to summer time keeps the time of day. Returns false when
     * nothing changes.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function moveBy(array $arguments, string $scope): bool
    {
        $item = $this->item($arguments);
        $series = $this->series($item);
        $key = $this->occurrenceKey($series, $arguments);
        $event = $key !== null ? $series->instance($key) : EventFields::event($item->calendar());

        if ($event === null) {
            throw new NotFound;
        }

        $timezone = PortalTime::timezone($this->user());
        $number = static fn (string $name, int $limit): int => max(-$limit, min($limit, is_numeric($arguments[$name] ?? null) ? (int) $arguments[$name] : 0));
        $days = $number('days', 3660);
        $minutes = $number('minutes', 1440);
        $endMinutes = $number('end', 1440);
        $values = $this->eventValues($event, $timezone, $item->collection->color);
        [$start, $end] = EventFields::range($event, new DateTimeZone($timezone));

        if ($start === null || $end === null) {
            throw new NotFound;
        }

        if ($values['all_day']) {
            if ($days === 0) {
                return false;
            }

            $values['start_date'] = $start->addDays($days)->format('Y-m-d');
            $values['end_date'] = $end->subDay()->max($start)->addDays($days)->format('Y-m-d');
        } else {
            if ($days === 0 && $minutes === 0 && $endMinutes === 0) {
                return false;
            }

            $newStart = $start->addDays($days)->addMinutes($minutes);
            $newEnd = $end->addDays($days)->addMinutes($minutes + $endMinutes)->max($newStart->addMinutes($endMinutes !== 0 ? self::MOVE_STEP : 0));
            $values['start'] = $newStart->utc()->format('Y-m-d H:i:s');
            $values['end'] = $newEnd->utc()->format('Y-m-d H:i:s');
        }

        $change = SeriesEdit::edit(
            $series,
            $scope,
            $key,
            fn (ItemEditor $editor) => EventFields::apply($editor, $values, $timezone),
            static fn (): bool => false,
        );
        $store = app(CalendarItemStore::class);
        $etag = is_string($arguments['etag'] ?? null) ? $arguments['etag'] : '';

        if ($change['next'] !== null) {
            $store->split($this->user(), $item->collection->id, $item->uri, $etag, $change['data'], $change['next']);
        } else {
            $store->update($this->user(), $item->collection->id, $item->uri, $change['data'], $etag);
        }

        return true;
    }
}

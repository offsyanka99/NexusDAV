<?php

namespace App\Portal\Calendar;

use App\Portal\PortalTime;
use App\Services\Portal\CalendarItemStore;
use App\Services\Portal\Exceptions\InvalidItem;
use App\Services\Portal\ItemEditor;
use App\Services\Portal\PortalLog;
use App\Services\Portal\RecurringSeries;
use App\Services\Portal\RepeatRule;
use App\Services\Portal\SeriesEdit;
use App\Services\Portal\StoredItem;
use Closure;
use DateTimeZone;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Exceptions\Halt;
use Sabre\VObject\Component as VComponent;
use Throwable;

/**
 * The series parts of the Tasks and Notes pages (PR 78), which list an item
 * once: the dialog chooses the occurrence a change or a delete is about.
 */
trait EditsSeries
{
    /**
     * VTODO or VJOURNAL.
     */
    abstract protected function seriesComponent(): string;

    /**
     * The form's own fields for the occurrence, or for the item.
     *
     * @return array<string, mixed>
     */
    abstract protected function itemValues(RecurringSeries $series, ?string $key): array;

    /**
     * @param  array<string, mixed>  $record
     */
    abstract private function item(array $record): StoredItem;

    protected function series(StoredItem $item): RecurringSeries
    {
        return new RecurringSeries($item->calendar(), $this->seriesComponent(), new DateTimeZone(PortalTime::timezone()));
    }

    /**
     * The occurrence a dialog opens on: the next one, or the first override
     * of an object without a series.
     */
    protected function defaultKey(RecurringSeries $series): ?string
    {
        if (! $series->isRecurring()) {
            return null;
        }

        if ($series->hasSeries()) {
            return $series->nextKey(PortalTime::now());
        }

        $first = $series->overrides()[0] ?? null;
        $id = $first === null ? null : RecurringSeries::time($first, 'RECURRENCE-ID');

        return $id === null ? null : $series->time->keyOf($id);
    }

    /**
     * The occurrence from the dialog, for a series; the server checks that
     * it is one.
     *
     * @param  array<string, mixed>  $data
     */
    protected function chosenKey(RecurringSeries $series, array $data): ?string
    {
        $key = $data['occurrence'] ?? null;

        // A date key ("Ymd") comes back from the select as a number.
        return $series->isRecurring() && (is_string($key) || is_int($key)) && (string) $key !== '' ? (string) $key : null;
    }

    /**
     * The edit dialog's values: the occurrence it opens on, its repeat rule,
     * the calendar and the ETag; $extra adds the page's own.
     *
     * @param  array<string, mixed>  $record
     * @param  (Closure(StoredItem): array<string, mixed>)|null  $extra
     * @return array<string, mixed>
     */
    protected function seriesFormValues(array $record, ?Closure $extra = null): array
    {
        try {
            $item = $this->item($record);
            $series = $this->series($item);
        } catch (Throwable $exception) {
            $this->notifyFailure($exception);

            return [];
        }

        $key = $this->defaultKey($series);

        return [
            ...$this->itemValues($series, $key),
            ...RepeatForm::values($series, $key, PortalTime::timezone($this->user())),
            'list' => $item->collection->id,
            ...($extra === null ? [] : $extra($item)),
            'etag' => $item->etag,
        ];
    }

    /**
     * Saves the edit dialog for the occurrence, the following ones or all;
     * only the whole series goes to another calendar, through $move.
     *
     * @param  array<string, mixed>  $record
     * @param  array<string, mixed>  $data
     * @param  Closure(ItemEditor, array<string, mixed>, string): void  $fields
     * @param  Closure(StoredItem, int, string, string): void  $move
     */
    protected function saveSeriesEdit(array $record, array $data, Closure $fields, Closure $move, string $savedTitle, string $movedTitle, string $logNoun): void
    {
        $user = $this->user();
        $timezone = PortalTime::timezone($user);
        $moved = false;

        try {
            $item = $this->item($record);
            $series = $this->series($item);
            $change = SeriesEdit::edit(
                $series,
                (string) ($data['scope'] ?? RecurringSeries::ALL),
                $this->chosenKey($series, $data),
                fn (ItemEditor $editor) => $fields($editor, $data, $timezone),
                fn (VComponent $component, ?array $shown): bool => RepeatRule::apply($component, $data, $timezone, $shown),
            );
            $store = app(CalendarItemStore::class);
            $target = is_numeric($data['list'] ?? null) ? (int) $data['list'] : $item->collection->id;
            $etag = (string) ($data['etag'] ?? '');

            if ($target !== $item->collection->id && ! $change['whole']) {
                throw new InvalidItem('Only the whole series moves to another calendar.');
            }

            if ($change['next'] !== null) {
                $store->split($user, $item->collection->id, $item->uri, $etag, $change['data'], $change['next']);
            } elseif ($target === $item->collection->id) {
                $store->update($user, $item->collection->id, $item->uri, $change['data'], $etag);
            } else {
                $move($item, $target, $etag, $change['data']);
                $moved = true;
            }
        } catch (Throwable $exception) {
            $this->refusal($exception);

            throw new Halt;
        }

        PortalLog::info($moved ? 'Portal '.$logNoun.' moved' : 'Portal '.$logNoun.' changed', ['username' => $user->username]);
        $this->savedNotification($moved ? $movedTitle : $savedTitle, $change['dropped']);
    }

    /**
     * Which occurrence the dialog is about; choosing another fills the form
     * with it.
     *
     * @param  array<string, mixed>  $record
     */
    protected function occurrenceField(array $record, bool $refill = true): Select
    {
        return Select::make('occurrence')
            ->label(__('Occurrence'))
            ->options(function () use ($record): array {
                try {
                    return RepeatForm::occurrenceOptions($this->series($this->item($record)));
                } catch (Throwable) {
                    return [];
                }
            })
            ->selectablePlaceholder(false)
            ->visible(fn (Get $get): bool => (bool) $get('recurring') && (bool) $get('series'))
            ->live()
            ->afterStateUpdated(function (string|int|null $state, Set $set) use ($record, $refill): void {
                if (! $refill || $state === null) {
                    return;
                }

                try {
                    $values = $this->itemValues($this->series($this->item($record)), (string) $state);
                } catch (Throwable) {
                    return;
                }

                foreach ($values as $name => $value) {
                    $set($name, $value);
                }
            });
    }
}

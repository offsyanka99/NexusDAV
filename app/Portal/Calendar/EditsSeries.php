<?php

namespace App\Portal\Calendar;

use App\Portal\PortalTime;
use App\Services\Portal\RecurringSeries;
use App\Services\Portal\StoredItem;
use DateTimeZone;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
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

        return $id === null ? null : $series->keyOf($id);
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

    /**
     * The saved message, with how many changed occurrences a new repeat
     * rule removed.
     */
    protected function savedNotification(string $title, int $dropped): void
    {
        Notification::make()->success()->title($title)
            ->body($dropped > 0 ? trans_choice(':count changed occurrence was removed.|:count changed occurrences were removed.', $dropped, ['count' => $dropped]) : null)
            ->send();
    }
}

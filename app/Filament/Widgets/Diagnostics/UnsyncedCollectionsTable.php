<?php

namespace App\Filament\Widgets\Diagnostics;

use App\Models\UnsyncedCollection;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

/**
 * Calendars and address books no client has opened within the chosen
 * period. Shown on Diagnostics only.
 */
class UnsyncedCollectionsTable extends TableWidget
{
    public const PERIODS = [7, 30, 90, 365];

    public const DEFAULT_PERIOD = 30;

    protected static bool $isDiscovered = false;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        return $table
            ->heading(__('Not synced'))
            ->description(__('Calendars and address books that no client has opened within the period. One made in the portal shows Never until a client opens it.'))
            ->query(UnsyncedCollection::rows())
            ->defaultSort('last_accessed_at')
            ->columns([
                TextColumn::make('principaluri')
                    ->label(__('User'))
                    ->formatStateUsing(fn (string $state): string => (string) preg_replace('#^principals/#', '', $state))
                    ->searchable(),
                TextColumn::make('kind')
                    ->label(__('Type'))
                    ->formatStateUsing(fn (string $state): string => $state === UnsyncedCollection::KIND_CALENDAR ? __('Calendar') : __('Address book')),
                TextColumn::make('displayname')->label(__('Name'))->searchable(),
                TextColumn::make('last_accessed_at')->label(__('Last access'))->dateTime()->sortable()->placeholder(__('Never')),
            ])
            ->filters([
                SelectFilter::make('period')
                    ->label(__('Period'))
                    ->options(collect(self::PERIODS)->mapWithKeys(fn (int $days): array => [(string) $days => trans_choice(':count day|:count days', $days, ['count' => $days])])->all())
                    ->default((string) self::DEFAULT_PERIOD)
                    ->selectablePlaceholder(false)
                    ->query(function (Builder $query, array $data): Builder {
                        $days = (int) ($data['value'] ?? 0);
                        $cutoff = now()->subDays(in_array($days, self::PERIODS, true) ? $days : self::DEFAULT_PERIOD);

                        return $query->where(fn (Builder $q) => $q->whereNull('last_accessed_at')->orWhere('last_accessed_at', '<', $cutoff));
                    }),
            ])
            ->emptyStateHeading(__('Every collection was synced within this period.'));
    }
}

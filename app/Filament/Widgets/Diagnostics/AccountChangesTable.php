<?php

namespace App\Filament\Widgets\Diagnostics;

use App\Services\DiagnosticsSummary;
use App\Support\DiagnosticReason;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/**
 * Changes an admin made to another user's account, such as turning off
 * two-factor sign-in. Shown on Diagnostics only.
 */
class AccountChangesTable extends TableWidget
{
    protected static bool $isDiscovered = false;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        return $table
            ->heading(__('Account changes'))
            ->description(__("Changes an admin made to another user's account. Kept for :days days.", [
                'days' => (int) config('nexusdav.diagnostics.retention_days', 30),
            ]))
            ->query(DiagnosticsSummary::accountChangesQuery())
            ->defaultSort('occurred_at', 'desc')
            ->columns([
                TextColumn::make('occurred_at')->label(__('Time'))->dateTime()->sortable(),
                TextColumn::make('username')->label(__('User'))->searchable(),
                TextColumn::make('reason')
                    ->label(__('What changed'))
                    ->formatStateUsing(fn (string $state): string => DiagnosticReason::label($state)),
                TextColumn::make('actor')->label(__('Admin'))->placeholder('—')->searchable(),
                TextColumn::make('ip')->label(__('Address')),
            ])
            ->emptyStateHeading(__('No account changes'));
    }
}

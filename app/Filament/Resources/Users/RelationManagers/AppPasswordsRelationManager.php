<?php

namespace App\Filament\Resources\Users\RelationManagers;

use App\Filament\Resources\Users\AppPasswordParts;
use App\Models\User;
use App\Support\PanelErrorTranslator;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use RuntimeException;

class AppPasswordsRelationManager extends RelationManager
{
    protected static string $relationship = 'appPasswords';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('App passwords');
    }

    public ?string $plainTextToken = null;

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('New app password'))
                    ->description(__('Copy this password now. It is shown once and is not stored.'))
                    ->visible(fn (): bool => filled($this->plainTextToken))
                    ->schema([
                        AppPasswordParts::tokenEntry(fn (): ?string => $this->plainTextToken),
                    ]),
                EmbeddedTable::make(),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label(__('Name')),
                TextColumn::make('public_id')
                    ->label(__('Public id')),
                AppPasswordParts::scopesColumn(),
                AppPasswordParts::accessColumn(),
                AppPasswordParts::kindColumn(),
                TextColumn::make('expires_at')
                    ->label(__('Expires'))
                    ->dateTime()
                    ->placeholder(__('Never')),
                TextColumn::make('revoked_at')
                    ->label(__('Revoked'))
                    ->dateTime()
                    ->placeholder('—'),
                TextColumn::make('last_used_at')
                    ->label(__('Last used'))
                    ->dateTime()
                    ->placeholder(__('Never')),
                TextColumn::make('created_at')
                    ->label(__('Created'))
                    ->dateTime()
                    ->sortable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->headerActions([
                Action::make('generate')
                    ->label(__('Generate app password'))
                    ->icon(Heroicon::OutlinedKey)
                    ->schema(AppPasswordParts::fields())
                    ->action(function (array $data): void {
                        $owner = $this->getOwnerRecord();

                        if (! $owner instanceof User) {
                            throw new RuntimeException('App passwords belong to a user.');
                        }

                        try {
                            $issued = AppPasswordParts::issue($owner, $data);
                        } catch (InvalidArgumentException $exception) {
                            Notification::make()
                                ->danger()
                                ->title(__('Could not create the app password'))
                                ->body(PanelErrorTranslator::translate($exception->getMessage()))
                                ->send();

                            throw new Halt;
                        }

                        $this->plainTextToken = $issued['token'];

                        Notification::make()
                            ->success()
                            ->title(__('App password created'))
                            ->body(__('Copy the password shown on this page. It will not be shown again.'))
                            ->persistent()
                            ->send();
                    }),
            ])
            ->recordActions([
                AppPasswordParts::revokeAction(),
            ]);
    }
}

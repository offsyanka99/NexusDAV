<?php

namespace App\Filament\Resources\Users;

use App\Models\AppPassword;
use App\Models\User;
use App\Services\AppPasswordService;
use Closure;
use DateTimeInterface;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;

/**
 * The app-password parts shared by the user's relation manager, the
 * portal's App passwords page and the Diagnostics table.
 */
final class AppPasswordParts
{
    public static function scopesColumn(): TextColumn
    {
        return TextColumn::make('scopes')
            ->label(__('Scopes'))
            ->state(fn (AppPassword $record): array => array_map(AppPassword::labelFor(...), $record->grantedScopes()))
            ->badge();
    }

    public static function accessColumn(): TextColumn
    {
        return TextColumn::make('read_only')
            ->label(__('Access'))
            ->state(fn (AppPassword $record): string => $record->accessLabel())
            ->badge()
            ->color(fn (AppPassword $record): string => $record->read_only ? 'gray' : 'warning');
    }

    public static function kindColumn(): TextColumn
    {
        return TextColumn::make('kind')
            ->label(__('Used by'))
            ->state(fn (AppPassword $record): string => $record->isAgent() ? __('AI agent') : __('Devices (DAV)'))
            ->badge()
            ->color(fn (AppPassword $record): string => $record->isAgent() ? 'info' : 'gray');
    }

    /**
     * Name, expiry, scopes and access of a new app password.
     *
     * @return list<TextInput|DateTimePicker|CheckboxList|Radio>
     */
    public static function fields(): array
    {
        return [
            TextInput::make('name')
                ->label(__('Name'))
                ->required()
                ->maxLength(255)
                ->helperText(__('A label for this device, such as "Pixel 7".')),
            DateTimePicker::make('expires_at')
                ->label(__('Expires'))
                ->helperText(__('Optional.')),
            CheckboxList::make('scopes')
                ->label(__('Scopes'))
                ->options(AppPassword::choices())
                ->default(AppPassword::SCOPES)
                ->required()
                ->helperText(__('What a device with this password can open. It cannot be changed later.')),
            self::accessField(),
        ];
    }

    public static function accessField(): Radio
    {
        return Radio::make('access')
            ->label(__('Access'))
            ->options([
                'full' => __('Full access'),
                'read' => __('Read only'),
            ])
            ->descriptions([
                'full' => __('Read, create, change and delete.'),
                'read' => __('Read and sync only. Every change is refused.'),
            ])
            ->default('full')
            ->required();
    }

    /**
     * @param  array<string, mixed>  $data  the values of fields()
     * @return array{app_password: AppPassword, token: string}
     */
    public static function issue(User $user, array $data, string $kind = AppPassword::KIND_DAV): array
    {
        $expiresAt = $data['expires_at'] ?? null;

        return app(AppPasswordService::class)->issue(
            $user,
            (string) $data['name'],
            is_string($expiresAt) || $expiresAt instanceof DateTimeInterface ? $expiresAt : null,
            (array) ($data['scopes'] ?? []),
            ($data['access'] ?? 'full') === 'read',
            $kind,
        );
    }

    /**
     * Revoke for an app password not yet revoked. The default action revokes
     * and says so; a caller may set its own.
     */
    public static function revokeAction(): Action
    {
        return Action::make('revoke')
            ->label(__('Revoke'))
            ->icon(Heroicon::OutlinedNoSymbol)
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription(__('Revoking keeps this password but it can no longer be used.'))
            ->visible(fn (AppPassword $record): bool => $record->revoked_at === null)
            ->action(function (AppPassword $record): void {
                app(AppPasswordService::class)->revoke($record);

                self::revoked();
            });
    }

    public static function revoked(): void
    {
        Notification::make()->success()->title(__('App password revoked'))->send();
    }

    public static function tokenEntry(Closure|string|null $token): TextEntry
    {
        return TextEntry::make('plain_text_token')
            ->label(__('Password'))
            ->state($token)
            ->copyable()
            ->wrap()
            ->fontFamily(FontFamily::Mono);
    }
}

<?php

namespace App\Filament\Resources\Users;

use App\Exceptions\FilesUnavailableException;
use App\Exceptions\LastActiveAdminException;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\RelationManagers\AddressBooksRelationManager;
use App\Filament\Resources\Users\RelationManagers\AppPasswordsRelationManager;
use App\Filament\Resources\Users\RelationManagers\CalendarsRelationManager;
use App\Filament\Resources\Users\RelationManagers\ReceivedSharesRelationManager;
use App\Models\Principal;
use App\Models\User;
use App\Services\Dav\FileStorage;
use App\Services\DavUsage;
use App\Services\FileQuota;
use App\Services\FileUsage;
use App\Services\Mail\AccountMail;
use App\Services\Portal\PortalConfig;
use App\Services\UserService;
use App\Support\PanelErrorTranslator;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Number;

class UserResource extends Resource
{
    protected static ?string $model = User::class;

    protected static ?string $recordTitleAttribute = 'username';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static ?int $navigationSort = 1;

    public static function getNavigationLabel(): string
    {
        return __('Users');
    }

    public static function getModelLabel(): string
    {
        return __('User');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Users');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('User Information'))
                    ->visible(fn (string $operation): bool => $operation === 'edit')
                    ->compact()
                    ->gap(false)
                    ->columnSpan(1)
                    ->schema([
                        TextEntry::make('username_summary')
                            ->label(__('Username'))
                            ->inlineLabel()
                            ->saved(false)
                            ->state(fn (?User $record): string => (string) $record?->username),
                        TextEntry::make('principal_uri')
                            ->label(__('Principal'))
                            ->inlineLabel()
                            ->saved(false)
                            ->state(function (?User $record): string {
                                $principal = $record?->principal;

                                return $principal instanceof Principal ? $principal->uri : '—';
                            }),
                        TextEntry::make('calendars_count')
                            ->label(__('Calendars'))
                            ->inlineLabel()
                            ->saved(false)
                            ->state(fn (?User $record): string => $record instanceof User
                                ? (string) $record->calendarInstances()->count()
                                : '0'),
                        TextEntry::make('objects_count')
                            ->label(__('Events/Objects'))
                            ->inlineLabel()
                            ->saved(false)
                            ->state(function (?User $record): string {
                                if (! $record instanceof User) {
                                    return '0';
                                }

                                return (string) DB::table('calendarobjects')
                                    ->whereIn('calendarid', $record->calendarInstances()->select('calendarid'))
                                    ->count();
                            }),
                        TextEntry::make('address_books_count')
                            ->label(__('Address Books'))
                            ->inlineLabel()
                            ->saved(false)
                            ->state(fn (?User $record): string => $record instanceof User
                                ? (string) $record->addressBooks()->count()
                                : '0'),
                        TextEntry::make('contacts_count')
                            ->label(__('Contacts'))
                            ->inlineLabel()
                            ->saved(false)
                            ->state(function (?User $record): string {
                                if (! $record instanceof User) {
                                    return '0';
                                }

                                return (string) DB::table('cards')
                                    ->whereIn('addressbookid', $record->addressBooks()->select('addressbooks.id'))
                                    ->count();
                            }),
                        TextEntry::make('files_storage')
                            ->label(__('Files storage'))
                            ->inlineLabel()
                            ->saved(false)
                            ->state(fn (?User $record): string => $record instanceof User ? self::storageText($record) : '—'),
                        TextEntry::make('calendar_bytes')
                            ->label(__('Calendar data'))
                            ->inlineLabel()
                            ->saved(false)
                            ->state(fn (?User $record): string => $record instanceof User
                                ? Number::fileSize(app(DavUsage::class)->forUser($record)['calendars'], 0, 1)
                                : '—'),
                        TextEntry::make('contact_bytes')
                            ->label(__('Contact data'))
                            ->inlineLabel()
                            ->saved(false)
                            ->state(fn (?User $record): string => $record instanceof User
                                ? Number::fileSize(app(DavUsage::class)->forUser($record)['contacts'], 0, 1)
                                : '—'),
                        TextEntry::make('portal_sign_in')
                            ->label(__('Portal sign-in'))
                            ->inlineLabel()
                            ->saved(false)
                            ->state(fn (?User $record): string => match (true) {
                                ! $record instanceof User => '—',
                                ! PortalConfig::enabled() => __('User portal is off'),
                                ! $record->is_active => __('User disabled'),
                                ! $record->hasPassword() => __('No password'),
                                default => __('Possible'),
                            }),
                        TextEntry::make('file_home')
                            ->label(__('File home'))
                            ->inlineLabel()
                            ->saved(false)
                            ->state(fn (?User $record): string => $record instanceof User && app(FileStorage::class)->homeExists((string) $record->username)
                                ? __('Exists')
                                : __('Not created yet')),
                    ]),
                Group::make()
                    ->columns(self::fieldColumns(...))
                    ->columnSpan(fn (string $operation): int|string => $operation === 'edit' ? 1 : 'full')
                    ->schema([
                        TextInput::make('username')
                            ->label(__('Username'))
                            ->visible(fn (string $operation): bool => $operation === 'create')
                            ->required()
                            ->maxLength(63)
                            ->regex(User::USERNAME_PATTERN)
                            ->unique()
                            ->helperText(__('Lowercase letters, numbers, underscores, and hyphens.')),
                        TextInput::make('display_name')
                            ->label(__('Display name'))
                            ->required()
                            ->maxLength(255),
                        TextInput::make('email')
                            ->label(__('Email'))
                            ->email()
                            ->required()
                            ->maxLength(255)
                            ->rule(fn (?User $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                                $exceptId = $record instanceof User ? (int) $record->getKey() : null;

                                if (is_string($value) && app(UserService::class)->emailTaken($value, $exceptId)) {
                                    $fail(PanelErrorTranslator::translate(UserService::EMAIL_TAKEN));
                                }
                            }),
                        Select::make('timezone')
                            ->label(__('Time zone'))
                            ->options(fn (): array => array_combine(timezone_identifiers_list(), timezone_identifiers_list()))
                            ->searchable()
                            ->nullable()
                            ->in(timezone_identifiers_list())
                            ->placeholder(fn (): string => __('Server default (:zone)', ['zone' => (string) config('nexusdav.default_timezone', 'UTC')]))
                            ->helperText(__('The zone the portal, email reminders and new calendars use for this user. The user can change it on their Account page.')),
                        Grid::make()
                            ->columns(self::fieldColumns(...))
                            ->columnSpanFull()
                            ->schema([
                                TextInput::make('password')
                                    ->label(__('Password'))
                                    ->password()
                                    ->revealable()
                                    ->dehydrated(fn (mixed $state): bool => filled($state))
                                    ->required(function (string $operation, Get $get, ?User $record): bool {
                                        if (! (bool) $get('is_admin')) {
                                            return false;
                                        }

                                        if ($operation === 'create') {
                                            return true;
                                        }

                                        $stored = $record?->getAttributes()['password'] ?? null;

                                        return ! is_string($stored) || $stored === '';
                                    })
                                    ->minLength(UserService::MIN_PASSWORD_LENGTH)
                                    ->confirmed(),
                                TextInput::make('password_confirmation')
                                    ->label(__('Confirm password'))
                                    ->password()
                                    ->revealable()
                                    ->dehydrated(false)
                                    ->required(fn (Get $get): bool => filled($get('password'))),
                                Text::make(__('At least :count characters. Required for admins. Optional for everyone else. It signs in to the user portal, and admins to the admin panel too; never to DAV, where devices use app passwords.', ['count' => UserService::MIN_PASSWORD_LENGTH]))
                                    ->columnSpanFull(),
                                Toggle::make('send_password_link')
                                    ->label(__('Email a sign-in link'))
                                    ->visible(fn (string $operation): bool => $operation === 'create' && PortalConfig::enabled())
                                    ->disabled(fn (): bool => ! app(AccountMail::class)->enabled())
                                    ->helperText(fn (): string => app(AccountMail::class)->enabled()
                                        ? __('Only when the password is left empty: the user gets a link to choose one in the portal. It works once, for 60 minutes.')
                                        : __('Outbound email is off. Set the password here instead.'))
                                    ->columnSpanFull(),
                            ]),
                        Toggle::make('is_admin')
                            ->label(__('Admin'))
                            ->default(false)
                            ->helperText(fn (?User $record): ?string => $record instanceof User && app(UserService::class)->isLastActiveAdmin($record)
                                ? __(LastActiveAdminException::CANNOT_CHANGE)
                                : null),
                        Toggle::make('is_active')
                            ->label(__('Active'))
                            ->default(true),
                        TextInput::make('quota_bytes')
                            ->label(__('Storage quota (GB)'))
                            ->numeric()
                            ->minValue(0.01)
                            ->maxValue(1048576)
                            ->nullable()
                            ->formatStateUsing(fn (mixed $state): ?string => is_numeric($state) && $state > 0 ? self::gigabytes((int) $state) : null)
                            ->dehydrateStateUsing(fn (mixed $state): ?int => is_numeric($state) && (float) $state > 0 ? (int) round((float) $state * 1024 ** 3) : null)
                            ->helperText(__('Files only. Leave empty for no limit.')),
                    ]),
            ]);
    }

    /**
     * A quota in GB for the form: "5", "1.5", "0.25".
     */
    private static function gigabytes(int $bytes): string
    {
        return rtrim(rtrim(number_format($bytes / 1024 ** 3, 2, '.', ''), '0'), '.');
    }

    /**
     * "906.1 KB", or "906.1 KB / 5 GB" with a quota, the Trash included;
     * "—" before the first count.
     */
    public static function storageText(User $user): string
    {
        $current = app(FileUsage::class)->currentForUser($user);
        $used = $current === null ? '—' : Number::fileSize($current['bytes'] + $current['trash_bytes'], 0, 1);
        $limit = FileQuota::limit($user);

        return $limit === null ? $used : $used.' / '.Number::fileSize($limit, 0, 1);
    }

    private static function storageColor(User $user): ?string
    {
        $limit = FileQuota::limit($user);
        $current = $limit === null ? null : app(FileUsage::class)->currentForUser($user);
        $used = $current === null ? 0 : $current['bytes'] + $current['trash_bytes'];

        return match (true) {
            $limit === null || $current === null => null,
            $used >= $limit => 'danger',
            $used >= $limit * 0.9 => 'warning',
            default => null,
        };
    }

    /**
     * On the edit page the fields share the row with the User panel, so they
     * pair up only on wide screens.
     *
     * @return array<string, int>
     */
    private static function fieldColumns(string $operation): array
    {
        return $operation === 'edit'
            ? ['default' => 1, 'lg' => 1, '2xl' => 2]
            : ['default' => 1, 'lg' => 2];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('username')
                    ->label(__('Username'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('display_name')
                    ->label(__('Display name'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('email')
                    ->label(__('Email'))
                    ->searchable()
                    ->sortable(),
                IconColumn::make('is_admin')
                    ->label(__('Admin'))
                    ->boolean(),
                IconColumn::make('is_active')
                    ->label(__('Active'))
                    ->boolean(),
                TextColumn::make('storage')
                    ->label(__('Storage'))
                    ->state(fn (User $record): string => self::storageText($record))
                    ->color(fn (User $record): ?string => self::storageColor($record)),
            ])
            ->recordActions([
                EditAction::make(),
                self::disableAction(),
                self::enableAction(),
                self::deleteAction(),
            ]);
    }

    public static function disableAction(): Action
    {
        return Action::make('disable')
            ->label(__('Disable'))
            ->icon(Heroicon::OutlinedNoSymbol)
            ->color('danger')
            ->visible(fn (User $record): bool => $record->is_active)
            ->requiresConfirmation()
            ->modalDescription(fn (User $record): string => app(UserService::class)->isLastActiveAdmin($record)
                ? __(LastActiveAdminException::CANNOT_CHANGE)
                : __('This user will not be able to sign in.'))
            ->action(function (User $record, Action $action): void {
                try {
                    app(UserService::class)->update($record, ['is_active' => false]);
                } catch (LastActiveAdminException $exception) {
                    Notification::make()
                        ->danger()
                        ->title(__('Cannot disable the last active admin'))
                        ->body(PanelErrorTranslator::translate($exception->getMessage()))
                        ->send();

                    $action->halt();
                }
            });
    }

    public static function enableAction(): Action
    {
        return Action::make('enable')
            ->label(__('Enable'))
            ->icon(Heroicon::OutlinedCheck)
            ->color('success')
            ->visible(fn (User $record): bool => ! $record->is_active)
            ->requiresConfirmation()
            ->modalDescription(__('This user will be able to sign in again.'))
            ->action(function (User $record): void {
                app(UserService::class)->update($record, ['is_active' => true]);
            });
    }

    public static function deleteAction(): DeleteAction
    {
        return DeleteAction::make()
            ->modalDescription(fn (User $record): string => app(UserService::class)->isLastActiveAdmin($record)
                ? __(LastActiveAdminException::CANNOT_DELETE)
                : CollectionShareAction::deletionNote($record))
            ->using(function (User $record): bool {
                try {
                    app(UserService::class)->delete($record);
                } catch (LastActiveAdminException $exception) {
                    Notification::make()
                        ->danger()
                        ->title(__('Cannot delete the last active admin'))
                        ->body(PanelErrorTranslator::translate($exception->getMessage()))
                        ->send();

                    return false;
                } catch (FilesUnavailableException) {
                    Notification::make()
                        ->danger()
                        ->title(__('The file storage is not available. Nothing was deleted.'))
                        ->send();

                    return false;
                }

                return true;
            });
    }

    public static function getRelations(): array
    {
        return [
            CalendarsRelationManager::class,
            AddressBooksRelationManager::class,
            ReceivedSharesRelationManager::class,
            AppPasswordsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListUsers::route('/'),
            'create' => CreateUser::route('/create'),
            'edit' => EditUser::route('/{record}/edit'),
        ];
    }
}

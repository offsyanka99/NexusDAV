<?php

namespace App\Filament\Pages;

use App\Services\SettingsService;
use App\Services\WorkerStatus;
use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

/**
 * DAV services, the user portal and the log level. Configuration holds
 * server-wide preferences.
 */
class Settings extends SettingsPage
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'settings';

    public static function getNavigationLabel(): string
    {
        return __('Settings');
    }

    public function getTitle(): string
    {
        return __('Settings');
    }

    /**
     * @return list<string>
     */
    protected function settingKeys(): array
    {
        return ['caldav', 'carddav', 'tasks', 'notes', 'sharing', 'calendar_links', 'files', 'files_max_upload_mb', 'files_min_free_mb', 'trash_days', 'push', 'push_files', 'push_max_subscriptions', 'push_allow_private', 'push_log_level', 'portal', 'portal_log_level', 'log_level', 'sync_history_days', 'backup_keep', 'backup_files'];
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('Services'))
                    ->description(__('A service that is off answers 403 on DAV. Its data is kept and comes back when the service is turned on again.'))
                    ->schema([
                        $this->lockable(
                            Toggle::make('caldav')
                                ->label(__('CalDAV'))
                                ->helperText(__('Calendars, and the tasks and notes stored in them. Paths under /dav/calendars/.')),
                            'caldav',
                        ),
                        $this->lockable(
                            Toggle::make('carddav')
                                ->label(__('CardDAV'))
                                ->helperText(__('Address books. Paths under /dav/addressbooks/.')),
                            'carddav',
                        ),
                        $this->lockable(
                            Toggle::make('tasks')
                                ->label(__('Tasks (VTODO)'))
                                ->helperText(__('When off, calendars stop offering tasks: no new task can be created or changed. Existing tasks stay readable and can be deleted.')),
                            'tasks',
                        ),
                        $this->lockable(
                            Toggle::make('notes')
                                ->label(__('Notes (VJOURNAL)'))
                                ->helperText(__('When off, calendars stop offering notes: no new note can be created or changed. Existing notes stay readable and can be deleted.')),
                            'notes',
                        ),
                        $this->lockable(
                            Toggle::make('sharing')
                                ->label(__('Sharing'))
                                ->helperText(__("When off, calendars and address books shared with a user are not listed for them, and their paths answer 404. The shares are kept and come back when sharing is turned on. The owner's own calendars and address books do not change.")),
                            'sharing',
                        ),
                        $this->lockable(
                            Toggle::make('calendar_links')
                                ->label(__('Calendar links'))
                                ->helperText(__('Lets an owner publish a calendar at a secret address that any calendar app can subscribe to without a password. The link shows the events of the calendar, read-only. When off, every link answers 404; the links are kept and work again when this is turned on.')),
                            'calendar_links',
                        ),
                    ]),
                Section::make(__('Files'))
                    ->description(__("Each user's own WebDAV storage at /dav/files/<username>/. App passwords reach it too."))
                    ->schema([
                        $this->lockable(
                            Toggle::make('files')
                                ->label(__('Files'))
                                ->live()
                                ->helperText(__('When off, paths under /dav/files/ answer 403 and the files are kept on the data volume.')),
                            'files',
                        ),
                        $this->lockable(
                            $this->number('files_max_upload_mb', __('Maximum upload size'))
                                ->suffix(__('MB'))
                                ->visible(fn (Get $get): bool => (bool) $get('files'))
                                ->helperText(__('A larger upload is refused with 413 and leaves nothing behind. Above 128 MB, raise the request body limit of the reverse proxy too.')),
                            'files_max_upload_mb',
                        ),
                        $this->lockable(
                            $this->number('files_min_free_mb', __('Keep this much free space'))
                                ->suffix(__('MB'))
                                ->visible(fn (Get $get): bool => (bool) $get('files'))
                                ->helperText(__('A file upload or an import that would leave less free space on the volume is refused with 507 and leaves nothing behind, so one user cannot fill the disk the database needs. 0 turns the check off.')),
                            'files_min_free_mb',
                        ),
                        $this->lockable(
                            $this->number('trash_days', __('Keep deleted items for'))
                                ->suffix(__('days'))
                                ->helperText(__('A deleted event, task, note, contact, file or folder stays in the Trash of its owner for this long, then the daily Empty the trash task removes it. Until then a deleted file uses disk space, but not the quota of its owner.')),
                            'trash_days',
                        ),
                    ]),
                Section::make(__('WebDAV-Push'))
                    ->description(__('Clients that support WebDAV-Push, such as DAVx⁵, are told within seconds when a calendar, address book or folder changes, instead of waiting for their next sync. The messages are sent by the queue worker, which must be running.'))
                    ->schema([
                        $this->lockable(
                            Toggle::make('push')
                                ->label(__('WebDAV-Push'))
                                ->live()
                                ->helperText(fn (): string => $this->workerHint()),
                            'push',
                        ),
                        $this->lockable(
                            Toggle::make('push_files')
                                ->label(__('Include Files in push'))
                                ->visible(fn (Get $get): bool => (bool) $get('push'))
                                ->helperText(__('Offer push on the file home and its folders too. Needs Files.')),
                            'push_files',
                        ),
                        $this->lockable(
                            $this->number('push_max_subscriptions', __('Push subscriptions per user'))
                                ->visible(fn (Get $get): bool => (bool) $get('push'))
                                ->helperText(__('A device subscribes once per calendar and address book it syncs. A new subscription over the limit is refused.')),
                            'push_max_subscriptions',
                        ),
                        $this->lockable(
                            Toggle::make('push_allow_private')
                                ->label(__('Allow private networks'))
                                ->visible(fn (Get $get): bool => (bool) $get('push'))
                                ->helperText(__('Lets push messages go to a push service on plain http or on a private network, such as ntfy on your LAN. Leave it off for push services on the internet, such as ntfy.sh or Google (FCM).')),
                            'push_allow_private',
                        ),
                        $this->lockable(
                            Select::make('push_log_level')
                                ->label(__('Push log level'))
                                ->options(array_combine(SettingsService::LOG_LEVELS, array_map('ucfirst', SettingsService::LOG_LEVELS)))
                                ->required()
                                ->selectablePlaceholder(false)
                                ->visible(fn (Get $get): bool => (bool) $get('push'))
                                ->helperText(__('The least severe push message that is logged. Debug logs every message sent. Lines show only the push service host, never the address or keys.')),
                            'push_log_level',
                        ),
                    ]),
                Section::make(__('User portal'))
                    ->schema([
                        $this->lockable(
                            Toggle::make('portal')
                                ->label(__('User portal'))
                                ->live()
                                ->helperText(__("Lets every active user with a password sign in at the server's address to manage their own calendars, contacts, tasks, notes and files. Off: the address opens the admin panel.")),
                            'portal',
                        ),
                        $this->lockable(
                            Select::make('portal_log_level')
                                ->label(__('Portal log level'))
                                ->options(array_combine(SettingsService::LOG_LEVELS, array_map('ucfirst', SettingsService::LOG_LEVELS)))
                                ->required()
                                ->selectablePlaceholder(false)
                                ->visible(fn (Get $get): bool => (bool) $get('portal'))
                                ->helperText(__('The least severe portal message that is logged: sign-ins and changes made in the portal. Lines name the user, never what they entered.')),
                            'portal_log_level',
                        ),
                    ]),
                Section::make(__('Logging'))
                    ->schema([
                        $this->lockable(
                            Select::make('log_level')
                                ->label(__('Log level'))
                                ->options(array_combine(SettingsService::LOG_LEVELS, array_map('ucfirst', SettingsService::LOG_LEVELS)))
                                ->required()
                                ->selectablePlaceholder(false)
                                ->helperText(__('The least severe message that is written to the container log. Use Info or higher in production.')),
                            'log_level',
                        ),
                    ]),
                Section::make(__('Sync'))
                    ->schema([
                        $this->lockable(
                            $this->number('sync_history_days', __('Keep sync history for'))
                                ->suffix(__('days'))
                                ->helperText(__('Changes older than this are dropped. A client that was offline longer has to sync that collection from the start.')),
                            'sync_history_days',
                        ),
                    ]),
                Section::make(__('Backups'))
                    ->description(__('The Back up the server task writes an archive of the database, and optionally of the files, to the backups folder on the data volume. The Backups page lists them.'))
                    ->schema([
                        $this->lockable(
                            $this->number('backup_keep', __('Backups to keep'))
                                ->helperText(__('After a backup, older archives beyond this number are deleted.')),
                            'backup_keep',
                        ),
                        $this->lockable(
                            Toggle::make('backup_files')
                                ->label(__('Include files in backups'))
                                ->helperText(__('Adds every user file and the file trash to each archive. Files can be far larger than the database, and a run on the queue worker stops after 14 minutes: for a large file storage, back up the data volume instead.')),
                            'backup_files',
                        ),
                    ]),
            ])
            ->statePath('data');
    }

    private function number(string $key, string $label): TextInput
    {
        $definition = SettingsService::DEFINITIONS[$key];

        return TextInput::make($key)
            ->label($label)
            ->integer()
            ->required()
            ->minValue($definition['min'] ?? null)
            ->maxValue($definition['max'] ?? null);
    }

    private function workerHint(): string
    {
        return match (app(WorkerStatus::class)->state()) {
            WorkerStatus::RUNNING => __('The queue worker is running.'),
            WorkerStatus::STALE => __('The queue worker is not running: push messages wait until it starts. See Diagnostics.'),
            default => __('No queue worker has run yet. Start it before turning push on (the guide shows how).'),
        };
    }
}

<?php

namespace App\Portal\Calendar;

use App\Models\CalendarLink;
use App\Models\User;
use App\Portal\PortalTime;
use App\Services\Birthdays\BirthdayCalendarService;
use App\Services\Birthdays\BirthdayChanges;
use App\Services\Dav\CollectionService;
use App\Services\External\ExternalCalendarService;
use App\Services\External\ExternalChanges;
use App\Services\External\FeedFailed;
use App\Services\External\FeedFetcher;
use App\Services\Holidays\HolidayCatalog;
use App\Services\Holidays\HolidayChanges;
use App\Services\Holidays\HolidayEvents;
use App\Services\Portal\CalendarLinks;
use App\Services\Portal\CollectionRef;
use App\Services\Portal\PortalCalendars;
use App\Services\Portal\PortalCollections;
use App\Services\Portal\PortalLog;
use App\Services\Portal\PortalSharing;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Facades\DB;
use Locale;
use Throwable;

/**
 * The calendar actions of the Calendar page (PR 54 and PR 55): New
 * calendar, Add holiday calendar, Add birthdays calendar (PR 92), and the
 * `...` menu of each calendar (Edit, Refresh, Share, Calendar link, Leave, Delete). Every action takes the calendar's id as an
 * argument and PortalCalendars looks it up again for the signed-in user.
 */
trait ManagesCalendars
{
    public function newCalendarAction(): Action
    {
        return Action::make('newCalendar')
            ->label(__('New calendar'))
            ->icon('heroicon-o-plus')
            ->link()
            ->modalHeading(__('New calendar'))
            ->modalSubmitActionLabel(__('Create'))
            ->fillForm(fn (): array => ['color' => '#3B82F6', 'tasks' => false, 'notes' => false, 'timezone' => PortalTime::timezone($this->calendarUser())])
            ->schema(fn (): array => $this->calendarSchema(true))
            ->action(function (array $data): void {
                $user = $this->calendarUser();

                try {
                    app(PortalCalendars::class)->create($user, (string) $data['name'], (string) $data['color'], $this->text($data['description'] ?? null), (bool) ($data['tasks'] ?? false), (bool) ($data['notes'] ?? false), $this->zone($data));
                } catch (Throwable $exception) {
                    $this->notifyFailure($exception);

                    throw new Halt;
                }

                PortalLog::info('Portal calendar created', ['username' => $user->username]);
                Notification::make()->success()->title(__('Calendar created'))->send();
            });
    }

    public function addHolidayCalendarAction(): Action
    {
        return Action::make('addHolidayCalendar')
            ->label(__('Add holiday calendar'))
            ->icon('heroicon-o-sparkles')
            ->link()
            ->modalHeading(__('Add holiday calendar'))
            ->modalSubmitActionLabel(__('Create'))
            ->fillForm(['color' => PortalCalendars::HOLIDAY_COLOR, 'types' => ['official']])
            ->schema(fn (): array => $this->holidaySchema())
            ->action(function (array $data): void {
                $user = $this->calendarUser();

                try {
                    $holiday = app(PortalCalendars::class)->createHoliday($user, (string) $data['name'], (string) $data['color'], $this->region($data), (string) $data['locale'], array_values((array) ($data['types'] ?? [])));
                } catch (Throwable $exception) {
                    $this->notifyFailure($exception);

                    throw new Halt;
                }

                $count = DB::table('calendarobjects')->where('calendarid', $holiday->calendar_id)->count();
                PortalLog::info('Portal holiday calendar created', ['username' => $user->username, 'region' => $holiday->region]);
                Notification::make()->success()->title(trans_choice('Created with :count holiday|Created with :count holidays', $count, ['count' => $count]))->send();
            });
    }

    public function addBirthdayCalendarAction(): Action
    {
        return Action::make('addBirthdayCalendar')
            ->label(__('Add birthdays calendar'))
            ->icon('heroicon-o-cake')
            ->link()
            ->visible(fn (): bool => $this->birthdayBooks() !== [])
            ->modalHeading(__('Add birthdays calendar'))
            ->modalSubmitActionLabel(__('Create'))
            ->fillForm(fn (): array => ['name' => __('Birthdays'), 'color' => PortalCalendars::BIRTHDAY_COLOR, 'books' => app(BirthdayCalendarService::class)->ownBooks($this->calendarUser())])
            ->schema(fn (): array => $this->birthdaySchema())
            ->action(function (array $data): void {
                $user = $this->calendarUser();

                try {
                    $birthday = app(PortalCalendars::class)->createBirthday($user, (string) $data['name'], (string) $data['color'], $this->bookIds($data));
                } catch (Throwable $exception) {
                    $this->notifyFailure($exception);

                    throw new Halt;
                }

                $count = DB::table('calendarobjects')->where('calendarid', $birthday->calendar_id)->count();
                PortalLog::info('Portal birthday calendar created', ['username' => $user->username]);
                Notification::make()->success()->title(trans_choice('Created with :count birthday|Created with :count birthdays', $count, ['count' => $count]))->send();
            });
    }

    public function addExternalCalendarAction(): Action
    {
        return Action::make('addExternalCalendar')
            ->label(__('Add external calendar'))
            ->icon('heroicon-o-globe-alt')
            ->link()
            ->visible(fn (): bool => ExternalCalendarService::enabled())
            ->modalHeading(__('Add external calendar'))
            ->modalDescription(__('A calendar published elsewhere, by its https or webcal address. The server keeps a read-only copy of its events and refreshes it.'))
            ->modalSubmitActionLabel(__('Add'))
            ->fillForm(['color' => PortalCalendars::EXTERNAL_COLOR, 'minutes' => ExternalCalendarService::DEFAULT_MINUTES])
            ->schema(fn (): array => $this->externalSchema())
            ->action(function (array $data): void {
                $user = $this->calendarUser();

                try {
                    $external = app(PortalCalendars::class)->createExternal($user, (string) $data['name'], (string) $data['color'], (string) $data['url'], (int) $data['minutes']);
                } catch (Throwable $exception) {
                    $this->notifyFailure($exception);

                    throw new Halt;
                }

                $count = DB::table('calendarobjects')->where('calendarid', $external->calendar_id)->count();
                PortalLog::info('Portal external calendar created', ['username' => $user->username]);
                Notification::make()->success()->title(trans_choice('Created with :count event|Created with :count events', $count, ['count' => $count]))->send();
            });
    }

    public function editCalendarAction(): Action
    {
        return Action::make('editCalendar')
            ->label(fn (array $arguments): string => $this->calendarRef($arguments)?->isOwner() === false ? __('Name and color') : __('Edit details'))
            ->icon('heroicon-o-pencil-square')
            ->modalHeading(fn (array $arguments): string => $this->calendarRef($arguments)->name ?? __('Calendar'))
            ->modalSubmitActionLabel(__('Save'))
            ->fillForm(fn (array $arguments): array => $this->calendarForm($arguments))
            ->schema(function (array $arguments): array {
                $ref = $this->calendarRef($arguments);

                return match (true) {
                    $ref === null => [],
                    $ref->holiday && $ref->isOwner() => $this->holidaySchema(),
                    $ref->birthday && $ref->isOwner() => $this->birthdaySchema(),
                    $ref->external && $ref->isOwner() => $this->externalSchema($ref),
                    default => $this->calendarSchema($ref->isOwner()),
                };
            })
            ->action(function (array $data, array $arguments): void {
                $user = $this->calendarUser();
                $ref = $this->calendarRef($arguments);

                if ($ref === null) {
                    return;
                }

                try {
                    if ($ref->holiday && $ref->isOwner()) {
                        $changes = app(PortalCalendars::class)->updateHoliday($user, $ref->id, (string) $data['name'], (string) $data['color'], $this->region($data), (string) $data['locale'], array_values((array) ($data['types'] ?? [])));
                    } elseif ($ref->birthday && $ref->isOwner()) {
                        $changes = app(PortalCalendars::class)->updateBirthday($user, $ref->id, (string) $data['name'], (string) $data['color'], $this->bookIds($data));
                    } elseif ($ref->external && $ref->isOwner()) {
                        $changes = app(PortalCalendars::class)->updateExternal($user, $ref->id, (string) $data['name'], (string) $data['color'], (string) $data['url'], (int) $data['minutes']);
                    } else {
                        app(PortalCalendars::class)->update($user, $ref->id, (string) $data['name'], (string) $data['color'], $this->text($data['description'] ?? null), (bool) ($data['tasks'] ?? false), (bool) ($data['notes'] ?? false), $this->zone($data));
                    }
                } catch (Throwable $exception) {
                    $this->notifyFailure($exception);

                    throw new Halt;
                }

                PortalLog::info('Portal calendar changed', ['username' => $user->username]);
                $notification = Notification::make()->success()->title(__('Calendar saved'));

                if (isset($changes)) {
                    $notification->body($this->changesText($changes));
                }

                $notification->send();
            });
    }

    public function refreshHolidaysAction(): Action
    {
        return Action::make('refreshHolidays')
            ->label(__('Refresh'))
            ->icon('heroicon-o-arrow-path')
            ->action(function (array $arguments): void {
                $user = $this->calendarUser();

                try {
                    $changes = app(PortalCalendars::class)->refreshHoliday($user, (int) ($arguments['calendar'] ?? 0));
                } catch (Throwable $exception) {
                    $this->notifyFailure($exception);

                    return;
                }

                Notification::make()->success()->title(__('Holidays refreshed'))->body($this->changesText($changes))->send();
            });
    }

    public function refreshBirthdaysAction(): Action
    {
        return Action::make('refreshBirthdays')
            ->label(__('Refresh'))
            ->icon('heroicon-o-arrow-path')
            ->action(function (array $arguments): void {
                $user = $this->calendarUser();

                try {
                    $changes = app(PortalCalendars::class)->refreshBirthday($user, (int) ($arguments['calendar'] ?? 0));
                } catch (Throwable $exception) {
                    $this->notifyFailure($exception);

                    return;
                }

                Notification::make()->success()->title(__('Birthdays refreshed'))->body($this->changesText($changes))->send();
            });
    }

    public function refreshExternalAction(): Action
    {
        return Action::make('refreshExternal')
            ->label(__('Refresh'))
            ->icon('heroicon-o-arrow-path')
            ->action(function (array $arguments): void {
                $user = $this->calendarUser();

                try {
                    $changes = app(PortalCalendars::class)->refreshExternal($user, (int) ($arguments['calendar'] ?? 0));
                } catch (Throwable $exception) {
                    $this->notifyFailure($exception);

                    return;
                }

                Notification::make()->success()->title(__('Calendar refreshed'))->body($this->changesText($changes))->send();
            });
    }

    public function deleteCalendarAction(): Action
    {
        return Action::make('deleteCalendar')
            ->label(__('Delete'))
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments): string => __('Delete ":name"?', ['name' => $this->calendarRef($arguments)->name ?? '']))
            ->modalDescription(fn (array $arguments): string => $this->deletionText($arguments))
            ->modalSubmitActionLabel(__('Delete'))
            ->action(function (array $arguments): void {
                $user = $this->calendarUser();

                try {
                    app(PortalCalendars::class)->delete($user, (int) ($arguments['calendar'] ?? 0));
                } catch (Throwable $exception) {
                    $this->notifyFailure($exception);

                    return;
                }

                PortalLog::info('Portal calendar deleted', ['username' => $user->username]);
                Notification::make()->success()->title(__('Calendar deleted'))->send();
            });
    }

    /**
     * The read-only link of a calendar the user owns: create it, copy it,
     * replace it with a new one, or turn it off. The link is shown again
     * each time the dialog opens.
     */
    public function calendarLinkAction(): Action
    {
        return Action::make('calendarLink')
            ->label(__('Calendar link'))
            ->icon('heroicon-o-link')
            ->visible(fn (): bool => CalendarLinks::enabled())
            ->modalHeading(__('Calendar link'))
            ->modalDescription(fn (array $arguments): string => trim(__('Anyone with this link can see the events of ":name", read-only, without a password. Add it to another calendar app as a subscription. Reminders are not included.', ['name' => $this->calendarRef($arguments)->name ?? ''])
                .($this->calendarLink($arguments) === null ? '' : ' '.__('A new link replaces this one: apps that use it stop updating.'))))
            ->schema(function (array $arguments): array {
                $link = $this->calendarLink($arguments);
                $url = $link === null ? null : app(CalendarLinks::class)->url($link);

                if ($link === null || $url === null) {
                    return [
                        TextEntry::make('none')
                            ->label(__('Calendar link'))
                            ->hiddenLabel()
                            ->state($link === null ? __('This calendar has no link.') : __('This link can no longer be shown because the app key changed. Create a new link.')),
                    ];
                }

                return [
                    TextEntry::make('url')->label(__('Link'))->state($url)->copyable()->wrap()->fontFamily(FontFamily::Mono),
                    TextEntry::make('webcal')->label(__('Subscription link (webcal)'))->state(CalendarLinks::webcal($url))->copyable()->wrap()->fontFamily(FontFamily::Mono),
                    TextEntry::make('last_used_at')->label(__('Last used'))->state($link->last_used_at)->since()->placeholder(__('Never')),
                ];
            })
            ->modalSubmitActionLabel(__('Create link'))
            ->modalSubmitAction(fn (Action $action, array $arguments) => $this->calendarLink($arguments) === null ? $action : false)
            ->extraModalFooterActions(fn (Action $action, array $arguments): array => $this->calendarLink($arguments) === null ? [] : [
                $action->makeModalSubmitAction('newLink', ['link' => 'new'])->label(__('New link'))->color('gray'),
                $action->makeModalSubmitAction('turnOffLink', ['link' => 'off'])->label(__('Turn off link'))->color('danger'),
            ])
            ->action(function (array $arguments): void {
                $user = $this->calendarUser();
                $calendar = (int) ($arguments['calendar'] ?? 0);
                $off = ($arguments['link'] ?? null) === 'off';

                try {
                    $off ? app(CalendarLinks::class)->delete($user, $calendar) : app(CalendarLinks::class)->create($user, $calendar);
                } catch (Throwable $exception) {
                    $this->notifyFailure($exception);

                    throw new Halt;
                }

                PortalLog::info($off ? 'Portal calendar link turned off' : 'Portal calendar link created', ['username' => $user->username]);

                if ($off) {
                    Notification::make()->success()->title(__('Calendar link turned off'))->send();

                    return;
                }

                // Open again to show the new link; Halt keeps Filament from unmounting it (same name and context).
                $this->replaceMountedAction('calendarLink', ['calendar' => $calendar]);

                throw new Halt;
            });
    }

    /**
     * The `...` menu of a calendar in the sidebar: what the user may do with
     * it. A holiday or birthday calendar has no Edit of its events, only of
     * its choices.
     *
     * @return list<array{action: ?string, arguments: array<string, mixed>, label: string, icon: string, danger: bool, url?: string}>
     */
    public function calendarMenu(CollectionRef $ref): array
    {
        $calendar = ['calendar' => $ref->id];
        $collection = ['type' => CollectionRef::CALENDAR, 'id' => $ref->id];
        $items = [];

        $export = ['action' => null, 'url' => route('filament.portal.calendar.export', ['id' => $ref->id]), 'arguments' => [], 'label' => __('Export ICS'), 'icon' => 'heroicon-m-arrow-down-tray', 'danger' => false];

        if (! $ref->isOwner()) {
            $items[] = ['action' => 'editCalendar', 'arguments' => $calendar, 'label' => __('Name and color'), 'icon' => 'heroicon-m-pencil-square', 'danger' => false];
            $items[] = $export;

            if (($import = $this->importMenuItem($ref)) !== null) {
                $items[] = $import;
            }

            if (PortalSharing::enabled()) {
                $items[] = ['action' => 'leaveCollection', 'arguments' => $collection, 'label' => __('Leave'), 'icon' => 'heroicon-m-arrow-right-start-on-rectangle', 'danger' => true];
            }

            return $items;
        }

        $items[] = ['action' => 'editCalendar', 'arguments' => $calendar, 'label' => __('Edit details'), 'icon' => 'heroicon-m-pencil-square', 'danger' => false];

        $items[] = $export;

        if (($import = $this->importMenuItem($ref)) !== null) {
            $items[] = $import;
        }

        if ($ref->holiday) {
            $items[] = ['action' => 'refreshHolidays', 'arguments' => $calendar, 'label' => __('Refresh'), 'icon' => 'heroicon-m-arrow-path', 'danger' => false];
        }

        if ($ref->birthday) {
            $items[] = ['action' => 'refreshBirthdays', 'arguments' => $calendar, 'label' => __('Refresh'), 'icon' => 'heroicon-m-arrow-path', 'danger' => false];
        }

        if ($ref->external && ExternalCalendarService::enabled()) {
            $items[] = ['action' => 'refreshExternal', 'arguments' => $calendar, 'label' => __('Refresh'), 'icon' => 'heroicon-m-arrow-path', 'danger' => false];
        }

        if (PortalSharing::enabled()) {
            $items[] = ['action' => 'shareCollection', 'arguments' => $collection, 'label' => __('Share'), 'icon' => 'heroicon-m-share', 'danger' => false];
        }

        if (CalendarLinks::enabled()) {
            $items[] = ['action' => 'calendarLink', 'arguments' => $calendar, 'label' => __('Calendar link'), 'icon' => 'heroicon-m-link', 'danger' => false];
        }

        $items[] = ['action' => 'deleteCalendar', 'arguments' => $calendar, 'label' => __('Delete'), 'icon' => 'heroicon-m-trash', 'danger' => true];

        return $items;
    }

    /**
     * @return list<Component>
     */
    private function calendarSchema(bool $owner): array
    {
        $zones = timezone_identifiers_list();
        $fields = [
            TextInput::make('name')->label(__('Name'))->required()->maxLength(255)->autofocus(),
            ColorPicker::make('color')->label(__('Color'))->required()->regex(CollectionService::COLOR_PATTERN),
            Select::make('timezone')->label(__('Time zone'))
                ->options(array_combine($zones, $zones))
                ->searchable()
                ->in($zones)
                ->placeholder(__('Not set'))
                ->helperText(__('Calendar apps use it for times without a zone of their own.')),
        ];

        if (! $owner) {
            return $fields;
        }

        $switches = app(CollectionService::class)->allowedComponents();

        return [
            ...$fields,
            Textarea::make('description')->label(__('Description'))->rows(2)->maxLength(1000),
            Toggle::make('tasks')->label(__('Holds tasks'))->visible(in_array('VTODO', $switches, true)),
            Toggle::make('notes')->label(__('Holds notes'))->visible(in_array('VJOURNAL', $switches, true)),
        ];
    }

    /**
     * Country, then region, the language of the names and the types; the
     * name is filled in from the place, and can be changed.
     *
     * @return list<Component>
     */
    private function holidaySchema(): array
    {
        $catalog = app(HolidayCatalog::class);
        // A place fills in the name and the language, unless the user chose
        // their own (auto_name and auto_locale hold what was filled in).
        $prefill = function (Get $get, Set $set) use ($catalog): void {
            $region = $this->region(['country' => $get('country'), 'region' => $get('region')]);

            if ($region === '' || ! $catalog->exists($region)) {
                return;
            }

            $name = trim((string) $get('name'));

            if ($name === '' || $name === $get('auto_name')) {
                $set('name', __('Holidays: :place', ['place' => $catalog->label($region)]));
                $set('auto_name', __('Holidays: :place', ['place' => $catalog->label($region)]));
            }

            $locale = $get('locale');

            if (! is_string($locale) || $locale === $get('auto_locale') || ! array_key_exists($locale, $this->holidayLanguages($region))) {
                $set('locale', $catalog->defaultLocale($region));
                $set('auto_locale', $catalog->defaultLocale($region));
            }
        };

        return [
            Select::make('country')->label(__('Country'))->options(fn (): array => $catalog->countries())->searchable()->required()->live()
                ->afterStateUpdated(function (Get $get, Set $set) use ($prefill): void {
                    $set('region', null);
                    $prefill($get, $set);
                }),
            Select::make('region')->label(__('Region'))->placeholder(__('The whole country'))
                ->options(fn (Get $get): array => is_string($get('country')) ? $catalog->regions($get('country')) : [])
                ->visible(fn (Get $get): bool => is_string($get('country')) && $catalog->regions($get('country')) !== [])
                ->searchable()->live()->afterStateUpdated($prefill),
            Select::make('locale')->label(__('Language of the names'))->required()->selectablePlaceholder(false)
                ->options(fn (Get $get): array => $this->holidayLanguages($this->region(['country' => $get('country'), 'region' => $get('region')]), $get('locale'))),
            CheckboxList::make('types')->label(__('Holiday types'))->required()->options($this->holidayTypes()),
            TextInput::make('name')->label(__('Name'))->required()->maxLength(255),
            Hidden::make('auto_name')->dehydrated(false),
            Hidden::make('auto_locale')->dehydrated(false),
            ColorPicker::make('color')->label(__('Color'))->required()->regex(CollectionService::COLOR_PATTERN),
        ];
    }

    /**
     * The name, the color and the address books to read: the user's own
     * and those shared with them.
     *
     * @return list<Component>
     */
    private function birthdaySchema(): array
    {
        return [
            TextInput::make('name')->label(__('Name'))->required()->maxLength(255),
            ColorPicker::make('color')->label(__('Color'))->required()->regex(CollectionService::COLOR_PATTERN),
            CheckboxList::make('books')->label(__('Address books'))->required()->options(fn (): array => $this->birthdayBooks()),
        ];
    }

    /**
     * The address of the feed, the name, the color and how often it is
     * fetched; when editing, how the last refresh went.
     *
     * @return list<Component>
     */
    private function externalSchema(?CollectionRef $ref = null): array
    {
        $fields = [
            TextInput::make('url')->label(__('Address'))->required()->maxLength(FeedFetcher::MAX_URL_LENGTH)
                ->helperText(__('An https or webcal address of an iCalendar (.ics) feed, on the internet. A feed that needs a password cannot be added.')),
            TextInput::make('name')->label(__('Name'))->required()->maxLength(255),
            ColorPicker::make('color')->label(__('Color'))->required()->regex(CollectionService::COLOR_PATTERN),
            Select::make('minutes')->label(__('Refresh'))->required()->selectablePlaceholder(false)
                ->options([60 => __('Every hour'), 360 => __('Every 6 hours'), 1440 => __('Every day'), 10080 => __('Every week')]),
        ];

        if ($ref !== null) {
            $fields[] = TextEntry::make('status')->label(__('Last refresh'))->state(fn (): string => $this->externalStatus($ref));
        }

        return $fields;
    }

    private function externalStatus(CollectionRef $ref): string
    {
        try {
            $external = app(PortalCalendars::class)->external($this->calendarUser(), $ref->id);
        } catch (Throwable) {
            return '';
        }

        $success = $external->last_success_at === null ? __('Never') : PortalTime::dateTime($external->last_success_at);

        if ($external->last_error === null) {
            return __('Succeeded: :when.', ['when' => $success]);
        }

        return __('Failed: :reason Last success: :when.', ['reason' => FeedFailed::describe($external->last_error), 'when' => $success]);
    }

    /**
     * @return array<int, string>
     */
    private function birthdayBooks(): array
    {
        $options = [];

        foreach (app(BirthdayCalendarService::class)->readableBooks($this->calendarUser()) as $id => $ref) {
            $options[$id] = $ref->ownerName === null ? $ref->name : $ref->name.' ('.__('from :name', ['name' => $ref->ownerName]).')';
        }

        return $options;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<int>
     */
    private function bookIds(array $data): array
    {
        return array_values(array_map('intval', (array) ($data['books'] ?? [])));
    }

    /**
     * The form's values for a calendar the user sees.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function calendarForm(array $arguments): array
    {
        $ref = $this->calendarRef($arguments);

        if ($ref === null) {
            return [];
        }

        $values = ['name' => $ref->name, 'color' => self::formColor($ref->color), 'description' => $ref->description, 'tasks' => $ref->takes('VTODO'), 'notes' => $ref->takes('VJOURNAL'), 'timezone' => $ref->timezone];

        if ($ref->holiday && $ref->isOwner()) {
            try {
                $holiday = app(PortalCalendars::class)->holiday($this->calendarUser(), $ref->id);
            } catch (Throwable) {
                return $values;
            }

            $country = app(HolidayCatalog::class)->country($holiday->region);
            $values += [
                'country' => $country,
                'region' => $holiday->region === $country ? null : $holiday->region,
                'locale' => $holiday->locale,
                'types' => $holiday->types,
            ];
        }

        if ($ref->birthday && $ref->isOwner()) {
            try {
                $values['books'] = app(PortalCalendars::class)->birthday($this->calendarUser(), $ref->id)->addressbook_ids;
            } catch (Throwable) {
                return $values;
            }
        }

        if ($ref->external && $ref->isOwner()) {
            try {
                $external = app(PortalCalendars::class)->external($this->calendarUser(), $ref->id);
            } catch (Throwable) {
                return $values;
            }

            $values['url'] = app(ExternalCalendarService::class)->address($external) ?? '';
            $values['minutes'] = $external->refresh_minutes ?? ExternalCalendarService::DEFAULT_MINUTES;
        }

        return $values;
    }

    /**
     * The country's or region's own language, English and Russian, by the
     * Yasumi locale that names the holidays.
     *
     * @return array<string, string>
     */
    private function holidayLanguages(string $region, mixed $current = null): array
    {
        $catalog = app(HolidayCatalog::class);
        $options = [];
        $languages = [];
        $default = $region !== '' && $catalog->exists($region) ? $catalog->defaultLocale($region) : null;
        // A language chosen before (an edit) stays offered.
        $chosen = is_string($current) && $catalog->isLocale($current) ? $current : null;

        foreach ([$default, $chosen, 'en_US', 'ru_RU'] as $locale) {
            if ($locale === null) {
                continue;
            }

            $language = strtolower(explode('_', $locale)[0]);

            if (isset($languages[$language])) {
                continue;
            }

            $languages[$language] = true;
            $options[$locale] = mb_convert_case(Locale::getDisplayLanguage($locale, app()->getLocale()), MB_CASE_TITLE);
        }

        return $options;
    }

    /**
     * @return array<string, string>
     */
    private function holidayTypes(): array
    {
        $labels = ['official' => __('Official holiday'), 'observance' => __('Observance'), 'season' => __('Season'), 'bank' => __('Bank holiday'), 'other' => __('Other day')];

        return array_intersect_key($labels, array_flip(HolidayEvents::TYPES));
    }

    /**
     * The region code from the form: the region when one is chosen, else the
     * country.
     *
     * @param  array<string, mixed>  $data
     */
    private function region(array $data): string
    {
        $region = $data['region'] ?? null;

        return is_string($region) && $region !== '' ? $region : (is_string($data['country'] ?? null) ? $data['country'] : '');
    }

    private function changesText(HolidayChanges|BirthdayChanges|ExternalChanges|null $changes): string
    {
        if ($changes instanceof ExternalChanges && $changes->notModified) {
            return __('The feed has not changed.');
        }

        if ($changes === null || $changes->none()) {
            return __('Nothing changed.');
        }

        return __(':added added, :changed changed, :removed removed.', ['added' => $changes->added, 'changed' => $changes->changed, 'removed' => $changes->removed]);
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function deletionText(array $arguments): string
    {
        try {
            $summary = app(PortalCalendars::class)->summary($this->calendarUser(), (int) ($arguments['calendar'] ?? 0));
        } catch (Throwable) {
            return '';
        }

        $text = __('It is deleted on every device, with :events events, :tasks tasks and :notes notes.', $summary);

        if ($summary['sharees'] > 0) {
            $text .= ' '.trans_choice('The :count person it is shared with loses it too.|The :count people it is shared with lose it too.', $summary['sharees'], ['count' => $summary['sharees']]);
        }

        return $text;
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function calendarRef(array $arguments): ?CollectionRef
    {
        try {
            return app(PortalCollections::class)->find($this->calendarUser(), CollectionRef::CALENDAR, (int) ($arguments['calendar'] ?? 0));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function calendarLink(array $arguments): ?CalendarLink
    {
        try {
            return app(CalendarLinks::class)->find($this->calendarUser(), (int) ($arguments['calendar'] ?? 0));
        } catch (Throwable) {
            return null;
        }
    }

    private static function formColor(?string $color): string
    {
        return is_string($color) && preg_match('/^#[0-9A-Fa-f]{6}/', $color) === 1 ? strtoupper(substr($color, 0, 7)) : '#3B82F6';
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function zone(array $data): ?string
    {
        $zone = $data['timezone'] ?? null;

        return is_string($zone) && in_array($zone, timezone_identifiers_list(), true) ? $zone : null;
    }

    private function calendarUser(): User
    {
        return $this->user();
    }
}

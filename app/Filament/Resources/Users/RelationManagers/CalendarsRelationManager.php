<?php

namespace App\Filament\Resources\Users\RelationManagers;

use App\Filament\Resources\Users\CollectionShareAction;
use App\Models\CalendarInstance;
use App\Models\User;
use App\Services\Dav\CalendarHome;
use App\Services\Dav\CollectionService;
use App\Services\Holidays\HolidayCatalog;
use App\Services\UserService;
use App\Support\PanelErrorTranslator;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Number;
use InvalidArgumentException;
use Livewire\Attributes\On;

class CalendarsRelationManager extends RelationManager
{
    use OwnedCollections;

    protected static string $relationship = 'calendarInstances';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Calendars');
    }

    #[On('collection-shares-changed')]
    public function refreshShares(): void {}

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['calendar.holiday', 'calendar.birthday', 'calendar.external'])->withCount([
                'objects as events_count' => fn (Builder $objects): Builder => $objects->where('componenttype', 'VEVENT'),
                'objects as tasks_count' => fn (Builder $objects): Builder => $objects->where('componenttype', 'VTODO'),
                'objects as notes_count' => fn (Builder $objects): Builder => $objects->where('componenttype', 'VJOURNAL'),
            ]))
            ->columns([
                $this->wrappedColumn('uri', __('URI')),
                $this->wrappedColumn('displayname', __('Name'))
                    ->description(function (CalendarInstance $record): ?string {
                        $holiday = $record->calendar?->holiday;

                        if ($record->calendar?->external !== null) {
                            return __('External calendar');
                        }

                        if ($holiday === null) {
                            return $record->calendar?->birthday === null ? null : __('Birthdays from contacts');
                        }

                        return __('Holidays: :place', ['place' => app(HolidayCatalog::class)->label($holiday->region)]);
                    }),
                $this->countColumn('events_count', __('Events'), 'VEVENT'),
                $this->countColumn('tasks_count', __('Tasks'), 'VTODO')
                    ->visible(fn (): bool => $this->componentAllowed('VTODO')),
                $this->countColumn('notes_count', __('Notes'), 'VJOURNAL')
                    ->visible(fn (): bool => $this->componentAllowed('VJOURNAL')),
                CollectionShareAction::column(),
                $this->davPathColumn('calendars'),
            ])
            ->headerActions([
                Action::make('create')
                    ->label(__('Add Calendar'))
                    ->icon(Heroicon::OutlinedPlus)
                    ->modalSubmitActionLabel(__('Save'))
                    ->schema([
                        $this->uriField(false),
                        $this->displayNameField(),
                        $this->descriptionField(),
                        $this->colorField(),
                        $this->tasksField(),
                        $this->notesField(),
                    ])
                    ->action(function (array $data): void {
                        $owner = $this->owner();

                        try {
                            app(CollectionService::class)->createCalendar(
                                $owner,
                                (string) ($data['uri'] ?? ''),
                                (string) ($data['display_name'] ?? ''),
                                isset($data['description']) ? (string) $data['description'] : null,
                                (string) ($data['color'] ?? ''),
                                (bool) ($data['tasks'] ?? false),
                                (bool) ($data['notes'] ?? false),
                            );
                        } catch (InvalidArgumentException $exception) {
                            Notification::make()
                                ->danger()
                                ->title(__('Could not create the calendar'))
                                ->body(PanelErrorTranslator::translate($exception->getMessage()))
                                ->send();

                            throw new Halt;
                        }

                        Notification::make()
                            ->success()
                            ->title(__('Calendar created'))
                            ->send();
                    }),
            ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('edit')
                        ->label(__('Edit'))
                        ->icon(Heroicon::OutlinedPencilSquare)
                        ->modalSubmitActionLabel(__('Save'))
                        ->fillForm(function (CalendarInstance $record): array {
                            $record->loadMissing('calendar');
                            $components = (string) $record->calendar->components;

                            return [
                                'uri' => (string) $record->uri,
                                'display_name' => (string) $record->displayname,
                                'description' => (string) ($record->description ?? ''),
                                'color' => $this->formColor($record->calendarcolor),
                                'tasks' => str_contains($components, 'VTODO'),
                                'notes' => str_contains($components, 'VJOURNAL'),
                            ];
                        })
                        ->schema([
                            $this->uriField(true),
                            $this->displayNameField(),
                            $this->descriptionField(),
                            $this->colorField(),
                            $this->tasksField(),
                            $this->notesField(),
                        ])
                        ->action(function (CalendarInstance $record, array $data): void {
                            try {
                                app(CollectionService::class)->updateCalendar(
                                    $this->owner(),
                                    $record,
                                    (string) ($data['display_name'] ?? ''),
                                    isset($data['description']) ? (string) $data['description'] : null,
                                    (string) ($data['color'] ?? ''),
                                    (bool) ($data['tasks'] ?? false),
                                    (bool) ($data['notes'] ?? false),
                                );
                            } catch (InvalidArgumentException $exception) {
                                Notification::make()
                                    ->danger()
                                    ->title(__('Could not save the calendar'))
                                    ->body(PanelErrorTranslator::translate($exception->getMessage()))
                                    ->send();

                                throw new Halt;
                            }

                            Notification::make()
                                ->success()
                                ->title(__('Calendar saved'))
                                ->send();
                        }),
                    CollectionShareAction::make(),
                    CollectionShareAction::list(),
                    Action::make('delete')
                        ->label(__('Delete'))
                        ->icon(Heroicon::OutlinedTrash)
                        ->color('danger')
                        ->requiresConfirmation()
                        ->modalDescription(__('The calendar and its events, tasks, notes, and shares will be deleted.'))
                        ->action(function (CalendarInstance $record): void {
                            app(CollectionService::class)->deleteCalendar($this->owner(), $record);

                            Notification::make()
                                ->success()
                                ->title(__('Calendar deleted'))
                                ->send();
                        }),
                ])->iconButton(),
            ]);
    }

    private function uriField(bool $editing): TextInput
    {
        return $this->collectionUriField(
            $editing,
            UserService::DEFAULT_CALENDAR_URI,
            fn (User $owner): string => app(CollectionService::class)->suggestedCalendarUri($owner),
            fn (User $owner, string $uri): bool => app(CollectionService::class)->calendarUriTaken($owner, $uri),
            CalendarHome::RESERVED_NAMES,
        );
    }

    private function colorField(): ColorPicker
    {
        return ColorPicker::make('color')
            ->label(__('Color'))
            ->hex()
            ->required()
            ->regex(CollectionService::COLOR_PATTERN)
            ->default(fn (): string => UserService::DEFAULT_CALENDAR_COLOR)
            ->helperText(__('Use #RRGGBB.'));
    }

    private function tasksField(): Checkbox
    {
        return $this->componentField('tasks', __('Tasks (VTODO)'), 'VTODO');
    }

    private function notesField(): Checkbox
    {
        return $this->componentField('notes', __('Notes (VJOURNAL)'), 'VJOURNAL');
    }

    private function componentField(string $name, string $label, string $component): Checkbox
    {
        return Checkbox::make($name)
            ->label($label)
            ->default(fn (): bool => $this->componentAllowed($component))
            ->disabled(fn (): bool => ! $this->componentAllowed($component))
            ->dehydrated(fn (): bool => $this->componentAllowed($component));
    }

    /**
     * Stored items of one type. "—" when the calendar does not accept that
     * type and holds none; items kept from before the type was turned off
     * are still counted.
     */
    private function countColumn(string $name, string $label, string $component): TextColumn
    {
        return TextColumn::make($name)
            ->label($label)
            ->alignEnd()
            ->state(function (CalendarInstance $record) use ($name, $component): string {
                $count = (int) ($record->getAttribute($name) ?? 0);
                $accepted = str_contains((string) $record->calendar->components, $component);

                return $count === 0 && ! $accepted ? '—' : Number::format($count);
            });
    }

    private function componentAllowed(string $component): bool
    {
        return in_array($component, app(CollectionService::class)->allowedComponents(), true);
    }

    /**
     * DAVx5 and Apple store #RRGGBBAA, and a client may store nothing. The form
     * accepts #RRGGBB only, so start from the RGB part or the default color.
     */
    private function formColor(mixed $stored): string
    {
        $stored = is_string($stored) ? trim($stored) : '';

        if (preg_match('/^#[0-9A-Fa-f]{6}(?:[0-9A-Fa-f]{2})?$/', $stored) === 1) {
            return strtoupper(substr($stored, 0, 7));
        }

        return UserService::DEFAULT_CALENDAR_COLOR;
    }
}

<?php

namespace App\Filament\Portal;

use App\Filament\Auth\TwoFactorAuthentication;
use App\Models\User;
use App\Portal\PortalPage;
use App\Portal\PortalTime;
use App\Services\Mail\AccountMail;
use App\Services\Mail\OutboundMail;
use App\Services\Portal\CurrentPassword;
use App\Services\Portal\PortalLog;
use App\Services\UserService;
use App\Support\PanelErrorTranslator;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * The signed-in user's own settings: time zone, week numbers, the daily
 * agenda mail, the main password and two-factor sign-in. Every action reads the user from the session again, never from
 * the page's state.
 *
 * @property-read Schema $form
 */
class Account extends PortalPage
{
    protected static ?string $slug = 'account';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    public function getTitle(): string
    {
        return __('Account');
    }

    public function mount(): void
    {
        $user = $this->user();

        $this->form->fill([
            'timezone' => $user->timezone,
            'show_week_numbers' => $user->show_week_numbers,
            'work_hours_start' => PortalTime::workHours($user)[0],
            'work_hours_end' => PortalTime::workHours($user)[1],
            'default_event_minutes' => PortalTime::eventMinutes($user),
            'agenda_mail' => (bool) $user->agenda_mail,
        ]);
    }

    public function form(Schema $schema): Schema
    {
        $zones = timezone_identifiers_list();

        return $schema
            ->components([
                Section::make(__('Time'))
                    ->schema([
                        Select::make('timezone')
                            ->label(__('Time zone'))
                            ->options(array_combine($zones, $zones))
                            ->searchable()
                            ->nullable()
                            ->in($zones)
                            ->placeholder(fn (): string => __('Server default (:zone)', ['zone' => (string) config('nexusdav.default_timezone', 'UTC')]))
                            ->helperText(__("The portal shows times in this zone. Empty: the server's zone.")),
                        Toggle::make('show_week_numbers')
                            ->label(__('Show week numbers'))
                            ->helperText(__('ISO week numbers in the calendar.')),
                        Select::make('work_hours_start')
                            ->label(__('Working hours start'))
                            ->options(fn (): array => $this->hours(0, 23))
                            ->required()
                            ->selectablePlaceholder(false)
                            ->lt('work_hours_end'),
                        Select::make('work_hours_end')
                            ->label(__('Working hours end'))
                            ->options(fn (): array => $this->hours(1, 24))
                            ->required()
                            ->selectablePlaceholder(false)
                            ->gt('work_hours_start')
                            ->helperText(__('The calendar shades the hours outside working hours, and weekends.')),
                        Select::make('default_event_minutes')
                            ->label(__('Default event length'))
                            ->options(fn (): array => $this->eventLengths())
                            ->required()
                            ->selectablePlaceholder(false)
                            ->helperText(__('A new event ends this long after it starts.')),
                    ]),
                Section::make(__('Email'))
                    ->schema([
                        Toggle::make('agenda_mail')
                            ->label(__('Daily agenda by email'))
                            ->helperText(fn (): string => app(OutboundMail::class)->enabled()
                                ? __('Each morning, your events of the next seven days and your overdue tasks, to your email address.')
                                : __('Each morning, your events of the next seven days and your overdue tasks, to your email address. Outbound email is off on this server, so nothing is sent now.')),
                    ]),
            ])
            ->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([
                    Actions::make([
                        Action::make('save')
                            ->label(__('Save'))
                            ->submit('save')
                            ->keyBindings(['mod+s']),
                    ]),
                ]),
            TwoFactorAuthentication::section(),
        ]);
    }

    public function save(): void
    {
        $state = $this->form->getState();
        $user = $this->user();
        $timezone = $state['timezone'] ?? null;
        $start = (int) ($state['work_hours_start'] ?? 9);
        $end = (int) ($state['work_hours_end'] ?? 17);
        $minutes = (int) ($state['default_event_minutes'] ?? 60);

        $user->forceFill([
            'timezone' => is_string($timezone) && in_array($timezone, timezone_identifiers_list(), true) ? $timezone : null,
            'show_week_numbers' => (bool) ($state['show_week_numbers'] ?? false),
            'work_hours_start' => $start === 9 && $end === 17 ? null : $start,
            'work_hours_end' => $start === 9 && $end === 17 ? null : $end,
            'default_event_minutes' => $minutes === 60 ? null : $minutes,
            'agenda_mail' => (bool) ($state['agenda_mail'] ?? false),
        ])->save();

        PortalLog::info('Portal account settings saved', ['username' => $user->username]);

        Notification::make()
            ->success()
            ->title(__('Saved'))
            ->send();
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('changePassword')
                ->label(__('Change password'))
                ->icon(Heroicon::OutlinedKey)
                ->modalDescription(__('Your other sessions are signed out. Devices that sync with an app password are not affected.'))
                ->schema([
                    TextInput::make('current_password')
                        ->label(__('Current password'))
                        ->password()
                        ->revealable()
                        ->required()
                        ->autocomplete('current-password')
                        ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                            if (! $this->currentPasswordMatches(is_string($value) ? $value : '')) {
                                $fail(__('The current password is not correct.'));
                            }
                        }),
                    TextInput::make('password')
                        ->label(__('New password'))
                        ->password()
                        ->revealable()
                        ->required()
                        ->minLength(UserService::MIN_PASSWORD_LENGTH)
                        ->confirmed()
                        ->autocomplete('new-password')
                        ->helperText(__('At least :count characters.', ['count' => UserService::MIN_PASSWORD_LENGTH])),
                    TextInput::make('password_confirmation')
                        ->label(__('Confirm password'))
                        ->password()
                        ->revealable()
                        ->required()
                        ->dehydrated(false)
                        ->autocomplete('new-password'),
                ])
                ->action(function (array $data): void {
                    $this->changePassword((string) ($data['password'] ?? ''));
                }),
            Action::make('emailPasswordLink')
                ->label(__('Email me a password link'))
                ->icon(Heroicon::OutlinedEnvelope)
                ->color('gray')
                ->visible(fn (): bool => app(AccountMail::class)->enabled())
                ->requiresConfirmation()
                ->modalIcon(Heroicon::OutlinedEnvelope)
                ->modalDescription(fn (): string => __('For when you do not know the current password. The link goes to :address and works once, for 60 minutes.', ['address' => (string) $this->user()->email]))
                ->modalSubmitActionLabel(__('Send'))
                ->action(fn () => $this->emailPasswordLink()),
        ];
    }

    private function emailPasswordLink(): void
    {
        if (app(AccountMail::class)->sendPasswordLink($this->user(), 'portal')) {
            Notification::make()
                ->success()
                ->title(__('Password link sent'))
                ->body(__('Open it within 60 minutes.'))
                ->send();

            return;
        }

        $this->notifyError(__('No password link was sent'), __('A link was sent a moment ago, or too many were sent this hour. Try again later.'));
    }

    private function changePassword(#[SensitiveParameter] string $password): void
    {
        $user = $this->user();

        try {
            app(UserService::class)->update($user, ['password' => $password]);
        } catch (InvalidArgumentException $exception) {
            $this->notifyError(__('Could not change the password'), PanelErrorTranslator::translate($exception->getMessage()));

            throw new Halt;
        }

        $user->refresh();
        $guard = Filament::auth();

        // This session stays signed in; the others no longer match the
        // password (AuthenticateSession) and their rows are removed now.
        if (method_exists($guard, 'hashPasswordForCookie')) {
            session()->put('password_hash_'.Filament::getAuthGuard(), $guard->hashPasswordForCookie($user->getAuthPassword()));
        }

        if (config('session.driver') === 'database') {
            DB::table((string) config('session.table', 'sessions'))
                ->where('user_id', $user->getKey())
                ->where('id', '!=', session()->getId())
                ->delete();
        }

        PortalLog::info('Portal password changed', ['username' => $user->username]);

        Notification::make()
            ->success()
            ->title(__('Password changed'))
            ->body(__('Your other sessions are signed out.'))
            ->send();
    }

    /**
     * Wrong answers count toward the sign-in limit of this account, so the
     * form cannot be used to guess the password.
     */
    private function currentPasswordMatches(#[SensitiveParameter] string $password): bool
    {
        return app(CurrentPassword::class)->matches($this->user(), $password);
    }

    /**
     * @return array<int, string>
     */
    private function hours(int $from, int $to): array
    {
        $twelve = config('nexusdav.time_format') === '12';

        return collect(range($from, $to))->mapWithKeys(fn (int $hour): array => [$hour => $twelve
            ? (($hour % 12 ?: 12).':00 '.($hour % 24 < 12 ? 'AM' : 'PM'))
            : sprintf('%02d:00', $hour)])->all();
    }

    /**
     * One label for each of PortalTime::EVENT_LENGTHS.
     *
     * @return array<int, string>
     */
    private function eventLengths(): array
    {
        return [
            15 => __('15 minutes'),
            30 => __('30 minutes'),
            45 => __('45 minutes'),
            60 => __('1 hour'),
            90 => __('1 hour 30 minutes'),
            120 => __('2 hours'),
            180 => __('3 hours'),
            240 => __('4 hours'),
        ];
    }

    private function user(): User
    {
        $user = Filament::auth()->user();

        abort_unless($user instanceof User, 403);

        return $user;
    }
}

<?php

namespace App\Filament\Pages;

use App\Models\User;
use App\Services\Mail\MailMessage;
use App\Services\Mail\MailTemplates;
use App\Services\Mail\OutboundMail;
use App\Services\SettingsService;
use App\Support\LocaleCatalog;
use App\Support\ScheduledTaskLabels;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Livewire\Attributes\Url;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Outbound email (PR 114): Delivery (the SMTP account and a test message),
 * Notices (the sign-in and lockout switches) and Templates (the uploaded
 * Markdown that replaces the built-in text of a mail).
 */
class Email extends SettingsPage implements HasTable
{
    use InteractsWithTable;

    public const TESTS_PER_HOUR = 10;

    public const DELIVERY = 'delivery';

    public const NOTICES = 'notices';

    public const TEMPLATES = 'templates';

    #[Url]
    public string $tab = self::DELIVERY;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedEnvelope;

    protected static ?int $navigationSort = 4;

    protected static ?string $slug = 'email';

    public static function getNavigationLabel(): string
    {
        return __('Email');
    }

    public function getTitle(): string
    {
        return __('Email');
    }

    /**
     * @return list<string>
     */
    protected function settingKeys(): array
    {
        return [
            'mail',
            'smtp_host',
            'smtp_port',
            'smtp_encryption',
            'smtp_username',
            'smtp_password',
            'mail_from_address',
            'mail_from_name',
            'mail_login',
            'mail_lockout',
        ];
    }

    /**
     * @return list<Component>
     */
    protected function beforeForm(): array
    {
        return [
            Tabs::make(__('Email'))
                ->key('emailTabs')
                ->livewireProperty('tab')
                ->tabPanels(false)
                ->contained(false)
                ->tabs([
                    self::DELIVERY => Tab::make(__('Delivery'))->icon(Heroicon::OutlinedPaperAirplane),
                    self::NOTICES => Tab::make(__('Notices'))->icon(Heroicon::OutlinedBell),
                    self::TEMPLATES => Tab::make(__('Templates'))->icon(Heroicon::OutlinedDocumentText),
                ]),
        ];
    }

    protected function showsForm(): bool
    {
        return $this->tab !== self::TEMPLATES;
    }

    /**
     * @return list<Component>
     */
    protected function afterForm(): array
    {
        return [EmbeddedTable::make()->visible(fn (): bool => $this->tab === self::TEMPLATES)];
    }

    public function form(Schema $schema): Schema
    {
        $mailOn = fn (Get $get): bool => (bool) $get('mail');

        return $schema
            ->components([
                Section::make(__('SMTP account'))
                    ->description(__('One SMTP account sends every mail of this server, through the queue worker. A change applies to the next mail.'))
                    ->columns(2)
                    ->visible(fn (): bool => $this->tab === self::DELIVERY)
                    ->schema([
                        $this->lockable(
                            Toggle::make('mail')
                                ->label(__('Outbound email'))
                                ->helperText(__('Off: nothing is queued or sent, and the rest of the server works as before.'))
                                ->live()
                                ->columnSpanFull(),
                            'mail',
                        ),
                        $this->lockable(
                            TextInput::make('smtp_host')
                                ->label(__('SMTP server'))
                                ->maxLength(255)
                                ->live(onBlur: true)
                                ->required($mailOn),
                            'smtp_host',
                        ),
                        $this->lockable($this->number('smtp_port', __('Port')), 'smtp_port'),
                        $this->lockable(
                            Select::make('smtp_encryption')
                                ->label(__('Encryption'))
                                ->options(OutboundMail::encryptions())
                                ->required()
                                ->selectablePlaceholder(false)
                                ->live()
                                ->helperText(__('STARTTLS usually uses port 587, TLS port 465. None sends the password and the mail unencrypted.')),
                            'smtp_encryption',
                        ),
                        $this->lockable(
                            TextInput::make('smtp_username')
                                ->label(__('Username'))
                                ->maxLength(255)
                                ->autocomplete(false)
                                ->helperText(__('Empty: the server is used without signing in.')),
                            'smtp_username',
                        ),
                        $this->lockable(
                            TextInput::make('smtp_password')
                                ->label(__('Password'))
                                ->password()
                                ->revealable()
                                ->maxLength(255)
                                ->autocomplete('new-password')
                                ->live(onBlur: true)
                                ->belowContent($this->helperWithWarning(
                                    fn (): string => app(SettingsService::class)->isSaved('smtp_password')
                                        ? __('A password is saved, encrypted. Leave this empty to keep it.')
                                        : __('Stored encrypted. It is never shown again and is not in the settings file.'),
                                    __('The SMTP password is sent unencrypted.'),
                                    fn (Get $get): bool => OutboundMail::sendsPasswordInClear((string) $get('smtp_encryption'), (string) $get('smtp_host'))
                                        && (filled($get('smtp_password')) || filled(app(SettingsService::class)->get('smtp_password'))),
                                )),
                            'smtp_password',
                        ),
                        $this->lockable(
                            TextInput::make('mail_from_address')
                                ->label(__('From address'))
                                ->email()
                                ->maxLength(255)
                                ->required($mailOn),
                            'mail_from_address',
                        ),
                        $this->lockable(
                            TextInput::make('mail_from_name')
                                ->label(__('From name'))
                                ->maxLength(100),
                            'mail_from_name',
                        ),
                        Actions::make([
                            Action::make('sendTestMail')
                                ->label(__('Send a test message'))
                                ->icon(Heroicon::OutlinedPaperAirplane)
                                ->color('gray')
                                ->tooltip(__('Uses the saved settings. Sends one message to your own email address.'))
                                ->action(fn () => $this->sendTestMail()),
                        ])->key('emailActions')->columnSpanFull(),
                    ]),
                Section::make(__('Notices to users'))
                    ->description(__('Share notices, invitations and reminders are sent while outbound email is on. The daily agenda and the admin summary are scheduled tasks.'))
                    ->visible(fn (): bool => $this->tab === self::NOTICES)
                    ->schema([
                        $this->lockable(
                            Toggle::make('mail_login')
                                ->label(__('Sign-in notices'))
                                ->helperText(__('One mail to the user on each sign-in to the admin panel or the portal. Not for devices that sync.')),
                            'mail_login',
                        ),
                        $this->lockable(
                            Toggle::make('mail_lockout')
                                ->label(__('Lockout notices'))
                                ->helperText(__('One mail to the user when too many wrong passwords block sign-ins to the account.')),
                            'mail_lockout',
                        ),
                    ]),
            ])
            ->statePath('data');
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->templateRows())
            ->paginated(false)
            ->heading(__('Email templates'))
            ->description(__('A template replaces the built-in text of one kind of mail. For each recipient the template in their language is used, then the one for any language, then the built-in text.'))
            ->emptyStateHeading(__('No templates'))
            ->emptyStateDescription(__('Every mail uses its built-in text.'))
            ->headerActions([$this->uploadAction()])
            ->columns([
                TextColumn::make('name')
                    ->label(__('Mail'))
                    ->state(fn (array $record): string => MailTemplates::label($record['name']))
                    ->description(fn (array $record): string => $record['name']),
                TextColumn::make('locale')
                    ->label(__('Language'))
                    ->state(fn (array $record): string => MailTemplates::languageLabel($record['locale'])),
                TextColumn::make('body')
                    ->label(__('Text'))
                    ->state(fn (array $record): string => Str::limit((string) preg_replace('/\s+/u', ' ', $record['body']), 160))
                    ->wrap(),
                TextColumn::make('updated_at')
                    ->label(__('Updated'))
                    ->state(fn (array $record): string => ScheduledTaskLabels::when(CarbonImmutable::parse($record['updated_at']))),
            ])
            ->recordActions([
                Action::make('preview')
                    ->label(__('Preview'))
                    ->icon(Heroicon::OutlinedEye)
                    ->iconButton()
                    ->tooltip(__('Preview'))
                    ->modalHeading(fn (array $record): string => __('Preview: :name', ['name' => MailTemplates::label($record['name'])]))
                    ->modalDescription(__('Filled with sample values. Nothing is sent.'))
                    ->modalWidth(Width::ThreeExtraLarge)
                    ->modalContent(fn (array $record): View => $this->preview($record))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel(__('Close')),
                Action::make('sendTest')
                    ->label(__('Send test'))
                    ->icon(Heroicon::OutlinedPaperAirplane)
                    ->iconButton()
                    ->tooltip(__('Send test'))
                    ->action(fn (array $record) => $this->sendTemplateTest($record)),
                Action::make('download')
                    ->label(__('Download'))
                    ->icon(Heroicon::OutlinedArrowDownTray)
                    ->iconButton()
                    ->tooltip(__('Download'))
                    ->action(fn (array $record): StreamedResponse => $this->download($record)),
                Action::make('remove')
                    ->label(__('Remove'))
                    ->icon(Heroicon::OutlinedTrash)
                    ->iconButton()
                    ->tooltip(__('Remove'))
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading(__('Remove this template?'))
                    ->modalDescription(__('The next mail of this kind uses the built-in text again.'))
                    ->action(function (array $record): void {
                        if (app(MailTemplates::class)->remove((int) $record['id'])) {
                            Log::info('Email template removed', ['admin' => $this->adminName(), 'template' => $record['name'], 'locale' => $record['locale']]);
                            Notification::make()->success()->title(__('Removed'))->send();
                        }

                        $this->flushCachedTableRecords();
                    }),
            ]);
    }

    private function uploadAction(): Action
    {
        $names = [];

        foreach (array_keys(MailTemplates::DEFINITIONS) as $name) {
            $names[$name] = $name.' — '.MailTemplates::label($name);
        }

        return Action::make('uploadTemplate')
            ->label(__('Upload template'))
            ->icon(Heroicon::OutlinedArrowUpTray)
            ->modalHeading(__('Upload an email template'))
            ->modalDescription(__('A Markdown file, .md or .txt, UTF-8, at most 32 KB. The first line may be "Subject: …". A template with the same name and language is replaced.'))
            ->schema([
                Select::make('name')
                    ->label(__('Name'))
                    ->options($names)
                    ->required()
                    ->live()
                    ->helperText(fn (Get $get): ?string => is_string($get('name')) && isset(MailTemplates::DEFINITIONS[$get('name')])
                        ? __('Placeholders: :list', ['list' => MailTemplates::placeholders($get('name'))])
                        : null),
                Select::make('locale')
                    ->label(__('Language'))
                    ->options(['any' => __('Any')] + app(LocaleCatalog::class)->all())
                    ->default('any')
                    ->required()
                    ->selectablePlaceholder(false),
                FileUpload::make('file')
                    ->label(__('File'))
                    ->maxSize(MailTemplates::MAX_BYTES / 1024)
                    ->storeFiles(false)
                    ->required(),
            ])
            ->action(function (array $data, Action $action): void {
                $this->upload($data, $action);
            });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function upload(array $data, Action $action): void
    {
        $file = $data['file'] ?? null;
        $file = is_array($file) ? reset($file) : $file;
        $name = is_string($data['name'] ?? null) ? $data['name'] : '';
        $locale = ($data['locale'] ?? 'any') === 'any' ? '' : (string) $data['locale'];

        try {
            if (! $file instanceof UploadedFile || ! in_array(strtolower($file->getClientOriginalExtension()), ['md', 'txt'], true)) {
                throw new InvalidArgumentException(__('Choose a .md or .txt file.'));
            }

            app(MailTemplates::class)->save($name, $locale, (string) file_get_contents($file->getRealPath()));
        } catch (InvalidArgumentException $exception) {
            Notification::make()->danger()->title(__('Could not save the template'))->body($exception->getMessage())->send();
            $action->halt();

            return;
        }

        Log::info('Email template saved', ['admin' => $this->adminName(), 'template' => $name, 'locale' => $locale]);
        Notification::make()->success()->title(__('Template saved'))->send();
        $this->flushCachedTableRecords();
    }

    /**
     * @param  array{id: int, name: string, locale: string, body: string, updated_at: string}  $record
     */
    private function preview(array $record): View
    {
        $locale = $this->sampleLocale($record['locale']);

        try {
            $filled = app(MailTemplates::class)->preview($record['name'], $record['body'], $locale);
        } catch (InvalidArgumentException $exception) {
            return view('filament.pages.email-template-preview', ['error' => $exception->getMessage(), 'subject' => '', 'text' => '', 'html' => '']);
        }

        return view('filament.pages.email-template-preview', [
            'error' => null,
            'subject' => $filled['subject'] ?? __('The built-in subject'),
            'text' => $filled['text'],
            'html' => MailTemplates::styled($filled['html']),
        ]);
    }

    /**
     * One message with the sample values, to the signed-in admin only.
     *
     * @param  array{id: int, name: string, locale: string, body: string, updated_at: string}  $record
     */
    private function sendTemplateTest(array $record): void
    {
        $mail = app(OutboundMail::class);
        $user = $this->testRecipient($mail);

        if ($user === null) {
            return;
        }

        $key = 'nexusdav-template-test:'.$user->getKey();

        if (RateLimiter::tooManyAttempts($key, self::TESTS_PER_HOUR)) {
            Notification::make()->warning()->title(__('Too many test messages'))->body(__('At most ten test messages an hour. Try again later.'))->send();

            return;
        }

        $locale = $this->sampleLocale($record['locale']);

        try {
            $filled = app(MailTemplates::class)->preview($record['name'], $record['body'], $locale);
        } catch (InvalidArgumentException $exception) {
            Notification::make()->danger()->title(__('Could not send'))->body($exception->getMessage())->send();

            return;
        }

        RateLimiter::hit($key, 3600);
        $message = new MailMessage('template-test', (string) $user->email, $filled['subject'] ?? MailTemplates::label($record['name']), $filled['text']);
        $message->html = MailTemplates::document($filled['html']);

        if (! $mail->queue($message)) {
            Notification::make()->danger()->title(__('Could not send'))->send();

            return;
        }

        Log::info('Email template test queued', ['admin' => $user->username, 'template' => $record['name']]);
        Notification::make()
            ->success()
            ->title(__('Test message queued'))
            ->body(__('It goes to :address when the queue worker takes it.', ['address' => $user->email]))
            ->send();
    }

    /**
     * @param  array{id: int, name: string, locale: string, body: string, updated_at: string}  $record
     */
    private function download(array $record): StreamedResponse
    {
        $body = $record['body'];
        $file = $record['name'].($record['locale'] === '' ? '' : '.'.$record['locale']).'.md';

        return response()->streamDownload(static function () use ($body): void {
            echo $body;
        }, $file, ['Content-Type' => 'text/markdown; charset=utf-8']);
    }

    /**
     * @return array<int, array{id: int, name: string, locale: string, body: string, updated_at: string}>
     */
    private function templateRows(): array
    {
        $rows = [];

        foreach (app(MailTemplates::class)->rows() as $row) {
            $rows[$row['id']] = $row;
        }

        return $rows;
    }

    private function sampleLocale(string $locale): string
    {
        return $locale !== '' ? $locale : $this->panelLocale();
    }

    private function sendTestMail(): void
    {
        $mail = app(OutboundMail::class);
        $user = $this->testRecipient($mail);

        if ($user === null) {
            return;
        }

        $failure = $mail->sendTest($user);

        if ($failure === null) {
            Notification::make()
                ->success()
                ->title(__('Test message sent'))
                ->body(__('Sent to :address. Check that it arrived.', ['address' => $user->email]))
                ->send();

            return;
        }

        [$title, $body] = match ($failure) {
            OutboundMail::SIGN_IN => [__('The mail server refused the sign-in'), __('Check the username and the password.')],
            OutboundMail::ADDRESS => [__('The mail server refused the address'), __('Check the From address and your own email address.')],
            default => [__('Could not connect to the mail server'), __('Check the server, the port and the encryption.')],
        };

        Notification::make()->danger()->title($title)->body($body)->send();
    }

    /**
     * The signed-in admin a test message goes to; null, after saying so, when
     * outbound email is off.
     */
    private function testRecipient(OutboundMail $mail): ?User
    {
        $user = Filament::auth()->user();

        if (! $user instanceof User) {
            return null;
        }

        if (! $mail->enabled()) {
            Notification::make()
                ->warning()
                ->title(__('Outbound email is off'))
                ->body(__('Turn it on, fill in the SMTP server and the From address, and save first.'))
                ->send();

            return null;
        }

        return $user;
    }
}

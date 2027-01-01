<?php

namespace App\Providers;

use App\Models\User;
use App\Portal\Import\ManagesImports;
use App\Portal\PortalApps;
use App\Portal\PortalState;
use App\Portal\PortalTime;
use App\Providers\Filament\PanelSetup;
use App\Services\AuthThrottle;
use App\Services\Dav\AddressBookBackend;
use App\Services\Dav\CalendarBackend;
use App\Services\Dav\DavAuthBackend;
use App\Services\Dav\ItemTrash;
use App\Services\DiagnosticEventWriter;
use App\Services\External\CurlFeedTransport;
use App\Services\External\FeedTransport;
use App\Services\Mail\AccountMail;
use App\Services\Mail\Invitations;
use App\Services\Portal\PortalLog;
use App\Services\Push\PushChanges;
use App\Services\Push\PushKeys;
use App\Services\Push\PushResolver;
use App\Services\Push\PushSender;
use App\Services\Push\SystemPushResolver;
use App\Services\Push\WebPushSender;
use App\Services\ResetGate;
use App\Services\SettingsService;
use App\Support\LocaleCatalog;
use App\Support\PanelSessions;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Filament\Schemas\Schema;
use Filament\Support\Facades\FilamentTimezone;
use Filament\Tables\Table;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(DavAuthBackend::class);
        $this->app->singleton(SettingsService::class);
        $this->app->singleton(LocaleCatalog::class);
        $this->app->singleton(PortalApps::class);
        $this->app->singleton(PortalState::class);

        // The portal's stores and readers use the backends DAV uses.
        $this->app->bind(CalendarBackend::class, fn (): CalendarBackend => new CalendarBackend(DB::connection()->getPdo()));
        $this->app->bind(AddressBookBackend::class, fn (): AddressBookBackend => new AddressBookBackend(DB::connection()->getPdo()));

        // Per request, and per job in the queue worker.
        $this->app->scoped(PushKeys::class);
        $this->app->scoped(PushChanges::class);
        $this->app->scoped(ResetGate::class);
        $this->app->scoped(Invitations::class);
        $this->app->scoped(ItemTrash::class);
        $this->app->bind(PushSender::class, WebPushSender::class);
        $this->app->bind(PushResolver::class, SystemPushResolver::class);
        $this->app->bind(FeedTransport::class, CurlFeedTransport::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Saved panel settings replace config defaults before anything reads them.
        $this->app->make(SettingsService::class)->apply();

        Event::listen(Failed::class, function (Failed $event): void {
            app(DiagnosticEventWriter::class)->recordPanel($event);
            app(AuthThrottle::class)->hitAddress();

            // A wrong password or code counts for the account; the right
            // password on a panel the user may not open does not.
            if (request()->attributes->get('nexusdav.panel_auth_failure') !== 'panel') {
                $typed = $event->credentials['email'] ?? $event->credentials['username'] ?? '';
                app(AuthThrottle::class)->hitAccount($event->user instanceof User ? $event->user->username : (is_string($typed) ? $typed : ''));
            }
        });

        // Only the panels' sign-in pages sign in through the guard; DAV does not.
        Event::listen(Login::class, function (Login $event): void {
            $panel = (string) Filament::getCurrentOrDefaultPanel()->getId();

            PanelSessions::signedIn($panel);

            if ($panel === 'portal' && $event->user instanceof User) {
                PortalLog::info('Portal sign-in', ['username' => $event->user->username]);
            }

            if ($event->user instanceof User) {
                app(AccountMail::class)->signedIn($event->user, $panel);
            }
        });

        PanelSetup::configureNotifications();

        // The portal's Import ICS and Import VCF (PR 63) pass the file through
        // Livewire's temporary uploads: up to the import limit, and long
        // enough for a slow link.
        config([
            'livewire.temporary_file_upload.rules' => ['required', 'file', 'max:'.(int) floor(ManagesImports::importLimit() / 1024)],
            'livewire.temporary_file_upload.max_upload_time' => 30,
        ]);

        $this->configurePanelTime();
    }

    /**
     * The panel shows times in the server time zone, in the configured
     * 12- or 24-hour format, and pickers start the week on the configured
     * day. Closures read config when used, so a saved change applies to the
     * next request without a restart.
     */
    private function configurePanelTime(): void
    {
        // The portal shows times in the signed-in user's zone (PortalTime).
        FilamentTimezone::set(fn (): string => Filament::getCurrentPanel()?->getId() === 'portal'
            ? PortalTime::timezone()
            : (string) config('nexusdav.default_timezone', 'UTC'));

        $twelveHour = fn (): bool => config('nexusdav.time_format') === '12';

        Table::configureUsing(function (Table $table) use ($twelveHour): void {
            $table
                ->defaultDateTimeDisplayFormat(fn (): string => $twelveHour() ? 'M j, Y g:i:s A' : 'M j, Y H:i:s')
                ->defaultTimeDisplayFormat(fn (): string => $twelveHour() ? 'g:i:s A' : 'H:i:s');
        });

        Schema::configureUsing(function (Schema $schema) use ($twelveHour): void {
            $schema
                ->defaultDateTimeDisplayFormat(fn (): string => $twelveHour() ? 'M j, Y g:i:s A' : 'M j, Y H:i:s')
                ->defaultTimeDisplayFormat(fn (): string => $twelveHour() ? 'g:i:s A' : 'H:i:s');
        });

        DateTimePicker::configureUsing(function (DateTimePicker $picker) use ($twelveHour): void {
            // The browser's own picker (Filament's default) follows the browser's
            // language, not these settings.
            $picker
                ->native(false)
                ->seconds(false)
                ->defaultDateTimeDisplayFormat(fn (): string => $twelveHour() ? 'M j, Y g:i A' : 'M j, Y H:i')
                ->defaultDateTimeWithSecondsDisplayFormat(fn (): string => $twelveHour() ? 'M j, Y g:i:s A' : 'M j, Y H:i:s')
                ->defaultTimeDisplayFormat(fn (): string => $twelveHour() ? 'g:i A' : 'H:i')
                ->defaultTimeWithSecondsDisplayFormat(fn (): string => $twelveHour() ? 'g:i:s A' : 'H:i:s')
                ->firstDayOfWeek((int) config('nexusdav.week_start', 1));
        });
    }
}

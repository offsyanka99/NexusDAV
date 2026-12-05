<?php

namespace App\Providers\Filament;

use App\Filament\Auth\Login;
use App\Filament\Auth\RequestPasswordLink;
use App\Filament\Auth\SetPassword;
use App\Filament\Pages\TwoFactor;
use App\Http\Controllers\Admin\BackupDownloadController;
use App\Services\Portal\PortalConfig;
use Filament\Actions\Action;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Route;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return PanelSetup::apply(
            $panel
                ->default()
                ->id('admin')
                ->path('admin')
                ->login(Login::class)
                ->passwordReset(RequestPasswordLink::class, SetPassword::class)
                ->brandName('NexusDAV'),
        )
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->authenticatedRoutes(function (): void {
                Route::get('backups/{name}', BackupDownloadController::class)
                    ->where('name', '[A-Za-z0-9.-]+')
                    ->name('backups.download');
            })
            ->userMenuItems([
                Action::make('twoFactor')
                    ->label(fn (): string => __('Two-factor sign-in'))
                    ->icon(Heroicon::OutlinedShieldCheck)
                    ->url(fn (): string => TwoFactor::getUrl()),
                PanelSetup::languageAction(),
                Action::make('portal')
                    ->label(fn (): string => __('User portal'))
                    ->icon(Heroicon::OutlinedHome)
                    ->url(fn (): string => url('/'))
                    ->visible(fn (): bool => PortalConfig::enabled()),
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            // The Dashboard shows only the widgets discovered above (status,
            // services, counts, needs attention). Filament's defaults are dropped.
            ->widgets([]);
    }
}

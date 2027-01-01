<?php

namespace App\Providers\Filament;

use App\Filament\Auth\PortalLogin;
use App\Filament\Auth\RequestPasswordLink;
use App\Filament\Auth\SetPassword;
use App\Filament\Portal\Account;
use App\Filament\Portal\AgentAccess;
use App\Filament\Portal\AppPasswords;
use App\Http\Controllers\Portal\AttachmentDownloadController;
use App\Http\Controllers\Portal\CollectionExportController;
use App\Http\Controllers\Portal\ContactCardController;
use App\Http\Controllers\Portal\ContactPhotoController;
use App\Http\Controllers\Portal\FileDownloadController;
use App\Http\Controllers\Portal\FilePreviewController;
use App\Http\Controllers\Portal\FileUploadController;
use App\Http\Middleware\RequirePortal;
use App\Models\User;
use App\Portal\PortalApps;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Route;

/**
 * The user portal: a second panel at the root of the server, beside /admin.
 * Filament's default panel stays admin (console, queued notifications and
 * tests use the default panel). Every portal URL is a top-level slug, so it
 * must never be one of RESERVED_SLUGS.
 */
class PortalPanelProvider extends PanelProvider
{
    /**
     * First path segments that belong to the server, never to a portal page.
     */
    public const RESERVED_SLUGS = ['admin', 'dav', 'health', 'up', 'metrics', 'ical', 'mcp', '.well-known', 'livewire*', 'filament', 'build', 'css', 'js', 'fonts', 'storage'];

    public function panel(Panel $panel): Panel
    {
        return PanelSetup::apply(
            $panel
                ->id('portal')
                ->path('')
                // Before the session: with the switch off nothing of the portal runs.
                ->middleware([RequirePortal::class], isPersistent: true)
                ->login(PortalLogin::class)
                ->passwordReset(RequestPasswordLink::class, SetPassword::class)
                ->brandName('NexusDAV'),
        )
            ->topNavigation()
            ->viteTheme('resources/css/filament/portal/theme.css')
            ->discoverPages(in: app_path('Filament/Portal'), for: 'App\Filament\Portal')
            // Files (PR 60 and 61): a streamed download and chunked uploads, outside Livewire.
            ->authenticatedRoutes(function (): void {
                Route::get('files/download', FileDownloadController::class)->name('files.download');
                // View of an image, a PDF or a video (PR 104 and 105).
                Route::get('files/preview', FilePreviewController::class)->name('files.preview');
                // Export of a calendar or an address book (PR 62).
                Route::get('calendar/export', [CollectionExportController::class, 'calendar'])->name('calendar.export');
                Route::get('contacts/export', [CollectionExportController::class, 'addressBook'])->name('contacts.export');
                Route::get('contacts/card', ContactCardController::class)->name('contacts.card');
                Route::get('contacts/photo', ContactPhotoController::class)->name('contacts.photo');
                // A file attached to an event, task, note or contact.
                Route::get('attachment', AttachmentDownloadController::class)->name('attachment');
                // Chunked uploads (PR 61); the id is the upload's, never a file name.
                Route::post('files/uploads', [FileUploadController::class, 'start'])->name('files.uploads.start');
                Route::get('files/uploads/{upload}', [FileUploadController::class, 'status'])->name('files.uploads.status');
                Route::put('files/uploads/{upload}', [FileUploadController::class, 'chunk'])->name('files.uploads.chunk');
                Route::delete('files/uploads/{upload}', [FileUploadController::class, 'cancel'])->name('files.uploads.cancel');
            })
            // The apps' pages (PortalApps), wherever they are; the navigation follows them.
            ->pages(app(PortalApps::class)->pages())
            ->userMenuItems([
                Action::make('account')
                    ->label(fn (): string => __('Account'))
                    ->icon(Heroicon::OutlinedUserCircle)
                    ->url(fn (): string => Account::getUrl()),
                Action::make('appPasswords')
                    ->label(fn (): string => __('App passwords'))
                    ->icon(Heroicon::OutlinedKey)
                    ->url(fn (): string => AppPasswords::getUrl()),
                Action::make('agentAccess')
                    ->label(fn (): string => __('AI agents'))
                    ->icon(Heroicon::OutlinedSparkles)
                    ->url(fn (): string => AgentAccess::getUrl())
                    ->visible(fn (): bool => AgentAccess::canAccess()),
                PanelSetup::languageAction(),
                Action::make('admin')
                    ->label(fn (): string => __('Admin panel'))
                    ->icon(Heroicon::OutlinedWrenchScrewdriver)
                    ->url(fn (): string => (string) Filament::getPanel('admin')->getUrl())
                    ->visible(function (): bool {
                        $user = Filament::auth()->user();

                        return $user instanceof User && $user->canAccessPanel(Filament::getPanel('admin'));
                    }),
            ])
            ->widgets([]);
    }
}

<?php

namespace App\Portal;

use App\Models\User;
use App\Services\Portal\Exceptions\ChangedElsewhere;
use App\Services\Portal\PortalErrors;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;
use Throwable;

/**
 * Base of every user portal page. Access, the navigation entry and the
 * title come from the page's app in the registry (PortalApps): a page of an
 * app whose switch is off answers 404, as an unknown address would. A page
 * of no app (Account, App passwords) is open to every portal user.
 * Dates are shown with PortalTime, in the user's time zone.
 */
abstract class PortalPage extends Page
{
    public static function portalApp(): ?PortalApp
    {
        return app(PortalApps::class)->forPage(static::class);
    }

    public static function canAccess(): bool
    {
        return static::portalApp()?->isVisible() ?? true;
    }

    public function mountCanAuthorizeAccess(): void
    {
        abort_unless(static::canAccess(), 404);
    }

    public function hydrateCanAuthorizeAccess(): void
    {
        abort_unless(static::canAccess(), 404);
    }

    /**
     * Only an app's first page is in the navigation; the other pages are
     * reached from it.
     */
    public static function shouldRegisterNavigation(): bool
    {
        return static::portalApp()?->homePage() === static::class;
    }

    public static function getNavigationLabel(): string|Htmlable
    {
        return static::portalApp()?->label() ?? parent::getNavigationLabel();
    }

    public static function getNavigationIcon(): string|BackedEnum|Htmlable|null
    {
        return static::portalApp()?->icon() ?? parent::getNavigationIcon();
    }

    public static function getNavigationSort(): ?int
    {
        return static::portalApp()?->sort() ?? parent::getNavigationSort();
    }

    public function getTitle(): string|Htmlable
    {
        return static::$title ?? static::portalApp()?->label() ?? parent::getTitle();
    }

    /**
     * The page heading with the app's search field, in the same place and
     * size on every app that has one.
     */
    #[Unexposed]
    public function getHeader(): ?View
    {
        $label = $this->searchLabel();

        if ($label === null) {
            return null;
        }

        return view('filament.portal.page-header', [
            'heading' => $this->getHeading(),
            'label' => $label,
            'property' => $this->searchProperty(),
            'results' => $this->searchResultsView(),
        ]);
    }

    /**
     * The label of the search field in the header; null for no field.
     */
    protected function searchLabel(): ?string
    {
        return null;
    }

    /**
     * The Livewire property the search field fills: the table search by default.
     */
    protected function searchProperty(): string
    {
        return 'tableSearch';
    }

    /**
     * A view shown under the search field, for an app that lists its results there.
     */
    protected function searchResultsView(): ?string
    {
        return null;
    }

    /**
     * A failure the user should see that is not a store refusal (those go
     * through notifyFailure()). It stays until closed.
     */
    protected function notifyError(string $title, ?string $body = null): void
    {
        Notification::make()
            ->danger()
            ->title($title)
            ->body($body)
            ->send();
    }

    /**
     * A refusal from a store or reader (not found, read-only, changed on
     * another device, ...) as a notification. Anything else is thrown again.
     */
    protected function notifyFailure(Throwable $exception): void
    {
        PortalErrors::send($exception);
    }

    /**
     * A refusal as a notification; "changed on another device" gets a
     * Reload button and stays until closed.
     */
    protected function refusal(Throwable $exception): void
    {
        if (! $exception instanceof ChangedElsewhere) {
            $this->notifyFailure($exception);

            return;
        }

        PortalErrors::notification($exception)
            ->actions([Action::make('reload')->label(__('Reload'))->button()->url(static::getUrl())])
            ->persistent()
            ->send();
    }

    /**
     * The saved message, with how many changed occurrences a new repeat
     * rule removed.
     */
    protected function savedNotification(string $title, int $dropped): void
    {
        Notification::make()->success()->title($title)
            ->body($dropped > 0 ? trans_choice(':count changed occurrence was removed.|:count changed occurrences were removed.', $dropped, ['count' => $dropped]) : null)
            ->send();
    }

    protected function user(): User
    {
        $user = Filament::auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    /**
     * Before an action runs, Filament resolves its record through the table,
     * which caches the rows of a records()-based table (one without a query).
     * The action then changes the data, and the render would reuse those
     * pre-action rows, leaving the table stale until a full reload. Flushing
     * the cache after every action renders the page with current rows.
     */
    protected function afterActionCalled(Action $action): void
    {
        if (method_exists($this, 'flushCachedTableRecords')) {
            $this->flushCachedTableRecords();
        }
    }
}

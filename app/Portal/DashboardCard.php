<?php

namespace App\Portal;

use Filament\Widgets\Widget;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;

/**
 * A card on the portal Dashboard. An app lists its cards in
 * PortalApp::cards(); the Dashboard shows the cards of the visible apps in
 * app order, so a card is never discovered on its own.
 */
abstract class DashboardCard extends Widget
{
    protected static bool $isDiscovered = false;

    protected string $view = 'filament.portal.dashboard-card';

    abstract public function heading(): string;

    /**
     * The card's content. Dates go through PortalTime.
     */
    abstract public function body(): Htmlable|string;

    /**
     * Where the card's heading links to: its app's first page.
     */
    public function url(): ?string
    {
        return static::portalApp()?->homePage()::getUrl();
    }

    /**
     * The card's empty state: an icon, a line, and a link when it helps.
     *
     * @param  array{url: string, label: string}|null  $link
     */
    protected static function emptyState(string $icon, string $text, ?array $link = null): Htmlable
    {
        return new HtmlString(view('filament.portal.cards.empty', ['icon' => $icon, 'text' => $text, 'link' => $link])->render());
    }

    public static function portalApp(): ?PortalApp
    {
        return app(PortalApps::class)->forCard(static::class);
    }

    public static function canView(): bool
    {
        return static::portalApp()?->isVisible() ?? true;
    }
}

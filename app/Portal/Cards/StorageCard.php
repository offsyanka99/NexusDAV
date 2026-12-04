<?php

namespace App\Portal\Cards;

use App\Filament\Portal\Files;
use App\Models\User;
use App\Portal\DashboardCard;
use App\Services\FileUsage;
use App\Services\Portal\FileStore;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Number;

/**
 * The space the user's files take, from the last count and the changes
 * since, with Refresh (the Files app's card, PR 60 and PR 64), and the quota
 * bar when the user has a quota. While the worker counts it shows
 * "Counting…" and polls (PR 75).
 */
final class StorageCard extends DashboardCard
{
    public function heading(): string
    {
        return __('Storage');
    }

    public function body(): Htmlable
    {
        $user = Filament::auth()->user();
        $storage = $user instanceof User ? Files::storage($user) : null;

        $counting = $user instanceof User && app(FileUsage::class)->isCountingUser($user);

        if ($storage === null) {
            return $counting
                ? new HtmlString('<div wire:poll.5s>'.self::emptyState('heroicon-o-arrow-path', __('Counting…'))->toHtml().'</div>')
                : self::emptyState('heroicon-o-folder', __('Not counted yet'));
        }

        if ($storage['files'] === 0 && $storage['complete']) {
            return self::emptyState('heroicon-o-folder', __('No files yet.'), ['url' => Files::getUrl(), 'label' => __('Upload files')]);
        }

        return new HtmlString(view('filament.portal.cards.storage', [
            'size' => ($storage['complete'] ? '' : '≥ ').Number::fileSize($storage['bytes'], 0, 1),
            'files' => trans_choice('in :count file|in :count files', $storage['files'], ['count' => Number::format($storage['files'])]),
            'counted' => $counting ? __('Counting…') : __('Counted :time', ['time' => CarbonImmutable::createFromTimestamp($storage['counted_at'])->locale(app()->getLocale())->diffForHumans()]),
            'counting' => $counting,
            'quota' => Files::quota($user, $storage),
            'trash' => Files::trashText(app(FileStore::class)->trashSize($user)),
        ])->render());
    }

    /**
     * Counts the user's files again (Refresh on the card).
     */
    public function refreshStorage(): void
    {
        $user = Filament::auth()->user();

        if ($user instanceof User) {
            @set_time_limit(0);
            app(FileUsage::class)->requestUserCount($user, FileUsage::USER_BUDGET_SECONDS);
        }
    }
}

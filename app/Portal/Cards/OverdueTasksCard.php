<?php

namespace App\Portal\Cards;

use App\Filament\Portal\Tasks;
use App\Models\User;
use App\Portal\DashboardCard;
use App\Portal\PortalTime;
use App\Services\Portal\PortalTasks;
use Filament\Facades\Filament;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;

/**
 * Open tasks whose due date has passed, oldest first, at most five, with
 * how late each is and how many more (the Tasks app's card, PR 56 and
 * PR 64).
 */
final class OverdueTasksCard extends DashboardCard
{
    public const LIMIT = 5;

    public function heading(): string
    {
        return __('Overdue tasks');
    }

    public function body(): Htmlable
    {
        $user = Filament::auth()->user();
        $rows = $user instanceof User ? app(PortalTasks::class)->overdue($user, PHP_INT_MAX) : [];

        if ($rows === []) {
            return self::emptyState('heroicon-o-check-circle', __('No overdue tasks.'));
        }

        $today = PortalTime::now()->startOfDay();
        $tasks = [];

        foreach (array_slice($rows, 0, self::LIMIT) as $row) {
            $days = (int) $row['due']->startOfDay()->diffInDays($today, true);
            $tasks[] = [
                'title' => $row['title'],
                'due' => $row['dueHasTime'] ? PortalTime::dateTime($row['due']) : PortalTime::date($row['due']),
                'late' => $days === 0 ? __('Earlier today') : trans_choice(':count day late|:count days late', $days, ['count' => $days]),
            ];
        }

        return new HtmlString(view('filament.portal.cards.overdue', [
            'tasks' => $tasks,
            'more' => count($rows) - count($tasks),
            'url' => Tasks::getUrl(),
        ])->render());
    }
}

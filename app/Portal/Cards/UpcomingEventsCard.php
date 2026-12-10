<?php

namespace App\Portal\Cards;

use App\Filament\Portal\Calendar;
use App\Models\User;
use App\Portal\Calendar\EventColors;
use App\Portal\DashboardCard;
use App\Portal\PortalState;
use App\Portal\PortalTime;
use App\Services\Portal\CalendarReader;
use App\Services\Portal\Occurrence;
use App\Services\Portal\PortalCollections;
use Filament\Facades\Filament;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;

/**
 * The next events of the calendars the user shows, for the next seven days
 * (the Calendar app's card, PR 53 and PR 64): by day, each event opening
 * its day in Calendar, at most LIMIT, then how many more.
 */
final class UpcomingEventsCard extends DashboardCard
{
    public const DAYS = 7;

    public const LIMIT = 5;

    public function heading(): string
    {
        return __('Upcoming events');
    }

    public function body(): Htmlable
    {
        $all = $this->upcoming();

        if ($all === []) {
            return self::emptyState('heroicon-o-calendar', __('No events in the next seven days.'));
        }

        $today = PortalTime::now()->startOfDay();
        $days = [];

        foreach (array_slice($all, 0, self::LIMIT) as $occurrence) {
            $start = PortalTime::local($occurrence->start);
            // An event that began before today and is still on shows under today.
            $day = $start->startOfDay()->lessThan($today) ? $today : $start->startOfDay();
            $key = $day->format('Y-m-d');

            $days[$key] ??= ['label' => match (true) {
                $day->equalTo($today) => __('Today'),
                $day->equalTo($today->addDay()) => __('Tomorrow'),
                default => $day->locale(app()->getLocale())->isoFormat('dddd, ll'),
            }, 'events' => []];

            $days[$key]['events'][] = [
                'time' => $occurrence->allDay || $start->lessThan($today) ? __('All day') : PortalTime::time($occurrence->start),
                'title' => filled($occurrence->title) ? (string) $occurrence->title : __('(No title)'),
                'color' => EventColors::paint($occurrence),
                'url' => Calendar::getUrl(['day' => $key]),
            ];
        }

        return new HtmlString(view('filament.portal.cards.upcoming', [
            'days' => array_values($days),
            'more' => count($all) - min(count($all), self::LIMIT),
            'url' => Calendar::getUrl(),
        ])->render());
    }

    /**
     * The first events, at most LIMIT.
     *
     * @return list<Occurrence>
     */
    public function occurrences(): array
    {
        return array_slice($this->upcoming(), 0, self::LIMIT);
    }

    /**
     * Every event of the next seven days in the calendars shown.
     *
     * @return list<Occurrence>
     */
    private function upcoming(): array
    {
        $user = Filament::auth()->user();

        if (! $user instanceof User) {
            return [];
        }

        $hidden = app(PortalState::class)->get($user, Calendar::STATE_HIDDEN, []);
        $hidden = is_array($hidden) ? array_map('intval', $hidden) : [];
        $ids = [];

        foreach (app(PortalCollections::class)->calendars($user) as $ref) {
            if ($ref->takes('VEVENT') && ! in_array($ref->id, $hidden, true)) {
                $ids[] = $ref->id;
            }
        }

        if ($ids === []) {
            return [];
        }

        $now = PortalTime::now();
        $list = app(CalendarReader::class)->between($user, $now, $now->startOfDay()->addDays(self::DAYS), $ids);

        return $list->occurrences;
    }
}

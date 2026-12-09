<?php

namespace App\Portal\Calendar;

use App\Portal\PortalTime;
use App\Services\Portal\Occurrence;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * The layout of the calendar grid (PR 52): which days a view shows, and
 * where each occurrence goes. Day, Week and Workweek are time grids with an
 * all-day row; Month is weeks of day cells. Days are local midnights in the
 * user's time zone, and weeks begin on the server's week start.
 */
final class CalendarGrid
{
    public const DAY = 'day';

    public const WEEK = 'week';

    public const WORKWEEK = 'workweek';

    public const MONTH = 'month';

    public const VIEWS = [self::DAY, self::WEEK, self::WORKWEEK, self::MONTH];

    /**
     * Shown in a month cell before "+N more".
     */
    public const MONTH_CELL_LIMIT = 3;

    private const DAY_MINUTES = 1440;

    public function __construct(
        public readonly string $view,
        public readonly CarbonImmutable $date,
    ) {
        if (! in_array($view, self::VIEWS, true)) {
            throw new InvalidArgumentException('Unknown calendar view.');
        }
    }

    /**
     * The first moment the view shows, a local midnight.
     */
    public function start(): CarbonImmutable
    {
        return match ($this->view) {
            self::WEEK, self::WORKWEEK => PortalTime::startOfWeek($this->date),
            self::MONTH => PortalTime::startOfWeek($this->date->startOfMonth()),
            default => $this->date->startOfDay(),
        };
    }

    /**
     * The moment after the last day the view shows.
     */
    public function end(): CarbonImmutable
    {
        return match ($this->view) {
            self::WEEK, self::WORKWEEK => PortalTime::startOfWeek($this->date)->addDays(7),
            self::MONTH => PortalTime::startOfWeek($this->date->endOfMonth())->addDays(7),
            default => $this->date->startOfDay()->addDay(),
        };
    }

    /**
     * The date the previous or next button moves to.
     */
    public function shift(int $direction): CarbonImmutable
    {
        return match ($this->view) {
            self::WEEK, self::WORKWEEK => $this->date->addWeeks($direction),
            self::MONTH => $this->date->startOfMonth()->addMonthsNoOverflow($direction),
            default => $this->date->addDays($direction),
        };
    }

    /**
     * The days of a time grid, or every day of the month grid.
     *
     * @return list<CarbonImmutable>
     */
    public function days(): array
    {
        $days = [];

        for ($day = $this->start(); $day < $this->end(); $day = $day->addDay()->startOfDay()) {
            if ($this->view === self::WORKWEEK && ($day->isSaturday() || $day->isSunday())) {
                continue;
            }

            $days[] = $day;
        }

        return $days;
    }

    /**
     * The title of the period: a day, a week's first and last day, or a month.
     */
    public function title(): string
    {
        if ($this->view === self::MONTH) {
            return $this->date->isoFormat('MMMM YYYY');
        }

        if ($this->view === self::DAY) {
            return $this->date->isoFormat('dddd, LL');
        }

        $days = $this->days();

        return $days[0]->isoFormat('ll').' – '.$days[array_key_last($days)]->isoFormat('ll');
    }

    /**
     * One column per day of a time grid: the all-day and multi-day events on
     * top, and the timed ones placed by their wall-clock times on a 24-hour
     * day, as the hour labels are (on a daylight-saving day too), with
     * overlapping events side by side.
     *
     * @param  list<Occurrence>  $occurrences
     * @return list<array{date: CarbonImmutable, allDay: list<Occurrence>, timed: list<array{occurrence: Occurrence, top: float, height: float, left: float, width: float}>}>
     */
    public function columns(array $occurrences): array
    {
        $columns = [];

        foreach ($this->days() as $day) {
            $next = $day->addDay()->startOfDay();
            $allDay = [];
            $timed = [];

            foreach ($occurrences as $occurrence) {
                if (! self::overlaps($occurrence, $day, $next)) {
                    continue;
                }

                if ($occurrence->allDay || $occurrence->start->diffInMinutes($occurrence->end) >= self::DAY_MINUTES) {
                    $allDay[] = $occurrence;

                    continue;
                }

                $start = $occurrence->start->setTimezone($day->getTimezone());
                $end = $occurrence->end->setTimezone($day->getTimezone());
                $from = $start < $day ? 0 : $start->hour * 60 + $start->minute;
                $to = $end >= $next ? self::DAY_MINUTES : $end->hour * 60 + $end->minute;
                // A zero-length or very short event stays readable.
                $to = max($to, min(self::DAY_MINUTES, $from + 20));
                $timed[] = ['occurrence' => $occurrence, 'from' => $from, 'to' => $to];
            }

            $columns[] = ['date' => $day, 'allDay' => $allDay, 'timed' => self::lanes($timed)];
        }

        return $columns;
    }

    /**
     * The hours of a day outside working hours, as [from, to) pairs: all
     * 24 hours on a Saturday or Sunday, else before the start and from the
     * end.
     *
     * @return list<array{int, int}>
     */
    public static function offHours(CarbonImmutable $day, int $start, int $end): array
    {
        if ($day->isSaturday() || $day->isSunday()) {
            return [[0, 24]];
        }

        return array_values(array_filter([[0, $start], [$end, 24]], static fn (array $band): bool => $band[0] < $band[1]));
    }

    /**
     * The weeks of the month grid, each with its ISO week number and its
     * days, events all-day first.
     *
     * @param  list<Occurrence>  $occurrences
     * @return list<array{week: int, days: list<array{date: CarbonImmutable, inMonth: bool, items: list<Occurrence>}>}>
     */
    public function weeks(array $occurrences): array
    {
        $weeks = [];

        foreach (array_chunk($this->days(), 7) as $days) {
            $cells = [];

            foreach ($days as $day) {
                $next = $day->addDay()->startOfDay();
                $items = array_values(array_filter($occurrences, static fn (Occurrence $occurrence): bool => self::overlaps($occurrence, $day, $next)));
                usort($items, static fn (Occurrence $a, Occurrence $b): int => [! $a->allDay, $a->start] <=> [! $b->allDay, $b->start]);
                $cells[] = ['date' => $day, 'inMonth' => $day->month === $this->date->month, 'items' => $items];
            }

            $weeks[] = ['week' => self::isoWeek($days), 'days' => $cells];
        }

        return $weeks;
    }

    /**
     * The weeks of a small month grid for the mini calendar.
     *
     * @return list<array{week: int, days: list<CarbonImmutable>}>
     */
    public static function month(CarbonImmutable $month): array
    {
        $weeks = [];

        foreach (array_chunk((new self(self::MONTH, $month))->days(), 7) as $days) {
            $weeks[] = ['week' => self::isoWeek($days), 'days' => $days];
        }

        return $weeks;
    }

    /**
     * The short day names of one week, from the server's week start.
     *
     * @return list<string>
     */
    public static function weekdayNames(CarbonImmutable $date): array
    {
        $start = PortalTime::startOfWeek($date);
        $names = [];

        for ($i = 0; $i < 7; $i++) {
            $names[] = $start->addDays($i)->isoFormat('ddd');
        }

        return $names;
    }

    /**
     * The ISO number of the week a row of days belongs to: the week of its
     * Thursday, whatever day the server's week starts on.
     *
     * @param  list<CarbonImmutable>  $days
     */
    private static function isoWeek(array $days): int
    {
        foreach ($days as $day) {
            if ($day->isThursday()) {
                return PortalTime::weekNumber($day);
            }
        }

        return PortalTime::weekNumber($days[0]);
    }

    private static function overlaps(Occurrence $occurrence, CarbonImmutable $from, CarbonImmutable $to): bool
    {
        if ($occurrence->start->eq($occurrence->end)) {
            return $occurrence->start >= $from && $occurrence->start < $to;
        }

        return $occurrence->start < $to && $occurrence->end > $from;
    }

    /**
     * Overlapping events of a day share its width: each group of events that
     * overlap one another is split into lanes, earliest first.
     *
     * @param  list<array{occurrence: Occurrence, from: int, to: int}>  $items
     * @return list<array{occurrence: Occurrence, top: float, height: float, left: float, width: float}>
     */
    private static function lanes(array $items): array
    {
        usort($items, static fn (array $a, array $b): int => [$a['from'], -$a['to']] <=> [$b['from'], -$b['to']]);
        $placed = [];
        $group = [];
        $groupEnd = -1;

        foreach ($items as $item) {
            if ($group !== [] && $item['from'] >= $groupEnd) {
                array_push($placed, ...self::place($group));
                $group = [];
            }

            $groupEnd = $group === [] ? $item['to'] : max($groupEnd, $item['to']);
            $group[] = $item;
        }

        if ($group !== []) {
            array_push($placed, ...self::place($group));
        }

        return $placed;
    }

    /**
     * @param  list<array{occurrence: Occurrence, from: int, to: int}>  $group
     * @return list<array{occurrence: Occurrence, top: float, height: float, left: float, width: float}>
     */
    private static function place(array $group): array
    {
        $laneEnds = [];
        $lanes = [];

        foreach ($group as $index => $item) {
            $lane = 0;

            while (isset($laneEnds[$lane]) && $laneEnds[$lane] > $item['from']) {
                $lane++;
            }

            $laneEnds[$lane] = $item['to'];
            $lanes[$index] = $lane;
        }

        $count = count($laneEnds);
        $placed = [];

        foreach ($group as $index => $item) {
            $placed[] = [
                'occurrence' => $item['occurrence'],
                'top' => round($item['from'] / self::DAY_MINUTES * 100, 3),
                'height' => round(($item['to'] - $item['from']) / self::DAY_MINUTES * 100, 3),
                'left' => round($lanes[$index] / $count * 100, 3),
                'width' => round(100 / $count, 3),
            ];
        }

        return $placed;
    }
}

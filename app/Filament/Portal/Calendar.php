<?php

namespace App\Filament\Portal;

use App\Models\User;
use App\Portal\Calendar\CalendarGrid;
use App\Portal\Calendar\ManagesCalendars;
use App\Portal\Calendar\ManagesEvents;
use App\Portal\Calendar\MovesEvents;
use App\Portal\Calendar\SearchesEvents;
use App\Portal\Import\ManagesImports;
use App\Portal\PortalPage;
use App\Portal\PortalState;
use App\Portal\PortalTime;
use App\Portal\Sharing\ManagesShares;
use App\Services\Portal\CalendarItemReader;
use App\Services\Portal\CalendarItemStore;
use App\Services\Portal\CalendarReader;
use App\Services\Portal\CollectionRef;
use App\Services\Portal\OccurrenceList;
use App\Services\Portal\PortalCollections;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Support\Enums\Width;

/**
 * The Calendar app (PR 52 and PR 53): a sidebar with the mini calendar and
 * the user's calendars, a Day, Week, Workweek or Month grid read from
 * CalendarReader, an event details panel, the event dialog, and a search
 * over the item index.
 *
 * Nothing the browser sends is trusted (Decision 10): every action looks
 * the calendar up again among the signed-in user's shown calendars, reads
 * the event through CalendarItemReader, and writes through
 * CalendarItemStore, which asks PortalCollections whether the calendar may
 * be written (a read-only share or a holiday calendar may not). The view,
 * the date and the hidden calendars are kept in portal_state. The event
 * dialogs are in ManagesEvents, drag and drop in MovesEvents and the search
 * in SearchesEvents. Managing the calendars themselves (PR 54 and PR 55) is
 * in ManagesCalendars and ManagesShares.
 */
class Calendar extends PortalPage
{
    use ManagesCalendars;
    use ManagesEvents;
    use ManagesImports;
    use ManagesShares;
    use MovesEvents;
    use SearchesEvents;

    public const STATE_VIEW = 'calendar.view';

    public const STATE_DATE = 'calendar.date';

    public const STATE_HIDDEN = 'calendar.hidden';

    protected static ?string $slug = 'calendar';

    protected string $view = 'filament.portal.calendar.page';

    public string $mode = CalendarGrid::WEEK;

    /**
     * The day the view is on, Y-m-d in the user's time zone.
     */
    public string $date = '';

    /**
     * The month the mini calendar shows, Y-m.
     */
    public string $miniMonth = '';

    public function mount(): void
    {
        $state = app(PortalState::class);
        $user = $this->user();
        $mode = $state->get($user, self::STATE_VIEW);
        $this->mode = is_string($mode) && in_array($mode, CalendarGrid::VIEWS, true) ? $mode : CalendarGrid::WEEK;
        $date = $state->get($user, self::STATE_DATE);
        $this->date = (is_string($date) ? $this->parseDate($date) : null)?->format('Y-m-d') ?? PortalTime::now()->format('Y-m-d');
        // A day from the address (the Dashboard's events) opens that day.
        $day = request()->query('day');

        if (is_string($day) && ($parsed = $this->parseDate($day)) !== null) {
            $this->date = $parsed->format('Y-m-d');
            $state->put($user, self::STATE_DATE, $this->date);
        }

        $this->miniMonth = substr($this->date, 0, 7);
        $this->watchImport();
    }

    public function getTitle(): string
    {
        return __('Calendar');
    }

    public function getMaxContentWidth(): Width
    {
        return Width::Full;
    }

    public function setView(string $mode): void
    {
        if (! in_array($mode, CalendarGrid::VIEWS, true)) {
            return;
        }

        $this->mode = $mode;
        $this->remember();
    }

    public function previous(): void
    {
        $this->moveTo($this->grid()->shift(-1));
    }

    public function next(): void
    {
        $this->moveTo($this->grid()->shift(1));
    }

    public function today(): void
    {
        $this->moveTo(PortalTime::now());
    }

    public function goToDate(string $date, ?string $mode = null): void
    {
        $day = $this->parseDate($date);

        if ($day === null) {
            return;
        }

        if ($mode !== null && in_array($mode, CalendarGrid::VIEWS, true)) {
            $this->mode = $mode;
        }

        $this->moveTo($day);
    }

    public function shiftMiniMonth(int $direction): void
    {
        $this->miniMonth = $this->miniMonthDate()->addMonthsNoOverflow($direction > 0 ? 1 : -1)->format('Y-m');
    }

    public function toggleCalendar(int $calendarId): void
    {
        $ids = array_map(static fn (CollectionRef $ref): int => $ref->id, $this->calendars());

        if (! in_array($calendarId, $ids, true)) {
            return;
        }

        $hidden = $this->hiddenIds();
        $hidden = in_array($calendarId, $hidden, true)
            ? array_values(array_diff($hidden, [$calendarId]))
            : [...$hidden, $calendarId];

        // Ids of calendars that are gone are dropped, so the list stays small.
        app(PortalState::class)->put($this->user(), self::STATE_HIDDEN, array_values(array_intersect($hidden, $ids)));
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $grid = $this->grid();
        $list = $this->occurrences($grid);
        $calendars = $this->calendars();

        return [
            'grid' => $grid,
            'columns' => $grid->view === CalendarGrid::MONTH ? [] : $grid->columns($list->occurrences),
            'weeks' => $grid->view === CalendarGrid::MONTH ? $grid->weeks($list->occurrences) : [],
            'truncated' => $list->truncated,
            'tooMany' => $list->tooMany,
            'today' => PortalTime::now()->format('Y-m-d'),
            'weekNumbers' => PortalTime::showWeekNumbers($this->user()),
            'twelveHour' => PortalTime::uses12Hour(),
            'weekdays' => CalendarGrid::weekdayNames($grid->date),
            'mini' => CalendarGrid::month($this->miniMonthDate()),
            'miniStart' => $this->miniMonthDate(),
            'menus' => array_combine(array_map(static fn (CollectionRef $ref): int => $ref->id, $calendars), array_map(fn (CollectionRef $ref): array => $this->calendarMenu($ref), $calendars)),
            'owned' => array_values(array_filter($calendars, static fn (CollectionRef $ref): bool => $ref->isOwner())),
            'shared' => array_values(array_filter($calendars, static fn (CollectionRef $ref): bool => ! $ref->isOwner())),
            'hidden' => $this->hiddenIds(),
            'views' => [
                CalendarGrid::DAY => __('Day'),
                CalendarGrid::WEEK => __('Week'),
                CalendarGrid::WORKWEEK => __('Workweek'),
                CalendarGrid::MONTH => __('Month'),
            ],
        ];
    }

    private function occurrences(CalendarGrid $grid): OccurrenceList
    {
        $ids = $this->visibleIds();

        if ($ids === []) {
            return new OccurrenceList([], false);
        }

        return app(CalendarReader::class)->between($this->user(), $grid->start(), $grid->end(), $ids);
    }

    private function grid(): CalendarGrid
    {
        return new CalendarGrid($this->mode, $this->parseDate($this->date) ?? PortalTime::now()->startOfDay());
    }

    /**
     * Moves the view to a saved event's day, unless the period shown holds it.
     */
    private function show(?CarbonImmutable $day): void
    {
        $grid = $this->grid();

        if ($day !== null && ($day < $grid->start() || $day >= $grid->end())) {
            $this->moveTo($day);
        }
    }

    private function moveTo(CarbonImmutable $day): void
    {
        $this->date = $day->format('Y-m-d');
        $this->miniMonth = $day->format('Y-m');
        $this->remember();
    }

    private function remember(): void
    {
        $state = app(PortalState::class);
        $state->put($this->user(), self::STATE_VIEW, $this->mode);
        $state->put($this->user(), self::STATE_DATE, $this->date);
    }

    private function parseDate(string $value): ?CarbonImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        $day = CarbonImmutable::createFromFormat('!Y-m-d', $value, PortalTime::timezone($this->user()));

        return $day instanceof CarbonImmutable && $day->format('Y-m-d') === $value && $day->year >= 1900 && $day->year <= 2999 ? $day : null;
    }

    private function miniMonthDate(): CarbonImmutable
    {
        return (preg_match('/^\d{4}-\d{2}$/', $this->miniMonth) === 1 ? $this->parseDate($this->miniMonth.'-01') : null)
            ?? $this->grid()->date->startOfMonth();
    }

    /**
     * The user's calendars that hold events, owned first, then by name.
     *
     * @return list<CollectionRef>
     */
    private function calendars(): array
    {
        $calendars = array_values(array_filter(
            app(PortalCollections::class)->calendars($this->user()),
            static fn (CollectionRef $ref): bool => $ref->takes('VEVENT'),
        ));
        usort($calendars, static fn (CollectionRef $a, CollectionRef $b): int => [! $a->isOwner(), mb_strtolower($a->name)] <=> [! $b->isOwner(), mb_strtolower($b->name)]);

        return $calendars;
    }

    /**
     * @return list<CollectionRef>
     */
    private function writableCalendars(): array
    {
        return array_values(array_filter($this->calendars(), static fn (CollectionRef $ref): bool => $ref->isWritable()));
    }

    /**
     * @return list<int>
     */
    private function hiddenIds(): array
    {
        $hidden = app(PortalState::class)->get($this->user(), self::STATE_HIDDEN, []);

        return is_array($hidden) ? array_values(array_map('intval', array_filter($hidden, 'is_numeric'))) : [];
    }

    /**
     * The calendars whose checkbox is on.
     *
     * @return list<int>
     */
    private function visibleIds(): array
    {
        $hidden = $this->hiddenIds();

        return array_values(array_filter(
            array_map(static fn (CollectionRef $ref): int => $ref->id, $this->calendars()),
            static fn (int $id): bool => ! in_array($id, $hidden, true),
        ));
    }
}

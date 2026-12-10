<?php

namespace App\Portal\Calendar;

use App\Models\ItemIndex;
use App\Portal\PortalTime;
use App\Services\Portal\CollectionRef;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The event search of the Calendar page, over the item index of the
 * calendars shown now.
 */
trait SearchesEvents
{
    public const SEARCH_LIMIT = 20;

    public const SEARCH_MAX_PAGES = 50;

    public string $search = '';

    /**
     * How many pages of search results the list shows; "Show more" adds one.
     */
    public int $searchPages = 1;

    /**
     * @return list<CollectionRef>
     */
    abstract private function calendars(): array;

    /**
     * @return list<int>
     */
    abstract private function visibleIds(): array;

    abstract private function moveTo(CarbonImmutable $day): void;

    public function updatedSearch(): void
    {
        $this->searchPages = 1;
    }

    public function moreResults(): void
    {
        $this->searchPages = min($this->searchPages + 1, self::SEARCH_MAX_PAGES);
    }

    protected function searchLabel(): string
    {
        return __('Search events');
    }

    protected function searchProperty(): string
    {
        return 'search';
    }

    protected function searchResultsView(): string
    {
        return 'filament.portal.calendar.search-results';
    }

    /**
     * Opens a search result: the view moves to its date and its details open.
     */
    public function openResult(int $id): void
    {
        $row = $this->searchQuery()?->whereKey($id)->first();

        if (! $row instanceof ItemIndex || $row->calendar_id === null) {
            return;
        }

        $start = $this->indexedStart($row);

        if ($start !== null) {
            $this->moveTo($start);
        }

        $this->search = '';
        $this->mountAction('viewEvent', ['calendar' => $row->calendar_id, 'uri' => $row->uri]);
    }

    /**
     * An index row's start in the user's zone. All-day dates and floating
     * times are stored as if they were UTC.
     */
    public function indexedStart(ItemIndex $row): ?CarbonImmutable
    {
        if ($row->starts_at === null) {
            return null;
        }

        $zone = PortalTime::timezone($this->user());

        if ($row->all_day || $row->floating) {
            return CarbonImmutable::parse($row->starts_at->format('Y-m-d H:i:s'), $zone);
        }

        return CarbonImmutable::instance($row->starts_at)->setTimezone($zone);
    }

    /**
     * @return Collection<int, ItemIndex>
     */
    public function searchResults(): Collection
    {
        $query = $this->searchQuery();

        if ($query === null || mb_strlen(trim($this->search)) < 2) {
            return new Collection;
        }

        $pages = max(1, min($this->searchPages, self::SEARCH_MAX_PAGES));

        // One row past the shown ones tells the view whether "Show more" has anything to show.
        return $query->search($this->search)->orderByDesc('starts_at')->orderByDesc('id')->limit($pages * self::SEARCH_LIMIT + 1)->get()->toBase();
    }

    /**
     * Events of the calendars shown now.
     *
     * @return Builder<ItemIndex>|null
     */
    private function searchQuery(): ?Builder
    {
        $visible = $this->visibleIds();
        $shown = array_values(array_filter($this->calendars(), static fn (CollectionRef $ref): bool => in_array($ref->id, $visible, true)));

        if ($shown === []) {
            return null;
        }

        return ItemIndex::query()->inCollections($shown)->ofKind(ItemIndex::EVENT);
    }
}

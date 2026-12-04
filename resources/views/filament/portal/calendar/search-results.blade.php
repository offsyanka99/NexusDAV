{{-- Event search results under the header's search field (App\Filament\Portal\Calendar). --}}
@php
    use App\Filament\Portal\Calendar;
    use App\Portal\PortalTime;
@endphp

@if (mb_strlen(trim($this->search)) >= 2)
    @php
        $results = $this->searchResults();
        $shownResults = $this->searchPages * Calendar::SEARCH_LIMIT;
    @endphp
    <div class="absolute z-20 mt-1 w-full overflow-hidden rounded-lg bg-white shadow-lg ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
        <ul class="max-h-80 divide-y divide-gray-100 overflow-y-auto dark:divide-white/5">
            @forelse ($results->take($shownResults) as $result)
                @php($resultStart = $this->indexedStart($result))
                <li wire:key="result-{{ $result->id }}">
                    <button type="button" wire:click="openResult({{ $result->id }})" class="block w-full px-3 py-2 text-start text-sm hover:bg-gray-50 focus-visible:bg-gray-50 dark:hover:bg-white/5 dark:focus-visible:bg-white/5">
                        <span class="block truncate font-medium text-gray-950 dark:text-white">{{ filled($result->title) ? $result->title : __('(No title)') }}</span>
                        @if ($resultStart !== null)
                            <span class="block text-xs text-gray-500 dark:text-gray-400">{{ $result->all_day ? $resultStart->isoFormat('ll') : $resultStart->isoFormat('ll').' '.PortalTime::time($resultStart) }}</span>
                        @endif
                    </button>
                </li>
            @empty
                <li class="px-3 py-2 text-sm text-gray-500 dark:text-gray-400">{{ __('No events found') }}</li>
            @endforelse
            @if ($results->count() > $shownResults && $this->searchPages < Calendar::SEARCH_MAX_PAGES)
                <li wire:key="result-more">
                    <button type="button" wire:click="moreResults" wire:loading.attr="disabled" class="block w-full px-3 py-2 text-center text-sm font-medium text-primary-600 hover:bg-gray-50 focus-visible:bg-gray-50 dark:text-primary-400 dark:hover:bg-white/5 dark:focus-visible:bg-white/5">{{ __('Show more') }}</button>
                </li>
            @endif
        </ul>
    </div>
@endif

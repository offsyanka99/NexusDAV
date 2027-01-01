{{-- The Calendar app (App\Filament\Portal\Calendar): sidebar, header and grid. --}}
@php
    use App\Filament\Portal\Calendar;
    use App\Portal\Calendar\CalendarGrid;
    use App\Portal\Calendar\EventColors;
    use App\Portal\PortalTime;
    use Illuminate\Support\Js;

    [$workStart, $workEnd] = PortalTime::workHours();
    $hourHeight = 65;
    $hourLabel = fn (int $hour): string => $twelveHour ? (($hour % 12 ?: 12).' '.($hour < 12 ? 'AM' : 'PM')) : sprintf('%02d:00', $hour);
    $eventLabel = fn ($occurrence): string => ($occurrence->title !== null && trim($occurrence->title) !== '') ? $occurrence->title : __('(No title)');
    $movable = fn ($occurrence): bool => ! $occurrence->readOnly && $occurrence->etag !== null;
    $dragConfig = [
        'scrollTop' => 7 * $hourHeight,
        'pxPerMinute' => $hourHeight / 60,
        'step' => Calendar::MOVE_STEP,
        'messages' => [
            'move' => __('Moving by :days days and :time. Enter saves, Escape cancels.'),
            'end' => __('Changing the end by :time. Enter saves, Escape cancels.'),
            'days' => __('Moving by :days days. Enter saves, Escape cancels.'),
            'cancelled' => __('Not moved.'),
        ],
    ];
    $dayHint = __('Arrow keys move the event by a day, up and down by a week, Enter saves.');
@endphp

<x-filament-panels::page>
    @include('filament.portal.import.progress', ['import' => $this->importActivity()])
    @include('filament.portal.calendar.drag')
    <div class="flex flex-col gap-6 lg:flex-row">
        {{-- Sidebar --}}
        <aside class="w-full shrink-0 space-y-6 lg:w-64" aria-label="{{ __('Calendars') }}">
            <div>
                {{ $this->createEventAction }}
            </div>

            {{-- Mini calendar --}}
            <div class="rounded-xl bg-white p-3 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                <div class="mb-2 flex items-center justify-between">
                    <button type="button" wire:click="shiftMiniMonth(-1)" class="rounded p-1 text-gray-500 hover:bg-gray-100 focus-visible:outline-2 focus-visible:outline-primary-500 dark:hover:bg-white/5" title="{{ __('Previous month') }}" aria-label="{{ __('Previous month') }}">
                        <x-filament::icon icon="heroicon-m-chevron-left" class="h-4 w-4" />
                    </button>
                    <span class="text-sm font-medium text-gray-950 dark:text-white">{{ $miniStart->isoFormat('MMMM YYYY') }}</span>
                    <button type="button" wire:click="shiftMiniMonth(1)" class="rounded p-1 text-gray-500 hover:bg-gray-100 focus-visible:outline-2 focus-visible:outline-primary-500 dark:hover:bg-white/5" title="{{ __('Next month') }}" aria-label="{{ __('Next month') }}">
                        <x-filament::icon icon="heroicon-m-chevron-right" class="h-4 w-4" />
                    </button>
                </div>
                <table class="w-full table-fixed text-center text-xs">
                    <thead>
                        <tr class="text-gray-500 dark:text-gray-400">
                            @if ($weekNumbers)
                                <th class="w-6 font-normal"></th>
                            @endif
                            @foreach ($weekdays as $name)
                                <th class="font-normal">{{ $name }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($mini as $week)
                            <tr>
                                @if ($weekNumbers)
                                    <td class="text-[10px] text-gray-400" title="{{ __('Week :number', ['number' => $week['week']]) }}">{{ $week['week'] }}</td>
                                @endif
                                @foreach ($week['days'] as $day)
                                    @php($key = $day->format('Y-m-d'))
                                    <td>
                                        <button type="button" wire:click="goToDate('{{ $key }}')" @class([
                                            'h-7 w-7 rounded-full focus-visible:outline-2 focus-visible:outline-primary-500',
                                            'bg-primary-600 text-white' => $key === $grid->date->format('Y-m-d'),
                                            'font-semibold text-primary-600 dark:text-primary-400' => $key === $today && $key !== $grid->date->format('Y-m-d'),
                                            'text-gray-400 dark:text-gray-500' => $day->month !== $miniStart->month && $key !== $grid->date->format('Y-m-d'),
                                            'hover:bg-gray-100 dark:hover:bg-white/5' => $key !== $grid->date->format('Y-m-d'),
                                        ]) aria-label="{{ $day->isoFormat('LL') }}">{{ $day->day }}</button>
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            {{-- Calendar lists --}}
            @foreach ([__('My calendars') => $owned, __('Shared with me') => $shared] as $heading => $list)
                @if ($list !== [] || $loop->first)
                    <div>
                        <h3 class="mb-2 text-sm font-semibold text-gray-950 dark:text-white">{{ $heading }}</h3>
                        @if ($loop->first)
                            <div class="mb-2 flex flex-col items-start gap-1">
                                {{ $this->newCalendarAction }}
                                {{ $this->addHolidayCalendarAction }}
                                {{ $this->addBirthdayCalendarAction }}
                                {{ $this->addExternalCalendarAction }}
                            </div>
                        @endif
                        <ul class="space-y-1">
                            @forelse ($list as $calendar)
                                @php($color = EventColors::color($calendar->color))
                                <li class="flex items-center gap-2 text-sm" wire:key="calendar-{{ $calendar->id }}">
                                    <input type="checkbox" id="calendar-{{ $calendar->id }}" wire:click="toggleCalendar({{ $calendar->id }})" @checked(! in_array($calendar->id, $hidden, true))
                                        class="h-4 w-4 rounded border-gray-300 dark:border-white/20" style="accent-color: {{ $color }}" />
                                    <span class="h-3 w-3 shrink-0 rounded-full" style="background-color: {{ $color }}" aria-hidden="true"></span>
                                    <label for="calendar-{{ $calendar->id }}" class="min-w-0 flex-1 truncate text-gray-700 dark:text-gray-200" @if ($calendar->ownerName) title="{{ __('from :name', ['name' => $calendar->ownerName]) }}" @endif>
                                        {{ $calendar->name }}
                                        @if ($calendar->ownerName)
                                            <span class="text-xs text-gray-500 dark:text-gray-400">{{ __('from :name', ['name' => $calendar->ownerName]) }}</span>
                                        @endif
                                    </label>
                                    @if ($calendar->holiday)
                                        <span title="{{ __('Holiday calendar: read only') }}" class="shrink-0 text-gray-400">
                                            <x-filament::icon icon="heroicon-m-sparkles" class="h-4 w-4" />
                                            <span class="sr-only">{{ __('Holiday calendar: read only') }}</span>
                                        </span>
                                    @elseif ($calendar->birthday)
                                        <span title="{{ __('Birthday calendar: read only') }}" class="shrink-0 text-gray-400">
                                            <x-filament::icon icon="heroicon-m-cake" class="h-4 w-4" />
                                            <span class="sr-only">{{ __('Birthday calendar: read only') }}</span>
                                        </span>
                                    @elseif ($calendar->external)
                                        <span title="{{ __('External calendar: read only') }}" class="shrink-0 text-gray-400">
                                            <x-filament::icon icon="heroicon-m-globe-alt" class="h-4 w-4" />
                                            <span class="sr-only">{{ __('External calendar: read only') }}</span>
                                        </span>
                                    @elseif (! $calendar->isWritable())
                                        <span title="{{ __('Read only') }}" class="shrink-0 text-gray-400">
                                            <x-filament::icon icon="heroicon-m-lock-closed" class="h-4 w-4" />
                                            <span class="sr-only">{{ __('Read only') }}</span>
                                        </span>
                                    @endif
                                    @if (($menus[$calendar->id] ?? []) !== [])
                                        <x-filament::dropdown placement="bottom-end" teleport>
                                            <x-slot name="trigger">
                                                <x-filament::icon-button icon="heroicon-m-ellipsis-horizontal" color="gray" size="sm" :label="__('Actions for :name', ['name' => $calendar->name])" />
                                            </x-slot>
                                            <x-filament::dropdown.list>
                                                @foreach ($menus[$calendar->id] as $item)
                                                    <x-filament::dropdown.list.item :icon="$item['icon']" :color="$item['danger'] ? 'danger' : 'gray'"
                                                        :tag="isset($item['url']) ? 'a' : 'button'" :href="$item['url'] ?? null"
                                                        :wire:click="isset($item['url']) ? null : 'mountAction(\'' . $item['action'] . '\', ' . \Illuminate\Support\Js::from($item['arguments']) . ')'"
                                                        x-on:click="close">
                                                        {{ $item['label'] }}
                                                    </x-filament::dropdown.list.item>
                                                @endforeach
                                            </x-filament::dropdown.list>
                                        </x-filament::dropdown>
                                    @endif
                                </li>
                            @empty
                                <li class="text-sm text-gray-500 dark:text-gray-400">{{ __('No calendars') }}</li>
                            @endforelse
                        </ul>
                    </div>
                @endif
            @endforeach
            <a href="{{ \App\Filament\Portal\CalendarTrash::getUrl() }}" class="flex items-center gap-2 rounded px-2 py-1 text-sm text-gray-700 hover:bg-gray-100 dark:text-gray-200 dark:hover:bg-white/5" data-item-trash>
                <x-filament::icon icon="heroicon-m-trash" class="h-4 w-4 shrink-0" />
                <span class="truncate">{{ __('Trash') }}</span>
            </a>
        </aside>

        {{-- Main --}}
        <section class="min-w-0 flex-1 space-y-4" aria-label="{{ $grid->title() }}">
            <div class="flex flex-wrap items-center gap-3">
                <div class="flex items-center gap-1">
                    <x-filament::icon-button icon="heroicon-m-chevron-left" color="gray" wire:click="previous" :label="__('Previous')" />
                    <x-filament::button color="gray" size="sm" wire:click="today">{{ __('Today') }}</x-filament::button>
                    <x-filament::icon-button icon="heroicon-m-chevron-right" color="gray" wire:click="next" :label="__('Next')" />
                </div>
                <h2 class="text-lg font-semibold text-gray-950 dark:text-white">{{ $grid->title() }}</h2>

                <div class="ms-auto flex flex-wrap items-center gap-3">
                    {{-- View switcher --}}
                    <div class="inline-flex rounded-lg shadow-sm ring-1 ring-gray-950/10 dark:ring-white/20" role="group" aria-label="{{ __('View') }}">
                        @foreach ($views as $key => $label)
                            <button type="button" wire:click="setView('{{ $key }}')" aria-pressed="{{ $grid->view === $key ? 'true' : 'false' }}" @class([
                                'px-3 py-1.5 text-sm font-medium first:rounded-s-lg last:rounded-e-lg focus-visible:outline-2 focus-visible:outline-primary-500',
                                'bg-primary-600 text-white' => $grid->view === $key,
                                'bg-white text-gray-700 hover:bg-gray-50 dark:bg-gray-900 dark:text-gray-200 dark:hover:bg-white/5' => $grid->view !== $key,
                            ])>{{ $label }}</button>
                        @endforeach
                    </div>
                </div>
            </div>

            @if ($truncated)
                <p class="text-sm text-warning-600 dark:text-warning-400">{{ __('Not every event in this period is shown. Choose a shorter view.') }}</p>
            @endif

            @if ($tooMany)
                <p class="text-sm text-warning-600 dark:text-warning-400">{{ __('This period has too many events to show. Choose a shorter view.') }}</p>
            @endif

            @if ($grid->view === CalendarGrid::MONTH)
                {{-- Month --}}
                <div class="overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10" x-data="nexusdavCalendarDrag({{ Js::from($dragConfig) }})" x-on:pointerdown="pointerDown($event)" x-on:keydown="keyDown($event)" x-on:click.capture="click($event)" x-on:dblclick="dblClick($event)">
                    <span id="calendar-move-day-hint" class="sr-only">{{ $dayHint }}</span>
                    <span class="sr-only" aria-live="polite" x-text="announcement"></span>
                    <div class="grid border-b border-gray-200 text-center text-xs font-medium text-gray-500 dark:border-white/10 dark:text-gray-400" style="grid-template-columns: {{ $weekNumbers ? '2rem ' : '' }}repeat(7, minmax(0, 1fr))">
                        @if ($weekNumbers)
                            <div></div>
                        @endif
                        @foreach ($weekdays as $name)
                            <div class="py-2">{{ $name }}</div>
                        @endforeach
                    </div>
                    {{-- Fills the height the time grid has in the other views; rows grow with their events --}}
                    <div class="grid" style="min-height: calc(70vh - 2.5rem); grid-template-rows: repeat({{ count($weeks) }}, minmax(7rem, 1fr))">
                    @foreach ($weeks as $week)
                        <div class="grid border-b border-gray-100 last:border-b-0 dark:border-white/5" style="grid-template-columns: {{ $weekNumbers ? '2rem ' : '' }}repeat(7, minmax(0, 1fr))">
                            @if ($weekNumbers)
                                <div class="pt-2 text-center text-[10px] text-gray-400" title="{{ __('Week :number', ['number' => $week['week']]) }}">{{ $week['week'] }}</div>
                            @endif
                            @foreach ($week['days'] as $cell)
                                @php($key = $cell['date']->format('Y-m-d'))
                                <div @class(['min-h-28 border-s border-gray-100 p-1 first:border-s-0 dark:border-white/5', 'bg-gray-50 dark:bg-white/[0.02]' => ! $cell['inMonth']]) wire:key="cell-{{ $key }}" data-drop="day" data-drop-date="{{ $key }}">
                                    <button type="button" wire:click="goToDate('{{ $key }}', 'day')" @class([
                                        'mb-1 flex h-6 w-6 items-center justify-center rounded-full text-xs focus-visible:outline-2 focus-visible:outline-primary-500',
                                        'bg-primary-600 font-semibold text-white' => $key === $today,
                                        'text-gray-400 dark:text-gray-500' => ! $cell['inMonth'] && $key !== $today,
                                        'text-gray-700 hover:bg-gray-100 dark:text-gray-200 dark:hover:bg-white/5' => $cell['inMonth'] && $key !== $today,
                                    ]) aria-label="{{ $cell['date']->isoFormat('LL') }}">{{ $cell['date']->day }}</button>
                                    <ul class="space-y-0.5">
                                        @foreach (array_slice($cell['items'], 0, CalendarGrid::MONTH_CELL_LIMIT) as $occurrence)
                                            @php($color = EventColors::paint($occurrence))
                                            <li>
                                                <button type="button" wire:click="mountAction('viewEvent', {{ Js::from(Calendar::detailsArguments($occurrence)) }})"
                                                    @if ($movable($occurrence)) data-move="{{ json_encode(Calendar::moveArguments($occurrence)) }}" aria-describedby="calendar-move-day-hint" @endif
                                                    @class(['flex w-full items-center gap-1 truncate rounded px-1 text-start text-xs focus-visible:outline-2 focus-visible:outline-primary-500', 'relative cursor-move touch-none' => $movable($occurrence), 'text-white' => $occurrence->allDay, 'text-gray-700 hover:bg-gray-100 dark:text-gray-200 dark:hover:bg-white/5' => ! $occurrence->allDay])
                                                    @if ($occurrence->allDay) style="background-color: {{ $color }}" @endif>
                                                    @unless ($occurrence->allDay)
                                                        <span class="h-2 w-2 shrink-0 rounded-full" style="background-color: {{ $color }}" aria-hidden="true"></span>
                                                        <span class="shrink-0 text-gray-500 dark:text-gray-400">{{ PortalTime::time($occurrence->start) }}</span>
                                                    @endunless
                                                    <span class="truncate">{{ $eventLabel($occurrence) }}</span>
                                                </button>
                                            </li>
                                        @endforeach
                                        @if (count($cell['items']) > CalendarGrid::MONTH_CELL_LIMIT)
                                            <li>
                                                <button type="button" wire:click="goToDate('{{ $key }}', 'day')" class="px-1 text-xs font-medium text-gray-500 hover:underline dark:text-gray-400">
                                                    {{ __('+:count more', ['count' => count($cell['items']) - CalendarGrid::MONTH_CELL_LIMIT]) }}
                                                </button>
                                            </li>
                                        @endif
                                    </ul>
                                </div>
                            @endforeach
                        </div>
                    @endforeach
                    </div>
                </div>
            @else
                {{-- Day, Week, Workweek --}}
                @php($template = '3.5rem repeat('.count($columns).', minmax(0, 1fr))')
                <div class="overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                    {{-- One scroll box for the day headers, the all-day row and the hours, so their columns line up beside the scrollbar --}}
                    <div class="max-h-[70vh] overflow-y-auto" x-data="nexusdavCalendarDrag({{ Js::from($dragConfig) }})" x-on:pointerdown="pointerDown($event)" x-on:keydown="keyDown($event)" x-on:click.capture="click($event)" x-on:dblclick="dblClick($event)">
                    <span id="calendar-move-hint" class="sr-only">{{ __('Arrow keys move the event by :minutes minutes or a day, Shift with the up and down arrows changes its end, Enter saves.', ['minutes' => Calendar::MOVE_STEP]) }}</span>
                    <span id="calendar-move-day-hint" class="sr-only">{{ $dayHint }}</span>
                    <span class="sr-only" aria-live="polite" x-text="announcement"></span>
                    <div class="sticky top-0 z-10 bg-white dark:bg-gray-900">
                    <div class="grid border-b border-gray-200 dark:border-white/10" style="grid-template-columns: {{ $template }}">
                        <div class="flex items-end justify-center pb-1 text-[10px] text-gray-400">
                            @if ($weekNumbers)
                                <span title="{{ __('Week :number', ['number' => PortalTime::weekNumber($columns[0]['date'])]) }}">{{ __('Week :number', ['number' => PortalTime::weekNumber($columns[0]['date'])]) }}</span>
                            @endif
                        </div>
                        @foreach ($columns as $column)
                            @php($key = $column['date']->format('Y-m-d'))
                            <button type="button" wire:click="goToDate('{{ $key }}', 'day')" class="border-s border-gray-100 py-2 text-center focus-visible:outline-2 focus-visible:outline-primary-500 dark:border-white/5" aria-label="{{ $column['date']->isoFormat('dddd, LL') }}">
                                <span class="block text-xs text-gray-500 dark:text-gray-400">{{ $column['date']->isoFormat('ddd') }}</span>
                                <span @class(['mx-auto flex h-7 w-7 items-center justify-center rounded-full text-sm font-semibold', 'bg-primary-600 text-white' => $key === $today, 'text-gray-950 dark:text-white' => $key !== $today])>{{ $column['date']->day }}</span>
                            </button>
                        @endforeach
                    </div>

                    {{-- All-day row --}}
                    <div class="grid border-b border-gray-200 dark:border-white/10" style="grid-template-columns: {{ $template }}">
                        <div class="flex items-center justify-center text-[10px] text-gray-400">{{ __('All day') }}</div>
                        @foreach ($columns as $column)
                            <ul class="min-h-8 space-y-0.5 border-s border-gray-100 p-1 dark:border-white/5" data-drop="day" data-drop-date="{{ $column['date']->format('Y-m-d') }}">
                                @foreach ($column['allDay'] as $occurrence)
                                    <li>
                                        <button type="button" wire:click="mountAction('viewEvent', {{ Js::from(Calendar::detailsArguments($occurrence)) }})"
                                            @if ($movable($occurrence)) data-move="{{ json_encode(Calendar::moveArguments($occurrence)) }}" aria-describedby="calendar-move-day-hint" @endif
                                            @class(['block w-full truncate rounded px-1 text-start text-xs text-white focus-visible:outline-2 focus-visible:outline-primary-500', 'relative cursor-move touch-none' => $movable($occurrence)])
                                            style="background-color: {{ EventColors::paint($occurrence) }}">{{ $eventLabel($occurrence) }}</button>
                                    </li>
                                @endforeach
                            </ul>
                        @endforeach
                    </div>
                    </div>

                    {{-- Hours --}}
                    <div>
                        <div class="grid" style="grid-template-columns: {{ $template }}; height: {{ 24 * $hourHeight }}px">
                            <div class="relative">
                                @for ($hour = 1; $hour < 24; $hour++)
                                    <span class="absolute end-1 -translate-y-1/2 text-[10px] text-gray-400" style="top: {{ $hour * $hourHeight }}px">{{ $hourLabel($hour) }}</span>
                                @endfor
                            </div>
                            @foreach ($columns as $column)
                                <div class="relative border-s border-gray-100 dark:border-white/5" wire:key="column-{{ $column['date']->format('Y-m-d') }}" data-drop="timed" data-drop-date="{{ $column['date']->format('Y-m-d') }}">
                                    @foreach (CalendarGrid::offHours($column['date'], $workStart, $workEnd) as [$from, $to])
                                        <div class="absolute inset-x-0 bg-gray-200 dark:bg-gray-950" style="top: {{ $from * $hourHeight }}px; height: {{ ($to - $from) * $hourHeight }}px" aria-hidden="true"></div>
                                    @endforeach
                                    @for ($hour = 1; $hour < 24; $hour++)
                                        <div class="absolute inset-x-0 border-t border-gray-100 dark:border-white/5" style="top: {{ $hour * $hourHeight }}px" aria-hidden="true"></div>
                                    @endfor
                                    @foreach ($column['timed'] as $placed)
                                        @php($occurrence = $placed['occurrence'])
                                        @php($canMove = $movable($occurrence))
                                        <button type="button" wire:click="mountAction('viewEvent', {{ Js::from(Calendar::detailsArguments($occurrence)) }})"
                                            @if ($canMove) data-move="{{ json_encode(Calendar::moveArguments($occurrence)) }}" aria-describedby="calendar-move-hint" @endif
                                            @class(['absolute overflow-hidden rounded border border-white/60 px-1 text-start text-xs leading-tight text-white focus-visible:z-10 focus-visible:outline-2 focus-visible:outline-primary-500 dark:border-gray-900/60', 'cursor-move touch-none' => $canMove])
                                            style="top: {{ $placed['top'] }}%; height: {{ $placed['height'] }}%; left: {{ $placed['left'] }}%; width: {{ $placed['width'] }}%; background-color: {{ EventColors::paint($occurrence) }}"
                                            title="{{ $eventLabel($occurrence) }}, {{ PortalTime::time($occurrence->start) }} – {{ PortalTime::time($occurrence->end) }}">
                                            @if ($occurrence->start->diffInMinutes($occurrence->end) < 45)
                                                <span class="block truncate"><span class="font-medium">{{ $eventLabel($occurrence) }}</span> <span class="opacity-90">{{ PortalTime::time($occurrence->start) }}</span></span>
                                            @else
                                                <span class="block truncate font-medium">{{ $eventLabel($occurrence) }}</span>
                                                <span class="block truncate opacity-90">{{ PortalTime::time($occurrence->start) }} – {{ PortalTime::time($occurrence->end) }}</span>
                                            @endif
                                            {{-- The end can be dragged on the day the event ends --}}
                                            @if ($canMove && $occurrence->end <= $column['date']->addDay())
                                                <span data-resize class="absolute inset-x-0 bottom-0 h-1.5 cursor-ns-resize" aria-hidden="true"></span>
                                            @endif
                                        </button>
                                    @endforeach
                                </div>
                            @endforeach
                        </div>
                    </div>
                    </div>
                </div>
            @endif
        </section>
    </div>
</x-filament-panels::page>

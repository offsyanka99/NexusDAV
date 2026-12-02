{{-- UpcomingEventsCard: the next events, by day; each opens its day in Calendar. --}}
<div class="space-y-3 text-sm">
    @foreach ($days as $day)
        <div>
            <h4 class="mb-1 text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ $day['label'] }}</h4>
            <ul class="space-y-1">
                @foreach ($day['events'] as $event)
                    <li>
                        <a href="{{ $event['url'] }}" class="flex items-center gap-2 rounded px-1 py-0.5 hover:bg-gray-50 dark:hover:bg-white/5">
                            <span class="h-2 w-2 shrink-0 rounded-full" style="background-color: {{ $event['color'] }}" aria-hidden="true"></span>
                            <span class="w-14 shrink-0 tabular-nums text-gray-500 dark:text-gray-400">{{ $event['time'] }}</span>
                            <span class="truncate text-gray-950 dark:text-white">{{ $event['title'] }}</span>
                        </a>
                    </li>
                @endforeach
            </ul>
        </div>
    @endforeach
    @if ($more > 0)
        <a href="{{ $url }}" class="block text-primary-600 hover:underline dark:text-primary-400">{{ trans_choice(':count more event this week|:count more events this week', $more, ['count' => $more]) }}</a>
    @endif
</div>

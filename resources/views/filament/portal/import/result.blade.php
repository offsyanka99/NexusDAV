{{-- The result of an import (ManagesImports::importResultAction). --}}
@php
    use Illuminate\Support\Number;

    $rows = [
        [__('Added'), $result['added'] ?? 0],
        [__('Replaced'), $result['replaced'] ?? 0],
        [__('Skipped: already there'), $result['skipped'] ?? 0],
        [__('Left out: the calendar does not hold them'), $result['notHeld'] ?? 0],
        [__('Refused'), $result['refusedCount'] ?? 0],
    ];
    $refused = $result['refused'] ?? [];
@endphp

<div class="space-y-4 text-sm">
    @if (filled($result['note'] ?? null))
        <p class="text-gray-950 dark:text-white">{{ $result['note'] }}</p>
    @endif
    <dl class="grid grid-cols-[1fr_auto] gap-x-6 gap-y-1">
        @foreach ($rows as [$label, $count])
            @if ($count > 0 || $loop->first)
                <dt class="text-gray-600 dark:text-gray-300">{{ $label }}</dt>
                <dd class="text-end font-medium tabular-nums text-gray-950 dark:text-white">{{ Number::format($count) }}</dd>
            @endif
        @endforeach
    </dl>

    @if ($refused !== [])
        <div>
            <h3 class="mb-1 font-semibold text-gray-950 dark:text-white">{{ __('Refused items') }}</h3>
            <ul class="max-h-72 space-y-2 overflow-y-auto">
                @foreach ($refused as $item)
                    <li>
                        <p class="text-gray-950 dark:text-white">{{ __('Item :number', ['number' => Number::format($item['position'])]) }}@if (filled($item['label'])) · {{ $item['label'] }}@endif</p>
                        <p class="text-danger-600 dark:text-danger-400">{{ $item['reason'] }}</p>
                    </li>
                @endforeach
            </ul>
            @if (($result['refusedCount'] ?? 0) > count($refused))
                <p class="mt-2 text-gray-500 dark:text-gray-400">{{ __('And :count more.', ['count' => Number::format($result['refusedCount'] - count($refused))]) }}</p>
            @endif
        </div>
    @endif
</div>

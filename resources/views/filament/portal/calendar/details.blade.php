{{-- The event details panel of the Calendar app (read only). --}}
@php
    use App\Portal\Calendar\EventColors;
@endphp

<div class="space-y-3 text-sm">
    @if ($details['error'] !== null)
        <p class="text-danger-600 dark:text-danger-400">{{ $details['error'] }}</p>
    @else
        <dl class="space-y-3">
            <div>
                <dt class="font-medium text-gray-500 dark:text-gray-400">{{ __('When') }}</dt>
                <dd class="flex items-center gap-2 text-gray-950 dark:text-white">
                    <span class="h-3 w-3 shrink-0 rounded-full" style="background-color: {{ $details['color'] }}" title="{{ __('Color') }}"></span>
                    {{ $details['when'] }}
                </dd>
                @if (filled($details['zone'] ?? null))
                    <dd class="text-gray-500 dark:text-gray-400">{{ $details['zone'] }}</dd>
                @endif
            </div>
            <div>
                <dt class="font-medium text-gray-500 dark:text-gray-400">{{ __('Calendar') }}</dt>
                <dd class="flex items-center gap-2 text-gray-950 dark:text-white">
                    <span class="h-3 w-3 rounded-full" style="background-color: {{ EventColors::color($details['calendar']?->color) }}" aria-hidden="true"></span>
                    {{ $details['calendar']?->name }}
                    @if ($details['calendar']?->holiday)
                        <span class="text-gray-500 dark:text-gray-400">({{ __('Holiday calendar: read only') }})</span>
                    @elseif ($details['calendar']?->birthday)
                        <span class="text-gray-500 dark:text-gray-400">({{ __('Birthday calendar: read only') }})</span>
                    @elseif ($details['calendar'] !== null && ! $details['calendar']->isWritable())
                        <span class="text-gray-500 dark:text-gray-400">({{ __('Read only') }})</span>
                    @endif
                </dd>
            </div>
            @if (filled($details['location']))
                <div>
                    <dt class="font-medium text-gray-500 dark:text-gray-400">{{ __('Location') }}</dt>
                    <dd class="text-gray-950 dark:text-white">{{ $details['location'] }}</dd>
                </div>
            @endif
            @if (filled($details['description']))
                <div>
                    <dt class="font-medium text-gray-500 dark:text-gray-400">{{ __('Description') }}</dt>
                    <dd class="whitespace-pre-line text-gray-950 dark:text-white">{{ $details['description'] }}</dd>
                </div>
            @endif
            @if ($details['attachments'] !== [])
                <div>
                    <dt class="font-medium text-gray-500 dark:text-gray-400">{{ __('Attachments') }}</dt>
                    <dd class="mt-1">
                        @include('filament.portal.attachments.list', ['entries' => $details['attachments'], 'download' => $details['download'], 'path' => null])
                    </dd>
                </div>
            @endif
        </dl>
        @if ($details['recurring'])
            <p class="text-gray-500 dark:text-gray-400">{{ __('Part of a recurring series.') }}</p>
        @endif
    @endif
</div>

{{-- The last runs of a scheduled task (App\Filament\Pages\ScheduledTasks, History). --}}
@php
    use App\Support\ScheduledTaskLabels;
@endphp

@if ($runs === [])
    <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('This task has not run yet.') }}</p>
@else
    <ul class="divide-y divide-gray-100 text-sm dark:divide-white/10">
        @foreach ($runs as $run)
            <li class="flex flex-wrap items-start gap-x-3 gap-y-1 py-2" wire:key="run-{{ $run->id }}">
                <x-filament::badge :color="ScheduledTaskLabels::color($run->status)">{{ ScheduledTaskLabels::status($run->status) }}</x-filament::badge>
                <div class="min-w-0 flex-1">
                    <div class="flex flex-wrap gap-x-3 font-medium text-gray-950 dark:text-white">
                        <span>{{ ScheduledTaskLabels::when($run->started_at ?? $run->queued_at) }}</span>
                        <span class="font-normal text-gray-500 dark:text-gray-400">{{ ScheduledTaskLabels::trigger($run->trigger) }}</span>
                        @if (($duration = ScheduledTaskLabels::duration($run->duration_ms)) !== null)
                            <span class="font-normal text-gray-500 dark:text-gray-400">{{ $duration }}</span>
                        @endif
                    </div>
                    @if (($summary = $run->summaryText()) !== null)
                        <div class="text-gray-600 dark:text-gray-300">{{ $summary }}</div>
                    @endif
                </div>
            </li>
        @endforeach
    </ul>
@endif

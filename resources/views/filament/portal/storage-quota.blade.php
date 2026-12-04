{{-- The storage quota bar (Files and the Storage card): primary, warning from 90%, danger when full. --}}
@php($width = min(100, $quota['percent']))
<div class="space-y-1">
    <div role="progressbar" aria-label="{{ __('Storage quota') }}" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $width }}" aria-valuetext="{{ $quota['text'] }}" class="h-2 w-full overflow-hidden rounded-full bg-gray-200 dark:bg-white/10">
        <div @class([
            'h-full rounded-full',
            'bg-primary-600 dark:bg-primary-500' => $quota['color'] === 'primary',
            'bg-warning-500 dark:bg-warning-400' => $quota['color'] === 'warning',
            'bg-danger-600 dark:bg-danger-500' => $quota['color'] === 'danger',
        ]) style="width: {{ $width }}%" data-quota="{{ $quota['color'] }}"></div>
    </div>
    <p @class([
        'text-xs',
        'text-gray-600 dark:text-gray-300' => $quota['color'] === 'primary',
        'text-warning-700 dark:text-warning-400' => $quota['color'] === 'warning',
        'text-danger-700 dark:text-danger-400' => $quota['color'] === 'danger',
    ])>{{ $quota['text'] }}</p>
</div>

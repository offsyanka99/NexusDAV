{{-- The empty state of a Dashboard card. --}}
<div class="flex flex-col items-center gap-2 py-4 text-center text-sm text-gray-500 dark:text-gray-400">
    <x-filament::icon :icon="$icon" class="h-8 w-8 text-gray-400 dark:text-gray-500" />
    <p>{{ $text }}</p>
    @if (filled($link ?? null))
        <a href="{{ $link['url'] }}" class="font-medium text-primary-600 hover:underline dark:text-primary-400">{{ $link['label'] }}</a>
    @endif
</div>

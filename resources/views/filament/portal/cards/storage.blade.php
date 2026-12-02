{{-- StorageCard: the space the user's files take; room for a quota later. --}}
<div class="space-y-1 text-sm" @if ($counting) wire:poll.5s @endif>
    <p class="text-2xl font-semibold tabular-nums text-gray-950 dark:text-white">{{ $size }}</p>
    <p class="text-gray-600 dark:text-gray-300">{{ $files }}</p>
    <div class="flex items-center gap-3 text-xs text-gray-500 dark:text-gray-400">
        <span>{{ $counted }}</span>
        <button type="button" wire:click="refreshStorage" wire:loading.attr="disabled" class="font-medium text-primary-600 hover:underline dark:text-primary-400">{{ __('Refresh') }}</button>
    </div>
</div>

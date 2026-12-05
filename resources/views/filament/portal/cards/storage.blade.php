{{-- StorageCard: the space the user's files take, and the quota bar when there is a quota. --}}
<div class="space-y-1 text-sm" @if ($counting) wire:poll.5s @endif>
    <p class="text-2xl font-semibold tabular-nums text-gray-950 dark:text-white">{{ $size }}</p>
    <p class="text-gray-600 dark:text-gray-300">{{ $files }}</p>
    @if ($trash !== null)
        <p class="text-xs text-gray-500 dark:text-gray-400">{{ $trash }}</p>
    @endif
    @if ($quota !== null)
        <div class="py-1">@include('filament.portal.storage-quota', ['quota' => $quota])</div>
    @endif
    {!! $davUsage !!}
    <div class="flex items-center gap-3 text-xs text-gray-500 dark:text-gray-400">
        <span>{{ $counted }}</span>
        <button type="button" wire:click="refreshStorage" wire:loading.attr="disabled" class="font-medium text-primary-600 hover:underline dark:text-primary-400">{{ __('Refresh') }}</button>
    </div>
</div>

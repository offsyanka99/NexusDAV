{{-- The Trash of the Files app (App\Filament\Portal\FilesTrash): deleted files and folders, with Restore and Delete for good. --}}
<x-filament-panels::page>
    <div class="space-y-1 text-sm text-gray-600 dark:text-gray-300">
        <p>
            <a href="{{ $filesUrl }}" class="text-primary-600 hover:underline dark:text-primary-400">{{ __('Back to Files') }}</a>
        </p>
        <p>{{ trans_choice('Deleted files and folders are removed for good after :count day.|Deleted files and folders are removed for good after :count days.', $days, ['count' => $days]) }}</p>
        @if ($summary !== null)
            <p data-trash-summary>{{ $summary }}</p>
        @endif
    </div>

    {{ $this->table }}
</x-filament-panels::page>

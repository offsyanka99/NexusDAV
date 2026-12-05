{{-- The trash of the Calendar, Tasks, Notes or Contacts app (App\Portal\ItemTrashPage): deleted items, with Restore and Delete for good. --}}
<x-filament-panels::page>
    <div class="space-y-1 text-sm text-gray-600 dark:text-gray-300">
        <p>
            <a href="{{ $backUrl }}" class="text-primary-600 hover:underline dark:text-primary-400">{{ $backLabel }}</a>
        </p>
        <p>{{ trans_choice('Deleted items are removed for good after :count day.|Deleted items are removed for good after :count days.', $days, ['count' => $days]) }}</p>
    </div>

    {{ $this->table }}
</x-filament-panels::page>

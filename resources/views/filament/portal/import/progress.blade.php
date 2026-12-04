{{-- Progress of a queued import (PR 83), on Calendar and Contacts. The page passes $import. --}}
@php
    use App\Models\PortalImport;
    use Illuminate\Support\Number;
@endphp
@if ($import !== null)
    <div wire:poll.5s="watchImport" @unless ($import->isFinished()) data-import-progress @endunless @class(['mb-4 rounded-xl border border-gray-200 bg-white p-4 text-sm dark:border-white/10 dark:bg-gray-900' => ! $import->isFinished(), 'hidden' => $import->isFinished()])>
        @unless ($import->isFinished())
            <p class="font-medium text-gray-950 dark:text-white">{{ __('Importing into :name', ['name' => $import->collection_name]) }}</p>
            <p class="mt-1 text-gray-500 dark:text-gray-400">
                @if ($import->status === PortalImport::QUEUED)
                    {{ __('Waiting for the worker') }}
                @else
                    {{ trans_choice(':count item so far|:count items so far', $import->processed, ['count' => Number::format($import->processed)]) }}
                @endif
            </p>
            <button type="button" wire:click="cancelImport" data-import-cancel class="mt-2 text-primary-600 hover:underline dark:text-primary-400">{{ __('Cancel') }}</button>
        @endunless
    </div>
@endif

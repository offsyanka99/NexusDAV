{{-- A list of an item's attachments (AttachmentForm). $entries are keyed by
     attachment key; $download is the download address without the key, or
     null; $path is the form state path for Remove, or null for a list to
     read. --}}
@php
    use App\Portal\AttachmentForm;
@endphp

<ul class="divide-y divide-gray-200 rounded-lg border border-gray-200 text-sm dark:divide-white/10 dark:border-white/10">
    @foreach ($entries as $key => $entry)
        @php
            $removed = filter_var($entry['removed'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $href = AttachmentForm::href($entry, $download);
            $external = is_string($entry['link'] ?? null);
        @endphp
        <li class="flex items-center gap-3 px-3 py-2" wire:key="attachment-{{ $key }}">
            <x-filament::icon :icon="$external ? 'heroicon-o-link' : 'heroicon-o-paper-clip'" class="h-4 w-4 shrink-0 text-gray-400" />
            <div @class(['min-w-0 flex-1', 'line-through opacity-60' => $removed])>
                @if ($href !== null && ! $removed)
                    <a
                        href="{{ $href }}"
                        class="break-all font-medium text-primary-600 hover:underline dark:text-primary-400"
                        @if ($external) target="_blank" rel="noopener noreferrer" @endif
                    >{{ $entry['name'] }}</a>
                @else
                    <span class="break-all font-medium text-gray-950 dark:text-white">{{ $entry['name'] }}</span>
                @endif
                <span class="text-gray-500 dark:text-gray-400">· {{ AttachmentForm::detail($entry) }}</span>
            </div>
            @if ($path !== null)
                <x-filament::icon-button
                    :icon="$removed ? 'heroicon-m-arrow-uturn-left' : 'heroicon-m-trash'"
                    :color="$removed ? 'gray' : 'danger'"
                    :label="$removed ? __('Keep attachment') : __('Remove attachment')"
                    :tooltip="$removed ? __('Keep attachment') : __('Remove attachment')"
                    wire:click="$set('{{ $path }}.{{ $key }}.removed', {{ $removed ? 'false' : 'true' }})"
                />
            @endif
        </li>
    @endforeach
</ul>

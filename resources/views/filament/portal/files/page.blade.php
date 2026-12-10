{{-- The Files app (App\Filament\Portal\Files): sidebar with the folder tree and storage, the breadcrumb and list, and the details of the selected entry. --}}
@php
    use App\Filament\Portal\Files;
    use App\Portal\Files\FileDisplay;
    use App\Portal\PortalTime;
    use App\Services\Portal\FilePreview;
    use Carbon\CarbonImmutable;
    use Illuminate\Support\Js;
    use Illuminate\Support\Number;
@endphp

<x-filament-panels::page>
    @include('filament.portal.files.uploader')
    @include('filament.portal.files.drag')
    @include('filament.portal.files.pdf-viewer')
    @include('filament.portal.files.office-viewer')
    <div class="flex flex-col gap-6 lg:flex-row" x-data="nexusdavFileDrag()" x-on:pointerdown="pointerDown($event)" x-on:click.capture="click($event)" x-on:dblclick="const cell = $event.target.closest('[data-file-path]'); if (cell) { window.getSelection()?.removeAllRanges(); $wire.openEntry(cell.dataset.filePath) }">
        {{-- Sidebar --}}
        <aside class="w-full shrink-0 space-y-6 lg:w-64" aria-label="{{ __('Folders') }}">
            <div class="nexusdav-files-new w-full">
                {{ $this->newMenu() }}
            </div>

            <nav aria-label="{{ __('My files') }}">
                <h3 class="mb-2 text-sm font-semibold text-gray-950 dark:text-white">{{ __('My files') }}</h3>
                <ul class="space-y-0.5 text-sm">
                    <li>
                        <a href="{{ Files::getUrl() }}" data-drop-folder="" x-bind:class="over === '' ? 'ring-2 ring-primary-500' : ''" @class([
                            'flex items-center gap-2 rounded px-2 py-1 hover:bg-gray-100 dark:hover:bg-white/5',
                            'bg-gray-100 font-semibold text-primary-600 dark:bg-white/5 dark:text-primary-400' => $this->folder === '',
                            'text-gray-700 dark:text-gray-200' => $this->folder !== '',
                        ]) @if ($this->folder === '') aria-current="page" @endif>
                            <x-filament::icon icon="heroicon-m-home" class="h-4 w-4 shrink-0" />
                            <span class="truncate">{{ __('Files') }}</span>
                        </a>
                    </li>
                    @foreach ($tree as $node)
                        <li wire:key="folder-{{ md5($node['path']) }}">
                            <a href="{{ Files::getUrl(['folder' => $node['path']]) }}" data-drop-folder="{{ $node['path'] }}" x-bind:class="over === {{ Js::from($node['path']) }} ? 'ring-2 ring-primary-500' : ''" @class([
                                'flex items-center gap-2 rounded px-2 py-1 hover:bg-gray-100 dark:hover:bg-white/5',
                                'bg-gray-100 font-semibold text-primary-600 dark:bg-white/5 dark:text-primary-400' => $node['current'],
                                'text-gray-700 dark:text-gray-200' => ! $node['current'],
                            ]) style="padding-inline-start: {{ 0.5 + ($node['depth'] + 1) * 0.75 }}rem" @if ($node['current']) aria-current="page" @endif>
                                <x-filament::icon :icon="$node['open'] ? 'heroicon-m-folder-open' : 'heroicon-m-folder'" class="h-4 w-4 shrink-0" />
                                <span class="truncate">{{ $node['name'] }}</span>
                            </a>
                        </li>
                    @endforeach
                </ul>
            </nav>

            <a href="{{ $trashUrl }}" class="flex items-center gap-2 rounded px-2 py-1 text-sm text-gray-700 hover:bg-gray-100 dark:text-gray-200 dark:hover:bg-white/5">
                <x-filament::icon icon="heroicon-m-trash" class="h-4 w-4 shrink-0" />
                <span class="truncate">{{ __('Trash') }}</span>
            </a>

            <div class="rounded-lg border border-gray-200 p-3 text-sm dark:border-white/10" @if ($storageCounting) wire:poll.5s @endif>
                <h3 class="font-semibold text-gray-950 dark:text-white">{{ __('Storage') }}</h3>
                @if ($storage === null)
                    <p class="mt-1 text-gray-500 dark:text-gray-400">{{ $storageCounting ? __('Counting…') : __('Not counted yet') }}</p>
                @else
                    <p class="mt-1 text-gray-700 dark:text-gray-200">{{ FileDisplay::storageText($storage) }}</p>
                    @if ($quota !== null)
                        <div class="my-2">@include('filament.portal.storage-quota', ['quota' => $quota])</div>
                    @endif
                    <p class="text-xs text-gray-500 dark:text-gray-400">{{ $storageCounting ? __('Counting…') : __('Counted :time', ['time' => CarbonImmutable::createFromTimestamp($storage['counted_at'])->locale(app()->getLocale())->diffForHumans()]) }}</p>
                @endif
                @if ($trash !== null)
                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400" data-trash-size>{{ $trash }}</p>
                @endif
                @include('filament.portal.dav-usage', ['lines' => $davUsage])
                <div class="mt-1">{{ $this->refreshStorageAction }}</div>
            </div>
        </aside>

        {{-- Main --}}
        <section class="min-w-0 flex-1 space-y-4" aria-label="{{ __('Files') }}">
            @if ($searching)
                <p class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Search results in all files') }}</p>
            @else
                <nav aria-label="{{ __('Breadcrumb') }}">
                    <ol class="flex flex-wrap items-center gap-1 text-sm">
                        @foreach ($breadcrumbs as $crumb)
                            <li class="flex items-center gap-1">
                                @if (! $loop->first)
                                    <x-filament::icon icon="heroicon-m-chevron-right" class="h-4 w-4 text-gray-400" />
                                @endif
                                @if ($loop->last)
                                    <span class="font-semibold text-gray-950 dark:text-white" aria-current="page">{{ $crumb['name'] }}</span>
                                @else
                                    <a href="{{ Files::getUrl($crumb['path'] === '' ? [] : ['folder' => $crumb['path']]) }}" class="text-primary-600 hover:underline dark:text-primary-400">{{ $crumb['name'] }}</a>
                                @endif
                            </li>
                        @endforeach
                    </ol>
                </nav>
            @endif

            {{-- Uploads in chunks (PR 61); the list stays across Livewire updates. --}}
            <div wire:ignore x-data="nexusdavFileUploads({{ Js::from($uploader) }})" x-on:nexusdav-choose-files.window="$refs.input.click()" x-on:nexusdav-choose-folder.window="$refs.folderInput.click()" x-on:dragstart.window="internal = true" x-on:dragend.window="internal = false" x-on:dragenter.window="dragEnter($event)" x-on:dragover.window="dragOver($event)" x-on:dragleave.window="dragLeave($event)" x-on:drop.window="drop($event)">
                <div class="pointer-events-none fixed inset-0 z-40 flex items-center justify-center bg-primary-500/10 p-6" x-cloak x-show="dropping" data-upload-drop>
                    <div class="rounded-xl border-2 border-dashed border-primary-500 bg-white px-8 py-6 text-center shadow-lg dark:bg-gray-900">
                        <x-filament::icon icon="heroicon-o-arrow-up-tray" class="mx-auto h-8 w-8 text-primary-500" />
                        <p class="mt-2 text-sm font-semibold text-gray-950 dark:text-white">{{ __('Drop files or folders to upload them here') }}</p>
                    </div>
                </div>
                <input type="file" multiple class="hidden" x-ref="input" x-on:change="add($event.target.files)" aria-label="{{ __('Upload') }}" />
                <input type="file" multiple webkitdirectory class="hidden" x-ref="folderInput" x-on:change="addFolder($event.target.files)" aria-label="{{ __('Upload folder') }}" />
                <p class="mb-2 text-sm text-danger-600 dark:text-danger-400" role="alert" x-cloak x-show="notice" x-text="notice"></p>
                <template x-if="items.length > 0">
                    <x-filament::section>
                        <div class="mb-2 flex items-center justify-between gap-2">
                            <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Uploads') }}</h3>
                            <button type="button" class="text-sm text-primary-600 hover:underline dark:text-primary-400" x-show="! busy" x-on:click="clear()">{{ __('Clear') }}</button>
                        </div>
                        <div class="mb-3" data-upload-summary>
                            <p class="mb-1 text-sm text-gray-500 dark:text-gray-400" x-text="summary()"></p>
                            <div class="h-2 w-full overflow-hidden rounded bg-gray-100 dark:bg-white/10" role="progressbar" aria-valuemin="0" aria-valuemax="100" :aria-valuenow="overall()" aria-label="{{ __('Uploads') }}">
                                <div class="h-full rounded bg-primary-500" :style="`width: ${overall()}%`"></div>
                            </div>
                        </div>
                        <ul class="max-h-64 space-y-3 overflow-y-auto pe-2 text-sm" data-upload-list>
                            <template x-for="item in items" :key="item.key">
                                <li>
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="min-w-0 truncate font-medium text-gray-950 dark:text-white" x-text="item.name"></span>
                                        <span class="shrink-0 text-gray-500 dark:text-gray-400" x-text="status(item)"></span>
                                    </div>
                                    <div class="mt-1 h-1.5 w-full overflow-hidden rounded bg-gray-100 dark:bg-white/10" role="progressbar" aria-valuemin="0" aria-valuemax="100" :aria-valuenow="percent(item)" :aria-label="item.name">
                                        <div class="h-full rounded" :class="item.state === 'failed' || item.state === 'exists' ? 'bg-danger-500' : 'bg-primary-500'" :style="`width: ${percent(item)}%`"></div>
                                    </div>
                                    <p class="mt-1 text-danger-600 dark:text-danger-400" x-show="item.message" x-text="item.message"></p>
                                    <div class="mt-1 flex flex-wrap gap-3">
                                        <button type="button" class="text-primary-600 hover:underline dark:text-primary-400" x-show="item.state === 'queued' || item.state === 'uploading'" x-on:click="cancel(item)">{{ __('Cancel') }}</button>
                                        <button type="button" class="text-primary-600 hover:underline dark:text-primary-400" x-show="item.state === 'failed' && item.retry" x-on:click="retry(item)">{{ __('Retry') }}</button>
                                        <button type="button" class="text-primary-600 hover:underline dark:text-primary-400" x-show="item.state === 'exists'" x-on:click="replace(item)">{{ __('Replace') }}</button>
                                        <button type="button" class="text-primary-600 hover:underline dark:text-primary-400" x-show="item.state === 'exists'" x-on:click="skip(item)">{{ __('Skip') }}</button>
                                    </div>
                                </li>
                            </template>
                        </ul>
                    </x-filament::section>
                </template>
            </div>

            {{ $this->table }}
        </section>

        {{-- Details of the selected entry, or the checked entries --}}
        @if ($checkedEntries !== [])
            @php($checkedFolders = count(array_filter($checkedEntries, fn ($item) => $item->folder)))
            <aside class="w-full shrink-0 lg:w-72" aria-label="{{ __('Selection') }}">
                <x-filament::section>
                    <div class="flex items-start justify-between gap-2">
                        <div class="min-w-0">
                            <p class="font-semibold text-gray-950 dark:text-white">{{ trans_choice(':count item selected|:count items selected', count($checkedEntries), ['count' => Number::format(count($checkedEntries))]) }}</p>
                            <p class="text-sm text-gray-500 dark:text-gray-400">{{ FileDisplay::itemsText(count($checkedEntries) - $checkedFolders, $checkedFolders) }}</p>
                        </div>
                        <x-filament::icon-button icon="heroicon-m-x-mark" color="gray" size="sm" wire:click="clearSelection" :label="__('Clear selection')" />
                    </div>

                    <div class="mt-4 flex flex-wrap gap-2">
                        {{ $this->moveCheckedAction }}
                        {{ $this->copyCheckedAction }}
                        {{ $this->deleteCheckedAction }}
                    </div>
                </x-filament::section>
            </aside>
        @elseif ($entry !== null)
            <aside class="w-full shrink-0 lg:w-72" aria-label="{{ __('Details') }}">
                <x-filament::section>
                    @php($thumbnail = ($preview['kind'] ?? null) === FilePreview::IMAGE && ! $preview['tooLarge'])
                    @if ($thumbnail)
                        <button type="button" wire:click="mountAction('preview')" class="mb-4 block w-full overflow-hidden rounded-lg bg-gray-100 dark:bg-white/5" aria-label="{{ __('View') }}">
                            <img src="{{ $previewUrl }}" alt="" referrerpolicy="no-referrer" loading="lazy" class="mx-auto max-h-40 object-contain" />
                        </button>
                    @endif
                    <div class="flex items-start justify-between gap-2">
                        <div class="flex min-w-0 items-center gap-3">
                            @unless ($thumbnail)
                                <x-filament::icon :icon="FileDisplay::icon($entry->folder, $entryType)" @class(['h-10 w-10 shrink-0', 'text-primary-500' => $entry->folder, 'text-gray-400' => ! $entry->folder]) />
                            @endunless
                            <p class="break-all font-semibold text-gray-950 dark:text-white">{{ $entry->name }}</p>
                        </div>
                        <x-filament::icon-button icon="heroicon-m-x-mark" color="gray" size="sm" wire:click="clearSelection" :label="__('Close')" />
                    </div>

                    <dl class="mt-4 grid grid-cols-[6rem_1fr] gap-x-3 gap-y-2 text-sm">
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('Type') }}</dt>
                        <dd class="break-all">{{ $entry->folder ? __('Folder') : ($entryType ?? __('File')) }}</dd>
                        @if (! $entry->folder)
                            <dt class="text-gray-500 dark:text-gray-400">{{ __('Size') }}</dt>
                            <dd>{{ Number::fileSize((int) $entry->size, 0, 1) }}</dd>
                        @endif
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('Modified') }}</dt>
                        <dd>{{ PortalTime::dateTime(CarbonImmutable::createFromTimestamp($entry->modified)) }}</dd>
                    </dl>

                    <div class="mt-4 flex items-center gap-2">
                        @if ($entry->folder)
                            <x-filament::button size="sm" icon="heroicon-m-folder-open" tag="a" :href="Files::getUrl(['folder' => $entry->path])" class="flex-1">{{ __('Open') }}</x-filament::button>
                            <x-filament::button size="sm" color="gray" icon="heroicon-m-arrow-down-tray" tag="a" :href="$downloadUrl" class="flex-1">{{ __('Download') }}</x-filament::button>
                        @else
                            {{ $this->previewAction }}
                            <x-filament::button size="sm" :color="$preview === null || $preview['tooLarge'] ? 'primary' : 'gray'" icon="heroicon-m-arrow-down-tray" tag="a" :href="$downloadUrl" class="flex-1">{{ __('Download') }}</x-filament::button>
                        @endif
                        {{ $this->moreActions() }}
                    </div>
                    @if ($preview['tooLarge'] ?? false)
                        <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ __('This file is too large to show here.') }}</p>
                    @endif
                </x-filament::section>
            </aside>
        @endif
    </div>
</x-filament-panels::page>

{{-- The Files app (App\Filament\Portal\Files): sidebar with the folder tree and storage, the breadcrumb and list, and the details of the selected entry. --}}
@php
    use App\Filament\Portal\Files;
    use App\Portal\PortalTime;
    use Carbon\CarbonImmutable;
    use Illuminate\Support\Js;
    use Illuminate\Support\Number;
@endphp

<x-filament-panels::page>
    @include('filament.portal.files.uploader')
    <div class="flex flex-col gap-6 lg:flex-row">
        {{-- Sidebar --}}
        <aside class="w-full shrink-0 space-y-6 lg:w-64" aria-label="{{ __('Folders') }}">
            <div class="flex flex-wrap gap-2">
                <x-filament::button icon="heroicon-m-arrow-up-tray" x-data x-on:click="$dispatch('nexusdav-choose-files')">{{ __('Upload') }}</x-filament::button>
                {{ $this->newFolderAction }}
            </div>

            <nav aria-label="{{ __('My files') }}">
                <h3 class="mb-2 text-sm font-semibold text-gray-950 dark:text-white">{{ __('My files') }}</h3>
                <ul class="space-y-0.5 text-sm">
                    <li>
                        <a href="{{ Files::getUrl() }}" @class([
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
                            <a href="{{ Files::getUrl(['folder' => $node['path']]) }}" @class([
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

            <div class="rounded-lg border border-gray-200 p-3 text-sm dark:border-white/10" @if ($storageCounting) wire:poll.5s @endif>
                <h3 class="font-semibold text-gray-950 dark:text-white">{{ __('Storage') }}</h3>
                @if ($storage === null)
                    <p class="mt-1 text-gray-500 dark:text-gray-400">{{ $storageCounting ? __('Counting…') : __('Not counted yet') }}</p>
                @else
                    <p class="mt-1 text-gray-700 dark:text-gray-200">{{ Files::storageText($storage) }}</p>
                    <p class="text-xs text-gray-500 dark:text-gray-400">{{ $storageCounting ? __('Counting…') : __('Counted :time', ['time' => CarbonImmutable::createFromTimestamp($storage['counted_at'])->locale(app()->getLocale())->diffForHumans()]) }}</p>
                @endif
                <div class="mt-1">{{ $this->refreshStorageAction }}</div>
            </div>
        </aside>

        {{-- Main --}}
        <section class="min-w-0 flex-1 space-y-4" aria-label="{{ __('Files') }}">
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

            {{-- Uploads in chunks (PR 61); the list stays across Livewire updates. --}}
            <div wire:ignore x-data="nexusdavFileUploads({{ Js::from($uploader) }})" x-on:nexusdav-choose-files.window="$refs.input.click()">
                <input type="file" multiple class="hidden" x-ref="input" x-on:change="add($event.target.files)" aria-label="{{ __('Upload') }}" />
                <template x-if="items.length > 0">
                    <x-filament::section>
                        <div class="mb-2 flex items-center justify-between gap-2">
                            <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Uploads') }}</h3>
                            <button type="button" class="text-sm text-primary-600 hover:underline dark:text-primary-400" x-show="! busy" x-on:click="clear()">{{ __('Clear') }}</button>
                        </div>
                        <ul class="space-y-3 text-sm">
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

        {{-- Details of the selected entry --}}
        @if ($entry !== null)
            <aside class="w-full shrink-0 lg:w-72" aria-label="{{ __('Details') }}">
                <x-filament::section>
                    <div class="flex items-start justify-between gap-2">
                        <div class="flex min-w-0 items-center gap-3">
                            <x-filament::icon :icon="Files::icon($entry->folder, $entryType)" @class(['h-10 w-10 shrink-0', 'text-primary-500' => $entry->folder, 'text-gray-400' => ! $entry->folder]) />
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

                    <div class="mt-4 flex flex-wrap gap-2">
                        @if ($entry->folder)
                            <x-filament::button size="sm" color="gray" icon="heroicon-m-folder-open" tag="a" :href="Files::getUrl(['folder' => $entry->path])">{{ __('Open') }}</x-filament::button>
                        @else
                            <x-filament::button size="sm" icon="heroicon-m-arrow-down-tray" tag="a" :href="$downloadUrl">{{ __('Download') }}</x-filament::button>
                        @endif
                        {{ $this->renameAction }}
                        {{ $this->deleteAction }}
                    </div>
                </x-filament::section>
            </aside>
        @endif
    </div>
</x-filament-panels::page>

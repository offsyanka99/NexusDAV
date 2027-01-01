{{-- Uploads in chunks (PR 61), for Files and Shared with me; the list stays across Livewire updates. Needs files/uploader and $uploader (FileDisplay::uploader). --}}
<div wire:ignore x-data="nexusdavFileUploads({{ \Illuminate\Support\Js::from($uploader) }})" x-on:nexusdav-choose-files.window="$refs.input.click()" x-on:nexusdav-choose-folder.window="$refs.folderInput.click()" x-on:dragstart.window="internal = true" x-on:dragend.window="internal = false" x-on:dragenter.window="dragEnter($event)" x-on:dragover.window="dragOver($event)" x-on:dragleave.window="dragLeave($event)" x-on:drop.window="drop($event)">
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

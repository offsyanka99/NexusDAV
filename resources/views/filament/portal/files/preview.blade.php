{{-- View of a file in Files (App\Filament\Portal\Files::previewAction, PR 104, 105 and 93). Images, PDF, video and office documents load from the preview route; text is escaped here. --}}
@php
    use App\Services\Portal\FilePreview;
    use Illuminate\Support\Number;
@endphp

<div class="nexusdav-file-preview">
    @if ($preview === null)
        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('This item no longer exists, or you cannot open it.') }}</p>
    @elseif ($preview['kind'] === FilePreview::IMAGE)
        <img src="{{ $url }}" alt="{{ $preview['entry']->name }}" referrerpolicy="no-referrer" class="mx-auto max-h-[75vh] max-w-full object-contain" />
    @elseif ($preview['kind'] === FilePreview::PDF)
        <div x-data="nexusdavPdfViewer(@js($url), @js($pdfModule))">
            <p x-show="state === 'loading'" class="text-sm text-gray-500 dark:text-gray-400">{{ __('Loading…') }}</p>
            <p x-show="state === 'failed'" x-cloak class="text-sm text-danger-600 dark:text-danger-400">{{ __('This PDF could not be shown. Download it to open it.') }}</p>
            <div x-ref="pages" wire:ignore class="nexusdav-pdf-pages h-[75vh] overflow-auto rounded-lg bg-gray-100 p-4 dark:bg-gray-950" aria-label="{{ $preview['entry']->name }}"></div>
        </div>
    @elseif ($preview['kind'] === FilePreview::VIDEO)
        <div x-data="{ failed: false }">
            <video src="{{ $url }}" controls playsinline preload="metadata" x-on:error="failed = true" class="mx-auto max-h-[75vh] w-full bg-black"></video>
            <p x-show="failed" x-cloak class="mt-2 text-sm text-danger-600 dark:text-danger-400">{{ __('This video cannot be played in this browser. Download it to watch it.') }}</p>
        </div>
    @elseif (in_array($preview['kind'], [FilePreview::DOCUMENT, FilePreview::SHEET], true))
        {{-- Alpine fills the tabs and the frame; Livewire leaves them alone. --}}
        <div wire:ignore x-data="nexusdavOfficeViewer(@js($url), @js($preview['kind']), @js($officeModule), @js(['rows' => FilePreview::SHEET_MAX_ROWS, 'columns' => FilePreview::SHEET_MAX_COLUMNS]))" class="space-y-2">
            <p x-show="state === 'loading'" class="text-sm text-gray-500 dark:text-gray-400">{{ __('Loading…') }}</p>
            <p x-show="state === 'failed'" x-cloak class="text-sm text-danger-600 dark:text-danger-400">{{ __('This document could not be shown. Download it to open it.') }}</p>
            <div x-show="state === 'ready' && pages.length > 1" x-cloak role="tablist" aria-label="{{ __('Sheets') }}" class="flex gap-1 overflow-x-auto">
                <template x-for="(sheet, index) in pages" :key="index">
                    <button type="button" role="tab" x-on:click="show(index)" :aria-selected="index === current ? 'true' : 'false'" x-text="sheet.name"
                        class="shrink-0 rounded-lg px-3 py-1 text-sm font-medium text-gray-700 hover:bg-gray-100 aria-selected:bg-primary-50 aria-selected:text-primary-700 dark:text-gray-200 dark:hover:bg-white/5 dark:aria-selected:bg-white/10 dark:aria-selected:text-primary-400"></button>
                </template>
            </div>
            <p x-show="state === 'ready' && pages[current]?.truncated" x-cloak class="text-sm text-gray-500 dark:text-gray-400">{{ __('Only the first :rows rows and :columns columns of this sheet are shown.', ['rows' => Number::format(FilePreview::SHEET_MAX_ROWS), 'columns' => Number::format(FilePreview::SHEET_MAX_COLUMNS)]) }}</p>
            <iframe x-ref="frame" x-show="state === 'ready'" x-cloak sandbox="" referrerpolicy="no-referrer" title="{{ $preview['entry']->name }}" class="h-[75vh] w-full rounded-lg bg-white"></iframe>
        </div>
    @else
        <pre class="max-h-[75vh] overflow-auto whitespace-pre-wrap break-words rounded-lg bg-gray-50 p-4 font-mono text-sm text-gray-950 dark:bg-gray-950 dark:text-gray-100">{{ $text }}</pre>
    @endif
</div>

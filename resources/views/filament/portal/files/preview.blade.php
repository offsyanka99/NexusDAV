{{-- View of a file in Files (App\Filament\Portal\Files::previewAction, PR 104 and 105). Images, PDF and video load from the preview route; text is escaped here. --}}
@php
    use App\Services\Portal\FilePreview;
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
    @else
        <pre class="max-h-[75vh] overflow-auto whitespace-pre-wrap break-words rounded-lg bg-gray-50 p-4 font-mono text-sm text-gray-950 dark:bg-gray-950 dark:text-gray-100">{{ $text }}</pre>
    @endif
</div>

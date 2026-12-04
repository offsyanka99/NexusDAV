{{-- The text of a note the user may not change (PR 106), rendered by NoteMarkdown. --}}
@php($html = app(\App\Services\Portal\NoteMarkdown::class)->toHtml((string) $getState()))
<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    @if ($html === '')
        <p class="text-sm text-gray-500 dark:text-gray-400">—</p>
    @else
        <div class="nexusdav-note-markdown" data-note-rendered>{!! $html !!}</div>
    @endif
</x-dynamic-component>

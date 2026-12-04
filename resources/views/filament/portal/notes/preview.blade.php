{{-- The Preview dialog of the note being edited (PR 106); $html comes from NoteMarkdown. --}}
<div data-note-preview>
    @if ($html === '')
        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Nothing to preview yet.') }}</p>
    @else
        <div class="nexusdav-note-markdown">{!! $html !!}</div>
    @endif
</div>

{{-- Preview of an email template (App\Filament\Pages\Email): the subject, the text part and the HTML part. $html comes from NoteMarkdown. --}}
<div data-mail-template-preview style="display: grid; gap: 1rem;">
    <style>
        .nexusdav-mail-preview { font-size: 0.875rem; line-height: 1.5rem; overflow-wrap: anywhere; }
        .nexusdav-mail-preview > * + * { margin-top: 0.75rem; }
        .nexusdav-mail-preview h1 { font-size: 1.25rem; font-weight: 700; }
        .nexusdav-mail-preview h2 { font-size: 1.125rem; font-weight: 600; }
        .nexusdav-mail-preview h3 { font-size: 1rem; font-weight: 600; }
        .nexusdav-mail-preview ul { list-style: disc; padding-inline-start: 1.5rem; }
        .nexusdav-mail-preview ol { list-style: decimal; padding-inline-start: 1.5rem; }
        .nexusdav-mail-preview a { color: var(--primary-600); text-decoration: underline; }
        .nexusdav-mail-preview blockquote { border-inline-start: 3px solid var(--gray-300); padding-inline-start: 0.75rem; }
        .nexusdav-mail-preview code { font-family: var(--mono-font-family, ui-monospace, monospace); font-size: 0.8125rem; }
        .nexusdav-mail-text { white-space: pre-wrap; overflow-wrap: anywhere; font-family: var(--mono-font-family, ui-monospace, monospace); font-size: 0.8125rem; line-height: 1.25rem; }
        .nexusdav-mail-box { border: 1px solid rgb(0 0 0 / 0.1); border-radius: 0.5rem; padding: 0.75rem 1rem; }
        .dark .nexusdav-mail-box { border-color: rgb(255 255 255 / 0.1); }
    </style>

    @if ($error !== null)
        <p style="color: var(--danger-600);">{{ $error }}</p>
    @else
        <div>
            <div style="font-weight: 600;">{{ __('Subject') }}</div>
            <div>{{ $subject }}</div>
        </div>
        <div>
            <div style="font-weight: 600;">{{ __('Text') }}</div>
            <div class="nexusdav-mail-box nexusdav-mail-text">{{ $text }}</div>
        </div>
        <div>
            <div style="font-weight: 600;">{{ __('HTML') }}</div>
            <div class="nexusdav-mail-box nexusdav-mail-preview">{!! $html !!}</div>
        </div>
    @endif
</div>

{{-- The note toolbar (PR 106), above the Text field; nexusdavNoteMarkdown() on the field holds its state. --}}
@php
    $tools = [
        [__('Bold'), 'heroicon-m-bold', "wrap('**')"],
        [__('Italic'), 'heroicon-m-italic', "wrap('*')"],
        [__('Underline'), 'heroicon-m-underline', "wrap('++')"],
        [__('Strikethrough'), 'heroicon-m-strikethrough', "wrap('~~')"],
        [__('Bulleted list'), 'heroicon-m-list-bullet', "line('bullet')"],
        [__('Numbered list'), 'heroicon-m-numbered-list', "line('number')"],
        [__('Heading 1'), 'heroicon-m-h1', "line('h1')"],
        [__('Heading 2'), 'heroicon-m-h2', "line('h2')"],
        [__('Heading 3'), 'heroicon-m-h3', "line('h3')"],
        [__('Quote'), 'heroicon-m-chat-bubble-bottom-center-text', "line('quote')"],
        [__('Horizontal line'), 'heroicon-m-minus', 'rule()'],
        [__('Checkbox'), 'heroicon-m-check-circle', "line('check')"],
    ];
@endphp
<div wire:ignore role="toolbar" aria-label="{{ __('Formatting') }}" class="flex flex-wrap items-center gap-2.5 rounded-lg border border-gray-200 px-2 py-1 dark:border-white/10" x-on:mousedown="if ($event.target.closest('button')) $event.preventDefault()">
    @foreach ($tools as [$name, $icon, $call])
        <x-filament::icon-button :icon="$icon" color="gray" size="sm" :label="$name" :tooltip="$name" x-on:click="{{ $call }}" />
    @endforeach

    <div class="relative" x-on:click.outside="linkOpen = false">
        <x-filament::icon-button icon="heroicon-m-link" color="gray" size="sm" :label="__('Link')" :tooltip="__('Link')" x-on:click="openLink()" />
        <div x-cloak x-show="linkOpen" class="absolute start-0 top-full z-20 mt-1 w-72 rounded-lg border border-gray-200 bg-white p-3 shadow-lg dark:border-white/10 dark:bg-gray-900">
            <label class="block text-sm font-medium text-gray-950 dark:text-white">
                {{ __('Link address') }}
                <input type="text" x-ref="linkInput" x-model="linkUrl" x-on:input="linkError = false" x-on:keydown.enter.prevent.stop="insertLink()" x-on:keydown.escape.prevent.stop="closeLink()" inputmode="url" autocomplete="off" class="mt-1 block w-full rounded-lg border border-gray-300 bg-white px-2 py-1 text-sm dark:border-white/20 dark:bg-white/5" />
            </label>
            <p x-cloak x-show="linkError" role="alert" class="mt-1 text-xs text-danger-600 dark:text-danger-400">{{ __('Only http, https and mailto links can be added.') }}</p>
            <div class="mt-2 flex justify-end gap-2">
                <x-filament::button size="xs" color="gray" x-on:click="closeLink()">{{ __('Cancel') }}</x-filament::button>
                <x-filament::button size="xs" x-on:click="insertLink()">{{ __('Insert') }}</x-filament::button>
            </div>
        </div>
    </div>

    <x-filament::icon-button icon="heroicon-m-code-bracket" color="gray" size="sm" :label="__('Code')" :tooltip="__('Code')" x-on:click="code()" />
</div>

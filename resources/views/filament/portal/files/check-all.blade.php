{{-- The Files table's header checkbox (PR 102): every entry of the open folder, on every page. --}}
<input type="checkbox" class="fi-checkbox-input" wire:click="toggleAllChecked" @disabled($total === 0)
    x-bind:checked="$wire.checked.length > 0 && $wire.checked.length >= {{ $total }}"
    x-bind:indeterminate="$wire.checked.length > 0 && $wire.checked.length < {{ $total }}"
    aria-label="{{ __('Select everything in this folder') }}" />

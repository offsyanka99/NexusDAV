{{-- Remove photo, or put it back before Save. $field is the remove_photo field. --}}
@php
    $removing = filter_var($field->getState(), FILTER_VALIDATE_BOOLEAN);
    $path = $field->getStatePath();
@endphp

<div class="nexusdav-remove-photo">
    <x-filament::button
        type="button"
        :color="$removing ? 'gray' : 'danger'"
        outlined
        :icon="$removing ? 'heroicon-m-arrow-uturn-left' : 'heroicon-m-trash'"
        class="w-full"
        wire:click="$set('{{ $path }}', {{ $removing ? 'false' : 'true' }})"
    >
        {{ $removing ? __('Keep photo') : __('Remove photo') }}
    </x-filament::button>
</div>

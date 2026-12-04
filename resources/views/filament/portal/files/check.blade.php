{{-- A row's checkbox on the Files page (PR 102). --}}
@php($record = $getRecord())
<div class="px-3 py-4">
    <input type="checkbox" value="{{ $record['path'] }}" wire:model.live="checked" class="fi-checkbox-input" aria-label="{{ __('Select ":name"', ['name' => $record['name']]) }}" />
</div>

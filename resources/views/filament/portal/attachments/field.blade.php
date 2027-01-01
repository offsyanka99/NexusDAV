{{-- The attachments field of an item's dialog. $field is the attachments
     field; a disabled form lists them without Remove. --}}
@php
    $state = $field->getState();
    $entries = is_array($state) ? array_filter($state, 'is_array') : [];
@endphp

<x-dynamic-component :component="$field->getFieldWrapperView()" :field="$field">
    @include('filament.portal.attachments.list', [
        'entries' => $entries,
        'download' => $download ?? null,
        'path' => $field->isDisabled() ? null : $field->getStatePath(),
    ])
</x-dynamic-component>

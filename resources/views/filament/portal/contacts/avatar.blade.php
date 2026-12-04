{{-- A contact's picture, or two initials. $photoUrl is the small JPEG, or null. $size is sm (the list), pair (the form, one size for a photo or none) or xl (the details). --}}
@php
    $name = trim((string) ($name ?? ''));
    $photoUrl = filled($photoUrl ?? null) ? (string) $photoUrl : null;
    $size = (string) ($size ?? 'sm');
    $size = in_array($size, ['sm', 'pair', 'xl'], true) ? $size : 'sm';
    $initials = \App\Filament\Portal\Contacts::initials($name);
@endphp

<span @class([
    'relative inline-flex shrink-0 items-center justify-center overflow-hidden rounded-full bg-gray-200 font-medium text-gray-700 dark:bg-gray-700 dark:text-gray-100',
    'h-10 w-10 text-xs' => $size === 'sm',
    'nexusdav-photo-circle h-full w-full text-3xl' => $size === 'pair',
    'h-24 w-24 text-2xl' => $size === 'xl',
])>
    @if ($initials !== '')
        <span aria-hidden="true">{{ $initials }}</span>
    @else
        <x-filament::icon icon="heroicon-o-user" class="h-1/2 w-1/2" />
    @endif
    @if ($photoUrl !== null)
        <img src="{{ $photoUrl }}" alt="{{ __('Photo') }}" class="absolute inset-0 h-full w-full object-cover" loading="lazy" onerror="this.remove()">
    @endif
</span>

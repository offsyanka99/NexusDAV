{{-- The heading of a portal app with its search field (App\Portal\PortalPage::getHeader()): the same place and size on every app. --}}
<header class="fi-header">
    <div>
        <h1 class="fi-header-heading">{{ $heading }}</h1>
    </div>

    <div role="search" class="relative w-full sm:w-96">
        <x-filament::input.wrapper prefix-icon="heroicon-m-magnifying-glass">
            <x-filament::input type="search" wire:model.live.debounce.400ms="{{ $property }}" :placeholder="$label" :aria-label="$label" autocomplete="off" />
        </x-filament::input.wrapper>
        @if ($results !== null)
            @include($results)
        @endif
    </div>
</header>

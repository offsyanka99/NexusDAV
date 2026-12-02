<x-filament-widgets::widget>
    <div @if ($this->isCounting()) wire:poll.5s @endif>
        {{ $this->content }}
    </div>

    <x-filament-actions::modals />
</x-filament-widgets::widget>

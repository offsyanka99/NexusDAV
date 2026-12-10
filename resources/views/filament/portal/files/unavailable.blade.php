{{-- Files and Trash while the files volume is not mounted (App\Services\FilesVolume). --}}
<x-filament-panels::page>
    <x-filament::section icon="heroicon-o-exclamation-triangle" icon-color="danger" data-files-unavailable>
        <x-slot name="heading">{{ __('The file storage is not available') }}</x-slot>
        <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('The server cannot reach the files right now. Ask your administrator.') }}</p>
    </x-filament::section>
</x-filament-panels::page>

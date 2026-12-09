{{-- Duplicate contacts of the Contacts app (App\Filament\Portal\ContactsDuplicates): groups of contacts that look alike, with Merge. --}}
<x-filament-panels::page>
    <div class="space-y-1 text-sm text-gray-600 dark:text-gray-300">
        <p>
            <a href="{{ $contactsUrl }}" class="text-primary-600 hover:underline dark:text-primary-400">{{ __('Back to Contacts') }}</a>
        </p>
        <p>{{ __('Contacts that share an email, or a phone number and a name, in every address book you can open.') }}</p>
        @if ($capped)
            <p class="text-warning-600 dark:text-warning-400">{{ __('Only the first :count contacts were compared.', ['count' => number_format(\App\Services\Portal\ContactDuplicates::MAX_SCAN)]) }}</p>
        @endif
    </div>

    {{ $this->table }}
</x-filament-panels::page>

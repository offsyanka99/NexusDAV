{{-- The open contact (Contacts). $photoUrl is the small JPEG, or null. --}}
@php
    $types = ['home' => __('Home'), 'work' => __('Work'), 'cell' => __('Mobile'), 'fax' => __('Fax'), 'other' => __('Other')];
    $givenFamily = trim($contact['given'].' '.$contact['family']);
    $display = trim((string) $contact['display']);
    $heading = $display !== '' ? $display : ($givenFamily !== '' ? $givenFamily : (filled($listName ?? null) ? (string) $listName : __('(No name)')));
    $initialsName = $heading === __('(No name)') ? '' : $heading;
@endphp

<div class="space-y-6 text-sm">
    <div class="flex items-start gap-4">
        @include('filament.portal.contacts.avatar', [
            'name' => $initialsName,
            'photoUrl' => $photoUrl,
            'size' => 'xl',
        ])
        <div class="min-w-0 flex-1">
            <h2 class="truncate text-xl font-semibold text-gray-950 dark:text-white">{{ $heading }}</h2>
            @if ($givenFamily !== '' && $givenFamily !== $heading)
                <p class="truncate text-gray-600 dark:text-gray-300">{{ $givenFamily }}</p>
            @endif
            @if ($contact['title'] !== '' || $contact['organization'] !== '')
                <p class="truncate text-gray-600 dark:text-gray-300">{{ implode(', ', array_filter([$contact['title'], $contact['organization']])) }}</p>
            @endif
            <p class="text-gray-500 dark:text-gray-400">{{ $book->name }}@if (! $book->isWritable()) · {{ __('Read only') }}@endif</p>
        </div>
    </div>

    <dl class="grid grid-cols-[8rem_1fr] gap-x-4 gap-y-2">
        @foreach ($contact['emails'] as $email)
            <dt class="text-gray-500 dark:text-gray-400">{{ __('Email') }} · {{ $types[$email['type']] ?? $types['other'] }}</dt>
            <dd class="break-all"><a href="mailto:{{ $email['value'] }}" class="text-primary-600 hover:underline dark:text-primary-400">{{ $email['value'] }}</a></dd>
        @endforeach
        @foreach ($contact['phones'] as $phone)
            <dt class="text-gray-500 dark:text-gray-400">{{ __('Phone') }} · {{ $types[$phone['type']] ?? $types['other'] }}</dt>
            <dd><a href="tel:{{ preg_replace('/[^\d+]/', '', $phone['value']) }}" class="text-primary-600 hover:underline dark:text-primary-400">{{ $phone['value'] }}</a></dd>
        @endforeach
        @foreach ($contact['addresses'] as $address)
            <dt class="text-gray-500 dark:text-gray-400">{{ __('Address') }} · {{ $types[$address['type']] ?? $types['other'] }}</dt>
            <dd class="whitespace-pre-line">{{ implode("\n", array_filter([$address['street'], trim($address['postal_code'].' '.$address['city']), $address['region'], $address['country']])) }}</dd>
        @endforeach
        @if ($contact['birthday'] !== null || $contact['birthday_text'] !== null)
            <dt class="text-gray-500 dark:text-gray-400">{{ __('Birthday') }}</dt>
            <dd>{{ $contact['birthday'] !== null ? \Carbon\CarbonImmutable::parse($contact['birthday'])->locale(app()->getLocale())->isoFormat('ll') : $contact['birthday_text'] }}</dd>
        @endif
        @if ($contact['note'] !== '')
            <dt class="text-gray-500 dark:text-gray-400">{{ __('Note') }}</dt>
            <dd class="whitespace-pre-line">{{ $contact['note'] }}</dd>
        @endif
        @if (($attachments ?? []) !== [])
            <dt class="text-gray-500 dark:text-gray-400">{{ __('Attachments') }}</dt>
            <dd>
                @include('filament.portal.attachments.list', ['entries' => $attachments, 'download' => $download ?? null, 'path' => null])
            </dd>
        @endif
    </dl>

    <div class="flex flex-wrap gap-2">
        @if ($writable)
            <x-filament::button size="sm" color="gray" icon="heroicon-m-pencil-square" wire:click="mountTableAction('editContact', '{{ $recordKey }}')">
                {{ __('Edit') }}
            </x-filament::button>
            <x-filament::button size="sm" color="danger" icon="heroicon-m-trash" wire:click="mountTableAction('deleteContact', '{{ $recordKey }}')">
                {{ __('Delete') }}
            </x-filament::button>
        @endif
        <x-filament::button size="sm" color="gray" icon="heroicon-m-arrow-down-tray" tag="a" :href="$exportUrl">
            {{ __('Export') }}
        </x-filament::button>
        @if ($mail ?? false)
            <x-filament::button size="sm" color="gray" icon="heroicon-m-envelope" wire:click="mountTableAction('emailContact', '{{ $recordKey }}')">
                {{ __('Send by email') }}
            </x-filament::button>
        @endif
    </div>
</div>

{{-- A contact's details (Contacts → viewContact). $photo is a data URI of an embedded raster image, or null. --}}
@php
    $types = ['home' => __('Home'), 'work' => __('Work'), 'cell' => __('Mobile'), 'fax' => __('Fax'), 'other' => __('Other')];
    $name = trim($contact['given'].' '.$contact['family']);
@endphp

<div class="space-y-4 text-sm">
    <div class="flex items-center gap-4">
        @if ($photo !== null)
            <img src="{{ $photo }}" alt="{{ __('Photo') }}" class="h-20 w-20 shrink-0 rounded-full object-cover" />
        @endif
        <div class="min-w-0">
            @if ($name !== '' && $name !== $contact['display'])
                <p class="text-gray-950 dark:text-white">{{ $name }}</p>
            @endif
            @if ($contact['title'] !== '' || $contact['organization'] !== '')
                <p class="text-gray-600 dark:text-gray-300">{{ implode(', ', array_filter([$contact['title'], $contact['organization']])) }}</p>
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
    </dl>
</div>

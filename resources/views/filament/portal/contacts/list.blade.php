{{-- One page of contacts (Contacts). $records come from the table. $selected is the open row. --}}
<ul class="space-y-0.5 p-2" role="listbox" aria-label="{{ __('Contacts') }}">
    @foreach ($records as $record)
        @php
            $key = (string) ($record['__key'] ?? '');
            $email = filled($record['email'] ?? null) ? (string) $record['email'] : '—';
        @endphp
        <li wire:key="contact-row-{{ $key }}">
            <button type="button" wire:click="selectContact('{{ $key }}')"
                @class([
                    'flex w-full items-center gap-3 rounded-lg px-2 py-2 text-left',
                    'bg-gray-200/80 dark:bg-white/10' => $selected === $key,
                    'hover:bg-gray-100 dark:hover:bg-white/5' => $selected !== $key,
                ])
                role="option" aria-selected="{{ $selected === $key ? 'true' : 'false' }}">
                @include('filament.portal.contacts.avatar', [
                    'name' => (string) ($record['avatar_name'] ?? ''),
                    'photoUrl' => $record['photo_url'] ?? null,
                    'size' => 'sm',
                ])
                <span class="min-w-0 flex-1">
                    <span class="block truncate text-sm font-medium text-gray-950 dark:text-white">{{ $record['name'] }}</span>
                    <span class="block truncate text-xs text-gray-500 dark:text-gray-400">{{ $email }}</span>
                </span>
            </button>
        </li>
    @endforeach
</ul>

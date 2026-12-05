{{-- The Contacts app (App\Filament\Portal\Contacts): address books, the contact list, and the open contact. --}}
<x-filament-panels::page>
    @include('filament.portal.import.progress', ['import' => $this->importActivity()])
    <div class="nexusdav-contacts flex flex-col gap-6 lg:flex-row">
        <aside class="w-full shrink-0 space-y-6 lg:w-64" aria-label="{{ __('Address books') }}">
            <div>
                {{ $this->createContactAction }}
            </div>
            @if ($duplicatesUrl !== null)
                <a href="{{ $duplicatesUrl }}" class="flex items-center gap-2 rounded px-2 py-1 text-sm text-gray-700 hover:bg-gray-100 dark:text-gray-200 dark:hover:bg-white/5" data-find-duplicates>
                    <x-filament::icon icon="heroicon-m-users" class="h-4 w-4 shrink-0" />
                    <span class="truncate">{{ __('Find duplicates') }}</span>
                </a>
            @endif
            @foreach ([__('My address books') => $owned, __('Shared with me') => $shared] as $heading => $list)
                @if ($list !== [] || $loop->first)
                    <div>
                        <h3 class="mb-2 text-sm font-semibold text-gray-950 dark:text-white">{{ $heading }}</h3>
                        @if ($loop->first)
                            <div class="mb-2 flex flex-col items-start gap-1">
                                {{ $this->newAddressBookAction }}
                            </div>
                        @endif
                        <ul class="space-y-1">
                            @forelse ($list as $book)
                                <li class="flex items-center gap-2 text-sm" wire:key="address-book-{{ $book->id }}">
                                    <input type="checkbox" id="address-book-{{ $book->id }}" wire:click="toggleAddressBook({{ $book->id }})" @checked(! in_array($book->id, $hidden, true))
                                        class="h-4 w-4 rounded border-gray-300 text-primary-600 dark:border-white/20" />
                                    <label for="address-book-{{ $book->id }}" class="min-w-0 flex-1 truncate text-gray-700 dark:text-gray-200" @if ($book->ownerName) title="{{ __('from :name', ['name' => $book->ownerName]) }}" @elseif ($book->description) title="{{ $book->description }}" @endif>
                                        {{ $book->name }}
                                        @if ($book->ownerName)
                                            <span class="text-xs text-gray-500 dark:text-gray-400">{{ __('from :name', ['name' => $book->ownerName]) }}</span>
                                        @endif
                                    </label>
                                    @if (! $book->isWritable())
                                        <span title="{{ __('Read only') }}" class="shrink-0 text-gray-400">
                                            <x-filament::icon icon="heroicon-m-lock-closed" class="h-4 w-4" />
                                            <span class="sr-only">{{ __('Read only') }}</span>
                                        </span>
                                    @endif
                                    @if (($menus[$book->id] ?? []) !== [])
                                        <x-filament::dropdown placement="bottom-end" teleport>
                                            <x-slot name="trigger">
                                                <x-filament::icon-button icon="heroicon-m-ellipsis-horizontal" color="gray" size="sm" :label="__('Actions for :name', ['name' => $book->name])" />
                                            </x-slot>
                                            <x-filament::dropdown.list>
                                                @foreach ($menus[$book->id] as $item)
                                                    <x-filament::dropdown.list.item :icon="$item['icon']" :color="$item['danger'] ? 'danger' : 'gray'"
                                                        :tag="isset($item['url']) ? 'a' : 'button'" :href="$item['url'] ?? null"
                                                        :wire:click="isset($item['url']) ? null : 'mountAction(\'' . $item['action'] . '\', ' . \Illuminate\Support\Js::from($item['arguments']) . ')'"
                                                        x-on:click="close">
                                                        {{ $item['label'] }}
                                                    </x-filament::dropdown.list.item>
                                                @endforeach
                                            </x-filament::dropdown.list>
                                        </x-filament::dropdown>
                                    @endif
                                </li>
                            @empty
                                <li class="text-sm text-gray-500 dark:text-gray-400">{{ __('No address books') }}</li>
                            @endforelse
                        </ul>
                    </div>
                @endif
            @endforeach
            <a href="{{ \App\Filament\Portal\ContactsTrash::getUrl() }}" class="flex items-center gap-2 rounded px-2 py-1 text-sm text-gray-700 hover:bg-gray-100 dark:text-gray-200 dark:hover:bg-white/5" data-item-trash>
                <x-filament::icon icon="heroicon-m-trash" class="h-4 w-4 shrink-0" />
                <span class="truncate">{{ __('Trash') }}</span>
            </a>
        </aside>

        <div class="flex min-w-0 flex-1 flex-col gap-6 lg:flex-row">
            <section class="w-full min-w-0 shrink-0 lg:w-96 lg:max-w-96" aria-label="{{ __('Contacts') }}">
                {{ $this->table }}
            </section>

            <section class="nexusdav-contacts-detail min-w-0 flex-1" aria-label="{{ __('Details') }}">
                <x-filament::section>
                    @if (is_array($detail))
                        @include('filament.portal.contacts.details', $detail)
                    @elseif ($listEmpty)
                        <p class="text-sm text-gray-500 dark:text-gray-400">{{ $emptyDetail }}</p>
                    @endif
                </x-filament::section>
            </section>
        </div>
    </div>
</x-filament-panels::page>

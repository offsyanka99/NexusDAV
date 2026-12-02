{{-- The people a collection is shared with, in the portal's Share dialog (App\Portal\Sharing\ManagesShares). --}}
<div class="space-y-2">
    <h3 class="text-sm font-medium text-gray-950 dark:text-white">{{ __('Shared with') }}</h3>
    @if ($sharees === [])
        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Not shared with anyone') }}</p>
    @else
        <ul class="divide-y divide-gray-100 rounded-lg ring-1 ring-gray-950/5 dark:divide-white/5 dark:ring-white/10">
            @foreach ($sharees as $share)
                @php($userId = (int) $share['user']->getKey())
                <li class="flex items-center gap-3 px-3 py-2 text-sm" wire:key="sharee-{{ $ref->id }}-{{ $userId }}">
                    <span class="min-w-0 flex-1 truncate text-gray-950 dark:text-white">{{ \App\Services\Portal\PortalSharing::label($share['user']) }}</span>
                    <label class="sr-only" for="share-access-{{ $userId }}">{{ __('Access') }}</label>
                    <select id="share-access-{{ $userId }}"
                        wire:change="setShareAccess('{{ $ref->type }}', {{ $ref->id }}, {{ $userId }}, $event.target.value)"
                        class="rounded-lg border-gray-300 py-1 text-sm dark:border-white/10 dark:bg-white/5 dark:text-white">
                        @foreach ($accessOptions as $value => $label)
                            <option value="{{ $value }}" @selected($share['access'] === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                    <x-filament::icon-button icon="heroicon-m-x-mark" color="danger" :label="__('Remove')"
                        wire:click="removeShare('{{ $ref->type }}', {{ $ref->id }}, {{ $userId }})"
                        wire:confirm="{{ __('Remove this share?') }}" />
                </li>
            @endforeach
        </ul>
    @endif
</div>

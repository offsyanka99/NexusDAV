{{-- Shared with me in the Files app (App\Filament\Portal\SharedFiles): the files and folders shared with the user, and the folders inside a shared folder. --}}
<x-filament-panels::page>
    @if ($uploader !== null)
        @include('filament.portal.files.uploader')
    @endif
    <div class="space-y-4">
        <p class="text-sm">
            <a href="{{ $filesUrl }}" class="text-primary-600 hover:underline dark:text-primary-400">{{ __('Back to Files') }}</a>
        </p>

        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="min-w-0 space-y-1">
                <nav aria-label="{{ __('Breadcrumb') }}">
                    <ol class="flex flex-wrap items-center gap-1 text-sm">
                        @foreach ($breadcrumbs as $crumb)
                            <li class="flex items-center gap-1">
                                @if (! $loop->first)
                                    <x-filament::icon icon="heroicon-m-chevron-right" class="h-4 w-4 text-gray-400" />
                                @endif
                                @if ($loop->last)
                                    <span class="font-semibold text-gray-950 dark:text-white" aria-current="page">{{ $crumb['name'] }}</span>
                                @else
                                    <a href="{{ $crumb['url'] }}" class="text-primary-600 hover:underline dark:text-primary-400">{{ $crumb['name'] }}</a>
                                @endif
                            </li>
                        @endforeach
                    </ol>
                </nav>
                @if ($owner !== null)
                    <p class="text-sm text-gray-500 dark:text-gray-400" data-share-owner>{{ __('Shared by :name', ['name' => $owner]) }} · {{ $access }}</p>
                @endif
            </div>
            @if ($writable)
                <div>{{ $this->newMenu() }}</div>
            @endif
        </div>

        @if ($uploader !== null)
            @include('filament.portal.files.uploads', ['uploader' => $uploader])
        @endif

        {{ $this->table }}
    </div>
</x-filament-panels::page>

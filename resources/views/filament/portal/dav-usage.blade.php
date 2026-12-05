{{-- The user's calendar and contact bytes (PR 89), under the file storage. --}}
@if ($lines !== [])
    <dl class="mt-1 space-y-0.5 text-xs text-gray-500 dark:text-gray-400" data-dav-usage>
        @foreach ($lines as $line)
            <div class="flex justify-between gap-2">
                <dt>{{ $line['label'] }}</dt>
                <dd class="tabular-nums">{{ $line['size'] }}</dd>
            </div>
        @endforeach
    </dl>
@endif

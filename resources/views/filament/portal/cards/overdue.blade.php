{{-- OverdueTasksCard: open tasks past their due date, oldest first. --}}
<div class="space-y-2 text-sm">
    <ul class="space-y-1">
        @foreach ($tasks as $task)
            <li class="flex items-center justify-between gap-3">
                <span class="min-w-0 truncate text-gray-950 dark:text-white">{{ $task['title'] }}</span>
                <span class="shrink-0 text-danger-600 dark:text-danger-400" title="{{ $task['due'] }}">{{ $task['late'] }}</span>
            </li>
        @endforeach
    </ul>
    @if ($more > 0)
        <a href="{{ $url }}" class="block text-primary-600 hover:underline dark:text-primary-400">{{ trans_choice(':count more overdue task|:count more overdue tasks', $more, ['count' => $more]) }}</a>
    @endif
</div>

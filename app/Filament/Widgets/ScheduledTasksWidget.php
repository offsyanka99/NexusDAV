<?php

namespace App\Filament\Widgets;

use App\Filament\Pages\ScheduledTasks as ScheduledTasksPage;
use App\Services\Scheduling\ScheduledTaskRunner;
use App\Services\Scheduling\ScheduledTasks;
use App\Services\WorkerStatus;
use App\Support\ScheduledTaskLabels;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Support\Icons\Heroicon;

/**
 * The scheduled tasks on the Dashboard (PR 72): which task runs next and
 * when, the last result of each, and a warning when the queue worker, which
 * runs them, is not running.
 */
class ScheduledTasksWidget extends SchemaWidget
{
    protected static ?int $sort = 6;

    public static function canView(): bool
    {
        return ScheduledTasks::all() !== [];
    }

    protected function heading(): string
    {
        return __('Scheduled tasks');
    }

    protected function section(Section $section): Section
    {
        return $section->columns(['default' => 1, 'md' => 3]);
    }

    protected function entries(): array
    {
        $runner = app(ScheduledTaskRunner::class);
        $next = null;
        $entries = [];

        foreach (ScheduledTasks::all() as $key => $task) {
            $at = $runner->next($task);

            if ($at !== null && ($next === null || $at->lessThan($next['at']))) {
                $next = ['at' => $at, 'label' => $task->label()];
            }

            $status = $runner->latest($task)->status ?? ScheduledTaskLabels::NEVER;
            $entries[] = TextEntry::make('task_'.str_replace('-', '_', $key))
                ->label($task->label())
                ->state(ScheduledTaskLabels::status($status))
                ->badge()
                ->color(ScheduledTaskLabels::color($status))
                ->url(ScheduledTasksPage::getUrl());
        }

        $lead = [
            TextEntry::make('next_task')
                ->label(__('Next run'))
                ->columnSpanFull()
                ->weight('bold')
                ->state($next === null
                    ? __('Nothing is scheduled')
                    : __(':task, :time (:relative)', ['task' => $next['label'], 'time' => ScheduledTaskLabels::when($next['at']), 'relative' => $next['at']->diffForHumans()]))
                ->color($next === null ? 'gray' : null),
        ];

        if (app(WorkerStatus::class)->state() !== WorkerStatus::RUNNING) {
            $lead[] = TextEntry::make('worker')
                ->label(__('Queue worker'))
                ->hiddenLabel()
                ->columnSpanFull()
                ->state(__('Scheduled tasks run only while the queue worker is running. Without it, run php artisan nexusdav:schedule-run --due from a cron job.'))
                ->icon(Heroicon::ExclamationTriangle)
                ->iconColor('warning')
                ->color('warning');
        }

        return [...$lead, ...$entries];
    }
}

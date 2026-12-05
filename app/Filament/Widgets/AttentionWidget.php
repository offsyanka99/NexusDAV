<?php

namespace App\Filament\Widgets;

use App\Filament\Pages\Backups;
use App\Filament\Pages\Diagnostics;
use App\Filament\Pages\ScheduledTasks;
use App\Services\Backup\BackupTargets;
use App\Services\DiagnosticsSummary;
use App\Services\Mail\MailQueue;
use App\Services\Scheduling\ScheduledTaskRunner;
use App\Services\ServerHealth;
use App\Support\DatabaseHealth;
use App\Support\WorkerStatusLabel;
use Filament\Infolists\Components\TextEntry;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Number;

/**
 * Quiet when everything is fine. Otherwise counts for the last 24 hours,
 * each linking to Diagnostics. Names, addresses and reasons stay there.
 */
class AttentionWidget extends SchemaWidget
{
    protected static ?int $sort = 5;

    protected function heading(): string
    {
        return __('Needs attention');
    }

    protected function entries(): array
    {
        $diagnostics = Diagnostics::getUrl();
        $lines = [];

        if (! app(DatabaseHealth::class)->isUp()) {
            $lines[] = TextEntry::make('database')
                ->label(__('Database'))
                ->hiddenLabel()
                ->state(__('The database is unavailable'))
                ->color('danger')
                ->icon(Heroicon::XCircle)
                ->iconColor('danger');

            return $lines;
        }

        $summary = app(DiagnosticsSummary::class);
        $failedLogins = $summary->failedLogins();
        $davErrors = $summary->davErrors();

        if ($failedLogins > 0) {
            $lines[] = TextEntry::make('failed_logins')
                ->label(__('Failed logins'))
                ->hiddenLabel()
                ->state(trans_choice(':count failed login in the last 24 hours|:count failed logins in the last 24 hours', $failedLogins, ['count' => Number::format($failedLogins)]))
                ->icon(Heroicon::ExclamationTriangle)
                ->iconColor('warning')
                ->url($diagnostics);
        }

        if ($davErrors > 0) {
            $lines[] = TextEntry::make('dav_errors')
                ->label(__('DAV errors'))
                ->hiddenLabel()
                ->state(trans_choice(':count DAV error in the last 24 hours|:count DAV errors in the last 24 hours', $davErrors, ['count' => Number::format($davErrors)]))
                ->icon(Heroicon::ExclamationTriangle)
                ->iconColor('warning')
                ->url($diagnostics);
        }

        $health = app(ServerHealth::class);

        if ($health->disk()['state'] === ServerHealth::LOW) {
            $lines[] = TextEntry::make('disk')
                ->label(__('Disk'))
                ->hiddenLabel()
                ->state(__('Free space is low'))
                ->icon(Heroicon::ExclamationTriangle)
                ->iconColor('warning')
                ->url($diagnostics);
        }

        $failedJobs = (int) $health->queue()['failed'];

        if ($failedJobs > 0) {
            $lines[] = TextEntry::make('failed_jobs')
                ->label(__('Failed jobs'))
                ->hiddenLabel()
                ->state(trans_choice(':count job failed on the queue|:count jobs failed on the queue', $failedJobs, ['count' => Number::format($failedJobs)]))
                ->icon(Heroicon::ExclamationTriangle)
                ->iconColor('danger')
                ->url($diagnostics);
        }

        $failedMail = app(MailQueue::class)->failedCount();

        if ($failedMail > 0) {
            $lines[] = TextEntry::make('failed_mail')
                ->label(__('Mail'))
                ->hiddenLabel()
                ->state(trans_choice(':count email failed to send|:count emails failed to send', $failedMail, ['count' => Number::format($failedMail)]))
                ->icon(Heroicon::ExclamationTriangle)
                ->iconColor('danger')
                ->url($diagnostics);
        }

        if (WorkerStatusLabel::describe()['warning']) {
            $lines[] = TextEntry::make('worker')
                ->label(__('Queue worker'))
                ->hiddenLabel()
                ->state(__('WebDAV-Push is on, but the queue worker is not running. Push messages wait until it starts.'))
                ->icon(Heroicon::ExclamationTriangle)
                ->iconColor('warning')
                ->url($diagnostics);
        }

        $failedTasks = app(ScheduledTaskRunner::class)->failedLastRuns();

        if ($failedTasks > 0) {
            $lines[] = TextEntry::make('scheduled_tasks')
                ->label(__('Scheduled tasks'))
                ->hiddenLabel()
                ->state(trans_choice(':count scheduled task failed its last run|:count scheduled tasks failed their last run', $failedTasks, ['count' => Number::format($failedTasks)]))
                ->icon(Heroicon::ExclamationTriangle)
                ->iconColor('danger')
                ->url(ScheduledTasks::getUrl());
        }

        if (app(BackupTargets::class)->lastCopy()['reason'] ?? null) {
            $lines[] = TextEntry::make('backup_copy')
                ->label(__('Backups'))
                ->hiddenLabel()
                ->state(__('The last backup was not copied to the backup target'))
                ->icon(Heroicon::ExclamationTriangle)
                ->iconColor('warning')
                ->url(Backups::getUrl());
        }

        if ($lines === []) {
            $lines[] = TextEntry::make('quiet')
                ->label(__('Status'))
                ->hiddenLabel()
                ->state(__('Nothing needs attention'))
                ->icon(Heroicon::CheckCircle)
                ->iconColor('success');
        }

        return $lines;
    }
}

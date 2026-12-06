<?php

namespace App\Services\Scheduling\Tasks;

use App\Models\User;
use App\Services\DiagnosticsSummary;
use App\Services\Mail\MailMessage;
use App\Services\Mail\MailTemplates;
use App\Services\Mail\OutboundMail;
use App\Services\Scheduling\ScheduledTask;
use App\Services\Scheduling\TaskOutcome;
use App\Services\ServerHealth;
use Illuminate\Support\Facades\DB;

/**
 * Mails each active admin the counts of the last day (PR 100): new users,
 * failed sign-ins, failed jobs and whether free space is low. Counts only:
 * no names, titles or addresses. Skipped while outbound email is off. A
 * template_admin_summary replaces the text (PR 114).
 */
class AdminReportTask extends ScheduledTask
{
    public const TYPE = 'admin-report';

    public function key(): string
    {
        return 'admin-report';
    }

    public function label(): string
    {
        return __('Email the admin summary');
    }

    public function description(): string
    {
        return __('Emails each active admin the counts of the last day: new users, failed sign-ins, failed jobs and whether free space is low.');
    }

    public function defaultSchedule(): string
    {
        return '0 7 * * *';
    }

    public function run(): TaskOutcome
    {
        $mail = app(OutboundMail::class);

        if (! $mail->enabled()) {
            return TaskOutcome::ok('Not sent: outbound email is off.');
        }

        $summary = app(DiagnosticsSummary::class);
        $health = app(ServerHealth::class);
        $counts = [
            'users' => User::query()->where('created_at', '>=', $summary->since())->count(),
            'logins' => $summary->failedLogins(),
            'jobs' => DB::table('failed_jobs')->count(),
        ];
        $disk = $health->disk()['state'];
        $templates = app(MailTemplates::class);
        $sent = 0;

        foreach (User::query()->where('is_admin', true)->where('is_active', true)->where('email', '!=', '')->orderBy('id')->get() as $admin) {
            $locale = $admin->resolvedLocale();
            $lines = [
                __('In the last 24 hours:', [], $locale),
                __('New users: :count', ['count' => $counts['users']], $locale),
                __('Failed sign-ins: :count', ['count' => $counts['logins']], $locale),
                '',
                __('Now:', [], $locale),
                __('Failed jobs: :count', ['count' => $counts['jobs']], $locale),
                match ($disk) {
                    ServerHealth::LOW => __('Free space: low', [], $locale),
                    ServerHealth::OK => __('Free space: OK', [], $locale),
                    default => __('Free space: unavailable', [], $locale),
                },
            ];

            $message = $templates->apply(new MailMessage(self::TYPE, $admin->email, __('Daily server summary', [], $locale), implode("\n", $lines)), MailTemplates::ADMIN_SUMMARY, $locale, [
                'new_users' => $counts['users'],
                'failed_signins' => $counts['logins'],
                'failed_jobs' => $counts['jobs'],
                'disk' => MailTemplates::diskWord(match ($disk) {
                    ServerHealth::LOW => 'low',
                    ServerHealth::OK => 'ok',
                    default => '',
                }, $locale),
                'hours' => DiagnosticsSummary::WINDOW_HOURS,
            ]);

            if ($mail->queue($message)) {
                $sent++;
            }
        }

        return TaskOutcome::ok(':count summary sent.|:count summaries sent.', ['count' => $sent]);
    }
}

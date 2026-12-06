<?php

namespace App\Services\Scheduling\Tasks;

use App\Filament\Portal\Calendar;
use App\Models\User;
use App\Portal\PortalState;
use App\Services\Mail\MailMessage;
use App\Services\Mail\MailTemplates;
use App\Services\Mail\OutboundMail;
use App\Services\Portal\CalendarReader;
use App\Services\Portal\PortalCollections;
use App\Services\Portal\PortalConfig;
use App\Services\Portal\PortalTasks;
use App\Services\Scheduling\ScheduledTask;
use App\Services\Scheduling\TaskOutcome;
use Carbon\CarbonImmutable;

/**
 * Mails each user who turned on Daily agenda by email (PR 100) their events
 * of the next seven days, from the calendars they show in the portal, and
 * their overdue tasks, in their language and time zone. Nothing is sent to
 * a user with neither, nor while outbound email or the portal is off (the
 * switch is on the portal's Account page).
 */
class AgendaMailTask extends ScheduledTask
{
    public const TYPE = 'agenda';

    public const DAYS = 7;

    public function key(): string
    {
        return 'agenda-mail';
    }

    public function label(): string
    {
        return __('Email daily agendas');
    }

    public function description(): string
    {
        return __('Emails each user who turned on Daily agenda by email their events of the next seven days and their overdue tasks.');
    }

    public function defaultSchedule(): string
    {
        return '30 6 * * *';
    }

    public function run(): TaskOutcome
    {
        $mail = app(OutboundMail::class);

        if (! $mail->enabled()) {
            return TaskOutcome::ok('Not sent: outbound email is off.');
        }

        if (! PortalConfig::enabled()) {
            return TaskOutcome::ok('Not sent: the user portal is off.');
        }

        $sent = 0;
        $templates = app(MailTemplates::class);

        foreach (User::query()->where('agenda_mail', true)->where('is_active', true)->where('email', '!=', '')->lazyById(100) as $user) {
            $agenda = $this->agenda($user);

            if ($agenda === null) {
                continue;
            }

            $locale = $user->resolvedLocale();
            $message = $templates->apply(
                new MailMessage(self::TYPE, $user->email, __('Your agenda', [], $locale), $agenda['text']),
                MailTemplates::DAILY_AGENDA,
                $locale,
                ['name' => $user->getFilamentName()],
                ['events' => $agenda['events'], 'tasks' => $agenda['tasks']],
            );

            if ($mail->queue($message)) {
                $sent++;
            }
        }

        return TaskOutcome::ok(':count agenda sent.|:count agendas sent.', ['count' => $sent]);
    }

    /**
     * The mail's text with the events and tasks a template repeats, or null
     * when there is nothing to send.
     *
     * @return array{text: string, events: list<array{day: string, time: string, title: string}>, tasks: list<array{title: string, due: string}>}|null
     */
    private function agenda(User $user): ?array
    {
        $locale = $user->resolvedLocale();
        $zone = $user->resolvedTimezone();
        $now = CarbonImmutable::now($zone);
        $today = $now->startOfDay();
        $time = (string) config('nexusdav.time_format', '24') === '12' ? 'g:i A' : 'H:i';
        $hidden = app(PortalState::class)->get($user, Calendar::STATE_HIDDEN, []);
        $hidden = is_array($hidden) ? array_map('intval', $hidden) : [];
        $ids = [];

        foreach (app(PortalCollections::class)->calendars($user) as $ref) {
            if ($ref->takes('VEVENT') && ! in_array($ref->id, $hidden, true)) {
                $ids[] = $ref->id;
            }
        }

        $events = $ids === [] ? [] : app(CalendarReader::class)->between($user, $now, $today->addDays(self::DAYS), $ids)->occurrences;
        $tasks = app(PortalTasks::class)->overdue($user, PHP_INT_MAX);

        if ($events === [] && $tasks === []) {
            return null;
        }

        $lines = $events === [] ? [] : [__('Events of the next seven days', [], $locale)];
        $day = null;
        $items = [];
        $overdue = [];

        foreach ($events as $occurrence) {
            $start = $occurrence->start->setTimezone($zone);
            // An event that began before today and is still on shows under today.
            $date = $start->lessThan($today) ? $today : $start->startOfDay();
            $dayLabel = $date->locale($locale)->isoFormat('dddd, ll');

            if ($day === null || ! $date->equalTo($day)) {
                $lines[] = '';
                $lines[] = $dayLabel;
                $day = $date;
            }

            $title = filled($occurrence->title) ? (string) $occurrence->title : __('(no title)', [], $locale);
            $at = $occurrence->allDay || $start->lessThan($today) ? __('All day', [], $locale) : $start->format($time);
            $lines[] = '  '.$at.'  '.$title;
            $items[] = ['day' => $dayLabel, 'time' => $at, 'title' => $title];
        }

        if ($tasks !== []) {
            $lines[] = '';
            $lines[] = __('Overdue tasks', [], $locale);

            foreach ($tasks as $task) {
                $date = $task['due'] === null ? '' : $task['due']->setTimezone($zone)->locale($locale)->isoFormat('ll');
                $title = $task['title'] !== '' ? $task['title'] : __('(no title)', [], $locale);
                $lines[] = '  '.$title.($date === '' ? '' : ' ('.__('due :date', ['date' => $date], $locale).')');
                $overdue[] = ['title' => $title, 'due' => $date];
            }
        }

        return ['text' => trim(implode("\n", $lines)), 'events' => $items, 'tasks' => $overdue];
    }
}

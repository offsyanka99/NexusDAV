# Scheduled tasks (admin panel)

Version 2, PR 71 and PR 72. How the server runs its maintenance on a schedule and how an admin sees and changes it.

## Purpose

Some work has to happen without anyone asking: refreshing holiday calendars, removing temporary files, pruning old records. Before Version 2 it ran only when traffic triggered it. A scheduled task runs at a time the admin chooses, on the queue worker, and its result is visible.

## Decisions

| | Decision |
|---|---|
| Runner | Our own, called from the worker's loop about once a minute, not Laravel's `schedule:run`: it makes up a missed run, keeps a history and supports Run now |
| Schedule | One panel setting per task, a five-field cron expression in the server time zone, or Off. Derived from the task class, so it has an environment variable (`NEXUSDAV_SCHEDULE_<TASK>`, which locks it) and is in the settings file |
| Frequency | At most hourly (the minute is one number); a day of the month 1 to 28 |
| Where | A queued job on the existing worker, one per run, one try, its own timeout (default 600 s). The queue's `retry_after` is 900 s |
| Missed runs | Made once at the next check (`catch-up`), however many were missed. Off tasks are never made up |
| Overlap | A task whose run is queued or running is not queued again; a cache lock per task guards the run itself |
| History | The last 30 runs per task: status, trigger, times, duration, a summary with counts only. A failure keeps the exception's class only |
| Who | Admins only. A schedule change is logged with the task key, never the value |
| Without the worker | `php artisan nexusdav:schedule-run --due` from a host cron |

## Page

**Scheduled tasks** (navigation after Diagnostics). The subheading names the server time zone and says when the queue worker is not running.

| Column | Content |
|---|---|
| Task | Label and one-line description |
| Schedule | In words: "Every day at 03:00", "Every Monday at 04:15", "Every month on day 1 at 03:00", "Custom: 0 */6 * * *", "Off". A lock and "Set by NEXUSDAV_SCHEDULE_…" when the environment sets it |
| Last run | Badge (Never run, Waiting for the worker, Running, OK, Warning, Failed, Skipped), then the time, the duration and the summary |
| Next run | Date and time in the server zone, or Off |

Row actions:

- **Edit schedule:** Runs (Off, Daily, Weekly, Monthly, Custom), then the day of the week, the day of the month (1 to 28) or a cron expression, and the time. The dialog shows the next run it makes. Disabled, with the variable's name, when the environment sets the schedule.
- **Run now:** queues a run (trigger `manual`); disabled while one is waiting or running. The notification says whether the worker is running.
- **History:** the last 30 runs, newest first: result, time, trigger (Scheduled, Catch-up, Run now, Start-up), duration and summary.

## Dashboard

The **Scheduled tasks** card (after Needs attention) shows the next task due and when, each task's last result as a badge linking to the page, and, while the worker is not running, that the tasks need it (or a host cron). It is hidden while the server has no scheduled tasks. **Needs attention** counts the tasks whose last finished run failed.

## Tasks

| Key | Default | PR |
|---|---|---|
| `holidays-refresh` | Monthly, the 1st at 03:00; also at each app start (`start-up`) | 73 |
| `clean-temporary-files` | Daily at 04:00; also in `nexusdav:prepare` (`start-up`) | 73 |
| `birthdays-refresh` | Daily at 05:00 | 92 |
| `empty-trash` | Daily at 04:30 | 86, and 87 for events, tasks, notes and contacts |
| `backup` | Daily at 03:00; time limit 840 seconds | Automatic backups (2.2.0) |
| `prune-diagnostics` | Daily at 02:00 | 74 |
| `prune-push-subscriptions` | Daily at 02:15 | 74 |
| `prune-sync-history` | Daily at 02:30 | 74 |
| `clean-expired-records` | Daily at 02:45 | 74 |
| `count-file-storage` | Weekly, Sunday at 03:30 | 75 |
| `agenda-mail` | Daily at 06:30 | 100 of the 2.x.x plan |
| `admin-report` | Daily at 07:00 | 100 of the 2.x.x plan |

The guide describes what each one does ([Scheduled tasks](../guide.md#scheduled-tasks)).

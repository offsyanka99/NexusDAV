<?php

namespace Tests\Feature;

use App\Jobs\RunScheduledTask;
use App\Listeners\DispatchScheduledTasks;
use App\Models\ScheduledTaskRun;
use App\Services\Scheduling\CronSchedule;
use App\Services\Scheduling\ScheduledTask;
use App\Services\Scheduling\ScheduledTaskRunner;
use App\Services\Scheduling\ScheduledTasks;
use App\Services\SettingsService;
use App\Services\SettingsTransfer;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Tests\Support\Scheduling\CountingTask;
use Tests\Support\Scheduling\FailingTask;
use Tests\Support\Scheduling\OffTask;
use Tests\TestCase;

/**
 * PR 71: the scheduler's foundation.
 */
class ScheduledTasksTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['nexusdav.env_set' => [], 'nexusdav.default_timezone' => 'UTC']);
        CountingTask::$runs = 0;
        ScheduledTasks::fake([CountingTask::class, FailingTask::class, OffTask::class]);
    }

    public function test_previous_and_next_times_for_daily_weekly_and_monthly_schedules(): void
    {
        $now = CarbonImmutable::parse('2026-12-02 10:00', 'UTC');

        $this->assertSame('2026-12-02 03:00', CronSchedule::previous('0 3 * * *', $now)?->format('Y-m-d H:i'));
        $this->assertSame('2026-12-03 03:00', CronSchedule::next('0 3 * * *', $now)?->format('Y-m-d H:i'));
        // Wednesday December 2: the last Monday and the next one.
        $this->assertSame('2026-11-30 04:15', CronSchedule::previous('15 4 * * 1', $now)?->format('Y-m-d H:i'));
        $this->assertSame('2026-12-07 04:15', CronSchedule::next('15 4 * * 1', $now)?->format('Y-m-d H:i'));
        $this->assertSame('2026-12-01 03:00', CronSchedule::previous('0 3 1 * *', $now)?->format('Y-m-d H:i'));
        $this->assertSame('2027-01-01 03:00', CronSchedule::next('0 3 1 * *', $now)?->format('Y-m-d H:i'));
        // At the time itself it is due now, not a day ago.
        $this->assertSame('2026-12-02 03:00', CronSchedule::previous('0 3 * * *', $now->setTime(3, 0, 30))?->format('Y-m-d H:i'));

        // Month ends: day 28 is in every month.
        $this->assertSame('2027-02-28 03:00', CronSchedule::next('0 3 28 * *', CarbonImmutable::parse('2027-01-31 12:00', 'UTC'))?->format('Y-m-d H:i'));

        // The server's zone, across the change to summer time (Berlin, March 29, 2026).
        config(['nexusdav.default_timezone' => 'Europe/Berlin']);
        $this->assertSame('2026-03-28 02:00', CronSchedule::next('0 3 * * *', CarbonImmutable::parse('2026-03-27 12:00', 'UTC'))?->format('Y-m-d H:i'));
        $this->assertSame('2026-03-29 01:00', CronSchedule::next('0 3 * * *', CarbonImmutable::parse('2026-03-28 12:00', 'UTC'))?->format('Y-m-d H:i'));
        $this->assertSame('2026-10-25 03:00', CronSchedule::next('0 4 * * *', CarbonImmutable::parse('2026-10-24 12:00', 'UTC'))?->format('Y-m-d H:i'));

        $this->assertNull(CronSchedule::next('', $now));
        $this->assertNull(CronSchedule::previous('', $now));
    }

    public function test_a_schedule_runs_at_most_hourly_and_a_monthly_day_is_1_to_28(): void
    {
        foreach (['* 3 * * *', '*/5 * * * *', '0-30 3 * * *', '0 3 29 * *', '0 3 0 * *', '0 3 L * *', '0 25 * * *', '@daily', '0 3 * *', 'every day', '60 3 * * *'] as $refused) {
            $this->assertNull(CronSchedule::normalize($refused), $refused);
        }

        $this->assertSame('', CronSchedule::normalize('off'));
        $this->assertSame('', CronSchedule::normalize(' '));
        $this->assertSame('5 3 * * *', CronSchedule::normalize(' 05  3 * * * '));
        $this->assertSame('0 3 1,15 * *', CronSchedule::normalize('0 3 1,15 * *'));
        $this->assertSame('0 * * * *', CronSchedule::normalize('0 * * * *'));
        $this->assertSame('0 3 28 * *', CronSchedule::normalize('0 3 28 * *'));
        $this->assertNull(CronSchedule::normalize(null));

        $this->assertSame('Every day at 03:00', CronSchedule::describe('0 3 * * *'));
        $this->assertSame('Every Monday at 04:15', CronSchedule::describe('15 4 * * 1'));
        $this->assertSame('Every month on day 1 at 03:00', CronSchedule::describe('0 3 1 * *'));
        $this->assertSame('Custom: 0 */6 * * *', CronSchedule::describe('0 */6 * * *'));
        $this->assertSame('Off', CronSchedule::describe(''));
        config(['nexusdav.time_format' => '12']);
        $this->assertSame('Every day at 3:00 PM', CronSchedule::describe('0 15 * * *'));
    }

    public function test_the_schedule_is_a_setting_derived_from_the_task_with_its_environment_lock(): void
    {
        $settings = app(SettingsService::class);
        $runner = app(ScheduledTaskRunner::class);
        $task = new CountingTask;

        $definition = SettingsService::definitions()['schedule_test_counter'];
        $this->assertSame(['config' => 'nexusdav.schedules.schedule_test_counter', 'env' => 'NEXUSDAV_SCHEDULE_TEST_COUNTER', 'type' => 'cron', 'default' => '0 3 * * *'], $definition);
        $this->assertSame('0 3 * * *', $runner->expression($task));

        $settings->save(['schedule_test_counter' => '15 4 * * 1']);
        $this->assertSame('15 4 * * 1', $runner->expression($task));
        $settings->save(['schedule_test_counter' => 'off']);
        $this->assertSame('', $runner->expression($task));

        $this->assertThrows(fn () => $settings->save(['schedule_test_counter' => '* * * * *']), InvalidArgumentException::class);

        // Set in the environment: locked, and a save is ignored.
        $settings->replace(['schedule_test_counter' => null]);
        config(['nexusdav.env_set' => ['NEXUSDAV_SCHEDULE_TEST_COUNTER'], 'nexusdav.schedules.schedule_test_counter' => '45 5 * * *']);
        $settings->apply();
        $this->assertTrue($runner->isLocked($task));
        $this->assertSame('45 5 * * *', $runner->expression($task));
        $settings->save(['schedule_test_counter' => '0 1 * * *']);
        $this->assertSame('45 5 * * *', $runner->expression($task));
    }

    public function test_the_settings_file_carries_a_changed_schedule_with_the_tasks_label(): void
    {
        $transfer = app(SettingsTransfer::class);
        $this->assertNull($transfer->export()['settings']['schedule_test_counter']);

        app(SettingsService::class)->save(['schedule_test_counter' => '0 4 1 * *', 'schedule_test_off' => '0 5 * * *']);
        $settings = app(SettingsTransfer::class)->export()['settings'];
        $this->assertSame('0 4 1 * *', $settings['schedule_test_counter']);
        $this->assertSame('0 5 * * *', $settings['schedule_test_off']);
        $this->assertSame('Test counter', $transfer->label('schedule_test_counter'));
        $this->assertSame('Every month on day 1 at 04:00', $transfer->display('schedule_test_counter', '0 4 1 * *'));

        $plan = $transfer->plan(['schedule_test_counter' => '* * * * *'], true);
        $this->assertSame(SettingsTransfer::SKIP_INVALID, $plan['skipped']['schedule_test_counter'] ?? null);
    }

    public function test_the_worker_loop_queues_a_due_task_once_and_makes_up_a_missed_run_once(): void
    {
        Queue::fake();
        app(SettingsService::class)->save(['schedule_test_failing' => 'off']);
        $this->travelTo(CarbonImmutable::parse('2026-12-02 03:00:20', 'UTC'));
        ScheduledTaskRun::query()->create(['task' => 'test-counter', 'trigger' => 'scheduled', 'status' => 'ok', 'queued_at' => CarbonImmutable::parse('2026-12-01 03:00', 'UTC')]);

        event(new Looping('database', 'default'));
        Queue::assertPushed(RunScheduledTask::class, 1);
        Queue::assertPushed(RunScheduledTask::class, fn (RunScheduledTask $job): bool => $job->task === 'test-counter' && $job->timeout === 45);
        $this->assertSame('scheduled', ScheduledTaskRun::query()->latest('id')->value('trigger'));

        // The next loops in the same minute and while the run waits queue nothing.
        event(new Looping('database', 'default'));
        DispatchScheduledTasks::reset();
        event(new Looping('database', 'default'));
        Queue::assertPushed(RunScheduledTask::class, 1);

        // The run finishes; the worker is then down for three days.
        ScheduledTaskRun::query()->latest('id')->first()?->forceFill(['status' => 'ok'])->save();
        $this->travelTo(CarbonImmutable::parse('2026-12-05 11:00', 'UTC'));
        DispatchScheduledTasks::reset();
        event(new Looping('database', 'default'));
        Queue::assertPushed(RunScheduledTask::class, 2);
        $this->assertSame('catch-up', ScheduledTaskRun::query()->latest('id')->value('trigger'));

        ScheduledTaskRun::query()->latest('id')->first()?->forceFill(['status' => 'ok'])->save();
        DispatchScheduledTasks::reset();
        event(new Looping('database', 'default'));
        Queue::assertPushed(RunScheduledTask::class, 2);

        // An Off task is never due, however long it waited.
        $this->assertSame(0, ScheduledTaskRun::query()->where('task', 'test-off')->count());
        $this->assertNull(app(ScheduledTaskRunner::class)->due(new OffTask));
    }

    public function test_a_run_records_its_result_and_a_failure_keeps_only_the_exception_class(): void
    {
        Log::spy();
        $runner = app(ScheduledTaskRunner::class);

        $failed = $runner->runNow(new FailingTask, ScheduledTaskRun::TRIGGER_MANUAL);
        $ok = $runner->runNow(new CountingTask, ScheduledTaskRun::TRIGGER_MANUAL);

        $this->assertSame('failed', $failed->status);
        $this->assertSame('RuntimeException', $failed->summary);
        $this->assertSame('Error: RuntimeException', $failed->summaryText());
        $this->assertNotNull($failed->duration_ms);
        $this->assertSame('ok', $ok->status);
        $this->assertSame('1 item checked.', $ok->summaryText());
        $this->assertNotNull($ok->started_at);
        $this->assertNotNull($ok->finished_at);

        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $message === 'Scheduled task failed' && $context === ['task' => 'test-failing', 'trigger' => 'manual', 'exception' => 'RuntimeException'])->once();
        Log::shouldNotHaveReceived('error');
        $this->assertStringNotContainsString('secret-value', (string) json_encode(ScheduledTaskRun::query()->get()->toArray()));
    }

    public function test_two_runs_of_a_task_never_overlap(): void
    {
        $lock = Cache::lock('nexusdav:scheduled-task:test-counter', 60);
        $this->assertTrue($lock->get());

        $run = app(ScheduledTaskRunner::class)->runNow(new CountingTask, ScheduledTaskRun::TRIGGER_MANUAL);
        $this->assertSame('skipped', $run->status);
        $this->assertSame('Skipped: another run of this task was still going.', $run->summaryText());
        $this->assertSame(0, CountingTask::$runs);
        $lock->release();

        // A queued run blocks Run now and the schedule.
        Queue::fake();
        $runner = app(ScheduledTaskRunner::class);
        $this->assertNotNull($runner->queue(new CountingTask, ScheduledTaskRun::TRIGGER_MANUAL));
        $this->assertNull($runner->queue(new CountingTask, ScheduledTaskRun::TRIGGER_MANUAL));
        $this->assertNull($runner->due(new CountingTask));

        // A queued run whose job was lost stops blocking after a day.
        $this->travel(25)->hours();
        $this->assertNotNull($runner->due(new CountingTask));
        $this->assertSame('The worker never started this run.', ScheduledTaskRun::query()->orderBy('id')->get()->last()?->summaryText());
    }

    public function test_the_job_has_one_try_the_tasks_timeout_and_a_timeout_is_recorded(): void
    {
        Queue::fake();
        $run = app(ScheduledTaskRunner::class)->queue(new CountingTask, ScheduledTaskRun::TRIGGER_MANUAL);
        $job = new RunScheduledTask('test-counter', (int) $run?->id);

        $this->assertSame(1, $job->tries);
        $this->assertSame(45, $job->timeout);
        $this->assertTrue($job->failOnTimeout);

        $job->failed(new TimeoutExceededException('took too long'));
        $this->assertSame('failed', $run?->refresh()->status);
        $this->assertSame('The run took longer than its time limit.', $run?->summaryText());

        // The job runs the task when the worker takes it.
        $next = app(ScheduledTaskRunner::class)->queue(new CountingTask, ScheduledTaskRun::TRIGGER_MANUAL);
        (new RunScheduledTask('test-counter', (int) $next?->id))->handle(app(ScheduledTaskRunner::class));
        $this->assertSame('ok', $next?->refresh()->status);
        $this->assertSame(1, CountingTask::$runs);
    }

    public function test_the_history_keeps_the_last_30_runs_of_each_task(): void
    {
        $runner = app(ScheduledTaskRunner::class);
        $runner->runNow(new FailingTask, ScheduledTaskRun::TRIGGER_MANUAL);

        for ($i = 0; $i < 35; $i++) {
            $runner->runNow(new CountingTask, ScheduledTaskRun::TRIGGER_MANUAL);
        }

        $this->assertSame(30, ScheduledTaskRun::query()->where('task', 'test-counter')->count());
        $this->assertSame('35 items checked.', $runner->history(new CountingTask)[0]->summaryText());
        $this->assertSame(1, ScheduledTaskRun::query()->where('task', 'test-failing')->count());
    }

    public function test_the_queue_hands_out_a_job_again_only_after_every_tasks_timeout(): void
    {
        $retryAfter = (int) config('queue.connections.database.retry_after');
        $timeouts = array_map(fn (ScheduledTask $task): int => $task->timeout(), ScheduledTasks::all());

        $this->assertSame(900, $retryAfter);
        $this->assertGreaterThan(max([ScheduledTask::DEFAULT_TIMEOUT, ...$timeouts]), $retryAfter);
    }

    public function test_the_commands_run_a_task_now_or_what_is_due_and_list_the_tasks(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-02 10:00', 'UTC'));

        $this->artisan('nexusdav:schedule-run', ['--task' => 'test-counter'])->expectsOutputToContain('test-counter: ok (manual). 1 item checked.')->assertSuccessful();
        $this->artisan('nexusdav:schedule-run', ['--task' => 'nope'])->assertFailed();
        $this->artisan('nexusdav:schedule-run')->assertFailed();

        // Run now at 10:00 counts as the run of 03:00: only the failing task is due.
        $this->artisan('nexusdav:schedule-run', ['--due' => true])->expectsOutputToContain('test-failing: failed (catch-up). Error: RuntimeException')->assertFailed();
        $this->artisan('nexusdav:schedule-run', ['--due' => true])->expectsOutput('Nothing is due.')->assertSuccessful();

        $this->assertSame(0, $this->withoutMockingConsoleOutput()->artisan('nexusdav:schedule-list'));
        $this->assertMatchesRegularExpression('/test-counter\s+\|\s+0 3 \* \* \*\s+\|\s+panel\s+\|\s+2026-12-03 03:00\s+\|\s+ok 2026-12-02 10:00/', Artisan::output());
    }
}

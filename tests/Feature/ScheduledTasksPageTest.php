<?php

namespace Tests\Feature;

use App\Filament\Pages\ScheduledTasks;
use App\Filament\Widgets\AttentionWidget;
use App\Filament\Widgets\ScheduledTasksWidget;
use App\Jobs\RunScheduledTask;
use App\Models\ScheduledTaskRun;
use App\Models\User;
use App\Services\Scheduling\ScheduledTaskRunner;
use App\Services\Scheduling\ScheduledTasks as TaskRegistry;
use App\Services\SettingsService;
use App\Services\WorkerStatus;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\Scheduling\CountingTask;
use Tests\Support\Scheduling\FailingTask;
use Tests\TestCase;

/**
 * PR 72: the Scheduled tasks page and the Dashboard tile.
 */
class ScheduledTasksPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['nexusdav.env_set' => [], 'nexusdav.default_timezone' => 'UTC']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        TaskRegistry::fake([CountingTask::class, FailingTask::class]);
        CountingTask::$runs = 0;
        $this->travelTo(CarbonImmutable::parse('2026-12-02 10:00', 'UTC'));
        $this->actingAs(User::factory()->create(['username' => 'root', 'is_admin' => true, 'is_active' => true]));
    }

    public function test_the_page_lists_each_task_with_its_schedule_last_and_next_run(): void
    {
        app(ScheduledTaskRunner::class)->runNow(new CountingTask, ScheduledTaskRun::TRIGGER_MANUAL);

        $this->get('/admin/scheduled-tasks')->assertOk()
            ->assertSee(['Scheduled tasks', 'Test counter', 'Counts its runs.', 'Every day at 03:00', 'OK', '1 item checked.', 'Dec 3, 2026 03:00'])
            ->assertSee(['Test failing', 'Every day at 02:30', 'Never run'])
            ->assertSee('The queue worker is not running, so no task runs now.');
    }

    public function test_editing_a_schedule_saves_it_logs_the_task_only_and_validates_it(): void
    {
        Log::spy();

        Livewire::test(ScheduledTasks::class)
            ->mountAction(TestAction::make('editSchedule')->table('test-counter'))
            ->assertSchemaStateSet(['frequency' => 'daily', 'time' => '03:00'])
            ->fillForm(['frequency' => 'monthly', 'day' => '15', 'time' => '04:30'])
            ->assertMountedActionModalSee('Dec 15, 2026 04:30')
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertNotified('Saved');

        $this->assertSame('30 4 15 * *', app(SettingsService::class)->get('schedule_test_counter'));
        Log::shouldHaveReceived('info')->with('Scheduled task schedule changed', ['task' => 'test-counter'])->once();

        Livewire::test(ScheduledTasks::class)
            ->mountAction(TestAction::make('editSchedule')->table('test-counter'))
            ->assertSchemaStateSet(['frequency' => 'monthly', 'day' => 15, 'time' => '04:30'])
            ->fillForm(['frequency' => 'weekly', 'weekday' => '0', 'time' => '23:05'])
            ->callMountedAction();
        $this->assertSame('5 23 * * 0', app(SettingsService::class)->get('schedule_test_counter'));

        Livewire::test(ScheduledTasks::class)
            ->mountAction(TestAction::make('editSchedule')->table('test-counter'))
            ->fillForm(['frequency' => 'custom', 'expression' => '*/5 * * * *'])
            ->callMountedAction()
            ->assertHasFormErrors(['expression']);

        Livewire::test(ScheduledTasks::class)
            ->mountAction(TestAction::make('editSchedule')->table('test-counter'))
            ->fillForm(['frequency' => 'daily', 'time' => '25:00'])
            ->callMountedAction()
            ->assertHasFormErrors(['time']);

        Livewire::test(ScheduledTasks::class)
            ->mountAction(TestAction::make('editSchedule')->table('test-counter'))
            ->fillForm(['frequency' => 'custom', 'expression' => '0 */6 * * *'])
            ->callMountedAction()
            ->assertHasNoFormErrors();
        $this->assertSame('0 */6 * * *', app(SettingsService::class)->get('schedule_test_counter'));

        Livewire::test(ScheduledTasks::class)
            ->mountAction(TestAction::make('editSchedule')->table('test-counter'))
            ->assertSchemaStateSet(['frequency' => 'custom', 'expression' => '0 */6 * * *'])
            ->fillForm(['frequency' => ''])
            ->callMountedAction();
        $this->assertSame('', app(SettingsService::class)->get('schedule_test_counter'));
        $this->get('/admin/scheduled-tasks')->assertSee('Off');
    }

    public function test_a_schedule_set_by_the_environment_cannot_be_edited(): void
    {
        config(['nexusdav.env_set' => ['NEXUSDAV_SCHEDULE_TEST_COUNTER'], 'nexusdav.schedules.schedule_test_counter' => '0 5 * * *']);
        app(SettingsService::class)->apply();

        Livewire::test(ScheduledTasks::class)
            ->assertActionDisabled(TestAction::make('editSchedule')->table('test-counter'))
            ->assertActionEnabled(TestAction::make('editSchedule')->table('test-failing'))
            ->assertSee('Set by NEXUSDAV_SCHEDULE_TEST_COUNTER')
            ->assertSee('Every day at 05:00');
    }

    public function test_run_now_queues_one_job_and_shows_it_waiting(): void
    {
        Queue::fake();

        Livewire::test(ScheduledTasks::class)
            ->callAction(TestAction::make('runNow')->table('test-counter'))
            ->assertNotified('Queued')
            ->assertSee('Waiting for the worker')
            ->assertActionDisabled(TestAction::make('runNow')->table('test-counter'));

        Queue::assertPushed(RunScheduledTask::class, 1);
        $run = ScheduledTaskRun::query()->sole();
        $this->assertSame(['test-counter', 'manual', 'queued'], [$run->task, $run->trigger, $run->status]);

        // History lists the runs, newest first.
        (new RunScheduledTask('test-counter', $run->id))->handle(app(ScheduledTaskRunner::class));
        Livewire::test(ScheduledTasks::class)
            ->mountAction(TestAction::make('history')->table('test-counter'))
            ->assertMountedActionModalSee(['History of Test counter', 'Dec 2, 2026 10:00', 'Run now', '1 item checked.']);
        Livewire::test(ScheduledTasks::class)
            ->mountAction(TestAction::make('history')->table('test-failing'))
            ->assertMountedActionModalSee('This task has not run yet.');
    }

    public function test_the_dashboard_tile_and_the_attention_item(): void
    {
        // Never run, worker never seen.
        Livewire::test(ScheduledTasksWidget::class)
            ->assertSee(['Scheduled tasks', 'Next run', 'Test failing, Dec 3, 2026 02:30', 'Never run'])
            ->assertSee('Scheduled tasks run only while the queue worker is running.');
        Livewire::test(AttentionWidget::class)->assertDontSee('scheduled task');

        // The worker runs; one task worked, the other failed.
        app(WorkerStatus::class)->beat('worker-a', CarbonImmutable::now());
        app(ScheduledTaskRunner::class)->runNow(new CountingTask, ScheduledTaskRun::TRIGGER_MANUAL);
        app(ScheduledTaskRunner::class)->runNow(new FailingTask, ScheduledTaskRun::TRIGGER_MANUAL);
        Livewire::test(ScheduledTasksWidget::class)
            ->assertSee(['OK', 'Failed'])
            ->assertDontSee('Scheduled tasks run only while the queue worker is running.');
        Livewire::test(AttentionWidget::class)->assertSee('1 scheduled task failed its last run')->assertSee('/admin/scheduled-tasks', false);

        // Nothing due: every task is Off.
        app(SettingsService::class)->save(['schedule_test_counter' => 'off', 'schedule_test_failing' => 'off']);
        Livewire::test(ScheduledTasksWidget::class)->assertSee('Nothing is scheduled');

        // No tasks at all: no tile.
        TaskRegistry::fake([]);
        $this->assertFalse(ScheduledTasksWidget::canView());
    }

    public function test_a_user_who_is_not_an_admin_is_refused(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/admin/scheduled-tasks')->assertForbidden();
    }

    public function test_the_page_and_tile_in_russian(): void
    {
        App::setLocale('ru');
        app(ScheduledTaskRunner::class)->runNow(new FailingTask, ScheduledTaskRun::TRIGGER_MANUAL);

        Livewire::test(ScheduledTasks::class)
            ->assertSee(['Задачи по расписанию', 'Каждый день в 03:00', 'Ошибка: RuntimeException', 'Не запускалась']);
        Livewire::test(ScheduledTasksWidget::class)->assertSee(['Следующий запуск', 'Ошибка']);
        Livewire::test(AttentionWidget::class)->assertSee('1 задача по расписанию завершилась ошибкой при последнем запуске');
    }
}

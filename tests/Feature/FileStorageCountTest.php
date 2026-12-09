<?php

namespace Tests\Feature;

use App\Filament\Portal\Files;
use App\Filament\Widgets\FilesStorageWidget;
use App\Jobs\CountFileStorage;
use App\Jobs\CountUserStorage;
use App\Models\ScheduledTaskRun;
use App\Models\User;
use App\Portal\Cards\StorageCard;
use App\Services\Dav\FileStorage;
use App\Services\FileUsage;
use App\Services\Scheduling\ScheduledTaskRunner;
use App\Services\Scheduling\Tasks\CountFileStorageTask;
use App\Services\SettingsService;
use App\Services\WorkerStatus;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\PortalHelpers;
use Tests\TestCase;

/**
 * PR 75: a page load never counts files while the worker runs.
 */
class FileStorageCountTest extends TestCase
{
    use PortalHelpers, RefreshDatabase;

    private string $root;

    private User $ada;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/nexusdav-storage-count-'.bin2hex(random_bytes(6));
        mkdir($this->root);
        config(['nexusdav.env_set' => [], 'nexusdav.files.path' => $this->root]);
        app(SettingsService::class)->save(['portal' => true, 'files' => true]);
        Filament::setCurrentPanel(Filament::getPanel('portal'));

        $this->ada = $this->user('ada');
        $this->ada->forceFill(['password' => 'secret-password-1'])->save();
        app(FileStorage::class)->ensureHome('ada');
        file_put_contents($this->root.'/ada/a.bin', str_repeat('x', 2048));
        $this->actingAs($this->ada);
    }

    protected function tearDown(): void
    {
        (new FileStorage)->deleteTree($this->root);

        parent::tearDown();
    }

    public function test_with_the_worker_a_page_load_queues_the_count_and_shows_counting(): void
    {
        Queue::fake();
        app(WorkerStatus::class)->beat('worker-a', CarbonImmutable::now());
        $usage = app(FileUsage::class);

        $this->get('/files')->assertOk()->assertSee('Counting…')->assertSee('wire:poll.5s', false);
        $this->assertNull($usage->currentForUser($this->ada));
        Livewire::test(StorageCard::class)->assertSee('Counting…')->assertSeeHtml('wire:poll.5s');
        Queue::assertPushed(CountUserStorage::class, 1);

        // The worker counts; the card shows the result and stops polling.
        Queue::pushed(CountUserStorage::class)->first()->handle($usage);
        $this->assertFalse($usage->isCountingUser($this->ada));
        Livewire::test(StorageCard::class)->assertSee(['2 KB', 'in 1 file'])->assertDontSeeHtml('wire:poll');

        // Refresh queues again, once.
        Livewire::test(StorageCard::class)->call('refreshStorage')->call('refreshStorage')->assertSee('Counting…');
        Livewire::test(Files::class)->callAction('refreshStorage');
        Queue::assertPushed(CountUserStorage::class, 2);
    }

    public function test_a_count_no_worker_takes_within_20_seconds_is_made_by_the_page(): void
    {
        Queue::fake();
        // The worker stopped a minute ago: its heartbeat still counts as running.
        app(WorkerStatus::class)->beat('worker-a', CarbonImmutable::now()->subMinute());

        Livewire::test(StorageCard::class)->assertSee('Counting…');
        Queue::assertPushed(CountUserStorage::class, 1);

        $this->travel(FileUsage::PICKUP_SECONDS - 5)->seconds();
        Livewire::test(StorageCard::class)->assertSee('Counting…');

        $this->travel(10)->seconds();
        Livewire::test(StorageCard::class)->assertSee(['2 KB', 'in 1 file'])->assertDontSeeHtml('wire:poll');
        $this->assertFalse(app(FileUsage::class)->isCountingUser($this->ada));
    }

    public function test_a_count_the_worker_has_started_is_waited_for(): void
    {
        Queue::fake();
        app(WorkerStatus::class)->beat('worker-a', CarbonImmutable::now());
        Livewire::test(StorageCard::class)->assertSee('Counting…');
        app(FileUsage::class)->startedUser(FileUsage::userKey($this->ada));

        $this->travel(60)->seconds();
        Livewire::test(StorageCard::class)->assertSee('Counting…');
        $this->assertNull(app(FileUsage::class)->currentForUser($this->ada));
    }

    public function test_the_admin_count_falls_back_when_no_worker_takes_it(): void
    {
        Queue::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['username' => 'root', 'is_admin' => true, 'is_active' => true]));
        app(WorkerStatus::class)->beat('worker-a', CarbonImmutable::now()->subMinute());

        Livewire::test(FilesStorageWidget::class)->callAction('refreshStorage')->assertSeeHtml('wire:poll.5s');

        $this->travel(FileUsage::PICKUP_SECONDS + 5)->seconds();
        Livewire::test(FilesStorageWidget::class)->assertDontSeeHtml('wire:poll')->assertDontSee('Counting…');
        $this->assertSame(2048, app(FileUsage::class)->last()['bytes'] ?? null);
    }

    public function test_without_the_worker_the_first_count_is_made_in_the_request(): void
    {
        Queue::fake();

        Livewire::test(StorageCard::class)->assertSee(['2 KB', 'in 1 file']);
        Queue::assertNothingPushed();
    }

    public function test_a_queued_count_for_a_reused_id_counts_no_one(): void
    {
        $usage = app(FileUsage::class);
        $job = new CountUserStorage((int) $this->ada->getKey(), FileUsage::userKey($this->ada));
        $id = (int) $this->ada->getKey();

        $this->ada->delete();
        $this->travel(1)->minutes();
        $cleo = User::factory()->create(['id' => $id, 'username' => 'cleo']);

        $job->handle($usage);

        $this->assertNull($usage->currentForUser($cleo));
    }

    public function test_the_admin_refresh_counts_in_the_background(): void
    {
        Queue::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['username' => 'root', 'is_admin' => true, 'is_active' => true]));
        app(WorkerStatus::class)->beat('worker-a', CarbonImmutable::now());
        $usage = app(FileUsage::class);

        Livewire::test(FilesStorageWidget::class)
            ->callAction('refreshStorage')
            ->assertNotified('Counting in the background')
            ->assertSee('Counting… The card updates when the count is done.')
            ->assertSeeHtml('wire:poll.5s');
        Queue::assertPushed(CountFileStorage::class, 1);
        $this->assertNull($usage->last());

        Queue::pushed(CountFileStorage::class)->first()->handle($usage);
        $this->assertSame(2048, $usage->last()['bytes'] ?? null);
        Livewire::test(FilesStorageWidget::class)->assertDontSeeHtml('wire:poll');
    }

    public function test_the_weekly_task_counts_every_user(): void
    {
        $bob = $this->user('bob');
        $run = app(ScheduledTaskRunner::class)->runNow(new CountFileStorageTask, ScheduledTaskRun::TRIGGER_MANUAL);

        $this->assertSame('ok', $run->status);
        $this->assertSame('2 users counted.', $run->summaryText());
        $this->assertSame(2048, app(FileUsage::class)->currentForUser($this->ada)['bytes'] ?? null);
        $this->assertSame(0, app(FileUsage::class)->currentForUser($bob)['bytes'] ?? null);
        $this->assertSame(2048, app(FileUsage::class)->last()['bytes'] ?? null);
        $this->assertSame('30 3 * * 0', (new CountFileStorageTask)->defaultSchedule());
    }
}

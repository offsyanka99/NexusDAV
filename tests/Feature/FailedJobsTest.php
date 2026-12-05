<?php

namespace Tests\Feature;

use App\Filament\Pages\Diagnostics;
use App\Filament\Widgets\Diagnostics\FailedJobsTable;
use App\Jobs\CountUserStorage;
use App\Models\User;
use App\Services\FailedJobs;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class FailedJobsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['username' => 'root', 'is_admin' => true, 'is_active' => true]));
    }

    public function test_a_failed_job_shows_its_class_queue_and_a_masked_error(): void
    {
        $this->failJob(new RuntimeException('Could not reach https://push.example.net/abc for "ada" (Connection: x) at /data/files/ada/secret.txt, ada@example.com'));

        $rows = app(FailedJobs::class)->rows();
        $this->assertCount(1, $rows);
        $this->assertSame('CountUserStorage', $rows[0]['job']);
        $this->assertSame('default', $rows[0]['queue']);
        $this->assertSame('RuntimeException: Could not reach … for "…" (…) at … …', $rows[0]['error']);

        Livewire::test(FailedJobsTable::class)
            ->assertSee('CountUserStorage')
            ->assertSee('RuntimeException')
            ->assertDontSee('push.example.net')
            ->assertDontSee('secret.txt')
            ->assertDontSee('ada@example.com');

        $this->get(Diagnostics::getUrl())->assertOk()->assertSee('Failed jobs');
    }

    public function test_the_error_drops_the_file_line_and_stack_trace(): void
    {
        $this->assertSame(
            'QueryException: SQLSTATE[HY000]: General error: 1 no such table: item_index (…)',
            FailedJobs::error("Illuminate\\Database\\QueryException: SQLSTATE[HY000]: General error: 1 no such table: item_index (Connection: sqlite, SQL: select * from \"item_index\") in /app/vendor/Connection.php:838\nStack trace:\n#0 /app/x.php(1): y()"),
        );
        $this->assertSame('', FailedJobs::error(''));
    }

    public function test_a_failed_job_can_be_retried_and_deleted(): void
    {
        $first = $this->failJob(new RuntimeException('first'));
        $second = $this->failJob(new RuntimeException('second'));

        Livewire::test(FailedJobsTable::class)
            ->callAction(TestAction::make('retry')->table($first))
            ->assertNotified('The job is back on the queue');

        $this->assertSame(1, DB::table('jobs')->count());

        Livewire::test(FailedJobsTable::class)
            ->callAction(TestAction::make('delete')->table($second))
            ->assertNotified('Failed job deleted');

        $this->assertSame(0, DB::table('failed_jobs')->count());
        Livewire::test(FailedJobsTable::class)->assertSee('No failed jobs');
    }

    public function test_all_failed_jobs_can_be_retried_or_deleted(): void
    {
        $this->failJob(new RuntimeException('a'));
        $this->failJob(new RuntimeException('b'));

        Livewire::test(FailedJobsTable::class)->callAction(TestAction::make('retryAll')->table());
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertSame(2, DB::table('jobs')->count());

        DB::table('jobs')->delete();
        $this->failJob(new RuntimeException('c'));

        Livewire::test(FailedJobsTable::class)->callAction(TestAction::make('deleteAll')->table());
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertSame(0, DB::table('jobs')->count());
    }

    /**
     * Puts a job on the failed list, as the worker does after the last try.
     */
    private function failJob(RuntimeException $exception): string
    {
        $before = (int) DB::table('jobs')->max('id');
        Queue::connection('database')->push(new CountUserStorage(1, 'root'));
        $row = DB::table('jobs')->where('id', '>', $before)->sole();
        DB::table('jobs')->where('id', $row->id)->delete();

        $uuid = (string) json_decode((string) $row->payload, true)['uuid'];
        app('queue.failer')->log('database', 'default', (string) $row->payload, $exception);

        return $uuid;
    }
}

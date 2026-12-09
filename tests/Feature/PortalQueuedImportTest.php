<?php

namespace Tests\Feature;

use App\Filament\Portal\Calendar;
use App\Filament\Portal\Contacts;
use App\Jobs\RunPortalImport;
use App\Models\PortalImport;
use App\Models\User;
use App\Services\Dav\BinaryValue;
use App\Services\Dav\FileStorage;
use App\Services\Portal\CollectionRef;
use App\Services\Portal\Exceptions\InvalidItem;
use App\Services\Portal\Import\CollectionImport;
use App\Services\Portal\Import\ContentLines;
use App\Services\Portal\Import\ImportJobs;
use App\Services\Portal\PortalCollections;
use App\Services\SettingsService;
use App\Services\TemporaryFiles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\AssertsUserRowLock;
use Tests\Support\PortalHelpers;
use Tests\TestCase;

/**
 * PR 83: a large import runs on the worker, with progress and a result.
 */
class PortalQueuedImportTest extends TestCase
{
    use AssertsUserRowLock, PortalHelpers, RefreshDatabase;

    private string $root;

    private User $ada;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/nexusdav-import-test-'.bin2hex(random_bytes(6));
        mkdir($this->root);

        config([
            'nexusdav.env_set' => [],
            'nexusdav.files.path' => $this->root,
            'nexusdav.features.push' => true,
            'app.url' => 'https://dav.example.org',
        ]);
        app(SettingsService::class)->save(['portal' => true]);
        Filament::setCurrentPanel(Filament::getPanel('portal'));
        $this->fakeDelivery();

        $this->ada = $this->portalUser('ada');
        $this->actingAs($this->ada);
    }

    protected function tearDown(): void
    {
        (new FileStorage)->deleteTree($this->root);

        parent::tearDown();
    }

    public function test_the_import_timeout_stays_under_the_queue_retry_after(): void
    {
        $retryAfter = (int) config('queue.connections.database.retry_after');
        $job = new RunPortalImport(1);

        $this->assertSame(900, $retryAfter);
        $this->assertSame(ImportJobs::timeout(), $job->timeout);
        $this->assertLessThan($retryAfter, $job->timeout);
    }

    public function test_a_large_import_waits_for_the_worker_and_the_result_opens_on_return(): void
    {
        config(['nexusdav.import.queued_from' => 1]);
        Queue::fake();
        $calendar = $this->calendarId($this->ada);
        $file = $this->calendarFile($this->event('a', 'One').$this->event('b', 'Two'));

        Livewire::test(Calendar::class)
            ->mountAction('importCollection', ['type' => CollectionRef::CALENDAR, 'id' => $calendar])
            ->fillForm(['file' => UploadedFile::fake()->createWithContent('export.ics', $file), 'existing' => 'skip'])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Import started. You can leave this page.')
            ->assertActionNotMounted('importResult')
            ->assertSee('data-import-progress', false)
            ->assertSee('Importing into', false)
            ->assertSee('Waiting for the worker', false)
            ->assertSee('data-import-cancel', false);

        $this->assertSame(0, DB::table('calendarobjects')->where('calendarid', $calendar)->count());
        $run = PortalImport::query()->firstOrFail();
        $this->assertSame(PortalImport::QUEUED, $run->status);
        $this->assertFileExists($this->body($run));
        Queue::assertPushed(RunPortalImport::class);

        (new RunPortalImport($run->id))->handle(app(ImportJobs::class));

        $run->refresh();
        $this->assertSame(PortalImport::FINISHED, $run->status);
        $this->assertSame(2, $run->processed);
        $this->assertFileDoesNotExist($this->body($run));
        $this->assertSame(2, DB::table('calendarobjects')->where('calendarid', $calendar)->count());

        Livewire::test(Calendar::class)
            ->assertActionMounted('importResult')
            ->assertMountedActionModalSee(['Import into "Calendar" finished', 'Added'])
            ->assertNotified('Import into "Calendar" finished');

        Livewire::test(Calendar::class)->assertActionNotMounted('importResult');
    }

    public function test_a_file_of_the_threshold_size_is_imported_while_the_page_waits(): void
    {
        $file = $this->calendarFile($this->event('a', 'One'));
        config(['nexusdav.import.queued_from' => strlen($file)]);

        Livewire::test(Calendar::class)
            ->mountAction('importCollection', ['type' => CollectionRef::CALENDAR, 'id' => $this->calendarId($this->ada)])
            ->fillForm(['file' => UploadedFile::fake()->createWithContent('export.ics', $file), 'existing' => 'skip'])
            ->callMountedAction()
            ->assertActionMounted('importResult')
            ->assertNotNotified('Import started. You can leave this page.');

        $this->assertSame(0, PortalImport::query()->count());
        $this->assertSame(1, DB::table('calendarobjects')->count());
    }

    public function test_the_sync_queue_shows_the_result_instead_of_asking_the_user_to_wait(): void
    {
        config(['nexusdav.import.queued_from' => 1]);
        $file = $this->calendarFile($this->event('a', 'One'));

        Livewire::test(Calendar::class)
            ->mountAction('importCollection', ['type' => CollectionRef::CALENDAR, 'id' => $this->calendarId($this->ada)])
            ->fillForm(['file' => UploadedFile::fake()->createWithContent('export.ics', $file), 'existing' => 'skip'])
            ->callMountedAction()
            ->assertActionMounted('importResult')
            ->assertMountedActionModalSee('Added')
            ->assertNotified('Import into "Calendar" finished')
            ->assertNotNotified('Import started. You can leave this page.');

        $run = PortalImport::query()->firstOrFail();
        $this->assertSame(PortalImport::FINISHED, $run->status);
        $this->assertNotNull($run->seen_at);
        $this->assertFileDoesNotExist($this->body($run));
    }

    public function test_cancel_stops_a_queued_import_and_a_running_one_keeps_what_was_written(): void
    {
        config(['nexusdav.import.queued_from' => 1]);
        Queue::fake();
        $calendar = $this->calendarId($this->ada);
        $file = $this->calendarFile($this->event('a', 'One'));

        $this->importOnThePage($file);
        $queued = PortalImport::query()->firstOrFail();

        Livewire::test(Calendar::class)
            ->call('cancelImport')
            ->assertActionMounted('importResult')
            ->assertMountedActionModalSee('Cancelled. What was already imported stays.');

        $queued->refresh();
        $this->assertSame(PortalImport::CANCELLED, $queued->status);
        $this->assertNotNull($queued->seen_at);
        $this->assertSame(0, DB::table('calendarobjects')->where('calendarid', $calendar)->count());
        $this->assertFileDoesNotExist($this->body($queued));

        $import = app(CollectionImport::class);
        $import->batchSize = 1;
        $this->app->instance(CollectionImport::class, $import);
        $jobs = new ImportJobs(app(FileStorage::class));
        $jobs->betweenBatches = function (PortalImport $run): void {
            $run->forceFill(['cancel' => true])->save();
        };
        $this->app->instance(ImportJobs::class, $jobs);

        $both = $this->calendarFile($this->event('kept', 'Kept').$this->event('left', 'Left out'));
        $this->importOnThePage($both);
        $running = PortalImport::query()->where('status', PortalImport::QUEUED)->firstOrFail();
        $jobs->execute($running);

        $running->refresh();
        $this->assertSame(PortalImport::CANCELLED, $running->status);
        $this->assertSame(1, DB::table('calendarobjects')->where('calendarid', $calendar)->count());
        $this->assertStringContainsString('SUMMARY:Kept', $this->stored());
        $this->assertFileDoesNotExist($this->body($running));

        Livewire::test(Calendar::class)
            ->assertActionMounted('importResult')
            ->assertMountedActionModalSee('Cancelled. What was already imported stays.');
    }

    public function test_a_worker_restart_keeps_the_items_already_written_and_records_why_it_stopped(): void
    {
        $calendar = $this->calendarId($this->ada);
        $this->putOne($calendar, 'kept', 'Kept');

        $run = $this->openImport($calendar, PortalImport::RUNNING, now()->subHours(2));
        app(ImportJobs::class)->abandonStale();

        $run->refresh();
        $this->assertSame(PortalImport::FAILED, $run->status);
        $this->assertSame(PortalImport::REASON_STOPPED, $run->summary);
        $this->assertSame('The import stopped before it finished.', $run->summaryText());
        $this->assertSame(1, DB::table('calendarobjects')->where('calendarid', $calendar)->count());
        $this->assertFileDoesNotExist($this->body($run));

        $again = $this->openImport($calendar, PortalImport::RUNNING, now());
        (new RunPortalImport($again->id))->failed(new TimeoutExceededException('took too long'));
        $again->refresh();
        $this->assertSame(PortalImport::REASON_TIMEOUT, $again->summary);
        $this->assertSame('The import took longer than its time limit.', $again->summaryText());

        $lost = $this->openImport($calendar, PortalImport::QUEUED, now()->subDays(2));
        app(ImportJobs::class)->abandonStale();
        $lost->refresh();
        $this->assertSame(PortalImport::REASON_NEVER_STARTED, $lost->summary);
        $this->assertSame('The worker never started this import.', $lost->summaryText());
        $this->assertFileDoesNotExist($this->body($lost));

        $delivered = $this->openImport($calendar, PortalImport::RUNNING, now());
        app(ImportJobs::class)->execute($delivered);
        $delivered->refresh();
        $this->assertSame(PortalImport::REASON_STOPPED, $delivered->summary);
        $this->assertSame(1, DB::table('calendarobjects')->where('calendarid', $calendar)->count());
    }

    public function test_a_missing_collection_fails_the_import_and_another_user_cannot_cancel_it(): void
    {
        config(['nexusdav.import.queued_from' => 1]);
        Queue::fake();
        $this->importOnThePage($this->calendarFile($this->event('a', 'One')));
        $run = PortalImport::query()->firstOrFail();
        $run->forceFill(['collection_id' => 999999])->save();

        app(ImportJobs::class)->execute($run->refresh());
        $run->refresh();
        $this->assertSame(PortalImport::FAILED, $run->status);
        $this->assertSame('Not found.', $run->summary);
        $this->assertFileDoesNotExist($this->body($run));
        $run->forceFill(['seen_at' => now()])->save();

        Queue::fake();
        $this->importOnThePage($this->calendarFile($this->event('b', 'Two')));
        $open = PortalImport::query()->where('status', PortalImport::QUEUED)->firstOrFail();
        $bob = $this->portalUser('bob');
        $this->actingAs($bob);

        Livewire::test(Calendar::class)
            ->assertDontSee('data-import-progress', false)
            ->call('cancelImport');

        $this->assertSame(PortalImport::QUEUED, $open->refresh()->status);

        $this->actingAs($this->ada);
        $this->expectException(InvalidItem::class);
        $this->expectExceptionMessage('An import is already running.');
        app(ImportJobs::class)->queue($this->ada, app(PortalCollections::class)->find($this->ada, CollectionRef::CALENDAR, $this->calendarId($this->ada)), $this->body($open), 1, false);
    }

    public function test_a_second_import_is_checked_after_the_user_row_is_locked(): void
    {
        Queue::fake();
        $source = $this->root.'/source.ics';
        file_put_contents($source, $this->calendarFile($this->event('a', 'One')));
        $ref = app(PortalCollections::class)->find($this->ada, CollectionRef::CALENDAR, $this->calendarId($this->ada));
        $imports = app(ImportJobs::class);

        $this->assertUserRowLockedBeforeCheck('portal_imports', fn () => $imports->queue($this->ada, $ref, $source, (int) filesize($source), false));

        try {
            $imports->queue($this->ada, $ref, $source, (int) filesize($source), false);
            $this->fail('A second import was queued while one is queued.');
        } catch (InvalidItem $exception) {
            $this->assertSame('An import is already running.', $exception->getMessage());
        }

        $this->assertSame(1, PortalImport::query()->count());
    }

    public function test_an_address_book_import_runs_the_same_way_and_old_rows_are_pruned(): void
    {
        config(['nexusdav.import.queued_from' => 1]);
        Queue::fake();

        Livewire::test(Contacts::class)
            ->mountAction('importCollection', ['type' => CollectionRef::ADDRESS_BOOK, 'id' => $this->addressBookId($this->ada)])
            ->fillForm(['file' => UploadedFile::fake()->createWithContent('people.vcf', $this->card('g', 'Grace')), 'existing' => 'skip'])
            ->callMountedAction()
            ->assertNotified('Import started. You can leave this page.')
            ->assertSee('Importing into', false);

        $this->assertSame(0, DB::table('cards')->count());
        $run = PortalImport::query()->firstOrFail();
        $this->assertSame(CollectionRef::ADDRESS_BOOK, $run->type);
        app(ImportJobs::class)->execute($run);
        $this->assertSame(PortalImport::FINISHED, $run->refresh()->status);
        $this->assertSame(1, DB::table('cards')->count());

        $active = $this->row(PortalImport::RUNNING);
        for ($i = 0; $i < 30; $i++) {
            $this->row(PortalImport::FINISHED);
        }

        $extra = $this->row(PortalImport::QUEUED);
        app(ImportJobs::class)->finish($extra, PortalImport::FINISHED, null);

        $this->assertSame(30, PortalImport::query()->where('user_id', $this->ada->getKey())->where('status', PortalImport::FINISHED)->count());
        $this->assertTrue(PortalImport::query()->whereKey($active->id)->where('status', PortalImport::RUNNING)->exists());
    }

    public function test_a_second_import_is_refused_while_one_is_open(): void
    {
        config(['nexusdav.import.queued_from' => 1]);
        Queue::fake();
        $file = $this->calendarFile($this->event('a', 'One'));
        $this->importOnThePage($file);

        Livewire::test(Calendar::class)
            ->mountAction('importCollection', ['type' => CollectionRef::CALENDAR, 'id' => $this->calendarId($this->ada)])
            ->fillForm(['file' => UploadedFile::fake()->createWithContent('again.ics', $file), 'existing' => 'skip'])
            ->callMountedAction()
            ->assertNotified('This could not be saved.');

        $this->assertSame(1, PortalImport::query()->count());
    }

    public function test_an_import_file_left_behind_is_removed_after_a_day(): void
    {
        $before = app(TemporaryFiles::class)->clean();
        $orphan = $this->root.'/.meta/ada/imports/424242';
        mkdir($orphan, 0750, true);
        file_put_contents($orphan.'/body', 'old');
        touch($orphan, time() - 3 * 86400);

        $run = $this->openImport($this->calendarId($this->ada), PortalImport::QUEUED, now());
        $after = app(TemporaryFiles::class)->clean();

        $this->assertFileDoesNotExist($orphan);
        $this->assertFileExists($this->body($run));
        $this->assertSame($before['files'] + 1, $after['files']);
        $this->assertSame($before['folders'] + 1, $after['folders']);
        $this->assertSame(PortalImport::QUEUED, $run->refresh()->status);
    }

    public function test_a_file_that_is_not_a_calendar_fails_without_writing_items(): void
    {
        config(['nexusdav.import.queued_from' => 1]);
        Queue::fake();
        $this->importOnThePage($this->card('g', 'Grace'));
        $run = PortalImport::query()->firstOrFail();

        app(ImportJobs::class)->execute($run);

        $run->refresh();
        $this->assertSame(PortalImport::FAILED, $run->status);
        $this->assertSame('The file is not an iCalendar file.', $run->summary);
        $this->assertSame(0, DB::table('calendarobjects')->count());
        $this->assertFileDoesNotExist($this->body($run));

        Livewire::test(Calendar::class)
            ->assertActionMounted('importResult')
            ->assertMountedActionModalSee('The file is not an iCalendar file.')
            ->assertNotified('The import stopped before it finished.');
    }

    public function test_a_line_too_long_fails_the_queued_import_with_its_reason(): void
    {
        Queue::fake();
        // Queued directly: the page's upload limit follows PHP's upload_max_filesize (2M on CI).
        $source = $this->root.'/long.ics';
        file_put_contents($source, $this->calendarFile("BEGIN:VEVENT\r\nUID:long\r\nDESCRIPTION:".str_repeat('a', ContentLines::MAX_LINE_BYTES)."\r\nEND:VEVENT\r\n"));
        $ref = app(PortalCollections::class)->find($this->ada, CollectionRef::CALENDAR, $this->calendarId($this->ada));
        $run = app(ImportJobs::class)->queue($this->ada, $ref, $source, (int) filesize($source), false);

        app(ImportJobs::class)->execute($run);

        $run->refresh();
        $this->assertSame(PortalImport::FAILED, $run->status);
        $this->assertSame('A line of the file is longer than 10 MB.', $run->summaryText());
        $this->assertSame(0, DB::table('calendarobjects')->count());
    }

    private function importOnThePage(string $file): void
    {
        Livewire::test(Calendar::class)
            ->mountAction('importCollection', ['type' => CollectionRef::CALENDAR, 'id' => $this->calendarId($this->ada)])
            ->fillForm(['file' => UploadedFile::fake()->createWithContent('export.ics', $file), 'existing' => 'skip'])
            ->callMountedAction()
            ->assertHasNoActionErrors();
    }

    private function openImport(int $calendarId, string $status, mixed $when): PortalImport
    {
        $run = $this->row($status);
        $run->forceFill([
            'collection_id' => $calendarId,
            'queued_at' => $when,
            'started_at' => $status === PortalImport::RUNNING ? $when : null,
        ])->save();
        $directory = dirname($this->body($run));
        mkdir($directory, 0750, true);
        file_put_contents($this->body($run), 'body');

        return $run->refresh();
    }

    private function row(string $status): PortalImport
    {
        return PortalImport::query()->create([
            'user_id' => $this->ada->getKey(),
            'type' => CollectionRef::CALENDAR,
            'collection_id' => $this->calendarId($this->ada),
            'collection_name' => 'Calendar',
            'replace' => false,
            'status' => $status,
            'cancel' => false,
            'bytes' => 4,
            'processed' => 0,
            'queued_at' => now(),
            'started_at' => $status === PortalImport::RUNNING ? now() : null,
            'finished_at' => in_array($status, [PortalImport::FINISHED, PortalImport::FAILED, PortalImport::CANCELLED], true) ? now() : null,
        ]);
    }

    private function body(PortalImport $run): string
    {
        return $this->root.'/.meta/ada/imports/'.$run->id.'/body';
    }

    private function putOne(int $calendarId, string $uid, string $summary): void
    {
        $token = $this->token($this->ada);
        $this->putDav('/dav/calendars/ada/default/'.$uid.'.ics', $this->ada, $token, $this->calendarFile($this->event($uid, $summary)))->assertCreated();
    }

    private function stored(): string
    {
        return BinaryValue::toString(DB::table('calendarobjects')->value('calendardata'));
    }

    private function event(string $uid, string $summary): string
    {
        return "BEGIN:VEVENT\r\nUID:$uid\r\nDTSTAMP:20260101T000000Z\r\nDTSTART:20261102T090000Z\r\nSUMMARY:$summary\r\nEND:VEVENT\r\n";
    }

    private function calendarFile(string $components): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//x//EN\r\n{$components}END:VCALENDAR\r\n";
    }

    private function card(string $uid, string $name): string
    {
        return "BEGIN:VCARD\r\nVERSION:3.0\r\nUID:$uid\r\nFN:$name\r\nN:;$name;;;\r\nEND:VCARD\r\n";
    }

    private function portalUser(string $username): User
    {
        $user = $this->user($username);
        $user->forceFill(['password' => 'secret-password-1'])->save();

        return $user;
    }
}

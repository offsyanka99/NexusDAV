<?php

namespace Tests\Feature;

use App\Filament\Portal\Calendar;
use App\Filament\Portal\Contacts;
use App\Models\PortalImport;
use App\Models\User;
use App\Services\Dav\BinaryValue;
use App\Services\Dav\CollectionService;
use App\Services\Dav\SharingService;
use App\Services\Portal\CollectionRef;
use App\Services\Portal\ContactPhoto;
use App\Services\Portal\Exceptions\InvalidItem;
use App\Services\Portal\Exceptions\NotFound;
use App\Services\Portal\Exceptions\ReadOnlyCollection;
use App\Services\Portal\Import\CollectionImport;
use App\Services\Portal\Import\ContentLines;
use App\Services\Portal\Import\ImportResult;
use App\Services\Portal\PortalCollections;
use App\Services\RequestBody;
use App\Services\SettingsService;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\PortalHelpers;
use Tests\TestCase;

/**
 * PR 63: import of .ics and .vcf files with skip or replace.
 */
class PortalImportTest extends TestCase
{
    use PortalHelpers, RefreshDatabase;

    private const BERLIN = "BEGIN:VTIMEZONE\r\nTZID:Europe/Berlin\r\nBEGIN:STANDARD\r\nDTSTART:19701025T030000\r\nTZOFFSETFROM:+0200\r\nTZOFFSETTO:+0100\r\nRRULE:FREQ=YEARLY;BYMONTH=10;BYDAY=-1SU\r\nEND:STANDARD\r\nBEGIN:DAYLIGHT\r\nDTSTART:19700329T020000\r\nTZOFFSETFROM:+0100\r\nTZOFFSETTO:+0200\r\nRRULE:FREQ=YEARLY;BYMONTH=3;BYDAY=-1SU\r\nEND:DAYLIGHT\r\nEND:VTIMEZONE\r\n";

    private User $ada;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        config(['nexusdav.env_set' => [], 'nexusdav.features.push' => true, 'app.url' => 'https://dav.example.org']);
        app(SettingsService::class)->save(['portal' => true]);
        Filament::setCurrentPanel(Filament::getPanel('portal'));
        $this->fakeDelivery();

        $this->ada = $this->portalUser('ada');
        $this->token = $this->token($this->ada);
        $this->actingAs($this->ada);
    }

    public function test_skip_and_replace(): void
    {
        $calendar = $this->calendarId($this->ada);
        $this->putDav('/dav/calendars/ada/default/kept.ics', $this->ada, $this->token, $this->calendarFile($this->event('same', 'Old title')))->assertCreated();

        $file = $this->calendarFile($this->event('same', 'New title').$this->event('other', 'Other'));
        $result = $this->importCalendar($calendar, $file, false);
        $this->assertCounts([1, 0, 1, 0, 0], $result);
        $this->assertStringContainsString('SUMMARY:Old title', $this->stored('kept.ics'));

        $result = $this->importCalendar($calendar, $file, true);
        $this->assertCounts([0, 2, 0, 0, 0], $result);
        $this->assertStringContainsString('SUMMARY:New title', $this->stored('kept.ics'), 'Replace writes over the stored object, at its own URI.');
        $this->assertSame(2, DB::table('calendarobjects')->where('calendarid', $calendar)->count());

        $book = $this->addressBookId($this->ada);
        $this->putDav('/dav/addressbooks/ada/default/grace.vcf', $this->ada, $this->token, $this->card('g', 'Grace Old'))->assertCreated();
        $vcf = $this->card('g', 'Grace New').$this->card('a', 'Alan');
        $this->assertCounts([1, 0, 1, 0, 0], app(CollectionImport::class)->addressBook($this->ada, $book, $this->stream($vcf), false));
        $this->assertCounts([0, 2, 0, 0, 0], app(CollectionImport::class)->addressBook($this->ada, $book, $this->stream($vcf), true));
        $this->assertStringContainsString('FN:Grace New', BinaryValue::toString(DB::table('cards')->where('uri', 'grace.vcf')->value('carddata')));
    }

    public function test_a_file_that_is_not_a_calendar_writes_nothing(): void
    {
        // Events one level under another wrapper: refused before any batch (review, issue 2).
        $calendar = $this->calendarId($this->ada);
        $file = "BEGIN:VCARD\r\n".$this->event('wrapped', 'Wrapped')."END:VCARD\r\n";

        $this->assertRefused(InvalidItem::class, fn () => $this->importCalendar($calendar, $file, false));
        $this->assertSame(0, DB::table('calendarobjects')->where('calendarid', $calendar)->count());
    }

    public function test_a_mixed_file_with_refused_items_and_a_component_without_a_uid(): void
    {
        $file = $this->calendarFile(
            $this->event('good', 'Good one')
            ."BEGIN:VEVENT\r\nDTSTAMP:20260101T000000Z\r\nDTSTART:20261103T090000Z\r\nSUMMARY:No uid\r\nEND:VEVENT\r\n"
            ."BEGIN:VEVENT\r\nUID:bad\r\nDTSTAMP:20260101T000000Z\r\nDTSTART:not-a-date\r\nSUMMARY:Broken date\r\nEND:VEVENT\r\n"
            .$this->event('good2', 'Also good')
        );

        $result = $this->importCalendar($this->calendarId($this->ada), $file, false);
        $this->assertCounts([2, 0, 0, 0, 2], $result);
        $refused = $result->toArray()['refused'];
        $this->assertSame([2, 3], array_column($refused, 'position'));
        $this->assertSame(['No uid', 'Broken date'], array_column($refused, 'label'));
        $this->assertSame('The item has no UID.', $refused[0]['reason']);
        $this->assertNotSame('', $refused[1]['reason']);

        // A contact with two UID lines is refused with that reason; a broken card does not stop the next.
        $vcf = "BEGIN:VCARD\r\nVERSION:3.0\r\nUID:one\r\nUID:two\r\nFN:Twice\r\nN:;Twice;;;\r\nEND:VCARD\r\n"
            ."BEGIN:VCARD\r\nVERSION:3.0\r\nFN:Broken\r\nN;:;;\r\nTHIS IS NOT A LINE\r\nEND:VCARD\r\n"
            .$this->card('ok', 'Fine');
        $result = app(CollectionImport::class)->addressBook($this->ada, $this->addressBookId($this->ada), $this->stream($vcf), false);
        $this->assertCounts([1, 0, 0, 0, 2], $result);
        $refused = $result->toArray()['refused'];
        $this->assertSame(['Twice', 'Broken'], array_column($refused, 'label'));
        $this->assertStringContainsString('UID MUST NOT appear more than once', $refused[0]['reason']);
    }

    public function test_a_recurring_event_with_exceptions_is_one_object_with_its_time_zone(): void
    {
        $override = "BEGIN:VEVENT\r\nUID:series\r\nRECURRENCE-ID;TZID=Europe/Berlin:20261104T090000\r\nDTSTAMP:20260101T000000Z\r\nDTSTART;TZID=Europe/Berlin:20261104T100000\r\nSUMMARY:Standup late\r\nEND:VEVENT\r\n";
        $master = "BEGIN:VEVENT\r\nUID:series\r\nDTSTAMP:20260101T000000Z\r\nDTSTART;TZID=Europe/Berlin:20261102T090000\r\nRRULE:FREQ=DAILY;COUNT=5\r\nSUMMARY:Standup\r\nDESCRIPTION:A long line that a client folds at seventy-five octets so the import must keep the folding as it was\r\n  written\r\nEND:VEVENT\r\n";
        // The exception comes first, another event between, the time zone last.
        $file = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Other server//EN\r\n".$override.$this->event('between', 'Between').$master.self::BERLIN."END:VCALENDAR\r\n";

        $result = $this->importCalendar($this->calendarId($this->ada), $file, false);
        $this->assertCounts([2, 0, 0, 0, 0], $result);

        $uri = (string) DB::table('calendarobjects')->where('uid', 'series')->value('uri');
        $text = $this->stored($uri);
        $this->assertSame(2, substr_count($text, 'BEGIN:VEVENT'));
        $this->assertSame(1, substr_count($text, 'BEGIN:VTIMEZONE'));
        $this->assertStringContainsString("folding as it was\r\n  written", $text);
        $this->assertStringContainsString('PRODID:-//Other server//EN', $text);
        $this->assertStringNotContainsString('VTIMEZONE', $this->stored((string) DB::table('calendarobjects')->where('uid', 'between')->value('uri')), 'An object gets only the time zones it uses.');
        $this->assertSame(1, DB::table('item_index')->where('uid', 'series')->count());
    }

    public function test_a_calendar_without_tasks_leaves_them_out(): void
    {
        $file = $this->calendarFile($this->event('e', 'Event')
            ."BEGIN:VTODO\r\nUID:t\r\nDTSTAMP:20260101T000000Z\r\nSUMMARY:Task\r\nEND:VTODO\r\n"
            ."BEGIN:VJOURNAL\r\nUID:j\r\nDTSTAMP:20260101T000000Z\r\nSUMMARY:Note\r\nEND:VJOURNAL\r\n");

        app(CollectionService::class)->createCalendar($this->ada, 'events', 'Events', null, '#3366CC', false, false);
        $this->assertCounts([1, 0, 0, 2, 0], $this->importCalendar($this->calendarId($this->ada, 'events'), $file, false));

        // The default calendar holds tasks and notes too.
        $this->assertCounts([3, 0, 0, 0, 0], $this->importCalendar($this->calendarId($this->ada), $file, false));
    }

    public function test_a_large_file_in_batches_with_bounded_memory_and_one_push(): void
    {
        $topic = $this->subscribe('/dav/calendars/ada/default/', 'ada', $this->token)->topic;
        Queue::fake();
        $count = 600;
        $description = str_repeat('Lorem ipsum dolor sit amet. ', 600);
        $path = tempnam(sys_get_temp_dir(), 'nexusdav-import-test-');
        $out = fopen($path, 'wb');
        fwrite($out, "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//x//EN\r\n".self::BERLIN);

        for ($i = 0; $i < $count; $i++) {
            fwrite($out, "BEGIN:VEVENT\r\nUID:bulk-$i\r\nDTSTAMP:20260101T000000Z\r\nDTSTART;TZID=Europe/Berlin:20261102T090000\r\nSUMMARY:Bulk $i\r\nDESCRIPTION:".rtrim(chunk_split($description, 73, "\r\n "), "\r\n ")."\r\nEND:VEVENT\r\n");
        }

        fwrite($out, "END:VCALENDAR\r\n");
        fclose($out);
        $size = filesize($path);
        $this->assertGreaterThan(9 * 1048576, $size);

        $import = app(CollectionImport::class);
        $import->batchSize = 50;
        $stream = fopen($path, 'rb');
        $before = memory_get_usage();
        memory_reset_peak_usage();

        try {
            $result = $import->calendar($this->ada, $this->calendarId($this->ada), $stream, false);
        } finally {
            fclose($stream);
            @unlink($path);
        }

        $peak = memory_get_peak_usage() - $before;
        $this->assertCounts([$count, 0, 0, 0, 0], $result);
        $this->assertLessThan($size / 2, $peak, 'Memory does not grow with the file: '.round($peak / 1048576, 1).' MB for a '.round($size / 1048576, 1).' MB file.');
        $this->assertSame($count, DB::table('calendarobjects')->where('calendarid', $this->calendarId($this->ada))->count());
        $this->assertSame(1, DB::table('push_outbox')->where('topic', $topic)->count(), 'The batches merge into one push message.');
        $this->assertSame([], glob(sys_get_temp_dir().'/nexusdav-import-*/*') ?: [], 'The spool is removed.');
    }

    public function test_a_read_share_a_holiday_calendar_and_another_users_collection_are_refused(): void
    {
        $bob = $this->portalUser('bob');
        $cleo = $this->portalUser('cleo');
        $this->shareCalendar($bob, $this->ada, SharingService::READ);
        $this->shareAddressBook($bob, $this->ada, SharingService::READ_WRITE);
        $file = $this->calendarFile($this->event('x', 'X'));

        $this->assertRefused(ReadOnlyCollection::class, fn () => $this->importCalendar($this->calendarId($bob), $file, false));
        $this->assertRefused(NotFound::class, fn () => $this->importCalendar($this->calendarId($cleo), $file, false));
        $this->assertRefused(NotFound::class, fn () => app(CollectionImport::class)->addressBook($this->ada, $this->addressBookId($cleo), $this->stream($this->card('c', 'C')), false));
        $this->assertSame(0, DB::table('calendarobjects')->count());

        // A read-write share takes an import.
        $this->assertCounts([1, 0, 0, 0, 0], app(CollectionImport::class)->addressBook($this->ada, $this->addressBookId($bob), $this->stream($this->card('c', 'C')), false));

        // A file of the wrong kind says so.
        $this->assertRefused(InvalidItem::class, fn () => $this->importCalendar($this->calendarId($this->ada), $this->card('c', 'C'), false));
        $this->assertRefused(InvalidItem::class, fn () => app(CollectionImport::class)->addressBook($this->ada, $this->addressBookId($this->ada), $this->stream($file), false));

        // The menus offer Import only where the user may write.
        $own = app(PortalCollections::class)->find($this->ada, CollectionRef::CALENDAR, $this->calendarId($this->ada));
        $shared = app(PortalCollections::class)->find($this->ada, CollectionRef::CALENDAR, $this->calendarId($bob));
        $page = Livewire::test(Calendar::class)->instance();
        $this->assertContains('importCollection', array_column($page->calendarMenu($own), 'action'));
        $this->assertNotContains('importCollection', array_column($page->calendarMenu($shared), 'action'));
        $this->flagHoliday($this->calendarId($this->ada));
        $holiday = app(PortalCollections::class)->find($this->ada, CollectionRef::CALENDAR, $this->calendarId($this->ada));
        $this->assertNotContains('importCollection', array_column(Livewire::test(Calendar::class)->instance()->calendarMenu($holiday), 'action'));
    }

    public function test_the_import_dialog_imports_and_shows_the_result(): void
    {
        $file = $this->calendarFile($this->event('a', 'One').$this->event('b', 'Two')."BEGIN:VEVENT\r\nDTSTAMP:20260101T000000Z\r\nDTSTART:20261103T090000Z\r\nSUMMARY:Nameless\r\nEND:VEVENT\r\n");
        $arguments = ['type' => CollectionRef::CALENDAR, 'id' => $this->calendarId($this->ada)];

        Livewire::test(Calendar::class)
            ->mountAction('importCollection', $arguments)
            ->assertMountedActionModalSee('Import into "Calendar"')
            ->fillForm(['file' => UploadedFile::fake()->createWithContent('export.ics', $file), 'existing' => 'skip'])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertActionMounted('importResult')
            ->assertMountedActionModalSee(['Import into "Calendar" finished', 'Added', 'Refused', 'Item 3', 'Nameless', 'The item has no UID.']);

        $this->assertSame(2, DB::table('calendarobjects')->where('calendarid', $this->calendarId($this->ada))->count());
        $this->assertSame(0, PortalImport::query()->count(), 'A file under the threshold is imported while the page waits.');

        Livewire::test(Contacts::class)
            ->mountAction('importCollection', ['type' => CollectionRef::ADDRESS_BOOK, 'id' => $this->addressBookId($this->ada)])
            ->fillForm(['file' => UploadedFile::fake()->createWithContent('contacts.vcf', $this->card('g', 'Grace')), 'existing' => 'replace'])
            ->callMountedAction()
            ->assertActionMounted('importResult')
            ->assertMountedActionModalSee('Added');
        $this->assertSame(1, DB::table('cards')->where('addressbookid', $this->addressBookId($this->ada))->count());

        // Another user's collection, forged in the arguments.
        $cleo = $this->portalUser('cleo');
        Livewire::test(Calendar::class)
            ->mountAction('importCollection', ['type' => CollectionRef::CALENDAR, 'id' => $this->calendarId($cleo)])
            ->fillForm(['file' => UploadedFile::fake()->createWithContent('export.ics', $file)])
            ->callMountedAction();
        $this->assertSame(0, DB::table('calendarobjects')->where('calendarid', $this->calendarId($cleo))->count());
    }

    public function test_one_huge_line_fails_with_bounded_memory(): void
    {
        $path = $this->tempFile(function ($out): void {
            fwrite($out, "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//x//EN\r\nBEGIN:VEVENT\r\nUID:huge\r\nDESCRIPTION:");

            for ($i = 0; $i < 20; $i++) {
                fwrite($out, str_repeat('a', 1048576));
            }

            fwrite($out, "\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");
        });
        $stream = fopen($path, 'rb');
        $before = memory_get_usage();
        memory_reset_peak_usage();

        try {
            $this->assertFailsWith(ContentLines::LINE_TOO_LONG, fn () => app(CollectionImport::class)->calendar($this->ada, $this->calendarId($this->ada), $stream, false));
        } finally {
            fclose($stream);
            @unlink($path);
        }

        $peak = memory_get_peak_usage() - $before;
        $this->assertLessThan(40 * 1048576, $peak, 'Peak: '.round($peak / 1048576, 1).' MB.');
        $this->assertSame(0, DB::table('calendarobjects')->count());
    }

    public function test_an_item_too_large_fails_the_import(): void
    {
        $line = 'DESCRIPTION:'.rtrim(chunk_split(str_repeat('b', 1048576), 73, "\r\n "), "\r\n ")."\r\n";
        $file = $this->calendarFile("BEGIN:VEVENT\r\nUID:big\r\nDTSTAMP:20260101T000000Z\r\nDTSTART:20261102T090000Z\r\n".str_repeat($line, 20)."END:VEVENT\r\n");

        $this->assertFailsWith(ContentLines::ITEM_TOO_LARGE, fn () => $this->importCalendar($this->calendarId($this->ada), $file, false));

        $cards = str_repeat($this->card('c', 'C'), 2)."BEGIN:VCARD\r\nVERSION:3.0\r\nUID:big\r\nFN:Big\r\n".str_repeat('NOTE:'.str_repeat('n', 1048576)."\r\n", 17)."END:VCARD\r\n";
        $this->assertFailsWith(ContentLines::ITEM_TOO_LARGE, fn () => app(CollectionImport::class)->addressBook($this->ada, $this->addressBookId($this->ada), $this->stream($cards), false));
    }

    public function test_a_contact_with_a_large_photo_imports_on_one_line_and_folded(): void
    {
        $this->withoutBodyLimit();
        $photo = base64_encode(random_bytes(ContactPhoto::MAX_BYTES));
        $card = fn (string $uid, string $value): string => "BEGIN:VCARD\r\nVERSION:3.0\r\nUID:$uid\r\nFN:Photo $uid\r\nN:;Photo;;;\r\nPHOTO;ENCODING=b;TYPE=JPEG:$value\r\nEND:VCARD\r\n";
        $book = $this->addressBookId($this->ada);

        $this->assertCounts([1, 0, 0, 0, 0], app(CollectionImport::class)->addressBook($this->ada, $book, $this->stream($card('flat', $photo)), false));
        $this->assertCounts([1, 0, 0, 0, 0], app(CollectionImport::class)->addressBook($this->ada, $book, $this->stream($card('folded', rtrim(chunk_split($photo, 74, "\r\n "), "\r\n "))), false));
    }

    public function test_a_line_of_the_limit_imports_and_one_byte_more_fails(): void
    {
        $this->withoutBodyLimit();
        $prefix = 'DESCRIPTION:';
        $event = fn (string $uid, int $length): string => $this->calendarFile("BEGIN:VEVENT\r\nUID:$uid\r\nDTSTAMP:20260101T000000Z\r\nDTSTART:20261102T090000Z\r\n".$prefix.str_repeat('x', $length - strlen($prefix))."\r\nEND:VEVENT\r\n");

        $this->assertCounts([1, 0, 0, 0, 0], $this->importCalendar($this->calendarId($this->ada), $event('limit', ContentLines::MAX_LINE_BYTES), false));
        $this->assertFailsWith(ContentLines::LINE_TOO_LONG, fn () => $this->importCalendar($this->calendarId($this->ada), $event('over', ContentLines::MAX_LINE_BYTES + 1), false));
        $this->assertFailsWith(ContentLines::LINE_TOO_LONG, fn () => $this->importCalendar($this->calendarId($this->ada), str_replace("\r\n", "\n", $event('over-lf', ContentLines::MAX_LINE_BYTES + 1)), false));

        $bom = "\xEF\xBB\xBF".str_replace("\r\n", "\n", $this->calendarFile($this->event('lf', 'LF endings')));
        $this->assertCounts([1, 0, 0, 0, 0], $this->importCalendar($this->calendarId($this->ada), $bom, false));
    }

    /**
     * @param  array{0: int, 1: int, 2: int, 3: int, 4: int}  $expected  added, replaced, skipped, not held, refused
     */
    private function assertCounts(array $expected, ImportResult $result): void
    {
        $this->assertSame($expected, [$result->added, $result->replaced, $result->skipped, $result->notHeld, $result->refusedCount], json_encode($result->toArray()));
    }

    private function assertFailsWith(string $message, callable $call): void
    {
        $this->assertSame($message, $this->assertRefused(InvalidItem::class, $call)->getMessage());
    }

    private function importCalendar(int $calendarId, string $file, bool $replace): ImportResult
    {
        return app(CollectionImport::class)->calendar($this->ada, $calendarId, $this->stream($file), $replace);
    }

    /**
     * @return resource
     */
    private function stream(string $text)
    {
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, $text);
        rewind($stream);

        return $stream;
    }

    private function stored(string $uri): string
    {
        return BinaryValue::toString(DB::table('calendarobjects')->where('uri', $uri)->value('calendardata'));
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

    private function withoutBodyLimit(): void
    {
        $this->app->instance(RequestBody::class, new class extends RequestBody
        {
            public function maxBytes(): int
            {
                return 0;
            }
        });
    }

    /**
     * @param  Closure(resource): void  $write
     */
    private function tempFile(Closure $write): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'nexusdav-import-test-');
        $out = fopen($path, 'wb');
        $write($out);
        fclose($out);

        return $path;
    }

    private function portalUser(string $username): User
    {
        $user = $this->user($username);
        $user->forceFill(['password' => 'secret-password-1'])->save();

        return $user;
    }
}

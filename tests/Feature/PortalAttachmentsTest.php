<?php

namespace Tests\Feature;

use App\Filament\Portal\Calendar;
use App\Filament\Portal\Contacts;
use App\Filament\Portal\Notes;
use App\Filament\Portal\Tasks;
use App\Models\User;
use App\Portal\AttachmentForm;
use App\Services\Dav\BinaryValue;
use App\Services\Dav\CollectionService;
use App\Services\Dav\FileStorage;
use App\Services\Dav\SharingService;
use App\Services\Portal\Exceptions\InvalidItem;
use App\Services\Portal\ItemAttachments;
use App\Services\Portal\ItemEditor;
use App\Services\SettingsService;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Illuminate\View\View;
use Livewire\Livewire;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VCard;
use Sabre\VObject\Reader;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Support\PortalHelpers;
use Tests\TestCase;

/**
 * Files attached to events, tasks, notes and contacts in the portal: kept
 * in the item, so a DAV client syncs them too.
 */
class PortalAttachmentsTest extends TestCase
{
    use PortalHelpers, RefreshDatabase;

    private string $root;

    private User $ada;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/nexusdav-attachments-'.bin2hex(random_bytes(6));
        mkdir($this->root);

        config(['nexusdav.env_set' => [], 'nexusdav.files.path' => $this->root]);
        app(SettingsService::class)->save(['portal' => true, 'files' => true]);
        Filament::setCurrentPanel(Filament::getPanel('portal'));
        $this->travelTo(CarbonImmutable::parse('2026-11-04 09:00', 'UTC'));

        $this->ada = $this->portalUser('ada');
        $this->token = $this->token($this->ada);
        $this->actingAs($this->ada);
    }

    protected function tearDown(): void
    {
        (new FileStorage)->deleteTree($this->root);

        parent::tearDown();
    }

    public function test_a_note_keeps_an_upload_and_a_copy_from_files_for_clients_and_the_download(): void
    {
        app(CollectionService::class)->createCalendar($this->ada, 'journal', 'Journal', null, '#10B981', false, true);
        app(FileStorage::class)->ensureHome('ada');
        mkdir($this->root.'/ada/Docs');
        file_put_contents($this->root.'/ada/Docs/report.pdf', '%PDF-1.4 report');

        Livewire::test(Notes::class)
            ->callAction(TestAction::make('createNote')->table(), data: [
                'title' => 'Trip', 'text' => 'Plan', 'date' => null, 'list' => $this->calendarId($this->ada, 'journal'),
                'attachments_upload' => [UploadedFile::fake()->createWithContent('ticket.txt', 'Seat 12A')],
                'attachments_files' => ['Docs/report.pdf'],
            ])
            ->assertHasNoActionErrors()
            ->assertNotified('Note created');

        $uri = (string) DB::table('item_index')->where('title', 'Trip')->value('uri');
        $path = '/dav/calendars/ada/journal/'.$uri;
        $body = $this->unfolded($this->dav('GET', $path, 'ada', $this->token)->assertOk());
        $this->assertStringContainsString('ATTACH;VALUE=BINARY;ENCODING=BASE64;FMTTYPE=text/plain;FILENAME=ticket.txt:'.base64_encode('Seat 12A'), $body);
        $this->assertStringContainsString('FMTTYPE=application/pdf;FILENAME=report.pdf:'.base64_encode('%PDF-1.4 report'), $body);

        // A copy: changing the file in Files later leaves the attachment alone.
        file_put_contents($this->root.'/ada/Docs/report.pdf', '%PDF-1.4 changed');
        $this->assertStringContainsString(base64_encode('%PDF-1.4 report'), $this->unfolded($this->dav('GET', $path, 'ada', $this->token)));

        $entries = ItemAttachments::read($this->calendarObject($body)->VJOURNAL);
        $this->assertSame(['ticket.txt', 'report.pdf'], array_column($entries, 'name'));
        $this->assertSame([8, 15], array_column($entries, 'size'));

        $download = AttachmentForm::downloadUrl(AttachmentForm::CALENDAR, $this->calendarId($this->ada, 'journal'), $uri);
        $response = $this->get($download.'&key='.$entries[0]['key'])->assertOk();
        $this->assertSame('Seat 12A', $this->body($response));
        $this->assertSame('application/octet-stream', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('attachment; filename=ticket.txt', (string) $response->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        // The note's dialog lists both; the list links each to its download.
        $key = (string) DB::table('item_index')->where('uri', $uri)->value('id');
        $page = Livewire::test(Notes::class)->mountAction(TestAction::make('editNote')->table($key));
        $this->assertSame(['ticket.txt', 'report.pdf'], array_column($page->get('mountedActions.0.data.attachments'), 'name'));
        $html = view('filament.portal.attachments.list', ['entries' => $page->get('mountedActions.0.data.attachments'), 'download' => $download, 'path' => null])->render();
        $this->assertStringContainsString('href="'.e($download.'&key='.$entries[1]['key']).'"', $html);
        $this->assertStringNotContainsString('Remove attachment', $html);

        $this->get($download.'&key=a-missing')->assertNotFound();
        $this->get(str_replace('type=calendar', 'type=file', $download).'&key='.$entries[0]['key'])->assertNotFound();
    }

    public function test_the_edit_dialog_removes_and_adds_attachments_and_keeps_a_link(): void
    {
        app(CollectionService::class)->createCalendar($this->ada, 'todo', 'To do', null, '#3366CC', true, false);
        $this->putDav('/dav/calendars/ada/todo/t.ics', $this->ada, $this->token, "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//jtx//EN\r\nBEGIN:VTODO\r\nUID:t\r\nDTSTAMP:20260101T000000Z\r\nSUMMARY:Review\r\n"
            ."ATTACH:https://example.com/spec.pdf\r\nATTACH;FMTTYPE=text/plain;ENCODING=BASE64;VALUE=BINARY;FILENAME=old.txt:".base64_encode('old')."\r\nEND:VTODO\r\nEND:VCALENDAR\r\n")->assertCreated();
        $entries = ItemAttachments::read($this->calendarObject($this->unfolded($this->dav('GET', '/dav/calendars/ada/todo/t.ics', 'ada', $this->token)))->VTODO);
        $this->assertSame(['spec.pdf', 'old.txt'], array_column($entries, 'name'));
        $this->assertSame([null, 3], array_column($entries, 'size'));
        $this->assertSame('https://example.com/spec.pdf', $entries[0]['link']);
        [$link, $old] = [$entries[0]['key'], $entries[1]['key']];

        $page = Livewire::test(Tasks::class)->mountAction(TestAction::make('editTask')->table($this->recordKey('t.ics')));
        $this->assertSame([$link, $old], array_keys($page->get('mountedActions.0.data.attachments')));
        $html = view('filament.portal.attachments.list', ['entries' => $page->get('mountedActions.0.data.attachments'), 'download' => 'https://dav.test/attachment?uri=t.ics', 'path' => 'mountedActions.0.data.attachments'])->render();
        $this->assertStringContainsString('href="https://example.com/spec.pdf"', $html);
        $this->assertStringContainsString('target="_blank" rel="noopener noreferrer"', $html);
        $this->assertStringContainsString("\$set('mountedActions.0.data.attachments.{$old}.removed', true)", $html);

        $page
            ->fillForm([
                'attachments' => [$link => [...$entries[0], 'removed' => false], $old => [...$entries[1], 'removed' => true]],
                'attachments_upload' => [UploadedFile::fake()->createWithContent('new.txt', 'new')],
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Task saved');

        $body = $this->unfolded($this->dav('GET', '/dav/calendars/ada/todo/t.ics', 'ada', $this->token));
        $this->assertStringContainsString('ATTACH:https://example.com/spec.pdf', $body);
        $this->assertStringNotContainsString('old.txt', $body);
        $this->assertStringContainsString('FILENAME=new.txt:'.base64_encode('new'), $body);
    }

    public function test_an_event_and_contacts_in_both_vcard_versions_take_attachments(): void
    {
        Livewire::test(Calendar::class)
            ->callAction('createEvent', data: [
                'title' => 'Dentist', 'all_day' => false, 'start' => '2026-11-05 10:00:00', 'end' => '2026-11-05 11:00:00',
                'calendar' => $this->calendarId($this->ada),
                'attachments_upload' => [UploadedFile::fake()->createWithContent('form.txt', 'Insurance')],
            ])
            ->assertHasNoActionErrors()
            ->assertNotified('Event created');
        $uri = (string) DB::table('calendarobjects')->where('calendarid', $this->calendarId($this->ada))->value('uri');
        $this->assertStringContainsString('FILENAME=form.txt:'.base64_encode('Insurance'), $this->unfolded($this->dav('GET', '/dav/calendars/ada/default/'.$uri, 'ada', $this->token)));
        $page = Livewire::test(Calendar::class)->mountAction('viewEvent', ['calendar' => $this->calendarId($this->ada), 'uri' => $uri]);
        $content = $page->instance()->getMountedAction()?->getModalContent();
        $this->assertInstanceOf(View::class, $content);
        $this->assertStringContainsString('form.txt', $content->render());

        Livewire::test(Contacts::class)
            ->callAction('createContact', data: [
                'given' => 'Grace', 'family' => 'Hopper', 'display' => '', 'emails' => [], 'phones' => [], 'addresses' => [],
                'book' => $this->addressBookId($this->ada),
                'attachments_upload' => [UploadedFile::fake()->createWithContent('cv.txt', 'COBOL')],
            ])
            ->assertHasNoActionErrors()
            ->assertNotified('Contact created');
        $uri = (string) DB::table('item_index')->where('title', 'Grace Hopper')->value('uri');
        $body = $this->unfolded($this->dav('GET', '/dav/addressbooks/ada/default/'.$uri, 'ada', $this->token)->assertOk());
        $this->assertStringContainsString('X-NEXUSDAV-ATTACHMENT;VALUE=BINARY;ENCODING=b;MEDIATYPE=text/plain;FILENAME=cv.txt:'.base64_encode('COBOL'), $body);
        $entries = ItemAttachments::read(Reader::read($body));
        $download = AttachmentForm::downloadUrl(AttachmentForm::CONTACT, $this->addressBookId($this->ada), $uri);
        $this->assertSame('COBOL', $this->body($this->get($download.'&key='.$entries[0]['key'])->assertOk()));

        // A vCard 4 card gets a data URI.
        $this->putDav('/dav/addressbooks/ada/default/four.vcf', $this->ada, $this->token, "BEGIN:VCARD\r\nVERSION:4.0\r\nUID:four\r\nFN:Four\r\nEND:VCARD\r\n")->assertCreated();
        Livewire::test(Contacts::class)
            ->mountAction(TestAction::make('editContact')->table($this->recordKey('four.vcf')))
            ->fillForm(['attachments_upload' => [UploadedFile::fake()->createWithContent('note.txt', 'Four')]])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Contact saved');
        $stored = str_replace("\r\n ", '', BinaryValue::toString(DB::table('cards')->where('uri', 'four.vcf')->value('carddata')));
        $this->assertStringContainsString('X-NEXUSDAV-ATTACHMENT;VALUE=URI;FILENAME=note.txt:data:text/plain;base64,'.base64_encode('Four'), $stored);
        $card = Reader::read($stored);
        $this->assertInstanceOf(VCard::class, $card);
        $this->assertSame('Four', ItemAttachments::find($card, ItemAttachments::read($card)[0]['key'])['bytes'] ?? null);
    }

    public function test_another_user_gets_404_and_a_sharee_can_download(): void
    {
        $this->putDav('/dav/calendars/ada/default/e.ics', $this->ada, $this->token, "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//x//EN\r\nBEGIN:VEVENT\r\nUID:e\r\nDTSTAMP:20260101T000000Z\r\nDTSTART:20261105T100000Z\r\nSUMMARY:Plan\r\n"
            .'ATTACH;VALUE=BINARY;ENCODING=BASE64;FILENAME=plan.txt:'.base64_encode('secret plan')."\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n")->assertCreated();
        $download = AttachmentForm::downloadUrl(AttachmentForm::CALENDAR, $this->calendarId($this->ada), 'e.ics')
            .'&key='.ItemAttachments::read($this->calendarObject($this->unfolded($this->dav('GET', '/dav/calendars/ada/default/e.ics', 'ada', $this->token)))->VEVENT)[0]['key'];
        $this->get($download)->assertOk();

        $bob = $this->portalUser('bob');
        $this->flushSession();
        $this->actingAs($bob)->get($download)->assertNotFound();

        $this->shareCalendar($this->ada, $bob, SharingService::READ);
        $this->assertSame('secret plan', $this->body($this->actingAs($bob)->get($download)->assertOk()));
    }

    public function test_adding_is_refused_over_the_limits_but_an_item_over_them_stays_editable(): void
    {
        $calendar = new VCalendar(['VTODO' => ['UID' => 'x', 'SUMMARY' => 'Full']]);
        $editor = ItemEditor::forCalendar($calendar);

        for ($i = 0; $i < ItemAttachments::MAX_COUNT; $i++) {
            $calendar->VTODO->add('ATTACH', 'https://example.com/'.$i);
        }

        ItemAttachments::apply($editor, ['title' => 'Still editable']);
        $this->assertCount(ItemAttachments::MAX_COUNT, ItemAttachments::read($calendar->VTODO));
        $this->assertRefused('An item can have at most 20 attachments.', fn () => ItemAttachments::apply($editor, [], [['name' => 'a.txt', 'type' => 'text/plain', 'bytes' => 'a']]));

        $calendar = new VCalendar(['VTODO' => ['UID' => 'y', 'SUMMARY' => 'Big']]);
        $editor = ItemEditor::forCalendar($calendar);
        $half = str_repeat('x', ItemAttachments::TOTAL_BYTES / 2);
        ItemAttachments::apply($editor, [], [['name' => 'a.bin', 'type' => 'application/octet-stream', 'bytes' => $half], ['name' => 'b.bin', 'type' => 'application/octet-stream', 'bytes' => $half]]);
        $this->assertRefused('The attachments of an item can be at most 10 MB together.', fn () => ItemAttachments::apply($editor, [], [['name' => 'c.txt', 'type' => 'text/plain', 'bytes' => 'c']]));
        $this->assertRefused('An attachment can be at most 5 MB.', fn () => ItemAttachments::apply(ItemEditor::forCalendar(new VCalendar(['VTODO' => ['UID' => 'z']])), [], [['name' => 'big.bin', 'type' => 'application/octet-stream', 'bytes' => str_repeat('x', ItemAttachments::FILE_BYTES + 1)]]));

        // A name is a file name, never a path or control characters.
        $this->assertSame('evil.txt', ItemAttachments::cleanName("../../etc/\x07evil.txt"));
        $this->assertSame('x.txt', ItemAttachments::cleanName('C:\\Users\\x.txt'));
    }

    public function test_a_file_outside_the_users_home_cannot_be_chosen(): void
    {
        app(CollectionService::class)->createCalendar($this->ada, 'journal', 'Journal', null, '#10B981', false, true);
        $this->portalUser('bob');
        app(FileStorage::class)->ensureHome('bob');
        file_put_contents($this->root.'/bob/secret.txt', 'bob only');
        app(FileStorage::class)->ensureHome('ada');
        mkdir($this->root.'/ada/Folder');

        foreach (['../bob/secret.txt', 'Folder', 'missing.txt'] as $path) {
            Livewire::test(Notes::class)
                ->callAction(TestAction::make('createNote')->table(), data: [
                    'title' => 'Sneaky', 'text' => '', 'date' => null, 'list' => $this->calendarId($this->ada, 'journal'),
                    'attachments_files' => [$path],
                ])
                ->assertHasActionErrors(['attachments_files.0']);
        }

        $this->assertFalse(DB::table('item_index')->where('title', 'Sneaky')->exists());
    }

    private function assertRefused(string $message, callable $apply): void
    {
        try {
            $apply();
            $this->fail('Expected: '.$message);
        } catch (InvalidItem $exception) {
            $this->assertSame($message, $exception->getMessage());
        }
    }

    private function calendarObject(string $body): VCalendar
    {
        $calendar = Reader::read($body);
        $this->assertInstanceOf(VCalendar::class, $calendar);

        return $calendar;
    }

    private function unfolded(TestResponse $response): string
    {
        return str_replace("\r\n ", '', $this->body($response));
    }

    private function recordKey(string $uri): string
    {
        return (string) DB::table('item_index')->where('uri', $uri)->value('id');
    }

    private function body(TestResponse $response): string
    {
        return $response->baseResponse instanceof StreamedResponse ? (string) $response->streamedContent() : (string) $response->getContent();
    }

    private function portalUser(string $username): User
    {
        $user = $this->user($username);
        $user->forceFill(['password' => 'secret-password-1'])->save();

        return $user;
    }
}

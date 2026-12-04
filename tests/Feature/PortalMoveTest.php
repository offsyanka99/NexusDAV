<?php

namespace Tests\Feature;

use App\Filament\Portal\Calendar;
use App\Filament\Portal\Notes;
use App\Filament\Portal\Tasks;
use App\Models\User;
use App\Services\Dav\CollectionService;
use App\Services\Dav\SharingService;
use App\Services\Holidays\HolidayCalendarService;
use App\Services\Portal\CalendarItemStore;
use App\Services\Portal\Exceptions\AlreadyExists;
use App\Services\Portal\Exceptions\ChangedElsewhere;
use App\Services\Portal\Exceptions\InvalidItem;
use App\Services\Portal\Exceptions\LockedItem;
use App\Services\Portal\Exceptions\NotFound;
use App\Services\Portal\Exceptions\ReadOnlyCollection;
use App\Services\SettingsService;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\PortalHelpers;
use Tests\TestCase;

/**
 * PR 77: an event, task or note moves to another calendar. A DAV client
 * sees a delete in the source and a create with the same UID in the
 * target; both calendars push.
 */
class PortalMoveTest extends TestCase
{
    use PortalHelpers, RefreshDatabase;

    private const HOME = '/dav/calendars/ada/default/';

    private const WORK = '/dav/calendars/ada/work/';

    private User $ada;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        config(['nexusdav.env_set' => [], 'nexusdav.features.push' => true, 'app.url' => 'https://dav.example.org']);
        app(SettingsService::class)->save(['portal' => true]);
        Filament::setCurrentPanel(Filament::getPanel('portal'));
        $this->travelTo(CarbonImmutable::parse('2026-11-04 09:00', 'UTC'));
        $this->fakeDelivery();

        $this->ada = $this->portalUser('ada');
        $this->token = $this->token($this->ada);
        app(CollectionService::class)->createCalendar($this->ada, 'work', 'Work', null, '#123456', true, true);
        $this->actingAs($this->ada);
    }

    public function test_a_move_is_a_delete_and_a_create_with_the_same_uid_and_both_calendars_push(): void
    {
        $this->putDav(self::HOME.'lunch.ics', $this->ada, $this->token, $this->event('lunch', 'Lunch'))->assertCreated();
        $etag = (string) $this->dav('GET', self::HOME.'lunch.ics', 'ada', $this->token)->headers->get('ETag');
        $home = $this->subscribe(self::HOME, 'ada', $this->token);
        $work = $this->subscribe(self::WORK, 'ada', $this->token);
        $homeToken = $this->syncToken(self::HOME, $this->ada, $this->token);
        $workToken = $this->syncToken(self::WORK, $this->ada, $this->token);
        Queue::fake();

        $moved = $this->store()->move($this->ada, $this->calendarId($this->ada), $this->calendarId($this->ada, 'work'), [['uri' => 'lunch.ics', 'etag' => $etag]]);

        $this->assertSame('lunch.ics', $moved->uri);
        $this->assertSame('lunch', $moved->uid);
        $this->dav('GET', self::HOME.'lunch.ics', 'ada', $this->token)->assertNotFound();
        $get = $this->dav('GET', self::WORK.'lunch.ics', 'ada', $this->token)->assertOk();
        $this->assertSame($moved->etag, $get->headers->get('ETag'));
        $this->assertStringContainsString('UID:lunch', $this->body($get));
        $this->assertSame(['lunch.ics'], $this->syncedSince(self::HOME, $this->ada, $this->token, $homeToken));
        $this->assertSame(['lunch.ics'], $this->syncedSince(self::WORK, $this->ada, $this->token, $workToken));
        $this->assertPushQueued($home->topic);
        $this->assertPushQueued($work->topic);
        $this->assertNotIndexed(true, $this->calendarId($this->ada), 'lunch.ics');
        $this->assertIndexed(true, $this->calendarId($this->ada, 'work'), 'lunch.ics', ['uid' => 'lunch', 'title' => 'Lunch']);
    }

    public function test_a_series_moves_whole_with_its_exceptions_and_a_taken_name_gets_a_new_one(): void
    {
        $this->putDav(self::HOME.'dst.ics', $this->ada, $this->token, $this->dstSeries())->assertCreated();
        $this->putDav(self::WORK.'dst.ics', $this->ada, $this->token, $this->event('other', 'Other'))->assertCreated();
        $etag = (string) $this->dav('GET', self::HOME.'dst.ics', 'ada', $this->token)->headers->get('ETag');

        $moved = $this->store()->move($this->ada, $this->calendarId($this->ada), $this->calendarId($this->ada, 'work'), [['uri' => 'dst.ics', 'etag' => $etag]]);

        // dst.ics is taken in the target, so the object gets a new name.
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}\.ics$/', $moved->uri);
        $body = $this->body($this->dav('GET', self::WORK.$moved->uri, 'ada', $this->token)->assertOk());
        $this->assertStringContainsString('RRULE:FREQ=DAILY;COUNT=5', $body);
        $this->assertStringContainsString('EXDATE;TZID=Europe/Berlin:20260329T090000', $body);
        $this->assertStringContainsString('RECURRENCE-ID;TZID=Europe/Berlin:20260330T090000', $body);
        $this->assertStringContainsString('SUMMARY:Stand-up (moved)', $body);
        $this->assertStringContainsString('SUMMARY:Other', $this->body($this->dav('GET', self::WORK.'dst.ics', 'ada', $this->token)));
        $this->dav('GET', self::HOME.'dst.ics', 'ada', $this->token)->assertNotFound();
    }

    public function test_a_refused_move_moves_nothing(): void
    {
        $bob = $this->portalUser('bob');
        $cleo = $this->portalUser('cleo');
        $this->shareCalendar($bob, $this->ada, SharingService::READ);
        $holiday = app(HolidayCalendarService::class)->create($this->ada, 'holidays', 'Holidays', '#3366CC', 'CA-ON', 'en_CA');
        app(CollectionService::class)->createCalendar($this->ada, 'plain', 'Plain', null, '#654321', false, false);
        $home = $this->calendarId($this->ada);
        $this->putDav(self::HOME.'a.ics', $this->ada, $this->token, $this->event('a', 'Mine'))->assertCreated();
        $this->putDav(self::HOME.'t.ics', $this->ada, $this->token, $this->task('t'))->assertCreated();
        $this->putDav(self::WORK.'twin.ics', $this->ada, $this->token, $this->event('a', 'Twin'))->assertCreated();
        $etag = '"'.DB::table('calendarobjects')->where('calendarid', $home)->where('uri', 'a.ics')->value('etag').'"';
        $taskEtag = '"'.DB::table('calendarobjects')->where('calendarid', $home)->where('uri', 't.ics')->value('etag').'"';
        $move = fn (int $to, string $uri = 'a.ics', ?string $tag = null) => $this->store()->move($this->ada, $home, $to, [['uri' => $uri, 'etag' => $tag ?? $etag]]);

        $this->assertRefused(ReadOnlyCollection::class, fn () => $move($this->calendarId($bob)));
        $this->assertSame('Holiday calendars are filled by the server.', $this->assertRefused(ReadOnlyCollection::class, fn () => $move($holiday->calendar_id))->body());
        $this->assertRefused(NotFound::class, fn () => $move($this->calendarId($cleo)));
        $this->assertRefused(ChangedElsewhere::class, fn () => $move($this->calendarId($this->ada, 'plain'), 'a.ics', '"stale"'));
        $this->assertRefused(NotFound::class, fn () => $move($this->calendarId($this->ada, 'plain'), 'gone.ics'));
        $this->assertSame('Another item in this collection has the same UID.', $this->assertRefused(AlreadyExists::class, fn () => $move($this->calendarId($this->ada, 'work')))->getMessage());
        $this->assertSame('This calendar does not take tasks.', $this->assertRefused(InvalidItem::class, fn () => $move($this->calendarId($this->ada, 'plain'), 't.ics', $taskEtag))->getMessage());
        // From a calendar the user may only read.
        $this->putDav('/dav/calendars/bob/default/b.ics', $bob, $this->token($bob), $this->event('b'))->assertCreated();
        $bobEtag = '"'.DB::table('calendarobjects')->where('calendarid', $this->calendarId($bob))->where('uri', 'b.ics')->value('etag').'"';
        $this->assertRefused(ReadOnlyCollection::class, fn () => $this->store()->move($this->ada, $this->calendarId($bob), $home, [['uri' => 'b.ics', 'etag' => $bobEtag]]));

        // A WebDAV client's lock on the item or on the target calendar.
        $lock = '<?xml version="1.0"?><d:lockinfo xmlns:d="DAV:"><d:lockscope><d:exclusive/></d:lockscope><d:locktype><d:write/></d:locktype><d:owner>phone</d:owner></d:lockinfo>';
        $this->dav('LOCK', self::HOME.'a.ics', 'ada', $this->token, ['Content-Type' => 'application/xml', 'Timeout' => 'Second-600'], $lock)->assertOk();
        $locked = $this->assertRefused(LockedItem::class, fn () => $move($this->calendarId($this->ada, 'plain')));
        $this->assertSame('Another app is editing this item.', $locked->title());
        DB::table('locks')->delete();
        $this->dav('LOCK', '/dav/calendars/ada/plain/', 'ada', $this->token, ['Content-Type' => 'application/xml', 'Timeout' => 'Second-600', 'Depth' => '0'], $lock)->assertOk();
        $this->assertRefused(LockedItem::class, fn () => $move($this->calendarId($this->ada, 'plain')));

        $this->assertSame($etag, '"'.DB::table('calendarobjects')->where('calendarid', $home)->where('uri', 'a.ics')->value('etag').'"');
        $this->assertSame(0, DB::table('calendarobjects')->where('calendarid', $this->calendarId($this->ada, 'plain'))->count());
        $this->assertSame(['twin.ics'], DB::table('calendarobjects')->where('calendarid', $this->calendarId($this->ada, 'work'))->pluck('uri')->all());
    }

    public function test_a_sharee_with_write_access_moves_into_and_out_of_the_shared_calendar(): void
    {
        $bob = $this->portalUser('bob');
        $shared = $this->shareCalendar($bob, $this->ada, SharingService::READ_WRITE);
        $this->putDav(self::HOME.'a.ics', $this->ada, $this->token, $this->event('a', 'Mine'))->assertCreated();
        $etag = (string) $this->dav('GET', self::HOME.'a.ics', 'ada', $this->token)->headers->get('ETag');

        $in = $this->store()->move($this->ada, $this->calendarId($this->ada), $this->calendarId($bob), [['uri' => 'a.ics', 'etag' => $etag]]);
        $bobToken = $this->token($bob);
        $this->assertStringContainsString('SUMMARY:Mine', $this->body($this->dav('GET', '/dav/calendars/bob/default/a.ics', 'bob', $bobToken)->assertOk()));
        $this->dav('GET', '/dav/calendars/ada/'.$shared.'/a.ics', 'ada', $this->token)->assertOk();

        $this->store()->move($this->ada, $this->calendarId($bob), $this->calendarId($this->ada), [['uri' => 'a.ics', 'etag' => $in->etag]]);
        $this->dav('GET', '/dav/calendars/bob/default/a.ics', 'bob', $bobToken)->assertNotFound();
        $this->dav('GET', self::HOME.'a.ics', 'ada', $this->token)->assertOk();
    }

    public function test_the_event_dialog_moves_the_event_with_the_edit(): void
    {
        $this->putDav(self::HOME.'c.ics', $this->ada, $this->token, $this->event('c', 'Dentist'))->assertCreated();

        Livewire::test(Calendar::class)
            ->mountAction('editEvent', ['calendar' => $this->calendarId($this->ada), 'uri' => 'c.ics'])
            ->assertSchemaStateSet(['calendar' => $this->calendarId($this->ada)])
            ->fillForm(['title' => 'Dentist (work)', 'calendar' => $this->calendarId($this->ada, 'work')])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Event moved');

        $this->dav('GET', self::HOME.'c.ics', 'ada', $this->token)->assertNotFound();
        $body = $this->body($this->dav('GET', self::WORK.'c.ics', 'ada', $this->token)->assertOk());
        $this->assertStringContainsString('UID:c', $body);
        $this->assertStringContainsString('SUMMARY:Dentist (work)', $body);
        $this->assertStringContainsString('SEQUENCE:1', $body);

        // Only calendars the user may write are offered; another one is refused.
        $bob = $this->portalUser('bob');
        $this->shareCalendar($bob, $this->ada, SharingService::READ);
        Livewire::test(Calendar::class)
            ->callAction('editEvent', data: ['calendar' => $this->calendarId($bob)], arguments: ['calendar' => $this->calendarId($this->ada, 'work'), 'uri' => 'c.ics'])
            ->assertHasActionErrors(['calendar']);
        $this->dav('GET', self::WORK.'c.ics', 'ada', $this->token)->assertOk();
    }

    public function test_a_task_moves_with_its_subtasks_and_a_subtask_does_not_move_alone(): void
    {
        $this->putDav(self::HOME.'p.ics', $this->ada, $this->token, $this->todo('p', 'Parent'))->assertCreated();
        $this->putDav(self::HOME.'c1.ics', $this->ada, $this->token, $this->todo('c1', 'Child', "RELATED-TO;RELTYPE=PARENT:p\r\n"))->assertCreated();
        $this->putDav(self::HOME.'g1.ics', $this->ada, $this->token, $this->todo('g1', 'Grandchild', "RELATED-TO:c1\r\n"))->assertCreated();
        $this->putDav(self::HOME.'x.ics', $this->ada, $this->token, $this->todo('x', 'Unrelated'))->assertCreated();
        $work = $this->calendarId($this->ada, 'work');

        Livewire::test(Tasks::class)
            ->mountAction(TestAction::make('editTask')->table($this->recordKey($this->calendarId($this->ada), 'c1.ics')))
            ->assertSchemaStateSet(['subtask' => true])
            ->assertFormFieldDisabled('list')
            ->assertMountedActionModalSee('A subtask moves with its parent task.');

        // The browser cannot force it: the page asks the index again.
        Livewire::test(Tasks::class)
            ->callAction(TestAction::make('editTask')->table($this->recordKey($this->calendarId($this->ada), 'c1.ics')), data: ['title' => 'Child', 'subtask' => false, 'list' => $work])
            ->assertNotified('This could not be saved.');
        $this->dav('GET', self::HOME.'c1.ics', 'ada', $this->token)->assertOk();

        Livewire::test(Tasks::class)
            ->mountAction(TestAction::make('editTask')->table($this->recordKey($this->calendarId($this->ada), 'p.ics')))
            ->assertSchemaStateSet(['subtask' => false, 'list' => $this->calendarId($this->ada)])
            ->fillForm(['title' => 'Parent at work', 'list' => $work])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Task moved');

        foreach (['p.ics', 'c1.ics', 'g1.ics'] as $uri) {
            $this->dav('GET', self::HOME.$uri, 'ada', $this->token)->assertNotFound();
            $this->dav('GET', self::WORK.$uri, 'ada', $this->token)->assertOk();
        }

        $this->assertStringContainsString('SUMMARY:Parent at work', $this->body($this->dav('GET', self::WORK.'p.ics', 'ada', $this->token)));
        $this->assertStringContainsString('RELATED-TO;RELTYPE=PARENT:p', $this->body($this->dav('GET', self::WORK.'c1.ics', 'ada', $this->token)));
        $this->dav('GET', self::HOME.'x.ics', 'ada', $this->token)->assertOk();
        // Still a tree in its new list.
        $this->assertMatchesRegularExpression('/Parent at work.*↳.*Child/s', Livewire::test(Tasks::class)->html());
    }

    public function test_a_task_tree_does_not_move_when_a_subtask_changed_on_a_phone(): void
    {
        $this->putDav(self::HOME.'p.ics', $this->ada, $this->token, $this->todo('p', 'Parent'))->assertCreated();
        $this->putDav(self::HOME.'c1.ics', $this->ada, $this->token, $this->todo('c1', 'Child', "RELATED-TO;RELTYPE=PARENT:p\r\n"))->assertCreated();
        $this->putDav(self::WORK.'c1-twin.ics', $this->ada, $this->token, $this->todo('c1', 'Twin'))->assertCreated();

        Livewire::test(Tasks::class)
            ->callAction(TestAction::make('editTask')->table($this->recordKey($this->calendarId($this->ada), 'p.ics')), data: ['title' => 'Parent', 'list' => $this->calendarId($this->ada, 'work')])
            ->assertNotified('This item already exists in this collection.');

        $this->dav('GET', self::HOME.'p.ics', 'ada', $this->token)->assertOk();
        $this->dav('GET', self::HOME.'c1.ics', 'ada', $this->token)->assertOk();
        $this->dav('GET', self::WORK.'p.ics', 'ada', $this->token)->assertNotFound();
    }

    public function test_the_note_dialog_moves_the_note(): void
    {
        $this->putDav(self::HOME.'n.ics', $this->ada, $this->token, $this->journal('n', 'Ideas'))->assertCreated();

        Livewire::test(Notes::class)
            ->mountAction(TestAction::make('editNote')->table($this->recordKey($this->calendarId($this->ada), 'n.ics')))
            ->assertSchemaStateSet(['list' => $this->calendarId($this->ada)])
            ->fillForm(['list' => $this->calendarId($this->ada, 'work')])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Note moved');

        $this->dav('GET', self::HOME.'n.ics', 'ada', $this->token)->assertNotFound();
        $this->assertStringContainsString('SUMMARY:Ideas', $this->body($this->dav('GET', self::WORK.'n.ics', 'ada', $this->token)->assertOk()));
    }

    private function store(): CalendarItemStore
    {
        return app(CalendarItemStore::class);
    }

    private function todo(string $uid, string $summary, string $extra = ''): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//jtx//EN\r\nBEGIN:VTODO\r\nUID:$uid\r\nDTSTAMP:20260101T000000Z\r\nSUMMARY:$summary\r\n{$extra}END:VTODO\r\nEND:VCALENDAR\r\n";
    }

    private function journal(string $uid, string $summary): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//jtx//EN\r\nBEGIN:VJOURNAL\r\nUID:$uid\r\nDTSTAMP:20260101T000000Z\r\nSUMMARY:$summary\r\nEND:VJOURNAL\r\nEND:VCALENDAR\r\n";
    }

    private function recordKey(int $calendarId, string $uri): string
    {
        return (string) DB::table('item_index')->where('calendar_id', $calendarId)->where('uri', $uri)->value('id');
    }

    private function portalUser(string $username): User
    {
        $user = $this->user($username);
        $user->forceFill(['password' => 'secret-password-1'])->save();

        return $user;
    }
}

<?php

namespace Tests\Feature;

use App\Filament\Portal\Calendar;
use App\Models\User;
use App\Portal\Cards\OverdueTasksCard;
use App\Portal\Cards\StorageCard;
use App\Portal\Cards\UpcomingEventsCard;
use App\Portal\PortalApps;
use App\Portal\PortalState;
use App\Services\Dav\FileStorage;
use App\Services\SettingsService;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\PortalHelpers;
use Tests\TestCase;

/**
 * PR 64: the Dashboard cards of the visible apps.
 */
class PortalDashboardTest extends TestCase
{
    use PortalHelpers, RefreshDatabase;

    private string $root;

    private User $ada;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/nexusdav-dashboard-'.bin2hex(random_bytes(6));
        mkdir($this->root);
        config(['nexusdav.env_set' => [], 'nexusdav.files.path' => $this->root]);
        app(SettingsService::class)->save(['portal' => true, 'files' => true]);
        Filament::setCurrentPanel(Filament::getPanel('portal'));
        // Wednesday, 23:30 in Tokyo.
        $this->travelTo(CarbonImmutable::parse('2026-11-04 14:30', 'UTC'));

        $this->ada = $this->user('ada');
        $this->ada->forceFill(['password' => 'secret-password-1', 'timezone' => 'Asia/Tokyo'])->save();
        $this->token = $this->token($this->ada);
        $this->actingAs($this->ada);
    }

    protected function tearDown(): void
    {
        (new FileStorage)->deleteTree($this->root);

        parent::tearDown();
    }

    public function test_every_card_has_an_empty_state(): void
    {
        Livewire::test(UpcomingEventsCard::class)->assertSee('No events in the next seven days.');
        Livewire::test(OverdueTasksCard::class)->assertSee('No overdue tasks.');
        Livewire::test(StorageCard::class)->assertSee(['No files yet.', 'Upload files']);

        $this->get('/')->assertOk()->assertSee('Welcome');
    }

    public function test_upcoming_events_by_day_in_the_users_zone_with_a_link_to_the_day(): void
    {
        // 14:45 UTC is 23:45 today in Tokyo; 15:30 UTC is 00:30 tomorrow.
        $this->event('a', 'Late tonight', 'DTSTART:20261104T144500Z');
        $this->event('b', 'Just after midnight', 'DTSTART:20261104T153000Z');
        $this->event('c', 'Friday all day', "DTSTART;VALUE=DATE:20261106\r\nDTEND;VALUE=DATE:20261107");

        $html = Livewire::test(UpcomingEventsCard::class)
            ->assertSeeInOrder(['Today', '23:45', 'Late tonight', 'Tomorrow', '00:30', 'Just after midnight', 'Friday, Nov 6, 2026', 'All day', 'Friday all day'])
            ->html();
        $this->assertStringContainsString('calendar?day=2026-11-05', $html);

        // The link opens that day in Calendar.
        Livewire::withQueryParams(['day' => '2026-11-05'])->test(Calendar::class)->assertSet('date', '2026-11-05');
        $this->assertSame('2026-11-05', app(PortalState::class)->get($this->ada, Calendar::STATE_DATE));
        Livewire::withQueryParams(['day' => 'not-a-day'])->test(Calendar::class)->assertSet('date', '2026-11-05');

        // At most five, then how many more.
        for ($i = 0; $i < 4; $i++) {
            $this->event('more'.$i, 'Extra '.$i, 'DTSTART:2026110'.(6 + ($i % 3)).'T0'.$i.'0000Z');
        }

        Livewire::test(UpcomingEventsCard::class)->assertSee('2 more events this week');
    }

    public function test_overdue_tasks_with_how_late_and_how_many_more(): void
    {
        $tasks = [];

        foreach (['2026-11-01' => 'Rent', '2026-11-03' => 'Report', '2026-11-04' => 'Today in Tokyo'] as $due => $title) {
            $tasks[] = "BEGIN:VTODO\r\nUID:".md5($title)."\r\nDTSTAMP:20260101T000000Z\r\nSUMMARY:$title\r\nDUE;VALUE=DATE:".str_replace('-', '', $due)."\r\nEND:VTODO\r\n";
        }

        foreach ($tasks as $i => $task) {
            $this->putDav("/dav/calendars/ada/default/t$i.ics", $this->ada, $this->token, "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//x//EN\r\n{$task}END:VCALENDAR\r\n")->assertCreated();
        }

        Livewire::test(OverdueTasksCard::class)
            ->assertSeeInOrder(['Rent', '3 days late', 'Report', '1 day late'])
            ->assertDontSee('Today in Tokyo');

        for ($i = 0; $i < 5; $i++) {
            $this->putDav("/dav/calendars/ada/default/x$i.ics", $this->ada, $this->token, "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//x//EN\r\nBEGIN:VTODO\r\nUID:x$i\r\nDTSTAMP:20260101T000000Z\r\nSUMMARY:Old $i\r\nDUE;VALUE=DATE:20261020\r\nEND:VTODO\r\nEND:VCALENDAR\r\n")->assertCreated();
        }

        Livewire::test(OverdueTasksCard::class)->assertSee('2 more overdue tasks');
    }

    public function test_storage_with_refresh(): void
    {
        app(FileStorage::class)->ensureHome('ada');
        file_put_contents($this->root.'/ada/a.bin', str_repeat('x', 2048));

        $card = Livewire::test(StorageCard::class)->assertSee(['2 KB', 'in 1 file', 'Counted', 'Refresh']);

        file_put_contents($this->root.'/ada/b.bin', str_repeat('x', 2048));
        $card->assertSee('in 1 file')->call('refreshStorage')->assertSee(['4 KB', 'in 2 files']);
    }

    public function test_a_new_user_with_a_reused_id_never_sees_the_old_count(): void
    {
        app(FileStorage::class)->ensureHome('ada');
        file_put_contents($this->root.'/ada/a.bin', str_repeat('x', 4096));
        Livewire::test(StorageCard::class)->assertSee('in 1 file');
        $id = (int) $this->ada->getKey();

        $this->ada->delete();
        $this->travel(1)->minutes();
        $cleo = User::factory()->create(['id' => $id, 'username' => 'cleo', 'password' => 'secret-password-1']);
        $this->actingAs($cleo);

        Livewire::test(StorageCard::class)->assertSee('No files yet.')->assertDontSee('in 1 file');
    }

    public function test_a_switched_off_app_leaves_its_card_out(): void
    {
        $this->get('/')->assertOk()->assertSee(['app.portal.cards.upcoming-events-card', 'app.portal.cards.overdue-tasks-card', 'app.portal.cards.storage-card'], false);

        app(SettingsService::class)->save(['tasks' => false]);
        $this->assertSame([UpcomingEventsCard::class, StorageCard::class], app(PortalApps::class)->cards());
        $this->get('/')->assertOk()->assertDontSee('app.portal.cards.overdue-tasks-card', false);

        app(SettingsService::class)->save(['files' => false]);
        $this->get('/')->assertOk()->assertDontSee('app.portal.cards.storage-card', false);
        $this->assertFalse(StorageCard::canView());

        app(SettingsService::class)->save(['caldav' => false]);
        $this->assertSame([], app(PortalApps::class)->cards());
        $this->get('/')->assertOk()->assertSee('Welcome');
    }

    private function event(string $uid, string $summary, string $start): void
    {
        $this->putDav("/dav/calendars/ada/default/$uid.ics", $this->ada, $this->token, "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//x//EN\r\nBEGIN:VEVENT\r\nUID:$uid\r\nDTSTAMP:20260101T000000Z\r\n$start\r\nSUMMARY:$summary\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n")->assertCreated();
    }
}

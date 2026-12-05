<?php

namespace Tests\Feature;

use App\Filament\Portal\Files;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Widgets\CountsWidget;
use App\Models\User;
use App\Portal\Cards\StorageCard;
use App\Services\Dav\FileStorage;
use App\Services\Dav\SharingService;
use App\Services\DavUsage;
use App\Services\SettingsService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Number;
use Livewire\Livewire;
use Tests\Support\PortalHelpers;
use Tests\TestCase;

/**
 * PR 89: the bytes calendars and contacts take, for the server and for one user.
 */
class DavUsageTest extends TestCase
{
    use PortalHelpers, RefreshDatabase;

    private string $root;

    private User $ada;

    private User $bob;

    private string $adaToken;

    private string $bobToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/nexusdav-dav-usage-'.bin2hex(random_bytes(6));
        mkdir($this->root);
        config(['nexusdav.env_set' => [], 'nexusdav.files.path' => $this->root]);
        Cache::flush();
        app(SettingsService::class)->save(['portal' => true, 'files' => true]);

        $this->ada = $this->user('ada');
        $this->bob = $this->user('bob');
        $this->adaToken = $this->token($this->ada);
        $this->bobToken = $this->token($this->bob);
    }

    protected function tearDown(): void
    {
        (new FileStorage)->deleteTree($this->root);

        parent::tearDown();
    }

    public function test_a_users_events_and_contacts_add_to_that_user_only(): void
    {
        $this->putDav('/dav/calendars/ada/default/e1.ics', $this->ada, $this->adaToken, $this->event('e1'))->assertCreated();
        $this->putDav('/dav/calendars/ada/default/e2.ics', $this->ada, $this->adaToken, $this->event('e2'))->assertCreated();
        $this->putDav('/dav/addressbooks/ada/default/c1.vcf', $this->ada, $this->adaToken, $this->card('c1'))->assertCreated();

        $calendars = (int) DB::table('calendarobjects')->sum('size');
        $contacts = (int) DB::table('cards')->sum('size');
        $this->assertGreaterThan(0, $calendars);
        $this->assertGreaterThan(0, $contacts);

        $usage = app(DavUsage::class);
        $this->assertSame(['calendars' => $calendars, 'contacts' => $contacts], $usage->forUser($this->ada));
        $this->assertSame(['calendars' => 0, 'contacts' => 0], $usage->forUser($this->bob));
        $this->assertSame(['calendars' => $calendars, 'contacts' => $contacts], $usage->total());
    }

    public function test_a_share_counts_for_the_owner_once(): void
    {
        $calendar = $this->shareCalendar($this->ada, $this->bob, SharingService::READ_WRITE);
        $book = $this->shareAddressBook($this->ada, $this->bob, SharingService::READ_WRITE);
        $this->putDav('/dav/calendars/bob/'.$calendar.'/e1.ics', $this->bob, $this->bobToken, $this->event('e1'))->assertCreated();
        $this->putDav('/dav/addressbooks/bob/'.$book.'/c1.vcf', $this->bob, $this->bobToken, $this->card('c1'))->assertCreated();

        $calendars = (int) DB::table('calendarobjects')->sum('size');
        $contacts = (int) DB::table('cards')->sum('size');
        $usage = app(DavUsage::class);

        $this->assertSame(['calendars' => $calendars, 'contacts' => $contacts], $usage->forUser($this->ada));
        $this->assertSame(['calendars' => 0, 'contacts' => 0], $usage->forUser($this->bob));
        $this->assertSame(['calendars' => $calendars, 'contacts' => $contacts], $usage->total());
    }

    public function test_deleting_a_calendar_drops_its_bytes(): void
    {
        $this->putDav('/dav/calendars/ada/default/e1.ics', $this->ada, $this->adaToken, $this->event('e1'))->assertCreated();
        $this->assertGreaterThan(0, app(DavUsage::class)->forUser($this->ada)['calendars']);

        $this->dav('DELETE', '/dav/calendars/ada/default/', 'ada', $this->adaToken)->assertNoContent();
        Cache::flush();

        $this->assertSame(0, app(DavUsage::class)->forUser($this->ada)['calendars']);
        $this->assertSame(0, app(DavUsage::class)->total()['calendars']);
    }

    public function test_the_numbers_are_cached_for_a_minute(): void
    {
        $this->assertSame(0, app(DavUsage::class)->total()['calendars']);
        $this->putDav('/dav/calendars/ada/default/e1.ics', $this->ada, $this->adaToken, $this->event('e1'))->assertCreated();

        $this->assertSame(0, app(DavUsage::class)->total()['calendars']);
        $this->travel(61)->seconds();
        $this->assertGreaterThan(0, app(DavUsage::class)->total()['calendars']);
    }

    public function test_a_calendar_or_contact_write_over_the_file_quota_still_succeeds(): void
    {
        $this->ada->forceFill(['quota_bytes' => 10])->save();

        $this->putDav('/dav/calendars/ada/default/e1.ics', $this->ada, $this->adaToken, $this->event('e1'))->assertCreated();
        $this->putDav('/dav/addressbooks/ada/default/c1.vcf', $this->ada, $this->adaToken, $this->card('c1'))->assertCreated();
    }

    public function test_the_admin_sees_the_server_totals_and_the_users_figures_and_quota(): void
    {
        $this->putDav('/dav/calendars/ada/default/e1.ics', $this->ada, $this->adaToken, $this->event('e1'))->assertCreated();
        $this->putDav('/dav/addressbooks/ada/default/c1.vcf', $this->ada, $this->adaToken, $this->card('c1'))->assertCreated();
        $calendars = $this->fileSize((int) DB::table('calendarobjects')->sum('size'));
        $contacts = $this->fileSize((int) DB::table('cards')->sum('size'));

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_active' => true]));

        Livewire::test(CountsWidget::class)->assertSee([$calendars.' of data', $contacts.' of data']);

        Livewire::test(EditUser::class, ['record' => $this->ada->getKey()])
            ->assertSee(['Files storage', 'Calendar data', $calendars, 'Contact data', $contacts]);

        $this->assertSame('—', UserResource::storageText($this->ada));
        $this->ada->forceFill(['quota_bytes' => 0])->save();
        $this->assertSame('—', UserResource::storageText($this->ada));
        $this->ada->forceFill(['quota_bytes' => 5 * 1024 ** 3])->save();
        $this->assertSame('— / 5 GB', UserResource::storageText($this->ada));
        Livewire::test(EditUser::class, ['record' => $this->ada->getKey()])->assertSee('— / 5 GB');
    }

    public function test_the_user_sees_their_own_figures_in_the_portal_and_only_for_services_that_are_on(): void
    {
        $this->putDav('/dav/calendars/ada/default/e1.ics', $this->ada, $this->adaToken, $this->event('e1'))->assertCreated();
        $this->putDav('/dav/addressbooks/ada/default/c1.vcf', $this->ada, $this->adaToken, $this->card('c1'))->assertCreated();
        $calendars = $this->fileSize((int) DB::table('calendarobjects')->sum('size'));
        $contacts = $this->fileSize((int) DB::table('cards')->sum('size'));

        app(FileStorage::class)->ensureHome('bob');
        $this->bob->forceFill(['password' => 'secret-password-1'])->save();
        Filament::setCurrentPanel(Filament::getPanel('portal'));
        $this->actingAs($this->bob);
        Livewire::test(StorageCard::class)->assertSee(['Calendar data', 'Contact data', '0 B']);

        app(FileStorage::class)->ensureHome('ada');
        $this->ada->forceFill(['password' => 'secret-password-1'])->save();
        $this->actingAs($this->ada);
        Livewire::test(StorageCard::class)->assertSee(['Calendar data', $calendars, 'Contact data', $contacts]);
        Livewire::test(Files::class)->assertSeeHtml('data-dav-usage')->assertSee(['Calendar data', $calendars, 'Contact data', $contacts]);

        app(SettingsService::class)->save(['carddav' => false]);
        Livewire::test(StorageCard::class)->assertSee('Calendar data')->assertDontSee('Contact data');

        app(SettingsService::class)->save(['caldav' => false]);
        Livewire::test(Files::class)->assertDontSee(['Calendar data', 'Contact data'])->assertDontSeeHtml('data-dav-usage');
    }

    private function fileSize(int $bytes): string
    {
        return Number::fileSize($bytes, 0, 1);
    }
}

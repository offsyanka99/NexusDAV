<?php

namespace Tests\Feature;

use App\Filament\Portal\AppPasswords;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\RelationManagers\AppPasswordsRelationManager;
use App\Models\AppPassword;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\AppPasswordService;
use App\Services\Dav\FileStorage;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\Support\PushHelpers;
use Tests\TestCase;

/**
 * PR 110: an app password limited to calendars, contacts or files.
 */
class AppPasswordScopeTest extends TestCase
{
    use PushHelpers, RefreshDatabase;

    private string $root;

    private User $ada;

    private User $bob;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/nexusdav-scope-test-'.bin2hex(random_bytes(6));
        config([
            'nexusdav.files.path' => $this->root,
            'nexusdav.features.files' => true,
            'nexusdav.features.push' => true,
            'app.url' => 'https://dav.example.org',
        ]);
        $this->fakeDelivery();

        $this->ada = $this->user('ada');
        $this->bob = $this->user('bob');
    }

    protected function tearDown(): void
    {
        if (is_dir($this->root)) {
            (new FileStorage)->deleteTree($this->root);
        }

        parent::tearDown();
    }

    public function test_a_password_without_scopes_from_before_the_column_keeps_full_access(): void
    {
        $token = $this->scoped(AppPassword::SCOPES);
        AppPassword::query()->update(['scopes' => null]);

        $this->assertSame(AppPassword::SCOPES, AppPassword::query()->sole()->grantedScopes());
        $this->dav('PUT', '/dav/files/ada/a.txt', 'ada', $token, [], 'hello')->assertCreated();
        $this->dav('PUT', '/dav/calendars/ada/default/a.ics', 'ada', $token, ['Content-Type' => 'text/calendar'], $this->event('a'))->assertCreated();
        $this->dav('PUT', '/dav/addressbooks/ada/default/a.vcf', 'ada', $token, ['Content-Type' => 'text/vcard'], $this->card('a'))->assertCreated();

        $listing = $this->body($this->dav('PROPFIND', '/dav/', 'ada', $token, ['Depth' => '1'], $this->propfind('<d:resourcetype/>'))->assertStatus(207));
        foreach (['/dav/calendars/', '/dav/addressbooks/', '/dav/files/', '/dav/principals/'] as $href) {
            $this->assertStringContainsString('<d:href>'.$href.'</d:href>', $listing);
        }
    }

    public function test_a_calendars_and_contacts_password_cannot_open_the_file_home(): void
    {
        $token = $this->scoped([AppPassword::SCOPE_CONTACTS, AppPassword::SCOPE_CALENDARS]);

        $this->assertSame('calendars,contacts', AppPassword::query()->sole()->scopes);

        foreach ([['PUT', '/dav/files/ada/a.txt'], ['PROPFIND', '/dav/files/ada/'], ['PROPFIND', '/dav/files/']] as [$method, $path]) {
            $response = $this->dav($method, $path, 'ada', $token, ['Depth' => '0'], $method === 'PUT' ? 'hello' : null)->assertForbidden();
            $this->assertStringContainsString('This app password cannot access files.', $this->body($response));
        }
        $this->assertFileDoesNotExist($this->root.'/ada/a.txt');

        $this->dav('PUT', '/dav/calendars/ada/default/a.ics', 'ada', $token, ['Content-Type' => 'text/calendar'], $this->event('a'))->assertCreated();
        $this->dav('PUT', '/dav/addressbooks/ada/default/a.vcf', 'ada', $token, ['Content-Type' => 'text/vcard'], $this->card('a'))->assertCreated();

        $listing = $this->body($this->dav('PROPFIND', '/dav/', 'ada', $token, ['Depth' => '1'], $this->propfind('<d:resourcetype/>'))->assertStatus(207));
        $this->assertStringNotContainsString('<d:href>/dav/files/</d:href>', $listing);
        $this->assertStringContainsString('<d:href>/dav/calendars/</d:href>', $listing);
    }

    public function test_a_files_password_cannot_reach_a_calendar_and_is_not_offered_the_homes(): void
    {
        $token = $this->scoped([AppPassword::SCOPE_FILES]);
        $full = $this->scoped(AppPassword::SCOPES);

        $put = $this->dav('PUT', '/dav/calendars/ada/default/a.ics', 'ada', $token, ['Content-Type' => 'text/calendar'], $this->event('a'))->assertForbidden();
        $this->assertStringContainsString('This app password cannot access calendars.', $this->body($put));
        $card = $this->dav('GET', '/dav/addressbooks/ada/default/', 'ada', $token)->assertForbidden();
        $this->assertStringContainsString('This app password cannot access contacts.', $this->body($card));

        $this->dav('PUT', '/dav/files/ada/a.ics', 'ada', $token, [], $this->event('a'))->assertCreated();
        $move = $this->dav('MOVE', '/dav/files/ada/a.ics', 'ada', $token, ['Destination' => 'http://localhost/dav/calendars/ada/default/a.ics'])->assertForbidden();
        $this->assertStringContainsString('This app password cannot access calendars.', $this->body($move));
        $this->assertFileExists($this->root.'/ada/a.ics');

        $homes = $this->propfind('<d:current-user-principal/><c:calendar-home-set/><card:addressbook-home-set/>');
        $principal = $this->body($this->dav('PROPFIND', '/dav/principals/ada/', 'ada', $token, ['Depth' => '0'], $homes)->assertStatus(207));
        $this->assertStringContainsString('/dav/principals/ada/', $principal);
        $this->assertStringNotContainsString('/dav/calendars/ada/', $principal);
        $this->assertStringNotContainsString('/dav/addressbooks/ada/', $principal);

        $everything = $this->body($this->dav('PROPFIND', '/dav/principals/ada/', 'ada', $full, ['Depth' => '0'], $homes)->assertStatus(207));
        $this->assertStringContainsString('/dav/calendars/ada/', $everything);
        $this->assertStringContainsString('/dav/addressbooks/ada/', $everything);

        $listing = $this->body($this->dav('PROPFIND', '/dav/', 'ada', $token, ['Depth' => '1'], $this->propfind('<d:resourcetype/>'))->assertStatus(207));
        $this->assertStringNotContainsString('<d:href>/dav/calendars/</d:href>', $listing);
        $this->assertStringNotContainsString('<d:href>/dav/addressbooks/</d:href>', $listing);
        $this->assertStringContainsString('<d:href>/dav/files/</d:href>', $listing);
        $this->assertStringContainsString('<d:href>/dav/principals/</d:href>', $listing);
    }

    public function test_another_users_path_gives_the_same_answer_as_the_own_one(): void
    {
        $token = $this->scoped([AppPassword::SCOPE_CALENDARS]);

        $own = $this->body($this->dav('PROPFIND', '/dav/files/ada/', 'ada', $token, ['Depth' => '0'])->assertForbidden());
        $other = $this->body($this->dav('PROPFIND', '/dav/files/bob/', 'ada', $token, ['Depth' => '0'])->assertForbidden());
        $missing = $this->body($this->dav('PROPFIND', '/dav/files/nobody/', 'ada', $token, ['Depth' => '0'])->assertForbidden());

        $strip = static fn (string $body): string => (string) preg_replace('/ Request ID: [^<]+/', '', $body);
        $this->assertSame($strip($own), $strip($other));
        $this->assertSame($strip($own), $strip($missing));
    }

    public function test_push_registration_follows_the_scopes_and_removal_needs_none(): void
    {
        $token = $this->scoped([AppPassword::SCOPE_CALENDARS]);

        $subscription = $this->subscribe('/dav/calendars/ada/default/', 'ada', $token);
        $this->register('/dav/addressbooks/ada/default/', 'ada', $token)->assertForbidden();
        $this->assertSame(1, PushSubscription::query()->count());

        $this->dav('DELETE', '/dav/push/'.$subscription->registration, 'ada', $token)->assertNoContent();
        $this->assertSame(0, PushSubscription::query()->count());
    }

    public function test_an_empty_set_and_an_unknown_name_are_refused(): void
    {
        $service = app(AppPasswordService::class);

        foreach ([[], ['calendars', 'tasks'], [1]] as $scopes) {
            try {
                $service->issue($this->ada, 'phone', null, $scopes);
                $this->fail('Scopes '.json_encode($scopes).' were accepted.');
            } catch (InvalidArgumentException) {
            }
        }

        $this->assertSame(0, AppPassword::query()->count());
        $this->assertSame('calendars,files', $service->issue($this->ada, 'phone', null, ['files', 'calendars', 'files'])['app_password']->scopes);
    }

    public function test_the_portal_and_the_admin_page_choose_and_show_the_scopes(): void
    {
        $this->ada->forceFill(['password' => Hash::make('ada-password-1234')])->save();
        $this->actingAs($this->ada);
        Filament::setCurrentPanel(Filament::getPanel('portal'));

        Livewire::test(AppPasswords::class)
            ->callTableAction('generate', data: ['current_password' => 'ada-password-1234', 'name' => 'Laptop', 'scopes' => []])
            ->assertHasTableActionErrors(['scopes' => 'required']);
        $this->assertSame(0, AppPassword::query()->count());

        Livewire::test(AppPasswords::class)
            ->callTableAction('generate', data: ['current_password' => 'ada-password-1234', 'name' => 'Laptop', 'scopes' => ['contacts', 'calendars']])
            ->assertHasNoTableActionErrors();
        $this->assertSame('calendars,contacts', AppPassword::query()->sole()->scopes);

        Livewire::test(AppPasswords::class)
            ->callTableAction('generate', data: ['current_password' => 'ada-password-1234', 'name' => 'Phone'])
            ->assertHasNoTableActionErrors();
        $this->assertSame('calendars,contacts,files', AppPassword::query()->where('name', 'Phone')->sole()->scopes);

        AppPassword::query()->where('name', 'Phone')->update(['scopes' => null, 'revoked_at' => now()]);
        Livewire::test(AppPasswords::class)
            ->assertSee('Scopes')
            ->assertTableColumnStateSet('scopes', ['Calendars', 'Contacts'], AppPassword::query()->where('name', 'Laptop')->sole())
            ->assertTableColumnStateSet('scopes', ['Calendars', 'Contacts', 'Files'], AppPassword::query()->where('name', 'Phone')->sole());

        $admin = User::factory()->create(['is_admin' => true, 'is_active' => true]);
        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(AppPasswordsRelationManager::class, ['ownerRecord' => $this->bob, 'pageClass' => EditUser::class])
            ->callTableAction('generate', data: ['name' => 'Tablet', 'scopes' => ['files']])
            ->assertHasNoTableActionErrors()
            ->assertTableColumnStateSet('scopes', ['Files'], AppPassword::query()->where('name', 'Tablet')->sole());
        $this->assertSame('files', AppPassword::query()->where('name', 'Tablet')->sole()->scopes);

        $this->assertSame('Доступ', __('Scopes', [], 'ru'));
    }

    /**
     * @param  list<string>  $scopes
     */
    private function scoped(array $scopes): string
    {
        return app(AppPasswordService::class)->issue($this->ada, 'device', null, $scopes)['token'];
    }

    private function propfind(string $properties): string
    {
        return '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav" xmlns:card="urn:ietf:params:xml:ns:carddav"><d:prop>'.$properties.'</d:prop></d:propfind>';
    }
}

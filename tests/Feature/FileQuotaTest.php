<?php

namespace Tests\Feature;

use App\Filament\Portal\Files;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\User;
use App\Portal\Cards\StorageCard;
use App\Services\Dav\FileStorage;
use App\Services\FileUsage;
use App\Services\SettingsService;
use App\Services\UserService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\Support\PortalHelpers;
use Tests\TestCase;

/**
 * Storage quotas (users.quota_bytes): set by the admin, enforced on DAV and
 * portal writes into the user's file home, shown on the Files page, the
 * Storage card and the Users table.
 */
class FileQuotaTest extends TestCase
{
    use PortalHelpers, RefreshDatabase;

    private string $root;

    private User $ada;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/nexusdav-quota-'.bin2hex(random_bytes(6));
        mkdir($this->root);

        config([
            'nexusdav.env_set' => [],
            'nexusdav.files.path' => $this->root,
            'app.url' => 'https://dav.example.org',
        ]);
        Cache::flush();
        app(SettingsService::class)->save(['portal' => true, 'files' => true]);
        Filament::setCurrentPanel(Filament::getPanel('portal'));

        $this->ada = $this->user('ada');
        $this->ada->forceFill(['password' => 'secret-password-1'])->save();
        $this->token = $this->token($this->ada);
        app(FileStorage::class)->ensureHome('ada');
    }

    protected function tearDown(): void
    {
        (new FileStorage)->deleteTree($this->root);

        parent::tearDown();
    }

    public function test_a_dav_put_over_the_quota_is_refused_with_507_and_a_smaller_one_or_a_delete_always_works(): void
    {
        $this->quota(100);

        $this->putFile('a.txt', str_repeat('a', 60))->assertCreated();
        $refused = $this->putFile('b.txt', str_repeat('b', 50))->assertStatus(507);
        $this->assertStringContainsString('Your storage quota is full.', $this->body($refused));
        $this->assertFileDoesNotExist($this->root.'/ada/b.txt');
        $this->assertSame([], glob($this->root.'/'.FileStorage::UPLOADS.'/upload-*') ?: [], 'A refused write leaves nothing behind.');

        // Replacing counts only the difference: exactly at the quota is allowed.
        $this->putFile('a.txt', str_repeat('a', 100))->assertNoContent();
        $this->putFile('c.txt', 'c')->assertStatus(507);

        // Over the quota (the admin lowered it), a smaller file and a delete still work.
        $this->quota(10);
        $this->putFile('a.txt', str_repeat('a', 40))->assertNoContent();
        $this->putFile('c.txt', 'c')->assertStatus(507);
        $this->dav('DELETE', '/dav/files/ada/a.txt', 'ada', $this->token)->assertNoContent();
        $this->assertSame(['bytes' => 0, 'files' => 0], $this->current());
        $this->putFile('c.txt', str_repeat('c', 10))->assertCreated();
    }

    public function test_a_dav_copy_over_the_quota_is_refused_and_a_move_always_works(): void
    {
        $this->quota(100);
        $this->putFile('a.txt', str_repeat('a', 60))->assertCreated();

        $this->dav('COPY', '/dav/files/ada/a.txt', 'ada', $this->token, ['Destination' => 'https://dav.example.org/dav/files/ada/b.txt'])->assertStatus(507);
        $this->assertFileDoesNotExist($this->root.'/ada/b.txt');

        $this->quota(50);
        $this->dav('MOVE', '/dav/files/ada/a.txt', 'ada', $this->token, ['Destination' => 'https://dav.example.org/dav/files/ada/moved.txt'])->assertCreated();
        $this->assertSame(['bytes' => 60, 'files' => 1], $this->current());
    }

    public function test_writes_and_deletes_update_the_running_total_until_the_next_count(): void
    {
        $this->actingAs($this->ada);
        $this->putFile('a.txt', str_repeat('a', 60))->assertCreated();
        Livewire::test(Files::class)->assertSee('60 B in 1 file');

        // Without a count again: DAV and portal changes are added to the last count.
        $this->dav('MKCOL', '/dav/files/ada/Docs/', 'ada', $this->token)->assertCreated();
        $this->putFile('Docs/b.txt', str_repeat('b', 40))->assertCreated();
        $this->assertSame(60, app(FileUsage::class)->lastForUser($this->ada)['bytes'] ?? null);
        Livewire::test(Files::class)->assertSee('100 B in 2 files');

        Livewire::test(Files::class)
            ->call('selectEntry', 'a.txt')
            ->callAction('copyTo', data: ['folder' => 'Docs'])
            ->assertNotified('Copied');
        $this->assertSame(['bytes' => 160, 'files' => 3], $this->current());

        $this->dav('DELETE', '/dav/files/ada/Docs/', 'ada', $this->token)->assertNoContent();
        $this->assertSame(['bytes' => 60, 'files' => 1], $this->current());

        // A count replaces the running total.
        file_put_contents($this->root.'/ada/outside-dav.txt', str_repeat('x', 5));
        app(FileUsage::class)->scanUser($this->ada);
        $this->assertSame(['bytes' => 65, 'files' => 2], $this->current());
    }

    public function test_the_first_check_counts_the_files_already_there(): void
    {
        file_put_contents($this->root.'/ada/old.bin', str_repeat('o', 90));
        $this->quota(100);

        $this->assertNull(app(FileUsage::class)->lastForUser($this->ada));
        $this->putFile('new.txt', str_repeat('n', 20))->assertStatus(507);
        $this->putFile('new.txt', str_repeat('n', 10))->assertCreated();
    }

    public function test_propfind_reports_the_quota_of_a_user_with_one(): void
    {
        $bob = $this->user('bob');
        $bobToken = $this->token($bob);
        $this->quota(1000);
        $this->putFile('a.txt', str_repeat('a', 60))->assertCreated();

        $this->assertSame([60, 940], $this->quotaProperties('/dav/files/ada/', 'ada', $this->token));
        $this->dav('MKCOL', '/dav/files/ada/Docs/', 'ada', $this->token)->assertCreated();
        $this->assertSame([60, 940], $this->quotaProperties('/dav/files/ada/Docs/', 'ada', $this->token));

        // Without a quota, the volume as before.
        [, $available] = $this->quotaProperties('/dav/files/bob/', 'bob', $bobToken);
        $this->assertGreaterThan(1000, $available);
    }

    public function test_a_portal_upload_over_the_quota_is_refused_before_any_byte(): void
    {
        $this->actingAs($this->ada);
        $this->quota(100);
        $this->putFile('a.txt', str_repeat('a', 60))->assertCreated();

        $this->postJson('/files/uploads', ['name' => 'big.bin', 'size' => 50])
            ->assertStatus(507)
            ->assertJsonPath('message', 'This could not be saved. Your storage quota is full.');
        $this->postJson('/files/uploads', ['folder' => '', 'path' => 'New/Inner', 'name' => 'big.bin', 'size' => 50])->assertStatus(507);
        $this->assertDirectoryDoesNotExist($this->root.'/ada/New', 'No folder is made for a refused upload.');

        // Replacing a file counts only the difference.
        $this->postJson('/files/uploads', ['name' => 'a.txt', 'size' => 90, 'replace' => true])->assertCreated();

        // A write in between fills the quota: the last chunk is refused.
        $id = (string) $this->postJson('/files/uploads', ['name' => 'late.bin', 'size' => 30])->assertCreated()->json('id');
        $this->putFile('other.txt', str_repeat('o', 20))->assertCreated();
        $this->call('PUT', '/files/uploads/'.$id.'?offset=0', [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], str_repeat('l', 30))
            ->assertStatus(507);
        $this->assertFileDoesNotExist($this->root.'/ada/late.bin');
        $this->assertSame(['bytes' => 80, 'files' => 2], $this->current());
    }

    public function test_a_portal_copy_over_the_quota_is_refused(): void
    {
        $this->actingAs($this->ada);
        $this->quota(100);
        $this->dav('MKCOL', '/dav/files/ada/Docs/', 'ada', $this->token)->assertCreated();
        $this->dav('MKCOL', '/dav/files/ada/Other/', 'ada', $this->token)->assertCreated();
        $this->putFile('Docs/a.txt', str_repeat('a', 30))->assertCreated();
        $this->putFile('Docs/b.txt', str_repeat('b', 30))->assertCreated();

        Livewire::test(Files::class)
            ->call('selectEntry', 'Docs')
            ->callAction('copyTo', data: ['folder' => 'Other'])
            ->assertNotified('This could not be saved.');
        $this->assertDirectoryDoesNotExist($this->root.'/ada/Other/Docs');
        Livewire::test(Files::class, ['folder' => 'Docs'])
            ->call('selectEntry', 'Docs/a.txt')
            ->callAction('copyTo', data: ['folder' => 'Other'])
            ->assertNotified('Copied');
        $this->assertSame(['bytes' => 90, 'files' => 3], $this->current());
    }

    public function test_the_files_page_and_the_storage_card_show_the_quota_bar(): void
    {
        $this->actingAs($this->ada);
        $this->putFile('a.txt', str_repeat('a', 906))->assertCreated();

        Livewire::test(Files::class)->assertSee('906 B in 1 file')->assertDontSeeHtml('data-quota=');
        Livewire::test(StorageCard::class)->assertDontSeeHtml('data-quota=');

        $this->quota(5 * 1024 ** 3);
        Livewire::test(Files::class)
            ->assertSeeHtml('aria-label="Storage quota"')
            ->assertSee('1% used of 5 GB')
            ->assertSeeHtml('data-quota="primary"');
        Livewire::test(StorageCard::class)->assertSee(['906 B', '1% used of 5 GB']);

        $this->quota(1000);
        Livewire::test(Files::class)->assertSee('90% used of')->assertSeeHtml('data-quota="warning"');

        $this->quota(600);
        Livewire::test(Files::class)
            ->assertSee('151% used of')
            ->assertSeeHtml('data-quota="danger"')
            ->assertSeeHtml('aria-valuenow="100"');
    }

    public function test_the_admin_sets_the_quota_in_gb_and_sees_it_in_the_users_table(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $admin = User::factory()->create(['is_admin' => true, 'is_active' => true]);
        $this->actingAs($admin);

        Livewire::test(CreateUser::class)
            ->fillForm([
                'username' => 'eve',
                'display_name' => 'Eve',
                'email' => 'eve@example.com',
                'is_admin' => false,
                'is_active' => true,
                'quota_bytes' => '1.5',
            ])
            ->call('create')
            ->assertHasNoFormErrors();
        $eve = User::query()->where('username', 'eve')->firstOrFail();
        $this->assertSame(1610612736, $eve->quota_bytes);

        Livewire::test(EditUser::class, ['record' => $eve->getKey()])
            ->assertFormSet(['quota_bytes' => '1.5'])
            ->fillForm(['quota_bytes' => '0'])
            ->call('save')
            ->assertHasFormErrors(['quota_bytes']);
        Livewire::test(EditUser::class, ['record' => $eve->getKey()])
            ->fillForm(['quota_bytes' => ''])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertNull($eve->refresh()->quota_bytes);

        $this->quota(1024);
        $this->putFile('a.txt', str_repeat('a', 60))->assertCreated();
        Livewire::test(ListUsers::class)
            ->assertTableColumnStateSet('storage', '60 B / 1 KB', $this->ada)
            ->assertTableColumnStateSet('storage', '—', $eve);
    }

    public function test_the_service_refuses_a_quota_that_is_not_a_whole_number_of_bytes(): void
    {
        $user = app(UserService::class)->update($this->ada, ['quota_bytes' => 0]);
        $this->assertNull($user->quota_bytes);

        $this->expectException(InvalidArgumentException::class);
        app(UserService::class)->update($this->ada, ['quota_bytes' => -1]);
    }

    private function quota(?int $bytes): void
    {
        $this->ada->forceFill(['quota_bytes' => $bytes])->save();
    }

    private function putFile(string $path, string $body): TestResponse
    {
        return $this->dav('PUT', '/dav/files/ada/'.$path, 'ada', $this->token, [], $body);
    }

    /**
     * @return array{bytes: int, files: int}|null
     */
    private function current(): ?array
    {
        $current = app(FileUsage::class)->currentForUser($this->ada);

        return $current === null ? null : ['bytes' => $current['bytes'], 'files' => $current['files']];
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function quotaProperties(string $path, string $username, string $token): array
    {
        $body = '<?xml version="1.0"?><d:propfind xmlns:d="DAV:"><d:prop><d:quota-used-bytes/><d:quota-available-bytes/></d:prop></d:propfind>';
        $xml = $this->body($this->dav('PROPFIND', $path, $username, $token, ['Depth' => '0'], $body)->assertStatus(207));

        preg_match('#quota-used-bytes>(\d+)<#', $xml, $used);
        preg_match('#quota-available-bytes>(\d+)<#', $xml, $available);

        return [(int) ($used[1] ?? -1), (int) ($available[1] ?? -1)];
    }
}

<?php

namespace Tests\Feature;

use App\Filament\Portal\Files;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Jobs\CountUserStorage;
use App\Models\User;
use App\Portal\Cards\StorageCard;
use App\Services\Backup\Backups;
use App\Services\Dav\FileStorage;
use App\Services\Dav\FileTrash;
use App\Services\FactoryReset;
use App\Services\FileQuota;
use App\Services\FileUsage;
use App\Services\Portal\Exceptions\InvalidItem;
use App\Services\Portal\FileStore;
use App\Services\SettingsService;
use App\Services\UserService;
use App\Services\WorkerStatus;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use InvalidArgumentException;
use Livewire\Livewire;
use RuntimeException;
use Sabre\DAV\Exception\InsufficientStorage;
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
        // The deleted file is in the Trash, inside the quota: it is deleted for good to make room.
        $this->putFile('c.txt', str_repeat('c', 10))->assertCreated();
        $this->assertSame([], app(FileTrash::class)->list('ada'));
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

    public function test_a_folder_copy_that_fills_the_quota_part_way_leaves_no_partial_copy(): void
    {
        $this->dav('MKCOL', '/dav/files/ada/Docs/', 'ada', $this->token)->assertCreated();
        $this->dav('MKCOL', '/dav/files/ada/Kept/', 'ada', $this->token)->assertCreated();

        foreach (['a', 'b', 'c'] as $name) {
            $this->putFile('Docs/'.$name.'.txt', str_repeat($name, 20))->assertCreated();
        }

        $this->quota(100);

        // Two of the three files fit.
        $this->dav('COPY', '/dav/files/ada/Docs/', 'ada', $this->token, ['Destination' => 'https://dav.example.org/dav/files/ada/Copy/'])->assertStatus(507);
        $this->assertDirectoryDoesNotExist($this->root.'/ada/Copy');
        $this->assertSame(['bytes' => 60, 'files' => 3], $this->current());
        $this->assertSame([], app(FileTrash::class)->list('ada'), 'Deleted outright, not to the Trash.');

        // A folder that was there before is never removed.
        $this->dav('COPY', '/dav/files/ada/Docs/', 'ada', $this->token, ['Destination' => 'https://dav.example.org/dav/files/ada/Kept/', 'Overwrite' => 'F'])->assertStatus(412);
        $this->assertDirectoryExists($this->root.'/ada/Kept');
    }

    public function test_writes_and_deletes_update_the_running_total_until_the_next_count(): void
    {
        $this->actingAs($this->ada);
        $this->putFile('a.txt', str_repeat('a', 60))->assertCreated();
        Livewire::test(Files::class)->assertSee('60 B in 1 file');

        // Without a count again: DAV and portal changes are added to the last count.
        $this->dav('MKCOL', '/dav/files/ada/Docs/', 'ada', $this->token)->assertCreated();
        $this->putFile('Docs/b.txt', str_repeat('b', 40))->assertCreated();
        $countedAt = DB::table('file_usage')->where('user_id', $this->ada->getKey())->value('counted_at');
        Livewire::test(Files::class)->assertSee('100 B in 2 files');
        $this->assertSame($countedAt, DB::table('file_usage')->where('user_id', $this->ada->getKey())->value('counted_at'), 'Not counted again.');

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

        $this->assertNull(app(FileUsage::class)->currentForUser($this->ada));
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

    public function test_the_trash_is_in_the_quota_and_a_write_deletes_the_oldest_entries_to_make_room(): void
    {
        $this->quota(100);
        $this->putFile('a.txt', str_repeat('a', 30))->assertCreated();
        $this->putFile('b.txt', str_repeat('b', 30))->assertCreated();
        $this->dav('DELETE', '/dav/files/ada/a.txt', 'ada', $this->token)->assertNoContent();
        $this->dav('DELETE', '/dav/files/ada/b.txt', 'ada', $this->token)->assertNoContent();
        $this->ageTrashEntry('a.txt', 3600);
        $this->assertSame([60, 40], $this->quotaProperties('/dav/files/ada/', 'ada', $this->token), 'The Trash is in quota-used-bytes.');

        // 60 in the Trash and 50 more is past the quota: the oldest entry goes.
        $this->putFile('c.txt', str_repeat('c', 50))->assertCreated();
        $this->assertSame(['b.txt'], array_map(fn ($item): string => $item->path, app(FileTrash::class)->list('ada')));
        $this->assertSame(['bytes' => 50, 'files' => 1, 'trash_bytes' => 30], $this->row());

        // Even an empty Trash would not make room: refused, and nothing is deleted.
        $this->putFile('d.txt', str_repeat('d', 60))->assertStatus(507);
        $this->assertCount(1, app(FileTrash::class)->list('ada'));

        $this->putFile('e.txt', str_repeat('e', 30))->assertCreated();
        $this->assertSame([], app(FileTrash::class)->list('ada'));
        $this->assertSame(['bytes' => 80, 'files' => 2, 'trash_bytes' => 0], $this->row());

        // No Trash left.
        $this->putFile('f.txt', str_repeat('f', 30))->assertStatus(507);
        $this->assertSame([80, 20], $this->quotaProperties('/dav/files/ada/', 'ada', $this->token));
    }

    public function test_two_writes_that_fit_only_one_at_a_time_cannot_both_reserve_the_room(): void
    {
        $this->quota(100);
        app(FileUsage::class)->scanUser($this->ada);
        $quota = app(FileQuota::class);

        $quota->reserve('ada', 60);

        try {
            $quota->reserve('ada', 60);
            $this->fail('The second reservation is refused.');
        } catch (InsufficientStorage $exception) {
            $this->assertSame(FileQuota::FULL, $exception->getMessage());
        }

        $this->assertSame(['bytes' => 60, 'files' => 0, 'trash_bytes' => 0], $this->row());

        // A write that fails gives its reservation back.
        try {
            app(FileStorage::class)->write($this->root.'/ada/x.txt', str_repeat('x', 30), function (): void {
                throw new RuntimeException('Refused by the caller.');
            });
            $this->fail('The write fails.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Refused by the caller.', $exception->getMessage());
        }

        $this->assertSame(['bytes' => 60, 'files' => 0, 'trash_bytes' => 0], $this->row());
        $this->assertFileDoesNotExist($this->root.'/ada/x.txt');
    }

    public function test_clearing_the_cache_does_not_change_the_use(): void
    {
        $this->quota(100);
        $this->putFile('a.txt', str_repeat('a', 60))->assertCreated();

        Cache::flush();

        $this->assertSame(['bytes' => 60, 'files' => 1], $this->current());
        $this->putFile('b.txt', str_repeat('b', 50))->assertStatus(507);
    }

    public function test_a_file_written_while_a_count_runs_is_in_its_result(): void
    {
        $this->putFile('a.txt', str_repeat('a', 60))->assertCreated();
        $this->app->instance(FileUsage::class, new class(app(FileStorage::class)) extends FileUsage
        {
            protected function tree(string $folder, float $deadline, int $checkEvery, int &$seen): array
            {
                $tree = parent::tree($folder, $deadline, $checkEvery, $seen);
                app(FileStorage::class)->write($folder.'/late.txt', str_repeat('l', 25));

                return $tree;
            }
        });

        app(FileUsage::class)->scanUser($this->ada);

        $this->assertSame(['bytes' => 85, 'files' => 2, 'trash_bytes' => 0], $this->row());
    }

    public function test_an_unfinished_count_leaves_the_row_as_it_was(): void
    {
        $this->quota(1000);
        $this->putFile('a.txt', str_repeat('a', 60))->assertCreated();
        $countedAt = DB::table('file_usage')->where('user_id', $this->ada->getKey())->value('counted_at');
        file_put_contents($this->root.'/ada/outside-dav.txt', str_repeat('x', 500));
        $this->travel(1)->minutes();

        $result = app(FileUsage::class)->scanUser($this->ada, 0.0, 1);

        $this->assertFalse($result['complete'] ?? null);
        $this->assertSame(['bytes' => 60, 'files' => 1, 'trash_bytes' => 0], $this->row());
        $this->assertSame($countedAt, DB::table('file_usage')->where('user_id', $this->ada->getKey())->value('counted_at'));
    }

    public function test_before_the_first_count_a_write_waits_for_it_with_retry_after(): void
    {
        Queue::fake();
        app(WorkerStatus::class)->beat('worker-a', CarbonImmutable::now());
        $this->app->instance(FileUsage::class, new class(app(FileStorage::class)) extends FileUsage
        {
            public int $walks = 0;

            protected function tree(string $folder, float $deadline, int $checkEvery, int &$seen): array
            {
                $this->walks++;

                return ['bytes' => 0, 'files' => 0, 'complete' => false];
            }
        });
        $this->quota(100);

        $refused = $this->putFile('a.txt', 'a')->assertStatus(507)->assertHeader('Retry-After', '60');
        $this->assertStringContainsString('Your storage is being counted. Try again in a minute.', $this->body($refused));
        Queue::assertPushed(CountUserStorage::class, 1);

        // While the worker counts, the next write is refused without counting in the request.
        $this->putFile('a.txt', 'a')->assertStatus(507)->assertHeader('Retry-After', '60');
        $this->assertSame(1, app(FileUsage::class)->walks);
        $this->assertNull(DB::table('file_usage')->where('user_id', $this->ada->getKey())->value('counted_at'));

        // A user without a quota is never refused.
        $bob = $this->user('bob');
        app(FileStorage::class)->ensureHome('bob');
        $this->dav('PUT', '/dav/files/bob/b.txt', 'bob', $this->token($bob), [], 'b')->assertCreated();
    }

    public function test_a_restore_past_the_quota_is_refused(): void
    {
        $this->quota(100);
        $this->putFile('a.txt', str_repeat('a', 60))->assertCreated();
        $this->dav('DELETE', '/dav/files/ada/a.txt', 'ada', $this->token)->assertNoContent();
        $this->putFile('b.txt', str_repeat('b', 30))->assertCreated();
        $id = app(FileTrash::class)->list('ada')[0]->id;

        $this->quota(80);

        try {
            app(FileStore::class)->restore($this->ada, $id);
            $this->fail('The restore is refused.');
        } catch (InvalidItem) {
            $this->assertFileDoesNotExist($this->root.'/ada/a.txt');
        }

        $this->assertCount(1, app(FileTrash::class)->list('ada'), 'A refused restore deletes no Trash entry.');
        $this->assertSame(['bytes' => 30, 'files' => 1, 'trash_bytes' => 60], $this->row());

        $this->quota(100);
        app(FileStore::class)->restore($this->ada, $id);
        $this->assertSame(['bytes' => 90, 'files' => 2, 'trash_bytes' => 0], $this->row());
    }

    public function test_the_use_is_reset_with_the_server_and_counted_again_after_a_restore(): void
    {
        $this->assertContains('file_usage', FactoryReset::RESET_TABLES);
        $this->assertContains('file_usage', Backups::SKIPPED);
        $this->assertNotContains('file_usage', Backups::TABLES);
    }

    private function ageTrashEntry(string $path, int $seconds): void
    {
        foreach (glob($this->root.'/'.FileStorage::META.'/ada/trash/*/manifest.json') ?: [] as $file) {
            $manifest = json_decode((string) file_get_contents($file), true);

            if (is_array($manifest) && ($manifest['path'] ?? null) === $path) {
                $manifest['deleted_at'] -= $seconds;
                file_put_contents($file, json_encode($manifest));
            }
        }
    }

    /**
     * @return array{bytes: int, files: int, trash_bytes: int}
     */
    private function row(): array
    {
        $row = DB::table('file_usage')->where('user_id', $this->ada->getKey())->first();

        return ['bytes' => (int) ($row->bytes ?? -1), 'files' => (int) ($row->files ?? -1), 'trash_bytes' => (int) ($row->trash_bytes ?? -1)];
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

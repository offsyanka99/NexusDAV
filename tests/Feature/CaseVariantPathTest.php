<?php

namespace Tests\Feature;

use App\Models\PushSubscription;
use App\Models\User;
use App\Services\Dav\DavDataCleaner;
use App\Services\Dav\PropertyStorageBackend;
use App\Services\Push\PushSubscriptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A path delete takes the path and what is below it, never a path that
 * differs only in case (SQLite's LIKE ignores ASCII case).
 */
class CaseVariantPathTest extends TestCase
{
    use RefreshDatabase;

    private User $ada;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ada = User::factory()->create(['username' => 'ada']);
    }

    public function test_deleting_a_path_keeps_the_data_of_a_case_variant(): void
    {
        $this->seedPaths();

        app(DavDataCleaner::class)->deletePath('files/ada/docs');

        $this->assertSame(['files/ada/Docs/x.txt'], DB::table('propertystorage')->pluck('path')->all());
        $this->assertSame(['files/ada/Docs/x.txt'], DB::table('locks')->pluck('uri')->all());
        $this->assertSame(['files/ada/Docs/sub'], PushSubscription::query()->pluck('path')->all());
    }

    public function test_property_delete_and_push_retire_keep_a_case_variant(): void
    {
        $this->seedPaths();

        (new PropertyStorageBackend(DB::connection()->getPdo()))->delete('files/ada/docs');
        $this->assertSame(['files/ada/Docs/x.txt'], DB::table('propertystorage')->pluck('path')->all());

        $retired = app(PushSubscriptions::class)->retirePath('files/ada/docs');
        $this->assertCount(1, $retired);
        $this->assertSame(['files/ada/Docs/sub'], PushSubscription::query()->whereNull('removed_at')->pluck('path')->all());
    }

    private function seedPaths(): void
    {
        foreach (['files/ada/docs/x.txt', 'files/ada/Docs/x.txt'] as $path) {
            DB::table('propertystorage')->insert(['path' => $path, 'name' => '{urn:test}color', 'valuetype' => 1, 'value' => 'red']);
            DB::table('locks')->insert(['owner' => 'ada', 'timeout' => 3600, 'created' => time(), 'token' => md5($path), 'scope' => 1, 'depth' => 0, 'uri' => $path]);
        }

        foreach (['files/ada/docs/sub', 'files/ada/Docs/sub'] as $path) {
            PushSubscription::query()->create([
                'registration' => substr(bin2hex(random_bytes(16)), 0, 32),
                'user_id' => $this->ada->getKey(),
                'scope' => hash('sha256', $path),
                'path' => $path,
                'topic' => substr(bin2hex(random_bytes(11)), 0, 22),
                'push_resource' => 'https://push.example.net/up',
                'public_key' => 'BPublicKey',
                'auth_secret' => 'secret',
                'content_update_depth' => '1',
                'expires_at' => now()->addDays(3),
            ]);
        }
    }
}

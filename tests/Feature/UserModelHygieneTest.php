<?php

namespace Tests\Feature;

use App\Filament\Resources\Users\Pages\EditUser;
use App\Models\User;
use App\Services\UserService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * PR 127: the two-factor secrets never leave the model, the admin, active
 * and quota fields are set only by UserService, and a deleted user's
 * sessions go with them.
 */
class UserModelHygieneTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_two_factor_secrets_are_not_in_to_array(): void
    {
        $ada = User::factory()->create(['username' => 'ada']);
        $ada->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
        $ada->saveAppAuthenticationRecoveryCodes(['hashed-code']);

        $array = $ada->fresh()?->toArray() ?? [];

        $this->assertSame('ada', $array['username']);
        $this->assertArrayNotHasKey('app_authentication_secret', $array);
        $this->assertArrayNotHasKey('app_authentication_recovery_codes', $array);
        $this->assertArrayNotHasKey('password', $array);
        $this->assertStringNotContainsString('JBSWY3DPEHPK3PXP', (string) $ada->fresh()?->toJson());
    }

    public function test_fill_cannot_set_admin_active_or_quota_but_the_admin_page_can(): void
    {
        $ada = app(UserService::class)->create(['username' => 'ada', 'display_name' => 'Ada', 'email' => 'ada@example.com']);

        $ada->fill(['is_admin' => true, 'is_active' => false, 'quota_bytes' => 1, 'display_name' => 'Ada L.'])->save();

        $fresh = $ada->fresh();
        $this->assertNotNull($fresh);
        $this->assertSame('Ada L.', $fresh->display_name);
        $this->assertFalse((bool) $fresh->is_admin);
        $this->assertTrue((bool) $fresh->is_active);
        $this->assertNull($fresh->quota_bytes);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['is_admin' => true]));

        Livewire::test(EditUser::class, ['record' => $ada->getKey()])
            ->fillForm(['is_admin' => true, 'password' => 'correct-horse-battery', 'password_confirmation' => 'correct-horse-battery', 'quota_bytes' => '2'])
            ->call('save')
            ->assertHasNoFormErrors();

        $promoted = $ada->fresh();
        $this->assertNotNull($promoted);
        $this->assertTrue((bool) $promoted->is_admin);
        $this->assertSame(2147483648, $promoted->quota_bytes);
    }

    public function test_deleting_a_user_removes_their_sessions(): void
    {
        config(['session.driver' => 'database']);
        $users = app(UserService::class);
        $ada = $users->create(['username' => 'ada', 'display_name' => 'Ada', 'email' => 'ada@example.com']);
        $bob = $users->create(['username' => 'bob', 'display_name' => 'Bob', 'email' => 'bob@example.com']);

        foreach ([['ada-phone', $ada], ['ada-laptop', $ada], ['bob-laptop', $bob]] as [$id, $user]) {
            DB::table('sessions')->insert(['id' => $id, 'user_id' => $user->getKey(), 'ip_address' => null, 'user_agent' => null, 'payload' => '', 'last_activity' => time()]);
        }

        $users->delete($ada);

        $this->assertSame(['bob-laptop'], DB::table('sessions')->pluck('id')->all());
    }
}

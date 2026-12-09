<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Mail\MailLimits;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * PR 135: the shared helpers for mail limits and principal URIs.
 */
class MailLimitsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_limit_allows_its_messages_per_hour_and_counts_the_rest(): void
    {
        $this->assertTrue(MailLimits::allow('share', '7', 2));
        $this->assertTrue(MailLimits::allow('share', '7', 2));
        $this->assertSame(0, MailLimits::over('share', '7', 2));

        $this->assertFalse(MailLimits::allow('share', '7', 2));
        $this->assertFalse(MailLimits::allow('share', '7', 2));
        $this->assertSame(2, MailLimits::over('share', '7', 2));

        // Each kind and each user has its own count, under the key used before PR 135.
        $this->assertTrue(MailLimits::allow('reminder', '7', 2));
        $this->assertTrue(MailLimits::allow('share', '8', 2));
        $this->assertSame(4, RateLimiter::attempts('nexusdav-share-mail:7'));

        $this->travel(61)->minutes();
        $this->assertTrue(MailLimits::allow('share', '7', 2));
    }

    public function test_for_principal_finds_the_user_of_a_principal_uri(): void
    {
        $ada = User::factory()->create(['username' => 'ada']);

        $this->assertTrue($ada->is(User::forPrincipal('principals/ada')));
        $this->assertNull(User::forPrincipal('principals/nobody'));
        $this->assertNull(User::forPrincipal('ada'));
        $this->assertNull(User::forPrincipal('principals/'));
    }
}

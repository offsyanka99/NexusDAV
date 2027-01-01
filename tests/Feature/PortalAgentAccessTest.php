<?php

namespace Tests\Feature;

use App\Filament\Portal\AgentAccess;
use App\Filament\Portal\AppPasswords;
use App\Models\AppPassword;
use App\Models\User;
use App\Services\AppPasswordService;
use App\Services\SettingsService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The portal's AI agents page: agent tokens for /mcp, shown once, listed
 * apart from the DAV app passwords, and only while the setting is on.
 */
class PortalAgentAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $ada;

    protected function setUp(): void
    {
        parent::setUp();

        config(['nexusdav.env_set' => [], 'app.url' => 'https://dav.example.org']);
        app(SettingsService::class)->save(['portal' => true, 'ai_agents' => true]);
        Filament::setCurrentPanel(Filament::getPanel('portal'));

        $this->ada = User::factory()->create(['username' => 'ada', 'password' => 'old-password-1234']);
        $this->actingAs($this->ada);
    }

    public function test_the_page_and_its_menu_item_are_there_only_while_the_setting_is_on(): void
    {
        $this->get('/')->assertOk()->assertSee('/ai-agents', false);
        $this->get('/ai-agents')->assertOk()->assertSee('Create agent token')->assertSee('https://dav.example.org/mcp');

        app(SettingsService::class)->save(['ai_agents' => false]);

        $this->get('/')->assertOk()->assertDontSee('/ai-agents', false);
        $this->get('/ai-agents')->assertNotFound();
    }

    public function test_a_token_needs_the_current_password_is_shown_once_with_the_client_configuration_and_works_until_revoked(): void
    {
        Livewire::test(AgentAccess::class)
            ->callTableAction('generate', data: ['current_password' => 'wrong-password', 'name' => 'Claude'])
            ->assertHasTableActionErrors(['current_password']);
        $this->assertSame(0, AppPassword::query()->count());

        $component = Livewire::test(AgentAccess::class)
            ->callTableAction('generate', data: ['current_password' => 'old-password-1234', 'name' => 'Claude'])
            ->assertHasNoTableActionErrors()
            ->assertMountedActionModalSee('Agent token created')
            ->assertMountedActionModalSee('https://dav.example.org/mcp');

        $token = $component->instance()->mountedActions[0]['arguments']['token'] ?? null;
        $this->assertIsString($token);
        $component->assertMountedActionModalSee($token);

        $component->call('unmountAction');
        $this->assertStringNotContainsString($token, (string) json_encode($component->snapshot));

        $password = AppPassword::query()->where('user_id', $this->ada->getKey())->sole();
        $this->assertSame(AppPassword::KIND_AGENT, $password->kind);
        // Read only unless the user chooses more.
        $this->assertTrue((bool) $password->read_only);

        $this->mcp($token)->assertOk();

        // Agent tokens and app passwords are listed apart.
        $device = app(AppPasswordService::class)->issue($this->ada, 'Phone')['app_password'];
        Livewire::test(AgentAccess::class)->assertCanSeeTableRecords([$password])->assertCanNotSeeTableRecords([$device]);
        Livewire::test(AppPasswords::class)->assertCanSeeTableRecords([$device])->assertCanNotSeeTableRecords([$password]);

        Livewire::test(AgentAccess::class)->callTableAction('revoke', $password)->assertNotified('App password revoked');
        $this->mcp($token)->assertUnauthorized();
    }

    public function test_the_configuration_names_the_endpoint_and_the_bearer_token(): void
    {
        $configuration = json_decode(AgentAccess::configuration('abc.def'), true);

        $this->assertSame([
            'type' => 'http',
            'url' => 'https://dav.example.org/mcp',
            'headers' => ['Authorization' => 'Bearer abc.def'],
        ], $configuration['mcpServers']['nexusdav']);
    }

    private function mcp(string $token): TestResponse
    {
        return $this->call('POST', '/mcp', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], '{"jsonrpc":"2.0","id":1,"method":"ping"}');
    }
}

<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureTwoFactor;
use App\Livewire\Pages\Fail2banPage;
use App\Livewire\Pages\UpdatesPage;
use App\Models\Client;
use App\Models\Setting;
use App\Models\User;
use App\Services\Agent\AgentClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class SecurityUpdatesTest extends TestCase
{
    use RefreshDatabase;

    private MockInterface $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agent = Mockery::mock(AgentClient::class);
        $this->agent->shouldReceive('call')->andReturn([])->byDefault();
        $this->app->instance(AgentClient::class, $this->agent);
    }

    public function test_required_two_factor_sends_a_client_to_set_it_up_first(): void
    {
        Setting::put(EnsureTwoFactor::SETTING, 'clients');
        $client = Client::factory()->create();
        $this->actingAs(User::factory()->forClient($client)->create());

        $this->get('/sites')->assertRedirect(route('wire.users.profile'));
        $this->get(route('wire.users.profile'))->assertOk();
    }

    public function test_it_lets_in_who_has_it_and_whom_it_does_not_concern(): void
    {
        Setting::put(EnsureTwoFactor::SETTING, 'clients');
        $this->actingAs(User::factory()->create());
        $this->get('/sites')->assertOk(); // the administrator, policy "clients"

        $client = Client::factory()->create();
        $user = User::factory()->forClient($client)->create();
        $user->forceFill(['two_factor_secret' => encrypt('x'), 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user)->get('/sites')->assertOk();

        Setting::put(EnsureTwoFactor::SETTING, 'all');
        $this->actingAs(User::factory()->create())->get('/sites')->assertRedirect(route('wire.users.profile'));
    }

    public function test_the_updates_page_lists_packages_only(): void
    {
        $this->actingAs(User::factory()->create());
        $this->agent->shouldReceive('call')->with('sys.updates', [])->andReturn([
            'packages' => [['name' => 'libssl3t64', 'from' => '3.5.1-1', 'to' => '3.5.1-1+deb13u1', 'security' => true]],
            'reboot_required' => true, 'auto_security' => false,
        ]);
        $this->agent->shouldNotReceive('call')->with('fail2ban.status');

        Livewire::test(UpdatesPage::class)
            ->assertSee('libssl3t64')->assertSee('bezpečnostní')->assertSee('Server potřebuje restart')->assertDontSee('fail2ban');
    }

    public function test_chosen_packages_update_in_the_background(): void
    {
        $this->actingAs(User::factory()->create());
        $this->agent->shouldReceive('call')->with('sys.updates', Mockery::any())->andReturn([
            'packages' => [
                ['name' => 'curl', 'from' => '8.14.1-2', 'to' => '8.14.1-2+deb13u2', 'security' => false],
                ['name' => 'libssl3t64', 'from' => '3.5.1-1', 'to' => '3.5.1-1+deb13u1', 'security' => true],
            ],
            'reboot_required' => false, 'auto_security' => false,
        ]);
        // Only names from the list of updates reach the agent.
        $run = null;
        $this->agent->shouldReceive('call')->once()->with('sys.upgrade', Mockery::on(function (array $p) use (&$run) {
            $run = $p['run'] ?? null;

            return ($p['packages'] ?? null) === ['curl'] && is_string($run) && preg_match('/^[0-9a-f]{16}$/', $run) === 1;
        }))->andReturn(['job_id' => 'j1']);
        $this->agent->shouldReceive('call')->with('job.status', ['id' => 'j1'])->andReturn(['status' => 'running'], ['status' => 'done']);
        // apt's output, as the agent reads it from the journal of the run.
        $this->agent->shouldReceive('call')->with('sys.upgrade_log', Mockery::on(function (array $p) use (&$run) {
            return $p['run'] === $run;
        }))
            ->andReturn(['log' => ["\e[1mReading package lists...\e[0m", 'Unpacking curl (8.14.1-2+deb13u2) ...']]);

        $page = Livewire::test(UpdatesPage::class)
            ->set('selected', ['curl', 'nginx; rm'])->call('upgradeSelected')
            ->assertSee('běží na pozadí')->assertSet('upgradingNames', ['curl'])
            ->assertSeeHtml('wire:poll.2s="pollSysLog"')
            ->call('upgradeOne', 'libssl3t64')->assertNotified(); // one upgrade at a time

        // New output goes to the browser as an event, once, without colours.
        $page->call('pollSysLog')->assertDispatched('sys-upgrade-log', content: "Reading package lists...\nUnpacking curl (8.14.1-2+deb13u2) ...", reset: true, keep: true);
        $page->call('pollSysLog')->assertNotDispatched('sys-upgrade-log');

        $page->call('pollBackgroundJobs')->assertSee('běží na pozadí')
            ->call('pollBackgroundJobs')->assertDontSee('běží na pozadí')->assertSet('selected', [])->assertSet('upgradingNames', [])
            ->assertSee('Výstup poslední aktualizace')->assertSee('Unpacking curl');
    }

    public function test_the_panel_upgrade_status_carries_its_log(): void
    {
        $this->actingAs(User::factory()->create());
        $this->agent->shouldReceive('call')->with('panel.upgrade_status')
            ->andReturn(['state' => 'running', 'version' => '1.27.0', 'log' => ["\e[32m==> Downloading\e[0m", '###### 42.0%', 'Installing the panel']]);

        $this->getJson(route('updates.upgrade-status'))->assertOk()
            ->assertJson(['state' => 'running', 'version' => '1.27.0', 'log' => ['==> Downloading', 'Installing the panel']]);

        $client = Client::factory()->create();
        $this->actingAs(User::factory()->forClient($client)->create())->getJson(route('updates.upgrade-status'))->assertForbidden();
    }

    public function test_the_switch_of_automatic_updates_turns_while_it_runs(): void
    {
        Queue::fake();
        $this->actingAs(User::factory()->create());
        $this->agent->shouldReceive('call')->with('sys.updates', Mockery::any())->andReturn(['packages' => [], 'auto_security' => false]);

        // Idle: the arrow only while the click's request runs.
        $page = Livewire::test(UpdatesPage::class);
        $button = $this->switchButton($page->html());
        $this->assertStringContainsString('wire:loading.inline-flex', $button);
        $this->assertDoesNotMatchRegularExpression('/\\sdisabled[\\s>]/', $button);

        // Running in the background: turning and disabled until it ends.
        $page->call('toggleAuto');
        $button = $this->switchButton($page->html());
        $this->assertStringNotContainsString('wire:loading.inline-flex', $button);
        $this->assertStringContainsString('animate-spin', $button);
        $this->assertMatchesRegularExpression('/\\sdisabled[\\s>]/', $button);
    }

    /** The markup of the button switching automatic security updates. */
    private function switchButton(string $html): string
    {
        $this->assertSame(1, preg_match('/<button[^>]*wire:click="toggleAuto".*?<\/button>/s', $html, $m));

        return $m[0];
    }

    public function test_the_fail2ban_page_lists_and_unbans_an_address(): void
    {
        $this->actingAs(User::factory()->create());
        $this->agent->shouldReceive('call')->with('fail2ban.status')->andReturn(['jails' => ['sshd' => ['203.0.113.5']]]);
        $this->agent->shouldReceive('call')->once()->with('fail2ban.unban', ['ip' => '203.0.113.5'])->andReturn([]);

        Livewire::test(Fail2banPage::class)
            ->assertSee('203.0.113.5')->assertSee('sshd')
            ->call('unban', '203.0.113.5')
            ->assertNotified();
    }

    public function test_clients_cannot_open_the_updates_page(): void
    {
        $this->actingAs(User::factory()->forClient(Client::factory()->create())->create());

        $this->get('/updates')->assertForbidden();
        $this->get('/fail2ban')->assertForbidden();
    }
}

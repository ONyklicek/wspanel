<?php

namespace Tests\Feature;

use App\Actions\Clients\ManageClients;
use App\Actions\Sites\ManagePhpProcesses;
use App\Models\Client;
use App\Models\Package;
use App\Models\ServerMetric;
use App\Models\Site;
use App\Models\User;
use App\Services\Agent\AgentClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Mockery\MockInterface;
use Tests\Concerns\RunsWireActions;
use Tests\TestCase;

class SitePhpProcessesTest extends TestCase
{
    use RefreshDatabase;
    use RunsWireActions;

    private MockInterface $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agent = Mockery::mock(AgentClient::class);
        $this->agent->shouldReceive('call')->andReturn([])->byDefault();
        $this->app->instance(AgentClient::class, $this->agent);
    }

    private function site(?Client $owner = null, string $domain = 'shop.example.com', string $mode = 'classic'): Site
    {
        return Site::acrossClients()->create(['domain' => $domain, 'mode' => $mode, 'framework' => 'laravel', 'php_version' => '8.4', 'status' => 'active', 'enabled' => true, 'client_id' => $owner?->id]);
    }

    private function expectLimit(int $children, string $domain = 'shop.example.com'): void
    {
        $this->agent->shouldReceive('call')->once()->with('site.limits', ['domain' => $domain, 'fpm_children' => $children])->andReturn([]);
    }

    public function test_an_administrator_sets_a_sites_processes_and_takes_them_back(): void
    {
        $this->actingAs(User::factory()->create());
        $site = $this->site();

        $this->expectLimit(25);
        $this->siteSetting($site, 'phpProcesses', ['processes' => '25'])->assertHasNoErrors()->assertNotified('shop.example.com: nejvýš 25 PHP procesů');
        $this->assertSame(25, $site->fresh()->fpm_children);

        $this->siteSetting($site, 'phpProcesses', ['processes' => '201'])->assertHasErrors();
        $this->siteSetting($site, 'phpProcesses', ['processes' => '0'])->assertHasErrors();
        $this->assertSame(25, $site->fresh()->fpm_children);

        $this->expectLimit(0);
        $this->siteSetting($site, 'phpProcesses', ['processes' => ''])->assertHasNoErrors();
        $this->assertNull($site->fresh()->fpm_children);
    }

    public function test_a_client_stays_within_the_package_which_caps_the_site_when_it_shrinks(): void
    {
        $package = Package::factory()->create(['fpm_children' => 8]);
        $client = Client::factory()->for($package)->create(['linux_group' => 'wsc_1']);
        $site = $this->site($client);
        $this->actingAs(User::factory()->forClient($client)->create());

        $this->siteSetting($site, 'phpProcesses', ['processes' => '9'])->assertHasErrors();
        $this->expectLimit(6);
        $this->siteSetting($site, 'phpProcesses', ['processes' => '6'])->assertHasNoErrors();

        $package->update(['fpm_children' => 4]);
        $this->expectLimit(4);
        $this->actingAs(User::factory()->create());
        app(ManageClients::class)->applyToServer($client->fresh());
        $this->assertSame(6, $site->fresh()->fpm_children, 'its own number comes back with a larger package');
    }

    public function test_only_a_classic_site_has_them(): void
    {
        $this->actingAs(User::factory()->create());
        $site = $this->site(mode: 'worker');
        $this->agent->shouldNotReceive('call')->with('site.limits', Mockery::any());

        $this->expectExceptionMessage('Classic');
        app(ManagePhpProcesses::class)->set($site, 5);
    }

    public function test_the_administrator_is_warned_when_they_would_not_fit_the_memory(): void
    {
        $this->actingAs(User::factory()->create());
        $site = $this->site();
        $this->site(domain: 'other.example.com');
        $this->assertNull(ManagePhpProcesses::warning(), 'no measurement yet');
        ServerMetric::create(['recorded_at' => now(), 'cpu' => 1, 'iowait' => 0, 'load1' => 0, 'mem_used' => 1, 'mem_total' => 2 * 1024 ** 3, 'swap_used' => 0, 'net_rx' => 0, 'net_tx' => 0, 'io_read' => 0, 'io_write' => 0, 'disk_percent' => 1]);
        $this->assertNull(ManagePhpProcesses::warning(), '2 × 10 × 64 MB fit 2 GB');

        $this->expectLimit(40);
        $this->siteSetting($site, 'phpProcesses', ['processes' => '40'])->assertHasNoErrors()->assertNotified('PHP procesy se nemusí vejít do paměti');
        $this->assertSame(['processes' => 50, 'needed_mb' => 3200, 'total_mb' => 2048, 'fits' => false], ManagePhpProcesses::memory());
    }
}

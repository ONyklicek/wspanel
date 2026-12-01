<?php

namespace Tests\Feature;

use App\Actions\Sites\SiteDiagnostics;
use App\Livewire\Sites\SiteDiagnosticsPage;
use App\Models\Client;
use App\Models\Database;
use App\Models\Site;
use App\Models\User;
use App\Services\Agent\AgentClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Mockery;
use Mockery\MockInterface;
use Tests\Concerns\RunsWireActions;
use Tests\TestCase;

/** A site's Diagnostics tab: FPM workers, OPcache, slow requests, Xdebug, slow SQL. */
class SiteDiagnosticsTest extends TestCase
{
    use RefreshDatabase;
    use RunsWireActions;

    private MockInterface $agent;

    /** @return array<string, mixed> */
    private function debugStatus(array $over = []): array
    {
        return $over + [
            'domain' => 'app.example.com', 'php_version' => '8.4', 'slow_after' => 3,
            'pool' => ['since' => 1795000000, 'accepted' => 1200, 'queue' => 0, 'max_queue' => 4, 'idle' => 1, 'active' => 2, 'total' => 3, 'max_active' => 5,
                'max_children' => 5, 'max_children_reached' => 2, 'slow_requests' => 1, 'peak_memory' => 33554432,
                'running' => [['method' => 'GET', 'uri' => '/report', 'ms' => 4200]]],
            'opcache' => ['enabled' => true, 'memory_used' => 120 << 20, 'memory_free' => 2 << 20, 'memory_wasted' => 6 << 20, 'scripts' => 9000, 'max_scripts' => 10000,
                'hits' => 50000, 'misses' => 100, 'hit_rate' => 99.8, 'oom_restarts' => 1, 'hash_restarts' => 0, 'jit' => false],
            'slow' => [['time' => '01-Dec-2026 08:07:00', 'script' => '~/current/public/index.php', 'trace' => ['curl_exec() ~/current/vendor/guzzle/Handler.php:40', 'fetchRates() ~/current/app/Services/Rates.php:17']]],
            'slow_groups' => [['place' => 'fetchRates() ~/current/app/Services/Rates.php:17', 'count' => 2, 'last' => '01-Dec-2026 08:07:00', 'script' => '~/current/public/index.php']],
            'xdebug' => ['installed' => true, 'on' => false, 'socket' => '/srv/sites/app.example.com/tmp/xdebug.sock', 'user' => 'app_example_com'],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->agent = Mockery::mock(AgentClient::class);
        $this->agent->shouldReceive('call')->andReturn([])->byDefault();
        $this->agent->shouldReceive('call')->with('site.debug', Mockery::any())->andReturn($this->debugStatus())->byDefault();
        $this->agent->shouldReceive('call')->with('db.slowlog')->andReturn(['mariadb' => 500])->byDefault();
        $this->agent->shouldReceive('call')->with('db.slow_queries', Mockery::any())->andReturn(['engine' => 'mariadb', 'name' => 'shop', 'ms' => 500, 'count' => 3,
            'groups' => [['query' => 'SELECT * FROM orders WHERE id = ?', 'example' => 'SELECT * FROM orders WHERE id = 5', 'count' => 3, 'total_ms' => 4500, 'avg_ms' => 1500, 'max_ms' => 2000, 'rows' => 30, 'last' => 1795000000]]])->byDefault();
        $this->app->instance(AgentClient::class, $this->agent);
    }

    private function site(?Client $owner = null, string $mode = 'classic'): Site
    {
        return Site::acrossClients()->create(['domain' => 'app.example.com', 'mode' => $mode, 'framework' => 'laravel', 'php_version' => '8.4', 'status' => 'active', 'client_id' => $owner?->id]);
    }

    public function test_the_tab_shows_workers_opcache_slow_requests_and_queries_with_advice(): void
    {
        $site = $this->site();
        Database::create(['engine' => 'mariadb', 'name' => 'shop', 'site_id' => $site->id]);
        $this->actingAs(User::factory()->create());

        $this->get('/sites/'.$site->id.'/diagnostics')->assertOk()
            ->assertSee('PHP-FPM workery')->assertSee('GET /report')
            ->assertSee('Workerů bylo 2× všech 5 najednou', false)
            ->assertSee('OPcache je plná')
            ->assertSee('fetchRates() ~/current/app/Services/Rates.php:17')
            ->assertSee('SELECT * FROM orders WHERE id = ?');
    }

    public function test_a_worker_site_is_told_diagnostics_are_for_classic_sites(): void
    {
        $site = $this->site(mode: 'worker');
        $this->agent->shouldNotReceive('call')->with('site.debug', Mockery::any());
        $this->actingAs(User::factory()->create());

        $this->get('/sites/'.$site->id.'/diagnostics')->assertOk()->assertSee('Jen pro weby v režimu Classic');
    }

    public function test_slow_requests_are_switched_on(): void
    {
        $site = $this->site();
        $this->actingAs(User::factory()->create());
        $this->agent->shouldReceive('call')->once()->with('site.debug_set', ['domain' => 'app.example.com', 'slow_after' => 5])->andReturn([]);

        $this->pageAction(Livewire::test(SiteDiagnosticsPage::class, ['record' => $site->id]), 'slowAfter', ['seconds' => '5'])
            ->assertHasNoErrors()->assertNotified('Pomalé požadavky se zaznamenávají');
    }

    public function test_xdebug_runs_for_a_while_and_then_switches_off(): void
    {
        $site = $this->site();
        $this->actingAs(User::factory()->create());
        $this->agent->shouldReceive('call')->once()->with('site.debug_set', ['domain' => 'app.example.com', 'xdebug_minutes' => 60])->andReturn(['xdebug_until' => 1, 'xdebug_trigger' => 'abc']);

        $this->pageAction(Livewire::test(SiteDiagnosticsPage::class, ['record' => $site->id]), 'xdebugOn', ['minutes' => '60'])->assertHasNoErrors();
        $this->assertTrue($site->fresh()->xdebug_until->between(now()->addMinutes(59), now()->addMinutes(61)));

        $this->assertSame(0, app(SiteDiagnostics::class)->expire(), 'not yet');
        $this->travel(61)->minutes();
        $this->agent->shouldReceive('call')->once()->with('site.debug_set', ['domain' => 'app.example.com', 'xdebug_minutes' => 0])->andReturn([]);
        $this->assertSame(1, app(SiteDiagnostics::class)->expire());
        $this->assertNull($site->fresh()->xdebug_until);
    }

    public function test_the_xdebug_steps_name_the_sites_socket_and_trigger(): void
    {
        $site = $this->site();
        $this->agent->shouldReceive('call')->with('site.debug', Mockery::any())->andReturn($this->debugStatus(['xdebug' => [
            'installed' => true, 'on' => true, 'until' => now()->addHour()->timestamp, 'trigger' => 'f00dfeed', 'socket' => '/srv/sites/app.example.com/tmp/xdebug.sock', 'user' => 'app_example_com']]));
        $this->actingAs(User::factory()->create());

        $this->get('/sites/'.$site->id.'/diagnostics')->assertOk()
            ->assertSee('ssh -N -R /srv/sites/app.example.com/tmp/xdebug.sock:localhost:9003 app_example_com@', false)
            ->assertSee('XDEBUG_TRIGGER=f00dfeed');
    }

    public function test_only_an_administrator_sets_the_servers_sql_threshold(): void
    {
        $client = Client::factory()->create();
        $site = $this->site($client);
        $this->agent->shouldNotReceive('call')->with('db.slowlog_set', Mockery::any());
        $this->actingAs(User::factory()->forClient($client)->create());

        $this->pageAction(Livewire::test(SiteDiagnosticsPage::class, ['record' => $site->id]), 'sqlThreshold', ['mariadb' => '1000']);
        $this->get('/sites/'.$site->id.'/diagnostics')->assertOk()->assertDontSee('Pomalé SQL</', false);
    }

    public function test_an_administrator_sets_the_sql_threshold(): void
    {
        $site = $this->site();
        $this->actingAs(User::factory()->create());
        $this->agent->shouldReceive('call')->once()->with('db.slowlog_set', ['engine' => 'mariadb', 'ms' => 1000])->andReturn([]);

        $this->pageAction(Livewire::test(SiteDiagnosticsPage::class, ['record' => $site->id]), 'sqlThreshold', ['mariadb' => '1000'])->assertHasNoErrors();
    }

    public function test_another_clients_site_is_not_found(): void
    {
        [$alice, $bob] = Client::factory()->count(2)->create();
        $other = $this->site($bob);
        $this->actingAs(User::factory()->forClient($alice)->create());

        $this->get('/sites/'.$other->id.'/diagnostics')->assertNotFound();
    }
}

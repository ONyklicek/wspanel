<?php

namespace Tests\Feature;

use App\Actions\Server\ManageMirror;
use App\Actions\Sites\CreateSite;
use App\Enums\DeviceAbility;
use App\Enums\DnsProvider;
use App\Enums\UserRole;
use App\Livewire\Pages\MirrorPage;
use App\Livewire\StandbyBanner;
use App\Models\AlertState;
use App\Models\Client;
use App\Models\DnsZone;
use App\Models\GameServer;
use App\Models\MobileDevice;
use App\Models\NotificationLog;
use App\Models\Setting;
use App\Models\Site;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Mobile\ServerIdentity;
use App\Services\Notify\Alerts;
use App\Services\Notify\Heartbeat;
use App\Services\Notify\MonitoringExport;
use App\Support\Features;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Mockery;
use Mockery\MockInterface;
use Tests\Concerns\RunsWireActions;
use Tests\TestCase;

class MirrorTest extends TestCase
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
        $this->actingAs(User::factory()->create());
    }

    /** @param  array<string, mixed>  $extra */
    private function state(string $role, array $extra = []): void
    {
        $this->agent->shouldReceive('call')->with('mirror.status')->andReturn(array_replace_recursive([
            'role' => $role, 'node_id' => 'node-aaaaaaaaaaaa', 'name' => 'srv1', 'epoch' => 3, 'port' => 7443,
            'address' => '192.168.1.10', 'lan_address' => '192.168.1.10', 'public_ipv4' => '', 'witness' => ['192.168.1.1'],
            'auto_failover' => true, 'failover_after' => 60, 'sync_every' => 60, 'since' => now()->subHour()->toIso8601String(),
            'peer' => $role === '' ? null : ['node_id' => 'node-bbbbbbbbbbbb', 'name' => 'win', 'address' => '192.168.1.20', 'port' => 7443],
            'version' => '1.11.0',
            'status' => ['peer_up' => true, 'peer' => ['role' => $role === 'standby' ? 'primary' : 'standby', 'version' => '1.11.0', 'sites' => 4], 'layers' => [], 'events' => [], 'witness' => ['192.168.1.1' => true]],
        ], $extra))->byDefault();
    }

    public function test_a_server_outside_a_mirror_offers_both_roles(): void
    {
        $this->state('');

        $this->get('/mirror')->assertOk()->assertSee('Jak zrcadlo funguje')->assertSee('mimo zrcadlo')
            // What comes after the two buttons, and where the guide is.
            ->assertSee('Zrcadlo zatím není nastavené')->assertSee('Plovoucí IP a Windows DNS')
            ->assertSee('doc=high-availability%2Fmirror-setup', false)
            ->assertDontSee('#kde-se-co-nastavuje', false);
    }

    public function test_a_server_in_a_mirror_points_to_where_things_are_set(): void
    {
        $this->state('primary');

        $this->get('/mirror')->assertOk()->assertDontSee('Zrcadlo zatím není nastavené')
            ->assertSee('doc=high-availability%2Fmirror#kde-se-co-nastavuje', false);
    }

    public function test_setting_up_the_primary_shows_the_pairing_code(): void
    {
        $this->state('');
        $this->agent->shouldReceive('call')->once()
            ->with('mirror.init', ['address' => '192.168.1.10', 'peer_address' => '192.168.1.20', 'port' => 7443])
            ->andReturn(['code' => 'WSPM1-ABC-DEF', 'expires' => now()->addHour()->toIso8601String()]);

        $this->pageAction(Livewire::test(MirrorPage::class), 'init', ['address' => '192.168.1.10', 'peer_address' => '192.168.1.20'])
            ->assertHasNoErrors()->assertNotified('Párovací kód');
    }

    public function test_the_primary_gets_its_floating_ip_with_the_mirror(): void
    {
        $this->state('');
        $this->agent->shouldReceive('call')->with('mirror.interfaces')->andReturn([['name' => 'eth0', 'addresses' => ['192.168.1.10/24']]]);
        $this->agent->shouldReceive('call')->once()
            ->with('mirror.init', ['address' => '192.168.1.10', 'peer_address' => '192.168.1.20', 'port' => 7443, 'vip' => '192.168.1.30', 'vip_interface' => 'eth0'])
            ->andReturn(['code' => 'WSPM1-ABC-DEF', 'expires' => now()->addHour()->toIso8601String(), 'warning' => 'the floating IP 192.168.1.30 is not set (busy)']);

        $this->pageAction(Livewire::test(MirrorPage::class), 'init', ['address' => '192.168.1.10', 'peer_address' => '192.168.1.20', 'vip' => '192.168.1.30', 'vip_interface' => 'eth0'])
            ->assertHasNoErrors()->assertNotified('Párovací kód')->assertNotified('Plovoucí IP není nastavená');
    }

    public function test_the_floating_ip_at_the_init_needs_an_ipv4_address(): void
    {
        $this->state('');
        $this->agent->shouldNotReceive('call')->with('mirror.init', Mockery::any());

        $this->pageAction(Livewire::test(MirrorPage::class), 'init', ['address' => '192.168.1.10', 'peer_address' => '192.168.1.20', 'vip' => 'fe80::1'])
            ->assertHasErrors();
    }

    public function test_joining_says_the_floating_ip_came_along(): void
    {
        $this->agent->shouldReceive('call')->once()
            ->with('mirror.join', ['primary' => '192.168.1.10', 'code' => 'WSPM1-ABC-DEF', 'address' => '192.168.1.20', 'vip_interface' => 'eth1'])
            ->andReturn(['role' => 'standby', 'vip' => '192.168.1.30']);

        $out = app(ManageMirror::class)->joinQueued(['primary' => '192.168.1.10', 'code' => 'WSPM1-ABC-DEF', 'address' => '192.168.1.20', 'vip_interface' => 'eth1', 'lan_address' => '']);

        $this->assertStringContainsString('192.168.1.30', $out['body']);
    }

    public function test_joining_needs_a_well_formed_code(): void
    {
        $this->state('');
        $this->agent->shouldNotReceive('call')->with('mirror.join', Mockery::any());

        $this->pageAction(Livewire::test(MirrorPage::class), 'join', ['primary' => '192.168.1.10', 'code' => 'nonsense', 'address' => '192.168.1.20'])
            ->assertHasErrors();
    }

    public function test_promotion_needs_the_node_id_typed(): void
    {
        $this->state('standby');
        $this->agent->shouldNotReceive('call')->with('mirror.promote', Mockery::any());

        $this->pageAction(Livewire::test(MirrorPage::class), 'promote', ['confirm' => 'node-bbbbbbbbbbbb'])->assertHasErrors();
    }

    public function test_promotion_runs_in_the_background(): void
    {
        $this->state('standby');
        $this->agent->shouldReceive('call')->once()->with('mirror.promote', ['confirm' => 'node-aaaaaaaaaaaa'])->andReturn(['job_id' => 'abcdef0123456789']);
        $this->agent->shouldReceive('call')->with('job.status', Mockery::any())->andReturn(['status' => 'running']);

        $this->pageAction(Livewire::test(MirrorPage::class), 'promote', ['confirm' => 'node-aaaaaaaaaaaa'])
            ->assertHasNoErrors()->assertDispatched('agent-task-started');
    }

    /** @return array<string, mixed> */
    private function seeding(): array
    {
        return ['ready' => false, 'blocks' => [['code' => 'seed', 'engine' => 'mariadb', 'since' => now()->subMinutes(5)->toIso8601String(), 'bytes' => 3 * 1024 ** 3]]];
    }

    public function test_the_primary_offers_the_switchover_once_the_standby_is_ready(): void
    {
        $this->state('primary', ['status' => ['peer' => ['readiness' => $this->seeding()]]]);
        Livewire::test(MirrorPage::class)->assertSee('zatím nejde')->assertSee('MariaDB se plní z primáru: zkopírováno 3,0 GB')
            ->assertDontSee('Plánované přepnutí');

        $this->state('primary', ['status' => ['peer' => ['readiness' => ['ready' => true, 'blocks' => []]]]]);
        Livewire::test(MirrorPage::class)->assertSee('připraveno')->assertSee('Plánované přepnutí');

        // A standby of an older version does not say: offered, it refuses itself.
        $this->state('primary');
        Livewire::test(MirrorPage::class)->assertSee('neznámé')->assertSee('Plánované přepnutí');
    }

    public function test_a_standby_that_is_not_ready_is_promoted_only_without_the_primary(): void
    {
        $this->state('standby', ['readiness' => $this->seeding(), 'unseeded' => ['mariadb']]);
        Livewire::test(MirrorPage::class)->assertSee('MariaDB se plní z primáru')->assertDontSee('Povýšit na primár');

        $this->state('standby', ['readiness' => $this->seeding(), 'unseeded' => ['mariadb'], 'status' => ['peer_up' => false]]);
        Livewire::test(MirrorPage::class)->assertSee('Povýšit na primár');
    }

    public function test_a_copy_that_is_not_in_order_holds_the_switchover_back(): void
    {
        $this->state('primary', ['status' => ['peer' => ['readiness' => ['ready' => false, 'blocks' => [
            ['code' => 'copy', 'error' => 'dumps: mongodb/shop: the dump is not complete'],
            ['code' => 'copy', 'error' => 'mariadb: 45 s behind the primary'],
        ]]]]]);

        Livewire::test(MirrorPage::class)->assertSee('MongoDB a vyhrazené DB (výpisy): mongodb/shop')->assertSee('MariaDB (replikace): 45 s za primárem')
            ->assertDontSee('Plánované přepnutí');
    }

    public function test_replication_of_mongodb_and_dedicated_servers_is_named(): void
    {
        $this->state('standby', ['readiness' => ['ready' => false, 'blocks' => [
            ['code' => 'seed', 'engine' => 'mongodb', 'since' => now()->subMinute()->toIso8601String()],
            ['code' => 'copy', 'error' => 'instances: 45 s behind the primary'],
        ]]]);

        Livewire::test(MirrorPage::class)->assertSee('MongoDB se plní z primáru')->assertSee('Vyhrazené DB servery (replikace): 45 s za primárem');
    }

    public function test_promoting_beside_a_primary_that_still_serves_is_confirmed(): void
    {
        $this->state('standby', ['status' => ['peer_up' => false, 'probes' => ['443' => true, '80' => true]]]);
        $this->agent->shouldReceive('call')->once()->with('mirror.promote', ['confirm' => 'node-aaaaaaaaaaaa', 'allow_primary_up' => true])->andReturn(['job_id' => 'abcdef0123456789']);
        $this->agent->shouldReceive('call')->with('job.status', Mockery::any())->andReturn(['status' => 'running']);

        $this->pageAction(Livewire::test(MirrorPage::class), 'promote', ['confirm' => 'node-aaaaaaaaaaaa', 'allow_primary_up' => true])->assertHasNoErrors();
    }

    public function test_a_failed_seed_says_why(): void
    {
        $this->state('standby', ['readiness' => ['ready' => false, 'blocks' => [['code' => 'seed', 'engine' => 'postgresql', 'error' => 'no space left on device']]]]);

        Livewire::test(MirrorPage::class)->assertSee('Naplnění PostgreSQL z primáru selhalo')->assertSee('no space left on device');
    }

    public function test_the_standby_shows_a_down_primary(): void
    {
        $this->state('standby', ['status' => ['peer_up' => false, 'peer_error' => 'connection refused', 'primary_down_since' => now()->subSeconds(30)->toIso8601String(),
            'layers' => ['mariadb' => ['ok' => true, 'detail' => 'GTID 0-1-42', 'lag_seconds' => 0.0, 'at' => now()->toIso8601String()]]]]);

        $this->get('/mirror')->assertOk()->assertSee('Primár neodpovídá')->assertSee('MariaDB (replikace)')->assertSee('GTID 0-1-42');
    }

    public function test_the_floating_ip_is_saved(): void
    {
        $this->state('primary');
        $this->agent->shouldReceive('call')->with('mirror.interfaces')->andReturn([['name' => 'eth0', 'addresses' => ['192.168.1.10/24']]]);
        $this->agent->shouldReceive('call')->once()->with('mirror.vip_set', ['address' => '192.168.1.30', 'interface' => 'eth0'])->andReturn([]);

        $this->pageAction(Livewire::test(MirrorPage::class), 'vip', ['address' => '192.168.1.30', 'interface' => 'eth0'])
            ->assertHasNoErrors()->assertNotified('Plovoucí IP uložena');
    }

    public function test_the_floating_ip_needs_an_ipv4_address(): void
    {
        $this->state('primary');
        $this->agent->shouldNotReceive('call')->with('mirror.vip_set', Mockery::any());

        $this->pageAction(Livewire::test(MirrorPage::class), 'vip', ['address' => 'fe80::1'])->assertHasErrors();
    }

    public function test_the_windows_dns_settings_can_be_removed(): void
    {
        $this->state('primary', ['windns' => ['host' => '192.168.1.5', 'port' => 22, 'user' => 'wspanel-dns', 'zones' => ['firma.local'], 'ttl' => 60, 'trusted' => true]]);
        $this->agent->shouldReceive('call')->once()->with('mirror.windns_remove')->andReturn(['removed' => true]);

        $this->pageAction(Livewire::test(MirrorPage::class), 'windnsRemove')->assertNotified('Windows DNS odebráno');
    }

    public function test_the_page_shows_who_holds_the_floating_ip(): void
    {
        $this->state('standby', ['vip' => ['address' => '192.168.1.30', 'prefix' => 24, 'interface' => 'eth0', 'held' => false],
            'status' => ['peer' => ['vip' => '192.168.1.30', 'panel_url' => 'https://ldc1.firma.local']]]);

        $this->get('/mirror')->assertOk()->assertSee('192.168.1.30/24')->assertSee('drží druhý server')->assertSee('https://ldc1.firma.local');
    }

    public function test_a_standby_says_where_the_sites_are_managed(): void
    {
        $this->state('standby', ['status' => ['peer' => ['panel_url' => 'https://ldc1.firma.local']]]);

        $this->get('/mirror')->assertOk()->assertSee('Tento server je zrcadlo')->assertSee('Otevřít panel aktivního serveru')->assertSee('https://ldc1.firma.local');
    }

    public function test_the_serving_node_shows_no_standby_banner(): void
    {
        $this->state('primary');

        $this->get('/mirror')->assertOk()->assertDontSee('Tento server je zrcadlo');
    }

    public function test_the_standby_banner_follows_the_role_on_an_open_page(): void
    {
        $this->state('standby', ['status' => ['peer' => ['role' => 'primary', 'panel_url' => 'https://ldc1.firma.local']]]);
        $banner = Livewire::test(StandbyBanner::class)->assertSee('Tento server je zrcadlo')->assertSee('https://ldc1.firma.local')->assertSeeHtml('wire:poll');

        // This server took over: the open page stops saying it is a mirror.
        $this->state('primary');
        $this->travel(1)->minutes();
        $banner->call('refresh')->assertDontSee('Tento server je zrcadlo')->assertDispatched('mirror-role-changed')->assertSeeHtml('wire:poll');

        // And back.
        $this->state('standby', ['status' => ['peer' => ['role' => 'primary', 'panel_url' => 'https://ldc2.firma.local']]]);
        $this->travel(1)->minutes();
        $banner->call('refresh')->assertSee('Tento server je zrcadlo')->assertSee('https://ldc2.firma.local');
    }

    public function test_the_banner_stays_while_the_agent_does_not_answer(): void
    {
        $this->state('standby');
        $banner = Livewire::test(StandbyBanner::class)->assertSee('Tento server je zrcadlo');

        $this->agent->shouldReceive('call')->with('mirror.status')->andThrow(new AgentException('internal', 'agent restarts'))->byDefault();
        $this->travel(1)->minutes();
        $banner->call('refresh')->assertOk()->assertSee('Tento server je zrcadlo')->assertNotDispatched('mirror-role-changed');
    }

    public function test_a_server_outside_a_mirror_does_not_poll(): void
    {
        $this->state('');

        Livewire::test(StandbyBanner::class)->assertDontSeeHtml('wire:poll')->assertDontSee('zrcadlo');
    }

    public function test_a_client_cannot_ask_for_the_mirrors_state(): void
    {
        $this->state('standby');
        $this->actingAs(User::factory()->create(['role' => UserRole::Client]));

        Livewire::test(StandbyBanner::class)->assertDontSee('zrcadlo')->call('refresh')->assertForbidden();
    }

    public function test_alerts_report_the_mirror(): void
    {
        $this->state('standby', ['status' => ['peer_up' => false, 'peer_error' => 'timeout',
            'layers' => ['sites' => ['ok' => false, 'error' => 'rsync: connection unexpectedly closed'], 'postgresql' => ['ok' => true, 'lag_seconds' => 900]]]]);

        $keys = array_column(app(Alerts::class)->mirror(), 0);

        $this->assertContains('mirror:primary-down', $keys);
        $this->assertContains('mirror:layer:sites', $keys);
        $this->assertContains('mirror:lag:postgresql', $keys);
    }

    public function test_the_active_node_repoints_cloudflare(): void
    {
        $this->state('primary', ['public_ipv4' => '203.0.113.20', 'peer' => ['public_ipv4' => '203.0.113.10'],
            'may_point_dns' => true, 'dns_hosts' => ['example.com', 'www.example.com']]);
        $this->fakeCloudflare();

        $this->artisan('panel:mirror-dns')->assertSuccessful();

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && str_ends_with($r->url(), '/dns_records/r2') && $r['content'] === '203.0.113.20');
        // The other node's own panel stays where it is.
        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH' && str_ends_with($r->url(), '/dns_records/r3'));
    }

    public function test_a_primary_the_agent_does_not_confirm_leaves_cloudflare_alone(): void
    {
        $this->state('primary', ['public_ipv4' => '203.0.113.20', 'peer' => ['public_ipv4' => '203.0.113.10'],
            'may_point_dns' => false, 'dns_hosts' => ['example.com', 'www.example.com']]);
        $this->fakeCloudflare();

        $this->artisan('panel:mirror-dns')->assertSuccessful();

        Http::assertNothingSent();
    }

    private function fakeCloudflare(): void
    {
        DnsZone::acrossClients()->create(['domain' => 'example.com', 'provider' => DnsProvider::Cloudflare, 'cloudflare_zone_id' => 'z1', 'cloudflare_token' => 't']);
        Http::fake([
            'api.cloudflare.com/client/v4/zones/z1/dns_records?*' => Http::response(['success' => true, 'result' => [
                ['id' => 'r1', 'name' => 'example.com', 'type' => 'A', 'content' => '203.0.113.10'],
                ['id' => 'r2', 'name' => 'www.example.com', 'type' => 'A', 'content' => '203.0.113.10'],
                ['id' => 'r3', 'name' => 'srv1.example.com', 'type' => 'A', 'content' => '203.0.113.10'],
            ]]),
            'api.cloudflare.com/client/v4/zones/z1/dns_records/*' => Http::response(['success' => true, 'result' => []]),
        ]);
    }

    public function test_settings_go_to_the_agent_in_one_request(): void
    {
        $this->state('primary');
        $this->agent->shouldReceive('call')->once()->with('mirror.settings', Mockery::on(fn (array $p) => $p['auto_failover'] === false && $p['witness'] === []))->andReturn([]);

        $this->pageAction(Livewire::test(MirrorPage::class), 'settings', ['witness' => [], 'auto_failover' => false, 'failover_after' => 60, 'sync_every' => 60, 'lan_address' => '192.168.1.10'])
            ->assertHasNoErrors()->assertNotified('Uloženo');
    }

    public function test_the_primary_can_copy_its_printers(): void
    {
        $this->state('primary', ['printers' => false]);
        $this->agent->shouldReceive('call')->once()->with('mirror.settings', Mockery::on(fn (array $p) => $p['printers'] === true))->andReturn([]);
        $data = ['witness' => ['192.168.1.1'], 'auto_failover' => true, 'failover_after' => 60, 'sync_every' => 60, 'lan_address' => '192.168.1.10', 'printers' => true];

        $this->pageAction(Livewire::test(MirrorPage::class), 'settings', $data)->assertHasNoErrors()->assertNotified('Uloženo');
    }

    public function test_the_standby_does_not_decide_about_printers(): void
    {
        $this->state('standby', ['printers' => true]);
        $this->agent->shouldReceive('call')->once()->with('mirror.settings', Mockery::on(fn (array $p) => ! array_key_exists('printers', $p)))->andReturn([]);
        $data = ['witness' => ['192.168.1.1'], 'auto_failover' => true, 'failover_after' => 60, 'sync_every' => 60, 'lan_address' => '192.168.1.10'];

        $this->pageAction(Livewire::test(MirrorPage::class), 'settings', $data)->assertHasNoErrors()->assertDontSee('Kopírovat tiskárny');
    }

    public function test_automatic_failover_without_a_witness_is_stopped_in_the_form(): void
    {
        $this->state('primary');
        $this->agent->shouldNotReceive('call')->with('mirror.settings', Mockery::any());

        $this->pageAction(Livewire::test(MirrorPage::class), 'settings', ['witness' => [], 'auto_failover' => true, 'failover_after' => 60, 'sync_every' => 60, 'lan_address' => '192.168.1.10'])
            ->assertHasErrors()->assertSee('Automatické přepnutí potřebuje aspoň jednoho svědka');
    }

    public function test_the_primary_shows_how_the_mirror_syncs(): void
    {
        $copy = ['syncing' => false, 'last_sync' => now()->subSeconds(20)->toIso8601String(), 'layers' => [
            'mariadb' => ['ok' => true, 'detail' => 'GTID 0-1-42', 'lag_seconds' => 0.5, 'at' => now()->toIso8601String()],
        ]];
        // What the primary itself copied when it was a standby is not shown.
        $own = ['mail' => ['ok' => false, 'error' => 'old news', 'at' => now()->subDay()->toIso8601String()]];
        $this->state('primary', ['status' => ['layers' => $own, 'peer' => ['copy' => $copy]]]);
        Livewire::test(MirrorPage::class)->assertSee('Poslední synchronizace:')->assertSee('MariaDB (replikace)')->assertSee('GTID 0-1-42')
            ->assertDontSee('old news');

        $this->state('primary', ['status' => ['peer' => ['copy' => ['syncing' => true] + $copy]]]);
        Livewire::test(MirrorPage::class)->assertSee('právě běží');

        $copy['layers']['sites'] = ['ok' => false, 'error' => 'rsync: connection unexpectedly closed', 'at' => now()->toIso8601String()];
        $this->state('primary', ['status' => ['peer' => ['copy' => $copy]]]);
        Livewire::test(MirrorPage::class)->assertSee('Soubory webů')->assertSee('rsync: connection unexpectedly closed');

        $this->state('primary', ['status' => ['peer_up' => false, 'peer' => ['copy' => $copy]]]);
        Livewire::test(MirrorPage::class)->assertSee('spojení přerušeno')->assertSee('poslední známý stav');
    }

    public function test_a_sync_that_is_not_known_yet_is_said(): void
    {
        $this->state('primary');
        Livewire::test(MirrorPage::class)->assertSee('stav synchronizace neposílá');

        $this->state('standby', ['status' => ['syncing' => true]]);
        Livewire::test(MirrorPage::class)->assertSee('právě běží')->assertSee('První synchronizace ještě neskončila.');
    }

    public function test_a_standby_refuses_a_new_site_before_storing_it(): void
    {
        $this->state('standby', ['status' => ['peer' => ['panel_url' => 'https://ldc1.firma.local']]]);
        $this->agent->shouldNotReceive('call')->with('site.create', Mockery::any());

        try {
            app(CreateSite::class)->register(['domain' => 'shop.firma.local', 'framework' => 'laravel']);
            $this->fail('a standby stored a site');
        } catch (AgentException $e) {
            $this->assertStringContainsString('https://ldc1.firma.local', $e->getMessage());
        }
        $this->assertSame(0, Site::query()->count());
    }

    public function test_a_promotion_keeps_this_nodes_game_servers(): void
    {
        $client = Client::factory()->create(['linux_group' => 'cl_acme', 'created_at' => '2026-11-01 10:00:00']);
        GameServer::query()->forceCreate(['id' => 7, 'client_id' => $client->id, 'name' => 'Local', 'game' => 'minecraft', 'flavor' => 'paper', 'version' => '1.21.10', 'port' => 25565, 'memory_mb' => 2048, 'status' => 'active']);
        $file = tempnam(sys_get_temp_dir(), 'node-local');
        $this->artisan('panel:mirror-node-local', ['action' => 'export', 'path' => $file])->assertSuccessful();

        // The primary's database arrives: its own game server, its client ids.
        GameServer::query()->delete();
        Client::query()->delete();
        $primaryClient = Client::factory()->create(['linux_group' => 'cl_acme', 'created_at' => '2026-11-01 10:00:00']);
        GameServer::query()->forceCreate(['id' => 3, 'name' => 'Primary', 'game' => 'minecraft', 'flavor' => 'paper', 'version' => '1.21.10', 'port' => 25566, 'memory_mb' => 2048, 'status' => 'active']);

        $this->artisan('panel:mirror-node-local', ['action' => 'import', 'path' => $file])->assertSuccessful();

        $this->assertSame(['Local'], GameServer::query()->pluck('name')->all());
        $this->assertSame(7, GameServer::query()->value('id'));
        $this->assertSame($primaryClient->id, GameServer::query()->value('client_id'));
        @unlink($file);
    }

    public function test_a_promotion_keeps_whether_this_node_has_game_servers(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'node-local');
        foreach ([[null, true, false], [false, true, false], [true, false, true]] as [$ours, $theirs, $after]) {
            Setting::query()->where('key', 'feature.games')->delete();
            $ours === null || Features::setGames($ours);
            $this->artisan('panel:mirror-node-local', ['action' => 'export', 'path' => $file])->assertSuccessful();
            Features::setGames($theirs); // the primary's database arrives
            $this->artisan('panel:mirror-node-local', ['action' => 'import', 'path' => $file])->assertSuccessful();
            $this->assertSame($after, Features::games());
        }
        @unlink($file);
    }

    public function test_a_promotion_joins_the_history_of_notifications(): void
    {
        $user = User::factory()->create(['email' => 'boss@example.com']);
        $note = fn (string $title, ?int $user) => NotificationLog::note(['event' => 'problems', 'title' => $title, 'body' => '', 'status' => 'sent', 'user_id' => $user]);
        $both = $note('Both', null);
        $note('Ours', $user->id);
        $file = tempnam(sys_get_temp_dir(), 'node-local');
        $this->artisan('panel:mirror-node-local', ['action' => 'export', 'path' => $file])->assertSuccessful();

        NotificationLog::query()->whereKeyNot($both)->delete();
        $note('Theirs', null);
        $this->artisan('panel:mirror-node-local', ['action' => 'import', 'path' => $file])->assertSuccessful();

        $this->assertEqualsCanonicalizing(['Both', 'Ours', 'Theirs'], NotificationLog::query()->pluck('title')->all());
        $this->assertSame($user->id, NotificationLog::query()->where('title', 'Ours')->value('user_id'));

        // A file written by a version without the history.
        file_put_contents($file, json_encode(array_diff_key(json_decode(file_get_contents($file), true), ['notifications' => 1])));
        $this->artisan('panel:mirror-node-local', ['action' => 'import', 'path' => $file])->assertSuccessful();
        $this->assertSame(3, NotificationLog::query()->count());
        @unlink($file);
    }

    public function test_a_promotion_keeps_who_watches_this_node(): void
    {
        $this->assertTrue(MonitoringExport::enable('https://monitoring.example.com', 'key-of-this-node-0123456789', []));
        Heartbeat::configure('https://hc-ping.com/11111111-1111-4111-8111-111111111111');
        AlertState::query()->create(['key' => 'disk:/', 'level' => 'warning', 'title' => 'Ours', 'seen' => 3, 'notified_at' => now()]);
        $file = tempnam(sys_get_temp_dir(), 'node-local');
        $this->artisan('panel:mirror-node-local', ['action' => 'export', 'path' => $file])->assertSuccessful();
        $this->assertSame(0600, fileperms($file) & 0777);

        // The primary's database arrives, and with it the primary's APP_KEY.
        $primary = new Encrypter(random_bytes(32), 'AES-256-CBC');
        Crypt::swap($primary);
        MonitoringExport::enable('https://monitoring.example.com', 'key-of-the-primary-0123456789', [5]);
        Setting::put('monitor.state', ['theirs' => 1]);
        Heartbeat::configure('https://hc-ping.com/22222222-2222-4222-8222-222222222222');
        AlertState::query()->delete();
        AlertState::query()->create(['key' => 'load', 'level' => 'warning', 'title' => 'Theirs', 'seen' => 3, 'notified_at' => now()]);
        // Copied while the primary ran panel:alerts: its lock would keep this node silent for a day.
        DB::table('cache_locks')->insert(['key' => 'schedule-alerts', 'owner' => 'primary', 'expiration' => now()->addDay()->timestamp]);

        $this->artisan('panel:mirror-node-local', ['action' => 'import', 'path' => $file])->assertSuccessful();

        $this->assertSame(0, DB::table('cache_locks')->count());
        $this->assertSame('key-of-this-node-0123456789', $primary->decryptString(Setting::get('monitor.key')));
        $this->assertSame('https://hc-ping.com/11111111-1111-4111-8111-111111111111', Heartbeat::url());
        $this->assertNull(Setting::get('monitor.state'));
        $this->assertSame([5], MonitoringExport::errorSites());
        $this->assertSame(['Ours'], AlertState::query()->pluck('title')->all());
        @unlink($file);
    }

    public function test_a_promotion_keeps_the_phones_paired_with_this_node(): void
    {
        $phone = fn (User $user, string $name) => MobileDevice::acrossUsers()->create(['user_id' => $user->id, 'name' => $name, 'platform' => 'ios',
            'ability' => DeviceAbility::Read, 'public_key' => "{$name}-key", 'confirm_key' => "{$name}-confirm", 'verification_code' => '123456', 'approved_at' => now(),
            'push_relay' => 'https://push.example.com', 'push_id' => $name, 'push_key' => "{$name}-send", 'push_secret' => "{$name}-seal", 'push_events' => ['deploy']]);
        auth()->logout();
        $jana = User::factory()->create(['email' => 'jana@example.com']);
        $kept = $phone($jana, 'ours');
        $phone(User::factory()->create(['email' => 'only-here@example.com']), 'nobody');
        Setting::put('feature.mobile', true);
        $server = (new ServerIdentity)->id();
        $file = tempnam(sys_get_temp_dir(), 'node-local');
        $this->artisan('panel:mirror-node-local', ['action' => 'export', 'path' => $file])->assertSuccessful();

        // The primary's database arrives with its APP_KEY, its phones and its key.
        $primary = new Encrypter(random_bytes(32), 'AES-256-CBC');
        Crypt::swap($primary);
        MobileDevice::encryptUsing($primary);
        User::query()->whereIn('email', ['jana@example.com', 'only-here@example.com'])->delete();
        $jana = User::factory()->create(['email' => 'jana@example.com']);
        $phone($jana, 'theirs');
        Setting::query()->whereIn('key', ['feature.mobile', ServerIdentity::SETTING])->delete();
        $this->assertNotSame($server, (new ServerIdentity)->id());

        $this->artisan('panel:mirror-node-local', ['action' => 'import', 'path' => $file])
            ->expectsOutputToContain('1 phones were left out')->assertSuccessful();

        $this->assertSame(['ours'], MobileDevice::acrossUsers()->pluck('name')->all());
        $device = MobileDevice::acrossUsers()->findOrFail($kept->id);
        $this->assertSame([$jana->id, 'ours-send', 'ours-seal', ['deploy']], [$device->user_id, $device->push_key, $device->push_secret, $device->push_events]);
        $this->assertTrue(Setting::get('feature.mobile'));
        $identity = new ServerIdentity;
        $this->assertSame($server, $identity->id());
        $this->assertNotSame('', $identity->sign('signs with the kept key'));
        MobileDevice::encryptUsing(null);
        @unlink($file);
    }

    public function test_a_kept_phone_never_gets_other_rights_nor_survives_a_new_password(): void
    {
        auth()->logout();
        $client = Client::factory()->create(['linux_group' => 'wsc_1', 'created_at' => '2026-11-01 10:00:00']);
        $users = [];
        foreach (['same', 'admin-there', 'other-client', 'new-password'] as $name) {
            $users[$name] = User::factory()->create(['email' => "{$name}@example.com", 'role' => UserRole::Client, 'client_id' => $client->id]);
            MobileDevice::acrossUsers()->create(['user_id' => $users[$name]->id, 'name' => $name, 'platform' => 'ios', 'ability' => DeviceAbility::Manage,
                'public_key' => "{$name}-key", 'confirm_key' => "{$name}-confirm", 'verification_code' => '123456', 'approved_at' => now()]);
        }
        $file = tempnam(sys_get_temp_dir(), 'node-local');
        $this->artisan('panel:mirror-node-local', ['action' => 'export', 'path' => $file])->assertSuccessful();

        // On the primary the same addresses are somebody else, or removed their phones since.
        $users['admin-there']->update(['role' => UserRole::Admin, 'client_id' => null]);
        $users['other-client']->update(['client_id' => Client::factory()->create(['linux_group' => 'wsc_2', 'created_at' => '2026-11-05 10:00:00'])->id]);
        $this->travel(1)->minutes();
        $users['new-password']->update(['password' => 'a-new-password']);

        $this->artisan('panel:mirror-node-local', ['action' => 'import', 'path' => $file])
            ->expectsOutputToContain('3 phones were left out')->assertSuccessful();

        $this->assertSame(['same'], MobileDevice::acrossUsers()->pluck('name')->all());
        @unlink($file);
    }

    public function test_what_is_kept_never_reaches_another_client(): void
    {
        // The group is the client's number: both nodes have a wsc_1.
        $same = Client::factory()->create(['linux_group' => 'wsc_1', 'created_at' => '2026-11-01 10:00:00']);
        $ours = Client::factory()->create(['linux_group' => 'wsc_2', 'created_at' => '2026-11-02 10:00:00']);
        foreach (['a' => $same->id, 'b' => $ours->id, 'c' => null] as $key => $id) {
            AlertState::query()->create(['key' => $key, 'level' => 'warning', 'title' => $key, 'seen' => 3, 'client_id' => $id]);
        }
        $server = GameServer::query()->forceCreate(['client_id' => $ours->id, 'name' => 'Local', 'game' => 'minecraft', 'flavor' => 'paper', 'version' => '1.21.10', 'port' => 25565, 'memory_mb' => 2048, 'status' => 'active']);
        $file = tempnam(sys_get_temp_dir(), 'node-local');
        $this->artisan('panel:mirror-node-local', ['action' => 'export', 'path' => $file])->assertSuccessful();

        // The primary's second client is somebody else, under the same number.
        DB::table('clients')->where('id', $ours->id)->update(['created_at' => '2026-11-05 10:00:00']);
        $this->artisan('panel:mirror-node-local', ['action' => 'import', 'path' => $file])->assertSuccessful();

        $this->assertSame(['a' => $same->id, 'b' => null, 'c' => null], AlertState::query()->orderBy('key')->pluck('client_id', 'key')->all());
        $this->assertNull(GameServer::query()->findOrFail($server->id)->client_id);
        @unlink($file);
    }

    public function test_a_node_nobody_watches_does_not_speak_for_the_primary(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'node-local');
        $this->artisan('panel:mirror-node-local', ['action' => 'export', 'path' => $file])->assertSuccessful();
        MonitoringExport::enable('https://monitoring.example.com', 'key-of-the-primary-0123456789', []);
        Heartbeat::configure('https://hc-ping.com/22222222-2222-4222-8222-222222222222');

        $this->artisan('panel:mirror-node-local', ['action' => 'import', 'path' => $file])->assertSuccessful();

        $this->assertFalse(MonitoringExport::enabled());
        $this->assertNull(Heartbeat::url());
        @unlink($file);
    }

    public function test_a_standby_never_touches_cloudflare(): void
    {
        $this->state('standby', ['public_ipv4' => '203.0.113.20', 'peer' => ['public_ipv4' => '203.0.113.10']]);
        Http::fake();

        $this->artisan('panel:mirror-dns')->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_the_page_says_what_of_each_site_is_mirrored(): void
    {
        $site = Site::create(['domain' => 'shop.example.com', 'framework' => 'laravel', 'mode' => 'classic', 'php_version' => '8.4']);
        $site->databases()->create(['name' => 'shop', 'engine' => 'mariadb']);
        $ok = ['ok' => true, 'at' => now()->toIso8601String()];
        $this->state('primary', [
            'mirrored_sites' => [
                ['domain' => 'shop.example.com', 'kv' => 'redis', 'workers' => ['horizon', 'pulse'], 'mounts' => ['archiv'], 'local_disks' => ['data']],
            ],
            'status' => ['peer' => ['copy' => ['layers' => ['sites' => $ok, 'mariadb' => ['ok' => false, 'error' => 'x'] + $ok, 'kv' => $ok], 'kv_up' => ['shop.example.com' => true], 'last_sync' => now()->toIso8601String()]]],
        ]);

        $this->get('/mirror')->assertOk()->assertSee('Weby v zrcadle')
            ->assertSee('soubory: v pořádku')->assertSee('databáze shop: chyba')->assertSee('Redis: v pořádku')
            ->assertSee('Po převzetí se spustí: horizon, pulse')->assertSee('Nekopíruje se obsah síťových disků: archiv')->assertSee('Jen na primáru, nekopíruje se: data');
    }

    public function test_an_older_agent_does_not_say_what_is_mirrored(): void
    {
        $this->state('primary');

        $this->get('/mirror')->assertOk()->assertDontSee('Weby v zrcadle');
    }

    public function test_the_main_server_is_set_and_its_return_shown(): void
    {
        $home = ['home' => 'node-bbbbbbbbbbbb', 'return_after' => 600];
        $this->state('primary', $home + ['return' => ['home' => 'node-bbbbbbbbbbbb', 'due' => true, 'at' => now()->addMinutes(7)->toIso8601String()]]);
        $this->agent->shouldReceive('call')->once()->with('mirror.settings', Mockery::on(fn (array $p) => $p['home'] === 'node-bbbbbbbbbbbb' && $p['return_after'] === 900))->andReturn([]);

        $this->get('/mirror')->assertOk()->assertSee('Hlavní server')->assertSee('Provoz se vrátí');
        $this->pageAction(Livewire::test(MirrorPage::class), 'settings', ['witness' => ['192.168.1.1'], 'auto_failover' => true, 'failover_after' => 60, 'sync_every' => 60, 'lan_address' => '192.168.1.10',
            'home' => 'node-bbbbbbbbbbbb', 'return_after' => 15])->assertHasNoErrors()->assertNotified('Uloženo');

        $this->state('primary', $home + ['return' => ['home' => 'node-bbbbbbbbbbbb', 'due' => true, 'blocked' => 'outages']]);
        $this->get('/mirror')->assertSee('3 výpadky za 24 hodin');
    }

    public function test_the_main_server_replaced_in_an_outage_asks_for_no_click(): void
    {
        $this->state('fenced', ['fenced' => 'replaced', 'home' => 'node-aaaaaaaaaaaa', 'status' => ['peer' => ['role' => 'primary', 'return' => ['home' => 'node-aaaaaaaaaaaa', 'due' => true]]]]);

        $this->get('/mirror')->assertOk()->assertSee('tento je hlavní, proto se sám připojí zpět')->assertDontSee('připojte tento zpět jako jeho zrcadlo');
    }
}

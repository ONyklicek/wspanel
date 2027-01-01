<?php

namespace Tests\Feature;

use App\Livewire\Pages\ProcessesPage;
use App\Models\Database;
use App\Models\DnsZone;
use App\Models\Site;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

/** Every screen renders (agent mocked with plausible answers). */
class PanelPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $agent = Mockery::mock(AgentClient::class);
        $agent->shouldReceive('call')->andReturnUsing(fn (string $op) => match ($op) {
            'sys.versions' => ['php' => [['version' => '8.4', 'installed' => true]], 'php_default' => '8.4', 'db_engines' => ['mariadb'], 'node' => ['24'], 'worker_php' => '8.5', 'workers' => ['laravel' => ['queue']], 'panel_units' => [], 'dns_local' => true],
            'site.processes' => ['processes' => [['unit' => 'wspanel-web_a_example_com-queue.service', 'kind' => 'worker', 'name' => 'queue', 'active' => 'active', 'sub' => 'running', 'enabled' => 'enabled', 'restarts' => 0, 'memory' => 1048576]]],
            'sys.metrics' => ['cpus' => 4, 'cpu' => ['percent' => 5.5, 'iowait' => 0, 'steal' => 0], 'memory' => ['total' => 8 << 30, 'used' => 2 << 30, 'available' => 6 << 30, 'cache' => 0, 'swap_total' => 0, 'swap_used' => 0], 'net' => ['rx_bps' => 0, 'tx_bps' => 0], 'io' => ['read_bps' => 0, 'write_bps' => 0], 'filesystems' => [['mount' => '/', 'type' => 'ext4', 'total' => 100, 'used' => 10, 'free' => 90, 'inodes_total' => 10, 'inodes_free' => 9]], 'load' => [0.1, 0.1, 0.1], 'uptime_seconds' => 100, 'processes' => 10, 'sites' => [], 'top' => [], 'counters' => []],
            'deploy.history' => ['deploys' => [], 'releases' => ['initial'], 'current' => 'initial', 'running' => false, 'config' => null],
            'mail.status' => ['default_mode' => 'capture', 'relay' => '', 'queue' => 0, 'services' => [], 'sites' => ['a.example.com' => 'capture'], 'dkim' => []],
            'audit.tail' => [['ts' => '2026-11-07T10:00:00Z', 'op' => 'site.create', 'ok' => true, 'duration_ms' => 12, 'peer_uid' => 999]],
            'sys.site_disk' => ['sizes' => []],
            'dns.records' => ['rrsets' => [['name' => 'www.example.com', 'type' => 'CNAME', 'ttl' => 3600, 'records' => ['example.com.']]]],
            'db.list' => ['databases' => []],
            default => [],
        });
        $this->app->instance(AgentClient::class, $agent);
        $this->actingAs(User::factory()->create());
    }

    private function site(): Site
    {
        return Site::create(['domain' => 'a.example.com', 'mode' => 'classic', 'framework' => 'laravel', 'php_version' => '8.4', 'status' => 'active', 'system_user' => 'web_a_example_com', 'home' => '/srv/sites/a.example.com', 'doc_root' => '/srv/sites/a.example.com/current/public']);
    }

    public function test_toasts_make_a_pile_in_the_panel_and_at_sign_in(): void
    {
        $this->get('/')->assertOk()->assertSee('stack: true', false);
        auth()->logout();
        $this->get('/login')->assertOk()->assertSee('stack: true', false);
    }

    public function test_overview_renders(): void
    {
        $this->site();
        $this->get('/')->assertOk()->assertSee('Vyžaduje pozornost')->assertSee('a.example.com');
    }

    public function test_database_screens_render(): void
    {
        $db = Database::create(['engine' => 'mariadb', 'name' => 'shop_db', 'site_id' => $this->site()->id]);
        $this->get('/databases')->assertOk()->assertSee('shop_db');
        $this->get("/databases/{$db->id}")->assertOk()->assertSee('Zálohy');
        $this->get('/sites/'.$db->site_id)->assertOk()->assertSee('/databases/'.$db->id, false);
    }

    public function test_dns_screens_render(): void
    {
        $zone = DnsZone::create(['domain' => 'example.com', 'provider' => 'local']);
        $this->get('/dns')->assertOk()->assertSee('example.com');
        $this->get('/dns/create')->assertOk();
        $this->get("/dns/{$zone->id}")->assertOk()->assertSee('www');
    }

    public function test_server_and_network_lists_render(): void
    {
        foreach (['/services', '/firewall', '/ssl', '/tasks', '/php', '/db-servers'] as $url) {
            $this->get($url)->assertOk();
        }
    }

    public function test_monitoring_renders(): void
    {
        $this->get('/monitoring')->assertOk()->assertSee('Vytížení serveru');
    }

    public function test_mail_audit_help_render(): void
    {
        $this->site();
        $this->get('/mail')->assertOk()->assertSee('a.example.com');
        $this->get('/audit')->assertOk();
        $this->get('/help?doc=deploy')->assertOk()->assertSee('Deploy');
    }

    public function test_site_screens_render(): void
    {
        $site = $this->site();
        foreach (['/sites', '/sites/create', "/sites/{$site->id}", "/sites/{$site->id}/deploy"] as $url) {
            $this->get($url)->assertOk();
        }
        $this->get("/sites/{$site->id}")->assertSee('a.example.com')->assertSee('web_a_example_com');
    }

    public function test_the_message_about_a_silent_agent_goes_once_it_answers(): void
    {
        $up = false;
        $agent = Mockery::mock(AgentClient::class);
        $agent->shouldReceive('call')->andReturnUsing(function (string $op) use (&$up) {
            return $up ? [] : throw new AgentException('unreachable', 'No such file or directory', $op);
        });
        $this->app->instance(AgentClient::class, $agent);
        $page = Livewire::test(ProcessesPage::class)->assertSee('Agent neodpovídá')->assertSeeHtml('wire:poll.3s="refreshPage"');

        $up = true;
        $page->call('refreshPage')->assertDontSee('Agent neodpovídá')->assertDontSeeHtml('wire:poll.3s="refreshPage"');
    }
}

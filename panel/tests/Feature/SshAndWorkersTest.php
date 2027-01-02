<?php

namespace Tests\Feature;

use App\Actions\Services\SyncServices;
use App\Actions\Sites\ManageSsh;
use App\Actions\Sites\ManageWorkers;
use App\Enums\SshAccess;
use App\Exceptions\LimitReachedException;
use App\Livewire\Sites\ListSites;
use App\Livewire\Sites\SiteProcesses;
use App\Models\Client;
use App\Models\Package;
use App\Models\Service;
use App\Models\Site;
use App\Models\User;
use App\Services\Agent\AgentClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Mockery;
use Mockery\MockInterface;
use Tests\Concerns\RunsWireActions;
use Tests\TestCase;

class SshAndWorkersTest extends TestCase
{
    use RefreshDatabase;
    use RunsWireActions;

    private const KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIGWV8cCv0YxZ7QS0jcjKOzzD8qUuDmzQ4b0V2Rz1fNnS admin@laptop';

    private MockInterface $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agent = Mockery::mock(AgentClient::class);
        $this->agent->shouldReceive('call')->with('sys.versions')->andReturn([
            'php' => [['version' => '8.4', 'installed' => true]],
            'workers' => ['laravel' => ['horizon', 'pulse', 'pulsework', 'queue', 'reverb', 'scheduler']],
            'panel_units' => [],
        ])->byDefault();
        $this->agent->shouldReceive('call')->with('sys.services')->andReturn([])->byDefault();
        $this->app->instance(AgentClient::class, $this->agent);
        $this->actingAs(User::factory()->create());
    }

    private function site(): Site
    {
        return Site::create(['domain' => 'app.example.com', 'mode' => 'classic', 'framework' => 'laravel', 'php_version' => '8.4', 'status' => 'active', 'system_user' => 'web_app_example_com']);
    }

    public function test_keys_are_parsed_one_per_line(): void
    {
        $this->assertSame([self::KEY, 'ssh-ed25519 BBBB'], ManageSsh::parseKeys("\n  ".self::KEY."\r\n# komentář\n\nssh-ed25519 BBBB\n"));
    }

    public function test_enabling_sftp_sends_keys_to_the_agent(): void
    {
        $site = $this->site();
        $this->agent->shouldReceive('call')->once()
            ->with('ssh.set', ['domain' => 'app.example.com', 'access' => 'sftp', 'keys' => [self::KEY]])
            ->andReturn(['access' => 'sftp', 'keys' => 1, 'password' => false]);

        $this->siteSetting($site, 'ssh', ['access' => 'sftp', 'keys' => self::KEY."\n"])
            ->assertHasNoErrors();

        $site->refresh();
        $this->assertSame(SshAccess::Sftp, $site->ssh_access);
        $this->assertSame(self::KEY, $site->ssh_keys);
    }

    public function test_keys_are_required_unless_access_is_off(): void
    {
        $site = $this->site();
        $this->agent->shouldNotReceive('call')->with('ssh.set', Mockery::any());

        $this->siteSetting($site, 'ssh', ['access' => 'shell', 'keys' => ''])
            ->assertHasErrors();
    }

    public function test_generated_password_is_sent_to_the_agent_and_not_stored(): void
    {
        $site = $this->site();
        $sent = null;
        $this->agent->shouldReceive('call')->once()
            ->with('ssh.set', Mockery::on(function (array $p) use (&$sent) {
                $sent = $p;

                return $p['access'] === 'sftp' && $p['keys'] === [] && $p['password_mode'] === 'set' && strlen($p['password']) === 20;
            }))
            ->andReturn(['access' => 'sftp', 'keys' => 0, 'password' => true]);

        $this->siteSetting($site, 'ssh', ['access' => 'sftp', 'password_mode' => 'generate', 'keys' => ''])
            ->assertHasNoErrors()
            ->assertNotified();

        $site->refresh();
        $this->assertTrue($site->ssh_password);
        $this->assertStringNotContainsString($sent['password'], json_encode($site->getAttributes()));
    }

    public function test_reverb_worker_shows_env_hint(): void
    {
        $site = $this->site();
        $this->agent->shouldReceive('call')->once()
            ->with('worker.create', ['domain' => 'app.example.com', 'worker' => 'reverb', 'public_port' => Site::publicHttpsPort()])
            ->andReturn(['started' => true, 'port' => 601]);

        $this->tableAction(Livewire::test(ListSites::class), $site, 'addWorker', ['worker' => 'reverb'])
            ->assertHasNoErrors()
            ->assertNotified();
    }

    public function test_horizon_switches_the_sites_valkey_on_first(): void
    {
        $site = $this->site();
        $this->agent->shouldReceive('call')->once()
            ->with('valkey.set', ['domain' => 'app.example.com', 'enabled' => true, 'server' => 'valkey', 'maxmemory_mb' => 128, 'policy' => 'noeviction', 'persist' => true, 'use' => ['queue']])
            ->andReturn(['port' => 602]);
        $this->agent->shouldReceive('call')->once()->with('worker.create', ['domain' => 'app.example.com', 'worker' => 'horizon'])->andReturn(['started' => true]);

        $this->tableAction(Livewire::test(ListSites::class), $site, 'addWorker', ['worker' => 'horizon'])->assertHasNoErrors();

        $this->assertSame('noeviction', $site->fresh()->valkey['policy']);
    }

    public function test_own_password_length_is_checked_on_the_server(): void
    {
        $site = $this->site();
        $this->agent->shouldNotReceive('call')->with('ssh.set', Mockery::any());

        $this->siteSetting($site, 'ssh', ['access' => 'sftp', 'password_mode' => 'set', 'password' => 'short', 'keys' => ''])
            ->assertHasErrors();
    }

    private function client(array $package): Client
    {
        return Client::factory()->for(Package::factory()->state($package))->create(['linux_group' => 'wsc_1']);
    }

    public function test_a_queue_worker_is_added_with_its_queues_processes_and_limits(): void
    {
        $site = $this->site();
        $this->agent->shouldReceive('call')->once()
            ->with('worker.create', ['domain' => 'app.example.com', 'worker' => 'queue', 'queues' => ['high', 'default'], 'processes' => 3, 'memory_mb' => 512, 'timeout' => 120])
            ->andReturn(['started' => true]);

        $this->tableAction(Livewire::test(ListSites::class), $site, 'addWorker', ['worker' => 'queue', 'queues' => 'high, -x', 'processes' => '3', 'memory_mb' => '512', 'timeout' => '120'])->assertHasErrors();
        $this->tableAction(Livewire::test(ListSites::class), $site, 'addWorker', ['worker' => 'queue', 'queues' => 'high, default', 'processes' => '3', 'memory_mb' => '512', 'timeout' => '120'])->assertHasNoErrors();
    }

    public function test_a_command_of_ones_own_runs_as_a_worker_also_on_a_node_site(): void
    {
        $site = $this->site();
        $site->update(['mode' => 'node', 'framework' => 'nuxt', 'node_version' => '22']);
        $this->agent->shouldReceive('call')->once()
            ->with('worker.create', ['domain' => 'app.example.com', 'worker' => 'custom_jobs', 'command' => 'node worker.js', 'stop_timeout' => 60])
            ->andReturn(['started' => true]);

        foreach ([['name' => 'Bad-Name', 'command' => 'x'], ['name' => '', 'command' => 'x'], ['name' => 'jobs', 'command' => '']] as $bad) {
            $this->tableAction(Livewire::test(ListSites::class), $site, 'addWorker', ['worker' => 'custom'] + $bad)->assertHasErrors();
        }
        $this->tableAction(Livewire::test(ListSites::class), $site, 'addWorker', ['worker' => 'custom', 'name' => 'jobs', 'command' => 'node worker.js', 'stop_timeout' => '60'])->assertHasNoErrors();
    }

    public function test_a_client_adds_ones_own_command_only_with_a_shell_in_the_package(): void
    {
        $client = $this->client(['ssh' => 'sftp', 'max_workers' => 5]);
        $site = $this->site();
        $site->update(['client_id' => $client->id]);
        $this->actingAs(User::factory()->forClient($client)->create());
        $this->agent->shouldNotReceive('call')->with('worker.create', Mockery::any());

        $this->tableAction(Livewire::test(ListSites::class), $site, 'addWorker', ['worker' => 'custom', 'name' => 'x', 'command' => 'id'])->assertHasErrors();
        $this->expectExceptionMessage('Vlastní příkazy balíček nepovoluje');
        app(ManageWorkers::class)->create($site, 'custom_x', options: ['command' => 'id']);
    }

    public function test_each_process_counts_towards_the_packages_workers(): void
    {
        $client = $this->client(['max_workers' => 3]);
        $site = $this->site();
        $site->update(['client_id' => $client->id]);
        $this->actingAs(User::factory()->forClient($client)->create());
        $this->agent->shouldReceive('call')->with('worker.list', ['domain' => 'app.example.com'])->andReturn(['workers' => [['worker' => 'queue', 'processes' => 2]]]);
        foreach (['queue', 'queue_2'] as $w) {
            Service::create(['unit' => "wspanel-web_app_example_com-{$w}@r1.service", 'type' => 'worker', 'instance' => 'app.example.com', 'worker' => $w, 'site_id' => $site->id, 'load_state' => 'loaded', 'active_state' => 'active']);
        }
        try {
            app(ManageWorkers::class)->set($site, 'queue', ['processes' => 4]);
            $this->fail('over the package');
        } catch (LimitReachedException) {
        }
        $this->agent->shouldReceive('call')->once()->with('worker.set', ['domain' => 'app.example.com', 'worker' => 'queue', 'processes' => 3])->andReturn([]);
        app(ManageWorkers::class)->set($site, 'queue', ['processes' => 3]);
    }

    public function test_a_workers_settings_open_filled_and_are_saved_for_all_its_processes(): void
    {
        $site = $this->site();
        $unit = 'wspanel-web_app_example_com-queue_2@r1.service';
        $this->agent->shouldReceive('call')->with('site.processes', Mockery::any())->andReturn(['processes' => [
            ['unit' => $unit, 'kind' => 'worker', 'name' => 'queue_2', 'active' => 'active', 'sub' => 'running', 'enabled' => 'enabled', 'restarts' => 0],
        ]]);
        $this->agent->shouldReceive('call')->with('worker.list', ['domain' => 'app.example.com'])->andReturn(['workers' => [['worker' => 'queue', 'queues' => ['high', 'low'], 'processes' => 2, 'memory_mb' => 300]]]);
        $this->agent->shouldReceive('call')->once()->with('worker.set', ['domain' => 'app.example.com', 'worker' => 'queue', 'queues' => ['high', 'low'], 'processes' => 2, 'memory_mb' => 400])->andReturn([]);
        $this->agent->shouldReceive('call')->once()->with('worker.delete', ['domain' => 'app.example.com', 'worker' => 'queue'])->andReturn([]);

        $page = Livewire::test(SiteProcesses::class, ['site' => $site->id])->assertSee('Fronta #2');
        $this->tableAction($page, $unit, 'workerSettings', ['memory_mb' => '400'])->assertHasNoErrors();
        $this->tableAction(Livewire::test(SiteProcesses::class, ['site' => $site->id]), $unit, 'removeWorker')->assertHasNoErrors();
    }

    public function test_units_of_further_processes_and_custom_workers_are_told_apart(): void
    {
        $this->site();
        $parse = fn (string $n) => SyncServices::parseUnit("wspanel-web_app_example_com-{$n}@20270102T1.service");
        foreach (['queue', 'queue_2', 'custom_mqtt', 'custom_mqtt_12'] as $n) {
            $this->assertSame(['worker', 'app.example.com', $n], [$parse($n)['type'], $parse($n)['instance'], $parse($n)['worker']]);
        }
        $this->assertSame(['Fronta', 'Fronta #2', 'mqtt', 'mqtt #12'], array_map(Service::workerName(...), ['queue', 'queue_2', 'custom_mqtt', 'custom_mqtt_12']));
    }
}

<?php

namespace Tests\Feature;

use App\Actions\Games\ManageGameServers;
use App\Enums\Game;
use App\Livewire\Games\GameConsole;
use App\Livewire\Games\GameDatabases;
use App\Livewire\Games\GameOptions;
use App\Livewire\Games\GamePlayers;
use App\Livewire\Games\GamePlugins;
use App\Livewire\Games\GameServerSettings;
use App\Livewire\Games\GameServerStatus;
use App\Livewire\Games\ListGameServers;
use App\Livewire\Games\ViewGameServer;
use App\Livewire\Pages\ModulesPage;
use App\Livewire\Sites\FileBrowser;
use App\Livewire\TaskIndicator;
use App\Models\AgentTask;
use App\Models\Client;
use App\Models\Database;
use App\Models\GameServer;
use App\Models\Package;
use App\Models\Site;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Support\AgentTasks;
use App\Support\Features;
use App\Support\Limits;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Mockery;
use Mockery\MockInterface;
use Tests\Concerns\RunsWireActions;
use Tests\TestCase;

class GameServersTest extends TestCase
{
    use RefreshDatabase, RunsWireActions;

    private MockInterface $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agent = Mockery::mock(AgentClient::class);
        $this->agent->shouldReceive('call')->andReturn([])->byDefault();
        $this->agent->shouldReceive('call')->with('games.catalog')->andReturn([
            'minecraft' => ['paper' => ['26.3', '1.21.10'], 'vanilla' => ['26.3'], 'fabric' => ['26.3'], 'forge' => ['1.21.10']],
            'factorio' => ['stable' => ['2.1.24']],
            'games' => [],
        ])->byDefault();
        $this->app->instance(AgentClient::class, $this->agent);
        $this->actingAs(User::factory()->create());
    }

    public function test_further_ports_are_saved_and_a_running_server_restarts(): void
    {
        Features::setGames(true);
        $server = $this->portServer();
        $this->agent->shouldReceive('call')->with('game.list', Mockery::any())->andReturn(['servers' => [['id' => $server->id, 'state' => 'active']]]);
        $ports = [['port' => 8163, 'proto' => 'tcp'], ['port' => 24454, 'proto' => 'tcp'], ['port' => 24454, 'proto' => 'udp']];
        $this->agent->shouldReceive('call')->once()->with('game.set_ports', ['id' => $server->id, 'ports' => $ports])->andReturn(['ports' => $ports]);
        $this->agent->shouldReceive('call')->once()->with('game.action', ['id' => $server->id, 'action' => 'restart'])->andReturn([]);

        $this->pageAction(Livewire::test(ViewGameServer::class, ['record' => $server->id]), 'ports', [
            'ports' => [['port' => 8163, 'proto' => 'tcp'], ['port' => 24454, 'proto' => 'both']], 'restart' => true,
        ])->assertHasNoErrors();
        $this->assertSame($ports, $server->refresh()->extra_ports);
    }

    public function test_a_port_a_plugin_was_refused_is_offered_and_allowed(): void
    {
        Features::setGames(true);
        $server = $this->portServer(['extra_ports' => [['port' => 8100, 'proto' => 'tcp']]]);
        $this->agent->shouldReceive('call')->with('game.ports', ['id' => $server->id])
            ->andReturn(['refused' => [['port' => 8163, 'proto' => 'tcp']]], ['refused' => []]);
        $ports = [['port' => 8100, 'proto' => 'tcp'], ['port' => 8163, 'proto' => 'tcp']];
        $this->agent->shouldReceive('call')->once()->with('game.set_ports', ['id' => $server->id, 'ports' => $ports])->andReturn(['ports' => $ports]);

        Livewire::test(ViewGameServer::class, ['record' => $server->id])
            ->call('loadRefusedPorts')->assertSee('8163/TCP')
            ->call('allowRefusedPorts')->assertDontSee('8163/TCP');
        $this->assertSame($ports, $server->refresh()->extra_ports);
    }

    public function test_a_client_opens_only_ports_of_the_games_range(): void
    {
        Features::setGames(true);
        $client = Client::factory()->create();
        $server = $this->portServer(['extra_ports' => [['port' => 8100, 'proto' => 'tcp']]]);
        $server->forceFill(['client_id' => $client->id])->save();
        $this->actingAs(User::factory()->create(['role' => 'client', 'client_id' => $client->id]));
        $games = app(ManageGameServers::class);
        $given = ['port' => 8100, 'proto' => 'tcp'];
        $voice = ['port' => 24454, 'proto' => 'udp'];
        $this->agent->shouldReceive('call')->once()->with('game.set_ports', ['id' => $server->id, 'ports' => [$given, $voice]])->andReturn(['ports' => [$given, $voice]]);

        $games->setPorts($server, [$given, $voice]);
        $this->expectException(AgentException::class);
        $games->setPorts($server, [$given, $voice, ['port' => 8163, 'proto' => 'tcp']]);
    }

    /** @param  array<string, mixed>  $with */
    private function portServer(array $with = []): GameServer
    {
        return GameServer::create(['name' => 'Survival', 'game' => 'minecraft', 'flavor' => 'paper', 'version' => '1.21.10',
            'port' => 25565, 'memory_mb' => 2048, 'cpu_percent' => 0, 'status' => 'active', ...$with]);
    }

    public function test_the_module_is_off_until_switched_on(): void
    {
        $this->get('/games')->assertForbidden();
        $this->pageAction(Livewire::test(ModulesPage::class), 'enableGames');
        $this->assertTrue(Features::games());
        $this->get('/games')->assertOk();
    }

    public function test_a_minecraft_server_needs_the_eula_and_lands_on_its_page(): void
    {
        Features::setGames(true);
        $this->agent->shouldReceive('call')->once()->with('game.create', Mockery::on(fn ($p) => $p['game'] === 'minecraft' && $p['flavor'] === 'paper'
            && $p['version'] === '1.21.10' && $p['port'] === 25565 && $p['memory_mb'] === 2048 && $p['eula'] === true && ! isset($p['group'])))
            ->andReturn(['build' => '130']);

        $form = ['name' => 'Survival', 'game' => 'minecraft', 'flavor' => 'paper', 'version' => '1.21.10', 'memory_mb' => 2048, 'cpu_percent' => 0];
        $this->headerTableAction(Livewire::test(ListGameServers::class), 'create', [...$form, 'eula' => false])->assertHasErrors();
        $this->assertSame(0, GameServer::count());
        $this->headerTableAction(Livewire::test(ListGameServers::class), 'create', [...$form, 'version' => '1.19.4', 'eula' => true])->assertHasErrors();

        $this->headerTableAction(Livewire::test(ListGameServers::class), 'create', [...$form, 'eula' => true])->assertHasNoErrors();
        $server = GameServer::sole();
        $this->assertSame('active', $server->status);
        $this->assertSame('Paper 1.21.10 #130', $server->versionLabel());
    }

    /**
     * The install runs in the background: the modal closes at once onto the
     * server's page ("installing"), the top bar's indicator settles the job
     * live and the server becomes active; a failed job marks it failed.
     */
    public function test_the_install_runs_in_the_background_and_ends_live(): void
    {
        Features::setGames(true);
        $this->agent->shouldReceive('call')->with('game.create', Mockery::any())->andReturn(['job_id' => 'j1'], ['job_id' => 'j2']);
        $status = ['j1' => ['status' => 'running'], 'j2' => ['status' => 'running']];
        $this->agent->shouldReceive('call')->with('job.status', Mockery::any())->andReturnUsing(function ($op, $p) use (&$status) {
            return $status[$p['id']];
        });
        $form = ['name' => 'Survival', 'game' => 'minecraft', 'flavor' => 'paper', 'version' => '1.21.10', 'memory_mb' => 2048, 'cpu_percent' => 0, 'eula' => true];

        $this->headerTableAction(Livewire::test(ListGameServers::class), 'create', $form)->assertHasNoErrors()->assertRedirect();
        $server = GameServer::sole();
        $this->assertSame('installing', $server->status);
        $indicator = Livewire::test(TaskIndicator::class)->assertSee('1 úloha běží')->assertSee('Instalace herního serveru Survival');
        Livewire::test(ViewGameServer::class, ['record' => $server->id])->assertSee('instaluje se')->assertSee('běží na pozadí');

        $status['j1'] = ['status' => 'done', 'output' => ['build' => '130']];
        $indicator->call('settle')->assertDispatched('agent-task-finished')->assertDontSee('úloha běží');
        $this->assertSame('active', $server->fresh()->status);
        $this->assertSame('Paper 1.21.10 #130', $server->fresh()->versionLabel());
        $this->assertNotNull(AgentTask::sole()->notified_at);

        // Failed: marked so; the scheduler settles it with nobody on the page.
        $this->headerTableAction(Livewire::test(ListGameServers::class), 'create', [...$form, 'name' => 'Second']);
        $status['j2'] = ['status' => 'failed', 'error' => 'download failed'];
        AgentTasks::settleAll();
        $this->assertSame('failed', GameServer::where('name', 'Second')->sole()->status);
        $this->assertSame('Selhalo: download.', AgentTask::latest('id')->first()->error); // the agent's message, in Czech
    }

    public function test_the_administrator_sets_how_games_share_the_server_with_the_sites(): void
    {
        Features::setGames(true);
        $this->agent->shouldReceive('call')->with('game.resources', [])->andReturn([
            'ram_mb' => 8000, 'reserve_mb' => 0, 'auto_reserve_mb' => 2000, 'budget_mb' => 6000, 'running_mb' => 5318,
            'running' => [['id' => 2, 'name' => 'Create', 'unit_mb' => 5318]], 'priority' => 'sites', 'cpu_cores' => 0, 'cpus' => 4,
        ]);
        $this->agent->shouldReceive('call')->once()->with('game.set_resources', ['reserve_mb' => 4096, 'priority' => 'sites', 'cpu_cores' => 2])->andReturn([]);

        $list = Livewire::test(ListGameServers::class)->call('openHeaderActionModal', 'resources')->assertSee('Create (5,2 GB)');
        $this->fillActionForm($list, ['reserve_mode' => 'custom', 'reserve_gb' => 4, 'priority' => 'sites', 'cpu_cores' => 2], self::TABLE_FRAMES);
        $list->call('submitActionModal')->assertHasNoErrors();

        $client = Client::factory()->create();
        $this->actingAs(User::factory()->forClient($client)->create());
        // A client's user gets neither the numbers nor the switch (game.set_resources ran once, above).
        $this->headerTableAction(Livewire::test(ListGameServers::class), 'resources', ['reserve_mode' => 'auto', 'priority' => 'games', 'cpu_cores' => 0])
            ->assertDontSee('Teď zabírají');
    }

    public function test_an_install_that_does_not_fit_next_to_the_running_ones_says_so(): void
    {
        Features::setGames(true);
        $this->agent->shouldReceive('call')->with('game.create', Mockery::any())->andReturn(['job_id' => 'j1']);
        $this->agent->shouldReceive('call')->with('job.status', Mockery::any())->andReturn(['status' => 'done', 'output' => [
            'build' => '130', 'not_started' => 'memory: this game server needs 2816 MB; the running ones (Create 5318 MB) take 5318 MB of the 6000 MB game servers may use (682 MB free): stop one of them first',
        ]]);
        $form = ['name' => 'Lobby', 'game' => 'minecraft', 'flavor' => 'paper', 'version' => '1.21.10', 'memory_mb' => 2048, 'cpu_percent' => 0, 'eula' => true];

        $this->headerTableAction(Livewire::test(ListGameServers::class), 'create', $form);
        AgentTasks::settleAll();
        $task = AgentTask::sole();
        $this->assertSame('Herní server Lobby je nainstalovaný, ale nespustil se', $task->done_title);
        $this->assertStringContainsString('běžící servery (Create 5318 MB) zabírají 5318 MB z 6000 MB', $task->body);
        $this->assertSame('active', GameServer::sole()->status);
    }

    public function test_a_failed_install_leaves_no_record(): void
    {
        Features::setGames(true);
        $this->agent->shouldReceive('call')->with('game.create', Mockery::any())->andThrow(new AgentException('conflict', 'port 25565/tcp is in use'));

        $this->headerTableAction(Livewire::test(ListGameServers::class), 'create', ['name' => 'F', 'game' => 'factorio', 'flavor' => 'stable', 'version' => '2.1.24', 'memory_mb' => 2048])
            ->assertNotified();
        $this->assertSame(0, GameServer::count());
    }

    public function test_a_client_is_held_to_the_package(): void
    {
        Features::setClients(true);
        Features::setGames(true);
        $package = Package::create(['name' => 'Hry', 'max_game_servers' => 1, 'max_game_memory_mb' => 3000]);
        $client = Client::factory()->create(['package_id' => $package->id, 'linux_group' => 'wsc_5']);
        $this->actingAs(User::factory()->forClient($client)->create());
        $this->agent->shouldReceive('call')->once()->with('game.create', Mockery::on(fn ($p) => $p['group'] === 'wsc_5' && $p['memory_mb'] === 2048))->andReturn([]);

        $form = ['name' => 'A', 'game' => 'factorio', 'flavor' => 'stable', 'version' => '2.1.24'];
        $this->headerTableAction(Livewire::test(ListGameServers::class), 'create', [...$form, 'memory_mb' => 4096])->assertNotified();
        $this->assertSame(0, GameServer::count(), 'more memory than the package allows');
        $this->headerTableAction(Livewire::test(ListGameServers::class), 'create', [...$form, 'memory_mb' => 2048]);
        $this->assertSame($client->id, GameServer::sole()->client_id);
        $this->assertFalse(app(Limits::class)->canAdd($client->fresh(), 'games'), 'one server is the limit of the package');
    }

    public function test_the_page_shows_players_and_runs_console_commands(): void
    {
        Features::setGames(true);
        $server = GameServer::create(['name' => 'Survival', 'game' => 'minecraft', 'flavor' => 'paper', 'version' => '1.21.10', 'build' => '130', 'port' => 25565, 'memory_mb' => 2048, 'status' => 'active']);
        $this->agent->shouldReceive('call')->with('game.status', ['id' => $server->id])->andReturn(['state' => 'active', 'memory_bytes' => 900_000_000, 'since' => now()->subHour()->getTimestamp(), 'players' => ['online' => 1, 'max' => 20, 'names' => ['Alice']]]);
        $this->agent->shouldReceive('call')->with('game.list', ['players' => true])->andReturn(['servers' => [['id' => $server->id, 'state' => 'active']]]);
        $this->agent->shouldReceive('call')->with('game.logs', ['id' => $server->id, 'lines' => 200])->andReturn(['lines' => ['2026-11-10T12:00:01+0100 srv java[42]: [12:00:01 INFO]: Alice joined the game']]);
        $this->agent->shouldReceive('call')->once()->with('game.command', ['id' => $server->id, 'command' => 'say ahoj'])->andReturn(['output' => '']);
        $this->agent->shouldReceive('call')->once()->with('game.action', ['id' => $server->id, 'action' => 'stop'])->andReturn([]);

        $this->get('/games/'.$server->id)->assertOk()->assertSee('Alice')->assertSee('Konzole');
        Livewire::test(GameServerStatus::class, ['server' => $server->id])
            ->assertSee('Alice')->assertSee('1')->assertSee('/ 20')->assertSee('běží')
            ->call('control', 'stop')->assertSet('pending', 'stop')->assertSee('zastavuje se')
            ->call('control', 'rm -rf');
        Livewire::test(GameConsole::class, ['server' => $server->id])
            ->assertSee('Alice joined the game')->assertSet('running', true)
            ->set('command', "say a\nstop")->call('send')->assertHasErrors('command')
            ->set('command', 'say ahoj')->call('send')->assertHasNoErrors()->assertSee('&gt; say ahoj', false)
            ->assertDispatched('game-command-sent');
    }

    public function test_the_status_follows_the_server_live(): void
    {
        Features::setGames(true);
        $server = $this->minecraft();
        $live = ['state' => 'active', 'ready' => false, 'cpu_nsec' => 1_000_000_000, 'since' => now()->getTimestamp()];
        $this->agent->shouldReceive('call')->with('game.status', ['id' => $server->id])->andReturnUsing(function () use (&$live) {
            return $live;
        });

        // Active but its console does not answer yet: still loading the world.
        $status = Livewire::test(GameServerStatus::class, ['server' => $server->id])->assertSet('state', 'starting')->assertSee('načítá svět');
        $this->assertSame(2000, $status->instance()->interval());

        $live = ['ready' => true, 'players' => ['online' => 0, 'max' => 20, 'names' => []]] + $live;
        $live['cpu_nsec'] = 1_000_000_000 + 500_000_000_000; // far more than one core over the gap: a load is drawn
        $this->travel(5)->seconds();
        $status->call('refresh')->assertSet('state', 'running')->assertDispatched('game-state-changed', server: $server->id, state: 'running');
        $this->assertNotNull($status->get('cpuPercent'));
        $this->assertSame(5000, $status->instance()->interval());

        $live = ['state' => 'failed'];
        $status->call('refresh')->assertSet('state', 'crashed')->assertSee('spadl')->assertSee('Spustit');
    }

    public function test_the_list_shows_what_runs_and_starts_and_stops_from_the_row(): void
    {
        Features::setGames(true);
        $server = $this->minecraft();
        $this->agent->shouldReceive('call')->with('game.list', ['players' => true])->andReturn(['servers' => [
            ['id' => $server->id, 'state' => 'active', 'memory_bytes' => 1_073_741_824, 'players' => ['online' => 3, 'max' => 20, 'names' => ['A', 'B', 'C']]],
        ]]);
        $this->agent->shouldReceive('call')->once()->with('game.action', ['id' => $server->id, 'action' => 'restart'])->andReturn([]);

        $list = Livewire::test(ListGameServers::class)->assertSee('běží')->assertSee('3 / 20')->assertSee('1,0 GB / 2 GB');
        $this->tableAction($list, $server, 'restart')->assertNotified();
    }

    public function test_a_game_of_another_engine_gets_the_live_page_and_plain_tabs(): void
    {
        Features::setGames(true);
        $this->agent->shouldReceive('call')->with('games.catalog')->andReturn(['games' => [
            'valheim' => ['name' => 'Valheim', 'engine' => 'steamcmd', 'proto' => 'udp', 'default_port' => 2456, 'min_memory_mb' => 2048, 'available' => true, 'package' => 'valheim',
                'flavors' => [['id' => 'stable', 'label' => 'Stabilní', 'package' => 'valheim', 'addons' => null]]],
        ]]);
        Game::flush();
        $server = GameServer::create(['name' => 'Vikingové', 'game' => 'valheim', 'flavor' => 'stable', 'version' => '0.220', 'port' => 2456, 'memory_mb' => 4096, 'status' => 'active']);
        // Its engine cannot tell who plays: the agent finds it ready once active.
        $this->agent->shouldReceive('call')->with('game.status', ['id' => $server->id])->andReturn(['state' => 'active', 'ready' => true]);
        $this->agent->shouldNotReceive('call')->with('game.properties', Mockery::any());

        Livewire::test(GameServerStatus::class, ['server' => $server->id])->assertSet('state', 'running');
        Livewire::test(GameConsole::class, ['server' => $server->id])->assertDontSee('whitelist add')->assertDontSee('/promote');
        $this->get('/games/'.$server->id.'/settings')->assertOk()->assertSee('nemá v panelu formulář nastavení');
        $this->get('/games/'.$server->id.'/players')->assertOk()->assertSee('nemá v panelu správu hráčů')->assertDontSee('Hráči Factoria');
        $this->get('/games/'.$server->id.'/plugins')->assertOk()->assertSee('nemá v panelu pluginy ani módy')->assertDontSee('jen pro Paper');
    }

    public function test_counter_strike_2_from_a_package_gets_its_own_settings_form(): void
    {
        Features::setGames(true);
        $this->agent->shouldReceive('call')->with('games.catalog')->andReturn(['cs2' => ['public' => ['latest']], 'games' => [
            'cs2' => ['name' => 'Counter-Strike 2', 'engine' => 'native', 'proto' => 'udp', 'default_port' => 28015, 'min_memory_mb' => 4096, 'available' => true, 'package' => 'cs2',
                'console' => true, 'commands' => ['status', 'changelevel '], 'disk_gb' => 60, 'settings' => true,
                'flavors' => [['id' => 'public', 'label' => 'Stabilní vydání (Steam)', 'package' => 'cs2', 'addons' => null]]],
        ]]);
        Game::flush();
        $server = GameServer::create(['name' => 'Dust', 'game' => 'cs2', 'flavor' => 'public', 'version' => 'latest', 'build' => '20251110', 'port' => 28015, 'memory_mb' => 4096, 'status' => 'active']);
        $this->assertSame('Counter-Strike 2 build 20251110', $server->versionLabel());
        $this->agent->shouldReceive('call')->with('game.options', ['id' => $server->id])->andReturn([
            'settings' => [
                ['key' => 'map', 'label' => 'Mapa', 'type' => 'text', 'default' => 'de_dust2'],
                ['key' => 'mode', 'label' => 'Herní režim', 'type' => 'select', 'options' => [['value' => 'competitive', 'label' => 'Competitive'], ['value' => 'wingman', 'label' => 'Wingman']]],
                ['key' => 'gslt', 'label' => 'Steam Game Server Login Token', 'type' => 'secret'],
            ],
            'values' => ['map' => 'de_dust2', 'mode' => 'competitive'], 'secrets' => ['gslt' => true],
        ]);
        $this->agent->shouldReceive('call')->once()->with('game.set_options', ['id' => $server->id, 'values' => (object) ['map' => 'de_mirage', 'mode' => 'wingman'], 'restart' => true])->andReturn(['saved' => true]);
        $this->agent->shouldNotReceive('call')->with('game.properties', Mockery::any());

        $this->get('/games/'.$server->id.'/settings')->assertOk()->assertSee('Mapa')->assertSee('Wingman')->assertSee('nastaveno');
        // The token is kept: an empty secret field sends nothing.
        Livewire::test(GameOptions::class, ['server' => $server->id])
            ->set('values.map', 'de_mirage')->set('values.mode', 'wingman')
            ->call('save', true)->assertNotified()->assertDispatched('game-refresh');
        $this->agent->shouldReceive('call')->with('game.list', ['players' => true])->andReturn(['servers' => [['id' => $server->id, 'state' => 'active', 'console' => true]]]);
        Livewire::test(GameConsole::class, ['server' => $server->id])->assertSee('changelevel')->assertDontSee('whitelist');
    }

    public function test_another_clients_server_is_out_of_reach(): void
    {
        Features::setClients(true);
        Features::setGames(true);
        $other = GameServer::create(['name' => 'Theirs', 'game' => 'factorio', 'flavor' => 'stable', 'version' => '2.1.24', 'port' => 34197, 'memory_mb' => 2048, 'status' => 'active']);
        $other->forceFill(['client_id' => Client::factory()->create()->id])->save();
        $this->actingAs(User::factory()->forClient(Client::factory()->create())->create());

        $this->get('/games/'.$other->id)->assertNotFound();
    }

    public function test_deleting_and_restoring(): void
    {
        Features::setGames(true);
        $server = GameServer::create(['name' => 'S', 'game' => 'minecraft', 'flavor' => 'vanilla', 'version' => '26.3', 'port' => 25566, 'memory_mb' => 2048, 'status' => 'active']);
        $this->agent->shouldReceive('call')->once()->with('game.restore', ['id' => $server->id, 'file' => 'game-1-20261109-120000.tar.gz'])->andReturn([]);
        $this->agent->shouldReceive('call')->once()->with('game.delete', ['id' => $server->id])->andReturn([]);

        $page = Livewire::test(ViewGameServer::class, ['record' => $server->id])->call('restore', 'game-1-20261109-120000.tar.gz')->assertNotified();
        $this->pageAction($page, 'delete');
        $this->assertSame(0, GameServer::count());
    }

    public function test_every_server_is_backed_up_at_night(): void
    {
        Features::setGames(true);
        $a = GameServer::create(['name' => 'A', 'game' => 'factorio', 'flavor' => 'stable', 'version' => '2.1.24', 'port' => 34197, 'memory_mb' => 2048, 'status' => 'active']);
        GameServer::create(['name' => 'B', 'game' => 'factorio', 'flavor' => 'stable', 'version' => '2.1.24', 'port' => 34198, 'memory_mb' => 2048, 'status' => 'installing']);
        $this->agent->shouldReceive('call')->once()->with('game.backup', ['id' => $a->id])->andReturn(['file' => 'game-1-20261109T040000Z.tar.gz', 'size' => 5, 'offsite' => 'srv/games/1/x']);

        $this->artisan('panel:game-backups')->assertSuccessful();
    }

    public function test_a_server_is_stopped_for_its_backup_only_when_set_so(): void
    {
        Features::setGames(true);
        $server = $this->portServer(['flavor' => 'folia']);
        $file = 'game-1-20261230T040000Z.tar.gz';
        $this->agent->shouldReceive('call')->once()->with('game.backup', ['id' => $server->id])->andReturn(['file' => $file, 'size' => 5, 'unsaved' => true, 'after_restart' => true]);
        $games = app(ManageGameServers::class);
        $this->assertStringContainsString('po příštím restartu', (string) $games->backup($server)->refresh()->body);
        $this->agent->shouldReceive('call')->once()->with('game.backup', ['id' => $server->id])->andReturn(['file' => $file, 'size' => 5, 'unsaved' => true]);
        $this->assertStringContainsString('posledních několik minut', (string) $games->backup($server)->refresh()->body);

        $this->agent->shouldReceive('call')->once()->with('game.settings', Mockery::any())->andReturn([]);
        $page = Livewire::test(ViewGameServer::class, ['record' => $server->id])->assertDontSee('Běžící server se na dobu zálohy zastaví');
        $this->pageAction($page, 'settings', ['name' => 'Survival', 'memory_mb' => 2048, 'cpu_percent' => 0, 'backup_stopped' => true]);
        $this->assertTrue($server->refresh()->backup_stopped);
        Livewire::test(ViewGameServer::class, ['record' => $server->id])->assertSee('Běžící server se na dobu zálohy zastaví');

        // Settings changed elsewhere (the phone) leave it as it is.
        $this->agent->shouldReceive('call')->once()->with('game.settings', Mockery::any())->andReturn([]);
        $games->updateSettings($server, ['name' => 'Survival', 'memory_mb' => 2048]);
        $this->agent->shouldReceive('call')->twice()->with('game.backup', ['id' => $server->id, 'stop' => true])
            ->andReturn(['file' => $file, 'size' => 5], ['file' => $file, 'size' => 5, 'not_started' => 'nejde to']);
        $this->artisan('panel:game-backups')->assertSuccessful();
        $this->artisan('panel:game-backups')->expectsOutputToContain('nejde to')->assertFailed();
    }

    public function test_a_copy_only_off_site_is_fetched_back(): void
    {
        Features::setGames(true);
        $server = GameServer::create(['name' => 'S', 'game' => 'factorio', 'flavor' => 'stable', 'version' => '2.1.24', 'port' => 34197, 'memory_mb' => 2048, 'status' => 'active']);
        $this->agent->shouldReceive('call')->with('game.backups', ['id' => $server->id])->andReturn(['backups' => []]);
        $this->agent->shouldReceive('call')->with('offsite.list', ['game' => $server->id])->andReturn(['objects' => [['file' => 'game-1-20261101T040000Z.tar.gz', 'size' => 10, 'modified' => '2026-11-01T04:00:00Z']]]);
        $this->agent->shouldReceive('call')->once()->with('offsite.fetch', ['game' => $server->id, 'file' => 'game-1-20261101T040000Z.tar.gz'])->andReturn([]);

        Livewire::test(ViewGameServer::class, ['record' => $server->id])
            ->call('loadBackups')->assertSee('Jen v úložišti')->assertSee('game-1-20261101T040000Z.tar.gz')
            ->call('fetchOffsite', 'game-1-20261101T040000Z.tar.gz')->assertNotified();
    }

    public function test_the_files_tab_works_as_the_game_user(): void
    {
        Features::setGames(true);
        $server = GameServer::create(['name' => 'S', 'game' => 'minecraft', 'flavor' => 'paper', 'version' => '1.21.10', 'port' => 25565, 'memory_mb' => 2048, 'status' => 'active']);
        $this->agent->shouldReceive('call')->with('game.files', ['game' => $server->id, 'action' => 'list', 'path' => '.'])
            ->andReturn(['entries' => [['name' => 'data', 'type' => 'dir', 'size' => 0, 'mtime' => 0, 'mode' => '0750'], ['name' => 'server', 'type' => 'dir', 'size' => 0, 'mtime' => 0, 'mode' => '0750']]]);
        $this->agent->shouldNotReceive('call')->with('site.files', Mockery::any());

        $this->get('/games/'.$server->id.'/files')->assertOk()->assertSee('wsg_'.$server->id);
        Livewire::test(FileBrowser::class, ['game' => $server->id])->assertSee('data')->assertSee('server')->assertSee('S');
    }

    public function test_a_client_cannot_download_another_clients_game_files(): void
    {
        Features::setClients(true);
        Features::setGames(true);
        $other = GameServer::create(['name' => 'Theirs', 'game' => 'factorio', 'flavor' => 'stable', 'version' => '2.1.24', 'port' => 34197, 'memory_mb' => 2048, 'status' => 'active']);
        $other->forceFill(['client_id' => Client::factory()->create()->id])->save();
        $this->actingAs(User::factory()->forClient(Client::factory()->create())->create());
        $this->agent->shouldNotReceive('call')->with('game.files', Mockery::any());

        $this->get('/games/'.$other->id.'/files/download?path=data/server-settings.json')->assertNotFound();
    }

    public function test_a_clients_server_gets_a_cpu_quota_within_the_package(): void
    {
        Features::setClients(true);
        Features::setGames(true);
        $package = Package::create(['name' => 'Hry', 'max_game_cpu_percent' => 100]);
        $client = Client::factory()->create(['package_id' => $package->id, 'linux_group' => 'wsc_5']);
        $this->actingAs(User::factory()->forClient($client)->create());
        $this->agent->shouldReceive('call')->once()->with('game.create', Mockery::on(fn ($p) => $p['cpu_percent'] === 100))->andReturn([]);

        $form = ['name' => 'A', 'game' => 'factorio', 'flavor' => 'stable', 'version' => '2.1.24', 'memory_mb' => 2048];
        foreach ([0, 200] as $cpu) {
            $this->headerTableAction(Livewire::test(ListGameServers::class), 'create', [...$form, 'cpu_percent' => $cpu])->assertNotified();
        }
        $this->assertSame(0, GameServer::count(), 'no limit, or more than the package allows');
        $this->headerTableAction(Livewire::test(ListGameServers::class), 'create', [...$form, 'cpu_percent' => 100]);
        $this->assertSame(1, GameServer::count());
        $this->headerTableAction(Livewire::test(ListGameServers::class), 'create', [...$form, 'cpu_percent' => 100, 'port' => 27500])->assertHasErrors();
    }

    private function minecraft(): GameServer
    {
        Features::setGames(true);

        return GameServer::create(['name' => 'S', 'game' => 'minecraft', 'flavor' => 'paper', 'version' => '1.21.10', 'port' => 25565, 'memory_mb' => 2048, 'status' => 'active']);
    }

    public function test_the_settings_form_sends_only_what_changed_and_checks_it(): void
    {
        $server = $this->minecraft();
        $this->agent->shouldReceive('call')->with('game.properties', ['id' => $server->id])->andReturn(['exists' => true, 'properties' => [
            ['key' => 'motd', 'value' => 'Hi'], ['key' => 'difficulty', 'value' => 'easy'], ['key' => 'max-players', 'value' => '20'],
            ['key' => 'server-port', 'value' => '25565', 'panel' => true], ['key' => 'rcon.password', 'value' => '', 'panel' => true],
            ['key' => 'some-new-key', 'value' => 'x'],
        ]]);
        $this->agent->shouldReceive('call')->once()->with('game.set_properties', ['id' => $server->id, 'values' => ['difficulty' => 'hard', 'some-new-key' => 'y'], 'restart' => true])->andReturn([]);

        $page = Livewire::test(GameServerSettings::class, ['record' => $server->id])
            ->assertSee('Obtížnost')->assertSee('Další nastavení')->assertSee('some-new-key')->assertSee('server-port')
            ->assertDontSee('name="values.server-port"', false);
        $this->assertArrayNotHasKey('server-port', $page->get('values'));
        $page->set('values.max-players', '5000')->call('save')->assertHasErrors('values.max-players')
            ->set('values.max-players', '20')->set('values.difficulty', 'brutal')->call('save')->assertHasErrors('values.difficulty')
            ->set('values.difficulty', 'hard')->set('values.some-new-key', 'y')->call('save', true)->assertHasNoErrors()->assertNotified();
    }

    public function test_players_are_changed_through_the_console(): void
    {
        $server = $this->minecraft();
        $this->agent->shouldReceive('call')->with('game.player_lists', ['id' => $server->id])->andReturn(['whitelist_on' => true, 'whitelist' => [['name' => 'Notch', 'uuid' => 'x']], 'ops' => [], 'banned' => [], 'banned_ips' => []]);
        $this->agent->shouldReceive('call')->with('game.status', ['id' => $server->id])->andReturn(['state' => 'active', 'players' => ['online' => 1, 'names' => ['Alice']]]);
        $this->agent->shouldReceive('call')->once()->with('game.player_action', ['id' => $server->id, 'action' => 'whitelist_add', 'name' => 'Alice'])->andReturn(['output' => 'Added Alice to the whitelist']);
        $this->agent->shouldReceive('call')->once()->with('game.player_action', ['id' => $server->id, 'action' => 'ban', 'name' => 'Griefer', 'reason' => 'spam'])->andReturn(['output' => '']);
        $this->agent->shouldReceive('call')->once()->with('game.player_action', ['id' => $server->id, 'action' => 'whitelist_remove', 'name' => 'Notch'])->andReturn(['output' => '']);

        Livewire::test(GamePlayers::class, ['record' => $server->id])
            ->assertSee('Notch')->assertSee('Alice')->assertSee('zapnutý')
            ->set('name', 'a; stop')->call('act', 'op')->assertHasErrors('name')
            ->set('name', 'Alice')->call('act', 'whitelist_add')->assertNotified()
            ->set('name', 'Griefer')->set('reason', 'spam')->call('act', 'ban')
            ->call('act', 'whitelist_remove', 'Notch')
            ->call('act', 'stop');
    }

    public function test_plugins_are_searched_installed_updated_and_removed(): void
    {
        $server = $this->minecraft();
        $this->agent->shouldReceive('call')->with('game.plugins', ['id' => $server->id])->andReturn(['plugins' => [['file' => 'LuckPerms.jar', 'source' => 'modrinth', 'project' => 'Vebnzrzj', 'name' => 'LuckPerms', 'version' => '5.5.70'], ['file' => 'Own.jar']]]);
        $this->agent->shouldReceive('call')->with('game.plugins', ['id' => $server->id, 'check' => true])->andReturn(['plugins' => [['file' => 'LuckPerms.jar', 'source' => 'modrinth', 'project' => 'Vebnzrzj', 'name' => 'LuckPerms', 'version' => '5.5.70', 'update' => '5.5.71']]]);
        $this->agent->shouldReceive('call')->once()->with('game.plugin_search', ['id' => $server->id, 'source' => 'hangar', 'query' => 'via'])
            ->andReturn(['results' => [['source' => 'hangar', 'project' => 'ViaVersion', 'name' => 'ViaVersion', 'description' => 'versions', 'author' => 'ViaVersion', 'downloads' => 500000, 'url' => 'https://hangar.papermc.io/ViaVersion/ViaVersion']]]);
        $this->agent->shouldReceive('call')->once()->with('game.plugin_install', ['id' => $server->id, 'source' => 'hangar', 'project' => 'ViaVersion'])
            ->andReturn(['installed' => [['name' => 'ViaVersion', 'version' => '5.12.2', 'file' => 'ViaVersion-5.12.2.jar']], 'needs' => []]);
        $this->agent->shouldReceive('call')->once()->with('game.plugin_remove', ['id' => $server->id, 'file' => 'Own.jar'])->andReturn([]);

        Livewire::test(GamePlugins::class, ['record' => $server->id])
            ->assertSee('LuckPerms')->assertSee('nahráno ručně')
            ->call('checkUpdates')->assertSee('nová verze 5.5.71')
            ->set('source', 'hangar')->set('query', 'via')->call('findPlugins')->assertSee('ViaVersion')
            ->call('install', 'hangar', 'ViaVersion')->assertNotified()->assertSee('Změny se projeví po restartu serveru')
            ->call('install', 'spigot', 'x')
            ->call('remove', 'Own.jar');
    }

    public function test_a_vanilla_server_has_no_plugins(): void
    {
        Features::setGames(true);
        $server = GameServer::create(['name' => 'V', 'game' => 'minecraft', 'flavor' => 'vanilla', 'version' => '26.3', 'port' => 25565, 'memory_mb' => 2048, 'status' => 'active']);
        $this->agent->shouldNotReceive('call')->with('game.plugins', Mockery::any());

        Livewire::test(GamePlugins::class, ['record' => $server->id])->assertSee('Pluginy jen pro Paper');
    }

    private function factorio(): GameServer
    {
        Features::setGames(true);

        return GameServer::create(['name' => 'F', 'game' => 'factorio', 'flavor' => 'stable', 'version' => '2.1.24', 'port' => 34197, 'memory_mb' => 2048, 'status' => 'active']);
    }

    public function test_factorios_settings_are_typed_and_secrets_never_shown(): void
    {
        $server = $this->factorio();
        $this->agent->shouldReceive('call')->with('game.factorio_settings', ['id' => $server->id])->andReturn([
            'values' => ['name' => 'F', 'max_players' => 0, 'visibility.public' => false, 'visibility.lan' => true, 'tags' => ['a'], 'allow_commands' => 'admins-only'],
            'secrets' => ['token' => true, 'game_password' => false],
        ]);
        $this->agent->shouldReceive('call')->once()->with('game.factorio_set_settings', Mockery::on(fn ($p) => $p['values'] === ['tags' => ['a', 'b'], 'max_players' => 8, 'visibility.public' => true]
            && $p['secrets'] === ['game_password' => 'heslo'] && ($p['restart'] ?? false) === true))->andReturn([]);

        $page = Livewire::test(GameServerSettings::class, ['record' => $server->id])
            ->assertSee('Ve veřejném seznamu serverů')->assertSee('nastaveno');
        $page->set('factorio.max_players', 'lots')->call('saveFactorio')->assertHasErrors('factorio.max_players')
            ->set('factorio.max_players', '8')->set('factorio.visibility__public', true)->set('factorio.tags', 'a, b')->set('newGamePassword', 'heslo')
            ->call('saveFactorio', true)->assertHasNoErrors()->assertNotified();
    }

    public function test_factorio_mods_need_the_account_and_come_from_the_portal(): void
    {
        $server = $this->factorio();
        $this->agent->shouldReceive('call')->with('game.mods', ['id' => $server->id])->andReturn(['mods' => [['file' => 'flib_0.16.5.zip', 'name' => 'flib', 'version' => '0.16.5']], 'account' => false]);
        $this->agent->shouldReceive('call')->once()->with('game.mod_search', ['id' => $server->id, 'query' => 'even'])
            ->andReturn(['results' => [['name' => 'even-distribution', 'title' => 'Even Distribution', 'owner' => 'Xorimuth', 'summary' => 'items', 'downloads_count' => 1000]]]);
        $this->agent->shouldReceive('call')->once()->with('game.mod_install', ['id' => $server->id, 'name' => 'even-distribution'])->andReturn(['installed' => [['name' => 'even-distribution', 'version' => '2.1.0', 'file' => 'even-distribution_2.1.0.zip']]]);
        $this->agent->shouldReceive('call')->once()->with('game.mod_remove', ['id' => $server->id, 'file' => 'flib_0.16.5.zip'])->andReturn([]);
        $this->agent->shouldNotReceive('call')->with('game.plugin_search', Mockery::any());

        Livewire::test(GamePlugins::class, ['record' => $server->id])
            ->assertSee('flib')->assertSee('jen s účtem factorio.com')
            ->set('query', 'even')->call('findPlugins')->assertSee('Even Distribution')
            ->call('install', 'factorio', 'even-distribution')->assertNotified()
            ->call('install', 'modrinth', 'luckperms')
            ->call('remove', 'flib_0.16.5.zip');
    }

    public function test_sftp_into_the_server_with_a_generated_password(): void
    {
        $server = $this->minecraft();
        $key = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl me@pc';
        $this->agent->shouldReceive('call')->once()->with('game.sftp', Mockery::on(fn ($p) => $p['enabled'] === true && $p['keys'] === [$key]
            && $p['password_mode'] === 'set' && strlen($p['password']) === 20))->andReturn(['sftp' => true, 'password' => true]);
        $this->agent->shouldReceive('call')->once()->with('game.sftp', Mockery::on(fn ($p) => $p['enabled'] === false))->andReturn(['sftp' => false, 'password' => false]);

        $this->pageAction(Livewire::test(ViewGameServer::class, ['record' => $server->id]), 'sftp', ['enabled' => true, 'password_mode' => 'keep', 'keys' => ''])->assertHasErrors();
        $this->pageAction(Livewire::test(ViewGameServer::class, ['record' => $server->id]), 'sftp', ['enabled' => true, 'password_mode' => 'generate', 'keys' => $key])->assertHasNoErrors();
        $this->assertTrue($server->fresh()->sftp);
        $this->assertTrue($server->fresh()->sftp_password);
        Livewire::test(ViewGameServer::class, ['record' => $server->id])->assertSee('wsg_'.$server->id.'@');
        $this->pageAction(Livewire::test(ViewGameServer::class, ['record' => $server->id]), 'sftp', ['enabled' => false]);
        $this->assertFalse($server->fresh()->sftp);
    }

    public function test_a_client_without_sftp_in_the_package_is_refused(): void
    {
        Features::setClients(true);
        Features::setGames(true);
        $package = Package::create(['name' => 'Bez SSH', 'ssh' => 'off']);
        $client = Client::factory()->create(['package_id' => $package->id, 'linux_group' => 'wsc_5']);
        $server = GameServer::create(['name' => 'S', 'game' => 'factorio', 'flavor' => 'stable', 'version' => '2.1.24', 'port' => 34197, 'memory_mb' => 2048, 'status' => 'active']);
        $server->forceFill(['client_id' => $client->id])->save();
        $this->actingAs(User::factory()->forClient($client)->create());
        $this->agent->shouldNotReceive('call')->with('game.sftp', Mockery::any());

        $this->pageAction(Livewire::test(ViewGameServer::class, ['record' => $server->id]), 'sftp', ['enabled' => true, 'password_mode' => 'generate'])->assertNotified();
        $this->assertFalse($server->fresh()->sftp);
    }

    public function test_a_fabric_server_takes_mods_from_modrinth_only(): void
    {
        Features::setGames(true);
        $this->agent->shouldReceive('call')->once()->with('game.create', Mockery::on(fn ($p) => $p['flavor'] === 'fabric' && $p['version'] === '26.3'))->andReturn(['build' => '0.20.1']);
        $this->headerTableAction(Livewire::test(ListGameServers::class), 'create', ['name' => 'Mody', 'game' => 'minecraft', 'flavor' => 'fabric', 'version' => '26.3', 'memory_mb' => 3072, 'eula' => true])->assertHasNoErrors();
        $server = GameServer::sole();
        $this->assertSame('Fabric 26.3 #0.20.1', $server->versionLabel());

        $this->agent->shouldReceive('call')->with('game.plugins', ['id' => $server->id])->andReturn(['plugins' => []]);
        $this->agent->shouldReceive('call')->once()->with('game.plugin_search', ['id' => $server->id, 'source' => 'modrinth', 'query' => 'sodium'])->andReturn(['results' => []]);
        Livewire::test(GamePlugins::class, ['record' => $server->id])
            ->assertSee('Přidat mód')->assertDontSee('Hangar (PaperMC)')
            ->set('source', 'hangar')->set('query', 'sodium')->call('findPlugins')
            ->call('install', 'hangar', 'ViaVersion');
    }

    public function test_a_neoforge_server_takes_a_modpack_in_the_background(): void
    {
        Features::setGames(true);
        $server = GameServer::create(['name' => 'Create', 'game' => 'minecraft', 'flavor' => 'neoforge', 'version' => '1.21.1', 'build' => '21.1.215', 'port' => 25566, 'memory_mb' => 4096, 'status' => 'active']);
        $this->assertSame('NeoForge 1.21.1 #21.1.215', $server->versionLabel());
        $this->agent->shouldReceive('call')->with('game.plugins', ['id' => $server->id])->andReturn(['plugins' => []]);
        $this->agent->shouldReceive('call')->with('game.modpack_search', ['id' => $server->id, 'query' => 'create'])->andReturn(['results' => [
            ['source' => 'modrinth', 'project' => 'AbCd1234', 'name' => 'Create Plus', 'description' => 'Create and friends', 'author' => 'x', 'downloads' => 5, 'url' => 'https://modrinth.com/modpack/create-plus'],
        ]]);
        $this->agent->shouldReceive('call')->once()->with('game.modpack_install', ['id' => $server->id, 'project' => 'AbCd1234'])->andReturn(['job_id' => 'p1']);
        $this->agent->shouldReceive('call')->with('job.status', ['id' => 'p1'])->andReturn(['status' => 'done', 'output' => ['name' => 'Create Plus', 'version' => '1.4', 'files' => 212, 'loader_wanted' => '21.1.200']]);

        Livewire::test(GamePlugins::class, ['record' => $server->id])
            ->assertSee('Modpack z Modrinthu')
            ->set('packQuery', 'create')->call('findModpacks')->assertSee('Create Plus')
            ->call('installModpack', 'ZzZz9999') // not among the results: nothing
            ->call('installModpack', 'AbCd1234');
        AgentTasks::settleAll();
        $task = AgentTask::sole();
        $this->assertSame('Nainstalováno: Create Plus 1.4', $task->done_title);
        $this->assertStringContainsString('212 souborů', $task->body);
        $this->assertStringContainsString('21.1.200', $task->body);

        // A Paper server has plugins, not modpacks.
        $paper = GameServer::create(['name' => 'Lobby', 'game' => 'minecraft', 'flavor' => 'paper', 'version' => '1.21.10', 'port' => 25565, 'memory_mb' => 2048, 'status' => 'active']);
        $this->agent->shouldReceive('call')->with('game.plugins', ['id' => $paper->id])->andReturn(['plugins' => []]);
        Livewire::test(GamePlugins::class, ['record' => $paper->id])->assertDontSee('Modpack z Modrinthu');
    }

    public function test_a_game_server_and_a_site_share_one_database_each_with_its_own_login(): void
    {
        Features::setGames(true);
        $server = GameServer::create(['name' => 'Create', 'game' => 'minecraft', 'flavor' => 'neoforge', 'version' => '1.21.1', 'port' => 25566, 'memory_mb' => 4096, 'status' => 'active']);
        $site = Site::create(['domain' => 'shop.example.com', 'mode' => 'classic', 'framework' => 'laravel', 'php_version' => '8.4', 'status' => 'active']);
        Database::create(['engine' => 'mariadb', 'name' => 'shop', 'site_id' => $site->id]);
        Database::create(['engine' => 'mariadb', 'name' => 'apart', 'site_id' => $site->id, 'instance' => 3]); // a dedicated server: not offered
        $other = Client::factory()->create();
        Database::acrossClients()->create(['engine' => 'mariadb', 'name' => 'c'.$other->id.'_theirs', 'client_id' => $other->id]);

        $links = [];
        $this->agent->shouldReceive('call')->with('db.links', Mockery::any())->andReturnUsing(function ($op, $p) use (&$links) {
            return ['links' => array_values(array_filter($links, fn ($l) => (isset($p['game']) && ($l['game'] ?? 0) === $p['game']) || (isset($p['name']) && $l['name'] === $p['name'])))];
        });
        $this->agent->shouldReceive('call')->once()->with('db.link', ['engine' => 'mariadb', 'name' => 'shop', 'game' => $server->id])
            ->andReturnUsing(function () use (&$links, $server) {
                $links[] = ['name' => 'shop', 'user' => 'wsl_aaa', 'password' => 'pw-for-the-game', 'host' => '127.0.0.1', 'port' => 3306, 'jdbc' => 'jdbc:mariadb://127.0.0.1:3306/shop', 'game' => $server->id];

                return end($links);
            });

        $page = fn () => Livewire::test(GameDatabases::class, ['record' => $server->id]);
        $page()->assertSee('zatím nepoužívá žádnou databázi');
        $this->pageAction($page(), 'attach', ['name' => 'c'.$other->id.'_theirs'])->assertHasErrors();
        $this->pageAction($page(), 'attach', ['name' => 'apart'])->assertHasErrors();
        $this->pageAction($page(), 'attach', ['name' => 'shop'])->assertHasNoErrors()
            ->assertSee('jdbc:mariadb://127.0.0.1:3306/shop')->assertSee('wsl_aaa');

        // A new one for the game, shared with the site under its prefix.
        $this->agent->shouldReceive('call')->once()->with('db.create', ['engine' => 'mariadb', 'name' => 'stats'])->andReturn(['password' => 'owner']);
        $this->agent->shouldReceive('call')->once()->with('db.link', ['engine' => 'mariadb', 'name' => 'stats', 'game' => $server->id])->andReturn([]);
        $this->agent->shouldReceive('call')->once()->with('db.link', ['engine' => 'mariadb', 'name' => 'stats', 'domain' => 'shop.example.com', 'prefix' => 'MC_DB'])->andReturn([]);
        $this->pageAction($page(), 'create', ['name' => 'stats', 'domain' => 'shop.example.com', 'prefix' => 'MC_DB'])->assertHasNoErrors();
        $this->assertNull(Database::where('name', 'stats')->sole()->site_id);

        $this->agent->shouldReceive('call')->once()->with('db.unlink', ['engine' => 'mariadb', 'name' => 'shop', 'game' => $server->id])->andReturn([]);
        $page()->call('detach', 'shop');
    }
}

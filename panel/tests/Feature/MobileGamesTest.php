<?php

namespace Tests\Feature;

use App\Enums\DeviceAbility;
use App\Enums\Game;
use App\Models\AgentTask;
use App\Models\Client;
use App\Models\GameServer;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Mobile\P256;
use App\Support\Features;
use App\Support\RunningTasks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Mockery;
use Mockery\MockInterface;
use Tests\Concerns\SignsAsPhone;
use Tests\TestCase;

/** The mobile API's game servers. */
class MobileGamesTest extends TestCase
{
    use RefreshDatabase;
    use SignsAsPhone;

    private MockInterface $agent;

    private string $phoneId;

    protected function setUp(): void
    {
        parent::setUp();
        Game::flush();
        $this->agent = Mockery::mock(AgentClient::class);
        $this->agent->shouldReceive('call')->andReturn([])->byDefault();
        $this->agent->shouldReceive('call')->with('job.status', Mockery::any())->andReturn(['status' => 'running'])->byDefault();
        $this->agent->shouldReceive('call')->with('games.catalog')->andReturn(['minecraft' => ['paper' => ['26.3', '1.21.10', '1.21.4'], 'fabric' => ['26.3']], 'factorio' => ['stable' => ['2.1.24']], 'games' => []])->byDefault();
        $this->app->instance(AgentClient::class, $this->agent);
        Features::setMobile(true);
        Features::setGames(true);
        $this->as(User::factory()->create());
    }

    private function as(User $user, DeviceAbility $ability = DeviceAbility::Manage): void
    {
        $this->key = P256::generate();
        $this->faceId = P256::generate();
        $this->phoneId = $this->device($user, $ability)->id;
    }

    /** @param  array<string, mixed>|null  $body */
    private function send(string $method, string $path, ?array $body = null, bool $confirm = true): TestResponse
    {
        RunningTasks::forget(); // each request is a process of its own

        return $this->phone($method, '/api/app/v1'.$path, ['device' => $this->phoneId, 'confirm' => $confirm] + ($body === null ? [] : ['body' => json_encode($body)]));
    }

    /** @param  array<string, mixed>  $with */
    private function server(array $with = []): GameServer
    {
        return GameServer::acrossClients()->forceCreate($with + ['name' => 'Survival', 'game' => 'minecraft', 'flavor' => 'paper', 'version' => '1.21.10', 'port' => 25565 + GameServer::acrossClients()->count(), 'memory_mb' => 2048, 'cpu_percent' => 0, 'status' => 'active']);
    }

    private function factorio(): GameServer
    {
        return $this->server(['name' => 'Továrna', 'game' => 'factorio', 'flavor' => 'stable', 'version' => '2.1.24', 'port' => 34197]);
    }

    /** @param  array<string, mixed>  $params */
    private function expects(string $op, array $params, mixed $answer = []): void
    {
        $this->agent->shouldReceive('call')->once()->with($op, $params)->andReturn($answer);
    }

    /** @param  array<string, mixed>  $live */
    private function live(GameServer $server, array $live = ['state' => 'active', 'ready' => true]): void
    {
        $this->agent->shouldReceive('call')->with('game.list', ['players' => true])->andReturn(['servers' => [$live + ['id' => $server->id]]]);
    }

    public function test_the_list_and_the_detail_say_how_a_server_does(): void
    {
        $server = $this->server();
        $live = ['state' => 'active', 'ready' => true, 'memory_bytes' => 1000, 'cpu_nsec' => 5_000_000, 'since' => 1798300000, 'players' => ['online' => 1, 'max' => 20, 'names' => ['Alex']]];
        $this->live($server, $live);
        $this->send('GET', '/games')->assertOk()->assertJsonPath('data.0.state', 'running')->assertJsonPath('data.0.players.names', ['Alex'])
            ->assertJsonPath('data.0.cpu.used_ms', 5)->assertJsonPath('data.0.memory_used', 1000);
        // The unit is up, the world is not loaded yet.
        $this->expects('game.status', ['id' => $server->id], ['ready' => false] + $live);
        $this->send('GET', "/games/{$server->id}")->assertOk()->assertJsonPath('data.state', 'starting')
            ->assertJsonPath('data.can', ['console' => true, 'player_lists' => true, 'settings' => true, 'addons' => 'plugins', 'modpacks' => false]);
        $this->agent->shouldReceive('call')->with('game.status', ['id' => $server->id])->andThrow(new AgentException('internal', 'x', 'game.status'));
        $this->send('GET', "/games/{$server->id}")->assertOk()->assertJsonPath('data.state', 'unknown')->assertJsonPath('data.players', null);
    }

    public function test_without_the_module_or_the_right_there_is_nothing_to_do(): void
    {
        $server = $this->server();
        $this->as(User::factory()->create(), DeviceAbility::Read);
        $this->send('POST', "/games/{$server->id}/start")->assertForbidden()->assertJsonPath('error', 'ability_required');
        $this->as(User::factory()->create(), DeviceAbility::Operate);
        foreach ([['GET', 'console'], ['POST', 'console'], ['POST', 'operators'], ['PUT', 'settings'], ['POST', 'upgrade']] as [$method, $path]) {
            $this->send($method, "/games/{$server->id}/{$path}")->assertForbidden()->assertJsonPath('error', 'ability_required');
        }
        $this->send('POST', "/games/{$server->id}/players", ['action' => 'op', 'name' => 'Alex'])->assertStatus(422);
        Features::setGames(false);
        $this->send('GET', '/games')->assertForbidden();
        $this->send('POST', "/games/{$server->id}/start")->assertForbidden();
        $this->agent->shouldNotHaveReceived('call', ['game.action', Mockery::any()]);
    }

    public function test_a_server_starts_and_stops_in_the_background_one_change_at_a_time(): void
    {
        $server = $this->server();
        $this->as(User::factory()->create(), DeviceAbility::Operate);
        $this->expects('game.action', ['id' => $server->id, 'action' => 'stop']);
        $this->send('POST', "/games/{$server->id}/stop", confirm: false)->assertStatus(202)->assertJsonPath('data.task.op', 'game.stop')->assertJsonPath('data.task.game_id', $server->id);
        AgentTask::create(['op' => 'game.restart', 'status' => AgentTask::RUNNING, 'title' => 'x', 'done_title' => 'x', 'subject_type' => $server->getMorphClass(), 'subject_id' => $server->id, 'started_at' => now()]);
        $this->send('POST', "/games/{$server->id}/start")->assertConflict()->assertJsonPath('error', 'conflict');
        $this->send('POST', '/games/'.$this->server(['status' => 'installing'])->id.'/start')->assertConflict();
    }

    public function test_players(): void
    {
        $server = $this->server();
        $this->as(User::factory()->create(), DeviceAbility::Operate);
        $this->expects('game.player_lists', ['id' => $server->id], ['whitelist_on' => true, 'whitelist' => [['name' => 'Alex', 'uuid' => 'u']], 'ops' => [], 'banned' => [], 'banned_ips' => [['ip' => '192.0.2.1', 'reason' => 'spam']]]);
        $this->send('GET', "/games/{$server->id}/players")->assertOk()->assertJsonPath('data.whitelist.0.name', 'Alex')->assertJsonPath('data.banned_ips.0.ip', '192.0.2.1');
        foreach ([['action' => 'kick'], ['action' => 'kick', 'name' => 'a b'], ['action' => 'ban_ip', 'name' => 'Alex'], ['action' => 'whitelist_on', 'name' => 'Alex'], ['action' => 'kick', 'name' => 'Alex', 'reason' => "a\nb"], ['action' => 'pardon', 'name' => 'Alex', 'reason' => 'x'], ['action' => ['kick']]] as $wrong) {
            $this->send('POST', "/games/{$server->id}/players", $wrong)->assertStatus(422);
        }
        $this->expects('game.player_action', ['id' => $server->id, 'action' => 'kick', 'name' => 'Alex', 'reason' => 'pauza'], ['output' => 'Kicked Alex']);
        $this->send('POST', "/games/{$server->id}/players", ['action' => 'kick', 'name' => 'Alex', 'reason' => 'pauza'])->assertOk()->assertJsonPath('data.output', 'Kicked Alex');
        $this->as(User::factory()->create());
        $this->send('POST', "/games/{$server->id}/operators", ['name' => 'Alex', 'operator' => true], confirm: false)->assertStatus(428);
        $this->expects('game.player_action', ['id' => $server->id, 'action' => 'op', 'name' => 'Alex'], ['output' => 'ok']);
        $this->send('POST', "/games/{$server->id}/operators", ['name' => 'Alex', 'operator' => true])->assertOk();
    }

    public function test_the_console(): void
    {
        $server = $this->server();
        $this->expects('game.logs', ['id' => $server->id, 'lines' => 50], ['lines' => ['2026-12-27T10:00:00+0100 host java[1]: Done (3s)!', '-- No entries --']]);
        $this->send('GET', "/games/{$server->id}/console?lines=50")->assertOk()->assertJsonPath('data.0', ['at' => '2026-12-27T10:00:00+01:00', 'text' => 'Done (3s)!'])->assertJsonPath('data.1.at', null);
        $this->expects('game.command', ['id' => $server->id, 'command' => 'say ahoj'], ['output' => 'ok']);
        $this->send('POST', "/games/{$server->id}/console", ['command' => 'say ahoj'], confirm: false)->assertOk()->assertJsonPath('data.output', 'ok');
        $this->send('POST', "/games/{$server->id}/console", ['command' => "a\nb"])->assertStatus(422);
    }

    public function test_backups_and_a_restore(): void
    {
        $server = $this->server();
        $file = "game-{$server->id}-20261227T100000Z.tar.gz";
        $this->expects('game.backups', ['id' => $server->id], ['backups' => [['file' => $file, 'size' => 5, 'created_at' => '2026-12-27T10:00:00Z']]]);
        $this->send('GET', "/games/{$server->id}/backups")->assertOk()->assertJsonPath('data.0.file', $file);
        $this->expects('game.backup', ['id' => $server->id], ['job_id' => 'j1']);
        $this->send('POST', "/games/{$server->id}/backups", confirm: false)->assertStatus(202)->assertJsonPath('data.task.op', 'game.backup');
        $this->send('POST', "/games/{$server->id}/backups/{$file}/restore", confirm: false)->assertStatus(428);
        $this->expects('game.restore', ['id' => $server->id, 'file' => $file], ['job_id' => 'j2']);
        $this->send('POST', "/games/{$server->id}/backups/{$file}/restore")->assertStatus(202);
    }

    public function test_a_server_is_made_of_what_the_packages_and_the_limits_offer(): void
    {
        $this->send('GET', '/games/options')->assertOk()->assertJsonPath('data.1.id', 'minecraft')->assertJsonPath('data.1.eula', true)->assertJsonPath('data.1.flavors.0.versions.0', '26.3');
        $new = ['name' => 'Nový', 'game' => 'minecraft', 'flavor' => 'paper', 'version' => '26.3', 'memory_mb' => 2048, 'eula' => true];
        foreach ([['eula' => false], ['eula' => null], ['version' => '1.0'], ['flavor' => 'stable'], ['game' => 'x'], ['game' => ['minecraft']], ['memory_mb' => 512], ['port' => 22], ['port' => 27015], ['name' => 'a"b'], ['client_id' => 9]] as $wrong) {
            $this->send('POST', '/games', $wrong + $new)->assertStatus(422)->assertJsonPath('error', 'invalid');
        }
        $this->send('POST', '/games', $new, confirm: false)->assertStatus(428);
        $this->assertSame(0, GameServer::query()->count());
        $this->agent->shouldReceive('call')->once()->with('game.create', Mockery::on(fn ($p) => $p['port'] === 25565 && $p['eula'] === true && $p['version'] === '26.3'))->andReturn(['job_id' => 'j1']);
        $id = $this->send('POST', '/games', $new)->assertStatus(202)->assertJsonPath('data.task.op', 'game.create')->json('data.id');
        $this->assertSame('installing', GameServer::findOrFail($id)->status);

        $this->send('POST', '/games', ['port' => 25565] + $new)->assertStatus(422)->assertJsonValidationErrorFor('port');

        $client = Client::factory()->create();
        $client->update(['overrides' => ['max_game_servers' => 0]]);
        $this->as(User::factory()->forClient($client)->create());
        $this->send('POST', '/games', $new)->assertForbidden();
        $this->send('GET', '/games')->assertOk()->assertJsonPath('data', []);
    }

    public function test_a_server_is_changed_upgraded_and_deleted(): void
    {
        $server = $this->server();
        $this->expects('game.settings', ['id' => $server->id, 'name' => 'Survival', 'memory_mb' => 4096, 'cpu_percent' => 0]);
        $this->send('PATCH', "/games/{$server->id}", ['memory_mb' => 4096])->assertOk()->assertJsonPath('data.memory_mb', 4096)->assertJsonPath('data.name', 'Survival');
        // A world never goes back.
        $this->send('GET', "/games/{$server->id}/versions")->assertOk()->assertJsonPath('data', ['26.3', '1.21.10']);
        $this->send('POST', "/games/{$server->id}/upgrade", ['version' => '1.21.4'])->assertStatus(422);
        $this->expects('game.update', ['id' => $server->id, 'version' => '26.3'], ['job_id' => 'j1']);
        $this->send('POST', "/games/{$server->id}/upgrade", ['version' => '26.3'])->assertStatus(202);
        $this->send('POST', "/games/{$server->id}/upgrade", ['version' => '26.3'])->assertConflict();
        $this->expects('game.update', ['id' => $this->factorio()->id], ['job_id' => 'j2']);
        $this->send('POST', '/games/'.GameServer::query()->latest('id')->value('id').'/upgrade')->assertStatus(202);

        $failed = $this->server(['status' => 'failed']);
        $this->send('DELETE', "/games/{$failed->id}", confirm: false)->assertStatus(428);
        $this->expects('game.delete', ['id' => $failed->id]);
        $this->send('DELETE', "/games/{$failed->id}")->assertStatus(202)->assertJsonPath('data.task.status', 'done');
        $this->assertNull(GameServer::find($failed->id));
    }

    public function test_minecrafts_settings_are_typed_and_checked(): void
    {
        $server = $this->server();
        $this->live($server);
        $this->agent->shouldReceive('call')->with('game.properties', ['id' => $server->id])->andReturn(['exists' => true, 'properties' => [
            ['key' => 'pvp', 'value' => 'true'], ['key' => 'white-list', 'value' => 'false'], ['key' => 'max-players', 'value' => '20'], ['key' => 'level-type', 'value' => 'normal'],
            ['key' => 'motd', 'value' => 'Ahoj'], ['key' => 'server-port', 'value' => '25565', 'panel' => true], ['key' => 'rcon.password', 'value' => '', 'panel' => true]]]);
        $fields = collect($this->send('GET', "/games/{$server->id}/settings")->assertOk()->json('data.fields'))->keyBy('key');
        $this->assertSame(['motd', 'max-players', 'white-list', 'level-type', 'pvp'], $fields->keys()->all());
        $this->assertSame([20, 1, 1000, false, 'minecraft:normal', 'string'], [$fields['max-players']['value'], $fields['max-players']['min'], $fields['max-players']['max'], $fields['white-list']['value'], $fields['level-type']['value'], $fields['pvp']['type']]);
        foreach ([['max-players' => 0], ['max-players' => '20'], ['white-list' => 'true'], ['level-type' => 'x'], ['motd' => "a\nb"], ['motd' => ['a']], ['server-port' => 'x'], ['rcon.password' => 'x']] as $wrong) {
            $this->send('PUT', "/games/{$server->id}/settings", ['values' => $wrong])->assertStatus(422)->assertJsonValidationErrorFor('values.'.array_key_first($wrong));
        }
        $this->send('PUT', "/games/{$server->id}/settings", ['values' => ['max-players' => 20]])->assertOk();
        $this->expects('game.set_properties', ['id' => $server->id, 'values' => ['white-list' => 'true', 'max-players' => '30', 'motd' => '']]);
        $this->send('PUT', "/games/{$server->id}/settings", ['values' => ['white-list' => true, 'max-players' => 30, 'motd' => '']])->assertOk()->assertJsonPath('data.task', null);
        $this->expects('game.set_properties', ['id' => $server->id, 'values' => ['max-players' => '40'], 'restart' => true]);
        $this->send('PUT', "/games/{$server->id}/settings", ['values' => ['max-players' => 40], 'restart' => true])->assertStatus(202)->assertJsonPath('data.task.status', 'done');
    }

    public function test_factorios_settings_never_give_a_secret(): void
    {
        $server = $this->factorio();
        $this->live($server);
        $this->agent->shouldReceive('call')->with('game.factorio_settings', ['id' => $server->id])->andReturn(['values' => ['name' => 'F', 'tags' => ['a'], 'visibility.public' => false, 'allow_commands' => 'admins-only', 'max_players' => 0], 'secrets' => ['token' => true, 'game_password' => false]]);
        $fields = collect($this->send('GET', "/games/{$server->id}/settings")->assertOk()->json('data.fields'))->keyBy('key');
        $this->assertSame([null, true, 'select', ['a']], [$fields['token']['value'], $fields['token']['set'], $fields['allow_commands']['type'], $fields['tags']['value']]);
        $this->send('PUT', "/games/{$server->id}/settings", ['values' => ['token' => 'x']])->assertStatus(422);
        $this->send('PUT', "/games/{$server->id}/settings", ['clear' => ['name']])->assertStatus(422);
        $this->expects('game.factorio_set_settings', ['id' => $server->id, 'values' => ['visibility.public' => true, 'allow_commands' => false, 'tags' => ['b', 'c']], 'secrets' => ['game_password' => 'tajne'], 'clear' => ['token'], 'restart' => true]);
        $this->send('PUT', "/games/{$server->id}/settings", ['values' => ['visibility.public' => true, 'allow_commands' => 'false', 'tags' => ['b', 'c']], 'secrets' => ['game_password' => 'tajne'], 'clear' => ['token'], 'restart' => true])
            ->assertStatus(202)->assertDontSee('tajne');
    }

    public function test_a_packages_own_settings(): void
    {
        $this->agent->shouldReceive('call')->with('games.catalog')->andReturn(['cs2' => ['public' => ['latest']], 'games' => ['cs2' => ['name' => 'CS2', 'engine' => 'native', 'available' => true, 'settings' => true, 'console' => false, 'flavors' => [['id' => 'public', 'label' => 'CS2']]]]]);
        $server = $this->server(['game' => 'cs2', 'flavor' => 'public', 'version' => 'latest']);
        $this->agent->shouldReceive('call')->with('game.options', ['id' => $server->id])->andReturn(['settings' => [['key' => 'map', 'label' => 'validation', 'type' => 'text', 'required' => true], ['key' => 'slots', 'label' => 'Místa', 'type' => 'int', 'min' => 1, 'max' => 64],
            ['key' => 'lan', 'label' => 'LAN', 'type' => 'bool'], ['key' => 'gslt', 'label' => 'Token', 'type' => 'secret']], 'values' => ['map' => 'de_dust2', 'slots' => '10', 'lan' => '0'], 'secrets' => ['gslt' => true]]);
        $this->send('GET', "/games/{$server->id}/settings")->assertOk()->assertJsonPath('data.fields.0.label', 'validation')->assertJsonPath('data.fields.1.value', 10)->assertJsonPath('data.fields.2.value', false)->assertJsonPath('data.fields.3.set', true);
        $this->agent->shouldReceive('call')->once()->with('game.set_options', Mockery::on(fn ($p) => (array) $p['values'] === ['slots' => '', 'lan' => '1'] && $p['secrets'] === ['gslt' => 'novy']))->andReturn([]);
        $this->send('PUT', "/games/{$server->id}/settings", ['values' => ['slots' => null, 'lan' => true], 'secrets' => ['gslt' => 'novy']])->assertOk();
        $this->send('GET', "/games/{$server->id}/addons")->assertStatus(422);
    }

    public function test_ports(): void
    {
        $server = $this->server();
        $this->live($server);
        $this->expects('game.ports', ['id' => $server->id], ['refused' => [['port' => 8163, 'proto' => 'tcp']]]);
        $this->send('GET', "/games/{$server->id}/ports")->assertOk()->assertJsonPath('data.refused.0.port', 8163);
        $ports = [['port' => 8163, 'proto' => 'tcp']];
        $this->send('PUT', "/games/{$server->id}/ports", ['ports' => [['port' => 80, 'proto' => 'tcp']]])->assertStatus(422);
        $this->expects('game.set_ports', ['id' => $server->id, 'ports' => $ports], ['ports' => $ports]);
        $this->expects('game.action', ['id' => $server->id, 'action' => 'restart']);
        $this->send('PUT', "/games/{$server->id}/ports", ['ports' => $ports, 'restart' => true])->assertStatus(202)->assertJsonPath('data.task.op', 'game.restart');
        $this->assertSame($ports, $server->refresh()->extra_ports);
    }

    public function test_plugins_mods_and_modpacks(): void
    {
        $paper = $this->server();
        $this->expects('game.plugins', ['id' => $paper->id, 'check' => true], ['plugins' => [['file' => 'My Plugin.jar', 'size' => 3, 'source' => 'modrinth', 'project' => 'abc', 'name' => 'My', 'version' => '1', 'update' => '2'], ['file' => 'own.jar']]]);
        $this->send('GET', "/games/{$paper->id}/addons?check=1")->assertOk()->assertJsonPath('data.sources', ['modrinth', 'hangar'])->assertJsonPath('data.installed.0.update', '2')->assertJsonPath('data.installed.1.name', 'own.jar');
        $this->send('GET', "/games/{$paper->id}/addons/search?source=factorio")->assertStatus(422);
        $this->expects('game.plugin_search', ['id' => $paper->id, 'source' => 'hangar', 'query' => 'map'], ['results' => [['source' => 'hangar', 'project' => 'BlueMap', 'name' => 'BlueMap', 'downloads' => 5]]]);
        $this->send('GET', "/games/{$paper->id}/addons/search?source=hangar&query=map")->assertOk()->assertJsonPath('data.0.project', 'BlueMap');
        $this->send('POST', "/games/{$paper->id}/addons", ['source' => 'hangar', 'project' => '../x'])->assertStatus(422);
        $this->expects('game.plugin_install', ['id' => $paper->id, 'source' => 'hangar', 'project' => 'BlueMap'], ['job_id' => 'j1']);
        $this->send('POST', "/games/{$paper->id}/addons", ['source' => 'hangar', 'project' => 'BlueMap'])->assertStatus(202);
        $this->send('DELETE', "/games/{$paper->id}/addons?file=".rawurlencode('../x.jar'))->assertStatus(422);
        $this->expects('game.plugin_remove', ['id' => $paper->id, 'file' => 'My Plugin.jar']);
        $this->send('DELETE', "/games/{$paper->id}/addons?file=".rawurlencode('My Plugin.jar'))->assertOk();
        $this->send('GET', "/games/{$paper->id}/modpacks")->assertStatus(422);

        $factorio = $this->factorio();
        $this->expects('game.mods', ['id' => $factorio->id], ['mods' => [['file' => 'a_1.zip', 'name' => 'a', 'version' => '1']], 'account' => true]);
        $this->send('GET', "/games/{$factorio->id}/addons")->assertOk()->assertJsonPath('data.account', true)->assertJsonPath('data.installed.0.project', 'a');
        $this->expects('game.mod_search', ['id' => $factorio->id, 'query' => ''], ['results' => [['name' => 'a', 'title' => 'A', 'owner' => 'o', 'summary' => 's', 'downloads_count' => 7]]]);
        $this->send('GET', "/games/{$factorio->id}/addons/search?source=factorio")->assertOk()->assertJsonPath('data.0.downloads', 7);

        $fabric = $this->server(['flavor' => 'fabric', 'version' => '26.3']);
        $this->expects('game.modpack_search', ['id' => $fabric->id, 'query' => 'x'], ['results' => [['source' => 'modrinth', 'project' => 'p', 'name' => 'P']], 'installed' => ['project' => 'q', 'name' => 'Q', 'version' => '1', 'files' => 3]]);
        $this->send('GET', "/games/{$fabric->id}/modpacks?query=x")->assertOk()->assertJsonPath('data.installed.name', 'Q')->assertJsonPath('data.results.0.project', 'p');
        $this->expects('game.modpack_install', ['id' => $fabric->id, 'project' => 'p'], ['job_id' => 'j3']);
        $this->send('POST', "/games/{$fabric->id}/modpacks", ['project' => 'p', 'name' => 'P'])->assertStatus(202)->assertJsonPath('data.task.op', 'game.modpack_install');
    }
}

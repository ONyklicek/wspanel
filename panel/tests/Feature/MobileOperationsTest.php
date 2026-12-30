<?php

namespace Tests\Feature;

use App\Enums\DeviceAbility;
use App\Models\AgentTask;
use App\Models\Backup;
use App\Models\Certificate;
use App\Models\Client;
use App\Models\Database;
use App\Models\Deployment;
use App\Models\DnsZone;
use App\Models\GameServer;
use App\Models\MobileDevice;
use App\Models\Service;
use App\Models\Setting;
use App\Models\Site;
use App\Models\SiteErrorIssue;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Mobile\P256;
use App\Support\Features;
use App\Support\PanelRelease;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use Mockery;
use Mockery\MockInterface;
use Tests\Concerns\SignsAsPhone;
use Tests\TestCase;

class MobileOperationsTest extends TestCase
{
    use RefreshDatabase;
    use SignsAsPhone;

    private MockInterface $agent;

    private string $phoneId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agent = Mockery::mock(AgentClient::class);
        $this->agent->shouldReceive('call')->andReturn([])->byDefault();
        $this->agent->shouldReceive('call')->with('sys.versions')->andReturn(['panel_units' => ['panel-web.service']])->byDefault();
        $this->app->instance(AgentClient::class, $this->agent);
        Features::setMobile(true);
        $this->key = P256::generate();
        $this->faceId = P256::generate();
    }

    private function as(User $user, DeviceAbility $ability = DeviceAbility::Manage): void
    {
        $this->phoneId = $this->device($user, $ability)->id;
    }

    /** @param  array<string, mixed>|null  $body */
    private function send(string $method, string $path, ?array $body = null, bool $confirm = false): TestResponse
    {
        return $this->phone($method, '/api/app/v1'.$path, ['device' => $this->phoneId, 'confirm' => $confirm] + ($body === null ? [] : ['body' => json_encode($body)]));
    }

    /** @param  array<string, mixed>  $with */
    private function site(string $domain = 'app.cz', array $with = []): Site
    {
        return Site::acrossClients()->create($with + ['domain' => $domain, 'mode' => 'classic', 'framework' => 'laravel', 'php_version' => '8.4', 'status' => 'active', 'enabled' => true]);
    }

    private function service(string $unit, string $type = 'system', string $state = 'active'): Service
    {
        return Service::create(['unit' => $unit, 'type' => $type, 'load_state' => 'loaded', 'active_state' => $state, 'sub_state' => 'running', 'enabled_state' => 'enabled', 'synced_at' => now()]);
    }

    public function test_a_client_reaches_only_its_own_things_and_nothing_of_the_server(): void
    {
        [$alice, $bob] = Client::factory()->count(2)->create();
        $own = $this->site('alice.cz', ['client_id' => $alice->id]);
        $foreign = $this->site('bob.cz', ['client_id' => $bob->id]);
        $db = Database::acrossClients()->create(['engine' => 'mariadb', 'name' => 'bob', 'client_id' => $bob->id]);
        $issue = SiteErrorIssue::withoutGlobalScopes()->create(['site_id' => $foreign->id, 'fingerprint' => 'x', 'level' => 'error', 'type' => 'E', 'message' => 'm', 'location' => '', 'source' => 'php', 'trace' => [], 'count' => 1, 'first_seen' => now(), 'last_seen' => now(), 'status' => 'open']);
        $this->as(User::factory()->forClient($alice)->create());

        $this->send('GET', '/sites')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.domain', 'alice.cz');
        $this->send('GET', "/sites/{$own->id}")->assertOk();
        foreach (['', '/logs?source=php', '/errors', '/deploys', '/backups'] as $path) {
            $this->send('GET', "/sites/{$foreign->id}{$path}")->assertNotFound()->assertJsonPath('error', 'not_found');
        }
        $this->send('POST', "/sites/{$foreign->id}/restart")->assertNotFound();
        $this->send('POST', "/sites/{$foreign->id}/disable", confirm: true)->assertNotFound();
        // Another client's error is not reached through an own site either.
        $this->send('POST', "/sites/{$own->id}/errors/{$issue->id}", ['status' => 'resolved'])->assertNotFound();
        $this->send('GET', '/databases')->assertJsonCount(0, 'data');
        $this->send('POST', "/databases/{$db->id}/backups")->assertNotFound();
        $this->send('GET', '/services')->assertForbidden()->assertJsonPath('error', 'forbidden');
        $this->send('POST', '/services/'.$this->service('postfix.service')->id.'/restart', confirm: true)->assertForbidden();
        $this->send('GET', '/metrics')->assertForbidden();
        $this->send('GET', '/overview')->assertOk()->assertJsonPath('data.server', null)->assertJsonPath('data.sites.total', 1);
    }

    public function test_the_overview_says_how_the_server_is_and_lives_without_the_agent(): void
    {
        $this->as(User::factory()->create());
        $this->site(with: ['health_ok' => false, 'health_checked_at' => now()]);
        $this->agent->shouldReceive('call')->with('sys.metrics')->once()->andReturn(['cpus' => 4, 'cpu' => ['percent' => 12.5], 'load' => [0.5, 0.4, 0.3], 'memory' => ['used' => 2, 'total' => 8],
            'filesystems' => [['mount' => '/', 'total' => 100, 'used' => 91, 'free' => 9]], 'uptime_seconds' => 90061]);
        $this->send('GET', '/overview')->assertOk()->assertJsonPath('data.server.cpu_percent', 12.5)->assertJsonPath('data.server.uptime_seconds', 90061)
            ->assertJsonPath('data.sites.failing', 1)->assertJsonPath('data.attention.0.level', 'danger');

        $this->travel(1)->minutes();
        $this->agent->shouldReceive('call')->with('sys.metrics')->andThrow(new AgentException('unreachable', 'down'));
        $this->send('GET', '/overview')->assertOk()->assertJsonPath('data.server', null);
    }

    /** @return array<string, list<array<string, mixed>|null>> the targets by key, in the order of the answer */
    private function targets(): array
    {
        $out = [];
        foreach ($this->send('GET', '/overview')->assertOk()->json('data.attention') as $i) {
            $this->assertArrayHasKey('target', $i);
            $out[$i['key']][] = $i['target'];
        }

        return $out;
    }

    public function test_what_needs_attention_says_where_it_is_dealt_with(): void
    {
        config(['panel.version' => '1.0.0']);
        Setting::put(PanelRelease::SETTING, ['version' => '1.1.0', 'url' => 'https://github.com/a/b', 'published_at' => '2026-12-01T00:00:00Z']);
        Cache::put('server.dns', array_map(fn (array $r) => $r + ['key' => $r['name'], 'want' => '203.0.113.5', 'now' => '', 'ok' => false, 'note' => ''],
            [['name' => 'panel.firma.cz', 'type' => 'A'], ['name' => 'panel.jinde.cz', 'type' => 'A'], ['name' => '203.0.113.5', 'type' => 'PTR']]), 600);
        $zone = DnsZone::create(['domain' => 'firma.cz', 'provider' => 'local']);
        $down = $this->site('dolu.cz', ['health_ok' => false, 'health_checked_at' => now()]);
        $down2 = $this->site('dolu2.cz', ['health_ok' => false, 'health_checked_at' => now()]);
        $failed = $this->site('chyba.cz', ['status' => 'failed']);
        $off = $this->site('vypnuty.cz', ['enabled' => false]);
        $service = $this->service('postfix.service', state: 'failed');
        Certificate::create(['domain' => 'app.cz', 'mode' => 'auto', 'status' => 'missing']);
        foreach ([[$off, 5], [$down, 1]] as [$site, $hours]) {
            Deployment::create(['site_id' => $site->id, 'release' => "r{$hours}", 'status' => 'failed', 'started_at' => now()->subHours($hours)]);
        }
        $this->agent->shouldReceive('call')->with('sys.metrics')->andReturn(['cpus' => 1, 'load' => [9, 9, 9], 'memory' => ['used' => 99, 'total' => 100], 'filesystems' => [['mount' => '/', 'total' => 100, 'used' => 96, 'free' => 4]]]);
        $this->as(User::factory()->create(), DeviceAbility::Read);
        $this->assertContains('attention_targets', $this->send('GET', '/session')->assertOk()->json('data.features'));

        $t = $this->targets();
        $site = fn (Site $s, string $screen = 'site') => ['screen' => $screen, 'site_id' => $s->id];
        $this->assertSame([$site($down), $site($down2)], $t['site_down']);
        $this->assertSame([$site($failed)], $t['site_failed']);
        $this->assertSame([$site($off)], $t['site_off']);
        $this->assertSame([$site($down, 'deploys'), $site($off, 'deploys')], $t['deploy_failed']); // the newest first
        $this->assertSame([['screen' => 'services', 'service' => (string) $service->id]], $t['service_failed']);
        $this->assertSame([['screen' => 'certificates', 'domain' => 'app.cz']], $t['certificate_missing']);
        $this->assertSame([['screen' => 'updates']], $t['panel_update']);
        $this->assertSame([['screen' => 'dns', 'zone' => (string) $zone->id], null, null], $t['server_dns']);
        foreach (['disk_full', 'memory_low', 'server_overloaded'] as $key) {
            $this->assertSame([['screen' => 'system']], $t[$key], $key);
        }
        $levels = array_column($this->send('GET', '/overview')->json('data.attention'), 'level');
        $sorted = $levels;
        usort($sorted, fn ($a, $b) => array_search($a, ['danger', 'warning', 'info'], true) <=> array_search($b, ['danger', 'warning', 'info'], true));
        $this->assertSame($sorted, $levels);
    }

    /** @param  array<string, mixed>  $with */
    private function backupTask(string $op, ?Model $subject, int $minutesAgo, array $with = []): void
    {
        AgentTask::create($with + ['op' => $op, 'status' => 'done', 'title' => 't', 'done_title' => 'd', 'subject_type' => $subject?->getMorphClass(), 'subject_id' => $subject?->getKey(),
            'started_at' => now()->subMinutes($minutesAgo + 1), 'finished_at' => now()->subMinutes($minutesAgo)]);
    }

    public function test_failed_backups_are_reported_until_one_succeeds(): void
    {
        Features::setGames(true);
        $client = Client::factory()->create();
        [$timer, $manual, $fixed] = [$this->site('a.cz', ['client_id' => $client->id]), $this->site('b.cz'), $this->site('c.cz')];
        $db = Database::acrossClients()->create(['engine' => 'mariadb', 'name' => 'shop', 'client_id' => $client->id]);
        $lone = Database::create(['engine' => 'mariadb', 'name' => 'rucni']);
        $game = GameServer::create(['name' => 'Parta', 'game' => 'factorio', 'flavor' => 'stable', 'version' => '2.1.24', 'port' => 34197, 'memory_mb' => 1024, 'cpu_percent' => 0, 'status' => 'active']);
        $ago = fn (int $minutes) => now()->subMinutes($minutes)->getTimestamp();
        $this->agent->shouldReceive('call')->with('backup.runs')->andReturn(['runs' => [
            ['domain' => 'a.cz', 'at' => $ago(60), 'ok' => false, 'error' => 'disk full'],
            ['domain' => 'b.cz', 'at' => $ago(60), 'ok' => true],
            ['domain' => 'c.cz', 'at' => $ago(60), 'ok' => false, 'error' => 'x'],
            ['domain' => 'smazany.cz', 'at' => $ago(60), 'ok' => false, 'error' => 'x'],
            ['engine' => 'mariadb', 'name' => 'shop', 'at' => $ago(60), 'ok' => false, 'made' => true, 'error' => 'timeout'],
        ]]);
        $this->backupTask('site.backup', $manual, 90, ['status' => 'failed', 'error' => 'an older failure']);
        $this->backupTask('site.backup', $fixed, 5);
        $this->backupTask('db.backup', $lone, 5 * 1440, ['status' => 'failed', 'error' => 'x']); // no schedule, nobody tried again
        $this->backupTask('game.backup', $game, 10, ['status' => 'failed', 'error' => 'nejde to']);
        $this->backupTask('server.backup', null, 20, ['output' => ['backup' => 'x', 'mail' => [['domain' => 'firma.cz', 'error' => 'boom']]]]);

        $this->as(User::factory()->create());
        $t = $this->targets();
        $this->assertSame([['screen' => 'game', 'game_id' => $game->id], null, ['screen' => 'backups', 'site_id' => $timer->id], ['screen' => 'databases', 'database_id' => $lone->id]], $t['backup_failed']);
        $this->assertSame([['screen' => 'databases', 'database_id' => $db->id]], $t['backup_copy_failed']);
        $items = collect($this->send('GET', '/overview')->json('data.attention'));
        $this->assertStringContainsString('disk full', $items->firstWhere('title', 'Záloha webu a.cz selhala')['detail']);
        $this->assertStringContainsString('firma.cz: boom', $items->firstWhere('title', 'Záloha serveru selhala')['detail']);

        [$this->key, $this->faceId] = [P256::generate(), P256::generate()]; // another phone
        $this->as(User::factory()->forClient($client)->create());
        $this->assertSame(['backup_failed' => [['screen' => 'backups', 'site_id' => $timer->id]], 'backup_copy_failed' => [['screen' => 'databases', 'database_id' => $db->id]]], $this->targets());
        // What the storage or the server said is not the client's.
        $answer = (string) $this->send('GET', '/overview')->getContent();
        $this->assertStringNotContainsString('disk full', $answer);
        $this->assertStringNotContainsString('timeout', $answer);
    }

    public function test_a_crashed_game_server_is_reported_to_its_owner(): void
    {
        Features::setGames(true);
        $client = Client::factory()->create();
        $game = fn (string $name, int $port, ?int $owner = null) => GameServer::acrossClients()->create(['name' => $name, 'game' => 'factorio', 'flavor' => 'stable', 'version' => '2.1.24', 'port' => $port, 'memory_mb' => 1024, 'cpu_percent' => 0, 'status' => 'active'])
            ->forceFill(['client_id' => $owner]);
        [$own, $other] = [$game('Moje', 34197, $client->id), $game('Cizi', 34198)];
        $own->save();
        $this->agent->shouldReceive('call')->with('game.crashes')->andReturn(['crashes' => [
            ['id' => $own->id, 'count' => 1, 'last' => now()->subHour()->getTimestamp(), 'result' => 'oom-kill', 'down' => false],
            ['id' => $other->id, 'count' => 4, 'last' => now()->subMinute()->getTimestamp(), 'result' => 'exit-code', 'down' => true],
        ]]);
        $this->as(User::factory()->create());
        $this->assertSame([['screen' => 'game', 'game_id' => $other->id], ['screen' => 'game', 'game_id' => $own->id]], $this->targets()['game_crashed']);
        [$this->key, $this->faceId] = [P256::generate(), P256::generate()]; // another phone
        $this->as(User::factory()->forClient($client)->create());
        $items = $this->send('GET', '/overview')->json('data.attention');
        $this->assertSame([['warning', 'Herní server Moje spadl a znovu se spustil']], array_map(fn ($i) => [$i['level'], $i['title']], $items));
        $this->assertStringContainsString('paměť', $items[0]['detail']);

        Features::setGames(false);
        $this->assertSame([], $this->targets());
    }

    public function test_an_item_no_screen_deals_with_has_no_target(): void
    {
        $this->as(User::factory()->create());
        $this->agent->shouldReceive('call')->with('sys.metrics')->andThrow(new AgentException('unreachable', 'down'));
        $this->assertSame([null], $this->targets()['agent_down']);
    }

    public function test_a_client_is_never_sent_to_the_administrators_screens(): void
    {
        $client = Client::factory()->create();
        $own = $this->site('alice.cz', ['client_id' => $client->id, 'health_ok' => false, 'health_checked_at' => now()]);
        $this->site('bob.cz', ['client_id' => Client::factory()->create()->id, 'health_ok' => false, 'health_checked_at' => now()]);
        $this->service('postfix.service', state: 'failed');
        foreach (['alice.cz', 'bob.cz'] as $domain) {
            Certificate::create(['domain' => $domain, 'mode' => 'auto', 'status' => 'expiring', 'not_after' => now()->addDays(5)]);
        }
        $this->as(User::factory()->forClient($client)->create());
        $target = ['screen' => 'site', 'site_id' => $own->id];
        $this->assertSame(['site_down' => [$target], 'certificate_expiring' => [$target]], $this->targets());
    }

    /** The keys are the app's: each one is described, so none is added or renamed unnoticed. */
    public function test_every_kind_of_attention_is_documented(): void
    {
        preg_match_all("/\\\$add\\('([a-z_]+)'/", (string) file_get_contents(app_path('Support/Attention.php')), $m);
        $keys = [...array_diff($m[1], ['certificate_']), 'certificate_expired', 'certificate_missing', 'certificate_expiring', 'runtime_eol', 'runtime_expiring', 'runtime_available'];
        $this->assertGreaterThan(15, count($keys));
        foreach (['docs/openapi-app.yaml', 'docs-site/developers/mobile-api.md', 'docs-site/en/developers/mobile-api.md'] as $file) {
            $text = (string) file_get_contents(base_path('../'.$file));
            foreach ($keys as $key) {
                $this->assertStringContainsString($key, $text, $file);
            }
        }
    }

    public function test_a_restart_runs_in_the_background_and_can_be_followed(): void
    {
        $site = $this->site();
        $this->as(User::factory()->create(), DeviceAbility::Operate);
        $this->agent->shouldReceive('call')->once()->with('site.restart', ['domain' => 'app.cz', 'workers' => true])->andReturn(['restarted' => ['php']]);
        $id = $this->send('POST', "/sites/{$site->id}/restart")->assertStatus(202)->assertJsonPath('data.task.site_id', $site->id)->json('data.task.id');
        $this->send('GET', "/tasks/{$id}")->assertOk()->assertJsonPath('data.status', 'done')->assertJsonPath('data.detail', 'php');

        AgentTask::create(['op' => 'site.restart', 'status' => 'running', 'title' => 't', 'done_title' => 'd', 'subject_type' => $site->getMorphClass(), 'subject_id' => $site->id, 'started_at' => now(), 'job_id' => 'x']);
        $this->send('POST', "/sites/{$site->id}/restart")->assertConflict()->assertJsonPath('error', 'conflict');
    }

    public function test_a_task_never_shows_its_raw_output_nor_another_users(): void
    {
        $other = User::factory()->create();
        $client = User::factory()->forClient()->create();
        $make = fn (User $u) => AgentTask::create(['op' => 'x', 'status' => 'done', 'title' => 't', 'done_title' => 'd', 'user_id' => $u->id, 'output' => ['password' => 'tajne'], 'started_at' => now(), 'finished_at' => now()]);
        [$own, $foreign] = [$make($client), $make($other)];
        $this->as($client);
        $this->assertStringNotContainsString('tajne', (string) $this->send('GET', "/tasks/{$own->id}")->assertOk()->getContent());
        $this->send('GET', "/tasks/{$foreign->id}")->assertNotFound();
        $this->send('GET', '/tasks')->assertJsonCount(1, 'data');
    }

    public function test_switching_a_site_off_needs_a_confirmation_and_the_state_is_checked(): void
    {
        $site = $this->site();
        $this->as(User::factory()->create(), DeviceAbility::Operate);
        $this->agent->shouldReceive('call')->once()->with('site.disable', ['domain' => 'app.cz'])->andReturn([]);
        $this->send('POST', "/sites/{$site->id}/disable")->assertStatus(428);
        $this->send('POST', "/sites/{$site->id}/disable", confirm: true)->assertStatus(202);
        $this->assertFalse($site->fresh()->enabled);
        $this->send('POST', "/sites/{$site->id}/disable", confirm: true)->assertConflict();
        $this->send('POST', "/sites/{$site->id}/restart")->assertConflict();
        $this->send('POST', "/sites/{$site->id}/deploys")->assertConflict();
        $this->send('POST', "/sites/{$site->id}/enable")->assertStatus(202);
        $this->assertTrue($site->fresh()->enabled);
    }

    public function test_a_deploy_its_log_and_a_rollback(): void
    {
        $site = $this->site();
        $this->as(User::factory()->create(), DeviceAbility::Operate);
        $history = ['deploys' => [['id' => 'r3', 'status' => 'success', 'started' => now()->toIso8601String(), 'finished' => now()->toIso8601String(), 'ref' => 'v3', 'commit' => 'abc', 'error' => null]],
            'releases' => ['r1', 'r2', 'r3'], 'current' => 'r3', 'config' => ['repo' => 'git@x:y', 'branch' => 'main'], 'running' => false];
        $this->agent->shouldReceive('call')->with('deploy.history', ['domain' => 'app.cz'])->andReturn($history);
        $this->send('GET', "/sites/{$site->id}/deploys")->assertOk()->assertJsonPath('data.rollback_to', ['r2', 'r1'])->assertJsonPath('data.branch', 'main')->assertJsonPath('data.deploys.0.ref', 'v3');

        $this->agent->shouldReceive('call')->once()->with('deploy.run', ['domain' => 'app.cz', 'ref' => 'v4'])->andReturn([]);
        $this->send('POST', "/sites/{$site->id}/deploys", ['ref' => 'v4'])->assertStatus(202)->assertJsonPath('data.release', 'r3');
        $this->send('POST', "/sites/{$site->id}/deploys", ['ref' => '../etc'])->assertUnprocessable()->assertJsonPath('error', 'invalid')->assertJsonStructure(['errors' => ['ref']]);

        $this->agent->shouldReceive('call')->with('deploy.log', ['domain' => 'app.cz', 'id' => 'r3', 'offset' => 5])->andReturn(['content' => 'ok', 'offset' => 7, 'status' => 'success']);
        $this->send('GET', "/sites/{$site->id}/deploys/r3/log?offset=5")->assertOk()->assertExactJson(['data' => ['text' => 'ok', 'offset' => 7, 'status' => 'success']]);

        $this->agent->shouldReceive('call')->once()->with('deploy.rollback', ['domain' => 'app.cz', 'release' => 'r2'])->andReturn(['current' => 'r2', 'healthy' => true]);
        $this->send('POST', "/sites/{$site->id}/rollback", ['release' => 'r2'])->assertStatus(428);
        foreach (['r3', 'r9'] as $not) {
            $this->send('POST', "/sites/{$site->id}/rollback", ['release' => $not], confirm: true)->assertUnprocessable();
        }
        $this->send('POST', "/sites/{$site->id}/rollback", ['release' => 'r2'], confirm: true)->assertStatus(202)->assertJsonPath('data.task.status', 'done');
    }

    public function test_logs_come_only_from_the_sources_the_site_has(): void
    {
        $site = $this->site();
        $this->as(User::factory()->create(), DeviceAbility::Read);
        $this->agent->shouldReceive('call')->once()->with('site.logs', ['domain' => 'app.cz', 'source' => 'php', 'lines' => 50])->andReturn(['text' => 'řádek']);
        $this->send('GET', "/sites/{$site->id}/logs?source=php&lines=50")->assertOk()->assertJsonPath('data.text', 'řádek');
        $this->send('GET', "/sites/{$site->id}/logs?source=worker")->assertUnprocessable();
        $this->send('GET', "/sites/{$site->id}/logs?source=php&lines=5000")->assertUnprocessable();
    }

    public function test_application_errors_are_listed_and_resolved(): void
    {
        $site = $this->site();
        $issue = SiteErrorIssue::create(['site_id' => $site->id, 'fingerprint' => 'x', 'level' => 'error', 'type' => 'TypeError', 'message' => 'm', 'location' => 'a.php:1', 'source' => 'php', 'trace' => ['#0'], 'count' => 3, 'first_seen' => now(), 'last_seen' => now(), 'status' => 'open']);
        $this->as(User::factory()->create(), DeviceAbility::Operate);
        $this->send('GET', "/sites/{$site->id}/errors")->assertJsonPath('data.0.type', 'TypeError')->assertJsonPath('data.0.count', 3);
        $this->send('POST', "/sites/{$site->id}/errors/{$issue->id}", ['status' => 'nonsense'])->assertUnprocessable();
        $this->send('POST', "/sites/{$site->id}/errors/{$issue->id}", ['status' => 'resolved'])->assertOk();
        $this->assertNotNull($issue->fresh()->resolved_at);
    }

    public function test_a_mirrors_other_server_keeps_no_application_errors(): void
    {
        $site = $this->site();
        $issue = SiteErrorIssue::create(['site_id' => $site->id, 'fingerprint' => 'x', 'level' => 'error', 'type' => 'TypeError', 'message' => 'm', 'location' => 'a.php:1', 'source' => 'php', 'trace' => ['#0'], 'count' => 3, 'first_seen' => now(), 'last_seen' => now(), 'status' => 'open']);
        $this->as(User::factory()->create(), DeviceAbility::Operate);
        Cache::forget('mirror.status');
        $this->agent->shouldReceive('call')->with('mirror.status')->andReturn(['role' => 'standby', 'node_id' => 'node-aaaaaaaaaaaa', 'status' => []]);

        $this->send('GET', "/sites/{$site->id}/errors")->assertOk()->assertJsonPath('data', []);
        $this->send('POST', "/sites/{$site->id}/errors/{$issue->id}", ['status' => 'resolved'])->assertConflict()->assertJsonPath('error', 'conflict');
        $this->send('POST', "/sites/{$site->id}/errors/resolve")->assertConflict();
        $this->send('GET', "/sites/{$site->id}")->assertJsonPath('data.errors_elsewhere', true)->assertJsonPath('data.open_errors', 0);
        $this->assertSame('open', $issue->fresh()->status);
    }

    public function test_application_errors_are_resolved_and_deleted_at_once(): void
    {
        $site = $this->site();
        $make = fn (string $fp, string $status = 'open') => SiteErrorIssue::create(['site_id' => $site->id, 'fingerprint' => $fp, 'level' => 'error', 'type' => 'E', 'message' => 'm', 'location' => '', 'source' => 'php', 'trace' => [], 'count' => 3, 'first_seen' => now(), 'last_seen' => now(), 'status' => $status]);
        [$a, $b, $c] = [$make('a'), $make('b'), $make('c', 'ignored')];
        $path = "/sites/{$site->id}/errors";

        $this->as(User::factory()->create(), DeviceAbility::Operate);
        $this->assertContains('error_cleanup', $this->send('GET', '/session')->json('data.features'));
        $this->send('POST', $path.'/resolve')->assertOk()->assertJsonPath('data.changed', 2);
        $this->send('DELETE', $path.'?all=1', confirm: true)->assertForbidden();

        MobileDevice::acrossUsers()->whereKey($this->phoneId)->update(['ability' => DeviceAbility::Manage]);
        $this->send('DELETE', $path.'?all=1')->assertStatus(428);
        foreach (['', '?ids=', '?ids=1;2', '?all=0', "?ids={$a->id}&all=1", '?ignored=1'] as $query) {
            $this->send('DELETE', $path.$query, confirm: true)->assertUnprocessable();
        }
        $this->send('DELETE', $path."?ids={$a->id}", confirm: true)->assertOk()->assertJsonPath('data.changed', 1);
        $this->assertSame([$b->id, $c->id], SiteErrorIssue::orderBy('id')->pluck('id')->all());
        $this->send('DELETE', $path.'?all=1', confirm: true)->assertOk()->assertJsonPath('data.changed', 1);
        $this->assertSame([$c->id], SiteErrorIssue::pluck('id')->all());
        $this->send('DELETE', $path.'?all=1&ignored=1', confirm: true)->assertOk()->assertJsonPath('data.changed', 1);
    }

    public function test_restoring_and_deleting_backups_needs_full_management_and_a_confirmation(): void
    {
        $site = $this->site();
        $file = 'app.cz-20261226T020000Z.tar.gz';
        $user = User::factory()->create();
        $this->agent->shouldReceive('call')->with('site.backups', ['domain' => 'app.cz'])->andReturn(['backups' => [['file' => $file, 'size' => 5, 'created' => '2026-12-26T02:00:00Z']]]);
        $this->as($user, DeviceAbility::Operate);
        $this->send('GET', "/sites/{$site->id}/backups")->assertOk()->assertJsonPath('data.backups.0.file', $file);
        $this->send('POST', "/sites/{$site->id}/backups/{$file}/restore", ['files' => true, 'databases' => false], confirm: true)->assertForbidden()->assertJsonPath('ability', 'manage');

        [$this->key, $this->faceId] = [P256::generate(), P256::generate()];
        $this->as($user);
        $this->agent->shouldReceive('call')->once()->with('site.restore', ['domain' => 'app.cz', 'backup' => $file, 'files' => true, 'databases' => [], 'confirm' => 'app.cz'])->andReturn(['job_id' => 'j1']);
        $url = "/sites/{$site->id}/backups/{$file}";
        $this->send('POST', $url.'/restore', ['files' => true, 'databases' => false])->assertStatus(428);
        $this->send('POST', $url.'/restore', [], confirm: true)->assertUnprocessable();
        $this->send('POST', $url.'/restore', ['files' => false, 'databases' => false], confirm: true)->assertUnprocessable();
        $this->send('POST', "/sites/{$site->id}/backups/other.cz-20261226T020000Z.tar.gz/restore", ['files' => true, 'databases' => false], confirm: true)->assertUnprocessable();
        $this->send('POST', $url.'/restore', ['files' => true, 'databases' => false], confirm: true)->assertStatus(202)->assertJsonPath('data.task.status', 'running');

        $this->agent->shouldReceive('call')->once()->with('site.backup_delete', ['domain' => 'app.cz', 'backup' => $file])->andReturn([]);
        $this->send('DELETE', $url)->assertStatus(428);
        $this->send('DELETE', $url, confirm: true)->assertNoContent();
    }

    public function test_a_database_is_restored_only_from_its_own_backup(): void
    {
        [$a, $b] = array_map(fn (string $n) => Database::create(['engine' => 'mariadb', 'name' => $n]), ['shop', 'blog']);
        $backup = Backup::create(['database_id' => $b->id, 'file' => 'blog-20261226T020000Z.sql.gz', 'size' => 1, 'taken_at' => now()]);
        $this->as(User::factory()->create());
        $this->send('POST', "/databases/{$a->id}/backups/{$backup->id}/restore", confirm: true)->assertNotFound();
        $this->agent->shouldReceive('call')->once()->with('db.restore', ['engine' => 'mariadb', 'name' => 'blog', 'backup' => $backup->file, 'confirm' => 'blog'])->andReturn(['job_id' => 'j']);
        $this->send('POST', "/databases/{$b->id}/backups/{$backup->id}/restore", confirm: true)->assertStatus(202);
    }

    public function test_services_do_what_their_state_allows_and_the_panels_own_never_stop(): void
    {
        $postfix = $this->service('postfix.service');
        $panel = $this->service('panel-web.service', 'web');
        $this->as(User::factory()->create());
        $this->agent->shouldReceive('call')->with('sys.services')->andReturn(array_map(fn (string $u) => ['unit' => $u, 'load' => 'loaded', 'active' => 'active', 'sub' => 'running'], ['postfix.service', 'panel-web.service']));
        $list = collect($this->send('GET', '/services')->assertOk()->json('data'))->keyBy('unit');
        $this->assertSame(['stop', 'restart'], $list['postfix.service']['actions']);
        $this->assertSame(['restart', 'reload'], $list['panel-web.service']['actions']);
        $this->assertTrue($list['panel-web.service']['panel']);

        $this->send('POST', "/services/{$postfix->id}/start")->assertConflict();
        $this->send('POST', "/services/{$postfix->id}/restart")->assertStatus(428);
        $this->send('POST', "/services/{$panel->id}/stop", confirm: true)->assertConflict();
        $this->agent->shouldReceive('call')->once()->with('service.stop', ['service' => 'system', 'unit' => 'postfix.service'])->andReturn([]);
        $this->send('POST', "/services/{$postfix->id}/stop", confirm: true)->assertStatus(202);
        // The panel's own unit at once: no task to follow.
        $this->agent->shouldReceive('call')->once()->with('service.reload', ['service' => 'web'])->andReturn([]);
        $this->send('POST', "/services/{$panel->id}/reload")->assertOk()->assertJsonPath('data.task', null);
    }

    public function test_what_the_agent_refuses_is_said_with_a_code(): void
    {
        $site = $this->site();
        $this->as(User::factory()->create());
        foreach (['conflict' => [409, 'conflict'], 'not_found' => [404, 'not_found'], 'invalid_params' => [422, 'invalid'], 'op_failed' => [502, 'operation_failed']] as $code => [$status, $error]) {
            $this->agent->shouldReceive('call')->with('site.backups', Mockery::any())->once()->andThrow(new AgentException($code, 'why'));
            $this->send('GET', "/sites/{$site->id}/backups")->assertStatus($status)->assertJsonPath('error', $error)->assertJsonPath('message', 'why');
        }
    }
}

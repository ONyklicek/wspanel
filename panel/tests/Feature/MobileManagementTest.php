<?php

namespace Tests\Feature;

use App\Enums\DeviceAbility;
use App\Models\AgentTask;
use App\Models\Certificate;
use App\Models\Client;
use App\Models\CronJob;
use App\Models\Database;
use App\Models\DnsZone;
use App\Models\FirewallRule;
use App\Models\GameServer;
use App\Models\Mailbox;
use App\Models\MailDomain;
use App\Models\Site;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Mobile\P256;
use App\Support\Features;
use App\Support\PanelRelease;
use App\Support\RunningTasks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Mockery;
use Mockery\MockInterface;
use Tests\Concerns\SignsAsPhone;
use Tests\TestCase;

/** The mobile API's management: sites and what is in them, databases, DNS, mail, the server, clients. */
class MobileManagementTest extends TestCase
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
        $this->agent->shouldReceive('call')->with('sys.versions')->andReturn(['panel_units' => [], 'php' => [['version' => '8.4', 'installed' => true], ['version' => '8.3', 'installed' => true], ['version' => '8.1', 'installed' => false]],
            'node' => ['24'], 'python' => [], 'db_engines' => ['mariadb'], 'workers' => ['laravel' => ['queue', 'horizon', 'schedule']]])->byDefault();
        $this->app->instance(AgentClient::class, $this->agent);
        Features::setMobile(true);
        Features::setClients(true);
        RunningTasks::forget();
    }

    private function as(User $user, DeviceAbility $ability = DeviceAbility::Manage): void
    {
        $this->key = P256::generate();
        $this->faceId = P256::generate();
        $this->phoneId = $this->device($user, $ability)->id;
    }

    /** @param  array<string, mixed>|string|null  $body  a string = the raw body */
    private function send(string $method, string $path, array|string|null $body = null, bool $confirm = true): TestResponse
    {
        RunningTasks::forget(); // each request is a process of its own

        return $this->phone($method, '/api/app/v1'.$path, ['device' => $this->phoneId, 'confirm' => $confirm]
            + ($body === null ? [] : ['body' => is_string($body) ? $body : json_encode($body)])
            + (is_string($body) ? ['with' => ['Content-Type' => 'application/octet-stream']] : []));
    }

    /** @param  array<string, mixed>  $with */
    private function site(string $domain = 'app.cz', array $with = []): Site
    {
        return Site::acrossClients()->create($with + ['domain' => $domain, 'mode' => 'classic', 'framework' => 'laravel', 'php_version' => '8.4', 'status' => 'active', 'enabled' => true, 'system_user' => 'web1']);
    }

    /** @param  array<string, mixed>  $params */
    private function expects(string $op, array $params, mixed $answer = []): void
    {
        $this->agent->shouldReceive('call')->once()->with($op, $params)->andReturn($answer);
    }

    public function test_another_clients_things_are_not_there_whatever_is_asked(): void
    {
        [$alice, $bob] = Client::factory()->count(2)->create();
        $site = $this->site('bob.cz', ['client_id' => $bob->id]);
        $own = $this->site('alice.cz', ['client_id' => $alice->id]);
        $mail = MailDomain::acrossClients()->create(['domain' => 'bob.cz', 'client_id' => $bob->id, 'webmail' => false, 'autoconfig' => false]);
        $ids = [
            'site' => $site->id,
            'database' => Database::acrossClients()->create(['engine' => 'mariadb', 'name' => 'bob', 'client_id' => $bob->id])->id,
            'zone' => DnsZone::acrossClients()->forceCreate(['domain' => 'bob.cz', 'provider' => 'local', 'client_id' => $bob->id])->id,
            'domain' => $mail->id,
            'mailbox' => Mailbox::withoutGlobalScopes()->create(['mail_domain_id' => $mail->id, 'local_part' => 'info', 'quota_mb' => 100, 'enabled' => true])->id,
            'job' => CronJob::withoutGlobalScopes()->create(['site_id' => $site->id, 'agent_id' => 1, 'kind' => 'php', 'args' => ['x.php'], 'schedule' => '0 3 * * *'])->id,
            'game' => GameServer::acrossClients()->forceCreate(['name' => 'Bob', 'game' => 'minecraft', 'flavor' => 'paper', 'version' => '1.21.10', 'port' => 25565, 'memory_mb' => 2048, 'status' => 'active', 'client_id' => $bob->id])->id,
        ];
        Features::setGames(true);
        $this->as(User::factory()->forClient($alice)->create());
        $checked = 0;
        foreach (Route::getRoutes()->getRoutes() as $route) {
            preg_match_all('/\{(\w+)\}/', $route->uri(), $m);
            if (! str_starts_with($route->uri(), 'api/app/') || ! isset($ids[$m[1][0] ?? ''])) {
                continue;
            }
            $path = preg_replace_callback('/\{(\w+)\}/', fn ($x) => (string) ($ids[$x[1]] ?? ['key' => 'APP_NAME', 'worker' => 'queue', 'file' => 'bob.cz-20260101T000000Z.tar.gz', 'release' => 'r1'][$x[1]] ?? 1), substr($route->uri(), strlen('api/app/v1')));
            $answer = $this->send($route->methods()[0], $path);
            // Exactly what a thing that does not exist answers (some check the body first).
            $none = $this->send($route->methods()[0], preg_replace('/\d+/', '999999', $path, 1));
            $this->assertContains($answer->getStatusCode(), str_ends_with($path, '/client') ? [403] : [404, 422], $route->methods()[0].' '.$path);
            $this->assertSame([$none->getStatusCode(), str_replace('999999', '?', (string) $none->json('message'))], [$answer->getStatusCode(), preg_replace('/\d+$/', '?', (string) $answer->json('message'))], $route->methods()[0].' '.$path);
            $checked++;
        }
        $this->assertGreaterThan(60, $checked);
        // Nor another site's job through an own site.
        $this->send('DELETE', "/sites/{$own->id}/cron/{$ids['job']}")->assertNotFound();
        $this->agent->shouldNotHaveReceived('call', ['cron.delete']);
    }

    public function test_the_server_and_the_clients_are_the_administrators(): void
    {
        $this->as(User::factory()->forClient()->create());
        $checked = 0;
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (preg_match('~^api/app/v1/(server|clients)~', $route->uri())) {
                $this->send($route->methods()[0], preg_replace('/\{\w+\}/', '1', substr($route->uri(), strlen('api/app/v1'))))->assertForbidden();
                $checked++;
            }
        }
        $this->assertGreaterThan(20, $checked);
    }

    public function test_changes_need_management_and_a_confirmation(): void
    {
        $site = $this->site();
        $this->as(User::factory()->create(), DeviceAbility::Operate);
        $this->send('PUT', "/sites/{$site->id}/php", ['settings' => []])->assertForbidden()->assertJsonPath('error', 'ability_required');
        $this->send('GET', "/sites/{$site->id}/files/content?path=.env")->assertForbidden()->assertJsonPath('error', 'ability_required');
        $this->send('GET', "/sites/{$site->id}/environment")->assertForbidden();
        $this->as(User::factory()->create());
        foreach ([['DELETE', "/sites/{$site->id}"], ['PUT', "/sites/{$site->id}/ssh"], ['POST', '/server/reboot'], ['POST', '/server/firewall'], ['PUT', "/sites/{$site->id}/files/content?path=a"], ['POST', "/sites/{$site->id}/cron"]] as [$method, $path]) {
            $this->send($method, $path, confirm: false)->assertStatus(428);
        }
        // Everything that changes something is confirmed, but for the few that take nothing away.
        $without = collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => str_starts_with((string) $r->getName(), 'api.app.') && $r->methods()[0] !== 'GET'
            && str_contains(implode(' ', $r->gatherMiddleware()), 'DeviceMay:manage') && ! str_contains(implode(' ', $r->gatherMiddleware()), 'ConfirmedOnDevice'))->map->getName()->values()->sort()->values()->all();
        $this->assertSame(['api.app.dns.recommended', 'api.app.games.console.send', 'api.app.sites.deploy-key', 'api.app.sites.dns.fill', 'api.app.sites.store'], $without);
    }

    public function test_a_site_is_made_of_what_the_server_and_the_package_offer(): void
    {
        $this->as(User::factory()->create());
        $this->send('GET', '/sites/options')->assertOk()->assertJsonPath('data.modes.0.id', 'classic')->assertJsonPath('data.modes.0.versions', ['8.4', '8.3'])->assertJsonPath('data.database_engines.0.id', 'mariadb');
        $new = ['domain' => 'Novy.CZ', 'mode' => 'classic', 'framework' => 'laravel', 'version' => '8.4'];
        foreach ([['version' => '8.1'], ['mode' => 'python'], ['framework' => 'x'], ['domain' => 'a b'], ['workers' => ['queue', 'horizon']], ['workers' => ['x']], ['client_id' => 99], ['dns' => 'cloudflare'], ['dns' => 'zone'],
            ['database' => ['engine' => 'mongodb']], ['database' => ['engine' => 'mariadb', 'name' => '1x']], ['mode' => ['classic']]] as $wrong) {
            $this->send('POST', '/sites', $wrong + $new)->assertStatus(422)->assertJsonPath('error', 'invalid');
        }
        $this->assertSame(0, Site::query()->count());
        $this->agent->shouldReceive('call')->with('site.create', Mockery::on(fn ($p) => $p['domain'] === 'novy.cz'))->once()->andReturn(['domain' => 'novy.cz', 'mode' => 'classic', 'user' => 'web9', 'php_version' => '8.4']);
        $id = $this->send('POST', '/sites', $new)->assertStatus(202)->assertJsonPath('data.task.op', 'site.create')->json('data.id');
        $this->assertSame('novy.cz', Site::findOrFail($id)->domain);
        $this->send('POST', '/sites', $new)->assertStatus(422)->assertJsonValidationErrorFor('domain');

        $client = Client::factory()->create();
        $client->update(['overrides' => ['allowed_modes' => ['node']]]);
        $this->as(User::factory()->forClient($client)->create());
        $this->send('POST', '/sites', ['domain' => 'jiny.cz'] + $new)->assertStatus(422)->assertJsonValidationErrorFor('mode');
        $this->send('POST', '/sites', ['domain' => 'jiny.cz', 'client_id' => $client->id] + $new)->assertStatus(422)->assertJsonValidationErrorFor('client_id');
    }

    public function test_a_site_is_removed_in_the_background(): void
    {
        $site = $this->site();
        $this->as(User::factory()->create());
        $this->expects('site.delete', ['domain' => 'app.cz', 'confirm' => 'app.cz']);
        $this->send('DELETE', "/sites/{$site->id}")->assertStatus(202)->assertJsonPath('data.task.status', 'done');
        $this->assertNull($site->fresh());
    }

    public function test_what_a_site_runs_on_and_how_it_is_reached(): void
    {
        $site = $this->site(with: ['edge_settings' => ['aliases' => ['www.app.cz'], 'hsts' => true]]);
        $this->as(User::factory()->create());
        $this->send('GET', "/sites/{$site->id}/settings")->assertOk()->assertJsonPath('data.version', '8.4')->assertJsonPath('data.edge.aliases', ['www.app.cz'])->assertJsonPath('data.ssh.access', 'off');

        $this->expects('site.set_version', ['domain' => 'app.cz', 'version' => '8.3'], ['php_version' => '8.3', 'mode' => 'classic', 'framework' => 'laravel']);
        $this->send('PUT', "/sites/{$site->id}/version", ['version' => '8.3'])->assertStatus(202)->assertJsonPath('data.task.status', 'done');
        $this->send('PUT', "/sites/{$site->id}/version", ['version' => '8.1'])->assertStatus(422);
        $this->send('PUT', "/sites/{$site->id}/mode", ['mode' => 'classic', 'framework' => 'laravel', 'version' => '8.4'])->assertConflict();

        // Only what is sent changes.
        $this->agent->shouldReceive('call')->once()->with('site.edge', Mockery::on(fn ($p) => $p['aliases'] === ['www.app.cz'] && $p['hsts'] === true && $p['allow_ips'] === ['10.0.0.0/8']))->andReturn(['edge' => ['aliases' => ['www.app.cz'], 'allow_ips' => ['10.0.0.0/8'], 'hsts' => true]]);
        $this->send('PATCH', "/sites/{$site->id}/edge", ['allow_ips' => ['10.0.0.0/8']])->assertOk()->assertJsonPath('data.edge.allow_ips', ['10.0.0.0/8']);
        foreach ([['allow_ips' => ['x']], ['auth_mode' => 'site', 'auth_user' => 'u'], ['headers' => [['name' => 'X', 'value' => 'a"b']]], ['aliases' => ['a b']], ['redirects' => [['from' => 'x', 'to' => '/', 'code' => 301]]]] as $wrong) {
            $this->send('PATCH', "/sites/{$site->id}/edge", $wrong)->assertStatus(422);
        }

        $this->agent->shouldReceive('call')->once()->with('site.php', Mockery::on(fn ($p) => (array) $p['settings'] === ['memory_limit' => '512M', 'session.gc_maxlifetime' => '7200']))->andReturn(['settings' => ['memory_limit' => '512M']]);
        $this->send('PUT', "/sites/{$site->id}/php", ['settings' => ['memory_limit' => '512M', 'session.gc_maxlifetime' => 7200]])->assertStatus(202)->assertJsonPath('data.task.status', 'done');
        foreach ([['memory_limit' => "1M\nx"], ['session.gc_maxlifetime' => 1], ['open_basedir' => '/'], ['worker_threads' => 4]] as $wrong) {
            $this->send('PUT', "/sites/{$site->id}/php", ['settings' => $wrong])->assertStatus(422);
        }

        $this->send('PUT', "/sites/{$site->id}/tls", ['mode' => 'custom'])->assertStatus(422);
        $this->expects('site.tls', ['domain' => 'app.cz', 'mode' => 'internal']);
        $this->send('PUT', "/sites/{$site->id}/tls", ['mode' => 'internal'])->assertStatus(202);
        $this->assertSame('internal', $site->fresh()->tls_mode);
    }

    public function test_ssh_gives_a_generated_password_once(): void
    {
        $site = $this->site();
        $this->as(User::factory()->create());
        $this->send('PUT', "/sites/{$site->id}/ssh", ['access' => 'shell', 'keys' => []])->assertStatus(422)->assertJsonValidationErrorFor('keys');
        $this->send('PUT', "/sites/{$site->id}/ssh", ['access' => 'shell', 'keys' => ["ssh-ed25519 AAAA\nssh-rsa BBBB"]])->assertStatus(422);
        $sent = null;
        $this->agent->shouldReceive('call')->once()->with('ssh.set', Mockery::on(function ($p) use (&$sent) {
            $sent = $p['password'] ?? null;

            return $p['access'] === 'sftp';
        }))->andReturn(['password' => true]);
        $password = $this->send('PUT', "/sites/{$site->id}/ssh", ['access' => 'sftp', 'keys' => [], 'password_mode' => 'generate'])->assertOk()->json('data.password');
        $this->assertNotEmpty($password);
        $this->assertSame($sent, $password);
        $this->assertStringNotContainsString($password, (string) $this->send('GET', "/sites/{$site->id}/settings")->assertJsonPath('data.ssh.password', true)->getContent());
    }

    public function test_deploy_settings_keep_what_is_not_sent(): void
    {
        $site = $this->site();
        $this->as(User::factory()->create());
        $this->agent->shouldReceive('call')->with('deploy.history', Mockery::any())->andReturn(['config' => ['repo' => 'https://github.com/a/b', 'branch' => 'main', 'migrate' => false, 'manual_extensions' => true, 'keep' => 4], 'deploys' => []]);
        $this->send('GET', "/sites/{$site->id}/deploy-settings")->assertOk()->assertJsonPath('data.extensions_auto', false)->assertJsonPath('data.keep', 4);
        $sent = null;
        $this->agent->shouldReceive('call')->with('deploy.config', Mockery::on(function ($p) use (&$sent) {
            $sent = $p;

            return true;
        }))->andReturn([]);
        $this->send('PATCH', "/sites/{$site->id}/deploy-settings", ['branch' => 'release'])->assertOk();
        $this->assertSame(['https://github.com/a/b', 'release', false, 4], [$sent['repo'], $sent['branch'], $sent['migrate'], $sent['keep']]);
        foreach ([['repo' => 'file:///etc'], ['branch' => '-x'], ['keep' => 1], ['commands' => ["a\nb"]]] as $wrong) {
            $this->send('PATCH', "/sites/{$site->id}/deploy-settings", $wrong)->assertStatus(422);
        }
    }

    public function test_files_stay_in_the_site_and_travel_signed(): void
    {
        $site = $this->site();
        $this->as(User::factory()->create());
        $base = "/sites/{$site->id}/files";
        foreach (['../x', '/etc/passwd', 'a/../../b', 'a%5Cb', 'a%00b'] as $path) {
            $this->send('GET', "{$base}?path={$path}")->assertStatus(422);
            $this->send('GET', "{$base}/content?path={$path}")->assertStatus(422);
            $this->send('PUT', "{$base}/content?path={$path}", 'x')->assertStatus(422);
        }
        foreach ([['action' => 'delete', 'path' => '.'], ['action' => 'delete', 'path' => './'], ['action' => 'chmod', 'path' => 'a', 'mode' => '4755'], ['action' => 'rename', 'path' => 'a'], ['action' => 'rename', 'path' => 'a', 'to' => '../b'],
            ['action' => 'compress', 'paths' => ['../a'], 'to' => 'x.zip'], ['action' => 'run', 'path' => 'a']] as $wrong) {
            $this->send('POST', $base, $wrong)->assertStatus(422);
        }
        $this->send('GET', "{$base}/content?path=none.txt")->assertNotFound();
        // More than one transfer holds is refused, by its announced size before it is even read.
        $this->phone('PUT', "/api/app/v1{$base}/content?path=big.bin", ['device' => $this->phoneId, 'confirm' => true, 'with' => ['Content-Length' => '16777217']])
            ->assertStatus(413)->assertJsonPath('error', 'too_large')->assertHeader('X-WSPanel-Signature');
        $this->send('PUT', "{$base}/content?path=big.bin", str_repeat('a', 16 * 1024 * 1024 + 1))->assertStatus(422);
        $this->send('PUT', "{$base}/content?path=a.txt&if_modified=5", "\xff\xfe")->assertStatus(422);
    }

    public function test_a_file_goes_up_and_down_whole(): void
    {
        $dir = sys_get_temp_dir().'/app-files-'.bin2hex(random_bytes(4));
        mkdir($dir);
        config(['agent.artifact_dir' => $dir]);
        $site = $this->site();
        $this->as(User::factory()->create());
        $content = random_bytes(5000);
        $got = null;
        $entry = ['name' => 'a.bin', 'type' => 'file', 'size' => 5000, 'mtime' => 5, 'mode' => '644'];
        $large = ['name' => 'b.bin', 'size' => 20 * 1024 * 1024] + $entry;
        $this->agent->shouldReceive('call')->with('site.files', Mockery::any())->andReturnUsing(function (string $op, array $p) use ($dir, $content, $entry, $large, &$got) {
            if ($p['action'] === 'upload') {
                $got = [$p['path'], $p['replace'], file_get_contents($dir.'/'.$p['upload'])];
            }
            if ($p['action'] === 'download') {
                file_put_contents($dir.'/dl-'.str_repeat('a', 32), $content);
            }

            return match ($p['action']) {
                'list' => ['entries' => [$entry, $large]], 'download' => ['download' => 'dl-'.str_repeat('a', 32)], default => []
            };
        });
        $this->send('PUT', "/sites/{$site->id}/files/content?path=storage/a.bin&replace=1", $content)->assertNoContent();
        $this->assertSame(['storage/a.bin', true, $content], $got);
        $answer = $this->send('GET', "/sites/{$site->id}/files/content?path=a.bin")->assertOk()->assertHeader('X-WSPanel-Signature');
        $this->assertSame($content, $answer->getContent());
        $this->send('GET', "/sites/{$site->id}/files/content?path=b.bin")->assertStatus(422);
        $this->assertSame([], array_diff(scandir($dir) ?: [], ['.', '..'])); // nothing stays behind
        rmdir($dir);
    }

    public function test_the_environment_never_gives_a_secret_and_keeps_the_panels_own(): void
    {
        $site = $this->site();
        $this->as(User::factory()->create());
        $this->agent->shouldReceive('call')->with('env.vars', Mockery::any())->andReturn(['vars' => ['APP_NAME' => 'x', 'API_KEY' => ['set' => true]], 'managed' => ['DB_PASSWORD']]);
        $this->send('GET', "/sites/{$site->id}/environment")->assertOk()->assertJsonPath('data.variables.APP_NAME', 'x')->assertJsonPath('data.secrets', ['API_KEY' => true])->assertJsonPath('data.managed', ['DB_PASSWORD']);
        $this->send('PUT', "/sites/{$site->id}/environment", ['key' => 'DB_PASSWORD', 'value' => 'x', 'secret' => true])->assertConflict();
        $this->send('DELETE', "/sites/{$site->id}/environment/DB_PASSWORD")->assertConflict();
        $this->send('PUT', "/sites/{$site->id}/environment", ['key' => 'A', 'value' => "x\ny", 'secret' => false])->assertStatus(422);
        $this->send('PUT', "/sites/{$site->id}/environment", ['key' => 'A=B', 'value' => 'x', 'secret' => false])->assertStatus(422);
        $this->send('PUT', "/sites/{$site->id}/environment", ['key' => 'APP_NAME', 'value' => ' y ', 'secret' => false])->assertNoContent();
        $this->agent->shouldHaveReceived('call')->withArgs(fn ($op, $p = []) => str_starts_with($op, 'env.') && $op !== 'env.vars' && ($p['vars'] ?? null) === ['APP_NAME' => ' y '])->once();
    }

    public function test_scheduled_jobs_and_workers(): void
    {
        $site = $this->site();
        $this->as(User::factory()->create());
        foreach ([['kind' => 'manage'], ['command' => 'a; rm -rf /'], ['command' => 'a $(b)'], ['schedule' => '* *'], ['schedule' => '']] as $wrong) {
            $this->send('POST', "/sites/{$site->id}/cron", $wrong + ['kind' => 'artisan', 'command' => 'backup:run', 'schedule' => '0 3 * * *'])->assertStatus(422);
        }
        $this->send('POST', "/sites/{$site->id}/workers", ['worker' => 'celery'])->assertStatus(422);
        $this->agent->shouldReceive('call')->once()->with('worker.create', ['domain' => 'app.cz', 'worker' => 'queue'])->andReturn(['unit' => 'x']);
        $this->send('POST', "/sites/{$site->id}/workers", ['worker' => 'queue'])->assertStatus(202)->assertJsonPath('data.task.status', 'done');
        $this->expects('service.restart', ['service' => 'worker', 'domain' => 'app.cz', 'worker' => 'queue']);
        $this->send('POST', "/sites/{$site->id}/processes/restart", ['kind' => 'worker', 'name' => 'queue'], confirm: false)->assertStatus(202);
        $this->send('POST', "/sites/{$site->id}/processes/stop", ['kind' => 'worker', 'name' => 'queue'], confirm: false)->assertStatus(428);
        $this->send('POST', "/sites/{$site->id}/processes/restart", ['kind' => 'worker'])->assertStatus(422);
    }

    public function test_databases(): void
    {
        $this->as(User::factory()->create());
        foreach (['mysql', '1a', 'a-b', 'a'] as $name) {
            $this->send('POST', '/databases', ['engine' => 'mariadb', 'name' => $name])->assertStatus(422);
        }
        $this->expects('db.create', ['engine' => 'mariadb', 'name' => 'shop'], ['password' => 'jednou']);
        $id = $this->send('POST', '/databases', ['engine' => 'mariadb', 'name' => 'shop'])->assertCreated()->assertJsonPath('data.password', 'jednou')->json('data.id');
        $this->send('POST', '/databases', ['engine' => 'mariadb', 'name' => 'shop'])->assertStatus(422)->assertJsonValidationErrorFor('name');
        $this->send('PUT', "/databases/{$id}/schedule", ['frequency' => 'daily', 'keep' => 7])->assertOk();
        $this->assertSame('daily', Database::findOrFail($id)->backup_frequency);
        $this->send('DELETE', "/databases/{$id}")->assertNoContent();
        $this->assertNull(Database::find($id));
    }

    public function test_dns_records_and_a_provider_that_refuses(): void
    {
        $this->as(User::factory()->create());
        $zone = DnsZone::acrossClients()->create(['domain' => 'app.cz', 'provider' => 'cloudflare', 'cloudflare_zone_id' => 'z', 'cloudflare_token' => 'tajny-token']);
        $this->assertStringNotContainsString('tajny-token', (string) $this->send('GET', '/dns')->assertOk()->assertJsonPath('data.0.domain', 'app.cz')->getContent());
        Http::fake(['api.cloudflare.com/*' => Http::response(['success' => false, 'errors' => [['message' => 'Invalid token']]], 403)]);
        $this->send('GET', "/dns/{$zone->id}/records")->assertStatus(502)->assertJsonPath('error', 'operation_failed');
        foreach ([['type' => 'SOA'], ['ttl' => 1], ['values' => []], ['values' => ["a\nb"]], ['name' => 'a b']] as $wrong) {
            $this->send('PUT', "/dns/{$zone->id}/records", $wrong + ['name' => 'www', 'type' => 'A', 'ttl' => 300, 'values' => ['203.0.113.1']])->assertStatus(422);
        }
        $this->send('POST', '/dns', ['domain' => 'app.cz', 'provider' => 'cloudflare', 'cloudflare_token' => 'x'])->assertStatus(422)->assertJsonValidationErrorFor('domain');
        $this->as(User::factory()->forClient()->create());
        $this->send('POST', '/dns', ['domain' => 'jina.cz', 'provider' => 'local'])->assertStatus(422)->assertJsonValidationErrorFor('provider');
    }

    public function test_mailboxes_and_aliases(): void
    {
        $this->as(User::factory()->create());
        $domain = MailDomain::acrossClients()->create(['domain' => 'app.cz', 'webmail' => false, 'autoconfig' => false]);
        $made = $this->send('POST', "/mail/{$domain->id}/mailboxes", ['name' => 'info', 'quota_mb' => 500])->assertCreated()->assertJsonPath('data.address', 'info@app.cz')->json('data');
        $this->assertGreaterThanOrEqual(10, strlen($made['password']));
        $this->assertStringNotContainsString($made['password'], (string) $this->send('GET', "/mail/{$domain->id}")->assertOk()->assertJsonPath('data.mailboxes.0.name', 'info')->getContent());
        $this->send('POST', "/mail/{$domain->id}/mailboxes", ['name' => 'info', 'quota_mb' => 500])->assertStatus(422);
        $this->send('PATCH', "/mailboxes/{$made['id']}", ['forward' => ['to' => ['Info@app.cz']]])->assertStatus(422);
        $this->send('PATCH', "/mailboxes/{$made['id']}", ['enabled' => false])->assertOk()->assertJsonPath('data.enabled', false)->assertJsonPath('data.quota_mb', 500)->assertJsonPath('data.password', null);

        $this->send('PUT', "/mail/{$domain->id}/aliases", ['name' => 'obchod', 'destinations' => ['a@b.cz']])->assertNoContent();
        $this->send('PUT', "/mail/{$domain->id}/aliases", ['name' => '', 'destinations' => ['c@d.cz']])->assertNoContent();
        $this->assertSame(['', 'obchod'], $domain->aliases()->pluck('local_part')->sort()->values()->all());
        $this->send('DELETE', "/mail/{$domain->id}/aliases?name=")->assertNoContent();
        $this->send('DELETE', "/mail/{$domain->id}/aliases?name=neni")->assertNotFound();
        $this->assertSame(['obchod'], $domain->aliases()->pluck('local_part')->all());
    }

    public function test_the_firewall_cannot_lock_the_phone_out(): void
    {
        $this->as(User::factory()->create());
        $rule = fn (int $port, string $action = 'allow') => FirewallRule::create(['to' => "{$port}/tcp", 'port' => $port, 'proto' => 'tcp', 'action' => $action, 'from' => 'Anywhere']);
        [$ssh, $own] = [$rule(22), $rule(8080)];
        $this->agent->shouldReceive('call')->with('fw.list')->andThrow(new AgentException('unreachable', 'down'))->byDefault();
        $this->send('GET', '/server/firewall')->assertOk()->assertJsonPath('data.rules.0.deletable', false)->assertJsonPath('data.rules.1.deletable', true);
        $this->send('DELETE', "/server/firewall/{$ssh->id}")->assertConflict();
        $this->send('DELETE', "/server/firewall/{$own->id}")->assertStatus(202);
        $this->send('POST', '/server/firewall', ['action' => 'allow', 'port' => 70000, 'proto' => 'tcp'])->assertStatus(422);
        $this->send('POST', '/server/firewall', ['action' => 'allow', 'port' => 80, 'proto' => 'tcp', 'from' => '10.0.0.0/99'])->assertStatus(422);
        $this->send('PUT', '/server/panel-access', ['allow' => ['192.0.2.0/24'], 'public_hooks' => true])->assertStatus(422)->assertJsonValidationErrorFor('allow');
        $this->send('PUT', '/server/panel-access', ['allow' => ['127.0.0.0/8'], 'public_hooks' => true])->assertOk()->assertJsonPath('data.allow', ['127.0.0.0/8']);
    }

    public function test_updates_and_a_restart_of_the_server(): void
    {
        $this->as(User::factory()->create());
        $this->agent->shouldReceive('call')->with('sys.updates', [])->andReturn(['packages' => [['name' => 'curl', 'from' => '1', 'to' => '2', 'security' => true]], 'reboot_required' => true, 'auto_security' => true]);
        $this->send('GET', '/server/updates')->assertOk()->assertJsonPath('data.packages.0.name', 'curl')->assertJsonPath('data.reboot.required', true);
        $this->send('POST', '/server/updates', ['what' => 'packages', 'packages' => ['bash']])->assertStatus(422);
        $this->agent->shouldReceive('call')->once()->with('sys.upgrade', Mockery::on(fn ($p) => $p['packages'] === ['curl']))->andReturn(['job_id' => 'j1']);
        $this->send('POST', '/server/updates', ['what' => 'packages', 'packages' => ['curl', 'bash']])->assertStatus(202);
        $this->assertTrue(AgentTask::query()->where('key', 'sys-upgrade')->exists());
        $this->send('POST', '/server/updates', ['what' => 'all'])->assertConflict();

        $this->send('POST', '/server/reboot', ['at' => '25:00'])->assertStatus(422);
        $this->expects('sys.reboot', ['at' => '04:00'], ['scheduled' => '2026-12-28T04:00:00+01:00']);
        $this->send('POST', '/server/reboot', ['at' => '04:00'])->assertStatus(202)->assertJsonPath('data.scheduled_at', '2026-12-28T04:00:00+01:00');
        $this->send('PATCH', '/server', ['hostname' => 'web 1'])->assertStatus(422);
        $this->expects('sys.kill', ['pid' => 42, 'start' => 7, 'signal' => 'TERM']);
        $this->send('POST', '/server/processes/42/kill', ['start' => 7])->assertNoContent();
    }

    public function test_an_ssh_connection_is_seen_and_ended_from_the_phone(): void
    {
        $this->as(User::factory()->create());
        $this->agent->shouldReceive('call')->with('sys.ssh_sessions')->andReturn(['sessions' => [['id' => '12', 'leader' => 400, 'user' => 'root', 'address' => '192.0.2.7', 'tty' => 'pts/0']]]);
        $this->agent->shouldReceive('call')->with('sys.ssh_logins', Mockery::any())->andReturn(['now' => 1, 'logins' => [['at' => 1_798_650_000_000_000, 'user' => 'root', 'address' => '192.0.2.7', 'method' => 'password']]]);
        $this->send('GET', '/server/ssh')->assertOk()->assertJsonPath('data.sessions.0', ['id' => '12', 'leader' => 400, 'user' => 'root', 'address' => '192.0.2.7', 'terminal' => true, 'since' => null, 'site' => null])
            ->assertJsonPath('data.logins.0.method', 'password')->assertJsonPath('data.logins.0.key', null);
        $this->send('POST', '/server/ssh/12/end', ['leader' => 400], confirm: false)->assertStatus(428);
        $this->send('POST', '/server/ssh/12/end')->assertStatus(422);
        $this->expects('sys.ssh_end', ['id' => '12', 'leader' => 400]);
        $this->send('POST', '/server/ssh/12/end', ['leader' => 400])->assertNoContent();
    }

    public function test_the_primary_is_upgraded_before_its_standby_only_when_forced(): void
    {
        config(['panel.version' => '1.2.0', 'panel.release_repo' => 'acme/wspanel']);
        Http::fake(['api.github.com/*' => Http::response(['tag_name' => 'v1.3.0', 'html_url' => 'https://github.com/acme/wspanel/releases/tag/v1.3.0', 'published_at' => '2026-12-28T10:00:00Z'])]);
        PanelRelease::check();
        $this->as(User::factory()->create());
        $this->agent->shouldReceive('call')->with('mirror.status')->andReturn(['role' => 'primary', 'peer' => ['name' => 'LDC2'], 'status' => ['peer' => ['version' => '1.2.0']]]);
        $this->agent->shouldReceive('call')->with('sys.updates', Mockery::any())->andReturn([]);
        $this->agent->shouldReceive('call')->with('panel.upgrade_status')->andReturn(['state' => 'none']);
        $this->agent->shouldReceive('call')->once()->with('panel.upgrade', ['version' => '1.3.0', 'force' => true])->andReturn(['started' => true]);

        $this->send('GET', '/server/updates')->assertOk()->assertJsonPath('data.panel.standby_behind', ['name' => 'LDC2', 'version' => '1.2.0']);
        $this->send('POST', '/server/upgrade')->assertConflict();
        $this->send('POST', '/server/upgrade', ['force' => true])->assertStatus(202);
    }

    public function test_a_new_version_of_the_panel_is_found_from_the_phone(): void
    {
        config(['panel.version' => '1.2.0-rc1', 'panel.release_repo' => 'acme/wspanel']);
        $down = false;
        $release = fn (string $v) => ['tag_name' => "v{$v}", 'html_url' => "https://github.com/acme/wspanel/releases/tag/v{$v}", 'published_at' => '2026-12-28T10:00:00Z'];
        Http::fake([
            'api.github.com/repos/acme/wspanel/releases/latest' => function () use (&$down, $release) {
                return $down ? Http::response('', 503) : Http::response($release('1.1.0'));
            },
            'api.github.com/repos/acme/wspanel/releases?per_page=20' => fn () => Http::response([$release('1.2.0-rc2'), $release('1.1.0')]),
        ]);
        $this->as(User::factory()->create());
        $this->agent->shouldReceive('call')->with('sys.updates', [])->andReturn([]);
        $this->agent->shouldReceive('call')->twice()->with('sys.updates', ['refresh' => true])->andReturn([]);
        $this->send('GET', '/server/updates')->assertOk()->assertJsonPath('data.panel.checkable', true)->assertJsonPath('data.panel.checked_at', null)->assertJsonPath('data.panel.pre_releases', false);

        // Only an older release is out: nothing to offer, and it can be seen that the panel looked.
        $this->send('POST', '/server/updates/refresh')->assertStatus(202);
        $panel = $this->send('GET', '/server/updates')->assertOk()->json('data.panel');
        $this->assertNull($panel['available']);
        $this->assertNull($panel['error']);
        $this->assertNotNull($panel['checked_at']);

        $this->send('PATCH', '/server/updates', ['pre_releases' => 'maybe'])->assertStatus(422);
        $this->send('PATCH', '/server/updates', ['pre_releases' => true])->assertNoContent();
        $this->send('GET', '/server/updates')->assertJsonPath('data.panel.pre_releases', true)->assertJsonPath('data.panel.available', '1.2.0-rc2');
        $this->send('PATCH', '/server/updates', ['pre_releases' => false])->assertNoContent();
        $this->send('GET', '/server/updates')->assertJsonPath('data.panel.pre_releases', false)->assertJsonPath('data.panel.available', null);

        $down = true;
        $this->send('POST', '/server/updates/refresh')->assertStatus(202);
        $this->send('GET', '/server/updates')->assertJsonPath('data.panel.error', 'GitHub: HTTP 503');
    }

    public function test_certificates_say_why_one_is_missing(): void
    {
        $this->as(User::factory()->create());
        $c = Certificate::create(['domain' => 'app.cz', 'mode' => 'auto', 'status' => 'missing']);
        $this->agent->shouldReceive('call')->with('ssl.check', ['domain' => 'app.cz'])->andReturn(['resolves_to' => [], 'server_addresses' => ['203.0.113.1'], 'dns_points_here' => false, 'port_443_open' => true, 'dns_error' => 'NXDOMAIN']);
        $this->send('GET', "/server/certificates/{$c->id}/check")->assertOk()->assertJsonPath('data.dns_error', 'NXDOMAIN')->assertJsonPath('data.port_443_open', true);
    }

    public function test_clients(): void
    {
        $this->as(User::factory()->create());
        $id = $this->send('POST', '/clients', ['name' => 'Firma', 'login_email' => 'a@firma.cz', 'login_password' => 'dlouhe-heslo-1'])->assertCreated()->json('data.id');
        $this->send('POST', '/clients', ['name' => 'Jiná', 'login_email' => 'a@firma.cz', 'login_password' => 'dlouhe-heslo-1'])->assertStatus(422);
        $site = $this->site();
        $this->agent->shouldReceive('call')->with('site.set_group', Mockery::any())->andReturn([]);
        $this->send('PUT', "/sites/{$site->id}/client", ['client_id' => $id])->assertStatus(202)->assertJsonPath('data.task.status', 'done');
        $this->assertSame($id, $site->fresh()->client_id);
        $this->send('DELETE', "/clients/{$id}")->assertConflict();
        $this->send('POST', "/clients/{$id}/suspend")->assertOk();
        $this->send('POST', "/clients/{$id}/suspend")->assertConflict();
        $this->send('POST', "/clients/{$id}/resume")->assertOk();
        $this->send('GET', '/clients')->assertJsonPath('data.0.suspended', false);
        Features::setClients(false);
        $this->send('GET', '/clients')->assertForbidden();
    }
}

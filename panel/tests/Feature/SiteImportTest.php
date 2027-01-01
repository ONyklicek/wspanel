<?php

namespace Tests\Feature;

use App\Actions\Server\ManageImport;
use App\Actions\Server\ManageTransfer;
use App\Livewire\Pages\TransferPage;
use App\Models\Client;
use App\Models\Database;
use App\Models\Site;
use App\Models\SiteTransfer;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

/** Server → Přenos webů → Z jiného serveru: a cPanel's (or any server's) sites moved in over SSH. */
class SiteImportTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array{0: string, 1: array<string, mixed>}> */
    private array $calls = [];

    private bool $trusted = false;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $agent = Mockery::mock(AgentClient::class);
        $agent->shouldReceive('call')->andReturnUsing(fn (string $op, array $params = []) => $this->answer($op, $params));
        $this->app->instance(AgentClient::class, $agent);
        $this->actingAs(User::factory()->create());
    }

    /** @param array<string, mixed> $params */
    private function answer(string $op, array $params): array
    {
        $this->calls[] = [$op, $params];

        return match ($op) {
            'import.key' => ['public_key' => 'ssh-ed25519 AAAA wspanel-import@new'],
            'import.probe' => ($params['trust'] ?? null) === 'SHA256:abc' || $this->trusted ? $this->probe() : ['trusted' => false, 'fingerprints' => ['SHA256:abc'], 'public_key' => 'ssh-ed25519 AAAA wspanel-import@new'],
            'sys.versions' => ['php' => [['version' => '8.3', 'installed' => true], ['version' => '8.4', 'installed' => true]], 'db_engines' => ['mariadb', 'postgresql']],
            'site.create' => ['domain' => $params['domain'], 'mode' => 'classic', 'framework' => $params['framework'], 'php_version' => $params['php_version'] ?? '8.4', 'system_user' => 'web_x'],
            'db.create' => ['password' => 'x'],
            'import.pull_files', 'import.pull_db', 'import.pull_kv' => ['job_id' => 'job-'.count($this->calls)],
            'job.status' => ['status' => 'done', 'output' => ['bytes' => 10]],
            'import.fix_config' => ['wp_config' => true],
            'valkey.set' => ['port' => 301],
            default => [],
        };
    }

    /** @return array<string, mixed> */
    private function probe(): array
    {
        return [
            'trusted' => true, 'panel' => 'cpanel', 'dump' => 'root', 'rsync' => true, 'postgresql' => true, 'redis_port' => 6379,
            'sites' => [
                ['account' => 'jan', 'domain' => 'blog.example.com', 'path' => '/home/jan/public_html', 'php' => '8.1', 'framework' => 'php',
                    'config' => '/home/jan/public_html/wp-config.php', 'aliases' => ['www.blog.example.com'], 'databases' => [['engine' => 'mariadb', 'name' => 'jan_wp1']], 'mailboxes' => 2],
                ['account' => 'jan', 'domain' => 'app.example.com', 'path' => '/home/jan/app/public', 'php' => '8.4', 'framework' => 'laravel', 'project' => '/home/jan/app',
                    'config' => '/home/jan/app/.env', 'aliases' => [], 'databases' => [['engine' => 'postgresql', 'name' => 'jan_app']]],
            ],
            'crons' => [['account' => 'jan', 'line' => '*/5 * * * * php /home/jan/public_html/wp-cron.php']],
        ];
    }

    /** @return list<array<string, mixed>> */
    private function paramsOf(string $op): array
    {
        return array_values(array_map(fn ($c) => $c[1], array_filter($this->calls, fn ($c) => $c[0] === $op)));
    }

    private function drive(SiteTransfer $t): SiteTransfer
    {
        for ($i = 0; $i < 50; $i++) {
            app(ManageTransfer::class)->advance($t->id);
            $t->refresh();
            if (! $t->isBusy()) {
                return $t;
            }
        }
        $this->fail('did not settle at '.$t->currentStep());
    }

    private function ssh(): array
    {
        return ['host' => 'old.example.com', 'port' => 22, 'user' => 'root'];
    }

    public function test_the_ssh_dialog_opens_when_the_servers_key_cannot_be_read(): void
    {
        $this->mock(ManageImport::class, fn ($m) => $m->shouldReceive('publicKey')->andThrow(new AgentException('import.key', 'no key')));
        Livewire::test(TransferPage::class)->call('mountAction', 'sshConnect')
            ->assertSee('klíč se nepodařilo načíst: no key');
    }

    public function test_the_other_servers_key_is_confirmed_before_anything_is_read_from_it(): void
    {
        $page = Livewire::test(TransferPage::class)
            ->call('mountAction', 'sshConnect')->set('mountedActions.0.data.host', 'old.example.com')->call('callMountedAction');
        $page->assertSee('SHA256:abc')->assertSee('ssh-ed25519 AAAA wspanel-import@new');
        $this->assertSame([], $page->get('probe'));

        $page->call('trustHost', 'SHA256:forged');
        $this->assertSame([], $page->get('probe'), 'a fingerprint the server did not show is not taken');

        $page->call('trustHost', 'SHA256:abc')->assertSee('blog.example.com')->assertSee('jan_wp1');
        $this->assertSame('SHA256:abc', collect($this->paramsOf('import.probe'))->last()['trust']);
    }

    public function test_a_wordpress_from_cpanel_comes_with_its_client_database_and_aliases(): void
    {
        [$t] = app(ManageImport::class)->begin($this->ssh(), $this->probe(), ['blog.example.com'], ['clients' => true, 'redis' => true]);
        $t = $this->drive($t);
        $this->assertSame('synced', $t->status, (string) $t->error);

        $client = Client::query()->where('name', 'jan')->firstOrFail();
        $site = Site::acrossClients()->where('domain', 'blog.example.com')->firstOrFail();
        $this->assertSame($client->id, $site->client_id);
        $create = $this->paramsOf('site.create')[0];
        $this->assertSame(['php', 'internal'], [$create['framework'], $create['tls']]);
        $this->assertSame(['www.blog.example.com'], $this->paramsOf('site.edge')[0]['aliases']);

        // The account's prefix goes, the client's comes.
        $this->assertSame('c'.$client->id.'_wp1', $this->paramsOf('db.create')[0]['name']);
        $this->assertTrue(Database::acrossClients()->where('name', 'c'.$client->id.'_wp1')->where('site_id', $site->id)->exists());
        $files = $this->paramsOf('import.pull_files')[0];
        $this->assertSame(['/home/jan/public_html', 'docroot', true, 'old.example.com'], [$files['path'], $files['layout'], $files['env_file'], $files['host']]);
        $db = $this->paramsOf('import.pull_db')[0];
        $this->assertSame(['mariadb', 'root', 'jan_wp1', 'c'.$client->id.'_wp1', 'jan'], [$db['engine'], $db['method'], $db['remote'], $db['name'], $db['account']]);
        $this->assertSame('jan', $files['account'], 'the files are sent as the account there');
        $this->assertSame(['jan'], $db['accounts'], 'root dumps only what no other account claims');
        $this->assertNotEmpty($this->paramsOf('import.fix_config'));
        $this->assertFalse($this->paramsOf('import.pull_kv')[0]['replace']);
        // The files come before the databases (the env's credentials are this server's).
        $order = array_values(array_filter(array_map(fn ($c) => $c[0], $this->calls), fn ($o) => in_array($o, ['import.pull_files', 'db.create', 'import.pull_db', 'import.fix_config'], true)));
        $this->assertSame(['import.pull_files', 'db.create', 'import.pull_db', 'import.fix_config'], $order);

        $notes = implode("\n", $t->notes);
        $this->assertStringContainsString('wp-cron.php', $notes);
        $this->assertStringContainsString('2 poštovních schránek', $notes);
        $this->assertStringContainsString('PHP 8.1', $notes, 'the source ran a PHP this server does not have');

        // Again: changed files and the data, not the env; the keys replaced.
        $this->calls = [];
        app(ManageTransfer::class)->sync($t);
        $t = $this->drive($t);
        $this->assertSame('synced', $t->status);
        $this->assertFalse($this->paramsOf('import.pull_files')[0]['env_file']);
        $this->assertSame([], $this->paramsOf('db.create'));
        $this->assertCount(1, $this->paramsOf('import.pull_db'));
        $this->assertTrue($this->paramsOf('import.pull_kv')[0]['replace']);

        // No switch through the other server: DNS, then finish.
        try {
            app(ManageTransfer::class)->switchOver($t);
            $this->fail('a switch through a foreign server');
        } catch (AgentException) {
        }
        app(ManageTransfer::class)->finish($t, force: true);
        $this->assertSame('done', $t->fresh()->status);
        $this->assertSame('auto', $this->paramsOf('site.tls')[0]['mode'] ?? null);
    }

    public function test_a_laravel_project_is_imported_as_one(): void
    {
        [$t] = app(ManageImport::class)->begin($this->ssh(), $this->probe(), ['app.example.com'], ['clients' => false]);
        $t = $this->drive($t);
        $this->assertSame('synced', $t->status, (string) $t->error);
        $this->assertSame('laravel', $this->paramsOf('site.create')[0]['framework']);
        $files = $this->paramsOf('import.pull_files')[0];
        $this->assertSame(['/home/jan/app', 'laravel'], [$files['path'], $files['layout']]);
        $this->assertSame(['postgresql', 'jan_app', 'app'], [$this->paramsOf('import.pull_db')[0]['engine'], $this->paramsOf('import.pull_db')[0]['remote'], $this->paramsOf('db.create')[0]['name']]);
        $this->assertNull(Site::acrossClients()->where('domain', 'app.example.com')->value('client_id'));
        $this->assertSame([], $this->paramsOf('import.pull_kv'), 'no keys unless asked');
    }
}

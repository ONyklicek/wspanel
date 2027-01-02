<?php

namespace Tests\Feature;

use App\Actions\Server\ManageTransfer;
use App\Jobs\TransferSiteJob;
use App\Livewire\Pages\TransferPage;
use App\Models\Client;
use App\Models\CronJob;
use App\Models\Database;
use App\Models\Package;
use App\Models\Service;
use App\Models\Site;
use App\Models\SiteTransfer;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Mockery;
use Mockery\MockInterface;
use Tests\Concerns\RunsWireActions;
use Tests\TestCase;

/** Server → Přenos webů: a site described on the old server and set up here step by step. */
class SiteTransferTest extends TestCase
{
    use RefreshDatabase;
    use RunsWireActions;

    private MockInterface $agent;

    /** @var list<array{0: string, 1: array<string, mixed>}> */
    private array $calls = [];

    /** @var array<string, mixed> agent job id → output (null = still running) */
    private array $jobOut = [];

    private ?string $failOp = null;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->agent = Mockery::mock(AgentClient::class);
        $this->agent->shouldReceive('call')->andReturnUsing(fn (string $op, array $params = []) => $this->answer($op, $params));
        $this->app->instance(AgentClient::class, $this->agent);
        $this->actingAs(User::factory()->create());
    }

    /** @param array<string, mixed> $params */
    private function answer(string $op, array $params): array
    {
        $this->calls[] = [$op, $params];
        if ($op === $this->failOp) {
            $this->failOp = null;
            throw new AgentException('op_failed', 'the source server does not answer', $op);
        }

        return match ($op) {
            'transfer.status' => ['source' => ['node_id' => 'node-src', 'address' => '203.0.113.10', 'port' => 7444, 'name' => 'old']],
            'transfer.sites' => ['sites' => [['domain' => 'shop.example.com', 'framework' => 'laravel', 'mode' => 'classic', 'user' => 'web_shop_example_com']]],
            'transfer.export' => ['panel' => $this->blueprint(), 'agent' => ['auth_bcrypt' => '$2a$14$abcdefghijklmnopqrstuuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0']],
            'site.create' => ['domain' => $params['domain'], 'mode' => 'classic', 'framework' => 'laravel', 'php_version' => '8.4', 'system_user' => 'web_shop_example_com', 'home' => '/srv/sites/shop.example.com'],
            'transfer.pull_files', 'transfer.pull_db', 'transfer.pull_kv', 'site.php_extensions' => ['job_id' => 'job-'.count($this->calls)],
            'job.status' => array_key_exists($params['id'], $this->jobOut) && $this->jobOut[$params['id']] === null
                ? ['status' => 'running']
                : ['status' => 'done', 'output' => $this->jobOut[$params['id']] ?? ($params['id'] === $this->lastJob('site.php_extensions') ? ['extensions' => ['intl']] : ['bytes' => 1234])],
            'env.vars_set' => ['set' => ['CDN'], 'skipped' => ['QUEUE_URL']],
            'valkey.set' => ['host' => '127.0.0.1', 'port' => 301],
            'transfer.offer' => ['code' => 'WSPT1-AAAA-BBBB', 'port' => $params['port'], 'allow' => $params['allow'], 'expires' => now()->addDay()->toIso8601String()],
            'cron.add' => ['id' => 7],
            default => [],
        };
    }

    private function lastJob(string $op): ?string
    {
        foreach (array_reverse($this->calls, true) as $i => [$o]) {
            if ($o === $op) {
                return 'job-'.($i + 1);
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function blueprint(): array
    {
        return [
            'format' => 1,
            'site' => [
                'domain' => 'shop.example.com', 'mode' => 'classic', 'framework' => 'laravel', 'php_version' => '8.4', 'node_version' => null,
                'python_version' => null, 'python_app' => null, 'tls_mode' => 'auto', 'mail_mode' => null, 'ssh_access' => 'sftp',
                'ssh_keys' => 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIGcDYW0fOy5/xHUXb07K7NADbpszK3JkSm6V8kbLEoLv a@b', 'ssh_password' => true,
                'php_settings' => ['memory_limit' => '512M'], 'edge' => ['aliases' => ['www.shop.example.com'], 'redirect_hosts' => [], 'redirects' => [],
                    'auth_mode' => 'path', 'auth_path' => '/admin', 'auth_user' => 'boss', 'allow_ips' => '', 'allow_path' => '/', 'hsts' => true, 'security_headers' => false, 'headers' => []],
                'web_rules' => null, 'php_extensions' => ['intl'], 'php_isolated' => false,
                'valkey' => ['server' => 'valkey', 'maxmemory_mb' => 64, 'policy' => 'allkeys-lru', 'persist' => false, 'use' => ['cache']],
                'rabbitmq' => false, 'meilisearch_mb' => null, 'opensearch' => false, 'rollback_on_regression' => true,
                'profile_period' => null, 'trace_ratio' => null, 'trace_slow' => null, 'enabled' => true, 'github_repo' => null,
            ],
            'deploy' => ['repo' => 'git@example.com:shop.git', 'branch' => 'main', 'migrate' => true, 'assets' => false, 'auto_rollback' => true, 'keep' => 5, 'commands' => [], 'manual_extensions' => false],
            'client' => ['name' => 'Shop s.r.o.', 'company' => 'Shop', 'email' => 'it@shop.example.com', 'phone' => null, 'notes' => null, 'overrides' => null,
                'users' => [['name' => 'Jana', 'email' => 'jana@shop.example.com', 'password' => Hash::make('jana-secret'), 'locale' => 'cs']]],
            'package' => ['name' => 'Business', 'max_sites' => 10, 'max_databases' => 5],
            'databases' => [['engine' => 'mariadb', 'name' => 'c4_shop', 'instance' => null], ['engine' => 'mongodb', 'name' => 'c4_events', 'instance' => null]],
            'cron' => [['kind' => 'artisan', 'command' => 'backup:run', 'schedule' => '0 3 * * *']],
            'env_refs' => ['QUEUE_URL' => '${{ redis.url }}', 'CDN' => '${{ site.url }}'], 'env_secrets' => ['API_KEY'],
            // An older source lists the site's own Valkey and Typesense among the workers.
            'workers' => [['worker' => 'queue', 'instance' => 'default'], ['worker' => 'valkey', 'instance' => 'shop.example.com'], ['worker' => 'typesense', 'instance' => 'shop.example.com']],
        ];
    }

    /** Runs the queued steps until the transfer settles (the queue is faked). */
    private function drive(SiteTransfer $t, int $max = 50): SiteTransfer
    {
        for ($i = 0; $i < $max; $i++) {
            app(ManageTransfer::class)->advance($t->id);
            $t->refresh();
            if (! $t->isBusy()) {
                return $t;
            }
        }
        $this->fail('the transfer did not settle: '.$t->status.' at '.$t->currentStep());
    }

    /** @return list<array<string, mixed>> */
    private function paramsOf(string $op): array
    {
        return array_values(array_map(fn ($c) => $c[1], array_filter($this->calls, fn ($c) => $c[0] === $op)));
    }

    public function test_the_old_server_describes_a_site_with_its_client_databases_cron_and_workers(): void
    {
        $package = Package::factory()->create(['name' => 'Business']);
        $client = Client::factory()->for($package)->create(['name' => 'Shop s.r.o.', 'email' => 'it@shop.example.com']);
        User::factory()->create(['email' => 'jana@shop.example.com', 'client_id' => $client->id, 'role' => 'client', 'password' => 'jana-secret']);
        $site = Site::acrossClients()->create(['domain' => 'shop.example.com', 'mode' => 'classic', 'framework' => 'laravel', 'php_version' => '8.4', 'status' => 'active', 'client_id' => $client->id,
            'edge_settings' => ['aliases' => ['www.shop.example.com']], 'valkey' => ['server' => 'valkey', 'maxmemory_mb' => 64]]);
        Database::acrossClients()->create(['engine' => 'mariadb', 'name' => 'c1_shop', 'site_id' => $site->id, 'client_id' => $client->id]);
        CronJob::create(['site_id' => $site->id, 'agent_id' => 3, 'kind' => 'artisan', 'args' => ['backup:run'], 'schedule' => '0 3 * * *']);
        Service::create(['unit' => 'wspanel-web_shop_example_com-queue.service', 'type' => 'worker', 'instance' => 'default', 'worker' => 'queue', 'site_id' => $site->id]);

        Artisan::call('panel:transfer-export', ['domain' => 'shop.example.com']);
        $doc = json_decode(Artisan::output(), true);

        $this->assertSame(1, $doc['format']);
        $this->assertSame(['www.shop.example.com'], $doc['site']['edge']['aliases']);
        $this->assertSame('Business', $doc['package']['name']);
        $this->assertSame('jana@shop.example.com', $doc['client']['users'][0]['email']);
        $this->assertTrue(Hash::check('jana-secret', $doc['client']['users'][0]['password']), 'the login keeps its password (as its hash)');
        $this->assertSame([['engine' => 'mariadb', 'name' => 'c1_shop', 'instance' => null, 'pgvector' => false]], $doc['databases']);
        $this->assertSame([['kind' => 'artisan', 'command' => 'backup:run', 'schedule' => '0 3 * * *']], $doc['cron']);
        $this->assertSame('queue', $doc['workers'][0]['worker']);
        $this->assertSame(1, Artisan::call('panel:transfer-export', ['domain' => 'nothing.example.com']));
    }

    public function test_a_site_is_copied_here_step_by_step_and_kept_waiting_on_the_agent_without_holding_the_queue(): void
    {
        [$t] = app(ManageTransfer::class)->begin(['shop.example.com']);
        Queue::assertPushed(TransferSiteJob::class);

        // The first copy of the files is still running: the run ends and is queued again.
        $this->jobOut = [];
        app(ManageTransfer::class)->advance($t->id);
        $t->refresh();
        $this->assertSame('files_env', $t->currentStep());
        $this->jobOut[$t->job_id] = null;
        app(ManageTransfer::class)->advance($t->id);
        $this->assertSame('files_env', $t->fresh()->currentStep(), 'a running job keeps the step');
        unset($this->jobOut[$t->job_id]);

        $t = $this->drive($t);
        $this->assertSame('synced', $t->status, (string) $t->error);

        // The client, its package and its login came along; the site is the client's.
        $client = Client::query()->where('email', 'it@shop.example.com')->firstOrFail();
        $this->assertSame('Business', $client->package->name);
        $login = User::query()->where('email', 'jana@shop.example.com')->firstOrFail();
        $this->assertTrue(Hash::check('jana-secret', $login->password));
        $site = Site::acrossClients()->where('domain', 'shop.example.com')->firstOrFail();
        $this->assertSame(['API_KEY', 'QUEUE_URL'], $site->env_secrets, 'a secret stays one');
        $this->assertSame($client->id, $site->client_id);

        // An internal certificate while the source still serves; the source's mode is kept for later.
        $this->assertSame('internal', $this->paramsOf('site.create')[0]['tls']);
        $this->assertSame('auto', $t->original_tls);

        // The database under its own name (MongoDB is left with a note), the data pulled.
        $this->assertSame([['engine' => 'mariadb', 'name' => 'c4_shop', 'domain' => 'shop.example.com']], $this->paramsOf('db.create'));
        $this->assertSame('c4_shop', $this->paramsOf('transfer.pull_db')[0]['name']);
        $this->assertTrue(Database::acrossClients()->where('name', 'c4_shop')->where('site_id', $site->id)->exists());
        $this->assertTrue($this->paramsOf('transfer.pull_files')[0]['env_file'], 'the first copy brings the .env');
        $this->assertFalse($this->paramsOf('transfer.pull_kv')[0]['replace']);

        // Its settings: the protected area keeps the source's hash; workers, cron, extensions.
        $edge = $this->paramsOf('site.edge')[0];
        $this->assertSame('$2a$14$abcdefghijklmnopqrstuuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0', $edge['auth_bcrypt']);
        $this->assertSame(['www.shop.example.com'], $edge['aliases']);
        $this->assertSame(['intl'], $this->paramsOf('site.php_extensions')[0]['extensions']);
        $this->assertSame(['intl'], $site->fresh()->php_extensions);
        $this->assertSame(['queue'], array_column($this->paramsOf('worker.create'), 'worker'), 'a site service is no worker');
        $this->assertSame(['backup:run'], $this->paramsOf('cron.add')[0]['args']);
        $this->assertSame('main', $this->paramsOf('deploy.config')[0]['branch']);

        // What does not come over is said.
        $notes = implode("\n", $t->notes);
        $this->assertStringContainsString('c4_events', $notes);
        $this->assertStringContainsString('SSH', $notes);
        $this->assertStringContainsString('Nasazovací klíč', $notes);
    }

    public function test_a_failed_step_is_retried_where_it_stopped(): void
    {
        [$t] = app(ManageTransfer::class)->begin(['shop.example.com']);
        $this->failOp = 'transfer.pull_db';
        $t = $this->drive($t);
        $this->assertSame('failed', $t->status);
        $this->assertSame('db:mariadb:c4_shop', $t->currentStep());
        $this->assertStringContainsString('does not answer', $t->error);
        $sitesCreated = count($this->paramsOf('site.create'));

        app(ManageTransfer::class)->retry($t);
        $t = $this->drive($t);
        $this->assertSame('synced', $t->status);
        $this->assertCount($sitesCreated, $this->paramsOf('site.create'), 'the retry does not create the site again');
    }

    public function test_the_switch_puts_up_the_maintenance_page_syncs_and_moves_the_site_here(): void
    {
        [$t] = app(ManageTransfer::class)->begin(['shop.example.com']);
        $t = $this->drive($t);
        // Set here between the copy and the switch.
        $t->site->update(['env_secrets' => ['API_KEY', 'QUEUE_URL', 'NEW_TOKEN']]);
        $this->calls = [];

        app(ManageTransfer::class)->switchOver($t);
        $t = $this->drive($t);
        $this->assertSame('switched', $t->status);
        $this->assertSame(['API_KEY', 'QUEUE_URL', 'NEW_TOKEN'], $t->site->fresh()->env_secrets, 'a secret set here stays one');
        $this->assertSame([], $this->paramsOf('env.vars_set'), 'nor are the references set again');
        $ops = array_map(fn ($c) => $c[0] === 'transfer.source_control' ? 'source:'.$c[1]['action'] : $c[0], array_filter($this->calls, fn ($c) => str_starts_with($c[0], 'transfer.')));
        $this->assertSame(['source:maintenance_on', 'transfer.pull_files', 'transfer.pull_db', 'transfer.pull_kv', 'source:move'], array_values(array_filter($ops, fn ($o) => $o !== 'transfer.status')));
        $this->assertFalse($this->paramsOf('transfer.pull_files')[0]['env_file'], 'later copies keep this server\'s .env');
        $this->assertTrue($this->paramsOf('transfer.pull_kv')[0]['replace']);

        // Finishing waits for DNS (unless asked otherwise); then the site's own certificate comes back.
        $this->assertFalse(app(ManageTransfer::class)->finish($t));
        $this->assertSame('switched', $t->fresh()->status);
        app(ManageTransfer::class)->finish($t->fresh(), force: true);
        $this->assertSame('done', $t->fresh()->status);
        $this->assertSame('auto', $this->paramsOf('site.tls')[0]['mode'] ?? null);
    }

    public function test_a_database_of_another_site_here_is_never_taken_over(): void
    {
        $other = Site::create(['domain' => 'other.example.com', 'mode' => 'classic', 'framework' => 'laravel', 'php_version' => '8.4', 'status' => 'active']);
        Database::acrossClients()->create(['engine' => 'mariadb', 'name' => 'c4_shop', 'site_id' => $other->id]);
        [$t] = app(ManageTransfer::class)->begin(['shop.example.com']);
        $t = $this->drive($t);

        $this->assertSame('failed', $t->status);
        $this->assertStringContainsString('c4_shop', $t->error);
        $this->assertSame([], $this->paramsOf('transfer.pull_db'), 'nothing was written into it');
        $this->assertSame([], $this->paramsOf('db.create'));
        $this->assertSame($other->id, Database::acrossClients()->where('name', 'c4_shop')->value('site_id'));
    }

    public function test_a_site_already_here_is_not_transferred_and_the_page_is_for_administrators(): void
    {
        Site::create(['domain' => 'shop.example.com', 'mode' => 'classic', 'framework' => 'laravel', 'php_version' => '8.4', 'status' => 'active']);
        $this->expectException(AgentException::class);
        try {
            app(ManageTransfer::class)->begin(['shop.example.com']);
        } finally {
            $this->get('/transfer')->assertOk()->assertSee('Přenosy na tento server');
            $client = Client::factory()->create();
            $this->actingAs(User::factory()->create(['role' => 'client', 'client_id' => $client->id]));
            $this->get('/transfer')->assertForbidden();
        }
    }

    public function test_the_old_server_offers_a_transfer_from_the_page(): void
    {
        $this->pageAction(Livewire::test(TransferPage::class), 'offer', ['allow' => '198.51.100.20', 'port' => '7444'])->assertNotified('Kód přenosu pro 198.51.100.20 (platí 24 hodin)');
    }
}

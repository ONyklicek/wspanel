<?php

namespace Tests\Feature;

use App\Actions\Server\ManageImport;
use App\Actions\Server\ManageTakeover;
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

/** Server → Přenos webů → Tento server: the sites of the server the panel was installed on (install --takeover). */
class SiteTakeoverTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array{0: string, 1: array<string, mixed>}> */
    private array $calls = [];

    private string $state = 'pending';

    private bool $failPull = false;

    private bool $sysDown = false;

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
        if ($op === 'takeover.switch') {
            $this->state = 'switched';
        }
        if ($op === 'takeover.rollback') {
            $this->state = 'pending';
        }

        return match ($op) {
            'takeover.status' => ['state' => $this->state, 'http_port' => 8080, 'https_port' => 8444, 'services' => [['unit' => 'apache2.service', 'active' => $this->state === 'pending']], 'panel_tls' => false],
            'import.probe' => $this->probe(),
            'sys.versions' => $this->sysDown ? throw new AgentException('unavailable', 'agent restarting') : ['php' => [['version' => '8.4', 'installed' => true]], 'db_engines' => ['mariadb']],
            'site.create' => ['domain' => $params['domain'], 'mode' => 'classic', 'framework' => $params['framework'], 'php_version' => '8.4', 'system_user' => 'web_x'],
            'db.create' => ['password' => 'x'],
            'import.pull_files', 'import.pull_db' => ['job_id' => 'job-'.count($this->calls)],
            'job.status' => $this->failPull ? ['status' => 'failed', 'error' => 'rsync: connection lost'] : ['status' => 'done', 'output' => ['bytes' => 10]],
            'import.fix_config' => ['wp_config' => false],
            default => [],
        };
    }

    /** @return array<string, mixed> */
    private function probe(): array
    {
        return [
            'trusted' => true, 'panel' => 'none', 'dump' => 'root', 'rsync' => true, 'redis_port' => 0,
            'sites' => [
                ['account' => 'jan', 'domain' => 'blog.example.com', 'path' => '/var/www/blog', 'php' => '8.4', 'framework' => 'php',
                    'config' => '/var/www/blog/wp-config.php', 'aliases' => [], 'databases' => [['engine' => 'mariadb', 'name' => 'blogdb'], ['engine' => 'mariadb', 'name' => 'c9_shop']]],
                ['account' => 'eva', 'domain' => 'forgotten.example.com', 'path' => '/var/www/other', 'php' => '', 'framework' => 'php', 'aliases' => [], 'databases' => []],
            ],
            'crons' => [],
        ];
    }

    /** @return list<string> */
    private function ops(): array
    {
        return array_map(fn ($c) => $c[0], $this->calls);
    }

    private function settle(SiteTransfer $t): SiteTransfer
    {
        for ($i = 0; $i < 50 && $t->refresh()->isBusy(); $i++) {
            app(ManageTransfer::class)->advance($t->id);
        }

        return $t;
    }

    private function copied(): SiteTransfer
    {
        $owner = Client::create(['name' => 'shop']);
        Database::acrossClients()->create(['engine' => 'mariadb', 'name' => 'c9_shop', 'client_id' => $owner->id]);
        // Found on the server and listed by the panel, owned by nobody: the site's own.
        Database::acrossClients()->create(['engine' => 'mariadb', 'name' => 'blogdb']);
        [$t] = app(ManageImport::class)->begin(ManageTakeover::LOCAL, $this->probe(), ['blog.example.com'], ['clients' => false]);

        return $this->settle($t);
    }

    public function test_a_site_of_this_server_is_copied_without_ssh_and_without_the_panels_own_databases(): void
    {
        $t = $this->copied();
        $this->assertSame('synced', $t->status, (string) $t->error);
        $this->assertSame('tento server', $t->source);
        $pulls = array_values(array_filter($this->calls, fn ($c) => $c[0] === 'import.pull_db'));
        $this->assertSame(['blogdb'], array_map(fn ($c) => $c[1]['remote'], $pulls), 'a database the panel manages is never copied over');
        $this->assertSame('local', $pulls[0][1]['host']);
        $this->assertStringContainsString('c9_shop', implode("\n", $t->notes));
        $this->assertSame('blogdb_2', $pulls[0][1]['name'], 'the copy lies beside the original, under a name of its own');

        $this->expectException(AgentException::class);
        app(ManageTransfer::class)->finish($t);
    }

    public function test_the_takeover_stops_the_old_server_syncs_once_more_then_switches(): void
    {
        $t = $this->copied();
        $this->calls = [];
        app(ManageTakeover::class)->switchOver();
        app(ManageTakeover::class)->advance(); // stop, sync started
        $this->assertSame(['takeover.status', 'takeover.stop_old'], array_slice($this->ops(), 0, 2));
        $this->assertTrue($t->refresh()->isBusy(), 'the last sync runs');
        $this->settle($t);
        app(ManageTakeover::class)->advance(); // synced → switching
        app(ManageTakeover::class)->advance(); // switch, finish
        $this->assertContains('takeover.switch', $this->ops());
        $this->assertSame('done', app(ManageTakeover::class)->run()['phase']);
        $this->assertSame('done', $t->refresh()->status);
        $tls = array_values(array_filter($this->calls, fn ($c) => $c[0] === 'site.tls'));
        $this->assertSame('auto', end($tls)[1]['mode']);
        $this->assertLessThan(array_search('takeover.switch', $this->ops(), true), array_search('import.pull_files', $this->ops(), true), 'the last copy comes before the switch');

        app(ManageTakeover::class)->rollback();
        $this->assertSame('synced', $t->refresh()->status);
        $tls = array_values(array_filter($this->calls, fn ($c) => $c[0] === 'site.tls'));
        $this->assertSame('internal', end($tls)[1]['mode'], 'back behind the old server, no public certificate');
        $this->assertContains('takeover.rollback', $this->ops());
    }

    public function test_a_failed_last_sync_starts_the_old_server_again(): void
    {
        $t = $this->copied();
        app(ManageTakeover::class)->switchOver();
        app(ManageTakeover::class)->advance();
        $this->failPull = true;
        $this->settle($t);
        $this->assertSame('failed', $t->refresh()->status);
        app(ManageTakeover::class)->advance();
        $this->assertContains('takeover.start_old', $this->ops());
        $this->assertNotContains('takeover.switch', $this->ops());
        $run = app(ManageTakeover::class)->run();
        $this->assertSame('failed', $run['phase']);
        $this->assertStringContainsString('blog.example.com', $run['error']);
    }

    public function test_an_agent_out_of_reach_fails_the_step_rather_than_leaving_the_databases_out(): void
    {
        $this->sysDown = true;
        [$t] = app(ManageImport::class)->begin(ManageTakeover::LOCAL, $this->probe(), ['blog.example.com'], ['clients' => false]);
        $t = $this->settle($t);
        $this->assertSame('failed', $t->status);
        $this->sysDown = false;
        app(ManageTransfer::class)->retry($t);
        $t = $this->settle($t);
        $this->assertSame('synced', $t->status, (string) $t->error);
        $this->assertContains('import.pull_db', $this->ops());
    }

    public function test_nothing_copied_nothing_taken_over(): void
    {
        $this->expectException(AgentException::class);
        app(ManageTakeover::class)->switchOver();
    }

    public function test_the_page_warns_about_sites_left_behind(): void
    {
        $this->copied();
        Livewire::test(TransferPage::class)
            ->assertSee('Tento server: převzetí provozu')
            ->call('mountAction', 'takeoverProbe')
            ->assertSee('forgotten.example.com')
            ->call('mountAction', 'takeoverSwitch')
            ->assertSee('forgotten.example.com')
            ->assertSee('apache2.service');
        $this->assertSame([], array_values(array_filter(Site::acrossClients()->pluck('domain')->all(), fn ($d) => $d === 'forgotten.example.com')));
    }
}

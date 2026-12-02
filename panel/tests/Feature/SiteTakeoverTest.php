<?php

namespace Tests\Feature;

use App\Actions\Server\ManageImport;
use App\Actions\Server\ManageTakeover;
use App\Actions\Server\ManageTransfer;
use App\Jobs\TakeoverJob;
use App\Livewire\Pages\TransferPage;
use App\Models\Client;
use App\Models\Database;
use App\Models\Setting;
use App\Models\Site;
use App\Models\SiteTransfer;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Notify\Alerts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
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

    /** @var array<string, array<string, mixed>> what the check finds per site (default: both answer 200) */
    private array $answers = [];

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
            'takeover.check' => $this->check($params['domains']),
            'takeover.switch' => ['state' => 'switched', 'warnings' => []],
            default => [],
        };
    }

    /**
     * @param  list<string>  $domains
     * @return array<string, mixed>
     */
    private function check(array $domains): array
    {
        $pending = $this->state === 'pending';
        $sites = array_map(function (string $d) use ($pending) {
            $a = $this->answers[$d] ?? ['panel' => ['status' => 200, 'ms' => 40], 'old' => ['status' => 200, 'ms' => 30], 'ok' => true];
            if (! $pending) {
                unset($a['old']);
            }

            return ['domain' => $d] + $a;
        }, $domains);

        return ['state' => $this->state, 'port' => $pending ? 8444 : 443, 'sites' => $sites];
    }

    /** Runs the takeover's steps and the syncs they start until it is through. */
    private function drive(int $steps = 40): array
    {
        $takeover = app(ManageTakeover::class);
        for ($i = 0; $i < $steps && $takeover->busy(); $i++) {
            foreach (SiteTransfer::all() as $t) {
                $this->settle($t);
            }
            $takeover->advance();
        }

        return $takeover->run();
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

    public function test_the_takeover_syncs_and_compares_while_the_old_server_runs_then_switches(): void
    {
        $t = $this->copied();
        $this->calls = [];
        app(ManageTakeover::class)->switchOver();
        $this->assertSame('presync', app(ManageTakeover::class)->run()['phase']);
        $this->assertTrue($t->refresh()->isBusy(), 'the first sync runs while the old server serves');
        $this->assertNotContains('takeover.stop_old', $this->ops());

        Cache::flush(); // an upgrade clears the cache: the run is in the database
        $run = $this->drive();

        $this->assertSame('done', $run['phase'], (string) ($run['error'] ?? ''));
        $ops = $this->ops();
        $check = array_search('takeover.check', $ops, true);
        $stop = array_search('takeover.stop_old', $ops, true);
        $switch = array_search('takeover.switch', $ops, true);
        $pulls = array_keys($ops, 'import.pull_files', true);
        $this->assertCount(2, $pulls, 'a sync while the sites run, and the last one');
        $this->assertTrue($pulls[0] < $check && $check < $stop && $stop < $pulls[1] && $pulls[1] < $switch, implode(', ', $ops));
        $this->assertContains('takeover.check', array_slice($ops, $switch), 'the sites are asked again after the switch');
        $this->assertSame('done', $t->refresh()->status);
        $this->assertSame([], $run['warnings']);
        $this->assertNotNull(app(ManageTakeover::class)->downtime());
        $tls = array_values(array_filter($this->calls, fn ($c) => $c[0] === 'site.tls'));
        $this->assertSame('auto', end($tls)[1]['mode']);

        app(ManageTakeover::class)->rollback();
        $this->assertSame('synced', $t->refresh()->status);
        $tls = array_values(array_filter($this->calls, fn ($c) => $c[0] === 'site.tls'));
        $this->assertSame('internal', end($tls)[1]['mode'], 'back behind the old server, no public certificate');
        $this->assertContains('takeover.rollback', $this->ops());
    }

    public function test_a_copy_that_answers_worse_than_the_original_stops_the_takeover_before_the_sites_go_down(): void
    {
        $this->copied();
        $this->answers['blog.example.com'] = ['panel' => ['status' => 500], 'old' => ['status' => 200], 'ok' => false, 'problem' => 'x'];
        app(ManageTakeover::class)->switchOver();
        $run = $this->drive();

        $this->assertSame('failed', $run['phase']);
        $this->assertSame('checking', $run['failed_in']);
        $this->assertStringContainsString('blog.example.com', $run['error']);
        $this->assertStringContainsString('HTTP 500', $run['error']);
        $this->assertNotContains('takeover.stop_old', $this->ops(), 'nothing stopped');
        $this->assertNotContains('takeover.start_old', $this->ops());
        $this->assertSame('Převzetí provozu se nepodařilo', collect(app(Alerts::class)->takeover())->first()[3] ?? null);
    }

    public function test_a_failed_last_sync_starts_the_old_server_again(): void
    {
        $t = $this->copied();
        app(ManageTakeover::class)->switchOver();
        for ($i = 0; $i < 10 && ! in_array('takeover.stop_old', $this->ops(), true); $i++) {
            $this->settle($t);
            app(ManageTakeover::class)->advance();
        }
        $this->failPull = true;
        $run = $this->drive();

        $this->assertSame('failed', $t->refresh()->status);
        $this->assertContains('takeover.start_old', $this->ops());
        $this->assertNotContains('takeover.switch', $this->ops());
        $this->assertSame('failed', $run['phase']);
        $this->assertStringContainsString('blog.example.com', $run['error']);
    }

    public function test_a_last_sync_that_takes_too_long_starts_the_old_server_again(): void
    {
        $t = $this->copied();
        app(ManageTakeover::class)->switchOver();
        for ($i = 0; $i < 10 && app(ManageTakeover::class)->run()['phase'] !== 'syncing'; $i++) {
            $this->settle($t);
            app(ManageTakeover::class)->advance();
        }
        $this->assertTrue($t->refresh()->isBusy());
        $this->travel(ManageTakeover::SYNC_LIMIT + 60)->seconds();
        app(ManageTakeover::class)->advance();

        $this->assertSame('failed', app(ManageTakeover::class)->run()['phase']);
        $this->assertContains('takeover.start_old', $this->ops());
    }

    public function test_a_step_that_dies_with_its_worker_undoes_what_stopped_the_sites(): void
    {
        $this->copied();
        app(ManageTakeover::class)->switchOver();
        Setting::put('takeover.run', ['phase' => 'syncing', 'ids' => [], 'beat' => now()->subHour()->toIso8601String()]);
        $this->assertTrue(app(ManageTakeover::class)->stuck());
        $this->assertSame('Převzetí provozu uvázlo', collect(app(Alerts::class)->takeover())->first()[3] ?? null);

        (new TakeoverJob)->failed(new \RuntimeException('killed'));
        $this->assertSame('failed', app(ManageTakeover::class)->run()['phase']);
        $this->assertContains('takeover.start_old', $this->ops());

        // Died during the switch, which the agent finished: done, with a word about it.
        $this->state = 'switched';
        $this->calls = [];
        Setting::put('takeover.run', ['phase' => 'switching', 'ids' => []]);
        (new TakeoverJob)->failed(new \RuntimeException('timed out'));
        $run = app(ManageTakeover::class)->run();
        $this->assertSame('done', $run['phase']);
        $this->assertStringContainsString('timed out', $run['warnings'][0]);
        $this->assertNotContains('takeover.start_old', $this->ops());
    }

    public function test_a_site_that_does_not_answer_after_the_switch_is_reported(): void
    {
        $this->copied();
        app(ManageTakeover::class)->switchOver();
        for ($i = 0; $i < 20 && app(ManageTakeover::class)->run()['phase'] !== 'verifying'; $i++) {
            foreach (SiteTransfer::all() as $t) {
                $this->settle($t);
            }
            app(ManageTakeover::class)->advance();
        }
        $this->answers['blog.example.com'] = ['panel' => ['error' => 'connection refused'], 'ok' => false];
        $run = $this->drive();

        $this->assertSame('done', $run['phase'], 'the switch stands: rolling back is the administrator\'s call');
        $this->assertSame(3, count(array_keys($this->ops(), 'takeover.check', true)) - 1, 'asked three times after the switch');
        $this->assertStringContainsString('connection refused', implode(' ', $run['warnings']));
        $this->assertNotContains('takeover.rollback', $this->ops());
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

    public function test_the_page_shows_the_steps_and_how_each_site_answered(): void
    {
        $this->copied();
        $this->answers['blog.example.com'] = ['panel' => ['status' => 404, 'ms' => 12], 'old' => ['status' => 200, 'ms' => 9], 'ok' => false];
        Livewire::test(TransferPage::class)
            ->call('mountAction', 'takeoverCheck')
            ->assertSee('HTTP 404')
            ->assertSee('původní server vrací HTTP 200, panel HTTP 404');

        Setting::put('takeover.run', ['phase' => 'syncing', 'ids' => [], 'beat' => now()->toIso8601String()]);
        Livewire::test(TransferPage::class)
            ->assertSee('Poslední synchronizace')
            ->assertSee('weby nedostupné')
            ->assertDontSeeHtml('data-testid="action-takeoverSwitch"');
    }

    public function test_a_switch_that_never_reached_the_agent_starts_the_old_server_again(): void
    {
        $this->copied();
        Setting::put('takeover.run', ['phase' => 'switching', 'ids' => []]);
        (new TakeoverJob)->failed(new \RuntimeException('agent restarting'));
        $this->assertSame('failed', app(ManageTakeover::class)->run()['phase']);
        $this->assertContains('takeover.start_old', $this->ops(), 'the agent still says pending: nothing took 80 and 443');
    }

    public function test_a_site_of_this_server_is_not_synced_by_hand_while_the_takeover_runs(): void
    {
        $t = $this->copied();
        Setting::put('takeover.run', ['phase' => 'checking', 'ids' => [$t->id], 'beat' => now()->toIso8601String()]);
        Livewire::test(TransferPage::class)->call('sync', $t->id);
        $this->assertSame('synced', $t->refresh()->status);
    }
}

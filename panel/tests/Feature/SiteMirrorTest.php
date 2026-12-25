<?php

namespace Tests\Feature;

use App\Actions\Databases\SyncDatabases;
use App\Actions\Server\ManageMirror;
use App\Actions\Sites\CheckSiteHealth;
use App\Actions\Sites\DeployPoller;
use App\Models\Database;
use App\Models\Service;
use App\Models\Site;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Notify\Alerts;
use App\Services\Notify\MonitorChecks;
use App\Support\Attention;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Mockery\MockInterface;
use Tests\Concerns\RunsWireActions;
use Tests\TestCase;

/** A site left out of the mirror: kept on its own server, a record on the other. */
class SiteMirrorTest extends TestCase
{
    use RefreshDatabase;
    use RunsWireActions;

    private const HERE = 'node-aaaaaaaaaaaa';

    private const PEER = 'node-bbbbbbbbbbbb';

    private MockInterface $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agent = Mockery::mock(AgentClient::class);
        $this->agent->shouldReceive('call')->andReturn([])->byDefault();
        $this->app->instance(AgentClient::class, $this->agent);
        $this->actingAs(User::factory()->create());
    }

    private function mirror(string $role): void
    {
        Cache::forget('mirror.status');
        $this->agent->shouldReceive('call')->with('mirror.status')->andReturn([
            'role' => $role, 'node_id' => self::HERE, 'name' => 'ldc1',
            'peer' => ['node_id' => self::PEER, 'name' => 'ldc2'], 'status' => [], 'node_sites' => [],
        ])->byDefault();
    }

    private function site(string $domain, ?string $node = null): Site
    {
        return Site::create(['domain' => $domain, 'mode' => 'classic', 'framework' => 'laravel', 'php_version' => '8.4', 'status' => 'active', 'mirror_node' => $node]);
    }

    public function test_a_site_is_left_out_of_the_mirror_with_its_databases(): void
    {
        $this->mirror('primary');
        $site = $this->site('shop.example.com');
        Database::create(['engine' => 'mariadb', 'name' => 'shop', 'site_id' => $site->id]);
        $this->agent->shouldReceive('call')->once()->with('site.mirror', [
            'domain' => 'shop.example.com', 'mirrored' => false, 'databases' => [['engine' => 'mariadb', 'name' => 'shop']],
        ])->andReturn(['domain' => 'shop.example.com', 'node' => self::HERE]);

        $this->siteSetting($site, 'mirror', ['mirrored' => false])->assertHasNoErrors();

        $site->refresh();
        $this->assertSame(self::HERE, $site->mirror_node);
        $this->assertFalse($site->runsElsewhere());
        $this->assertTrue($site->isOperational());
    }

    public function test_a_site_with_a_postgresql_database_stays_in_the_mirror(): void
    {
        $this->mirror('primary');
        $site = $this->site('shop.example.com');
        Database::create(['engine' => 'postgresql', 'name' => 'shop', 'site_id' => $site->id]);
        $this->agent->shouldNotReceive('call')->with('site.mirror', Mockery::any());

        $this->siteSetting($site, 'mirror', ['mirrored' => false]);

        $this->assertNull($site->refresh()->mirror_node);
    }

    public function test_the_choice_is_offered_on_the_serving_primary_only(): void
    {
        $this->mirror('standby');
        $site = $this->site('shop.example.com');
        $this->agent->shouldNotReceive('call')->with('site.mirror', Mockery::any());

        $this->siteSetting($site, 'mirror', ['mirrored' => false]);

        $this->assertNull($site->refresh()->mirror_node);
    }

    /**
     * On the other server the site is a record only: not checked, not
     * operational, labelled, and its databases are not dropped from the
     * panel although that server does not have them.
     */
    public function test_the_other_servers_site_is_left_alone_here(): void
    {
        $this->mirror('primary');
        $theirs = $this->site('theirs.example.com', self::PEER);
        $this->site('ours.example.com');
        Database::create(['engine' => 'mariadb', 'name' => 'theirs', 'site_id' => $theirs->id]);
        Database::create(['engine' => 'mariadb', 'name' => 'gone']);
        $this->agent->shouldReceive('call')->with('sys.versions')->andReturn(['db_engines' => ['mariadb']]);
        $this->agent->shouldReceive('call')->with('db.list', ['engine' => 'mariadb'])->andReturn([]);
        $this->agent->shouldReceive('call')->once()->with('site.health', ['domain' => 'ours.example.com'])->andReturn(['ok' => true, 'status' => 200]);
        $this->agent->shouldNotReceive('call')->with('site.health', ['domain' => 'theirs.example.com']);

        app(CheckSiteHealth::class)->all();
        app(SyncDatabases::class)->handle();

        $this->assertTrue($theirs->runsElsewhere());
        $this->assertFalse($theirs->isOperational());
        $this->assertSame('Na druhém serveru', $theirs->stateLabel());
        $this->assertSame(['ours.example.com'], Site::query()->servedHere()->pluck('domain')->all());
        $this->assertTrue(Database::query()->where('name', 'theirs')->exists());
        $this->assertFalse(Database::query()->where('name', 'gone')->exists());
        $this->assertSame('ldc2', app(ManageMirror::class)->nodeName(self::PEER));
    }

    public function test_leaving_the_mirror_puts_this_servers_sites_back(): void
    {
        $this->mirror('primary');
        $ours = $this->site('ours.example.com', self::HERE);
        $theirs = $this->site('theirs.example.com', self::PEER);
        $this->agent->shouldReceive('call')->with('mirror.unpair', ['confirm' => self::HERE])->andReturn(['changed' => true]);

        app(ManageMirror::class)->unpair(self::HERE);

        $this->assertNull($ours->refresh()->mirror_node);
        $this->assertSame(self::PEER, $theirs->refresh()->mirror_node);
    }

    public function test_a_standbys_copy_is_no_site_that_does_not_answer(): void
    {
        $this->mirror('standby');
        $copy = $this->site('shop.example.com');
        $copy->update(['enabled' => true, 'health_ok' => false, 'health_checked_at' => now(), 'webhook_enabled' => true, 'deploy_trigger' => 'poll_tags']);
        $worker = Service::create(['site_id' => $copy->id, 'unit' => 'wspanel-web_shop-reverb@1.service', 'type' => 'proxy', 'active_state' => 'inactive']);
        $this->agent->shouldNotReceive('call')->with('site.health', Mockery::any());
        $this->agent->shouldNotReceive('call')->with('deploy.remote_ref', Mockery::any());

        app(CheckSiteHealth::class)->all();
        app(DeployPoller::class)->all();

        $this->assertSame('Záložní kopie', $copy->stateLabel());
        $this->assertSame('info', $copy->stateColor());
        $this->assertSame('v záloze', $worker->stateLabel());
        $this->assertSame([], array_filter(Attention::items(), fn ($i) => str_contains($i['title'], 'neodpovídá')));
        $this->assertSame([], array_filter(app(Alerts::class)->current(), fn ($a) => str_starts_with($a['key'], 'site-down:')));
        $this->assertSame('Záložní kopie', app(MonitorChecks::class)->all()['site:shop.example.com']['note']);

        // Its own site, left out of the mirror, runs there and is checked.
        $own = $this->site('own.example.com', self::HERE)->refresh();
        $this->assertSame('Běží', $own->stateLabel());
        $this->assertSame(['own.example.com'], Site::query()->servedHere()->pluck('domain')->all());
    }

    public function test_after_a_takeover_the_site_is_checked_again(): void
    {
        $this->mirror('primary');
        $site = $this->site('shop.example.com');
        $site->update(['enabled' => true, 'health_ok' => false, 'health_checked_at' => now()]);

        $this->assertSame('Neodpovídá', $site->stateLabel());
        $this->assertCount(1, array_filter(app(Alerts::class)->current(), fn ($a) => $a['key'] === 'site-down:shop.example.com'));
    }
}

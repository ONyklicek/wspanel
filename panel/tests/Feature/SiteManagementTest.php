<?php

namespace Tests\Feature;

use App\Enums\SiteStatus;
use App\Livewire\Sites\CreateSitePage as CreateSite;
use App\Models\AgentTask;
use App\Models\Site;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Wire\Sites\SiteFields;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Mockery;
use Mockery\MockInterface;
use Tests\Concerns\RunsWireActions;
use Tests\TestCase;

class SiteManagementTest extends TestCase
{
    use RefreshDatabase;
    use RunsWireActions;

    private MockInterface $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agent = Mockery::mock(AgentClient::class);
        $this->agent->shouldReceive('call')->with('sys.versions')->andReturn([
            'php' => [['version' => '8.3', 'installed' => true], ['version' => '8.4', 'installed' => true]],
            'php_default' => '8.4',
        ])->byDefault();
        $this->app->instance(AgentClient::class, $this->agent);
        $this->actingAs(User::factory()->create());
    }

    public function test_guests_are_redirected_to_login(): void
    {
        auth()->logout();
        $this->get('/sites')->assertRedirect('/login');
    }

    public function test_creating_a_site_calls_the_agent_and_stores_the_result(): void
    {
        $this->agent->shouldReceive('call')->once()->with('site.create', [
            'domain' => 'shop.example.com',
            'framework' => 'symfony',
            'php_version' => '8.3',
            'mode' => 'classic', 'tls' => 'auto'])->andReturn([
                'mode' => 'classic',
                'framework' => 'symfony',
                'php_version' => '8.3',
                'system_user' => 'web_shop_example_com',
                'home' => '/srv/sites/shop.example.com',
                'doc_root' => '/srv/sites/shop.example.com/current/public',
            ]);

        $this->fillForm(Livewire::test(CreateSite::class), ['domain' => ' HTTPS://Shop.Example.com/ ', 'mode' => 'classic', 'framework' => 'symfony', 'php_version' => '8.3'])
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect('/sites/1');

        $site = Site::sole();
        $this->assertSame('shop.example.com', $site->domain);
        $this->assertSame(SiteStatus::Active, $site->status);
        $this->assertSame('web_shop_example_com', $site->system_user);
    }

    public function test_a_new_site_may_get_its_database_with_it(): void
    {
        $this->agent->shouldReceive('call')->with('sys.versions')->andReturn([
            'php' => [['version' => '8.4', 'installed' => true]], 'php_default' => '8.4', 'db_engines' => ['mariadb', 'postgresql'],
        ]);
        $this->agent->shouldReceive('call')->once()->with('site.create', Mockery::any())->andReturn([
            'mode' => 'classic', 'framework' => 'laravel', 'php_version' => '8.4', 'system_user' => 'web_shop_example_com', 'home' => '/srv/sites/shop.example.com',
        ]);
        $this->agent->shouldReceive('call')->with('worker.create', Mockery::any())->andReturn([]);
        $this->agent->shouldReceive('call')->once()->with('db.create', Mockery::on(fn ($p) => $p['engine'] === 'postgresql' && $p['name'] === 'shop_example_com' && $p['domain'] === 'shop.example.com'))
            ->andReturn(['password' => null]);

        $this->fillForm(Livewire::test(CreateSite::class), ['domain' => 'shop.example.com', 'mode' => 'classic', 'framework' => 'laravel', 'php_version' => '8.4',
            'workers' => [], 'db_create' => true, 'db_engine' => 'postgresql'])
            ->assertSee('Založit databázi')
            ->call('save')->assertHasNoErrors();

        $this->assertSame(['shop_example_com'], Site::sole()->databases()->pluck('name')->all());
    }

    public function test_a_new_site_may_get_its_valkey_with_it(): void
    {
        $this->agent->shouldReceive('call')->with('kv.status')->andReturn(['servers' => ['valkey' => ['installed' => true, 'sites' => []], 'redis' => ['installed' => true, 'sites' => []]], 'default' => 'valkey']);
        $this->agent->shouldReceive('call')->once()->with('site.create', Mockery::any())->andReturn([
            'mode' => 'classic', 'framework' => 'laravel', 'php_version' => '8.4', 'system_user' => 'web_shop_example_com', 'home' => '/srv/sites/shop.example.com',
        ]);
        // Queues in it: nothing evicted, kept on disk.
        $this->agent->shouldReceive('call')->once()->with('valkey.set', Mockery::on(fn ($p) => $p['domain'] === 'shop.example.com' && $p['enabled'] === true
            && $p['server'] === 'redis' && $p['maxmemory_mb'] === 128 && $p['policy'] === 'noeviction' && $p['persist'] === true && $p['use'] === ['cache', 'queue']))
            ->andReturn(['host' => '127.0.0.1', 'port' => 16001]);

        $this->fillForm(Livewire::test(CreateSite::class), ['domain' => 'shop.example.com', 'mode' => 'classic', 'framework' => 'laravel', 'php_version' => '8.4',
            'workers' => [], 'kv_create' => true, 'kv_server' => 'redis', 'kv_memory' => 128, 'kv_use' => ['cache', 'queue']])
            ->assertSee('Založit Valkey / Redis')
            ->call('save')->assertHasNoErrors();

        $site = Site::sole();
        $this->assertSame('redis', $site->valkey['server']);
        $this->assertSame(16001, $site->valkey['port']);
    }

    public function test_a_cache_only_valkey_evicts_and_keeps_nothing_on_disk(): void
    {
        $this->assertSame(['enabled' => true, 'maxmemory_mb' => 64, 'policy' => 'allkeys-lru', 'persist' => false, 'use' => ['cache']],
            SiteFields::chosenKeyValue(['framework' => 'laravel', 'kv_use' => ['cache', 'messenger']]));
    }

    public function test_agent_failure_in_the_background_leaves_the_site_with_its_error(): void
    {
        $this->agent->shouldReceive('call')->with('site.create', Mockery::any())
            ->andThrow(new AgentException('op_failed', 'php-fpm 8.4 config invalid, not reloading', 'site.create'));

        $this->fillForm(Livewire::test(CreateSite::class), ['domain' => 'broken.example.com', 'framework' => 'laravel', 'php_version' => '8.4'])
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect('/sites/1');

        $site = Site::sole();
        $this->assertSame(SiteStatus::Failed, $site->status);
        $this->assertStringContainsString('config invalid', (string) $site->last_error);
        $task = AgentTask::query()->where('op', 'site.create')->sole();
        $this->assertSame(AgentTask::FAILED, $task->status);
        $this->assertStringContainsString('config invalid', (string) $task->error);
    }

    public function test_invalid_domains_never_reach_the_agent(): void
    {
        $this->agent->shouldNotReceive('call')->with('site.create', Mockery::any());

        foreach (['localhost', 'a_b.example.com', '-x.com', 'example.com;reboot', '../etc.com'] as $domain) {
            $this->fillForm(Livewire::test(CreateSite::class), ['domain' => $domain, 'framework' => 'laravel', 'php_version' => '8.4'])
                ->call('save')
                ->assertHasErrors(['data.domain']);
        }
        $this->assertSame(0, Site::count());
    }

    public function test_unknown_php_version_is_rejected(): void
    {
        $this->fillForm(Livewire::test(CreateSite::class), ['domain' => 'a.example.com', 'framework' => 'laravel', 'php_version' => '7.4'])
            ->call('save')
            ->assertHasErrors(['data.php_version']);
    }

    public function test_delete_requires_typing_the_domain(): void
    {
        $site = Site::create(['domain' => 'old.example.com', 'framework' => 'php', 'php_version' => '8.4', 'status' => 'active']);

        $this->siteSetting($site, 'delete', ['confirm' => 'wrong.example.com'])
            ->assertHasErrors();
        $this->assertModelExists($site);

        $this->agent->shouldReceive('call')->once()
            ->with('site.delete', ['domain' => 'old.example.com', 'confirm' => 'old.example.com'])
            ->andReturn(['trashed_to' => '/srv/sites/.trash/old.example.com-x']);

        $this->siteSetting($site, 'delete', ['confirm' => 'old.example.com'])
            ->assertHasNoErrors();
        $this->assertModelMissing($site);
    }
}

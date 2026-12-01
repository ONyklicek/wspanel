<?php

namespace Tests\Feature;

use App\Actions\Clients\ManageClients;
use App\Livewire\Pages\PhpPage;
use App\Livewire\Sites\SiteDiagnosticsPage;
use App\Models\Client;
use App\Models\Database;
use App\Models\Package;
use App\Models\Site;
use App\Models\User;
use App\Services\Agent\AgentClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Mockery;
use Mockery\MockInterface;
use Tests\Concerns\RunsWireActions;
use Tests\TestCase;

/** PHP per site: its own extensions, its own PHP-FPM with package limits, its own slow-SQL limits. */
class SitePhpPerSiteTest extends TestCase
{
    use RefreshDatabase;
    use RunsWireActions;

    private MockInterface $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agent = Mockery::mock(AgentClient::class);
        $this->agent->shouldReceive('call')->andReturn([])->byDefault();
        $this->agent->shouldReceive('call')->with('php.status')->andReturn(['versions' => [[
            'version' => '8.4', 'installed' => true, 'default' => true,
            'extensions' => ['intl', 'redis', 'imagick', 'gmp'], 'global' => ['intl', 'redis', 'gmp'],
            'available' => ['intl', 'redis', 'imagick', 'gmp', 'mongodb', 'xdebug', 'sqlsrv', 'pdo-sqlsrv'],
        ]], 'installable' => [], 'frankenphp' => []])->byDefault();
        $this->agent->shouldReceive('call')->with('job.status', Mockery::any())->andReturn(['status' => 'done', 'output' => ['extensions' => ['imagick', 'mongodb']]])->byDefault();
        $this->app->instance(AgentClient::class, $this->agent);
    }

    private function site(?Client $owner = null): Site
    {
        return Site::acrossClients()->create(['domain' => 'shop.example.com', 'mode' => 'classic', 'framework' => 'laravel', 'php_version' => '8.4', 'status' => 'active', 'client_id' => $owner?->id]);
    }

    public function test_a_site_chooses_only_what_is_not_everyones_already(): void
    {
        $site = $this->site();
        $this->actingAs(User::factory()->create());
        $this->agent->shouldReceive('call')->once()->with('site.php_extensions', ['domain' => 'shop.example.com', 'extensions' => ['imagick', 'mongodb'], 'accept_eula' => false])->andReturn(['job_id' => 'j1']);

        $this->siteSetting($site, 'phpExtensions', ['extensions' => ['xdebug']])->assertHasErrors(); // an administrator's
        $this->siteSetting($site, 'phpExtensions', ['extensions' => ['gmp']])->assertHasErrors();    // on for all already
        $this->siteSetting($site, 'phpExtensions', ['extensions' => ['sqlsrv']])->assertHasErrors(); // the EULA
        $this->siteSetting($site, 'phpExtensions', ['extensions' => ['mongodb', 'imagick']])->assertHasNoErrors();
        $this->siteSetting($site, 'phpExtensions', ['extensions' => ['gd']])->assertHasNoErrors(); // busy while it runs: not opened
    }

    public function test_an_isolated_site_gets_its_packages_limits_and_new_ones_when_the_package_changes(): void
    {
        $package = Package::factory()->create(['php_memory_mb' => 512, 'php_cpu_percent' => 150]);
        $client = Client::factory()->for($package)->create();
        $site = $this->site($client);
        $this->actingAs(User::factory()->create());
        $this->agent->shouldReceive('call')->once()->with('site.isolation', ['domain' => 'shop.example.com', 'isolated' => true, 'memory_mb' => 512, 'cpu_percent' => 150])->andReturn([]);

        $this->siteSetting($site, 'isolation', ['isolated' => true])->assertHasNoErrors()->assertNotified('shop.example.com běží ve vlastním PHP-FPM');
        $this->assertTrue($site->fresh()->php_isolated);

        $package->update(['php_memory_mb' => 1024]);
        $this->agent->shouldReceive('call')->once()->with('site.isolation', ['domain' => 'shop.example.com', 'isolated' => true, 'memory_mb' => 1024, 'cpu_percent' => 150])->andReturn([]);
        app(ManageClients::class)->applyToServer($client->fresh());
    }

    public function test_the_php_page_moves_an_extension_between_all_sites_and_chosen_ones(): void
    {
        $this->actingAs(User::factory()->create());
        $this->agent->shouldReceive('call')->once()->with('php.extension_scope', ['version' => '8.4', 'extension' => 'imagick', 'global' => true])->andReturn(['job_id' => 'j2']);

        $this->get('/php')->assertOk()->assertSee('imagick · vybrané weby');
        $this->pageAction(Livewire::test(PhpPage::class), 'scope_8_4', ['extension' => 'imagick', 'scope' => 'global'])->assertHasNoErrors();
    }

    public function test_a_site_sets_its_own_databases_slow_sql_limit_only(): void
    {
        $client = Client::factory()->create();
        $site = $this->site($client);
        Database::create(['engine' => 'mariadb', 'name' => 'shop', 'site_id' => $site->id, 'client_id' => $client->id]);
        $this->agent->shouldReceive('call')->with('db.slow_queries', Mockery::any())->andReturn(['engine' => 'mariadb', 'name' => 'shop', 'ms' => 1000, 'own' => false, 'groups' => []]);
        $this->agent->shouldReceive('call')->once()->with('db.slowlog_set', ['engine' => 'mariadb', 'name' => 'shop', 'ms' => 250])->andReturn([]);
        $this->agent->shouldNotReceive('call')->with('db.slowlog_set', ['engine' => 'mariadb', 'ms' => Mockery::any()]);
        $this->actingAs(User::factory()->forClient($client)->create());

        $key = 'db_'.md5('mariadb:shop');
        $this->pageAction(Livewire::test(SiteDiagnosticsPage::class, ['record' => $site->id]), 'sqlSite', [$key => '250'])->assertHasNoErrors()->assertNotified('Limity pomalých SQL uloženy');
    }
}

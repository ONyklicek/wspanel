<?php

namespace Tests\Feature;

use App\Livewire\Pages\PhpPage;
use App\Models\AgentTask;
use App\Models\Setting;
use App\Models\Site;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Support\RuntimeLifecycle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Mockery;
use Mockery\MockInterface;
use Tests\Concerns\RunsWireActions;
use Tests\TestCase;

class PhpPageTest extends TestCase
{
    use RefreshDatabase;
    use RunsWireActions;

    private MockInterface $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agent = Mockery::mock(AgentClient::class);
        $this->agent->shouldReceive('call')->with('php.status')->andReturn([
            'versions' => [
                ['version' => '8.3', 'installed' => true, 'default' => false, 'extensions' => ['intl'], 'available' => ['intl', 'redis']],
                ['version' => '8.4', 'installed' => true, 'default' => true, 'extensions' => ['intl', 'redis'], 'available' => ['imagick', 'intl', 'redis']],
            ],
            'installable' => ['8.5'],
            'frankenphp' => ['version' => 'FrankenPHP v1.13.5 PHP 8.5.12', 'php' => '8.5', 'extensions' => ['core', 'redis']],
        ])->byDefault();
        $this->agent->shouldReceive('call')->with('job.status', Mockery::any())->andReturn(['status' => 'done', 'output' => []])->byDefault();
        $this->app->instance(AgentClient::class, $this->agent);
        $this->actingAs(User::factory()->create());
    }

    public function test_versions_extensions_and_sites_are_shown(): void
    {
        Site::create(['domain' => 'shop.example.com', 'mode' => 'classic', 'framework' => 'laravel', 'php_version' => '8.4', 'status' => 'active']);
        Site::create(['domain' => 'fast.example.com', 'mode' => 'worker', 'framework' => 'laravel', 'php_version' => '8.5', 'status' => 'active']);

        $this->get('/php')->assertOk()
            ->assertSee('PHP 8.4')->assertSee('výchozí pro nové weby')->assertSee('shop.example.com')
            ->assertSee('redis')->assertSee('FrankenPHP')->assertSee('fast.example.com');
    }

    public function test_an_extension_is_installed(): void
    {
        $this->agent->shouldReceive('call')->once()->with('php.extensions', ['versions' => ['8.4'], 'install' => ['imagick'], 'remove' => [], 'accept_eula' => false])->andReturn(['job_id' => 'j1']);

        // In the background: the page says so, then how it ended.
        $this->pageAction(Livewire::test(PhpPage::class), 'addExtension_8_4', ['versions' => ['8.4'], 'extensions' => ['imagick']])
            ->assertHasNoErrors()
            ->assertNotified('Spuštěno na pozadí')
            ->assertSee('PHP 8.4: instalace imagick')
            ->call('pollBackgroundJobs')
            ->assertNotified('PHP 8.4: rozšíření nainstalována');
    }

    public function test_extensions_are_installed_for_several_versions_at_once(): void
    {
        $this->agent->shouldReceive('call')->once()->with('php.extensions', ['versions' => ['8.3', '8.4'], 'install' => ['redis', 'imagick'], 'remove' => [], 'accept_eula' => false])->andReturn(['job_id' => 'j1']);

        $this->pageAction(Livewire::test(PhpPage::class), 'addExtensions', ['versions' => ['8.3', '8.4'], 'extensions' => ['redis', 'imagick']])
            ->assertHasNoErrors()
            ->assertNotified('Spuštěno na pozadí');
    }

    public function test_the_mssql_drivers_need_microsofts_licence(): void
    {
        $this->agent->shouldReceive('call')->with('php.status')->andReturn([
            'versions' => [['version' => '8.4', 'installed' => true, 'default' => true, 'extensions' => [], 'available' => ['sqlsrv', 'pdo-sqlsrv']]],
            'installable' => [], 'frankenphp' => [],
        ]);
        $this->agent->shouldReceive('call')->once()->with('php.extensions', ['versions' => ['8.4'], 'install' => ['sqlsrv', 'pdo-sqlsrv'], 'remove' => [], 'accept_eula' => true])->andReturn(['job_id' => 'j1']);

        $this->pageAction(Livewire::test(PhpPage::class), 'addExtensions', ['versions' => ['8.4'], 'extensions' => ['sqlsrv', 'pdo-sqlsrv']])
            ->assertHasErrors();
        $this->pageAction(Livewire::test(PhpPage::class), 'addExtensions', ['versions' => ['8.4'], 'extensions' => ['sqlsrv', 'pdo-sqlsrv'], 'accept_eula' => true])
            ->assertHasNoErrors();
    }

    public function test_a_connection_to_mssql_is_tested(): void
    {
        $this->agent->shouldReceive('call')->with('php.status')->andReturn([
            'versions' => [['version' => '8.4', 'installed' => true, 'default' => true, 'extensions' => ['sqlsrv'], 'available' => ['sqlsrv']]],
            'installable' => [], 'frankenphp' => [],
        ]);
        $this->agent->shouldReceive('call')->once()->with('mssql.test', Mockery::on(fn ($p) => $p['host'] === 'sql.firma.local' && $p['port'] === 1433 && $p['password'] === 'tajne' && $p['encrypt'] === 'yes'))
            ->andReturn(['ok' => true, 'version' => 'Microsoft SQL Server 2022 (RTM) - 16.0.1000.6']);

        $this->pageAction(Livewire::test(PhpPage::class), 'testMssql', ['host' => 'sql.firma.local', 'user' => 'app', 'password' => 'tajne', 'encrypt' => 'yes'])
            ->assertHasNoErrors()
            ->assertNotified('Připojeno');
    }

    public function test_only_offered_extensions_can_be_chosen(): void
    {
        $this->agent->shouldNotReceive('call')->with('php.extensions', Mockery::any());
        $this->agent->shouldNotReceive('call')->with('php.extension', Mockery::any());

        $this->pageAction(Livewire::test(PhpPage::class), 'addExtension_8_4', ['versions' => ['8.4'], 'extensions' => ['mongodb']])->assertHasErrors(); // not in the repository
        $this->pageAction(Livewire::test(PhpPage::class), 'addExtensions', ['versions' => ['7.4'], 'extensions' => ['redis']])->assertHasErrors();
        $this->pageAction(Livewire::test(PhpPage::class), 'removeExtension_8_3', ['extension' => 'fpm'])->assertHasErrors();
    }

    public function test_a_php_version_is_installed(): void
    {
        $this->agent->shouldReceive('call')->once()->with('php.install', ['version' => '8.5'])->andReturn(['job_id' => 'j2']);

        $this->pageAction(Livewire::test(PhpPage::class), 'installVersion', ['version' => '8.5'])
            ->assertHasNoErrors()
            ->assertNotified('Spuštěno na pozadí')
            ->call('pollBackgroundJobs')
            ->assertNotified('PHP 8.5 nainstalováno');
    }

    public function test_a_newer_version_sury_publishes_is_offered_as_new(): void
    {
        $this->agent->shouldReceive('call')->with('php.status')->andReturn([
            'versions' => [['version' => '8.4', 'installed' => true, 'default' => true, 'extensions' => [], 'available' => []]],
            'installable' => ['8.5', '8.6'], 'new' => ['8.6'], 'frankenphp' => [],
        ]);
        $this->agent->shouldReceive('call')->once()->with('php.install', ['version' => '8.6'])->andReturn(['job_id' => 'j3']);

        $this->pageAction(Livewire::test(PhpPage::class), 'installVersion', ['version' => '8.6'])->assertHasNoErrors();
    }

    public function test_the_end_of_life_is_shown(): void
    {
        Setting::put(RuntimeLifecycle::SETTING, ['products' => ['php' => [
            '8.3' => ['eol' => now()->subDay()->toDateString(), 'latest' => '8.3.30', 'lts' => false, 'maintained' => false],
            '8.4' => ['eol' => now()->addDays(30)->toDateString(), 'latest' => '8.4.28', 'lts' => false, 'maintained' => true],
        ]]]);

        $this->get('/php')->assertOk()->assertSee('bez podpory')->assertSee('podpora končí '.now()->addDays(30)->format('j. n. Y'));
    }

    public function test_sites_move_to_another_version(): void
    {
        $a = Site::create(['domain' => 'a.example.com', 'mode' => 'classic', 'framework' => 'php', 'php_version' => '8.3', 'status' => 'active']);
        Site::create(['domain' => 'b.example.com', 'mode' => 'classic', 'framework' => 'php', 'php_version' => '8.4', 'status' => 'active']);

        $this->pageAction(Livewire::test(PhpPage::class), 'moveSites_8_3', ['to' => '8.4'])
            ->assertHasNoErrors()
            ->assertNotified('Převod webů spuštěn');
        $tasks = AgentTask::query()->where('op', 'site.set_version')->get();
        $this->assertCount(1, $tasks, 'only the site on 8.3 moves');
        $this->assertSame($a->id, (int) $tasks->first()->subject_id);
    }

    public function test_a_version_is_removed_only_without_sites(): void
    {
        Site::create(['domain' => 'a.example.com', 'mode' => 'classic', 'framework' => 'php', 'php_version' => '8.3', 'status' => 'active']);
        $this->agent->shouldNotReceive('call')->with('php.remove', Mockery::any());
        $page = Livewire::test(PhpPage::class);
        $this->assertTrue($page->instance()->removeVersionAction('8.3')->isHidden(), 'a version a site runs on');
        $this->assertTrue($page->instance()->removeVersionAction('8.4')->isHidden(), 'the panel\'s own PHP');
        $this->assertTrue($page->instance()->moveSitesAction('8.4')->isHidden(), 'no site to move');
        // Hidden is enforced: mounting it opens nothing and runs nothing.
        $this->pageAction($page, 'removeVersion_8_4')->assertSet('mountedActions', []);
    }

    public function test_a_version_is_removed(): void
    {
        $this->agent->shouldReceive('call')->once()->with('php.remove', ['version' => '8.3'])->andReturn(['job_id' => 'j4']);

        $this->pageAction(Livewire::test(PhpPage::class), 'removeVersion_8_3')
            ->assertHasNoErrors()
            ->assertNotified('Spuštěno na pozadí')
            ->call('pollBackgroundJobs')
            ->assertNotified('PHP 8.3 odebráno');
    }
}

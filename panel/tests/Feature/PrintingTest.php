<?php

namespace Tests\Feature;

use App\Livewire\Pages\ModulesPage;
use App\Livewire\Pages\PrintingPage;
use App\Models\Site;
use App\Models\User;
use App\Services\Agent\AgentClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Mockery;
use Mockery\MockInterface;
use Tests\Concerns\RunsWireActions;
use Tests\TestCase;

/** Printing: CUPS as a module, its printers and jobs, and the printers of a site. */
class PrintingTest extends TestCase
{
    use RefreshDatabase;
    use RunsWireActions;

    private MockInterface $agent;

    /** @var array<string, mixed> */
    private array $office = ['name' => 'Office', 'uri' => 'ipp://192.168.1.20/ipp/print', 'info' => 'Office printer', 'location' => '', 'make_model' => 'HP LaserJet',
        'state' => 'idle', 'accepting' => true, 'default' => true, 'shared' => false, 'sites' => []];

    protected function setUp(): void
    {
        parent::setUp();
        $this->agent = Mockery::mock(AgentClient::class);
        $this->agent->shouldReceive('call')->andReturn([])->byDefault();
        $this->app->instance(AgentClient::class, $this->agent);
        $this->actingAs(User::factory()->create());
    }

    private function installed(): void
    {
        $this->agent->shouldReceive('call')->with('cups.status')->andReturn(['installed' => true, 'running' => true, 'version' => '2.4.10', 'printers' => 1, 'sites' => 0]);
        $this->agent->shouldReceive('call')->with('cups.printers')->andReturn(['printers' => [$this->office], 'shared' => false, 'subnets' => []]);
        $this->agent->shouldReceive('call')->with('cups.jobs', Mockery::any())->andReturn(['jobs' => [
            ['id' => 'Office-7', 'printer' => 'Office', 'user' => 'web_shop_example_com', 'site' => 'shop.example.com', 'size' => 2048, 'submitted' => 1797660000, 'when' => '', 'state' => 'printing'],
        ]]);
    }

    public function test_the_module_is_installed_from_the_modules_page(): void
    {
        $this->agent->shouldReceive('call')->with('cups.status')->andReturn(['installed' => false]);
        $this->agent->shouldReceive('call')->once()->with('cups.install')->andReturn(['job_id' => 'j1']);

        $this->get('/modules')->assertOk()->assertSee('Tisk (CUPS)');
        $this->get('/printing')->assertForbidden();
        Livewire::test(ModulesPage::class)->call('mountAction', 'installCups')->call('callMountedAction')->assertNotified('Spuštěno na pozadí');
    }

    public function test_the_page_shows_the_printers_and_the_queue(): void
    {
        $this->installed();

        $this->get('/printing')->assertOk()->assertSee('Office printer')->assertSee('Office-7')->assertSee('shop.example.com');
    }

    public function test_a_client_never_manages_the_printers(): void
    {
        $this->installed();
        $this->actingAs(User::factory()->forClient()->create());

        $this->get('/printing')->assertForbidden();
    }

    public function test_a_printer_is_added_in_the_background_with_its_driver(): void
    {
        $this->installed();
        $this->agent->shouldReceive('call')->once()->with('cups.printer_add', [
            'name' => 'Labels', 'uri' => 'socket://192.168.1.30:9100', 'model' => 'raw', 'info' => 'Zebra', 'location' => '', 'default' => false, 'shared' => false,
        ])->andReturn(['job_id' => 'j2']);

        $this->pageAction(Livewire::test(PrintingPage::class), 'addPrinter', ['name' => 'Labels', 'uri' => 'socket://192.168.1.30:9100', 'model' => 'raw', 'info' => 'Zebra', 'default' => false])
            ->assertNotified('Spuštěno na pozadí');
    }

    public function test_a_printer_takes_a_driver_found_by_the_search_and_no_other(): void
    {
        $this->installed();
        $this->agent->shouldReceive('call')->with('cups.drivers', Mockery::any())->andReturn(['drivers' => [['name' => 'drv:///brother.drv/hl5350.ppd', 'model' => 'Brother HL-5350DN']], 'packages' => [], 'installed' => []]);
        $this->agent->shouldReceive('call')->once()->with('cups.printer_add', Mockery::on(fn ($p) => $p['model'] === 'drv:///brother.drv/hl5350.ppd'))->andReturn(['job_id' => 'j3']);
        $printer = ['name' => 'Brother', 'uri' => 'socket://192.168.1.31:9100', 'model' => 'driver'];

        $this->pageAction(Livewire::test(PrintingPage::class), 'addPrinter', $printer + ['driver' => 'drv:///made-up.ppd'])->assertHasErrors();
        $this->pageAction(Livewire::test(PrintingPage::class), 'addPrinter', $printer + ['driver' => 'drv:///brother.drv/hl5350.ppd'])->assertHasNoErrors()
            ->assertNotified('Spuštěno na pozadí');
    }

    public function test_a_job_is_cancelled_and_a_printer_paused(): void
    {
        $this->installed();
        $this->agent->shouldReceive('call')->once()->with('cups.job', ['id' => 'Office-7', 'action' => 'cancel'])->andReturn([]);
        $this->agent->shouldReceive('call')->once()->with('cups.printer_state', ['name' => 'Office', 'action' => 'pause', 'reason' => ''])->andReturn([]);

        Livewire::test(PrintingPage::class)
            ->call('jobAction', 'Office-7', 'cancel')->assertNotified('Úloha Office-7 zrušena')
            ->call('printerState', 'Office', 'pause')->assertNotified('Tiskárna Office pozastavena');
    }

    public function test_a_site_gets_its_printers_with_the_default_first(): void
    {
        $this->agent->shouldReceive('call')->with('cups.printers')->andReturn(['printers' => [$this->office, ['name' => 'Labels'] + $this->office], 'shared' => false, 'subnets' => []]);
        $this->installed();
        $site = Site::create(['domain' => 'shop.example.com', 'mode' => 'classic', 'framework' => 'laravel', 'php_version' => '8.4', 'status' => 'active']);
        $this->agent->shouldReceive('call')->once()->with('site.printing', ['domain' => 'shop.example.com', 'printers' => ['Office', 'Labels'], 'default' => 'Labels'])
            ->andReturn(['default' => 'Labels']);

        $this->siteSetting($site, 'printing', ['printers' => ['Office', 'Labels'], 'default' => 'Labels'])->assertNotified('Web tiskne na Office, Labels');
        $this->assertSame(['Labels', 'Office'], $site->fresh()->printers);
    }

    public function test_a_removed_printer_leaves_the_sites(): void
    {
        $this->installed();
        $site = Site::create(['domain' => 'shop.example.com', 'mode' => 'classic', 'framework' => 'laravel', 'php_version' => '8.4', 'status' => 'active', 'printers' => ['Office']]);
        $this->agent->shouldReceive('call')->once()->with('cups.printer_remove', ['name' => 'Office'])->andReturn(['removed' => true]);

        Livewire::test(PrintingPage::class)->call('removePrinter', 'Office')->assertNotified('Tiskárna Office odebrána');
        $this->assertNull($site->fresh()->printers);
    }
}

<?php

namespace Tests\Feature;

use App\Actions\Monitoring\SiteTraces;
use App\Livewire\Sites\SiteTracingPage;
use App\Models\Client;
use App\Models\Site;
use App\Models\SiteTrace;
use App\Models\SiteTraceHour;
use App\Models\User;
use App\Services\Agent\AgentClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Mockery;
use Mockery\MockInterface;
use Tests\Concerns\RunsWireActions;
use Tests\TestCase;

/** Tracing: where each page's time goes, N+1 queries, waterfalls. */
class SiteTracingTest extends TestCase
{
    use RefreshDatabase;
    use RunsWireActions;

    private MockInterface $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agent = Mockery::mock(AgentClient::class);
        $this->agent->shouldReceive('call')->andReturn([])->byDefault();
        $this->app->instance(AgentClient::class, $this->agent);
    }

    private function site(?Client $owner = null): Site
    {
        return Site::acrossClients()->create(['domain' => 'shop.example.com', 'mode' => 'classic', 'framework' => 'laravel', 'php_version' => '8.4', 'status' => 'active',
            'client_id' => $owner?->id, 'trace_ratio' => 10, 'trace_slow' => 1000]);
    }

    /** @return array<string, mixed> */
    private function endpoint(): array
    {
        return ['requests' => 2, 'ms' => 510,
            'by_type' => ['sql' => ['count' => 7, 'ms' => 10.5, 'max' => 3.5], 'http' => ['count' => 1, 'ms' => 250, 'max' => 250]],
            'queries' => ['select * from items where order_id = ?' => ['count' => 5, 'ms' => 5, 'max' => 1]],
            'hosts' => ['https://api.stripe.com' => ['count' => 1, 'ms' => 250, 'max' => 250]],
            'n1' => ['select * from items where order_id = ?' => ['requests' => 1, 'max_repeat' => 5]],
            'samples' => [['t' => now()->timestamp, 'ms' => 420, 'status' => 200, 'memory' => 4194304,
                'spans' => [['sql', 'select * from orders where id = ?', 10, 3.5], ['http', 'https://api.stripe.com', 30, 250]]]]];
    }

    public function test_traces_are_taken_in_and_added_up(): void
    {
        $site = $this->site();
        $hour = now()->startOfHour()->timestamp;
        $this->agent->shouldReceive('call')->with('site.traces', ['domain' => 'shop.example.com'])->twice()->andReturn(['hours' => [$hour => ['GET /orders/{id}' => $this->endpoint()]]]);

        app(SiteTraces::class)->collect($site);
        app(SiteTraces::class)->collect($site);

        $row = SiteTraceHour::sole();
        $this->assertSame(4, $row->requests);
        $this->assertEquals(['count' => 14, 'ms' => 21, 'max' => 3.5], $row->by_type['sql']); // JSON keeps 21.0 as 21
        $this->assertSame(['requests' => 2, 'max_repeat' => 5], $row->n1['select * from items where order_id = ?']);
        $this->assertSame(2, SiteTrace::count());

        $s = app(SiteTraces::class)->summary($site, 24);
        $this->assertSame(['total' => 255, 'sql' => 5, 'http' => 125, 'cache' => 0, 'view' => 0, 'php' => 125], $s['endpoints'][0]['avg']);
        $this->assertSame('https://api.stripe.com', $s['hosts'][0]['host']);
    }

    public function test_the_tab_warns_about_n_plus_one_and_draws_a_waterfall(): void
    {
        $site = $this->site();
        $this->agent->shouldReceive('call')->with('site.traces', Mockery::any())->andReturn(['hours' => [now()->startOfHour()->timestamp => ['GET /orders/{id}' => $this->endpoint()]]]);
        app(SiteTraces::class)->collect($site);
        $this->actingAs(User::factory()->create());

        $this->get('/sites/'.$site->id.'/tracing')->assertOk()->assertSee('N+1 dotazy')->assertSee('select * from items where order_id = ?')->assertSee('https://api.stripe.com');
        Livewire::test(SiteTracingPage::class, ['record' => $site->id])
            ->call('showTrace', SiteTrace::sole()->id)
            ->assertSee('select * from orders where id = ?')->assertSee('2 operací');
    }

    public function test_tracing_is_switched_on(): void
    {
        $site = $this->site();
        $site->update(['trace_ratio' => 0, 'trace_slow' => 0]);
        $this->actingAs(User::factory()->create());
        $this->agent->shouldReceive('call')->once()->with('site.observe', ['domain' => 'shop.example.com', 'trace_ratio' => 5, 'trace_slow' => 1000])
            ->andReturn(['domain' => 'shop.example.com', 'profile_period' => 0, 'trace_ratio' => 5, 'trace_slow' => 1000, 'extensions' => ['opentelemetry']]);

        $this->pageAction(Livewire::test(SiteTracingPage::class, ['record' => $site->id]), 'tracing', ['ratio' => '5', 'slow' => '1000'])->assertHasNoErrors();
        $this->assertSame(5, $site->fresh()->trace_ratio);
    }

    public function test_another_clients_traces_stay_hidden(): void
    {
        [$alice, $bob] = Client::factory()->count(2)->create();
        $other = $this->site($bob);
        $trace = SiteTrace::create(['site_id' => $other->id, 'endpoint' => 'GET /secret', 'at' => now(), 'ms' => 1, 'spans' => []]);
        $own = Site::acrossClients()->create(['domain' => 'alice.example.com', 'mode' => 'classic', 'framework' => 'php', 'php_version' => '8.4', 'status' => 'active', 'client_id' => $alice->id]);
        $this->actingAs(User::factory()->forClient($alice)->create());

        $this->get('/sites/'.$other->id.'/tracing')->assertNotFound();
        Livewire::test(SiteTracingPage::class, ['record' => $own->id])->call('showTrace', $trace->id)->assertDontSee('GET /secret');
    }
}

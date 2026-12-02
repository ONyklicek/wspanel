<?php

namespace Tests\Feature;

use App\Actions\Monitoring\SiteProfiles;
use App\Livewire\Sites\SiteProfilingPage;
use App\Models\Client;
use App\Models\Site;
use App\Models\SiteProfileHour;
use App\Models\User;
use App\Services\Agent\AgentClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Mockery;
use Mockery\MockInterface;
use Tests\Concerns\RunsWireActions;
use Tests\TestCase;

/** Continuous profiling: stacks taken in, flame graphs, what grew. */
class SiteProfilingTest extends TestCase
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
        return Site::acrossClients()->create(['domain' => 'shop.example.com', 'mode' => 'classic', 'framework' => 'laravel', 'php_version' => '8.4', 'status' => 'active', 'client_id' => $owner?->id, 'profile_period' => 20]);
    }

    public function test_stacks_are_taken_in_and_added_up(): void
    {
        $site = $this->site();
        $hour = now()->startOfHour()->timestamp;
        $this->agent->shouldReceive('call')->with('site.profiles', ['domain' => 'shop.example.com'])->twice()->andReturn(
            ['hours' => [$hour => ['GET /orders/{id}' => ['requests' => 2, 'ms' => 200, 'samples' => 20, 'stacks' => ['index.php;App\\Orders::show' => 18, 'index.php;PDOStatement::execute' => 2]]]]],
            ['hours' => [$hour => ['GET /orders/{id}' => ['requests' => 1, 'ms' => 100, 'samples' => 10, 'stacks' => ['index.php;PDOStatement::execute' => 10]]]]],
        );

        app(SiteProfiles::class)->collect($site);
        app(SiteProfiles::class)->collect($site);

        $row = SiteProfileHour::sole();
        $this->assertSame(3, $row->requests);
        $this->assertSame(['index.php;App\\Orders::show' => 18, 'index.php;PDOStatement::execute' => 12], $row->stacks);
    }

    public function test_the_tree_self_time_and_growth(): void
    {
        $now = ['main;a;b' => 60, 'main;a;c' => 30, 'main;d' => 10];
        $tree = SiteProfiles::tree($now);
        $this->assertSame(100, $tree['value']);
        $this->assertSame('main', $tree['children'][0]['name']);
        $this->assertSame(['a', 'd'], array_column($tree['children'][0]['children'], 'name'));

        $this->assertEqualsWithDelta(0.6, SiteProfiles::selfTime($now)['b'], 0.001);
        $growth = SiteProfiles::growth($now, ['main;a;b' => 20, 'main;a;c' => 60, 'main;d' => 20]);
        $this->assertSame('b', $growth[0]['function']);
        $this->assertCount(1, $growth, 'only what grew');

        $rects = SiteProfilingPage::rectangles($tree);
        $this->assertSame(['x' => 0.0, 'w' => 60.0, 'd' => 2, 'name' => 'b', 'value' => 60, 'path' => 'main;a;b'], $rects[2]);
    }

    public function test_the_tab_draws_the_flame_graph_and_zooms(): void
    {
        $site = $this->site();
        SiteProfileHour::create(['site_id' => $site->id, 'hour' => now()->startOfHour(), 'endpoint' => 'GET /orders/{id}', 'requests' => 3, 'ms' => 300, 'samples' => 30,
            'stacks' => ['index.php;App\\Orders::show;App\\Orders::load' => 20, 'index.php;PDOStatement::execute' => 10]]);
        $this->actingAs(User::factory()->create());

        $this->get('/sites/'.$site->id.'/profiling')->assertOk()->assertSee('GET /orders/{id}')->assertSee('App\\Orders::show');
        Livewire::test(SiteProfilingPage::class, ['record' => $site->id])
            ->call('zoom', 'index.php;App\\Orders::show')
            ->assertSee('App\\Orders::load')->assertDontSee('PDOStatement::execute');
    }

    public function test_profiling_is_switched_on(): void
    {
        $site = $this->site();
        $site->update(['profile_period' => 0]);
        $this->actingAs(User::factory()->create());
        // The agent turns Excimer on for the site with it (installing it where it is missing).
        $this->agent->shouldReceive('call')->once()->with('site.observe', ['domain' => 'shop.example.com', 'profile_period' => 20])
            ->andReturn(['domain' => 'shop.example.com', 'profile_period' => 20, 'trace_ratio' => 0, 'trace_slow' => 0, 'extensions' => ['excimer']]);

        $this->pageAction(Livewire::test(SiteProfilingPage::class, ['record' => $site->id]), 'profiling', ['period' => '20'])->assertHasNoErrors();
        $this->assertSame(20, $site->fresh()->profile_period);
        $this->assertSame(['excimer'], $site->fresh()->php_extensions, 'the site lists what it loads now');
    }

    public function test_another_clients_profiles_are_not_found(): void
    {
        [$alice, $bob] = Client::factory()->count(2)->create();
        $other = $this->site($bob);
        $this->actingAs(User::factory()->forClient($alice)->create());

        $this->get('/sites/'.$other->id.'/profiling')->assertNotFound();
    }
}

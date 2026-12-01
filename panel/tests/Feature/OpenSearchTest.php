<?php

namespace Tests\Feature;

use App\Livewire\Pages\ModulesPage;
use App\Models\Client;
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

/** OpenSearch: one server, a user per site within the package's count. */
class OpenSearchTest extends TestCase
{
    use RefreshDatabase;
    use RunsWireActions;

    private MockInterface $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agent = Mockery::mock(AgentClient::class);
        $this->agent->shouldReceive('call')->andReturn([])->byDefault();
        $this->agent->shouldReceive('call')->with('opensearch.status')->andReturn(['installed' => true, 'version' => '3.1.0', 'health' => 'green', 'sites' => 0])->byDefault();
        $this->app->instance(AgentClient::class, $this->agent);
    }

    public function test_the_module_installs_with_the_chosen_heap(): void
    {
        $this->agent->shouldReceive('call')->with('opensearch.status')->andReturn(['installed' => false]);
        $this->agent->shouldReceive('call')->once()->with('opensearch.install', ['heap_mb' => 2048])->andReturn(['job_id' => 'j1']);
        $this->actingAs(User::factory()->create());

        $this->pageAction(Livewire::test(ModulesPage::class), 'installOpenSearch', ['heap' => '2048'])->assertHasNoErrors();
    }

    public function test_a_clients_sites_get_opensearch_up_to_the_packages_count(): void
    {
        $client = Client::factory()->for(Package::factory()->create(['max_opensearch_sites' => 1]))->create();
        $a = Site::acrossClients()->create(['domain' => 'a.example.com', 'mode' => 'classic', 'framework' => 'laravel', 'php_version' => '8.4', 'status' => 'active', 'client_id' => $client->id]);
        $b = Site::acrossClients()->create(['domain' => 'b.example.com', 'mode' => 'classic', 'framework' => 'laravel', 'php_version' => '8.4', 'status' => 'active', 'client_id' => $client->id]);
        $this->agent->shouldReceive('call')->once()->with('site.opensearch', ['domain' => 'a.example.com', 'enabled' => true, 'wipe' => false])->andReturn([]);
        $this->agent->shouldNotReceive('call')->with('site.opensearch', ['domain' => 'b.example.com', 'enabled' => true, 'wipe' => false]);
        $this->actingAs(User::factory()->forClient($client)->create());

        $this->siteSetting($a, 'opensearch', ['enabled' => true])->assertNotified('OpenSearch zapnut, údaje jsou v .env');
        $this->siteSetting($b, 'opensearch', ['enabled' => true])->assertNotified('Limit balíčku');
        $this->assertFalse($b->fresh()->opensearch);
    }
}

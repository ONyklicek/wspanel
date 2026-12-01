<?php

namespace Tests\Feature;

use App\Actions\Server\ManageTypesense;
use App\Exceptions\LimitReachedException;
use App\Models\Client;
use App\Models\Package;
use App\Models\Site;
use App\Models\User;
use App\Services\Agent\AgentClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Mockery\MockInterface;
use Tests\Concerns\RunsWireActions;
use Tests\TestCase;

/** Typesense: a site's own instance within its package's limit. */
class TypesenseTest extends TestCase
{
    use RefreshDatabase;
    use RunsWireActions;

    private MockInterface $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agent = Mockery::mock(AgentClient::class);
        $this->agent->shouldReceive('call')->andReturn([])->byDefault();
        $this->agent->shouldReceive('call')->with('typesense.status')->andReturn(['installed' => true, 'version' => '30.2', 'sites' => 0])->byDefault();
        $this->app->instance(AgentClient::class, $this->agent);
    }

    private function site(?Client $owner = null): Site
    {
        return Site::acrossClients()->create(['domain' => 's.example.com', 'mode' => 'classic', 'framework' => 'laravel', 'php_version' => '8.4', 'status' => 'active', 'client_id' => $owner?->id]);
    }

    public function test_a_site_switches_on_its_own_typesense_and_off_again(): void
    {
        $site = $this->site();
        $this->actingAs(User::factory()->create());
        $this->agent->shouldReceive('call')->once()->with('site.typesense', ['domain' => 's.example.com', 'enabled' => true, 'maxmemory_mb' => 1024])->andReturn(['port' => 300]);
        $this->agent->shouldReceive('call')->once()->with('site.typesense', ['domain' => 's.example.com', 'enabled' => false, 'wipe' => true])->andReturn([]);

        $this->siteSetting($site, 'typesense', ['enabled' => true, 'memory' => '1024'])->assertNotified('Typesense běží, adresa a klíč jsou v .env');
        $this->assertSame(1024, $site->fresh()->typesense_mb);
        $this->siteSetting($site->fresh(), 'typesense', ['enabled' => false, 'wipe' => true])->assertNotified('Typesense vypnut');
        $this->assertNull($site->fresh()->typesense_mb);
    }

    public function test_the_package_limits_a_clients_memory_or_forbids_it(): void
    {
        $client = Client::factory()->for(Package::factory()->create(['max_typesense_mb' => 512]))->create();
        $site = $this->site($client);
        $this->agent->shouldNotReceive('call')->with('site.typesense', Mockery::any());
        $this->actingAs(User::factory()->forClient($client)->create());

        $this->siteSetting($site, 'typesense', ['enabled' => true, 'memory' => '2048'])->assertHasErrors(); // not offered

        $client->package->update(['max_typesense_mb' => 0]);
        $this->siteSetting($site->fresh(), 'typesense', ['enabled' => true, 'memory' => '256']); // not offered at all
        $this->assertNull($site->fresh()->typesense_mb);
        $this->expectException(LimitReachedException::class);
        app(ManageTypesense::class)->set($site->fresh(), 256); // and refused below the UI
    }
}

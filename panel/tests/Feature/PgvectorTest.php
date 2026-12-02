<?php

namespace Tests\Feature;

use App\Actions\Server\ManagePgvector;
use App\Livewire\Databases\ViewDatabase;
use App\Models\Database;
use App\Models\Site;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/** pgvector: the extension switched on per PostgreSQL database (it needs a superuser, the panel's). */
class PgvectorTest extends TestCase
{
    use RefreshDatabase;

    private MockInterface $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agent = Mockery::mock(AgentClient::class);
        $this->agent->shouldReceive('call')->andReturn([])->byDefault();
        $this->agent->shouldReceive('call')->with('pgvector.status')->andReturn(['installed' => true, 'postgresql' => true, 'databases' => []])->byDefault();
        $this->app->instance(AgentClient::class, $this->agent);
        $this->actingAs(User::factory()->create());
    }

    public function test_a_postgresql_database_switches_pgvector_on_and_off(): void
    {
        $db = Database::acrossClients()->create(['engine' => 'postgresql', 'name' => 'shop']);
        $this->agent->shouldReceive('call')->once()->with('db.pgvector', ['name' => 'shop', 'enabled' => true])->andReturn(['version' => '0.8.0']);
        $this->agent->shouldReceive('call')->once()->with('db.pgvector', ['name' => 'shop', 'enabled' => false])->andReturn([]);

        Livewire::test(ViewDatabase::class, ['record' => $db->id])->call('mountAction', 'pgvector')->call('callMountedAction')
            ->assertNotified('pgvector zapnut v shop');
        $this->assertTrue($db->fresh()->pgvector);
        Livewire::test(ViewDatabase::class, ['record' => $db->id])->call('mountAction', 'pgvector')->call('callMountedAction')
            ->assertNotified('pgvector vypnut v shop');
        $this->assertFalse($db->fresh()->pgvector);
    }

    public function test_a_mariadb_database_has_no_pgvector(): void
    {
        $db = Database::acrossClients()->create(['engine' => 'mariadb', 'name' => 'blog']);
        $this->agent->shouldNotReceive('call')->with('db.pgvector', Mockery::any());
        $this->expectException(AgentException::class);
        app(ManagePgvector::class)->set($db, true);
    }

    public function test_a_table_still_using_it_keeps_it_on(): void
    {
        $db = Database::acrossClients()->create(['engine' => 'postgresql', 'name' => 'shop', 'pgvector' => true]);
        $this->agent->shouldReceive('call')->with('db.pgvector', ['name' => 'shop', 'enabled' => false])->andThrow(new AgentException('conflict', 'tables of shop still use vector columns'));
        try {
            app(ManagePgvector::class)->set($db, false);
            $this->fail('switched off while used');
        } catch (AgentException) {
        }
        $this->assertTrue($db->fresh()->pgvector);
    }

    public function test_an_imported_database_that_brought_the_extension_is_marked(): void
    {
        $site = Site::acrossClients()->create(['domain' => 'vec.example.com', 'mode' => 'classic', 'framework' => 'laravel', 'php_version' => '8.4', 'status' => 'active']);
        $vec = Database::acrossClients()->create(['engine' => 'postgresql', 'name' => 'c1_vec', 'site_id' => $site->id]);
        $plain = Database::acrossClients()->create(['engine' => 'postgresql', 'name' => 'c1_plain', 'site_id' => $site->id, 'pgvector' => true]);
        $this->agent->shouldReceive('call')->with('pgvector.status')->andReturn(['installed' => true, 'postgresql' => true, 'databases' => ['c1_vec']]);

        app(ManagePgvector::class)->syncSite($site);

        $this->assertTrue($vec->fresh()->pgvector);
        $this->assertFalse($plain->fresh()->pgvector);
    }
}

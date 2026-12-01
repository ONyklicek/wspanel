<?php

namespace Tests\Feature;

use App\Livewire\Pages\ModulesPage;
use App\Models\Site;
use App\Models\User;
use App\Services\Agent\AgentClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Mockery;
use Mockery\MockInterface;
use Tests\Concerns\RunsWireActions;
use Tests\TestCase;

/** RabbitMQ: a module, and a virtual host per site. */
class RabbitMQTest extends TestCase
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
        $this->actingAs(User::factory()->create());
    }

    public function test_the_module_is_installed(): void
    {
        $this->agent->shouldReceive('call')->with('rabbitmq.status')->andReturn(['installed' => false]);
        $this->agent->shouldReceive('call')->once()->with('rabbitmq.install')->andReturn(['job_id' => 'j1']);

        $this->get('/modules')->assertOk()->assertSee('Fronty zpráv (RabbitMQ)');
        Livewire::test(ModulesPage::class)->call('mountAction', 'installRabbitMQ')->call('callMountedAction')->assertNotified('Spuštěno na pozadí');
    }

    public function test_a_site_gets_its_virtual_host_and_the_php_client(): void
    {
        $this->agent->shouldReceive('call')->with('rabbitmq.status')->andReturn(['installed' => true, 'running' => true, 'sites' => 0]);
        $site = Site::create(['domain' => 'q.example.com', 'mode' => 'classic', 'framework' => 'symfony', 'php_version' => '8.4', 'status' => 'active']);
        $this->agent->shouldReceive('call')->once()->with('site.rabbitmq', ['domain' => 'q.example.com', 'enabled' => true, 'max_connections' => 50, 'max_queues' => 200])->andReturn(['vhost' => 'web_q_example_com']);
        $this->agent->shouldReceive('call')->once()->with('site.php_extensions', ['domain' => 'q.example.com', 'extensions' => ['amqp'], 'accept_eula' => false])->andReturn(['job_id' => 'j2']);

        $this->siteSetting($site, 'rabbitmq', ['enabled' => true])->assertNotified('RabbitMQ zapnut, údaje jsou v .env');
        $this->assertTrue($site->fresh()->rabbitmq);
    }
}

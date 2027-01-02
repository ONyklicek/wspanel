<?php

namespace Tests\Feature;

use App\Livewire\Pages\SharedValuesPage;
use App\Models\Client;
use App\Models\Package;
use App\Models\Site;
use App\Models\User;
use App\Services\Agent\AgentClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class SharedValuesTest extends TestCase
{
    use RefreshDatabase;

    private MockInterface $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agent = Mockery::mock(AgentClient::class);
        $this->agent->shouldReceive('call')->andReturn([])->byDefault();
        $this->app->instance(AgentClient::class, $this->agent);
    }

    private function client(?string $group): Client
    {
        return Client::factory()->for(Package::factory())->create(['linux_group' => $group]);
    }

    private function site(string $domain, ?Client $client = null): Site
    {
        return Site::create(['domain' => $domain, 'mode' => 'classic', 'framework' => 'laravel', 'php_version' => '8.4', 'status' => 'active', 'client_id' => $client?->id]);
    }

    private function value(array $over = []): array
    {
        return $over + ['name' => 'SMTP', 'value' => 'abc', 'secret' => false, 'all' => false, 'sites' => ['a.cz'], 'used_by' => []];
    }

    public function test_the_administrator_adds_a_value_for_chosen_sites(): void
    {
        $this->actingAs(User::factory()->create());
        $this->site('a.cz');
        $this->agent->shouldReceive('call')->with('env.shared_list', ['owner' => ''])->andReturn(['values' => [$this->value(['name' => 'OLD', 'used_by' => ['a.cz']])]]);
        $this->agent->shouldReceive('call')->once()->with('env.shared_set', ['owner' => '', 'name' => 'SMTP', 'value' => 'tok', 'secret' => true, 'all' => false, 'sites' => ['a.cz']])->andReturn(['sites' => ['a.cz'], 'problems' => []]);

        Livewire::test(SharedValuesPage::class)->assertSee('OLD')->assertSee('a.cz')
            ->call('add')->set('name', 'bad-name')->call('save')->assertHasErrors(['name', 'value', 'sites'])
            ->set('name', 'OLD')->set('value', 'tok')->set('sites', ['a.cz', 'gone.cz'])->call('save')->assertHasErrors('name')
            ->set('name', 'SMTP')->set('secret', true)->call('save')->assertHasNoErrors()->assertSet('formOpen', false)->assertSet('value', '');
    }

    public function test_a_secret_stays_when_nothing_is_written_and_is_never_shown(): void
    {
        $this->actingAs(User::factory()->create());
        $this->agent->shouldReceive('call')->with('env.shared_list', ['owner' => ''])->andReturn(['values' => [$this->value(['value' => null, 'secret' => true])]]);
        $this->agent->shouldReceive('call')->once()->with('env.shared_set', ['owner' => '', 'name' => 'SMTP', 'secret' => true, 'all' => true, 'sites' => []])->andReturn([]);

        Livewire::test(SharedValuesPage::class)->assertSee('••••')
            ->call('edit', 'SMTP')->assertSet('value', '')->set('secret', false)->set('all', true)->call('save')->assertHasErrors('value')
            ->set('secret', true)->call('save')->assertHasNoErrors();
    }

    public function test_a_client_manages_only_its_own_values_for_its_own_sites(): void
    {
        $client = $this->client('wsc_7');
        $this->site('mine.cz', $client);
        $this->site('foreign.cz');
        $this->actingAs(User::factory()->forClient($client)->create());
        $this->agent->shouldReceive('call')->atLeast()->once()->with('env.shared_list', ['owner' => 'wsc_7'])->andReturn(['values' => []]);
        $this->agent->shouldReceive('call')->once()->with('env.shared_set', ['owner' => 'wsc_7', 'name' => 'K', 'value' => 'v', 'secret' => false, 'all' => false, 'sites' => ['mine.cz']])->andReturn([]);
        $this->agent->shouldNotReceive('call')->with('env.shared_list', ['owner' => '']);

        Livewire::test(SharedValuesPage::class)->assertDontSee('foreign.cz')
            ->call('add')->assertSee('mine.cz')->set('name', 'K')->set('value', 'v')->set('sites', ['mine.cz', 'foreign.cz'])->call('save')->assertHasNoErrors();
    }

    public function test_a_client_without_a_group_never_reaches_the_administrators_values(): void
    {
        $this->actingAs(User::factory()->forClient($this->client(null))->create());
        $this->agent->shouldNotReceive('call')->with('env.shared_list', Mockery::any());

        Livewire::test(SharedValuesPage::class)->assertSee('až budete mít první web');
    }
}

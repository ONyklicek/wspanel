<?php

namespace Tests\Feature;

use App\Actions\Monitoring\SiteErrors;
use App\Livewire\Sites\ErrorList;
use App\Models\Client;
use App\Models\Site;
use App\Models\SiteErrorHour;
use App\Models\SiteErrorIssue;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Notify\Notifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Mockery;
use Mockery\MockInterface;
use Tests\Concerns\RunsWireActions;
use Tests\TestCase;

/** Application errors from the sites' logs (Web → Chyby). */
class SiteErrorsTest extends TestCase
{
    use RefreshDatabase;
    use RunsWireActions;

    private MockInterface $agent;

    private MockInterface $notifier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agent = Mockery::mock(AgentClient::class);
        $this->agent->shouldReceive('call')->andReturn([])->byDefault();
        $this->app->instance(AgentClient::class, $this->agent);
        $this->notifier = Mockery::mock(Notifier::class);
        $this->app->instance(Notifier::class, $this->notifier);
    }

    private function site(?Client $owner = null, string $domain = 'shop.example.com'): Site
    {
        return Site::acrossClients()->create(['domain' => $domain, 'mode' => 'classic', 'framework' => 'laravel', 'php_version' => '8.4', 'status' => 'active', 'client_id' => $owner?->id]);
    }

    /** @return array<string, mixed> */
    private function issue(string $fp = 'abc', int $count = 2, string $level = 'error', ?int $at = null): array
    {
        $at ??= now()->timestamp;

        return ['fingerprint' => $fp, 'level' => $level, 'type' => 'RuntimeException', 'message' => 'Order 98 not found', 'location' => '~/current/app/Orders.php:44',
            'source' => 'php', 'trace' => ['~/current/public/index.php(8): App\\Orders->find()'], 'count' => $count, 'first' => $at - 60, 'last' => $at,
            'release' => '20261201080000', 'hours' => [intdiv($at, 3600) * 3600 => $count]];
    }

    public function test_issues_add_up_and_a_new_one_is_announced_once(): void
    {
        $site = $this->site();
        $this->agent->shouldReceive('call')->with('site.errors', ['domain' => 'shop.example.com'])->twice()
            ->andReturn(['issues' => [$this->issue()]], ['issues' => [$this->issue(count: 3)]]);
        $this->notifier->shouldReceive('broadcast')->once()->with('problems', null, 'Chyby aplikace na shop.example.com', Mockery::on(fn ($b) => str_contains($b, 'Nová chyba: RuntimeException: Order 98 not found')));

        app(SiteErrors::class)->collect($site);
        app(SiteErrors::class)->collect($site);

        $issue = SiteErrorIssue::sole();
        $this->assertSame(5, $issue->count);
        $this->assertSame('20261201080000', $issue->first_release);
        $this->assertSame(5, (int) SiteErrorHour::sole()->errors);
    }

    public function test_a_resolved_issue_that_happens_again_is_reopened_and_announced(): void
    {
        $site = $this->site();
        SiteErrorIssue::create(['site_id' => $site->id, 'fingerprint' => 'abc', 'level' => 'error', 'type' => 'RuntimeException', 'message' => 'x', 'location' => '', 'source' => 'php',
            'trace' => [], 'count' => 4, 'first_seen' => now()->subDay(), 'last_seen' => now()->subDay(), 'status' => 'resolved', 'resolved_at' => now()->subHour()]);
        $this->agent->shouldReceive('call')->with('site.errors', Mockery::any())->andReturn(['issues' => [$this->issue()]]);
        $this->notifier->shouldReceive('broadcast')->once()->with('problems', null, Mockery::any(), Mockery::on(fn ($b) => str_contains($b, 'Chyba se vrátila')));

        app(SiteErrors::class)->collect($site);

        $this->assertSame('open', SiteErrorIssue::sole()->status);
    }

    public function test_ignored_issues_and_warnings_stay_quiet(): void
    {
        $site = $this->site();
        SiteErrorIssue::create(['site_id' => $site->id, 'fingerprint' => 'abc', 'level' => 'error', 'type' => 'X', 'message' => 'x', 'location' => '', 'source' => 'php',
            'trace' => [], 'count' => 1, 'first_seen' => now()->subDay(), 'last_seen' => now()->subDay(), 'status' => 'ignored']);
        $this->agent->shouldReceive('call')->with('site.errors', Mockery::any())->andReturn(['issues' => [$this->issue(), $this->issue('warn', 1, 'warning')]]);
        $this->notifier->shouldNotReceive('broadcast');

        app(SiteErrors::class)->collect($site);

        $this->assertSame(2, SiteErrorIssue::count());
    }

    public function test_the_tab_lists_issues_and_one_is_resolved(): void
    {
        $site = $this->site();
        $issue = SiteErrorIssue::create(['site_id' => $site->id, 'fingerprint' => 'abc', 'level' => 'error', 'type' => 'RuntimeException', 'message' => 'Order 98 not found',
            'location' => '~/current/app/Orders.php:44', 'source' => 'php', 'trace' => [], 'count' => 7, 'first_seen' => now()->subHour(), 'last_seen' => now(), 'status' => 'open']);
        $this->actingAs(User::factory()->create());

        $this->get('/sites/'.$site->id.'/errors')->assertOk()->assertSee('Otevřené chyby');
        Livewire::test(ErrorList::class, ['site' => $site->id])->assertSee('RuntimeException')->assertSee('Order 98 not found');
        $this->tableAction(Livewire::test(ErrorList::class, ['site' => $site->id]), $issue, 'resolve')
            ->assertDontSee('Order 98 not found'); // the list shows open issues
        $this->assertSame('resolved', $issue->fresh()->status);
    }

    public function test_a_client_sees_only_its_own_sites_errors(): void
    {
        [$alice, $bob] = Client::factory()->count(2)->create();
        $other = $this->site($bob, 'bob.example.com');
        SiteErrorIssue::create(['site_id' => $other->id, 'fingerprint' => 'abc', 'level' => 'error', 'type' => 'SecretException', 'message' => 'x', 'location' => '', 'source' => 'php',
            'trace' => [], 'count' => 1, 'first_seen' => now(), 'last_seen' => now(), 'status' => 'open']);
        $this->actingAs(User::factory()->forClient($alice)->create());

        $this->get('/sites/'.$other->id.'/errors')->assertNotFound();
        $this->assertSame(0, SiteErrorIssue::count(), 'the scope follows the site');
    }
}

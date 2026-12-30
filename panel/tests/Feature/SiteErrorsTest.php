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
use Illuminate\Support\Facades\Cache;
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
        $this->notifier->shouldReceive('broadcast')->once()->with('problems', null, 'Chyby aplikace na shop.example.com', Mockery::on(fn ($b) => str_contains($b, 'Nová chyba: RuntimeException: Order 98 not found')), true, 'app_error');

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
        $this->notifier->shouldReceive('broadcast')->once()->with('problems', null, Mockery::any(), Mockery::on(fn ($b) => str_contains($b, 'Chyba se vrátila')), true, 'app_error');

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

    /** @param  array<string, mixed>  $data */
    private function stored(Site $site, string $fp, array $data = []): SiteErrorIssue
    {
        return SiteErrorIssue::create($data + ['site_id' => $site->id, 'fingerprint' => $fp, 'level' => 'error', 'type' => 'E'.$fp, 'message' => 'message '.$fp, 'location' => '', 'source' => 'php',
            'trace' => ['#0'], 'count' => 4, 'first_seen' => now()->subDay(), 'last_seen' => now()->subHour(), 'first_release' => 'old', 'status' => 'open']);
    }

    private function mirror(string $role): void
    {
        Cache::forget('mirror.status');
        $this->agent->shouldReceive('call')->with('mirror.status')->andReturn(['role' => $role, 'node_id' => 'node-aaaaaaaaaaaa', 'name' => 'ldc1',
            'peer' => ['node_id' => 'node-bbbbbbbbbbbb', 'name' => 'ldc2'], 'status' => [], 'node_sites' => []])->byDefault();
    }

    public function test_an_old_occurrence_read_again_does_not_reopen_a_resolved_issue(): void
    {
        $site = $this->site();
        $seen = now()->subHour()->startOfSecond();
        $this->stored($site, 'abc', ['last_seen' => $seen, 'status' => 'resolved', 'resolved_at' => now()->subMinutes(10)]);
        $this->notifier->shouldNotReceive('broadcast');
        // The same occurrence again, then one from before the resolving that was read late.
        $this->agent->shouldReceive('call')->with('site.errors', Mockery::any())->twice()
            ->andReturn(['issues' => [$this->issue(at: $seen->timestamp)]], ['issues' => [$this->issue(at: now()->subMinutes(20)->timestamp)]]);

        app(SiteErrors::class)->collect($site);
        app(SiteErrors::class)->collect($site);

        $this->assertSame('resolved', SiteErrorIssue::sole()->status);
    }

    public function test_a_deleted_issue_is_gone_and_new_when_it_happens_again(): void
    {
        $site = $this->site();
        $issue = $this->stored($site, 'abc');
        $kept = $this->stored($site, 'def');
        $this->actingAs(User::factory()->create());

        $this->tableAction(Livewire::test(ErrorList::class, ['site' => $site->id]), $issue, 'delete')->assertDontSee('message abc')->assertSee('message def');
        $this->assertSame([$kept->id], SiteErrorIssue::pluck('id')->all());
        $this->assertSame('', SiteErrorIssue::withoutGlobalScopes()->find($issue->id)->message, 'its content is gone');

        $this->agent->shouldReceive('call')->with('site.errors', Mockery::any())->andReturn(['issues' => [$this->issue()]]);
        $this->notifier->shouldReceive('broadcast')->once()->with('problems', null, Mockery::any(), Mockery::on(fn ($b) => str_contains($b, 'Nová chyba')), true, 'app_error');
        app(SiteErrors::class)->collect($site);

        $again = SiteErrorIssue::findOrFail($issue->id);
        $this->assertSame(['open', 2, 'Order 98 not found'], [$again->status, $again->count, $again->message]);
        $this->assertSame('old', $again->first_release, 'the deploy watch does not blame the running release');
    }

    public function test_everything_is_resolved_or_deleted_at_once_on_the_own_site_only(): void
    {
        $site = $this->site();
        $other = $this->stored($this->site(domain: 'other.example.com'), 'abc');
        $open = $this->stored($site, 'abc');
        $ignored = $this->stored($site, 'def', ['status' => 'ignored']);
        SiteErrorHour::create(['site_id' => $site->id, 'hour' => now()->startOfHour(), 'errors' => 3]);
        $this->actingAs(User::factory()->create());
        $list = fn () => Livewire::test(ErrorList::class, ['site' => $site->id]);

        $this->headerTableAction($list(), 'resolveAll');
        $this->assertSame(['resolved', 'ignored', 'open'], [$open->fresh()->status, $ignored->fresh()->status, $other->fresh()->status]);

        $this->headerTableAction($list(), 'deleteAll');
        $this->assertSame([$other->id, $ignored->id], SiteErrorIssue::orderBy('id')->pluck('id')->all());
        $this->assertSame(0, SiteErrorHour::count());

        $this->headerTableAction($list(), 'deleteAll', ['ignored' => true]);
        $this->assertSame([$other->id], SiteErrorIssue::pluck('id')->all());
    }

    public function test_the_selected_issues_are_resolved_and_deleted(): void
    {
        $site = $this->site();
        [$a, $b, $c] = [$this->stored($site, 'a'), $this->stored($site, 'b'), $this->stored($site, 'c')];
        $this->actingAs(User::factory()->create());
        $select = fn (array $ids) => Livewire::test(ErrorList::class, ['site' => $site->id])->set('tableState.selection.records', array_map(strval(...), $ids));

        $select([$a->id])->call('openBulkActionModal', 'resolveSelected');
        $this->assertSame(['resolved', 'open'], [$a->fresh()->status, $b->fresh()->status]);

        $select([$b->id])->call('openBulkActionModal', 'deleteSelected')->call('submitActionModal');
        $this->assertSame([$a->id, $c->id], SiteErrorIssue::orderBy('id')->pluck('id')->all());
    }

    public function test_a_quiet_issue_is_resolved_by_itself_and_later_pruned(): void
    {
        $site = $this->site();
        $site->update(['status' => 'failed']); // nothing is collected
        $quiet = $this->stored($site, 'quiet', ['last_seen' => now()->subDays(15)]);
        $reopened = $this->stored($site, 'reopened', ['last_seen' => now()->subDays(15)]);
        $recent = $this->stored($site, 'recent', ['last_seen' => now()->subDays(13)]);
        $gone = $this->stored($site, 'gone', ['last_seen' => now()->subDays(31)]);
        SiteErrorIssue::query()->where('id', $gone->id)->update(['status' => SiteErrorIssue::DELETED]);
        SiteErrorIssue::query()->whereKeyNot($reopened->id)->toBase()->update(['updated_at' => now()->subDays(15)]);

        app(SiteErrors::class)->collectAll();

        $this->assertSame(['resolved', 'open', 'open'], [$quiet->fresh()->status, $reopened->fresh()->status, $recent->fresh()->status]);
        $this->assertNull(SiteErrorIssue::withoutGlobalScopes()->find($gone->id));
    }

    public function test_a_mirrors_other_server_shows_no_old_errors_and_changes_none(): void
    {
        $this->mirror('standby');
        $site = $this->site();
        $issue = $this->stored($site, 'abc');
        $this->actingAs(User::factory()->create());

        $this->get('/sites/'.$site->id.'/errors')->assertOk()->assertSee('Chyby jsou na druhém serveru')->assertDontSee('message abc');
        $this->tableAction(Livewire::test(ErrorList::class, ['site' => $site->id]), $issue, 'resolve');
        $this->assertSame('open', $issue->fresh()->status);

        $this->mirror('primary');
        $this->get('/sites/'.$site->id.'/errors')->assertOk()->assertSee('message abc');
    }
}

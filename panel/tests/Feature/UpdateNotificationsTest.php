<?php

namespace Tests\Feature;

use App\Models\AlertState;
use App\Models\NotificationLog;
use App\Models\Setting;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Notify\Alerts;
use App\Services\Notify\Heartbeat;
use App\Services\Notify\MonitorChecks;
use App\Services\Notify\Restarts;
use App\Services\Notify\UpdateWindow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/** An update stops and starts things: that is no news, what stays broken after it is. */
class UpdateNotificationsTest extends TestCase
{
    use RefreshDatabase;

    private MockInterface $agent;

    /** @var bool|null null: the agent does not answer */
    private ?bool $updating = false;

    /** @var array<string, mixed> */
    private array $mirror = [];

    /** @var array<string, mixed> */
    private array $node = [];

    /** @var array<string, string> key => level */
    public array $problems = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        $this->agent = Mockery::mock(AgentClient::class);
        $this->agent->shouldReceive('call')->andReturn([])->byDefault();
        $this->agent->shouldReceive('call')->with('sys.updating')->andReturnUsing(fn () => $this->updating === null ? throw new AgentException('unavailable', 'away', 'agent') : ['updating' => $this->updating]);
        $this->agent->shouldReceive('call')->with('mirror.status')->andReturnUsing(fn () => $this->node + ['role' => 'primary', 'status' => $this->mirror]);
        $this->app->instance(AgentClient::class, $this->agent);
        $this->app->instance(Alerts::class, new class($this) extends Alerts
        {
            public function __construct(private UpdateNotificationsTest $test) {}

            public function current(): array
            {
                return collect($this->test->problems)->map(fn ($level, $key) => ['key' => $key, 'client_id' => null, 'level' => $level, 'title' => $key, 'detail' => ''])->values()->all();
            }
        });
    }

    /** The next minutes' checks. */
    private function minutes(int $n = 1): void
    {
        for ($i = 0; $i < $n; $i++) {
            $this->travel(1)->minutes();
            $this->artisan('panel:alerts')->assertSuccessful();
        }
    }

    /** @return list<string> title and why of what was sent or kept back */
    private function told(): array
    {
        return NotificationLog::query()->orderBy('created_at')->orderBy('id')->get()->map(fn ($l) => $l->title.' ('.$l->why.')')->all();
    }

    public function test_what_breaks_only_during_an_update_is_not_told_but_is_in_the_history(): void
    {
        $this->updating = true;
        $this->problems = ['mirror:layer:mariadb' => 'warning'];
        $this->minutes(4);
        $this->updating = null; // the agent restarts: the last answer holds
        $this->minutes();
        $this->assertSame([], $this->told());

        $this->problems = [];
        $this->minutes();
        $this->assertSame(['mirror:layer:mariadb (updating)'], $this->told());
        $this->assertSame('dropped', NotificationLog::sole()->status);
        $this->assertSame(0, AlertState::count());
    }

    public function test_what_stays_broken_is_told_after_the_update_or_when_it_takes_long(): void
    {
        $this->updating = true;
        $this->problems = ['site-down:a.cz' => 'danger'];
        $this->minutes(3);
        $this->updating = false;
        $this->minutes();
        $this->assertSame(['Problém: site-down:a.cz (confirmed)'], $this->told());

        $this->updating = true;
        $this->problems['service:x'] = 'danger';
        $this->minutes(UpdateWindow::LONGEST);
        $this->assertCount(1, $this->told());
        $this->minutes(2);
        $this->assertContains('Problém: service:x (confirmed)', $this->told());
    }

    public function test_an_update_of_the_other_server_covers_only_the_mirror(): void
    {
        $this->mirror = ['peer_up' => false, 'peer_seen' => now()->toIso8601String(), 'peer' => ['updating' => true]];
        $this->problems = ['mirror:peer-down' => 'warning', 'site-down:a.cz' => 'danger'];
        $this->minutes(4);
        $this->assertSame(['Problém: site-down:a.cz (confirmed)'], $this->told());

        $this->minutes(2); // it said so more than five minutes ago and has not come back
        $this->assertContains('Upozornění: mirror:peer-down (confirmed)', $this->told());
    }

    public function test_a_restart_is_told_before_and_after_with_the_time_it_took_in_the_servers_zone(): void
    {
        config(['panel.timezone' => 'Europe/Prague']);
        $this->travelTo('2026-12-30 20:06:04');
        $boot = ['hostname' => 'LDC1', 'boot_id' => 'one', 'booted_at' => '2026-12-30T18:31:34Z', 'scheduled' => '', 'shutdowns' => []];
        $this->agent->shouldReceive('call')->with('sys.boot')->andReturnUsing(function () use (&$boot) {
            return $boot;
        });
        $check = fn () => array_values(app(MonitorChecks::class)->all()['restart']['problems']);
        $this->minutes();
        $boot['scheduled'] = '2026-12-31T03:00:00Z'; // far ahead
        $this->minutes();
        $this->assertSame([], $this->told());
        $boot['scheduled'] = '2026-12-30T20:09:08Z';
        $this->minutes(1);
        $this->assertSame(['Server LDC1 se restartuje (restart)'], $this->told());
        $this->assertStringStartsWith('Plánovaný restart v 21:09. Weby budou chvíli nedostupné.', NotificationLog::sole()->body);
        $this->assertStringStartsWith("Server LDC1 se restartuje\nPlánovaný restart v 21:09.", $check()[0]);

        $boot = ['boot_id' => 'two', 'booted_at' => '2026-12-30T20:11:08Z', 'scheduled' => '', 'shutdowns' => [['boot_id' => 'one', 'at' => '2026-12-30T20:09:09Z']]] + $boot;
        $this->minutes(3);
        $this->assertSame(['Server LDC1 se restartuje (restart)', 'Server LDC1 po restartu znovu běží (restart)'], $this->told());
        $this->assertSame('Vypnul se v 21:09:09, znovu se spustil v 21:11:08 (za 1 minuta 59 sekund).', NotificationLog::where('event', 'resolved')->sole()->body);
        $this->assertSame([], $check());

        // The next run ends without a command.
        $boot = ['boot_id' => 'three', 'booted_at' => now()->addSeconds(50)->toIso8601String()] + $boot;
        $this->minutes();
        $this->assertSame('Server LDC1 se nečekaně restartoval (restart)', $this->told()[2]);
        $this->assertCount(1, $check());
        $this->minutes(6);
        $this->assertSame([], $check());
        $this->assertCount(3, $this->told());
    }

    public function test_a_run_the_panel_never_saw_is_no_crash_and_a_restart_after_one_is_told(): void
    {
        $boot = ['hostname' => 'LDC1', 'boot_id' => 'one', 'booted_at' => now()->subDay()->toIso8601String(), 'scheduled' => '', 'shutdowns' => []];
        $this->agent->shouldReceive('call')->with('sys.boot')->andReturnUsing(function () use (&$boot) {
            return $boot;
        });
        $this->minutes();
        // Two restarts in a row: the run between them is not known here.
        $boot = ['boot_id' => 'three', 'booted_at' => now()->addSeconds(55)->toIso8601String(), 'shutdowns' => [['boot_id' => 'two', 'at' => now()->addSeconds(30)->toIso8601String()]]] + $boot;
        $this->minutes();
        $this->assertSame(['Server LDC1 po restartu znovu běží (restart)'], $this->told());

        $boot = ['boot_id' => 'four', 'booted_at' => now()->addSeconds(55)->toIso8601String()] + $boot;
        $this->minutes();
        $this->assertStringContainsString('nečekaně', Restarts::current()['title']);
        $boot['scheduled'] = now()->addSeconds(100)->toIso8601String();
        $this->minutes();
        $this->assertSame('Server LDC1 se restartuje (restart)', $this->told()[2]);

        $boot = []; // the agent does not come back: the state ends all the same
        $this->travel(1)->hours();
        $this->assertNull(Restarts::current());
    }

    public function test_a_restart_called_off_is_forgotten(): void
    {
        $boot = ['hostname' => 'LDC1', 'boot_id' => 'one', 'booted_at' => now()->subDay()->toIso8601String(), 'scheduled' => now()->addMinutes(2)->toIso8601String()];
        $this->agent->shouldReceive('call')->with('sys.boot')->andReturnUsing(function () use (&$boot) {
            return $boot;
        });
        $this->minutes(2);
        $this->assertCount(1, $this->told());
        $boot['scheduled'] = '';
        $this->minutes();
        $this->assertNull(Restarts::current());
    }

    public function test_the_server_that_took_over_says_so_once(): void
    {
        $this->node = ['node_id' => 'b', 'home' => 'a', 'name' => 'LDC2', 'peer' => ['name' => 'LDC1'], 'took_over' => 'outage', 'promoted_at' => now()->toIso8601String(), 'return' => ['due' => true]];
        $this->mirror = ['peer_up' => false, 'peer' => ['updating' => true], 'peer_seen' => now()->toIso8601String()];
        $this->problems = ['mirror:peer-down' => 'warning'];
        $this->minutes(4);
        $this->assertSame(['Provoz převzal server LDC2 (takeover)'], $this->told());
        $this->assertSame('Server LDC1 přestal odpovídat, weby teď běží na LDC2. Až bude LDC1 zase v pořádku, provoz se na něj sám vrátí.', NotificationLog::sole()->body);

        $this->node = ['took_over' => 'restart', 'promoted_at' => now()->toIso8601String()] + $this->node;
        $this->minutes();
        $this->assertTrue(NotificationLog::where('body', 'like', 'Server LDC1 se restartuje nebo vypnul%')->exists());
        NotificationLog::where('body', 'like', '%se restartuje%')->delete();

        // The same panel as the main server's after the return, and after a planned switch.
        $this->problems = [];
        $this->node = ['node_id' => 'a', 'took_over' => 'planned', 'promoted_at' => now()->toIso8601String()] + ['name' => 'LDC1', 'peer' => ['name' => 'LDC2']] + $this->node;
        $this->minutes(2);
        $this->node = ['node_id' => 'b', 'promoted_at' => now()->toIso8601String()] + $this->node;
        $this->minutes(2);
        $told = array_values(array_filter($this->told(), fn ($t) => str_contains($t, 'takeover')));
        $this->assertSame(['Provoz je zpět na hlavním serveru LDC1 (takeover)', 'Provoz přepnut na server LDC1 (takeover)'], array_slice($told, 1));

        $this->node = ['promoted_at' => now()->subDay()->toIso8601String()] + $this->node; // not known yet, but old
        $this->minutes();
        $this->assertCount(3, array_filter($this->told(), fn ($t) => str_contains($t, 'takeover')));
    }

    public function test_a_told_problem_is_not_solved_by_an_update_or_by_a_silent_agent(): void
    {
        $this->problems = ['disk:/' => 'danger'];
        $this->minutes(2);
        $this->problems = ['agent' => 'danger']; // nothing else can be checked
        $this->minutes();
        $this->updating = true;
        $this->problems = [];
        $this->minutes();
        $this->assertSame(['Problém: disk:/ (confirmed)'], $this->told());

        $this->updating = false;
        $this->minutes();
        $this->assertSame('Vyřešeno: disk:/ (gone)', $this->told()[1]);
    }

    public function test_the_monitoring_outside_waits_too(): void
    {
        Http::fake(['hc-ping.com/*' => Http::response('OK')]);
        Heartbeat::configure('https://hc-ping.com/0f9c1f6e-2b1d-4c3a-9f4e-1a2b3c4d5e6f');
        $this->updating = true;
        $this->problems = ['agent' => 'danger'];
        $this->minutes(3);
        $this->assertSame([], app(Heartbeat::class)->ping()['failing']);
        $check = app(MonitorChecks::class)->all()['agent'];
        $this->assertSame([[], true], [$check['problems'], $check['unconfirmed']]);

        $this->updating = false;
        $this->assertSame(['agent'], app(Heartbeat::class)->ping()['failing']);
        $this->assertNotSame([], app(MonitorChecks::class)->all()['agent']['problems']);
        $this->assertNotNull(Setting::get(UpdateWindow::SEEN));
    }
}

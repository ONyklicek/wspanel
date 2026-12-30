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

    /** @var array<string, string> key => level */
    public array $problems = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        $this->agent = Mockery::mock(AgentClient::class);
        $this->agent->shouldReceive('call')->andReturn([])->byDefault();
        $this->agent->shouldReceive('call')->with('sys.updating')->andReturnUsing(fn () => $this->updating === null ? throw new AgentException('unavailable', 'away', 'agent') : ['updating' => $this->updating]);
        $this->agent->shouldReceive('call')->with('mirror.status')->andReturnUsing(fn () => ['role' => 'primary', 'status' => $this->mirror]);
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

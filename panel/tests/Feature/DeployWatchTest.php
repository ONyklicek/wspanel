<?php

namespace Tests\Feature;

use App\Actions\Monitoring\DeployWatch;
use App\Actions\Monitoring\SiteTraffic;
use App\Models\Deployment;
use App\Models\Site;
use App\Models\SiteErrorIssue;
use App\Services\Agent\AgentClient;
use App\Services\Notify\Notifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/** Each deploy compared with the site before it; a bad one rolled back on request. */
class DeployWatchTest extends TestCase
{
    use RefreshDatabase;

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

    /** @return array<string, mixed> */
    private function window(int $requests, int $s5xx, int $fastPages, int $slowPages = 0): array
    {
        $latency = array_fill(0, 15, 0);
        $latency[2] = $fastPages; // <= 50 ms
        $latency[8] = $slowPages; // <= 1 s

        return ['requests' => $requests, 's5xx' => $s5xx, 'pages' => $fastPages + $slowPages, 'pages_ms' => 40 * $fastPages + 900 * $slowPages, 'latency' => $latency];
    }

    private function deploy(bool $rollback = false): Deployment
    {
        $site = Site::create(['domain' => 'shop.example.com', 'mode' => 'classic', 'framework' => 'laravel', 'php_version' => '8.4', 'status' => 'active', 'rollback_on_regression' => $rollback]);

        return Deployment::create(['site_id' => $site->id, 'release' => '20261201T080000Z', 'status' => 'success', 'started_at' => now()->subMinutes(41), 'finished_at' => now()->subMinutes(40)]);
    }

    private function windows(array $before, array $after): void
    {
        $this->agent->shouldReceive('call')->with('site.traffic_window', Mockery::on(fn ($p) => DeployWatch::BEFORE_MINUTES * 60 === $p['to'] - $p['from']))->andReturn($before);
        $this->agent->shouldReceive('call')->with('site.traffic_window', Mockery::on(fn ($p) => DeployWatch::AFTER_MINUTES * 60 === $p['to'] - $p['from']))->andReturn($after);
    }

    public function test_an_ordinary_deploy_is_fine_and_quiet(): void
    {
        $d = $this->deploy();
        $this->windows($this->window(1000, 2, 400), $this->window(250, 1, 100));
        $this->notifier->shouldNotReceive('broadcast');

        $this->assertSame(1, app(DeployWatch::class)->checkAll());
        $this->assertSame('ok', $d->fresh()->watch['level']);
        $this->assertSame(0, app(DeployWatch::class)->checkAll(), 'checked once');
    }

    public function test_more_5xx_after_a_deploy_rolls_the_site_back_when_it_asks_for_that(): void
    {
        $d = $this->deploy(rollback: true);
        $this->windows($this->window(1000, 2, 400), $this->window(300, 60, 100));
        $this->agent->shouldReceive('call')->once()->with('deploy.rollback', ['domain' => 'shop.example.com'])->andReturn(['current' => 'previous']);
        $this->notifier->shouldReceive('broadcast')->once()->with('problems', null, 'Deploy zhoršil web: shop.example.com', Mockery::on(fn ($b) => str_contains($b, 'Chyby 5xx: 20 %') && str_contains($b, 'vrátil')), true, 'deploy_watch');

        app(DeployWatch::class)->checkAll();

        $this->assertSame('bad', $d->fresh()->watch['level']);
        $this->assertTrue($d->fresh()->watch['rolled_back']);
    }

    public function test_slower_pages_and_a_new_error_make_it_worse_without_a_rollback(): void
    {
        $d = $this->deploy(rollback: true);
        SiteErrorIssue::create(['site_id' => $d->site_id, 'fingerprint' => 'x', 'level' => 'error', 'type' => 'TypeError', 'message' => 'x', 'location' => '', 'source' => 'laravel',
            'trace' => [], 'count' => 2, 'first_seen' => now(), 'last_seen' => now(), 'first_release' => '20261201T080000Z', 'status' => 'open']);
        $this->windows($this->window(1000, 0, 400), $this->window(300, 0, 50, 50));
        $this->agent->shouldNotReceive('call')->with('deploy.rollback', Mockery::any());
        $this->notifier->shouldReceive('broadcast')->once()->with('problems', null, Mockery::pattern('/^Po deployi/'), Mockery::on(fn ($b) => str_contains($b, 'Nové chyby v tomto releasu: 1') && str_contains($b, 'p95')), true, 'deploy_watch');

        app(DeployWatch::class)->checkAll();

        $this->assertSame('worse', $d->fresh()->watch['level']);
    }

    public function test_too_little_traffic_decides_nothing(): void
    {
        $this->assertSame('ok', DeployWatch::judge(['requests' => 3, 's5xx' => 0, 'pages' => 3, 'p95_ms' => 50], ['requests' => 4, 's5xx' => 3, 'pages' => 4, 'p95_ms' => 3000], 0, 0)['level']);
    }

    public function test_deploys_are_marked_on_the_traffic_charts(): void
    {
        $d = $this->deploy();
        $d->update(['watch' => ['level' => 'bad', 'reasons' => []]]);

        $s = app(SiteTraffic::class)->summary($d->site, 24);

        $this->assertSame('bad', collect($s['deploys'])->flatten(1)->first()['level']);
    }
}

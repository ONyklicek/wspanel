<?php

namespace Tests\Feature;

use App\Actions\Security\ManageShield;
use App\Actions\System\ManageVulnerabilities;
use App\Livewire\Pages\ShieldPage;
use App\Livewire\Pages\UpdatesPage;
use App\Models\Client;
use App\Models\Setting;
use App\Models\Site;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Notify\Alerts;
use App\Support\AgentTasks;
use App\Support\Attention;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class ShieldTest extends TestCase
{
    use RefreshDatabase;

    private MockInterface $agent;

    /** @var list<array<string, mixed>> what shield.set was given */
    private array $sent = [];

    /** @var array<string, mixed> */
    private array $status = ['strict' => [], 'blocks' => [], 'events' => [], 'attacks' => []];

    /** @var array<string, mixed> the agent's configuration */
    private array $config = ['enabled' => false];

    protected function setUp(): void
    {
        parent::setUp();
        $this->agent = Mockery::mock(AgentClient::class);
        $this->agent->shouldReceive('call')->andReturn([])->byDefault();
        $this->agent->shouldReceive('call')->with('shield.set', Mockery::any())->andReturnUsing(function (string $op, array $p) {
            $this->sent[] = $p = json_decode((string) json_encode($p), true);

            return ['config' => $this->config = ['allow' => array_map(fn ($a) => str_contains($a, '/') ? $a : $a.'/32', $p['allow'])] + $p];
        });
        $this->agent->shouldReceive('call')->with('shield.status')->andReturnUsing(fn () => ['config' => $this->config] + $this->status);
        $this->app->instance(AgentClient::class, $this->agent);
    }

    private function site(string $domain): Site
    {
        return Site::create(['domain' => $domain, 'mode' => 'classic', 'framework' => 'laravel', 'php_version' => '8.4', 'status' => 'active']);
    }

    public function test_it_is_off_until_turned_on_and_then_only_reports(): void
    {
        $this->actingAs(User::factory()->create());
        $this->site('a.cz');
        app(ManageShield::class)->sync();
        $this->assertSame([], $this->sent, 'the agent is left alone while nobody uses it');

        $page = Livewire::test(ShieldPage::class)->assertSee('vypnuto')->assertDontSee('a.cz')->call('enable')->assertSee('a.cz');
        $this->assertSame(['a.cz' => 'report'], $this->sent[0]['sites']);
        $this->assertTrue($this->sent[0]['enabled']);
        $this->assertSame(['127.0.0.1'], $this->sent[0]['allow'], 'who turns it on is never blocked');
        $this->assertSame(ManageShield::LIMITS, $this->sent[0]['limits']);

        $page->call('setMode', Site::firstWhere('domain', 'a.cz')->id, 'block');
        $this->assertSame(['a.cz' => 'block'], end($this->sent)['sites']);
        $page->call('disable');
        $this->assertFalse(end($this->sent)['enabled']);
        $this->assertSame('block', array_values(app(ManageShield::class)->settings()['sites'])[0], 'the choice stays for the next time');
    }

    public function test_the_agent_gets_the_setting_again_only_when_it_has_another(): void
    {
        $this->site('a.cz');
        $shield = app(ManageShield::class);
        $shield->enable('203.0.113.9');
        $shield->sync();
        $this->assertCount(1, $this->sent);
        $this->site('b.cz');
        $shield->sync();
        $this->assertSame(['a.cz' => 'report', 'b.cz' => 'report'], $this->sent[1]['sites']);
        $this->config = ['enabled' => false]; // another server took over
        $shield->sync();
        $shield->sync();
        $this->assertCount(3, $this->sent);
    }

    public function test_limits_and_exceptions_are_checked_before_they_are_saved(): void
    {
        $this->actingAs(User::factory()->create());
        app(ManageShield::class)->enable(null);
        $page = Livewire::test(ShieldPage::class)->call('edit')
            ->set('limits.requests', 1)->call('saveLimits')->assertHasErrors('limits.requests')
            ->set('limits.requests', 600)->set('allow', "203.0.113.7\n10.0.0.0/99")->call('saveLimits')->assertHasErrors('allow')
            ->set('allow', "203.0.113.7\n2001:db8::/32")->call('saveLimits')->assertHasNoErrors()->assertSet('formOpen', false);
        $this->assertSame(600, end($this->sent)['limits']['requests']);
        $this->assertSame(['203.0.113.7', '2001:db8::/32'], end($this->sent)['allow']);
        $page->call('edit')->assertSet('allow', "203.0.113.7\n2001:db8::/32");
    }

    public function test_a_setting_the_agent_refused_is_not_kept(): void
    {
        $this->actingAs(User::factory()->create());
        $agent = Mockery::mock(AgentClient::class);
        $agent->shouldReceive('call')->andThrow(new AgentException('internal', 'nft failed'));
        $this->app->instance(AgentClient::class, $agent);
        Livewire::test(ShieldPage::class)->call('enable')->assertSet('enabled', false);
        $this->assertFalse(app(ManageShield::class)->settings()['enabled']);
    }

    public function test_blocked_addresses_events_and_an_attack_are_shown_and_told(): void
    {
        $this->actingAs(User::factory()->create());
        $this->site('a.cz');
        app(ManageShield::class)->enable(null);
        $now = now()->getTimestamp();
        $this->status = ['strict' => ['a.cz' => $now + 600],
            'blocks' => [['prefix' => '203.0.113.7/32', 'domain' => 'a.cz', 'reason' => 'logins', 'count' => 22, 'at' => $now, 'until' => $now + 900, 'strikes' => 1]],
            'events' => [['at' => $now, 'domain' => 'a.cz', 'kind' => 'scans', 'prefix' => '198.51.100.4/32', 'count' => 50, 'blocked' => false, 'cdn' => true]],
            'attacks' => [['domain' => 'a.cz', 'since' => $now, 'peak' => 9000, 'clients' => 812]]];
        $this->agent->shouldReceive('call')->once()->with('shield.unblock', ['prefix' => '203.0.113.7/32'])->andReturn([]);
        $this->agent->shouldReceive('call')->once()->with('shield.strict', ['domain' => 'a.cz', 'minutes' => 0])->andReturn([]);

        Livewire::test(ShieldPage::class)->assertSee('203.0.113.7')->assertSee('22 pokusů')->assertSee('198.51.100.4')->assertSee('Cloudflare')->assertSee('Útok na a.cz')->assertSee('812')
            ->call('unblock', '203.0.113.7/32')->call('strict', 'a.cz', false);

        $alert = collect(app(Alerts::class)->current())->firstWhere('key', 'attack:a.cz');
        $this->assertStringContainsString('9000', $alert['detail']);
        $this->assertNull($alert['client_id'], 'the administrator deals with it');
        $this->assertNotNull(collect(Attention::items())->firstWhere('key', 'site_attack'));
    }

    public function test_it_is_the_administrators_page(): void
    {
        $this->actingAs(User::factory()->forClient(Client::factory()->create())->create());
        $this->get('/shield')->assertForbidden();
    }

    private function report(array $findings, string $version = '3.5.1-1'): array
    {
        return ['supported' => true, 'release' => 'trixie', 'checked' => now()->toIso8601String(), 'kev' => true, 'unfixed' => 120,
            'packages' => [['source' => 'openssl', 'version' => $version, 'packages' => ['libssl3t64', 'openssl'], 'findings' => $findings]]];
    }

    private function check(array $report): void
    {
        static $n = 0;
        $id = 'v'.++$n;
        $this->agent->shouldReceive('call')->with('sys.vulnerabilities')->once()->andReturn(['job_id' => $id]);
        $this->agent->shouldReceive('call')->with('job.status', ['id' => $id])->andReturn(['status' => 'done', 'output' => $report]);
        app(ManageVulnerabilities::class)->check();
        AgentTasks::settleAll();
    }

    public function test_a_vulnerable_package_is_told_when_its_update_waits_or_at_once_when_attackers_use_it(): void
    {
        $this->actingAs(User::factory()->create());
        $finding = ['id' => 'CVE-2026-1000', 'fixed' => true, 'summary' => 'A hole'];
        $vulns = app(ManageVulnerabilities::class);
        $this->check($this->report([$finding]));
        $this->assertSame([], $vulns->notices(), 'the automatic updates have their day');
        Livewire::test(UpdatesPage::class)->assertSee('CVE-2026-1000')->assertSee('oprava je k dispozici')->assertSee('120');

        $this->travel(2)->days();
        $this->check($this->report([$finding]));
        $this->assertSame('packages_vulnerable', $vulns->notices()[0]['key']);
        $this->check($this->report([$finding + ['exploited' => true]]));
        $this->assertSame(['packages_exploited'], array_column($vulns->notices(), 'key'));
        $this->assertNotNull(collect(Attention::items())->firstWhere('key', 'packages_exploited'));

        $this->travel(5)->days();
        $this->assertSame([], $vulns->notices(), 'an old report says nothing about now');
        Setting::put(ManageVulnerabilities::SETTING, ['supported' => false]);
        Livewire::test(UpdatesPage::class)->assertSee('Seznam je jen pro Debian');
    }
}

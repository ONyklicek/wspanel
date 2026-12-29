<?php

namespace Tests\Feature;

use App\Console\Commands\SendAlerts;
use App\Enums\UserRole;
use App\Livewire\Pages\NotificationsPage;
use App\Models\AlertState;
use App\Models\Client;
use App\Models\CronJob;
use App\Models\Service;
use App\Models\Setting;
use App\Models\Site;
use App\Models\SiteErrorIssue;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Notify\MonitorChecks;
use App\Services\Notify\MonitoringExport;
use App\Support\Scrubber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

class MonitoringExportTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'mon_abcdefghijklmnopqrstuvwxyz0123456789';

    private const URL = 'https://monitoring.example.com';

    private int $status = 200;

    private string $mirrorRole = '';

    protected function setUp(): void
    {
        parent::setUp();
        $agent = Mockery::mock(AgentClient::class);
        $agent->shouldReceive('call')->with('mirror.status')->andReturnUsing(fn () => ['role' => $this->mirrorRole]);
        $agent->shouldReceive('call')->andReturn([])->byDefault();
        $this->app->instance(AgentClient::class, $agent);
        Http::preventStrayRequests();
        Http::fake(['https://*'.MonitoringExport::PATH => fn () => Http::response(['duplicate' => false], $this->status)]);
        $this->freezeSecond();
    }

    private function site(string $domain = 'a.cz'): Site
    {
        return Site::acrossClients()->create(['domain' => $domain, 'mode' => 'classic', 'framework' => 'laravel', 'php_version' => '8.4', 'status' => 'active']);
    }

    private function service(string $unit, string $state = 'active', array $more = []): Service
    {
        return Service::query()->create(['unit' => $unit, 'type' => 'system', 'load_state' => 'loaded', 'active_state' => $state, 'sub_state' => '', 'enabled_state' => 'enabled', ...$more]);
    }

    private function alert(string $key, string $title = 'Problém', string $detail = '', int $seen = 2): AlertState
    {
        return AlertState::query()->create(['key' => $key, 'level' => 'danger', 'title' => $title, 'detail' => $detail, 'seen' => $seen]);
    }

    private function send(): bool
    {
        return app(MonitoringExport::class)->run();
    }

    /** @return list<array<string, mixed>> the batches sent so far */
    private function batches(): array
    {
        return Http::recorded()->map(fn (array $r) => json_decode($r[0]->body(), true))->values()->all();
    }

    /** @return array<string, string> check => kind, of the last batch */
    private function signals(): array
    {
        return array_column($this->batches()[count($this->batches()) - 1]['signals'] ?? [], 'kind', 'check');
    }

    public function test_nothing_is_sent_until_it_is_set(): void
    {
        $this->artisan('panel:monitor')->expectsOutputToContain('monitoring is not set');

        Http::assertNothingSent();
    }

    public function test_the_first_batch_describes_the_server(): void
    {
        $this->service('postfix.service');
        $this->service('clamav-daemon.service', 'inactive');
        $this->site();
        MonitoringExport::enable(self::URL, self::KEY, []);

        $this->artisan('panel:monitor')->expectsOutputToContain('sent, ');

        Http::assertSent(fn (Request $r) => $r->url() === self::URL.'/api/monitor/v1/batch' && $r->hasHeader('Authorization', 'Bearer '.self::KEY));
        $batch = $this->batches()[0];
        $this->assertArrayHasKey('sent_at', $batch);
        $names = array_column($batch['checks'], 'name', 'key');
        $this->assertSame('WSPanel', $names['panel']);
        $this->assertSame('Postfix (odesílání a příjem pošty)', $names['service:postfix.service']);
        $this->assertSame('a.cz', $names['site:a.cz']);
        $this->assertSame(['success'], array_values(array_unique($this->signals())));
        $this->assertNotEmpty(collect($batch['signals'])->firstWhere('check', 'service:clamav-daemon.service')['message']);
        $this->assertStringNotContainsString(self::KEY, json_encode(Setting::query()->get()));
    }

    public function test_then_only_changes_go_out_and_a_confirmation_every_half_an_hour(): void
    {
        $this->service('postfix.service');
        MonitoringExport::enable(self::URL, self::KEY, []);
        $this->send();

        $this->travel(1)->minutes();
        $this->send();
        $this->assertSame(['panel' => 'success', 'agent' => 'success'], $this->signals());

        $alert = $this->alert('service:postfix.service', 'Služba neběží: Postfix', 'postfix.service');
        $this->send();
        $this->assertSame('fail', $this->signals()['service:postfix.service']);
        $this->assertSame(1, MonitoringExport::last()['failing']);

        $alert->delete();
        $this->send();
        $this->assertSame('success', $this->signals()['service:postfix.service']);

        $this->travel(30)->minutes();
        $this->send();
        $this->assertArrayHasKey('disk', $this->signals());
    }

    public function test_a_problem_counts_once_it_is_confirmed(): void
    {
        MonitoringExport::enable(self::URL, self::KEY, []);
        $alert = $this->alert('disk:/', seen: 1);
        $this->send();
        $this->assertSame('success', $this->signals()['disk']);

        $alert->update(['seen' => 2]);
        $this->send();
        $this->assertSame('fail', $this->signals()['disk']);

        // Seen anew (the agent was away for a while): not resolved in between.
        $alert->update(['seen' => 1]);
        $this->send();
        $this->assertArrayNotHasKey('disk', $this->signals());
        $this->assertSame(1, MonitoringExport::last()['failing']);
    }

    public function test_a_batch_that_did_not_arrive_is_repeated_unchanged(): void
    {
        MonitoringExport::enable(self::URL, self::KEY, []);
        $this->status = 503;
        $this->assertFalse($this->send());
        $this->assertFalse(MonitoringExport::last()['ok']);

        $this->travel(5)->minutes();
        $this->alert('memory');
        $this->status = 200;
        $this->assertTrue($this->send());

        [$first, $again, $new] = $this->batches();
        $this->assertSame($first['batch_id'], $again['batch_id']);
        $this->assertSame($first['signals'], $again['signals']);
        $this->assertNotSame($first['sent_at'], $again['sent_at']);
        $this->assertNotSame($first['batch_id'], $new['batch_id']);
        $this->assertSame('fail', $this->signals()['memory']);
        $this->assertTrue(MonitoringExport::last()['ok']);
    }

    public function test_a_refused_batch_is_dropped_and_everything_reported_anew(): void
    {
        MonitoringExport::enable(self::URL, self::KEY, []);
        $this->status = 422;
        $this->assertFalse($this->send());
        $this->assertNull(Setting::get('monitor.pending'));

        $this->status = 200;
        $this->assertTrue($this->send());
        $this->assertCount(2, $this->batches());
        $this->assertArrayHasKey('disk', $this->signals());
    }

    public function test_a_removed_site_is_retired(): void
    {
        $site = $this->site();
        MonitoringExport::enable(self::URL, self::KEY, []);
        $this->send();
        $site->delete();
        $this->send();

        $this->assertSame(['site:a.cz'], $this->batches()[1]['retired']);
    }

    public function test_a_worker_keeps_its_check_across_deploys(): void
    {
        $site = $this->site();
        $worker = $this->service('wspanel-web_a-queue@initial.service', 'inactive', ['type' => 'worker', 'instance' => 'a.cz', 'worker' => 'queue', 'site_id' => $site->id]);
        MonitoringExport::enable(self::URL, self::KEY, []);
        $this->send();
        $worker->update(['unit' => 'wspanel-web_a-queue@20261224.service', 'active_state' => 'failed']);
        $this->alert('service:wspanel-web_a-queue@20261224.service');
        $this->send();

        $this->assertSame('fail', $this->signals()['worker:a.cz:queue']);
        $this->assertArrayNotHasKey('retired', $this->batches()[1]);
    }

    public function test_without_the_agent_nothing_is_confirmed_resolved_or_retired(): void
    {
        $this->mirrorRole = 'primary';
        MonitoringExport::enable(self::URL, self::KEY, []);
        $disk = $this->alert('disk:/');
        $this->send();
        $this->assertArrayHasKey('mirror', $this->signals());

        $disk->delete();
        $this->alert('agent', 'Agent neodpovídá');
        $this->mirrorRole = '';
        Cache::flush();
        $this->travel(31)->minutes();
        $this->send();

        $this->assertSame('fail', $this->signals()['agent']);
        $this->assertSame('success', $this->signals()['panel']);
        $this->assertSame('skip', $this->signals()['disk']);
        $this->assertArrayNotHasKey('retired', $this->batches()[1]);
    }

    public function test_a_server_fenced_off_the_mirror_speaks_for_itself(): void
    {
        // Each server has a key of its own: silent, a running server would look dead.
        $this->mirrorRole = 'fenced';
        $this->site()->forceFill(['enabled' => true, 'health_ok' => false])->save(); // it runs on the other server
        MonitoringExport::enable(self::URL, self::KEY, []);
        for ($i = 0; $i < SendAlerts::CONFIRMATIONS; $i++) {
            $this->artisan('panel:alerts');
        }

        $this->assertTrue($this->send());
        $signals = $this->signals();
        $this->assertSame('success', $signals['panel']);
        $this->assertSame('success', $signals['agent']);
        $this->assertSame('success', $signals['site:a.cz']);
        $this->assertSame('fail', $signals['mirror']);
    }

    public function test_problems_without_a_check_of_their_own_are_not_lost(): void
    {
        for ($i = 0; $i < MonitorChecks::MAX; $i++) {
            $this->service("svc{$i}.service");
        }
        $this->alert('service:svc199.service', 'Služba neběží: svc199');
        MonitoringExport::enable(self::URL, self::KEY, []);
        $this->send();

        $batch = $this->batches()[0];
        $this->assertCount(MonitorChecks::MAX, $batch['checks']);
        $this->assertStringContainsString('svc199', collect($batch['signals'])->firstWhere('check', 'other')['message']);
    }

    public function test_an_alert_check_that_stopped_is_a_problem_of_the_panel(): void
    {
        MonitoringExport::enable(self::URL, self::KEY, []);
        $this->artisan('panel:alerts');
        $this->send();
        $this->assertSame('success', $this->signals()['panel']);

        $this->travel(11)->minutes();
        $this->send();
        $this->assertSame('fail', $this->signals()['panel']);
    }

    public function test_secrets_do_not_leave_the_server(): void
    {
        $site = $this->site();
        $job = CronJob::query()->create(['site_id' => $site->id, 'agent_id' => 1, 'kind' => 'artisan', 'args' => ['sync:run', '--pass', 'tajne1'], 'schedule' => 'daily', 'calendar' => 'daily', 'last_result' => 'exit-code']);
        $this->alert('cron:'.$job->id, 'Naplánovaná úloha selhala: a.cz', 'php artisan sync:run --pass tajne1');
        $this->alert('site-failed:a.cz', 'a.cz: chyba', 'clone https://user:tajne2@git.example.com/x.git, password=tajne3');
        MonitoringExport::enable(self::URL, self::KEY, []);
        $this->send();

        $body = Http::recorded()[0][0]->body();
        $this->assertStringContainsString('sync:run', $body);
        $this->assertStringContainsString('git.example.com', $body);
        $this->assertStringNotContainsString('tajne', $body);
    }

    public function test_only_new_errors_of_the_chosen_sites_are_sent(): void
    {
        $a = $this->site();
        $b = $this->site('b.cz');
        $issue = fn (Site $s, string $type, string $status = 'open') => SiteErrorIssue::query()->create(['site_id' => $s->id, 'fingerprint' => sha1($type.$s->id), 'level' => 'error', 'type' => $type,
            'message' => 'token=tajne', 'location' => '~/app/X.php:1', 'source' => 'laravel', 'trace' => ['#0 a'], 'count' => 5, 'status' => $status, 'first_seen' => now(), 'last_seen' => now()]);
        $old = $issue($a, 'OldError');
        $other = $issue($b, 'OtherSite');
        MonitoringExport::enable(self::URL, self::KEY, [$a->id]);
        $this->send();
        $this->assertArrayNotHasKey('exceptions', $this->batches()[0]);

        $old->refresh()->update(['count' => 7]);
        $other->update(['count' => 9]);
        $issue($a, 'Ignored', 'ignored');
        $this->send();
        $sent = $this->batches()[1]['exceptions'];
        $this->assertCount(1, $sent);
        $this->assertSame(['OldError', 2, 'a.cz ~/app/X.php:1', ['host' => 'a.cz']], [$sent[0]['type'], $sent[0]['count'], $sent[0]['location'], $sent[0]['context']]);
        $this->assertStringNotContainsString('tajne', $sent[0]['message']);

        $this->send();
        $this->assertArrayNotHasKey('exceptions', $this->batches()[2]);
    }

    public function test_an_administrator_sets_it_and_switches_it_off(): void
    {
        $site = $this->site();
        $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));

        $submit = function (array $data) {
            $page = Livewire::test(NotificationsPage::class)->call('mountAction', 'monitoring');
            foreach ($data as $field => $value) {
                $page->set('mountedActions.0.data.'.$field, $value);
            }

            return $page->call('callMountedAction');
        };

        $submit(['url' => self::URL, 'key' => ''])->assertHasErrors();
        $submit(['url' => self::URL, 'key' => "with a space \n and a line"])->assertHasErrors();
        $submit(['url' => '', 'key' => self::KEY])->assertHasErrors();
        $submit(['url' => 'http://monitoring.example.com', 'key' => self::KEY])->assertHasErrors();
        $this->assertFalse(MonitoringExport::enabled());

        $submit(['url' => self::URL.'/', 'key' => self::KEY, 'error_sites' => [(string) $site->id]])->assertHasNoErrors()->assertNotified('zapnuto');
        $this->assertSame(self::URL, MonitoringExport::url());
        $this->assertSame([$site->id], MonitoringExport::errorSites());
        Livewire::test(NotificationsPage::class)->assertSee('Server hlásí stav do monitoringu monitoring.example.com')->assertDontSee(self::KEY);

        $submit(['key' => '', 'error_sites' => []])->assertHasNoErrors();
        $this->assertTrue(MonitoringExport::enabled());
        $this->assertSame([], MonitoringExport::errorSites());

        // The stored key is not for another server.
        $sent = count($this->batches());
        $submit(['url' => 'https://other.example.com', 'key' => ''])->assertHasErrors();
        $this->assertSame(self::URL, MonitoringExport::url());
        $this->assertCount($sent, $this->batches());

        $submit(['enabled' => false])->assertHasNoErrors();
        $this->assertFalse(MonitoringExport::enabled());
        $this->assertNull(Setting::get('monitor.state'));
    }

    public function test_only_a_plain_https_address_is_taken(): void
    {
        $this->assertSame('https://10.0.0.5:8443/watch', MonitoringExport::address(' https://10.0.0.5:8443/watch/ '));
        foreach (['', 'monitoring.example.com', 'http://a.cz', 'ftp://a.cz', 'https://', 'https://user:pass@a.cz', 'https://a.cz/?x=1', 'https://a.cz/#x', "https://a.cz/\r\nX: y"] as $url) {
            $this->assertNull(MonitoringExport::address($url), $url);
        }
    }

    public function test_another_address_starts_anew_and_never_gets_the_old_key(): void
    {
        MonitoringExport::enable(self::URL, self::KEY, []);
        $this->status = 503;
        $this->send();
        $this->assertNotNull(Setting::get('monitor.pending'));

        $this->assertFalse(MonitoringExport::enable('https://other.example.com', null, []));
        $this->assertSame(self::URL, MonitoringExport::url());

        $this->assertTrue(MonitoringExport::enable('https://other.example.com', 'another-key-for-the-other', []));
        $this->assertNull(Setting::get('monitor.pending'));
        $this->status = 200;
        $this->assertTrue($this->send());
        $request = Http::recorded()->last()[0];
        $this->assertSame('https://other.example.com/api/monitor/v1/batch', $request->url());
        $this->assertTrue($request->hasHeader('Authorization', 'Bearer another-key-for-the-other'));
        $this->assertArrayHasKey('disk', $this->signals());
    }

    public function test_a_change_waits_for_a_report_under_way(): void
    {
        MonitoringExport::enable(self::URL, self::KEY, []);
        $changed = null;
        Http::swap(new Factory);
        Http::fake(function () use (&$changed) {
            // While the request is out, the settings cannot change under it.
            $changed ??= Cache::lock('monitoring-export', 120)->get();

            return Http::response([]);
        });
        $this->assertTrue($this->send());
        $this->assertFalse($changed);
        $this->assertTrue(MonitoringExport::disable());
        $this->assertFalse(MonitoringExport::enabled());
    }

    public function test_a_client_cannot_read_the_servers_settings(): void
    {
        MonitoringExport::enable(self::URL, self::KEY, []);
        $client = Client::query()->create(['name' => 'K', 'linux_group' => 'c_k']);
        $this->actingAs(User::factory()->create(['role' => UserRole::Client, 'client_id' => $client->id]));

        foreach (['monitoring', 'heartbeat', 'smtp'] as $method) {
            Livewire::test(NotificationsPage::class)->assertOk()->assertDontSee('monitoring.example.com')->call($method)->assertForbidden();
        }
    }

    public function test_the_values_of_a_failed_query_are_hidden(): void
    {
        foreach ([
            "Column 'x' cannot be null (Connection: mysql, SQL: insert into `users` (`email`, `password`) values (tajne@example.cz, tajne))",
            'Unknown column (Connection: mariadb, Host: 127.0.0.1, Port: 3306, Database: shop, SQL: update `users` set `password` = tajne) x where a = tajne)',
            'no such table (SQL: select * from a where b = tajne)',
            "near `password` = 'tajne'",
            'Undelivered: tajne@example.cz',
        ] as $message) {
            $this->assertStringNotContainsString('tajne', (string) Scrubber::clean($message, 2000), $message);
        }
    }
}

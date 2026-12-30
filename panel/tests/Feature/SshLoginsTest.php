<?php

namespace Tests\Feature;

use App\Actions\Security\SshLogins;
use App\Livewire\Pages\SshPage;
use App\Models\Client;
use App\Models\NotificationChannel;
use App\Models\NotificationLog;
use App\Models\Setting;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class SshLoginsTest extends TestCase
{
    use RefreshDatabase;

    private const MINUTE = 60_000_000;

    private const START = 1_798_650_000_000_000;

    private MockInterface $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agent = Mockery::mock(AgentClient::class);
        $this->agent->shouldReceive('call')->andReturn([])->byDefault();
        $this->app->instance(AgentClient::class, $this->agent);
    }

    /** One check, with what the agent answers. */
    private function check(int $since, int $minute, array ...$logins): int
    {
        $this->agent->shouldReceive('call')->once()->with('sys.ssh_logins', ['since' => $since])->andReturn(['now' => self::START + $minute * self::MINUTE, 'logins' => $logins]);

        return app(SshLogins::class)->announce();
    }

    private function login(int $minute, string $user = 'root', string $address = '192.0.2.7', array $more = ['key' => 'SHA256:abc']): array
    {
        return ['at' => self::START + $minute * self::MINUTE, 'user' => $user, 'address' => $address, 'method' => isset($more['key']) ? 'publickey' : 'password'] + $more;
    }

    public function test_a_new_sign_in_is_told_once_until_a_pause(): void
    {
        $this->assertSame(0, $this->check(0, 0)); // the first check only starts watching
        $this->assertSame(self::START, Setting::get(SshLogins::SINCE));

        $this->assertSame(1, $this->check(self::START, 1, $this->login(1)));
        $log = NotificationLog::sole();
        $this->assertSame(['logins', 'ssh_login', 'Přihlášení přes SSH: root', null], [$log->event, $log->why, $log->title, $log->client_id]);
        $this->assertStringContainsString('z adresy 192.0.2.7, klíčem SHA256:abc', $log->body);

        $at = fn (int $m) => self::START + $m * self::MINUTE;
        $this->assertSame(0, $this->check($at(1), 40, $this->login(40)));
        $this->assertSame(0, $this->check($at(40), 90, $this->login(90))); // an hour from the last one, not from the first
        $this->assertSame(1, $this->check($at(90), 91, $this->login(91, address: '192.0.2.8')));
        $this->assertSame(1, $this->check($at(91), 92, $this->login(92, more: []))); // the same person, by a password this time
        $this->assertStringContainsString('heslem', NotificationLog::where('body', 'like', '%heslem%')->sole()->body);
        $this->assertSame(1, $this->check($at(92), 160, $this->login(160)));
    }

    public function test_the_sites_own_accounts_are_not_told_and_many_come_in_one_message(): void
    {
        Setting::put(SshLogins::SINCE, self::START);
        $this->assertSame(0, $this->check(self::START, 1, $this->login(1, 'web_shop', more: ['site' => 'shop.example.com'])));
        $this->assertSame(self::START + self::MINUTE, Setting::get(SshLogins::SINCE));

        $this->assertSame(6, $this->check(self::START + self::MINUTE, 3, ...array_map(fn (int $i) => $this->login(2, address: "192.0.2.{$i}"), range(1, 6))));
        $this->assertSame('Přihlášení přes SSH: 6', NotificationLog::sole()->title);
    }

    public function test_what_did_not_fit_is_told_and_a_site_does_not_hide_the_server(): void
    {
        Setting::put(SshLogins::SINCE, self::START);
        $this->agent->shouldReceive('call')->once()->with('sys.ssh_logins', ['since' => self::START])->andReturn(['now' => self::START + self::MINUTE, 'dropped' => 7,
            'logins' => array_map(fn (int $i) => $this->login(1, address: "192.0.2.{$i}"), range(1, 20))]);
        app(SshLogins::class)->announce();
        $this->assertStringContainsString('a další: 5', NotificationLog::where('title', 'Přihlášení přes SSH: 20')->sole()->body);
        $this->assertTrue(NotificationLog::where('title', 'Neobvykle mnoho přihlášení přes SSH')->exists());

        $this->agent->shouldReceive('call')->with('sys.ssh_logins', Mockery::any())->andReturn(['now' => self::START, 'logins' => [$this->login(1), ...array_map(fn (int $i) => $this->login($i, 'web_shop', more: ['site' => 'shop.example.com']), range(2, 200))]]);
        $recent = app(SshLogins::class)->recent();
        $this->assertCount(51, $recent);
        $this->assertSame('root', end($recent)['user']);
    }

    public function test_only_an_administrator_is_offered_and_told(): void
    {
        $client = User::factory()->forClient(Client::factory()->create())->create();
        $this->assertArrayNotHasKey('logins', NotificationChannel::eventsFor($client));
        $this->assertArrayHasKey('logins', NotificationChannel::eventsFor(User::factory()->create()));
        NotificationChannel::withoutGlobalScopes()->create(['user_id' => $client->id, 'type' => 'email', 'name' => 'x', 'config' => ['address' => 'x@example.com'], 'events' => ['logins'], 'enabled' => true]);

        Setting::put(SshLogins::SINCE, self::START);
        $this->check(self::START, 1, $this->login(1));
        $this->assertSame('nobody', NotificationLog::sole()->status);

        $this->actingAs($client);
        $this->get('/ssh')->assertForbidden();
    }

    public function test_the_page_lists_connections_and_ends_one(): void
    {
        $this->actingAs(User::factory()->create());
        $this->agent->shouldReceive('call')->with('sys.ssh_sessions')->andReturn(['sessions' => [
            ['id' => '12', 'leader' => 400, 'user' => 'root', 'address' => '192.0.2.7', 'tty' => 'pts/0', 'since' => now()->subMinutes(5)->toIso8601String()],
            ['id' => '13', 'leader' => 401, 'user' => 'web_shop', 'address' => '192.0.2.9', 'site' => 'shop.example.com'],
        ]]);
        $this->agent->shouldReceive('call')->with('sys.ssh_logins', Mockery::any())->andReturn(['now' => self::START, 'logins' => [$this->login(1, more: [])]]);
        $this->agent->shouldReceive('call')->once()->with('sys.ssh_end', ['id' => '12', 'leader' => 400])->andReturn([]);
        $this->agent->shouldReceive('call')->once()->with('sys.ssh_end', ['id' => '13', 'leader' => 401])->andThrow(new AgentException('conflict', 'the connection has already ended', 'agent'));

        $this->get('/ssh')->assertOk();
        Livewire::test(SshPage::class)->assertSee('192.0.2.7')->assertSee('terminál')->assertSee('web shop.example.com')->assertSee('heslem')
            ->call('end', '12', 400)->assertNotified('Spojení ukončeno')
            ->call('end', '13', 401)->assertNotified('Spojení se nepodařilo ukončit');
    }
}

<?php

namespace Tests\Feature;

use App\Models\AgentTask;
use App\Models\AlertState;
use App\Models\Client;
use App\Models\GameServer;
use App\Models\NotificationChannel;
use App\Models\Site;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Dns\ServerDns;
use App\Support\Features;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class BackupAndGameNotificationsTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array<string, mixed>> */
    private array $runs = [];

    /** @var list<array<string, mixed>> */
    private array $crashes = [];

    private bool $agentUp = true;

    private User $admin;

    private User $person;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->startOfMinute());
        Http::fake(['hooks.slack.com/*' => Http::response('ok')]);
        $agent = Mockery::mock(AgentClient::class);
        $answer = fn (string $key, string $property) => function () use ($key, $property) {
            return $this->agentUp ? [$key => $this->{$property}] : throw new AgentException('no answer');
        };
        $agent->shouldReceive('call')->with('backup.runs')->andReturnUsing($answer('runs', 'runs'));
        $agent->shouldReceive('call')->with('game.crashes')->andReturnUsing($answer('crashes', 'crashes'));
        $agent->shouldReceive('call')->andReturn([])->byDefault();
        $this->app->instance(AgentClient::class, $agent);
        $dns = Mockery::mock(ServerDns::class);
        $dns->shouldReceive('failing')->andReturn([]); // asks the real network
        $this->app->instance(ServerDns::class, $dns);

        $this->client = Client::factory()->create();
        [$this->admin, $this->person] = [User::factory()->create(), User::factory()->forClient($this->client)->create()];
        foreach ([$this->admin, $this->person] as $user) {
            NotificationChannel::withoutGlobalScopes()->create(['user_id' => $user->id, 'type' => 'slack', 'name' => 'tým',
                'config' => ['url' => 'https://hooks.slack.com/services/T000/B000/'.$user->id.'xxxxxxxxxx'], 'events' => ['problems', 'resolved']]);
        }
    }

    private function site(string $domain, bool $own = false): Site
    {
        return Site::acrossClients()->create(['domain' => $domain, 'mode' => 'classic', 'framework' => 'php', 'php_version' => '8.4', 'status' => 'active', 'enabled' => true, 'client_id' => $own ? $this->client->id : null]);
    }

    /** @return array<string, mixed> how a scheduled backup ended just now */
    private function ended(string $domain, bool $ok, string $error = ''): array
    {
        return ['domain' => $domain, 'at' => now()->getTimestamp(), 'ok' => $ok, 'error' => $error];
    }

    private function minutes(int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->travel(1)->minutes();
            $this->artisan('panel:alerts')->assertSuccessful();
        }
    }

    /** @return list<string> what the user was told since asked last */
    private function told(User $user): array
    {
        static $seen = [];
        $all = Http::recorded()->filter(fn ($r) => str_ends_with($r[0]->url(), '/'.$user->id.'xxxxxxxxxx'))->map(fn ($r) => $r[0]['text'])->values();
        $key = spl_object_id($this).':'.$user->id;
        $new = $all->slice($seen[$key] ?? 0)->values()->all();
        $seen[$key] = $all->count();

        return $new;
    }

    public function test_backups_that_fail_together_are_one_message_and_so_is_their_recovery(): void
    {
        foreach (['a.cz' => true, 'b.cz' => false, 'c.cz' => false] as $domain => $own) {
            $this->site($domain, $own);
        }
        $this->runs = [$this->ended('a.cz', false, 'sftp://zalohy@nas: refused'), $this->ended('b.cz', false, 'disk full')];
        $this->minutes(5);
        $this->runs[] = $this->ended('c.cz', false, 'disk full');
        $this->minutes(10);
        $this->assertSame([], $this->told($this->admin), 'another one may still fail');

        $this->minutes(2);
        $this->assertSame(["Upozornění: 3 zálohy selhaly\nZáloha webu a.cz selhala: sftp://zalohy@nas: refused\nZáloha webu b.cz selhala: disk full\nZáloha webu c.cz selhala: disk full"], $this->told($this->admin));
        $this->assertSame(['Upozornění: Záloha webu a.cz selhala'], $this->told($this->person), 'its own only, without the reason');
        $this->minutes(30);
        $this->assertSame([], $this->told($this->admin), 'told once');

        $this->runs = [$this->ended('a.cz', true), $this->ended('b.cz', true), $this->ended('c.cz', false, 'disk full')];
        $this->minutes(12);
        $this->assertSame(["Vyřešeno: 2 zálohy se zase povedly\nZáloha webu a.cz selhala\nZáloha webu b.cz selhala"], $this->told($this->admin));
        $this->assertSame(['Vyřešeno: Záloha webu a.cz selhala'], $this->told($this->person));
    }

    public function test_a_failure_nobody_repaired_is_never_called_resolved(): void
    {
        $this->site('a.cz');
        $lone = $this->site('b.cz');
        $this->runs = [['domain' => 'a.cz', 'at' => now()->subDay()->getTimestamp(), 'ok' => true]];
        $task = AgentTask::create(['op' => 'site.backup', 'status' => 'failed', 'error' => 'x', 'title' => 't', 'done_title' => 'd', 'subject_type' => $lone->getMorphClass(), 'subject_id' => $lone->id, 'started_at' => now(), 'finished_at' => now()]);
        $older = $this->runs;
        $this->runs = [$this->ended('a.cz', false, 'x')];
        $this->minutes(12);
        $this->assertCount(1, $this->told($this->admin));

        $this->agentUp = false;
        $this->minutes(5);
        $this->assertSame([], $this->told($this->admin), 'an agent that is silent does not mean the backup is fine');

        $this->agentUp = true;
        $this->runs = $older; // the server restarted: only the older backup is known
        $task->delete(); // a week later
        $this->minutes(15);
        $this->assertSame([], $this->told($this->admin));
        $this->assertSame(0, AlertState::query()->where('key', 'like', 'backup:%')->count());
    }

    public function test_a_game_server_that_keeps_crashing_and_one_that_came_back(): void
    {
        Features::setGames(true);
        $game = GameServer::acrossClients()->create(['name' => 'Parta', 'game' => 'factorio', 'flavor' => 'stable', 'version' => '2.1.24', 'port' => 34197, 'memory_mb' => 1024, 'cpu_percent' => 0, 'status' => 'active']);
        $game->forceFill(['client_id' => $this->client->id])->save();
        $crash = fn (bool $down) => [['id' => $game->id, 'count' => 1, 'last' => now()->getTimestamp(), 'result' => 'oom-kill', 'down' => $down]];

        // Seen while it waits for its restart, then running again.
        $this->crashes = $crash(true);
        $this->minutes(1);
        $this->crashes = $crash(false);
        $this->minutes(3);
        $this->assertSame(["Upozornění: Herní server Parta spadl a znovu se spustil\nDošla mu paměť"], $this->told($this->person));
        $this->crashes = [];
        $this->minutes(2);
        $this->assertSame([], $this->told($this->person), 'a day without a crash is not news');

        $this->crashes = $crash(true);
        $this->minutes(3);
        $this->assertSame(["Problém: Herní server Parta padá\nDošla mu paměť"], $this->told($this->person));
        $this->crashes = $crash(false);
        $this->minutes(3);
        $this->assertSame(['Vyřešeno: Herní server Parta padá'], $this->told($this->person), 'not that it had crashed again');
        $this->assertCount(3, $this->told($this->admin));
    }
}

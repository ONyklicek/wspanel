<?php

namespace Tests\Feature;

use App\Actions\Sites\BrowseKeyValue;
use App\Livewire\Sites\KeyBrowser;
use App\Livewire\Sites\SiteFiles;
use App\Livewire\Sites\SiteKeyValue;
use App\Models\AgentTask;
use App\Models\Client;
use App\Models\Site;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Support\AgentMessages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Mockery;
use Mockery\MockInterface;
use Tests\Concerns\RunsWireActions;
use Tests\TestCase;

/** The key browser of a site's Valkey (Web → Valkey). */
class SiteKeyValueTest extends TestCase
{
    use RefreshDatabase;
    use RunsWireActions;

    private MockInterface $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agent = Mockery::mock(AgentClient::class);
        $this->agent->shouldReceive('call')->andReturn([])->byDefault();
        $this->agent->shouldReceive('call')->with('kv.info', Mockery::any())->andReturn([
            'server' => 'valkey', 'port' => 30600, 'commands' => [],
            'info' => ['server' => ['valkey_version' => '8.1.1', 'uptime_in_seconds' => '3600'], 'memory' => ['used_memory' => '1048576', 'maxmemory' => '67108864'],
                'stats' => ['keyspace_hits' => '90', 'keyspace_misses' => '10', 'instantaneous_ops_per_sec' => '12']],
            'databases' => array_map(fn ($i) => ['db' => $i, 'keys' => $i === 0 ? 3 : 0, 'expires' => 0, 'avg_ttl' => 0], range(0, 15)),
        ])->byDefault();
        $this->agent->shouldReceive('call')->with('kv.scan', Mockery::any())->andReturn(['keys' => [], 'cursor' => '0', 'done' => true, 'total' => 0])->byDefault();
        $this->app->instance(AgentClient::class, $this->agent);
        $this->actingAs(User::factory()->create());
    }

    private function site(bool $valkey = true): Site
    {
        return Site::create(['domain' => 'app.example.com', 'mode' => 'classic', 'framework' => 'laravel', 'php_version' => '8.4', 'status' => 'active',
            'valkey' => $valkey ? ['server' => 'valkey', 'maxmemory_mb' => 64, 'policy' => 'allkeys-lru', 'persist' => false, 'port' => 30600] : null]);
    }

    private function keyRow(string $key, string $type = 'string'): array
    {
        return ['id' => base64_encode($key), 'key' => $key, 'type' => $type, 'ttl_ms' => -1, 'bytes' => 64];
    }

    public function test_a_site_without_valkey_is_told_where_to_switch_it_on(): void
    {
        $this->agent->shouldNotReceive('call')->with('kv.info', Mockery::any());

        Livewire::test(SiteKeyValue::class, ['record' => $this->site(valkey: false)->id])
            ->assertSee('Web nemá zapnutý Valkey')->assertDontSee('Nový klíč');
    }

    public function test_the_tab_is_offered_only_while_the_site_has_valkey(): void
    {
        $site = $this->site(valkey: false);
        $tabs = fn () => array_keys(Livewire::test(SiteFiles::class, ['record' => $site->id])->instance()->subNavigation($site->refresh()));

        $this->assertNotContains('valkey', $tabs());
        $this->assertContains('files', $tabs());

        $site->update(['valkey' => ['server' => 'valkey', 'maxmemory_mb' => 64]]);
        $this->assertContains('valkey', $tabs());

        $site->update(['valkey' => ['server' => 'redis', 'maxmemory_mb' => 64]]);
        $items = Livewire::test(SiteFiles::class, ['record' => $site->id])->instance()->subNavigation($site->refresh());
        $this->assertSame('Redis', $items['valkey']->getLabel());
    }

    public function test_keys_are_listed_by_pattern_and_grouped_by_namespace(): void
    {
        $this->agent->shouldReceive('call')->once()->with('kv.scan', ['domain' => 'app.example.com', 'db' => 1, 'match' => 'cache:*', 'cursor' => '0', 'count' => 200])
            ->andReturn(['keys' => [$this->keyRow('cache:page:1'), $this->keyRow('cache:page:2'), $this->keyRow('cache:tag')], 'cursor' => '17', 'done' => false, 'total' => 1200]);
        $this->agent->shouldReceive('call')->once()->with('kv.scan', ['domain' => 'app.example.com', 'db' => 1, 'match' => 'cache:*', 'cursor' => '17', 'count' => 200])
            ->andReturn(['keys' => [$this->keyRow('cache:page:3', 'hash')], 'cursor' => '0', 'done' => true, 'total' => 1200]);

        $browser = Livewire::test(KeyBrowser::class, ['site' => $this->site()->id, 'db' => 1, 'match' => 'cache:*'])
            ->assertSee('cache:page:1')->assertSee('Načíst další')
            ->call('loadMore')->assertSee('cache:page:3')->assertDontSee('Načíst další');

        $this->assertSame([['prefix' => 'cache:page:', 'count' => 3, 'bytes' => 192]], $browser->instance()->namespaces());
    }

    public function test_a_string_is_saved_only_while_it_is_what_was_shown(): void
    {
        $site = $this->site();
        $id = base64_encode('app:settings');
        $this->agent->shouldReceive('call')->with('kv.key', Mockery::on(fn ($p) => $p['id'] === $id))
            ->andReturn(['id' => $id, 'key' => 'app:settings', 'type' => 'string', 'ttl_ms' => 60000, 'encoding' => 'embstr', 'length' => 13,
                'value' => '{"theme":"x"}', 'truncated' => false, 'sum' => 'abc123']);
        $this->agent->shouldReceive('call')->once()->with('kv.edit', ['domain' => 'app.example.com', 'db' => 0, 'id' => $id, 'action' => 'set',
            'value' => '{"theme":"dark"}', 'keep' => true, 'expect' => 'abc123'])->andReturn(['changed' => true]);

        Livewire::test(KeyBrowser::class, ['site' => $site->id])
            ->call('open', $id)->assertSee('app:settings')->assertSee('1 min')
            ->set('view', 'json')->call('editString')->assertSet('editValue', "{\n    \"theme\": \"x\"\n}")
            ->set('editValue', "{\n    \"theme\": \"dark\"\n}")->call('saveString')->assertSet('editValue', null);
    }

    public function test_a_list_element_is_removed_by_its_index_and_bytes(): void
    {
        $site = $this->site();
        $id = base64_encode('queue:default');
        $this->agent->shouldReceive('call')->with('kv.key', Mockery::on(fn ($p) => $p['id'] === $id))
            ->andReturn(['id' => $id, 'key' => 'queue:default', 'type' => 'list', 'ttl_ms' => -1, 'encoding' => 'listpack', 'length' => 2, 'offset' => 0,
                'items' => [['index' => 0, 'value' => 'job-a', 'value_id' => base64_encode('job-a')], ['index' => 1, 'value' => 'job-b', 'value_id' => base64_encode('job-b')]]]);
        $this->agent->shouldReceive('call')->once()->with('kv.edit', ['domain' => 'app.example.com', 'db' => 0, 'id' => $id, 'action' => 'lrem',
            'index' => 1, 'old' => ['base64' => base64_encode('job-b')], 'has_old' => true])->andReturn(['changed' => true]);

        Livewire::test(KeyBrowser::class, ['site' => $site->id])
            ->call('open', $id)->assertSee('job-b')->call('removeItem', 1);
    }

    public function test_the_console_runs_in_the_chosen_database_and_keeps_a_transcript(): void
    {
        $site = $this->site();
        $this->agent->shouldReceive('call')->once()->with('kv.exec', ['domain' => 'app.example.com', 'db' => 2, 'line' => 'GET greeting'])
            ->andReturn(['output' => '"hello"', 'error' => false, 'ms' => 1]);
        $this->agent->shouldReceive('call')->once()->with('kv.exec', ['domain' => 'app.example.com', 'db' => 2, 'line' => 'MONITOR'])
            ->andThrow(new AgentException('invalid_params', 'MONITOR: holds the connection'));

        Livewire::test(SiteKeyValue::class, ['record' => $site->id])
            ->call('show', 'console')->call('useDb', 2)
            ->set('line', 'GET greeting')->call('run')->assertSet('line', '')
            ->set('line', 'MONITOR')->call('run')
            ->assertSee('db2&gt;', false)->assertSee('"hello"')
            ->assertSee('MONITOR: drží spojení otevřené, v konzoli nejde.')
            ->assertDispatched('kv-console-ran', lines: ['GET greeting', 'MONITOR']);
    }

    public function test_a_new_key_is_created_with_its_expiry(): void
    {
        $site = $this->site();
        $this->agent->shouldReceive('call')->once()->with('kv.edit', ['domain' => 'app.example.com', 'db' => 0, 'id' => base64_encode('events'), 'action' => 'create',
            'type' => 'stream', 'value' => "user=7\nkind=login", 'field' => '', 'score' => '0', 'ttl_ms' => 3600000,
            'fields' => [['field' => 'user', 'value' => '7'], ['field' => 'kind', 'value' => 'login']]])->andReturn(['changed' => true]);

        $page = Livewire::test(SiteKeyValue::class, ['record' => $site->id]);
        $this->pageAction($page, 'kvNewKey', ['name' => 'events', 'type' => 'stream', 'value' => "user=7\nkind=login", 'ttl' => '3600'])
            ->assertHasNoErrors()->assertDispatched('kv-changed', id: base64_encode('events'));
    }

    public function test_a_bulk_change_asks_to_be_understood_and_runs_in_the_background(): void
    {
        $site = $this->site();
        $this->agent->shouldReceive('call')->once()->with('kv.bulk', ['domain' => 'app.example.com', 'db' => 0, 'match' => 'cache:*', 'action' => 'expire', 'ttl_ms' => 60000])
            ->andReturn(['job_id' => 'aaaaaaaaaaaaaaaa', 'status' => 'running']);

        $page = Livewire::test(SiteKeyValue::class, ['record' => $site->id]);
        $this->pageAction($page, 'kvBulk', ['db' => '0', 'match' => 'cache:*', 'action' => 'expire', 'ttl' => '60', 'confirm' => false])->assertHasErrors();
        $page->call('unmountAction');
        $this->pageAction($page, 'kvBulk', ['db' => '0', 'match' => 'cache:*', 'action' => 'expire', 'ttl' => '60', 'confirm' => true])->assertHasNoErrors();

        $task = AgentTask::query()->where('op', 'kv.bulk')->sole();
        $this->assertTrue($task->isRunning());
        $this->assertSame($site->id, (int) $task->subject_id);
    }

    public function test_an_uploaded_file_is_handed_to_the_agent_for_import(): void
    {
        $site = $this->site();
        $artifacts = sys_get_temp_dir().'/wspanel-kv-'.uniqid();
        mkdir($artifacts);
        config(['agent.artifact_dir' => $artifacts]);
        $dump = '{"wspanel_kv_export":1}'."\n".'{"db":0,"key":"a","type":"string","ttl_ms":-1,"value":"x"}'."\n";
        $sent = null;
        $this->agent->shouldReceive('call')->once()->with('kv.import', Mockery::on(function ($p) use (&$sent) {
            $sent = $p;

            return true;
        }))->andReturnUsing(function ($op, $p) use ($artifacts, $dump) {
            $this->assertSame($dump, file_get_contents($artifacts.'/'.$p['upload']));

            return ['job_id' => 'bbbbbbbbbbbbbbbb', 'status' => 'running'];
        });

        $page = Livewire::test(SiteKeyValue::class, ['record' => $site->id]);
        $this->pageAction($page, 'kvImport', ['source' => 'upload', 'db' => '-1', 'mode' => 'skip',
            'file' => [UploadedFile::fake()->createWithContent('dump.jsonl', $dump)]])->assertHasNoErrors();

        $this->assertMatchesRegularExpression('/^up-[0-9a-f]{32}$/', $sent['upload']);
        $this->assertSame(['domain' => 'app.example.com', 'upload' => $sent['upload'], 'db' => -1, 'mode' => 'skip'], $sent);
        $this->assertFileExists($artifacts.'/'.$sent['upload'], 'the agent takes it (and removes it) in the background');
        $this->assertTrue(AgentTask::query()->where('op', 'kv.import')->sole()->isRunning());
    }

    public function test_a_file_in_the_export_folder_is_imported_where_it_is(): void
    {
        $site = $this->site();
        $this->agent->shouldReceive('call')->with('site.files', ['domain' => 'app.example.com', 'action' => 'list', 'path' => 'valkey-export'])->andReturn(['entries' => [
            ['name' => 'old-server.rdb', 'type' => 'file', 'size' => 2048, 'mtime' => 1],
            ['name' => '.import-0011223344556677', 'type' => 'dir', 'size' => 0, 'mtime' => 1],
            ['name' => 'half.jsonl.part', 'type' => 'file', 'size' => 9, 'mtime' => 1],
        ]]);
        $this->agent->shouldReceive('call')->once()->with('kv.import', ['domain' => 'app.example.com', 'path' => '/valkey-export/old-server.rdb', 'db' => 2, 'mode' => 'replace'])
            ->andReturn(['job_id' => 'cccccccccccccccc', 'status' => 'running']);

        $page = Livewire::test(SiteKeyValue::class, ['record' => $site->id]);
        $this->assertSame(['old-server.rdb'], array_keys($page->instance()->exportOptions()), 'a throwaway import folder and an unfinished export are not offered');
        $this->pageAction($page, 'kvImport', ['source' => 'home', 'path' => 'old-server.rdb', 'db' => '2', 'mode' => 'replace'])->assertHasNoErrors();

        $this->assertTrue(AgentTask::query()->where('op', 'kv.import')->sole()->isRunning());
    }

    public function test_a_migration_from_another_server_signs_in_with_what_was_given(): void
    {
        $site = $this->site();
        $this->agent->shouldReceive('call')->once()->with('kv.migrate', ['host' => 'redis.old.example', 'port' => 6380, 'user' => 'app', 'password' => 's3cret', 'tls' => true, 'allow_local' => true,
            'domain' => 'app.example.com', 'db' => -1, 'match' => '*', 'mode' => 'skip'])->andReturn(['job_id' => 'dddddddddddddddd', 'status' => 'running']);

        $page = Livewire::test(SiteKeyValue::class, ['record' => $site->id]);
        $this->pageAction($page, 'kvMigrate', ['source' => 'server', 'host' => ' redis.old.example ', 'port' => '6380', 'user' => 'app', 'password' => 's3cret',
            'tls' => true, 'insecure' => false, 'db' => '-1', 'match' => '*', 'mode' => 'skip'])->assertHasNoErrors();

        $task = AgentTask::query()->where('op', 'kv.migrate')->sole();
        $this->assertTrue($task->isRunning());
        $this->assertStringNotContainsString('s3cret', json_encode($task->getAttributes()), 'the password is not kept with the task');
    }

    public function test_a_migration_from_another_site_offers_only_the_other_sites_with_a_server(): void
    {
        $site = $this->site();
        Site::create(['domain' => 'old.example.com', 'mode' => 'classic', 'framework' => 'laravel', 'php_version' => '8.4', 'status' => 'active',
            'valkey' => ['server' => 'redis', 'maxmemory_mb' => 64, 'policy' => 'allkeys-lru', 'persist' => true, 'port' => 30601]]);
        Site::create(['domain' => 'plain.example.com', 'mode' => 'classic', 'framework' => 'laravel', 'php_version' => '8.4', 'status' => 'active']);
        $this->agent->shouldReceive('call')->once()->with('kv.migrate', ['from' => 'old.example.com', 'domain' => 'app.example.com', 'db' => 0, 'match' => 'cache:*', 'mode' => 'replace'])
            ->andReturn(['job_id' => 'eeeeeeeeeeeeeeee', 'status' => 'running']);

        $page = Livewire::test(SiteKeyValue::class, ['record' => $site->id]);
        $this->assertSame(['old.example.com' => 'old.example.com'], $page->instance()->siteOptions());
        $this->pageAction($page, 'kvMigrate', ['source' => 'site', 'from' => 'old.example.com', 'db' => '0', 'match' => 'cache:*', 'mode' => 'replace'])->assertHasNoErrors();
    }

    public function test_a_client_migrates_only_from_their_own_sites_and_from_public_addresses(): void
    {
        $client = Client::factory()->create();
        $own = Site::create(['domain' => 'mine.example.com', 'mode' => 'classic', 'framework' => 'laravel', 'php_version' => '8.4', 'status' => 'active', 'client_id' => $client->id,
            'valkey' => ['server' => 'valkey', 'maxmemory_mb' => 64, 'policy' => 'allkeys-lru', 'persist' => false, 'port' => 30602]]);
        Site::create(['domain' => 'foreign.example.com', 'mode' => 'classic', 'framework' => 'laravel', 'php_version' => '8.4', 'status' => 'active',
            'valkey' => ['server' => 'valkey', 'maxmemory_mb' => 64, 'policy' => 'allkeys-lru', 'persist' => false, 'port' => 30603]]);
        $this->actingAs(User::factory()->forClient($client)->create());
        $this->agent->shouldNotReceive('call')->with('kv.migrate', Mockery::on(fn ($p) => ($p['from'] ?? '') === 'foreign.example.com'));
        $this->agent->shouldReceive('call')->once()->with('kv.migrate', Mockery::on(fn ($p) => $p['host'] === '203.0.113.7' && ! isset($p['allow_local'])))
            ->andReturn(['job_id' => 'ffffffffffffffff', 'status' => 'running']);

        try {
            app(BrowseKeyValue::class)->migrate($own, ['from' => 'foreign.example.com'], -1, null, 'replace');
            $this->fail('another client\'s site is not a source');
        } catch (AgentException $e) {
            $this->assertSame('not_found', $e->errorCode);
        }
        app(BrowseKeyValue::class)->migrate($own, ['host' => '203.0.113.7', 'port' => 6379, 'password' => 'x'], -1, null, 'replace');
    }

    public function test_a_finished_migration_says_what_came_over(): void
    {
        $site = $this->site();
        $task = AgentTask::create(['op' => 'kv.migrate', 'status' => AgentTask::DONE, 'title' => 'x', 'done_title' => 'y', 'subject_type' => $site->getMorphClass(), 'subject_id' => $site->id,
            'output' => ['source' => '10.0.0.5:6379', 'keys' => 5000, 'skipped' => 0, 'expired' => 12, 'unreadable' => 1, 'skipped_types' => ['TSDB-TYPE' => 1], 'errors' => 0], 'started_at' => now()]);

        app(BrowseKeyValue::class)->describe($task);

        $this->assertSame('Z 10.0.0.5:6379. Zapsáno 5 000 klíčů, vynecháno 12 už vypršelých. Vynecháno 1 klíčů typu, který přenos neumí (TSDB-TYPE).', str_replace("\u{a0}", ' ', $task->refresh()->body));
    }

    public function test_a_finished_export_says_where_it_is(): void
    {
        $site = $this->site();
        $task = AgentTask::create(['op' => 'kv.export', 'status' => AgentTask::DONE, 'title' => 'x', 'done_title' => 'y', 'subject_type' => $site->getMorphClass(), 'subject_id' => $site->id,
            'output' => ['format' => 'json', 'keys' => 1200, 'path' => '/valkey-export/a.jsonl', 'skipped' => 2, 'skipped_types' => ['TSDB-TYPE' => 2]], 'started_at' => now()]);

        app(BrowseKeyValue::class)->describe($task);

        $this->assertSame('1 200 klíčů uloženo do /valkey-export/a.jsonl. Vynecháno 2 klíčů typu, který export neumí (TSDB-TYPE).', str_replace("\u{a0}", ' ', $task->refresh()->body));
    }

    public function test_a_client_reaches_only_their_own_sites_keys(): void
    {
        $site = $this->site();
        $client = Client::factory()->create();
        $this->actingAs(User::factory()->forClient($client)->create());
        $this->agent->shouldNotReceive('call')->with('kv.scan', Mockery::any());

        Livewire::test(KeyBrowser::class, ['site' => $site->id])->assertNotFound();
    }

    public function test_an_import_says_what_it_did_in_czech(): void
    {
        $this->assertSame('Provedeno 4 příkazů. Chyb: 1. řádek 5: CONFIG: nastavení serveru patří panelu (Nastavení webu → Valkey), CONFIG GET jde.',
            str_replace("\u{a0}", ' ', BrowseKeyValue::imported(['keys' => 0, 'commands' => 4, 'errors' => 1,
                'error_samples' => ["line 5: CONFIG: the server's settings belong to the panel (Web → Nastavení → Valkey); CONFIG GET is allowed"]])));
        $this->assertSame('Zapsáno 50 000 klíčů. Chyb: 1. klíč doc:1: Dokument JSON: tento server nemá modul JSON (umí to Redis 8 webu).',
            str_replace("\u{a0}", ' ', BrowseKeyValue::imported(['keys' => 50000, 'errors' => 1, 'error_samples' => ['key doc:1: a JSON document (ReJSON-RL): this server has no JSON module']])));
        $this->assertSame('Zapsáno 500 000 klíčů. Pozor: server během zápisu vyhodil 113 863 klíčů, protože narazil na limit paměti 32,0 MB. Zvyšte limit v nastavení webu (Valkey) a přenos zopakujte.',
            str_replace("\u{a0}", ' ', BrowseKeyValue::imported(['keys' => 500000, 'evicted' => 113863, 'maxmemory' => 33554432])));
        $this->assertSame('Zapsáno 1 200 klíčů, ponecháno 3 existujících.', str_replace("\u{a0}", ' ', BrowseKeyValue::imported(['keys' => 1200, 'skipped' => 3])));
    }

    public function test_the_agents_words_are_czech(): void
    {
        $this->assertSame('BLPOP: blokující příkaz, použijte LPOP.', AgentMessages::cs('BLPOP: blocking: use LPOP'));
        $this->assertSame('Klíč se mezitím změnil: načtěte ho znovu a zkuste to znovu.', AgentMessages::cs('the value changed meanwhile: reload it and try again'));
        $this->assertSame('PING: something new', AgentMessages::cs('PING: something new'));
        $this->assertSame('Server 10.0.0.5:6379 odmítl přihlášení: špatné jméno nebo heslo.', AgentMessages::cs('10.0.0.5:6379: WRONGPASS invalid username-password pair or user is disabled.'));
        $this->assertSame('Server 10.0.0.5:6379 není dostupný (connection refused).', AgentMessages::cs('cannot reach 10.0.0.5:6379: connection refused'));
        $this->assertSame("Snímek RDB nejde načíst: Valkey: Can't handle RDB format version 12.", AgentMessages::cs("the snapshot cannot be read: Valkey: Can't handle RDB format version 12"));
        $this->assertSame('To je vlastní server tohoto webu: zvolte jiný zdroj.', AgentMessages::cs("host: that is this site's own server"));
    }
}

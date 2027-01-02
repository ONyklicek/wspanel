<?php

namespace Tests\Feature;

use App\Actions\Sites\TestRestores;
use App\Livewire\Sites\BackupList;
use App\Models\AgentTask;
use App\Models\Database;
use App\Models\Setting;
use App\Models\Site;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Support\AgentTasks;
use App\Support\Attention;
use App\Support\BackupFailures;
use App\Support\RunningTasks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Mockery;
use Mockery\MockInterface;
use Tests\Concerns\RunsWireActions;
use Tests\TestCase;

class SiteBackupsTest extends TestCase
{
    use RefreshDatabase;
    use RunsWireActions;

    private const FILE = 'app.example.com-20261107T023000Z.tar.gz';

    private MockInterface $agent;

    private Site $site;

    private string $backupDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->backupDir = sys_get_temp_dir().'/wspanel-backups-'.uniqid();
        config(['agent.backup_dir' => $this->backupDir]);
        $this->agent = Mockery::mock(AgentClient::class);
        $this->agent->shouldReceive('call')->with('site.backups', ['domain' => 'app.example.com'])->andReturn([
            'backups' => [['file' => self::FILE, 'size' => 2_500_000, 'created' => '2026-11-07T02:30:00Z']],
            'schedule' => ['frequency' => 'daily', 'keep' => 5, 'databases' => [['engine' => 'mariadb', 'name' => 'app']]],
        ])->byDefault();
        $this->agent->shouldReceive('call')->with('job.status', Mockery::any())->andReturn(['status' => 'done', 'output' => []])->byDefault();
        $this->agent->shouldReceive('call')->with('sys.versions')->andReturn([])->byDefault();
        $this->agent->shouldReceive('call')->with('offsite.list', Mockery::any())
            ->andThrow(new AgentException('conflict', 'off-site storage is not set up', 'offsite.list'))->byDefault();
        $this->app->instance(AgentClient::class, $this->agent);
        $this->actingAs(User::factory()->create());
        $this->site = Site::create(['domain' => 'app.example.com', 'mode' => 'classic', 'framework' => 'laravel', 'php_version' => '8.4', 'status' => 'active', 'system_user' => 'web_app_example_com']);
        Database::create(['engine' => 'mariadb', 'name' => 'app', 'site_id' => $this->site->id]);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->backupDir));
        parent::tearDown();
    }

    private function list(): Testable
    {
        return Livewire::test(BackupList::class, ['site' => $this->site->id]);
    }

    public function test_the_tab_lists_backups_and_the_schedule(): void
    {
        $this->get("/sites/{$this->site->id}/backups")->assertOk()->assertSee('Zálohy');

        $this->list()->assertSee(self::FILE)->assertSee('2,4 MB')
            ->assertSee('Automaticky každý den')->assertSee('uchovává se 5 posledních, včetně databází');
    }

    public function test_backup_now_includes_the_sites_databases(): void
    {
        $this->agent->shouldReceive('call')->once()
            ->with('site.backup', ['domain' => 'app.example.com', 'databases' => [['engine' => 'mariadb', 'name' => 'app']]])
            ->andReturn(['job_id' => 'j1']);

        $this->headerTableAction($this->list(), 'backupNow', ['databases' => true])->assertNotified('Spuštěno na pozadí');
        $this->assertSame('Záloha webu app.example.com', AgentTask::sole()->title);
    }

    public function test_restore_needs_the_domain_typed_and_reports_the_result(): void
    {
        $b = $this->tableAction($this->list(), self::FILE, 'restore', ['files' => true, 'databases' => true, 'confirm' => 'wrong.com']);
        $b->assertHasErrors();

        $this->agent->shouldReceive('call')->once()
            ->with('site.restore', ['domain' => 'app.example.com', 'backup' => self::FILE, 'files' => true, 'databases' => [['engine' => 'mariadb', 'name' => 'app']], 'confirm' => 'app.example.com'])
            ->andReturn(['job_id' => 'j2']);
        $this->agent->shouldReceive('call')->with('job.status', ['id' => 'j2'])->andReturn(['status' => 'done', 'output' => [
            'release' => '20261107T100000Z', 'healthy' => true, 'databases' => ['app'], 'skipped_databases' => [],
            'snapshot' => 'app.example.com-20261107T100000Z-pre-restore.tar.gz',
        ]]);

        $this->tableAction($this->list(), self::FILE, 'restore', ['files' => true, 'databases' => true, 'confirm' => 'app.example.com'])
            ->assertHasNoErrors()->assertNotified('Spuštěno na pozadí');
        AgentTasks::settleAll();
        $task = AgentTask::sole();
        $this->assertSame('done', $task->status);
        $this->assertStringContainsString('Nový release 20261107T100000Z, web odpovídá.', (string) $task->body);
        $this->assertStringContainsString('app.example.com-20261107T100000Z-pre-restore.tar.gz', (string) $task->body);
    }

    public function test_schedule_is_saved_with_the_databases(): void
    {
        $this->agent->shouldReceive('call')->once()
            ->with('site.backup_schedule', ['domain' => 'app.example.com', 'frequency' => 'weekly', 'keep' => 10, 'databases' => [['engine' => 'mariadb', 'name' => 'app']]])
            ->andReturn([]);

        $this->headerTableAction($this->list(), 'schedule', ['frequency' => 'weekly', 'keep' => 10, 'databases' => true])
            ->assertHasNoErrors()->assertNotified('Plán záloh uložen');

        $this->headerTableAction($this->list(), 'schedule', ['frequency' => 'hourly', 'keep' => 0])->assertHasErrors();
    }

    public function test_download_serves_only_this_sites_backups(): void
    {
        $dir = $this->backupDir.'/sites/app.example.com';
        mkdir($dir, 0o755, true);
        file_put_contents($dir.'/'.self::FILE, 'archive');

        $this->get(route('site-backups.download', [$this->site, self::FILE]))->assertOk()->assertDownload(self::FILE);
        $this->get("/sites/{$this->site->id}/backups/other.com-20261107T023000Z.tar.gz")->assertNotFound();
        $this->get("/sites/{$this->site->id}/backups/app.example.com-20261107T023000Z.tar.gz.x")->assertNotFound();
        $this->get("/sites/{$this->site->id}/backups/..%2F..%2Fetc%2Fshadow.tar.gz")->assertNotFound();
    }

    public function test_without_offsite_storage_it_points_to_the_setup(): void
    {
        $this->list()->assertSee('Zálohy jsou jen na systémovém disku')->assertDontSeeHtml('data-testid="table-cell-offsite_label"');
    }

    public function test_offsite_copies_are_marked_and_a_lost_backup_can_be_fetched_back(): void
    {
        $remoteOnly = 'app.example.com-20261101T023000Z.tar.gz';
        $this->agent->shouldReceive('call')->with('offsite.list', ['domain' => 'app.example.com'])->andReturn(['objects' => [
            ['file' => self::FILE, 'size' => 2_500_000, 'modified' => '2026-11-07T02:31:00Z'],
            ['file' => $remoteOnly, 'size' => 1_000_000, 'modified' => '2026-11-01T02:31:00Z'],
        ]]);
        $b = $this->list()->assertSee('V úložišti')->assertSee('Jen v úložišti')->assertSee($remoteOnly)
            ->assertSeeHtml("act-{$remoteOnly}-fetch")->assertDontSeeHtml("act-{$remoteOnly}-restore")
            ->assertSeeHtml('act-'.self::FILE.'-restore')->assertDontSeeHtml('act-'.self::FILE.'-upload');

        $this->agent->shouldReceive('call')->once()->with('offsite.fetch', ['domain' => 'app.example.com', 'file' => $remoteOnly])->andReturn(['job_id' => 'j3']);
        $this->tableAction($b, $remoteOnly, 'fetch')->assertNotified('Spuštěno na pozadí');
        // The button waits while the first fetch runs: it ends before the second.
        AgentTask::query()->update(['status' => AgentTask::DONE]);
        RunningTasks::forget();

        $this->agent->shouldReceive('call')->once()->with('offsite.fetch', ['domain' => 'app.example.com', 'file' => $remoteOnly, 'unverified' => true])->andReturn(['job_id' => 'j4']);
        $this->tableAction($b, $remoteOnly, 'fetch', ['unverified' => true])->assertNotified('Spuštěno na pozadí');
        $this->assertSame(2, AgentTask::where('title', 'like', 'Stahování zálohy%')->count());
    }

    public function test_a_broken_storage_is_reported_not_hidden(): void
    {
        $this->agent->shouldReceive('call')->with('offsite.list', Mockery::any())
            ->andThrow(new AgentException('op_failed', 'AccessDenied: Access Denied (HTTP 403)', 'offsite.list'));

        $this->list()->assertSee('Kopie v úložišti se nepodařilo načíst')->assertSee('Přístup odepřen')->assertSee(self::FILE);
    }

    public function test_two_storages_say_where_a_copy_is_missing(): void
    {
        $this->agent->shouldReceive('call')->with('offsite.list', ['domain' => 'app.example.com'])->andReturn(['storages' => 2, 'error' => 'FTP 530: no', 'objects' => [
            ['file' => self::FILE, 'size' => 2_500_000, 'modified' => '2026-11-07T02:31:00Z', 'stores' => ['local']],
        ]]);

        $this->list()->assertSee('jen místní disk')->assertSee('FTP server odmítl přihlášení');
    }

    public function test_a_restore_is_tried_and_its_result_kept(): void
    {
        $this->agent->shouldReceive('call')->once()->with('site.restore_test', ['domain' => 'app.example.com', 'databases' => [['engine' => 'mariadb', 'name' => 'app']]])->andReturn([
            'backup' => self::FILE, 'files' => 5, 'size' => 2048, 'databases' => [['engine' => 'mariadb', 'name' => 'app', 'tables' => 12]], 'skipped_databases' => [],
        ]);
        $this->headerTableAction($this->list(), 'testRestore');

        $this->assertTrue($this->site->refresh()->restore_test['ok']);
        $this->list()->assertSee('Obnova vyzkoušena')->assertSee('5 souborů')->assertSee('12 tabulek');
        $this->assertSame([], BackupFailures::current());
    }

    public function test_a_failed_restore_test_is_reported(): void
    {
        $task = AgentTask::create(['op' => TestRestores::OP, 'status' => AgentTask::FAILED, 'title' => 'x', 'done_title' => 'x', 'error' => 'Záloha je poškozená.', 'started_at' => now(),
            'subject_type' => $this->site->getMorphClass(), 'subject_id' => $this->site->id]);
        app(TestRestores::class)->ended($task);

        $this->list()->assertSee('Zkouška obnovy')->assertSee('Záloha je poškozená.');
        $failures = BackupFailures::current();
        $this->assertSame(['restore:'.$this->site->id], array_keys($failures));
        $this->assertSame('Zkouška obnovy webu app.example.com selhala', BackupFailures::title($failures['restore:'.$this->site->id]));
        $this->agent->shouldReceive('call')->andReturn([])->byDefault();
        $this->assertContains('Zkouška obnovy webu app.example.com selhala', array_column(Attention::items(), 'title'));
    }

    public function test_each_site_has_its_restore_tried_once_a_month(): void
    {
        $fresh = Site::create(['domain' => 'new.example.com', 'mode' => 'classic', 'framework' => 'laravel', 'php_version' => '8.4', 'status' => 'active', 'system_user' => 'web_new']);
        $this->agent->shouldReceive('call')->with('mirror.status')->andReturn([])->byDefault();
        $this->agent->shouldReceive('call')->with('site.backups', ['domain' => 'new.example.com'])->andReturn(['backups' => []]);
        $this->agent->shouldReceive('call')->once()->with('site.restore_test', ['domain' => 'app.example.com', 'databases' => [['engine' => 'mariadb', 'name' => 'app']]])->andReturn(['backup' => self::FILE]);

        $this->assertNotNull(app(TestRestores::class)->next());
        $this->assertNull(app(TestRestores::class)->next(), 'not twice a month, and not without a backup');

        $this->site->refresh()->update(['restore_test' => ['at' => now()->subDays(31)->getTimestamp()] + $this->site->restore_test]);
        Setting::put(TestRestores::SETTING, false);
        $this->assertNull(app(TestRestores::class)->next(), 'switched off');
        $this->assertNull($fresh->refresh()->restore_test);
    }
}

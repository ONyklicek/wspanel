<?php

namespace Tests\Feature;

use App\Actions\Sites\TestRestores;
use App\Livewire\Pages\OffsitePage;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Mockery;
use Mockery\MockInterface;
use Tests\Concerns\RunsWireActions;
use Tests\TestCase;

class OffsitePageTest extends TestCase
{
    use RefreshDatabase;
    use RunsWireActions;

    private MockInterface $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agent = Mockery::mock(AgentClient::class);
        $this->agent->shouldReceive('call')->with('sys.versions')->andReturn([])->byDefault();
        $this->agent->shouldReceive('call')->with('server.backups')->andReturn(['backups' => []])->byDefault();
        $this->agent->shouldReceive('call')->with('offsite.get')->andReturn([
            'configured' => true, 'has_secret' => true,
            'config' => ['enabled' => true, 'endpoint' => 'https://s3.example.com', 'region' => 'auto', 'bucket' => 'zalohy', 'prefix' => 'srv1', 'path_style' => true, 'access_key' => 'AK', 'secret_key' => '', 'keep_days' => 30],
        ])->byDefault();
        $this->app->instance(AgentClient::class, $this->agent);
        $this->actingAs(User::factory()->create());
    }

    public function test_the_page_shows_the_storage_without_the_secret(): void
    {
        $this->get('/offsite')->assertOk()->assertSee('Úložiště záloh')->assertSee('zalohy/srv1')->assertSee('zapnuto');
    }

    public function test_saving_keeps_the_secret_when_left_empty(): void
    {
        $this->agent->shouldReceive('call')->once()->with('offsite.set', Mockery::on(fn ($p) => $p['secret_key'] === '' && $p['bucket'] === 'zalohy' && $p['keep_days'] === 14 && $p['enabled'] === true))
            ->andReturn([]);

        $this->pageAction(Livewire::test(OffsitePage::class), 'configure', ['keep_days' => 14])
            ->assertHasNoErrors()->assertNotified('Úložiště funguje');
    }

    public function test_a_refused_test_upload_is_explained_in_czech(): void
    {
        $this->agent->shouldReceive('call')->with('offsite.set', Mockery::any())
            ->andThrow(new AgentException('invalid_params', 'the storage refused a test upload: AccessDenied: Access Denied (HTTP 403)', 'offsite.set'));

        $this->pageAction(Livewire::test(OffsitePage::class), 'configure', ['access_key' => 'WRONG', 'secret_key' => 'x'])
            ->assertNotified('Přístup odepřen');
    }

    public function test_invalid_input_never_reaches_the_agent(): void
    {
        $this->agent->shouldNotReceive('call')->with('offsite.set', Mockery::any());

        $this->pageAction(Livewire::test(OffsitePage::class), 'configure', ['bucket' => 'Bad Bucket', 'keep_days' => 0, 'prefix' => '../x'])
            ->assertHasErrors();
    }

    public function test_ftp_storage_sends_only_its_own_fields(): void
    {
        $this->agent->shouldReceive('call')->once()->with('offsite.set', [
            'enabled' => true, 'type' => 'ftp', 'prefix' => 'srv1', 'keep_days' => 30,
            'host' => 'nas.example.com', 'port' => 21, 'username' => 'backup', 'password' => 'pw',
            'ftp_tls' => 'explicit', 'tls_pin' => '',
        ])->andReturn([]);

        $this->pageAction(Livewire::test(OffsitePage::class), 'configure', ['type' => 'ftp', 'host' => 'nas.example.com', 'port' => 21, 'username' => 'backup', 'password' => 'pw', 'ftp_tls' => 'explicit'])
            ->assertHasNoErrors()->assertNotified('Úložiště funguje');
    }

    public function test_smb_storage_requires_a_share(): void
    {
        $this->agent->shouldNotReceive('call')->with('offsite.set', Mockery::any());

        $this->pageAction(Livewire::test(OffsitePage::class), 'configure', ['type' => 'smb', 'host' => 'nas', 'username' => 'u', 'password' => 'p', 'share' => ''])
            ->assertHasErrors();
    }

    public function test_an_untrusted_certificate_names_its_fingerprint(): void
    {
        $this->agent->shouldReceive('call')->with('offsite.set', Mockery::any())->andThrow(new AgentException('invalid_params',
            "the storage refused a test upload: connecting to the storage failed: the server's certificate is not trusted (x509: certificate signed by unknown authority); its SHA-256 fingerprint is AB:CD:EF", 'offsite.set'));

        $this->pageAction(Livewire::test(OffsitePage::class), 'configure', ['type' => 'ftp', 'host' => 'nas', 'username' => 'u', 'password' => 'p', 'ftp_tls' => 'explicit'])
            ->assertNotified('AB:CD:EF');
    }

    public function test_the_recovery_key_is_never_asked_from_the_agent(): void
    {
        $this->agent->shouldNotReceive('call')->with('offsite.signing_key');

        $this->pageAction(Livewire::test(OffsitePage::class), 'signingKey')->assertNotified('sudo panel-agent -recovery-key');
    }

    public function test_server_backups_are_listed_and_made_on_request(): void
    {
        $this->agent->shouldReceive('call')->with('server.backups')->andReturn(['backups' => [
            ['file' => 'server-20261109T021800Z.wspbak', 'size' => 52_000, 'created' => '2026-11-09T02:18:00Z'],
        ]]);
        $this->agent->shouldReceive('call')->once()->with('server.backup')->andReturn(['job_id' => 'abcdef0123456789']);

        $page = Livewire::test(OffsitePage::class)->assertSee('server-20261109T021800Z.wspbak');
        $this->pageAction($page, 'backupServer')->assertNotified('Spuštěno na pozadí');
    }

    public function test_the_nightly_server_backup_asks_the_agent(): void
    {
        $this->agent->shouldReceive('call')->once()->with('server.backup')->andReturn(['job_id' => 'abcdef0123456789']);

        $this->artisan('panel:server-backup')->expectsOutputToContain('job abcdef0123456789')->assertSuccessful();
    }

    public function test_a_standby_leaves_the_server_backup_to_the_serving_server(): void
    {
        $this->agent->shouldReceive('call')->with('mirror.status')->andReturn(['role' => 'standby']);
        $this->agent->shouldNotReceive('call')->with('server.backup');

        $this->artisan('panel:server-backup')->assertSuccessful();
    }

    public function test_a_second_storage_is_offered_as_the_other_kind_and_saved_apart(): void
    {
        $this->agent->shouldReceive('call')->once()->with('offsite.set', ['enabled' => true, 'type' => 'local', 'prefix' => '', 'keep_days' => 7, 'path' => '/mnt/data/zalohy', 'store' => 'second'])->andReturn([]);
        $page = Livewire::test(OffsitePage::class)->assertSee('Přidat druhé úložiště');
        // The first is outside the server: the second can only be a disk of it.
        $this->pageAction($page, 'configureSecond', ['type' => 'ftp', 'host' => 'nas', 'username' => 'u', 'password' => 'p'])->assertHasErrors();
        $this->pageAction(Livewire::test(OffsitePage::class), 'configureSecond', ['path' => '/mnt/data/zalohy', 'keep_days' => 7])
            ->assertHasNoErrors()->assertNotified('Úložiště funguje');

        $this->agent->shouldReceive('call')->with('offsite.get')->andReturn([
            'configured' => true, 'has_secret' => true, 'config' => ['enabled' => true, 'type' => 's3', 'bucket' => 'zalohy', 'endpoint' => 'https://s3.example.com', 'keep_days' => 30],
            'second' => ['configured' => true, 'has_secret' => false, 'config' => ['enabled' => true, 'type' => 'local', 'path' => '/mnt/data/zalohy', 'keep_days' => 7]],
        ]);
        Livewire::test(OffsitePage::class)->assertSee('Druhé úložiště')->assertSee('/mnt/data/zalohy')->assertSee('Upravit druhé úložiště')
            ->assertDontSee('při ztrátě, krádeži nebo napadení serveru');
    }

    public function test_restore_tests_can_be_switched_off(): void
    {
        $page = Livewire::test(OffsitePage::class)->assertSee('jednou za měsíc');
        $this->pageAction($page, 'restoreTests')->assertNotified('Zkoušky obnovy jsou vypnuté');
        $this->assertFalse(TestRestores::monthly());
    }

    public function test_choosing_an_s3_provider_fills_in_its_address(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(OffsitePage::class)
            ->call('mountAction', 'configure')
            ->set('mountedActions.0.data.type', 's3')
            ->set('mountedActions.0.data.provider', 'b2')
            ->assertSet('mountedActions.0.data.endpoint', 'https://s3.eu-central-003.backblazeb2.com')
            ->assertSet('mountedActions.0.data.region', 'eu-central-003');
    }

    public function test_a_disk_of_the_server_sends_only_its_folder_and_warns(): void
    {
        $this->agent->shouldReceive('call')->once()->with('offsite.set', ['enabled' => true, 'type' => 'local', 'prefix' => '', 'keep_days' => 30, 'path' => '/mnt/data/zalohy'])->andReturn([]);

        $this->pageAction(Livewire::test(OffsitePage::class), 'configure', ['type' => 'local', 'path' => '/mnt/data/zalohy'])
            ->assertHasNoErrors()->assertNotified('Úložiště funguje');

        $this->agent->shouldReceive('call')->with('offsite.get')->andReturn(['configured' => true, 'has_secret' => false, 'config' => ['enabled' => true, 'type' => 'local', 'path' => '/mnt/data/zalohy', 'keep_days' => 30]]);
        Livewire::test(OffsitePage::class)->assertSee('/mnt/data/zalohy')->assertSee('při ztrátě, krádeži nebo napadení serveru');
    }

    public function test_a_disk_of_the_server_needs_a_full_path(): void
    {
        $this->agent->shouldNotReceive('call')->with('offsite.set', Mockery::any());

        foreach (['', 'zalohy', '/mnt/../etc'] as $path) {
            $this->pageAction(Livewire::test(OffsitePage::class), 'configure', ['type' => 'local', 'path' => $path])->assertHasErrors();
        }
    }

    public function test_the_backup_folder_is_picked_by_browsing_the_disks(): void
    {
        $this->agent->shouldReceive('call')->with('disk.browse')->andReturn(['disks' => [['mount' => '/mnt/data', 'free' => 3 * 1024 ** 4]]]);
        $this->agent->shouldReceive('call')->with('disk.browse', ['path' => '/mnt/data'])->andReturn(['path' => '/mnt/data', 'disk' => '/mnt/data', 'dirs' => ['zalohy'], 'taken' => [['name' => 'web', 'by' => 'app.example.com']], 'skipped' => 1]);
        $this->agent->shouldReceive('call')->with('disk.browse', ['path' => '/mnt/data/zalohy'])->andReturn(['path' => '/mnt/data/zalohy', 'disk' => '/mnt/data', 'dirs' => []]);
        $this->agent->shouldNotReceive('call')->with('disk.browse', ['path' => '/etc']);

        Livewire::test(OffsitePage::class)
            ->call('mountAction', 'configure')
            ->set('mountedActions.0.data.type', 'local')
            ->call('callFieldAction', 'mountedActions.0.data.disk_browse', 'disk_browse')
            ->assertSee('volno 3 TB')
            ->set('mountedActions.0.data.disk_pick', '/etc')
            ->set('mountedActions.0.data.disk_pick', '/mnt/data')
            ->assertSet('mountedActions.0.data.path', '/mnt/data')
            ->assertSee('Už používané: web (app.example.com).')
            ->set('mountedActions.0.data.disk_pick', 'zalohy')
            ->assertSet('mountedActions.0.data.path', '/mnt/data/zalohy')
            ->set('mountedActions.0.data.disk_pick', '..')
            ->assertSet('mountedActions.0.data.path', '/mnt/data');
    }
}

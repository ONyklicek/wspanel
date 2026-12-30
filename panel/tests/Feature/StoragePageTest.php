<?php

namespace Tests\Feature;

use App\Actions\Server\ManageStorage;
use App\Livewire\Pages\StoragePage;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Support\AgentMessages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Mockery;
use Mockery\MockInterface;
use Tests\Concerns\RunsWireActions;
use Tests\TestCase;

class StoragePageTest extends TestCase
{
    use RefreshDatabase;
    use RunsWireActions;

    private MockInterface $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agent = Mockery::mock(AgentClient::class);
        $this->agent->shouldReceive('call')->with('sys.versions')->andReturn([])->byDefault();
        $this->app->instance(AgentClient::class, $this->agent);
        $this->actingAs(User::factory()->create());
    }

    /** @param  array<string, mixed>  $backups */
    private function storage(array $backups = [], bool $mailConnected = true): void
    {
        $this->agent->shouldReceive('call')->with('storage.status')->andReturn([
            'disks' => [
                ['mount' => '/', 'type' => 'ext4', 'total' => 40 << 30, 'free' => 20 << 30, 'usable' => false, 'why' => 'system'],
                ['mount' => '/var', 'type' => 'ext4', 'total' => 12 << 30, 'free' => 1 << 30, 'usable' => false, 'why' => 'system'],
                ['mount' => '/srv', 'type' => 'ext4', 'total' => 400 << 30, 'free' => 300 << 30, 'usable' => true],
            ],
            'places' => [
                $backups + ['kind' => 'backups', 'path' => '/var/backups/wspanel', 'folder' => '/var/backups/wspanel', 'disk' => '/var', 'moved' => false, 'connected' => true, 'movable' => true, 'size' => 5 << 30, 'files' => 90],
                ['kind' => 'game_backups', 'path' => '/var/backups/wspanel-games', 'folder' => '/srv/backups/wspanel-games', 'disk' => '/srv', 'moved' => true, 'connected' => true, 'movable' => true, 'size' => 1 << 30, 'files' => 3],
                ['kind' => 'mariadb', 'path' => '/var/lib/mysql', 'folder' => '/var/lib/mysql', 'disk' => '/var', 'moved' => false, 'connected' => true, 'movable' => true, 'service' => true, 'size' => 3 << 30, 'files' => 400],
                ['kind' => 'mail', 'path' => '/var/mail/vmail', 'folder' => '/srv/wspanel-data/vmail', 'disk' => '/srv', 'moved' => true, 'connected' => $mailConnected, 'movable' => true, 'service' => true, 'counted' => false, 'size' => 9 << 30, 'files' => 90000],
            ],
            'others' => [['kind' => 'logs', 'path' => '/var/log', 'disk' => '/var']],
            'blank' => [['name' => 'sdb', 'size' => 3600 << 30, 'model' => 'WD Red', 'serial' => 'WD_1']],
            'found' => [
                ['name' => 'sdc1', 'type' => 'ext4', 'label' => 'BACKUP', 'uuid' => '3a771bad-e29b', 'size' => 1800 << 30, 'model' => 'Seagate', 'serial' => 'S_1'],
                ['name' => 'sdd', 'type' => 'crypto_LUKS', 'uuid' => 'lu-ks', 'size' => 100 << 30, 'why' => 'encrypted'],
            ],
        ]);
    }

    public function test_the_page_shows_the_disks_and_what_is_on_them(): void
    {
        $this->storage();
        $this->get('/storage')->assertOk()->assertSee('Disky a úložiště')->assertSee('Zálohy webů, databází, pošty a serveru, MariaDB')->assertSee('víc než 9')
            ->assertSee('/srv/backups/wspanel-games')->assertSee('/dev/sdb')->assertSee('systémový disk')->assertDontSee('není připojený');
    }

    public function test_backups_move_to_another_disk_in_the_background(): void
    {
        $this->storage();
        $this->agent->shouldReceive('call')->once()->with('storage.move', ['kind' => 'backups', 'disk' => '/srv'])->andReturn(['job_id' => 'aaaaaaaaaaaaaaaa', 'status' => 'running']);

        $this->pageAction(Livewire::test(StoragePage::class), 'move', ['kind' => 'backups', 'disk' => '/srv'])
            ->assertHasNoErrors()->assertSee('Přesun na jiný disk: Zálohy webů, databází, pošty a serveru');
        $this->assertDatabaseHas('agent_tasks', ['key' => 'storage-move', 'status' => 'running']);
    }

    public function test_moved_backups_can_return_to_their_default_place(): void
    {
        $this->storage();
        $this->agent->shouldReceive('call')->once()->with('storage.move', ['kind' => 'game_backups', 'disk' => ''])->andReturn([]);

        $this->pageAction(Livewire::test(StoragePage::class), 'move', ['kind' => 'game_backups', 'disk' => 'default'])->assertHasNoErrors();
    }

    public function test_only_an_offered_disk_reaches_the_agent(): void
    {
        $this->storage();
        $this->agent->shouldNotReceive('call')->with('storage.move', Mockery::any());

        foreach ([['backups', '/var'], ['backups', 'default'], ['game_backups', '/srv'], ['mariadb', '/var'], ['mail', '/srv'], ['logs', '/srv']] as [$kind, $disk]) {
            $this->pageAction(Livewire::test(StoragePage::class), 'move', ['kind' => $kind, 'disk' => $disk])->assertHasErrors();
        }
    }

    public function test_a_disk_that_is_gone_is_said(): void
    {
        $this->storage(['folder' => '/srv/backups/wspanel', 'moved' => true, 'connected' => false]);
        $this->get('/storage')->assertOk()->assertSee('Disk se zálohami není připojený');
    }

    public function test_a_database_moves_to_another_disk(): void
    {
        $this->storage();
        $this->agent->shouldReceive('call')->once()->with('storage.move', ['kind' => 'mariadb', 'disk' => '/srv'])->andReturn(['job_id' => 'aaaaaaaaaaaaaaaa', 'status' => 'running']);

        $this->pageAction(Livewire::test(StoragePage::class), 'move', ['kind' => 'mariadb', 'disk' => '/srv'])->assertHasNoErrors()->assertSee('Přesun na jiný disk: MariaDB');
    }

    public function test_the_outage_is_said_before_a_move(): void
    {
        $this->storage();
        foreach (['mariadb' => 'Databáze se na konci přesunu zastaví', 'mail' => 'Příchozí pošta počká ve frontě'] as $kind => $said) {
            Livewire::test(StoragePage::class)->call('mountAction', 'move')->assertDontSee($said)
                ->set('mountedActions.0.data.kind', $kind)->assertSee($said);
        }
    }

    public function test_a_service_without_its_disk_is_said(): void
    {
        $this->storage([], false);
        $this->get('/storage')->assertOk()->assertSee('Služba se do jeho návratu nespustí')->assertDontSee('Disk se zálohami není připojený');
    }

    public function test_the_refusal_is_explained_in_czech(): void
    {
        $this->storage();
        $this->agent->shouldReceive('call')->with('storage.move', Mockery::any())->andThrow(new AgentException('conflict', 'folder /srv/backups/wspanel is not empty', 'storage.move'));

        $this->pageAction(Livewire::test(StoragePage::class), 'move', ['kind' => 'backups', 'disk' => '/srv'])->assertNotified('není prázdná');
    }

    public function test_a_full_disk_has_an_advice_that_opens_the_move(): void
    {
        $this->storage();
        $this->agent->shouldReceive('call')->once()->with('storage.move', ['kind' => 'backups', 'disk' => '/srv'])->andReturn(['job_id' => 'aaaaaaaaaaaaaaaa', 'status' => 'running']);

        Livewire::test(StoragePage::class)->assertSee('Na disku /var dochází místo, zbývá 1')->assertSee('Nejvíc pomůže přesunout Zálohy webů, databází, pošty a serveru na /srv')
            ->call('moveAdvised', 'backups', '/srv')->assertSet('mountedActions.0.data.kind', 'backups')->assertSet('mountedActions.0.data.disk', '/srv')
            ->call('callMountedAction')->assertHasNoErrors()->assertSee('Přesun na jiný disk: Zálohy');
    }

    public function test_an_advice_cannot_be_used_to_reach_another_disk(): void
    {
        $this->storage();
        $this->agent->shouldNotReceive('call')->with('storage.move', Mockery::any());

        Livewire::test(StoragePage::class)->call('moveAdvised', 'backups', '/etc')->assertSet('mountedActions.0.data.disk', null)->call('callMountedAction')->assertHasErrors();
    }

    public function test_the_page_says_when_a_disk_will_be_full(): void
    {
        $this->storage();
        $this->get('/storage')->assertSee('se ukáže po týdnu měření')->assertDontSee('při současném tempu');
        foreach (range(1, 14) as $i) {
            DB::table('disk_usages')->insert(['day' => now()->subDays($i)->toDateString(), 'mount' => '/', 'used' => (40 - 2 * $i) << 30]);
        }
        $this->get('/storage')->assertDontSee('po týdnu měření')->assertSee('Disk / se zaplní asi za 10 dní');
    }

    public function test_an_empty_disk_is_prepared_in_the_background(): void
    {
        $this->storage();
        $this->agent->shouldReceive('call')->once()->with('storage.prepare', ['name' => 'sdb', 'size' => 3600 << 30, 'serial' => 'WD_1', 'mount' => '/data', 'old_data' => false])
            ->andReturn(['job_id' => 'aaaaaaaaaaaaaaaa', 'status' => 'running']);

        Livewire::test(StoragePage::class)->assertSee('Připravit…')->call('prepareDisk', 'sdb')
            ->assertSet('mountedActions.0.data.disk', 'sdb')->assertSet('mountedActions.0.data.mount', '/data')->assertSee('WD_1')
            ->set('mountedActions.0.data.confirm', 'sdb')->call('callMountedAction')->assertHasNoErrors()->assertSee('Příprava disku /dev/sdb');
        $this->assertDatabaseHas('agent_tasks', ['key' => 'storage-prepare', 'status' => 'running']);
    }

    public function test_a_disk_is_not_formatted_without_its_name_typed(): void
    {
        $this->storage();
        $this->agent->shouldNotReceive('call')->with('storage.prepare', Mockery::any());

        foreach ([['confirm' => ''], ['confirm' => 'sda'], ['disk' => 'sda', 'confirm' => 'sda'], ['mount' => '/data x', 'confirm' => 'sdb'], ['mount' => '', 'confirm' => 'sdb']] as $data) {
            $this->pageAction(Livewire::test(StoragePage::class), 'prepare', $data)->assertHasErrors();
        }
    }

    public function test_a_refused_disk_is_explained(): void
    {
        $this->storage();
        $this->agent->shouldReceive('call')->with('storage.prepare', Mockery::any())->andThrow(new AgentException('conflict', 'disk sdb holds data the panel does not know', 'storage.prepare'));

        $this->pageAction(Livewire::test(StoragePage::class), 'prepare', ['confirm' => 'sdb'])->assertNotified('Smazat i neznámá data');
    }

    public function test_a_new_disk_gets_a_folder_of_its_own(): void
    {
        $this->assertSame('/data', ManageStorage::freeMount(['disks' => [['mount' => '/']]]));
        $this->assertSame('/data3', ManageStorage::freeMount(['disks' => [['mount' => '/data'], ['mount' => '/data2']]]));
    }

    /** @param  array<string, mixed>  $grow */
    private function growable(array $grow): void
    {
        $this->agent->shouldReceive('call')->with('storage.status')->andReturn(['disks' => [
            ['mount' => '/', 'type' => 'ext4', 'total' => 20 << 30, 'free' => 2 << 30, 'usable' => false, 'why' => 'system', 'grow' => $grow],
        ]]);
    }

    public function test_a_disk_grows_into_its_unused_room(): void
    {
        $this->growable(['kind' => 'partition', 'device' => 'sda1', 'by' => (30 << 30) + 5]);
        $this->agent->shouldReceive('call')->once()->with('storage.grow', ['mount' => '/', 'device' => 'sda1', 'by' => (30 << 30) + 5])
            ->andReturn(['job_id' => 'aaaaaaaaaaaaaaaa', 'status' => 'running']);

        $this->get('/storage')->assertSee('Za tímto diskem je 30')->assertSee('Disk má 30');
        Livewire::test(StoragePage::class)->call('growDisk', '/')->assertSet('mountedActions.0.data.disk', '/')->assertDontSee('Přidat (GB)')
            ->call('callMountedAction')->assertHasNoErrors()->assertSee('Zvětšení disku /');
        $this->assertDatabaseHas('agent_tasks', ['key' => 'storage-grow', 'status' => 'running']);
    }

    public function test_only_a_part_of_a_volume_group_can_be_taken(): void
    {
        $this->growable(['kind' => 'lvm', 'device' => 'deb/root', 'by' => (30 << 30) + 5]);
        $this->agent->shouldReceive('call')->once()->with('storage.grow', ['mount' => '/', 'device' => 'deb/root', 'by' => 12 << 30])->andReturn(['job_id' => 'aaaaaaaaaaaaaaaa', 'status' => 'running']);

        Livewire::test(StoragePage::class)->call('growDisk', '/')->assertSee('Přidat (GB)')->assertSet('mountedActions.0.data.gb', 30)
            ->set('mountedActions.0.data.gb', 31)->call('callMountedAction')->assertHasErrors()
            ->set('mountedActions.0.data.gb', 12)->call('callMountedAction')->assertHasNoErrors();
    }

    public function test_what_is_in_the_way_is_explained(): void
    {
        $this->growable(['kind' => 'partition', 'device' => 'sda1', 'by' => 30 << 30, 'blocked' => 'swap', 'behind' => 'sda5']);
        $this->get('/storage')->assertSee('v cestě je oddíl sda5 se swapem')->assertDontSee('Zvětšit…');
        Livewire::test(StoragePage::class)->call('growDisk', '/')->assertSet('mountedActions', []);
    }

    public function test_the_disks_are_asked_for_their_size(): void
    {
        $this->storage();
        $this->agent->shouldReceive('call')->once()->with('storage.rescan')->andReturn(['grown' => ['sda']]);
        $this->pageAction(Livewire::test(StoragePage::class), 'rescan')->assertNotified('/dev/sda');
    }

    public function test_only_administrators_see_it(): void
    {
        $this->storage();
        auth()->logout();
        $this->get('/storage')->assertRedirect();
    }

    public function test_a_disk_with_data_is_connected_as_it_is(): void
    {
        $this->storage();
        $this->agent->shouldReceive('call')->once()->with('storage.attach', ['name' => 'sdc1', 'uuid' => '3a771bad-e29b', 'size' => 1800 << 30, 'mount' => '/data'])
            ->andReturn(['job_id' => 'cccccccccccccccc', 'status' => 'running']);

        $page = Livewire::test(StoragePage::class)->assertSee('/dev/sdc1')->assertSee('BACKUP')->assertSee('Připojením se nic nesmaže')->assertSee('Je zašifrovaný');
        $page->call('attachDisk', 'sdd')->assertSet('mountedActions.0.data.disk', 'sdc1')->call('unmountAction');
        $page->call('attachDisk', 'sdc1')->assertSet('mountedActions.0.data.disk', 'sdc1')->assertSet('mountedActions.0.data.mount', '/data')
            ->call('callMountedAction')->assertHasNoErrors();
        $this->assertDatabaseHas('agent_tasks', ['key' => 'storage-attach', 'status' => 'running']);
    }

    public function test_a_disk_that_cannot_be_connected_says_why(): void
    {
        $this->storage();
        $this->agent->shouldReceive('call')->with('storage.attach', Mockery::any())->andThrow(new AgentException('conflict', 'disk sdc1 could not be connected: its filesystem may be damaged, or was not unmounted cleanly', 'storage.attach'));

        $this->pageAction(Livewire::test(StoragePage::class), 'attach', ['disk' => 'sdc1', 'mount' => '/data'])->assertNotified('Disk se nepodařilo připojit');
        $this->assertSame('Disk sdd takhle připojit nejde. Je zašifrovaný. Nejdřív ho odemkněte ve správě serveru.', AgentMessages::cs('disk sdd cannot be connected as it is (encrypted)'));
        $this->pageAction(Livewire::test(StoragePage::class), 'attach', ['disk' => 'sdd', 'mount' => '/data'])->assertHasErrors();
    }

    private function diskToGiveUp(array $more = []): array
    {
        return $more + ['name' => 'sde', 'size' => 1000 << 30, 'model' => 'WD Blue', 'serial' => 'WD_5', 'content' => 'abc123', 'parts' => [
            ['name' => 'sde1', 'type' => 'ext4', 'label' => 'OLD', 'size' => 900 << 30], ['name' => 'sde2', 'type' => 'swap', 'size' => 100 << 30],
        ]];
    }

    private function disks(array $status): void
    {
        $this->agent->shouldReceive('call')->with('storage.status')->andReturn($status);
    }

    public function test_a_disk_with_partitions_is_formatted_once_given_up(): void
    {
        $this->disks(['used' => [$this->diskToGiveUp()]]);
        $this->agent->shouldReceive('call')->once()->with('storage.prepare', ['name' => 'sde', 'size' => 1000 << 30, 'serial' => 'WD_5', 'old_data' => false, 'fs' => 'ext4',
            'parts' => [['mount' => '/data', 'size' => 0]], 'erase' => true, 'content' => 'abc123'])->andReturn(['job_id' => 'aaaaaaaaaaaaaaaa', 'status' => 'running']);

        Livewire::test(StoragePage::class)->assertSee('sde1 ext4 „OLD“')->assertSee('Naformátovat…')->call('prepareDisk', 'sde')
            ->assertSee('Smaže se: sde1')->assertDontSee('Smazat i neznámá data')
            ->call('callMountedAction')->assertHasErrors()
            ->set('mountedActions.0.data.confirm', 'sde')->call('callMountedAction')->assertHasNoErrors();
    }

    public function test_a_disk_is_divided_before_it_is_formatted(): void
    {
        $this->disks(['disks' => [['mount' => '/data', 'type' => 'ext4', 'total' => 5, 'free' => 5]], 'blank' => [['name' => 'sdb', 'size' => 1000 << 30, 'serial' => 'B']]]);
        $this->agent->shouldReceive('call')->once()->with('storage.prepare', ['name' => 'sdb', 'size' => 1000 << 30, 'serial' => 'B', 'old_data' => false, 'fs' => 'xfs',
            'parts' => [['mount' => '/data2', 'size' => 600 << 30], ['mount' => '/films', 'size' => 0]], 'erase' => false, 'content' => ''])->andReturn(['job_id' => 'aaaaaaaaaaaaaaaa', 'status' => 'running']);

        Livewire::test(StoragePage::class)->call('prepareDisk', 'sdb')->assertDontSee('1. část')
            ->set('mountedActions.0.data.parts', 2)->assertSee('1. část: velikost (GB)')->assertSee('2. část: složka')->assertDontSee('2. část: velikost')
            ->assertSet('mountedActions.0.data.gb1', 500)->assertSet('mountedActions.0.data.mount2', '/data3')
            ->set('mountedActions.0.data.fs', 'xfs')->assertSee('Zmenšit ho nejde')->set('mountedActions.0.data.mount2', '/films')->set('mountedActions.0.data.confirm', 'sdb')
            ->set('mountedActions.0.data.gb1', 1000)->call('callMountedAction')->assertHasErrors()
            ->set('mountedActions.0.data.gb1', 600)->call('callMountedAction')->assertHasNoErrors();
    }

    public function test_a_disk_that_cannot_be_formatted_says_why(): void
    {
        $this->disks(['used' => [$this->diskToGiveUp(['why' => 'raid'])]]);
        Livewire::test(StoragePage::class)->assertSee('Je součástí RAIDu')->assertDontSee('Naformátovat…')->call('prepareDisk', 'sde')->assertSet('mountedActions', []);
    }

    public function test_a_disk_nothing_needs_is_disconnected(): void
    {
        $disk = fn (string $mount, array $more) => $more + ['mount' => $mount, 'type' => 'ext4', 'total' => 400 << 30, 'free' => 300 << 30, 'usable' => true];
        $this->disks(['disks' => [
            $disk('/', ['device' => 'sda1', 'stays' => 'system']), $disk('/backup', ['device' => 'sdb1', 'stays' => 'place', 'stays_by' => 'backups']), $disk('/films', ['device' => 'sdc1']),
        ]]);
        $this->agent->shouldReceive('call')->once()->with('storage.detach', ['mount' => '/films', 'device' => 'sdc1', 'total' => 400 << 30])->andReturn(['job_id' => 'dddddddddddddddd', 'status' => 'running']);

        $page = Livewire::test(StoragePage::class)->assertSee('leží na něm: Zálohy webů')->assertSee('Odpojit…');
        $this->pageAction($page, 'detach', ['disk' => '/backup'])->assertHasErrors();
        Livewire::test(StoragePage::class)->call('detachDisk', '/films')->assertSet('mountedActions.0.data.disk', '/films')->call('callMountedAction')->assertHasNoErrors()->assertSee('Odpojení disku /films');
        $this->assertDatabaseHas('agent_tasks', ['key' => 'storage-detach', 'status' => 'running']);
    }

    public function test_copying_backups_to_a_disk_is_switched_off_there(): void
    {
        $this->disks(['disks' => [['mount' => '/mnt/copies', 'type' => 'ext4', 'total' => 5, 'free' => 5, 'device' => 'sdb1', 'stays' => 'offsite', 'stays_by' => '/mnt/copies/web']]]);
        $this->agent->shouldReceive('call')->with('offsite.get')->andReturn(['configured' => true, 'has_secret' => false,
            'config' => ['enabled' => true, 'type' => 'local', 'prefix' => '', 'path' => '/mnt/copies/web', 'root' => '/mnt/copies', 'keep_days' => 7]]);
        $this->agent->shouldReceive('call')->once()->with('offsite.set', ['enabled' => false, 'type' => 'local', 'prefix' => '', 'keep_days' => 7, 'path' => '/mnt/copies/web'])->andReturn([]);

        $page = Livewire::test(StoragePage::class)->assertSee('kopírují se na něj zálohy (/mnt/copies/web)')->assertSee('Vypnout kopírování…');
        $this->pageAction($page, 'stopCopies')->assertHasNoErrors();
    }

    public function test_a_disk_without_copies_offers_no_switching_off(): void
    {
        $this->disks(['disks' => [['mount' => '/films', 'type' => 'ext4', 'total' => 5, 'free' => 5, 'device' => 'sdb1']]]);
        Livewire::test(StoragePage::class)->assertDontSee('Vypnout kopírování');
    }

    public function test_what_uses_a_disk_is_said(): void
    {
        $this->assertStringContainsString('právě používá: smbd, bash', AgentMessages::cs('disk /films is being used by smbd, bash'));
        $this->assertStringContainsString('používá ho web a.cz', AgentMessages::cs('disk /films is needed (site a.cz)'));
        $this->assertStringContainsString('Má ho otevřený jiný program', AgentMessages::cs('disk sde cannot be formatted (open)'));
        $this->assertStringContainsString('Restartujte server', AgentMessages::cs('the system still sees the old partitions of sdb: restart the server and format the disk again'));
        $this->assertStringContainsString('potřebuje systém', AgentMessages::cs('disk /srv is needed (system)'));
        $this->assertStringContainsString('Je součástí RAIDu', AgentMessages::cs('disk sde cannot be formatted (raid)'));
    }

    private function diskWithFreeParts(): void
    {
        $part = fn (string $name, array $more) => $more + ['name' => $name, 'disk' => 'sdb', 'size' => 500 << 30, 'serial' => 'B', 'content' => "c-$name"];
        $this->disks([
            'disks' => [['mount' => '/data', 'type' => 'ext4', 'total' => 5, 'free' => 5, 'device' => 'sdb1']],
            'found' => [['name' => 'sdb2', 'type' => 'ext4', 'uuid' => 'abcd', 'size' => 500 << 30]],
            'parts' => [$part('sdb2', ['type' => 'ext4', 'label' => 'FILMS', 'before' => 'sdb1']), $part('sdb4', [])],
        ]);
    }

    public function test_one_part_of_a_disk_is_formatted(): void
    {
        $this->diskWithFreeParts();
        $this->agent->shouldReceive('call')->once()->with('storage.format_part', ['name' => 'sdb2', 'size' => 500 << 30, 'serial' => 'B', 'content' => 'c-sdb2', 'fs' => 'exfat', 'mount' => '/data2'])
            ->andReturn(['job_id' => 'aaaaaaaaaaaaaaaa', 'status' => 'running']);

        Livewire::test(StoragePage::class)->assertSee('neznámý obsah')->call('prepareDisk', 'sdb2')->assertSee('Smaže se: sdb2 ext4 „FILMS“')->assertDontSee('Nerozdělovat')
            ->set('mountedActions.0.data.fs', 'exfat')->assertSee('nepůjdou přesunout data serveru')
            ->call('callMountedAction')->assertHasErrors()
            ->set('mountedActions.0.data.fs', 'ntfs')->set('mountedActions.0.data.confirm', 'sdb2')->call('callMountedAction')->assertHasErrors()
            ->set('mountedActions.0.data.fs', 'exfat')->call('callMountedAction')->assertHasNoErrors();
    }

    public function test_one_part_of_a_disk_is_deleted_for_the_one_before_it(): void
    {
        $this->diskWithFreeParts();
        $this->agent->shouldReceive('call')->once()->with('storage.drop_part', ['name' => 'sdb2', 'size' => 500 << 30, 'serial' => 'B', 'content' => 'c-sdb2'])
            ->andReturn(['job_id' => 'eeeeeeeeeeeeeeee', 'status' => 'running']);

        $this->pageAction(Livewire::test(StoragePage::class), 'drop', ['disk' => 'sdb4', 'confirm' => 'sdb4'])->assertHasErrors();
        Livewire::test(StoragePage::class)->call('dropPart', 'sdb2')->assertSee('Zvětšit potom půjde /dev/sdb1')
            ->call('callMountedAction')->assertHasErrors()
            ->set('mountedActions.0.data.confirm', 'sdb2')->call('callMountedAction')->assertHasNoErrors()->assertSee('Mazání části /dev/sdb2');
        $this->assertDatabaseHas('agent_tasks', ['key' => 'storage-drop', 'status' => 'running']);
    }
}

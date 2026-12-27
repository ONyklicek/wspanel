<?php

namespace Tests\Feature;

use App\Livewire\Pages\StoragePage;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
    private function storage(array $backups = []): void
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
            ],
            'others' => [['kind' => 'mariadb', 'path' => '/var/lib/mysql', 'disk' => '/var']],
            'blank' => [['name' => 'sdb', 'size' => 3600 << 30, 'model' => 'WD Red']],
        ]);
    }

    public function test_the_page_shows_the_disks_and_what_is_on_them(): void
    {
        $this->storage();
        $this->get('/storage')->assertOk()->assertSee('Disky a úložiště')->assertSee('Zálohy webů, databází, pošty a serveru, MariaDB')
            ->assertSee('/srv/backups/wspanel-games')->assertSee('/dev/sdb')->assertSee('systémový disk')->assertDontSee('není připojený');
    }

    public function test_backups_move_to_another_disk_in_the_background(): void
    {
        $this->storage();
        $this->agent->shouldReceive('call')->once()->with('storage.move', ['kind' => 'backups', 'disk' => '/srv'])->andReturn(['job_id' => 'aaaaaaaaaaaaaaaa', 'status' => 'running']);

        $this->pageAction(Livewire::test(StoragePage::class), 'move', ['kind' => 'backups', 'disk' => '/srv'])
            ->assertHasNoErrors()->assertSee('Přesun záloh na jiný disk');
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

        foreach ([['backups', '/var'], ['backups', 'default'], ['game_backups', '/srv'], ['mariadb', '/srv']] as [$kind, $disk]) {
            $this->pageAction(Livewire::test(StoragePage::class), 'move', ['kind' => $kind, 'disk' => $disk])->assertHasErrors();
        }
    }

    public function test_a_disk_that_is_gone_is_said(): void
    {
        $this->storage(['folder' => '/srv/backups/wspanel', 'moved' => true, 'connected' => false]);
        $this->get('/storage')->assertOk()->assertSee('Disk se zálohami není připojený');
    }

    public function test_the_refusal_is_explained_in_czech(): void
    {
        $this->storage();
        $this->agent->shouldReceive('call')->with('storage.move', Mockery::any())->andThrow(new AgentException('conflict', 'folder /srv/backups/wspanel is not empty', 'storage.move'));

        $this->pageAction(Livewire::test(StoragePage::class), 'move', ['kind' => 'backups', 'disk' => '/srv'])->assertNotified('není prázdná');
    }

    public function test_only_administrators_see_it(): void
    {
        $this->storage();
        auth()->logout();
        $this->get('/storage')->assertRedirect();
    }
}

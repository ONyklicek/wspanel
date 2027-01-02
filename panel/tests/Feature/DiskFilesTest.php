<?php

namespace Tests\Feature;

use App\Livewire\Pages\StoragePage;
use App\Livewire\Server\DiskFiles;
use App\Models\AgentTask;
use App\Models\Client;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Mockery;
use Mockery\MockInterface;
use Tests\Concerns\RunsWireActions;
use Tests\TestCase;

class DiskFilesTest extends TestCase
{
    use RefreshDatabase;
    use RunsWireActions;

    private MockInterface $agent;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/disk-files-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        config(['agent.artifact_dir' => $this->dir]);
        $this->agent = Mockery::mock(AgentClient::class);
        $this->agent->shouldReceive('call')->andReturn([])->byDefault();
        $this->app->instance(AgentClient::class, $this->agent);
        $this->actingAs(User::factory()->create());
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->dir.'/*') ?: []);
        rmdir($this->dir);
        parent::tearDown();
    }

    private function listing(bool $writable): void
    {
        $this->agent->shouldReceive('call')->with('disk.files', ['disk' => '/mnt/data', 'action' => 'list', 'path' => '.'])->andReturn([
            'writable' => $writable, 'locked' => ['wspanel-data'], 'sites' => ['web' => 'app.example.com'], 'entries' => [
                ['name' => 'filmy', 'type' => 'dir', 'size' => 0, 'mtime' => 1780000000, 'mode' => '0755'],
                ['name' => 'web', 'type' => 'dir', 'size' => 0, 'mtime' => 1780000000, 'mode' => '0755'],
                ['name' => 'wspanel-data', 'type' => 'dir', 'size' => 0, 'mtime' => 1780000000, 'mode' => '0700'],
                ['name' => 'a.txt', 'type' => 'file', 'size' => 2048, 'mtime' => 1780000000, 'mode' => '0644'],
            ]]);
    }

    public function test_a_disk_is_browsed_and_read_only_until_allowed(): void
    {
        $this->listing(false);
        $this->agent->shouldReceive('call')->with('disk.files', ['disk' => '/mnt/data', 'action' => 'list', 'path' => 'filmy'])->andReturn(['entries' => []]);
        $this->agent->shouldReceive('call')->with('disk.files', ['disk' => '/mnt/data', 'action' => 'size', 'path' => 'filmy'])->andReturn(['size' => 5 * 1024 ** 3, 'files' => 3, 'partial' => true]);

        $this->get('/storage-files?disk=/mnt/data')->assertOk()->assertSee('filmy')->assertSee('Připojeno k webu app.example.com');
        $b = Livewire::test(DiskFiles::class, ['disk' => '/mnt/data'])
            ->assertSeeHtml('act-filmy-open')->assertDontSeeHtml('act-wspanel-data-open')->assertDontSeeHtml('act-filmy-delete')->assertDontSee('Nová složka');
        $this->tableAction($b, 'filmy', 'size')->assertSee('víc než 5');
        $b->call('go', 'filmy')->assertSee('Prázdná složka')->call('up')->assertSet('path', '.');

        $this->agent->shouldReceive('call')->once()->with('disk.files_write', ['disk' => '/mnt/data', 'on' => true])->andReturn([]);
        $this->headerTableAction($b, 'writing');
    }

    public function test_files_are_moved_deleted_and_folders_made(): void
    {
        $this->listing(true);
        $b = Livewire::test(DiskFiles::class, ['disk' => '/mnt/data'])->assertSeeHtml('act-filmy-delete')->assertDontSeeHtml('act-wspanel-data-delete');

        $this->agent->shouldReceive('call')->once()->with('disk.files', ['disk' => '/mnt/data', 'action' => 'mkdir', 'path' => 'nova'])->andReturn([]);
        $this->headerTableAction($b, 'newFolder', ['name' => '../x'])->assertHasErrors();
        $this->headerTableAction(Livewire::test(DiskFiles::class, ['disk' => '/mnt/data']), 'newFolder', ['name' => 'nova'])->assertNotified('Složka vytvořena');

        $this->agent->shouldReceive('call')->once()->with('disk.files', ['disk' => '/mnt/data', 'action' => 'rename', 'path' => 'a.txt', 'to' => 'filmy/a.txt'])->andReturn([]);
        $this->tableAction(Livewire::test(DiskFiles::class, ['disk' => '/mnt/data']), 'a.txt', 'move', ['to' => 'filmy/a.txt'])->assertNotified('Přesunuto');

        $this->agent->shouldReceive('call')->once()->with('disk.file_delete', ['disk' => '/mnt/data', 'path' => 'filmy'])->andReturn(['job_id' => 'j1']);
        $this->tableAction(Livewire::test(DiskFiles::class, ['disk' => '/mnt/data']), 'filmy', 'delete');
        $this->assertSame('Mazání /mnt/data/filmy', AgentTask::query()->sole()->title);
    }

    public function test_a_file_is_uploaded_and_downloaded(): void
    {
        $this->listing(true);
        $this->agent->shouldReceive('call')->once()->with('disk.files', Mockery::on(fn ($p) => $p['action'] === 'upload' && $p['path'] === 'b.txt' && preg_match('/^up-[0-9a-f]{32}$/', $p['upload']) === 1 && $p['replace'] === false))->andReturn([]);
        $this->headerTableAction(Livewire::test(DiskFiles::class, ['disk' => '/mnt/data']), 'upload', ['files' => [UploadedFile::fake()->createWithContent('b.txt', 'x')]])->assertNotified('Nahráno');
        $this->assertSame([], glob($this->dir.'/up-*'));

        $name = 'dl-'.str_repeat('a', 32);
        file_put_contents($this->dir.'/'.$name, 'obsah');
        $this->agent->shouldReceive('call')->with('disk.files', ['disk' => '/mnt/data', 'action' => 'download', 'path' => 'a.txt'])->andReturn(['download' => $name]);
        $this->get(route('disk-files.download', ['disk' => '/mnt/data', 'path' => 'a.txt']))->assertOk()->assertDownload('a.txt');
    }

    public function test_only_an_administrator_gets_there(): void
    {
        $client = Client::create(['name' => 'Firma']);
        $this->actingAs(User::factory()->create(['role' => 'client', 'client_id' => $client->id]));
        $this->agent->shouldNotReceive('call')->with('disk.files', Mockery::any());

        $this->get('/storage-files?disk=/mnt/data')->assertForbidden();
        $this->get(route('disk-files.download', ['disk' => '/mnt/data', 'path' => 'a.txt']))->assertForbidden();
        Livewire::test(DiskFiles::class, ['disk' => '/mnt/data'])->assertForbidden();
    }

    public function test_only_data_disks_offer_their_files(): void
    {
        $this->agent->shouldReceive('call')->with('storage.status')->andReturn(['disks' => [
            ['mount' => '/', 'type' => 'ext4', 'total' => 5, 'free' => 5, 'device' => 'sda1'], ['mount' => '/mnt/data', 'type' => 'ext4', 'total' => 5, 'free' => 5, 'device' => 'sdb1']]]);
        $this->agent->shouldReceive('call')->with('disk.browse')->andReturn(['disks' => [['mount' => '/mnt/data', 'free' => 5]]]);

        Livewire::test(StoragePage::class)->assertSeeHtml('storage-files?disk=%2Fmnt%2Fdata')->assertDontSeeHtml('storage-files?disk=%2F"');
    }

    public function test_a_file_name_is_never_run_as_a_script(): void
    {
        $name = "x');alert(1);('";
        $this->agent->shouldReceive('call')->with('disk.files', ['disk' => '/mnt/data', 'action' => 'list', 'path' => '.'])
            ->andReturn(['writable' => true, 'entries' => [['name' => $name, 'type' => 'dir', 'size' => 0, 'mtime' => 1780000000, 'mode' => '0755']]]);

        $b = Livewire::test(DiskFiles::class, ['disk' => '/mnt/data'])->assertSee($name);
        $this->assertDoesNotMatchRegularExpression('/(wire:|x-|@)[\w:.\-]*="[^"]*alert\(1\)/', $b->html());
    }

    public function test_a_refusal_of_the_agent_is_told(): void
    {
        $this->agent->shouldReceive('call')->with('disk.files', Mockery::any())->andThrow(new AgentException('forbidden', 'folder wspanel-data holds data of WSPanel: it cannot be opened or changed here', 'disk.files'));

        Livewire::test(DiskFiles::class, ['disk' => '/mnt/data'])->assertSee('má data WSPanel');
    }
}

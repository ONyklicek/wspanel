<?php

namespace Tests\Feature;

use App\Enums\DeviceAbility;
use App\Models\AgentTask;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Mobile\P256;
use App\Support\Features;
use App\Support\RunningTasks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use Mockery;
use Mockery\MockInterface;
use Tests\Concerns\SignsAsPhone;
use Tests\TestCase;

/** The mobile API's mirror (whose copy a server is, who serves) and disks. */
class MobileMirrorStorageTest extends TestCase
{
    use RefreshDatabase;
    use SignsAsPhone;

    private const JOB = ['job_id' => 'abcdef0123456789', 'status' => 'running'];

    private MockInterface $agent;

    private string $phoneId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agent = Mockery::mock(AgentClient::class);
        $this->agent->shouldReceive('call')->andReturn([])->byDefault();
        $this->app->instance(AgentClient::class, $this->agent);
        Features::setMobile(true);
        $this->as(User::factory()->create());
    }

    private function as(User $user, DeviceAbility $ability = DeviceAbility::Manage): void
    {
        $this->key = P256::generate();
        $this->faceId = P256::generate();
        $this->phoneId = $this->device($user, $ability)->id;
    }

    /** @param  array<string, mixed>|null  $body */
    private function send(string $method, string $path, ?array $body = null, bool $confirm = true): TestResponse
    {
        RunningTasks::forget(); // each request is a process of its own

        return $this->phone($method, '/api/app/v1'.$path, ['device' => $this->phoneId, 'confirm' => $confirm] + ($body === null ? [] : ['body' => json_encode($body)]));
    }

    /** @param  array<string, mixed>  $extra */
    private function mirror(string $role, array $extra = []): void
    {
        Cache::forget('mirror.status');
        $this->agent->shouldReceive('call')->with('mirror.status')->andReturn(array_replace_recursive([
            'role' => $role, 'node_id' => 'node-aaaaaaaaaaaa', 'name' => 'srv1', 'since' => '2026-12-29T10:00:00Z', 'version' => '1.32.3', 'auto_failover' => true, 'failover_after' => 60,
            'peer' => $role === '' ? null : ['node_id' => 'node-bbbbbbbbbbbb', 'name' => 'srv2'],
            'status' => ['peer_up' => true, 'peer_seen' => '0001-01-01T00:00:00Z', 'layers' => [], 'events' => [],
                'peer' => ['role' => $role === 'standby' ? 'primary' : 'standby', 'version' => '1.32.3', 'panel_url' => 'https://panel2.example.com']],
        ], $extra))->byDefault();
    }

    /** @param  array<string, mixed>  $params */
    private function expects(string $op, array $params = []): void
    {
        $this->agent->shouldReceive('call')->once()->with(...($params === [] ? [$op] : [$op, $params]))->andReturn(self::JOB);
    }

    public function test_the_session_says_whose_mirror_the_server_is(): void
    {
        $this->mirror('standby');
        $this->send('GET', '/session')->assertOk()->assertJsonPath('data.server.mirror', ['role' => 'standby', 'node_id' => 'node-aaaaaaaaaaaa', 'name' => 'srv1',
            'peer' => ['node_id' => 'node-bbbbbbbbbbbb', 'name' => 'srv2', 'panel_url' => 'https://panel2.example.com', 'up' => true]]);
        $this->assertSame(['mirror', 'storage'], array_values(array_intersect($this->send('GET', '/session')->json('data.features'), ['mirror', 'storage'])));

        $this->mirror('');
        $this->send('GET', '/session')->assertJsonPath('data.server.mirror', ['role' => 'none', 'node_id' => null, 'name' => null, 'peer' => null]);

        // An address that is not https never becomes a link.
        $this->mirror('primary', ['status' => ['peer' => ['panel_url' => 'javascript:alert(1)']]]);
        $this->send('GET', '/session')->assertJsonPath('data.server.mirror.peer.panel_url', null);
    }

    public function test_a_silent_agent_is_not_a_server_outside_a_mirror(): void
    {
        $this->agent->shouldReceive('call')->with('mirror.status')->andThrow(new AgentException('unavailable', 'down', 'agent'));
        $this->send('GET', '/session')->assertOk()->assertJsonPath('data.server.mirror.role', 'unknown');
    }

    public function test_a_client_learns_nothing_of_the_mirror_and_the_disks(): void
    {
        $this->mirror('standby');
        $this->as(User::factory()->forClient()->create());
        $session = $this->send('GET', '/session')->assertOk()->assertJsonPath('data.server.mirror', null);
        $this->assertSame([], array_intersect($session->json('data.features'), ['mirror', 'storage']));
        $this->send('GET', '/server/mirror')->assertForbidden();
        $this->send('GET', '/server/storage')->assertForbidden();
    }

    public function test_a_change_of_role_needs_management_and_a_confirmation(): void
    {
        foreach (['/server/mirror/switchover', '/server/mirror/promote', '/server/mirror/rejoin', '/server/mirror/unfence', '/server/storage/move', '/server/storage/grow', '/server/storage/attach', '/server/storage/prepare'] as $path) {
            $this->send('POST', $path, [], confirm: false)->assertStatus(428);
        }
        $this->as(User::factory()->create(), DeviceAbility::Operate);
        $this->send('POST', '/server/mirror/switchover')->assertForbidden()->assertJsonPath('error', 'ability_required');
    }

    public function test_the_primary_hands_over_once_its_standby_is_ready(): void
    {
        $this->mirror('primary', ['status' => ['peer' => ['readiness' => ['ready' => false, 'blocks' => [['code' => 'seed', 'engine' => 'mariadb']]]]]]);
        $this->send('GET', '/server/mirror')->assertOk()->assertJsonPath('data.actions', [])->assertJsonPath('data.switch', ['ready' => false, 'waits_for' => ['MariaDB čeká na naplnění z primáru.']])
            ->assertJsonPath('data.peer.role', 'standby')->assertJsonPath('data.peer.seen_at', null)->assertJsonPath('data.running', false);
        $this->send('POST', '/server/mirror/switchover')->assertConflict()->assertJsonPath('message', 'Teď to na tomto serveru nejde. MariaDB čeká na naplnění z primáru.');

        $this->mirror('primary', ['status' => ['peer' => ['readiness' => ['ready' => true]]]]);
        $this->send('GET', '/server/mirror')->assertJsonPath('data.actions', ['switchover']);
        $this->expects('mirror.switchover');
        $this->send('POST', '/server/mirror/switchover')->assertStatus(202)->assertJsonPath('data.task.op', 'mirror.switchover');

        // One change of role at a time.
        $this->send('GET', '/server/mirror')->assertJsonPath('data.running', true);
        $this->send('POST', '/server/mirror/switchover')->assertConflict();
    }

    public function test_a_standby_takes_over_only_despite_what_was_agreed_to(): void
    {
        $this->mirror('standby', ['unseeded' => ['mariadb'], 'status' => ['peer_up' => false, 'peer_error' => 'timeout', 'probes' => ['443' => true]]]);
        $answer = $this->send('GET', '/server/mirror')->assertOk()->assertJsonPath('data.actions', ['sync', 'promote'])->assertJsonPath('data.sync.state', 'failed');
        $this->assertSame(['allow_unseeded', 'allow_primary_up'], array_column($answer->json('data.overrides'), 'key'));

        $this->send('POST', '/server/mirror/promote', ['node_id' => 'node-bbbbbbbbbbbb'])->assertUnprocessable()->assertJsonValidationErrors('node_id');
        $this->send('POST', '/server/mirror/promote', ['node_id' => 'node-aaaaaaaaaaaa', 'allow_unseeded' => true])->assertUnprocessable()->assertJsonValidationErrors('allow_primary_up');
        $this->expects('mirror.promote', ['confirm' => 'node-aaaaaaaaaaaa', 'allow_unseeded' => true, 'allow_primary_up' => true]);
        $this->send('POST', '/server/mirror/promote', ['node_id' => 'node-aaaaaaaaaaaa', 'allow_unseeded' => true, 'allow_primary_up' => true])->assertStatus(202)->assertJsonPath('data.task.status', 'running');
    }

    public function test_the_copy_is_refreshed_and_a_fenced_server_comes_back(): void
    {
        $this->mirror('standby');
        $this->expects('mirror.sync_now');
        $this->as(User::factory()->create(), DeviceAbility::Operate);
        $this->send('POST', '/server/mirror/sync', confirm: false)->assertNoContent();

        $this->as(User::factory()->create());
        $this->mirror('fenced', ['fenced' => 'replaced']);
        $this->send('GET', '/server/mirror')->assertJsonPath('data.actions', ['rejoin', 'unfence'])->assertJsonPath('data.fenced', 'druhý server převzal provoz')->assertJsonPath('data.rejoining', false);
        $this->send('POST', '/server/mirror/sync')->assertConflict();
        $this->expects('mirror.unfence');
        $this->send('POST', '/server/mirror/unfence')->assertNoContent();
        $this->expects('mirror.rejoin');
        $this->send('POST', '/server/mirror/rejoin')->assertStatus(202)->assertJsonPath('data.task.op', 'mirror');
    }

    private function storage(): void
    {
        $gb = 1 << 30;
        $this->agent->shouldReceive('call')->with('storage.status')->andReturn([
            'disks' => [
                ['mount' => '/', 'type' => 'ext4', 'total' => 40 * $gb, 'free' => 2 * $gb, 'usable' => false, 'why' => 'system', 'grow' => ['kind' => 'lvm', 'device' => 'vg/root', 'by' => 20 * $gb]],
                ['mount' => '/data', 'type' => 'ext4', 'total' => 400 * $gb, 'free' => 300 * $gb, 'usable' => true, 'grow' => ['kind' => 'partition', 'device' => 'sdb1', 'by' => 5 * $gb, 'blocked' => 'swap', 'behind' => 'sdb2']],
            ],
            'places' => [
                ['kind' => 'backups', 'path' => '/var/backups/wspanel', 'folder' => '/var/backups/wspanel', 'disk' => '/', 'moved' => false, 'connected' => true, 'movable' => true, 'size' => 5 * $gb],
                ['kind' => 'mariadb', 'path' => '/var/lib/mysql', 'folder' => '/var/lib/mysql', 'disk' => '/', 'moved' => false, 'connected' => true, 'movable' => true, 'service' => true, 'counted' => false, 'size' => 3 * $gb],
            ],
            'others' => [['kind' => 'logs', 'path' => '/var/log', 'disk' => '/']],
            'blank' => [['name' => 'sdc', 'size' => 3600 * $gb, 'model' => 'WD Red', 'serial' => 'WD_1']],
            'found' => [['name' => 'sdd1', 'type' => 'ext4', 'label' => 'BACKUP', 'uuid' => '3a771bad', 'size' => 100 * $gb], ['name' => 'sde', 'type' => 'crypto_LUKS', 'uuid' => 'lu-ks', 'size' => $gb, 'why' => 'encrypted']],
        ])->byDefault();
    }

    public function test_the_disks_and_what_to_do_about_them(): void
    {
        $this->storage();
        $data = $this->send('GET', '/server/storage')->assertOk()->json('data');
        $this->assertSame(['possible' => true, 'by' => 20 << 30, 'partial' => true], array_diff_key($data['disks'][0]['grow'], ['detail' => 1]));
        $this->assertFalse($data['disks'][1]['grow']['possible']);
        $this->assertSame('systémový disk', $data['disks'][0]['why']);
        $this->assertSame(['/data'], array_column($data['places'][0]['targets'], 'disk'));
        $this->assertNull($data['places'][0]['outage']);
        $this->assertStringContainsString('Databáze se na konci přesunu zastaví', $data['places'][1]['outage']);
        $this->assertFalse($data['places'][1]['size_complete']);
        $this->assertSame([true, false], array_column($data['found'], 'attachable'));
        $this->assertSame(['do' => 'grow', 'mount' => '/'], $data['advice'][0]['action']);
        $this->assertSame(['/data2', []], [$data['free_mount'], $data['running']]);
    }

    public function test_data_moves_and_a_disk_grows_in_the_background(): void
    {
        $this->storage();
        $this->send('POST', '/server/storage/move', ['kind' => 'backups', 'disk' => '/'])->assertUnprocessable()->assertJsonValidationErrors('disk');
        $this->expects('storage.move', ['kind' => 'backups', 'disk' => '/data']);
        $this->send('POST', '/server/storage/move', ['kind' => 'backups', 'disk' => '/data'])->assertStatus(202)->assertJsonPath('data.task.op', 'storage.move');
        $this->send('POST', '/server/storage/move', ['kind' => 'mariadb', 'disk' => '/data'])->assertConflict();
        $this->send('GET', '/server/storage')->assertJsonPath('data.running', ['move']);
        // The panel's own page follows the same job.
        $this->assertSame('storage-move', AgentTask::query()->sole()->key);

        $this->send('POST', '/server/storage/grow', ['mount' => '/data'])->assertUnprocessable()->assertJsonValidationErrors('mount');
        $this->expects('storage.grow', ['mount' => '/', 'device' => 'vg/root', 'by' => 4 << 30]);
        $this->send('POST', '/server/storage/grow', ['mount' => '/', 'by' => 4 << 30])->assertStatus(202);
    }

    public function test_only_the_disk_that_was_seen_is_formatted_or_connected(): void
    {
        $this->storage();
        $disk = ['name' => 'sdc', 'size' => 3600 << 30, 'serial' => 'WD_1', 'mount' => '/data2', 'confirm' => 'sdc'];
        $this->send('POST', '/server/storage/prepare', ['confirm' => 'sdb'] + $disk)->assertUnprocessable()->assertJsonValidationErrors('confirm');
        $this->send('POST', '/server/storage/prepare', ['mount' => '/data/../etc'] + $disk)->assertUnprocessable()->assertJsonValidationErrors('mount');
        foreach ([['serial' => 'WD_2'], ['serial' => null], ['size' => 1], ['name' => 'sdd1', 'confirm' => 'sdd1']] as $other) {
            $this->send('POST', '/server/storage/prepare', $other + $disk)->assertConflict();
        }
        $this->agent->shouldNotHaveReceived('call', ['storage.prepare', Mockery::any()]);
        $this->expects('storage.prepare', ['name' => 'sdc', 'size' => 3600 << 30, 'serial' => 'WD_1', 'mount' => '/data2', 'old_data' => false]);
        $this->send('POST', '/server/storage/prepare', $disk)->assertStatus(202);

        $this->send('POST', '/server/storage/attach', ['name' => 'sde', 'uuid' => 'lu-ks', 'mount' => '/data3'])->assertConflict();
        $this->send('POST', '/server/storage/attach', ['name' => 'sdd1', 'uuid' => 'other', 'mount' => '/data3'])->assertConflict();
        $this->expects('storage.attach', ['name' => 'sdd1', 'uuid' => '3a771bad', 'size' => 100 << 30, 'mount' => '/data3']);
        $this->send('POST', '/server/storage/attach', ['name' => 'sdd1', 'uuid' => '3a771bad', 'mount' => '/data3'])->assertStatus(202);
    }

    public function test_the_disks_are_asked_for_their_size_again(): void
    {
        $this->agent->shouldReceive('call')->once()->with('storage.rescan')->andReturn(['grown' => ['sda']]);
        $this->as(User::factory()->create(), DeviceAbility::Operate);
        $this->send('POST', '/server/storage/rescan', confirm: false)->assertOk()->assertJsonPath('data.grown', ['sda']);
    }
}

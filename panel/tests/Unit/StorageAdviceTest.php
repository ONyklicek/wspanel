<?php

namespace Tests\Unit;

use App\Services\Storage\StorageAdvice;
use PHPUnit\Framework\TestCase;

class StorageAdviceTest extends TestCase
{
    /** @return array<string, mixed> sizes in GB */
    private function disk(string $mount, float $total, float $free, bool $usable = true, bool $spinning = false): array
    {
        return ['mount' => $mount, 'total' => (int) ($total * (1 << 30)), 'free' => (int) ($free * (1 << 30)), 'usable' => $usable, 'spinning' => $spinning];
    }

    /** @return array<string, mixed> */
    private function place(string $kind, string $disk, float $size, bool $movable = true, bool $connected = true): array
    {
        return ['kind' => $kind, 'disk' => $disk, 'size' => (int) ($size * (1 << 30)), 'movable' => $movable, 'connected' => $connected, 'service' => ! str_contains($kind, 'backups')];
    }

    /**
     * @param  list<array<string, mixed>>  $disks
     * @param  list<array<string, mixed>>  $places
     * @param  array<string, int>  $soon
     * @return list<string> "mount level reason kind>to"
     */
    private function advice(array $disks, array $places, array $soon = [], array $blank = []): array
    {
        return array_map(fn (array $a) => "{$a['mount']} {$a['level']} {$a['reason']} ".($a['kind'] !== null ? "{$a['kind']}>{$a['to']}" : ($a['blank'] ?? '-')),
            StorageAdvice::for(['disks' => $disks, 'places' => $places, 'blank' => $blank], $soon));
    }

    public function test_a_small_var_next_to_an_empty_disk(): void
    {
        $var = $this->disk('/var', 20, 13, false);
        $db = [$this->place('mariadb', '/var', 3), $this->place('mail', '/var', 0.1)];
        $this->assertSame(['/var info small mariadb>/srv'], $this->advice([$var, $this->disk('/srv', 400, 300)], $db));
        $this->assertSame([], $this->advice([$var, $this->disk('/srv', 400, 300)], []), 'nothing of ours is there');
        $this->assertSame([], $this->advice([$var, $this->disk('/srv', 40, 20)], $db), 'little is gained');
        $this->assertSame([], $this->advice([$var, $this->disk('/mnt/usb', 400, 300)], $db), "somebody's disk");
        $this->assertSame([], $this->advice([$var, $this->disk('/srv', 400, 300, false)], $db), 'cannot take data');
        $this->assertSame([], $this->advice([$this->disk('/', 200, 120, false), $this->disk('/srv', 900, 800)], [$this->place('mariadb', '/', 3)]), 'a large disk is left alone');
        $this->assertSame([], $this->advice([$var], $db), 'one disk only');
    }

    public function test_a_full_disk_first_gets_what_stops_nothing(): void
    {
        $var = $this->disk('/var', 20, 2, false);
        $srv = $this->disk('/srv', 400, 300);
        $this->assertSame(['/var warning full backups>/srv'], $this->advice([$var, $srv], [$this->place('mariadb', '/var', 7), $this->place('backups', '/var', 5)]));
        $this->assertSame(['/var warning full mariadb>/srv'], $this->advice([$var, $srv], [$this->place('mariadb', '/var', 7), $this->place('backups', '/var', 1)]), 'the backups would not be enough');
        $this->assertSame(['/var danger full mariadb>/srv'], $this->advice([$this->disk('/var', 20, 0.5, false), $srv], [$this->place('mariadb', '/var', 7)]));
    }

    public function test_a_disk_that_fills_soon(): void
    {
        $disks = [$this->disk('/', 300, 100, false), $this->disk('/srv', 400, 300)];
        $places = [$this->place('mongodb', '/', 30)];
        $this->assertSame(['/ warning soon mongodb>/srv'], $this->advice($disks, $places, ['/' => 9]));
        $this->assertSame(['/ danger soon mongodb>/srv'], $this->advice($disks, $places, ['/' => 2]));
        $this->assertSame(['/ warning soon -', '/srv warning soon -'], $this->advice($disks, $places, ['/' => 9, '/srv' => 5]), 'not onto a disk that fills too');
    }

    public function test_databases_do_not_go_from_an_ssd_to_a_hard_drive(): void
    {
        $srv = $this->disk('/srv', 4000, 3000, true, true);
        $places = [$this->place('postgresql', '/var', 6), $this->place('mail', '/var', 2)];
        $this->assertSame(['/var warning full mail>/srv'], $this->advice([$this->disk('/var', 20, 2, false), $srv], $places));
        $this->assertSame(['/var warning full postgresql>/srv'], $this->advice([$this->disk('/var', 20, 2, false, true), $srv], $places), 'both are hard drives');
    }

    public function test_nothing_to_move(): void
    {
        $var = $this->disk('/var', 20, 2, false);
        $this->assertSame(['/var warning full -'], $this->advice([$var], [$this->place('mariadb', '/var', 7)]));
        $this->assertSame(['/var warning full sdb'], $this->advice([$var], [$this->place('mariadb', '/var', 7)], [], [['name' => 'sdb', 'size' => 1]]));
        $this->assertSame(['/var warning full -'], $this->advice([$var, $this->disk('/srv', 10, 6)], [$this->place('mariadb', '/var', 7)]), 'it does not fit');
        foreach ([$this->place('mariadb', '/var', 7, false), $this->place('mariadb', '/var', 7, true, false)] as $p) {
            $this->assertSame(['/var warning full -'], $this->advice([$var, $this->disk('/srv', 400, 300)], [$p]));
        }
    }

    public function test_a_disk_with_unused_room_is_enlarged_first(): void
    {
        $grow = fn (int $gb, array $more = []) => ['grow' => $more + ['kind' => 'partition', 'device' => 'sda1', 'by' => $gb << 30]] + $this->disk('/', 20, 2, false);
        $status = fn (array $root) => ['disks' => [$root, $this->disk('/srv', 400, 300)], 'places' => [$this->place('mariadb', '/', 7)], 'blank' => [['name' => 'sdb']]];

        [$a] = StorageAdvice::for($status($grow(30)), []);
        $this->assertSame([30 << 30, null, null], [$a['grow'], $a['kind'], $a['blank']]);
        foreach ([$grow(1), $grow(30, ['blocked' => 'swap'])] as $root) {
            [$a] = StorageAdvice::for($status($root), []);
            $this->assertSame([null, 'mariadb'], [$a['grow'], $a['kind']], 'it would not help');
        }
    }
}

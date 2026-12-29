<?php

namespace Tests\Feature;

use App\Services\Notify\Alerts;
use App\Services\Storage\DiskForecast;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DiskForecastTest extends TestCase
{
    use RefreshDatabase;

    private const GB = 1 << 30;

    /** @param  list<int|float>  $gb  used, one for each day, the last is yesterday */
    private function history(array $gb, string $mount = '/var'): void
    {
        foreach ($gb as $i => $used) {
            DB::table('disk_usages')->insert(['day' => now()->subDays(count($gb) - $i)->toDateString(), 'mount' => $mount, 'used' => (int) ($used * self::GB)]);
        }
    }

    private function days(int $freeGb): ?int
    {
        return app(DiskForecast::class)->daysLeft('/var', $freeGb * self::GB);
    }

    public function test_steady_growth_says_when_the_disk_is_full(): void
    {
        $this->history(range(20, 33));
        $this->assertSame(10, $this->days(10));
        $this->assertNull($this->days(400), 'over a year away');
    }

    public function test_a_week_of_days_is_needed(): void
    {
        $this->history(range(20, 25));
        $this->assertNull($this->days(3));
        $this->assertFalse(app(DiskForecast::class)->ready());
        $this->history([19], '/srv');
        DB::table('disk_usages')->insert(['day' => now()->subDays(7)->toDateString(), 'mount' => '/var', 'used' => 19 * self::GB]);
        $this->assertSame(3, $this->days(3));
        $this->assertTrue(app(DiskForecast::class)->ready());
    }

    public function test_what_is_not_growth_is_not_taken_for_it(): void
    {
        $cases = [
            'one big upload' => [20, 20, 20, 20, 20, 20, 20, 30, 30, 30, 30, 30, 30, 30],
            'an upload over two days' => [20, 20, 20, 20, 20, 25, 30, 30, 30, 30, 30, 30, 30, 30],
            'cleaned every week' => [20, 21, 22, 23, 24, 25, 26, 20, 21, 22, 23, 24, 25, 26],
            'data moved away' => [30, 30, 30, 30, 30, 30, 30, 10, 10, 10, 10, 10, 10, 10],
            'nothing changes' => array_fill(0, 14, 20),
        ];
        foreach ($cases as $what => $gb) {
            DB::table('disk_usages')->delete();
            $this->history($gb);
            // A slow residue is fine, an alarm is not.
            $this->assertTrue(($d = $this->days(5)) === null || $d > DiskForecast::CALM, "{$what}: {$d}");
        }
    }

    public function test_growth_on_working_days_and_missing_days(): void
    {
        $this->history([20, 21, 22, 23, 24, 25, 25, 25, 26, 27, 28, 29, 30, 30]);
        $this->assertEqualsWithDelta(10, $this->days(8), 3);

        DB::table('disk_usages')->delete();
        $this->history(range(20, 33));
        DB::table('disk_usages')->whereIn('day', [now()->subDays(5)->toDateString(), now()->subDays(6)->toDateString()])->delete();
        $this->assertSame(10, $this->days(10));
    }

    public function test_a_day_counts_by_its_most_and_old_days_go(): void
    {
        $this->history([1]);
        DB::table('disk_usages')->insert(['day' => now()->subDays(40)->toDateString(), 'mount' => '/var', 'used' => 1]);
        $forecast = app(DiskForecast::class);
        foreach ([5, 9, 6] as $gb) {
            Cache::flush();
            $forecast->record([['mount' => '/var', 'total' => 20 * self::GB, 'used' => $gb * self::GB, 'free' => 1], ['mount' => '/none', 'total' => 0, 'used' => 0, 'free' => 0]]);
        }
        $this->assertSame([1 * self::GB, 9 * self::GB], DB::table('disk_usages')->orderBy('day')->pluck('used')->map(fn ($u) => (int) $u)->all());
    }

    public function test_a_warning_does_not_come_and_go(): void
    {
        $this->history(range(20, 33));
        $soon = fn (int $free) => app(DiskForecast::class)->soon([['mount' => '/var', 'total' => 60 * self::GB, 'free' => $free * self::GB]]);
        $this->assertSame([], $soon(16));
        $this->assertSame(['/var' => 14], $soon(14));
        $this->assertSame(['/var' => 16], $soon(16));
        $this->assertSame([], $soon(22));
        $this->assertSame([], $soon(16));
    }

    public function test_the_days_are_said_in_czech(): void
    {
        $this->assertSame('Disk /var se zaplní do jednoho dne', Alerts::fullIn('/var', 0));
        $this->assertSame('Disk /var se zaplní asi za 1 den', Alerts::fullIn('/var', 1));
        $this->assertSame('Disk /var se zaplní asi za 3 dny', Alerts::fullIn('/var', 3));
        $this->assertSame('Disk /var se zaplní asi za 9 dní', Alerts::fullIn('/var', 9));
    }
}

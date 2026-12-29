<?php

namespace App\Services\Storage;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * When a disk will be full at the pace of the last two weeks. Each day counts
 * by the most the disk held, so backups that come and go within a day are not
 * growth.
 */
class DiskForecast
{
    /** Days the pace is taken from, and how many have to be known. */
    public const WINDOW = 14;

    public const MIN_DAYS = 7;

    /** Fewer days left than this are worth a warning, or an urgent one. */
    public const WARN = 14;

    public const URGENT = 3;

    /** A warning ends above this many days, so that it does not come and go. */
    public const CALM = 21;

    /** Further than this it says nothing. */
    public const HORIZON = 365;

    /** @param  list<array<string, mixed>>  $filesystems  the agent's sys.metrics */
    public function record(array $filesystems): void
    {
        $day = now()->toDateString();
        foreach ($filesystems as $f) {
            if (($f['total'] ?? 0) <= 0 || ! Cache::add('disk.usage.'.md5($f['mount']), true, 900)) {
                continue;
            }
            DB::table('disk_usages')->insertOrIgnore(['day' => $day, 'mount' => $f['mount'], 'used' => 0]);
            DB::table('disk_usages')->where('day', $day)->where('mount', $f['mount'])->where('used', '<', (int) $f['used'])->update(['used' => (int) $f['used']]);
        }
        DB::table('disk_usages')->where('day', '<', now()->subDays(self::WINDOW * 2)->toDateString())->delete();
    }

    /** Days until the disk is full, null = not known, or not in sight. */
    public function daysLeft(string $mount, int $free): ?int
    {
        $pace = $this->pace($mount);
        if ($pace <= 0 || $free / $pace > self::HORIZON) {
            return null;
        }

        return (int) floor(max(0, $free) / $pace);
    }

    /**
     * The disks that will be full soon.
     *
     * @param  list<array<string, mixed>>  $filesystems
     * @return array<string, int> mount => days left
     */
    public function soon(array $filesystems): array
    {
        $out = [];
        foreach ($filesystems as $f) {
            $days = ($f['total'] ?? 0) > 0 ? $this->daysLeft($f['mount'], (int) $f['free']) : null;
            $key = 'disk.forecast.warned.'.md5($f['mount']);
            if ($days === null || $days > (Cache::has($key) ? self::CALM : self::WARN)) {
                Cache::forget($key);

                continue;
            }
            Cache::put($key, true, now()->addDays(2));
            $out[$f['mount']] = $days;
        }

        return $out;
    }

    /** Enough days are measured to say something. */
    public function ready(): bool
    {
        return DB::table('disk_usages')->where('day', '<', now()->toDateString())->distinct()->count('day') >= self::MIN_DAYS;
    }

    /** Bytes a day, 0 = it does not grow, or is not known yet. */
    public function pace(string $mount): float
    {
        // Today is not over: its most is not known.
        $days = DB::table('disk_usages')->where('mount', $mount)->where('day', '<', now()->toDateString())
            ->where('day', '>=', now()->subDays(self::WINDOW)->toDateString())->orderBy('day')->pluck('used', 'day');

        return self::growth($days->mapWithKeys(fn ($used, string $day) => [intdiv((int) strtotime($day.' 12:00:00 UTC'), 86400) => (int) $used])->all());
    }

    /**
     * The lowest of three views of the growth: the median pace between any two
     * days, the average day without the extreme ones (one big upload or move
     * is not growth), and the most of the last week against the most before it
     * (nor is what fills and empties every week).
     *
     * @param  array<int, int>  $used  day number => bytes, by day
     */
    public static function growth(array $used): float
    {
        if (count($used) < self::MIN_DAYS) {
            return 0;
        }
        $days = array_keys($used);
        $between = $steps = [];
        foreach ($days as $i => $a) {
            foreach (array_slice($days, $i + 1) as $n => $b) {
                $pace = ($used[$b] - $used[$a]) / ($b - $a);
                $between[] = $pace;
                if ($n === 0) {
                    $steps[] = $pace;
                }
            }
        }
        sort($steps);
        $cut = max(1, intdiv(count($steps), 5));
        $steps = array_slice($steps, $cut, count($steps) - 2 * $cut);

        $views = [collect($between)->median(), array_sum($steps) / count($steps)];

        $last = end($days);
        $week = array_filter($used, fn (int $day) => $day > $last - 7, ARRAY_FILTER_USE_KEY);
        $before = array_diff_key($used, $week);
        if ($before !== []) {
            $views[] = (max($week) - max($before)) / ($last - array_key_last($before));
        }

        return max(0, min($views));
    }
}

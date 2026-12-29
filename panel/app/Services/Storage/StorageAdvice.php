<?php

namespace App\Services\Storage;

use App\Actions\Server\ManageStorage;

/**
 * What to do about a disk that is running out of room, or that is small while
 * another one is empty: one step for each disk, the next one once it is done.
 */
class StorageAdvice
{
    /** The same as the installer's: a disk this large is left alone, and the least that is gained. */
    public const SMALL = 100 << 30;

    public const WORTHWHILE = 10 << 30;

    /** Less than this does not help. */
    public const LEAST = 256 << 20;

    /** From here a disk is running out of room (%). */
    public const FULL = 85;

    /** Databases on a hard drive would be slow. */
    private const DATABASES = ['mariadb', 'postgresql', 'mongodb', 'db_instances'];

    /**
     * @param  array<string, mixed>  $status  the agent's storage.status
     * @param  array<string, int>  $soon  mount => days until it is full
     * @return list<array{mount: string, level: string, reason: string, days: int|null, free: int, kind: string|null, to: string|null, to_free: int, blank: string|null, grow: int|null}>
     */
    public static function for(array $status, array $soon): array
    {
        $out = [];
        $disks = collect($status['disks'] ?? [])->filter(fn (array $d) => ($d['total'] ?? 0) > 0);
        foreach ($disks as $d) {
            $full = self::percent($d) >= self::FULL;
            $days = $soon[$d['mount']] ?? null;
            $low = $full || $days !== null;
            $move = self::move($status, $d, $disks->reject(fn (array $t) => isset($soon[$t['mount']]))->all(), $low);
            if (! $low && $move === null) {
                continue;
            }
            // Growing the disk stops nothing and moves nothing, but it has to help.
            $grow = ManageStorage::growth($d)['by'] ?? 0;
            $grow = $grow >= $d['total'] / 10 ? $grow : null;
            $move = $grow === null ? $move : null;
            $out[] = [
                'mount' => $d['mount'],
                'level' => ! $low ? 'info' : (self::percent($d) >= 95 || ($days !== null && $days < DiskForecast::URGENT) ? 'danger' : 'warning'),
                'reason' => $full ? 'full' : ($low ? 'soon' : 'small'),
                'days' => $days,
                'free' => (int) $d['free'],
                'kind' => $move['kind'] ?? null,
                'to' => $move['to'] ?? null,
                'to_free' => $move['free'] ?? 0,
                'blank' => $move === null && $grow === null ? ($status['blank'][0]['name'] ?? null) : null,
                'grow' => $grow,
            ];
        }
        $order = ['danger' => 0, 'warning' => 1, 'info' => 2];
        usort($out, fn (array $a, array $b) => $order[$a['level']] <=> $order[$b['level']]);

        return $out;
    }

    /**
     * What helps the disk most: the largest, but first what frees enough
     * without stopping anything.
     *
     * @param  array<string, mixed>  $status
     * @param  array<string, mixed>  $from
     * @param  array<int, array<string, mixed>>  $disks
     * @return array{kind: string, to: string, free: int}|null
     */
    private static function move(array $status, array $from, array $disks, bool $low): ?array
    {
        $places = collect($status['places'] ?? [])
            ->filter(fn (array $p) => $p['disk'] === $from['mount'] && ($p['movable'] ?? false) && ($p['connected'] ?? false) && $p['size'] >= self::LEAST)
            ->sortByDesc(fn (array $p) => [! ($p['service'] ?? false) && $from['free'] + $p['size'] >= $from['total'] / 4, $p['size']]);
        foreach ($places as $p) {
            $to = collect($disks)->filter(fn (array $d) => self::takes($d, $p, $from, $low))->sortByDesc('free')->first();
            if ($to !== null) {
                return ['kind' => $p['kind'], 'to' => $to['mount'], 'free' => (int) $to['free']];
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $to
     * @param  array<string, mixed>  $place
     * @param  array<string, mixed>  $from
     */
    private static function takes(array $to, array $place, array $from, bool $low): bool
    {
        $after = ['free' => $to['free'] - $place['size']] + $to;
        if ($to['mount'] === $from['mount'] || ! ($to['usable'] ?? false) || $after['free'] < self::reserve($to) || self::percent($after) >= self::FULL) {
            return false;
        }
        if (in_array($place['kind'], self::DATABASES, true) && ($to['spinning'] ?? false) && ! ($from['spinning'] ?? false)) {
            return false;
        }
        if ($low) {
            return $to['free'] > $from['free'];
        }

        // Nobody is short of room yet: only what the installer would have done.
        return $from['total'] < self::SMALL && $to['free'] >= 2 * $from['free'] && $to['free'] - $from['free'] >= self::WORTHWHILE
            && ! str_starts_with($to['mount'], '/mnt') && ! str_starts_with($to['mount'], '/media');
    }

    /** @param  array<string, mixed>  $disk */
    private static function percent(array $disk): float
    {
        return 100 * ($disk['total'] - $disk['free']) / $disk['total'];
    }

    /** What the agent keeps free for the server. */
    private static function reserve(array $disk): float
    {
        return min($disk['total'] / 10, 10 << 30);
    }
}

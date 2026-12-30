<?php

namespace App\Actions\Monitoring;

use App\Enums\SiteStatus;
use App\Models\Deployment;
use App\Models\Site;
use App\Models\SiteHealthCheck;
use App\Models\SiteTrafficHour;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Support\CurrentClient;
use App\Support\ServerTime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Traffic stats: takes in what the edge logged since the last time (the agent
 * sums it by hour) and adds it to the hours already stored; and the numbers
 * the site's traffic page shows.
 */
class SiteTraffic
{
    /** How long the history is kept (days). */
    public const KEEP_TRAFFIC = 90;

    public const KEEP_CHECKS = 30;

    /** Upper bounds (ms) of the agent's response-time buckets; the last bucket is everything slower. */
    public const LATENCY_EDGES = [10, 25, 50, 100, 200, 300, 500, 750, 1000, 1500, 2000, 3000, 5000, 10000];

    public function __construct(private readonly AgentClient $agent) {}

    public function collectAll(): int
    {
        $n = 0;
        foreach (CurrentClient::unrestricted(fn () => Site::acrossClients()->where('status', SiteStatus::Active)->servedHere()->get()) as $site) {
            try {
                $this->collect($site);
                $n++;
            } catch (AgentException) {
                // next run
            }
        }
        SiteTrafficHour::query()->where('hour', '<', now()->subDays(self::KEEP_TRAFFIC))->delete();
        SiteHealthCheck::query()->where('checked_at', '<', now()->subDays(self::KEEP_CHECKS))->delete();

        return $n;
    }

    /** @throws AgentException */
    public function collect(Site $site): void
    {
        for ($round = 0; $round < 10; $round++) { // a big backlog comes in parts
            $out = $this->agent->call('site.traffic', ['domain' => $site->domain]);
            foreach ($out['buckets'] ?? [] as $b) {
                $this->add($site, $b);
            }
            if (! ($out['more'] ?? false)) {
                return;
            }
        }
    }

    /** @param  array<string, mixed>  $b */
    private function add(Site $site, array $b): void
    {
        DB::transaction(function () use ($site, $b) {
            $hour = Carbon::createFromTimestampUTC((int) $b['hour']);
            $row = SiteTrafficHour::query()->firstOrNew(['site_id' => $site->id, 'hour' => $hour]);
            foreach (['requests', 'bytes', 's2xx', 's3xx', 's4xx', 's5xx', 'bots', 'total_ms', 'pages', 'pages_ms'] as $k) {
                $row->{$k} = (int) ($row->{$k} ?? 0) + (int) ($b[$k] ?? 0);
            }
            $row->latency = self::addHistograms($row->latency ?? [], $b['latency'] ?? []);
            $slow = $row->top['slow'] ?? [];
            foreach ($b['slow'] ?? [] as $path => [$n, $ms]) {
                $slow[$path] = [($slow[$path][0] ?? 0) + (int) $n, ($slow[$path][1] ?? 0) + (int) $ms];
            }
            uasort($slow, fn ($a, $b) => $b[1] <=> $a[1]);
            $top = $row->top ?? [];
            foreach (['paths', 'ips', 'referers'] as $k) {
                $merged = $top[$k] ?? [];
                foreach ($b[$k] ?? [] as $value => $count) {
                    $merged[$value] = ($merged[$value] ?? 0) + (int) $count;
                }
                arsort($merged);
                $top[$k] = array_slice($merged, 0, 50, true);
            }
            $top['slow'] = array_slice($slow, 0, 50, true);
            $row->top = $top;
            $row->save();
        });
    }

    /**
     * The traffic page: totals, per-hour (or per-day) series, top lists and
     * uptime over the last $hours.
     *
     * @return array{requests: int, bytes: int, errors: int, bots: int, avg_ms: int|null, uptime: float|null, checks_avg_ms: int|null,
     *     pages: int, pages_avg_ms: int|null, p50_ms: int|null, p95_ms: int|null, p99_ms: int|null, distribution: array<string, int>,
     *     slowest: array<string, array{requests: int, avg_ms: int, total_ms: int}>, deploys: array<string, list<array{time: string, release: string, level: string|null}>>,
     *     series: array<string, array{requests: int, errors: int, pages: int, avg_ms: int|null, p95_ms: int|null}>, paths: array<string, int>, ips: array<string, int>, referers: array<string, int>}
     */
    public function summary(Site $site, int $hours): array
    {
        $since = now()->subHours($hours)->startOfHour();
        $rows = SiteTrafficHour::query()->where('site_id', $site->id)->where('hour', '>=', $since)->orderBy('hour')->get();
        $byDay = $hours > 72;
        $series = [];
        $blank = ['requests' => 0, 'errors' => 0, 'pages' => 0, 'pages_ms' => 0, 'latency' => []];
        for ($t = ServerTime::at($since); $t <= now(); $byDay ? $t->addDay() : $t->addHour()) {
            $series[$byDay ? $t->format('j. n.') : $t->format('j. n. H:00')] = $blank;
        }
        $latency = [];
        $slow = [];
        $tops = ['paths' => [], 'ips' => [], 'referers' => []];
        foreach ($rows as $r) {
            $label = $byDay ? $r->hour->copy()->setTimezone(ServerTime::zone())->format('j. n.') : $r->hour->copy()->setTimezone(ServerTime::zone())->format('j. n. H:00');
            $series[$label] ??= $blank;
            $series[$label]['requests'] += $r->requests;
            $series[$label]['errors'] += $r->s5xx;
            $series[$label]['pages'] += $r->pages;
            $series[$label]['pages_ms'] += $r->pages_ms;
            $series[$label]['latency'] = self::addHistograms($series[$label]['latency'], $r->latency ?? []);
            $latency = self::addHistograms($latency, $r->latency ?? []);
            foreach ($r->top['slow'] ?? [] as $path => [$n, $ms]) {
                $slow[$path] = [($slow[$path][0] ?? 0) + $n, ($slow[$path][1] ?? 0) + $ms];
            }
            foreach ($tops as $k => $_) {
                foreach ($r->top[$k] ?? [] as $value => $count) {
                    $tops[$k][$value] = ($tops[$k][$value] ?? 0) + $count;
                }
            }
        }
        foreach ($tops as $k => $list) {
            arsort($list);
            $tops[$k] = array_slice($list, 0, 15, true);
        }
        foreach ($series as $label => $point) {
            $series[$label]['avg_ms'] = $point['pages'] > 0 ? (int) round($point['pages_ms'] / $point['pages']) : null;
            $series[$label]['p95_ms'] = self::percentile($point['latency'], 0.95);
            unset($series[$label]['latency'], $series[$label]['pages_ms']);
        }
        uasort($slow, fn ($a, $b) => $b[1] <=> $a[1]);
        $slowest = [];
        foreach (array_slice($slow, 0, 15, true) as $path => [$n, $ms]) {
            $slowest[$path] = ['requests' => $n, 'avg_ms' => $n > 0 ? (int) round($ms / $n) : 0, 'total_ms' => $ms];
        }
        // Deploys as markers on the charts: label => what each did.
        $deploys = [];
        foreach (Deployment::query()->where('site_id', $site->id)->where('status', 'success')->where('finished_at', '>=', $since)->orderBy('finished_at')->get() as $d) {
            $label = $d->finished_at->copy()->setTimezone(ServerTime::zone())->format($byDay ? 'j. n.' : 'j. n. H:00');
            $deploys[$label][] = ['time' => $d->finished_at->copy()->setTimezone(ServerTime::zone())->format('j. n. H:i'), 'release' => $d->release, 'level' => $d->watch['level'] ?? null];
        }
        $pages = (int) $rows->sum('pages');
        $requests = (int) $rows->sum('requests');
        $checks = SiteHealthCheck::query()->where('site_id', $site->id)->where('checked_at', '>=', $since);
        $total = (clone $checks)->count();

        return [
            'requests' => $requests,
            'bytes' => (int) $rows->sum('bytes'),
            'errors' => (int) $rows->sum('s5xx'),
            'bots' => (int) $rows->sum('bots'),
            'avg_ms' => $requests > 0 ? (int) round($rows->sum('total_ms') / $requests) : null,
            'uptime' => $total > 0 ? round(100 * (clone $checks)->where('ok', true)->count() / $total, 2) : null,
            'checks_avg_ms' => $total > 0 ? (int) round((float) (clone $checks)->avg('ms')) : null,
            'pages' => $pages,
            'pages_avg_ms' => $pages > 0 ? (int) round($rows->sum('pages_ms') / $pages) : null,
            'p50_ms' => self::percentile($latency, 0.5),
            'p95_ms' => self::percentile($latency, 0.95),
            'p99_ms' => self::percentile($latency, 0.99),
            'distribution' => self::distribution($latency),
            'slowest' => $slowest,
            'deploys' => $deploys,
            'series' => $series,
        ] + $tops;
    }

    /**
     * @param  list<int>|array<int, int>  $a
     * @param  list<int>|array<int, int>  $b
     * @return list<int>
     */
    public static function addHistograms(array $a, array $b): array
    {
        $out = [];
        for ($i = 0, $n = max(count($a), count($b)); $i < $n; $i++) {
            $out[] = (int) ($a[$i] ?? 0) + (int) ($b[$i] ?? 0);
        }

        return $out;
    }

    /**
     * The response time (ms) under which the given share of pages answered:
     * linear within the bucket it falls in; null without data. The open last
     * bucket reports its lower edge.
     *
     * @param  list<int>  $histogram
     */
    public static function percentile(array $histogram, float $q): ?int
    {
        $total = array_sum($histogram);
        if ($total <= 0) {
            return null;
        }
        $target = $q * $total;
        $seen = 0;
        foreach ($histogram as $i => $count) {
            if ($count > 0 && $seen + $count >= $target) {
                $low = $i === 0 ? 0 : self::LATENCY_EDGES[$i - 1];
                $high = self::LATENCY_EDGES[$i] ?? $low;

                return (int) round($low + ($high - $low) * (($target - $seen) / $count));
            }
            $seen += $count;
        }

        return self::LATENCY_EDGES[count(self::LATENCY_EDGES) - 1];
    }

    /**
     * Pages per response-time band, for the distribution bars.
     *
     * @param  list<int>  $histogram
     * @return array<string, int> band label => pages
     */
    public static function distribution(array $histogram): array
    {
        $bands = ['< 100 ms' => [0, 100], '100–300 ms' => [100, 300], '300 ms – 1 s' => [300, 1000], '1–3 s' => [1000, 3000], '> 3 s' => [3000, PHP_INT_MAX]];
        $out = array_fill_keys(array_keys($bands), 0);
        foreach ($histogram as $i => $count) {
            $high = self::LATENCY_EDGES[$i] ?? PHP_INT_MAX;
            foreach ($bands as $label => [$from, $to]) {
                if ($high > $from && $high <= $to) {
                    $out[$label] += (int) $count;
                    break;
                }
            }
        }

        return array_sum($out) > 0 ? $out : [];
    }
}

<?php

namespace App\Actions\Monitoring;

use App\Enums\SiteMode;
use App\Enums\SiteStatus;
use App\Models\AgentTask;
use App\Models\Site;
use App\Models\SiteTrace;
use App\Models\SiteTraceHour;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Support\AgentTasks;
use App\Support\CurrentClient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Tracing of a classic site: where its requests' time goes (SQL, HTTP,
 * cache, views, the rest is PHP itself), N+1 queries, the slowest queries
 * and services, and the slowest requests as waterfalls.
 */
class SiteTraces
{
    public const KEEP_DAYS = 7;

    /** Slow requests kept whole per site (the newest). */
    public const KEEP_TRACES = 200;

    public const TYPES = ['sql' => 'SQL', 'http' => 'HTTP', 'cache' => 'Cache', 'view' => 'Šablony'];

    public function __construct(private readonly AgentClient $agent) {}

    /** @throws AgentException */
    /**
     * Tracing on or off, in the background: the agent turns opentelemetry
     * on for the site first (installing it where the server lacks it).
     */
    public function set(Site $site, int $ratio, int $slowMs): AgentTask
    {
        $job = $this->agent->call('site.observe', ['domain' => $site->domain, 'trace_ratio' => $ratio, 'trace_slow' => $slowMs]);
        $off = $ratio === 0 && $slowMs === 0;

        return AgentTasks::start($job, 'site.observe', [
            'title' => $off ? __('Vypnutí trasování :domain', ['domain' => $site->domain]) : __('Zapnutí trasování :domain', ['domain' => $site->domain]),
            'done' => $off ? __('Trasování vypnuto') : __('Trasování zapnuto'),
        ], SiteProfiles::class.'@observed', subject: $site, key: 'site.observe');
    }

    public function collectAll(): int
    {
        $n = 0;
        $sites = CurrentClient::unrestricted(fn () => Site::acrossClients()->where('status', SiteStatus::Active)->where('mode', SiteMode::Classic)
            ->where(fn ($q) => $q->where('trace_ratio', '>', 0)->orWhere('trace_slow', '>', 0)->orWhere('updated_at', '>=', now()->subHour()))->servedHere()->get());
        foreach ($sites as $site) {
            try {
                $this->collect($site);
                $n++;
            } catch (AgentException) {
                // next run
            }
        }
        SiteTraceHour::query()->where('hour', '<', now()->subDays(self::KEEP_DAYS))->delete();
        SiteTrace::query()->where('at', '<', now()->subDays(self::KEEP_DAYS))->delete();

        return $n;
    }

    /** @throws AgentException */
    public function collect(Site $site): void
    {
        $out = $this->agent->call('site.traces', ['domain' => $site->domain]);
        foreach ($out['hours'] ?? [] as $hour => $endpoints) {
            foreach ($endpoints as $endpoint => $ep) {
                DB::transaction(function () use ($site, $hour, $endpoint, $ep) {
                    $row = SiteTraceHour::query()->firstOrNew(['site_id' => $site->id, 'hour' => Carbon::createFromTimestampUTC((int) $hour), 'endpoint' => mb_substr((string) $endpoint, 0, 400)]);
                    $row->requests = (int) $row->requests + (int) $ep['requests'];
                    $row->ms = (int) $row->ms + (int) $ep['ms'];
                    $row->by_type = self::addStats($row->by_type ?? [], $ep['by_type'] ?? []);
                    $row->queries = self::top(self::addStats($row->queries ?? [], $ep['queries'] ?? []), 30);
                    $row->hosts = self::top(self::addStats($row->hosts ?? [], $ep['hosts'] ?? []), 20);
                    $n1 = $row->n1 ?? [];
                    foreach ($ep['n1'] ?? [] as $q => $x) {
                        $n1[$q] = ['requests' => ($n1[$q]['requests'] ?? 0) + (int) $x['requests'], 'max_repeat' => max($n1[$q]['max_repeat'] ?? 0, (int) $x['max_repeat'])];
                    }
                    $row->n1 = $n1;
                    $row->save();
                    foreach ($ep['samples'] ?? [] as $s) {
                        SiteTrace::create(['site_id' => $site->id, 'endpoint' => mb_substr((string) $endpoint, 0, 400), 'at' => Carbon::createFromTimestampUTC((int) $s['t']),
                            'ms' => (int) $s['ms'], 'status' => (int) $s['status'], 'memory' => (int) $s['memory'], 'spans' => $s['spans'] ?? []]);
                    }
                });
            }
        }
        $keep = SiteTrace::query()->where('site_id', $site->id)->latest('at')->skip(self::KEEP_TRACES)->value('at');
        if ($keep !== null) {
            SiteTrace::query()->where('site_id', $site->id)->where('at', '<=', $keep)->delete();
        }
    }

    /**
     * @param  array<string, array{count: int, ms: float, max: float}>  $a
     * @param  array<string, array{count: int, ms: float, max: float}>  $b
     * @return array<string, array{count: int, ms: float, max: float}>
     */
    public static function addStats(array $a, array $b): array
    {
        foreach ($b as $k => $s) {
            $a[$k] = ['count' => ($a[$k]['count'] ?? 0) + (int) $s['count'], 'ms' => round(($a[$k]['ms'] ?? 0) + (float) $s['ms'], 1), 'max' => max($a[$k]['max'] ?? 0, (float) $s['max'])];
        }

        return $a;
    }

    /**
     * @param  array<string, array{count: int, ms: float, max: float}>  $stats
     * @return array<string, array{count: int, ms: float, max: float}>
     */
    private static function top(array $stats, int $n): array
    {
        uasort($stats, fn ($x, $y) => $y['ms'] <=> $x['ms']);

        return array_slice($stats, 0, $n, true);
    }

    /** @return Collection<int, SiteTraceHour> */
    private function rows(Site $site, int $hours): Collection
    {
        return SiteTraceHour::query()->where('site_id', $site->id)->where('hour', '>=', now()->subHours($hours)->startOfHour())->get();
    }

    /**
     * The tab's summary over the last $hours.
     *
     * @return array{endpoints: list<array<string, mixed>>, n1: list<array<string, mixed>>, queries: list<array<string, mixed>>, hosts: list<array<string, mixed>>}
     */
    public function summary(Site $site, int $hours, ?string $endpoint = null): array
    {
        $rows = $this->rows($site, $hours);
        $endpoints = $rows->groupBy('endpoint')->map(function (Collection $g, string $e) {
            $requests = max(1, (int) $g->sum('requests'));
            $types = $g->reduce(fn ($acc, $r) => self::addStats($acc, $r->by_type ?? []), []);
            $avg = ['total' => (int) round($g->sum('ms') / $requests)];
            foreach (array_keys(self::TYPES) as $t) {
                $avg[$t] = (int) round(($types[$t]['ms'] ?? 0) / $requests);
            }
            $avg['php'] = max(0, $avg['total'] - array_sum(array_intersect_key($avg, self::TYPES)));

            return ['endpoint' => $e, 'requests' => (int) $g->sum('requests'), 'total_ms' => (int) $g->sum('ms'), 'avg' => $avg,
                'sql_per_request' => round(($types['sql']['count'] ?? 0) / $requests, 1)];
        })->sortByDesc('total_ms')->values()->all();

        $scoped = $endpoint === null ? $rows : $rows->where('endpoint', $endpoint);
        $merge = fn (string $field) => $scoped->reduce(fn ($acc, $r) => self::addStats($acc, $r->{$field} ?? []), []);
        $n1 = [];
        foreach ($scoped as $r) {
            foreach ($r->n1 ?? [] as $q => $x) {
                $key = $r->endpoint."\0".$q;
                $n1[$key] = ['endpoint' => $r->endpoint, 'query' => $q, 'requests' => ($n1[$key]['requests'] ?? 0) + $x['requests'], 'max_repeat' => max($n1[$key]['max_repeat'] ?? 0, $x['max_repeat'])];
            }
        }
        usort($n1, fn ($a, $b) => $b['requests'] * $b['max_repeat'] <=> $a['requests'] * $a['max_repeat']);
        $list = fn (array $stats, string $key) => collect($stats)->map(fn ($s, $k) => [$key => $k, 'count' => $s['count'], 'ms' => $s['ms'],
            'avg' => $s['count'] > 0 ? round($s['ms'] / $s['count'], 1) : 0, 'max' => $s['max']])->sortByDesc('ms')->values()->take(15)->all();

        return ['endpoints' => $endpoints, 'n1' => array_slice($n1, 0, 15), 'queries' => $list($merge('queries'), 'query'), 'hosts' => $list($merge('hosts'), 'host')];
    }

    /** @return Collection<int, SiteTrace> */
    public function slowest(Site $site, int $hours, ?string $endpoint = null): Collection
    {
        return SiteTrace::query()->where('site_id', $site->id)->where('at', '>=', now()->subHours($hours))
            ->when($endpoint !== null, fn ($q) => $q->where('endpoint', $endpoint))->orderByDesc('ms')->limit(15)->get();
    }
}

<?php

namespace App\Actions\Monitoring;

use App\Enums\SiteMode;
use App\Enums\SiteStatus;
use App\Models\AgentTask;
use App\Models\Site;
use App\Models\SiteProfileHour;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Support\AgentTasks;
use App\Support\CurrentClient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Continuous profiling (Excimer): switched on per site, the sampled stacks
 * taken in from the agent every few minutes, and read back as flame graphs,
 * the functions that take the most time, and what grew since the period
 * before.
 */
class SiteProfiles
{
    /** Days the profiles are kept. */
    public const KEEP_DAYS = 7;

    /** Sampling periods offered (ms; 0 = off). */
    public const PERIODS = [0, 10, 20, 50, 100];

    /** Stacks kept per endpoint and hour once merged. */
    public const MAX_STACKS = 300;

    public function __construct(private readonly AgentClient $agent) {}

    /** @throws AgentException */
    /**
     * Profiling on or off, in the background: the agent turns Excimer on for
     * the site first (installing it where the server lacks it).
     */
    public function set(Site $site, int $periodMs): AgentTask
    {
        $job = $this->agent->call('site.observe', ['domain' => $site->domain, 'profile_period' => $periodMs]);

        return AgentTasks::start($job, 'site.observe', [
            'title' => $periodMs === 0 ? __('Vypnutí profilování :domain', ['domain' => $site->domain]) : __('Zapnutí profilování :domain', ['domain' => $site->domain]),
            'done' => $periodMs === 0 ? __('Profilování vypnuto') : __('Profilování zapnuto'),
            'body' => $periodMs === 0 ? null : __('První data se ukážou do pěti minut.'),
        ], self::class.'@observed', subject: $site, key: 'site.observe');
    }

    /** The agent's answer is the truth: what the site observes and loads now. */
    public static function observed(AgentTask $task): void
    {
        $site = $task->subject;
        $out = (array) $task->output;
        if (! $site instanceof Site || $task->status !== AgentTask::DONE) {
            return;
        }
        $site->update(array_filter([
            'profile_period' => $out['profile_period'] ?? null,
            'trace_ratio' => $out['trace_ratio'] ?? null,
            'trace_slow' => $out['trace_slow'] ?? null,
            'php_extensions' => $out['extensions'] ?? null,
        ], fn ($v) => $v !== null));
    }

    public function collectAll(): int
    {
        $n = 0;
        // Sites profiling now, and those switched off whose spool may still hold samples.
        $sites = CurrentClient::unrestricted(fn () => Site::acrossClients()->where('status', SiteStatus::Active)->where('mode', SiteMode::Classic)
            ->where(fn ($q) => $q->where('profile_period', '>', 0)->orWhere('updated_at', '>=', now()->subHour()))->servedHere()->get());
        foreach ($sites as $site) {
            try {
                $this->collect($site);
                $n++;
            } catch (AgentException) {
                // next run
            }
        }
        SiteProfileHour::query()->where('hour', '<', now()->subDays(self::KEEP_DAYS))->delete();

        return $n;
    }

    /** @throws AgentException */
    public function collect(Site $site): void
    {
        $out = $this->agent->call('site.profiles', ['domain' => $site->domain]);
        foreach ($out['hours'] ?? [] as $hour => $endpoints) {
            foreach ($endpoints as $endpoint => $ep) {
                DB::transaction(function () use ($site, $hour, $endpoint, $ep) {
                    $row = SiteProfileHour::query()->firstOrNew(['site_id' => $site->id, 'hour' => Carbon::createFromTimestampUTC((int) $hour), 'endpoint' => mb_substr((string) $endpoint, 0, 400)]);
                    $row->requests = (int) $row->requests + (int) $ep['requests'];
                    $row->ms = (int) $row->ms + (int) $ep['ms'];
                    $row->samples = (int) $row->samples + (int) $ep['samples'];
                    $row->stacks = self::top(self::add($row->stacks ?? [], $ep['stacks'] ?? []));
                    $row->save();
                });
            }
        }
    }

    /**
     * @param  array<string, int>  $a
     * @param  array<string, int>  $b
     * @return array<string, int>
     */
    public static function add(array $a, array $b): array
    {
        foreach ($b as $stack => $n) {
            $a[$stack] = ($a[$stack] ?? 0) + (int) $n;
        }

        return $a;
    }

    /**
     * @param  array<string, int>  $stacks
     * @return array<string, int>
     */
    private static function top(array $stacks): array
    {
        if (count($stacks) <= self::MAX_STACKS) {
            return $stacks;
        }
        arsort($stacks);
        $kept = array_slice($stacks, 0, self::MAX_STACKS, true);
        $kept['(ostatní)'] = ($kept['(ostatní)'] ?? 0) + array_sum(array_slice($stacks, self::MAX_STACKS, null, true));

        return $kept;
    }

    /** @return Collection<int, SiteProfileHour> */
    private function rows(Site $site, Carbon $from, Carbon $to, ?string $endpoint): Collection
    {
        return SiteProfileHour::query()->where('site_id', $site->id)->where('hour', '>=', $from)->where('hour', '<', $to)
            ->when($endpoint !== null, fn ($q) => $q->where('endpoint', $endpoint))->get();
    }

    /**
     * Endpoints of the period by the time they took in total.
     *
     * @return list<array{endpoint: string, requests: int, avg_ms: int, total_ms: int, samples: int}>
     */
    public function endpoints(Site $site, int $hours): array
    {
        return $this->rows($site, now()->subHours($hours)->startOfHour(), now()->addHour(), null)->groupBy('endpoint')
            ->map(fn (Collection $g, string $e) => ['endpoint' => $e, 'requests' => (int) $g->sum('requests'), 'total_ms' => (int) $g->sum('ms'),
                'avg_ms' => $g->sum('requests') > 0 ? (int) round($g->sum('ms') / $g->sum('requests')) : 0, 'samples' => (int) $g->sum('samples')])
            ->sortByDesc('total_ms')->values()->all();
    }

    /**
     * The merged stacks of a period (one endpoint, or all).
     *
     * @return array<string, int>
     */
    public function stacks(Site $site, int $hours, ?string $endpoint, int $offsetHours = 0): array
    {
        $to = now()->subHours($offsetHours)->addHour()->startOfHour();
        $stacks = [];
        foreach ($this->rows($site, $to->copy()->subHours($hours + 1), $to, $endpoint) as $r) {
            $stacks = self::add($stacks, $r->stacks ?? []);
        }

        return $stacks;
    }

    /**
     * The flame graph's tree: nested nodes {name, value, children}, pruned of
     * what is too narrow to see.
     *
     * @param  array<string, int>  $stacks
     * @return array{name: string, value: int, children: list<array<string, mixed>>}
     */
    public static function tree(array $stacks, float $minShare = 0.005, int $maxDepth = 40): array
    {
        $root = ['name' => 'all', 'value' => 0, 'children' => []];
        foreach ($stacks as $stack => $n) {
            $root['value'] += $n;
            $node = &$root;
            foreach (array_slice(explode(';', $stack), 0, $maxDepth) as $frame) {
                $node['children'][$frame] ??= ['name' => $frame, 'value' => 0, 'children' => []];
                $node = &$node['children'][$frame];
                $node['value'] += $n;
            }
            unset($node);
        }
        $min = max(1, (int) ($root['value'] * $minShare));
        $prune = function (array $n) use (&$prune, $min): array {
            $kids = array_values(array_filter($n['children'], fn ($c) => $c['value'] >= $min));
            usort($kids, fn ($a, $b) => $b['value'] <=> $a['value']);
            $n['children'] = array_map($prune, $kids);

            return $n;
        };

        return $prune($root);
    }

    /**
     * Functions by their own time (the frame a sample was taken in), as a share.
     *
     * @param  array<string, int>  $stacks
     * @return array<string, float> function => share of the samples (0-1)
     */
    public static function selfTime(array $stacks): array
    {
        $total = array_sum($stacks);
        if ($total === 0) {
            return [];
        }
        $self = [];
        foreach ($stacks as $stack => $n) {
            $leaf = substr($stack, (int) strrpos(';'.$stack, ';'));
            $self[$leaf] = ($self[$leaf] ?? 0) + $n;
        }
        arsort($self);

        return array_map(fn ($n) => $n / $total, $self);
    }

    /**
     * What grew: functions whose share of the time rose most against the
     * period before.
     *
     * @param  array<string, int>  $now
     * @param  array<string, int>  $before
     * @return list<array{function: string, now: float, before: float}>
     */
    public static function growth(array $now, array $before, int $limit = 10): array
    {
        $a = self::selfTime($now);
        $b = self::selfTime($before);
        if ($a === [] || $b === []) {
            return [];
        }
        $out = [];
        foreach ($a as $fn => $share) {
            $diff = $share - ($b[$fn] ?? 0);
            if ($diff >= 0.02) {
                $out[] = ['function' => $fn, 'now' => $share, 'before' => $b[$fn] ?? 0.0, 'diff' => $diff];
            }
        }
        usort($out, fn ($x, $y) => $y['diff'] <=> $x['diff']);

        return array_map(fn ($r) => ['function' => $r['function'], 'now' => $r['now'], 'before' => $r['before']], array_slice($out, 0, $limit));
    }
}

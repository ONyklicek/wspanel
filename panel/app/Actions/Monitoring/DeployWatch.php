<?php

namespace App\Actions\Monitoring;

use App\Actions\Sites\ManageDeploys;
use App\Models\Deployment;
use App\Models\SiteErrorIssue;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Notify\Notifier;
use App\Support\CurrentClient;

/**
 * Watches each deploy: half an hour after it, the site's 5xx rate, page p95
 * and new errors (those first seen in the new release) are compared with the
 * two hours before. A worse deploy is announced; a bad one (5xx, many new
 * errors) takes the site back to the previous release when the site asks
 * for that.
 */
class DeployWatch
{
    /** Minutes after a deploy the comparison is made. */
    public const AFTER_MINUTES = 30;

    /** Minutes before a deploy the baseline covers. */
    public const BEFORE_MINUTES = 120;

    public function __construct(
        private readonly AgentClient $agent,
        private readonly Notifier $notifier,
        private readonly ManageDeploys $deploys,
    ) {}

    public function checkAll(): int
    {
        $n = 0;
        $due = CurrentClient::unrestricted(fn () => Deployment::query()->with('site')->where('status', 'success')->whereNull('watched_at')
            ->whereNotNull('finished_at')->where('finished_at', '<=', now()->subMinutes(self::AFTER_MINUTES))
            ->where('finished_at', '>=', now()->subHours(6))->get());
        foreach ($due as $d) {
            if ($d->site === null) {
                continue;
            }
            try {
                $this->check($d);
                $n++;
            } catch (AgentException) {
                // next run
            }
        }

        return $n;
    }

    /**
     * @return array<string, mixed> the stored verdict
     *
     * @throws AgentException
     */
    public function check(Deployment $d): array
    {
        $site = $d->site;
        $at = $d->finished_at->getTimestamp();
        $before = $this->window($site->domain, $at - self::BEFORE_MINUTES * 60, $at);
        $after = $this->window($site->domain, $at, $at + self::AFTER_MINUTES * 60);
        $issues = SiteErrorIssue::query()->where('site_id', $site->id)->where('first_release', $d->release)->where('level', 'error')->get();
        $verdict = self::judge($before, $after, $issues->count(), (int) $issues->sum('count'));

        $watch = $verdict + ['before' => $before, 'after' => $after, 'new_errors' => $issues->count(), 'new_error_events' => (int) $issues->sum('count'), 'rolled_back' => false];
        $latest = Deployment::query()->where('site_id', $site->id)->where('status', 'success')->latest('finished_at')->first();
        if ($verdict['level'] === 'bad' && $site->rollback_on_regression && $latest?->is($d)) {
            try {
                $this->deploys->rollback($site);
                $watch['rolled_back'] = true;
            } catch (AgentException $e) {
                $watch['rollback_error'] = $e->getMessage();
            }
        }
        $d->update(['watch' => $watch, 'watched_at' => now()]);

        if ($verdict['level'] !== 'ok') {
            $title = ($verdict['level'] === 'bad' ? __('Deploy zhoršil web: ') : __('Po deployi pomalejší nebo s chybami: ')).$site->domain;
            $body = implode("\n", $verdict['reasons']).($watch['rolled_back'] ? "\n".__('Web se vrátil na předchozí release.') : '');
            $this->notifier->broadcast('problems', $site->client_id, $title, $body, why: 'deploy_watch');
        }

        return $watch;
    }

    /**
     * @return array{requests: int, s5xx: int, pages: int, avg_ms: int|null, p95_ms: int|null}
     *
     * @throws AgentException
     */
    private function window(string $domain, int $from, int $to): array
    {
        $w = $this->agent->call('site.traffic_window', ['domain' => $domain, 'from' => $from, 'to' => $to]);

        return [
            'requests' => (int) ($w['requests'] ?? 0), 's5xx' => (int) ($w['s5xx'] ?? 0), 'pages' => (int) ($w['pages'] ?? 0),
            'avg_ms' => ($w['pages'] ?? 0) > 0 ? (int) round($w['pages_ms'] / $w['pages']) : null,
            'p95_ms' => SiteTraffic::percentile($w['latency'] ?? [], 0.95),
        ];
    }

    /**
     * The rules: bad = more 5xx, or a new error that keeps happening; worse =
     * slower pages, or a new error. Too little traffic decides nothing.
     *
     * @param  array{requests: int, s5xx: int, pages: int, p95_ms: int|null}  $before
     * @param  array{requests: int, s5xx: int, pages: int, p95_ms: int|null}  $after
     * @return array{level: string, reasons: list<string>}
     */
    public static function judge(array $before, array $after, int $newErrors, int $newErrorEvents): array
    {
        $bad = [];
        $worse = [];
        $rate = fn (array $w) => $w['requests'] > 0 ? $w['s5xx'] / $w['requests'] : 0.0;
        if ($after['s5xx'] >= 5 && $after['requests'] >= 20 && $rate($after) > max(2 * $rate($before), $rate($before) + 0.02)) {
            $bad[] = __('Chyby 5xx: :after % požadavků (před deployem :before %).', ['after' => round(100 * $rate($after), 1), 'before' => round(100 * $rate($before), 1)]);
        }
        if ($newErrors > 0) {
            $line = __('Nové chyby v tomto releasu: :n (výskytů :events).', ['n' => $newErrors, 'events' => $newErrorEvents]);
            $newErrorEvents >= 10 ? $bad[] = $line : $worse[] = $line;
        }
        if ($before['pages'] >= 20 && $after['pages'] >= 20 && $before['p95_ms'] !== null && $after['p95_ms'] !== null
            && $after['p95_ms'] > 1.5 * $before['p95_ms'] && $after['p95_ms'] - $before['p95_ms'] >= 200) {
            $worse[] = __('Stránky pomalejší: p95 :after ms (před deployem :before ms).', ['after' => $after['p95_ms'], 'before' => $before['p95_ms']]);
        }

        return ['level' => $bad !== [] ? 'bad' : ($worse !== [] ? 'worse' : 'ok'), 'reasons' => [...$bad, ...$worse]];
    }
}

<?php

namespace App\Actions\Sites;

use App\Enums\SiteMode;
use App\Enums\SiteStatus;
use App\Models\Client;
use App\Models\ServerMetric;
use App\Models\Site;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;

/**
 * How many requests a classic site's PHP-FPM answers at once (pm.max_children):
 * the site's own number, never above its client's package, else the package's,
 * else the agent's default.
 */
class ManagePhpProcesses
{
    /** The agent's defaultFPMChildren and maxFPMChildren. */
    public const DEFAULT = 10;

    public const MAX = 200;

    /** What one busy PHP process of an ordinary app takes, for the estimate. */
    public const MB_PER_PROCESS = 64;

    public function __construct(private readonly AgentClient $agent) {}

    /** The most the site may have: its client's package, for an administrator too (a client's own limit is changed at the client). */
    public static function cap(?Client $client): int
    {
        $limit = (int) ($client?->limit('fpm_children') ?? 0);

        return $limit > 0 ? min($limit, self::MAX) : self::MAX;
    }

    /** What the agent is told: 0 = its default. */
    public static function forAgent(Site $site, ?Client $client): int
    {
        $own = (int) $site->fpm_children;

        return $own > 0 ? min($own, self::cap($client)) : (int) ($client?->limit('fpm_children') ?? 0);
    }

    public static function effective(Site $site): int
    {
        return self::forAgent($site, $site->client) ?: self::DEFAULT;
    }

    /**
     * @param  int|null  $processes  null = by the package, or the default
     *
     * @throws AgentException
     */
    public function set(Site $site, ?int $processes): void
    {
        if ($site->mode !== SiteMode::Classic) {
            throw new AgentException('invalid_params', __('Počet PHP procesů má jen web v režimu Classic (PHP-FPM).'), 'panel');
        }
        $cap = self::cap($site->client);
        if ($processes !== null && ($processes < 1 || $processes > $cap)) {
            throw new AgentException('invalid_params', __('Počet PHP procesů: 1 až :max.', ['max' => $cap]), 'panel');
        }
        $site->fpm_children = $processes;
        $this->apply($site, $site->client);
        $site->save();
    }

    /** @throws AgentException */
    public function apply(Site $site, ?Client $client): void
    {
        $this->agent->call('site.limits', ['domain' => $site->domain, 'fpm_children' => self::forAgent($site, $client)]);
    }

    /**
     * Whether all classic sites' processes, busy at once, would still fit
     * the server's memory. Null when its size is not known yet.
     *
     * @return array{processes: int, needed_mb: int, total_mb: int, fits: bool}|null
     */
    public static function memory(?Site $site = null, ?int $processes = null): ?array
    {
        $total = (int) (ServerMetric::query()->latest('recorded_at')->value('mem_total') ?? 0);
        if ($total <= 0) {
            return null;
        }
        $sum = Site::acrossClients()->with(['client' => fn ($q) => $q->withoutGlobalScopes(), 'client.package'])
            ->where('mode', SiteMode::Classic)->where('status', SiteStatus::Active)->where('enabled', true)->get()
            ->sum(function (Site $s) use ($site, $processes): int {
                if ($site !== null && $s->is($site)) {
                    $s->fpm_children = $processes;
                }

                return self::effective($s);
            });
        $needed = $sum * self::MB_PER_PROCESS;
        $totalMb = intdiv($total, 1048576);

        return ['processes' => $sum, 'needed_mb' => $needed, 'total_mb' => $totalMb, 'fits' => $needed <= $totalMb];
    }

    /** The warning for the administrator, or null when everything fits. */
    public static function warning(?Site $site = null, ?int $processes = null): ?string
    {
        $m = self::memory($site, $processes);
        if ($m === null || $m['fits']) {
            return null;
        }

        return __('Kdyby všechny weby vytížily všechny své PHP procesy (:n), potřebovaly by asi :need GB paměti (:mb MB na proces), server má :total GB.', [
            'n' => $m['processes'], 'need' => round($m['needed_mb'] / 1024, 1), 'mb' => self::MB_PER_PROCESS, 'total' => round($m['total_mb'] / 1024, 1),
        ]);
    }
}

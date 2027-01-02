<?php

namespace App\Actions\Sites;

use App\Enums\DatabaseEngine;
use App\Models\Site;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;

/**
 * A classic site's diagnostics: the PHP-FPM pool's live status, OPcache of its
 * PHP version, stacks of slow requests, Xdebug step debugging for a while,
 * and the slow SQL queries of its databases.
 */
class SiteDiagnostics
{
    /** How long Xdebug may run at most (minutes), and the choices offered. */
    public const XDEBUG_MINUTES = [30 => '30 minut', 60 => '1 hodinu', 120 => '2 hodiny', 240 => '4 hodiny', 480 => '8 hodin'];

    /** Slow-request thresholds offered (seconds; 0 = off). */
    public const SLOW_AFTER = [0, 1, 2, 3, 5, 10, 30];

    /** SQL slow-log thresholds offered (ms; 0 = off). */
    public const SLOW_SQL_MS = [0, 100, 250, 500, 1000, 2000, 5000];

    public function __construct(private readonly AgentClient $agent) {}

    /**
     * @return array<string, mixed>
     *
     * @throws AgentException
     */
    public function status(Site $site): array
    {
        return $this->agent->call('site.debug', ['domain' => $site->domain]);
    }

    /** @throws AgentException */
    public function setSlowAfter(Site $site, int $seconds): void
    {
        $this->agent->call('site.debug_set', ['domain' => $site->domain, 'slow_after' => $seconds]);
    }

    /** @throws AgentException */
    public function clearSlowLog(Site $site): void
    {
        $this->agent->call('site.debug_set', ['domain' => $site->domain, 'clear_slowlog' => true]);
    }

    /**
     * Step debugging on for $minutes (0 = off now).
     *
     * @return array{xdebug_until: int, xdebug_trigger: string}
     *
     * @throws AgentException
     */
    public function setXdebug(Site $site, int $minutes): array
    {
        $out = $this->agent->call('site.debug_set', ['domain' => $site->domain, 'xdebug_minutes' => $minutes]);
        $site->update(['xdebug_until' => $minutes > 0 ? now()->addMinutes($minutes) : null]);

        return $out;
    }

    /** Switches off the Xdebug whose time is up (the scheduler, every minute). */
    public function expire(): int
    {
        $done = 0;
        foreach (Site::acrossClients()->whereNotNull('xdebug_until')->where('xdebug_until', '<=', now())->servedHere()->get() as $site) {
            rescue(function () use ($site, &$done) {
                $this->setXdebug($site, 0);
                $done++;
            });
        }

        return $done;
    }

    /**
     * The slow queries of each of the site's databases (shared servers).
     *
     * @return array<string, array<string, mixed>> "engine:name" => groups and threshold
     */
    public function slowQueries(Site $site): array
    {
        $out = [];
        foreach ($site->databases()->whereIn('engine', [DatabaseEngine::MariaDb, DatabaseEngine::PostgreSql])->whereNull('instance')->orderBy('name')->get() as $db) {
            $out[$db->engine->value.':'.$db->name] = rescue(
                fn () => $this->agent->call('db.slow_queries', ['engine' => $db->engine->value, 'name' => $db->name]),
                fn (\Throwable $e) => ['error' => $e->getMessage(), 'engine' => $db->engine->value, 'name' => $db->name, 'groups' => []],
                report: false,
            );
        }

        return $out;
    }

    /**
     * @return array<string, int> engine => threshold in ms (0 = off)
     *
     * @throws AgentException
     */
    public function sqlThresholds(): array
    {
        return $this->agent->call('db.slowlog');
    }

    /** The server's default threshold (administrators). @throws AgentException */
    public function setSqlThreshold(string $engine, int $ms): void
    {
        $this->agent->call('db.slowlog_set', ['engine' => $engine, 'ms' => $ms]);
    }

    /**
     * A database's own threshold (0 = the server's), for one of the site's own databases.
     *
     * @throws AgentException
     */
    public function setDatabaseThreshold(Site $site, string $engine, string $name, int $ms): void
    {
        abort_unless($site->databases()->where('engine', $engine)->where('name', $name)->whereNull('instance')->exists(), 404);
        $this->agent->call('db.slowlog_set', ['engine' => $engine, 'name' => $name, 'ms' => $ms]);
    }

    /**
     * Advice from the numbers: what to raise, or what is fine.
     *
     * @param  array<string, mixed>  $status
     * @return list<array{level: string, text: string}>
     */
    public static function advice(array $status): array
    {
        $tips = [];
        $pool = $status['pool'] ?? null;
        if (is_array($pool)) {
            if (($pool['max_children_reached'] ?? 0) > 0) {
                $tips[] = ['level' => 'warning', 'text' => __('Workerů bylo :times× všech :max najednou a další požadavky čekaly ve frontě. Zvyšte počet PHP procesů v Nastavení webu (klientovi nejvýš podle balíčku), nebo zrychlete nejpomalejší stránky.', ['times' => $pool['max_children_reached'], 'max' => $pool['max_children']])];
            }
            if (($pool['max_queue'] ?? 0) > 0 && ($pool['max_children_reached'] ?? 0) === 0) {
                $tips[] = ['level' => 'info', 'text' => __('Požadavky občas krátce čekaly na volný worker (nejvíc :n najednou).', ['n' => $pool['max_queue']])];
            }
        }
        $oc = $status['opcache'] ?? null;
        if (is_array($oc) && ($oc['enabled'] ?? false)) {
            $size = ($oc['memory_used'] ?? 0) + ($oc['memory_free'] ?? 0) + ($oc['memory_wasted'] ?? 0);
            if (($oc['oom_restarts'] ?? 0) > 0 || ($size > 0 && ($oc['memory_free'] ?? 0) / $size < 0.05)) {
                $tips[] = ['level' => 'warning', 'text' => __('OPcache je plná (restartů kvůli nedostatku paměti: :n). Zvyšte opcache.memory_consumption pro PHP :v.', ['n' => $oc['oom_restarts'] ?? 0, 'v' => $status['php_version'] ?? ''])];
            }
            if (($oc['hash_restarts'] ?? 0) > 0 || (($oc['max_scripts'] ?? 0) > 0 && ($oc['scripts'] ?? 0) >= 0.95 * $oc['max_scripts'])) {
                $tips[] = ['level' => 'warning', 'text' => __('OPcache má skoro plný seznam skriptů (:n z :max). Zvyšte opcache.max_accelerated_files.', ['n' => $oc['scripts'] ?? 0, 'max' => $oc['max_scripts'] ?? 0])];
            }
            if (($oc['hits'] ?? 0) + ($oc['misses'] ?? 0) > 1000 && ($oc['hit_rate'] ?? 100) < 95) {
                $tips[] = ['level' => 'info', 'text' => __('Úspěšnost OPcache je jen :rate %: kód se často překládá znovu. Zapněte produkční OPcache v Deploy → Nastavení.', ['rate' => $oc['hit_rate']])];
            }
        } elseif (is_array($oc)) {
            $tips[] = ['level' => 'warning', 'text' => __('OPcache je pro PHP :v vypnutá: každý požadavek překládá kód znovu.', ['v' => $status['php_version'] ?? ''])];
        }

        return $tips;
    }
}

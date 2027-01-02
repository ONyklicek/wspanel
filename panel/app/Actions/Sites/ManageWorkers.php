<?php

namespace App\Actions\Sites;

use App\Actions\Services\SyncServices;
use App\Models\Site;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Support\Limits;

class ManageWorkers
{
    public function __construct(
        private readonly AgentClient $agent,
        private readonly SyncServices $sync,
    ) {}

    /** Workers that keep their data in the site's Valkey. */
    public const NEEDS_VALKEY = ['horizon', 'pulsework'];

    /** Workers that run the site's Celery app. */
    public const CELERY = ['celery', 'celerybeat'];

    /** Workers with queues, a memory and a time limit to set. */
    public const TUNABLE = ['queue', 'messenger', 'celery'];

    /** Workers of the operator's own command: custom_<name>. */
    public const CUSTOM = 'custom_';

    public const NAME_RULE = '/^[a-z][a-z0-9]{0,23}$/D';

    public const QUEUE_RULE = '/^[A-Za-z0-9_][A-Za-z0-9_.:-]{0,63}$/D';

    /** The agent's maxWorkerProcesses and maxCustomStop. */
    public const MAX_PROCESSES = 20;

    public const MAX_STOP = 110;

    /** The worker a process belongs to: queue_2 is queue's second. */
    public static function workerOf(string $process): string
    {
        return (string) preg_replace('/(?<=[a-z0-9])_[1-9][0-9]?$/D', '', $process);
    }

    public static function isCustom(string $worker): bool
    {
        return str_starts_with($worker, self::CUSTOM);
    }

    /**
     * The settings of a form as the agent takes them (empty = the default).
     *
     * @param  array<string, mixed>  $data  queues (a comma-separated list), processes, memory_mb, timeout, command, stop_timeout
     * @return array<string, mixed>
     *
     * @throws AgentException
     */
    public static function options(string $worker, array $data): array
    {
        $int = fn (string $key) => filled($data[$key] ?? null) ? (int) $data[$key] : null;
        if (self::isCustom($worker)) {
            return array_filter(['command' => trim((string) ($data['command'] ?? '')), 'processes' => $int('processes'), 'stop_timeout' => $int('stop_timeout')]);
        }
        if (! in_array($worker, self::TUNABLE, true)) {
            return [];
        }
        $queues = $data['queues'] ?? [];
        $queues = is_array($queues) ? $queues : (preg_split('/[\s,]+/', $queues, -1, PREG_SPLIT_NO_EMPTY) ?: []);

        return array_filter(['queues' => array_values(array_unique($queues)), 'processes' => $int('processes'), 'memory_mb' => $int('memory_mb'), 'timeout' => $int('timeout')]);
    }

    /**
     * What the site's workers are set to, by name.
     *
     * @return array<string, array<string, mixed>>
     *
     * @throws AgentException
     */
    public function list(Site $site): array
    {
        return collect($this->agent->call('worker.list', ['domain' => $site->domain])['workers'] ?? [])->keyBy('worker')->all();
    }

    /**
     * Adds a worker and prepares what it needs: Horizon and Pulse's Redis
     * ingest get the site's Valkey switched on (nothing evicted, kept on disk)
     * when it is not yet; the agent sets the app's .env (queue connection,
     * Reverb keys and addresses) before the worker starts.
     *
     * @param  string|null  $app  Celery workers: the site's Celery app (-A), null = the one it has
     * @param  array<string, mixed>  $options  see options()
     * @return array<string, mixed> agent output (unit, started)
     */
    public function create(Site $site, string $worker, ?string $app = null, array $options = []): array
    {
        $this->assertCustomAllowed($site, $worker);
        app(Limits::class)->assertCanAdd($site->client, 'workers', self::units($worker, $options));
        if (in_array($worker, self::NEEDS_VALKEY, true) && $site->valkey === null) {
            $limit = $site->client?->limit('max_valkey_mb');
            app(ManageValkey::class)->set($site, [
                'enabled' => true,
                'maxmemory_mb' => $limit === null ? 128 : min(128, (int) $limit),
                'policy' => 'noeviction',
                'persist' => true,
                'use' => $worker === 'horizon' ? ['queue'] : [],
            ]);
        }
        $params = ['domain' => $site->domain, 'worker' => $worker];
        if ($worker === 'reverb') {
            $params['public_port'] = Site::publicHttpsPort(); // where browsers reach Reverb
        }
        if (in_array($worker, self::CELERY, true) && filled($app)) {
            $params['app'] = $app;
        }
        $out = $this->agent->call('worker.create', $params + $options);
        rescue(fn () => $this->sync->handle(), report: false);

        return $out;
    }

    /**
     * Changes a worker's settings. Each process counts as a worker of the
     * client's package, so more of them need room there.
     *
     * @param  array<string, mixed>  $options  see options(); the whole set, what is missing goes back to the default
     *
     * @throws AgentException
     */
    public function set(Site $site, string $worker, array $options): void
    {
        $this->assertCustomAllowed($site, $worker);
        $more = self::units($worker, $options) - self::units($worker, $this->list($site)[$worker] ?? []);
        if ($more > 0) {
            app(Limits::class)->assertCanAdd($site->client, 'workers', $more);
        }
        $this->agent->call('worker.set', ['domain' => $site->domain, 'worker' => $worker] + $options);
        rescue(fn () => $this->sync->handle(), report: false);
    }

    /**
     * How many units the worker runs as (Celery counts its processes inside one).
     *
     * @param  array<string, mixed>  $options
     */
    private static function units(string $worker, array $options): int
    {
        return $worker === 'celery' ? 1 : max(1, (int) ($options['processes'] ?? 1));
    }

    /** A command of one's own runs for good what the console runs once: the same right. */
    private function assertCustomAllowed(Site $site, string $worker): void
    {
        if (self::isCustom($worker) && ! app(RunSiteCommands::class)->mayRunCustom($site)) {
            throw new AgentException('forbidden', __('Vlastní příkazy balíček nepovoluje (jen SSH s shellem).'), 'worker.create');
        }
    }

    public function delete(Site $site, string $worker): void
    {
        $worker = self::workerOf($worker);
        $this->agent->call('worker.delete', ['domain' => $site->domain, 'worker' => $worker]);
        rescue(fn () => $this->sync->handle(), report: false);
    }
}

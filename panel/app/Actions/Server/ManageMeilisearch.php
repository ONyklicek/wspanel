<?php

namespace App\Actions\Server;

use App\Models\AgentTask;
use App\Models\Site;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Support\AgentTasks;
use App\Support\Limits;
use Illuminate\Support\Facades\Cache;

/**
 * Meilisearch: the binary once on the server (a module), and per site its own
 * instance under the site's user, with a master key and a memory limit from
 * the client's package; its URL and key go into the site's .env.
 */
class ManageMeilisearch
{
    /** Memory choices offered (MB). */
    public const MEMORY = [256, 512, 1024, 2048, 4096];

    public function __construct(private readonly AgentClient $agent) {}

    /** @return array{installed: bool, version?: string, sites?: int} */
    public function status(): array
    {
        return Cache::remember('meilisearch.status', 30, fn () => rescue(fn () => $this->agent->call('meilisearch.status'), ['installed' => false], report: false));
    }

    public function installed(): bool
    {
        return (bool) ($this->status()['installed'] ?? false);
    }

    /** @throws AgentException */
    public function install(): AgentTask
    {
        Cache::forget('meilisearch.status');

        return AgentTasks::start($this->agent->call('meilisearch.install'), 'meilisearch.install', [
            'title' => __('Instalace Meilisearch'),
            'done' => __('Meilisearch nainstalován'),
            'body' => __('Web ho zapne v Nastavení → Meilisearch.'),
        ], self::class.'@changed', key: 'meilisearch');
    }

    /** @throws AgentException */
    public function uninstall(): AgentTask
    {
        Cache::forget('meilisearch.status');

        return AgentTasks::start($this->agent->call('meilisearch.uninstall'), 'meilisearch.uninstall', [
            'title' => __('Odinstalace Meilisearch'),
            'done' => __('Meilisearch odinstalován'),
        ], self::class.'@changed', key: 'meilisearch');
    }

    public function changed(AgentTask $task): void
    {
        Cache::forget('meilisearch.status');
    }

    /**
     * The memory choices a site's package allows.
     *
     * @return list<int>
     */
    public static function memoryOptions(Site $site): array
    {
        $limit = $site->client?->limit('max_meilisearch_mb');

        return array_values(array_filter(self::MEMORY, fn ($mb) => $limit === null || $mb <= (int) $limit));
    }

    /**
     * The site's own Meilisearch on (with this much memory) or off.
     *
     * @throws AgentException
     */
    public function set(Site $site, ?int $memoryMb, bool $wipe = false): void
    {
        if ($memoryMb !== null) {
            app(Limits::class)->assertMeilisearch($site->client, $memoryMb);
        }
        $this->agent->call('site.meilisearch', $memoryMb === null
            ? ['domain' => $site->domain, 'enabled' => false, 'wipe' => $wipe]
            : ['domain' => $site->domain, 'enabled' => true, 'maxmemory_mb' => $memoryMb]);
        $site->update(['meilisearch_mb' => $memoryMb]);
        Cache::forget('meilisearch.status');
    }
}

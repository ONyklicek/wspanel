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
 * OpenSearch: one server on 127.0.0.1 (a module), and per site a user whose
 * role reaches only the indexes with its prefix; the details go into its .env.
 */
class ManageOpenSearch
{
    /** JVM heap choices (MB). */
    public const HEAP = [512, 1024, 2048, 4096, 8192];

    public function __construct(private readonly AgentClient $agent) {}

    /** @return array{installed: bool, version?: string, health?: string, sites?: int} */
    public function status(): array
    {
        return Cache::remember('opensearch.status', 30, fn () => rescue(fn () => $this->agent->call('opensearch.status'), ['installed' => false], report: false));
    }

    public function installed(): bool
    {
        return (bool) ($this->status()['installed'] ?? false);
    }

    /** @throws AgentException */
    public function install(int $heapMb): AgentTask
    {
        Cache::forget('opensearch.status');

        return AgentTasks::start($this->agent->call('opensearch.install', ['heap_mb' => $heapMb]), 'opensearch.install', [
            'title' => __('Instalace OpenSearch'),
            'done' => __('OpenSearch nainstalován'),
            'body' => __('Web ho zapne v Nastavení → OpenSearch.'),
        ], self::class.'@changed', key: 'opensearch');
    }

    /** @throws AgentException */
    public function uninstall(): AgentTask
    {
        Cache::forget('opensearch.status');

        return AgentTasks::start($this->agent->call('opensearch.uninstall'), 'opensearch.uninstall', [
            'title' => __('Odinstalace OpenSearch'),
            'done' => __('OpenSearch odinstalován'),
        ], self::class.'@changed', key: 'opensearch');
    }

    public function changed(AgentTask $task): void
    {
        Cache::forget('opensearch.status');
    }

    /** @throws AgentException */
    public function set(Site $site, bool $enabled, bool $wipe = false): void
    {
        if ($enabled && ! $site->opensearch) {
            app(Limits::class)->assertOpenSearch($site->client);
        }
        $this->agent->call('site.opensearch', ['domain' => $site->domain, 'enabled' => $enabled, 'wipe' => $wipe]);
        $site->update(['opensearch' => $enabled]);
        Cache::forget('opensearch.status');
    }
}

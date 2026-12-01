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
 * Typesense: the binary once on the server (a module), and per site its own
 * instance under the site's user, with an API key and a memory limit from
 * the client's package; its address and key go into the site's .env.
 */
class ManageTypesense
{
    /** Memory choices offered (MB). */
    public const MEMORY = [256, 512, 1024, 2048, 4096];

    public function __construct(private readonly AgentClient $agent) {}

    /** @return array{installed: bool, version?: string, sites?: int} */
    public function status(): array
    {
        return Cache::remember('typesense.status', 30, fn () => rescue(fn () => $this->agent->call('typesense.status'), ['installed' => false], report: false));
    }

    public function installed(): bool
    {
        return (bool) ($this->status()['installed'] ?? false);
    }

    /** @throws AgentException */
    public function install(): AgentTask
    {
        Cache::forget('typesense.status');

        return AgentTasks::start($this->agent->call('typesense.install'), 'typesense.install', [
            'title' => __('Instalace Typesense'),
            'done' => __('Typesense nainstalován'),
            'body' => __('Web ho zapne v Nastavení → Typesense.'),
        ], self::class.'@changed', key: 'typesense');
    }

    /** @throws AgentException */
    public function uninstall(): AgentTask
    {
        Cache::forget('typesense.status');

        return AgentTasks::start($this->agent->call('typesense.uninstall'), 'typesense.uninstall', [
            'title' => __('Odinstalace Typesense'),
            'done' => __('Typesense odinstalován'),
        ], self::class.'@changed', key: 'typesense');
    }

    public function changed(AgentTask $task): void
    {
        Cache::forget('typesense.status');
    }

    /**
     * The memory choices a site's package allows.
     *
     * @return list<int>
     */
    public static function memoryOptions(Site $site): array
    {
        $limit = $site->client?->limit('max_typesense_mb');

        return array_values(array_filter(self::MEMORY, fn ($mb) => $limit === null || $mb <= (int) $limit));
    }

    /**
     * The site's own Typesense on (with this much memory) or off.
     *
     * @throws AgentException
     */
    public function set(Site $site, ?int $memoryMb, bool $wipe = false): void
    {
        if ($memoryMb !== null) {
            app(Limits::class)->assertTypesense($site->client, $memoryMb);
        }
        $this->agent->call('site.typesense', $memoryMb === null
            ? ['domain' => $site->domain, 'enabled' => false, 'wipe' => $wipe]
            : ['domain' => $site->domain, 'enabled' => true, 'maxmemory_mb' => $memoryMb]);
        $site->update(['typesense_mb' => $memoryMb]);
        Cache::forget('typesense.status');
    }
}

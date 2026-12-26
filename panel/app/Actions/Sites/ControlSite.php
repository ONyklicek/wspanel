<?php

namespace App\Actions\Sites;

use App\Actions\Services\SyncServices;
use App\Enums\Framework;
use App\Models\Site;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;

/**
 * Switching a site off and on, restarting it, and reading what runs for it
 * (app process, workers, scheduled tasks) and its logs.
 */
class ControlSite
{
    /** Log sources the agent knows, with labels for the UI. */
    public const LOG_SOURCES = [
        'php' => 'PHP chyby (logs/php-error.log)',
        'framework' => 'Log aplikace (laravel.log / prod.log)',
        'app' => 'Proces aplikace (journal)',
        'worker' => 'Worker (journal)',
        'task' => 'Naplánovaná úloha (journal)',
    ];

    public function __construct(
        private readonly AgentClient $agent,
        private readonly SyncServices $sync,
    ) {}

    /**
     * Database, Valkey and mail settings from the site's env file.
     *
     * @return array<string, mixed>
     *
     * @throws AgentException
     */
    public function credentials(Site $site): array
    {
        return $this->agent->call('site.credentials', ['domain' => $site->domain]);
    }

    public function enable(Site $site): void
    {
        $this->agent->call('site.enable', ['domain' => $site->domain]);
        $site->update(['enabled' => true]);
        rescue(fn () => $this->sync->handle(), report: false);
        rescue(fn () => app(CheckSiteHealth::class)->handle($site), report: false);
    }

    public function disable(Site $site): void
    {
        $this->agent->call('site.disable', ['domain' => $site->domain]);
        $site->update(['enabled' => false]);
        rescue(fn () => $this->sync->handle(), report: false);
    }

    /** @return list<string> what was restarted */
    public function restart(Site $site, bool $workers = false): array
    {
        $params = ['domain' => $site->domain];
        if ($workers) {
            $params['workers'] = true;
        }
        $out = $this->agent->call('site.restart', $params);
        rescue(fn () => $this->sync->handle(), report: false);

        return $out['restarted'] ?? [];
    }

    /**
     * The restart run by the queue worker (AgentTasks::queue): a Node app
     * switches slots and workers finish their jobs, which takes a while.
     *
     * @return array{body: string|null}
     */
    public function restartQueued(Site $site, bool $workers = false): array
    {
        $done = $this->restart($site, $workers);

        return ['body' => $done === [] ? null : implode(', ', $done)];
    }

    /**
     * Live state of the site's app process, workers and tasks.
     *
     * @return list<array<string, mixed>>
     */
    public function processes(Site $site): array
    {
        return $this->agent->call('site.processes', ['domain' => $site->domain])['processes'] ?? [];
    }

    /** Starts, stops or restarts one process (the app or a worker). */
    public function control(Site $site, string $kind, string $name, string $action): void
    {
        abort_unless(in_array($action, ['start', 'stop', 'restart', 'reset'], true), 400);
        $params = match ($kind) {
            'app' => ['service' => 'app', 'domain' => $site->domain],
            'valkey' => ['service' => 'site-valkey', 'domain' => $site->domain],
            'task' => ['service' => 'task', 'domain' => $site->domain, 'worker' => $name],
            default => ['service' => 'worker', 'domain' => $site->domain, 'worker' => $name],
        };
        try {
            $this->agent->call("service.{$action}", $params);
        } finally {
            rescue(fn () => $this->sync->handle(), report: false);
        }
    }

    /**
     * The logs a site of this kind has: source => label.
     *
     * @return array<string, string>
     */
    public function logSources(Site $site): array
    {
        $sources = [];
        if (! $site->mode->isApp()) {
            $sources['php'] = __('PHP chyby');
        }
        if (in_array($site->framework, [Framework::Laravel, Framework::Symfony], true)) {
            $sources['framework'] = $site->framework === Framework::Laravel ? __('Laravel (laravel.log)') : __('Symfony (prod.log)');
        }
        if ($site->services()->where('type', 'app')->exists()) {
            $sources['app'] = __('Proces aplikace');
        }

        return $sources;
    }

    /** @return array{text: string, missing?: bool, file?: string, unit?: string} */
    public function logs(Site $site, string $source, ?string $name = null, int $lines = 300): array
    {
        $params = ['domain' => $site->domain, 'source' => $source, 'lines' => $lines];
        if ($name !== null && $name !== '') {
            $params['name'] = $name;
        }

        return $this->agent->call('site.logs', $params);
    }
}

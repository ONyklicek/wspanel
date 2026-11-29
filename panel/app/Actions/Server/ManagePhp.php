<?php

namespace App\Actions\Server;

use App\Actions\Sites\ChangeRuntime;
use App\Enums\SiteMode;
use App\Models\AgentTask;
use App\Models\Site;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Support\AgentTasks;
use App\Support\RuntimeLifecycle;
use Illuminate\Support\Facades\Cache;

/**
 * PHP versions on the server and their extensions (apt packages from
 * packages.sury.org), plus what FrankenPHP has built in.
 */
class ManagePhp
{
    public function __construct(private readonly AgentClient $agent) {}

    /**
     * @return array{versions: list<array{version: string, installed: bool, default: bool, extensions: list<string>, available: list<string>}>, installable: list<string>, frankenphp: array<string, mixed>}
     *
     * @throws AgentException
     */
    public function status(): array
    {
        return $this->agent->call('php.status');
    }

    /**
     * Installs or removes an extension (apt), in the background.
     *
     * @throws AgentException
     */
    public function extension(string $version, string $extension, string $action): AgentTask
    {
        $job = $this->agent->call('php.extension', ['version' => $version, 'extension' => $extension, 'action' => $action]);

        return AgentTasks::start($job, 'php.extension', [
            'title' => $action === 'install' ? __('PHP :version: instalace :extension', ['version' => $version, 'extension' => $extension])
                : __('PHP :version: odebrání :extension', ['version' => $version, 'extension' => $extension]),
            'done' => "PHP {$version}: {$extension} ".($action === 'install' ? __('nainstalováno') : __('odebráno')),
        ], key: 'php');
    }

    /** @throws AgentException */
    public function install(string $version): AgentTask
    {
        $job = $this->agent->call('php.install', ['version' => $version]);

        return AgentTasks::start($job, 'php.install', [
            'title' => __('Instalace PHP :version', ['version' => $version]),
            'done' => __('PHP :version nainstalováno', ['version' => $version]),
            'body' => __('Weby ho zvolí v Nastavení → Běh a PHP → Verze.'),
        ], self::class.'@versionsChanged', key: 'php');
    }

    /**
     * Takes a PHP version off the server (the agent refuses the panel's own
     * PHP and a version sites still run on).
     *
     * @throws AgentException
     */
    public function remove(string $version): AgentTask
    {
        $job = $this->agent->call('php.remove', ['version' => $version]);

        return AgentTasks::start($job, 'php.remove', [
            'title' => __('Odebrání PHP :version', ['version' => $version]),
            'done' => __('PHP :version odebráno', ['version' => $version]),
        ], self::class.'@versionsChanged', key: 'php');
    }

    /**
     * Moves every classic site on one PHP version to another, each in the
     * background as its own version change (a new FPM pool, checked before
     * the old one goes).
     *
     * @return list<string> the domains moved
     */
    public function moveSites(string $from, string $to): array
    {
        $moved = [];
        foreach (Site::acrossClients()->where('mode', SiteMode::Classic)->where('php_version', $from)->orderBy('domain')->get() as $site) {
            app(ChangeRuntime::class)->queueSetVersion($site, $to);
            $moved[] = $site->domain;
        }

        return $moved;
    }

    public function versionsChanged(AgentTask $task): void
    {
        Cache::forget('agent.sys.versions');
        RuntimeLifecycle::forgetInstalled();
    }
}

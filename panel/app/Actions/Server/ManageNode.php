<?php

namespace App\Actions\Server;

use App\Actions\Sites\ChangeRuntime;
use App\Enums\SiteMode;
use App\Models\AgentTask;
use App\Models\Setting;
use App\Models\Site;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Support\AgentTasks;
use App\Support\RuntimeLifecycle;
use Illuminate\Support\Facades\Cache;

/**
 * Node.js majors on the server (fnm in /opt/fnm), for Node sites, Inertia
 * SSR and the sites' shells: added and removed from Server → Moduly as
 * install.sh --node= does.
 */
class ManageNode
{
    /** The oldest major offered (the agent refuses older ones). */
    private const OLDEST = 14;

    public function __construct(private readonly AgentClient $agent) {}

    /**
     * Majors that can be added: the LTS lines, newest first; those out of
     * support too, marked (RuntimeLifecycle::named).
     *
     * @param  list<string>  $installed
     * @return list<string>
     */
    public static function installable(array $installed): array
    {
        $cycles = (array) (Setting::get(RuntimeLifecycle::SETTING)['products']['node'] ?? []);
        $offered = $cycles === [] ? array_map(strval(...), array_keys(RuntimeLifecycle::KNOWN['node'])) : collect($cycles)
            ->filter(fn ($c, $major) => ($c['lts'] ?? false) && (int) $major >= self::OLDEST)
            ->keys()->map(fn ($k) => (string) $k)->all();

        return collect($offered)->diff($installed)->sortDesc(SORT_NATURAL)->values()->all();
    }

    /**
     * Majors that can go: not the newest (the shells' and the panel's), and
     * none a site runs on.
     *
     * @param  list<string>  $installed  in any order
     * @return list<string>
     */
    public static function removable(array $installed): array
    {
        $used = Site::acrossClients()->whereNotNull('node_version')->distinct()->pluck('node_version')->all();

        return collect($installed)->map(fn ($v) => (string) $v)->sort(SORT_NATURAL)->slice(0, -1)->diff($used)->values()->all();
    }

    /** @throws AgentException */
    public function install(string $version): AgentTask
    {
        $job = $this->agent->call('node.install', ['version' => $version]);

        return AgentTasks::start($job, 'node.install', [
            'title' => __('Instalace Node.js :version', ['version' => $version]),
            'done' => __('Node.js :version nainstalován', ['version' => $version]),
            'body' => __('Weby ho zvolí v Nastavení → Běh a PHP → Verze.'),
        ], self::class.'@versionsChanged', key: 'node');
    }

    /** @throws AgentException */
    public function remove(string $version): AgentTask
    {
        $job = $this->agent->call('node.remove', ['version' => $version]);

        return AgentTasks::start($job, 'node.remove', [
            'title' => __('Odebrání Node.js :version', ['version' => $version]),
            'done' => __('Node.js :version odebrán', ['version' => $version]),
        ], self::class.'@versionsChanged', key: 'node');
    }

    /**
     * Moves every Node site on one major to another, each in the background
     * as its own version change.
     *
     * @return list<string> the domains moved
     */
    public function moveSites(string $from, string $to): array
    {
        $moved = [];
        foreach (Site::acrossClients()->where('mode', SiteMode::Node)->where('node_version', $from)->orderBy('domain')->get() as $site) {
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

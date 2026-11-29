<?php

namespace App\Actions\Server;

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
    /** Offered when the end-of-life data has not been fetched yet. */
    public const FALLBACK = ['22', '24', '26'];

    public function __construct(private readonly AgentClient $agent) {}

    /**
     * Majors that can be added: the supported LTS lines, newest first.
     *
     * @param  list<string>  $installed
     * @return list<string>
     */
    public static function installable(array $installed): array
    {
        $cycles = (array) (Setting::get(RuntimeLifecycle::SETTING)['products']['node'] ?? []);
        $offered = $cycles === [] ? self::FALLBACK : collect($cycles)
            ->filter(fn ($c, $major) => ($c['lts'] ?? false) && ($c['maintained'] ?? false) && (int) $major >= 18)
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

    public function versionsChanged(AgentTask $task): void
    {
        Cache::forget('agent.sys.versions');
        RuntimeLifecycle::forgetInstalled();
    }
}

<?php

namespace App\Actions\Server;

use App\Models\AgentTask;
use App\Models\Site;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Support\AgentTasks;
use Illuminate\Support\Facades\Cache;

/**
 * Printing (CUPS): one print server on this server (a module), its printers,
 * their jobs, sharing to the office network, and per site the printers it
 * may use (lp as the site's own user; PRINTER in its .env).
 */
class ManageCups
{
    public function __construct(private readonly AgentClient $agent) {}

    /** @return array{installed: bool, running?: bool, version?: string, printers?: int, sites?: int, shared?: bool, subnets?: list<string>} */
    public function status(): array
    {
        return Cache::remember('cups.status', 30, fn () => rescue(fn () => $this->agent->call('cups.status'), ['installed' => false], report: false));
    }

    public function installed(): bool
    {
        return (bool) ($this->status()['installed'] ?? false);
    }

    /** @throws AgentException */
    public function install(): AgentTask
    {
        Cache::forget('cups.status');

        return AgentTasks::start($this->agent->call('cups.install'), 'cups.install', [
            'title' => __('Instalace tisku (CUPS)'),
            'done' => __('Tisk (CUPS) nainstalován'),
            'body' => __('Tiskárny přidáte v Server → Tisk.'),
        ], self::class.'@changed', key: 'cups');
    }

    /** @throws AgentException */
    public function uninstall(): AgentTask
    {
        Cache::forget('cups.status');

        return AgentTasks::start($this->agent->call('cups.uninstall'), 'cups.uninstall', [
            'title' => __('Odinstalace tisku (CUPS)'),
            'done' => __('Tisk (CUPS) odinstalován'),
        ], self::class.'@changed', key: 'cups');
    }

    public function changed(AgentTask $task): void
    {
        Cache::forget('cups.status');
    }

    /**
     * @return array{printers: list<array<string, mixed>>, shared: bool, subnets: list<string>}
     *
     * @throws AgentException
     */
    public function printers(): array
    {
        return $this->agent->call('cups.printers') + ['printers' => [], 'shared' => false, 'subnets' => []];
    }

    /** @return list<string> the printers' names, for the site's choice */
    public function printerNames(): array
    {
        return array_values(array_map(fn (array $p) => (string) $p['name'], rescue(fn () => $this->printers()['printers'], [], report: false)));
    }

    /** Looks for printers on the network and on USB, in the background. */
    public function discover(): AgentTask
    {
        return AgentTasks::start($this->agent->call('cups.discover'), 'cups.discover', [
            'title' => __('Hledání tiskáren'),
            'done' => __('Hledání tiskáren dokončeno'),
        ], self::class.'@discovered', key: 'cups-discover');
    }

    public function discovered(AgentTask $task): void
    {
        Cache::put('cups.discovered', ['devices' => $task->output['devices'] ?? [], 'at' => $task->output['at'] ?? time()], now()->addDay());
    }

    /** @return array{devices: list<array<string, string>>, at: int}|null what the last search found */
    public function lastDiscovery(): ?array
    {
        return Cache::get('cups.discovered');
    }

    /**
     * @return array{drivers: list<array{name: string, model: string}>, packages: list<string>, installed: list<string>}
     *
     * @throws AgentException
     */
    public function drivers(string $query): array
    {
        return $this->agent->call('cups.drivers', ['query' => $query]);
    }

    /** @throws AgentException */
    public function installDriver(string $package): AgentTask
    {
        return AgentTasks::start($this->agent->call('cups.driver_install', ['package' => $package]), 'cups.driver_install', [
            'title' => __('Instalace ovladačů :package', ['package' => $package]),
            'done' => __('Ovladače :package nainstalovány', ['package' => $package]),
        ], key: 'cups-driver');
    }

    /**
     * A printer; a driverless one is asked what it can do, in the background.
     *
     * @param  array{name: string, uri: string, model?: string, info?: string, location?: string, default?: bool, shared?: bool}  $printer
     *
     * @throws AgentException
     */
    public function add(array $printer): AgentTask
    {
        return AgentTasks::start($this->agent->call('cups.printer_add', $printer), 'cups.printer_add', [
            'title' => __('Přidání tiskárny :name', ['name' => $printer['name']]),
            'done' => __('Tiskárna :name přidána', ['name' => $printer['name']]),
        ], self::class.'@changed', key: 'cups-printer');
    }

    /**
     * @param  array{info: string, location: string, shared: bool, default: bool}  $data
     *
     * @throws AgentException
     */
    public function update(string $name, array $data): void
    {
        $this->agent->call('cups.printer_update', ['name' => $name] + $data);
    }

    /**
     * pause | resume | accept | reject
     *
     * @throws AgentException
     */
    public function setState(string $name, string $action, string $reason = ''): void
    {
        $this->agent->call('cups.printer_state', ['name' => $name, 'action' => $action, 'reason' => $reason]);
    }

    /**
     * The printer goes, and the sites that had it lose it.
     *
     * @throws AgentException
     */
    public function remove(string $name): void
    {
        $this->agent->call('cups.printer_remove', ['name' => $name]);
        Site::acrossClients()->whereNotNull('printers')->get()->each(function (Site $site) use ($name) {
            $left = array_values(array_filter($site->printers ?? [], fn ($p) => $p !== $name));
            if ($left !== $site->printers) {
                $site->update(['printers' => $left === [] ? null : $left]);
            }
        });
        Cache::forget('cups.status');
    }

    /** @throws AgentException */
    public function testPage(string $name): string
    {
        return (string) ($this->agent->call('cups.printer_test', ['name' => $name])['job'] ?? '');
    }

    /**
     * @return list<array{id: string, printer: string, user: string, site?: string, size: int, submitted?: int, when: string, state: string}>
     *
     * @throws AgentException
     */
    public function jobs(string $which = 'active'): array
    {
        return $this->agent->call('cups.jobs', ['which' => $which])['jobs'] ?? [];
    }

    /**
     * cancel | hold | release | restart
     *
     * @throws AgentException
     */
    public function job(string $id, string $action): void
    {
        $this->agent->call('cups.job', ['id' => $id, 'action' => $action]);
    }

    /** @throws AgentException */
    public function cancelAll(string $printer): void
    {
        $this->agent->call('cups.job', ['printer' => $printer, 'action' => 'cancel_all']);
    }

    /**
     * @param  list<string>  $subnets
     *
     * @throws AgentException
     */
    public function sharing(bool $enabled, array $subnets): void
    {
        $this->agent->call('cups.sharing', ['enabled' => $enabled, 'subnets' => array_values($subnets)]);
        Cache::forget('cups.status');
    }

    /**
     * The printers the site may use, its default one first.
     *
     * @param  list<string>  $printers
     *
     * @throws AgentException
     */
    public function setSite(Site $site, array $printers, ?string $default = null): void
    {
        $printers = array_values(array_unique($printers));
        $default = in_array($default, $printers, true) ? $default : ($printers[0] ?? null);
        $out = $this->agent->call('site.printing', ['domain' => $site->domain, 'printers' => $printers, 'default' => (string) $default]);
        $default = (string) ($out['default'] ?? $default);
        $ordered = $printers === [] ? null : array_values(array_unique([$default, ...$printers]));
        $site->update(['printers' => $ordered]);
        Cache::forget('cups.status');
    }
}

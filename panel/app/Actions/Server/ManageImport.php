<?php

namespace App\Actions\Server;

use App\Actions\Clients\ManageClients;
use App\Actions\Databases\ManageDatabases;
use App\Actions\Sites\CreateSite;
use App\Actions\Sites\ManageEdge;
use App\Actions\Sites\ManageValkey;
use App\Enums\SiteStatus;
use App\Jobs\TransferSiteJob;
use App\Models\Client;
use App\Models\Database;
use App\Models\Site;
use App\Models\SiteTransfer;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Agent\SystemInfo;
use App\Support\DomainOwnership;

/**
 * Server → Přenos webů → Z jiného serveru: sites move in over SSH from a
 * server with cPanel/WHM, Plesk, DirectAdmin, HestiaCP or ISPConfig, or one
 * without a panel. This server's key goes into the other server's
 * authorized_keys, its host key is confirmed once, a probe lists its sites
 * (documents, aliases, the database each one's configuration names, cron
 * jobs), and each chosen site goes through ManageTransfer's steps: created
 * here, files into a release, databases dumped there and restored here, a
 * WordPress pointed at its new database, Redis keys. Sync again until DNS
 * points here, then finish.
 */
class ManageImport
{
    public const PANELS = [
        'cpanel' => 'cPanel/WHM', 'plesk' => 'Plesk', 'directadmin' => 'DirectAdmin', 'hestia' => 'HestiaCP',
        'ispconfig' => 'ISPConfig', 'none' => 'server bez panelu',
    ];

    public function __construct(private readonly AgentClient $agent) {}

    public function publicKey(): string
    {
        return (string) ($this->agent->call('import.key')['public_key'] ?? '');
    }

    /**
     * The other server: its host key until confirmed, then its sites.
     *
     * @return array<string, mixed>
     */
    public function probe(string $host, int $port, string $user, ?string $trust = null): array
    {
        return $this->agent->call('import.probe', array_filter(['host' => trim($host), 'port' => $port, 'user' => trim($user), 'trust' => $trust]));
    }

    /**
     * One site of a server without a panel.
     *
     * @return array<string, mixed>
     */
    public function probeSite(string $host, int $port, string $user, string $domain, string $path): array
    {
        return $this->agent->call('import.probe_site', ['host' => trim($host), 'port' => $port, 'user' => trim($user), 'domain' => strtolower(trim($domain)), 'path' => rtrim(trim($path), '/')]);
    }

    public function forget(string $host, int $port, string $user): void
    {
        $this->agent->call('import.forget', ['host' => trim($host), 'port' => $port, 'user' => trim($user)]);
    }

    /**
     * Starts moving the chosen sites here.
     *
     * @param  array{host: string, port: int, user: string}  $ssh
     * @param  array<string, mixed>  $probe  what import.probe answered (its sites, dump method, Redis)
     * @param  list<string>  $domains
     * @param  array{clients?: bool, redis?: bool, php?: ?string}  $options
     * @return list<SiteTransfer>
     */
    public function begin(array $ssh, array $probe, array $domains, array $options = []): array
    {
        app(ManageMirror::class)->assertServes();
        $sites = collect($probe['sites'] ?? [])->keyBy('domain');
        $started = [];
        foreach (array_unique($domains) as $domain) {
            $s = $sites[$domain] ?? throw new AgentException('not_found', __('Na serveru :host web :domain není.', ['host' => $ssh['host'], 'domain' => $domain]), 'panel');
            if (Site::acrossClients()->where('domain', $domain)->exists() || SiteTransfer::query()->where('domain', $domain)->whereNot('status', 'failed')->exists()) {
                throw new AgentException('conflict', __('Web :domain už na tomto serveru je (nebo se přenáší).', ['domain' => $domain]), 'panel');
            }
            SiteTransfer::query()->where('domain', $domain)->where('status', 'failed')->whereNull('site_id')->delete();
            $t = SiteTransfer::create([
                'domain' => $domain, 'kind' => 'ssh',
                'source' => $ssh['host'] === ManageTakeover::LOCAL['host'] ? __('tento server') : $ssh['user'].'@'.$ssh['host'].($ssh['port'] !== 22 ? ':'.$ssh['port'] : ''),
                'status' => 'queued', 'phase' => 'copy', 'step' => 0, 'original_tls' => 'auto',
                'plan' => ['import_client', 'import_site'],
                'blueprint' => [
                    'ssh' => ['host' => $ssh['host'], 'port' => (int) $ssh['port'], 'user' => $ssh['user']],
                    'panel' => $probe['panel'] ?? 'none', 'dump' => $probe['dump'] ?? 'app', 'site' => $s,
                    'redis_port' => ($options['redis'] ?? false) ? (int) ($probe['redis_port'] ?? 0) : 0,
                    'clients' => (bool) ($options['clients'] ?? true), 'php' => $options['php'] ?? null,
                    'crons' => collect($probe['crons'] ?? [])->where('account', $s['account'] ?? '')->pluck('line')->values()->all(),
                    'accounts' => collect($probe['sites'] ?? [])->pluck('account')->filter()->unique()->values()->all(),
                ],
            ]);
            TransferSiteJob::dispatch($t->id);
            $started[] = $t;
        }

        return $started;
    }

    /** @return list<string> the steps after the site exists, for a first copy or a sync */
    public static function plan(SiteTransfer $t, bool $first): array
    {
        $bp = $t->blueprint;
        $dbs = collect($bp['dbmap'] ?? [])->map(fn ($local, $key) => 'import_db:'.$key)->values()->all();

        return [
            $first ? 'import_files_env' : 'import_files',
            ...($first ? ['import_dbs'] : []),
            ...$dbs,
            'import_config',
            ...(($bp['redis_port'] ?? 0) > 0 ? [$first ? 'import_kv' : 'import_kv_replace'] : []),
            'restart',
        ];
    }

    /**
     * One step of an import (ManageTransfer runs them): null when done, or
     * the agent job it started.
     *
     * @throws AgentException
     */
    public function perform(SiteTransfer $t, string $name, ?string $arg): ?string
    {
        return match ($name) {
            'import_client' => $this->stepClient($t),
            'import_site' => $this->stepSite($t),
            'import_files_env' => $this->pullFiles($t, true),
            'import_files' => $this->pullFiles($t, false),
            'import_dbs' => $this->stepDatabases($t),
            'import_db' => $this->pullDB($t, (string) $arg),
            'import_config' => $this->fixConfig($t),
            'import_kv' => $this->pullKV($t, false),
            'import_kv_replace' => $this->pullKV($t, true),
            default => throw new AgentException('invalid', __('Neznámý krok přenosu: ').$name, 'panel'),
        };
    }

    /** @return array<string, mixed> */
    private function ssh(SiteTransfer $t): array
    {
        return $t->blueprint['ssh'];
    }

    /** The client the account becomes (when asked for): found by name, or made. */
    private function stepClient(SiteTransfer $t): ?string
    {
        $bp = $t->blueprint;
        $account = (string) ($bp['site']['account'] ?? '');
        if (! ($bp['clients'] ?? false) || $account === '' || $account === 'root') {
            return null;
        }
        $client = Client::query()->where('name', $account)->first();
        if ($client === null) {
            $client = Client::create(['name' => $account, 'notes' => __('Přeneseno z :source', ['source' => $t->source])]);
            app(ManageClients::class)->applyToServer($client);
            $t->note(__('Klient :name byl založen podle účtu na zdrojovém serveru (bez přihlášení do panelu).', ['name' => $account]));
        }
        $bp['client_id'] = $client->id;
        $t->update(['blueprint' => $bp, 'notes' => $t->notes]);

        return null;
    }

    /** The site (internal certificate until DNS points here), its aliases, and the rest of the plan. */
    private function stepSite(SiteTransfer $t): ?string
    {
        $bp = $t->blueprint;
        $s = $bp['site'];
        // What this server has (PHP versions, database engines), asked so that
        // an agent out of reach fails the step (retried) rather than reading as
        // "none installed": the databases would be left out and a copy from
        // this server itself kept using the original ones.
        $installed = app(SystemInfo::class)->versions()['db_engines'] ?? [];
        $site = $t->site_id !== null ? $t->site : null;
        if ($site === null) {
            $versions = array_keys(app(SystemInfo::class)->phpVersionOptions());
            $php = $bp['php'] ?? null;
            if ($php === null || ! in_array($php, $versions, true)) {
                $php = in_array($s['php'] ?? '', $versions, true) ? $s['php'] : (collect($versions)->sort(SORT_NATURAL)->last() ?? app(SystemInfo::class)->defaultPhpVersion());
            }
            if (($s['php'] ?? '') !== '' && $php !== $s['php']) {
                $t->note(__('Zdroj měl PHP :from, web tu běží na PHP :to (jinou verzi doinstalujete v Server → PHP).', ['from' => $s['php'], 'to' => $php]));
            }
            $create = app(CreateSite::class);
            $site = $create->register(array_filter([
                'domain' => $s['domain'], 'framework' => $s['framework'] === 'laravel' ? 'laravel' : 'php', 'mode' => 'classic',
                'php_version' => $php, 'client_id' => $bp['client_id'] ?? null, 'tls' => 'internal',
            ], fn ($v) => $v !== null));
            $t->update(['site_id' => $site->id]);
            $create->provision($site);
            $site->refresh();
        }
        if ($site->status === SiteStatus::Failed) {
            throw new AgentException('op_failed', __('Web se nepodařilo založit: ').$site->last_error, 'panel');
        }
        $aliases = collect($s['aliases'] ?? [])->reject(fn ($a) => Site::hostTaken($a, $site->id) || DomainOwnership::takenByAnother($a, $site->client_id))->values()->all();
        if ($aliases !== [] && ($site->edge_settings['aliases'] ?? []) === []) {
            app(ManageEdge::class)->set($site, ['aliases' => $aliases] + ManageEdge::formData($site));
        }
        if (count($aliases) < count($s['aliases'] ?? [])) {
            $t->note(__('Některé aliasy už tu patří jinému webu a nepřidaly se.'));
        }
        foreach ($bp['crons'] ?? [] as $line) {
            $t->note(__('Cron na zdroji: :line (přidejte ho ve webu → Cron, s cestami tohoto serveru)', ['line' => $line]));
        }
        if (! empty($s['mailboxes'])) {
            $t->note(__('Doména má na zdroji :n poštovních schránek: přeneste je přes Pošta → Externí schránky, nebo je založte tady.', ['n' => $s['mailboxes']]));
        }
        if ($s['framework'] === 'laravel') {
            $t->note(__('Laravel: workery (fronta, scheduler) zapněte ve webu → Workery.'));
        }
        // The databases this site's configuration names, and their names here.
        $dbmap = [];
        $prefix = (string) ($s['account'] ?? '');
        foreach ($s['databases'] ?? [] as $d) {
            if (! in_array($d['engine'], $installed, true)) {
                $t->note(__('Databáze :name je :engine, který tu není nainstalovaný (Server → Moduly).', ['name' => $d['name'], 'engine' => $d['engine']]));

                continue;
            }
            // From this server itself: never a database the panel already manages.
            // (One the panel only lists, found on the server and owned by nobody, is the site's own.)
            if (ManageTakeover::isLocal($t) && Database::acrossClients()->where('engine', $d['engine'])->where('name', $d['name'])
                ->where(fn ($q) => $q->whereNotNull('site_id')->orWhereNotNull('client_id'))->exists()) {
                $t->note(__('Databáze :name už patří webu v panelu a nepřenesla se.', ['name' => $d['name']]));

                continue;
            }
            $base = $prefix !== '' && str_starts_with($d['name'], $prefix.'_') ? substr($d['name'], strlen($prefix) + 1) : $d['name'];
            $base = strtolower((string) preg_replace('/[^A-Za-z0-9_]/', '_', $base));
            $dbmap[$d['engine'].':'.$d['name']] = ['engine' => $d['engine'], 'remote' => $d['name'], 'base' => substr($base !== '' ? $base : 'db', 0, 32)];
        }
        $bp['dbmap'] = $dbmap;
        $t->update(['blueprint' => $bp, 'notes' => $t->notes]);
        $t->refresh();
        $t->update(['plan' => ['import_client', 'import_site', ...self::plan($t, true)]]);

        return null;
    }

    private function pullFiles(SiteTransfer $t, bool $first): ?string
    {
        $s = $t->blueprint['site'];
        $laravel = $s['framework'] === 'laravel';

        return $this->job('import.pull_files', $this->ssh($t) + [
            'domain' => $t->domain, 'path' => $laravel ? $s['project'] : $s['path'], 'layout' => $laravel ? 'laravel' : 'docroot', 'env_file' => $first,
            'account' => (string) ($s['account'] ?? ''),
        ]);
    }

    /** The site's databases here (its credentials go to its env; the first one named last). */
    private function stepDatabases(SiteTransfer $t): ?string
    {
        $bp = $t->blueprint;
        $site = $t->site;
        foreach (array_reverse($bp['dbmap'] ?? [], true) as $key => $d) {
            if (isset($d['local'])) {
                continue;
            }
            $out = ManageTakeover::isLocal($t) ? $this->createBeside($d, $site) : app(ManageDatabases::class)->create($d['engine'], $d['base'], $site);
            $bp['dbmap'][$key]['local'] = $out['database']->name;
            $t->update(['blueprint' => $bp]);
        }

        return null;
    }

    /**
     * From this server itself the database is copied beside the original,
     * which keeps serving until the switch: a name of its own (blogdb_2 when
     * blogdb is the original, or taken).
     *
     * @param  array{engine: string, remote: string, base: string}  $d
     * @return array{database: Database, password: ?string}
     */
    private function createBeside(array $d, Site $site): array
    {
        for ($n = 1; $n <= 9; $n++) {
            $base = $n === 1 ? $d['base'] : substr($d['base'], 0, 29).'_'.$n;
            if (ManageDatabases::nameFor($site->client, $base) === $d['remote']) {
                continue;
            }
            try {
                return app(ManageDatabases::class)->create($d['engine'], $base, $site);
            } catch (AgentException $e) {
                if ($e->errorCode !== 'conflict') {
                    throw $e;
                }
            }
        }
        throw new AgentException('conflict', __('Pro kopii databáze :name se nenašel volný název.', ['name' => $d['remote']]), 'panel');
    }

    private function pullDB(SiteTransfer $t, string $key): ?string
    {
        $bp = $t->blueprint;
        $d = $bp['dbmap'][$key] ?? throw new AgentException('not_found', __('Neznámá databáze přenosu: ').$key, 'panel');
        $method = $d['engine'] === 'postgresql' ? 'root' : ($bp['dump'] ?: 'app');

        return $this->job('import.pull_db', $this->ssh($t) + [
            'engine' => $d['engine'], 'method' => $method, 'remote' => $d['remote'], 'name' => $d['local'], 'config' => (string) ($bp['site']['config'] ?? ''),
            'account' => (string) ($bp['site']['account'] ?? ''), 'accounts' => $bp['accounts'] ?? [],
        ]);
    }

    private function fixConfig(SiteTransfer $t): ?string
    {
        $out = $this->agent->call('import.fix_config', ['domain' => $t->domain]);
        if ($t->site !== null) {
            app(ManagePgvector::class)->syncSite($t->site);
        }
        if (($out['wp_config'] ?? false) === true) {
            $t->note(__('WordPress: wp-config.php ukazuje na databázi tohoto serveru.'));
            $t->save();
        }

        return null;
    }

    private function pullKV(SiteTransfer $t, bool $replace): ?string
    {
        $site = $t->site;
        if ($site->valkey === null) {
            app(ManageValkey::class)->set($site, ['enabled' => true, 'maxmemory_mb' => 128, 'policy' => 'noeviction', 'persist' => true]);
        }

        return $this->job('import.pull_kv', $this->ssh($t) + ['domain' => $t->domain, 'redis_port' => (int) $t->blueprint['redis_port'], 'replace' => $replace]);
    }

    /** @param  array<string, mixed>  $params */
    private function job(string $op, array $params): ?string
    {
        return $this->agent->call($op, $params)['job_id'] ?? null;
    }
}

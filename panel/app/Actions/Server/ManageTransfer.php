<?php

namespace App\Actions\Server;

use App\Actions\Clients\ManageClients;
use App\Actions\Mail\ManageMail;
use App\Actions\ManageCronJobs;
use App\Actions\Sites\ControlSite;
use App\Actions\Sites\CreateSite;
use App\Actions\Sites\ManageDeploys;
use App\Actions\Sites\ManageEdge;
use App\Actions\Sites\ManageEnvironment;
use App\Actions\Sites\ManagePhpProcesses;
use App\Actions\Sites\ManagePhpSettings;
use App\Actions\Sites\ManageSitePhp;
use App\Actions\Sites\ManageSsh;
use App\Actions\Sites\ManageTls;
use App\Actions\Sites\ManageValkey;
use App\Actions\Sites\ManageWebRules;
use App\Actions\Sites\ManageWorkers;
use App\Actions\System\ManagePublicAddress;
use App\Enums\SiteMode;
use App\Enums\SiteStatus;
use App\Jobs\TransferSiteJob;
use App\Models\Client;
use App\Models\Database;
use App\Models\Package;
use App\Models\Service;
use App\Models\Site;
use App\Models\SiteTransfer;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Agent\AgentJobs;
use App\Support\CurrentClient;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Server → Přenos webů: sites move here from another WSPanel server.
 *
 * The source offers a transfer for this server's address (a one-time code);
 * this server connects with the code and lists the source's sites. Each site
 * chosen goes through phases of steps, run by the queue a step at a time
 * (TransferSiteJob): a step either finishes at once or starts an agent job
 * and the next run checks on it, so a copy of many gigabytes never holds the
 * queue worker. A failed step is retried from where it stopped.
 *
 *  - copy: the client (and its panel logins) and package, the site with an
 *    internal certificate, its databases (same names and password hashes:
 *    the application's configuration stays valid), its files with .env, the
 *    data, then its settings, Valkey keys, services, workers and cron jobs.
 *  - sync (again, any time): files, databases and keys once more.
 *  - switch: the source shows its maintenance page, a last sync, then the
 *    source passes the site's requests on to this server (checking its
 *    certificate against this server's local CA) until DNS points here.
 *  - finish: once DNS points here, the site gets its own certificate again.
 */
class ManageTransfer
{
    public const DEFAULT_PORT = 7444;

    /** Step → what it does, for the page. */
    public const STEPS = [
        'client' => 'klient a balíček',
        'site' => 'založení webu',
        'databases' => 'založení databází',
        'files_env' => 'soubory',
        'files' => 'soubory',
        'db' => 'databáze',
        'settings' => 'nastavení webu',
        'extensions' => 'rozšíření PHP',
        'valkey' => 'Valkey/Redis',
        'kv' => 'klíče Valkey/Redis',
        'kv_replace' => 'klíče Valkey/Redis',
        'services' => 'vyhledávání a fronty',
        'workers' => 'workery',
        'cron' => 'cron',
        'restart' => 'restart webu',
        'maintenance_on' => 'stránka údržby na zdroji',
        'move' => 'přesměrování zdroje sem',
        'import_client' => 'klient',
        'import_site' => 'založení webu',
        'import_files_env' => 'soubory',
        'import_files' => 'soubory',
        'import_dbs' => 'založení databází',
        'import_db' => 'databáze',
        'import_config' => 'konfigurace aplikace',
        'import_kv' => 'klíče Redis',
        'import_kv_replace' => 'klíče Redis',
    ];

    public function __construct(private readonly AgentClient $agent, private readonly AgentJobs $jobs) {}

    /** @return array<string, mixed> */
    public function status(): array
    {
        return $this->agent->call('transfer.status');
    }

    /**
     * The source's side: a code for the new server's address.
     *
     * @return array{code: string, port: int, allow: string, expires: string}
     */
    public function offer(string $allow, int $port = self::DEFAULT_PORT): array
    {
        return $this->agent->call('transfer.offer', ['allow' => trim($allow), 'port' => $port]);
    }

    /** @return array<string, mixed> */
    public function revoke(?string $nodeId = null): array
    {
        return $this->agent->call('transfer.revoke', ['node_id' => (string) $nodeId]);
    }

    /** @return array<string, mixed> */
    public function connect(string $address, int $port, string $code): array
    {
        Cache::forget('transfer.sites');

        return $this->agent->call('transfer.connect', ['address' => trim($address), 'port' => $port, 'code' => strtoupper(trim($code))]);
    }

    /** @return array<string, mixed> */
    public function disconnect(): array
    {
        if (SiteTransfer::query()->whereIn('status', ['queued', 'running'])->exists()) {
            throw new AgentException('conflict', __('Některý přenos ještě běží.'), 'panel');
        }
        Cache::forget('transfer.sites');

        return $this->agent->call('transfer.disconnect');
    }

    /** @return array<string, mixed> */
    public function source(): array
    {
        return $this->agent->call('transfer.hello');
    }

    /**
     * The source's sites, each with what this server knows of it.
     *
     * @return list<array<string, mixed>>
     */
    public function sourceSites(bool $fresh = false): array
    {
        if ($fresh) {
            Cache::forget('transfer.sites');
        }
        $sites = Cache::remember('transfer.sites', 30, fn () => $this->agent->call('transfer.sites')['sites'] ?? []);
        $here = Site::acrossClients()->pluck('domain')->all();
        $transfers = SiteTransfer::query()->latest('id')->get()->keyBy('domain');

        return collect($sites)->map(fn (array $s) => $s + [
            'here' => in_array($s['domain'], $here, true),
            'transfer' => $transfers[$s['domain']]->id ?? null,
        ])->values()->all();
    }

    /**
     * Starts moving the sites here.
     *
     * @param  list<string>  $domains
     * @return list<SiteTransfer>
     */
    public function begin(array $domains): array
    {
        app(ManageMirror::class)->assertServes();
        $source = $this->status()['source'] ?? null;
        if ($source === null) {
            throw new AgentException('conflict', __('Tento server není připojený ke zdrojovému serveru.'), 'panel');
        }
        $offered = collect($this->sourceSites(true))->keyBy('domain');
        $started = [];
        foreach (array_unique($domains) as $domain) {
            $s = $offered[$domain] ?? null;
            if ($s === null) {
                throw new AgentException('not_found', __('Zdrojový server web :domain nemá.', ['domain' => $domain]), 'panel');
            }
            if ($s['here'] || SiteTransfer::query()->where('domain', $domain)->whereNot('status', 'failed')->exists()) {
                throw new AgentException('conflict', __('Web :domain už na tomto serveru je (nebo se přenáší).', ['domain' => $domain]), 'panel');
            }
            if (($s['moved_to'] ?? '') !== '') {
                throw new AgentException('conflict', __('Web :domain se ze zdroje už přesunul jinam.', ['domain' => $domain]), 'panel');
            }
            SiteTransfer::query()->where('domain', $domain)->where('status', 'failed')->whereNull('site_id')->delete();
            $t = SiteTransfer::create(['domain' => $domain, 'source' => (string) ($source['address'] ?? ''), 'status' => 'queued', 'phase' => 'copy', 'plan' => ['client', 'site'], 'step' => 0]);
            TransferSiteJob::dispatch($t->id);
            $started[] = $t;
        }

        return $started;
    }

    /** Copies the files, databases and keys again (any time before the switch). */
    public function sync(SiteTransfer $t): void
    {
        $this->assertIdle($t, ['synced']);
        if ($t->kind === 'ssh') {
            $this->startPhase($t, 'sync', ManageImport::plan($t, false));

            return;
        }
        $this->startPhase($t, 'sync', ['files', ...$this->dbSteps($t), ...$this->kvSteps($t, 'kv_replace'), 'restart']);
    }

    /**
     * The switch: the source's maintenance page, a last sync, then the source
     * passes the site's requests on here.
     */
    public function switchOver(SiteTransfer $t): void
    {
        $this->assertIdle($t, ['synced']);
        if ($t->kind === 'ssh') {
            throw new AgentException('conflict', __('Web z jiného serveru se přepíná změnou DNS: synchronizujte ho naposledy a pak přenos dokončete.'), 'panel');
        }
        $this->startPhase($t, 'switch', ['maintenance_on', 'files', ...$this->dbSteps($t), ...$this->kvSteps($t, 'kv_replace'), 'restart', 'move']);
    }

    /** The source serves the site itself again (a switch that failed, or a change of mind). */
    public function cancelSwitch(SiteTransfer $t): void
    {
        $this->assertIdle($t, ['failed', 'switched']);
        $this->agent->call('transfer.source_control', ['domain' => $t->domain, 'action' => 'unmove']);
        $this->agent->call('transfer.source_control', ['domain' => $t->domain, 'action' => 'maintenance_off']);
        $t->update(['status' => 'synced', 'phase' => 'sync', 'error' => null, 'switched_at' => null]);
    }

    /**
     * Finished: DNS points here, the site gets its own certificate again.
     *
     * @return bool whether the domain already points here
     */
    public function finish(SiteTransfer $t, bool $force = false): bool
    {
        $this->assertIdle($t, $t->kind === 'ssh' ? ['synced'] : ['switched']);
        $site = $t->site ?? throw new AgentException('not_found', __('Web už na tomto serveru není.'), 'panel');
        if (ManageTakeover::isLocal($t) && ! $force) {
            throw new AgentException('conflict', __('Web z tohoto serveru se dokončí převzetím provozu (Tento server → Převzít provoz).'), 'panel');
        }
        $here = $this->pointsHere($t->domain);
        if (! $here && ! $force) {
            return false;
        }
        $tls = $t->original_tls ?: 'auto';
        if ($site->tls_mode !== $tls && $tls !== 'custom') {
            app(ManageTls::class)->set($site, $tls);
        }
        $t->update(['status' => 'done', 'finished_at' => now()]);

        return $here;
    }

    /** Retries the step that failed. */
    public function retry(SiteTransfer $t): void
    {
        $this->assertIdle($t, ['failed']);
        $t->update(['status' => 'queued', 'error' => null, 'job_id' => null]);
        TransferSiteJob::dispatch($t->id);
    }

    /** The domain's A/AAAA records point at this server. */
    public function pointsHere(string $domain): bool
    {
        $found = collect(@dns_get_record($domain, DNS_A | DNS_AAAA) ?: [])->map(fn ($r) => $r['ip'] ?? $r['ipv6'] ?? null)->filter()->values()->all();

        return $found !== [] && array_diff($found, app(ManagePublicAddress::class)->own()) === [];
    }

    // ------------------------------------------------------------ the steps

    /** Runs the transfer's steps until one waits for the agent (the job runs again then). */
    public function advance(int $id): void
    {
        $lock = Cache::lock('transfer:'.$id, 900);
        if (! $lock->get()) {
            return;
        }
        try {
            $this->run($id);
        } finally {
            $lock->release();
        }
    }

    private function run(int $id): void
    {
        $t = SiteTransfer::find($id);
        if ($t === null || ! in_array($t->status, ['queued', 'running'], true)) {
            return;
        }
        $t->update(['status' => 'running']);
        try {
            if ($t->job_id !== null) {
                $out = $this->jobs->await($t->job_id, 2);
                if ($out === null) {
                    TransferSiteJob::dispatch($t->id)->delay(now()->addSeconds(3));

                    return;
                }
                $this->finished($t, (string) $t->currentStep(), $out);
                $t->update(['job_id' => null, 'step' => $t->step + 1]);
            }
            $started = microtime(true);
            while (($step = $t->currentStep()) !== null) {
                $job = CurrentClient::unrestricted(fn () => $this->perform($t, $step));
                $t->refresh();
                if ($job !== null) {
                    $t->update(['job_id' => $job]);
                    TransferSiteJob::dispatch($t->id)->delay(now()->addSeconds(3));

                    return;
                }
                $t->update(['step' => $t->step + 1]);
                // A long run of quick steps gives the queue back now and then.
                if (microtime(true) - $started > 300) {
                    TransferSiteJob::dispatch($t->id);

                    return;
                }
            }
            $this->phaseDone($t);
        } catch (Throwable $e) {
            $t->update(['status' => 'failed', 'error' => $e->getMessage(), 'job_id' => null]);
            if (! $e instanceof AgentException) {
                report($e);
            }
        }
    }

    private function phaseDone(SiteTransfer $t): void
    {
        match ($t->phase) {
            'switch' => $t->update(['status' => 'switched', 'switched_at' => now(), 'synced_at' => now()]),
            default => $t->update(['status' => 'synced', 'synced_at' => now()]),
        };
    }

    /**
     * One step: null when it is done, or the agent job it started.
     *
     * @throws AgentException
     */
    private function perform(SiteTransfer $t, string $step): ?string
    {
        [$name, $arg] = array_pad(explode(':', $step, 2), 2, null);

        return match ($name) {
            'client' => $this->stepClient($t),
            'site' => $this->stepSite($t),
            'databases' => $this->stepDatabases($t),
            'files_env' => $this->job('transfer.pull_files', ['domain' => $t->domain, 'env_file' => true]),
            'files' => $this->job('transfer.pull_files', ['domain' => $t->domain, 'env_file' => false]),
            'db' => $this->stepPullDB($t, (string) $arg),
            'settings' => $this->stepSettings($t),
            'extensions' => $this->stepExtensions($t),
            'valkey' => $this->stepValkey($t),
            'kv' => $this->job('transfer.pull_kv', ['domain' => $t->domain, 'replace' => false]),
            'kv_replace' => $this->job('transfer.pull_kv', ['domain' => $t->domain, 'replace' => true]),
            'services' => $this->stepServices($t),
            'workers' => $this->stepWorkers($t),
            'cron' => $this->stepCron($t),
            'restart' => $this->stepRestart($t),
            'maintenance_on' => $this->control($t, 'maintenance_on'),
            'move' => $this->control($t, 'move'),
            'import_client', 'import_site', 'import_files_env', 'import_files', 'import_dbs', 'import_db', 'import_config', 'import_kv', 'import_kv_replace' => app(ManageImport::class)->perform($t, $name, $arg),
            default => throw new AgentException('invalid', __('Neznámý krok přenosu: ').$step, 'panel'),
        };
    }

    /**
     * What a finished agent job tells.
     *
     * @param  array<string, mixed>  $out
     */
    private function finished(SiteTransfer $t, string $step, array $out): void
    {
        $stats = $t->stats ?? [];
        $stats[$step] = $out;
        $t->stats = $stats;
        if ($step === 'extensions' && $t->site !== null) {
            $t->site->update(['php_extensions' => $out['extensions'] ?? []]);
        }
        $t->save();
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function job(string $op, array $params): ?string
    {
        $out = $this->agent->call($op, $params);

        return $out['job_id'] ?? null;
    }

    private function control(SiteTransfer $t, string $action): ?string
    {
        $this->agent->call('transfer.source_control', ['domain' => $t->domain, 'action' => $action]);

        return null;
    }

    /** The client and package (found by e-mail or name, or made), and the client's panel logins. */
    private function stepClient(SiteTransfer $t): ?string
    {
        $export = $this->agent->call('transfer.export', ['domain' => $t->domain]);
        $bp = (array) ($export['panel'] ?? []);
        if (($bp['format'] ?? 0) !== 1) {
            throw new AgentException('conflict', __('Zdrojový server popsal web ve formátu, kterému tento panel nerozumí (sjednoťte verze WSPanelu).'), 'panel');
        }
        $bp['agent'] = (array) ($export['agent'] ?? []);
        $t->update(['blueprint' => $bp, 'original_tls' => $bp['site']['tls_mode'] ?? 'auto']);
        $c = $bp['client'] ?? null;
        if ($c === null) {
            return null;
        }
        $client = Client::query()->when(filled($c['email'] ?? null), fn ($q) => $q->where('email', $c['email']), fn ($q) => $q->where('name', $c['name']))->first();
        if ($client === null) {
            $package = null;
            if (($p = $bp['package'] ?? null) !== null) {
                $package = Package::query()->where('name', $p['name'])->first() ?? Package::create(collect($p)->only((new Package)->getFillable())->all());
            }
            $client = Client::create(collect($c)->only(['name', 'company', 'email', 'phone', 'notes', 'overrides'])->all() + ['package_id' => $package?->id]);
            app(ManageClients::class)->applyToServer($client);
            foreach ($c['users'] ?? [] as $u) {
                if (! User::query()->where('email', $u['email'])->exists()) {
                    User::create(['name' => $u['name'], 'email' => $u['email'], 'password' => $u['password'], 'role' => 'client', 'client_id' => $client->id, 'locale' => $u['locale'] ?? null]);
                }
            }
            $t->note(__('Klient :name byl na tomto serveru založen i s přihlášením do panelu.', ['name' => $client->name]));
        }
        $bp['client_id'] = $client->id;
        $t->update(['blueprint' => $bp, 'notes' => $t->notes]);

        return null;
    }

    /** The site, with an internal certificate (the source checks it against this server's CA). */
    private function stepSite(SiteTransfer $t): ?string
    {
        $bp = $t->blueprint;
        $s = $bp['site'];
        $site = $t->site_id !== null ? $t->site : null;
        if ($site === null) {
            if (Site::acrossClients()->where('domain', $t->domain)->exists()) {
                throw new AgentException('conflict', __('Web :domain už na tomto serveru je.', ['domain' => $t->domain]), 'panel');
            }
            $create = app(CreateSite::class);
            $site = $create->register(array_filter([
                'domain' => $s['domain'], 'framework' => $s['framework'], 'mode' => $s['mode'], 'php_version' => $s['php_version'],
                'node_version' => $s['node_version'], 'python_version' => $s['python_version'], 'python_app' => $s['python_app'],
                'client_id' => $bp['client_id'] ?? null, 'tls' => 'internal',
            ], fn ($v) => $v !== null));
            $t->update(['site_id' => $site->id]);
            // Before its .env comes: what was a secret there is one here, and so
            // is what references were filled with, until they are taken over.
            $site->update(['env_secrets' => self::secretKeys($bp, array_keys((array) ($bp['env_refs'] ?? [])))]);
            $create->provision($site);
            $site->refresh();
        }
        if ($site->status === SiteStatus::Failed) {
            throw new AgentException('op_failed', __('Web se nepodařilo založit: ').$site->last_error, 'panel');
        }
        // The data steps follow from what the source has.
        $plan = ['client', 'site', 'databases', 'files_env', ...$this->dbSteps($t), 'settings', 'extensions', 'valkey', ...$this->kvSteps($t, 'kv'), 'services', 'workers', 'cron', 'restart'];
        $t->update(['plan' => $plan]);

        return null;
    }

    /** @return list<string> */
    private function dbSteps(SiteTransfer $t): array
    {
        return collect($t->blueprint['databases'] ?? [])
            ->filter(fn ($d) => in_array($d['engine'], ['mariadb', 'postgresql'], true) && empty($d['instance']))
            ->map(fn ($d) => 'db:'.$d['engine'].':'.$d['name'])->values()->all();
    }

    /** @return list<string> */
    private function kvSteps(SiteTransfer $t, string $step): array
    {
        return empty($t->blueprint['site']['valkey']) ? [] : [$step];
    }

    /** The databases, under the source's names (their owners get the source's password hash with the data). */
    private function stepDatabases(SiteTransfer $t): ?string
    {
        $site = $t->site;
        foreach ($t->blueprint['databases'] ?? [] as $d) {
            if (! in_array($d['engine'], ['mariadb', 'postgresql'], true) || ! empty($d['instance'])) {
                $t->note(__('Databáze :name (:engine) se nepřenáší: přeneste ji ručně (záloha a obnova).', ['name' => $d['name'], 'engine' => $d['engine'].(empty($d['instance']) ? '' : ', vlastní server webu')]));

                continue;
            }
            // A database of the same name here belongs to someone else unless
            // this transfer made it (a retry): it is never taken over.
            $existing = Database::acrossClients()->where('engine', $d['engine'])->where('name', $d['name'])->first();
            if ($existing === null) {
                $this->agent->call('db.create', ['engine' => $d['engine'], 'name' => $d['name'], 'domain' => $site->domain]);
                $created = Database::acrossClients()->create(['engine' => $d['engine'], 'name' => $d['name'], 'site_id' => $site->id, 'client_id' => $site->client_id]);
                // Before the data: its dump creates the extension only as a superuser would.
                if (! empty($d['pgvector'])) {
                    if (app(ManagePgvector::class)->installed()) {
                        app(ManagePgvector::class)->set($created, true);
                    } else {
                        $t->note(__('Databáze :name používá pgvector, který tu není nainstalovaný (Server → Moduly): nainstalujte ho a přenos zopakujte.', ['name' => $d['name']]));
                    }
                }
            } elseif ($existing->site_id !== $site->id) {
                throw new AgentException('conflict', __('Databáze :name na tomto serveru už patří jinému webu: přenos ji nepřepíše.', ['name' => $d['name']]), 'panel');
            }
        }
        $t->save();

        return null;
    }

    /** A database's data, only into a database of this very site. */
    private function stepPullDB(SiteTransfer $t, string $arg): ?string
    {
        [$engine, $name] = explode(':', $arg, 2);
        if (! Database::acrossClients()->where('engine', $engine)->where('name', $name)->where('site_id', $t->site_id)->exists()) {
            throw new AgentException('conflict', __('Databáze :name nepatří přenášenému webu: přenos ji nepřepíše.', ['name' => $name]), 'panel');
        }

        return $this->job('transfer.pull_db', ['engine' => $engine, 'name' => $name]);
    }

    /** The site's settings, as the source had them. */
    private function stepSettings(SiteTransfer $t): ?string
    {
        $site = $t->site;
        $s = $t->blueprint['site'];
        if (! empty($s['php_settings'])) {
            app(ManagePhpSettings::class)->set($site, $s['php_settings']);
        }
        $edge = (array) ($s['edge'] ?? []);
        if (($edge['auth_mode'] ?? 'off') !== 'off') {
            $edge['auth_bcrypt'] = (string) ($t->blueprint['agent']['auth_bcrypt'] ?? '');
        }
        if ($edge !== ManageEdge::formData($site)) {
            app(ManageEdge::class)->set($site, $edge);
        }
        if (filled($s['web_rules'] ?? null)) {
            app(ManageWebRules::class)->set($site, (string) $s['web_rules']);
        }
        if (($s['ssh_access'] ?? 'off') !== 'off' || filled($s['ssh_keys'] ?? null)) {
            app(ManageSsh::class)->handle($site, (string) ($s['ssh_access'] ?? 'off'), (string) ($s['ssh_keys'] ?? ''));
            if (! empty($s['ssh_password'])) {
                $t->note(__('Heslo pro SSH/SFTP se nepřenáší: nastavte ho v nastavení webu znovu (klíče fungují).'));
            }
        }
        if (filled($s['mail_mode'] ?? null) && $s['mail_mode'] !== $site->mail_mode) {
            app(ManageMail::class)->setSiteMode($site, (string) $s['mail_mode']);
        }
        if (! empty($s['php_isolated']) && ! $site->php_isolated) {
            app(ManageSitePhp::class)->isolate($site, true);
        }
        if (! empty($s['fpm_children']) && $site->mode === SiteMode::Classic) {
            app(ManagePhpProcesses::class)->set($site, min((int) $s['fpm_children'], ManagePhpProcesses::cap($site->client)));
        }
        $deploy = $t->blueprint['deploy'] ?? null;
        if (is_array($deploy) && filled($deploy['branch'] ?? null)) {
            app(ManageDeploys::class)->configure($site, [
                'repo' => $deploy['repo'] ?? '', 'branch' => $deploy['branch'], 'migrate' => (bool) ($deploy['migrate'] ?? false),
                'assets' => (bool) ($deploy['assets'] ?? false), 'auto_rollback' => (bool) ($deploy['auto_rollback'] ?? false), 'keep' => (int) ($deploy['keep'] ?? 5),
                'commands' => $deploy['commands'] ?? [], 'env_from_deploy' => (bool) ($deploy['env_from_deploy'] ?? false),
                'maintenance' => (bool) ($deploy['maintenance'] ?? false), 'extensions_auto' => ! ($deploy['manual_extensions'] ?? false),
                'no_package_cache' => (bool) ($deploy['no_package_cache'] ?? false),
                'app_version' => (bool) ($deploy['app_version'] ?? false),
            ]);
            if (filled($deploy['repo'] ?? null)) {
                $t->note(__('Nasazovací klíč je na tomto serveru nový: přidejte ho do repozitáře (Nasazení → Klíč).'));
            }
        }
        if (filled($s['github_repo'] ?? null)) {
            $t->note(__('Propojení s GitHubem znovu připojte v nastavení nasazení.'));
        }
        if (array_key_exists('rollback_on_regression', $s)) {
            $site->update(['rollback_on_regression' => (bool) $s['rollback_on_regression']]);
        }
        $t->save();

        return null;
    }

    private function stepExtensions(SiteTransfer $t): ?string
    {
        $want = array_values(array_unique((array) ($t->blueprint['site']['php_extensions'] ?? [])));
        if ($want === [] || $t->site->mode->value !== 'classic') {
            return null;
        }
        sort($want);

        return $this->job('site.php_extensions', ['domain' => $t->domain, 'extensions' => $want, 'accept_eula' => true]);
    }

    private function stepValkey(SiteTransfer $t): ?string
    {
        $v = $t->blueprint['site']['valkey'] ?? null;
        if (empty($v)) {
            return null;
        }
        app(ManageValkey::class)->set($t->site, ['enabled' => true] + collect($v)->only(['server', 'maxmemory_mb', 'policy', 'persist', 'use'])->all());

        return null;
    }

    /** Search and queues: switched on here (their data is the app's to fill again). */
    private function stepServices(SiteTransfer $t): ?string
    {
        $site = $t->site;
        $s = $t->blueprint['site'];
        $job = null;
        if (! empty($s['meilisearch_mb'])) {
            if (app(ManageMeilisearch::class)->installed()) {
                app(ManageMeilisearch::class)->set($site, (int) $s['meilisearch_mb']);
                $t->note(__('Indexy Meilisearch se nepřenáší: naplňte je znovu (např. php artisan scout:import).'));
            } else {
                $t->note(__('Web používá Meilisearch, který tu není nainstalovaný (Server → Moduly).'));
            }
        }
        if (! empty($s['typesense_mb'])) {
            if (app(ManageTypesense::class)->installed()) {
                app(ManageTypesense::class)->set($site, (int) $s['typesense_mb']);
                $t->note(__('Kolekce Typesense se nepřenáší: naplňte je znovu (např. php artisan scout:import).'));
            } else {
                $t->note(__('Web používá Typesense, který tu není nainstalovaný (Server → Moduly).'));
            }
        }
        if (! empty($s['opensearch'])) {
            if (app(ManageOpenSearch::class)->installed()) {
                app(ManageOpenSearch::class)->set($site, true);
                $t->note(__('Indexy OpenSearch se nepřenáší: naplňte je znovu.'));
            } else {
                $t->note(__('Web používá OpenSearch, který tu není nainstalovaný (Server → Moduly).'));
            }
        }
        if (! empty($s['rabbitmq'])) {
            if (app(ManageRabbitMQ::class)->installed()) {
                app(ManageRabbitMQ::class)->set($site, true);
                $t->note(__('Zprávy ve frontách RabbitMQ se nepřenáší: před přepnutím nechte fronty na zdroji doběhnout.'));
            } else {
                $t->note(__('Web používá RabbitMQ, který tu není nainstalovaný (Server → Moduly).'));
            }
        }
        $t->save();

        return $job;
    }

    private function stepWorkers(SiteTransfer $t): ?string
    {
        $site = $t->site;
        $have = $site->services()->whereNotNull('worker')->pluck('worker')->all();
        foreach ($t->blueprint['workers'] ?? [] as $w) {
            // An older source counts the site's own Valkey and search engine among its workers: those come with their own steps.
            // (A further process of a worker comes with its worker.)
            $worker = (string) $w['worker'];
            if (! array_key_exists($worker, Service::WORKER_NAMES) && ! (ManageWorkers::isCustom($worker) && ManageWorkers::workerOf($worker) === $worker)) {
                continue;
            }
            if (! in_array($worker, $have, true)) {
                app(ManageWorkers::class)->create($site, $worker, options: ManageWorkers::options($worker, (array) ($t->blueprint['worker_options'][$worker] ?? [])));
            }
        }

        return null;
    }

    private function stepCron(SiteTransfer $t): ?string
    {
        $site = $t->site;
        if ($site->cronJobs()->exists()) {
            return null; // a retry after the jobs were made
        }
        foreach ($t->blueprint['cron'] ?? [] as $c) {
            app(ManageCronJobs::class)->create($site, ['kind' => $c['kind'], 'command' => $c['command'], 'schedule' => $c['schedule']]);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $blueprint
     * @param  list<string>  $also
     * @return list<string>
     */
    private static function secretKeys(array $blueprint, array $also): array
    {
        return array_values(array_unique(array_filter([...(array) ($blueprint['env_secrets'] ?? []), ...$also], 'is_string')));
    }

    private function stepRestart(SiteTransfer $t): ?string
    {
        // The first copy only: later ones keep this server's .env, and what was
        // set here since (references, secrets) stays as it is.
        if (! in_array($t->phase, ['sync', 'switch'], true)) {
            $this->takeEnvironment($t);
        }
        app(ControlSite::class)->restart($t->site, workers: true);

        return null;
    }

    private function takeEnvironment(SiteTransfer $t): void
    {
        // Now that the site has all its services here. What has nothing to refer
        // to keeps the value that came with .env.
        $skipped = app(ManageEnvironment::class)->takeReferences($t->site, (array) ($t->blueprint['env_refs'] ?? []), (array) ($t->blueprint['env_secrets'] ?? []));
        $t->site->update(['env_secrets' => self::secretKeys($t->blueprint, $skipped)]);
        if ($skipped !== []) {
            $t->note(__('Proměnné :keys odkazují na službu nebo společnou hodnotu, kterou web na tomto serveru nemá: zůstala jim hodnota z původního serveru.', ['keys' => implode(', ', $skipped)]));
            $t->save();
        }
    }

    /** @param  list<string>  $phase */
    private function startPhase(SiteTransfer $t, string $phase, array $plan): void
    {
        $t->update(['status' => 'queued', 'phase' => $phase, 'plan' => $plan, 'step' => 0, 'job_id' => null, 'error' => null]);
        TransferSiteJob::dispatch($t->id);
    }

    /** @param  list<string>  $statuses */
    private function assertIdle(SiteTransfer $t, array $statuses): void
    {
        if (! in_array($t->status, $statuses, true)) {
            throw new AgentException('conflict', __('Přenos je teď ve stavu „:status“.', ['status' => __(SiteTransfer::STATUSES[$t->status] ?? $t->status)]), 'panel');
        }
    }
}

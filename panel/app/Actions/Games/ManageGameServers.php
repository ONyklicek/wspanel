<?php

namespace App\Actions\Games;

use App\Actions\Clients\ManageClients;
use App\Actions\Sites\ManageSsh;
use App\Enums\Game;
use App\Enums\SshAccess;
use App\Exceptions\LimitReachedException;
use App\Models\AgentTask;
use App\Models\Client;
use App\Models\GameServer;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Support\AgentMessages;
use App\Support\AgentTasks;
use App\Support\CurrentClient;
use App\Support\LastKnown;
use App\Support\Limits;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** Game servers, through the agent (games.go). */
class ManageGameServers
{
    public function __construct(
        private readonly AgentClient $agent,
        private readonly Limits $limits,
    ) {}

    /**
     * Versions that can be installed now: game => flavor => versions.
     *
     * @return array<string, array<string, list<string>>>
     */
    public function catalog(): array
    {
        $out = $this->catalogRaw();
        unset($out['games']);

        return array_filter($out, 'is_array');
    }

    /**
     * The games the installed packages add (the agent's description of each),
     * empty while the agent does not answer.
     *
     * @return array<string, array<string, mixed>>
     */
    public function catalogGames(): array
    {
        $games = $this->catalogRaw()['games'] ?? [];

        return is_array($games) ? $games : [];
    }

    /** @return array<string, mixed> */
    private function catalogRaw(): array
    {
        try {
            return (array) Cache::remember('games.catalog', 600, fn () => $this->agent->call('games.catalog'));
        } catch (AgentException) {
            return [];
        }
    }

    /** @return list<string> */
    public function versions(Game $game, string $flavor): array
    {
        return $this->catalog()[$game->value][$flavor] ?? [];
    }

    /**
     * Creates the server: the record first ("installing"), then the agent's
     * install (Java, the download, the unit) in the background; created()
     * marks it active (or failed) once that ends.
     *
     * @param  array{name: string, game: string, flavor: string, version: string, port?: ?int, memory_mb: int, cpu_percent?: ?int, eula?: bool, client_id?: ?int}  $data
     *
     * @throws AgentException
     * @throws LimitReachedException
     */
    public function create(array $data): GameServer
    {
        $owner = Client::find(CurrentClient::id() ?? ($data['client_id'] ?? null));
        $game = Game::from($data['game']);
        $memory = (int) $data['memory_mb'];
        $this->limits->assertCanAdd($owner, 'games');
        $this->limits->assertCanAdd($owner, 'game_memory', $memory);
        $this->limits->assertGameCpu($owner, (int) ($data['cpu_percent'] ?? 0));
        $port = (int) ($data['port'] ?? 0) ?: $this->freePort($game);

        $server = new GameServer([
            'name' => $data['name'], 'game' => $game, 'flavor' => $data['flavor'], 'version' => $data['version'],
            'port' => $port, 'memory_mb' => $memory, 'cpu_percent' => (int) ($data['cpu_percent'] ?? 0), 'status' => 'installing',
        ]);
        if ($owner !== null) {
            $server->client_id = $owner->id;
        }
        $server->save();

        $params = [
            'id' => $server->id, 'name' => $server->name, 'game' => $game->value, 'flavor' => $server->flavor,
            'version' => $server->version, 'port' => $port, 'memory_mb' => $memory, 'cpu_percent' => $server->cpu_percent,
            'eula' => (bool) ($data['eula'] ?? false),
        ];
        if ($owner !== null) {
            if ($owner->linux_group === null) {
                CurrentClient::unrestricted(fn () => app(ManageClients::class)->applyToServer($owner));
            }
            $params['group'] = $owner->fresh()->linux_group;
        }
        try {
            $job = $this->agent->call('game.create', $params);
        } catch (AgentException $e) {
            $server->delete();
            throw $e;
        }
        AgentTasks::start($job, 'game.create', [
            'title' => __('Instalace herního serveru :name', ['name' => $server->name]),
            'done' => __('Herní server :name běží', ['name' => $server->name]),
            'body' => __('Hráči se připojí na :address.', ['address' => $server->address()]),
        ], self::class.'@created', $server);

        return $server->refresh();
    }

    /** The install ended: the server runs, or it is marked failed (to delete or try again). */
    public function created(AgentTask $task): void
    {
        $server = GameServer::acrossClients()->find($task->subject_id);
        if ($server === null) {
            return;
        }
        $task->status === AgentTask::DONE
            ? $server->update(['status' => 'active', 'build' => ($task->output['build'] ?? '') ?: null])
            : $server->update(['status' => 'failed']);
        // Installed, but not started: it does not fit next to the servers that run.
        if ($task->status === AgentTask::DONE && is_string($task->output['not_started'] ?? null)) {
            $task->forceFill([
                'done_title' => __('Herní server :name je nainstalovaný, ale nespustil se', ['name' => $server->name]),
                'body' => (string) AgentMessages::cs($task->output['not_started']),
            ])->save();
        }
    }

    /** The game's own port when free, else the next one in the games' range. */
    public function freePort(Game $game): int
    {
        $taken = GameServer::acrossClients()->get(['port', 'extra_ports'])
            ->flatMap(fn (GameServer $s) => [$s->port, ...array_column($s->extra_ports ?? [], 'port')])->all();
        for ($p = $game->defaultPort(); in_array($p, $taken, true) || ! self::portAllowed($p); $p++);

        return $p;
    }

    /** The agent's rule: 20000-40000, not RCON's 27000-27999 nor a known service. */
    public static function portAllowed(int $port): bool
    {
        return $port >= 20000 && $port <= 40000 && ($port < 27000 || $port > 27999)
            && ! in_array($port, [25575, 27017, 27018, 27019, 28017, 33060, 32400], true);
    }

    /**
     * Unit state, memory, players.
     *
     * @return array<string, mixed>
     *
     * @throws AgentException
     */
    public function status(GameServer $server): array
    {
        $out = $this->agent->call('game.status', ['id' => $server->id]);
        // The install's task marks it active when it ends; a server from
        // before installs ran in the background has no task to do that.
        if ($server->status === 'installing' && ! AgentTask::query()->running()
            ->where('subject_type', $server->getMorphClass())->where('subject_id', $server->id)->exists()) {
            $server->update(['status' => 'active']);
        }

        return $out;
    }

    /**
     * Every server's state as the agent sees it now (unit state, memory,
     * CPU time, since when, players), keyed by id: one agent call however
     * many rows ask, so a list polled every few seconds stays one call.
     *
     * @return array<int, array<string, mixed>>
     *
     * @throws AgentException
     */
    public function liveStates(): array
    {
        return Cache::driver('array')->remember('games.live', 2, fn () => collect($this->agent->call('game.list', ['players' => true])['servers'] ?? [])
            ->keyBy(fn ($s) => (int) $s['id'])->all());
    }

    /**
     * One server's row of liveStates(); null when the agent does not answer.
     *
     * @return array<string, mixed>|null
     */
    public function liveState(GameServer $server): ?array
    {
        return rescue(fn () => $this->liveStates()[$server->id] ?? null, null, report: false);
    }

    /**
     * The game servers that crashed within a day and nobody started or
     * stopped since (systemd starts them again by itself), keyed by id.
     *
     * @return array<int, array{id: int, count: int, last: int, result: string, down: bool}>
     */
    public function crashes(): array
    {
        return LastKnown::of('games.crashes', fn () => collect($this->agent->call('game.crashes')['crashes'] ?? [])->keyBy(fn ($c) => (int) $c['id'])->all());
    }

    public static function crashTitle(string $name, bool $down): string
    {
        return $down ? __('Herní server :name padá', ['name' => $name]) : __('Herní server :name spadl a znovu se spustil', ['name' => $name]);
    }

    /** Why a game server ended (systemd's result), for people. */
    public static function crashReason(string $result): string
    {
        return match ($result) {
            'oom-kill' => __('došla mu paměť'),
            'exit-code' => __('skončil s chybou'),
            'signal', 'core-dump' => __('byl násilně ukončen nebo havaroval'),
            'timeout' => __('neodpověděl včas'),
            default => $result,
        };
    }

    /**
     * A native game's own settings, as its package declares them, and what
     * the server has set (secrets only say whether they are set).
     *
     * @return array{settings: list<array<string, mixed>>, values: array<string, string>, secrets: array<string, bool>}
     *
     * @throws AgentException
     */
    public function options(GameServer $server): array
    {
        $out = $this->agent->call('game.options', ['id' => $server->id]);

        return ['settings' => (array) ($out['settings'] ?? []), 'values' => (array) ($out['values'] ?? []), 'secrets' => (array) ($out['secrets'] ?? [])];
    }

    /**
     * @param  array<string, string>  $values
     * @param  array<string, string>  $secrets  a secret left out keeps its value
     * @param  list<string>  $clear
     *
     * @throws AgentException
     */
    public function setOptions(GameServer $server, array $values, array $secrets = [], array $clear = [], bool $restart = false): void
    {
        $this->agent->call('game.set_options', array_filter([
            'id' => $server->id, 'values' => (object) $values, 'secrets' => $secrets === [] ? null : $secrets,
            'clear' => $clear === [] ? null : $clear, 'restart' => $restart ?: null,
        ], fn ($v) => $v !== null));
    }

    /**
     * How the game servers share the server with the sites: the RAM the
     * sites keep, the budget left for games, what the running ones take,
     * the CPU and disk priority and the CPU cap.
     *
     * @return array{ram_mb: int, reserve_mb: int, auto_reserve_mb: int, budget_mb: int, running_mb: int, running: list<array{id: int, name: string, unit_mb: int}>, priority: string, cpu_cores: int, cpus: int}
     *
     * @throws AgentException
     */
    public function resources(): array
    {
        $out = $this->agent->call('game.resources', []);

        return [
            'ram_mb' => (int) ($out['ram_mb'] ?? 0), 'reserve_mb' => (int) ($out['reserve_mb'] ?? 0),
            'auto_reserve_mb' => (int) ($out['auto_reserve_mb'] ?? 0), 'budget_mb' => (int) ($out['budget_mb'] ?? 0),
            'running_mb' => (int) ($out['running_mb'] ?? 0), 'running' => array_values((array) ($out['running'] ?? [])),
            'priority' => (string) ($out['priority'] ?? 'sites'), 'cpu_cores' => (int) ($out['cpu_cores'] ?? 0), 'cpus' => (int) ($out['cpus'] ?? 1),
        ];
    }

    /**
     * @param  array{reserve_mb: int, priority: string, cpu_cores: int}  $policy  reserve 0 = automatic, cores 0 = no cap
     *
     * @throws AgentException
     */
    public function setResources(array $policy): void
    {
        $this->agent->call('game.set_resources', [
            'reserve_mb' => (int) $policy['reserve_mb'], 'priority' => $policy['priority'], 'cpu_cores' => (int) $policy['cpu_cores'],
        ]);
    }

    /** @throws AgentException */
    public function control(GameServer $server, string $action): void
    {
        $this->agent->call('game.action', ['id' => $server->id, 'action' => $action]);
        Cache::driver('array')->forget('games.live');
    }

    /** @throws AgentException */
    public function command(GameServer $server, string $command): string
    {
        return (string) ($this->agent->call('game.command', ['id' => $server->id, 'command' => $command])['output'] ?? '');
    }

    /**
     * @return list<string>
     *
     * @throws AgentException
     */
    public function logs(GameServer $server, int $lines = 200): array
    {
        return $this->agent->call('game.logs', ['id' => $server->id, 'lines' => $lines])['lines'] ?? [];
    }

    /**
     * @param  array{name: string, memory_mb: int, cpu_percent?: ?int, backup_stopped?: bool}  $data
     *
     * @throws AgentException
     * @throws LimitReachedException
     */
    public function updateSettings(GameServer $server, array $data): void
    {
        $memory = (int) $data['memory_mb'];
        if ($memory > $server->memory_mb) {
            $this->limits->assertCanAdd($server->client, 'game_memory', $memory - $server->memory_mb);
        }
        $this->limits->assertGameCpu($server->client, (int) ($data['cpu_percent'] ?? 0));
        $this->agent->call('game.settings', ['id' => $server->id, 'name' => $data['name'], 'memory_mb' => $memory, 'cpu_percent' => (int) ($data['cpu_percent'] ?? 0)]);
        $server->update(['name' => $data['name'], 'memory_mb' => $memory, 'cpu_percent' => (int) ($data['cpu_percent'] ?? 0),
            'backup_stopped' => (bool) ($data['backup_stopped'] ?? $server->backup_stopped)]);
    }

    /**
     * Ports the server's plugins and mods wanted since it started and were
     * refused, as the agent reads them from its log (a guess to confirm).
     *
     * @return list<array{port: int, proto: string}>
     *
     * @throws AgentException
     */
    public function refusedPorts(GameServer $server): array
    {
        return self::portList((array) ($this->agent->call('game.ports', ['id' => $server->id])['refused'] ?? []));
    }

    /**
     * The server's further ports, the whole list: allowed to the server and
     * opened in the firewall. A running server may use a new one after its
     * restart. A client opens only ports of the games' range, as for the
     * game itself; one the administrator gave the server stays.
     *
     * @param  list<array{port: int, proto: string}>  $ports
     *
     * @throws AgentException
     */
    public function setPorts(GameServer $server, array $ports): void
    {
        $ports = self::portList($ports);
        if (CurrentClient::restricted()) {
            foreach ($ports as $p) {
                if (! self::portAllowed($p['port']) && ! in_array($p, self::portList($server->extra_ports ?? []), true)) {
                    throw new AgentException('invalid_params', __('Port :port není v rozsahu herních portů 20000 až 40000 (mimo 27000–27999). Nastavte pluginu jiný, nebo požádejte správce serveru.', ['port' => $p['port']]));
                }
            }
        }
        $out = $this->agent->call('game.set_ports', ['id' => $server->id, 'ports' => $ports]);
        $server->update(['extra_ports' => self::portList((array) ($out['ports'] ?? $ports)) ?: null]);
    }

    /**
     * @param  array<mixed>  $ports
     * @return list<array{port: int, proto: string}>
     */
    private static function portList(array $ports): array
    {
        return array_values(array_map(fn ($p) => ['port' => (int) $p['port'], 'proto' => (string) $p['proto']], $ports));
    }

    /**
     * The newest build, or another (newer) version, in the background.
     *
     * @throws AgentException
     */
    public function upgrade(GameServer $server, ?string $version = null): AgentTask
    {
        $job = $this->agent->call('game.update', array_filter(['id' => $server->id, 'version' => $version]));

        return AgentTasks::start($job, 'game.update', [
            'title' => __('Aktualizace serveru :name', ['name' => $server->name]),
            'done' => __('Server :name je aktuální', ['name' => $server->name]),
        ], self::class.'@upgraded', $server);
    }

    public function upgraded(AgentTask $task): void
    {
        $server = GameServer::acrossClients()->find($task->subject_id);
        if ($server !== null && $task->status === AgentTask::DONE && ($task->output['changed'] ?? false)) {
            $server->update(['version' => $task->output['version'], 'build' => ($task->output['build'] ?? '') ?: null]);
            $task->update(['done_title' => __('Server :name aktualizován na :version', ['name' => $server->name, 'version' => $server->versionLabel()])]);
        }
    }

    /**
     * A backup now (copied off-site when set up), in the background; the
     * task's output: file, size, offsite or offsite_error.
     *
     * @throws AgentException
     */
    public function backup(GameServer $server): AgentTask
    {
        $job = $this->agent->call('game.backup', ['id' => $server->id] + ($server->backup_stopped ? ['stop' => true] : []));

        return AgentTasks::start($job, 'game.backup', [
            'title' => __('Záloha serveru :name', ['name' => $server->name]),
            'done' => __('Záloha serveru :name vytvořena', ['name' => $server->name]),
        ], self::class.'@backedUp', $server);
    }

    /** @param  bool  $afterRestart  Folia started before it had the panel's plugin that saves the world */
    public static function unsavedText(bool $afterRestart = false): string
    {
        return $afterRestart
            ? __('V této záloze může chybět posledních několik minut hry. Panel serveru přidal doplněk, který svět uloží za běhu: po příštím restartu serveru budou zálohy úplné.')
            : __('Server neuložil svět na povel, v záloze proto může chybět posledních několik minut hry. Úplnou zálohu zajistí volba Při záloze server zastavit (tlačítko Upravit).');
    }

    public function backedUp(AgentTask $task): void
    {
        if ($task->status !== AgentTask::DONE) {
            return;
        }
        $out = (array) $task->output;
        $body = trim(($out['file'] ?? '').(($out['unsaved'] ?? false) ? "\n".self::unsavedText((bool) ($out['after_restart'] ?? false)) : ''));
        $task->update(match (true) {
            isset($out['not_started']) => ['done_title' => __('Záloha vytvořena, ale server se po ní nespustil'), 'body' => (string) $out['not_started']],
            isset($out['offsite_error']) => ['done_title' => __('Záloha vytvořena, ale kopie do úložiště selhala'), 'body' => (string) $out['offsite_error']],
            isset($out['offsite']) => ['done_title' => __('Záloha vytvořena a zkopírována do úložiště'), 'body' => $body],
            default => ['body' => $body],
        });
    }

    /**
     * Copies off-site (empty when the storage is not set up).
     *
     * @return list<array{file: string, size: int, modified: string}>
     *
     * @throws AgentException
     */
    public function offsiteCopies(GameServer $server): array
    {
        try {
            return $this->agent->call('offsite.list', ['game' => $server->id])['objects'] ?? [];
        } catch (AgentException $e) {
            if ($e->errorCode === 'conflict') {
                return [];
            }
            throw $e;
        }
    }

    /**
     * Downloads an off-site copy back beside the local backups (an agent job,
     * followed like a backup: the list reloads once it is there).
     *
     * @throws AgentException
     */
    public function fetchOffsite(GameServer $server, string $file): AgentTask
    {
        $job = $this->agent->call('offsite.fetch', ['game' => $server->id, 'file' => $file]);

        return AgentTasks::start($job, 'offsite.fetch', [
            'title' => __('Stažení kopie :file', ['file' => $file]),
            'done' => __('Kopie stažena zpět'),
            'body' => __('Je v seznamu záloh, odtud ji obnovíte.'),
        ], subject: $server);
    }

    /**
     * @return list<array{file: string, size: int, created_at: string}>
     *
     * @throws AgentException
     */
    public function backups(GameServer $server): array
    {
        return $this->agent->call('game.backups', ['id' => $server->id])['backups'] ?? [];
    }

    /** @throws AgentException */
    public function restore(GameServer $server, string $file): AgentTask
    {
        $job = $this->agent->call('game.restore', ['id' => $server->id, 'file' => $file]);

        return AgentTasks::start($job, 'game.restore', [
            'title' => __('Obnova serveru :name ze zálohy', ['name' => $server->name]),
            'done' => __('Server :name obnoven ze zálohy :file', ['name' => $server->name, 'file' => $file]),
        ], subject: $server);
    }

    /**
     * server.properties as the server wrote it (secrets left out).
     *
     * @return array{exists: bool, properties: list<array{key: string, value: string, panel?: bool}>}
     *
     * @throws AgentException
     */
    public function properties(GameServer $server): array
    {
        return $this->agent->call('game.properties', ['id' => $server->id]);
    }

    /**
     * @param  array<string, string>  $values  only the changed keys
     *
     * @throws AgentException
     */
    public function setProperties(GameServer $server, array $values, bool $restart = false): void
    {
        $this->agent->call('game.set_properties', ['id' => $server->id, 'values' => $values] + ($restart ? ['restart' => true] : []));
    }

    /**
     * @return array{whitelist_on: bool, whitelist: list<array<string, mixed>>, ops: list<array<string, mixed>>, banned: list<array<string, mixed>>, banned_ips: list<array<string, mixed>>}
     *
     * @throws AgentException
     */
    public function playerLists(GameServer $server): array
    {
        return $this->agent->call('game.player_lists', ['id' => $server->id]);
    }

    /** One change through the console (the server runs); its answer. @throws AgentException */
    public function playerAction(GameServer $server, string $action, string $name = '', string $reason = ''): string
    {
        return (string) ($this->agent->call('game.player_action', array_filter(['id' => $server->id, 'action' => $action, 'name' => $name, 'reason' => $reason], fn ($v) => $v !== ''))['output'] ?? '');
    }

    /**
     * Plugins found in a catalogue (modrinth|hangar) for the server's version.
     *
     * @return list<array{source: string, project: string, name: string, description: string, author: string, downloads: int, icon?: string, url: string}>
     *
     * @throws AgentException
     */
    public function searchPlugins(GameServer $server, string $source, string $query): array
    {
        return $this->agent->call('game.plugin_search', ['id' => $server->id, 'source' => $source, 'query' => $query])['results'] ?? [];
    }

    /**
     * The jars in plugins/ (with source and version for the panel's own; $check: newer versions too).
     *
     * @return list<array{file: string, size?: int, source?: string, project?: string, name?: string, version?: string, update?: string}>
     *
     * @throws AgentException
     */
    public function plugins(GameServer $server, bool $check = false): array
    {
        return $this->agent->call('game.plugins', ['id' => $server->id] + ($check ? ['check' => true] : []))['plugins'] ?? [];
    }

    /**
     * Installs (or updates) a plugin and what it requires, in the background.
     *
     * @throws AgentException
     */
    public function installPlugin(GameServer $server, string $source, string $project): AgentTask
    {
        $job = $this->agent->call('game.plugin_install', ['id' => $server->id, 'source' => $source, 'project' => $project]);

        return AgentTasks::start($job, 'game.plugin_install', [
            'title' => __('Instalace pluginu :project', ['project' => $project]),
            'done' => __('Plugin :project nainstalován', ['project' => $project]),
        ], self::class.'@extensionInstalled', $server);
    }

    /**
     * Modrinth's modpacks for a mod server's Minecraft and loader, and the one installed.
     *
     * @return array{results: list<array{source: string, project: string, name: string, description: string, author: string, downloads: int, icon?: string, url: string}>, installed: ?array{project: string, name: string, version: string, files: int}}
     *
     * @throws AgentException
     */
    public function searchModpacks(GameServer $server, string $query): array
    {
        $out = $this->agent->call('game.modpack_search', ['id' => $server->id, 'query' => $query]);

        return ['results' => $out['results'] ?? [], 'installed' => $out['installed'] ?? null];
    }

    /**
     * Installs a modpack (or its newer version) in the background; the
     * server stops meanwhile and starts again when it ran.
     *
     * @throws AgentException
     */
    public function installModpack(GameServer $server, string $project, string $name): AgentTask
    {
        $job = $this->agent->call('game.modpack_install', ['id' => $server->id, 'project' => $project]);

        return AgentTasks::start($job, 'game.modpack_install', [
            'title' => __('Instalace modpacku :name', ['name' => $name]),
            'done' => __('Modpack :name nainstalován', ['name' => $name]),
        ], self::class.'@modpackInstalled', $server);
    }

    /** What the modpack brought, for the message. */
    public function modpackInstalled(AgentTask $task): void
    {
        if ($task->status !== AgentTask::DONE || ! isset($task->output['name'])) {
            return;
        }
        $wanted = $task->output['loader_wanted'] ?? null;
        $task->update([
            'done_title' => __('Nainstalováno: :name :version', ['name' => $task->output['name'], 'version' => $task->output['version'] ?? '']),
            'body' => __(':n souborů. Hráči potřebují stejný modpack u sebe.', ['n' => (int) ($task->output['files'] ?? 0)])
                .($wanted ? ' '.__('Pack je dělaný pro loader :v; server má svou verzi, obvykle to nevadí.', ['v' => $wanted]) : ''),
        ]);
    }

    /** What a plugin or mod install brought, for the message. */
    public function extensionInstalled(AgentTask $task): void
    {
        if ($task->status !== AgentTask::DONE || ! isset($task->output['installed'])) {
            return;
        }
        $names = collect($task->output['installed'])->map(fn ($p) => $p['name'].' '.$p['version'])->implode(', ');
        $needs = (array) ($task->output['needs'] ?? []);
        $task->update([
            'done_title' => __('Nainstalováno: :names', ['names' => $names]),
            'body' => $needs !== [] ? __('Plugin potřebuje i: :needs (nainstalujte je zvlášť).', ['needs' => implode(', ', $needs)]) : __('Projeví se po restartu serveru.'),
        ]);
    }

    /** @throws AgentException */
    public function removePlugin(GameServer $server, string $file): void
    {
        $this->agent->call('game.plugin_remove', ['id' => $server->id, 'file' => $file]);
    }

    /**
     * Factorio's server-settings.json: the values the form changes, and which secrets are set.
     *
     * @return array{values: array<string, mixed>, secrets: array<string, bool>}
     *
     * @throws AgentException
     */
    public function factorioSettings(GameServer $server): array
    {
        return $this->agent->call('game.factorio_settings', ['id' => $server->id]);
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, string>  $secrets  set when given (token, game_password)
     * @param  list<string>  $clear  secrets to empty
     *
     * @throws AgentException
     */
    public function setFactorioSettings(GameServer $server, array $values, array $secrets = [], array $clear = [], bool $restart = false): void
    {
        $this->agent->call('game.factorio_set_settings', array_filter([
            'id' => $server->id, 'values' => $values, 'secrets' => $secrets, 'clear' => $clear, 'restart' => $restart,
        ], fn ($v) => $v !== [] && $v !== false));
    }

    /**
     * Mods of the portal for the server's Factorio, by name, title or summary.
     *
     * @return list<array{name: string, title: string, owner: string, summary: string, downloads_count: int}>
     *
     * @throws AgentException
     */
    public function searchMods(GameServer $server, string $query): array
    {
        return $this->agent->call('game.mod_search', ['id' => $server->id, 'query' => $query])['results'] ?? [];
    }

    /**
     * @return array{mods: list<array{file: string, name: string, version: string, size?: int, update?: string}>, account: bool}
     *
     * @throws AgentException
     */
    public function mods(GameServer $server, bool $check = false): array
    {
        return $this->agent->call('game.mods', ['id' => $server->id] + ($check ? ['check' => true] : []));
    }

    /** @throws AgentException */
    public function installMod(GameServer $server, string $name): AgentTask
    {
        $job = $this->agent->call('game.mod_install', ['id' => $server->id, 'name' => $name]);

        return AgentTasks::start($job, 'game.mod_install', [
            'title' => __('Instalace modu :name', ['name' => $name]),
            'done' => __('Mod :name nainstalován', ['name' => $name]),
        ], self::class.'@extensionInstalled', $server);
    }

    /** @throws AgentException */
    public function removeMod(GameServer $server, string $file): void
    {
        $this->agent->call('game.mod_remove', ['id' => $server->id, 'file' => $file]);
    }

    /**
     * SFTP into the server's home (never a shell), with keys and/or a
     * password; a generated password is returned once, the panel keeps none.
     *
     * @throws AgentException
     * @throws LimitReachedException
     */
    public function setSftp(GameServer $server, bool $enabled, string $keys, string $passwordMode = 'keep', ?string $password = null): ?string
    {
        if ($enabled) {
            $this->limits->assertSsh($server->client, SshAccess::Sftp);
        }
        $lines = ManageSsh::parseKeys($keys);
        $params = ['id' => $server->id, 'enabled' => $enabled, 'keys' => $lines];
        $generated = null;
        if ($passwordMode === 'generate') {
            $generated = $password = Str::password(20, symbols: false);
            $passwordMode = 'set';
        }
        if (in_array($passwordMode, ['set', 'remove'], true)) {
            $params['password_mode'] = $passwordMode;
        }
        if ($passwordMode === 'set') {
            $params['password'] = (string) $password;
        }
        $out = $this->agent->call('game.sftp', $params);
        // Switched off, the keys stay in the panel for switching it on again.
        $server->update(['sftp' => $enabled, 'sftp_password' => (bool) ($out['password'] ?? false)]
            + ($enabled ? ['sftp_keys' => $lines === [] ? null : implode("\n", $lines)] : []));

        return $enabled ? $generated : null;
    }

    /** @throws AgentException */
    public function delete(GameServer $server): void
    {
        try {
            $this->agent->call('game.delete', ['id' => $server->id]);
        } catch (AgentException $e) {
            if ($e->errorCode !== 'not_found') {
                throw $e;
            }
        }
        $server->delete();
    }
}

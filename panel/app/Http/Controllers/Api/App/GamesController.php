<?php

namespace App\Http\Controllers\Api\App;

use App\Actions\Games\ManageGameServers;
use App\Enums\Game;
use App\Http\Controllers\Api\App\Concerns\DescribesTasks;
use App\Livewire\Games\GameConsole;
use App\Livewire\Games\GameServerStatus;
use App\Models\AgentTask;
use App\Models\Client;
use App\Models\GameServer;
use App\Services\Agent\AgentException;
use App\Support\AgentTasks;
use App\Support\ConsoleText;
use App\Support\GameSettingsForm;
use App\Support\Limits;
use App\Support\RunningTasks;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Mobile API: game servers (the module on: the route's can:games), a client's own only. */
class GamesController
{
    use DescribesTasks;

    private const NAME = ['string', 'max:64', 'regex:/^[^"\\\\\x00-\x1f]+$/D'];

    private const CPU = ['integer', 'between:0,6400'];

    private const PROJECT = 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/D';

    /** Applied to players at once; making somebody an operator is management (operator()). */
    private const PLAYER_ACTIONS = ['whitelist_on', 'whitelist_off', 'whitelist_add', 'whitelist_remove', 'kick', 'ban', 'pardon', 'ban_ip', 'pardon_ip'];

    public function __construct(private readonly ManageGameServers $games) {}

    public function index(): JsonResponse
    {
        return response()->json(['data' => GameServer::query()->with('client')->orderBy('name')->get()
            ->map(fn (GameServer $s) => $this->describe($s, $this->games->liveState($s)))->all()]);
    }

    public function show(int $game): JsonResponse
    {
        return response()->json(['data' => $this->detail($this->find($game))]);
    }

    /** What a new server can be made of, with the versions offered now. */
    public function options(): JsonResponse
    {
        $versions = $this->games->catalog();

        return response()->json(['data' => collect(Game::all())->filter(fn (Game $g) => $g->available())->map(fn (Game $g) => [
            'id' => $g->value, 'label' => $g->label(), 'default_port' => $g->defaultPort(), 'min_memory_mb' => $g->minMemoryMb(),
            'disk_gb' => $g->diskGb(), 'eula' => $g->is('minecraft'),
            'flavors' => collect($g->flavors())->map(fn (string $label, string $id) => ['id' => $id, 'label' => $label,
                'versions' => array_values($versions[$g->value][$id] ?? [])])->values()->all(),
        ])->values()->all()]);
    }

    public function store(Request $request): JsonResponse
    {
        $type = Game::tryFrom(self::text($request->input('game')));
        $flavor = self::text($request->input('flavor'));
        $data = $request->validate([
            'name' => ['required', ...self::NAME],
            'game' => ['required', 'string', Rule::in(array_map('strval', array_keys(Game::options())))],
            'flavor' => ['required', 'string', Rule::in(array_keys($type?->flavors() ?? []))],
            'version' => ['required', 'string', Rule::in($type === null ? [] : $this->games->versions($type, $flavor))],
            'port' => ['nullable', 'integer', function (string $attribute, mixed $value, Closure $fail) {
                if (! ManageGameServers::portAllowed((int) $value)) {
                    $fail(__('Herní servery používají porty 20000 až 40000 (mimo 27000–27999 pro RCON).'));
                } elseif (GameServer::acrossClients()->where('port', (int) $value)->exists()) {
                    $fail(__('Tenhle port už používá jiný herní server.'));
                }
            }],
            'memory_mb' => ['required', 'integer', 'between:'.max(512, $type?->minMemoryMb() ?? 0).',262144'],
            'cpu_percent' => ['nullable', ...self::CPU],
            'client_id' => ['nullable', 'integer', Rule::in(Gate::allows('clients') ? Client::query()->pluck('id')->all() : [])],
            'eula' => [Rule::requiredIf((bool) $type?->is('minecraft')), 'boolean', ...($type?->is('minecraft') ? ['accepted'] : [])],
        ], ['eula.accepted' => __('Server Minecraftu se bez souhlasu s EULA nespustí.'), 'eula.required' => __('Server Minecraftu se bez souhlasu s EULA nespustí.')]);
        $server = $this->games->create($data);
        $task = AgentTask::query()->where('op', 'game.create')->where('subject_type', $server->getMorphClass())->where('subject_id', $server->id)->latest('id')->first();

        return response()->json(['data' => ['id' => $server->id, 'task' => $task === null ? null : $this->task($task)]], 202);
    }

    /** Name, memory and CPU; what is not sent stays. A running server restarts itself. */
    public function update(Request $request, int $game): JsonResponse
    {
        $server = $this->ready($game);
        $data = $request->validate(['name' => ['sometimes', 'required', ...self::NAME], 'memory_mb' => ['sometimes', 'required', 'integer', 'between:'.max(1024, $server->game->minMemoryMb()).',262144'],
            'cpu_percent' => ['sometimes', 'required', ...self::CPU]]);
        $this->games->updateSettings($server, $data + ['name' => $server->name, 'memory_mb' => $server->memory_mb, 'cpu_percent' => $server->cpu_percent]);

        return response()->json(['data' => $this->detail($server->refresh())]);
    }

    /** The server with its world and backups. */
    public function destroy(int $game): JsonResponse
    {
        $server = $this->find($game);
        $key = 'game-delete:'.$server->id;
        $this->idle($key);

        return $this->started(AgentTasks::queue('game.delete', ['title' => __('Mazání :name', ['name' => $server->name]), 'done' => __('Herní server smazán')],
            ManageGameServers::class, 'delete', [$server], key: $key));
    }

    /** POST /games/{id}/{start|stop|restart}: a world is saved before a stop, so in the background. */
    public function control(int $game, string $action): JsonResponse
    {
        $server = $this->ready($game, ['game.start', 'game.stop', 'game.restart']);

        return $this->started(AgentTasks::queue('game.'.$action, GameServerStatus::controlText($server->name, $action), ManageGameServers::class, 'control', [$server, $action], $server));
    }

    /** The versions it can go to: a world never goes back to an older one. */
    public function versions(int $game): JsonResponse
    {
        return response()->json(['data' => $this->newer($this->find($game))]);
    }

    public function upgrade(Request $request, int $game): JsonResponse
    {
        $server = $this->ready($game, 'game.update');
        $data = $request->validate(['version' => $server->game->is('minecraft') ? ['required', 'string', Rule::in($this->newer($server))] : ['prohibited']]);

        return $this->started($this->games->upgrade($server, $data['version'] ?? null));
    }

    public function console(Request $request, int $game): JsonResponse
    {
        $server = $this->ready($game);
        $data = $request->validate(['lines' => ['nullable', 'integer', 'between:1,1000']]);

        return response()->json(['data' => array_map(function (string $line) {
            ['at' => $at, 'text' => $text] = GameConsole::parse($line);

            return ['at' => $at === '' ? null : rescue(fn () => Carbon::parse($at)->toIso8601String(), null, report: false), 'text' => ConsoleText::tidy($text)];
        }, $this->games->logs($server, (int) ($data['lines'] ?? 200)))]);
    }

    public function command(Request $request, int $game): JsonResponse
    {
        $server = $this->ready($game);
        $data = $request->validate(['command' => ['required', 'string', 'max:1000', 'not_regex:/[\r\n\x00]/']]);

        return response()->json(['data' => ['output' => $this->games->command($server, $data['command'])]]);
    }

    /** Minecraft's lists; who plays now is in the server itself. */
    public function players(int $game): JsonResponse
    {
        $out = $this->games->playerLists($this->ready($game));
        $row = fn (array $p) => ['name' => $p['name'] ?? null, 'ip' => $p['ip'] ?? null, 'level' => $p['level'] ?? null, 'reason' => $p['reason'] ?? null];

        return response()->json(['data' => ['whitelist_on' => (bool) ($out['whitelist_on'] ?? false)]
            + collect(['whitelist', 'ops', 'banned', 'banned_ips'])->mapWithKeys(fn ($list) => [$list => array_map($row, array_values($out[$list] ?? []))])->all()]);
    }

    public function playerAction(Request $request, int $game): JsonResponse
    {
        $server = $this->ready($game);
        $data = $request->validate(['action' => ['required', 'string', Rule::in(self::PLAYER_ACTIONS)]]);
        $action = $data['action'];
        $data += $request->validate([
            'name' => match (true) {
                in_array($action, ['whitelist_on', 'whitelist_off'], true) => ['prohibited'],
                in_array($action, ['ban_ip', 'pardon_ip'], true) => ['required', 'string', 'ip'],
                default => self::player(),
            },
            'reason' => in_array($action, ['kick', 'ban', 'ban_ip'], true) ? ['nullable', 'string', 'max:200', 'not_regex:/[\r\n\x00]/'] : ['prohibited'],
        ]);

        return response()->json(['data' => ['output' => $this->games->playerAction($server, $action, $data['name'] ?? '', $data['reason'] ?? '')]]);
    }

    /** An operator can do anything in the game: given and taken with full management. */
    public function operator(Request $request, int $game): JsonResponse
    {
        $server = $this->ready($game);
        $data = $request->validate(['name' => self::player(), 'operator' => ['required', 'boolean']]);

        return response()->json(['data' => ['output' => $this->games->playerAction($server, $data['operator'] ? 'op' : 'deop', $data['name'])]]);
    }

    public function backups(int $game): JsonResponse
    {
        return response()->json(['data' => array_map(fn (array $b) => ['file' => $b['file'], 'size' => (int) $b['size'], 'created_at' => $b['created_at'] ?? null],
            $this->games->backups($this->ready($game)))]);
    }

    public function backup(int $game): JsonResponse
    {
        return $this->started($this->games->backup($this->ready($game, 'game.backup')));
    }

    /** The world as it was; the server stops for it and starts again. */
    public function restore(int $game, string $file): JsonResponse
    {
        return $this->started($this->games->restore($this->ready($game, 'game.restore'), $file));
    }

    public function settings(int $game, GameSettingsForm $form): JsonResponse
    {
        return response()->json(['data' => $form->read($this->ready($game))]);
    }

    /** Only what changes; it applies after a restart, which a running server gets at once when asked. */
    public function saveSettings(Request $request, int $game, GameSettingsForm $form): JsonResponse
    {
        $server = $this->ready($game, 'game.restart');
        $data = $request->validate(['values' => ['nullable', 'array', 'max:200'], 'secrets' => ['nullable', 'array', 'max:50'],
            'clear' => ['nullable', 'array', 'max:50'], 'clear.*' => ['string', 'max:100'], 'restart' => ['nullable', 'boolean']]);
        $change = $form->change($server, $data['values'] ?? [], $data['secrets'] ?? [], array_values($data['clear'] ?? []));
        $restart = ($data['restart'] ?? false) && $this->runs($server);
        if (! $restart) {
            if ($change !== null) {
                $this->games->{$change[0]}($server, ...$change[1]);
            }

            return $this->started(null);
        }
        // A restart waits for the world to be saved: in the background.
        [$method, $arguments] = $change === null ? ['control', [$server, 'restart']] : [$change[0], [$server, ...$change[1], true]]; // true: with a restart

        return $this->started(AgentTasks::queue('game.restart', ['title' => __('Uložení nastavení a restart :name', ['name' => $server->name]), 'done' => __('Uloženo, server se restartuje')],
            ManageGameServers::class, $method, $arguments, $server));
    }

    /** The ports beside the game's own, and those its plugins wanted and were refused. */
    public function ports(int $game): JsonResponse
    {
        $server = $this->ready($game);

        return response()->json(['data' => ['port' => $server->port, 'proto' => $server->game->proto(), 'extra' => $server->extra_ports ?? [], 'refused' => $this->games->refusedPorts($server)]]);
    }

    /** The whole list; a running server may use a new port after its restart. */
    public function setPorts(Request $request, int $game): JsonResponse
    {
        $server = $this->ready($game, 'game.restart');
        $data = $request->validate(['ports' => ['present', 'array', 'max:50'], 'ports.*' => ['array:port,proto'], 'ports.*.port' => ['required', 'integer', 'between:1025,65535'],
            'ports.*.proto' => ['required', 'in:tcp,udp'], 'restart' => ['nullable', 'boolean']]);
        $this->games->setPorts($server, array_values($data['ports']));

        return ($data['restart'] ?? false) && $this->runs($server) ? $this->control($game, 'restart') : $this->started(null);
    }

    /** Installed plugins or mods; check=1 asks the catalogues for newer versions too. */
    public function addons(Request $request, int $game): JsonResponse
    {
        $server = $this->extensible($game);
        $check = $request->boolean('check');
        $factorio = $server->game->is('factorio');
        $out = $factorio ? $this->games->mods($server, $check) : ['mods' => $this->games->plugins($server, $check)];

        return response()->json(['data' => ['sources' => $server->addonSources(),
            'account' => $factorio ? (bool) ($out['account'] ?? false) : null,
            'installed' => array_map(fn (array $a) => ['file' => $a['file'], 'name' => $a['name'] ?? $a['file'], 'version' => $a['version'] ?? null, 'size' => $a['size'] ?? null,
                'source' => $a['source'] ?? null, 'project' => $factorio ? ($a['name'] ?? null) : ($a['project'] ?? null), 'update' => $a['update'] ?? null], array_values($out['mods'] ?? []))]]);
    }

    public function searchAddons(Request $request, int $game): JsonResponse
    {
        $server = $this->extensible($game);
        $data = $request->validate(['source' => ['required', 'string', Rule::in($server->addonSources())]] + self::query());
        $query = trim($data['query'] ?? '');

        return response()->json(['data' => $server->game->is('factorio')
            ? array_map(fn (array $m) => self::hit(['source' => 'factorio', 'project' => $m['name'], 'name' => ($m['title'] ?? '') ?: $m['name'], 'description' => $m['summary'] ?? '',
                'author' => $m['owner'] ?? '', 'downloads' => $m['downloads_count'] ?? 0, 'url' => 'https://mods.factorio.com/mod/'.rawurlencode($m['name'])]), $this->games->searchMods($server, $query))
            : array_map(self::hit(...), $this->games->searchPlugins($server, $data['source'], $query))]);
    }

    /** Installs or updates one, with what it requires; it applies after a restart. */
    public function installAddon(Request $request, int $game): JsonResponse
    {
        $server = $this->extensible($game);
        $factorio = $server->game->is('factorio');
        $data = $request->validate(['source' => ['required', 'string', Rule::in($server->addonSources())],
            'project' => ['required', 'string', $factorio ? 'regex:/^[A-Za-z0-9][A-Za-z0-9 _.-]{0,99}$/D' : self::PROJECT]]);

        return $this->started($factorio ? $this->games->installMod($server, $data['project']) : $this->games->installPlugin($server, $data['source'], $data['project']));
    }

    public function removeAddon(Request $request, int $game): JsonResponse
    {
        $server = $this->extensible($game);
        $file = validator($request->query(), ['file' => ['required', 'string', 'max:255', 'not_regex:/[\/\\\\\x00-\x1f]/']])->validate()['file'];
        $server->game->is('factorio') ? $this->games->removeMod($server, $file) : $this->games->removePlugin($server, $file);

        return $this->started(null);
    }

    public function searchModpacks(Request $request, int $game): JsonResponse
    {
        $out = $this->games->searchModpacks($this->moddable($game), trim($request->validate(self::query())['query'] ?? ''));
        $has = $out['installed'];

        return response()->json(['data' => ['installed' => $has === null ? null : ['project' => $has['project'], 'name' => $has['name'], 'version' => $has['version']],
            'results' => array_map(self::hit(...), $out['results'])]]);
    }

    public function installModpack(Request $request, int $game): JsonResponse
    {
        $server = $this->moddable($game, 'game.modpack_install');
        $data = $request->validate(['project' => ['required', 'string', self::PROJECT], 'name' => ['nullable', 'string', 'max:100', 'not_regex:/[\p{C}]/u']]);

        return $this->started($this->games->installModpack($server, $data['project'], $data['name'] ?? $data['project']));
    }

    private function find(int $id): GameServer
    {
        return GameServer::query()->findOrFail($id);
    }

    /**
     * An installed server, with none of $ops under way on it.
     *
     * @param  string|list<string>  $ops
     *
     * @throws AgentException
     */
    private function ready(int $id, string|array $ops = []): GameServer
    {
        $server = $this->find($id);
        if ($server->status !== 'active') {
            throw new AgentException('conflict', __('Herní server se ještě instaluje, nebo se instalace nepovedla.'), 'panel');
        }
        $this->idle($ops, $server);

        return $server;
    }

    private function extensible(int $id): GameServer
    {
        $server = $this->ready($id);
        if ($server->addonSources() === []) {
            throw new AgentException('invalid_params', __('Tahle varianta pluginy ani módy nenačítá.'), 'panel');
        }

        return $server;
    }

    /** @param  string|list<string>  $ops */
    private function moddable(int $id, string|array $ops = []): GameServer
    {
        $server = $this->ready($id, $ops);
        if (! $server->takesModpacks()) {
            throw new AgentException('invalid_params', __('Modpacky jdou jen na server s módy (Fabric, Forge, NeoForge).'), 'panel');
        }

        return $server;
    }

    /** @param  string|list<string>  $ops */
    private function idle(string|array $ops, ?GameServer $server = null): void
    {
        if ($ops !== [] && RunningTasks::has($ops, $server)) {
            throw new AgentException('conflict', __('Tahle operace už běží.'), 'panel');
        }
    }

    private function runs(GameServer $server): bool
    {
        return in_array($server->runState($this->games->liveState($server)), ['running', 'starting'], true);
    }

    /** @return list<string> */
    private function newer(GameServer $server): array
    {
        return $server->game->is('minecraft')
            ? array_values(array_filter($this->games->versions($server->game, $server->flavor), fn (string $v) => version_compare($v, $server->version, '>='))) : [];
    }

    /** @return array<string, mixed> */
    private function detail(GameServer $server): array
    {
        // Asked for itself: it also settles an install that has no task any more.
        $live = $server->status === 'failed' ? null : rescue(fn () => $this->games->status($server), null, report: false);

        return $this->describe($server, $live) + [
            'can' => ['console' => $server->game->hasConsole(), 'player_lists' => $server->game->is('minecraft'),
                'settings' => $server->game->is('minecraft') || $server->game->is('factorio') || $server->game->hasOwnSettings(),
                'addons' => $server->addonSources() === [] ? null : ($server->game->is('factorio') || ($server->game->addons($server->flavor)['kind'] ?? null) === 'mods' ? 'mods' : 'plugins'),
                'modpacks' => $server->takesModpacks()],
            'command_suggestions' => $server->game->hasConsole() ? $server->commandSuggestions() : [],
        ];
    }

    /**
     * @param  array<string, mixed>|null  $live
     * @return array<string, mixed>
     */
    private function describe(GameServer $s, ?array $live): array
    {
        $state = $s->playState($live);
        $players = $live['players'] ?? null;

        return [
            'id' => $s->id, 'name' => $s->name, 'game' => $s->game->value, 'game_label' => $s->game->label(), 'flavor' => $s->flavor, 'flavor_label' => $s->flavorLabel(),
            'version' => $s->version, 'version_label' => $s->versionLabel(), 'address' => $s->address(), 'port' => $s->port, 'proto' => $s->game->proto(),
            'state' => $state, 'state_label' => GameServer::runStateBadge($state)['label'],
            'players' => $players === null ? null : ['online' => (int) $players['online'], 'max' => $players['max'] ?? null, 'names' => $players['names'] ?? []],
            'memory_mb' => $s->memory_mb, 'memory_used' => $live['memory_bytes'] ?? null, 'cpu_percent' => $s->cpu_percent,
            // Two samples give the load, as the panel counts it.
            'cpu' => isset($live['cpu_nsec']) ? ['used_ms' => intdiv((int) $live['cpu_nsec'], 1_000_000), 'at_ms' => (int) now()->getPreciseTimestamp(3)] : null,
            'running_since' => isset($live['since']) && in_array($state, ['running', 'starting'], true) ? Carbon::createFromTimestamp((int) $live['since'])->toIso8601String() : null,
            'client_id' => Limits::forCurrentUser() === null ? $s->client_id : null, 'client' => Limits::forCurrentUser() === null ? $s->client?->name : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $h
     * @return array<string, mixed>
     */
    private static function hit(array $h): array
    {
        return ['source' => $h['source'], 'project' => $h['project'], 'name' => $h['name'], 'description' => $h['description'] ?? '', 'author' => $h['author'] ?? '',
            'downloads' => (int) ($h['downloads'] ?? 0), 'icon' => $h['icon'] ?? null, 'url' => $h['url'] ?? null];
    }

    /** @return array<string, list<string>> */
    private static function query(): array
    {
        return ['query' => ['nullable', 'string', 'max:100', 'not_regex:/[\r\n]/']];
    }

    /** @return list<string> */
    private static function player(): array
    {
        return ['required', 'string', 'regex:/^[A-Za-z0-9_]{3,16}$/D'];
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}

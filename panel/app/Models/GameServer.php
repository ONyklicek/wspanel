<?php

namespace App\Models;

use App\Enums\Game;
use App\Models\Concerns\OwnedByClient;
use Illuminate\Database\Eloquent\Model;

/**
 * A game server (the optional Herní servery module). The agent keeps the
 * rest (RCON password, unit, files) under the same id.
 *
 * @property int $id
 * @property ?int $client_id
 * @property string $name
 * @property Game $game
 * @property string $flavor
 * @property string $version
 * @property ?string $build
 * @property int $port
 * @property ?list<array{port: int, proto: string}> $extra_ports what its plugins and mods listen on themselves
 * @property int $memory_mb
 * @property int $cpu_percent
 * @property string $status installing | active | failed
 * @property ?string $error
 * @property bool $backup_stopped stopped while it is backed up
 * @property bool $sftp
 * @property ?string $sftp_keys
 * @property bool $sftp_password
 */
class GameServer extends Model
{
    use OwnedByClient;

    protected $fillable = ['name', 'game', 'flavor', 'version', 'build', 'port', 'extra_ports', 'memory_mb', 'cpu_percent', 'backup_stopped', 'status', 'error', 'sftp', 'sftp_keys', 'sftp_password'];

    protected function casts(): array
    {
        return ['game' => Game::class, 'port' => 'integer', 'extra_ports' => 'array', 'memory_mb' => 'integer', 'cpu_percent' => 'integer', 'backup_stopped' => 'boolean', 'sftp' => 'boolean', 'sftp_password' => 'boolean'];
    }

    public function flavorLabel(): string
    {
        return $this->game->flavors()[$this->flavor] ?? $this->flavor;
    }

    /** "Paper 1.21.10 #130", "Factorio 2.1.24". */
    public function versionLabel(): string
    {
        $name = $this->game->is('minecraft') ? ($this->flavor === 'neoforge' ? 'NeoForge' : ucfirst($this->flavor)) : $this->game->label();
        if ($this->version === 'latest') {
            // Steam: no versions, only builds.
            return trim($name.' '.($this->build ? __('build :build', ['build' => $this->build]) : __('nejnovější')));
        }

        return trim($name.' '.$this->version.($this->build ? ' #'.$this->build : ''));
    }

    public function address(): string
    {
        $host = (string) (parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'server');

        return $this->game->connectHint($host, $this->port);
    }

    /** The server's own user: its files, its SFTP login. */
    public function systemUser(): string
    {
        return 'wsg_'.$this->id;
    }

    /** "wsg_7@panel.example.com" for an SFTP client. */
    public function sftpTarget(): string
    {
        return $this->systemUser().'@'.(config('panel.ssh_host') ?: parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'server');
    }

    /**
     * What the server does now, from its install status and the agent's unit
     * state: installing | failed | running | starting | stopping | crashed |
     * stopped | unknown (the agent did not answer).
     *
     * @param  array<string, mixed>|null  $live  ManageGameServers::liveState()
     */
    public function runState(?array $live): string
    {
        return match (true) {
            $this->status === 'installing' => 'installing',
            $this->status === 'failed' => 'failed',
            $live === null || ! isset($live['state']) => 'unknown',
            $live['state'] === 'active' => 'running',
            in_array($live['state'], ['activating', 'reloading'], true) => 'starting',
            $live['state'] === 'deactivating' => 'stopping',
            $live['state'] === 'failed' => 'crashed',
            default => 'stopped',
        };
    }

    /**
     * runState() made finer: a game's unit is "active" long before the world
     * is loaded; it counts as running once the agent finds it ready (its
     * console answers).
     *
     * @param  array<string, mixed>|null  $live
     */
    public function playState(?array $live): string
    {
        $state = $this->runState($live);
        // The agent says so (ready); one from before that flag: once the players answer.
        if ($state === 'running' && ! ($live['ready'] ?? isset($live['players']))) {
            return 'starting';
        }

        return $state;
    }

    /**
     * Where its plugins or mods can be searched and installed from (none: it loads none).
     *
     * @return list<string>
     */
    public function addonSources(): array
    {
        if ($this->game->is('factorio')) {
            return ['factorio'];
        }
        $addons = $this->game->is('minecraft') ? $this->game->addons($this->flavor) : null;

        return $addons === null ? [] : (($addons['hangar'] ?? false) ? ['modrinth', 'hangar'] : ['modrinth']);
    }

    /** Modpacks (Modrinth's .mrpack) go onto the mod loaders' servers. */
    public function takesModpacks(): bool
    {
        return $this->game->is('minecraft') && in_array($this->flavor, ['neoforge', 'forge', 'fabric'], true);
    }

    /** @return list<string> commands offered under its console */
    public function commandSuggestions(): array
    {
        return $this->game->consoleCommands() ?? match ($this->game->engine()) {
            'minecraft' => ['list', 'say ', 'save-all', 'time set day', 'weather clear', 'tps', 'whitelist add ', 'op '],
            'factorio' => ['/players', '/save', '/time', '/admins', '/promote ', '/kick '],
            default => [], // a package's own game says them itself (console.commands)
        };
    }

    /** @return array{label: string, color: string} */
    public static function runStateBadge(string $state): array
    {
        return match ($state) {
            'installing' => ['label' => __('instaluje se'), 'color' => 'warning'],
            'failed' => ['label' => __('instalace selhala'), 'color' => 'danger'],
            'running' => ['label' => __('běží'), 'color' => 'success'],
            'starting' => ['label' => __('spouští se'), 'color' => 'warning'],
            'stopping' => ['label' => __('zastavuje se'), 'color' => 'warning'],
            'crashed' => ['label' => __('spadl'), 'color' => 'danger'],
            'stopped' => ['label' => __('zastaveno'), 'color' => 'gray'],
            default => ['label' => __('neznámý'), 'color' => 'gray'],
        };
    }
}

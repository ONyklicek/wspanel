<?php

namespace App\Livewire\Games;

use App\Actions\Games\ManageGameServers;
use App\Actions\Sites\ManageSsh;
use App\Enums\Game;
use App\Livewire\Concerns\TranslatesPageText;
use App\Livewire\Concerns\WatchesAgentTasks;
use App\Models\AgentTask;
use App\Models\GameServer;
use App\Services\Agent\AgentException;
use App\Support\AgentTasks;
use App\Support\PageActions;
use App\Support\RunningTasks;
use App\Support\Toast;
use App\Wire\Actions\Action;
use App\Wire\Resources\GameServerResource;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use NyonCode\WireCore\Core\Resources\Navigation\NavigationItem;
use NyonCode\WireCore\Infolists\Infolist;
use NyonCode\WireForms\Components\Radio;
use NyonCode\WireForms\Components\Repeater;
use NyonCode\WireForms\Components\Select;
use NyonCode\WireForms\Components\Textarea;
use NyonCode\WireForms\Components\TextInput;
use NyonCode\WireForms\Components\Toggle;
use NyonCode\WirePanels\Resources\Pages\ViewPage;

/** One game server: state and players, console, log, backups. */
class ViewGameServer extends ViewPage
{
    use TranslatesPageText;
    use WatchesAgentTasks;

    protected static ?string $resource = GameServerResource::class;

    /** @var list<array{file: string, size: int, created_at: string}>|null */
    public ?array $backups = null;

    /** @var list<array{file: string, size: int, modified: string}> */
    public array $offsite = [];

    /** @var list<array{port: int, proto: string}> ports a plugin wanted and was refused */
    #[Locked]
    public array $refusedPorts = [];

    public function mount(mixed $record = null): void
    {
        parent::mount($record);
    }

    public function server(): GameServer
    {
        /** @var GameServer */
        return $this->nativeRecord();
    }

    protected function agentTaskSubject(): ?Model
    {
        return $this->server();
    }

    /** An install, update, backup or restore ended: the state and the backups as they are now. */
    protected function agentTaskFinished(AgentTask $task): void
    {
        $this->refreshStatus();
        $this->loadBackups();
    }

    public function getTitle(): ?string
    {
        return $this->nativeRecord()?->name ?? __('Herní server');
    }

    public function breadcrumbs(): array
    {
        return [
            NavigationItem::make(__('Herní servery'))->url(GameServerResource::url('index')),
            NavigationItem::make((string) $this->getTitle()),
        ];
    }

    public function infolist(): Infolist
    {
        return Infolist::make()->schema([]);
    }

    /** The live status above redraws itself; this tells it something changed now. */
    public function refreshStatus(): void
    {
        $this->dispatch('game-refresh');
    }

    /** Plugins open their ports while the server starts: asked again once it runs. */
    #[On('game-state-changed')]
    public function loadRefusedPorts(): void
    {
        if (in_array($this->server()->status, ['installing', 'failed'], true)) {
            return;
        }
        $this->refusedPorts = rescue(fn () => app(ManageGameServers::class)->refusedPorts($this->server()), [], report: false);
    }

    /** One click: what the plugins wanted is allowed and the server restarted. */
    public function allowRefusedPorts(): void
    {
        $this->savePorts([...($this->server()->extra_ports ?? []), ...$this->refusedPorts], restart: true);
    }

    /** @param  list<array{port: int, proto: string}>  $ports */
    private function savePorts(array $ports, bool $restart): void
    {
        $games = app(ManageGameServers::class);
        try {
            $games->setPorts($this->server(), $ports);
        } catch (AgentException $e) {
            Toast::error(__('Porty se nepodařilo uložit'), $e->getMessage());

            return;
        }
        $server = $this->server()->refresh();
        $running = ($games->liveState($server)['state'] ?? '') === 'active';
        if ($running && $restart) {
            AgentTasks::queue('game.restart', GameServerStatus::controlText($server->name, 'restart'), ManageGameServers::class, 'control', [$server, 'restart'], $server);
        } else {
            Toast::success(__('Porty uloženy'), $running ? __('Nové porty začnou platit po restartu serveru.') : null);
        }
        $this->loadRefusedPorts();
        $this->refreshStatus();
    }

    public function loadBackups(): void
    {
        try {
            $this->backups = app(ManageGameServers::class)->backups($this->server());
            $this->offsite = app(ManageGameServers::class)->offsiteCopies($this->server());
        } catch (AgentException $e) {
            Toast::error(__('Zálohy se nepodařilo načíst'), $e->getMessage());
        }
    }

    public function backupNow(): void
    {
        try {
            app(ManageGameServers::class)->backup($this->server());
        } catch (AgentException $e) {
            Toast::error(__('Záloha selhala'), $e->getMessage());
        }
        $this->loadBackups();
    }

    public function fetchOffsite(string $file): void
    {
        try {
            app(ManageGameServers::class)->fetchOffsite($this->server(), $file);
        } catch (AgentException $e) {
            Toast::error(__('Stažení selhalo'), $e->getMessage());
        }
        $this->loadBackups();
    }

    public function restore(string $file): void
    {
        try {
            app(ManageGameServers::class)->restore($this->server(), $file);
        } catch (AgentException $e) {
            Toast::error(__('Obnova selhala'), $e->getMessage());
        }
        $this->refreshStatus();
    }

    protected function headerActions(): array
    {
        $server = fn () => $this->server();

        return PageActions::arrange([
            Action::make('settings')->label(__('Upravit'))->icon('outline:pencil-square')->color('gray')
                ->modalDescription(__('Nová paměť a procesor platí po restartu serveru (běžící server se restartuje sám).'))
                ->fillFormUsing(fn () => ['name' => $server()->name, 'memory_mb' => $server()->memory_mb, 'cpu_percent' => $server()->cpu_percent, 'backup_stopped' => $server()->backup_stopped])
                ->form([
                    TextInput::make('name')->label(__('Název'))->required()->maxLength(64)->rules(['max:64', 'regex:/^[^"\\\\\x00-\x1f]+$/']),
                    TextInput::make('memory_mb')->label(__('Paměť (MB)'))->integer()->required()->rules(['required', 'integer', 'between:1024,262144']),
                    TextInput::make('cpu_percent')->label(__('Procesor (% jednoho jádra, 0 = bez omezení)'))->integer()->rules(['nullable', 'integer', 'between:0,6400']),
                    Toggle::make('backup_stopped')->label(__('Při záloze server zastavit'))
                        ->helperText(__('Také při noční záloze (mezi 4. a 5. hodinou). Hráči se odpojí, server se hned po zabalení dat zase spustí. Záloha je pak úplná; hodí se hlavně pro Folii, která neumí svět uložit na povel.')),
                ])
                ->action(function (array $data) use ($server) {
                    try {
                        app(ManageGameServers::class)->updateSettings($server(), $data);
                        Toast::success(__('Nastavení uloženo'));
                    } catch (AgentException $e) {
                        Toast::error(__('Nastavení se nepodařilo uložit'), $e->getMessage());
                    }
                    $this->refreshStatus();
                }),
            Action::make('ports')->label(__('Další porty'))->icon('outline:signal')->color('gray')
                ->modalHeading(__('Další porty'))
                ->modalDescription(fn () => __('Pro pluginy a módy, které samy otevírají port: webová mapa, hlasový chat, server resource packu. Port se povolí serveru a otevře ve firewallu. Hlavní port :port sem nepatří.', ['port' => $server()->port]))
                ->modalWidth('2xl')
                ->fillFormUsing(fn () => ['ports' => self::portRows($server()->extra_ports ?? []), 'restart' => true])
                ->form([
                    Repeater::make('ports')->label(__('Porty'))->table()->addButtonLabel(__('Přidat port'))->schema([
                        TextInput::make('port')->label(__('Port'))->integer()->placeholder('8100')->required()->rules(['required', 'integer', 'between:1025,65535']),
                        Select::make('proto')->label(__('Protokol'))->options(['tcp' => 'TCP', 'udp' => 'UDP', 'both' => 'TCP + UDP'])->default('tcp')->required()->rules(['in:tcp,udp,both']),
                    ]),
                    Toggle::make('restart')->label(__('Běžící server hned restartovat'))->helperText(__('Nový port může server otevřít až po restartu.')),
                ])
                ->action(function (array $data) {
                    $ports = [];
                    foreach ((array) ($data['ports'] ?? []) as $row) {
                        foreach ($row['proto'] === 'both' ? ['tcp', 'udp'] : [$row['proto']] as $proto) {
                            $ports[] = ['port' => (int) $row['port'], 'proto' => $proto];
                        }
                    }
                    $this->savePorts($ports, (bool) ($data['restart'] ?? false));
                }),
            Action::make('sftp')->label('SFTP')->icon('outline:folder-arrow-down')->color('gray')
                ->modalHeading(fn () => __('SFTP pro :name', ['name' => $server()->name]))
                ->modalDescription(fn () => __('Přihlášení jako :user (port :port) do složky serveru; jen přenos souborů, žádný shell. Opakovaně chybná přihlášení zablokuje fail2ban.', ['user' => $server()->systemUser(), 'port' => config('panel.ssh_port')]))
                ->modalWidth('2xl')
                ->fillFormUsing(fn () => ['enabled' => $server()->sftp, 'keys' => (string) $server()->sftp_keys, 'password_mode' => 'keep'])
                ->form(fn () => [
                    Toggle::make('enabled')->label(__('Povolit SFTP'))->live(),
                    Radio::make('password_mode')->label(__('Heslo'))->required()->live()
                        ->options($server()->sftp_password
                            ? ['keep' => __('Ponechat současné'), 'generate' => __('Vygenerovat nové'), 'set' => __('Zadat vlastní'), 'remove' => __('Zrušit (jen klíče)')]
                            : ['keep' => __('Bez hesla (jen klíče)'), 'generate' => __('Vygenerovat heslo'), 'set' => __('Zadat vlastní')])
                        ->rules(['in:keep,generate,set,remove'])
                        ->visible(fn ($get) => (bool) $get('enabled')),
                    TextInput::make('password')->label(__('Nové heslo'))->password()->revealable()->minLength(12)->maxLength(128)
                        ->rules(['min:12', 'max:128', 'regex:/^[\x20-\x39\x3b-\x7e]+$/'])
                        ->validationMessages(['regex' => __('Jen tisknutelné ASCII znaky bez dvojtečky.')])
                        ->visible(fn ($get) => $get('enabled') && $get('password_mode') === 'set')->requiredIf('password_mode', 'set'),
                    Textarea::make('keys')->label(__('Veřejné klíče'))->rows(4)->placeholder(__('ssh-ed25519 AAAA… jmeno@pocitac'))
                        ->helperText(__('Jeden na řádek. Klíč je bezpečnější než heslo.'))
                        ->visible(fn ($get) => (bool) $get('enabled'))
                        ->required(fn ($get) => $get('enabled') && ! in_array($get('password_mode') ?? 'keep', ['generate', 'set'], true)
                            && ! ($server()->sftp_password && ($get('password_mode') ?? 'keep') === 'keep'))
                        ->rules([function (string $attribute, mixed $value, \Closure $fail) {
                            if (trim((string) $value) !== '' && ManageSsh::parseKeys((string) $value) === []) {
                                $fail(__('Nenašel jsem žádný platný klíč.'));
                            }
                        }])
                        ->validationMessages(['required' => __('Zadejte veřejný klíč, nebo nastavte heslo.')]),
                ])
                ->action(function (array $data) use ($server) {
                    try {
                        $generated = app(ManageGameServers::class)->setSftp($server(), (bool) $data['enabled'], (string) ($data['keys'] ?? ''), (string) ($data['password_mode'] ?? 'keep'), $data['password'] ?? null);
                        $login = 'sftp -P '.config('panel.ssh_port').' '.$server()->sftpTarget();
                        match (true) {
                            ! $data['enabled'] => Toast::success(__('SFTP vypnuto')),
                            $generated !== null => Toast::secret(__('SFTP zapnuto'), __(':login
Heslo (zobrazí se jen teď): :generated', ['login' => $login, 'generated' => $generated])),
                            default => Toast::success(__('SFTP zapnuto'), $login),
                        };
                    } catch (AgentException $e) {
                        Toast::error(__('Nastavení SFTP selhalo'), $e->getMessage());
                    }
                }),
            Action::make('upgrade')->busyWhile(fn () => RunningTasks::has('game.update', $this->server()))->label(__('Aktualizovat'))->icon('outline:arrow-path')->color('gray')
                ->modalDescription(fn () => match (true) {
                    $server()->game->is('minecraft') => __('Stáhne nejnovější sestavení zvolené verze (nebo novější verzi). Server se na chvíli zastaví. Svět se na novější verzi převede a zpět už nejde: zálohu udělejte předem.'),
                    $server()->game->is('factorio') => __('Stáhne nejnovější stabilní Factorio. Server se na chvíli zastaví, mapa zůstane.'),
                    default => __('Stáhne nejnovější build hry (u Steamu jen změněné soubory). Server se na chvíli zastaví, data zůstanou.'),
                })
                ->form(fn () => $server()->game->is('minecraft') ? [
                    Select::make('version')->label(__('Verze'))->required()
                        ->options(collect(app(ManageGameServers::class)->versions($server()->game, $server()->flavor))
                            ->filter(fn ($v) => version_compare($v, $server()->version, '>='))->mapWithKeys(fn ($v) => [$v => $v])->all())
                        ->default($server()->version),
                ] : [])
                ->action(function (array $data) use ($server) {
                    try {
                        app(ManageGameServers::class)->upgrade($server(), $data['version'] ?? null);
                    } catch (AgentException $e) {
                        Toast::error(__('Aktualizace selhala'), $e->getMessage());
                    }
                    $this->refreshStatus();
                }),
            Action::make('delete')->busyWhile(fn () => RunningTasks::has('game.delete', $this->server()))->label(__('Smazat'))->icon('outline:trash')->color('danger')
                ->requiresConfirmation()
                ->modalDescription(__('Server se zastaví a smaže i se světem a zálohami. Jeho porty se ve firewallu zavřou.'))
                // Stopping it (the world is saved) and removing it: in the background, the list meanwhile.
                ->action(function () use ($server) {
                    AgentTasks::queue('game.delete', ['title' => __('Mazání :name', ['name' => $server()->name]), 'done' => __('Herní server smazán')],
                        ManageGameServers::class, 'delete', [$server()]);
                    $this->redirect(GameServerResource::url('index'));
                }),
        ], primary: null);
    }

    /**
     * The form's rows: a port open for both protocols is one row.
     *
     * @param  list<array{port: int, proto: string}>  $ports
     * @return list<array{port: int, proto: string}>
     */
    private static function portRows(array $ports): array
    {
        return collect($ports)->groupBy('port')
            ->map(fn ($same, $port) => ['port' => (int) $port, 'proto' => $same->count() > 1 ? 'both' : $same->first()['proto']])->values()->all();
    }

    public function render(): View
    {
        return view('livewire.games.view', [
            'title' => $this->getTitle(),
            'breadcrumbs' => $this->breadcrumbs(),
            'headerActions' => $this->renderedHeaderActions(),
            'subNavigation' => $this->subNavigation($this->nativeRecord()),
            'server' => $this->server(),
        ]);
    }
}

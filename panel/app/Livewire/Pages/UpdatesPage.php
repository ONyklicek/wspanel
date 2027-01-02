<?php

namespace App\Livewire\Pages;

use App\Actions\System\ManageSystem;
use App\Actions\System\ManageUpdates;
use App\Actions\System\ManageVulnerabilities;
use App\Livewire\Concerns\StaysCurrent;
use App\Livewire\Concerns\TranslatesPageText;
use App\Livewire\Concerns\WatchesBackgroundJobs;
use App\Services\Agent\AgentException;
use App\Support\ConsoleText;
use App\Support\Lang;
use App\Support\PanelRelease;
use App\Support\ServerTime;
use App\Support\Toast;
use App\Wire\Actions\Action;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use NyonCode\WireForms\Components\Radio;
use NyonCode\WireForms\Components\TextInput;
use NyonCode\WireForms\Components\Toggle;
use NyonCode\WirePanels\Pages\Page;

/** System updates, automatic security updates and restarting the server. */
class UpdatesPage extends Page
{
    use StaysCurrent;
    use TranslatesPageText;
    use WatchesBackgroundJobs;

    protected static string $view = 'livewire.pages.updates';

    protected static ?string $permission = 'admin';

    protected ?string $title = 'Aktualizace systému';

    protected static ?string $slug = 'updates';

    protected static ?string $navigationLabel = 'Aktualizace';

    protected static ?string $navigationIcon = 'outline:arrow-path-rounded-square';

    protected static ?string $navigationGroup = 'security';

    protected static int $navigationSort = 30;

    /** @var array<string, mixed>|null */
    public ?array $updates = null;

    public ?string $error = null;

    /** @var list<string> the packages ticked in the list */
    public array $selected = [];

    /** @var list<string> the packages the running upgrade installs (their buttons turn) */
    public array $upgradingNames = [];

    /** Show only security updates in the list. */
    public bool $securityOnly = false;

    /** What the last package upgrade was (its title), while its log is kept. */
    public ?string $sysLogTitle = null;

    /** A hash of the log the browser has (the log itself never rides the snapshot). */
    public string $sysLogSeen = '';

    /** @var list<string>|null the package upgrade's log, read once a request */
    protected ?array $sysLogLines = null;

    /** The cache entry naming the last package upgrade's run (its log in the journal). */
    public const SYS_RUN = 'updates.sys-upgrade-run';

    public function mount(): void
    {
        $this->load();
        $this->loadUpgrade();
        $this->loadSysLog();
    }

    /** Which package upgrade's log there is to show (its title), if any. */
    public function loadSysLog(): void
    {
        $run = Cache::get(self::SYS_RUN);
        $this->sysLogTitle = is_array($run) ? (string) ($run['title'] ?? '') : null;
        $this->sysLogLines = null;
    }

    /**
     * The output of the running (or last) package upgrade: apt's lines, which
     * the agent reads from the journal of the upgrade's unit.
     *
     * @return list<string>
     */
    public function sysLog(): array
    {
        if ($this->sysLogLines !== null) {
            return $this->sysLogLines;
        }
        $run = Cache::get(self::SYS_RUN);
        if (! is_array($run) || ! is_string($run['run'] ?? null)) {
            return $this->sysLogLines = [];
        }
        try {
            return $this->sysLogLines = self::readableLog(app(ManageUpdates::class)->upgradeLog($run['run']));
        } catch (AgentException) {
            // The agent restarts while it upgrades itself: the next poll reads it again.
            return $this->sysLogLines = [];
        }
    }

    /** Polled while the upgrade runs: new output goes to the browser as an event. */
    public function pollSysLog(): void
    {
        $lines = $this->sysLog();
        $hash = md5(implode("\n", $lines));
        if ($lines !== [] && $hash !== $this->sysLogSeen) {
            $this->sysLogSeen = $hash;
            // The agent sends the log's tail, not a part after an offset: the
            // browser redraws it, staying where the reader scrolled to.
            $this->dispatch('sys-upgrade-log', content: ConsoleText::html(implode("\n", $lines)), reset: true, keep: true);
        }
        $this->skipRender();
    }

    public function load(bool $refresh = false): void
    {
        try {
            $this->updates = app(ManageUpdates::class)->status($refresh);
            $this->error = null;
        } catch (AgentException $e) {
            $this->error = $e->getMessage();
        }
    }

    protected function backgroundJobKeys(): array
    {
        return ['sys-upgrade', 'updates-refresh', 'updates-auto', 'vulnerabilities'];
    }

    protected function backgroundJobFinished(string $key, bool $ok): void
    {
        if ($key === 'sys-upgrade') {
            $this->loadSysLog();
            $this->selected = [];
            $this->upgradingNames = [];
            // The list anew after an upgrade (apt-get update): in the background too.
            $this->refresh();
            $this->checkVulnerabilities();

            return;
        }
        $this->load();
    }

    /** @return array<string, mixed>|null */
    public function vulnerabilities(): ?array
    {
        return app(ManageVulnerabilities::class)->report();
    }

    public function checkVulnerabilities(): void
    {
        try {
            app(ManageVulnerabilities::class)->check();
            $this->loadBackgroundJobs();
        } catch (AgentException $e) {
            Toast::error(__('Kontrola zranitelných balíčků selhala'), $e->getMessage());
        }
    }

    /** Whether an upgrade runs now (the buttons wait for it). */
    public function upgrading(): bool
    {
        return isset($this->backgroundJobs['sys-upgrade']);
    }

    /** @return list<string> names of the packages that have an update */
    private function upgradableNames(): array
    {
        return array_values(array_map(fn (array $p) => (string) $p['name'], $this->updates['packages'] ?? []));
    }

    /**
     * Starts an upgrade in the background: 'all', 'security' or the given
     * packages (only those in the list of updates are taken).
     *
     * @param  list<string>  $packages
     */
    public function upgradeNow(string $what = 'packages', array $packages = []): void
    {
        if ($this->upgrading()) {
            Toast::warning(__('Aktualizace už běží'), __('Počkejte, až doběhne.'));

            return;
        }
        $packages = array_values(array_intersect($this->upgradableNames(), $packages));
        if ($what === 'packages' && $packages === []) {
            Toast::warning(__('Nic nevybráno'), __('Zaškrtněte balíčky, které se mají aktualizovat.'));

            return;
        }
        $title = match ($what) {
            'all' => __('Instalace všech aktualizací'),
            'security' => __('Instalace bezpečnostních aktualizací'),
            default => count($packages) === 1 ? __('Aktualizace :name', ['name' => $packages[0]])
                : Lang::count(count($packages), 'Aktualizace :count balíčku', 'Aktualizace :count balíčků', 'Aktualizace :count balíčků'),
        };
        $run = bin2hex(random_bytes(8));
        try {
            $job = app(ManageUpdates::class)->upgrade($what === 'security', $what === 'packages' ? $packages : [], $run);
            Cache::put(self::SYS_RUN, ['run' => $run, 'title' => $title], now()->addDay());
            $this->sysLogTitle = $title;
            $this->sysLogSeen = '';
            $this->upgradingNames = match ($what) {
                'all' => $this->upgradableNames(),
                'security' => array_values(array_map(fn (array $p) => (string) $p['name'], array_filter($this->updates['packages'] ?? [], fn (array $p) => (bool) ($p['security'] ?? false)))),
                default => $packages,
            };
            $this->startBackgroundJob('sys-upgrade', $job, ['title' => $title, 'done' => __('Aktualizace nainstalovány'), 'body' => null]);
        } catch (AgentException $e) {
            Toast::error(__('Aktualizace selhala'), $e->getMessage());
        }
    }

    public function upgradeOne(string $name): void
    {
        $this->upgradeNow('packages', [$name]);
    }

    public function upgradeSelected(): void
    {
        $this->upgradeNow('packages', $this->selected);
    }

    /** Ticks every shown package, or none when all are ticked. */
    public function toggleAll(): void
    {
        $shown = array_column($this->shownPackages(), 'name');
        $this->selected = array_diff($shown, $this->selected) === [] ? [] : $shown;
    }

    /** @return list<array{name: string, from: string, to: string, security: bool}> security ones first */
    public function shownPackages(): array
    {
        return collect($this->updates['packages'] ?? [])
            ->when($this->securityOnly, fn ($c) => $c->where('security', true))
            ->sortBy([['security', 'desc'], ['name', 'asc']])->values()->all();
    }

    /** apt-get update takes as long as the mirrors: in the background. */
    public function refresh(): void
    {
        $this->queueBackgroundJob('updates-refresh', ['title' => __('Obnova seznamu balíčků'), 'done' => __('Seznam balíčků obnoven')],
            ManageUpdates::class, 'status', [true]);
    }

    /** @var array<string, mixed>|null the panel's own upgrade (agent's panel.upgrade_status) */
    public ?array $upgrade = null;

    /** Upgrades WSPanel to the newer release (the agent runs it as its own unit). */
    public function upgradePanel(bool $force = false): void
    {
        $release = PanelRelease::available();
        if ($release === null) {
            Toast::warning(__('Není na co aktualizovat'), __('Tento server má nejnovější verzi.'));

            return;
        }
        if (! $force && $behind = app(ManageUpdates::class)->standbyBehind($release['version'], fresh: true)) {
            Toast::warning(__('Nejdřív aktualizujte zrcadlo'), ManageUpdates::behindText($behind));

            return;
        }
        try {
            app(ManageUpdates::class)->upgradePanel($release['version'], $force);
            Toast::success(__('Aktualizace na :version začala', ['version' => $release['version']]), __('Panel bude pár minut nedostupný, stránka se po aktualizaci obnoví sama.'));
        } catch (AgentException $e) {
            Toast::error(__('Aktualizaci se nepodařilo spustit'), $e->getMessage());
        }
        $this->loadUpgrade();
    }

    public function loadUpgrade(): void
    {
        try {
            $this->upgrade = app(ManageUpdates::class)->panelUpgradeStatus();
        } catch (AgentException) {
            $this->upgrade = null;
        }
        // A failed upgrade to a version this server already has (or passed,
        // e.g. upgraded from the command line since) is history, not news.
        $current = PanelRelease::current();
        if (($this->upgrade['state'] ?? null) === 'failed' && $current !== null && version_compare($current, (string) ($this->upgrade['version'] ?? ''), '>=')) {
            $this->upgrade = null;
        }
        if (isset($this->upgrade['log'])) {
            $this->upgrade['log'] = self::readableLog($this->upgrade['log']);
        }
    }

    /**
     * The upgrade's log without terminal colours and download progress bars.
     *
     * @param  list<string>  $lines
     * @return list<string>
     */
    public static function readableLog(array $lines): array
    {
        $out = [];
        foreach ($lines as $line) {
            $line = (string) preg_replace('/\e\[[0-9;]*[A-Za-z]/', '', $line);
            if (trim($line) === '' || preg_match('/^[\s#=O.\-]*(\d{1,3}\.\d%)?\s*$/', $line)) {
                continue;
            }
            $out[] = $line;
        }

        return $out;
    }

    /** Asks GitHub for the newest WSPanel now (otherwise every few hours). */
    public function checkRelease(): void
    {
        $out = PanelRelease::check();
        $out['error'] !== null
            ? Toast::error(__('Novou verzi se nepodařilo zjistit'), $out['error'])
            : (PanelRelease::available() !== null
                ? Toast::success(__('K dispozici je WSPanel :version', ['version' => $out['version']]))
                : Toast::success(__('WSPanel je aktuální')));
    }

    /** Release candidates offered too, or releases only (the default). */
    public function togglePreReleases(): void
    {
        abort_unless(Gate::allows('admin'), 403);
        $on = ! PanelRelease::preReleases();
        PanelRelease::setPreReleases($on);
        $on
            ? Toast::success(__('Nabízejí se i testovací verze'), __('Release candidates před vydáním: nové funkce dřív, ale mohou obsahovat chyby.'))
            : Toast::success(__('Nabízejí se jen stabilní verze'));
    }

    /** Switching on may install unattended-upgrades first: in the background. */
    public function toggleAuto(): void
    {
        $on = ! ($this->updates['auto_security'] ?? false);
        $this->queueBackgroundJob('updates-auto', [
            'title' => $on ? __('Zapnutí automatických bezpečnostních aktualizací') : __('Vypnutí automatických aktualizací'),
            'done' => $on ? __('Bezpečnostní aktualizace se instalují samy') : __('Automatické aktualizace vypnuty'),
        ], ManageUpdates::class, 'setAutoSecurity', [$on]);
    }

    public function cancelReboot(): void
    {
        try {
            app(ManageSystem::class)->cancelReboot();
            Toast::success(__('Restart serveru zrušen'));
        } catch (AgentException $e) {
            Toast::error(__('Zrušení selhalo'), $e->getMessage());
        }
        $this->load();
    }

    /** "04:00" style time of a restart, in the panel's time zone. */
    public static function at(?string $iso): string
    {
        return $iso ? Carbon::parse($iso)->setTimezone(ServerTime::zone())->isoFormat('D. M. HH:mm') : '';
    }

    protected function headerActions(): array
    {
        $time = fn (string $name) => TextInput::make($name)->label(__('Čas (čas serveru)'))->placeholder('04:00')
            ->rules(['required', 'regex:/^([01][0-9]|2[0-3]):[0-5][0-9]$/'])->maxLength(5);

        return [
            Action::make('reboot')->label(__('Restartovat server'))->icon('outline:power')->color(fn () => ($this->updates['reboot_required'] ?? false) ? 'warning' : 'gray')
                ->visible(fn () => empty($this->updates['reboot_scheduled']))
                ->modalDescription(__('Weby, pošta a panel budou během restartu nedostupné, obvykle minutu až dvě. Přihlášení uživatelé (SSH) dostanou upozornění.'))
                ->form([
                    Radio::make('when')->label(__('Kdy'))->options(['now' => __('Za minutu'), 'at' => __('V určený čas (např. v noci)')])->default('now')->required()->live(),
                    $time('at')->visible(fn ($get) => $get('when') === 'at'),
                ])
                ->action(function (array $data) {
                    try {
                        $when = app(ManageSystem::class)->reboot(1, $data['when'] === 'at' ? (string) $data['at'] : null);
                        Toast::success(__('Restart serveru naplánován'), __('Server se restartuje :when.', ['when' => self::at($when)]));
                    } catch (AgentException $e) {
                        Toast::error(__('Restart se nepodařilo naplánovat'), $e->getMessage());
                    }
                    $this->load();
                }),
            Action::make('autoReboot')->label(__('Automatický restart'))->icon('outline:clock')->color('gray')
                ->modalDescription(__('Když automatické bezpečnostní aktualizace přinesou nové jádro nebo knihovny, které se projeví až po restartu, server se restartuje sám v nastavený čas.'))
                ->fillFormUsing(fn () => ['enabled' => (bool) ($this->updates['auto_reboot'] ?? false), 'time' => ($this->updates['auto_reboot_time'] ?? '') ?: '04:00'])
                ->form([
                    Toggle::make('enabled')->label(__('Restartovat automaticky, když je to potřeba'))->live(),
                    $time('time')->visible(fn ($get) => (bool) $get('enabled')),
                ])
                ->action(function (array $data) {
                    try {
                        app(ManageSystem::class)->setAutoReboot((bool) $data['enabled'], $data['enabled'] ? (string) $data['time'] : null);
                        Toast::success($data['enabled'] ? __('Server se po aktualizacích restartuje sám v :time', ['time' => $data['time']]) : __('Automatický restart vypnut'));
                    } catch (AgentException $e) {
                        Toast::error(__('Změna selhala'), $e->getMessage());
                    }
                    $this->load();
                }),
            Action::make('upgradeSecurity')->label(__('Nainstalovat bezpečnostní'))->icon('outline:shield-check')
                ->visible(fn () => ! $this->upgrading() && collect($this->updates['packages'] ?? [])->contains('security', true))
                ->requiresConfirmation()->modalDescription(__('Nainstaluje jen bezpečnostní aktualizace (unattended-upgrades). Služby se po aktualizaci samy restartují.'))
                ->action(fn () => $this->upgradeNow('security')),
            Action::make('upgradeAll')->label(__('Nainstalovat vše'))->icon('outline:arrow-down-tray')->color('gray')
                ->visible(fn () => ! $this->upgrading() && ! empty($this->updates['packages']))
                ->requiresConfirmation()->modalDescription(__('Nainstaluje všechny aktualizace. Konfigurační soubory, které panel upravil, zůstanou (nové výchozí se nepoužijí).'))
                ->action(fn () => $this->upgradeNow('all')),
        ];
    }

    protected function reloadState(): void
    {
        $this->load();
        $this->loadUpgrade();
        // While the mirror holds this server's update back, its version is asked
        // for now: the lock opens as soon as the mirror has the new one.
        $manage = app(ManageUpdates::class);
        if (($release = PanelRelease::available()) && $manage->standbyBehind($release['version'])) {
            $manage->standbyBehind($release['version'], fresh: true);
        }
    }
}

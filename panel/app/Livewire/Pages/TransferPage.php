<?php

namespace App\Livewire\Pages;

use App\Actions\Server\ManageImport;
use App\Actions\Server\ManageTakeover;
use App\Actions\Server\ManageTransfer;
use App\Livewire\Concerns\TranslatesPageText;
use App\Models\Site;
use App\Models\SiteTransfer;
use App\Services\Agent\AgentException;
use App\Services\Agent\SystemInfo;
use App\Support\Toast;
use App\Wire\Actions\Action;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use NyonCode\WireForms\Components\CheckboxList;
use NyonCode\WireForms\Components\Select;
use NyonCode\WireForms\Components\TextInput;
use NyonCode\WireForms\Components\Toggle;
use NyonCode\WirePanels\Pages\Page;

/**
 * Server → Přenos webů: sites move from one WSPanel server to another. On
 * the old server a transfer is offered for the new one's address (a code);
 * on the new one the code connects, its sites are chosen, copied in the
 * background, synced again as needed and switched over.
 */
class TransferPage extends Page
{
    use TranslatesPageText;

    protected static string $view = 'livewire.pages.transfer';

    /** Server-wide: administrators only. */
    protected static ?string $permission = 'admin';

    protected ?string $title = 'Přenos webů';

    protected static ?string $slug = 'transfer';

    protected static ?string $navigationLabel = 'Přenos webů';

    protected static ?string $navigationIcon = 'outline:truck';

    protected static ?string $navigationGroup = 'server';

    protected static int $navigationSort = 47;

    /** @var array<string, mixed> */
    public array $state = [];

    /** @var array<string, mixed> */
    public array $source = [];

    public ?string $error = null;

    public ?string $sourceError = null;

    /** @var array{host: string, port: int, user: string} the other server over SSH */
    public array $ssh = ['host' => '', 'port' => 22, 'user' => 'root'];

    /** @var array<string, mixed> its host key waiting for confirmation (fingerprints, this server's key) */
    public array $pending = [];

    /** @var array<string, mixed> what the probe found there */
    public array $probe = [];

    /** @var array<string, mixed> taking over this server's own sites (install --takeover) */
    public array $takeover = ['state' => 'none'];

    public function mount(): void
    {
        $this->refreshState();
        $this->refreshSource();
    }

    public function refreshState(): void
    {
        try {
            $this->state = app(ManageTransfer::class)->status();
            $takeover = app(ManageTakeover::class);
            $this->takeover = $takeover->status() + ['run' => $takeover->run(), 'check' => $takeover->lastCheck(), 'downtime' => $takeover->downtime(), 'stuck' => $takeover->stuck()];
            $this->error = null;
        } catch (AgentException $e) {
            $this->error = $e->getMessage();
        }
    }

    public function refreshSource(): void
    {
        $this->source = [];
        $this->sourceError = null;
        if (empty($this->state['source'])) {
            return;
        }
        try {
            $this->source = app(ManageTransfer::class)->source();
        } catch (AgentException $e) {
            $this->sourceError = $e->getMessage();
        }
    }

    /** @return Collection<int, SiteTransfer> */
    public function transfers(): Collection
    {
        return SiteTransfer::query()->latest('id')->get();
    }

    /** @return list<array<string, mixed>> */
    public function sourceSites(): array
    {
        if (empty($this->state['source'])) {
            return [];
        }

        return rescue(fn () => app(ManageTransfer::class)->sourceSites(), [], report: false);
    }

    public function stepLabel(SiteTransfer $t): string
    {
        $step = (string) $t->currentStep();
        [$name, $arg] = array_pad(explode(':', $step, 2), 2, '');
        $label = __(ManageTransfer::STEPS[$name] ?? $name);

        return in_array($name, ['db', 'import_db'], true) ? $label.' '.substr($arg, strpos($arg, ':') + 1) : $label;
    }

    public function statusColor(string $status): string
    {
        return match ($status) {
            'synced' => 'info',
            'switched' => 'warning',
            'done' => 'success',
            'failed' => 'danger',
            default => 'gray',
        };
    }

    public function ago(mixed $at): string
    {
        return $at ? Carbon::parse($at)->diffForHumans() : '—';
    }

    // ------------------------------------------------------------ another server over SSH

    /** The operator compared the fingerprint: the key is pinned and the server probed. */
    public function trustHost(string $fingerprint): void
    {
        if (! in_array($fingerprint, (array) ($this->pending['fingerprints'] ?? []), true)) {
            return;
        }
        $this->probeServer($fingerprint);
    }

    public function forgetServer(): void
    {
        rescue(fn () => app(ManageImport::class)->forget($this->ssh['host'], (int) $this->ssh['port'], $this->ssh['user']), report: false);
        $this->pending = [];
        $this->probe = [];
    }

    /** The server's key to copy, or why it cannot be read: the dialog opens either way. */
    private function publicKey(): string
    {
        try {
            return app(ManageImport::class)->publicKey();
        } catch (AgentException $e) {
            return __('klíč se nepodařilo načíst: :error', ['error' => $e->getMessage()]);
        }
    }

    private function probeServer(?string $trust = null): void
    {
        try {
            $out = app(ManageImport::class)->probe($this->ssh['host'], (int) $this->ssh['port'], $this->ssh['user'], $trust);
        } catch (AgentException $e) {
            Toast::error(__('Server se nepodařilo prohlédnout'), $e->getMessage());

            return;
        }
        if (! ($out['trusted'] ?? false)) {
            $this->pending = $out;
            $this->probe = [];

            return;
        }
        $this->pending = [];
        $this->probe = $out;
        Toast::success(__('Nalezeno webů: :n', ['n' => count($out['sites'] ?? [])]), __(ManageImport::PANELS[$out['panel'] ?? 'none'] ?? ''));
    }

    /** The probed server as the page names it. */
    public function sourceName(): string
    {
        return $this->ssh['host'] === ManageTakeover::LOCAL['host'] ? __('tento server') : $this->ssh['host'];
    }

    /** @return list<string> sites this server's old web server serves that were not copied into the panel */
    public function notTakenOver(): array
    {
        $copied = app(ManageTakeover::class)->transfers()->whereIn('status', ['synced', 'done'])->pluck('domain')->all();
        $here = Site::acrossClients()->pluck('domain')->all();

        return collect($this->probe['sites'] ?? [])->pluck('domain')->reject(fn ($d) => in_array($d, $copied, true) || in_array($d, $here, true))->values()->all();
    }

    /** @return list<array<string, mixed>> */
    public function probedSites(): array
    {
        $here = Site::acrossClients()->pluck('domain')->all();

        return collect($this->probe['sites'] ?? [])->map(fn (array $s) => $s + ['here' => in_array($s['domain'], $here, true)])->values()->all();
    }

    // ------------------------------------------------------------ per transfer

    public function sync(int $id): void
    {
        $this->each($id, fn (SiteTransfer $t) => $this->notDuringTakeover($t)->sync($t), __('Synchronizace začala'));
    }

    public function switchOver(int $id): void
    {
        $this->each($id, fn (SiteTransfer $t) => app(ManageTransfer::class)->switchOver($t), __('Přepnutí začalo'));
    }

    public function cancelSwitch(int $id): void
    {
        $this->each($id, fn (SiteTransfer $t) => app(ManageTransfer::class)->cancelSwitch($t), __('Web zase obsluhuje zdrojový server'));
    }

    public function retry(int $id): void
    {
        $this->each($id, fn (SiteTransfer $t) => $this->notDuringTakeover($t)->retry($t), __('Přenos pokračuje'));
    }

    public function finish(int $id, bool $force = false): void
    {
        $t = SiteTransfer::find($id);
        if ($t === null) {
            return;
        }
        try {
            if (app(ManageTransfer::class)->finish($t, $force)) {
                Toast::success(__('Přenos :domain dokončen', ['domain' => $t->domain]), __('Web si vystaví vlastní certifikát.'));
            } elseif ($force) {
                Toast::success(__('Přenos :domain dokončen', ['domain' => $t->domain]));
            } else {
                Toast::warning(__('Doména ještě neukazuje na tento server'), __('Změňte záznamy A/AAAA domény :domain na adresu tohoto serveru, nebo dokončete přenos i tak.', ['domain' => $t->domain]));
            }
        } catch (AgentException $e) {
            Toast::error(__('Přenos nejde dokončit'), $e->getMessage());
        }
    }

    public function forget(int $id): void
    {
        $t = SiteTransfer::find($id);
        if ($t !== null && ! $t->isBusy()) {
            $t->delete();
        }
    }

    /**
     * A site of this server is synced by the takeover while it runs, not by hand.
     *
     * @throws AgentException
     */
    private function notDuringTakeover(SiteTransfer $t): ManageTransfer
    {
        if (ManageTakeover::isLocal($t) && app(ManageTakeover::class)->busy()) {
            throw new AgentException('conflict', __('Probíhá převzetí provozu: weby teď synchronizuje ono.'), 'panel');
        }

        return app(ManageTransfer::class);
    }

    private function each(int $id, callable $fn, string $ok): void
    {
        $t = SiteTransfer::find($id);
        if ($t === null) {
            return;
        }
        try {
            $fn($t);
            Toast::success($ok);
        } catch (AgentException $e) {
            Toast::error(__('Nejde to'), $e->getMessage());
        }
    }

    protected function headerActions(): array
    {
        $m = fn () => app(ManageTransfer::class);
        $connected = ! empty($this->state['source']);

        $probed = ! empty($this->probe['sites']);
        $takeover = (string) ($this->takeover['state'] ?? 'none');
        $takeoverBusy = array_key_exists((string) ($this->takeover['run']['phase'] ?? ''), ManageTakeover::PHASES);
        $t = fn () => app(ManageTakeover::class);

        return [
            Action::make('takeoverProbe')
                ->label(__('Načíst weby tohoto serveru'))
                ->icon('outline:server')
                ->visible($takeover === 'pending')
                ->action(function () {
                    $this->ssh = ManageTakeover::LOCAL;
                    $this->probeServer();
                }),
            Action::make('takeoverCheck')
                ->label(__('Zkontrolovat weby'))
                ->icon('outline:check-badge')
                ->color('gray')
                ->visible($takeover !== 'none' && ! $takeoverBusy)
                ->action(function () use ($t) {
                    try {
                        $sites = collect($t()->check()['sites']);
                        $bad = $sites->reject(fn ($s) => (bool) ($s['ok'] ?? false))->count();
                        $bad === 0
                            ? Toast::success(__('Všechny weby odpovídají (:count)', ['count' => $sites->count()]))
                            : Toast::warning(__('Neodpovídá :bad z :count webů', ['bad' => $bad, 'count' => $sites->count()]));
                    } catch (AgentException $e) {
                        Toast::error(__('Kontrola nejde'), $e->getMessage());
                    }
                    $this->refreshState();
                }),
            Action::make('takeoverSwitch')
                ->label(__('Převzít provoz'))
                ->icon('outline:arrow-right-circle')
                ->color('warning')
                ->visible($takeover === 'pending' && ! $takeoverBusy)
                ->requiresConfirmation()
                ->modalHeading(__('Převzít provoz webů tohoto serveru'))
                ->modalDescription(fn () => __('Zkopírované weby se nejdřív synchronizují a porovnají s původními, zatímco je dál obsluhuje původní server. Když všechny odpovídají, původní webový server (:services) se zastaví, proběhne poslední rychlá synchronizace změn a panel převezme porty 80 a 443. Weby jsou nedostupné jen po tuto poslední část. Kdyby něco selhalo, původní server se sám spustí znovu; po převzetí ho vrátí tlačítko Vrátit zpět.', ['services' => collect($this->takeover['services'] ?? [])->pluck('unit')->join(', ')])
                    .($this->notTakenOver() !== [] ? ' '.__('Pozor, tyto weby v panelu nejsou a přestanou fungovat: :list.', ['list' => implode(', ', $this->notTakenOver())]) : ''))
                ->form([Toggle::make('confirm')->label(__('Ano, převzít provoz'))->rules(['accepted'])])
                ->action(function () use ($t) {
                    try {
                        $t()->switchOver();
                        Toast::success(__('Převzetí provozu začalo'));
                    } catch (AgentException $e) {
                        Toast::error(__('Převzít provoz nejde'), $e->getMessage());
                    }
                    $this->refreshState();
                }),
            Action::make('takeoverRollback')
                ->label(__('Vrátit zpět'))
                ->icon('outline:arrow-uturn-left')
                ->color('gray')
                ->visible($takeover === 'switched')
                ->requiresConfirmation()
                ->modalDescription(__('Původní webový server zase převezme porty 80 a 443 a obslouží weby se svými daty. Změny udělané mezitím v panelu na něj nepřejdou. Kopie webů v panelu zůstanou.'))
                ->action(function () use ($t) {
                    try {
                        $t()->rollback();
                        Toast::success(__('Weby zase obsluhuje původní server'));
                    } catch (AgentException $e) {
                        Toast::error(__('Vrátit zpět nejde'), $e->getMessage());
                    }
                    $this->refreshState();
                }),
            Action::make('takeoverFinish')
                ->label(__('Dokončit převzetí'))
                ->icon('outline:check-circle')
                ->color('success')
                ->visible($takeover === 'switched')
                ->requiresConfirmation()
                ->modalDescription(__('Převzetí skončí a vrátit ho už nepůjde. Původní webový server zůstane nainstalovaný, ale zastavený; odinstalujte ho, až ho nebudete potřebovat.'))
                ->action(function () use ($t) {
                    try {
                        $t()->finish();
                        Toast::success(__('Převzetí dokončeno'));
                    } catch (AgentException $e) {
                        Toast::error(__('Dokončit nejde'), $e->getMessage());
                    }
                    $this->refreshState();
                }),
            Action::make('sshConnect')
                ->label(__('Z jiného serveru (SSH)'))
                ->icon('outline:command-line')
                ->color('gray')
                ->slideOver()
                ->modalHeading(__('Weby z jiného serveru přes SSH'))
                ->modalDescription(fn () => __('cPanel/WHM, Plesk, DirectAdmin, HestiaCP, ISPConfig nebo server bez panelu. Tento server se přihlásí svým klíčem: přidejte ho na druhém serveru do ~/.ssh/authorized_keys uživatele (nejlépe root, jinak databáze přenese jen s údaji z konfigurace webu):').' '.$this->publicKey())
                ->fillFormUsing(fn () => $this->ssh)
                ->form([
                    TextInput::make('host')->label(__('Adresa serveru'))->required()->placeholder('old.example.com')->rules(['required', 'max:253']),
                    TextInput::make('port')->label(__('Port SSH'))->integer()->default(22)->rules(['nullable', 'integer', 'between:1,65535']),
                    TextInput::make('user')->label(__('Uživatel'))->default('root')->required()->rules(['required', 'regex:/^[a-z_][a-z0-9_.-]{0,31}$/']),
                ])
                ->modalSubmitActionLabel(__('Prohlédnout server'))
                ->action(function (array $data) {
                    $this->ssh = ['host' => trim((string) $data['host']), 'port' => (int) ($data['port'] ?: 22), 'user' => trim((string) $data['user'])];
                    $this->probeServer();
                }),
            Action::make('sshAddSite')
                ->label(__('Přidat web ručně'))
                ->icon('outline:plus')
                ->color('gray')
                ->visible(! empty($this->probe) && ($this->probe['panel'] ?? '') === 'none')
                ->modalHeading(__('Web na serveru bez panelu'))
                ->form([
                    TextInput::make('domain')->label(__('Doména'))->required()->rules(['required', 'max:253']),
                    TextInput::make('path')->label(__('Složka s dokumenty webu'))->required()->placeholder('/var/www/example.com/public')
                        ->helperText(__('U Laravelu jeho složka public; projekt panel najde o úroveň výš.'))->rules(['required', 'regex:/^\/[A-Za-z0-9._@+\/ -]+$/']),
                ])
                ->action(function (array $data) {
                    try {
                        $one = app(ManageImport::class)->probeSite($this->ssh['host'], (int) $this->ssh['port'], $this->ssh['user'], (string) $data['domain'], (string) $data['path']);
                        $sites = collect($this->probe['sites'] ?? [])->reject(fn ($s) => $s['domain'] === strtolower(trim((string) $data['domain'])))->values()->all();
                        $this->probe['sites'] = [...$sites, ...($one['sites'] ?? [])];
                        foreach (['dump', 'redis_port', 'rsync', 'postgresql'] as $k) {
                            $this->probe[$k] = $one[$k] ?? ($this->probe[$k] ?? null);
                        }
                        $this->probe['crons'] = [...($this->probe['crons'] ?? []), ...($one['crons'] ?? [])];
                    } catch (AgentException $e) {
                        Toast::error(__('Web se nepodařilo prohlédnout'), $e->getMessage());
                    }
                }),
            Action::make('sshImport')
                ->label(__('Přenést vybrané weby'))
                ->icon('outline:arrow-down-tray')
                ->visible($probed)
                ->slideOver()
                ->modalHeading(fn () => __('Přenést weby z :host', ['host' => $this->sourceName()]))
                ->modalDescription(__('Weby se zkopírují na pozadí: soubory, databáze z konfigurace webu (WordPress, Laravel, Joomla), aliasy, u WordPressu se upraví wp-config.php. Na původním serveru běží dál; po kontrole přepnete DNS a přenos dokončíte.'))
                ->form(fn () => [
                    CheckboxList::make('domains')->label(__('Weby'))->required()
                        ->options(collect($this->probedSites())->reject(fn ($s) => $s['here'])->mapWithKeys(fn ($s) => [$s['domain'] => $s['domain'].' ('.($s['framework'] === 'laravel' ? 'Laravel' : 'PHP').(($s['databases'] ?? []) !== [] ? ', '.collect($s['databases'])->pluck('name')->join(', ') : '').')'])->all()),
                    Toggle::make('clients')->label(__('Účty zdrojového serveru jako klienti'))->default(true)->visible(($this->probe['panel'] ?? 'none') !== 'none'),
                    Toggle::make('redis')->label(__('I klíče Redis ze serveru (port :port)', ['port' => $this->probe['redis_port'] ?? 0]))->visible(($this->probe['redis_port'] ?? 0) > 0)
                        ->helperText(__('Zkopíruje všechny klíče toho Redisu. Zapněte jen tehdy, když patří tomuto webu, ne sdílenému hostingu více zákazníků.')),
                    Select::make('php')->label(__('Verze PHP'))->placeholder(__('podle zdroje, jinak nejnovější'))
                        ->options(app(SystemInfo::class)->phpVersionOptions()),
                ])
                ->modalSubmitActionLabel(__('Přenést'))
                ->action(function (array $data) {
                    try {
                        $n = count(app(ManageImport::class)->begin($this->ssh, $this->probe, array_values((array) $data['domains']),
                            ['clients' => (bool) ($data['clients'] ?? false), 'redis' => (bool) ($data['redis'] ?? false), 'php' => ($data['php'] ?? '') ?: null]));
                        Toast::success(trans_choice('{1} Přenos začal|[2,*] Začal přenos :count webů', $n, ['count' => $n]));
                    } catch (AgentException $e) {
                        Toast::error(__('Přenos nezačal'), $e->getMessage());
                    }
                }),
            Action::make('begin')
                ->label(__('Přenést weby sem'))
                ->icon('outline:arrow-down-tray')
                ->visible($connected)
                ->slideOver()
                ->modalHeading(__('Přenést weby z :server', ['server' => (string) ($this->state['source']['name'] ?? $this->state['source']['address'] ?? '')]))
                ->modalDescription(__('Weby se zkopírují na pozadí i s klientem, databázemi, soubory, nastavením, workery a cronem. Na zdrojovém serveru dál běží, dokud je nepřepnete.'))
                ->form(fn () => [
                    CheckboxList::make('domains')->label(__('Weby'))->required()
                        ->options(collect($this->sourceSites())->reject(fn ($s) => $s['here'] || ($s['moved_to'] ?? '') !== '')->mapWithKeys(fn ($s) => [$s['domain'] => $s['domain'].' ('.$s['framework'].', '.$s['mode'].')'])->all()),
                ])
                ->modalSubmitActionLabel(__('Přenést'))
                ->action(function (array $data) use ($m) {
                    try {
                        $n = count($m()->begin(array_values((array) $data['domains'])));
                        Toast::success(trans_choice('{1} Přenos začal|[2,*] Začal přenos :count webů', $n, ['count' => $n]));
                    } catch (AgentException $e) {
                        Toast::error(__('Přenos nezačal'), $e->getMessage());
                    }
                }),
            Action::make('connect')
                ->label(__('Připojit zdrojový server'))
                ->icon('outline:link')
                ->visible(! $connected)
                ->slideOver()
                ->modalHeading(__('Připojit server, ze kterého weby přijdou'))
                ->modalDescription(__('Na starém serveru otevřete Server → Přenos webů → Nabídnout přenos, zadejte adresu tohoto serveru a opište sem kód. Spojení je šifrované a ověřené oběma stranami.'))
                ->form([
                    TextInput::make('address')->label(__('Adresa zdrojového serveru'))->required()->placeholder('203.0.113.10')->rules(['required', 'max:253']),
                    TextInput::make('port')->label(__('Port'))->integer()->default(ManageTransfer::DEFAULT_PORT)->rules(['nullable', 'integer', 'between:1,65535']),
                    TextInput::make('code')->label(__('Kód přenosu'))->required()->placeholder('WSPT1-…')->rules(['required', 'regex:/^WSPT1-[A-Z2-7]+-[A-Z2-7]+$/i']),
                ])
                ->action(function (array $data) use ($m) {
                    try {
                        $m()->connect((string) $data['address'], (int) ($data['port'] ?: ManageTransfer::DEFAULT_PORT), (string) $data['code']);
                        Toast::success(__('Zdrojový server připojen'));
                    } catch (AgentException $e) {
                        Toast::error(__('Připojení se nepodařilo'), $e->getMessage());
                    }
                    $this->refreshState();
                    $this->refreshSource();
                }),
            Action::make('disconnect')
                ->label(__('Odpojit zdroj'))
                ->icon('outline:link-slash')
                ->color('gray')
                ->visible($connected)
                ->requiresConfirmation()
                ->modalDescription(__('Server zapomene zdroj a jeho port se pro tento server zavře. Přenesené weby tu zůstanou; přepnuté weby zdroj dál přeposílá sem, dokud je tam správce neodebere.'))
                ->action(function () use ($m) {
                    try {
                        $m()->disconnect();
                        Toast::success(__('Zdroj odpojen'));
                    } catch (AgentException $e) {
                        Toast::error(__('Odpojit nejde'), $e->getMessage());
                    }
                    $this->refreshState();
                    $this->refreshSource();
                }),
            Action::make('offer')
                ->label(__('Nabídnout přenos'))
                ->icon('outline:arrow-up-tray')
                ->color('gray')
                ->slideOver()
                ->modalHeading(__('Nabídnout weby tohoto serveru jinému'))
                ->modalDescription(__('Pro adresu nového serveru se otevře port přenosu a vznikne jednorázový kód (platí 24 hodin). Nový server s ním uvidí weby tohoto serveru a může si je zkopírovat; tento server mu data jen posílá.'))
                ->form([
                    TextInput::make('allow')->label(__('Adresa nového serveru'))->required()->placeholder('198.51.100.20')
                        ->helperText(__('Adresa, ze které se nový server připojí (jeho veřejná IP, v LAN jeho vnitřní).'))->rules(['required', 'max:253']),
                    TextInput::make('port')->label(__('Port přenosu'))->integer()->default(ManageTransfer::DEFAULT_PORT)->rules(['nullable', 'integer', 'between:1024,65535']),
                ])
                ->action(function (array $data) use ($m) {
                    try {
                        $out = $m()->offer((string) $data['allow'], (int) ($data['port'] ?: ManageTransfer::DEFAULT_PORT));
                        Toast::secret(__('Kód přenosu pro :allow (platí 24 hodin)', ['allow' => $out['allow']]), (string) $out['code']);
                    } catch (AgentException $e) {
                        Toast::error(__('Přenos se nepodařilo nabídnout'), $e->getMessage());
                    }
                    $this->refreshState();
                }),
            Action::make('revokeAll')
                ->label(__('Zrušit nabídku'))
                ->icon('outline:no-symbol')
                ->color('danger')
                ->visible(! empty($this->state['offer']) || ! empty($this->state['targets']))
                ->requiresConfirmation()
                ->modalDescription(__('Kód přestane platit, připojené servery už nic nedostanou a port přenosu se zavře. Přepnuté weby se dál přeposílají.'))
                ->form([Toggle::make('confirm')->label(__('Ano, odpojit všechny nové servery'))->rules(['accepted'])])
                ->action(function () use ($m) {
                    try {
                        $m()->revoke();
                        Toast::success(__('Nabídka zrušena'));
                    } catch (AgentException $e) {
                        Toast::error(__('Zrušit nejde'), $e->getMessage());
                    }
                    $this->refreshState();
                }),
        ];
    }
}

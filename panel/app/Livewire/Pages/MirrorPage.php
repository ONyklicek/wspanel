<?php

namespace App\Livewire\Pages;

use App\Actions\Server\ManageMirror;
use App\Actions\System\ManagePublicAddress;
use App\Livewire\Concerns\TranslatesPageText;
use App\Livewire\Concerns\WatchesBackgroundJobs;
use App\Models\Site;
use App\Services\Agent\AgentException;
use App\Support\ReadsMirror;
use App\Support\Toast;
use App\Wire\Actions\Action;
use App\Wire\Forms\Options;
use NyonCode\WireForms\Components\Select;
use NyonCode\WireForms\Components\Tags;
use NyonCode\WireForms\Components\TextInput;
use NyonCode\WireForms\Components\Toggle;
use NyonCode\WirePanels\Pages\Page;

/**
 * Server → Zrcadlo: this server and its mirror. The page shows what the
 * agent knows (it refreshes every few seconds) and starts what changes
 * roles; the failover itself is the standby agent's decision.
 */
class MirrorPage extends Page
{
    use ReadsMirror;
    use TranslatesPageText;
    use WatchesBackgroundJobs;

    protected static string $view = 'livewire.pages.mirror';

    /** Server-wide settings: administrators only. */
    protected static ?string $permission = 'admin';

    protected ?string $title = 'Zrcadlo';

    protected static ?string $slug = 'mirror';

    protected static ?string $navigationLabel = 'Zrcadlo';

    protected static ?string $navigationIcon = 'outline:square-2-stack';

    protected static ?string $navigationGroup = 'server';

    protected static int $navigationSort = 46;

    /** @var array<string, mixed> */
    public array $state = [];

    public ?string $error = null;

    public function mount(): void
    {
        $this->refreshState();
    }

    public function refreshState(): void
    {
        try {
            $this->state = app(ManageMirror::class)->status();
            $this->error = null;
        } catch (AgentException $e) {
            $this->error = $e->getMessage();
        }
    }

    protected function backgroundJobKeys(): array
    {
        return ['mirror', 'mirror-windns'];
    }

    protected function backgroundJobFinished(string $key, bool $ok): void
    {
        $this->refreshState();
    }

    public function roleColor(?string $role = null): string
    {
        return match ($role ?? $this->role()) {
            'primary' => 'success',
            'standby' => 'info',
            'fenced' => 'danger',
            default => 'gray',
        };
    }

    /**
     * What the mirror holds of each site and what it lacks. Null: this server
     * does not know (yet, or its agent is older).
     *
     * @return list<array{domain: string, disabled: bool, parts: list<array{label: string, ok: bool|null}>, workers: string, mounts: string, local: string}>|null
     */
    public function mirroredSites(): ?array
    {
        if (! is_array($this->state['mirrored_sites'] ?? null)) {
            return null;
        }
        $copy = $this->role() === 'standby' ? ($this->state['copy'] ?? null) : $this->copy();
        $layer = fn (string $key): ?bool => isset($copy['layers'][$key]) ? (bool) ($copy['layers'][$key]['ok'] ?? false) : null;
        // Which database is whose is in the panel of the serving server only.
        $sites = $this->role() === 'primary' ? Site::with('databases')->get()->keyBy('domain') : collect();

        return collect($this->state['mirrored_sites'])->map(function (array $s) use ($copy, $layer, $sites) {
            $parts = [['label' => __('soubory'), 'ok' => $layer('sites')]];
            foreach ($sites->get($s['domain'])?->databases ?? [] as $db) {
                $engine = $db->isDedicated() ? 'instances' : $db->engine->value;
                $parts[] = ['label' => __('databáze :name', ['name' => $db->name]), 'ok' => $layer($engine)];
            }
            if (($s['kv'] ?? '') !== '') {
                $parts[] = ['label' => $s['kv'] === 'redis' ? 'Redis' : 'Valkey', 'ok' => $layer('kv') === null ? null : (bool) ($copy['kv_up'][$s['domain']] ?? $layer('kv'))];
            }

            return [
                'domain' => (string) $s['domain'],
                'disabled' => (bool) ($s['disabled'] ?? false),
                'parts' => $parts,
                'workers' => implode(', ', (array) ($s['workers'] ?? [])),
                'mounts' => implode(', ', (array) ($s['mounts'] ?? [])),
                'local' => implode(', ', (array) ($s['local_disks'] ?? [])),
            ];
        })->values()->all();
    }

    /**
     * Sites left out of the mirror this node knows of: where each runs.
     *
     * @return list<array{domain: string, node: string, here: bool, databases: string}>
     */
    public function nodeSites(): array
    {
        $mirror = app(ManageMirror::class);

        return collect((array) ($this->state['node_sites'] ?? []))->map(fn (array $s) => [
            'domain' => (string) ($s['domain'] ?? ''),
            'node' => $mirror->nodeName($s['node'] ?? null),
            'here' => (bool) ($s['here'] ?? false),
            'databases' => collect($s['databases'] ?? [])->pluck('name')->join(', '),
        ])->values()->all();
    }

    protected function headerActions(): array
    {
        $role = $this->role();
        $id = (string) ($this->state['node_id'] ?? '');
        $m = fn () => app(ManageMirror::class);
        $run = function (callable $fn, string $ok, string $failed): void {
            try {
                $fn();
                Toast::success($ok);
            } catch (AgentException $e) {
                Toast::error($failed, $e->getMessage());
            }
            $this->refreshState();
        };

        return [
            Action::make('init')
                ->label(__('Nastavit jako primár'))
                ->icon('outline:server')
                ->visible($role === '')
                ->slideOver()
                ->modalHeading(__('Tento server jako primár zrcadla'))
                ->modalDescription(__('Server dál obsluhuje weby. Vytvoří se certifikační autorita zrcadla a jednorázový kód (platí hodinu), kterým se k němu připojí zrcadlo. Port zrcadla se otevře jen pro adresu zrcadla.'))
                ->form([
                    TextInput::make('address')->label(__('Adresa tohoto serveru (jak ho uvidí zrcadlo)'))->required()->placeholder('192.168.1.10')->rules(['required', 'max:253']),
                    TextInput::make('peer_address')->label(__('Adresa zrcadla (odkud se bude připojovat)'))->required()->placeholder('192.168.1.20')
                        ->helperText(__('Adresa zrcadla v LAN (u VM v Hyper-V její vlastní IP).'))->rules(['required', 'max:253']),
                    TextInput::make('lan_address')->label(__('IP pro lokální DNS (výchozí: adresa výše)'))->rules(['nullable', 'ip']),
                    TextInput::make('public_ipv4')->label(__('Veřejná IPv4 (pro Cloudflare, nepovinné)'))->default(fn () => self::publicIpv4())->rules(['nullable', 'ipv4']),
                    TextInput::make('port')->label(__('Port zrcadla'))->integer()->default(7443)->rules(['nullable', 'integer', 'between:1024,65535']),
                    TextInput::make('vip')->label(__('Plovoucí IP (nepovinné)'))->placeholder('192.168.1.30')->rules(['nullable', 'ipv4'])
                        ->helperText(__('Volná adresa v LAN, kterou bude držet server obsluhující weby. Zrcadlo ji při párování převezme samo. Jde nastavit i později.')),
                    Select::make('vip_interface')->label(__('Rozhraní pro plovoucí IP'))
                        ->options(fn () => $m()->interfaces())
                        ->placeholder(__('podle adresy (rozhraní, v jehož síti je)'))
                        ->visible(fn ($get) => filled($get('vip'))),
                ])
                ->action(function (array $data) use ($m) {
                    try {
                        $out = $m()->init($data);
                        Toast::secret(__('Párovací kód pro zrcadlo (platí hodinu)'), (string) $out['code']);
                        if (! empty($out['warning'])) {
                            Toast::warning(__('Plovoucí IP není nastavená'), (string) $out['warning']);
                        }
                    } catch (AgentException $e) {
                        Toast::error(__('Zrcadlo se nepodařilo nastavit'), $e->getMessage());
                    }
                    $this->refreshState();
                }),
            Action::make('join')->busyWhile('mirror')
                ->label(__('Připojit jako zrcadlo'))
                ->icon('outline:square-2-stack')
                ->color('gray')
                ->visible($role === '')
                ->slideOver()
                ->modalHeading(__('Tento server jako zrcadlo (standby)'))
                ->modalDescription(__('Server se stane kopií primáru: stáhne jeho stav, weby, poštu a databáze a bude je průběžně synchronizovat. Musí být prázdný (bez webů). Software, který primár používá (enginy, verze PHP, moduly), se doinstaluje sám.'))
                ->form([
                    TextInput::make('primary')->label(__('Adresa primáru'))->required()->placeholder('192.168.1.10')->rules(['required', 'max:253']),
                    TextInput::make('port')->label(__('Port zrcadla na primáru'))->integer()->default(7443)->rules(['nullable', 'integer', 'between:1024,65535']),
                    TextInput::make('code')->label(__('Párovací kód'))->required()->placeholder('WSPM1-…')->rules(['required', 'regex:/^WSPM1-[A-Z2-7]+-[A-Z2-7]+$/i']),
                    TextInput::make('address')->label(__('Adresa tohoto serveru (jak ho uvidí primár)'))->required()
                        ->helperText(__('Adresa tohoto serveru v LAN (u VM v Hyper-V její vlastní IP).'))->rules(['required', 'max:253']),
                    TextInput::make('local_port')->label(__('Port zrcadla na tomto serveru'))->integer()->default(7443)->rules(['nullable', 'integer', 'between:1024,65535']),
                    TextInput::make('lan_address')->label(__('IP pro lokální DNS, až bude primárem'))->rules(['nullable', 'ip']),
                    TextInput::make('public_ipv4')->label(__('Veřejná IPv4 (pro Cloudflare, nepovinné)'))->default(fn () => self::publicIpv4())->rules(['nullable', 'ipv4']),
                    Select::make('vip_interface')->label(__('Rozhraní pro plovoucí IP'))
                        ->options(fn () => $m()->interfaces())
                        ->placeholder(__('podle adresy (rozhraní, v jehož síti je)'))
                        ->helperText(__('Plovoucí IP přijde z primáru, pokud ji má nastavenou. Rozhraní vyberte jen tehdy, když jich má server víc ve stejné síti.')),
                ])
                // Dialing the primary and the pairing exchange: in the background.
                ->action(fn (array $data) => $this->queueBackgroundJob('mirror', ['title' => __('Připojení jako zrcadlo'), 'done' => __('Připojeno jako zrcadlo')],
                    ManageMirror::class, 'joinQueued', [['code' => strtoupper(trim((string) $data['code']))] + $data])),
            Action::make('pairingCode')
                ->label(__('Nový párovací kód'))
                ->icon('outline:key')
                ->color('gray')
                ->visible($role === 'primary' && ! $this->paired())
                ->action(function () use ($m) {
                    try {
                        $out = $m()->pairingCode();
                        Toast::secret(__('Párovací kód pro zrcadlo (platí hodinu)'), (string) $out['code']);
                    } catch (AgentException $e) {
                        Toast::error(__('Kód se nepodařilo vytvořit'), $e->getMessage());
                    }
                }),
            Action::make('syncNow')
                ->label(__('Synchronizovat teď'))
                ->icon('outline:arrow-path')
                ->color('gray')
                ->visible($this->allows('sync'))
                ->action(fn () => $run(fn () => $m()->syncNow(), __('Synchronizace začala'), __('Synchronizace nejde'))),
            Action::make('promote')->busyWhile('mirror')
                ->label(__('Povýšit na primár'))
                ->icon('outline:arrow-up-circle')
                ->color('danger')
                ->visible($this->allows('promote'))
                ->modalHeading(__('Povýšit toto zrcadlo na primár'))
                ->modalDescription(__('Když primár odpovídá, proběhne plánované přepnutí: primár přestane přijímat zápisy, zrcadlo ho dožene a převezme provoz bez ztráty dat. Když neodpovídá, zrcadlo převezme provoz s tím, co má (změny od poslední synchronizace se mohou ztratit) a starý primár se po návratu sám odstaví. Pro potvrzení opište ID tohoto serveru.'))
                ->form([
                    TextInput::make('confirm')->label(__('ID tohoto serveru: :id', ['id' => $id]))->required()->rules(['required', 'in:'.$id]),
                    ...collect($this->overrides())->map(fn (array $o) => Toggle::make($o['key'])->label($o['label'])->helperText($o['detail']))->all(),
                ])
                ->action(function (array $data) use ($m, $id) {
                    try {
                        $m()->promote($id, (bool) ($data['allow_version_mismatch'] ?? false), (bool) ($data['allow_unseeded'] ?? false), (bool) ($data['allow_primary_up'] ?? false));
                    } catch (AgentException $e) {
                        Toast::error(__('Povýšení nejde'), $e->getMessage());
                    }
                    $this->loadBackgroundJobs();
                }),
            Action::make('switchover')->busyWhile('mirror')
                ->label(__('Plánované přepnutí'))
                ->icon('outline:arrows-right-left')
                ->color('warning')
                ->visible($this->allows('switchover'))
                ->requiresConfirmation()
                ->modalHeading(__('Přepnout provoz na zrcadlo'))
                ->modalDescription(__('Tento server přestane přijímat zápisy, zrcadlo ho dožene (databáze, soubory, stav) a převezme provoz bez ztráty dat. Tento server se pak stane jeho zrcadlem. Weby budou pár desítek sekund nedostupné. Hodí se před údržbou tohoto serveru.'))
                ->action(function () use ($m) {
                    try {
                        $m()->switchover();
                    } catch (AgentException $e) {
                        Toast::error(__('Přepnutí nejde'), $e->getMessage());
                    }
                    $this->loadBackgroundJobs();
                }),
            Action::make('rejoin')->busyWhile('mirror')
                ->label(__('Připojit zpět jako zrcadlo'))
                ->icon('outline:arrow-uturn-left')
                ->visible($this->allows('rejoin'))
                ->requiresConfirmation()
                ->modalDescription(__('Druhý server je teď primár. Tento server se stane jeho zrcadlem: databáze se znovu naplní z primáru (co měl jen tento server, se nejdřív uloží stranou do /var/backups/wspanel/mirror), soubory se srovnají s primárem (rozdíly se uloží stranou). Pak půjde plánovaně přepnout zpět.'))
                // Stopping the units and asking the primary: in the background.
                ->action(fn () => $this->queueBackgroundJob('mirror', ['title' => __('Připojení zpět jako zrcadlo'), 'done' => __('Server je teď zrcadlo')],
                    ManageMirror::class, 'rejoin')),
            Action::make('unfence')
                ->label(__('Znovu obsluhovat weby'))
                ->icon('outline:play')
                ->color('gray')
                ->visible($this->allows('unfence'))
                ->requiresConfirmation()
                ->modalDescription(__('Jen když druhý server primárem není (např. nedokončené přepnutí). Panel to ověří: když je druhý server primár, odmítne to.'))
                ->action(fn () => $run(fn () => $m()->unfence(), __('Server znovu obsluhuje weby'), __('Nejde'))),
            Action::make('settings')
                ->label(__('Nastavení'))
                ->icon('outline:cog-6-tooth')
                ->color('gray')
                ->visible($role !== '')
                ->slideOver()
                ->modalHeading(__('Nastavení zrcadla'))
                ->modalDescription(__('Platí pro tento server. Automatické přepnutí nastavte stejně na obou.'))
                ->fillFormUsing(fn () => [
                    'witness' => (array) ($this->state['witness'] ?? []),
                    'auto_failover' => (bool) ($this->state['auto_failover'] ?? false),
                    'failover_after' => (int) ($this->state['failover_after'] ?? 60),
                    'sync_every' => (int) ($this->state['sync_every'] ?? 60),
                    'printers' => (bool) ($this->state['printers'] ?? false),
                    'lan_address' => (string) ($this->state['lan_address'] ?? ''),
                    'public_ipv4' => (string) ($this->state['public_ipv4'] ?? ''),
                    'home' => (string) ($this->state['home'] ?? ''),
                    'return_after' => intdiv((int) ($this->state['return_after'] ?? 600), 60),
                ])
                ->form([
                    Tags::make('witness')->label(__('Svědci'))->placeholder('192.168.1.1')
                        ->requiredIf('auto_failover', true)
                        ->validationMessages(['required' => __('Automatické přepnutí potřebuje aspoň jednoho svědka: doplňte jeho adresu, nebo automatické přepnutí vypněte.')])
                        ->helperText(__('Víc adres oddělte čárkou nebo mezerou. Brána LAN nebo jiný stroj, který vidí oba servery: IP (ping) nebo host:port (TCP, např. řadič domény 192.168.1.5:53). Zrcadlo se samo povýší jen tehdy, když primár neodpovídá a většina svědků ano; jinak je odříznuté ono.')),
                    Toggle::make('auto_failover')->label(__('Automatické přepnutí'))
                        ->helperText(__('Bez svědka ho nejde zapnout. Primár se při ztrátě spojení se zrcadlem i svědky sám odstaví (po polovině doby), aby nikdy neběžely dva primáry.')),
                    TextInput::make('failover_after')->label(__('Přepnout po (s)'))->integer()->rules(['integer', 'between:20,3600']),
                    Select::make('home')->label(__('Hlavní server'))->options($this->homeOptions())->live()
                        ->visible(fn () => $this->paired() && array_key_exists('home', $this->state))
                        ->rules([Options::rule($this->homeOptions())])
                        ->helperText(__('Po výpadku se hlavní server sám připojí zpět, doplní si data a pak převezme provoz (weby jsou při tom asi 10–20 s nedostupné). Na délce výpadku nezáleží. Po ručním přepnutí se provoz sám nevrací. Stačí nastavit na jednom serveru.')),
                    TextInput::make('return_after')->label(__('Vrátit provoz po (min)'))->integer()->rules(['nullable', 'integer', 'between:1,1440'])
                        ->visible(fn ($get) => $this->paired() && array_key_exists('home', $this->state) && ($get('home') ?? '') !== '')
                        ->helperText(__('Jak dlouho musí být oba servery v pořádku a kopie úplná.')),
                    TextInput::make('sync_every')->label(__('Synchronizace souborů a stavu každých (s)'))->integer()->rules(['integer', 'between:15,3600'])
                        ->helperText(__('Databáze se replikují průběžně; změny na primáru (deploy, nastavení) spouští synchronizaci hned.')),
                    Toggle::make('printers')->label(__('Kopírovat tiskárny'))
                        ->visible(fn () => $role === 'primary' && array_key_exists('printers', $this->state))
                        ->helperText(__('Síťové tiskárny tohoto serveru se i s ovladači a nastavením založí také na zrcadle a tisk (CUPS) se tam podle potřeby nainstaluje. Tiskárny připojené přes USB zůstávají jen na svém serveru.')),
                    TextInput::make('lan_address')->label(__('IP pro lokální DNS'))->rules(['required', 'ip']),
                    TextInput::make('public_ipv4')->label(__('Veřejná IPv4 (pro Cloudflare)'))->rules(['nullable', 'ipv4']),
                ])
                ->action(function (array $data) use ($m, $role) {
                    try {
                        // One request: the agent checks the result as a whole
                        // (no automatic failover without a witness).
                        $m()->settings([
                            'witness' => array_values(array_filter(array_map('trim', (array) ($data['witness'] ?? [])))),
                            'failover_after' => (int) $data['failover_after'],
                            'sync_every' => (int) $data['sync_every'],
                            'lan_address' => (string) $data['lan_address'],
                            'public_ipv4' => (string) ($data['public_ipv4'] ?? ''),
                            'auto_failover' => (bool) ($data['auto_failover'] ?? false),
                        ] + ($this->paired() && array_key_exists('home', $this->state) ? [
                            'home' => (string) ($data['home'] ?? ''),
                            'return_after' => 60 * ((int) ($data['return_after'] ?? 0) ?: 10),
                        ] : []) + ($role === 'primary' && array_key_exists('printers', $this->state) ? [
                            'printers' => (bool) ($data['printers'] ?? false),
                        ] : []));
                        Toast::success(__('Uloženo'));
                    } catch (AgentException $e) {
                        Toast::error(__('Nastavení se nepodařilo uložit'), $e->getMessage());
                    }
                    $this->refreshState();
                }),
            Action::make('vip')
                ->label(__('Plovoucí IP'))
                ->icon('outline:signal')
                ->color('gray')
                ->visible($role !== '')
                ->slideOver()
                ->modalHeading(__('Plovoucí IP'))
                ->modalDescription(__('Jedna volná adresa v LAN, kterou drží vždy ten server, který obsluhuje weby. DNS i přesměrování portů na routeru na ni míří natrvalo, takže se při přepnutí nic nepřepisuje: zrcadlo adresu převezme a oznámí (ARP) do pár sekund. Nastavte stejnou adresu na obou serverech. Panel ji před uložením ověří: když ji drží jiné zařízení, odmítne ji.'))
                ->fillFormUsing(fn () => [
                    'address' => (string) ($this->state['vip']['address'] ?? ''),
                    'interface' => (string) ($this->state['vip']['interface'] ?? ''),
                ])
                ->form([
                    TextInput::make('address')->label(__('Adresa'))->required()->placeholder('192.168.1.30')->rules(['required', 'ipv4'])
                        ->helperText(__('Volná adresa ve stejné síti jako oba servery, mimo rozsah DHCP.')),
                    Select::make('interface')->label(__('Síťové rozhraní tohoto serveru'))
                        ->options(fn () => $m()->interfaces())
                        ->placeholder(__('podle adresy (rozhraní, v jehož síti je)')),
                ])
                ->action(function (array $data) use ($m) {
                    try {
                        $m()->vipSet(['address' => (string) $data['address'], 'interface' => (string) ($data['interface'] ?? '')]);
                        Toast::success(__('Plovoucí IP uložena'));
                    } catch (AgentException $e) {
                        Toast::error(__('Plovoucí IP se nepodařilo uložit'), $e->getMessage());
                    }
                    $this->refreshState();
                }),
            Action::make('vipRemove')
                ->label(__('Odebrat plovoucí IP'))
                ->icon('outline:x-mark')
                ->color('gray')
                ->visible(! empty($this->state['vip']))
                ->requiresConfirmation()
                ->modalDescription(__('Tento server adresu přestane používat (drží-li ji, uvolní ji). Klienti, kteří na ni míří, se k webům nedostanou: nejdřív přesměrujte DNS a router na adresu serveru. Odeberte ji na obou serverech.'))
                ->action(fn () => $run(fn () => $m()->vipRemove(), __('Plovoucí IP odebrána'), __('Nejde'))),
            Action::make('windns')
                ->label(__('Windows DNS'))
                ->icon('outline:globe-alt')
                ->color('gray')
                ->visible($role !== '')
                ->slideOver()
                ->modalHeading(__('Windows DNS (Active Directory)'))
                ->modalDescription(__('Aktivní server drží A záznamy svých webů v zónách Windows DNS na své IP, takže po přepnutí klienti v LAN jdou na nový primár do TTL. Panel se připojí přes OpenSSH na Windows k účtu, který smí spustit jen skript wspanel-dns.ps1 (Install-WSPanelDns.ps1 v provision/files/windows). Nastavuje se na každém serveru zvlášť: každý má svůj klíč.'))
                ->fillFormUsing(fn () => [
                    'host' => (string) ($this->state['windns']['host'] ?? ''),
                    'port' => (int) ($this->state['windns']['port'] ?? 22),
                    'user' => (string) ($this->state['windns']['user'] ?? ''),
                    'zones' => (array) ($this->state['windns']['zones'] ?? []),
                    'ttl' => (int) ($this->state['windns']['ttl'] ?? 60),
                    'extra' => (array) ($this->state['windns']['extra'] ?? []),
                ])
                ->form([
                    TextInput::make('host')->label(__('Windows server (DNS)'))->required()->placeholder('192.168.1.5')->rules(['required', 'max:253']),
                    TextInput::make('port')->label(__('Port SSH'))->integer()->rules(['integer', 'between:1,65535']),
                    TextInput::make('user')->label(__('Účet'))->required()->placeholder('wspanel-dns@firma.local')->rules(['required', 'regex:/^[A-Za-z0-9._-]{1,64}(@[A-Za-z0-9.-]{1,190})?$/']),
                    Tags::make('zones')->label(__('Zóny'))->placeholder('firma.local')->required(),
                    TextInput::make('ttl')->label(__('TTL záznamů (s)'))->integer()->rules(['integer', 'between:30,86400'])
                        ->helperText(__('Krátké TTL = rychlejší přepnutí. 60 s je rozumný kompromis.')),
                    Tags::make('extra')->label(__('Další jména, která následují aktivní server'))->placeholder('panel.firma.local')
                        ->helperText(__('Adresa panelu, poštovní server… Domény webů a jejich aliasy se berou samy.')),
                ])
                ->action(function (array $data) use ($m) {
                    try {
                        $out = $m()->winDnsSet([
                            'host' => (string) $data['host'], 'port' => (int) ($data['port'] ?: 22), 'user' => (string) $data['user'],
                            'zones' => array_values((array) $data['zones']), 'ttl' => (int) ($data['ttl'] ?: 60), 'extra' => array_values((array) ($data['extra'] ?? [])),
                        ]);
                        Toast::secret(__('Veřejný klíč tohoto serveru (do -PublicKey skriptu na Windows)'), (string) $out['public_key']);
                    } catch (AgentException $e) {
                        Toast::error(__('Nepodařilo se uložit'), $e->getMessage());
                    }
                    $this->refreshState();
                }),
            Action::make('windnsTrust')
                ->label(__('Ověřit hostitele Windows'))
                ->icon('outline:finger-print')
                ->color('gray')
                ->visible(! empty($this->state['windns']))
                ->requiresConfirmation()
                ->modalDescription(__('Panel načte klíč hostitele Windows a připne ho. Porovnejte otisk s tím, který vypsal Install-WSPanelDns.ps1: když se liší, nastavení odeberte (Odebrat Windows DNS): někdo se vydává za server.'))
                ->action(function () use ($m) {
                    try {
                        $out = $m()->winDnsTrust();
                        Toast::secret(__('Otisk klíče hostitele (porovnejte s Windows)'), (string) ($out['fingerprint'] ?: $out['host_key']));
                    } catch (AgentException $e) {
                        Toast::error(__('Ověření selhalo'), $e->getMessage());
                    }
                    $this->refreshState();
                }),
            Action::make('windnsTest')->busyWhile('mirror-windns')
                ->label(__('Vyzkoušet Windows DNS'))
                ->icon('outline:beaker')
                ->color('gray')
                ->visible(! empty($this->state['windns']['trusted']))
                ->action(fn () => $this->queueBackgroundJob('mirror-windns', ['title' => __('Zkouška Windows DNS'), 'done' => __('Windows DNS odpovídá')],
                    ManageMirror::class, 'winDnsTestQueued')),
            Action::make('windnsRemove')
                ->label(__('Odebrat Windows DNS'))
                ->icon('outline:x-mark')
                ->color('gray')
                ->visible(! empty($this->state['windns']))
                ->requiresConfirmation()
                ->modalDescription(__('Tento server přestane zapisovat záznamy do Windows DNS a zapomene připojení i otisk hostitele. Záznamy, které už v zónách jsou, zůstanou. Na Windows pak odeberte účet a klíč tohoto serveru.'))
                ->action(fn () => $run(fn () => $m()->winDnsRemove(), __('Windows DNS odebráno'), __('Nejde'))),
            Action::make('unpair')->busyWhile('mirror')
                ->label(__('Zrušit zrcadlo'))
                ->icon('outline:trash')
                ->color('gray')
                ->visible($role !== '')
                ->modalDescription(__('Tento server opustí zrcadlo a uvolní plovoucí IP, drží-li ji. Nic se nesmaže: zrcadlo si nechá kopie (replikace se zastaví, databáze začnou přijímat zápisy), primár dál obsluhuje weby. Pro potvrzení opište ID tohoto serveru.'))
                ->form([
                    TextInput::make('confirm')->label(__('ID tohoto serveru: :id', ['id' => $id]))->required()->rules(['required', 'in:'.$id]),
                ])
                // Stopping replication (PostgreSQL's promote may wait up to two minutes): in the background.
                ->action(fn () => $this->queueBackgroundJob('mirror', ['title' => __('Rušení zrcadla'), 'done' => __('Zrcadlo zrušeno')],
                    ManageMirror::class, 'unpair', [$id])),
        ];
    }

    /** This server's public IPv4 as far as the panel knows (Server → Systém), or what the internet sees behind NAT. */
    private static function publicIpv4(): string
    {
        $public = app(ManagePublicAddress::class);

        return $public->internal() ? $public->detected()['ipv4'] : $public->current()['ipv4'];
    }
}

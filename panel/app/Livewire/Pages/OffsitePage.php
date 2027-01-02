<?php

namespace App\Livewire\Pages;

use App\Actions\Server\ManageOffsite;
use App\Actions\Sites\TestRestores;
use App\Livewire\Concerns\StaysCurrent;
use App\Livewire\Concerns\TranslatesPageText;
use App\Livewire\Concerns\WatchesBackgroundJobs;
use App\Models\Setting;
use App\Services\Agent\AgentException;
use App\Support\Lang;
use App\Support\Toast;
use App\Wire\Actions\Action;
use App\Wire\Forms\LocalDiskBrowser;
use App\Wire\Forms\Options;
use App\Wire\Forms\SmbBrowser;
use NyonCode\WireForms\Components\Select;
use NyonCode\WireForms\Components\TextInput;
use NyonCode\WireForms\Components\Toggle;
use NyonCode\WirePanels\Pages\Page;

/** Copies of all backups: storage outside the server, or another disk of it. */
class OffsitePage extends Page
{
    use StaysCurrent;
    use TranslatesPageText;
    use WatchesBackgroundJobs;

    protected static string $view = 'livewire.pages.offsite';

    /** Server-wide settings: administrators only. */
    protected static ?string $permission = 'admin';

    protected ?string $title = 'Úložiště záloh';

    protected static ?string $slug = 'offsite';

    protected static ?string $navigationLabel = 'Úložiště záloh';

    protected static ?string $navigationIcon = 'outline:cloud-arrow-up';

    protected static ?string $navigationGroup = 'server';

    protected static int $navigationSort = 45;

    /** @var array<string, array{configured: bool, has_secret: bool, config: array<string, mixed>}> see ManageOffsite::status() */
    public array $status = [
        ManageOffsite::MAIN => ['configured' => false, 'has_secret' => false, 'config' => []],
        ManageOffsite::SECOND => ['configured' => false, 'has_secret' => false, 'config' => []],
    ];

    public ?string $error = null;

    protected function backgroundJobKeys(): array
    {
        return ['offsite-save'];
    }

    protected function backgroundJobFinished(string $key, bool $ok): void
    {
        $this->refreshStatus();
    }

    public function mount(): void
    {
        $this->refreshStatus();
    }

    public function refreshStatus(): void
    {
        try {
            $this->status = app(ManageOffsite::class)->status();
            $this->error = null;
        } catch (AgentException $e) {
            $this->error = $e->getMessage();
        }
    }

    public function enabled(?string $store = null): bool
    {
        return collect($store === null ? $this->status : [$this->status[$store]])->contains(fn (array $s) => (bool) ($s['config']['enabled'] ?? false));
    }

    /** Where the copies go, for the status box. */
    public function where(string $store): string
    {
        $c = $this->status[$store]['config'];

        return match ($c['type'] ?? 's3') {
            'ftp' => 'ftp://'.($c['host'] ?? '').(! empty($c['port']) ? ':'.$c['port'] : '').'/'.($c['prefix'] ?? ''),
            'smb' => '\\\\'.($c['host'] ?? '').'\\'.($c['share'] ?? '').(($c['prefix'] ?? '') !== '' ? '\\'.str_replace('/', '\\', $c['prefix']) : ''),
            'local' => (string) ($c['path'] ?? ''),
            default => ($c['bucket'] ?? '').(($c['prefix'] ?? '') !== '' ? '/'.$c['prefix'] : '').' @ '.($c['endpoint'] ?? ''),
        };
    }

    /** The only copies are on a disk of this very server. */
    public function onlyLocal(): bool
    {
        $on = collect($this->status)->filter(fn (array $s) => (bool) ($s['config']['enabled'] ?? false));

        return $on->isNotEmpty() && $on->every(fn (array $s) => ($s['config']['type'] ?? '') === 'local');
    }

    public function typeLabel(string $store): string
    {
        return __(ManageOffsite::TYPES[$this->status[$store]['config']['type'] ?? 's3'] ?? 'S3');
    }

    /**
     * What a storage may be: of two in use, one is a disk of this server and
     * the other is outside it.
     *
     * @return array<string, string>
     */
    private function typesFor(string $store): array
    {
        $other = $store === ManageOffsite::MAIN ? ManageOffsite::SECOND : ManageOffsite::MAIN;
        if (! $this->enabled($other)) {
            return ManageOffsite::TYPES;
        }
        $local = ($this->status[$other]['config']['type'] ?? '') === 'local';

        return array_filter(ManageOffsite::TYPES, fn (string $type) => ($type === 'local') !== $local, ARRAY_FILTER_USE_KEY);
    }

    public function restoreTests(): bool
    {
        return TestRestores::monthly();
    }

    /** @return list<array{file: string, size: int, created: string}> */
    public function serverBackups(): array
    {
        try {
            return app(ManageOffsite::class)->serverBackups();
        } catch (AgentException) {
            return [];
        }
    }

    protected function headerActions(): array
    {
        return [
            Action::make('backupServer')
                ->label(__('Zálohovat server teď'))
                ->icon('outline:server-stack')
                ->color('gray')
                ->action(function () {
                    try {
                        app(ManageOffsite::class)->backupServer();
                    } catch (AgentException $e) {
                        Toast::error(__('Zálohu serveru se nepodařilo spustit'), $e->getMessage());
                    }
                }),
            Action::make('signingKey')
                ->label(__('Klíč pro obnovu'))
                ->icon('outline:key')
                ->color('gray')
                ->requiresConfirmation()
                ->modalHeading(__('Klíč pro obnovu'))
                ->modalDescription(__('Tímto klíčem je zašifrovaná záloha serveru a podepsaná každá kopie mimo server. Bez něj server po havárii obnovit nejde. Panel ho nezobrazí: záloha serveru obsahuje i to, co panel číst nesmí (klíče certifikátů, DKIM, přístupy k poště). Na serveru ho jako root vypíše příkaz sudo panel-agent -recovery-key. Uložte si ho bezpečně mimo server (správce hesel). Na novém serveru ho zadáte při obnově (wspanel-restore), zálohy jiného serveru ověří po sudo panel-agent -import-recovery-key.'))
                ->modalSubmitActionLabel(__('Rozumím'))
                ->action(fn () => Toast::secret(__('Klíč pro obnovu vypíše na serveru'), 'sudo panel-agent -recovery-key')),
            Action::make('restoreTests')
                ->label(fn () => $this->restoreTests() ? __('Vypnout zkoušky obnovy') : __('Zapnout zkoušky obnovy'))
                ->icon('outline:check-badge')
                ->color('gray')
                ->requiresConfirmation()
                ->modalHeading(fn () => $this->restoreTests() ? __('Vypnout pravidelné zkoušky obnovy?') : __('Zapnout pravidelné zkoušky obnovy?'))
                ->modalDescription(__('Jednou za měsíc se v noci u každého webu vedle něj obnoví nejnovější záloha, zkontroluje se a smaže. Když to nejde, panel na to upozorní. Ručně jde zkoušku spustit u webu na záložce Zálohy vždy.'))
                ->action(function () {
                    $on = ! $this->restoreTests();
                    Setting::put(TestRestores::SETTING, $on);
                    Toast::success($on ? __('Zkoušky obnovy jsou zapnuté') : __('Zkoušky obnovy jsou vypnuté'));
                }),
            $this->configureAction('configureSecond', ManageOffsite::SECOND)
                ->visible(fn () => $this->status[ManageOffsite::MAIN]['configured'] || $this->status[ManageOffsite::SECOND]['configured']),
            $this->configureAction('configure', ManageOffsite::MAIN),
        ];
    }

    private function configureAction(string $name, string $store): Action
    {
        $status = $this->status[$store];
        $second = $store === ManageOffsite::SECOND;
        $types = $this->typesFor($store);
        $providers = array_map(fn (array $p) => __($p['label']), ManageOffsite::PROVIDERS);
        $secretHelp = $status['has_secret']
            ? __('Prázdné = ponechat uložené (jen když se nemění server, port, účet, šifrování ani sdílená složka). Uloží se jen na serveru (root, 0600).')
            : __('Uloží se jen na serveru (root, 0600), panel ho neuchovává.');

        return Action::make($name)->busyWhile('offsite-save')
            ->label(match (true) {
                $second => $status['configured'] ? __('Upravit druhé úložiště') : __('Přidat druhé úložiště'),
                default => $status['configured'] ? __('Upravit úložiště') : __('Nastavit úložiště'),
            })
            ->icon('outline:cog-6-tooth')
            ->color($second ? 'gray' : 'primary')
            ->slideOver()
            ->modalHeading($second ? __('Druhé úložiště pro zálohy') : __('Úložiště pro zálohy'))
            ->modalDescription(($second ? __('Každá záloha půjde do obou úložišť. Jedno je na dalším disku tohoto serveru, druhé mimo něj.').' ' : '').__('Panel nejdřív zkusí do úložiště zapsat, přečíst a smazat zkušební soubor; uloží se jen funkční nastavení.'))
            ->fillFormUsing(function () use ($status, $types) {
                $c = $status['config'];
                $configured = $status['configured'];

                return [
                    'enabled' => $configured ? (bool) ($c['enabled'] ?? false) : true,
                    'type' => $configured && isset($types[$c['type'] ?? '']) ? (string) $c['type'] : (string) array_key_first($types),
                    'provider' => ManageOffsite::providerOf((string) ($c['endpoint'] ?? '')),
                    'endpoint' => (string) ($c['endpoint'] ?? ''),
                    'region' => (string) ($c['region'] ?? ''),
                    'bucket' => (string) ($c['bucket'] ?? ''),
                    'path_style' => $configured ? (bool) ($c['path_style'] ?? false) : true,
                    'access_key' => (string) ($c['access_key'] ?? ''),
                    'secret_key' => '',
                    'host' => (string) ($c['host'] ?? ''),
                    'port' => ($c['port'] ?? 0) ?: null,
                    'username' => (string) ($c['username'] ?? ''),
                    'password' => '',
                    'ftp_tls' => (string) (($c['ftp_tls'] ?? '') ?: 'explicit'),
                    'tls_pin' => (string) ($c['tls_pin'] ?? ''),
                    'share' => (string) ($c['share'] ?? ''),
                    'smb_domain' => (string) ($c['smb_domain'] ?? ''),
                    'smb_encrypt' => $configured && ($c['type'] ?? '') === 'smb' ? (bool) ($c['smb_encrypt'] ?? false) : true,
                    'path' => (string) ($c['path'] ?? ''),
                    'prefix' => (string) ($c['prefix'] ?? ''),
                    'keep_days' => (int) ($c['keep_days'] ?? 30),
                ];
            })
            ->form([
                Toggle::make('enabled')->label(__('Kopírovat nové zálohy do úložiště')),
                Select::make('type')->label(__('Typ úložiště'))->options(Lang::values($types))->required()->live()
                    ->rules(['required', 'in:'.implode(',', array_keys($types))]),

                // S3
                Select::make('provider')->label(__('Poskytovatel'))->options($providers)->rules([Options::rule()])->live()
                    ->visibleWhen('type', 's3')
                    ->helperText(__('Vyplní adresu a region; upravte je podle svého účtu.'))
                    ->afterStateUpdated(function ($state, $set) {
                        $p = ManageOffsite::PROVIDERS[$state] ?? null;
                        if ($p !== null) {
                            $set('endpoint', $p['endpoint']);
                            $set('region', $p['region']);
                            $set('path_style', $p['path_style']);
                        }
                    }),
                TextInput::make('endpoint')->label(__('Adresa (endpoint)'))->placeholder('https://s3.eu-central-1.amazonaws.com')
                    ->visibleWhen('type', 's3')->requiredIf('type', 's3')->rules(['nullable', 'url:https,http', 'max:255']),
                TextInput::make('region')->label(__('Region'))->placeholder(__('eu-central-1, u R2 auto'))
                    ->visibleWhen('type', 's3')->rules(['nullable', 'regex:/^[a-z0-9-]{0,40}$/']),
                TextInput::make('bucket')->label(__('Bucket'))
                    ->visibleWhen('type', 's3')->requiredIf('type', 's3')->rules(['nullable', 'regex:/^[a-z0-9][a-z0-9.\-_]{1,62}$/']),
                Toggle::make('path_style')->label(__('Adresovat bucket v cestě (path-style)'))->visibleWhen('type', 's3')
                    ->helperText(__('Zapnuto pro většinu S3 kompatibilních úložišť; u Amazonu S3 vypnuto.')),
                TextInput::make('access_key')->label(__('Access key'))
                    ->visibleWhen('type', 's3')->requiredIf('type', 's3')->rules(['nullable', 'max:256']),
                TextInput::make('secret_key')->label(__('Secret key'))->password()->revealable()
                    ->visibleWhen('type', 's3')->rules(['nullable', 'max:256'])->helperText($secretHelp),

                // FTP, SMB
                TextInput::make('host')->label(__('Server'))->placeholder(__('nas.example.com nebo 192.168.1.10'))
                    ->visibleWhen('type', ['ftp', 'smb'])->requiredIf('type', ['ftp', 'smb'])->rules(['nullable', 'regex:/^[A-Za-z0-9][A-Za-z0-9.\-:\[\]]{0,252}$/']),
                TextInput::make('port')->label(__('Port'))->numeric()->placeholder(__('výchozí'))
                    ->visibleWhen('type', ['ftp', 'smb'])->rules(['nullable', 'integer', 'min:1', 'max:65535']),
                Select::make('ftp_tls')->label(__('Šifrování'))->options(Lang::values(ManageOffsite::FTP_TLS))->live()
                    ->visibleWhen('type', 'ftp')->rules(['nullable', 'in:'.implode(',', array_keys(ManageOffsite::FTP_TLS))])
                    ->helperText(fn ($get) => $get('ftp_tls') === 'none'
                        ? __('Heslo i zálohy (včetně .env webů) půjdou sítí čitelně. Jen pro důvěryhodnou vnitřní síť.')
                        : __('Přihlášení i přenos dat jsou šifrované.')),
                TextInput::make('tls_pin')->label(__('Otisk certifikátu (SHA-256)'))->placeholder(__('AB:CD:… (jen pro vlastní certifikát NASu)'))
                    ->visibleWhen('type', 'ftp')->rules(['nullable', 'regex:/^([0-9A-Fa-f]{2}:?){31}[0-9A-Fa-f]{2}$/'])
                    ->helperText(__('Prázdné = certifikát musí vydat důvěryhodná autorita. Když server používá vlastní certifikát, panel při testu ukáže jeho otisk; po ověření ho sem vložte.')),
                TextInput::make('share')->label(__('Sdílená složka'))->placeholder('zalohy')
                    ->visibleWhen('type', 'smb')->requiredIf('type', 'smb')->rules(['nullable', 'regex:/^[A-Za-z0-9._\-$ ]{1,80}$/']),
                TextInput::make('username')->label(__('Uživatel'))
                    ->visibleWhen('type', ['ftp', 'smb'])->requiredIf('type', ['ftp', 'smb'])->rules(['nullable', 'max:128', 'not_regex:/["\r\n]/']),
                TextInput::make('password')->label(__('Heslo'))->password()->revealable()
                    ->visibleWhen('type', ['ftp', 'smb'])->rules(['nullable', 'max:256'])->helperText($secretHelp),
                TextInput::make('smb_domain')->label(__('Doména / pracovní skupina'))->placeholder(__('nepovinné, např. WORKGROUP'))
                    ->visibleWhen('type', 'smb')->rules(['nullable', 'max:128', 'not_regex:/["\r\n]/']),
                Toggle::make('smb_encrypt')->label(__('Vyžadovat šifrování SMB3'))->visibleWhen('type', 'smb')
                    ->helperText(__('Doporučeno; vypněte jen pro starší NAS bez podpory šifrování.')),
                // Without knowing the NAS: ask it what the account sees, pick a share and a folder.
                ...SmbBrowser::fields(['host' => 'host', 'port' => 'port', 'user' => 'username', 'password' => 'password', 'domain' => 'smb_domain',
                    'encrypt' => 'smb_encrypt', 'share' => 'share', 'path' => 'prefix'], fn ($get) => $get('type') === 'smb'),

                // A disk of this server
                TextInput::make('path')->label(__('Složka na serveru'))->placeholder('/mnt/data/zalohy')->maxLength(500)
                    ->visibleWhen('type', 'local')->requiredIf('type', 'local')
                    ->rules(['nullable', 'regex:#^(/[A-Za-z0-9_][A-Za-z0-9._\-]*)+/?$#'])->validationMessages(['regex' => __('Celá cesta, například /mnt/data/web.')])
                    ->helperText(__('Na jiném disku, než je systémový. Chrání před jeho selháním a před nechtěným smazáním, ne před ztrátou, krádeží nebo napadením celého serveru.')),
                ...LocalDiskBrowser::fields('path', fn ($get) => $get('type') === 'local'),

                // Common
                TextInput::make('prefix')->label(__('Složka'))->visibleWhen('type', ['s3', 'ftp', 'smb'])->placeholder(__('např. muj-server'))->rules(['nullable', 'regex:/^[A-Za-z0-9._\-\/]{0,200}$/', 'not_regex:/\.\./'])
                    ->helperText(__('Hodí se, když jedno úložiště sdílí víc serverů.')),
                TextInput::make('keep_days')->label(__('Uchovávat kopie (dní)'))->numeric()->required()->rules(['required', 'integer', 'min:1', 'max:3650'])
                    ->helperText(__('Starší kopie se mažou po každém nahrání; nejnovější kopie zůstává vždy.')),
            ])
            ->modalSubmitActionLabel(__('Otestovat a uložit'))
            // The test round trip to the storage (and smbclient the first time): in the background.
            ->action(fn (array $data) => $this->queueBackgroundJob('offsite-save', [
                'title' => __('Test a uložení úložiště záloh'),
                'done' => $data['enabled'] ? __('Úložiště funguje, nové zálohy se budou kopírovat') : __('Uloženo, kopírování je vypnuté'),
            ], ManageOffsite::class, 'save', $second ? [$data, $store] : [$data]));
    }

    protected function reloadState(): void
    {
        $this->refreshStatus();
    }
}

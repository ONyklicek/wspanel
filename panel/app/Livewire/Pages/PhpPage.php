<?php

namespace App\Livewire\Pages;

use App\Actions\Server\ManagePhp;
use App\Actions\Sites\ManageSitePhp;
use App\Enums\SiteMode;
use App\Livewire\Concerns\StaysCurrent;
use App\Livewire\Concerns\TranslatesPageText;
use App\Livewire\Concerns\WatchesBackgroundJobs;
use App\Models\Site;
use App\Services\Agent\AgentException;
use App\Support\RuntimeLifecycle;
use App\Support\Toast;
use App\Wire\Actions\Action;
use App\Wire\Forms\Options;
use NyonCode\WireForms\Components\CheckboxList;
use NyonCode\WireForms\Components\Radio;
use NyonCode\WireForms\Components\Select;
use NyonCode\WireForms\Components\TextInput;
use NyonCode\WireForms\Components\Toggle;
use NyonCode\WirePanels\Pages\Page;

/**
 * PHP on the server: the PHP-FPM versions (classic sites) with their
 * extensions, and the PHP built into FrankenPHP (worker sites).
 */
class PhpPage extends Page
{
    use StaysCurrent;
    use TranslatesPageText;
    use WatchesBackgroundJobs;

    protected static string $view = 'livewire.pages.php';

    /** Server-wide settings: administrators only. */
    protected static ?string $permission = 'admin';

    protected ?string $title = 'PHP';

    protected static ?string $slug = 'php';

    protected static ?string $navigationLabel = 'PHP';

    protected static ?string $navigationIcon = 'outline:code-bracket';

    protected static ?string $navigationGroup = 'server';

    protected static int $navigationSort = 25;

    /** @var array<string, mixed> */
    public array $status = [];

    public ?string $error = null;

    protected function backgroundJobKeys(): array
    {
        return ['php'];
    }

    /** A job of this page ended: the page as it is now. */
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
            $this->status = app(ManagePhp::class)->status();
            $this->error = null;
        } catch (AgentException $e) {
            $this->error = $e->getMessage();
        }
    }

    /** @return array<string, list<string>> domains per PHP version (classic sites) */
    public function sitesByVersion(): array
    {
        return Site::query()->where('mode', SiteMode::Classic)->orderBy('domain')->get(['domain', 'php_version'])
            ->groupBy('php_version')->map(fn ($s) => $s->pluck('domain')->all())->all();
    }

    /** @return list<string> */
    public function workerSites(): array
    {
        return Site::query()->where('mode', SiteMode::Worker)->orderBy('domain')->pluck('domain')->all();
    }

    protected function headerActions(): array
    {
        $installable = $this->status['installable'] ?? [];
        $new = $this->status['new'] ?? [];

        return [
            $this->addExtensionsAction(),
            $this->testMssqlAction(),
            Action::make('installVersion')->busyWhile('php')
                ->label(__('Doinstalovat verzi PHP'))
                ->icon('outline:plus')
                ->visible($installable !== [])
                ->modalDescription(__('Nainstaluje PHP-FPM a obvyklá rozšíření (intl, mbstring, xml, curl, zip, gd, redis…) včetně ovladačů databází. Weby pak verzi zvolí v Nastavení → Běh a PHP → Verze.')
                    .($new === [] ? '' : ' '.__('Verze označené jako nové vydal repozitář až po této verzi panelu: nastaví se stejně jako ostatní, jen s nimi panel zatím nebyl vyzkoušen.')))
                ->form([Select::make('version')->rules([Options::rule()])->label(__('Verze'))->required()
                    ->options(collect($installable)->reverse()->mapWithKeys(fn ($v) => [$v => in_array($v, $new, true) ? "PHP {$v} (".__('nová').')' : RuntimeLifecycle::named('php', $v)])->all())
                    ->live()->helperText(fn ($get = null) => $get === null ? null : RuntimeLifecycle::warning('php', $get('version')))])
                ->action(function (array $data) {
                    try {
                        app(ManagePhp::class)->install($data['version']);
                    } catch (AgentException $e) {
                        Toast::error(__('Instalace selhala'), $e->getMessage());
                    }
                    $this->loadBackgroundJobs();
                }),
        ];
    }

    protected function actions(): array
    {
        $actions = [];
        foreach ($this->status['versions'] ?? [] as $v) {
            $actions[] = $this->addExtensionAction($v['version']);
            $actions[] = $this->removeExtensionAction($v['version']);
            $actions[] = $this->scopeAction($v['version']);
            $actions[] = $this->moveSitesAction($v['version']);
            $actions[] = $this->removeVersionAction($v['version']);
        }

        return $actions;
    }

    /** @return array<string, mixed> */
    private function version(string $version): array
    {
        return collect($this->status['versions'] ?? [])->firstWhere('version', $version) ?? [];
    }

    public function addExtensionAction(string $version): Action
    {
        $v = $this->version($version);

        return $this->extensionsForm(Action::make('addExtension_'.str_replace('.', '_', $version)), [$version])
            ->label(__('Přidat rozšíření'))
            ->icon('outline:plus')
            ->color('gray')
            ->size('sm')
            ->disabled(array_diff($v['available'] ?? [], $v['extensions'] ?? []) === [])
            ->modalHeading(__('PHP :version: přidat rozšíření', ['version' => $version]));
    }

    /** Several extensions for several versions in one go, from a set or one by one. */
    public function addExtensionsAction(): Action
    {
        return $this->extensionsForm(Action::make('addExtensions'), array_column($this->status['versions'] ?? [], 'version'))
            ->busyWhile('php')
            ->label(__('Přidat rozšíření'))
            ->icon('outline:puzzle-piece')
            ->color('gray')
            ->visible(($this->status['versions'] ?? []) !== [])
            ->modalHeading(__('Přidat rozšíření PHP'));
    }

    /**
     * @param  list<string>  $versions  preselected
     */
    private function extensionsForm(Action $action, array $versions): Action
    {
        $all = array_column($this->status['versions'] ?? [], 'version');
        $available = collect($this->status['versions'] ?? [])->pluck('available')->flatten()->unique()->sort()->values()->all();
        $presets = collect(ManagePhp::presets())
            ->map(fn ($p) => $p + ['extensions' => array_values(array_intersect($p['extensions'], $available))])
            ->filter(fn ($p) => $p['extensions'] !== []);

        return $action
            ->modalWidth('3xl')
            ->modalDescription(__('Nainstaluje balíčky php<verze>-… z repozitáře najednou pro všechny zvolené verze a plynule znovu načte PHP-FPM. Co verze už má nebo co pro ni repozitář nevydává, přeskočí. Rozšíření, která vyžaduje composer.json webu, doinstaluje i deploy sám.'))
            ->fillFormUsing(fn () => ['versions' => $versions, 'extensions' => [], 'preset' => null, 'scope' => 'global', 'accept_eula' => false])
            ->form([
                CheckboxList::make('versions')->label(__('Verze PHP'))->required()->columns(4)
                    ->options(collect($all)->mapWithKeys(fn ($v) => [$v => "PHP {$v}"])->all())
                    ->rules(['array', 'min:1', fn () => function (string $attribute, mixed $value, \Closure $fail) use ($all) {
                        if (array_diff((array) $value, $all) !== []) {
                            $fail(__('Neznámá verze PHP.'));
                        }
                    }]),
                Select::make('preset')->label(__('Sada'))->placeholder(__('vybrat sadu…'))->live()
                    ->options($presets->map(fn ($p) => $p['label'].' ('.implode(', ', $p['extensions']).')')->all())
                    ->helperText(__('Přidá rozšíření sady k výběru níže.'))
                    ->afterStateUpdated(function ($state, $get, $set) use ($presets) {
                        if ($state !== null && $presets->has($state)) {
                            $set('extensions', array_values(array_unique([...(array) $get('extensions'), ...$presets[$state]['extensions']])));
                        }
                    }),
                CheckboxList::make('extensions')->label(__('Rozšíření'))->required()->searchable()->columns(4)->live()
                    ->options(array_combine($available, $available))
                    ->rules(['array', 'min:1', fn () => function (string $attribute, mixed $value, \Closure $fail) use ($available) {
                        if (array_diff((array) $value, $available) !== []) {
                            $fail(__('Rozšíření, které repozitář nemá.'));
                        }
                    }]),
                Radio::make('scope')->label(__('Pro koho'))->default('global')->required()->rules([Options::rule()])
                    ->options(['global' => __('Pro všechny weby'), 'sites' => __('Jen pro weby, které si je zapnou (Nastavení webu → Rozšíření PHP)')]),
                Toggle::make('accept_eula')
                    ->label(__('Přijímám licenční podmínky Microsoft ODBC Driver for SQL Server'))
                    ->helperText(__('Ovladače sqlsrv a pdo_sqlsrv potřebují ODBC ovladač Microsoftu (msodbcsql18) z jeho repozitáře. Instalací souhlasíte s jeho licencí: https://aka.ms/odbc18eula. SQL Server samotný se neinstaluje, weby se připojují k serveru jinde.'))
                    ->visible(fn ($get) => array_intersect((array) $get('extensions'), ManagePhp::MSSQL_DRIVERS) !== [])
                    ->rules([fn ($get) => array_intersect((array) $get('extensions'), ManagePhp::MSSQL_DRIVERS) !== [] ? 'accepted' : 'nullable']),
            ])
            ->modalSubmitActionLabel(__('Nainstalovat'))
            ->action(function (array $data) {
                try {
                    app(ManagePhp::class)->extensions(array_values($data['versions']), array_values($data['extensions']), acceptEula: (bool) ($data['accept_eula'] ?? false), sitesOnly: ($data['scope'] ?? 'global') === 'sites');
                } catch (AgentException $e) {
                    Toast::error(__('Změna rozšíření selhala'), $e->getMessage());
                }
                $this->loadBackgroundJobs();
            });
    }

    /** Whether some PHP version has an MSSQL driver (and so the ODBC driver and sqlcmd). */
    private function hasMssqlDriver(): bool
    {
        return collect($this->status['versions'] ?? [])->contains(fn ($v) => array_intersect($v['extensions'] ?? [], ManagePhp::MSSQL_DRIVERS) !== []);
    }

    public function testMssqlAction(): Action
    {
        return Action::make('testMssql')
            ->label(__('Otestovat MSSQL'))
            ->icon('outline:circle-stack')
            ->color('gray')
            ->visible($this->hasMssqlDriver())
            ->modalHeading(__('Připojení k Microsoft SQL Serveru'))
            ->modalDescription(__('Ověří, že se tento server připojí k SQL Serveru a přihlásí se (ODBC ovladač Microsoftu, stejný, jaký používá PHP). Heslo se nikam neukládá.'))
            ->form([
                TextInput::make('host')->label(__('Server'))->required()->placeholder('sql.firma.local')->rules(['max:253']),
                TextInput::make('port')->label(__('Port'))->numeric()->default(1433)->rules(['nullable', 'integer', 'between:1,65535']),
                TextInput::make('database')->label(__('Databáze'))->placeholder('master')->rules(['nullable', 'max:128']),
                TextInput::make('user')->label(__('Uživatel'))->required()->rules(['max:128']),
                TextInput::make('password')->label(__('Heslo'))->password()->required()->rules(['max:128']),
                Select::make('encrypt')->label(__('Šifrování'))->required()->default('yes')->rules([Options::rule()])
                    ->options(['yes' => __('Povinné (výchozí)'), 'strict' => __('Striktní (TDS 8)'), 'no' => __('Volitelné')]),
                Toggle::make('trust_certificate')->label(__('Důvěřovat certifikátu serveru'))
                    ->helperText(__('Pro server s certifikátem podepsaným sám sebou. V PHP odpovídá TrustServerCertificate=1.')),
            ])
            ->modalSubmitActionLabel(__('Otestovat'))
            ->action(function (array $data) {
                try {
                    $result = app(ManagePhp::class)->testMssql($data);
                } catch (AgentException $e) {
                    Toast::error(__('Test selhal'), $e->getMessage());

                    return;
                }
                $result['ok']
                    ? Toast::success(__('Připojeno'), $result['version'] ?? '')
                    : Toast::error(__('Připojení selhalo'), $result['error'] ?? '');
            });
    }

    /** An installed extension on for every site, or only for those that choose it. */
    public function scopeAction(string $version): Action
    {
        $v = $this->version($version);
        $installed = array_values(array_diff($v['extensions'] ?? [], ManageSitePhp::BASE, ManageSitePhp::ADMIN_ONLY));

        return Action::make('scope_'.str_replace('.', '_', $version))
            ->label(__('Rozsah rozšíření'))
            ->icon('outline:adjustments-horizontal')
            ->color('gray')
            ->size('sm')
            ->visible($installed !== [])
            ->modalHeading(__('PHP :version: pro koho je rozšíření', ['version' => $version]))
            ->modalDescription(__('Pro všechny weby: načte ho každý web této verze. Jen pro vybrané: zapne si ho web sám v Nastavení → Rozšíření PHP; weby, které ho mají zapnuté, ho mají dál.'))
            ->fillFormUsing(fn () => ['scope' => 'sites'])
            ->form([
                Select::make('extension')->label(__('Rozšíření'))->searchable()->required()->rules([Options::rule()])
                    ->options(collect($installed)->mapWithKeys(fn ($e) => [$e => $e.' · '.(in_array($e, $v['global'] ?? [], true) ? __('pro všechny') : __('jen vybrané weby'))])->all()),
                Radio::make('scope')->label(__('Pro koho'))->required()->rules([Options::rule()])
                    ->options(['global' => __('Pro všechny weby'), 'sites' => __('Jen pro weby, které si ho zapnou')]),
            ])
            ->modalSubmitActionLabel(__('Uložit'))
            ->action(function (array $data) use ($version) {
                try {
                    app(ManagePhp::class)->scope($version, $data['extension'], $data['scope'] === 'global');
                } catch (AgentException $e) {
                    Toast::error(__('Rozsah se nepodařilo změnit'), $e->getMessage());
                }
                $this->loadBackgroundJobs();
            });
    }

    public function removeExtensionAction(string $version): Action
    {
        $installed = $this->version($version)['extensions'] ?? [];

        return Action::make('removeExtension_'.str_replace('.', '_', $version))
            ->label(__('Odebrat rozšíření'))
            ->icon('outline:minus')
            ->color('gray')
            ->size('sm')
            ->disabled($installed === [])
            ->modalHeading(__('PHP :version: odebrat rozšíření', ['version' => $version]))
            ->modalDescription(__('Weby na této verzi, které rozšíření používají, přestanou fungovat.'))
            ->form([Select::make('extension')->label(__('Rozšíření'))->searchable()->required()->rules([Options::rule()])
                ->options(array_combine($installed, $installed))])
            ->modalSubmitActionLabel(__('Odebrat'))
            ->action(fn (array $data) => $this->runExtension($version, $data['extension'], 'remove'));
    }

    /**
     * Support of a version: the end of life, and how close it is.
     *
     * @return array{state: ?string, eol: ?string}
     */
    public function support(string $version): array
    {
        return ['state' => RuntimeLifecycle::state('php', $version), 'eol' => RuntimeLifecycle::eol('php', $version)?->format('j. n. Y')];
    }

    /** @return list<string> the other installed versions, newest first */
    private function otherVersions(string $version): array
    {
        return collect($this->status['versions'] ?? [])->pluck('version')->reject(fn ($v) => $v === $version)
            ->sort(SORT_NATURAL)->reverse()->values()->all();
    }

    public function moveSitesAction(string $version): Action
    {
        $sites = $this->sitesByVersion()[$version] ?? [];
        $targets = $this->otherVersions($version);

        return Action::make('moveSites_'.str_replace('.', '_', $version))
            ->label(__('Převést weby'))
            ->icon('outline:arrows-right-left')
            ->color('gray')
            ->size('sm')
            // Hidden, not disabled: a record-less button renders and runs a
            // disabled action all the same (only hiding is enforced).
            ->visible($sites !== [] && $targets !== [])
            ->modalHeading(__('PHP :version: převést weby', ['version' => $version]))
            ->modalDescription(__('Každý web dostane nový PHP-FPM pool na zvolené verzi; starý zmizí, až nový odpovídá. Rozšíření, která web potřebuje, musí mít i cílová verze. Weby: :sites', ['sites' => implode(', ', $sites)]))
            ->form([Select::make('to')->label(__('Na verzi'))->required()->rules([Options::rule()])
                ->options(collect($targets)->mapWithKeys(fn ($v) => [$v => RuntimeLifecycle::named('php', $v)])->all())->default($targets[0] ?? null)])
            ->modalSubmitActionLabel(__('Převést'))
            ->action(function (array $data) use ($version) {
                $moved = app(ManagePhp::class)->moveSites($version, $data['to']);
                Toast::success(__('Převod webů spuštěn'), __(':count webů přechází na PHP :to.', ['count' => count($moved), 'to' => $data['to']]));
            });
    }

    public function removeVersionAction(string $version): Action
    {
        $v = $this->version($version);
        $sites = $this->sitesByVersion()[$version] ?? [];

        return Action::make('removeVersion_'.str_replace('.', '_', $version))->busyWhile('php')
            ->label(__('Odebrat verzi'))
            ->icon('outline:trash')
            ->color('danger')
            ->outlined()
            ->size('sm')
            ->visible(! ($v['default'] ?? false) && $sites === [])
            ->modalHeading(__('Odebrat PHP :version?', ['version' => $version]))
            ->modalDescription(__('Odinstaluje PHP-FPM :version se všemi rozšířeními a nastavením. Žádný web ho nepoužívá.', ['version' => $version]))
            ->requiresConfirmation()
            ->modalSubmitActionLabel(__('Odebrat'))
            ->action(function () use ($version) {
                try {
                    app(ManagePhp::class)->remove($version);
                } catch (AgentException $e) {
                    Toast::error(__('Odebrání selhalo'), $e->getMessage());
                }
                $this->loadBackgroundJobs();
            });
    }

    private function runExtension(string $version, string $extension, string $action): void
    {
        try {
            app(ManagePhp::class)->extension($version, $extension, $action);
        } catch (AgentException $e) {
            Toast::error(__('Změna rozšíření selhala'), $e->getMessage());
        }
        $this->loadBackgroundJobs();
    }

    protected function reloadState(): void
    {
        $this->refreshStatus();
    }
}

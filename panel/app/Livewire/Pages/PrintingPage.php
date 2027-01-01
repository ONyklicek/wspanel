<?php

namespace App\Livewire\Pages;

use App\Actions\Server\ManageCups;
use App\Livewire\Concerns\TranslatesPageText;
use App\Livewire\Concerns\WatchesBackgroundJobs;
use App\Services\Agent\AgentException;
use App\Support\Toast;
use App\Wire\Actions\Action;
use Illuminate\Support\Str;
use NyonCode\WireForms\Components\Radio;
use NyonCode\WireForms\Components\Select;
use NyonCode\WireForms\Components\Tags;
use NyonCode\WireForms\Components\TextInput;
use NyonCode\WireForms\Components\Toggle;
use NyonCode\WirePanels\Pages\Page;

/**
 * Server → Tisk: the CUPS printers, the printers found on the network, the
 * jobs (live), sharing to the office network and which sites print where.
 */
class PrintingPage extends Page
{
    use TranslatesPageText;
    use WatchesBackgroundJobs;

    protected static string $view = 'livewire.pages.printing';

    /** Administrators, while the module is installed. */
    protected static ?string $permission = 'printing';

    protected ?string $title = 'Tisk';

    protected static ?string $slug = 'printing';

    protected static ?string $navigationLabel = 'Tisk';

    protected static ?string $navigationIcon = 'outline:printer';

    protected static ?string $navigationGroup = 'server';

    protected static int $navigationSort = 37;

    /** @var list<array<string, mixed>> */
    public array $printers = [];

    public bool $shared = false;

    /** @var list<string> */
    public array $subnets = [];

    /** @var list<array<string, mixed>> */
    public array $jobs = [];

    /** active | completed */
    public string $jobsShown = 'active';

    public ?string $error = null;

    /** The printer an edit or add form is about (set before the form opens). */
    public ?string $editing = null;

    /** @var array<string, string> a found device the add form starts from */
    public array $prefill = [];

    /** The words the driver list was narrowed to. */
    public string $driverQuery = '';

    /** @var array{drivers: list<array{name: string, model: string}>, packages: list<string>, installed: list<string>}|null */
    public ?array $drivers = null;

    public function mount(): void
    {
        $this->authorizePrinting();
        $this->refresh();
    }

    private function authorizePrinting(): void
    {
        abort_unless(auth()->user()?->can('printing'), 403);
    }

    private function cups(): ManageCups
    {
        return app(ManageCups::class);
    }

    protected function backgroundJobKeys(): array
    {
        return ['cups-discover', 'cups-printer', 'cups-driver'];
    }

    protected function backgroundJobFinished(string $key, bool $ok): void
    {
        if ($key === 'cups-driver' && $this->drivers !== null) {
            $this->searchDrivers();
        }
        $this->refresh();
    }

    /** Printers and jobs, polled by the view: the page is live. */
    public function refresh(): void
    {
        try {
            $out = $this->cups()->printers();
            $this->printers = $out['printers'];
            $this->shared = (bool) $out['shared'];
            $this->subnets = $out['subnets'];
            $this->jobs = $this->cups()->jobs($this->jobsShown);
            $this->error = null;
        } catch (AgentException $e) {
            $this->error = $e->getMessage();
        }
    }

    public function showJobs(string $which): void
    {
        $this->jobsShown = $which === 'completed' ? 'completed' : 'active';
        $this->refresh();
    }

    /** @return array{devices: list<array<string, string>>, at: int}|null */
    public function discovery(): ?array
    {
        return $this->cups()->lastDiscovery();
    }

    /** Whether a found device is already one of the printers. */
    public function known(string $uri): bool
    {
        return collect($this->printers)->contains(fn ($p) => ($p['uri'] ?? '') === $uri);
    }

    // ------------------------------------------------------------ printers

    private function run(callable $op, string $done, ?string $body = null): void
    {
        $this->authorizePrinting();
        try {
            $op();
            Toast::success($done, $body);
        } catch (AgentException $e) {
            Toast::error(__('Nepovedlo se'), $e->getMessage());
        }
        $this->refresh();
    }

    public function printerState(string $name, string $action): void
    {
        abort_unless(in_array($action, ['pause', 'resume', 'accept', 'reject'], true), 400);
        $this->run(fn () => $this->cups()->setState($name, $action), match ($action) {
            'pause' => __('Tiskárna :name pozastavena', ['name' => $name]),
            'resume' => __('Tiskárna :name zase tiskne', ['name' => $name]),
            'accept' => __('Tiskárna :name přijímá úlohy', ['name' => $name]),
            default => __('Tiskárna :name nepřijímá nové úlohy', ['name' => $name]),
        });
    }

    public function makeDefault(string $name): void
    {
        $printer = $this->printer($name);
        $this->run(fn () => $this->cups()->update($name, ['info' => (string) ($printer['info'] ?? ''), 'location' => (string) ($printer['location'] ?? ''),
            'shared' => (bool) ($printer['shared'] ?? false), 'default' => true]), __('Výchozí tiskárna serveru: :name', ['name' => $name]));
    }

    public function testPage(string $name): void
    {
        $this->run(fn () => $this->cups()->testPage($name), __('Zkušební stránka odeslána na :name', ['name' => $name]), __('Úlohu vidíte ve frontě níže.'));
    }

    public function removePrinter(string $name): void
    {
        $this->run(fn () => $this->cups()->remove($name), __('Tiskárna :name odebrána', ['name' => $name]));
    }

    public function edit(string $name): void
    {
        $this->editing = $name;
        $this->mountAction('editPrinter');
    }

    /** The add form, filled from a device the search found. */
    public function addFound(int $index): void
    {
        $device = $this->discovery()['devices'][$index] ?? null;
        if ($device === null) {
            return;
        }
        $this->prefill = [
            'uri' => (string) $device['uri'],
            'info' => Str::limit((string) ($device['make_model'] ?: $device['info']), 120, ''),
            'name' => self::suggestName((string) ($device['make_model'] ?: $device['info'])),
        ];
        $this->mountAction('addPrinter');
    }

    /** A queue name from a model: "HP LaserJet M404" → "HP_LaserJet_M404". */
    public static function suggestName(string $model): string
    {
        $name = trim((string) preg_replace('/[^A-Za-z0-9_.-]+/', '_', Str::ascii($model)), '_.-');

        return Str::limit($name !== '' ? $name : 'Printer', 60, '');
    }

    /** @return array<string, mixed> */
    private function printer(string $name): array
    {
        return collect($this->printers)->firstWhere('name', $name) ?? [];
    }

    // ------------------------------------------------------------ jobs

    public function jobAction(string $id, string $action): void
    {
        abort_unless(in_array($action, ['cancel', 'hold', 'release', 'restart'], true), 400);
        $this->run(fn () => $this->cups()->job($id, $action), match ($action) {
            'cancel' => __('Úloha :id zrušena', ['id' => $id]),
            'hold' => __('Úloha :id pozdržena', ['id' => $id]),
            'release' => __('Úloha :id uvolněna k tisku', ['id' => $id]),
            default => __('Úloha :id se tiskne znovu', ['id' => $id]),
        });
    }

    public function cancelAll(string $printer): void
    {
        $this->run(fn () => $this->cups()->cancelAll($printer), __('Všechny úlohy tiskárny :name zrušeny', ['name' => $printer]));
    }

    // ------------------------------------------------------------ drivers

    public function searchDrivers(): void
    {
        $this->authorizePrinting();
        try {
            $this->drivers = $this->cups()->drivers(Str::limit(trim($this->driverQuery), 80, ''));
        } catch (AgentException $e) {
            Toast::error(__('Ovladače se nepodařilo načíst'), $e->getMessage());
        }
    }

    public function installDriver(string $package): void
    {
        $this->authorizePrinting();
        try {
            $this->cups()->installDriver($package);
        } catch (AgentException $e) {
            Toast::error(__('Instalace selhala'), $e->getMessage());
        }
        $this->loadBackgroundJobs();
    }

    // ------------------------------------------------------------ actions

    protected function headerActions(): array
    {
        return [
            $this->discoverAction(),
            $this->addPrinterAction(),
            $this->sharingAction(),
        ];
    }

    protected function actions(): array
    {
        return [$this->editPrinterAction()];
    }

    private function discoverAction(): Action
    {
        return Action::make('discover')->busyWhile(['cups-discover'])
            ->label(__('Vyhledat tiskárny'))
            ->icon('outline:magnifying-glass')
            ->color('gray')
            ->action(function () {
                $this->authorizePrinting();
                try {
                    $this->cups()->discover();
                } catch (AgentException $e) {
                    Toast::error(__('Hledání nejde spustit'), $e->getMessage());
                }
                $this->loadBackgroundJobs();
            });
    }

    private function addPrinterAction(): Action
    {
        return Action::make('addPrinter')->busyWhile(['cups-printer'])
            ->label(__('Přidat tiskárnu'))
            ->icon('outline:plus')
            ->modalHeading(__('Přidat tiskárnu'))
            ->modalDescription(__('Tiskárny, které umí IPP Everywhere (AirPrint, Mopria – skoro všechny síťové z posledních let), ovladač nepotřebují: panel se tiskárny sám zeptá, co umí. Štítkové tiskárny (Zebra ZPL, EPL) přidejte jako Raw – data z aplikace jdou do tiskárny beze změny.'))
            ->modalWidth('2xl')
            ->fillFormUsing(fn () => [
                'name' => $this->prefill['name'] ?? '',
                'uri' => $this->prefill['uri'] ?? '',
                'info' => $this->prefill['info'] ?? '',
                'model' => 'everywhere',
                'default' => $this->printers === [],
            ])
            ->form([
                TextInput::make('name')->label(__('Název fronty'))->required()->rules(['required', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.-]{0,62}$/'])
                    ->helperText(__('Písmena bez diakritiky, číslice, tečka, podtržítko a pomlčka; tímto jménem tiskne aplikace (lp -d název).')),
                TextInput::make('uri')->label(__('Adresa tiskárny'))->required()->rules(['required', 'max:512', 'regex:/^(ipps?|https?|socket|lpd|dnssd|usb|smb):\/\/\S+$/i'])
                    ->placeholder('ipp://192.168.1.20/ipp/print')
                    ->helperText(__('IPP: ipp://IP/ipp/print, starší síťové: socket://IP:9100 nebo lpd://IP/queue. Nalezené tiskárny ji mají vyplněnou.')),
                Radio::make('model')->label(__('Ovladač'))->live()->options([
                    'everywhere' => __('Bez ovladače (IPP Everywhere) – doporučeno'),
                    'raw' => __('Raw – bez převodu (štítkové tiskárny, aplikace posílá data pro tiskárnu)'),
                    'driver' => __('Ovladač ze seznamu'),
                ]),
                Select::make('driver')->label(__('Ovladač'))->visibleWhen('model', 'driver')->requiredIf('model', 'driver')
                    ->getSearchResultsUsing(fn (?string $search) => collect(rescue(fn () => $this->cups()->drivers((string) $search)['drivers'], [], report: false))
                        ->mapWithKeys(fn ($d) => [$d['name'] => $d['model']])->all())
                    // A searched value is accepted only when it is a driver of this server.
                    ->getOptionLabelUsing(fn (mixed $value) => collect(rescue(fn () => $this->cups()->drivers((string) $value)['drivers'], [], report: false))
                        ->firstWhere('name', (string) $value)['model'] ?? null)
                    ->helperText(__('Hledejte výrobce a model. Chybí-li, doinstalujte balík ovladačů v sekci Ovladače níže.')),
                TextInput::make('info')->label(__('Popis'))->rules(['nullable', 'max:127']),
                TextInput::make('location')->label(__('Umístění'))->rules(['nullable', 'max:127'])->placeholder(__('Kancelář, 2. patro')),
                Toggle::make('default')->label(__('Výchozí tiskárna serveru')),
                Toggle::make('shared')->label(__('Sdílet v kancelářské síti'))
                    ->helperText(__('Projeví se, jen když je zapnuté sdílení serveru (Sdílení v síti).')),
            ])
            ->modalSubmitActionLabel(__('Přidat'))
            ->action(function (array $data) {
                $this->authorizePrinting();
                $printer = [
                    'name' => (string) $data['name'],
                    'uri' => trim((string) $data['uri']),
                    'model' => $data['model'] === 'driver' ? (string) $data['driver'] : (string) $data['model'],
                    'info' => (string) ($data['info'] ?? ''),
                    'location' => (string) ($data['location'] ?? ''),
                    'default' => (bool) ($data['default'] ?? false),
                    'shared' => (bool) ($data['shared'] ?? false),
                ];
                try {
                    $this->cups()->add($printer);
                } catch (AgentException $e) {
                    Toast::error(__('Tiskárnu nejde přidat'), $e->getMessage());
                }
                $this->prefill = [];
                $this->loadBackgroundJobs();
            });
    }

    private function editPrinterAction(): Action
    {
        return Action::make('editPrinter')
            ->label(__('Upravit tiskárnu'))
            ->modalHeading(fn () => __('Tiskárna :name', ['name' => $this->editing]))
            ->fillFormUsing(function () {
                $p = $this->printer((string) $this->editing);

                return ['info' => (string) ($p['info'] ?? ''), 'location' => (string) ($p['location'] ?? ''), 'shared' => (bool) ($p['shared'] ?? false), 'default' => (bool) ($p['default'] ?? false)];
            })
            ->form([
                TextInput::make('info')->label(__('Popis'))->rules(['nullable', 'max:127']),
                TextInput::make('location')->label(__('Umístění'))->rules(['nullable', 'max:127']),
                Toggle::make('default')->label(__('Výchozí tiskárna serveru')),
                Toggle::make('shared')->label(__('Sdílet v kancelářské síti'))
                    ->helperText(__('Ze sítí ve Sdílení v síti na ni může tisknout kdokoli, a také každý web na serveru. Nesdílená tiskárna tiskne jen pro weby, kterým ji přidělíte.')),
            ])
            ->modalSubmitActionLabel(__('Uložit'))
            ->action(function (array $data) {
                $name = (string) $this->editing;
                $this->run(fn () => $this->cups()->update($name, [
                    'info' => (string) ($data['info'] ?? ''), 'location' => (string) ($data['location'] ?? ''),
                    'shared' => (bool) ($data['shared'] ?? false), 'default' => (bool) ($data['default'] ?? false),
                ]), __('Tiskárna :name uložena', ['name' => $name]));
            });
    }

    private function sharingAction(): Action
    {
        return Action::make('sharing')
            ->label(__('Sdílení v síti'))
            ->icon('outline:share')
            ->color('gray')
            ->modalHeading(__('Sdílení tiskáren v kancelářské síti'))
            ->modalDescription(__('Server pak přijímá tisk na portu 631 ze zadaných sítí (firewall pustí jen je) a tiskárny označené ke sdílení ohlásí v síti (Bonjour). Počítače je přidají jako IPP tiskárnu http://adresa-serveru:631/printers/název. Správa CUPS zůstává jen na serveru.'))
            ->fillFormUsing(fn () => ['enabled' => $this->shared, 'subnets' => $this->subnets])
            ->form([
                Toggle::make('enabled')->label(__('Sdílet tiskárny v síti')),
                Tags::make('subnets')->label(__('Sítě kanceláře'))->placeholder('192.168.1.0/24')
                    ->helperText(__('Jen soukromé sítě (10.0.0.0/8, 172.16.0.0/12, 192.168.0.0/16); do internetu se tiskárny nesdílí.')),
            ])
            ->modalSubmitActionLabel(__('Uložit'))
            ->action(function (array $data) {
                $this->run(fn () => $this->cups()->sharing((bool) $data['enabled'], array_values(array_filter(array_map('trim', (array) ($data['subnets'] ?? []))))),
                    $data['enabled'] ? __('Tiskárny se sdílí v síti') : __('Sdílení v síti vypnuto'));
            });
    }
}

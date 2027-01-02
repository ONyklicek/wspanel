<?php

namespace App\Wire\Sites;

use App\Actions\Clients\ManageClients;
use App\Actions\Databases\ManageDatabases;
use App\Actions\Databases\ManageDatabaseServers;
use App\Actions\Server\ManageCups;
use App\Actions\Server\ManageKeyValue;
use App\Actions\Server\ManageMeilisearch;
use App\Actions\Server\ManageMirror;
use App\Actions\Server\ManageOpenSearch;
use App\Actions\Server\ManageRabbitMQ;
use App\Actions\Server\ManageTypesense;
use App\Actions\Sites\ChangeRuntime;
use App\Actions\Sites\CheckSiteHealth;
use App\Actions\Sites\ControlSite;
use App\Actions\Sites\DeleteSite;
use App\Actions\Sites\ImportSite;
use App\Actions\Sites\ManageCompression;
use App\Actions\Sites\ManageEdge;
use App\Actions\Sites\ManageEnvironment;
use App\Actions\Sites\ManagePhpProcesses;
use App\Actions\Sites\ManagePhpSettings;
use App\Actions\Sites\ManageSiteMirror;
use App\Actions\Sites\ManageSiteMounts;
use App\Actions\Sites\ManageSitePhp;
use App\Actions\Sites\ManageSsh;
use App\Actions\Sites\ManageStaging;
use App\Actions\Sites\ManageTls;
use App\Actions\Sites\ManageValkey;
use App\Actions\Sites\ManageWebRules;
use App\Actions\Sites\ManageWorkers;
use App\Actions\Sites\ManageXhprof;
use App\Actions\Sites\OperateSite;
use App\Actions\Sites\RunSiteCommands;
use App\Actions\Sites\SiteTasks;
use App\Enums\Framework;
use App\Enums\SiteMode;
use App\Enums\SshAccess;
use App\Exceptions\LimitReachedException;
use App\Models\Client;
use App\Models\Service;
use App\Models\Site;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Agent\SystemInfo;
use App\Services\Dns\DnsPrerequisites;
use App\Support\AgentTasks;
use App\Support\Domains;
use App\Support\Lang;
use App\Support\Limits;
use App\Support\RunningTasks;
use App\Support\RuntimeLifecycle;
use App\Support\Toast;
use App\Support\WebRules\RulesConverter;
use App\Wire\Actions\Action;
use App\Wire\Forms\DnsGate;
use App\Wire\Forms\LocalDiskBrowser;
use App\Wire\Forms\Options;
use App\Wire\Forms\SmbBrowser;
use App\Wire\Resources\DatabaseResource;
use App\Wire\Resources\SiteResource;
use Closure;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Number;
use NyonCode\WireCore\Foundation\Schema\Grid;
use NyonCode\WireCore\Foundation\Schema\Section;
use NyonCode\WireCore\Foundation\Schema\Tab;
use NyonCode\WireCore\Foundation\Schema\Tabs;
use NyonCode\WireCore\Infolists\Components\TextEntry;
use NyonCode\WireForms\Components\CheckboxList;
use NyonCode\WireForms\Components\CodeEditor;
use NyonCode\WireForms\Components\Field;
use NyonCode\WireForms\Components\Radio;
use NyonCode\WireForms\Components\Repeater;
use NyonCode\WireForms\Components\Select;
use NyonCode\WireForms\Components\Tags;
use NyonCode\WireForms\Components\Textarea;
use NyonCode\WireForms\Components\TextInput;
use NyonCode\WireForms\Components\Toggle;

/**
 * Everything one can do with a site, shared by the list (row menu) and the
 * site's own pages (header). Logic lives in App\Actions; these are the buttons.
 */
final class SiteActions
{
    public const WORKER_LABELS = [
        'horizon' => 'Horizon (artisan horizon)',
        'queue' => 'Fronta (artisan queue:work)',
        'scheduler' => 'Plánovač',
        'messenger' => 'Messenger (messenger:consume async)',
        'reverb' => 'Reverb – WebSockets (artisan reverb:start)',
        'pulse' => 'Pulse – kontroly (artisan pulse:check)',
        'pulsework' => 'Pulse – ingest z Redisu (artisan pulse:work)',
        'ssr' => 'Inertia SSR – vykreslení na serveru (node bootstrap/ssr/ssr.js)',
        'celery' => 'Celery – worker (úlohy z fronty)',
        'celerybeat' => 'Celery beat (plánovač úloh)',
    ];

    /**
     * The workers a framework can run, labelled (the scheduler differs).
     *
     * @return array<string, string>
     */
    public static function workerOptions(string $framework): array
    {
        return collect(app(SystemInfo::class)->workerTypes($framework))
            ->mapWithKeys(fn (string $t) => [$t => $t === 'scheduler'
                ? ($framework === 'laravel' ? __('Plánovač (artisan schedule:work)') : __('Plánovač (messenger:consume scheduler_default)'))
                : __(self::WORKER_LABELS[$t] ?? $t)])
            ->all();
    }

    /** Runs an agent-backed step and turns its failure into a toast. */
    /**
     * A change of the site in the background (SiteTasks, run by the queue
     * worker): its page shows it running and says how it ended.
     *
     * @param  list<mixed>  $arguments
     */
    private static function background(Site $site, string $op, string $title, string $method, array $arguments): void
    {
        AgentTasks::queue($op, ['title' => $title, 'done' => $title.' – '.__('hotovo')], SiteTasks::class, $method, $arguments, $site);
    }

    private static function attempt(string $failure, callable $fn): void
    {
        try {
            $fn();
        } catch (AgentException $e) {
            Toast::error($failure, $e->getMessage());
        }
    }

    public static function open(): Action
    {
        return Action::make('open')
            ->label(__('Otevřít web'))
            ->icon('outline:arrow-top-right-on-square')
            ->color('gray')
            ->url(fn (Site $record) => $record->url(), true);
    }

    public static function deploy(): Action
    {
        return Action::make('deploy')
            ->label(__('Deploy'))
            ->icon('outline:rocket-launch')
            ->color('primary')
            ->visible(fn (Site $record) => $record->isOperational() && $record->enabled)
            ->url(fn (Site $record) => SiteResource::url('deploy', $record));
    }

    public static function restart(): Action
    {
        return Action::make('restart')->busyWhile('site.restart')
            ->label(__('Restartovat'))
            ->icon('outline:arrow-path')
            ->color('gray')
            ->visible(fn (Site $record) => $record->isOperational() && $record->enabled)
            ->modalHeading(fn (Site $record) => "Restartovat {$record->domain}?")
            ->modalDescription(fn (Site $record) => $record->mode === SiteMode::Classic
                ? __('PHP procesy webu dokončí rozdělané požadavky a nahradí je nové, OPcache webu se vyprázdní. Bez výpadku a bez vlivu na ostatní weby.')
                : __('Nový proces naběhne vedle starého a převezme nové požadavky, až když odpovídá; starý doběhne. Bez výpadku.'))
            ->form([Toggle::make('workers')->label(__('Restartovat i workery (fronty, Horizon, Reverb…)'))->default(true)])
            ->modalSubmitActionLabel(__('Restartovat'))
            // The app process and workers may take a while to stop: the queue worker waits, not the modal.
            ->action(fn (Site $record, array $data) => self::attempt(__('Restart selhal'), fn () => app(OperateSite::class)->restart($record, (bool) ($data['workers'] ?? false))));
    }

    public static function disable(): Action
    {
        return Action::make('disable')->busyWhile('site.disable')
            ->label(__('Vypnout web'))
            ->icon('outline:power')
            ->color('danger')
            ->visible(fn (Site $record) => $record->isOperational() && $record->enabled)
            ->requiresConfirmation()
            ->modalHeading(fn (Site $record) => "Vypnout {$record->domain}?")
            ->modalDescription(__('Návštěvníci uvidí stránku „Web je dočasně vypnutý“ (HTTP 503). Zastaví se proces aplikace, workery i naplánované úlohy a po restartu serveru se samy nespustí. Soubory, databáze ani nastavení se nemění.'))
            ->modalSubmitActionLabel(__('Vypnout'))
            // Stopping the app and its workers waits for them: the queue worker does, not the modal.
            ->action(fn (Site $record) => self::attempt(__('Vypnutí selhalo'), fn () => app(OperateSite::class)->disable($record)));
    }

    public static function enable(): Action
    {
        return Action::make('enable')->busyWhile('site.enable')
            ->label(__('Zapnout web'))
            ->icon('outline:play')
            ->color('success')
            ->visible(fn (Site $record) => $record->isOperational() && ! $record->enabled)
            ->action(fn (Site $record) => self::attempt(__('Zapnutí selhalo'), fn () => app(OperateSite::class)->enable($record)));
    }

    public static function switchMode(): Action
    {
        return Action::make('switchMode')->busyWhile('site.switch_mode')
            ->label(__('Změnit režim'))
            ->icon('outline:arrows-right-left')
            ->visible(fn (Site $record) => $record->isOperational())
            ->modalHeading(fn (Site $record) => __('Změnit režim webu :domain', ['domain' => $record->domain]))
            ->modalDescription(__('Nový backend se připraví vedle starého a proxy se přepne, až bude hotový. Když něco selže, web běží dál jako dosud.'))
            ->form(fn (Site $record) => SiteFields::runtime($record->mode->value))
            ->modalWidth('2xl')
            ->action(fn (Site $record, array $data) => app(ChangeRuntime::class)->queueSwitchMode($record, $data));
    }

    public static function setVersion(): Action
    {
        return Action::make('setVersion')->busyWhile('site.set_version')
            ->label(__('Změnit verzi'))
            ->icon('outline:adjustments-horizontal')
            ->visible(fn (Site $record) => $record->isOperational() && $record->mode !== SiteMode::Worker)
            ->modalHeading(fn (Site $record) => __('Změnit verzi pro :domain', ['domain' => $record->domain]))
            ->modalDescription(fn (Site $record) => match ($record->mode) {
                SiteMode::Classic => __('Nový FPM pool naběhne vedle starého a web se na něj přepne. Bez výpadku.'),
                SiteMode::Python => __('Virtualenv se staví pro konkrétní verzi Pythonu, takže nová verze platí od příštího deploye. Do té doby web běží beze změny.'),
                default => __('Proces se restartuje s novou verzí (krátký výpadek).'),
            })
            ->form(fn (Site $record) => [
                Select::make('version')->rules([Options::rule()])->live()
                    ->helperText(fn ($get = null) => $get === null ? null : RuntimeLifecycle::warning(match ($record->mode) {
                        SiteMode::Classic => 'php',
                        SiteMode::Python => 'python',
                        default => 'node',
                    }, $get('version')))
                    ->label(match ($record->mode) {
                        SiteMode::Classic => __('Verze PHP'),
                        SiteMode::Python => __('Verze Pythonu'),
                        default => __('Verze Node'),
                    })
                    ->options(collect(match ($record->mode) {
                        SiteMode::Classic => Limits::filterPhp(Limits::forCurrentUser(), app(SystemInfo::class)->phpVersionOptions()),
                        SiteMode::Python => app(SystemInfo::class)->pythonVersionOptions(),
                        default => app(SystemInfo::class)->nodeVersionOptions(),
                    })
                        ->except(match ($record->mode) {
                            SiteMode::Classic => $record->php_version,
                            SiteMode::Python => $record->python_version,
                            default => $record->node_version,
                        })
                        ->all())
                    ->required(),
            ])
            ->action(fn (Site $record, array $data) => app(ChangeRuntime::class)->queueSetVersion($record, (string) $data['version']));
    }

    public static function pythonApp(): Action
    {
        return Action::make('pythonApp')
            ->label(__('Aplikace Pythonu'))
            ->icon('outline:command-line')
            ->visible(fn (Site $record) => $record->isOperational() && $record->mode === SiteMode::Python && $record->framework->loadsPythonApp())
            ->modalHeading(fn (Site $record) => __('Aplikace Pythonu: :domain', ['domain' => $record->domain]))
            ->modalDescription(__('Po uložení se aplikace restartuje s novým modulem.'))
            ->fillFormUsing(fn (Site $record) => ['python_app' => $record->python_app])
            ->form([SiteFields::pythonApp()])
            ->action(fn (Site $record, array $data) => self::attempt(__('Změna se nepovedla'), function () use ($record, $data) {
                $out = app(AgentClient::class)->call('site.python_app', ['domain' => $record->domain, 'app' => (string) ($data['python_app'] ?? '')]);
                $record->update(['python_app' => ($data['python_app'] ?? '') ?: null]);
                Toast::success("{$record->domain}: ".$out['app']);
            }));
    }

    public static function checkHealth(): Action
    {
        return Action::make('checkHealth')
            ->label(__('Ověřit odezvu'))
            ->icon('outline:heart')
            ->visible(fn (Site $record) => $record->isOperational() && ! $record->standsBy())
            ->action(function (Site $record) {
                app(CheckSiteHealth::class)->handle($record);
                $record->health_ok
                    ? Toast::success(__(':domain odpovídá', ['domain' => $record->domain]), "HTTP {$record->health_status}")
                    : Toast::error(__(':domain neodpovídá', ['domain' => $record->domain]), (string) $record->health_error);
            });
    }

    public static function createDatabase(): Action
    {
        return Action::make('createDatabase')
            ->label(__('Nová databáze'))
            ->icon('outline:circle-stack')
            ->visible(fn (Site $record) => $record->isOperational() && app(SystemInfo::class)->dbEngines() !== [])
            ->modalDescription(__('Údaje (host, jméno, heslo) zapíše server rovnou do .env webu; heslo se nikde nezobrazuje.'))
            ->form(fn (Site $record) => [
                Select::make('engine')->rules([Options::rule()])->label(__('Engine'))->required()
                    ->options(collect(app(SystemInfo::class)->dbEngines())->mapWithKeys(fn ($e) => [$e->value => $e->getLabel()])->all())
                    ->default(app(SystemInfo::class)->dbEngines()[0]->value ?? null)->live(),
                TextInput::make('name')->label(__('Název (i uživatel)'))->required()->maxLength(32)
                    ->default(substr(preg_replace('/[^a-z0-9]+/', '_', $record->domain), 0, 32))
                    ->rules(['max:32', 'regex:/^[a-z][a-z0-9_]{0,31}$/'])
                    ->validationMessages(['regex' => __('Malá písmena, číslice a podtržítko, začíná písmenem.')]),
                Toggle::make('dedicated')->default(true)
                    ->label(__('Na vyhrazeném serveru webu'))
                    ->helperText(__('Web má vlastní databázový server: jiné weby se k němu nedostanou.'))
                    ->visible(fn ($get) => DatabaseResource::siteInstance($record->id, $get('engine')) !== null),
            ])
            ->action(fn (Site $record, array $data) => self::attempt(__('Databázi se nepodařilo vytvořit'), function () use ($record, $data) {
                $instance = ($data['dedicated'] ?? false) ? DatabaseResource::siteInstance($record->id, $data['engine'])['id'] ?? null : null;
                $name = app(ManageDatabases::class)->create($data['engine'], $data['name'], $record, $instance)['database']->name;
                Toast::success(__('Databáze :name vytvořena', ['name' => $name]), __('Údaje jsou v .env webu.'));
            }));
    }

    public static function ssh(): Action
    {
        return Action::make('ssh')
            ->label('SSH / SFTP')
            ->icon('outline:command-line')
            ->visible(fn (Site $record) => $record->isOperational())
            ->modalHeading(fn (Site $record) => "SSH / SFTP pro {$record->domain}")
            ->modalDescription(fn (Site $record) => __('Přihlášení jako :system_user (port ', ['system_user' => $record->system_user]).config('panel.ssh_port').__('), jen v rámci tohoto webu. Přesměrování portů je zakázané, opakovaně chybná přihlášení zablokuje fail2ban.'))
            ->modalWidth('2xl')
            ->fillFormUsing(fn (Site $record) => ['access' => $record->ssh_access->value, 'keys' => (string) $record->ssh_keys, 'password_mode' => 'keep'])
            ->form(fn (Site $record) => [
                Radio::make('access')->label(__('Přístup'))->options(SshAccess::class)->segmented()->required()->live(),
                Radio::make('password_mode')->rules([Options::rule()])
                    ->label(__('Heslo'))
                    ->options($record->ssh_password
                        ? ['keep' => __('Ponechat současné'), 'generate' => __('Vygenerovat nové'), 'set' => __('Zadat vlastní'), 'remove' => __('Zrušit (jen klíče)')]
                        : ['keep' => __('Bez hesla (jen klíče)'), 'generate' => __('Vygenerovat heslo'), 'set' => __('Zadat vlastní')])
                    ->descriptions(['generate' => __('Ukáže se jednou po uložení, panel hesla neukládá.')])
                    ->required()
                    ->live()
                    ->hiddenWhen('access', SshAccess::Off->value),
                TextInput::make('password')
                    ->label(__('Nové heslo'))
                    ->password()
                    ->revealable()
                    ->minLength(12)
                    ->maxLength(128)
                    ->rules(['min:12', 'max:128', 'regex:/^[\x20-\x39\x3b-\x7e]+$/'])
                    ->validationMessages(['regex' => __('Jen tisknutelné ASCII znaky bez dvojtečky.')])
                    ->helperText(__('Alespoň 12 znaků.'))
                    ->visible(fn ($get) => $get('password_mode') === 'set' && $get('access') !== SshAccess::Off->value)
                    ->requiredIf('password_mode', 'set'),
                Textarea::make('keys')
                    ->label(__('Veřejné klíče'))
                    ->rows(4)
                    ->placeholder(__('ssh-ed25519 AAAA… jmeno@pocitac'))
                    ->helperText(__('Jeden na řádek. Klíč je bezpečnější než heslo.'))
                    ->hiddenWhen('access', SshAccess::Off->value)
                    ->required(fn ($get) => ! in_array($get('password_mode') ?? 'keep', ['generate', 'set'], true)
                        && ! ($record->ssh_password && ($get('password_mode') ?? 'keep') === 'keep'))
                    ->rules([function (string $attribute, mixed $value, Closure $fail) {
                        if (trim((string) $value) !== '' && ManageSsh::parseKeys((string) $value) === []) {
                            $fail(__('Nenašel jsem žádný platný klíč.'));
                        }
                    }])
                    ->validationMessages(['required' => __('Zadejte veřejný klíč, nebo nastavte heslo.')]),            ])
            ->action(function (Site $record, array $data) {
                self::attempt(__('Nastavení SSH selhalo'), function () use ($record, $data) {
                    $generated = app(ManageSsh::class)->handle($record, $data['access'], (string) ($data['keys'] ?? ''), (string) ($data['password_mode'] ?? 'keep'), $data['password'] ?? null);
                    $login = 'sftp -P '.config('panel.ssh_port').' '.$record->sshTarget();
                    $generated !== null
                        ? Toast::secret("SSH pro {$record->domain}: {$record->ssh_access->getLabel()}", __(':login
Heslo (zobrazí se jen teď): :generated', ['login' => $login, 'generated' => $generated]))
                        : Toast::success("SSH pro {$record->domain}: {$record->ssh_access->getLabel()}", $record->ssh_access === SshAccess::Off ? null : $login);
                });
            });
    }

    public static function tls(): Action
    {
        return Action::make('tls')->busyWhile('site.tls')
            ->label(__('HTTPS / certifikát'))
            ->icon('outline:lock-closed')
            ->visible(fn (Site $record) => $record->isOperational())
            ->modalHeading(fn (Site $record) => "HTTPS pro {$record->domain}")
            ->modalWidth('2xl')
            ->fillFormUsing(fn (Site $record) => ['mode' => $record->tls_mode ?? 'auto'])
            ->form(fn (Site $record) => [
                Radio::make('mode')->rules([Options::rule()])
                    ->label(__('Odkud je certifikát'))
                    ->options(Lang::values(ManageTls::MODES))
                    ->descriptions([
                        'auto' => __('Veřejná doména mířící na server. Vydává a obnovuje se sám, zdarma.'),
                        'internal' => __('Domény ve vnitřní síti a testy. Vydá ho server; počítače jednou nainstalují kořenový certifikát (SSL → Kořenový certifikát).'),
                        'custom' => __('Firemní CA nebo zakoupený certifikát. Obnovu hlídáte sami (panel upozorní 14 dní předem).'),
                    ])
                    ->required()
                    ->live(),
                // Switching to a public certificate: it is issued only for names pointing here.
                ...DnsGate::fields(fn (DnsPrerequisites $dns, callable $get) => $get('mode') === 'auto' && ($record->tls_mode ?? 'auto') !== 'auto'
                    ? $dns->pointHere([$record->domain, ...($record->edge_settings['aliases'] ?? []), ...($record->edge_settings['redirect_hosts'] ?? [])], $record)
                    : []),
                Textarea::make('cert')
                    ->label(__('Certifikát (PEM, včetně mezilehlých)'))
                    ->placeholder('-----BEGIN CERTIFICATE-----')
                    ->rows(6)
                    ->visibleWhen('mode', 'custom')
                    ->requiredIf('mode', 'custom'),
                Textarea::make('key')
                    ->label(__('Privátní klíč (PEM, bez hesla)'))
                    ->placeholder('-----BEGIN PRIVATE KEY-----')
                    ->rows(5)
                    ->visibleWhen('mode', 'custom')
                    ->requiredIf('mode', 'custom'),
            ])
            // The edge reloads (and the certificate may be issued): in the background.
            ->action(fn (Site $record, array $data) => self::background($record, 'site.tls', __('HTTPS :domain', ['domain' => $record->domain]),
                'tls', [$record, (string) $data['mode'], $data['cert'] ?? null, $data['key'] ?? null]));
    }

    /** The choice of a command of one's own among the workers to add. */
    private const CUSTOM_WORKER = 'custom';

    public static function addWorker(): Action
    {
        $custom = fn (Site $record) => app(RunSiteCommands::class)->mayRunCustom($record);

        return Action::make('addWorker')->busyWhile('worker.create')
            ->label(__('Přidat worker'))
            ->icon('outline:cpu-chip')
            ->visible(fn (Site $record) => $record->isOperational()
                && (self::siteWorkerOptions($record) !== [] || $custom($record)))
            ->modalDescription(__('Worker běží jako systemd služba pod uživatelem webu se sandboxem a po pádu se sám restartuje. Před prvním deployem se jen zaregistruje.'))
            ->form(fn (Site $record) => [
                Select::make('worker')->rules([Options::rule()])
                    ->label(__('Typ'))
                    ->options(self::siteWorkerOptions($record) + ($custom($record) ? [self::CUSTOM_WORKER => __('Vlastní příkaz')] : []))
                    ->live()
                    ->required(),
                TextInput::make('app')
                    ->label(__('Aplikace Celery (-A)'))
                    ->placeholder($record->framework === Framework::Django ? __('balíček projektu (z Django projektu)') : 'tasks:celery')
                    ->helperText(__('Modul nebo modul:objekt s instancí Celery, např. tasks, myapp.celery nebo tasks:celery. Platí pro všechny Celery workery webu. U Djanga lze nechat prázdné: použije se balíček projektu (jeho celery.py).'))
                    ->rules(['nullable', 'max:120', 'regex:/^[A-Za-z_][A-Za-z0-9_]*(\\.[A-Za-z_][A-Za-z0-9_]*){0,5}(:[A-Za-z_][A-Za-z0-9_]*)?$/'])
                    ->visible(fn ($get) => in_array($get('worker'), ManageWorkers::CELERY, true))
                    ->required($record->framework !== Framework::Django), // Django: its project package
                TextInput::make('name')->label(__('Název'))->placeholder('mqtt')
                    ->helperText(__('Malá písmena a číslice, začíná písmenem.'))
                    ->visible(fn ($get) => $get('worker') === self::CUSTOM_WORKER)->requiredIf('worker', self::CUSTOM_WORKER)
                    ->rules(['nullable', 'regex:'.ManageWorkers::NAME_RULE]),
                ...self::workerFields(fn ($get) => (string) $get('worker')),
            ])
            // A unit started (and the edge reloaded): in the background.
            ->action(function (Site $record, array $data): void {
                $worker = (string) $data['worker'];
                if ($worker === self::CUSTOM_WORKER) {
                    abort_unless(app(RunSiteCommands::class)->mayRunCustom($record), 403);
                    $worker = ManageWorkers::CUSTOM.$data['name'];
                }
                self::background($record, 'worker.create', __('Přidání workeru :worker', ['worker' => Service::workerName($worker)]),
                    'addWorker', [$record, $worker, $data['app'] ?? null, ManageWorkers::options($worker, $data)]);
            });
    }

    /** @return array<string, string> the panel's own workers the site can run */
    private static function siteWorkerOptions(Site $site): array
    {
        return $site->mode === SiteMode::Node ? [] : self::workerOptions($site->framework->value);
    }

    /**
     * What a worker can be set to, each field where it means something.
     *
     * @param  Closure  $worker  the worker the form is for, from its $get
     * @return list<Field>
     */
    public static function workerFields(Closure $worker): array
    {
        $custom = fn ($get) => str_starts_with($worker($get), self::CUSTOM_WORKER);
        $tunable = fn ($get) => in_array($worker($get), ManageWorkers::TUNABLE, true);

        return [
            TextInput::make('command')->label(__('Příkaz'))->placeholder('php artisan mqtt:listen')
                ->helperText(__('Běží v adresáři nasazené verze pod uživatelem webu, trvale: když skončí, spustí se znovu. Spojení zvenku nepřijímá.'))
                ->visible($custom)->required()
                ->rules(['max:1000', 'not_regex:/[\\x00-\\x1f\\x7f]/']),
            TextInput::make('queues')->label(fn ($get) => $worker($get) === 'messenger' ? __('Transporty') : __('Fronty'))
                ->placeholder(fn ($get) => $worker($get) === 'messenger' ? 'async' : 'high, default')
                ->helperText(__('Oddělené čárkou, dřívější mají přednost. Prázdné = výchozí.'))
                ->visible($tunable)
                ->rules(['nullable', 'max:1000', function (string $a, mixed $v, Closure $fail): void {
                    $queues = preg_split('/[\s,]+/', (string) $v, -1, PREG_SPLIT_NO_EMPTY) ?: [];
                    if (count($queues) > 20 || array_filter($queues, fn (string $q) => ! preg_match(ManageWorkers::QUEUE_RULE, $q)) !== []) {
                        $fail(__('Nejvýš 20 názvů z písmen, číslic a znaků . _ : -'));
                    }
                }]),
            TextInput::make('processes')->label(__('Počet procesů'))->integer()
                ->placeholder(fn ($get) => $worker($get) === 'celery' ? __('podle CPU') : '1')
                ->helperText(fn ($get) => $worker($get) === 'celery' ? null : __('Každý proces se počítá do limitu workerů v balíčku.'))
                ->visible(fn ($get) => $custom($get) || $tunable($get))
                ->rules(['nullable', 'integer', 'between:1,'.ManageWorkers::MAX_PROCESSES]),
            TextInput::make('memory_mb')->label(__('Paměť (MB)'))->integer()
                ->placeholder(fn ($get) => $worker($get) === 'celery' ? __('bez limitu') : '256')
                ->helperText(__('Po překročení se proces po dokončené úloze spustí znovu.'))
                ->visible($tunable)->rules(['nullable', 'integer', 'between:32,8192']),
            TextInput::make('timeout')->integer()
                ->label(fn ($get) => $worker($get) === 'messenger' ? __('Obnovit proces po (s)') : __('Nejdelší běh úlohy (s)'))
                ->placeholder(fn ($get) => ['queue' => '60', 'messenger' => '3600'][$worker($get)] ?? __('bez limitu'))
                ->helperText(fn ($get) => $worker($get) === 'queue' ? __('Musí být kratší než retry_after v config/queue.php, jinak se úloha zpracuje dvakrát.') : null)
                ->visible($tunable)->rules(['nullable', 'integer', 'between:5,86400']),
            TextInput::make('stop_timeout')->label(__('Čas na dokončení (s)'))->integer()->placeholder('30')
                ->helperText(__('Kolik má příkaz po signálu SIGTERM na dokončení práce. Při deployi skončí starý dřív, než začne nový.'))
                ->visible($custom)->rules(['nullable', 'integer', 'between:1,'.ManageWorkers::MAX_STOP]),
        ];
    }

    /** What the app still needs for Inertia SSR, in Czech. */
    public static function ssrHint(string $hint): string
    {
        [$file] = explode(':', $hint, 2);

        return match (true) {
            str_starts_with($hint, 'config/inertia.php') => __(':file: ssr.url nastavte na env(\'INERTIA_SSR_URL\', \'http://127.0.0.1:13714\').', ['file' => $file]),
            str_contains($hint, 'no SSR entry') => __('Chybí resources/js/ssr.ts (vstup SSR serveru Inertia).'),
            default => __(':file: v createServer předejte port Number(process.env.INERTIA_SSR_PORT) || 13714.', ['file' => $file]),
        };
    }

    public static function delete(): Action
    {
        return Action::make('delete')->busyWhile(fn (?Site $record) => $record !== null && RunningTasks::has('site-delete:'.$record->id))
            ->label(__('Smazat web'))
            ->icon('outline:trash')
            ->color('danger')
            ->modalHeading(fn (Site $record) => "Smazat web {$record->domain}?")
            ->modalDescription(fn (Site $record) => $record->runsElsewhere()
                ? __('Web je mimo zrcadlo a jeho soubory i databáze jsou jen na serveru :node. Tady zmizí jen jeho záznam. Smažte ho, jen když se ten server už nevrátí; jinak ho smažte až tam.', ['node' => app(ManageMirror::class)->nodeName($record->mirror_node)])
                : __('Odebere procesy, konfiguraci proxy a systémového uživatele. Soubory se přesunou do koše na serveru (/srv/sites/.trash), databáze zůstanou.'))
            ->modalIcon('outline:trash', 'danger')
            ->form(fn (Site $record) => [
                TextInput::make('confirm')
                    ->label(__('Pro potvrzení napište doménu'))
                    ->placeholder($record->domain)
                    ->required()
                    ->rules(['in:'.$record->domain])
                    ->validationMessages(['in' => __('Doména nesouhlasí.')]),
            ])
            ->modalSubmitActionLabel(__('Smazat web'))
            // Dozens of units, the user and the files: in the background, the list meanwhile.
            ->action(fn (Site $record) => AgentTasks::queue('site.delete', [
                'title' => __('Mazání webu :domain', ['domain' => $record->domain]),
                'done' => __('Web :domain smazán', ['domain' => $record->domain]),
            ], DeleteSite::class, 'handle', [$record], key: 'site-delete:'.$record->id))
            ->successRedirect(fn () => SiteResource::url('index'));
    }

    public static function phpSettings(): Action
    {
        $f = ManagePhpSettings::FIELDS;
        // Form keys cannot hold a dot (it would nest the state): date.timezone -> date__timezone.
        $k = fn (string $key) => str_replace('.', '__', $key);
        $size = fn (string $key) => TextInput::make($k($key))->label(__($f[$key][0]))->placeholder(__('výchozí ').__($f[$key][1]))
            ->rules(['nullable', 'regex:/^(-1|[0-9]{1,6}[KMGkmg]?)$/'])
            ->validationMessages(['regex' => __('Velikost jako 256M nebo 1G.')]);
        $int = fn (string $key, int $min, int $max) => TextInput::make($k($key))->label(__($f[$key][0]))->placeholder(__('výchozí ').__($f[$key][1]))
            ->integer()->rules(['nullable', 'integer', "between:{$min},{$max}"]);
        $choice = fn (string $key, array $options) => Select::make($k($key))->label(__($f[$key][0]))->options($options)
            ->placeholder(__('výchozí (').($options[$f[$key][1]] ?? $f[$key][1]).')')->rules([Options::rule()]);
        $onOff = ['on' => __('zapnuto'), 'off' => __('vypnuto')];

        return Action::make('phpSettings')->busyWhile('site.php')
            ->label(__('PHP nastavení'))
            ->icon('outline:adjustments-horizontal')
            ->visible(fn (Site $record) => $record->isOperational() && ! $record->mode->isApp())
            ->modalHeading(fn (Site $record) => __('PHP nastavení: :domain', ['domain' => $record->domain]))
            ->modalDescription(fn (Site $record) => $record->mode === SiteMode::Worker
                ? __('Hodnoty php.ini pro FrankenPHP tohoto webu. Po uložení se aplikace restartuje.')
                : __('Hodnoty php.ini pro PHP-FPM pool tohoto webu (PHP :version). Po uložení se PHP plynule znovu načte. Prázdné pole = výchozí hodnota.', ['version' => $record->php_version]))
            ->modalWidth('3xl')
            ->fillFormUsing(fn (Site $record) => collect($record->php_settings ?? [])->mapWithKeys(fn ($v, $key) => [str_replace('.', '__', $key) => $v])->all())
            ->form(fn (Site $record) => [
                Grid::make()->columns(['default' => 1, 'md' => 2])->schema(array_values(array_filter([
                    $size('memory_limit'),
                    $size('upload_max_filesize'),
                    $size('post_max_size'),
                    $int('max_execution_time', 0, 3600),
                    $int('max_input_time', -1, 3600),
                    $int('max_input_vars', 100, 100000),
                    $int('session.gc_maxlifetime', 60, 2592000),
                    Select::make('date__timezone')->label($f['date.timezone'][0])->searchable()
                        ->options(array_combine(timezone_identifiers_list(), timezone_identifiers_list()))
                        ->placeholder(__('výchozí (').config('app.timezone', 'UTC').')')->rules([Options::rule()]),
                    $choice('display_errors', $onOff)->helperText(__('Na produkci nechte vypnuté: chyby jsou v logu webu.')),
                    $choice('error_reporting', ['production' => __('produkční (bez deprecated)'), 'all' => __('vše (E_ALL)'), 'errors' => __('jen fatální chyby')]),
                    $choice('allow_url_fopen', $onOff),
                    $choice('short_open_tag', $onOff),
                    $record->mode === SiteMode::Worker ? $int('worker_threads', 1, 64)->helperText(__('Víc workerů = víc souběžných požadavků i víc paměti.')) : null,
                    $record->mode === SiteMode::Worker ? $int('max_requests', 0, 100000)->helperText(__('Chrání před únikem paměti; 0 = nikdy.')) : null,
                ]))),
            ])
            ->modalSubmitActionLabel(__('Uložit'))
            // The pool or the app unit restarts: in the background.
            ->action(fn (Site $record, array $data) => self::background($record, 'site.php', __('PHP nastavení :domain', ['domain' => $record->domain]),
                'phpSettings', [$record, collect($data)->mapWithKeys(fn ($v, $key) => [str_replace('__', '.', $key) => $v])->all()]));
    }

    public static function edge(): Action
    {
        $domainRule = function (string $attribute, mixed $value, Closure $fail) {
            foreach ((array) $value as $d) {
                if (! Domains::isValid(Domains::normalize((string) $d))) {
                    $fail("{$d} není platná doména.");
                }
            }
        };

        return Action::make('edge')
            ->label(__('Domény a přístup'))
            ->icon('outline:globe-europe-africa')
            ->visible(fn (Site $record) => $record->isOperational())
            ->modalHeading(fn (Site $record) => __('Domény a přístup: :domain', ['domain' => $record->domain]))
            ->modalDescription(__('Zpracuje proxy před aplikací: další domény (každá dostane certifikát), přesměrování, ochranu heslem nebo IP adresou a hlavičky odpovědí.'))
            ->modalWidth('4xl')
            ->fillFormUsing(fn (Site $record) => ManageEdge::formData($record))
            ->form(fn (Site $record) => [
                Tabs::make()->schema([
                    Tab::make('domains')->label(__('Domény'))->icon('outline:globe-alt')->schema([
                        Tags::make('aliases')->label(__('Další domény webu'))
                            ->helperText(__('Web odpovídá i na nich (stejný obsah). Musí mířit na tento server.'))
                            ->rules([$domainRule])->live(),
                        Tags::make('redirect_hosts')->label(__('Domény přesměrované na ').$record->domain)
                            ->helperText(__('Např. www.').$record->domain.__(' nebo stará doména. Přesměrují trvale (308) i s cestou.'))
                            ->suggestions(str_starts_with($record->domain, 'www.') ? [substr($record->domain, 4)] : ['www.'.$record->domain])
                            ->rules([$domainRule])->live(),
                        // Only domains added now: each gets a certificate once it points here.
                        ...DnsGate::fields(fn (DnsPrerequisites $dns, callable $get) => $dns->pointHere(array_values(array_diff(
                            [...(array) $get('aliases'), ...(array) $get('redirect_hosts')],
                            [...($record->edge_settings['aliases'] ?? []), ...($record->edge_settings['redirect_hosts'] ?? [])],
                        )), $record)),
                    ]),
                    Tab::make('redirects')->label(__('Přesměrování'))->icon('outline:arrow-uturn-right')->schema([
                        Repeater::make('redirects')->label(__('Pravidla přesměrování'))->table()->addButtonLabel(__('Přidat přesměrování'))->schema([
                            TextInput::make('from')->label(__('Z cesty'))->placeholder(__('/stara-stranka nebo /blog/*'))->required()
                                ->rules(['regex:~^/[A-Za-z0-9._\~!$&\'()+,;=:@%/-]{0,200}(/\*)?$~'])
                                ->validationMessages(['regex' => __('Cesta začíná lomítkem; /blog/* přesměruje celou sekci.')]),
                            TextInput::make('to')->label(__('Na'))->placeholder(__('/nova-stranka nebo https://…'))->required()
                                ->rules(['regex:~^(/[^\s"{}\\\\]{0,300}|https://[A-Za-z0-9.-]+(:[0-9]{1,5})?(/[^\s"{}\\\\]{0,300})?)$~'])
                                ->validationMessages(['regex' => 'Cesta na tomto webu nebo adresa https://…']),
                            Select::make('code')->label(__('Typ'))->options([301 => __('301 trvalé'), 302 => __('302 dočasné'), 308 => __('308 trvalé (zachová metodu)'), 307 => __('307 dočasné (zachová metodu)')])
                                ->default(301)->required()->rules([Options::rule()]),
                        ]),
                    ]),
                    Tab::make('protection')->label(__('Ochrana'))->icon('outline:lock-closed')->schema([
                        Radio::make('auth_mode')->label(__('Heslo'))->options(['off' => __('Bez hesla'), 'site' => __('Celý web'), 'path' => __('Jen část webu')])
                            ->segmented()->default('off')->live()->required()->rules([Options::rule()]),
                        Grid::make()->columns(['default' => 1, 'md' => 3])->schema([
                            TextInput::make('auth_path')->label(__('Cesta'))->placeholder('/admin')->visibleWhen('auth_mode', 'path')->requiredIf('auth_mode', 'path')
                                ->rules(['nullable', 'regex:~^/[A-Za-z0-9._\-/]{0,200}$~']),
                            TextInput::make('auth_user')->label(__('Uživatel'))->hiddenWhen('auth_mode', 'off')->requiredIf('auth_mode', ['site', 'path'])
                                ->rules(['nullable', 'regex:/^[A-Za-z0-9._-]{1,32}$/']),
                            TextInput::make('auth_password')->label(__('Heslo'))->password()->revealable()->hiddenWhen('auth_mode', 'off')
                                ->rules(['nullable', 'min:8', 'max:128'])
                                ->helperText(fn () => ($record->edge_settings['auth_user'] ?? null) ? __('Prázdné = ponechat současné.') : null),
                        ]),
                        Textarea::make('allow_ips')->label(__('Povolené IP adresy'))->rows(3)->placeholder("203.0.113.7\n10.8.0.0/24")
                            ->helperText(__('Prázdné = kdokoli. Ostatní dostanou 403. Jedna adresa nebo síť na řádek.'))
                            ->rules([function (string $attribute, mixed $value, Closure $fail) {
                                foreach (ManageDatabaseServers::parseAllow((string) $value) as $ip) {
                                    if (! ManageDatabaseServers::validAddress($ip)) {
                                        $fail(__(':ip není IP adresa ani síť.', ['ip' => $ip]));
                                    }
                                }
                            }]),
                        TextInput::make('allow_path')->label(__('Platí pro cestu'))->placeholder(__('/ = celý web'))->default('/')
                            ->rules(['nullable', 'regex:~^/[A-Za-z0-9._\-/]{0,200}$~']),
                    ]),
                    Tab::make('headers')->label(__('Hlavičky'))->icon('outline:shield-check')->schema([
                        Toggle::make('hsts')->label(__('HSTS (prohlížeč pak web otevírá jen přes HTTPS, rok)')),
                        Toggle::make('security_headers')->label(__('Bezpečnostní hlavičky (nosniff, SAMEORIGIN, Referrer-Policy, Permissions-Policy)')),
                        Repeater::make('headers')->label(__('Vlastní hlavičky'))->table()->addButtonLabel(__('Přidat hlavičku'))->schema([
                            TextInput::make('name')->label(__('Název'))->placeholder(__('X-Robots-Tag'))->required()->rules(['regex:/^[A-Za-z0-9-]{1,64}$/']),
                            TextInput::make('value')->label(__('Hodnota'))->placeholder('noindex')->required()
                                ->rules(['regex:/^[ !#-\[\]-z|~]{1,500}$/'])->validationMessages(['regex' => __('Bez uvozovek, zpětných lomítek a složených závorek.')]),
                        ]),
                    ]),
                ]),
            ])
            ->modalSubmitActionLabel(__('Uložit'))
            ->action(fn (Site $record, array $data) => self::attempt(__('Nastavení se nepodařilo uložit'), function () use ($record, $data) {
                app(ManageEdge::class)->set($record, $data);
                Toast::success(__('Domény a přístup uloženy'), __('Nové domény dostanou certifikát během chvíle.'));
            }));
    }

    /**
     * Compression of the site's answers: the edge's level on the fly and, for
     * a classic site, .br / .gz copies of its static files made at deploy.
     * Saved with the rest of the edge settings (ManageEdge).
     */
    public static function compression(): Action
    {
        return Action::make('compression')
            ->label(__('Komprese'))
            ->icon('outline:arrows-pointing-in')
            ->visible(fn (Site $record) => $record->isOperational())
            ->modalHeading(fn (Site $record) => __('Komprese: :domain', ['domain' => $record->domain]))
            ->modalDescription(__('Proxy před aplikací komprimuje text (HTML, CSS, JS, JSON, SVG) za běhu formátem zstd nebo gzip podle toho, co prohlížeč umí. Brotli posílá z hotových souborů .br, které předkomprese vytvoří.'))
            ->modalWidth('2xl')
            ->fillFormUsing(fn (Site $record) => array_intersect_key(ManageEdge::formData($record), array_flip(['compression', 'precompress'])))
            ->form(fn (Site $record) => [
                Radio::make('compression')->label(__('Komprese za běhu'))->required()->default('default')->rules([Options::rule()])
                    ->options([
                        'default' => __('Výchozí (zstd + gzip)'),
                        'fast' => __('Rychlá (méně zátěže CPU)'),
                        'strong' => __('Silnější (menší přenos, víc CPU)'),
                        'off' => __('Vypnutá'),
                    ])
                    ->descriptions([
                        'default' => __('Vhodná pro většinu webů.'),
                        'fast' => __('Pro vytížený server s velkými odpověďmi API.'),
                        'strong' => __('Pro pomalé linky návštěvníků; odpovědi jsou o pár procent menší.'),
                        'off' => __('Když aplikace komprimuje sama. Předkomprimované soubory se posílají dál.'),
                    ]),
                Toggle::make('precompress')->label(__('Předkomprimovat statické soubory při deployi (.br a .gz)'))
                    ->visible($record->mode === SiteMode::Classic)
                    ->helperText(__('Textové soubory ve public/ nad 1 kB dostanou kopii Brotli (nejvyšší úroveň) a gzip. Kopie, které už udělal build, zůstanou. Po úpravě souborů přes SFTP spusťte Předkomprimovat znovu, jinak se posílá stará verze.')),
            ])
            ->modalSubmitActionLabel(__('Uložit'))
            ->action(fn (Site $record, array $data) => self::attempt(__('Kompresi se nepodařilo uložit'), function () use ($record, $data) {
                $before = $record->edge_settings ?? [];
                app(ManageEdge::class)->set($record, array_merge(ManageEdge::formData($record), [
                    'compression' => (string) ($data['compression'] ?? 'default'),
                    'precompress' => (bool) ($data['precompress'] ?? false),
                ]));
                $record->refresh();
                Toast::success(__('Komprese uložena'), ManageCompression::describe($record));
                // Turned on: the current release gets its copies now; off: ours go.
                if (($changed = ManageEdge::precompressChanged($record, $before)) !== null) {
                    app(ManageCompression::class)->precompress($record, remove: ! $changed);
                }
            }));
    }

    /** The current release's copies made again (files edited over SFTP since the deploy). */
    public static function precompress(): Action
    {
        return Action::make('precompress')->busyWhile('site.precompress')
            ->label(__('Předkomprimovat znovu'))
            ->icon('outline:arrow-path')
            ->color('gray')
            ->visible(fn (Site $record) => $record->isOperational() && $record->mode === SiteMode::Classic && (bool) ($record->edge_settings['precompress'] ?? false))
            ->action(fn (Site $record) => self::attempt(__('Předkompresi se nepodařilo spustit'), fn () => app(ManageCompression::class)->precompress($record)));
    }

    /** What a visitor gets: the home page and its first stylesheet and script, measured through the proxy. */
    public static function compressionProbe(): Action
    {
        return Action::make('compressionProbe')
            ->label(__('Změřit kompresi'))
            ->icon('outline:scale')
            ->color('gray')
            ->visible(fn (Site $record) => $record->isOperational())
            ->modalHeading(fn (Site $record) => __('Komprese v praxi: :domain', ['domain' => $record->domain]))
            ->modalDescription(__('Úvodní stránka a první styl a skript, které načítá, stažené přes proxy tohoto serveru jednou bez komprese a jednou jako prohlížeč (zstd, br, gzip).'))
            ->modalWidth('3xl')
            ->modalSubmitActionLabel(__('Zavřít'))
            ->infolist(function (Site $record) {
                try {
                    $probes = app(ManageCompression::class)->probe($record);
                } catch (AgentException $e) {
                    return [TextEntry::make('error')->label(__('Chyba'))->state(fn () => $e->getMessage())];
                }
                if ($probes === []) {
                    return [TextEntry::make('none')->hiddenLabel()->state(fn () => __('Nic k měření.'))];
                }

                return [
                    TextEntry::make('setting')->label(__('Nastavení'))->state(fn () => ManageCompression::describe($record)),
                    TextEntry::make('probes')->label(__('Výsledek'))->listWithLineBreaks()->bulleted()
                        ->state(fn () => array_map(ManageCompression::describeProbe(...), $probes)),
                ];
            });
    }

    /**
     * What an application configured by hand needs (WordPress, an installer):
     * SFTP, database, Valkey and outgoing mail, read from the site's env file.
     */
    public static function credentials(): Action
    {
        return Action::make('credentials')
            ->label(__('Přístupové údaje'))
            ->icon('outline:key')
            ->color('gray')
            ->visible(fn (Site $record) => $record->isOperational())
            ->modalHeading(fn (Site $record) => __('Přístupové údaje: :domain', ['domain' => $record->domain]))
            ->modalDescription(__('Pro aplikace, které se nastavují ručně (WordPress, instalátory). Údaje panel čte z .env webu, nikde jinde je neukládá.'))
            ->modalWidth('3xl')
            ->modalSubmitActionLabel(__('Zavřít'))
            ->infolist(function (Site $record) {
                try {
                    $c = app(ControlSite::class)->credentials($record);
                } catch (AgentException $e) {
                    return [TextEntry::make('error')->label(__('Chyba'))->state(fn () => $e->getMessage())];
                }
                $entry = fn (string $key, string $label, ?string $value) => TextEntry::make($key)->label($label)->state(fn () => $value ?? '—')->copyable($value !== null);
                $db = $c['database'] ?? null;
                $sections = [
                    Section::make('sftp')->label('SFTP / SSH')->columns(2)->schema([
                        $entry('sftp_host', 'Server', (string) (config('panel.ssh_host') ?: request()->getHost())),
                        $entry('sftp_port', 'Port', (string) config('panel.ssh_port', 22)),
                        $entry('sftp_user', __('Uživatel'), $record->system_user),
                        $entry('sftp_auth', __('Přihlášení'), $record->ssh_access === SshAccess::Off ? __('vypnuto (Nastavení → Přístup)') : ($record->ssh_password ? __('klíč nebo heslo') : __('jen klíč'))),
                    ]),
                ];
                $sections[] = Section::make('db')->label(__('Databáze'))->columns(2)->schema($db === null
                    ? [TextEntry::make('db_none')->label('')->state(fn () => __('Web zatím nemá databázi v .env (Další → Nová databáze ji vytvoří a zapíše).'))]
                    : array_values(array_filter([
                        $entry('db_host', __('Server (host)'), ($db['host'] ?? '127.0.0.1').(($db['port'] ?? '') !== '' ? ':'.$db['port'] : '')),
                        // PHP reaches the shared MariaDB over its socket; tools over an SSH tunnel use 127.0.0.1:3306.
                        ($db['socket'] ?? '') !== '' ? $entry('db_socket', 'Socket', $db['socket']) : null,
                        $entry('db_name', __('Databáze'), $db['database'] ?? null),
                        $entry('db_user', __('Uživatel'), $db['username'] ?? null),
                        $entry('db_password', __('Heslo'), $db['password'] ?? null),
                    ])));
                if (isset($c['valkey'])) {
                    $sections[] = Section::make('valkey')->label(__('Valkey (Redis)'))->columns(2)->schema(collect($c['valkey'])
                        ->map(fn ($v, $k) => $entry('valkey_'.strtolower($k), $k, (string) $v))->values()->all());
                }
                if (isset($c['mail'])) {
                    $sections[] = Section::make('mail')->label(__('Odchozí pošta (SMTP)'))->columns(2)->schema(collect($c['mail'])
                        ->map(fn ($v, $k) => $entry('mail_'.strtolower($k), $k, (string) $v))->values()->all());
                }

                return $sections;
            });
    }

    /** The site's own web-server rules, with a converter from nginx / .htaccess. */
    public static function webRules(): Action
    {
        return Action::make('webRules')
            ->label(__('Pravidla webserveru'))
            ->icon('outline:code-bracket')
            ->visible(fn (Site $record) => $record->isOperational())
            ->modalHeading(fn (Site $record) => "Pravidla webserveru: {$record->domain}")
            ->modalDescription(__('Vlastní pravidla v syntaxi Caddy (přesměrování, přepisy URL, hlavičky, cache, komprese, limit velikosti požadavku). Platí v pořadí, jak jsou napsaná, za přístupovými pravidly panelu a před aplikací. Před nasazením je zkontroluje server; chybná se nepoužijí.'))
            ->modalWidth('4xl')
            ->fillFormUsing(fn (Site $record) => ['rules' => $record->web_rules ?? '', 'import' => ''])
            ->form([
                CodeEditor::make('rules')->label(__('Pravidla (Caddy)'))->language('caddyfile')->withLineNumbers()->minHeight(260)->maxLength(16384)
                    ->rules(['nullable', 'string', 'max:16384'])
                    ->helperText(__('Např.: header /assets/* Cache-Control "public, max-age=31536000" · redir /stary /novy 301 · encode gzip zstd')),
                Textarea::make('import')->label(__('Převést z nginx nebo .htaccess'))->rows(4)
                    ->placeholder("location ~* \\.(css|js)$ { expires 30d; }\nRewriteRule ^blog/(.*)$ /novinky/$1 [R=301,L]")
                    ->helperText(__('Vložte pravidla a stiskněte Převést: doplní se dolů do pravidel. Co převést nejde, zůstane jako komentář.'))
                    ->hintAction(Action::make('convert')->label(__('Převést'))->icon('outline:arrows-right-left')
                        ->action(function ($get, $set) {
                            $converted = app(RulesConverter::class)->convert((string) $get('import'));
                            $set('rules', trim(trim((string) $get('rules'))."\n".$converted));
                            $set('import', '');
                        })),
            ])
            ->action(fn (Site $record, array $data) => self::attempt(__('Pravidla se nepodařilo uložit'), function () use ($record, $data) {
                app(ManageWebRules::class)->set($record, (string) ($data['rules'] ?? ''));
                Toast::success(filled($data['rules'] ?? null) ? __('Pravidla platí') : __('Pravidla odebrána'));
            }));
    }

    /** The site's own Valkey (Redis-compatible) server. */
    public static function valkey(): Action
    {
        return Action::make('valkey')->busyWhile('valkey.set')
            ->label(__('Valkey / Redis'))
            ->icon('outline:bolt')
            ->visible(fn (Site $record) => $record->isOperational())
            ->modalHeading(fn (Site $record) => "Valkey / Redis pro {$record->domain}")
            ->modalDescription(__('Vlastní server webu (Valkey nebo Redis): běží pod uživatelem webu na 127.0.0.1 a vlastním portu, chráněný heslem, takže ho žádný jiný web nepoužije. Host, port a heslo se zapíšou do .env (REDIS_HOST, REDIS_PORT, REDIS_PASSWORD).'))
            ->fillFormUsing(fn (Site $record) => [
                'enabled' => $record->valkey !== null,
                'server' => $record->valkey['server'] ?? app(ManageKeyValue::class)->default(),
                'maxmemory_mb' => $record->valkey['maxmemory_mb'] ?? 64,
                'policy' => $record->valkey['policy'] ?? 'allkeys-lru',
                'persist' => $record->valkey['persist'] ?? false,
                'use' => $record->valkey['use'] ?? [],
            ])
            // The record from the form's closure: a field's own `fn (Site $record)`
            // is handed an empty model when the dialog opens from the Settings tab.
            ->form(fn (Site $record) => [
                Toggle::make('enabled')->label(__('Zapnout Valkey / Redis pro tento web'))->live()
                    ->helperText(self::dependentsNote($record, 'redis')),
                Radio::make('server')->label(__('Server'))
                    ->options(fn () => Lang::values(array_intersect_key(ManageValkey::SERVERS, app(ManageKeyValue::class)->available())))
                    ->rules(['in:valkey,redis'])
                    ->visible(fn ($get) => $get('enabled') && count(app(ManageKeyValue::class)->available()) > 1)
                    ->helperText(__('Oba mluví stejným protokolem, .env se nemění. Při přepnutí se uložená data smažou (každý zapisuje jiný formát souboru).')),
                TextInput::make('maxmemory_mb')->label(__('Paměť (MB)'))->integer()->minValue(8)->maxValue(65536)
                    ->rules(['integer', 'between:8,65536'])->visibleWhen('enabled', true)->requiredIf('enabled', true),
                Select::make('policy')->label(__('Když se paměť zaplní'))->options(Lang::values(ManageValkey::POLICIES))->rules([Options::rule()])
                    ->visibleWhen('enabled', true)->requiredIf('enabled', true),
                Toggle::make('persist')->label(__('Ukládat data na disk (přežijí restart)'))->visibleWhen('enabled', true)
                    ->helperText(__('Pro fronty a session ano, pro čistou cache není třeba.')),
                CheckboxList::make('use')->label(__('Aplikace v něm má'))
                    ->options(ManageValkey::uses($record))
                    ->visible(fn ($get) => $get('enabled') && ManageValkey::uses($record) !== [])
                    ->helperText(__('Panel nastaví ovladače v .env; nezaškrtnuté vrátí na výchozí (database). Fronty a session nemají být v paměti, která maže klíče: zvolte „nic nemaže“.')),
            ])
            // A unit installed or removed and the .env rewritten: in the background.
            ->action(fn (Site $record, array $data) => self::background($record, 'valkey.set', __('Valkey / Redis :domain', ['domain' => $record->domain]),
                'valkey', [$record, $data]));
    }

    /** Moving a site in: a cPanel backup or an archive of its files. */
    public static function import(): Action
    {
        return Action::make('import')->busyWhile('site.import')
            ->label(__('Importovat web (cPanel, archiv)'))
            ->icon('outline:arrow-down-on-square')
            ->visible(fn (Site $record) => $record->isOperational() && $record->framework->value === 'php')
            ->modalDescription(__('Nahrajte přes SFTP do složky tmp webu zálohu z cPanelu (cpmove-….tar.gz) nebo archiv souborů webu (.tar.gz). Soubory se rozbalí do webu, každý dump databáze do nové databáze webu (MariaDB). WordPress dostane v wp-config.php přístup k nové databázi.'))
            ->form([
                TextInput::make('file')->label(__('Soubor v tmp/'))->placeholder('cpmove-jan.tar.gz')->required()
                    ->rules(['regex:/^[A-Za-z0-9][A-Za-z0-9._-]{0,120}\.(tar\.gz|tgz)$/'])->validationMessages(['regex' => __('Název souboru .tar.gz ve složce tmp webu.')]),
            ])
            ->action(fn (Site $record, array $data) => self::attempt(__('Import se nepodařil'), function () use ($record, $data) {
                app(ImportSite::class)->import($record, $data['file']);
            }));
    }

    /** A staging copy of the site (staging.<domain>), and back to production. */
    public static function staging(): Action
    {
        return Action::make('staging')->busyWhile(['staging.push', 'staging.create'])
            ->label(fn (Site $record) => $record->staging_of ? __('Nasadit staging na produkci') : __('Vytvořit staging'))
            ->icon('outline:beaker')
            ->visible(fn (Site $record) => $record->isOperational() && ($record->staging_of !== null || ! Site::query()->where('staging_of', $record->id)->exists()))
            ->modalHeading(fn (Site $record) => $record->staging_of ? 'Staging '.$record->domain.' → produkce' : 'Staging pro '.$record->domain)
            ->modalDescription(fn (Site $record) => $record->staging_of
                ? __('Nejdřív se zazálohuje produkce (soubory i databáze). Soubory se nasadí jako běžný deploy: když nová verze neodpoví, vrátí se předchozí. Databáze produkce se přepíše databází stagingu.')
                : 'Kopie webu na '.ManageStaging::stagingDomain($record).__(': aktuální verze, sdílené soubory (bez .env) a kopie databází. Pošta stagingu se vždy zachytává v Mailpitu, vyhledávače ho neindexují. Potřebuje DNS záznam pro tu adresu.'))
            ->form(fn (Site $record) => $record->staging_of ? [
                Toggle::make('files')->label(__('Soubory (aktuální verze aplikace)'))->default(true),
                Toggle::make('databases')->label(__('Databáze (přepíše data produkce)'))->default(false),
            ] : [])
            ->action(fn (Site $record, array $data) => self::attempt(__('Staging se nepodařil'), function () use ($record, $data) {
                // Several steps (backup, copy, deploy): the queue worker runs them.
                if ($record->staging_of) {
                    AgentTasks::queue('staging.push', [
                        'title' => __('Staging :domain → produkce', ['domain' => $record->domain]),
                        'done' => __('Staging je na produkci'),
                        'body' => __('Záloha produkce z doby před nasazením je v Zálohách.'),
                    ], ManageStaging::class, 'push', [$record, (bool) ($data['files'] ?? false), (bool) ($data['databases'] ?? false)], $record);
                } else {
                    AgentTasks::queue('staging.create', [
                        'title' => __('Staging pro :domain', ['domain' => $record->domain]),
                        'done' => __('Staging běží na :domain', ['domain' => ManageStaging::stagingDomain($record)]),
                    ], SiteTasks::class, 'createStaging', [$record], $record);
                }
            }));
    }

    /** Said before a service goes: which of the site's variables refer to it. */
    public static function dependentsNote(?Site $site, string ...$services): ?string
    {
        $keys = $site === null ? [] : app(ManageEnvironment::class)->dependents($site, ...$services);

        return $keys === [] ? null : __('Odkazují na něj proměnné: :keys. Po vypnutí jim zůstane poslední hodnota, která už nebude platit.', ['keys' => implode(', ', $keys)]);
    }

    private static function homeOf(Site $site): string
    {
        return rtrim((string) ($site->home ?: '/srv/sites/'.$site->domain), '/');
    }

    /** Connects a network disk (SMB, FTP, SFTP) into the site's mounts/ (administrators). */
    public static function mountAdd(): Action
    {
        $remote = ['smb', 'ftp', 'sftp'];

        return Action::make('mountAdd')->busyWhile('site.mount')
            ->label(__('Připojit disk'))
            ->icon('outline:server-stack')
            ->visible(fn (Site $record) => Gate::allows('admin') && $record->isOperational())
            ->modalHeading(fn (Site $record) => __('Disk pro :domain', ['domain' => $record->domain]))
            ->modalWidth('2xl')
            ->modalSubmitActionLabel(__('Připojit'))
            ->modalDescription(__('Disk se připojí do složky mounts/<název> v adresáři webu. Soubory na něm patří uživateli webu: aplikace, workery i SFTP je čtou a zapisují jako vlastní. Do záloh webu se nezahrnuje.'))
            ->form(fn (Site $record) => [
                Radio::make('type')->label(__('Druh'))->options(Lang::values(ManageSiteMounts::TYPES))->default('smb')->required()->inline()->live()
                    ->rules([Options::rule(ManageSiteMounts::TYPES)]),
                TextInput::make('folder')->label(__('Složka na serveru'))->placeholder('/mnt/data/web')->maxLength(500)
                    ->visibleWhen('type', 'local')->requiredIf('type', 'local')
                    ->rules(['nullable', 'regex:#^(/[A-Za-z0-9_][A-Za-z0-9._\-]*)+/?$#'])->validationMessages(['regex' => __('Celá cesta, například /mnt/data/web.')])
                    ->helperText(fn () => self::localDisksHelp($record)),
                ...LocalDiskBrowser::fields('folder', fn ($get) => $get('type') === 'local'),
                Toggle::make('take_over')->label(__('Předat soubory webu'))->visibleWhen('type', 'local')
                    ->helperText(__('Zapněte, když ve složce už jsou data: všechny soubory v ní změní vlastníka na uživatele webu. Obsah se nemění.')),
                Grid::make()->columns(['default' => 1, 'sm' => 3])->visibleWhen('type', $remote)->schema([
                    TextInput::make('host')->label(__('Server'))->placeholder('nas.firma.lan')->requiredIf('type', $remote)->maxLength(253)->columnSpan(2)
                        ->rules(['nullable', 'regex:/^[A-Za-z0-9][A-Za-z0-9.\-]{0,252}$|^\[?[0-9A-Fa-f:.]{2,45}\]?$/'])
                        ->validationMessages(['regex' => __('Název serveru nebo IP adresa.')]),
                    TextInput::make('port')->label(__('Port'))->integer()->placeholder(__('výchozí'))->rules(['nullable', 'integer', 'between:1,65535']),
                ]),
                Grid::make()->columns(['default' => 1, 'sm' => 2])->visibleWhen('type', $remote)->schema([
                    TextInput::make('user')->label(__('Uživatel'))->requiredIf('type', $remote)->maxLength(128)->autocomplete('off'),
                    TextInput::make('password')->label(__('Heslo'))->password()->revealable()->maxLength(256)->autocomplete('new-password')
                        ->helperText(__('Panel ho neukládá, zná ho jen server.')),
                ]),
                Grid::make()->columns(['default' => 1, 'sm' => 2])->schema([
                    TextInput::make('domain')->label(__('Doména / pracovní skupina'))->placeholder('FIRMA')->maxLength(128)->visibleWhen('type', 'smb'),
                    Select::make('version')->label(__('Verze SMB'))->options(Lang::values(ManageSiteMounts::SMB_VERSIONS))->default('3.0')
                        ->visibleWhen('type', 'smb')->rules([Options::rule(ManageSiteMounts::SMB_VERSIONS)])->live(),
                    Toggle::make('encrypt')->label(__('Šifrovat přenos (SMB 3)'))->default(true)->visibleWhen('type', 'smb')
                        ->helperText(__('Nutné, když disk není ve stejné síti. Starší NAS šifrování neumí: pak vypněte, nebo připojte přes SFTP.'))
                        ->rules([fn ($get) => function (string $attribute, mixed $value, Closure $fail) use ($get) {
                            if ($value && $get('type') === 'smb' && ! str_starts_with((string) $get('version'), '3')) {
                                $fail(__('Šifrování umí jen SMB 3.'));
                            }
                        }]),
                    Select::make('tls')->label(__('Šifrování'))->options(Lang::values(ManageSiteMounts::FTP_TLS))->default('explicit')
                        ->visibleWhen('type', 'ftp')->rules([Options::rule(ManageSiteMounts::FTP_TLS)]),
                ]),
                // Without knowing the server: ask it what the account sees, pick a share and a folder.
                ...SmbBrowser::fields(['host' => 'host', 'port' => 'port', 'user' => 'user', 'password' => 'password', 'domain' => 'domain',
                    'encrypt' => 'encrypt', 'share' => 'share', 'path' => 'path'], fn ($get) => $get('type') === 'smb'),
                Grid::make()->columns(['default' => 1, 'sm' => 2])->schema([
                    TextInput::make('share')->label(__('Sdílená složka'))->placeholder('Data')->maxLength(80)
                        ->visibleWhen('type', 'smb')->requiredIf('type', 'smb'),
                    TextInput::make('path')->label(__('Složka na disku'))->placeholder('web/uploads')->maxLength(500)->visibleWhen('type', $remote)
                        ->helperText(__('Prázdné = celý disk. U SMB ji vyberete i tlačítkem Najít sdílené složky.')),
                ]),
                Grid::make()->columns(['default' => 1, 'sm' => 2])->schema([
                    TextInput::make('name')->label(__('Název složky'))->default('nas')->required()->maxLength(32)
                        ->rules(['regex:/^[a-z0-9][a-z0-9_-]{0,31}$/'])->validationMessages(['regex' => __('Malá písmena, číslice, - a _.')])
                        ->helperText(fn ($get) => __('Cesta pro aplikaci: :path', ['path' => self::homeOf($record).'/mounts/'.($get('name') ?: 'nas')])),
                    Toggle::make('read_only')->label(__('Jen pro čtení')),
                ]),
            ])
            ->action(fn (Site $record, array $data) => self::attempt(__('Disk se nepodařilo připojit'), function () use ($record, $data) {
                if (($data['type'] ?? '') === 'local') {
                    app(ManageSiteMounts::class)->add($record, ['name' => $data['name'], 'type' => 'local', 'path' => trim((string) $data['folder']),
                        'read_only' => (bool) ($data['read_only'] ?? false)], '', (bool) ($data['take_over'] ?? false));

                    return;
                }
                $mount = collect($data)->only(['name', 'type', 'host', 'share', 'path', 'user', 'domain', 'version', 'tls'])
                    ->map(fn ($v) => is_string($v) ? trim($v) : $v)->filter(fn ($v) => $v !== null && $v !== '')->all()
                    + ['port' => (int) ($data['port'] ?? 0), 'read_only' => (bool) ($data['read_only'] ?? false),
                        'encrypt' => ($data['type'] ?? '') === 'smb' && (bool) ($data['encrypt'] ?? false)];
                app(ManageSiteMounts::class)->add($record, $mount, (string) ($data['password'] ?? ''));
            }));
    }

    private static function localDisksHelp(Site $record): string
    {
        $disks = collect(app(ManageSiteMounts::class)->localDisks($record))
            ->map(fn (array $d) => $d['mount'].' ('.__('volno :size', ['size' => Number::fileSize((int) ($d['free'] ?? 0))]).')')->join(', ');

        return ($disks === '' ? __('Na serveru není připojený žádný další disk. Nejdřív ho naformátujte a připojte k systému.') : __('Disky serveru: :list.', ['list' => $disks]))
            .' '.__('Každému webu dejte vlastní složku, chybějící se vytvoří. Obsah se nekopíruje na zrcadlo ani do záloh.');
    }

    public static function mountRemove(): Action
    {
        return Action::make('mountRemove')->busyWhile('site.mount')
            ->label(__('Odpojit disk'))
            ->icon('outline:x-circle')
            ->color('gray')
            ->visible(fn (Site $record) => Gate::allows('admin') && app(ManageSiteMounts::class)->list($record) !== [])
            ->modalDescription(__('Disk se odpojí a panel zapomene přihlašovací údaje. Soubory na disku zůstanou.'))
            ->form(fn (Site $record) => [
                Select::make('name')->label(__('Disk'))->required()
                    ->options(collect(app(ManageSiteMounts::class)->list($record))->mapWithKeys(fn ($m) => [$m['mount']['name'] => $m['mount']['name'].' · '.ManageSiteMounts::source($m['mount'])])->all())
                    ->rules([Options::rule()]),
            ])
            ->action(fn (Site $record, array $data) => self::attempt(__('Disk se nepodařilo odpojit'), function () use ($record, $data) {
                app(ManageSiteMounts::class)->remove($record, $data['name']);
            }));
    }

    public static function mountRemount(): Action
    {
        return Action::make('mountRemount')->busyWhile('site.mount')
            ->label(__('Připojit znovu'))
            ->icon('outline:arrow-path')
            ->color('gray')
            ->visible(fn (Site $record) => Gate::allows('admin') && app(ManageSiteMounts::class)->list($record) !== [])
            ->form(fn (Site $record) => [
                Select::make('name')->label(__('Disk'))->required()
                    ->options(collect(app(ManageSiteMounts::class)->list($record))->mapWithKeys(fn ($m) => [$m['mount']['name'] => $m['mount']['name'].' · '.ManageSiteMounts::source($m['mount'])])->all())
                    ->rules([Options::rule()]),
            ])
            ->action(fn (Site $record, array $data) => self::attempt(__('Disk se nepřipojil'), function () use ($record, $data) {
                app(ManageSiteMounts::class)->remount($record, $data['name']);
            }));
    }

    /** The PHP extensions a classic site turns on for itself (off for the version's other sites). */
    public static function phpExtensions(): Action
    {
        return Action::make('phpExtensions')->busyWhile('site.php_extensions')
            ->label(__('Rozšíření PHP'))
            ->icon('outline:puzzle-piece')
            ->visible(fn (Site $record) => $record->isOperational() && $record->mode === SiteMode::Classic)
            ->modalHeading(fn (Site $record) => __('Rozšíření PHP :domain', ['domain' => $record->domain]))
            ->modalDescription(fn (Site $record) => __('Rozšíření zapnutá jen pro tento web, v jeho PHP-FPM i v PHP na příkazové řádce (deploy, SSH, workery, naplánované úlohy). Ostatní weby na PHP :version je nemají. Co server ještě nemá, panel nainstaluje. Základní sadu (intl, mbstring, xml, curl, zip, gd, ovladače databází, redis, apcu…) mají všechny weby vždy.', ['version' => $record->php_version]))
            ->modalWidth('3xl')
            ->fillFormUsing(fn (Site $record) => ['extensions' => $record->php_extensions ?? [], 'accept_eula' => false])
            ->form(fn (Site $record) => [
                CheckboxList::make('extensions')->label(__('Rozšíření'))->searchable()->columns(4)->live()
                    ->options(collect(app(ManageSitePhp::class)->offered($record))->mapWithKeys(fn ($installed, $ext) => [$ext => $installed ? $ext : $ext.' ('.__('doinstaluje se').')'])->all())
                    ->rules(['array', fn () => function (string $attribute, mixed $value, Closure $fail) use ($record) {
                        if (array_diff((array) $value, array_keys(app(ManageSitePhp::class)->offered($record))) !== []) {
                            $fail(__('Rozšíření, které web zapnout nemůže.'));
                        }
                    }]),
                Toggle::make('accept_eula')
                    ->label(__('Přijímám licenční podmínky Microsoft ODBC Driver for SQL Server'))
                    ->helperText(__('Ovladače sqlsrv a pdo_sqlsrv potřebují ODBC ovladač Microsoftu z jeho repozitáře (https://aka.ms/odbc18eula).'))
                    ->visible(fn ($get) => array_intersect((array) $get('extensions'), ['sqlsrv', 'pdo-sqlsrv']) !== [] && ! (app(ManageSitePhp::class)->offered($record)['sqlsrv'] ?? false))
                    ->rules([fn ($get) => array_intersect((array) $get('extensions'), ['sqlsrv', 'pdo-sqlsrv']) !== [] && ! (app(ManageSitePhp::class)->offered($record)['sqlsrv'] ?? false) ? 'accepted' : 'nullable']),
            ])
            ->modalSubmitActionLabel(__('Uložit'))
            ->action(fn (Site $record, array $data) => self::attempt(__('Rozšíření se nepodařilo nastavit'), function () use ($record, $data) {
                app(ManageSitePhp::class)->extensions($record, array_values($data['extensions'] ?? []), (bool) ($data['accept_eula'] ?? false));
            }));
    }

    /** The site's own Meilisearch (search for Laravel Scout, Symfony). */
    public static function meilisearch(): Action
    {
        return Action::make('meilisearch')
            ->label(__('Vyhledávání (Meilisearch)'))
            ->icon('outline:magnifying-glass')
            // A package that forbids it (0 MB) offers no switch, unless the site has it already.
            ->visible(fn (Site $record) => $record->isOperational() && app(ManageMeilisearch::class)->installed()
                && (ManageMeilisearch::memoryOptions($record) !== [] || $record->meilisearch_mb !== null))
            ->modalHeading(fn (Site $record) => __('Meilisearch pro :domain', ['domain' => $record->domain]))
            ->modalDescription(__('Web dostane vlastní Meilisearch pod svým uživatelem, jen na 127.0.0.1, s vlastním klíčem a daty v adresáři webu (počítají se do jeho místa na disku). Adresa a klíč se zapíšou do .env: MEILISEARCH_HOST a MEILISEARCH_KEY (Laravel Scout, u Laravelu i SCOUT_DRIVER), MEILISEARCH_URL a MEILISEARCH_API_KEY (Symfony).'))
            ->fillFormUsing(fn (Site $record) => ['enabled' => $record->meilisearch_mb !== null, 'memory' => (string) ($record->meilisearch_mb ?? 512), 'wipe' => false])
            ->form(fn (Site $record) => [
                Toggle::make('enabled')->label(__('Zapnout Meilisearch pro web'))->live()
                    ->helperText(self::dependentsNote($record, 'meilisearch')),
                Select::make('memory')->label(__('Paměť'))->visibleWhen('enabled', true)->requiredIf('enabled', true)->rules([Options::rule()])
                    ->options(collect(ManageMeilisearch::memoryOptions($record))->mapWithKeys(fn ($mb) => [(string) $mb => $mb.' MB'])->all())
                    ->helperText(__('Kolik paměti smí vyhledávání webu mít; indexování dostane dvě třetiny.')),
                Toggle::make('wipe')->label(__('Smazat i indexy'))->visible(fn ($get) => ! $get('enabled') && $record->meilisearch_mb !== null)
                    ->helperText(__('Bez toho zůstanou data v adresáři webu a po zapnutí se vrátí.')),
            ])
            ->modalSubmitActionLabel(__('Uložit'))
            ->action(fn (Site $record, array $data) => self::attempt(__('Meilisearch se nepodařilo nastavit'), function () use ($record, $data) {
                try {
                    app(ManageMeilisearch::class)->set($record, $data['enabled'] ? (int) $data['memory'] : null, (bool) ($data['wipe'] ?? false));
                } catch (LimitReachedException $e) {
                    Toast::error(__('Limit balíčku'), $e->getMessage());

                    return;
                }
                Toast::success($data['enabled'] ? __('Meilisearch běží, adresa a klíč jsou v .env') : __('Meilisearch vypnut'));
            }));
    }

    /** The site's user on the server's OpenSearch, reaching only its own indexes. */
    public static function opensearch(): Action
    {
        return Action::make('opensearch')
            ->label(__('Vyhledávání (OpenSearch)'))
            ->icon('outline:magnifying-glass-circle')
            ->visible(fn (Site $record) => $record->isOperational() && app(ManageOpenSearch::class)->installed())
            ->modalHeading(fn (Site $record) => __('OpenSearch pro :domain', ['domain' => $record->domain]))
            ->modalDescription(fn (Site $record) => __('Web dostane vlastního uživatele, který vidí a mění jen indexy začínající :prefix. Údaje se zapíšou do .env: OPENSEARCH_HOST, OPENSEARCH_USERNAME, OPENSEARCH_PASSWORD a OPENSEARCH_INDEX_PREFIX (u Laravelu i SCOUT_PREFIX).', ['prefix' => $record->system_user.'.']))
            ->fillFormUsing(fn (Site $record) => ['enabled' => (bool) $record->opensearch, 'wipe' => false])
            ->form(fn (Site $record) => [
                Toggle::make('enabled')->label(__('Zapnout OpenSearch pro web'))->live()
                    ->helperText(self::dependentsNote($record, 'opensearch')),
                Toggle::make('wipe')->label(__('Smazat i indexy'))->visible(fn ($get) => ! $get('enabled') && $record->opensearch),
            ])
            ->modalSubmitActionLabel(__('Uložit'))
            ->action(fn (Site $record, array $data) => self::attempt(__('OpenSearch se nepodařilo nastavit'), function () use ($record, $data) {
                try {
                    app(ManageOpenSearch::class)->set($record, (bool) $data['enabled'], (bool) ($data['wipe'] ?? false));
                } catch (LimitReachedException $e) {
                    Toast::error(__('Limit balíčku'), $e->getMessage());

                    return;
                }
                Toast::success($data['enabled'] ? __('OpenSearch zapnut, údaje jsou v .env') : __('OpenSearch vypnut'));
            }));
    }

    /** The site's own Typesense (search for Laravel Scout, Symfony). */
    public static function typesense(): Action
    {
        return Action::make('typesense')
            ->label(__('Vyhledávání (Typesense)'))
            ->icon('outline:magnifying-glass')
            // A package that forbids it (0 MB) offers no switch, unless the site has it already.
            ->visible(fn (Site $record) => $record->isOperational() && app(ManageTypesense::class)->installed()
                && (ManageTypesense::memoryOptions($record) !== [] || $record->typesense_mb !== null))
            ->modalHeading(fn (Site $record) => __('Typesense pro :domain', ['domain' => $record->domain]))
            ->modalDescription(__('Web dostane vlastní Typesense pod svým uživatelem, jen na 127.0.0.1, s vlastním klíčem a daty v adresáři webu (počítají se do jeho místa na disku). Adresa a klíč se zapíšou do .env: TYPESENSE_HOST, TYPESENSE_PORT, TYPESENSE_PROTOCOL a TYPESENSE_API_KEY (Laravel Scout, u Laravelu i SCOUT_DRIVER), TYPESENSE_URL (Symfony).'))
            ->fillFormUsing(fn (Site $record) => ['enabled' => $record->typesense_mb !== null, 'memory' => (string) ($record->typesense_mb ?? 512), 'wipe' => false])
            ->form(fn (Site $record) => [
                Toggle::make('enabled')->label(__('Zapnout Typesense pro web'))->live()
                    ->helperText(self::dependentsNote($record, 'typesense')),
                Select::make('memory')->label(__('Paměť'))->visibleWhen('enabled', true)->requiredIf('enabled', true)->rules([Options::rule()])
                    ->options(collect(ManageTypesense::memoryOptions($record))->mapWithKeys(fn ($mb) => [(string) $mb => $mb.' MB'])->all())
                    ->helperText(__('Typesense drží indexy v paměti: dejte mu víc, než zabírají data, která do něj web posílá.')),
                Toggle::make('wipe')->label(__('Smazat i kolekce'))->visible(fn ($get) => ! $get('enabled') && $record->typesense_mb !== null)
                    ->helperText(__('Bez toho zůstanou data v adresáři webu a po zapnutí se vrátí.')),
            ])
            ->modalSubmitActionLabel(__('Uložit'))
            ->action(fn (Site $record, array $data) => self::attempt(__('Typesense se nepodařilo nastavit'), function () use ($record, $data) {
                try {
                    app(ManageTypesense::class)->set($record, $data['enabled'] ? (int) $data['memory'] : null, (bool) ($data['wipe'] ?? false));
                } catch (LimitReachedException $e) {
                    Toast::error(__('Limit balíčku'), $e->getMessage());

                    return;
                }
                Toast::success($data['enabled'] ? __('Typesense běží, adresa a klíč jsou v .env') : __('Typesense vypnut'));
            }));
    }

    /** The site's own virtual host on the server's RabbitMQ. */
    public static function rabbitmq(): Action
    {
        return Action::make('rabbitmq')
            ->label(__('Fronty (RabbitMQ)'))
            ->icon('outline:queue-list')
            ->visible(fn (Site $record) => $record->isOperational() && app(ManageRabbitMQ::class)->installed())
            ->modalHeading(fn (Site $record) => __('RabbitMQ pro :domain', ['domain' => $record->domain]))
            ->modalDescription(__('Web dostane vlastní virtuální host a uživatele, který smí jen do něj (nejvýš :c spojení a :q front). Údaje se zapíšou do .env: RABBITMQ_HOST, RABBITMQ_PORT, RABBITMQ_USER, RABBITMQ_PASSWORD, RABBITMQ_VHOST a RABBITMQ_DSN (pro Symfony Messenger: MESSENGER_TRANSPORT_DSN=%env(RABBITMQ_DSN)%). Vypnutí smaže virtuální host i se zprávami.', ['c' => ManageRabbitMQ::MAX_CONNECTIONS, 'q' => ManageRabbitMQ::MAX_QUEUES]))
            ->fillFormUsing(fn (Site $record) => ['enabled' => (bool) $record->rabbitmq])
            ->form(fn (Site $record) => [Toggle::make('enabled')->label(__('Zapnout RabbitMQ pro web'))->helperText(self::dependentsNote($record, 'rabbitmq'))])
            ->modalSubmitActionLabel(__('Uložit'))
            ->action(fn (Site $record, array $data) => self::attempt(__('RabbitMQ se nepodařilo nastavit'), function () use ($record, $data) {
                app(ManageRabbitMQ::class)->set($record, (bool) $data['enabled']);
                if ($data['enabled'] && $record->mode === SiteMode::Classic && ! in_array('amqp', $record->php_extensions ?? [], true)) {
                    app(ManageSitePhp::class)->extensions($record, [...($record->php_extensions ?? []), 'amqp']); // its PHP client
                }
                Toast::success($data['enabled'] ? __('RabbitMQ zapnut, údaje jsou v .env') : __('RabbitMQ vypnut'));
            }));
    }

    /**
     * The CUPS printers the site may print to (as its own user, with lp) and
     * its default one. Administrators give them; a client sees which.
     */
    public static function printing(): Action
    {
        return Action::make('printing')
            ->label(__('Tisk'))
            ->icon('outline:printer')
            ->visible(fn (Site $record) => $record->isOperational() && Gate::allows('printing'))
            ->modalHeading(fn (Site $record) => __('Tisk pro :domain', ['domain' => $record->domain]))
            ->modalDescription(__('Aplikace tiskne jen na tiskárny zaškrtnuté zde; na jiné ji CUPS nepustí. Nejsnáz přes balíček rawilk/laravel-printing: panel mu do .env zapíše přihlášení k CUPS (CUPS_SERVER_*, s heslem jen pro tisk) a výchozí tiskárnu PRINTER_ID, a tisk jde i přímo z webového požadavku. Bez balíčku tiskne příkaz lp -d "$PRINTER" z workeru nebo plánovače (PHP-FPM příkazy spouštět nesmí). Postup je v příručce.'))
            ->fillFormUsing(fn (Site $record) => ['printers' => array_values($record->printers ?? []), 'default' => ($record->printers ?? [])[0] ?? null])
            ->form(fn () => [
                CheckboxList::make('printers')->label(__('Tiskárny webu'))->live()
                    ->options(fn () => collect(app(ManageCups::class)->printerNames())->mapWithKeys(fn ($n) => [$n => $n])->all()),
                Select::make('default')->label(__('Výchozí tiskárna (PRINTER)'))
                    ->options(fn ($get) => collect((array) $get('printers'))->mapWithKeys(fn ($n) => [$n => $n])->all())
                    ->visible(fn ($get) => count((array) $get('printers')) > 1),
            ])
            ->modalSubmitActionLabel(__('Uložit'))
            ->action(fn (Site $record, array $data) => self::attempt(__('Tisk se nepodařilo nastavit'), function () use ($record, $data) {
                Gate::authorize('printing');
                $printers = array_values(array_map('strval', (array) ($data['printers'] ?? [])));
                app(ManageCups::class)->setSite($record, $printers, isset($data['default']) ? (string) $data['default'] : null);
                Toast::success($printers === [] ? __('Web už netiskne') : __('Web tiskne na :printers', ['printers' => implode(', ', $printers)]));
            }));
    }

    /** A classic site in a PHP-FPM of its own, with its package's memory and CPU. */
    public static function isolation(): Action
    {
        return Action::make('isolation')
            ->label(__('Izolace PHP'))
            ->icon('outline:shield-check')
            ->visible(fn (Site $record) => $record->isOperational() && $record->mode === SiteMode::Classic)
            ->modalHeading(fn (Site $record) => __('Izolovaný PHP-FPM pro :domain', ['domain' => $record->domain]))
            ->modalDescription(__('Web poběží ve vlastním PHP-FPM: vlastní procesy a vlastní OPcache, nic sdíleného s ostatními weby na stejné verzi PHP. Limity paměti a procesoru dává balíček klienta. Stojí to trochu víc paměti (vlastní hlavní proces a OPcache).'))
            ->fillFormUsing(fn (Site $record) => ['isolated' => (bool) $record->php_isolated])
            ->form(fn (Site $record) => [
                Toggle::make('isolated')->label(__('Vlastní PHP-FPM'))
                    ->disabled(fn () => ManageSitePhp::required($record) && $record->php_isolated && ! Gate::allows('admin'))
                    ->helperText(fn () => ManageSitePhp::describeLimits($record)
                        .(ManageSitePhp::required($record) ? ' '.__('Balíček limity dává, proto web běží izolovaný povinně.') : '')),
            ])
            ->modalSubmitActionLabel(__('Uložit'))
            ->action(fn (Site $record, array $data) => self::attempt(__('Izolaci se nepodařilo nastavit'), function () use ($record, $data) {
                app(ManageSitePhp::class)->isolate($record, (bool) $data['isolated']);
                Toast::success($data['isolated'] ? __(':domain běží ve vlastním PHP-FPM', ['domain' => $record->domain]) : __(':domain běží ve sdíleném PHP-FPM', ['domain' => $record->domain]));
            }));
    }

    /** How many requests the site's PHP-FPM answers at once. */
    public static function phpProcesses(): Action
    {
        return Action::make('phpProcesses')
            ->label(__('Počet PHP procesů'))
            ->icon('outline:queue-list')
            ->visible(fn (Site $record) => $record->isOperational() && $record->mode === SiteMode::Classic)
            ->modalHeading(fn (Site $record) => __('PHP procesy pro :domain', ['domain' => $record->domain]))
            ->modalDescription(__('Kolik požadavků PHP web zpracuje najednou. Další čekají ve frontě. Procesy se spouštějí, až když jsou potřeba, a po dvou minutách bez práce skončí.'))
            ->fillFormUsing(fn (Site $record) => ['processes' => $record->fpm_children])
            ->form(fn (Site $record) => [
                TextInput::make('processes')->label(__('Nejvíc procesů najednou'))->integer()
                    ->placeholder(__('výchozí ').((int) ($record->client?->limit('fpm_children') ?? 0) ?: ManagePhpProcesses::DEFAULT))
                    ->helperText(fn () => ManagePhpProcesses::cap($record->client) < ManagePhpProcesses::MAX
                        ? __('Balíček klienta dovoluje nejvýš :max.', ['max' => ManagePhpProcesses::cap($record->client)])
                        : __('1 až :max. Víc procesů pomůže, jen když na ně má server paměť a procesor.', ['max' => ManagePhpProcesses::MAX]))
                    ->rules(['nullable', 'integer', 'between:1,'.ManagePhpProcesses::cap($record->client)]),
            ])
            ->modalSubmitActionLabel(__('Uložit'))
            ->action(fn (Site $record, array $data) => self::attempt(__('Počet PHP procesů se nepodařilo nastavit'), function () use ($record, $data) {
                app(ManagePhpProcesses::class)->set($record, filled($data['processes'] ?? null) ? (int) $data['processes'] : null);
                Toast::success(__(':domain: nejvýš :n PHP procesů', ['domain' => $record->domain, 'n' => ManagePhpProcesses::effective($record)]));
                // The server's memory is the administrator's to know.
                if (Gate::allows('admin') && ($warning = ManagePhpProcesses::warning()) !== null) {
                    Toast::warning(__('PHP procesy se nemusí vejít do paměti'), $warning);
                }
            }));
    }

    /** XHProf profiling into the site's own XHGui (classic sites). */
    public static function xhprof(): Action
    {
        return Action::make('xhprof')->busyWhile('site.xhprof')
            ->label(__('Profilování (XHProf)'))
            ->icon('outline:chart-bar')
            ->visible(fn (Site $record) => $record->isOperational() && $record->mode === SiteMode::Classic && app(ManageXhprof::class)->installed())
            ->modalHeading(fn (Site $record) => __('Profilování :domain', ['domain' => $record->domain]))
            ->modalDescription(__('XHProf změří, kolik času a paměti zabraly jednotlivé funkce, a výsledky ukáže XHGui. Profily zůstávají v adresáři webu a vidí je jen ten, kdo vidí web. Profilování zpomaluje měřené požadavky, na produkci měřte jen část.'))
            ->fillFormUsing(fn (Site $record) => ['enabled' => $record->xhprof !== null, 'ratio' => $record->xhprof['ratio'] ?? 10, 'hours' => ManageXhprof::DEFAULT_HOURS])
            ->form([
                Toggle::make('enabled')->label(__('Profilovat požadavky'))->live(),
                TextInput::make('ratio')->label(__('Kolik požadavků měřit (%)'))->integer()->visibleWhen('enabled', true)->requiredIf('enabled', true)
                    ->helperText(__('Každý měřený požadavek je několikrát pomalejší. Na produkci stačí pár procent.'))
                    ->rules(['nullable', 'integer', 'between:1,100']),
                TextInput::make('hours')->label(__('Jak dlouho měřit (hodin)'))->integer()->visibleWhen('enabled', true)->requiredIf('enabled', true)
                    ->helperText(__('Potom se profilování samo vypne.'))
                    ->rules(['nullable', 'integer', 'between:1,'.ManageXhprof::MAX_HOURS]),
            ])
            // The pool and the edge reload: in the background.
            ->action(fn (Site $record, array $data) => self::background($record, 'site.xhprof', __('Profilování :domain', ['domain' => $record->domain]),
                'xhprof', [$record, $data['enabled'] ? (int) $data['ratio'] : null, (int) ($data['hours'] ?? ManageXhprof::DEFAULT_HOURS)]));
    }

    /** The site's XHGui (profiles), signed in through the panel; while profiling is on. */
    public static function openXhgui(): Action
    {
        return Action::make('openXhgui')
            ->label(__('Otevřít XHGui'))
            ->icon('outline:chart-bar')
            ->color('gray')
            ->visible(fn (Site $record) => $record->xhprof !== null && $record->mode === SiteMode::Classic)
            ->url(fn (Site $record) => ManageXhprof::viewerUrl($record), openInNewTab: true);
    }

    public static function valkeyFlush(): Action
    {
        return Action::make('valkeyFlush')
            ->label(__('Vyprázdnit Valkey'))
            ->icon('outline:trash')
            ->color('gray')
            ->modalIcon('outline:trash', 'danger')
            ->visible(fn (Site $record) => $record->valkey !== null)
            ->requiresConfirmation()
            ->modalHeading(fn (Site $record) => __('Smazat všechny klíče ve Valkey webu :domain?', ['domain' => $record->domain]))
            ->action(fn (Site $record) => self::attempt(__('Valkey se nepodařilo vyprázdnit'), function () use ($record) {
                app(ManageValkey::class)->flush($record);
                Toast::success(__('Valkey vyprázdněn'));
            }));
    }

    public static function valkeyRestart(): Action
    {
        return Action::make('valkeyRestart')->busyWhile('valkey.restart')
            ->label(__('Restartovat Valkey'))
            ->icon('outline:arrow-path')
            ->color('gray')
            ->visible(fn (Site $record) => $record->valkey !== null)
            // Valkey saves its data to disk before it stops: the queue worker waits for it.
            ->action(fn (Site $record) => AgentTasks::queue('valkey.restart', [
                'title' => __('Restart Valkey webu :domain', ['domain' => $record->domain]),
                'done' => __('Valkey restartován'),
            ], ManageValkey::class, 'restart', [$record], $record));
    }

    /** Move the site (with its databases and DNS zone) to a client or back to the administrator. */
    public static function assignClient(): Action
    {
        return Action::make('assignClient')->busyWhile('site.assign')
            ->label(__('Přiřadit klientovi'))
            ->icon('outline:user-group')
            ->visible(fn () => Gate::allows('clients') && Client::query()->exists())
            ->modalHeading(fn (Site $record) => __('Vlastník webu :domain', ['domain' => $record->domain]))
            ->modalDescription(__('S webem přejdou i jeho databáze a DNS zóna. Limity balíčku se tu nekontrolují. Když web patřil jinému klientovi, skončí jeho přístupy: SSH a SFTP, CI token, webhook a propojení s GitHubem.'))
            ->fillFormUsing(fn (Site $record) => ['client_id' => $record->client_id])
            ->form([SiteFields::client()])
            ->action(function (Site $record, array $data) {
                abort_unless(Gate::allows('admin'), 403);
                $client = filled($data['client_id'] ?? null) ? Client::findOrFail($data['client_id']) : null;
                // Moving the files to the client's group takes a while: the queue worker does it.
                AgentTasks::queue('site.assign', [
                    'title' => __('Přesun webu :domain', ['domain' => $record->domain]),
                    'done' => __('Vlastník webu :domain změněn', ['domain' => $record->domain]),
                    'body' => $client ? __('Web teď patří klientovi :name.', ['name' => $client->name]) : __('Web teď patří správci.'),
                ], ManageClients::class, 'assignSite', [$record, $client], $record);
            });
    }

    /**
     * The quick menu (site detail, list rows): what is done often and changes
     * no setting, plus the way to the settings.
     *
     * @return list<Action>
     */
    public static function quick(): array
    {
        return [self::restart(), self::checkHealth(), self::createDatabase(), self::addWorker(), self::openXhgui(), self::settingsLink()];
    }

    /**
     * The dialogs on the site's Nastavení tab (each opened from its section).
     *
     * @return list<Action>
     */
    public static function settings(): array
    {
        return [
            self::edge(), self::compression(), self::precompress(), self::compressionProbe(), self::tls(), self::ssh(), self::credentials(),
            self::setVersion(), self::switchMode(), self::pythonApp(), self::phpSettings(), self::webRules(),
            self::valkey(), self::xhprof(), self::phpExtensions(), self::isolation(), self::phpProcesses(), self::rabbitmq(), self::printing(), self::meilisearch(), self::typesense(), self::opensearch(), self::staging(), self::import(),
            self::disable(), self::enable(), self::delete(),
            // Hidden is not enough: which dialog is open is state the browser sends.
            ...(Gate::allows('admin') ? [self::mountAdd(), self::mountRemove(), self::mountRemount(), self::assignClient(), self::mirror()] : []),
        ];
    }

    /**
     * Copied to the mirror, or left out of it (kept on this server only).
     * Offered on a mirror's serving primary, to the administrator.
     */
    public static function mirror(): Action
    {
        return Action::make('mirror')
            ->label(__('Zrcadlo'))
            ->icon('outline:server-stack')
            ->visible(fn (Site $record) => Gate::allows('admin') && $record->isOperational() && app(ManageSiteMirror::class)->available())
            ->modalHeading(fn (Site $record) => __('Zrcadlo pro :domain', ['domain' => $record->domain]))
            ->modalDescription(__('Web mimo zrcadlo patří tomuto serveru: jeho soubory ani databáze se na zrcadlo nekopírují. Když provoz převezme druhý server, je tento web nedostupný, dokud weby neobsluhuje zase tento server. Data zůstanou tady. Pošta a DNS se kopírují dál.'))
            ->fillFormUsing(fn (Site $record) => ['mirrored' => ! $record->leftOutOfMirror()])
            ->form([
                Toggle::make('mirrored')->label(__('Kopírovat na zrcadlo'))
                    ->helperText(fn (Site $record) => app(ManageSiteMirror::class)->refusal($record)
                        ?? __('Vrácení do zrcadla znovu naplní repliku MariaDB na zrcadle (krátce, bez výpadku primáru).')),
            ])
            ->action(fn (Site $record, array $data) => self::attempt(__('Nastavení zrcadla se nepovedlo'), function () use ($record, $data) {
                app(ManageSiteMirror::class)->set($record, (bool) $data['mirrored']);
                Toast::success($data['mirrored'] ? __(':domain se kopíruje na zrcadlo', ['domain' => $record->domain]) : __(':domain je mimo zrcadlo', ['domain' => $record->domain]));
            }));
    }

    public static function settingsLink(): Action
    {
        return Action::make('settings')
            ->label(__('Nastavení'))
            ->icon('outline:cog-6-tooth')
            ->url(fn (Site $record) => SiteResource::url('settings', $record));
    }
}

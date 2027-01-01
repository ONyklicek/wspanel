<?php

namespace App\Livewire\Pages;

use App\Actions\Dns\ManageDnsServer;
use App\Actions\Mail\ManageMailHosting;
use App\Actions\Server\ManageCups;
use App\Actions\Server\ManageKeyValue;
use App\Actions\Server\ManageMeilisearch;
use App\Actions\Server\ManageNode;
use App\Actions\Server\ManageOpenSearch;
use App\Actions\Server\ManagePgvector;
use App\Actions\Server\ManagePython;
use App\Actions\Server\ManageRabbitMQ;
use App\Actions\Server\ManageTypesense;
use App\Actions\Server\ModuleMemory;
use App\Actions\Sites\ManageXhprof;
use App\Enums\DatabaseEngine;
use App\Enums\DnsProvider;
use App\Enums\SiteMode;
use App\Http\Middleware\EnsureTwoFactor;
use App\Livewire\Concerns\StaysCurrent;
use App\Livewire\Concerns\TranslatesPageText;
use App\Livewire\Concerns\WatchesBackgroundJobs;
use App\Models\AgentTask;
use App\Models\Client;
use App\Models\Database;
use App\Models\DnsZone;
use App\Models\GameServer;
use App\Models\MailDomain;
use App\Models\MobileDevice;
use App\Models\Setting;
use App\Models\Site;
use App\Services\Agent\AgentException;
use App\Services\Agent\SystemInfo;
use App\Services\Mobile\PushRelay;
use App\Services\Notify\MonitoringExport;
use App\Support\Features;
use App\Support\RuntimeLifecycle;
use App\Support\Toast;
use App\Wire\Actions\Action;
use App\Wire\Forms\Options;
use NyonCode\WireForms\Components\Radio;
use NyonCode\WireForms\Components\Select;
use NyonCode\WireForms\Components\TextInput;
use NyonCode\WirePanels\Pages\Page;

/**
 * Optional parts of the panel. Chosen at installation (install.sh), switched
 * here later, like the database engines that can be installed afterwards.
 */
class ModulesPage extends Page
{
    use StaysCurrent;
    use TranslatesPageText;
    use WatchesBackgroundJobs;

    protected static string $view = 'livewire.pages.modules';

    /** Server-wide settings: administrators only. */
    protected static ?string $permission = 'admin';

    protected ?string $title = 'Moduly';

    protected static ?string $slug = 'modules';

    protected static ?string $navigationLabel = 'Moduly';

    protected static ?string $navigationIcon = 'outline:puzzle-piece';

    protected static ?string $navigationGroup = 'server';

    protected static int $navigationSort = 90;

    public function clientsEnabled(): bool
    {
        return Features::clients();
    }

    public function gamesEnabled(): bool
    {
        return Features::games();
    }

    public function mobileEnabled(): bool
    {
        return Features::mobile();
    }

    public function mobileCount(): int
    {
        return MobileDevice::acrossUsers()->active()->count();
    }

    public function gameCount(): int
    {
        return GameServer::acrossClients()->count();
    }

    public function clientCount(): int
    {
        return Client::query()->count();
    }

    /** @return list<string> */
    public function dbEngines(): array
    {
        return array_map(fn ($e) => $e->getLabel(), rescue(fn () => app(SystemInfo::class)->dbEngines(), [], report: false));
    }

    /** @return list<string> installed Python versions, newest first */
    public function pythonVersions(): array
    {
        return array_values(array_keys(app(SystemInfo::class)->pythonVersionOptions()));
    }

    /** @return list<string> installed Node majors, oldest first */
    public function nodeVersions(): array
    {
        return collect(array_keys(app(SystemInfo::class)->nodeVersionOptions()))->map(fn ($v) => (string) $v)->sort(SORT_NATURAL)->values()->all();
    }

    /** @return array<string, list<string>> domains by the Node major they run on */
    public function nodeSites(): array
    {
        return Site::acrossClients()->where('mode', SiteMode::Node)->whereNotNull('node_version')->orderBy('domain')->get(['domain', 'node_version'])
            ->groupBy('node_version')->map(fn ($s) => $s->pluck('domain')->all())->all();
    }

    /**
     * A runtime version with its support, when that is over or ends soon.
     */
    public function supportLabel(string $kind, string $version, string $name): string
    {
        return RuntimeLifecycle::named($kind, $version, $name);
    }

    /** @return list<string> installed Python versions with the exact build, newest first ("Python 3.13.18") */
    public function pythonLabels(): array
    {
        $patches = app(SystemInfo::class)->pythonPatches();

        return array_map(fn (string $v) => 'Python '.($patches[$v] ?? $v), $this->pythonVersions());
    }

    /** @return array<string, string> versions the server can still install */
    private function installablePython(): array
    {
        $system = app(SystemInfo::class);

        return collect($system->installablePython())
            ->diff(array_keys($system->pythonVersionOptions()))
            ->sortDesc(SORT_NATURAL)
            ->mapWithKeys(fn (string $v) => [$v => RuntimeLifecycle::named('python', $v)])
            ->all();
    }

    /** Memory the part's services use now (null: the agent cannot tell). */
    public function memory(string $part): ?int
    {
        return app(ModuleMemory::class)->of($part);
    }

    /** All optional parts together, for the line above the cards. */
    public function memoryTotal(): ?int
    {
        $usage = app(ModuleMemory::class)->usage();

        return $usage === [] ? null : array_sum($usage);
    }

    /**
     * Installed and running, but nothing uses it: the memory it takes is
     * what turning it off gives back.
     */
    public function unused(string $part): bool
    {
        return match ($part) {
            'mail' => $this->mailHosting() && ! MailDomain::acrossClients()->exists(),
            'dns' => $this->dnsLocal() && ! DnsZone::query()->where('provider', DnsProvider::Local)->exists(),
            'games' => $this->gamesEnabled() && $this->gameCount() === 0,
            'mariadb', 'postgresql', 'mongodb' => in_array($part, array_map(fn ($e) => $e instanceof DatabaseEngine ? $e->value : (string) $e, app(SystemInfo::class)->dbEngines()), true)
                && ! Database::acrossClients()->where('engine', $part)->exists(),
            default => false,
        };
    }

    /** @return array{installed: bool, running?: bool, version?: string, sites?: int} */
    public function rabbitmq(): array
    {
        return app(ManageRabbitMQ::class)->status();
    }

    /** @return array{installed: bool, running?: bool, version?: string, printers?: int, sites?: int, shared?: bool} */
    public function cups(): array
    {
        return app(ManageCups::class)->status();
    }

    /** @return array{installed: bool, version?: string, sites?: int} */
    public function meilisearch(): array
    {
        return app(ManageMeilisearch::class)->status();
    }

    /** @return array{installed: bool, version?: string, sites?: int} */
    public function typesense(): array
    {
        return app(ManageTypesense::class)->status();
    }

    /** @return array{installed: bool, postgresql?: bool, databases?: list<string>} */
    public function pgvector(): array
    {
        return app(ManagePgvector::class)->status();
    }

    /** @return array{installed: bool, version?: string, health?: string, sites?: int} */
    public function opensearch(): array
    {
        return app(ManageOpenSearch::class)->status();
    }

    public function xhprof(): bool
    {
        return app(ManageXhprof::class)->installed();
    }

    /** @return array{servers?: array<string, array{installed: bool, sites: list<string>}>, default?: string, mail?: string} */
    public function keyValue(): array
    {
        return app(ManageKeyValue::class)->status();
    }

    public function dnsLocal(): bool
    {
        return app(ManageDnsServer::class)->installed();
    }

    public function mailHosting(): bool
    {
        return app(ManageMailHosting::class)->installed();
    }

    protected function backgroundJobKeys(): array
    {
        return ['mail-install', 'python', 'node', 'xhprof', 'dns', 'kv', 'rabbitmq', 'cups', 'meilisearch', 'typesense', 'pgvector', 'opensearch'];
    }

    /**
     * Runs a module's install or removal in the background: the agent's
     * refusal (something still uses it) is said at once.
     *
     * @param  callable(): AgentTask  $start
     */
    private function runModuleTask(callable $start, string $failed): void
    {
        try {
            $start();
        } catch (AgentException $e) {
            Toast::error($failed, $e->getMessage());
        }
        $this->loadBackgroundJobs();
    }

    /** The menu gains Pošta, a module its card: a fresh page load shows it. */
    protected function backgroundJobFinished(string $key, bool $ok): void
    {
        if ($ok) {
            $this->redirect(self::url());
        }
    }

    /** The policy is not a module: it stays at the top of the page. */
    protected function headerActions(): array
    {
        return [$this->moduleActions()['twoFactor']];
    }

    /** The modules' own buttons, drawn in each module's card. */
    protected function actions(): array
    {
        return array_values(array_map(fn (Action $a) => $a->size('sm'), array_filter($this->moduleActions(), fn (Action $a) => $a->getName() !== 'twoFactor')));
    }

    public function moduleAction(string $name): ?Action
    {
        return ($this->moduleActions()[$name] ?? null)?->size('sm');
    }

    /** @return array<string, Action> */
    private function moduleActions(): array
    {
        $list = [
            Action::make('installMail')->busyWhile(['mail-install', 'mail.uninstall'])
                ->label(__('Nainstalovat poštu (schránky)'))
                ->icon('outline:inbox-stack')
                ->visible(fn () => ! isset($this->backgroundJobs['mail-install']) && ! app(ManageMailHosting::class)->installed())
                ->requiresConfirmation()
                ->modalDescription(__('Doinstaluje Dovecot (IMAP, POP3, Sieve) a Rspamd (antispam), otevře porty 25, 465, 587, 993, 995 a 4190 a Postfix začne přijímat poštu pro přidané domény. Trvá pár minut.'))
                ->action(function () {
                    try {
                        $this->startBackgroundJob('mail-install', app(ManageMailHosting::class)->install(), [
                            'title' => __('Instalace pošty (schránky)'),
                            'done' => __('Pošta nainstalována'),
                            'body' => __('Přidejte domény v Pošta → Domény a schránky.'),
                        ]);
                    } catch (AgentException $e) {
                        Toast::error(__('Instalace selhala'), $e->getMessage());
                    }
                }),
            Action::make('installPython')->busyWhile(['python.*'])
                ->label(fn () => $this->pythonVersions() === [] ? __('Nainstalovat Python') : __('Přidat verzi Pythonu'))
                ->icon('outline:command-line')
                ->visible(fn () => $this->installablePython() !== [])
                ->modalDescription(__('Stáhne uv (správce Pythonu od Astralu, ověřený otiskem) a zvolenou verzi CPythonu do /opt/uv/python. Pak půjde zakládat weby v režimu Python (Django, Flask, FastAPI). Trvá zhruba minutu.'))
                ->form(fn () => [
                    Select::make('version')->label(__('Verze'))->options($this->installablePython())
                        ->default(array_key_first($this->installablePython()))->required()
                        ->rules([fn () => 'in:'.implode(',', array_keys($this->installablePython()))])
                        ->live()->helperText(fn ($get = null) => $get === null ? null : RuntimeLifecycle::warning('python', $get('version'))),
                ])
                ->action(function (array $data) {
                    try {
                        app(ManagePython::class)->install((string) $data['version']);
                    } catch (AgentException $e) {
                        Toast::error(__('Instalace selhala'), $e->getMessage());
                    }
                    $this->loadBackgroundJobs();
                }),
            Action::make('installNode')->busyWhile(['node'])
                ->label(__('Přidat verzi Node.js'))
                ->icon('outline:plus')
                ->visible(fn () => ManageNode::installable($this->nodeVersions()) !== [])
                ->modalDescription(__('Stáhne nejnovější vydání zvolené řady LTS přes fnm do /opt/fnm. Řady označené EOL už nemají bezpečnostní podporu. Weby ji pak zvolí v Nastavení → Běh a PHP → Verze.'))
                ->form(fn () => [
                    Select::make('version')->label(__('Verze'))->required()
                        ->options(collect(ManageNode::installable($this->nodeVersions()))->mapWithKeys(fn ($v) => [$v => $this->supportLabel('node', $v, "Node.js {$v}")])->all())
                        ->default(ManageNode::installable($this->nodeVersions())[0] ?? null)
                        ->rules([fn () => 'in:'.implode(',', ManageNode::installable($this->nodeVersions()))])
                        ->live()->helperText(fn ($get = null) => $get === null ? null : RuntimeLifecycle::warning('node', $get('version'))),
                ])
                ->action(function (array $data) {
                    try {
                        app(ManageNode::class)->install((string) $data['version']);
                    } catch (AgentException $e) {
                        Toast::error(__('Instalace selhala'), $e->getMessage());
                    }
                    $this->loadBackgroundJobs();
                }),
            Action::make('moveNodeSites')
                ->label(__('Převést weby'))
                ->icon('outline:arrows-right-left')
                ->color('gray')
                ->visible(fn () => $this->nodeSites() !== [] && count($this->nodeVersions()) > 1)
                ->modalHeading(__('Převést weby na jinou verzi Node.js'))
                ->modalDescription(__('Proces každého webu se restartuje na zvolené verzi (krátký výpadek).'))
                ->form(fn () => [
                    Select::make('from')->label(__('Z verze'))->required()->live()->default(array_key_first($this->nodeSites()))
                        ->options(collect($this->nodeSites())->map(fn (array $sites, $v) => $this->supportLabel('node', (string) $v, "Node.js {$v}").' · '.implode(', ', array_slice($sites, 0, 5)).(count($sites) > 5 ? ' …' : ''))->all())
                        ->rules([fn () => 'in:'.implode(',', array_keys($this->nodeSites()))]),
                    Select::make('to')->label(__('Na verzi'))->required()->default(last($this->nodeVersions()))
                        ->options(collect($this->nodeVersions())->reverse()->mapWithKeys(fn ($v) => [$v => $this->supportLabel('node', $v, "Node.js {$v}")])->all())
                        ->rules(fn ($get) => ['in:'.implode(',', array_diff($this->nodeVersions(), [(string) $get('from')]))]),
                ])
                ->modalSubmitActionLabel(__('Převést'))
                ->action(function (array $data) {
                    $moved = app(ManageNode::class)->moveSites((string) $data['from'], (string) $data['to']);
                    Toast::success(__('Převod webů spuštěn'), __(':count webů přechází na :to.', ['count' => count($moved), 'to' => 'Node.js '.$data['to']]));
                }),
            Action::make('removeNode')->busyWhile(['node'])
                ->label(__('Odebrat verzi Node.js'))
                ->icon('outline:trash')
                ->color('gray')
                ->visible(fn () => ManageNode::removable($this->nodeVersions()) !== [])
                ->modalDescription(__('Smaže zvolenou verzi Node.js. Nabízí jen verze, které žádný web nepoužívá; nejnovější zůstává (používají ji shelly webů a sestavení panelu).'))
                ->form(fn () => [
                    Select::make('version')->label(__('Verze'))->required()
                        ->options(collect(ManageNode::removable($this->nodeVersions()))->mapWithKeys(fn ($v) => [$v => $this->supportLabel('node', $v, "Node.js {$v}")])->all())
                        ->rules([fn () => 'in:'.implode(',', ManageNode::removable($this->nodeVersions()))]),
                ])
                ->action(fn (array $data) => $this->runModuleTask(fn () => app(ManageNode::class)->remove((string) $data['version']), __('Odebrání nejde'))),
            Action::make('upgradePython')->busyWhile(['python.*'])
                ->label(__('Aktualizovat Python'))
                ->icon('outline:arrow-path')
                ->color('gray')
                ->visible(fn () => $this->pythonVersions() !== [])
                ->modalDescription(__('Stáhne nejnovější opravné vydání zvolené verze (např. 3.13.5 → 3.13.18, bezpečnostní opravy). Virtualenvy webů zůstanou, weby na této verzi se restartují na nový interpret (krátce přeruší spojení) a staré sestavení se smaže.'))
                ->form(fn () => [
                    Select::make('version')->label(__('Verze'))
                        ->options(array_combine($this->pythonVersions(), $this->pythonLabels()))
                        ->default($this->pythonVersions()[0] ?? null)->required()
                        ->rules([fn () => 'in:'.implode(',', $this->pythonVersions())]),
                ])
                ->action(function (array $data) {
                    try {
                        app(ManagePython::class)->upgrade((string) $data['version']);
                    } catch (AgentException $e) {
                        Toast::error(__('Aktualizace selhala'), $e->getMessage());
                    }
                    $this->loadBackgroundJobs();
                }),
            Action::make('installRabbitMQ')->busyWhile(['rabbitmq.install', 'rabbitmq.uninstall'])
                ->label(__('Nainstalovat RabbitMQ'))
                ->icon('outline:queue-list')
                ->visible(fn () => ! isset($this->backgroundJobs['rabbitmq']) && ! app(ManageRabbitMQ::class)->installed())
                ->requiresConfirmation()
                ->modalDescription(__('Fronta zpráv z balíčku Debianu, jen na tomto serveru (127.0.0.1). Každý web, který ji zapne, dostane vlastní virtuální host a uživatele, který smí jen do něj; údaje se zapíšou do .env webu.'))
                ->action(fn () => $this->runModuleTask(fn () => app(ManageRabbitMQ::class)->install(), __('Instalace selhala'))),
            Action::make('uninstallRabbitMQ')->busyWhile(['rabbitmq.install', 'rabbitmq.uninstall'])
                ->label(__('Odinstalovat RabbitMQ'))
                ->icon('outline:trash')
                ->color('danger')
                ->visible(fn () => ! isset($this->backgroundJobs['rabbitmq']) && app(ManageRabbitMQ::class)->installed())
                ->requiresConfirmation()
                ->modalDescription(__('Odebere RabbitMQ i se všemi frontami. Jde jen tehdy, když ho žádný web nepoužívá.'))
                ->action(fn () => $this->runModuleTask(fn () => app(ManageRabbitMQ::class)->uninstall(), __('Odinstalace nejde'))),
            Action::make('installMeilisearch')->busyWhile(['meilisearch.install', 'meilisearch.uninstall'])
                ->label(fn () => app(ManageMeilisearch::class)->installed() ? __('Aktualizovat Meilisearch') : __('Nainstalovat Meilisearch'))
                ->icon('outline:magnifying-glass')
                ->visible(fn () => ! isset($this->backgroundJobs['meilisearch']))
                ->requiresConfirmation()
                ->modalDescription(__('Oficiální Meilisearch (MIT) z GitHubu, ověřený podle SHA-256, který GitHub k vydání zveřejňuje. Každý web, který ho zapne, má vlastní instanci pod svým uživatelem, s klíčem a limitem paměti; nainstalovaný už se tím aktualizuje na nejnovější vydání a weby se restartují.'))
                ->action(fn () => $this->runModuleTask(fn () => app(ManageMeilisearch::class)->install(), __('Instalace selhala'))),
            Action::make('uninstallMeilisearch')->busyWhile(['meilisearch.install', 'meilisearch.uninstall'])
                ->label(__('Odinstalovat Meilisearch'))
                ->icon('outline:trash')
                ->color('danger')
                ->visible(fn () => ! isset($this->backgroundJobs['meilisearch']) && app(ManageMeilisearch::class)->installed())
                ->requiresConfirmation()
                ->modalDescription(__('Odebere program Meilisearch. Jde jen tehdy, když ho žádný web nepoužívá.'))
                ->action(fn () => $this->runModuleTask(fn () => app(ManageMeilisearch::class)->uninstall(), __('Odinstalace nejde'))),
            Action::make('installOpenSearch')->busyWhile(['opensearch.install', 'opensearch.uninstall'])
                ->label(__('Nainstalovat OpenSearch'))
                ->icon('outline:magnifying-glass-circle')
                ->visible(fn () => ! isset($this->backgroundJobs['opensearch']) && ! app(ManageOpenSearch::class)->installed())
                ->modalDescription(__('OpenSearch (Apache 2.0) z oficiálního repozitáře, jeden server jen na 127.0.0.1. Každý web, který ho zapne, dostane vlastního uživatele s přístupem jen ke svým indexům. Java potřebuje pevný díl paměti: zvolte, kolik mu dát.'))
                ->form([Select::make('heap')->label(__('Paměť pro OpenSearch'))->required()->default('1024')->rules([Options::rule()])
                    ->options(collect(ManageOpenSearch::HEAP)->mapWithKeys(fn ($mb) => [(string) $mb => $mb.' MB'])->all())
                    ->helperText(__('Na celý server; běží trvale. Pro pár menších webů stačí 1 GB.'))])
                ->modalSubmitActionLabel(__('Nainstalovat'))
                ->action(fn (array $data) => $this->runModuleTask(fn () => app(ManageOpenSearch::class)->install((int) $data['heap']), __('Instalace selhala'))),
            Action::make('uninstallOpenSearch')->busyWhile(['opensearch.install', 'opensearch.uninstall'])
                ->label(__('Odinstalovat OpenSearch'))
                ->icon('outline:trash')
                ->color('danger')
                ->visible(fn () => ! isset($this->backgroundJobs['opensearch']) && app(ManageOpenSearch::class)->installed())
                ->requiresConfirmation()
                ->modalDescription(__('Odebere OpenSearch i se všemi indexy. Jde jen tehdy, když ho žádný web nepoužívá.'))
                ->action(fn () => $this->runModuleTask(fn () => app(ManageOpenSearch::class)->uninstall(), __('Odinstalace nejde'))),
            Action::make('installTypesense')->busyWhile(['typesense.install', 'typesense.uninstall'])
                ->label(fn () => app(ManageTypesense::class)->installed() ? __('Aktualizovat Typesense') : __('Nainstalovat Typesense'))
                ->icon('outline:magnifying-glass')
                ->visible(fn () => ! isset($this->backgroundJobs['typesense']))
                ->requiresConfirmation()
                ->modalDescription(__('Oficiální Typesense (GPL-3.0) z dl.typesense.org, ověřený podle SHA-256, který WSPanel ke své verzi připíná. Každý web, který ho zapne, má vlastní instanci pod svým uživatelem, s klíčem a limitem paměti; nainstalovaný se tím aktualizuje na verzi tohoto WSPanelu a weby se restartují.'))
                ->action(fn () => $this->runModuleTask(fn () => app(ManageTypesense::class)->install(), __('Instalace selhala'))),
            Action::make('uninstallTypesense')->busyWhile(['typesense.install', 'typesense.uninstall'])
                ->label(__('Odinstalovat Typesense'))
                ->icon('outline:trash')
                ->color('danger')
                ->visible(fn () => ! isset($this->backgroundJobs['typesense']) && app(ManageTypesense::class)->installed())
                ->requiresConfirmation()
                ->modalDescription(__('Odebere program Typesense. Jde jen tehdy, když ho žádný web nepoužívá.'))
                ->action(fn () => $this->runModuleTask(fn () => app(ManageTypesense::class)->uninstall(), __('Odinstalace nejde'))),
            Action::make('installPgvector')->busyWhile(['pgvector.install', 'pgvector.uninstall'])
                ->label(__('Nainstalovat pgvector'))
                ->icon('outline:cube-transparent')
                ->visible(fn () => ! isset($this->backgroundJobs['pgvector']) && ($this->pgvector()['postgresql'] ?? false) && ! app(ManagePgvector::class)->installed())
                ->requiresConfirmation()
                ->modalDescription(__('Balíček pgvector z Debianu pro PostgreSQL tohoto serveru. Databáze ho pak zapne v Databáze → pgvector.'))
                ->action(fn () => $this->runModuleTask(fn () => app(ManagePgvector::class)->install(), __('Instalace selhala'))),
            Action::make('uninstallPgvector')->busyWhile(['pgvector.install', 'pgvector.uninstall'])
                ->label(__('Odinstalovat pgvector'))
                ->icon('outline:trash')
                ->color('danger')
                ->visible(fn () => ! isset($this->backgroundJobs['pgvector']) && app(ManagePgvector::class)->installed())
                ->requiresConfirmation()
                ->modalDescription(__('Odebere balíček pgvector. Jde jen tehdy, když ho žádná databáze nepoužívá.'))
                ->action(fn () => $this->runModuleTask(fn () => app(ManagePgvector::class)->uninstall(), __('Odinstalace nejde'))),
            Action::make('installCups')->busyWhile(['cups.install', 'cups.uninstall'])
                ->label(__('Nainstalovat tisk (CUPS)'))
                ->icon('outline:printer')
                ->visible(fn () => ! isset($this->backgroundJobs['cups']) && ! app(ManageCups::class)->installed())
                ->requiresConfirmation()
                ->modalDescription(__('Tiskový server CUPS z balíčků Debianu, bez ovladačů (síťové tiskárny s IPP Everywhere je nepotřebují). Naslouchá jen na tomto serveru; sdílení do kancelářské sítě zapnete v Server → Tisk. Weby tisknou jen na tiskárny, které jim přidělíte.'))
                ->action(fn () => $this->runModuleTask(fn () => app(ManageCups::class)->install(), __('Instalace selhala'))),
            Action::make('uninstallCups')->busyWhile(['cups.install', 'cups.uninstall'])
                ->label(__('Odinstalovat tisk (CUPS)'))
                ->icon('outline:trash')
                ->color('danger')
                ->visible(fn () => ! isset($this->backgroundJobs['cups']) && app(ManageCups::class)->installed())
                ->requiresConfirmation()
                ->modalDescription(__('Odebere CUPS se všemi tiskárnami a frontami. Jde jen tehdy, když žádný web nemá přidělenou tiskárnu.'))
                ->action(fn () => $this->runModuleTask(fn () => app(ManageCups::class)->uninstall(), __('Odinstalace nejde'))),
            Action::make('installXhprof')->busyWhile(['xhprof.install', 'xhprof.uninstall'])
                ->label(__('Nainstalovat XHProf + XHGui'))
                ->icon('outline:chart-bar')
                ->visible(fn () => ! app(ManageXhprof::class)->installed())
                ->requiresConfirmation()
                ->modalDescription(__('Profilování PHP: rozšíření XHProf pro všechny verze PHP a XHGui pro prohlížení výsledků. Zapíná se u každého webu zvlášť (Nastavení → Výkon a ladění → XHProf), načte se jen do poolu webů, které ho mají zapnuté.'))
                ->action(function () {
                    try {
                        app(ManageXhprof::class)->install();
                    } catch (AgentException $e) {
                        Toast::error(__('Instalace selhala'), $e->getMessage());
                    }
                    $this->loadBackgroundJobs();
                }),
            Action::make('uninstallMail')->busyWhile(['mail-install', 'mail.uninstall'])
                ->label(__('Odinstalovat poštu'))
                ->icon('outline:trash')
                ->color('gray')
                ->visible(fn () => ! isset($this->backgroundJobs['mail-install']) && app(ManageMailHosting::class)->installed())
                ->requiresConfirmation()
                ->modalDescription(__('Odebere Dovecot, Rspamd a webmail a zavře porty 25, 465, 587, 993, 995 a 4190. Jde jen tehdy, když nezbývá žádná poštovní doména (Pošta → Domény). Weby dál odesílají poštu přes Postfix.'))
                ->action(fn () => $this->runModuleTask(fn () => app(ManageMailHosting::class)->uninstall(), __('Odinstalace nejde'))),
            Action::make('installDns')->busyWhile(['dns.install', 'dns.uninstall'])
                ->label(__('Nainstalovat DNS server'))
                ->icon('outline:globe-alt')
                ->visible(fn () => ! isset($this->backgroundJobs['dns']) && ! $this->dnsLocal())
                ->requiresConfirmation()
                ->modalDescription(__('Nainstaluje PowerDNS (jen autoritativní, žádný překlad cizích domén) a otevře port 53 (TCP i UDP). Zóny pak přidáte v menu Síť → DNS. Trvá zhruba minutu.'))
                ->action(fn () => $this->runModuleTask(fn () => app(ManageDnsServer::class)->install(), __('Instalace selhala'))),
            Action::make('uninstallDns')->busyWhile(['dns.install', 'dns.uninstall'])
                ->label(__('Odinstalovat DNS server'))
                ->icon('outline:trash')
                ->color('gray')
                ->visible(fn () => ! isset($this->backgroundJobs['dns']) && $this->dnsLocal())
                ->requiresConfirmation()
                ->modalDescription(__('Odebere PowerDNS a zavře port 53. Jde jen tehdy, když na serveru nezbývá žádná DNS zóna (Síť → DNS); zóny v Cloudflare zůstávají.'))
                ->action(fn () => $this->runModuleTask(fn () => app(ManageDnsServer::class)->uninstall(), __('Odinstalace nejde'))),
            Action::make('installValkey')->busyWhile(['kv.install', 'kv.uninstall'])
                ->label(__('Nainstalovat Valkey'))
                ->icon('outline:bolt')
                ->visible(fn () => ! isset($this->backgroundJobs['kv']) && ! app(ManageKeyValue::class)->installed('valkey'))
                ->requiresConfirmation()
                ->modalDescription(__('Doinstaluje Valkey z Debianu (licence BSD; jen programy, sdílený server zůstane vypnutý). Weby, které ho zvolí, mají vlastní server pod svým uživatelem, s heslem a limitem paměti.'))
                ->action(fn () => $this->runModuleTask(fn () => app(ManageKeyValue::class)->install('valkey'), __('Instalace selhala'))),
            Action::make('uninstallValkey')->busyWhile(['kv.install', 'kv.uninstall'])
                ->label(__('Odinstalovat Valkey'))
                ->icon('outline:trash')
                ->color('gray')
                ->visible(fn () => ! isset($this->backgroundJobs['kv']) && count(app(ManageKeyValue::class)->available()) > 1 && app(ManageKeyValue::class)->installed('valkey'))
                ->requiresConfirmation()
                ->modalDescription(__('Odebere Valkey. Jde jen tehdy, když ho žádný web nepoužívá (přepněte je na druhý server) a druhý zůstane nainstalovaný. Antispam pošty se na něj přesune a jeho statistiky se začnou učit znovu.'))
                ->action(fn () => $this->runModuleTask(fn () => app(ManageKeyValue::class)->uninstall('valkey'), __('Odinstalace nejde'))),
            Action::make('installRedis')->busyWhile(['kv.install', 'kv.uninstall'])
                ->label(__('Nainstalovat Redis 8'))
                ->icon('outline:bolt')
                ->visible(fn () => ! isset($this->backgroundJobs['kv']) && ! app(ManageKeyValue::class)->installed('redis'))
                ->requiresConfirmation()
                ->modalDescription(__('Doinstaluje oficiální Redis 8 z packages.redis.io (jen programy, sdílený server zůstane vypnutý). Weby, které ho zvolí, mají vlastní server pod svým uživatelem, s heslem a limitem paměti, navíc moduly JSON, Search, TimeSeries a Bloom.'))
                ->action(fn () => $this->runModuleTask(fn () => app(ManageKeyValue::class)->install('redis'), __('Instalace selhala'))),
            Action::make('uninstallRedis')->busyWhile(['kv.install', 'kv.uninstall'])
                ->label(__('Odinstalovat Redis 8'))
                ->icon('outline:trash')
                ->color('gray')
                ->visible(fn () => ! isset($this->backgroundJobs['kv']) && count(app(ManageKeyValue::class)->available()) > 1 && app(ManageKeyValue::class)->installed('redis'))
                ->requiresConfirmation()
                ->modalDescription(__('Odebere Redis 8. Jde jen tehdy, když ho žádný web nepoužívá (přepněte je na druhý server) a druhý zůstane nainstalovaný. Antispam pošty se na něj přesune a jeho statistiky se začnou učit znovu.'))
                ->action(fn () => $this->runModuleTask(fn () => app(ManageKeyValue::class)->uninstall('redis'), __('Odinstalace nejde'))),
            Action::make('uninstallXhprof')->busyWhile(['xhprof.install', 'xhprof.uninstall'])
                ->label(__('Odinstalovat XHProf'))
                ->icon('outline:trash')
                ->color('gray')
                ->visible(fn () => ! isset($this->backgroundJobs['xhprof']) && app(ManageXhprof::class)->installed())
                ->requiresConfirmation()
                ->modalDescription(__('Odebere rozšíření XHProf ze všech verzí PHP a XHGui. Jde jen tehdy, když žádný web nemá profilování zapnuté.'))
                ->action(fn () => $this->runModuleTask(fn () => app(ManageXhprof::class)->uninstall(), __('Odinstalace nejde'))),
            Action::make('removePython')->busyWhile(['python.*'])
                ->label(__('Odinstalovat verzi Pythonu'))
                ->icon('outline:trash')
                ->color('gray')
                ->visible(fn () => ! isset($this->backgroundJobs['python']) && $this->pythonVersions() !== [])
                ->modalDescription(__('Smaže zvolenou verzi Pythonu; s poslední verzí odejde i uv. Jde jen tehdy, když na ní neběží žádný web.'))
                ->form(fn () => [
                    Select::make('version')->label(__('Verze'))
                        ->options(array_combine($this->pythonVersions(), $this->pythonLabels()))
                        ->default($this->pythonVersions()[0] ?? null)->required()
                        ->rules([fn () => 'in:'.implode(',', $this->pythonVersions())]),
                ])
                ->action(fn (array $data) => $this->runModuleTask(fn () => app(ManagePython::class)->remove((string) $data['version']), __('Odinstalace nejde'))),
            Action::make('twoFactor')
                ->label(__('Dvoufázové přihlášení'))
                ->icon('outline:lock-closed')
                ->color('gray')
                ->modalDescription(__('Kdo musí mít zapnuté dvoufázové přihlášení (aplikace v telefonu). Uživatel bez něj se po přihlášení dostane jen do profilu, kde si ho nastaví.'))
                ->fillFormUsing(fn () => ['policy' => (string) (Setting::get(EnsureTwoFactor::SETTING) ?? 'none')])
                ->form([
                    Radio::make('policy')->label(__('Vyžadovat'))->options(['none' => __('Nikoho'), 'clients' => __('Klienty'), 'all' => __('Všechny (i správce)')])
                        ->rules(['in:none,clients,all'])->required(),
                ])
                ->action(function (array $data) {
                    Setting::put(EnsureTwoFactor::SETTING, $data['policy']);
                    Toast::success(__('Uloženo'));
                }),
            Action::make('enableGames')
                ->label(__('Zapnout herní servery'))
                ->icon('outline:puzzle-piece')
                ->visible(fn () => ! Features::games())
                ->requiresConfirmation()
                ->modalDescription(__('V menu Hosting přibudou Herní servery (Minecraft, Factorio). Na server se zatím nic neinstaluje: Java a server hry se stáhnou až s prvním herním serverem.'))
                ->action(function () {
                    Features::setGames(true);
                    Toast::success(__('Herní servery zapnuty'));
                    $this->redirect(self::url());
                }),
            Action::make('disableGames')
                ->label(__('Vypnout herní servery'))
                ->icon('outline:puzzle-piece')
                ->color('gray')
                ->visible(fn () => Features::games())
                ->requiresConfirmation()
                ->action(function () {
                    if (GameServer::acrossClients()->exists()) {
                        Toast::error(__('Nejde vypnout'), __('Nejdřív smažte všechny herní servery (Hosting → Herní servery).'));

                        return;
                    }
                    Features::setGames(false);
                    Toast::success(__('Herní servery vypnuty'));
                    $this->redirect(self::url());
                }),
            Action::make('enableMobile')
                ->label(__('Zapnout mobilní aplikaci'))
                ->icon('outline:device-phone-mobile')
                ->visible(fn () => ! Features::mobile())
                ->requiresConfirmation()
                ->modalDescription(__('V menu účtu přibude Mobilní aplikace, kde si každý uživatel připojí svůj telefon QR kódem. API aplikace je dostupné jen tam, kde je dostupný panel.'))
                ->action(function () {
                    Features::setMobile(true);
                    Toast::success(__('Mobilní aplikace zapnuta'));
                    $this->redirect(self::url());
                }),
            Action::make('mobilePush')
                ->label(__('Notifikace do telefonu'))
                ->icon('outline:bell-alert')
                ->color('gray')
                ->visible(fn () => Features::mobile())
                ->modalDescription(__('Notifikace doručuje Apple a smí mu je předat jen vydavatel aplikace přes svou předávací službu. Panel jí posílá obsah zašifrovaný klíčem telefonu, přečíst ho nemůže. Panel jen odesílá ven, zvenku dostupný být nemusí.'))
                ->fillFormUsing(fn () => ['url' => PushRelay::url()])
                ->form([
                    TextInput::make('url')->label(__('Adresa předávací služby'))->placeholder('https://push.example.com')->maxLength(255)
                        ->helperText(__('Jen HTTPS; adresu uvádí vydavatel aplikace. Prázdné = vypnuto. Po změně se telefony přihlásí znovu, až v nich aplikaci otevřete.'))
                        ->rules(['nullable', function (string $attribute, mixed $value, \Closure $fail): void {
                            if (is_string($value) && $value !== '' && MonitoringExport::address($value) === null) {
                                $fail(__('Zadejte adresu začínající https://, bez přihlašovacích údajů a parametrů.'));
                            }
                        }]),
                ])
                ->action(function (array $data) {
                    $url = trim((string) ($data['url'] ?? ''));
                    PushRelay::configure($url === '' ? null : $url);
                    Toast::success($url === '' ? __('Notifikace do telefonu vypnuty') : __('Notifikace do telefonu zapnuty'));
                }),
            Action::make('disableMobile')
                ->label(__('Vypnout mobilní aplikaci'))
                ->icon('outline:device-phone-mobile')
                ->color('gray')
                ->visible(fn () => Features::mobile())
                ->requiresConfirmation()
                ->modalDescription(__('Připojené telefony se k panelu nedostanou, dokud modul znovu nezapnete.'))
                ->action(function () {
                    Features::setMobile(false);
                    Toast::success(__('Mobilní aplikace vypnuta'));
                    $this->redirect(self::url());
                }),
            Action::make('enableClients')
                ->label(__('Zapnout klienty a balíčky'))
                ->icon('outline:user-group')
                ->visible(fn () => ! Features::clients())
                ->requiresConfirmation()
                ->modalDescription(__('V menu Hosting přibudou Klienti a Balíčky; weby, databáze a DNS zóny pak můžete přidělovat klientům, kteří se přihlásí jen ke svým věcem.'))
                ->action(function () {
                    Features::setClients(true);
                    Toast::success(__('Klienti a balíčky zapnuty'));
                    $this->redirect(self::url());
                }),
            Action::make('disableClients')
                ->label(__('Vypnout klienty a balíčky'))
                ->icon('outline:user-group')
                ->color('gray')
                ->visible(fn () => Features::clients())
                ->requiresConfirmation()
                ->action(function () {
                    if (Client::query()->exists()) {
                        Toast::error(__('Nejde vypnout'), __('Nejdřív smažte všechny klienty (Hosting → Klienti).'));

                        return;
                    }
                    Features::setClients(false);
                    Toast::success(__('Klienti a balíčky vypnuty'));
                    $this->redirect(self::url());
                }),
        ];

        return collect($list)->keyBy(fn (Action $a) => $a->getName())->all();
    }
}

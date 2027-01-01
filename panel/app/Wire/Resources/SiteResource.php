<?php

namespace App\Wire\Resources;

use App\Actions\Server\ManageKeyValue;
use App\Actions\Sites\CreateSite;
use App\Actions\Sites\SetUpNewSite;
use App\Enums\SshAccess;
use App\Exceptions\LimitReachedException;
use App\Livewire\Sites\CreateSitePage;
use App\Livewire\Sites\ListSites;
use App\Livewire\Sites\SiteBackups;
use App\Livewire\Sites\SiteConsole;
use App\Livewire\Sites\SiteDeploy;
use App\Livewire\Sites\SiteDiagnosticsPage;
use App\Livewire\Sites\SiteDns;
use App\Livewire\Sites\SiteEnvironment;
use App\Livewire\Sites\SiteErrorsPage;
use App\Livewire\Sites\SiteFiles;
use App\Livewire\Sites\SiteKeyValue;
use App\Livewire\Sites\SiteMail;
use App\Livewire\Sites\SiteProfilingPage;
use App\Livewire\Sites\SiteSettings;
use App\Livewire\Sites\SiteTracingPage;
use App\Livewire\Sites\SiteTrafficPage;
use App\Livewire\Sites\ViewSite;
use App\Models\Client;
use App\Models\Service;
use App\Models\Site;
use App\Services\Agent\AgentException;
use App\Services\Agent\SystemInfo;
use App\Support\AgentTasks;
use App\Support\Lang;
use App\Wire\Sites\SiteActions;
use App\Wire\Sites\SiteFields;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use NyonCode\WireCore\Actions\ActionGroup;
use NyonCode\WireCore\Core\Resources\Concerns\DescribesRecords;
use NyonCode\WireCore\Core\Resources\Contracts\DescribesResource;
use NyonCode\WireCore\Core\Resources\Contracts\ProvidesNavigation;
use NyonCode\WireCore\Core\Resources\Navigation\NavigationItem;
use NyonCode\WireCore\Foundation\Routing\Contracts\ProvidesPages;
use NyonCode\WireCore\Foundation\Routing\RoutePage;
use NyonCode\WireCore\Foundation\Schema\Section;
use NyonCode\WireCore\GlobalSearch\Contracts\GloballySearchable;
use NyonCode\WireCore\GlobalSearch\GlobalSearchResult;
use NyonCode\WireForms\Contracts\ProvidesResourceForm;
use NyonCode\WireForms\Forms\Form;
use NyonCode\WirePanels\Resources\Contracts\ProvidesResourceTable;
use NyonCode\WireTable\Columns\BadgeColumn;
use NyonCode\WireTable\Columns\TextColumn;
use NyonCode\WireTable\Table;

final class SiteResource implements DescribesResource, GloballySearchable, ProvidesNavigation, ProvidesPages, ProvidesResourceForm, ProvidesResourceTable
{
    use DescribesRecords;

    public static function modelClass(): ?string
    {
        return Site::class;
    }

    public static function key(): string
    {
        return 'sites';
    }

    public static function label(): string
    {
        return __('Web');
    }

    public static function pluralLabel(): string
    {
        return __('Weby');
    }

    public static function pages(): array
    {
        return [
            'index' => ListSites::class,
            'create' => CreateSitePage::class,
            'view' => RoutePage::make(ViewSite::class)->label(__('Přehled'))->icon('outline:squares-2x2')->sort(10),
            'deploy' => RoutePage::make(SiteDeploy::class)->uri('{record}/deploy')->label(__('Deploy'))->icon('outline:rocket-launch')->sort(20),
            'files' => RoutePage::make(SiteFiles::class)->uri('{record}/files')->label(__('Soubory'))->icon('outline:folder')->sort(30),
            'backups' => RoutePage::make(SiteBackups::class)->uri('{record}/backups')->label(__('Zálohy'))->icon('outline:archive-box')->sort(40),
            'mail' => RoutePage::make(SiteMail::class)->uri('{record}/mail')->label(__('Pošta'))->icon('outline:envelope')->sort(45),
            'dns' => RoutePage::make(SiteDns::class)->uri('{record}/dns')->label('DNS')->icon('outline:server')->sort(47),
            'console' => RoutePage::make(SiteConsole::class)->uri('{record}/console')->label(__('Konzole'))->icon('outline:command-line')->sort(27),
            'valkey' => RoutePage::make(SiteKeyValue::class)->uri('{record}/valkey')->label(__('Valkey'))->icon('outline:cube-transparent')->sort(35),
            'environment' => RoutePage::make(SiteEnvironment::class)->uri('{record}/environment')->label(__('Prostředí'))->icon('outline:variable')->sort(25),
            'traffic' => RoutePage::make(SiteTrafficPage::class)->uri('{record}/traffic')->label(__('Návštěvnost'))->icon('outline:chart-bar-square')->sort(50),
            'errors' => RoutePage::make(SiteErrorsPage::class)->uri('{record}/errors')->label(__('Chyby'))->icon('outline:exclamation-triangle')->sort(52),
            'tracing' => RoutePage::make(SiteTracingPage::class)->uri('{record}/tracing')->label(__('Trasování'))->icon('outline:queue-list')->sort(57),
            'profiling' => RoutePage::make(SiteProfilingPage::class)->uri('{record}/profiling')->label(__('Profilování'))->icon('outline:fire')->sort(56),
            'diagnostics' => RoutePage::make(SiteDiagnosticsPage::class)->uri('{record}/diagnostics')->label(__('Diagnostika'))->icon('outline:wrench-screwdriver')->sort(55),
            'settings' => RoutePage::make(SiteSettings::class)->uri('{record}/settings')->label(__('Nastavení'))->icon('outline:cog-6-tooth')->sort(90),
        ];
    }

    public static function navigation(): NavigationItem
    {
        return NavigationItem::make()->icon('outline:globe-alt')->group('hosting')->sort(10);
    }

    public static function globallySearchableAttributes(): array
    {
        return ['domain', 'system_user'];
    }

    public static function toGlobalSearchResult(object $record): GlobalSearchResult
    {
        return new GlobalSearchResult(resourceKey: self::key(), recordKey: $record->getKey(), title: $record->domain,
            subtitle: $record->framework->getLabel().' · '.$record->runtimeLabel(), icon: 'outline:globe-alt');
    }

    public function table(Table $table): Table
    {
        return $table
            ->stackedOnMobile()
            ->query(Site::query()->with(['services', 'client', 'databases']))
            ->columns([
                TextColumn::make('domain')
                    ->label(__('Web'))
                    ->searchable()
                    ->sortable()
                    ->weight('medium')
                    ->description(fn (Site $record) => $record->framework->getLabel()),
                BadgeColumn::make('state')
                    ->label(__('Stav'))
                    ->state(fn (Site $record) => $record->stateLabel())
                    ->colors(Site::stateColors())
                    ->tooltip(fn (Site $record) => $record->standsBy() ? __('Web běží na aktivním serveru. Tady se spustí, až tento server převezme provoz.') : $record->last_error ?? $record->health_error
                        ?? ($record->health_checked_at ? 'HTTP '.$record->health_status.__(', ověřeno ').$record->health_checked_at->diffForHumans() : null)),
                TextColumn::make('runtime')
                    ->label(__('Běží na'))
                    ->state(fn (Site $record) => $record->runtimeLabel())
                    ->description(fn (Site $record) => $record->mode->isApp() && $record->port ? "127.0.0.1:{$record->port}" : null),
                TextColumn::make('processes')
                    ->label(__('Procesy'))
                    ->state(function (Site $record) {
                        $services = $record->services;
                        if ($services->isEmpty()) {
                            return '—';
                        }

                        if ($services->every(fn (Service $s) => $s->isWaitingForDeploy())) {
                            return __('čekají na první deploy');
                        }
                        $failed = $services->where('active_state', 'failed')->count();

                        return $services->where('active_state', 'active')->count().' / '.$services->count().__(' běží')
                            .($failed ? ' · '.Lang::count($failed, ':count chyba', ':count chyby', ':count chyb') : '');
                    }),
                TextColumn::make('databases_list')
                    ->label(__('Databáze'))
                    ->state(fn (Site $record) => $record->databases->pluck('name')->join(', ') ?: '—')
                    ->toggleable(isToggledHiddenByDefault: true),
                BadgeColumn::make('valkey_state')
                    ->label(__('Valkey'))
                    ->state(fn (Site $record) => $record->valkey === null ? 'ne' : $record->valkey['maxmemory_mb'].' MB')
                    ->colorUsing(fn ($state) => $state === 'ne' ? 'gray' : 'success')
                    ->toggleable(isToggledHiddenByDefault: true),
                BadgeColumn::make('ssh_access')
                    ->label('SSH')
                    // "Vypnuto" beside "Běží" reads as a stopped site on a phone card, where the header is not shown.
                    ->formatStateUsing(fn ($state) => $state === SshAccess::Off ? __('bez SSH') : ($state instanceof SshAccess ? $state->getLabel() : $state))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('client.name')->label(__('Klient'))->placeholder(__('správce'))->sortable()
                    ->visible(fn () => Gate::allows('clients')),
                TextColumn::make('created_at')->label(__('Založeno'))->date('j. n. Y')->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->recordUrl(fn (Site $record) => self::url('view', $record))
            ->actions([
                SiteActions::open()->hiddenLabel()->tooltip(__('Otevřít web')),
                SiteActions::deploy()->hiddenLabel()->tooltip(__('Deploy')),
                ActionGroup::make(SiteActions::quick()),
            ])
            ->emptyState(__('Zatím žádný web'), __('Založte první web tlačítkem Nový web vpravo nahoře.'), 'outline:globe-alt')
            ->poll('30s')
            ->defaultSort('domain');
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Section::make('domain')->label(__('Doména'))->schema([SiteFields::domain(), SiteFields::tls()]),
                Section::make('runtime')->label(__('Jak web poběží'))->schema([...SiteFields::runtime(), SiteFields::workers()]),
                Section::make('database')->label(__('Databáze'))->schema(SiteFields::database())
                    ->visible(fn () => app(SystemInfo::class)->dbEngines() !== []),
                Section::make('valkey')->label(__('Valkey / Redis'))->schema(SiteFields::keyValue())
                    ->visible(fn () => app(ManageKeyValue::class)->available() !== []),
                Section::make('dns')->label(__('DNS a pošta'))->schema(SiteFields::dns()),
                Section::make('owner')->label(__('Vlastník'))->schema([SiteFields::client()])
                    ->visible(fn () => Gate::allows('clients') && Client::query()->exists()),
            ])
            ->using(function (array $data): Site {
                if (Site::hostTaken($data['domain'])) {
                    throw ValidationException::withMessages(['data.domain' => __('Web s touto doménou už existuje.')]);
                }
                try {
                    $site = app(CreateSite::class)->register($data);
                } catch (LimitReachedException|AgentException $e) {
                    throw ValidationException::withMessages(['data.domain' => $e->getMessage()]);
                }
                // The server part takes a while: in the background, shown on the site's page.
                AgentTasks::queue('site.create', [
                    'title' => __('Zakládání webu :domain', ['domain' => $site->domain]),
                    'done' => __('Web :domain založen', ['domain' => $site->domain]),
                ], SetUpNewSite::class, 'run', [$site, SiteFields::chosenWorkers($data), SetUpNewSite::queueable($data)], $site, 'site-create:'.$site->id);

                return $site->refresh();
            })
            ->successMessage(__('Web se zakládá'));
    }
}

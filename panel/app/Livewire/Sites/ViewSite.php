<?php

namespace App\Livewire\Sites;

use App\Actions\Dns\ManageSiteDns;
use App\Actions\Server\ManageMirror;
use App\Actions\Sites\ManageCompression;
use App\Actions\Sites\ManageDeploys;
use App\Actions\Sites\ManagePhpSettings;
use App\Actions\Sites\ManageSiteMirror;
use App\Actions\Sites\ManageSitePhp;
use App\Actions\Sites\ManageValkey;
use App\Actions\Sites\ManageXhprof;
use App\Actions\Sites\SiteDiagnostics;
use App\Enums\Framework;
use App\Enums\SiteMode;
use App\Enums\SshAccess;
use App\Livewire\Concerns\WatchesAgentTasks;
use App\Livewire\Sites\Concerns\OffersActiveTabs;
use App\Models\Database;
use App\Models\Deployment;
use App\Models\MailDomain;
use App\Models\Site;
use App\Models\SiteErrorIssue;
use App\Support\ServerTime;
use App\Wire\Actions\Action;
use App\Wire\Resources\DatabaseResource;
use App\Wire\Resources\SiteResource;
use App\Wire\Sites\SiteActions;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Number;
use Livewire\Attributes\Locked;
use NyonCode\WireCore\Actions\ActionGroup;
use NyonCode\WireCore\Foundation\Schema\Section;
use NyonCode\WireCore\Infolists\Components\TextEntry;
use NyonCode\WireCore\Infolists\Infolist;
use NyonCode\WirePanels\Resources\Pages\ViewPage;

/**
 * A site at a glance: what it is, how to reach it, and below it what runs
 * for it (processes) and what it wrote (logs).
 */
class ViewSite extends ViewPage
{
    use OffersActiveTabs;
    use WatchesAgentTasks;

    protected function agentTaskSubject(): ?Model
    {
        $site = $this->nativeRecord();

        return $site instanceof Site ? $site : null;
    }

    protected static ?string $resource = SiteResource::class;

    /** The release the site runs from; null when the agent did not say. */
    #[Locked]
    public ?string $currentRelease = null;

    public function mount(mixed $record = null): void
    {
        parent::mount($record);
        // Fresh deploy state for the overview (the agent is the source of truth).
        $site = $this->nativeRecord();
        if ($site instanceof Site) {
            $this->currentRelease = rescue(fn () => app(ManageDeploys::class)->history($site)['current'] ?? null, report: false);
        }
    }

    public function getTitle(): ?string
    {
        $site = $this->nativeRecord();

        return $site instanceof Site ? $site->domain : __('Web');
    }

    protected function headerActions(): array
    {
        return [
            SiteActions::open(),
            SiteActions::credentials(),
            SiteActions::deploy(),
            ActionGroup::make(SiteActions::quick())->label(__('Další'))->icon('outline:ellipsis-vertical'),
        ];
    }

    public function infolist(): Infolist
    {
        /** @var Site $site */
        $site = $this->nativeRecord();
        $zone = ManageSiteDns::zoneFor($site->domain);
        $mailDomain = MailDomain::query()->where('domain', SiteMail::mailDomainName($site))->first();
        $deploy = Deployment::query()->where('site_id', $site->id)->latest('started_at')->first();
        // Not the last deploy: that one may have failed or been rolled back.
        $running = $this->currentRelease !== null
            ? Deployment::query()->where('site_id', $site->id)->where('release', $this->currentRelease)->first()
            : null;
        $port = config('panel.ssh_port');

        return Infolist::make()->record($site)->livewireComponent($this)->schema([
            Section::make('web')->label(__('Web'))->icon('outline:globe-alt')->columns(2)->schema([
                TextEntry::make('url')->label(__('Adresa'))->state(fn () => $site->url())->copyable(),
                TextEntry::make('state')->label(__('Stav'))->state(fn () => $site->stateLabel())->badge()->color($site->stateColor())
                    ->helperText(match (true) {
                        ! $site->enabled => __('Návštěvníci vidí stránku „Web je dočasně vypnutý“.'),
                        $site->standsBy() => __('Web běží na aktivním serveru. Tady se spustí, až tento server převezme provoz.'),
                        $site->health_checked_at === null => __('Zatím neověřeno.'),
                        default => 'HTTP '.($site->health_status ?? '—').__(' · ověřeno ').$site->health_checked_at->diffForHumans()
                            .($site->health_error ? ' · '.$site->health_error : ''),
                    }),
                TextEntry::make('mirror')->label(__('Zrcadlo'))
                    ->visible(fn () => app(ManageMirror::class)->nodeId() !== null || $site->leftOutOfMirror())
                    ->state(fn () => app(ManageSiteMirror::class)->describe($site))
                    ->columnSpanFull(),
                TextEntry::make('runtime')->label(__('Běží na'))->state(fn () => $site->runtimeLabel()
                    .($site->mode->isApp() && $site->port ? " · 127.0.0.1:{$site->port}" : '')),
                TextEntry::make('framework')->label(__('Typ aplikace'))->state(fn () => $site->framework->getLabel())->badge()->color('gray'),
                TextEntry::make('system_user')->label(__('Systémový uživatel'))->copyable(),
                TextEntry::make('home')->label(__('Adresář webu'))->copyable(),
                TextEntry::make('doc_root')->label(__('Kořen webu'))->copyable()
                    ->helperText($site->framework === Framework::Php
                        ? __('Přes SFTP nahrávejte do public_html/ (vede sem).')
                        : __('current/ ukazuje na aktivní release z posledního deploye.')),
                TextEntry::make('tls')->label('HTTPS')->state(fn () => match ($site->tls_mode) {
                    'internal' => __('interní certifikační autorita'),
                    'custom' => __('vlastní certifikát'),
                    default => "Let's Encrypt",
                }),
                TextEntry::make('edge_domains')->label(__('Další domény'))
                    ->state(fn () => implode(', ', array_merge($site->edge_settings['aliases'] ?? [], array_map(fn ($d) => $d.' → '.$site->domain, $site->edge_settings['redirect_hosts'] ?? []))) ?: __('žádné (Nastavení → Domény a HTTPS)')),
                TextEntry::make('edge_protection')->label(__('Ochrana'))
                    ->state(fn () => collect([
                        ($site->edge_settings['auth_path'] ?? '') !== '' ? 'heslo na '.$site->edge_settings['auth_path'] : null,
                        ($site->edge_settings['allow_ips'] ?? []) !== [] ? 'jen z '.count($site->edge_settings['allow_ips']).' IP na '.($site->edge_settings['allow_path'] ?? '/') : null,
                        ($site->edge_settings['hsts'] ?? false) ? 'HSTS' : null,
                    ])->filter()->join(' · ') ?: __('veřejný web')),
                TextEntry::make('php_settings')->label(__('PHP nastavení'))
                    ->state(fn () => ManagePhpSettings::summary($site))
                    ->visible(! $site->mode->isApp()),
            ]),
            Section::make('access')->label(__('Přístup a služby'))->icon('outline:key')->columns(2)->schema([
                TextEntry::make('ssh_access')->label('SSH / SFTP')->state(fn () => $site->ssh_access->getLabel())->badge()->color($site->ssh_access->getColor()),
                TextEntry::make('sftp')->label(__('Připojení'))
                    ->state(fn () => $site->ssh_access === SshAccess::Off ? __('zapnete v Nastavení → Přístup') : "sftp -P {$port} {$site->sshTarget()}")
                    ->copyable($site->ssh_access !== SshAccess::Off),
                TextEntry::make('databases')->label(__('Databáze'))
                    ->state(fn () => $site->databases->map(fn (Database $d) => $d->name.' ('.$d->engine->getLabel().')')->join(', ') ?: __('žádná'))
                    ->actions($site->databases->map(fn (Database $d) => Action::make('openDb'.$d->id)
                        ->label($d->name)->icon('outline:circle-stack')->color('gray')->size('sm')
                        ->tooltip(__('Otevřít databázi ').$d->name)
                        ->url(DatabaseResource::url('view', $d)))->all()),
                TextEntry::make('valkey')->label(__('Valkey / Redis'))
                    ->state(fn () => $this->valkeyState($site))
                    ->actions($site->valkey !== null ? [
                        Action::make('valkeyBrowse')->label(__('Klíče'))->icon('outline:key')->color('gray')->size('sm')->url(SiteResource::url('valkey', $site)),
                        SiteActions::valkeyFlush()->size('sm'), SiteActions::valkeyRestart()->size('sm'),
                    ] : []),
                TextEntry::make('staging')->label(__('Staging'))
                    ->visible(fn () => $site->staging_of !== null || Site::query()->where('staging_of', $site->id)->exists())
                    ->state(fn () => $site->staging_of !== null
                        ? 'kopie webu '.(Site::query()->find($site->staging_of)?->domain ?? '?').__(' (pošta v Mailpitu, bez indexace)')
                        : 'kopie na '.Site::query()->where('staging_of', $site->id)->value('domain'))
                    ->actions(($other = $site->staging_of !== null ? Site::query()->find($site->staging_of) : Site::query()->where('staging_of', $site->id)->first())
                        ? [Action::make('openStaging')->label($other->domain)->icon('outline:beaker')->color('gray')->size('sm')->url(SiteResource::url('view', $other))] : []),
                TextEntry::make('mail')->label(__('Pošta'))
                    ->state(fn () => ($site->mail_mode === 'capture' ? __('web: zachytává se v Mailpitu') : __('web odesílá'))
                        .($mailDomain ? __(' · schránky na :domain', ['domain' => $mailDomain->domain]) : ''))
                    ->badge()->color($site->mail_mode === 'capture' ? 'warning' : 'success'),
                TextEntry::make('dns')->label('DNS')
                    ->state(fn () => $zone
                        ? __('zóna :zone · :where', ['zone' => $zone->domain, 'where' => $zone->provider->getLabel()])
                        : __('spravuje se mimo panel (co nastavit, ukáže záložka DNS)')),
                TextEntry::make('version')->label(__('Nasazená verze'))
                    ->visible($running !== null)
                    ->state(fn () => $running?->versionLabel()),
                TextEntry::make('deploy')->label(__('Poslední deploy'))
                    ->state(fn () => $deploy ? $deploy->statusLabel().' · '.$deploy->started_at?->diffForHumans() : __('zatím žádný')),
            ]),
            $this->performance($site),
        ]);
    }

    /**
     * What watches and tunes the site, each on or off at a glance with a link
     * to where it is set: its PHP (isolated or shared, own extensions), the
     * error, profiling, tracing and slow-request tools, Xdebug, the deploy
     * watch and the services it has of its own.
     */
    private function performance(Site $site): Section
    {
        $classic = $site->mode === SiteMode::Classic;
        $on = fn (bool $yes): string => $yes ? 'success' : 'gray';
        $debug = $classic ? rescue(fn () => app(SiteDiagnostics::class)->status($site), [], report: false) : [];
        $slowAfter = (int) ($debug['slow_after'] ?? 0);
        $xdebugOn = $site->xdebug_until !== null && $site->xdebug_until->isFuture();
        $errors = $site->errorsElsewhere() ? null : SiteErrorIssue::query()->where('site_id', $site->id)->where('status', 'open')->count();
        $services = collect([
            $site->meilisearch_mb !== null ? 'Meilisearch '.$site->meilisearch_mb.' MB' : null,
            $site->typesense_mb !== null ? 'Typesense '.$site->typesense_mb.' MB' : null,
            $site->opensearch ? 'OpenSearch' : null,
            $site->rabbitmq ? 'RabbitMQ' : null,
            ($site->printers ?? []) !== [] ? __('Tisk: :printers', ['printers' => implode(', ', $site->printers)]) : null,
        ])->filter();

        $link = fn (string $name, string $label, string $page, string $icon) => Action::make($name)->label($label)->icon($icon)->color('gray')->size('sm')->url(SiteResource::url($page, $site));

        return Section::make('performance')->label(__('Výkon a ladění'))->icon('outline:bolt')->columns(2)
            ->headerActions([
                $link('openPerformance', __('Výkon a chyby'), 'errors', 'outline:chart-pie'),
                $link('openSettings', __('Nastavení'), 'settings', 'outline:cog-6-tooth'),
            ])
            ->schema([
                TextEntry::make('perf_php')->label('PHP-FPM')->visible($classic)
                    ->state(fn () => $site->php_isolated ? __('izolovaný (vlastní PHP-FPM)') : __('sdílený s weby na PHP :v', ['v' => $site->php_version]))
                    ->badge()->color($site->php_isolated ? 'success' : 'gray')
                    ->helperText($site->php_isolated ? ManageSitePhp::describeLimits($site) : __('Vlastní instance s limity balíčku: Nastavení → Běh a PHP → Izolace.')),
                TextEntry::make('perf_extensions')->label(__('Rozšíření PHP'))->visible($classic)
                    ->state(fn () => ($site->php_extensions ?? []) === [] ? __('jen základní sada') : implode(', ', $site->php_extensions)),
                TextEntry::make('perf_errors')->label(__('Chyby aplikace'))
                    ->state(fn () => match ($errors) {
                        null => __('sledují se na druhém serveru'),
                        0 => __('sledují se, žádná otevřená'),
                        default => __('otevřené: :n', ['n' => $errors]),
                    })
                    ->badge()->color(match ($errors) {
                        null => 'gray',
                        0 => 'success',
                        default => 'danger',
                    }),
                TextEntry::make('perf_profiling')->label(__('Průběžné profilování'))->visible($classic)
                    ->state(fn () => $site->profile_period > 0 ? __('zapnuto, vzorek každých :ms ms', ['ms' => $site->profile_period]) : __('vypnuto'))
                    ->badge()->color($on($site->profile_period > 0)),
                TextEntry::make('perf_tracing')->label(__('Trasování'))->visible($classic)
                    ->state(fn () => match (true) {
                        $site->trace_ratio > 0 && $site->trace_slow > 0 => __(':r % požadavků a každý pomalejší než :ms ms', ['r' => $site->trace_ratio, 'ms' => $site->trace_slow]),
                        $site->trace_ratio > 0 => __(':r % požadavků', ['r' => $site->trace_ratio]),
                        $site->trace_slow > 0 => __('požadavky pomalejší než :ms ms', ['ms' => $site->trace_slow]),
                        default => __('vypnuto'),
                    })
                    ->badge()->color($on($site->trace_ratio > 0 || $site->trace_slow > 0)),
                TextEntry::make('perf_slow')->label(__('Pomalé požadavky (slowlog)'))->visible($classic)
                    ->state(fn () => isset($debug['slow_after']) ? ($slowAfter > 0 ? __('zaznamenávají se nad :s s', ['s' => $slowAfter]) : __('vypnuto')) : __('stav nezjištěn'))
                    ->badge()->color($on($slowAfter > 0)),
                TextEntry::make('perf_xdebug')->label('Xdebug')->visible($classic)
                    ->state(fn () => $xdebugOn ? __('zapnutý do :time', ['time' => $site->xdebug_until->timezone(ServerTime::zone())->format('H:i')]) : __('vypnutý'))
                    ->badge()->color($xdebugOn ? 'warning' : 'gray'),
                TextEntry::make('perf_xhprof')->label('XHProf')->visible($classic && $site->xhprof !== null)
                    ->state(fn () => ManageXhprof::describe($site))->badge()->color('success')
                    ->actions([Action::make('openXhgui')->label(__('Otevřít XHGui'))->icon('outline:chart-bar')->color('gray')->size('sm')
                        ->url(ManageXhprof::viewerUrl($site), openInNewTab: true)]),
                TextEntry::make('perf_deploy_watch')->label(__('Hlídání deployů'))
                    ->state(fn () => $site->rollback_on_regression ? __('zhoršený deploy se sám vrátí') : __('jen upozorní na zhoršení'))
                    ->badge()->color($on((bool) $site->rollback_on_regression)),
                TextEntry::make('perf_compression')->label(__('Komprese'))
                    ->state(fn () => ManageCompression::describe($site))
                    ->badge()->color(($site->edge_settings['compression'] ?? '') === 'off' ? 'gray' : 'success')
                    ->actions([Action::make('measureCompression')->label(__('Změřit'))->icon('outline:scale')->color('gray')->size('sm')
                        ->url(SiteResource::url('settings', $site, ['action' => 'compressionProbe']))]),
                TextEntry::make('perf_services')->label(__('Vyhledávání a fronty'))
                    ->state(fn () => $services->isEmpty() ? __('žádné') : $services->join(' · '))
                    ->badge()->color($on($services->isNotEmpty())),
            ]);
    }

    /** One line about the site's Valkey: memory, keys, state. */
    private function valkeyState(Site $site): string
    {
        if ($site->valkey === null) {
            return __('vypnutý (zapnete v Nastavení → Výkon a ladění)');
        }
        $s = rescue(fn () => app(ManageValkey::class)->status($site), [], report: false);
        if (($s['active'] ?? '') !== 'active') {
            return __('neběží').(isset($s['active']) ? ' ('.$s['active'].')' : '');
        }

        $server = ($s['server'] ?? $site->valkey['server'] ?? 'valkey') === 'redis' ? 'Redis' : 'Valkey';

        return $server.(isset($s['version']) ? ' '.$s['version'] : '').' · 127.0.0.1:'.($s['port'] ?? $site->valkey['port'] ?? '?').' · '.Number::fileSize($s['used_memory'] ?? 0, 1).' z '.$site->valkey['maxmemory_mb'].' MB · '
            .Number::format($s['keys'] ?? 0).__(' klíčů').($site->valkey['persist'] ? __(' · ukládá na disk') : '');
    }

    public function render(): View
    {
        $record = $this->nativeRecord();

        return view('livewire.sites.view-site', [
            'title' => $this->getTitle(),
            'breadcrumbs' => $this->breadcrumbs(),
            'headerActions' => $this->renderedHeaderActions(),
            'subNavigation' => $this->subNavigation($record),
            'site' => $record,
            'infolist' => $this->infolist(),
        ]);
    }
}

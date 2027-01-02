<?php

namespace App\Livewire\Sites;

use App\Actions\Server\ManageCups;
use App\Actions\Server\ManageMeilisearch;
use App\Actions\Server\ManageMirror;
use App\Actions\Server\ManageOpenSearch;
use App\Actions\Server\ManageRabbitMQ;
use App\Actions\Server\ManageTypesense;
use App\Actions\Sites\ManageCompression;
use App\Actions\Sites\ManagePhpProcesses;
use App\Actions\Sites\ManagePhpSettings;
use App\Actions\Sites\ManageSiteMirror;
use App\Actions\Sites\ManageSiteMounts;
use App\Actions\Sites\ManageSitePhp;
use App\Actions\Sites\ManageXhprof;
use App\Enums\SiteMode;
use App\Enums\SshAccess;
use App\Livewire\Sites\Concerns\IsSiteTab;
use App\Models\Site;
use App\Wire\Actions\Action;
use App\Wire\Resources\SiteResource;
use App\Wire\Sites\SiteActions;
use Illuminate\Support\Facades\Gate;
use NyonCode\WireCore\Foundation\Schema\Section;
use NyonCode\WireCore\Infolists\Components\TextEntry;
use NyonCode\WireCore\Infolists\Infolist;
use NyonCode\WirePanels\Resources\Pages\ViewPage;

/**
 * Everything a site is set to, one section per area, each showing its current
 * values beside the button that changes them (the same dialogs as before,
 * opened from here). A dialog has its own address too: ?action=tls opens it.
 */
class SiteSettings extends ViewPage
{
    protected static ?string $resource = SiteResource::class;

    use IsSiteTab;

    protected function tabLabel(): string
    {
        return __('Nastavení');
    }

    /** The dialogs the sections open (mounted by name against the site). */
    protected function actions(): array
    {
        return SiteActions::settings();
    }

    /**
     * A section button opening one of the dialogs; hidden where the dialog
     * itself would be (a Node site has no PHP settings, a client no owner).
     */
    private function open(string $name, string $label, Site $site, ?string $icon = null): ?Action
    {
        $action = collect(SiteActions::settings())->first(fn (Action $a) => $a->getName() === $name);
        if ($action === null || $action->isHidden($site)) {
            return null;
        }

        return Action::make('open_'.$name)->label($label)->icon($icon ?? 'outline:pencil-square')->color('gray')->size('sm')
            ->action(fn ($livewire) => $livewire->mountAction($name));
    }

    /** @param list<Action|null> $actions */
    private static function present(array $actions): array
    {
        return array_values(array_filter($actions));
    }

    /**
     * The site's disks: whether each is connected, where it is from and where
     * the app finds it.
     *
     * @return list<string>
     */
    private function mounts(Site $site): array
    {
        $mounts = app(ManageSiteMounts::class)->list($site);
        if ($mounts === []) {
            return [__('Žádný. Připojte SMB sdílení (NAS, Windows), FTP nebo SFTP server, nebo složku na dalším disku serveru: web do něj bude zapisovat jako do vlastní složky.')];
        }

        return collect($mounts)->map(function (array $m) {
            $d = $m['mount'];
            $source = ManageSiteMounts::source($d);

            return $d['name'].' · '.($m['active'] === 'active' ? __('připojeno') : __('NEPŘIPOJENO')).(($d['read_only'] ?? false) ? ' · '.__('jen čtení') : '')
                .' · '.$source.' → '.$m['path'];
        })->values()->all();
    }

    public function infolist(): Infolist
    {
        /** @var Site $site */
        $site = $this->nativeRecord();
        $edge = $site->edge_settings ?? [];
        $php = ! $site->mode->isApp();

        // Side by side where the screen allows: two columns, three on a wide one.
        return Infolist::make()->record($site)->livewireComponent($this)->columns(['default' => 1, 'lg' => 2, '2xl' => 3])->schema([
            Section::make('domains')->label(__('Domény a HTTPS'))->icon('outline:globe-alt')->columns(2)
                ->headerActions(self::present([$this->open('edge', __('Domény a přístup'), $site), $this->open('tls', 'HTTPS', $site, 'outline:lock-closed')]))
                ->schema([
                    TextEntry::make('domain')->label(__('Hlavní doména'))->copyable(),
                    TextEntry::make('tls')->label('HTTPS')->state(fn () => match ($site->tls_mode) {
                        'internal' => __('interní certifikační autorita'),
                        'custom' => __('vlastní certifikát'),
                        default => "Let's Encrypt",
                    }),
                    TextEntry::make('aliases')->label(__('Další domény'))->state(fn () => implode(', ', $edge['aliases'] ?? []) ?: __('žádné')),
                    TextEntry::make('redirect_hosts')->label(__('Přesměrované domény'))->state(fn () => implode(', ', $edge['redirect_hosts'] ?? []) ?: __('žádné')),
                    TextEntry::make('redirects')->label(__('Přesměrování cest'))->state(fn () => count($edge['redirects'] ?? []) ?: __('žádné')),
                    TextEntry::make('headers')->label(__('Hlavičky'))->state(fn () => collect([
                        ($edge['hsts'] ?? false) ? 'HSTS' : null,
                        ($edge['security_headers'] ?? false) ? __('bezpečnostní hlavičky') : null,
                        count($edge['headers'] ?? []) ? __(':n vlastních', ['n' => count($edge['headers'])]) : null,
                    ])->filter()->join(' · ') ?: __('výchozí')),
                ]),
            Section::make('access')->label(__('Přístup'))->icon('outline:key')->columns(2)
                ->headerActions(self::present([$this->open('ssh', 'SSH / SFTP', $site, 'outline:command-line'), $this->open('credentials', __('Přístupové údaje'), $site, 'outline:identification')]))
                ->schema([
                    TextEntry::make('ssh_access')->label('SSH / SFTP')->state(fn () => $site->ssh_access->getLabel())->badge()->color($site->ssh_access->getColor()),
                    TextEntry::make('ssh_login')->label(__('Přihlášení'))->state(fn () => $site->ssh_access === SshAccess::Off ? '—' : ($site->ssh_password ? __('klíč nebo heslo') : __('jen klíč'))),
                    TextEntry::make('auth')->label(__('Heslo na web'))->state(fn () => ($edge['auth_path'] ?? '') === '' ? __('bez hesla') : __('na :path (uživatel :user)', ['path' => $edge['auth_path'], 'user' => $edge['auth_user'] ?? '?'])),
                    TextEntry::make('allow_ips')->label(__('Povolené IP adresy'))->state(fn () => ($edge['allow_ips'] ?? []) === [] ? __('kdokoli') : implode(', ', $edge['allow_ips']).' · '.($edge['allow_path'] ?? '/')),
                ]),
            // Each button beside the value it changes: five in the heading did not fit beside it.
            Section::make('runtime')->label(__('Běh a PHP'))->icon('outline:cpu-chip')->columns(2)
                ->schema([
                    TextEntry::make('runtime')->label(__('Běží na'))->state(fn () => $site->runtimeLabel())
                        ->actions(self::present([$this->open('setVersion', __('Verze'), $site, 'outline:arrow-path')])),
                    TextEntry::make('framework')->label(__('Typ aplikace'))->state(fn () => $site->framework->getLabel())->badge()->color('gray')
                        ->actions(self::present([$this->open('switchMode', __('Režim'), $site, 'outline:arrows-right-left')])),
                    TextEntry::make('php_settings')->label(__('PHP nastavení'))->state(fn () => ManagePhpSettings::summary($site))->visible($php)->columnSpanFull()
                        ->actions(self::present([$this->open('phpSettings', __('Upravit'), $site, 'outline:adjustments-horizontal')])),
                    TextEntry::make('php_extensions')->label(__('Vlastní rozšíření PHP'))->visible($site->mode === SiteMode::Classic)
                        ->state(fn () => ($site->php_extensions ?? []) === [] ? __('žádná (jen základní sada pro všechny weby)') : implode(', ', $site->php_extensions))
                        ->actions(self::present([$this->open('phpExtensions', __('Rozšíření'), $site, 'outline:puzzle-piece')])),
                    TextEntry::make('php_isolated')->label(__('PHP-FPM'))->visible($site->mode === SiteMode::Classic)
                        ->state(fn () => $site->php_isolated ? __('vlastní (izolovaný)').' · '.ManageSitePhp::describeLimits($site) : __('sdílený pro PHP :v', ['v' => $site->php_version]))
                        ->actions(self::present([$this->open('isolation', __('Izolace'), $site, 'outline:shield-check')])),
                    TextEntry::make('fpm_children')->label(__('PHP procesy'))->visible($site->mode === SiteMode::Classic)
                        ->state(fn () => __('nejvýš :n najednou', ['n' => ManagePhpProcesses::effective($site)]).' · '
                            .($site->fpm_children !== null ? __('nastaveno u webu') : ((int) ($site->client?->limit('fpm_children') ?? 0) > 0 ? __('podle balíčku') : __('výchozí'))))
                        ->actions(self::present([$this->open('phpProcesses', __('Počet'), $site, 'outline:queue-list')])),
                    TextEntry::make('fpm_memory')->label(__('Paměť pro PHP procesy'))->columnSpanFull()
                        ->visible(fn () => $site->mode === SiteMode::Classic && Gate::allows('admin') && ManagePhpProcesses::warning() !== null)
                        ->state(fn () => ManagePhpProcesses::warning()),
                ]),
            Section::make('webserver')->label(__('Pravidla webserveru'))->icon('outline:code-bracket')
                ->headerActions(self::present([$this->open('webRules', __('Upravit pravidla'), $site)]))
                ->schema([
                    TextEntry::make('web_rules')->hiddenLabel()->state(fn () => trim((string) $site->web_rules) === ''
                        ? __('Žádná vlastní pravidla (přepisy, hlavičky, omezení) nad rámec výchozích.')
                        : __(':n řádků vlastních pravidel (Caddy)', ['n' => count(array_filter(explode("\n", trim((string) $site->web_rules))))])),
                ]),
            Section::make('compression')->label(__('Komprese'))->icon('outline:arrows-pointing-in')
                ->headerActions(self::present([
                    $this->open('compression', __('Nastavit'), $site, 'outline:adjustments-horizontal'),
                    $this->open('precompress', __('Předkomprimovat znovu'), $site, 'outline:arrow-path'),
                    $this->open('compressionProbe', __('Změřit'), $site, 'outline:scale'),
                ]))
                ->schema([
                    TextEntry::make('compression')->hiddenLabel()->state(fn () => ManageCompression::describe($site)),
                ]),
            Section::make('tools')->label(__('Výkon a ladění'))->icon('outline:bolt')->columns(2)
                ->schema([
                    TextEntry::make('valkey')->label(__('Valkey (Redis)'))->state(fn () => $site->valkey === null ? __('vypnutý')
                        : __(':mb MB, :policy', ['mb' => $site->valkey['maxmemory_mb'] ?? '?', 'policy' => $site->valkey['policy'] ?? '']).(($site->valkey['persist'] ?? false) ? __(' · ukládá na disk') : ''))
                        ->actions(self::present([$this->open('valkey', __('Nastavit'), $site, 'outline:server-stack')])),
                    TextEntry::make('meilisearch')->label(__('Vyhledávání (Meilisearch)'))->visible(fn () => app(ManageMeilisearch::class)->installed())
                        ->state(fn () => $site->meilisearch_mb !== null ? __('vlastní instance, :mb MB; adresa a klíč v .env', ['mb' => $site->meilisearch_mb]) : __('vypnuto'))
                        ->actions(self::present([$this->open('meilisearch', __('Nastavit'), $site, 'outline:magnifying-glass')])),
                    TextEntry::make('opensearch')->label(__('Vyhledávání (OpenSearch)'))->visible(fn () => app(ManageOpenSearch::class)->installed())
                        ->state(fn () => $site->opensearch ? __('zapnuto, indexy :prefix*; údaje v .env', ['prefix' => $site->system_user.'.']) : __('vypnuto'))
                        ->actions(self::present([$this->open('opensearch', __('Nastavit'), $site, 'outline:magnifying-glass-circle')])),
                    TextEntry::make('typesense')->label(__('Vyhledávání (Typesense)'))->visible(fn () => app(ManageTypesense::class)->installed())
                        ->state(fn () => $site->typesense_mb !== null ? __('vlastní instance, :mb MB; adresa a klíč v .env', ['mb' => $site->typesense_mb]) : __('vypnuto'))
                        ->actions(self::present([$this->open('typesense', __('Nastavit'), $site, 'outline:magnifying-glass')])),
                    TextEntry::make('rabbitmq')->label(__('Fronty (RabbitMQ)'))->visible(fn () => app(ManageRabbitMQ::class)->installed())
                        ->state(fn () => $site->rabbitmq ? __('zapnuto, vlastní virtuální host; údaje v .env') : __('vypnuto'))
                        ->actions(self::present([$this->open('rabbitmq', __('Nastavit'), $site, 'outline:queue-list')])),
                    TextEntry::make('printers')->label(__('Tisk'))->visible(fn () => app(ManageCups::class)->installed())
                        ->state(fn () => ($site->printers ?? []) === [] ? __('žádná tiskárna')
                            : __('výchozí :default; povolené: :all', ['default' => $site->printers[0], 'all' => implode(', ', $site->printers)]))
                        ->actions(self::present([$this->open('printing', __('Nastavit'), $site, 'outline:printer')])),
                    TextEntry::make('xhprof')->label(__('Profilování (XHProf)'))->state(fn () => match (true) {
                        $site->mode !== SiteMode::Classic => __('jen v režimu Classic (PHP-FPM)'),
                        ! app(ManageXhprof::class)->installed() => __('modul není nainstalovaný (Server → Moduly)'),
                        $site->xhprof === null => __('vypnuté'),
                        default => ManageXhprof::describe($site).__(', výsledky v XHGui'),
                    })->actions(self::present([
                        $this->open('xhprof', __('Nastavit'), $site, 'outline:adjustments-horizontal'),
                        $site->xhprof !== null && $site->mode === SiteMode::Classic
                            ? Action::make('xhgui')->label(__('Otevřít XHGui'))->icon('outline:chart-bar')->color('gray')->size('sm')->url(ManageXhprof::viewerUrl($site), openInNewTab: true)
                            : null,
                    ])),
                ]),
            Section::make('mounts')->label(__('Disky'))->icon('outline:server-stack')
                ->visible(fn () => $this->open('mountAdd', '', $site) !== null)
                ->headerActions(self::present([
                    $this->open('mountAdd', __('Připojit disk'), $site, 'outline:plus'),
                    $this->open('mountRemount', __('Připojit znovu'), $site, 'outline:arrow-path'),
                    $this->open('mountRemove', __('Odpojit'), $site, 'outline:x-circle'),
                ]))
                ->schema([
                    TextEntry::make('mounts')->hiddenLabel()->bulleted(count($this->mounts($site)) > 1)->listWithLineBreaks()->state(fn () => $this->mounts($site)),
                ]),
            Section::make('copies')->label(__('Staging a přesun'))->icon('outline:beaker')
                ->headerActions(self::present([$this->open('staging', $site->staging_of ? __('Nasadit na produkci') : __('Vytvořit staging'), $site), $this->open('import', __('Importovat web'), $site, 'outline:arrow-down-tray')]))
                ->schema([
                    TextEntry::make('staging')->hiddenLabel()->state(fn () => match (true) {
                        $site->staging_of !== null => __('Tento web je staging webu :domain.', ['domain' => Site::query()->find($site->staging_of)?->domain ?? '?']),
                        ($copy = Site::query()->where('staging_of', $site->id)->value('domain')) !== null => __('Staging běží na :domain.', ['domain' => $copy]),
                        default => __('Staging je kopie webu na vlastní doméně (pošta v Mailpitu, bez indexace). Import převezme web z cPanelu nebo archivu.'),
                    }),
                ]),
            Section::make('owner')->label(__('Vlastník'))->icon('outline:user-group')
                ->visible(fn () => $this->open('assignClient', '', $site) !== null)
                ->headerActions(self::present([$this->open('assignClient', __('Změnit vlastníka'), $site)]))
                ->schema([
                    TextEntry::make('client')->hiddenLabel()->state(fn () => $site->client?->name ?? __('správce')),
                ]),
            Section::make('mirror')->label(__('Zrcadlo'))->icon('outline:server-stack')
                ->visible(fn () => app(ManageMirror::class)->nodeId() !== null)
                ->headerActions(self::present([$this->open('mirror', __('Změnit'), $site)]))
                ->schema([
                    TextEntry::make('mirror')->hiddenLabel()->state(fn () => app(ManageSiteMirror::class)->describe($site)),
                ]),
            Section::make('danger')->label(__('Nebezpečná zóna'))->icon('outline:exclamation-triangle')
                ->headerActions(self::present([
                    $this->open('disable', __('Vypnout web'), $site, 'outline:pause'),
                    $this->open('enable', __('Zapnout web'), $site, 'outline:play'),
                    $this->open('delete', __('Smazat web'), $site, 'outline:trash')?->color('danger'),
                ]))
                ->schema([
                    TextEntry::make('danger')->hiddenLabel()->state(fn () => $site->enabled
                        ? __('Vypnutý web ukazuje návštěvníkům stránku „Web je dočasně vypnutý“, data zůstanou. Smazání odebere procesy a uživatele, soubory jdou do koše na serveru, databáze zůstanou.')
                        : __('Web je vypnutý: návštěvníci vidí stránku „Web je dočasně vypnutý“.')),
                ]),
        ]);
    }
}

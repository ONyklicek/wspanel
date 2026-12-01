<?php

namespace App\Livewire\Sites;

use App\Actions\Sites\SiteDiagnostics;
use App\Enums\SiteMode;
use App\Livewire\Sites\Concerns\IsSiteTab;
use App\Models\Site;
use App\Services\Agent\AgentException;
use App\Support\Toast;
use App\Wire\Actions\Action;
use App\Wire\Forms\Options;
use App\Wire\Resources\SiteResource;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use NyonCode\WireCore\Infolists\Infolist;
use NyonCode\WireForms\Components\Select;
use NyonCode\WirePanels\Resources\Pages\ViewPage;

/**
 * Diagnostics of a classic site (a tab of the site): PHP-FPM workers and
 * OPcache with advice, stacks of slow requests, Xdebug for a while, and the
 * slow SQL queries of its databases.
 */
class SiteDiagnosticsPage extends ViewPage
{
    use IsSiteTab;

    protected static ?string $resource = SiteResource::class;

    protected function tabLabel(): string
    {
        return __('Diagnostika');
    }

    public function infolist(): Infolist
    {
        return Infolist::make()->schema([]);
    }

    public function site(): Site
    {
        /** @var Site */
        return $this->nativeRecord();
    }

    private function diagnostics(): SiteDiagnostics
    {
        return app(SiteDiagnostics::class);
    }

    private function classic(): bool
    {
        return $this->site()->mode === SiteMode::Classic;
    }

    protected function headerActions(): array
    {
        if (! $this->classic()) {
            return [];
        }
        $site = $this->site();
        $xdebugOn = $site->xdebug_until !== null && $site->xdebug_until->isFuture();

        return [
            Action::make('slowAfter')->label(__('Pomalé požadavky'))->icon('outline:clock')->color('gray')
                ->modalHeading(__('Zaznamenávat pomalé požadavky'))
                ->modalDescription(__('Když požadavek trvá déle než zvolený limit, PHP-FPM zapíše, kde v kódu právě je (zásobník volání). Server to skoro nezatíží, takže to může běžet i trvale.'))
                ->fillFormUsing(fn () => ['seconds' => (string) ($this->status()['slow_after'] ?? 0)])
                ->form([Select::make('seconds')->label(__('Limit'))->required()->rules([Options::rule()])
                    ->options(collect(SiteDiagnostics::SLOW_AFTER)->mapWithKeys(fn ($s) => [(string) $s => $s === 0 ? __('vypnuto') : __('déle než :s s', ['s' => $s])])->all())])
                ->modalSubmitActionLabel(__('Uložit'))
                ->action(function (array $data) {
                    try {
                        $this->diagnostics()->setSlowAfter($this->site(), (int) $data['seconds']);
                        Toast::success((int) $data['seconds'] === 0 ? __('Záznam pomalých požadavků vypnut') : __('Pomalé požadavky se zaznamenávají'));
                    } catch (AgentException $e) {
                        Toast::error(__('Nastavení se nepodařilo uložit'), $e->getMessage());
                    }
                }),
            Action::make('xdebugOn')->label(__('Zapnout Xdebug'))->icon('outline:bug-ant')->color('gray')
                ->visible(! $xdebugOn)
                ->modalHeading(__('Krokování s Xdebugem'))
                ->modalDescription(__('Xdebug se zapne jen pro tento web a jen na zvolenou dobu, ostatní weby nezpomalí. Ladění spustí jen požadavek s klíčem, který se ukáže po zapnutí. Spojení do IDE vede přes SSH tunel webu.'))
                ->form([Select::make('minutes')->label(__('Na jak dlouho'))->required()->default('60')->rules([Options::rule()])
                    ->options(collect(SiteDiagnostics::XDEBUG_MINUTES)->mapWithKeys(fn ($l, $m) => [(string) $m => __($l)])->all())])
                ->modalSubmitActionLabel(__('Zapnout'))
                ->action(function (array $data) {
                    try {
                        $this->diagnostics()->setXdebug($this->site(), (int) $data['minutes']);
                        Toast::success(__('Xdebug zapnut'), __('Postup připojení IDE je v sekci Xdebug.'));
                    } catch (AgentException $e) {
                        Toast::error(__('Xdebug se nepodařilo zapnout'), $e->getMessage());
                    }
                }),
            Action::make('xdebugOff')->label(__('Vypnout Xdebug'))->icon('outline:bug-ant')->color('danger')
                ->visible($xdebugOn)
                ->requiresConfirmation()
                ->action(function () {
                    try {
                        $this->diagnostics()->setXdebug($this->site(), 0);
                        Toast::success(__('Xdebug vypnut'));
                    } catch (AgentException $e) {
                        Toast::error(__('Xdebug se nepodařilo vypnout'), $e->getMessage());
                    }
                }),
            Action::make('sqlSite')->label(__('Pomalé SQL webu'))->icon('outline:circle-stack')->color('gray')
                ->visible(fn () => $this->siteDatabases() !== [])
                ->modalHeading(__('Pomalé SQL dotazy databází webu'))
                ->modalDescription(__('Od jaké doby se dotaz databáze tohoto webu počítá jako pomalý. „Výchozí serveru“ použije limit, který nastavil správce. Platí hned, bez restartu databáze.'))
                ->fillFormUsing(fn () => collect($this->siteDatabases())->mapWithKeys(fn ($d) => [$d['key'] => (string) ($d['own'] ? $d['ms'] : 0)])->all())
                ->form(fn () => collect($this->siteDatabases())->map(fn ($d) => Select::make($d['key'])
                    ->label($d['name'].' ('.($d['engine'] === 'mariadb' ? 'MariaDB' : 'PostgreSQL').')')->required()->rules([Options::rule()])
                    ->options(collect(SiteDiagnostics::SLOW_SQL_MS)->mapWithKeys(fn ($ms) => [(string) $ms => $ms === 0 ? __('výchozí serveru') : __('déle než :ms ms', ['ms' => $ms])])->all()))->values()->all())
                ->modalSubmitActionLabel(__('Uložit'))
                ->action(function (array $data) {
                    try {
                        foreach ($this->siteDatabases() as $d) {
                            $ms = (int) ($data[$d['key']] ?? 0);
                            if ($ms !== ($d['own'] ? $d['ms'] : 0)) {
                                $this->diagnostics()->setDatabaseThreshold($this->site(), $d['engine'], $d['name'], $ms);
                            }
                        }
                        Toast::success(__('Limity pomalých SQL uloženy'));
                    } catch (AgentException $e) {
                        Toast::error(__('Nastavení se nepodařilo uložit'), $e->getMessage());
                    }
                }),
            Action::make('sqlThreshold')->label(__('Pomalé SQL serveru'))->icon('outline:circle-stack')->color('gray')
                ->visible(fn () => Gate::allows('admin') && $this->sqlThresholds() !== [])
                ->modalHeading(__('Výchozí limit pomalých SQL pro server'))
                ->modalDescription(__('Platí pro celý databázový server (všechny weby), bez restartu. MariaDB je zapisuje do tabulky mysql.slow_log, PostgreSQL do svého logu. Každý web pak vidí jen dotazy svých databází.'))
                ->fillFormUsing(fn () => collect($this->sqlThresholds())->mapWithKeys(fn ($ms, $e) => [$e => (string) $ms])->all())
                ->form(fn () => collect($this->sqlThresholds())->keys()->map(fn ($engine) => Select::make($engine)
                    ->label($engine === 'mariadb' ? 'MariaDB' : 'PostgreSQL')->required()->rules([Options::rule()])
                    ->options(collect(SiteDiagnostics::SLOW_SQL_MS)->mapWithKeys(fn ($ms) => [(string) $ms => $ms === 0 ? __('vypnuto') : __('déle než :ms ms', ['ms' => $ms])])->all()))->all())
                ->modalSubmitActionLabel(__('Uložit'))
                ->action(function (array $data) {
                    abort_unless(Gate::allows('admin'), 403);
                    try {
                        foreach ($this->sqlThresholds() as $engine => $ms) {
                            if (isset($data[$engine]) && (int) $data[$engine] !== $ms) {
                                $this->diagnostics()->setSqlThreshold($engine, (int) $data[$engine]);
                            }
                        }
                        Toast::success(__('Nastavení pomalých SQL uloženo'));
                    } catch (AgentException $e) {
                        Toast::error(__('Nastavení se nepodařilo uložit'), $e->getMessage());
                    }
                }),
        ];
    }

    /** @var array<string, mixed>|null */
    private ?array $statusCache = null;

    /** @return array<string, mixed> */
    public function status(): array
    {
        if ($this->statusCache === null) {
            try {
                $this->statusCache = $this->classic() ? $this->diagnostics()->status($this->site()) : [];
            } catch (AgentException $e) {
                $this->statusCache = ['error' => $e->getMessage()];
            }
        }

        return $this->statusCache;
    }

    /**
     * The site's databases on the shared servers with their thresholds.
     *
     * @return list<array{key: string, engine: string, name: string, ms: int, own: bool}>
     */
    public function siteDatabases(): array
    {
        $out = [];
        foreach ($this->diagnostics()->slowQueries($this->site()) as $q) {
            if (! isset($q['error'])) {
                $out[] = ['key' => 'db_'.md5($q['engine'].':'.$q['name']), 'engine' => $q['engine'], 'name' => $q['name'], 'ms' => (int) ($q['ms'] ?? 0), 'own' => (bool) ($q['own'] ?? false)];
            }
        }

        return $out;
    }

    /** @var array<string, int>|null */
    private ?array $thresholdCache = null;

    /** @return array<string, int> */
    public function sqlThresholds(): array
    {
        return $this->thresholdCache ??= rescue(fn () => $this->diagnostics()->sqlThresholds(), [], report: false);
    }

    public function clearSlowLog(): void
    {
        try {
            $this->diagnostics()->clearSlowLog($this->site());
            Toast::success(__('Záznam pomalých požadavků vyprázdněn'));
        } catch (AgentException $e) {
            Toast::error(__('Záznam se nepodařilo vyprázdnit'), $e->getMessage());
        }
    }

    public function render(): View
    {
        $site = $this->site();

        return view('livewire.sites.diagnostics', [
            'title' => $this->getTitle(),
            'breadcrumbs' => $this->breadcrumbs(),
            'headerActions' => $this->renderedHeaderActions(),
            'subNavigation' => $this->subNavigation($site),
            'site' => $site,
            'classic' => $this->classic(),
            'status' => $this->status(),
            'advice' => SiteDiagnostics::advice($this->status()),
            'queries' => $this->classic() ? $this->diagnostics()->slowQueries($site) : [],
            'thresholds' => $this->sqlThresholds(),
        ]);
    }
}

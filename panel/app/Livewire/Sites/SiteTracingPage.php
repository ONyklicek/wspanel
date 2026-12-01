<?php

namespace App\Livewire\Sites;

use App\Actions\Monitoring\SiteTraces;
use App\Enums\SiteMode;
use App\Livewire\Sites\Concerns\IsSiteTab;
use App\Models\Site;
use App\Models\SiteTrace;
use App\Services\Agent\AgentException;
use App\Support\Toast;
use App\Wire\Actions\Action;
use App\Wire\Forms\Options;
use App\Wire\Resources\SiteResource;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Url;
use NyonCode\WireCore\Infolists\Infolist;
use NyonCode\WireForms\Components\Select;
use NyonCode\WirePanels\Resources\Pages\ViewPage;

/**
 * Tracing of a classic site (a tab of the site): where each page's time
 * goes, N+1 queries, slow queries and services, and slow requests as
 * waterfalls.
 */
class SiteTracingPage extends ViewPage
{
    use IsSiteTab;

    protected static ?string $resource = SiteResource::class;

    public const RANGES = ['1h' => 1, '24h' => 24, '7d' => 168];

    public const RATIOS = [0, 1, 5, 10, 25, 100];

    public const SLOW = [0, 500, 1000, 2000, 5000];

    #[Url]
    public string $range = '24h';

    #[Url]
    public ?string $endpoint = null;

    /** The request shown as a waterfall. */
    public ?int $trace = null;

    protected function tabLabel(): string
    {
        return __('Trasování');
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

    public function setRange(string $range): void
    {
        $this->range = array_key_exists($range, self::RANGES) ? $range : '24h';
    }

    public function setEndpoint(?string $endpoint): void
    {
        $this->endpoint = $endpoint === '' ? null : $endpoint;
        $this->trace = null;
    }

    public function showTrace(?int $id): void
    {
        $this->trace = $id;
    }

    protected function headerActions(): array
    {
        if ($this->site()->mode !== SiteMode::Classic) {
            return [];
        }

        return [
            Action::make('tracing')->label(__('Nastavit trasování'))->icon('outline:queue-list')->color('gray')
                ->modalHeading(__('Trasování požadavků'))
                ->modalDescription(__('U zvoleného podílu požadavků (a u každého pomalého) panel změří SQL dotazy, volání API, Redis a šablony. Aplikace nemusí nic instalovat; potřebuje rozšíření opentelemetry pro verzi PHP webu (Server → PHP → sada Trasování). Hodnoty v SQL se neukládají, jen tvar dotazu.'))
                ->fillFormUsing(fn () => ['ratio' => (string) $this->site()->trace_ratio, 'slow' => (string) $this->site()->trace_slow])
                ->form([
                    Select::make('ratio')->label(__('Trasovat podíl požadavků'))->required()->rules([Options::rule()])
                        ->options(collect(self::RATIOS)->mapWithKeys(fn ($r) => [(string) $r => $r === 0 ? __('žádné (jen pomalé)') : $r.' %'])->all()),
                    Select::make('slow')->label(__('A každý pomalejší než'))->required()->rules([Options::rule()])
                        ->options(collect(self::SLOW)->mapWithKeys(fn ($ms) => [(string) $ms => $ms === 0 ? __('ne') : $ms.' ms'])->all()),
                ])
                ->modalSubmitActionLabel(__('Uložit'))
                ->action(function (array $data) {
                    try {
                        app(SiteTraces::class)->set($this->site(), (int) $data['ratio'], (int) $data['slow']);
                        Toast::success((int) $data['ratio'] + (int) $data['slow'] === 0 ? __('Trasování vypnuto') : __('Trasování zapnuto'));
                    } catch (AgentException $e) {
                        Toast::error(__('Trasování se nepodařilo nastavit'), $e->getMessage());
                    }
                }),
        ];
    }

    public function render(): View
    {
        $site = $this->site();
        $hours = self::RANGES[$this->range] ?? 24;
        $traces = app(SiteTraces::class);
        $selected = $this->trace === null ? null : SiteTrace::query()->where('site_id', $site->id)->find($this->trace);

        return view('livewire.sites.tracing', [
            'title' => $this->getTitle(),
            'breadcrumbs' => $this->breadcrumbs(),
            'headerActions' => $this->renderedHeaderActions(),
            'subNavigation' => $this->subNavigation($site),
            'site' => $site,
            'classic' => $site->mode === SiteMode::Classic,
            'summary' => $traces->summary($site, $hours, $this->endpoint),
            'slowest' => $traces->slowest($site, $hours, $this->endpoint),
            'selected' => $selected,
        ]);
    }
}

<?php

namespace App\Livewire\Sites;

use App\Actions\Monitoring\SiteProfiles;
use App\Enums\SiteMode;
use App\Livewire\Sites\Concerns\IsSiteTab;
use App\Models\Site;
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
 * Continuous profiling of a classic site (a tab of the site): where its
 * requests spend their time, as a flame graph per endpoint, and what grew.
 */
class SiteProfilingPage extends ViewPage
{
    use IsSiteTab;

    protected static ?string $resource = SiteResource::class;

    public const RANGES = ['1h' => 1, '24h' => 24, '7d' => 168];

    #[Url]
    public string $range = '24h';

    #[Url]
    public ?string $endpoint = null;

    /** The frame path the flame graph is zoomed to ("a;b"), null = all. */
    public ?string $focus = null;

    protected function tabLabel(): string
    {
        return __('Profilování');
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
        $this->focus = null;
    }

    public function setEndpoint(?string $endpoint): void
    {
        $this->endpoint = $endpoint === '' ? null : $endpoint;
        $this->focus = null;
    }

    public function zoom(?string $path): void
    {
        $this->focus = $path === '' ? null : $path;
    }

    protected function headerActions(): array
    {
        if ($this->site()->mode !== SiteMode::Classic) {
            return [];
        }

        return [
            Action::make('profiling')->label(__('Nastavit profilování'))->icon('outline:fire')->color('gray')
                ->modalHeading(__('Průběžné profilování'))
                ->modalDescription(__('Profiler Excimer každých pár milisekund zaznamená, kde v kódu požadavek je. Zátěž je kolem 1 %, takže může běžet trvale i v produkci. Potřebuje rozšíření excimer pro verzi PHP webu (Server → PHP → sada Průběžné profilování). S XHProf běžet nemůže.'))
                ->fillFormUsing(fn () => ['period' => (string) $this->site()->profile_period])
                ->form([Select::make('period')->label(__('Vzorkovat každých'))->required()->rules([Options::rule()])
                    ->options(collect(SiteProfiles::PERIODS)->mapWithKeys(fn ($ms) => [(string) $ms => $ms === 0 ? __('vypnuto') : $ms.' ms'])->all())
                    ->helperText(__('Kratší interval = přesnější obraz krátkých požadavků, o něco vyšší zátěž. 20 ms je dobrý začátek.'))])
                ->modalSubmitActionLabel(__('Uložit'))
                ->action(function (array $data) {
                    try {
                        app(SiteProfiles::class)->set($this->site(), (int) $data['period']);
                        Toast::success((int) $data['period'] === 0 ? __('Profilování vypnuto') : __('Profilování zapnuto'), (int) $data['period'] === 0 ? '' : __('První data se ukážou do pěti minut.'));
                    } catch (AgentException $e) {
                        Toast::error(__('Profilování se nepodařilo nastavit'), $e->getMessage());
                    }
                }),
        ];
    }

    /**
     * The flame graph as rectangles: left and width in %, depth, label.
     *
     * @param  array{name: string, value: int, children: list<array<string, mixed>>}  $tree
     * @return list<array{x: float, w: float, d: int, name: string, value: int, path: string}>
     */
    public static function rectangles(array $tree): array
    {
        $out = [];
        $total = max(1, $tree['value']);
        $walk = function (array $node, float $x, int $depth, string $path) use (&$walk, &$out, $total): void {
            foreach ($node['children'] as $child) {
                $w = 100 * $child['value'] / $total;
                $p = $path === '' ? $child['name'] : $path.';'.$child['name'];
                $out[] = ['x' => round($x, 3), 'w' => round($w, 3), 'd' => $depth, 'name' => $child['name'], 'value' => $child['value'], 'path' => $p];
                $walk($child, $x, $depth + 1, $p);
                $x += $w;
            }
        };
        $walk($tree, 0.0, 0, '');

        return $out;
    }

    public function render(): View
    {
        $site = $this->site();
        $hours = self::RANGES[$this->range] ?? 24;
        $profiles = app(SiteProfiles::class);
        $stacks = $profiles->stacks($site, $hours, $this->endpoint);
        $before = $profiles->stacks($site, $hours, $this->endpoint, $hours);
        if ($this->focus !== null) { // the part of the graph under the focused frame
            $prefix = $this->focus;
            $stacks = collect($stacks)->filter(fn ($n, $s) => $s === $prefix || str_starts_with($s, $prefix.';'))
                ->mapWithKeys(fn ($n, $s) => [ltrim(substr($s, strrpos(';'.$prefix, ';')), ';') => $n])->all();
        }
        $tree = SiteProfiles::tree($stacks);

        return view('livewire.sites.profiling', [
            'title' => $this->getTitle(),
            'breadcrumbs' => $this->breadcrumbs(),
            'headerActions' => $this->renderedHeaderActions(),
            'subNavigation' => $this->subNavigation($site),
            'site' => $site,
            'classic' => $site->mode === SiteMode::Classic,
            'endpoints' => $profiles->endpoints($site, $hours),
            'rects' => self::rectangles($tree),
            'samples' => $tree['value'],
            'self' => array_slice(SiteProfiles::selfTime($stacks), 0, 15, true),
            'growth' => $this->focus === null ? SiteProfiles::growth($stacks, $before) : [],
            // A rectangle's path starts at the focused frame: the full path adds what lies above it.
            'zoomBase' => $this->focus !== null && str_contains($this->focus, ';') ? substr($this->focus, 0, (int) strrpos($this->focus, ';')).';' : '',
        ]);
    }
}

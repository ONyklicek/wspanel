<?php

namespace App\Livewire\Sites;

use App\Actions\Monitoring\SiteErrors;
use App\Livewire\Sites\Concerns\IsSiteTab;
use App\Models\Site;
use App\Models\SiteErrorIssue;
use App\Wire\Resources\SiteResource;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use NyonCode\WireCore\Infolists\Infolist;
use NyonCode\WirePanels\Resources\Pages\ViewPage;

/** The site's application errors, from its logs (a tab of the site). */
class SiteErrorsPage extends ViewPage
{
    use IsSiteTab;

    protected static ?string $resource = SiteResource::class;

    public const RANGES = ['24h' => 24, '7d' => 168, '30d' => 720];

    #[Url]
    public string $range = '24h';

    #[On('site-errors-changed')]
    public function refreshNumbers(): void {}

    protected function tabLabel(): string
    {
        return __('Chyby');
    }

    public function infolist(): Infolist
    {
        return Infolist::make()->schema([]);
    }

    public function setRange(string $range): void
    {
        $this->range = array_key_exists($range, self::RANGES) ? $range : '24h';
    }

    public function render(): View
    {
        /** @var Site $site */
        $site = $this->nativeRecord();
        $range = array_key_exists($this->range, self::RANGES) ? $this->range : '24h';
        $open = SiteErrorIssue::query()->where('site_id', $site->id)->where('status', 'open');

        return view('livewire.sites.errors', [
            'title' => $this->getTitle(),
            'breadcrumbs' => $this->breadcrumbs(),
            'headerActions' => $this->renderedHeaderActions(),
            'subNavigation' => $this->subNavigation($site),
            'site' => $site,
            'elsewhere' => $site->errorsElsewhere(),
            'range' => $range,
            'series' => app(SiteErrors::class)->series($site, self::RANGES[$range]),
            'openErrors' => (clone $open)->where('level', 'error')->count(),
            'openWarnings' => (clone $open)->where('level', 'warning')->count(),
            'newToday' => SiteErrorIssue::query()->where('site_id', $site->id)->where('first_seen', '>=', now()->subDay())->count(),
        ]);
    }
}

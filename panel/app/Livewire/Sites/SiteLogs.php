<?php

namespace App\Livewire\Sites;

use App\Actions\Sites\ControlSite;
use App\Models\Site;
use App\Services\Agent\AgentException;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/** Tail of a site's PHP error log, framework log or app process output. */
class SiteLogs extends Component
{
    public int $site;

    public string $source = 'php';

    public int $lines = 200;

    public bool $loaded = false;

    public function getSite(): Site
    {
        return Site::findOrFail($this->site);
    }

    /** @return array<string, string> */
    public function sources(): array
    {
        return app(ControlSite::class)->logSources($this->getSite());
    }

    public function mount(): void
    {
        $this->source = array_key_first($this->sources()) ?? 'php';
    }

    public function load(): void
    {
        $this->loaded = true;
    }

    /**
     * Read at every render and never kept in the state: long lines of a log
     * go over the size Livewire takes back (1 MB).
     *
     * @return array{text: string, file: ?string, error: ?string}
     */
    private function tail(): array
    {
        $none = ['text' => '', 'file' => null, 'error' => null];
        if (! $this->loaded || ! array_key_exists($this->source, $this->sources()) || ! in_array($this->lines, [100, 200, 500, 1000], true)) {
            return $none;
        }
        try {
            $out = app(ControlSite::class)->logs($this->getSite(), $this->source, lines: $this->lines);

            return ['text' => ($out['missing'] ?? false) ? '' : (string) ($out['text'] ?? ''), 'file' => $out['file'] ?? $out['unit'] ?? null, 'error' => null];
        } catch (AgentException $e) {
            return ['error' => $e->getMessage()] + $none;
        }
    }

    public function updated(): void
    {
        $this->load();
    }

    public function render(): View
    {
        return view('livewire.sites.site-logs', $this->tail());
    }
}

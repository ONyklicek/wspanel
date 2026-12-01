<?php

namespace App\Livewire\Sites\Concerns;

use App\Enums\SiteMode;
use App\Models\Site;
use App\Wire\Resources\SiteResource;
use NyonCode\WireCore\Core\Resources\Navigation\NavigationItem;

/**
 * A site's tab row offers only what the site has switched on: the tab of a
 * feature that is off (the Valkey browser without Valkey) is left out. Its
 * address still answers, and says where to switch the feature on.
 *
 * The pages about how the site runs (errors, tracing, profiling, diagnostics)
 * are one tab, "Výkon a chyby", with their own row inside it.
 */
trait OffersActiveTabs
{
    /** The pages grouped under one tab, in their row's order: page kind => label. */
    public const PERFORMANCE_PAGES = ['errors' => 'Chyby', 'tracing' => 'Trasování', 'profiling' => 'Profilování', 'diagnostics' => 'Diagnostika'];

    /** @return array<string, NavigationItem> */
    public function subNavigation(mixed $record = null): array
    {
        $items = parent::subNavigation($record);
        $site = $record ?? $this->nativeRecord();
        if ($site instanceof Site) {
            foreach (self::inactiveTabs($site) as $kind) {
                unset($items[$kind]);
            }
            $items = $this->groupPerformance($items);
            // The key-value tab is named after the server the site runs.
            if (isset($items['valkey'])) {
                $items['valkey']->label(self::keyValueLabel($site));
            }
        }

        return $items;
    }

    /**
     * The performance pages as one tab where the first of them stood, keyed
     * by the page open now when it is one of them (so the tab lights up).
     *
     * @param  array<string, NavigationItem>  $items
     * @return array<string, NavigationItem>
     */
    private function groupPerformance(array $items): array
    {
        $group = array_intersect_key($items, self::PERFORMANCE_PAGES);
        if ($group === []) {
            return $items;
        }
        $current = property_exists($this, 'currentPage') ? $this->currentPage : null;
        $key = array_key_exists((string) $current, $group) ? $current : array_key_first($group);
        $tab = $group[array_key_first($group)]->label(__('Výkon a chyby'))->icon('outline:chart-pie');
        $out = [];
        foreach ($items as $kind => $item) {
            if (! isset($group[$kind])) {
                $out[$kind] = $item;
            } elseif ($kind === array_key_first($group)) {
                $out[$key] = $tab;
            }
        }

        return $out;
    }

    /**
     * The performance pages this site has, for the row inside the tab.
     *
     * @return array<string, array{label: string, url: string}>
     */
    public static function performancePages(Site $site): array
    {
        $out = [];
        foreach (self::PERFORMANCE_PAGES as $kind => $label) {
            if (! in_array($kind, self::inactiveTabs($site), true)) {
                $out[$kind] = ['label' => __($label), 'url' => SiteResource::url($kind, $site)];
            }
        }

        return $out;
    }

    /** Valkey or Redis, as the site runs it. */
    public static function keyValueLabel(Site $site): string
    {
        return ($site->valkey['server'] ?? 'valkey') === 'redis' ? 'Redis' : 'Valkey';
    }

    /**
     * The tabs of features the site has off.
     *
     * @return list<string>
     */
    public static function inactiveTabs(Site $site): array
    {
        $notClassic = $site->mode !== SiteMode::Classic; // PHP-FPM pool features

        return array_keys(array_filter([
            'valkey' => $site->valkey === null,
            'tracing' => $notClassic,
            'profiling' => $notClassic,
            'diagnostics' => $notClassic,
        ]));
    }
}

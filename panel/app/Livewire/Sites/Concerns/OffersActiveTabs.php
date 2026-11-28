<?php

namespace App\Livewire\Sites\Concerns;

use App\Models\Site;
use NyonCode\WireCore\Core\Resources\Navigation\NavigationItem;

/**
 * A site's tab row offers only what the site has switched on: the tab of a
 * feature that is off (the Valkey browser without Valkey) is left out. Its
 * address still answers, and says where to switch the feature on.
 */
trait OffersActiveTabs
{
    /** @return array<string, NavigationItem> */
    public function subNavigation(mixed $record = null): array
    {
        $items = parent::subNavigation($record);
        $site = $record ?? $this->nativeRecord();
        if ($site instanceof Site) {
            foreach (self::inactiveTabs($site) as $kind) {
                unset($items[$kind]);
            }
            // The key-value tab is named after the server the site runs.
            if (isset($items['valkey'])) {
                $items['valkey']->label(self::keyValueLabel($site));
            }
        }

        return $items;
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
        return array_keys(array_filter([
            'valkey' => $site->valkey === null,
        ]));
    }
}

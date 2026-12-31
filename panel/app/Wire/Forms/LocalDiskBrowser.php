<?php

namespace App\Wire\Forms;

use App\Actions\Server\BrowseDisks;
use App\Services\Agent\AgentException;
use App\Support\Toast;
use Closure;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Number;
use NyonCode\WireForms\Components\Button;
use NyonCode\WireForms\Components\Hidden;
use NyonCode\WireForms\Components\Select;

/**
 * Picking a folder on a disk of the server by looking (agent disk.browse),
 * as SmbBrowser does for a NAS: first the disks, then one level at a time.
 * What is picked goes to the form's own path field, which can still be typed
 * into, also to name a folder that does not exist yet.
 */
final class LocalDiskBrowser
{
    /**
     * @param  string  $path  the form's field with the full path
     * @param  Closure  $visible  fn ($get): bool — only for a local disk
     * @return list<mixed>
     */
    public static function fields(string $path, Closure $visible): array
    {
        $listing = fn ($get): array => (array) (json_decode((string) $get('disk_listing'), true) ?: []);
        $open = function ($set, string $folder) use ($path): void {
            Gate::authorize('admin'); // the form's state comes from the browser
            try {
                if ($folder === '') {
                    $disks = app(BrowseDisks::class)->disks();
                    $set('disk_listing', json_encode(['disks' => $disks]));
                    if ($disks === []) {
                        Toast::warning(__('Na serveru není připojený žádný další disk'), __('Nejdřív ho naformátujte a připojte k systému.'));
                    }

                    return;
                }
                $out = app(BrowseDisks::class)->folders($folder);
                $set('disk_listing', json_encode($out));
                $set($path, $out['path']);
            } catch (AgentException $e) {
                Toast::error(__('Složky se nepodařilo načíst'), $e->getMessage());
            }
        };

        return [
            Hidden::make('disk_listing')->dehydrated(false),
            Button::make('disk_browse')->label(__('Procházet disky'))->icon('outline:magnifying-glass')->outlined()
                ->visible($visible)
                ->action(fn ($set) => $open($set, '')),
            Select::make('disk_pick')
                ->label(fn ($get = null) => $get !== null && isset($listing($get)['path']) ? __('Podsložky v :path', ['path' => $listing($get)['path']]) : __('Disky serveru'))
                ->placeholder(__('otevřít složku…'))
                ->options(fn ($get = null) => $get === null ? [] : self::options($listing($get)))
                ->helperText(fn ($get = null) => $get === null ? null : self::help($listing($get)))
                ->visible(fn ($get = null) => $get !== null && $visible($get) && $listing($get) !== [] && ($listing($get)['disks'] ?? null) !== [])
                ->live()->dehydrated(false)
                ->afterStateUpdated(function ($state, $get, $set) use ($listing, $open) {
                    if (! is_string($state) || $state === '') {
                        return;
                    }
                    $at = $listing($get);
                    $set('disk_pick', null);
                    // Only what was offered: the agent checks the path again.
                    if (! array_key_exists($state, self::options($at))) {
                        return;
                    }
                    $open($set, match (true) {
                        ! isset($at['path']) => $state,
                        $state !== '..' => $at['path'].'/'.$state,
                        $at['path'] === $at['disk'] => '',
                        default => dirname($at['path']),
                    });
                }),
        ];
    }

    /**
     * @param  array<string, mixed>  $at
     * @return array<string, string>
     */
    private static function options(array $at): array
    {
        if (! isset($at['path'])) {
            return collect($at['disks'] ?? [])->mapWithKeys(fn (array $d) => [$d['mount'] => $d['mount'].' ('.__('volno :size', ['size' => Number::fileSize((int) ($d['free'] ?? 0))]).')'])->all();
        }

        return ['..' => __('↑ o úroveň výš')] + collect($at['dirs'] ?? [])->mapWithKeys(fn ($d) => [(string) $d => (string) $d])->all();
    }

    /** @param  array<string, mixed>  $at */
    private static function help(array $at): ?string
    {
        if (! isset($at['path'])) {
            return null;
        }
        $taken = collect($at['taken'] ?? [])->map(fn (array $t) => $t['name'].' ('.(($t['by'] ?? '') !== '' ? $t['by'] : __('zálohy serveru')).')')->join(', ');

        return collect([
            __('Vybraná složka je v poli výše. Novou složku připište na konec cesty, vytvoří se.'),
            $taken !== '' ? __('Už používané: :list.', ['list' => $taken]) : null,
            ($at['skipped'] ?? 0) > 0 ? __('Složky s mezerou nebo diakritikou v názvu použít nejdou (:n).', ['n' => $at['skipped']]) : null,
            ($at['more'] ?? false) ? __('Zobrazuje se jen prvních 1000 složek.') : null,
        ])->filter()->join(' ');
    }
}

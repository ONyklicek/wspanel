<?php

namespace App\Support;

use App\Enums\SiteMode;
use App\Livewire\Pages\DatabaseServersPage;
use App\Livewire\Pages\ModulesPage;
use App\Livewire\Pages\PhpPage;
use App\Models\Setting;
use App\Models\Site;
use App\Services\Agent\AgentClient;
use App\Services\Agent\SystemInfo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Until when each runtime on the server is supported, and which newer one is
 * out: the release cycles of endoflife.date, asked once a day, against what
 * the agent says is installed (runtime.inventory). The panel offers a newer
 * version and warns before and after a version's end of life; it never
 * installs, moves or removes anything by itself.
 */
final class RuntimeLifecycle
{
    public const SETTING = 'runtimes.lifecycle';

    /** Days before the end of life the warning starts. */
    public const SOON_DAYS = 90;

    /** The runtimes, as endoflife.date names their products. */
    public const PRODUCTS = [
        'php' => 'php',
        'node' => 'nodejs',
        'python' => 'python',
        'java' => 'eclipse-temurin',
        'mariadb' => 'mariadb',
        'postgresql' => 'postgresql',
        'mongodb' => 'mongodb',
        'valkey' => 'valkey',
        'redis' => 'redis',
    ];

    /**
     * End of support known when this release was made: until the first daily
     * check (and without it) an old version is marked all the same. The same
     * dates as provision/runtimes.sh, which the installer chooses by.
     */
    public const KNOWN = [
        'php' => ['7.4' => '2022-11-28', '8.0' => '2023-11-26', '8.1' => '2025-12-31', '8.2' => '2026-12-31', '8.3' => '2027-12-31', '8.4' => '2028-12-31', '8.5' => '2029-12-31', '8.6' => '2030-12-31'],
        'node' => ['14' => '2023-04-30', '16' => '2023-09-11', '18' => '2025-04-30', '20' => '2026-04-30', '22' => '2027-04-30', '24' => '2028-04-30', '26' => '2029-04-30'],
        'python' => ['3.8' => '2024-10-07', '3.9' => '2025-10-31', '3.10' => '2026-10-01', '3.11' => '2027-10-31', '3.12' => '2028-10-31', '3.13' => '2029-10-31', '3.14' => '2030-10-31', '3.15' => '2031-10-31'],
    ];

    /** Runtimes whose cycle is the major alone (the rest: major.minor). */
    private const MAJOR_CYCLES = ['node', 'java', 'postgresql'];

    public static function label(string $kind): string
    {
        return match ($kind) {
            'php' => 'PHP', 'node' => 'Node.js', 'python' => 'Python', 'java' => 'Java',
            'mariadb' => 'MariaDB', 'postgresql' => 'PostgreSQL', 'mongodb' => 'MongoDB',
            'valkey' => 'Valkey', 'redis' => 'Redis', default => $kind,
        };
    }

    /** Where in the panel a runtime is managed. */
    public static function url(string $kind): string
    {
        return match ($kind) {
            'php' => PhpPage::url(),
            'node', 'python', 'valkey', 'redis' => ModulesPage::url(),
            'java' => route('wire.games.index'),
            default => DatabaseServersPage::url(),
        };
    }

    /**
     * Asks endoflife.date for every product and keeps the answer.
     *
     * @return array{checked_at: string, products: array<string, array<string, array{eol: ?string, latest: ?string, lts: bool, maintained: bool}>>, error: ?string}
     */
    public static function check(): array
    {
        $out = ['checked_at' => now()->toIso8601String(), 'products' => [], 'error' => null];
        $errors = [];
        foreach (self::PRODUCTS as $kind => $product) {
            try {
                $response = Http::timeout(15)->acceptJson()
                    ->withHeaders(['User-Agent' => 'WSPanel/'.(PanelRelease::current() ?? 'dev')])
                    ->get('https://endoflife.date/api/v1/products/'.$product);
                if (! $response->successful()) {
                    $errors[] = self::label($kind).': HTTP '.$response->status();

                    continue;
                }
                $cycles = [];
                foreach ((array) $response->json('result.releases') as $release) {
                    $name = is_array($release) ? (string) ($release['name'] ?? '') : '';
                    if (! preg_match('/^\d+(\.\d+)?$/', $name)) {
                        continue;
                    }
                    $eol = $release['eolFrom'] ?? null;
                    $cycles[$name] = [
                        'eol' => is_string($eol) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $eol) ? $eol : null,
                        'latest' => is_string($release['latest']['name'] ?? null) ? $release['latest']['name'] : null,
                        'lts' => (bool) ($release['isLts'] ?? false),
                        'maintained' => (bool) ($release['isMaintained'] ?? ! ($release['isEol'] ?? false)),
                    ];
                }
                $out['products'][$kind] = $cycles;
            } catch (Throwable $e) {
                $errors[] = self::label($kind).': '.$e->getMessage();
            }
        }
        // A failed product keeps what the last check knew, rather than
        // forgetting an end of life because the site did not answer today.
        $previous = (array) (Setting::get(self::SETTING)['products'] ?? []);
        $out['products'] += array_intersect_key($previous, self::PRODUCTS);
        $out['error'] = $errors === [] ? null : implode('; ', $errors);
        Setting::put(self::SETTING, $out);

        return $out;
    }

    /** @return array<string, array{eol: ?string, latest: ?string, lts: bool, maintained: bool}> */
    private static function cycles(string $kind): array
    {
        return (array) (Setting::get(self::SETTING)['products'][$kind] ?? []);
    }

    /** The release cycle a version belongs to: 8.4.12 -> 8.4, Node 24.3 -> 24. */
    public static function cycle(string $kind, string $version): ?string
    {
        if (! preg_match('/^(\d+)(?:\.(\d+))?/', $version, $m)) {
            return null;
        }

        return in_array($kind, self::MAJOR_CYCLES, true) || ! isset($m[2]) ? $m[1] : $m[1].'.'.$m[2];
    }

    /** The end of life of a version, null when unknown (not checked, or no date yet). */
    public static function eol(string $kind, string $version): ?Carbon
    {
        $cycle = self::cycle($kind, $version);
        $eol = $cycle === null ? null : (self::cycles($kind)[$cycle]['eol'] ?? self::KNOWN[$kind][$cycle] ?? null);

        return $eol ? Carbon::parse($eol)->startOfDay() : null;
    }

    /** 'eol' (past), 'soon' (within SOON_DAYS), 'ok', or null when unknown. */
    public static function state(string $kind, string $version): ?string
    {
        $eol = self::eol($kind, $version);

        return match (true) {
            $eol === null => null,
            $eol->isPast() => 'eol',
            $eol->lte(now()->addDays(self::SOON_DAYS)) => 'soon',
            default => 'ok',
        };
    }

    /** A version for a list to choose from: "PHP 8.1 (EOL, bez podpory od 31. 12. 2025)". */
    public static function named(string $kind, string $version, ?string $name = null): string
    {
        $name ??= self::label($kind).' '.$version;
        $date = self::eol($kind, $version)?->format('j. n. Y');

        return match (self::state($kind, $version)) {
            'eol' => $name.' ('.__('EOL, bez podpory od :date', ['date' => $date]).')',
            'soon' => $name.' ('.__('podpora končí').' '.$date.')',
            default => $name,
        };
    }

    /** What to know before a version out of support is installed or chosen; null for the others. */
    public static function warning(string $kind, ?string $version): ?string
    {
        return $version !== null && self::state($kind, $version) === 'eol'
            ? __('Tahle verze už nedostává bezpečnostní opravy a nemusí být bezpečná. Použijte ji jen pro aplikaci, která na novější neběží.')
            : null;
    }

    /**
     * The newest supported version above the newest installed (Node: LTS
     * only, its other releases live six months), null when none.
     *
     * @param  list<string>  $installed
     */
    public static function newer(string $kind, array $installed): ?string
    {
        $newest = collect($installed)->map(fn ($v) => self::cycle($kind, $v))->filter()->sort(SORT_NATURAL)->last();
        $best = null;
        foreach (self::cycles($kind) as $cycle => $c) {
            if (! $c['maintained'] || ($kind === 'node' && ! $c['lts']) || ($newest !== null && version_compare((string) $cycle, $newest, '<='))) {
                continue;
            }
            if ($best === null || version_compare((string) $cycle, $best, '>')) {
                $best = (string) $cycle;
            }
        }

        return $best;
    }

    /**
     * What the agent says is installed (cached: the alerts ask every minute).
     *
     * @return array<string, list<string>> kind => versions
     */
    public static function installed(): array
    {
        $inv = Cache::remember('agent.runtime.inventory', 600, fn () => rescue(fn () => app(AgentClient::class)->call('runtime.inventory'), [], report: false));
        $out = [];
        foreach (self::PRODUCTS as $kind => $_) {
            $v = $inv[$kind] ?? null;
            $list = is_array($v) ? array_values(array_filter($v, 'is_string')) : (is_string($v) && $v !== '' ? [$v] : []);
            if ($list !== []) {
                $out[$kind] = $list;
            }
        }

        return $out;
    }

    public static function forgetInstalled(): void
    {
        Cache::forget('agent.runtime.inventory');
    }

    /**
     * Installed versions past or near their end of life.
     *
     * @return list<array{kind: string, version: string, state: string, eol: Carbon}>
     */
    public static function expiring(): array
    {
        $out = [];
        foreach (self::installed() as $kind => $versions) {
            foreach ($versions as $v) {
                $state = self::state($kind, $v);
                if ($state === 'eol' || $state === 'soon') {
                    $out[] = ['kind' => $kind, 'version' => $v, 'state' => $state, 'eol' => self::eol($kind, $v)];
                }
            }
        }

        return $out;
    }

    /**
     * The sites a runtime version runs (PHP, Node and Python sites; the
     * database and the other servers are the server's, not a site's).
     *
     * @return list<string>
     */
    public static function sitesOn(string $kind, string $version): array
    {
        $column = match ($kind) {
            'php' => 'php_version', 'node' => 'node_version', 'python' => 'python_version', default => null,
        };
        if ($column === null) {
            return [];
        }
        $query = Site::acrossClients()->where($column, $version)->orderBy('domain');
        if ($kind === 'php') {
            $query->where('mode', SiteMode::Classic);
        }

        return $query->pluck('domain')->all();
    }

    /** Runtimes whose packages here are Debian's: Debian keeps fixing them past the upstream date. */
    private static function fromDebian(string $kind): bool
    {
        return in_array($kind, ['mariadb', 'postgresql', 'valkey', 'java'], true);
    }

    /**
     * What the administrator should hear about: versions near or past their
     * end of life, and a newer PHP that can be installed from the panel.
     * Each has a key that changes with what it says (a version reaching its
     * end of life is news again).
     *
     * @return list<array{key: string, level: 'danger'|'warning'|'info', title: string, detail: string, url: string}>
     */
    public static function notices(): array
    {
        $out = [];
        foreach (self::expiring() as $r) {
            $name = self::label($r['kind']).' '.$r['version'];
            $date = $r['eol']->format('j. n. Y');
            $sites = self::sitesOn($r['kind'], $r['version']);
            $detail = $sites === [] ? '' : __('Běží na ní: :sites.', ['sites' => implode(', ', array_slice($sites, 0, 10)).(count($sites) > 10 ? ' …' : '')]).' ';
            $detail .= match (true) {
                in_array($r['kind'], ['php', 'node', 'python'], true) => __('Převeďte weby na novější verzi a tuto pak odeberte.'),
                self::fromDebian($r['kind']) => __('Balíček je z Debianu, který ho opravuje i po tomto datu; novější verzi přinese příští vydání Debianu.'),
                default => __('Naplánujte přechod na novější verzi.'),
            };
            $out[] = $r['state'] === 'eol'
                ? ['key' => "eol:{$r['kind']}:{$r['version']}", 'level' => self::fromDebian($r['kind']) ? 'warning' : 'danger',
                    'title' => __(':name nemá od :date bezpečnostní podporu', ['name' => $name, 'date' => $date]), 'detail' => trim($detail), 'url' => self::url($r['kind'])]
                : ['key' => "eol-soon:{$r['kind']}:{$r['version']}", 'level' => 'warning',
                    'title' => __(':name: konec podpory :date', ['name' => $name, 'date' => $date]), 'detail' => trim($detail), 'url' => self::url($r['kind'])];
        }
        foreach (['php', 'node', 'python'] as $kind) {
            $have = self::installed()[$kind] ?? [];
            $newer = $have === [] ? null : self::newer($kind, $have);
            if ($newer === null || ($kind === 'python' && ! in_array($newer, app(SystemInfo::class)->installablePython(), true))) {
                continue;
            }
            $out[] = ['key' => "new:{$kind}:{$newer}", 'level' => 'info', 'title' => __('K dispozici je :name', ['name' => self::label($kind).' '.$newer]),
                'detail' => $kind === 'php' ? __('Nainstalujete ho v Server → PHP → Doinstalovat verzi PHP; weby si ho pak zvolí samy.')
                    : __('Nainstalujete ho v Server → Moduly; weby si ho pak zvolí samy.'), 'url' => self::url($kind)];
        }

        return $out;
    }
}

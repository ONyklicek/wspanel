<?php

namespace App\Support;

use App\Models\Setting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Which WSPanel this server runs and whether a newer one is out: the newest
 * release of the repository it came from (GitHub's "latest" = the newest
 * one that is not a pre-release; release candidates only when the
 * administrator opted in, see preReleases()), checked every few hours, sooner
 * after a failure. Zabezpečení →
 * Aktualizace upgrades with one button (the agent's panel.upgrade).
 */
final class PanelRelease
{
    public const SETTING = 'panel.release';

    /** Whether release candidates are offered too (off: releases only). */
    public const PRE_RELEASES = 'panel.release_pre';

    /** Hours between two checks; the schedule asks every hour whether it is time. */
    public const EVERY = 6;

    private const VERSION_RE = '/^\d+\.\d+\.\d+(-[0-9A-Za-z.]+)?$/';

    /** This server's version (from the bundle it was installed from); null for a build from source. */
    public static function current(): ?string
    {
        $v = ltrim((string) config('panel.version'), 'v');

        return preg_match(self::VERSION_RE, $v) ? $v : null;
    }

    /** owner/name of the repository the releases come from. */
    public static function repo(): ?string
    {
        $r = (string) config('panel.release_repo');

        return preg_match('/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/', $r) ? $r : null;
    }

    /** Whether there is anything to compare: a released version from a known repository. */
    public static function checkable(): bool
    {
        return self::current() !== null && self::repo() !== null;
    }

    /** Whether it is time to look: the last check is old, or it failed. */
    public static function due(): bool
    {
        if (! self::checkable()) {
            return false;
        }
        $last = self::last();
        if (! is_string($last['checked_at'] ?? null) || ($last['error'] ?? null) !== null) {
            return true;
        }

        // The schedule runs at the same minute each hour: a few seconds must not cost another hour.
        return Carbon::parse($last['checked_at'])->lte(now()->subHours(self::EVERY)->addMinutes(5));
    }

    /**
     * Asks GitHub for the newest release and keeps the answer. No answer
     * keeps the release that was known, with the error beside it.
     *
     * @return array{version: ?string, url: ?string, published_at: ?string, checked_at: string, error: ?string}
     */
    public static function check(): array
    {
        $out = ['version' => null, 'url' => null, 'published_at' => null, 'checked_at' => now()->toIso8601String(), 'error' => null];
        if (! self::checkable()) {
            return $out;
        }
        try {
            $request = Http::timeout(15)->acceptJson()->withHeaders(['User-Agent' => 'WSPanel/'.self::current()]);
            if (filled(config('panel.release_token'))) {
                $request = $request->withToken((string) config('panel.release_token'));
            }
            // Release candidates only when opted in ("latest" skips them). A
            // server on a candidate without the option is offered the release.
            $pre = self::preReleases();
            $response = $request->get('https://api.github.com/repos/'.self::repo().'/releases'.($pre ? '?per_page=20' : '/latest'));
            $release = $pre ? self::newest((array) $response->json()) : (array) $response->json();
            if ($response->status() === 404 || ($response->successful() && $release === [])) {
                $out['error'] = __('V repozitáři :repo zatím není žádné vydání (nebo je soukromý).', ['repo' => self::repo()]);
            } elseif (! $response->successful()) {
                $out = ['error' => 'GitHub: HTTP '.$response->status()] + self::known() + $out;
            } else {
                $version = ltrim((string) ($release['tag_name'] ?? ''), 'v');
                $url = (string) ($release['html_url'] ?? '');
                if (preg_match(self::VERSION_RE, $version)) {
                    $out['version'] = $version;
                    $out['url'] = str_starts_with($url, 'https://github.com/') ? $url : 'https://github.com/'.self::repo().'/releases';
                    $out['published_at'] = $release['published_at'] ?? null;
                } else {
                    $out['error'] = __('Nejnovější vydání nemá číslo verze.');
                }
            }
        } catch (Throwable $e) {
            $out = ['error' => $e->getMessage()] + self::known() + $out;
        }
        Setting::put(self::SETTING, $out);

        return $out;
    }

    /**
     * The release the last check knew, unless it is a candidate that is no
     * longer wanted.
     *
     * @return array<string, mixed>
     */
    private static function known(): array
    {
        $last = self::last();
        $version = $last['version'] ?? null;
        if (! is_string($version) || (str_contains($version, '-') && ! self::preReleases())) {
            return [];
        }

        return ['version' => $version, 'url' => $last['url'] ?? null, 'published_at' => $last['published_at'] ?? null];
    }

    /**
     * The newest published release of a list (drafts left out), by version.
     *
     * @param  array<int, mixed>  $releases
     * @return array<string, mixed>
     */
    private static function newest(array $releases): array
    {
        $best = [];
        foreach ($releases as $r) {
            $v = is_array($r) && ! ($r['draft'] ?? false) ? ltrim((string) ($r['tag_name'] ?? ''), 'v') : '';
            if (preg_match(self::VERSION_RE, $v) && ($best === [] || version_compare($v, ltrim((string) $best['tag_name'], 'v'), '>'))) {
                $best = $r;
            }
        }

        return $best;
    }

    /** Whether the administrator wants release candidates offered too. */
    public static function preReleases(): bool
    {
        return (bool) Setting::get(self::PRE_RELEASES, false);
    }

    /** Switches release candidates on or off, and checks again with the new choice. */
    public static function setPreReleases(bool $on): void
    {
        Setting::put(self::PRE_RELEASES, $on);
        self::check();
    }

    /** @return array{version: ?string, url: ?string, published_at: ?string, checked_at: string, error: ?string}|null */
    public static function last(): ?array
    {
        $v = Setting::get(self::SETTING);

        return is_array($v) ? $v : null;
    }

    /**
     * The newer release, when there is one.
     *
     * @return array{version: string, url: string, published_at: ?Carbon}|null
     */
    public static function available(): ?array
    {
        $last = self::last();
        $current = self::current();
        if ($current === null || ! is_string($last['version'] ?? null) || ! version_compare($last['version'], $current, '>')) {
            return null;
        }

        return [
            'version' => $last['version'],
            'url' => (string) $last['url'],
            'published_at' => isset($last['published_at']) ? Carbon::parse($last['published_at']) : null,
        ];
    }

    /** The command that upgrades this server (the installer keeps its settings). */
    public static function upgradeCommand(): string
    {
        // Installed through apt: the packages and the installer in one step.
        if (config('panel.install_method') === 'apt') {
            return 'sudo wspanel-update'.(self::preReleases() ? ' --pre' : '');
        }

        return 'curl -fsSL https://github.com/'.(self::repo() ?? '<vlastník>/<repozitář>').'/releases/latest/download/get.sh | sudo '
            .(self::preReleases() ? 'env WSPANEL_VERSION=pre bash' : 'bash');
    }
}

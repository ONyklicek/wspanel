<?php

namespace App\Services\Notify;

use App\Actions\Server\ManageMirror;
use App\Models\Setting;
use App\Models\SiteErrorIssue;
use App\Support\CurrentClient;
use App\Support\PanelRelease;
use App\Support\Scrubber;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Reports this server to a monitoring outside: the state of what the
 * panel watches (MonitorChecks) and, for the sites chosen, their application
 * errors. A state goes out when it changes and is confirmed every half an
 * hour; the panel and the agent report every minute.
 *
 * One batch at a time: it is stored before it is sent and repeated unchanged
 * until the monitoring takes it, so an outage there loses nothing and counts
 * nothing twice.
 *
 * The address is the administrator's choice (whoever runs a server of this
 * protocol, docs-site/developers/monitoring.md): HTTPS only, no redirects, and
 * a key never goes to another address than the one it was entered for.
 */
class MonitoringExport
{
    /** Added to the monitoring's address. */
    public const PATH = '/api/monitor/v1/batch';

    private const LOCK = 'monitoring-export';

    /** A report takes two requests at most; a change of the settings waits for it (seconds). */
    private const WAIT = 35;

    /** Whatever fits into the Authorization header. */
    public const KEY_PATTERN = '/^[\x21-\x7E]{16,250}$/D';

    /** A state that has not changed is confirmed this often (seconds). */
    private const CONFIRM = 1800;

    /** Issues in one batch, the rest goes with the next one (a batch has 1 MB at most). */
    private const ISSUES = 40;

    public function __construct(private readonly MonitorChecks $checks) {}

    public static function enabled(): bool
    {
        return self::url() !== null && is_string(Setting::get('monitor.key'));
    }

    /** The monitoring's address as stored, e.g. "https://monitoring.example.com". */
    public static function url(): ?string
    {
        $url = Setting::get('monitor.url');

        return is_string($url) ? self::address($url) : null;
    }

    /** The address without a trailing slash; null when it cannot be one of a monitoring. */
    public static function address(string $url): ?string
    {
        $url = rtrim(trim($url), '/');
        $parts = filter_var($url, FILTER_VALIDATE_URL) !== false ? parse_url($url) : false;

        return is_array($parts) && strtolower($parts['scheme'] ?? '') === 'https' && ($parts['host'] ?? '') !== ''
            && array_diff_key($parts, ['scheme' => 1, 'host' => 1, 'port' => 1, 'path' => 1]) === [] ? $url : null;
    }

    /** @return list<int> the sites whose application errors are sent */
    public static function errorSites(): array
    {
        return array_values(array_map(intval(...), (array) Setting::get('monitor.error_sites', [])));
    }

    /** @return array{at: string, ok: bool, error: ?string, checks: int, failing: int}|null */
    public static function last(): ?array
    {
        return Setting::get('monitor.last');
    }

    /**
     * @param  string|null  $key  null = keep the stored one (only for the same address)
     * @param  list<int>  $errorSites
     * @return bool false when the address is wrong, the key is missing or a report under way does not end; nothing changes then
     */
    public static function enable(string $url, ?string $key, array $errorSites): bool
    {
        return self::exclusively(fn () => self::store($url, $key, $errorSites));
    }

    /** @return bool false when a report under way does not end; it stays on then */
    public static function disable(): bool
    {
        return self::exclusively(function (): bool {
            self::forget();

            return true;
        });
    }

    /**
     * Never while a report is being sent: it would go to the new address with
     * the old key, or leave its state to the new monitoring.
     *
     * @param  callable(): bool  $change
     */
    private static function exclusively(callable $change): bool
    {
        try {
            return Cache::lock(self::LOCK, 120)->block(self::WAIT, $change);
        } catch (LockTimeoutException) {
            return false;
        }
    }

    /** @param  list<int>  $errorSites */
    private static function store(string $url, ?string $key, array $errorSites): bool
    {
        $url = self::address($url);
        $moved = $url !== self::url();
        if ($url === null || ($key === null && ($moved || ! self::enabled()))) {
            return false;
        }
        DB::transaction(function () use ($url, $moved, $key, $errorSites) {
            if ($key !== null && ($moved || $key !== self::key())) {
                self::forget(); // another monitoring or source knows nothing yet
                Setting::put('monitor.url', $url);
                Setting::put('monitor.key', Crypt::encryptString($key));
            }
            // Only what happens from now on, not the history.
            $added = array_diff($errorSites, self::errorSites());
            CurrentClient::unrestricted(fn () => SiteErrorIssue::query()->whereIn('site_id', $added)->toBase()->update(['monitored_count' => DB::raw('count')]));
            Setting::put('monitor.error_sites', array_values($errorSites));
        });

        return true;
    }

    private static function forget(): void
    {
        Setting::query()->whereIn('key', ['monitor.url', 'monitor.key', 'monitor.error_sites', 'monitor.state', 'monitor.pending', 'monitor.last'])->delete();
    }

    private static function key(): ?string
    {
        $stored = Setting::get('monitor.key');

        return is_string($stored) ? rescue(fn () => Crypt::decryptString($stored), null, report: false) : null;
    }

    /** @return bool everything went through */
    public function run(): bool
    {
        // From the scheduler and from the page at once: one batch, one sender.
        $lock = Cache::lock(self::LOCK, 120);
        if (! $lock->get()) {
            return false;
        }
        try {
            // Read under the lock and passed on: the key goes only to its own address.
            if (! self::enabled() || ($url = self::url()) === null) {
                return false;
            }
            $key = self::key();
            if ($key === null) {
                return $this->remember(__('Uložený klíč nejde přečíst, vložte ho znovu.'));
            }
            // A server taken out of the mirror: the other one has the same key and reports.
            if (app(ManageMirror::class)->role() === 'fenced') {
                return $this->remember(__('Server je odstavený ze zrcadla, hlásí se ten druhý.'));
            }
            // What waits from the last time goes first, as it was.
            if (is_array($waiting = Setting::get('monitor.pending')) && ! $this->send($url, $key, $waiting)) {
                return false;
            }

            return $this->send($url, $key, $this->build());
        } catch (Throwable $e) {
            report($e);

            return $this->remember($e->getMessage());
        } finally {
            $lock->release();
        }
    }

    /** @return array<string, mixed> the batch, stored together with what it reports */
    private function build(): array
    {
        // The agent may be asked for names here: outside the transaction.
        $agentSilent = $this->checks->agentSilent();
        $known = (array) Setting::get('monitor.state', []);
        $state = $definitions = $signals = [];
        $now = now();
        foreach ($this->checks->all() as $key => $check) {
            $live = in_array($key, MonitorChecks::LIVE, true);
            $failing = $check['problems'] !== [];
            $before = $known[$key] ?? null;
            // Without the agent nobody knows whether the rest is still fine,
            // and a problem seen again has not ended while it waits for its
            // confirmation: the last state stays, neither confirmed nor resolved.
            $unknown = ! $failing && (($agentSilent && ! $live) || ($check['unconfirmed'] && ($before['failing'] ?? false)));
            $is = $unknown ? ($before['is'] ?? null) : sha1(json_encode([array_keys($check['problems']), $check['note']], JSON_THROW_ON_ERROR));
            if (! $live && $before !== null && $is === $before['is'] && $now->getTimestamp() - $before['at'] < self::CONFIRM) {
                $state[$key] = $before;

                continue;
            }
            $state[$key] = ['is' => $is, 'at' => $now->getTimestamp(), 'failing' => $unknown ? ($before['failing'] ?? false) : $failing];
            $definitions[] = [
                'key' => $key,
                'name' => Scrubber::clean(value($check['name']), 200) ?? $key,
                'period_seconds' => $live ? 60 : self::CONFIRM,
                'grace_seconds' => $live ? 300 : 900,
            ];
            $signals[] = array_filter([
                'check' => $key,
                'kind' => match (true) {
                    $failing => 'fail',
                    $unknown => 'skip',
                    default => 'success',
                },
                'at' => $now->toIso8601ZuluString('millisecond'),
                'message' => Scrubber::clean($failing ? implode("\n\n", $check['problems']) : $check['note'], 4000),
            ], fn ($v) => $v !== null);
        }
        // Gone from the server; left alone they would look like an outage.
        // Not decided without the agent, whose silence hides some of them.
        $gone = array_diff_key($known, $state);
        if ($agentSilent) {
            $state += $gone;
            $gone = [];
        }

        return DB::transaction(function () use ($state, $definitions, $signals, $gone): array {
            Setting::put('monitor.state', $state);
            $batch = array_filter([
                'batch_id' => (string) Str::uuid(),
                'checks' => $definitions,
                'retired' => array_slice(array_map(strval(...), array_keys($gone)), 0, MonitorChecks::MAX),
                'signals' => $signals,
                'exceptions' => $this->errors(),
            ], fn ($v) => $v !== []);
            Setting::put('monitor.pending', $batch);

            return $batch;
        });
    }

    /**
     * What the chosen sites' errors added since the last batch.
     *
     * @return list<array<string, mixed>>
     */
    private function errors(): array
    {
        $sites = self::errorSites();
        if ($sites === []) {
            return [];
        }

        return CurrentClient::unrestricted(function () use ($sites): array {
            // An ignored one is only counted, so it does not pour out when it is ignored no more.
            SiteErrorIssue::query()->whereIn('site_id', $sites)->where('status', 'ignored')->toBase()->update(['monitored_count' => DB::raw('count')]);
            $issues = SiteErrorIssue::query()->with('site')->whereIn('site_id', $sites)->whereColumn('count', '>', 'monitored_count')
                ->orderBy('last_seen')->orderBy('id')->limit(self::ISSUES)->get();
            $out = [];
            foreach ($issues as $i) {
                $domain = (string) $i->site?->domain;
                $out[] = array_filter([
                    'type' => $i->type !== '' ? $i->type : 'Error',
                    'message' => Scrubber::clean($i->message, 2000),
                    // The site is part of the place: the same bug of two sites is two issues.
                    'location' => Scrubber::clean($domain.' '.$i->location, 490),
                    'level' => $i->level === 'warning' ? 'warning' : 'error',
                    'at' => $i->last_seen->toIso8601ZuluString(),
                    'count' => min(1000000, $i->count - $i->monitored_count),
                    'release' => $i->last_release,
                    'trace' => array_values(array_filter(array_map(fn ($line) => is_string($line) ? Scrubber::clean($line, 300) : null, array_slice($i->trace ?? [], 0, 20)))),
                    'context' => ['host' => $domain],
                ], fn ($v) => $v !== null && $v !== []);
                $i->monitored_count = $i->count;
                $i->saveQuietly();
            }

            return $out;
        });
    }

    /** @param  array<string, mixed>  $batch */
    private function send(string $url, string $key, array $batch): bool
    {
        try {
            $response = Http::withToken($key)->acceptJson()->withUserAgent('WSPanel/'.PanelRelease::current())
                ->connectTimeout(5)->timeout(15)->withoutRedirecting()
                // The time of sending tells the monitoring how this clock differs.
                ->withBody(json_encode([...$batch, 'sent_at' => now()->toIso8601ZuluString('millisecond')], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), 'application/json')
                ->post($url.self::PATH);
        } catch (Throwable $e) {
            return $this->remember(__('Monitoring neodpovídá: ').mb_substr($e->getMessage(), 0, 300));
        }
        if ($response->successful()) {
            Setting::put('monitor.pending', null);

            return $this->remember(null);
        }
        if (in_array($response->status(), [413, 422], true)) {
            // The same content would be refused again and hold up the rest:
            // dropped, and the next batch reports every state anew.
            Setting::put('monitor.pending', null);
            Setting::put('monitor.state', array_map(fn (array $s) => ['is' => null, 'at' => 0] + $s, (array) Setting::get('monitor.state', [])));
        }

        return $this->remember(match ($response->status()) {
            401, 403 => __('Monitoring klíč odmítl. Zkontrolujte, že je zdroj zapnutý a klíč platný.'),
            default => 'HTTP '.$response->status().' '.mb_substr((string) (is_string($m = $response->json('message')) ? $m : ''), 0, 300),
        });
    }

    /** @return bool whether it went well */
    private function remember(?string $error): bool
    {
        $state = (array) Setting::get('monitor.state', []);
        Setting::put('monitor.last', [
            'at' => now()->toIso8601String(),
            'ok' => $error === null,
            'error' => $error !== null ? trim($error) : null,
            'checks' => count($state),
            'failing' => count(array_filter($state, fn (array $s) => $s['failing'] ?? false)),
        ]);

        return $error === null;
    }
}

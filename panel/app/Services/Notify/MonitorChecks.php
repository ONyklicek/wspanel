<?php

namespace App\Services\Notify;

use App\Actions\Server\ManageMirror;
use App\Console\Commands\SendAlerts;
use App\Enums\ServiceType;
use App\Enums\SiteStatus;
use App\Models\AlertState;
use App\Models\Certificate;
use App\Models\CronJob;
use App\Models\Service;
use App\Models\Setting;
use App\Models\Site;
use App\Support\CurrentClient;
use App\Support\ServerTime;
use Closure;
use Illuminate\Support\Carbon;

/**
 * What the outside monitoring watches on this server, one check per thing:
 * the panel, the agent, each service and worker, site, certificate and
 * scheduled task. Whether it fails is what the alert check (panel:alerts)
 * has confirmed, so both say the same.
 *
 * @phpstan-type Check array{key: string, name: string|Closure(): string, problems: array<string, string>, unconfirmed: bool, note: ?string}
 */
class MonitorChecks
{
    /** The monitoring takes no more checks of one source. */
    public const MAX = 200;

    /** These two are reported every minute: both missing means the whole server is silent. */
    public const LIVE = ['panel', 'agent'];

    /** The alert check has not finished for this long: its results say nothing any more (seconds). */
    public const STALE_ALERTS = 600;

    /**
     * The most important first: what does not fit under the limit has no
     * check of its own, its problems go to "other".
     *
     * @return array<string, Check>
     */
    public function all(): array
    {
        return CurrentClient::unrestricted(function (): array {
            $checks = [];
            $add = function (string $key, string|Closure $name, ?string $note = null) use (&$checks) {
                $key = self::key($key);
                // Two units of one worker while a deploy swaps them: the running one speaks.
                if (! isset($checks[$key]) || $note === null) {
                    $checks[$key] = ['key' => $key, 'name' => $name, 'problems' => [], 'unconfirmed' => false, 'note' => $note];
                }
            };

            $add('panel', 'WSPanel');
            $add('agent', __('Agent WSPanelu'));
            $add('restart', __('Server'));
            $add('disk', __('Místo na discích'));
            $add('memory', __('Paměť serveru'));
            $add('load', __('Zátěž serveru'));
            $add('mail-queue', __('Fronta pošty'));
            $add('dns', __('DNS serveru'));
            if (app(ManageMirror::class)->role() !== '') {
                $add('mirror', __('Zrcadlo'));
            }
            $add('other', __('Ostatní problémy'));

            $update = app(UpdateWindow::class);
            $units = [];
            $services = Service::query()->with('site')->orderBy('id')->get();
            // The server's own before those of the sites.
            foreach ($services->sortBy(fn (Service $s) => $s->site_id === null ? 0 : 1) as $s) {
                $units['service:'.$s->unit] = $key = self::serviceKey($s);
                $add($key, fn () => $s->label(), $s->isRunning() ? null : $s->stateLabel());
            }
            foreach (Site::acrossClients()->whereIn('status', [SiteStatus::Active, SiteStatus::Failed])->orderBy('id')->get()->reject(fn (Site $s) => $s->runsElsewhere()) as $site) {
                $add('site:'.$site->domain, $site->domain, $site->enabled ? ($site->standsBy() ? __('Záložní kopie') : null) : __('Vypnutý'));
            }
            foreach (Certificate::query()->orderBy('id')->get() as $c) {
                $add('cert:'.$c->domain, __('Certifikát :domain', ['domain' => $c->domain]));
            }
            foreach (CronJob::query()->with('site')->orderBy('id')->get() as $job) {
                // The command's name only: its options may carry a password.
                $add('cron:'.$job->id, __('Úloha :command · :domain', ['command' => basename((string) ($job->args[0] ?? $job->kind)), 'domain' => $job->site?->domain ?? '?']));
            }
            $checks = array_slice($checks, 0, self::MAX, true);

            foreach (AlertState::query()->where('seen', '>', 0)->orderBy('key')->get() as $alert) {
                $key = self::key($units[$alert->key] ?? self::checkOf($alert->key));
                $key = isset($checks[$key]) ? $key : 'other';
                if ($alert->seen < SendAlerts::CONFIRMATIONS || $update->holds($alert->key, $alert)) {
                    $checks[$key]['unconfirmed'] = true;

                    continue;
                }
                // A task's detail is its whole command line, see above.
                $detail = str_starts_with($alert->key, 'cron:') ? '' : (string) $alert->detail;
                $checks[$key]['problems'][$alert->key] = trim($alert->title."\n".$detail);
            }
            if (($restart = Restarts::current()) !== null) {
                $checks['restart']['problems']['restart'] = trim($restart['title']."\n".$restart['body']);
            }
            $checked = Setting::get('alerts.checked_at');
            if (is_string($checked) && Carbon::parse($checked)->lt(now()->subSeconds(self::STALE_ALERTS))) {
                $checks['panel']['problems']['alerts-stale'] = __('WSPanel neposílá upozornění od :at.', ['at' => ServerTime::at($checked)->format('j. n. H:i')])."\n"
                    .__('Kontrola problémů (panel:alerts) se od té doby nespustila nebo nedoběhla. Weby to neovlivňuje, ale o jejich potížích se nedozvíte.');
            }

            return $checks;
        });
    }

    /** The agent does not answer: what the panel knows of the rest is old. */
    public function agentSilent(): bool
    {
        return AlertState::query()->where('key', 'agent')->exists();
    }

    /** A worker's unit carries the release, which every deploy changes; the check must not. */
    private static function serviceKey(Service $s): string
    {
        return match ($s->type) {
            ServiceType::Worker => "worker:{$s->instance}:{$s->worker}",
            ServiceType::App => 'app:'.$s->instance,
            default => 'service:'.$s->unit,
        };
    }

    /** Which check an alert (Alerts::current) belongs to. */
    private static function checkOf(string $alert): string
    {
        $parts = explode(':', $alert);

        return match ($parts[0]) {
            'site-down', 'site-failed' => 'site:'.($parts[1] ?? ''),
            'cert' => 'cert:'.($parts[1] ?? ''),
            'disk', 'dns', 'mirror' => $parts[0],
            default => $alert,
        };
    }

    /** The monitoring takes keys up to 100 characters. */
    private static function key(string $key): string
    {
        return mb_strlen($key) <= 100 ? $key : mb_substr($key, 0, 59).'-'.sha1($key);
    }
}

<?php

namespace App\Services\Notify;

use App\Actions\Games\ManageGameServers;
use App\Actions\Mail\ManageMail;
use App\Actions\Monitoring\ServerMetrics;
use App\Actions\Security\ManageShield;
use App\Actions\Server\ManageMirror;
use App\Actions\Server\ManageTakeover;
use App\Actions\System\ManageVulnerabilities;
use App\Enums\SiteStatus;
use App\Models\Certificate;
use App\Models\CronJob;
use App\Models\GameServer;
use App\Models\Service;
use App\Models\Site;
use App\Services\Agent\AgentException;
use App\Services\Dns\ServerDns;
use App\Services\Storage\DiskForecast;
use App\Support\BackupFailures;
use App\Support\CurrentClient;
use App\Support\Features;
use App\Support\Lang;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Number;

/**
 * The problems worth a notification, each with a stable key (to tell a new
 * problem from one already announced) and its owner (null = the server, the
 * administrator's). Read across all clients: who hears about what is decided
 * when it is sent.
 */
class Alerts
{
    /** Mail older than this in the queue means it is not getting out (seconds). */
    public const STUCK_MAIL_AGE = 3600;

    /** How many such messages are worth a notification. */
    public const STUCK_MAIL_COUNT = 10;

    /** What was not backed up; how these are announced, see SendAlerts::backups(). */
    public const BACKUP = 'backup:';

    /** A game server that keeps crashing, and one that crashed and runs again. */
    public const GAME_DOWN = 'game-down:';

    public const GAME_CRASH = 'game-crash:';

    /** @return list<array{key: string, client_id: int|null, level: string, title: string, detail: string}> */
    public function current(): array
    {
        return CurrentClient::unrestricted(function (): array {
            $out = [];
            $add = function (string $key, ?int $client, string $level, string $title, string $detail = '') use (&$out) {
                $out[] = ['key' => $key, 'client_id' => $client, 'level' => $level, 'title' => $title, 'detail' => $detail];
            };
            foreach (Service::query()->with('site')->where('active_state', 'failed')->get() as $s) {
                $add('service:'.$s->unit, $s->site?->client_id, 'danger', __('Služba neběží: ').$s->label(), $s->unit);
            }
            foreach (Site::acrossClients()->where('status', SiteStatus::Active)->where('enabled', true)->where('health_ok', false)->servedHere()->get() as $site) {
                $add('site-down:'.$site->domain, $site->client_id, 'danger', __(':domain neodpovídá', ['domain' => $site->domain]), trim('HTTP '.($site->health_status ?? '—').' '.($site->health_error ?? '')));
            }
            foreach (Site::acrossClients()->where('status', SiteStatus::Failed)->get() as $site) {
                $add('site-failed:'.$site->domain, $site->client_id, 'danger', __(':domain: chyba', ['domain' => $site->domain]), (string) $site->last_error);
            }
            // Scheduled tasks whose last run failed.
            foreach (CronJob::query()->with('site')->whereNotNull('last_result')->where('last_result', '!=', 'success')->get() as $job) {
                $add('cron:'.$job->id, $job->site?->client_id, 'warning',
                    __('Naplánovaná úloha selhala: :domain', ['domain' => $job->site?->domain ?? '?']),
                    $job->commandLine().' ('.$job->last_result.($job->last_run ? ', '.$job->last_run : '').')');
            }
            // A warning like a failed task: the server itself is fine (the heartbeat reports the serious ones).
            foreach (BackupFailures::current() as $key => $b) {
                $add(self::BACKUP.($b['copy'] ? 'copy:' : 'failed:').$key, $b['subject']?->client_id, 'warning', BackupFailures::title($b), $b['error']);
            }
            $crashes = Features::games() ? app(ManageGameServers::class)->crashes() : [];
            foreach ($crashes === [] ? [] : GameServer::query()->where('status', 'active')->findMany(array_keys($crashes)) as $game) {
                $c = $crashes[$game->id];
                $add(($c['down'] ? self::GAME_DOWN : self::GAME_CRASH).$game->id, $game->client_id, $c['down'] ? 'danger' : 'warning',
                    ManageGameServers::crashTitle($game->name, $c['down']), ucfirst(ManageGameServers::crashReason($c['result'])));
            }
            $owners = Site::acrossClients()->pluck('client_id', 'domain');
            foreach (Certificate::query()->whereIn('status', ['expired', 'missing', 'expiring'])->get() as $c) {
                $add('cert:'.$c->domain.':'.$c->status, $owners[$c->domain] ?? null, $c->status === 'expiring' ? 'warning' : 'danger',
                    match ($c->status) {
                        'expired' => __('Certifikát vypršel: :domain', ['domain' => $c->domain]), 'missing' => __('Chybí certifikát: :domain', ['domain' => $c->domain]), default => __('Certifikát brzy vyprší: :domain', ['domain' => $c->domain])
                    }, (string) ($c->last_error ?? ($c->not_after ? __('platí do ').$c->not_after->format('j. n. Y') : '')));
            }
            foreach ($this->mirror() as $m) {
                $add(...$m);
            }
            foreach ($this->takeover() as $m) {
                $add(...$m);
            }
            foreach (app(ManageVulnerabilities::class)->notices() as $n) {
                $add($n['key'], null, $n['level'], $n['title'], $n['detail']);
            }
            foreach ($this->attacks() as $a) {
                $add('attack:'.$a['domain'], null, 'danger', __('Útok na :domain', ['domain' => $a['domain']]), self::attackDetail($a));
            }
            // The server's own DNS (its name, the mail server, PTR, nameservers).
            foreach (rescue(fn () => app(ServerDns::class)->failing(), [], report: false) as $r) {
                $add('dns:'.$r['key'], null, 'warning', ServerDns::problem($r), ServerDns::fix($r));
            }
            try {
                $m = app(ServerMetrics::class)->now();
                foreach ($m['filesystems'] ?? [] as $f) {
                    $pct = $f['total'] > 0 ? 100 * $f['used'] / $f['total'] : 0;
                    if ($pct >= 90) {
                        $add('disk:'.$f['mount'], null, $pct >= 95 ? 'danger' : 'warning', __('Disk :mount je zaplněný z ', ['mount' => $f['mount']]).round($pct).' %', 'Volno '.Number::fileSize($f['free'], 1));
                    }
                }
                foreach (app(DiskForecast::class)->soon($m['filesystems'] ?? []) as $mount => $days) {
                    $add('disk:forecast:'.$mount, null, $days < DiskForecast::URGENT ? 'danger' : 'warning', self::fullIn($mount, $days),
                        __('Při současném tempu růstu. Co s tím, poradí Server → Disky a úložiště.'));
                }
                $mem = $m['memory'] ?? [];
                if (($mem['total'] ?? 0) > 0 && $mem['used'] / $mem['total'] >= 0.95) {
                    $add('memory', null, 'warning', __('Dochází paměť'), __(':percent % RAM je obsazeno', ['percent' => round(100 * $mem['used'] / $mem['total'])]));
                }
                $cpus = max(1, (int) ($m['cpus'] ?? 1));
                if (($m['load'][0] ?? 0) > $cpus * 2) {
                    $add('load', null, 'warning', __('Server je přetížený'), __('Zátěž :load při :cpus jádrech', ['load' => $m['load'][0], 'cpus' => $cpus]));
                }
                $stuck = $this->stuckMail();
                if ($stuck >= self::STUCK_MAIL_COUNT) {
                    $add('mail-queue', null, 'warning', __('Pošta nechodí: :count zpráv čeká ve frontě déle než hodinu', ['count' => $stuck]),
                        __('Pošta → Log a fronta. Obvykle odmítnutí příjemcem, chybný relay nebo blokovaný port 25.'));
                }
            } catch (AgentException $e) {
                $add('agent', null, 'danger', __('Agent neodpovídá'), $e->getMessage());
            }

            return $out;
        });
    }

    public static function fullIn(string $mount, int $days): string
    {
        return $days < 1 ? __('Disk :mount se zaplní do jednoho dne', ['mount' => $mount])
            : __('Disk :mount se zaplní asi za :days', ['mount' => $mount, 'days' => Lang::count($days, ':count den', ':count dny', ':count dní')]);
    }

    /** @return list<array{domain: string, since: int, peak: int, clients: int}> */
    public function attacks(): array
    {
        $shield = app(ManageShield::class);

        return $shield->settings()['enabled'] ? rescue(fn () => $shield->status()['attacks'], [], report: false) : [];
    }

    /** @param  array{peak: int, clients: int}  $attack */
    public static function attackDetail(array $attack): string
    {
        return __('Nejvíc :n požadavků za minutu z :c adres. Přísnější limity zapnete v Zabezpečení → Ochrana webů.', ['n' => $attack['peak'], 'c' => $attack['clients']]);
    }

    /** Replication lag worth a warning (seconds). */
    public const MIRROR_LAG = 300;

    /**
     * The mirror: the other server gone, a fenced node, a layer of the copy
     * failing or lagging.
     *
     * @return list<array{0: string, 1: null, 2: string, 3: string, 4: string}>
     */
    public function mirror(): array
    {
        $st = rescue(fn () => app(ManageMirror::class)->status(), [], report: false);
        $role = (string) ($st['role'] ?? '');
        if ($role === '') {
            return [];
        }
        $rt = (array) ($st['status'] ?? []);
        $out = [];
        if ($role === 'fenced') {
            $out[] = ['mirror:fenced', null, 'danger', __('Zrcadlo: tento server je odstavený'), (string) ($st['fenced'] ?? '')];
        }
        if (! empty($st['peer']) && ! ($rt['peer_up'] ?? true)) {
            $out[] = $role === 'standby'
                ? ['mirror:primary-down', null, 'danger', __('Zrcadlo: primár neodpovídá'), (string) ($rt['peer_error'] ?? '')]
                : ['mirror:peer-down', null, 'warning', __('Zrcadlo: druhý server neodpovídá'), (string) ($rt['peer_error'] ?? '')];
        }
        foreach ((array) ($rt['layers'] ?? []) as $key => $layer) {
            $label = __(ManageMirror::LAYERS[$key] ?? $key);
            if (! ($layer['ok'] ?? true)) {
                $out[] = ['mirror:layer:'.$key, null, 'warning', __('Zrcadlo: :layer', ['layer' => $label]), (string) ($layer['error'] ?? '')];
            } elseif (($layer['lag_seconds'] ?? 0) > self::MIRROR_LAG) {
                $out[] = ['mirror:lag:'.$key, null, 'warning', __('Zrcadlo: :layer se zpožďuje', ['layer' => $label]), __(':s s za primárem', ['s' => round($layer['lag_seconds'])])];
            }
        }

        return $out;
    }

    /**
     * Taking over this server's sites (Přenos webů → Tento server): a run
     * that failed, or one whose step has not moved for a while.
     *
     * @return list<array{0: string, 1: null, 2: string, 3: string, 4: string}>
     */
    public function takeover(): array
    {
        $takeover = app(ManageTakeover::class);
        $run = $takeover->run();
        if (($run['phase'] ?? null) === 'failed') {
            return [['takeover:failed:'.($run['beat'] ?? ''), null, 'danger', __('Převzetí provozu se nepodařilo'), (string) ($run['error'] ?? '')]];
        }
        if ($takeover->stuck()) {
            return [['takeover:stuck:'.($run['phase'] ?? ''), null, 'danger', __('Převzetí provozu uvázlo'), __(ManageTakeover::PHASES[$run['phase']] ?? $run['phase'])]];
        }

        return [];
    }

    /** Messages that have been in Postfix's queue for over an hour (asked every few minutes, not every check). */
    public function stuckMail(): int
    {
        return Cache::remember('alerts.stuck_mail', 300, function (): int {
            $before = now()->getTimestamp() - self::STUCK_MAIL_AGE;

            return collect(app(ManageMail::class)->queue())->filter(fn (array $m) => ($m['arrival'] ?? PHP_INT_MAX) < $before)->count();
        });
    }
}

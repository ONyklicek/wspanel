<?php

namespace App\Support;

use App\Actions\Databases\ManageDatabaseServers;
use App\Actions\Dns\ManageSiteDns;
use App\Actions\Games\ManageGameServers;
use App\Actions\Monitoring\ServerMetrics;
use App\Actions\System\ManageVulnerabilities;
use App\Enums\SiteStatus;
use App\Livewire\Pages\DatabaseServersPage;
use App\Models\Certificate;
use App\Models\Deployment;
use App\Models\GameServer;
use App\Models\Service;
use App\Models\Site;
use App\Services\Agent\AgentException;
use App\Services\Dns\ServerDns;
use App\Services\Notify\Alerts;
use App\Services\Storage\DiskForecast;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Number;

/**
 * What needs the operator's attention right now, most serious first.
 * Read from the state the panel already mirrors (panel:sync each minute)
 * plus one live snapshot of the server's load.
 *
 * `key` names the kind of the item for the mobile app: it is never translated
 * nor renamed. `target` is the app's screen that deals with it, null = none.
 * Both are in docs-site/developers/mobile-api.md and docs/openapi-app.yaml.
 */
final class Attention
{
    /**
     * Most serious first; within a level what lasts now, then the newest.
     *
     * @return list<array{level: 'danger'|'warning'|'info', key: string, title: string, detail: string, url: ?string, target: array<string, int|string>|null}>
     */
    public static function items(): array
    {
        $items = [];
        $add = function (string $key, string $level, string $title, string $detail, ?string $url = null, ?array $target = null, ?Carbon $since = null) use (&$items) {
            $items[] = compact('level', 'key', 'title', 'detail', 'url', 'target', 'since');
        };
        $toSite = fn (?Site $site, string $screen = 'site'): ?array => $site === null ? null : ['screen' => $screen, 'site_id' => $site->id];

        // A client sees what concerns its own sites; the server is the administrator's.
        $admin = ! CurrentClient::restricted();
        foreach ($admin ? Service::query()->where('active_state', 'failed')->get() : [] as $s) {
            $add('service_failed', 'danger', __('Služba neběží: ').$s->label(), $s->unit, $s->site ? $s->site->url() : null, ['screen' => 'services', 'service' => (string) $s->id]);
        }
        foreach (Site::query()->where('status', SiteStatus::Active)->where('enabled', true)->where('health_ok', false)->servedHere()->get() as $site) {
            $add('site_down', 'danger', __(':domain neodpovídá', ['domain' => $site->domain]), $site->health_error ?: __('Web vrátil HTTP :status.', ['status' => $site->health_status ?? '—']), target: $toSite($site));
        }
        foreach (Site::query()->where('status', SiteStatus::Failed)->get() as $site) {
            $add('site_failed', 'danger', "{$site->domain}: chyba", (string) $site->last_error, target: $toSite($site));
        }
        $certificates = Certificate::query()->whereIn('status', ['expired', 'missing', 'expiring']);
        if (! $admin) {
            $certificates->whereIn('domain', Site::query()->pluck('domain'));
        }
        foreach ($certificates->get() as $c) {
            $add('certificate_'.$c->status, $c->status === 'expiring' ? 'warning' : 'danger',
                match ($c->status) {
                    'expired' => __('Certifikát vypršel: :domain', ['domain' => $c->domain]), 'missing' => __('Chybí certifikát: :domain', ['domain' => $c->domain]), default => __('Certifikát brzy vyprší: :domain', ['domain' => $c->domain])
                },
                (string) ($c->last_error ?? ($c->not_after ? __('platí do ').$c->not_after->format('j. n. Y') : '')),
                // The certificates are the administrator's page; a client gets to its site.
                target: $admin ? ['screen' => 'certificates', 'domain' => $c->domain] : $toSite(Site::query()->firstWhere('domain', $c->domain)),
                since: $c->status === 'expired' ? $c->not_after : null);
        }
        foreach (Deployment::query()->with('site')->whereIn('status', ['failed', 'rolled_back'])->where('started_at', '>=', now()->subDay())->latest('started_at')->limit(5)->get() as $d) {
            $add('deploy_failed', 'warning', 'Deploy selhal: '.($d->site?->domain ?? '?'), $d->statusLabel().' · '.$d->started_at?->diffForHumans().($d->error ? ' · '.$d->error : ''), target: $toSite($d->site, 'deploys'), since: $d->started_at);
        }
        foreach (BackupFailures::current() as $b) {
            $s = $b['subject'];
            $target = match ($b['kind']) {
                'site', 'restore' => ['screen' => 'backups', 'site_id' => $s->id],
                'database' => ['screen' => 'databases', 'database_id' => $s->id],
                'game' => ['screen' => 'game', 'game_id' => $s->id],
                default => null,
            };
            // Why is the administrator's: the error may name the storage, its account or a path on the server.
            $detail = $b['at']->diffForHumans().($admin && $b['error'] !== '' ? ' · '.$b['error'] : '');
            $url = $b['kind'] === 'server' ? url('/offsite') : null;
            $b['copy']
                ? $add('backup_copy_failed', 'warning', BackupFailures::title($b), $detail, $url, $target, $b['at'])
                : $add('backup_failed', 'danger', BackupFailures::title($b), $detail, $url, $target, $b['at']);
        }
        $crashes = Features::games() ? app(ManageGameServers::class)->crashes() : [];
        foreach ($crashes === [] ? [] : GameServer::query()->where('status', 'active')->findMany(array_keys($crashes)) as $game) {
            $c = $crashes[$game->id];
            $last = Carbon::createFromTimestamp($c['last'], ServerTime::zone());
            $add('game_crashed', $c['down'] ? 'danger' : 'warning',
                ManageGameServers::crashTitle($game->name, $c['down']),
                ucfirst(ManageGameServers::crashReason($c['result'])).' · '.$last->diffForHumans().($c['count'] > 1 ? ' · '.__('za posledních 24 hodin :n×', ['n' => $c['count']]) : ''),
                target: ['screen' => 'game', 'game_id' => $game->id], since: $last);
        }
        if ($admin && ($release = PanelRelease::available()) !== null) {
            $add('panel_update', 'info', __('K dispozici je WSPanel :version (tento server má :current)', ['version' => $release['version'], 'current' => PanelRelease::current()]),
                __('Aktualizace: Zabezpečení → Aktualizace, nebo na serveru :command', ['command' => PanelRelease::upgradeCommand()]), url('/updates'), ['screen' => 'updates'], $release['published_at']);
        }
        foreach ($admin ? RuntimeLifecycle::notices() : [] as $n) {
            // Runtimes are changed in the panel only: no screen of the app.
            $add(['eol' => 'runtime_eol', 'eol-soon' => 'runtime_expiring', 'new' => 'runtime_available'][strtok($n['key'], ':')], $n['level'], $n['title'], $n['detail'], $n['url']);
        }
        foreach ($admin ? app(ManageVulnerabilities::class)->notices() : [] as $n) {
            $n['key'] === 'packages_exploited'
                ? $add('packages_exploited', $n['level'], $n['title'], $n['detail'], url('/updates'), ['screen' => 'updates'])
                : $add('packages_vulnerable', $n['level'], $n['title'], $n['detail'], url('/updates'), ['screen' => 'updates']);
        }
        foreach ($admin ? app(Alerts::class)->attacks() : [] as $a) {
            // The protection is set in the panel only: no screen of the app.
            $add('site_attack', 'danger', __('Útok na :domain', ['domain' => $a['domain']]), Alerts::attackDetail($a), url('/shield'));
        }
        foreach ($admin ? rescue(fn () => app(ServerDns::class)->failing(), [], report: false) : [] as $r) {
            // Only a record that lies in a zone of the panel can be fixed there.
            $zone = in_array($r['type'], ['PTR', 'IP'], true) ? null : ManageSiteDns::zoneFor($r['name']);
            $add('server_dns', 'warning', ServerDns::problem($r), ServerDns::fix($r), url('/system'), $zone === null ? null : ['screen' => 'dns', 'zone' => (string) $zone->id]);
        }
        if ($admin) {
            $system = ['screen' => 'system'];
            try {
                $m = app(ServerMetrics::class)->now();
                foreach ($m['filesystems'] ?? [] as $f) {
                    $pct = $f['total'] > 0 ? 100 * $f['used'] / $f['total'] : 0;
                    if ($pct >= 85) {
                        $add('disk_full', $pct >= 95 ? 'danger' : 'warning', __('Disk :mount je zaplněný z ', ['mount' => $f['mount']]).round($pct).' %', 'Volno '.Number::fileSize($f['free'], 1), url('/storage'), $system);
                    }
                }
                foreach (app(DiskForecast::class)->soon($m['filesystems'] ?? []) as $mount => $days) {
                    $add('disk_filling', $days < DiskForecast::URGENT ? 'danger' : 'warning', Alerts::fullIn($mount, $days), __('Při současném tempu růstu. Co s tím, poradí Server → Disky a úložiště.'), url('/storage'), $system);
                }
                $mem = $m['memory'] ?? [];
                if (($mem['total'] ?? 0) > 0 && $mem['used'] / $mem['total'] >= 0.9) {
                    $add('memory_low', 'warning', __('Dochází paměť'), round(100 * $mem['used'] / $mem['total']).' % RAM je obsazeno', target: $system);
                }
                if (($m['load'][0] ?? 0) > max(1, (int) ($m['cpus'] ?? 1)) * 1.5) {
                    $add('server_overloaded', 'warning', __('Server je přetížený'), __('Zátěž ').$m['load'][0].__(' při ').$m['cpus'].__(' jádrech'), target: $system);
                }
            } catch (AgentException $e) {
                $add('agent_down', 'danger', __('Agent neodpovídá'), $e->getMessage());
            }
            try {
                foreach (app(ManageDatabaseServers::class)->status() as $engine => $db) {
                    if (($db['remote'] ?? false) && ($db['anywhere'] ?? false)) {
                        $add('database_public', 'warning', DatabaseServersPage::engineLabel($engine).__(' je přístupná z celého internetu'),
                            __('Port :port je otevřený všem. Bezpečnější je povolit jen vybrané adresy.', ['port' => $db['port']]), DatabaseServersPage::url(), ['screen' => 'firewall']);
                    }
                }
            } catch (AgentException) {
                // reported above when the agent is down
            }
        }
        foreach (Site::query()->where('enabled', false)->get() as $site) {
            $add('site_off', 'info', __(':domain je vypnutý', ['domain' => $site->domain]), __('Návštěvníci vidí stránku 503.'), target: $toSite($site));
        }

        $order = ['danger' => 0, 'warning' => 1, 'info' => 2];
        $time = fn (array $i): int => $i['since']?->getTimestamp() ?? PHP_INT_MAX;
        usort($items, fn ($a, $b) => [$order[$a['level']], $time($b)] <=> [$order[$b['level']], $time($a)]);

        return array_map(fn (array $i) => Arr::except($i, 'since'), $items);
    }
}

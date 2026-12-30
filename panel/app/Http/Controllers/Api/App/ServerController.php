<?php

namespace App\Http\Controllers\Api\App;

use App\Actions\Firewall\ManageFirewall;
use App\Actions\Firewall\ManageGeoblock;
use App\Actions\Firewall\SyncFirewall;
use App\Actions\ManagePanelAccess;
use App\Actions\Security\ManageFail2ban;
use App\Actions\Security\SshLogins;
use App\Actions\SyncCertificatesAndTasks;
use App\Actions\System\ManageSystem;
use App\Actions\System\ManageUpdates;
use App\Http\Controllers\Api\App\Concerns\DescribesTasks;
use App\Http\Controllers\Api\App\Concerns\RunsOnce;
use App\Livewire\Pages\UpdatesPage;
use App\Livewire\Server\ListFirewallRules;
use App\Models\Certificate;
use App\Models\FirewallRule;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Support\AgentTasks;
use App\Support\BackgroundJobs;
use App\Support\Countries;
use App\Support\PanelRelease;
use App\Support\RunningTasks;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/** Mobile API: the server itself, for its administrator (every route has can:admin). */
class ServerController
{
    use DescribesTasks;
    use RunsOnce;

    private const TIME = 'regex:/^([01][0-9]|2[0-3]):[0-5][0-9]$/D';

    private const HOSTNAME = 'regex:/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/D';

    public function __construct(private readonly ManageSystem $system, private readonly ManageUpdates $updates) {}

    public function firewall(SyncFirewall $sync, ManagePanelAccess $access, ManageGeoblock $geoblock): JsonResponse
    {
        rescue(fn () => $sync->handle(), report: false); // the stored rules while the agent is silent
        $status = Cache::get('firewall.status');

        return response()->json(['data' => ['active' => $status === null ? null : (bool) $status['active'], 'protected_ports' => self::protectedPorts(), 'synced_at' => $status['synced_at'] ?? null,
            'rules' => FirewallRule::query()->orderBy('port')->orderBy('id')->get()->map(fn (FirewallRule $r) => ['id' => $r->id, 'to' => $r->to, 'port' => $r->port, 'proto' => $r->proto,
                'action' => $r->action, 'from' => $r->from, 'description' => $r->description ?? $r->comment, 'deletable' => self::deletable($r)])->all(),
            'panel_access' => $access->current(), 'geoblock' => $geoblock->current()]]);
    }

    public function addRule(Request $request): JsonResponse
    {
        $data = $request->validate(['action' => ['required', 'in:allow,deny'], 'port' => ['required', 'integer', 'between:1,65535'], 'proto' => ['required', 'in:tcp,udp'],
            'from' => ['nullable', 'string', self::address()], 'description' => ['nullable', 'string', 'max:100']]);
        $this->idle('firewall');

        return $this->started(AgentTasks::queue('fw.add', ['title' => __('Přidání pravidla firewallu'), 'done' => __('Pravidlo přidáno')], ManageFirewall::class, 'add', [$data], key: 'firewall'));
    }

    public function removeRule(int $rule): JsonResponse
    {
        $r = FirewallRule::query()->findOrFail($rule);
        if (! self::deletable($r)) {
            throw new AgentException('conflict', __('Toto pravidlo chrání přístup k serveru, z panelu smazat nejde.'), 'panel');
        }
        $this->idle('firewall');

        return $this->started(AgentTasks::queue('fw.delete', ['title' => __('Mazání pravidla :to', ['to' => $r->to]), 'done' => __('Pravidlo smazáno')], ManageFirewall::class, 'delete', [$r], key: 'firewall'));
    }

    /** The list must cover the address the phone comes from: it cannot lock itself out. */
    public function panelAccess(Request $request, ManagePanelAccess $access): JsonResponse
    {
        $data = $request->validate(['allow' => ['present', 'array', 'max:200'], 'allow.*' => ['string', self::address()], 'public_hooks' => ['required', 'boolean']]);
        try {
            $access->set($data['allow'], (bool) $data['public_hooks'], $request->ip());
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['allow' => $e->getMessage()]);
        }

        return response()->json(['data' => $access->current()]);
    }

    public function geoblock(Request $request, ManageGeoblock $geoblock): JsonResponse
    {
        $data = $request->validate(['countries' => ['present', 'array', 'max:60'], 'countries.*' => ['string', Rule::in(Countries::codes())], 'scope' => ['required', 'in:admin,all']]);
        $this->idle('geoblock');
        $geoblock->set(array_values($data['countries']), $data['scope'], $request->ip());

        return response()->json(['data' => $geoblock->current()], 202);
    }

    public function bans(ManageFail2ban $fail2ban): JsonResponse
    {
        return response()->json(['data' => collect($fail2ban->bans())->map(fn (array $ips, string $jail) => ['jail' => $jail, 'addresses' => array_values($ips)])->values()->all()]);
    }

    public function unban(Request $request, ManageFail2ban $fail2ban): Response
    {
        $fail2ban->unban($request->validate(['address' => ['required', 'ip']])['address']);

        return response()->noContent();
    }

    public function certificates(SyncCertificatesAndTasks $sync): JsonResponse
    {
        rescue(fn () => $sync->certificates(), report: false);

        return response()->json(['data' => Certificate::query()->orderBy('domain')->get()->map(fn (Certificate $c) => ['id' => $c->id, 'domain' => $c->domain, 'mode' => $c->mode,
            'issuer' => $c->issuerLabel(), 'status' => $c->status, 'expires_at' => $c->not_after?->toIso8601String(), 'error' => $c->last_error])->all()]);
    }

    /** Why a certificate is not issued: DNS and the port as the server sees them. */
    public function checkCertificate(int $certificate, AgentClient $agent): JsonResponse
    {
        $r = $agent->call('ssl.check', ['domain' => Certificate::query()->findOrFail($certificate)->domain]);

        return response()->json(['data' => ['resolves_to' => array_values($r['resolves_to'] ?? []), 'server_addresses' => array_values($r['server_addresses'] ?? []),
            'dns_points_here' => (bool) ($r['dns_points_here'] ?? false), 'port_443_open' => (bool) ($r['port_443_open'] ?? false), 'dns_error' => ($r['dns_error'] ?? '') ?: null]]);
    }

    public function updates(): JsonResponse
    {
        $u = $this->updates->status();
        $panel = rescue(fn () => $this->updates->panelUpgradeStatus(), [], report: false);
        $release = PanelRelease::last();
        $available = PanelRelease::available()['version'] ?? null;

        return response()->json(['data' => [
            'packages' => array_map(fn (array $p) => ['name' => $p['name'], 'from' => $p['from'], 'to' => $p['to'], 'security' => (bool) ($p['security'] ?? false)], array_values($u['packages'] ?? [])),
            'auto_security' => (bool) ($u['auto_security'] ?? false), 'running' => RunningTasks::has('sys-upgrade'),
            'reboot' => ['required' => (bool) ($u['reboot_required'] ?? false), 'scheduled_at' => ($u['reboot_scheduled'] ?? '') ?: null,
                'auto' => (bool) ($u['auto_reboot'] ?? false), 'auto_time' => ($u['auto_reboot_time'] ?? '') ?: null],
            'panel' => ['version' => PanelRelease::current(), 'available' => $available, 'state' => $panel['state'] ?? null, 'upgrading_to' => ($panel['version'] ?? '') ?: null,
                // Why nothing is offered: never looked, the last look failed, or only releases are wanted.
                'checkable' => PanelRelease::checkable(), 'pre_releases' => PanelRelease::preReleases(), 'checked_at' => $release['checked_at'] ?? null, 'error' => $release['error'] ?? null,
                'standby_behind' => $available === null ? null : $this->updates->standbyBehind($available)],
        ]]);
    }

    public function refreshUpdates(): JsonResponse
    {
        $this->idle('updates-refresh');

        return $this->started(AgentTasks::queue('updates-refresh', ['title' => __('Hledání aktualizací'), 'done' => __('Hledání aktualizací dokončeno')], ManageUpdates::class, 'look', key: 'updates-refresh'));
    }

    public function installUpdates(Request $request): JsonResponse
    {
        $data = $request->validate(['what' => ['required', 'in:all,security,packages'], 'packages' => ['required_if:what,packages', 'array', 'max:500'], 'packages.*' => ['string', 'max:200']]);
        $this->idle('sys-upgrade');
        $packages = [];
        if ($data['what'] === 'packages') {
            // Only what has an update, as on the panel's page.
            $packages = array_values(array_intersect(array_column($this->updates->status()['packages'] ?? [], 'name'), $data['packages']));
            if ($packages === []) {
                throw ValidationException::withMessages(['packages' => __('Žádný z balíčků nemá aktualizaci.')]);
            }
        }
        $title = match ($data['what']) {
            'all' => __('Instalace všech aktualizací'), 'security' => __('Instalace bezpečnostních aktualizací'), default => __('Aktualizace :name', ['name' => implode(', ', array_slice($packages, 0, 5))])
        };
        $run = bin2hex(random_bytes(8));
        $job = $this->updates->upgrade($data['what'] === 'security', $packages, $run);
        Cache::put(UpdatesPage::SYS_RUN, ['run' => $run, 'title' => $title], now()->addDay()); // the panel's page shows its log

        return $this->started(BackgroundJobs::start('sys-upgrade', $job, ['title' => $title, 'done' => __('Aktualizace nainstalovány')]));
    }

    public function updateSettings(Request $request): Response
    {
        $data = $request->validate(['auto_security' => ['sometimes', 'boolean'], 'auto_reboot' => ['sometimes', 'boolean'], 'auto_reboot_time' => ['nullable', self::TIME], 'pre_releases' => ['sometimes', 'boolean']]);
        if (isset($data['auto_security'])) {
            $this->updates->setAutoSecurity((bool) $data['auto_security']);
        }
        if (isset($data['auto_reboot'])) {
            $this->system->setAutoReboot((bool) $data['auto_reboot'], $data['auto_reboot_time'] ?? null);
        }
        if (isset($data['pre_releases'])) {
            PanelRelease::setPreReleases((bool) $data['pre_releases']); // looks for a new version right away
        }

        return response()->noContent();
    }

    /** The panel goes away for a few minutes; the app asks /server/updates again. */
    public function upgradePanel(Request $request): JsonResponse
    {
        $release = PanelRelease::available();
        if ($release === null) {
            throw new AgentException('conflict', __('Tento server má nejnovější verzi.'), 'panel');
        }
        $force = (bool) ($request->validate(['force' => ['sometimes', 'boolean']])['force'] ?? false);
        if (! $force && $behind = $this->updates->standbyBehind($release['version'], fresh: true)) {
            throw new AgentException('conflict', ManageUpdates::behindText($behind), 'panel');
        }
        $this->updates->upgradePanel($release['version'], $force);

        return response()->json(['data' => ['version' => $release['version']]], 202);
    }

    public function reboot(Request $request): JsonResponse
    {
        $data = $request->validate(['at' => ['nullable', 'string', self::TIME]]);

        return response()->json(['data' => ['scheduled_at' => $this->system->reboot(1, $data['at'] ?? null)]], 202);
    }

    public function cancelReboot(): Response
    {
        $this->system->cancelReboot();

        return response()->noContent();
    }

    public function show(): JsonResponse
    {
        $s = $this->system->settings();
        $network = rescue(fn () => $this->system->network(), [], report: false);

        return response()->json(['data' => ['hostname' => $s['hostname'] ?? null, 'timezone' => $s['timezone'] ?? null, 'ntp' => (bool) ($s['ntp'] ?? false), 'ntp_synchronized' => (bool) ($s['ntp_synchronized'] ?? false),
            'time' => $s['time'] ?? null, 'swap_file_mb' => (int) round(($s['swap_file_size'] ?? 0) / 1048576), 'swappiness' => $s['swappiness'] ?? null,
            'interfaces' => array_map(fn (array $i) => ['name' => $i['name'], 'state' => $i['state'] ?? null, 'addresses' => array_values($i['addresses'] ?? [])], array_values($network['interfaces'] ?? []))]]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate(['hostname' => ['sometimes', 'required', 'string', self::HOSTNAME], 'timezone' => ['sometimes', 'required', 'string', 'timezone'], 'ntp' => ['sometimes', 'boolean']]);
        if (isset($data['hostname'])) {
            $this->system->setHostname($data['hostname']);
        }
        if (isset($data['timezone'])) {
            $this->system->setTimezone($data['timezone']);
        }
        if (isset($data['ntp'])) {
            $this->system->setNtp((bool) $data['ntp']);
        }

        return $this->show();
    }

    public function processes(Request $request): JsonResponse
    {
        $by = $request->validate(['sort' => ['nullable', 'in:cpu,memory']])['sort'] ?? 'cpu';

        return response()->json(['data' => collect($this->system->processes())->sortByDesc($by === 'memory' ? 'rss' : 'cpu')->take(100)->map(fn (array $p) => ['pid' => $p['pid'], 'start' => $p['start'],
            'user' => $p['user'], 'name' => $p['name'], 'cpu_percent' => $p['cpu'], 'memory' => $p['rss'], 'site' => $p['site'] ?? null])->values()->all()]);
    }

    /** start says it is still the process that was listed, not another with its number. */
    public function killProcess(Request $request, int $pid): Response
    {
        $data = $request->validate(['start' => ['required', 'integer', 'min:0'], 'force' => ['nullable', 'boolean']]);
        $this->system->kill($pid, (int) $data['start'], (bool) ($data['force'] ?? false));

        return response()->noContent();
    }

    /** Who is connected over SSH now, and the last day's sign-ins (the newest first). */
    public function ssh(SshLogins $ssh): JsonResponse
    {
        return response()->json(['data' => [
            'sessions' => array_map(fn (array $s) => ['id' => $s['id'], 'leader' => $s['leader'], 'user' => $s['user'], 'address' => $s['address'],
                'terminal' => ($s['tty'] ?? '') !== '', 'since' => ($s['since'] ?? '') ?: null, 'site' => ($s['site'] ?? '') ?: null], $ssh->sessions()),
            'logins' => array_map(fn (array $l) => ['at' => Carbon::createFromTimestamp(intdiv($l['at'], 1_000_000))->toIso8601String(), 'user' => $l['user'], 'address' => $l['address'],
                'method' => $l['method'], 'key' => ($l['key'] ?? '') ?: null, 'site' => ($l['site'] ?? '') ?: null], $ssh->recent()),
        ]]);
    }

    /** leader says it is still the connection that was listed, not another with its number. */
    public function endSsh(Request $request, string $session, SshLogins $ssh): Response
    {
        $ssh->end($session, (int) $request->validate(['leader' => ['required', 'integer', 'min:2']])['leader']);

        return response()->noContent();
    }

    /** @return list<int> */
    private static function protectedPorts(): array
    {
        return array_values(Cache::get('firewall.status')['protected_ports'] ?? [22, 80, 443]);
    }

    private static function deletable(FirewallRule $rule): bool
    {
        return $rule->isDeletable() && ! ($rule->action === 'allow' && in_array($rule->port, self::protectedPorts(), true));
    }

    private static function address(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) {
            if (! is_string($value) || ! ListFirewallRules::isIpOrCidr($value)) {
                $fail(__('Zadejte IP adresu nebo síť v CIDR.'));
            }
        };
    }
}

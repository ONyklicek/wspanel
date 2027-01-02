<?php

namespace App\Actions\Security;

use App\Actions\ManagePanelAccess;
use App\Models\Setting;
use App\Models\Site;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Support\CurrentClient;
use Illuminate\Support\Facades\Cache;

/**
 * Protection of the sites against attacks (an optional module). The panel
 * keeps the setting, the agent does the work: it follows the access logs and
 * blocks in the firewall. The setting is sent again whenever the agent has
 * another one: a new site, a changed domain, a server that took over.
 */
class ManageShield
{
    public const SETTING = 'shield';

    public const MODES = ['off', 'report', 'block'];

    public const LIMITS = ['requests' => 1200, 'scans' => 40, 'logins' => 15, 'attack' => 3000, 'minutes' => 15];

    /** The lowest and the highest the agent takes. */
    public const BOUNDS = ['requests' => [60, 100000], 'scans' => [10, 10000], 'logins' => [5, 1000], 'attack' => [300, 10000000], 'minutes' => [1, 1440]];

    /** How long "Pod útokem" lasts (minutes). */
    public const STRICT_MINUTES = 60;

    private const SENT = 'shield.sent';

    public function __construct(private readonly AgentClient $agent) {}

    /** @return array{enabled: bool, sites: array<int, string>, limits: array<string, int>, allow: list<string>} */
    public function settings(): array
    {
        $s = (array) Setting::get(self::SETTING, []);

        return [
            'enabled' => (bool) ($s['enabled'] ?? false),
            'sites' => array_filter((array) ($s['sites'] ?? []), fn ($m) => in_array($m, self::MODES, true)),
            'limits' => array_map(intval(...), array_intersect_key((array) ($s['limits'] ?? []), self::LIMITS)) + self::LIMITS,
            'allow' => array_values((array) ($s['allow'] ?? [])),
        ];
    }

    /**
     * @param  array<string, mixed>  $change
     *
     * @throws AgentException
     */
    public function save(array $change): void
    {
        $settings = array_merge($this->settings(), $change);
        $this->send($settings);
        Setting::put(self::SETTING, $settings);
    }

    /** @throws AgentException */
    public function setMode(Site $site, string $mode): void
    {
        $this->save(['sites' => [$site->id => $mode] + $this->settings()['sites']]);
    }

    /**
     * The administrator who turns it on is never blocked.
     *
     * @throws AgentException
     */
    public function enable(?string $currentIp): void
    {
        $allow = $this->settings()['allow'];
        if ($currentIp !== null && filter_var($currentIp, FILTER_VALIDATE_IP) && ! ManagePanelAccess::covers($allow, $currentIp)) {
            $allow[] = $currentIp;
        }
        $this->save(['enabled' => true, 'allow' => $allow]);
    }

    /** @throws AgentException */
    public function disable(): void
    {
        $this->save(['enabled' => false]);
    }

    /**
     * What happens now: who is blocked, the last events, sites under attack.
     *
     * @return array{config: array<string, mixed>, strict: array<string, int>, blocks: list<array<string, mixed>>, events: list<array<string, mixed>>, attacks: list<array{domain: string, since: int, peak: int, clients: int}>}
     *
     * @throws AgentException
     */
    public function status(): array
    {
        $s = $this->agent->call('shield.status');

        return ['config' => (array) ($s['config'] ?? []), 'strict' => (array) ($s['strict'] ?? []), 'blocks' => array_values($s['blocks'] ?? []),
            'events' => array_values($s['events'] ?? []), 'attacks' => array_values($s['attacks'] ?? [])];
    }

    /**
     * "Pod útokem" for a site, or for all ("*"); 0 minutes ends it.
     *
     * @throws AgentException
     */
    public function strict(string $domain, int $minutes = self::STRICT_MINUTES): void
    {
        $this->agent->call('shield.strict', ['domain' => $domain, 'minutes' => $minutes]);
    }

    /** @throws AgentException */
    public function unblock(string $prefix): void
    {
        $this->agent->call('shield.unblock', ['prefix' => $prefix]);
    }

    /**
     * Every minute: does the agent have what is set here?
     *
     * @throws AgentException
     */
    public function sync(): void
    {
        $settings = $this->settings();
        if (! $settings['enabled'] && Cache::get(self::SENT) === null) {
            return; // never used here
        }
        $has = self::hash($this->status()['config']);
        if (Cache::get(self::SENT) !== [self::hash($this->payload($settings)), $has]) {
            $this->send($settings);
        }
    }

    /**
     * @param  array{enabled: bool, sites: array<int, string>, limits: array<string, int>, allow: list<string>}  $settings
     *
     * @throws AgentException
     */
    private function send(array $settings): void
    {
        $payload = $this->payload($settings);
        $answer = $this->agent->call('shield.set', ['sites' => (object) $payload['sites']] + $payload);
        // The agent writes some of it its own way (1.2.3.4 as 1.2.3.4/32).
        Cache::forever(self::SENT, [self::hash($payload), self::hash((array) ($answer['config'] ?? []))]);
    }

    /**
     * @param  array{enabled: bool, sites: array<int, string>, limits: array<string, int>, allow: list<string>}  $settings
     * @return array{enabled: bool, sites: array<string, string>, limits: array<string, int>, allow: list<string>}
     */
    private function payload(array $settings): array
    {
        $sites = CurrentClient::unrestricted(fn () => Site::acrossClients()->orderBy('domain')->pluck('domain', 'id'))
            ->mapWithKeys(fn (string $domain, int $id) => [$domain => $settings['sites'][$id] ?? 'report'])->all();
        // Who may open the panel is let in to the sites too.
        $allow = array_values(array_unique([...$settings['allow'], ...(app(ManagePanelAccess::class)->current()['allow'] ?? [])]));

        return ['enabled' => $settings['enabled'], 'sites' => $sites, 'limits' => $settings['limits'], 'allow' => $allow];
    }

    /** @param  array<string, mixed>  $config */
    private static function hash(array $config): string
    {
        $sort = function (array &$a) use (&$sort): void {
            foreach ($a as &$v) {
                if (is_array($v)) {
                    $sort($v);
                }
            }
            array_is_list($a) ? sort($a) : ksort($a);
        };
        $sort($config);

        return hash('sha256', (string) json_encode($config));
    }

    public static function modeLabel(string $mode): string
    {
        return match ($mode) {
            'off' => __('Vypnuto'), 'block' => __('Blokuje'), default => __('Jen hlásí'),
        };
    }

    /** @param  array{kind?: string, reason?: string, count: int, cdn?: bool}  $e */
    public static function describe(array $e): string
    {
        $text = match ($e['kind'] ?? $e['reason'] ?? '') {
            'requests' => __('příliš mnoho požadavků: :n za minutu', ['n' => $e['count']]),
            'scans' => __('skenování webu (neexistující adresy)'),
            'logins' => __('zkoušení hesel: :n pokusů za minutu', ['n' => $e['count']]),
            'attack' => __('útok z mnoha adres: :n požadavků za minutu', ['n' => $e['count']]),
            default => (string) ($e['kind'] ?? $e['reason'] ?? ''),
        };

        return $text.(($e['cdn'] ?? false) ? ' · '.__('přes Cloudflare, zablokujte ji tam') : '');
    }
}

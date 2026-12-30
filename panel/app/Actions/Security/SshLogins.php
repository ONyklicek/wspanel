<?php

namespace App\Actions\Security;

use App\Models\Setting;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Notify\Notifier;
use App\Support\ServerTime;
use Illuminate\Support\Carbon;

/** Who signs in to the server over SSH: the notification, who is connected, ending it. */
class SshLogins
{
    /** The same account from the same address with the same key is told again after a pause this long. */
    public const QUIET_MINUTES = 60;

    /** More at once go in one message. */
    private const APART = 5;

    /** Of those, this many by name. */
    private const LISTED = 15;

    /** How many of the last day's the page and the phone show, of the server's accounts and of the sites'. */
    private const SHOWN = 50;

    /** This node's own, kept at a mirror's promotion (panel:mirror-node-local). */
    public const SINCE = 'ssh.logins_since';

    public const SEEN = 'ssh.logins_seen';

    public function __construct(private readonly AgentClient $agent, private readonly Notifier $notifier) {}

    /**
     * @return list<array{id: string, leader: int, user: string, address: string, tty?: string, since?: string, site?: string}>
     *
     * @throws AgentException
     */
    public function sessions(): array
    {
        return array_values($this->agent->call('sys.ssh_sessions')['sessions'] ?? []);
    }

    /**
     * The last day's, the newest first; a site's many do not push the server's out.
     *
     * @return list<array{at: int, user: string, address: string, method: string, key?: string, site?: string}>
     *
     * @throws AgentException
     */
    public function recent(): array
    {
        [$sites, $server] = collect($this->after((int) now()->subDay()->getTimestamp() * 1_000_000)['logins'])->partition(fn (array $l) => ($l['site'] ?? '') !== '');

        return $server->take(-self::SHOWN)->merge($sites->take(-self::SHOWN))->sortByDesc('at')->values()->all();
    }

    /**
     * @param  int  $leader  from sessions(): the number alone may be another connection's by now
     *
     * @throws AgentException
     */
    public function end(string $id, int $leader): void
    {
        $this->agent->call('sys.ssh_end', ['id' => $id, 'leader' => $leader]);
    }

    /**
     * New sign-ins to the server's accounts, told to the administrators. The
     * sites' own (their files over SFTP) are not: they come all day long.
     *
     * @return int how many were announced
     *
     * @throws AgentException
     */
    public function announce(): int
    {
        $since = (int) Setting::get(self::SINCE, 0);
        $answer = $this->after($since);
        if ($since === 0) {
            Setting::put(self::SINCE, $answer['now']); // nothing from before the panel watched

            return 0;
        }
        if ($answer['logins'] === []) {
            return 0;
        }
        $seen = array_filter((array) Setting::get(self::SEEN, []), fn ($at) => $at > $answer['now'] - self::QUIET_MINUTES * 60_000_000);
        $news = [];
        foreach ($answer['logins'] as $l) {
            $since = max($since, $l['at']);
            if (($l['site'] ?? '') !== '') {
                continue;
            }
            $who = $l['user'].' '.$l['address'].' '.($l['key'] ?? $l['method']);
            if (! isset($seen[$who]) || self::QUIET_MINUTES * 60_000_000 < $l['at'] - $seen[$who]) {
                $news[] = $l;
            }
            $seen[$who] = $l['at'];
        }
        if (count($news) > self::APART) {
            $lines = array_map(fn (array $l) => $l['user'].', '.$this->describe($l), array_slice($news, -self::LISTED));
            if (($more = count($news) - count($lines)) > 0) {
                $lines[] = __('a další: :count', ['count' => $more]);
            }
            $this->tell(__('Přihlášení přes SSH: :count', ['count' => count($news)]), implode("\n", $lines));
        } else {
            foreach ($news as $l) {
                $this->tell(__('Přihlášení přes SSH: :user', ['user' => $l['user']]), $this->describe($l)."\n".__('Nejste to vy? Spojení ukončíte v Zabezpečení → SSH.'));
            }
        }
        if ($answer['dropped'] > 0) {
            $this->tell(__('Neobvykle mnoho přihlášení přes SSH'), __('Za krátkou dobu jich bylo tolik, že :count nejstarších tu není vypsaných. Projděte je v Server → Logy.', ['count' => $answer['dropped']]));
        }
        Setting::put(self::SEEN, $seen);
        Setting::put(self::SINCE, $since);

        return count($news);
    }

    /** @param  array{method: string, key?: string}  $login */
    public static function how(array $login): string
    {
        return match (true) {
            ($login['key'] ?? '') !== '' => __('klíčem :key', ['key' => $login['key']]),
            $login['method'] === 'password', str_starts_with($login['method'], 'keyboard-interactive') => __('heslem'),
            default => $login['method'],
        };
    }

    /** @param  array{at: int, address: string, method: string, key?: string}  $login */
    private function describe(array $login): string
    {
        return __('z adresy :address, :how, :time', ['address' => $login['address'], 'how' => self::how($login),
            'time' => Carbon::createFromTimestamp(intdiv($login['at'], 1_000_000), ServerTime::zone())->format('j. n. H:i:s')]);
    }

    private function tell(string $title, string $body): void
    {
        $this->notifier->broadcast('logins', null, $title, $body, why: 'ssh_login');
    }

    /**
     * @return array{now: int, logins: list<array<string, mixed>>, dropped: int}
     *
     * @throws AgentException
     */
    private function after(int $since): array
    {
        $r = $this->agent->call('sys.ssh_logins', ['since' => $since]);

        return ['now' => (int) ($r['now'] ?? 0), 'logins' => array_values($r['logins'] ?? []), 'dropped' => (int) ($r['dropped'] ?? 0)];
    }
}

<?php

namespace App\Support;

use App\Actions\Dns\ManageSiteDns;
use App\Models\Site;

/**
 * Where the names of a site point in the public DNS: to the server's public
 * address, to one of the site's own (another router, a load balancer), or
 * nowhere the panel would know (a CDN, DNS run elsewhere) — then it neither
 * suggests the address records nor checks them.
 */
final class SiteAddress
{
    public const SERVER = 'server';

    public const OWN = 'own';

    public const OFF = 'off';

    public const MODES = [self::SERVER => 'Adresa serveru', self::OWN => 'Vlastní adresa', self::OFF => 'Nehlídat'];

    public static function mode(?Site $site): string
    {
        $mode = $site?->public_address['mode'] ?? self::SERVER;

        return isset(self::MODES[$mode]) ? $mode : self::SERVER;
    }

    /** @return array{ipv4: string, ipv6: string} both empty: not watched (or the server has none) */
    public static function of(?Site $site): array
    {
        return match (self::mode($site)) {
            self::OWN => ['ipv4' => (string) ($site->public_address['ipv4'] ?? ''), 'ipv6' => (string) ($site->public_address['ipv6'] ?? '')],
            self::OFF => ['ipv4' => '', 'ipv6' => ''],
            default => ['ipv4' => (string) config('panel.public_ipv4'), 'ipv6' => (string) config('panel.public_ipv6')],
        };
    }

    /** The site a name belongs to, of any client. */
    public static function siteOf(string $host): ?Site
    {
        $host = strtolower(rtrim($host, '.'));

        return Site::acrossClients()->get(['id', 'domain', 'edge_settings', 'public_address'])
            ->first(fn (Site $s) => in_array($host, ManageSiteDns::hosts($s), true));
    }

    /** What is kept for a choice made in a form; null = the server's address. */
    public static function from(string $mode, string $ipv4, string $ipv6): ?array
    {
        return match ($mode) {
            self::OWN => ['mode' => self::OWN, 'ipv4' => $ipv4, 'ipv6' => $ipv6],
            self::OFF => ['mode' => self::OFF],
            default => null,
        };
    }
}

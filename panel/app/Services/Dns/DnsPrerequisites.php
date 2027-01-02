<?php

namespace App\Services\Dns;

use App\Actions\Mail\ManageMailHosting;
use App\Models\MailDomain;
use App\Models\Site;
use App\Services\Mail\Deliverability;
use App\Support\PublicAddress;
use App\Support\SiteAddress;
use Illuminate\Support\Facades\Cache;

/**
 * DNS a feature needs before it works, asked before it is switched on:
 * a name that should point here (a certificate is issued only then) or the
 * mail host's SPF (forwarded mail passes SPF only then). Answers are kept
 * for the request, since a form asks the same thing several times per render.
 */
class DnsPrerequisites
{
    /** @var array<string, list<string>> */
    private array $memo = [];

    public function __construct(private readonly Resolver $dns) {}

    /**
     * Whether each name resolves to this server; null when it cannot tell
     * (no public address configured, a site whose address is not watched, or
     * a name only a local network knows).
     *
     * @param  list<string>  $hosts
     * @return list<array{label: string, ok: bool|null, detail: string, bad?: string}>
     */
    public function pointHere(array $hosts, ?Site $site = null): array
    {
        ['ipv4' => $v4, 'ipv6' => $v6] = SiteAddress::of($site);
        $own = SiteAddress::mode($site) === SiteAddress::OWN;
        $checks = [];
        foreach (array_values(array_unique(array_map('strtolower', $hosts))) as $host) {
            $ips = [...$this->records($host, DNS_A, 'ip'), ...$this->records($host, DNS_AAAA, 'ipv6')];
            $known = ($v4 !== '' || $v6 !== '') && PublicAddress::host($host);
            $here = ($v4 !== '' && in_array($v4, $ips, true)) || ($v6 !== '' && in_array($v6, $ips, true));
            $checks[] = ['label' => $host, 'ok' => $known ? $here : null, 'bad' => __('nemíří sem'),
                'detail' => $ips === [] ? ($known ? __('nepřekládá se; přidejte A záznam na :ip', ['ip' => $v4 !== '' ? $v4 : $v6]) : __('nepřekládá se'))
                    : implode(', ', $ips).($known && ! $here ? __($own ? ' (web má :ip)' : ' (server má :ip)', ['ip' => $v4 !== '' ? $v4 : $v6]) : '')];
        }

        return $checks;
    }

    /**
     * The mail host's SPF, when part of the mail goes to the given addresses
     * off the server (forwarded with an SRS sender at the mail host).
     *
     * @param  list<string>  $destinations
     * @return list<array{label: string, ok: bool|null, detail: string, bad?: string}>
     */
    public function forwardingSpf(array $destinations): array
    {
        $local = MailDomain::acrossClients()->pluck('domain')->map(fn ($d) => strtolower($d))->all();
        $leaves = collect($destinations)->contains(fn ($a) => ! in_array(strtolower((string) substr((string) strrchr((string) $a, '@'), 1)), $local, true));
        if (! $leaves) {
            return [];
        }
        $host = ManageMailHosting::mailHost();
        $spf = app(Deliverability::class)->hostSpf();

        return [['label' => __('SPF serveru pošty :host', ['host' => $host]), 'ok' => $spf['ok'],
            'detail' => ($spf['record'] ?? __('chybí')).__('; přeposlaná pošta ho potřebuje: :host TXT "v=spf1 a -all"', ['host' => $host])]];
    }

    /**
     * What a domain's mailboxes need: MX pointing at the mail host (else mail
     * for them goes elsewhere) and an SPF allowing this server (else what they
     * send lands in spam). Unknown (null) without a public address or for a
     * domain only a local network knows.
     *
     * @return list<array{label: string, ok: bool|null, detail: string, bad?: string}>
     */
    public function mailboxes(string $domain): array
    {
        $v4 = (string) config('panel.public_ipv4');
        $known = $v4 !== '' && PublicAddress::host($domain);
        $host = ManageMailHosting::mailHost();

        $mx = array_map(fn ($t) => rtrim(strtolower((string) $t), '.'), $this->records($domain, DNS_MX, 'target'));
        $spf = collect($this->records($domain, DNS_TXT, 'txt'))->first(fn ($t) => str_starts_with((string) $t, 'v=spf1'));

        return [
            ['label' => __('MX (příchozí pošta)'), 'ok' => $known ? in_array($host, $mx, true) : null,
                'detail' => $mx === [] ? __('chybí, má ukazovat na :host (pošta pro schránky jinak chodí jinam)', ['host' => $host])
                    : implode(', ', $mx).__(' (má být :host)', ['host' => $host])],
            ['label' => 'SPF', 'ok' => $known ? $spf !== null && Deliverability::spfAllowsServer($spf, $v4) : null,
                'detail' => $spf === null ? __('chybí TXT záznam v=spf1 (odeslaná pošta skončí ve spamu)') : $spf.__(' (nepovoluje tento server)')],
        ];
    }

    /**
     * mailboxes() kept a few minutes, for pages that show it on every render
     * (the domain list, the domain's page).
     *
     * @return list<array{label: string, ok: bool|null, detail: string, bad?: string}>
     */
    public static function mailboxesCached(string $domain): array
    {
        return Cache::remember('mail.dns.'.$domain, 300, fn () => app(self::class)->mailboxes($domain));
    }

    /**
     * @param  list<array{ok: bool|null}>  $checks
     * @return list<array{label: string, ok: bool|null, detail: string, bad?: string}>
     */
    public static function failing(array $checks): array
    {
        return array_values(array_filter($checks, fn ($c) => $c['ok'] === false));
    }

    /** @return list<string> */
    private function records(string $name, int $type, string $field): array
    {
        return $this->memo["{$name}|{$type}"] ??= $this->dns->records($name, $type, $field);
    }
}

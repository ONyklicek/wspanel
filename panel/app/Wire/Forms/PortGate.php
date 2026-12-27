<?php

namespace App\Wire\Forms;

use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use Illuminate\Support\Facades\Cache;
use NyonCode\WireCore\Foundation\Schema\Callout;
use NyonCode\WireForms\Components\Checkbox;

/**
 * Form fields of a firewall rule that would open a port to everyone: what
 * listens there now, and a confirmation when it runs as root or answers
 * without encryption. Nothing shows for a rule limited to an address, nor
 * while the agent cannot tell.
 */
final class PortGate
{
    /** @return list<mixed> */
    public static function fields(): array
    {
        return [
            Callout::make()->danger()->heading(__('Tohle by z internetu dostupné být nemělo'))
                ->content(fn ($get) => implode(' ', [...self::risks($get), self::advice()]))
                ->visible(fn ($get) => self::risks($get) !== []),
            Callout::make()->info()->heading(__('Co na portu běží'))
                ->content(fn ($get) => self::note($get))
                ->visible(fn ($get) => self::risks($get) === [] && self::note($get) !== null),
            Checkbox::make('open_anyway')->label(__('Rozumím riziku, otevřít port odkudkoli'))
                ->visible(fn ($get) => self::risks($get) !== [])
                ->rules(fn ($get) => self::risks($get) !== [] ? ['accepted'] : [])
                ->validationMessages(['accepted' => __('Omezte pravidlo na adresu v poli Odkud, nebo potvrďte, že port chcete otevřít všem.')]),
        ];
    }

    /** @return list<string> */
    private static function risks(callable $get): array
    {
        $port = self::exposed($get);
        $open = self::reachable($port);
        $out = [];
        foreach ($open as $l) {
            if ($l['root'] ?? false) {
                $out[] = __(':program běží jako root: kdo se přes něj dostane dovnitř, ovládne celý server.', ['program' => self::name($l)]);
            }
        }
        if ($open !== [] && ($port['plain_http'] ?? false)) {
            $out[] = __(':program odpovídá po nešifrovaném HTTP: hesla i data půjdou po síti čitelně.', ['program' => self::name($open[0])]);
        }

        return $out;
    }

    private static function note(callable $get): ?string
    {
        $port = self::exposed($get);
        if ($port === null) {
            return null;
        }
        if (($port['listeners'] ?? []) === []) {
            return __('Teď na portu nic neposlouchá. Cokoli se na něm později spustí, bude hned dostupné odkudkoli.');
        }
        $open = self::reachable($port);
        if ($open === []) {
            return __(':program poslouchá jen uvnitř serveru, pravidlo ho samo neotevře. Bezpečnější je nechat to tak a připojovat se SSH tunelem.', ['program' => self::name($port['listeners'][0])]);
        }

        return __('Odkudkoli bude dostupné: :programs.', ['programs' => implode(', ', array_map(self::name(...), $open))]);
    }

    private static function advice(): string
    {
        return __('Vyplňte Odkud, třeba svou současnou adresu :ip, nebo port nechte zavřený a připojujte se SSH tunelem.', ['ip' => (string) request()->ip()]);
    }

    /** @param  array<string, mixed>  $listener */
    private static function name(array $listener): string
    {
        $program = preg_replace('/\.service$/', '', (string) ($listener['unit'] ?? '')) ?: (string) ($listener['process'] ?? '');

        return $program === '' ? __('program uživatele :user', ['user' => (string) ($listener['user'] ?? '?')]) : $program;
    }

    /**
     * @param  array<string, mixed>|null  $port
     * @return list<array<string, mixed>>
     */
    private static function reachable(?array $port): array
    {
        return array_values(array_filter($port['listeners'] ?? [], fn (array $l) => ! ($l['local'] ?? false)));
    }

    /**
     * What the agent knows of the port, when the rule would open it to everyone.
     *
     * @return array<string, mixed>|null
     */
    private static function exposed(callable $get): ?array
    {
        $port = filter_var($get('port'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        $proto = $get('proto');
        $from = trim((string) $get('from'));
        if ($port === false || $get('action') !== 'allow' || ! in_array($proto, ['tcp', 'udp'], true)
            || ($from !== '' && ! str_ends_with($from, '/0'))
            || in_array($port, Cache::get('firewall.status')['protected_ports'] ?? [22, 80, 443], true)) {
            return null;
        }

        // One rendering asks several times; an agent that cannot tell holds nothing back.
        $known = Cache::remember("firewall.port.{$proto}.{$port}", 10, function () use ($port, $proto): array {
            try {
                return ['known' => true] + app(AgentClient::class)->call('fw.port', ['port' => $port, 'proto' => $proto]);
            } catch (AgentException) {
                return ['known' => false];
            }
        });

        return $known['known'] ? $known : null;
    }
}

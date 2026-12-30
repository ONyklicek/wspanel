<?php

namespace App\Support;

use App\Actions\Server\ManageMirror;
use Illuminate\Support\Carbon;
use Illuminate\Support\Number;

/**
 * What the agent's mirror.status means, in words: the same on the panel's
 * page and in the mobile app. The class keeps the status in $state.
 */
trait ReadsMirror
{
    public function role(): string
    {
        return (string) ($this->state['role'] ?? '');
    }

    public function roleLabel(?string $role = null): string
    {
        return __(ManageMirror::ROLES[$role ?? $this->role()] ?? (string) $role);
    }

    /** The other node answered with another WSPanel version. */
    public function versionsDiffer(): bool
    {
        $peer = (string) ($this->runtime()['peer']['version'] ?? '');

        return $peer !== '' && $peer !== (string) ($this->state['version'] ?? '');
    }

    /**
     * Whether the standby could take over now, as it says itself; the primary
     * has it from their last contact. Null: not known (no contact, or the
     * other server's older version does not say).
     */
    public function switchReady(): ?bool
    {
        $r = $this->readiness();

        return $r === null ? null : (bool) ($r['ready'] ?? false);
    }

    /** @return list<string> what a switchover waits for */
    public function switchWaitsFor(): array
    {
        return array_map(fn (array $b) => $this->blockText($b), array_values((array) ($this->readiness()['blocks'] ?? [])));
    }

    /** @return array<string, mixed>|null */
    private function readiness(): ?array
    {
        $r = match ($this->role()) {
            'standby' => $this->state['readiness'] ?? null,
            'primary' => ($this->runtime()['peer_up'] ?? false) ? ($this->runtime()['peer']['readiness'] ?? null) : null,
            default => null,
        };

        return is_array($r) ? $r : null;
    }

    /** @param  array<string, mixed>  $b */
    private function blockText(array $b): string
    {
        $engine = match ($b['engine'] ?? '') {
            'mariadb' => 'MariaDB',
            'postgresql' => 'PostgreSQL',
            'mongodb' => 'MongoDB',
            'instances' => __('Vyhrazený DB server'),
            default => (string) ($b['engine'] ?? ''),
        };
        $error = trim((string) ($b['error'] ?? ''));
        $text = match (true) {
            ($b['code'] ?? '') === 'first_sync' => __('První synchronizace ještě neskončila, zrcadlo nemá stav primáru.'),
            ($b['code'] ?? '') === 'action' => __('Právě probíhá jiná změna role.'),
            ($b['code'] ?? '') === 'copy' => __('Kopie není v pořádku: :what', ['what' => $this->copyText($error)]),
            ($b['code'] ?? '') !== 'seed' => (string) ($b['code'] ?? ''),
            ! empty($b['since']) && (int) ($b['bytes'] ?? 0) > 0 => __(':engine se plní z primáru: zkopírováno :size, začalo :ago.', ['engine' => $engine, 'size' => Number::fileSize((int) $b['bytes'], 1), 'ago' => $this->ago($b['since'])]),
            ! empty($b['since']) => __(':engine se plní z primáru, začalo :ago.', ['engine' => $engine, 'ago' => $this->ago($b['since'])]),
            $error !== '' => __('Naplnění :engine z primáru selhalo, zrcadlo to zkusí znovu.', ['engine' => $engine]),
            default => __(':engine čeká na naplnění z primáru.', ['engine' => $engine]),
        };

        if (($b['code'] ?? '') === 'copy') {
            return $text;
        }

        return $error === '' ? $text : $text.' '.__('Poslední chyba: :error', ['error' => AgentMessages::cs($error)]);
    }

    /** "sites: rsync: …" with the layer named as the Kopie card names it. */
    private function copyText(string $error): string
    {
        [$layer, $why] = array_pad(explode(': ', $error, 2), 2, '');

        return (isset(ManageMirror::LAYERS[$layer]) ? __(ManageMirror::LAYERS[$layer]) : $layer).': '.match (true) {
            $why === 'not copied yet' => __('ještě se nezkopírovalo'),
            (bool) preg_match('/^(\d+) s behind the primary$/', $why, $m) => __(':s s za primárem', ['s' => $m[1]]),
            default => (string) AgentMessages::cs($why),
        };
    }

    /** @return list<string> what a standby does not hold completely */
    private function incomplete(): array
    {
        return array_merge(
            array_map(fn ($e) => ['mariadb' => 'MariaDB', 'postgresql' => 'PostgreSQL'][$e] ?? (string) $e, array_values((array) ($this->state['unseeded'] ?? []))),
            ($this->state['copied'] ?? true) ? [] : [__('soubory webů')],
        );
    }

    public function paired(): bool
    {
        return ! empty($this->state['peer']);
    }

    /** @return array<string, mixed> */
    public function runtime(): array
    {
        return (array) ($this->state['status'] ?? []);
    }

    /**
     * The standby's sync: its own on the standby, on the primary as the
     * standby said at their last contact. Null: not known (no contact yet, or
     * the standby's older version does not say).
     *
     * @return array<string, mixed>|null
     */
    private function copy(): ?array
    {
        $c = match ($this->role()) {
            'standby' => $this->runtime(),
            'primary' => $this->runtime()['peer']['copy'] ?? null,
            default => null,
        };

        return is_array($c) ? $c : null;
    }

    /** @return array{color: string, label: string, note: string} the sync in one line */
    public function syncSummary(): array
    {
        $c = $this->copy();
        $up = (bool) ($this->runtime()['peer_up'] ?? false);
        if ($c === null) {
            return ['color' => 'gray', 'label' => __('neznámé'), 'note' => $up && ($this->runtime()['peer']['role'] ?? '') === 'standby'
                ? __('Zrcadlo má starší verzi WSPanelu, která stav synchronizace neposílá. Aktualizujte ho, nebo se podívejte v jeho panelu.')
                : __('Zrcadlo se zatím neozvalo.')];
        }
        $last = $this->ago($c['last_sync'] ?? null);
        $note = $last === '—' ? __('První synchronizace ještě neskončila.') : __('Poslední synchronizace: :ago', ['ago' => $last]);
        $failed = collect((array) ($c['layers'] ?? []))->contains(fn ($l) => ! ($l['ok'] ?? false));

        return match (true) {
            ! $up => ['color' => 'danger', 'label' => __('spojení přerušeno'), 'note' => $note.' · '.__('Níže je poslední známý stav.')],
            $failed => ['color' => 'danger', 'label' => __('chyba'), 'note' => $note],
            (bool) ($c['syncing'] ?? false) => ['color' => 'info', 'label' => __('právě běží'), 'note' => $note],
            $last === '—' => ['color' => 'gray', 'label' => __('čeká'), 'note' => $note],
            default => ['color' => 'success', 'label' => __('v pořádku'), 'note' => $note],
        };
    }

    /** @return list<array{key: string, label: string, ok: bool, detail: string, error: string, lag: ?float, at: ?string}> */
    public function layers(): array
    {
        $have = (array) ($this->runtime()['layers'] ?? []);
        if ($this->role() === 'primary') {
            // The copy is the standby's; of its own the primary has only what
            // concerns the pair (others are left from when it was a standby).
            $have = array_intersect_key($have, ['vip' => 1, 'windns' => 1]) + (array) ($this->copy()['layers'] ?? []);
        }
        $out = [];
        foreach (ManageMirror::LAYERS as $key => $label) {
            if (! isset($have[$key])) {
                continue;
            }
            $l = $have[$key];
            $out[] = [
                'key' => $key, 'label' => __($label), 'ok' => (bool) ($l['ok'] ?? false), 'detail' => (string) ($l['detail'] ?? ''),
                'error' => (string) ($l['error'] ?? ''), 'lag' => isset($l['lag_seconds']) ? (float) $l['lag_seconds'] : null, 'at' => $l['at'] ?? null,
            ];
        }

        return $out;
    }

    /** @return array<string, string> */
    private function homeOptions(): array
    {
        $peer = (array) ($this->state['peer'] ?? []);

        return ['' => __('žádný (provoz se sám nevrací)')]
            + array_filter([(string) ($this->state['node_id'] ?? '') => (string) ($this->state['name'] ?? ''), (string) ($peer['node_id'] ?? '') => (string) ($peer['name'] ?? '')]);
    }

    /** This fenced server is the main one: it rejoins by itself. */
    public function rejoinsAsHome(): bool
    {
        $r = (array) ($this->runtime()['peer']['return'] ?? []);

        return ($this->state['home'] ?? '') !== '' && $this->state['home'] === ($this->state['node_id'] ?? null)
            && ($r['due'] ?? false) && ($r['blocked'] ?? '') === '';
    }

    /**
     * The main server and how the way back to it goes. Null: none is set.
     *
     * @return array{name: string, color: string, note: string}|null
     */
    public function homeServer(): ?array
    {
        $home = (string) ($this->state['home'] ?? '');
        if ($home === '' || ! $this->paired()) {
            return null;
        }
        // The serving node decides: on the other one it is what that node said.
        $r = (array) (($this->role() === 'primary' ? $this->state['return'] ?? null : $this->runtime()['peer']['return'] ?? null) ?? []);
        $at = (string) ($r['at'] ?? '');
        [$color, $note] = match (true) {
            ! ($r['due'] ?? false) => ['gray', ''],
            ($r['blocked'] ?? '') === 'outages' => ['danger', __('Návrat je zastavený: 3 výpadky za 24 hodin. Zkontrolujte server, pak přepněte ručně, nebo znovu uložte nastavení.')],
            ($r['blocked'] ?? '') === 'failed' => ['danger', __('Návrat je zastavený: třikrát se nepovedl. Důvod je v událostech. Pak přepněte ručně, nebo znovu uložte nastavení.')],
            $at !== '' && ! str_starts_with($at, '0001') => ['info', __('Provoz se vrátí :when.', ['when' => Carbon::parse($at)->isPast() ? __('během chvíle') : Carbon::parse($at)->diffForHumans()])],
            default => ['warning', __('Provoz se vrátí, až bude hlavní server připojený a kopie úplná.')],
        };

        return ['name' => $this->homeOptions()[$home] ?? $home, 'color' => $color, 'note' => $note];
    }

    /** @return list<array{at: string, level: string, message: string}> */
    public function events(): array
    {
        return array_reverse(array_slice((array) ($this->runtime()['events'] ?? []), -20));
    }

    public function ago(?string $at): string
    {
        if ($at === null || $at === '' || str_starts_with($at, '0001')) {
            return '—';
        }

        return Carbon::parse($at)->diffForHumans();
    }

    /** Whether the server's role and state let it do this now. */
    public function allows(string $action): bool
    {
        return match ($action) {
            'sync' => $this->role() === 'standby',
            // While the primary answers this is a planned switchover: not
            // offered before it can work (switchWaitsFor() says why). Without
            // the primary it stays, for an emergency.
            'promote' => $this->role() === 'standby' && ! ($this->switchReady() === false && ($this->runtime()['peer_up'] ?? false)),
            'switchover' => $this->role() === 'primary' && $this->paired() && $this->switchReady() !== false,
            'rejoin', 'unfence' => $this->role() === 'fenced',
            default => false,
        };
    }

    /**
     * What a promotion now would have to be allowed despite.
     *
     * @return list<array{key: string, label: string, detail: string}>
     */
    public function overrides(): array
    {
        return array_values(array_filter([
            $this->versionsDiffer() ? ['key' => 'allow_version_mismatch', 'label' => __('Povýšit i přes jinou verzi WSPanelu'),
                'detail' => __('Primár má jinou verzi (:peer, tento server :own). Stav novější verze nemusí starší kód správně převzít: nejdřív raději sjednoťte verze.', ['peer' => (string) ($this->runtime()['peer']['version'] ?? '?'), 'own' => (string) ($this->state['version'] ?? '?')])] : null,
            $this->incomplete() !== [] ? ['key' => 'allow_unseeded', 'label' => __('Povýšit i s neúplnou replikou'),
                'detail' => __('Zrcadlo ještě nemá všechna data (:what): weby by po povýšení běžely neúplné. Raději počkejte, až se kopie dokončí.', ['what' => implode(', ', $this->incomplete())])] : null,
            in_array(true, (array) ($this->runtime()['probes'] ?? []), true) ? ['key' => 'allow_primary_up', 'label' => __('Povýšit, i když web primáru odpovídá'),
                'detail' => __('Selhalo jen spojení zrcadla, weby primáru ale podle všeho dál běží. Běžely by dva primáry a co by se zapsalo na starém, se ztratí. Nejdřív primár vypněte.')] : null,
        ]));
    }

    /** Why this fenced server does not serve. */
    public function fencedReason(): string
    {
        return match ($this->state['fenced'] ?? '') {
            'isolated' => __('ztratil spojení se zrcadlem i se svědky (sám se vrátí, když zrcadlo nepřevzalo provoz)'),
            'replaced' => ($this->state['rejoin'] ?? false) ? __('druhý server převzal provoz plánovaně; tento server se sám připojí zpět jako zrcadlo') : ($this->rejoinsAsHome() ? __('druhý server převzal provoz při výpadku; tento je hlavní, proto se sám připojí zpět a pak převezme provoz') : __('druhý server převzal provoz')),
            'switchover' => __('plánované přepnutí'),
            'starting' => __('po startu čeká na potvrzení zrcadla (sám začne obsluhovat, jakmile zrcadlo odpoví, nebo po době přepnutí, když zrcadlo mlčí, svědek odpovídá a plovoucí IP nikdo nedrží)'),
            default => (string) ($this->state['fenced'] ?? ''),
        };
    }
}

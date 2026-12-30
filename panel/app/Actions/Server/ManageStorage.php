<?php

namespace App\Actions\Server;

use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use Illuminate\Support\Number;

/**
 * The server's disks and what is kept where. Backups, databases and mail can
 * be moved to another disk; their path stays the same (the agent binds the new
 * folder over it).
 */
class ManageStorage
{
    /** What the agent's places and other data are called. */
    public const KINDS = [
        'backups' => 'Zálohy webů, databází, pošty a serveru', 'game_backups' => 'Zálohy herních serverů',
        'sites' => 'Weby', 'games' => 'Herní servery', 'mail' => 'Pošta', 'mariadb' => 'MariaDB', 'postgresql' => 'PostgreSQL', 'mongodb' => 'MongoDB',
        'db_instances' => 'Vyhrazené databázové servery', 'logs' => 'Systémové logy',
    ];

    /** Why a disk cannot take the server's data. */
    public const WHY = [
        'system' => 'systémový disk', 'type' => 'souborový systém neumí linuxová práva', 'temporary' => 'není v /etc/fstab, po restartu by zmizel',
    ];

    /** Why a disk with data on it cannot be connected as it is. */
    public const FOUND_WHY = [
        'raid' => 'Je součástí softwarového RAIDu. Pole nejdřív sestavte ve správě serveru.',
        'lvm' => 'Je v LVM. Skupinu svazků nejdřív aktivujte ve správě serveru.',
        'encrypted' => 'Je zašifrovaný. Nejdřív ho odemkněte ve správě serveru.',
        'type' => 'Tento souborový systém panel připojit neumí.',
        'twice' => 'V serveru je i jeho kopie se stejným označením (UUID), takže by se mohl připojit ten druhý.',
    ];

    /** Why a disk with something on it cannot be formatted. */
    public const USED_WHY = [
        'fstab' => 'Je v nastavení serveru (/etc/fstab, /etc/crypttab nebo systemd), jen teď není připojený. Nejdřív ho z nastavení odeberte.',
        'raid' => 'Je součástí RAIDu, LVM nebo ZFS. Nejdřív ho vyřaďte ve správě serveru.',
        'open' => 'Má ho otevřený jiný program, třeba virtuální stroj.',
        'twice' => 'Vede k němu víc cest, je vidět vícekrát.',
    ];

    /** Into how many parts a disk can be divided. */
    public const MOST_PARTS = 4;

    /** What a disk can be formatted to. */
    public const FILESYSTEMS = ['ext4' => 'ext4 (doporučeno)', 'xfs' => 'XFS', 'exfat' => 'exFAT (čte ho i Windows)'];

    /** The form's value for a place's own folder. */
    public const DEFAULT = 'default';

    public function __construct(
        private readonly AgentClient $agent,
    ) {}

    /**
     * @return array{disks: list<array<string, mixed>>, places: list<array<string, mixed>>, others: list<array<string, mixed>>, blank: list<array<string, mixed>>, found: list<array<string, mixed>>, used: list<array<string, mixed>>, parts: list<array<string, mixed>>}
     *
     * @throws AgentException
     */
    public function status(): array
    {
        $out = $this->agent->call('storage.status');

        return ['disks' => $out['disks'] ?? [], 'places' => $out['places'] ?? [], 'others' => $out['others'] ?? [], 'blank' => $out['blank'] ?? [], 'found' => $out['found'] ?? [], 'used' => $out['used'] ?? [], 'parts' => $out['parts'] ?? []];
    }

    /**
     * Where a place can be moved: disk => label.
     *
     * @param  array<string, mixed>  $status
     * @return array<string, string>
     */
    public static function targets(array $status, string $kind): array
    {
        $place = collect($status['places'] ?? [])->firstWhere('kind', $kind);
        if ($place === null || ! ($place['movable'] ?? false)) {
            return [];
        }
        $out = [];
        if ($place['moved'] ?? false) {
            $out[self::DEFAULT] = __('Výchozí místo (:path)', ['path' => $place['path']]);
        }
        foreach ($status['disks'] ?? [] as $d) {
            if (($d['usable'] ?? false) && $d['mount'] !== $place['disk']) {
                $out[$d['mount']] = __(':mount – volno :free', ['mount' => $d['mount'], 'free' => Number::fileSize($d['free'], 1)]);
            }
        }

        return $out;
    }

    /** The first folder a new disk can be mounted at. */
    public static function freeMount(array $status, array $taken = []): string
    {
        $taken = [...$taken, ...array_column($status['disks'] ?? [], 'mount')];
        for ($i = 1; in_array($mount = '/data'.($i > 1 ? $i : ''), $taken, true); $i++);

        return $mount;
    }

    /**
     * Formats an empty disk and mounts it for good. The size and the serial
     * number go along: the name alone may be another disk's after a restart.
     *
     * @param  array<string, mixed>  $disk  one of status()['blank']
     * @return array<string, mixed> the agent's job
     *
     * @throws AgentException
     */
    public function prepare(array $disk, string $mount, bool $oldData): array
    {
        return $this->agent->call('storage.prepare', ['name' => $disk['name'], 'size' => $disk['size'], 'serial' => $disk['serial'] ?? '', 'mount' => $mount, 'old_data' => $oldData]);
    }

    /**
     * Formats a whole disk divided into parts, or one with something on it
     * that is given up. What was seen on it goes along too: anything else is
     * not erased.
     *
     * @param  array<string, mixed>  $disk  one of status()['blank'] or ['used']
     * @param  list<array{mount: string, size: int}>  $parts  bytes, the last one 0 = the rest
     * @return array<string, mixed> the agent's job
     *
     * @throws AgentException
     */
    public function format(array $disk, array $parts, bool $oldData, string $fs = 'ext4'): array
    {
        return $this->agent->call('storage.prepare', ['name' => $disk['name'], 'size' => $disk['size'], 'serial' => $disk['serial'] ?? '', 'old_data' => $oldData,
            'fs' => $fs, 'parts' => $parts, 'erase' => isset($disk['content']), 'content' => $disk['content'] ?? '']);
    }

    /**
     * Formats one partition; the others on its disk stay as they are.
     *
     * @param  array<string, mixed>  $part  one of status()['parts']
     * @return array<string, mixed> the agent's job
     *
     * @throws AgentException
     */
    public function formatPart(array $part, string $mount, string $fs): array
    {
        return $this->agent->call('storage.format_part', self::seen($part) + ['fs' => $fs, 'mount' => $mount]);
    }

    /**
     * Deletes one partition, so that the one before it can be enlarged.
     *
     * @param  array<string, mixed>  $part  one of status()['parts']
     * @return array<string, mixed> the agent's job
     *
     * @throws AgentException
     */
    public function dropPart(array $part): array
    {
        return $this->agent->call('storage.drop_part', self::seen($part));
    }

    /** @return array<string, mixed> what a partition is known by */
    private static function seen(array $part): array
    {
        return ['name' => $part['name'], 'size' => $part['size'], 'serial' => $part['serial'] ?? '', 'content' => $part['content']];
    }

    /**
     * Unmounts a disk nothing needs and takes it out of /etc/fstab. Its data stays on it.
     *
     * @param  array<string, mixed>  $disk  one of status()['disks']
     * @return array<string, mixed> the agent's job
     *
     * @throws AgentException
     */
    public function detach(array $disk): array
    {
        return $this->agent->call('storage.detach', ['mount' => $disk['mount'], 'device' => $disk['device'] ?? '', 'total' => $disk['total']]);
    }

    /** What keeps a disk connected, in words; null = nothing the user could do about it. */
    public static function staysText(string $why, string $by): ?string
    {
        return match ($why) {
            'place' => in_array($by, ['sites', 'games'], true)
                ? __('Odpojit nejde, leží na něm: :what.', ['what' => __(self::KINDS[$by])])
                : __('Odpojit nejde, leží na něm: :what. Nejdřív je přesuňte jinam.', ['what' => __(self::KINDS[$by] ?? $by)]),
            'site' => __('Odpojit nejde, používá ho web :site. Nejdřív ho odeberte v jeho síťových discích.', ['site' => $by]),
            'offsite' => __('Odpojit nejde, kopírují se na něj zálohy (:path). Nejdřív kopírování vypněte, nebo zvolte jiné úložiště záloh. Vypnout jen plán záloh nestačí.', ['path' => $by]),
            'swap' => __('Odpojit nejde, je na něm swap (:path).', ['path' => $by]),
            'bound' => __('Odpojit nejde, jeho složka je připojená i jako :path.', ['path' => $by]),
            'nested' => __('Odpojit nejde, uvnitř je připojený další disk (:path).', ['path' => $by]),
            'unit' => __('Odpojit nejde, připojuje ho vlastní jednotka systemd.'),
            'zfs' => __('Odpojit nejde, ZFS se spravuje vlastními nástroji.'),
            default => null,
        };
    }

    /**
     * Mounts a disk that holds data as it is, for good. Nothing is formatted.
     *
     * @param  array<string, mixed>  $disk  one of status()['found']
     * @return array<string, mixed> the agent's job
     *
     * @throws AgentException
     */
    public function attach(array $disk, string $mount): array
    {
        return $this->agent->call('storage.attach', ['name' => $disk['name'], 'uuid' => $disk['uuid'] ?? '', 'size' => $disk['size'], 'mount' => $mount]);
    }

    /**
     * What the filesystem of a disk can be grown by; null = nothing, or
     * something is in the way of it.
     *
     * @param  array<string, mixed>  $disk  one of status()['disks']
     * @return array{kind: string, device: string, by: int}|null
     */
    public static function growth(array $disk): ?array
    {
        $grow = $disk['grow'] ?? null;

        return $grow === null || ($grow['blocked'] ?? '') !== '' ? null : $grow;
    }

    /**
     * Grows a filesystem into the unused room behind it, while it is in use.
     *
     * @param  int|null  $by  bytes, of a volume group; null = all there is
     * @return array<string, mixed> the agent's job
     *
     * @throws AgentException
     */
    public function grow(array $disk, ?int $by = null): array
    {
        $grow = self::growth($disk);

        return $this->agent->call('storage.grow', ['mount' => $disk['mount'], 'device' => $grow['device'] ?? '', 'by' => min($by ?? PHP_INT_MAX, $grow['by'] ?? 0)]);
    }

    /**
     * The disks are asked for their size again.
     *
     * @return list<string> those that are larger than the server knew
     *
     * @throws AgentException
     */
    public function rescan(): array
    {
        return $this->agent->call('storage.rescan')['grown'] ?? [];
    }

    /**
     * @return array<string, mixed> the agent's job
     *
     * @throws AgentException
     */
    public function move(string $kind, string $disk): array
    {
        return $this->agent->call('storage.move', ['kind' => $kind, 'disk' => $disk === self::DEFAULT ? '' : $disk]);
    }
}

<?php

namespace App\Actions\Sites;

use App\Models\AgentTask;
use App\Models\Site;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Support\AgentTasks;

/**
 * A site's disks (SMB share, FTP/FTPS or SFTP server, a folder on a disk of
 * the server itself) mounted at
 * <home>/mounts/<name>, writable by the site. The agent keeps the list and
 * the passwords; the panel never stores either.
 */
class ManageSiteMounts
{
    public const TYPES = ['smb' => 'SMB (Windows, NAS, Samba)', 'ftp' => 'FTP / FTPS', 'sftp' => 'SFTP (SSH)', 'local' => 'Místní disk (jen na tomto serveru)'];

    public const SMB_VERSIONS = ['3.1.1' => 'SMB 3.1.1', '3.0' => 'SMB 3.0', '2.1' => 'SMB 2.1', '2.0' => 'SMB 2.0', '1.0' => 'SMB 1 (staré NAS)'];

    public const FTP_TLS = ['' => 'bez šifrování', 'explicit' => 'FTPS explicitní (AUTH TLS)', 'implicit' => 'FTPS implicitní (port 990)'];

    /** @var array<string, list<array<string, mixed>>> per request (scoped): a settings page asks several times */
    private array $listed = [];

    public function __construct(
        private readonly AgentClient $agent,
    ) {}

    /** @return list<array{mount: array<string, mixed>, path: string, unit: string, active: string}> */
    public function list(Site $site): array
    {
        return $this->listed[$site->domain] ??= rescue(fn () => $this->agent->call('site.mounts', ['domain' => $site->domain])['mounts'] ?? [], [], report: false);
    }

    /** Where a disk is from, as people write it. */
    public static function source(array $mount): string
    {
        $path = (string) ($mount['path'] ?? '');

        return match ($mount['type'] ?? '') {
            'local' => $path,
            'smb' => '//'.$mount['host'].'/'.$mount['share'].($path !== '' ? '/'.$path : ''),
            default => ($mount['type'] ?? '').'://'.($mount['host'] ?? '').'/'.$path,
        };
    }

    /** @return list<array{mount: string, free: int, total: int}> the server's own disks a site can have a folder on */
    public function localDisks(Site $site): array
    {
        return rescue(fn () => $this->agent->call('site.mounts', ['domain' => $site->domain])['disks'] ?? [], [], report: false);
    }

    /**
     * What an SMB server offers the account (for a form, so nobody has to
     * know the server's layout): without a share the shares, with one the
     * folders in path and whether the account may write there.
     *
     * @param  array{host: string, port?: int, user: string, password?: string, domain?: string, encrypt?: bool, share?: string, path?: string}  $connection
     * @return array{shares?: list<array{name: string, comment?: string}>, dirs?: list<string>, path?: string, writable?: bool}
     *
     * @throws AgentException
     */
    public function browse(array $connection): array
    {
        return $this->agent->call('smb.browse', array_filter([
            'host' => trim((string) ($connection['host'] ?? '')), 'port' => (int) ($connection['port'] ?? 0),
            'user' => trim((string) ($connection['user'] ?? '')), 'password' => (string) ($connection['password'] ?? ''),
            'domain' => trim((string) ($connection['domain'] ?? '')), 'encrypt' => (bool) ($connection['encrypt'] ?? false),
            'share' => trim((string) ($connection['share'] ?? '')), 'path' => trim((string) ($connection['path'] ?? ''), ' /'),
        ], fn ($v) => $v !== '' && $v !== 0 && $v !== false));
    }

    /**
     * Connects the disk (in the background); nothing is kept when it does not
     * connect.
     *
     * @param  array<string, mixed>  $mount
     *
     * @throws AgentException
     */
    public function add(Site $site, array $mount, string $password, bool $takeOver = false): AgentTask
    {
        return $this->change($site, 'add', $mount, $password, __('Připojení disku :name', ['name' => $mount['name'] ?? '']), __('Disk :name připojen', ['name' => $mount['name'] ?? '']), $takeOver ? ['take_over' => true] : []);
    }

    /** @throws AgentException */
    public function remove(Site $site, string $name): AgentTask
    {
        return $this->change($site, 'remove', ['name' => $name], null, __('Odpojení disku :name', ['name' => $name]), __('Disk :name odpojen', ['name' => $name]));
    }

    /** @throws AgentException */
    public function remount(Site $site, string $name): AgentTask
    {
        return $this->change($site, 'remount', ['name' => $name], null, __('Připojení disku :name', ['name' => $name]), __('Disk :name připojen', ['name' => $name]));
    }

    /** What connecting found: processes that do not see the disk yet, the server's key. */
    public function changed(AgentTask $task): void
    {
        $out = (array) $task->output;
        if ($task->status !== AgentTask::DONE) {
            return;
        }
        if (($out['writable'] ?? null) === false && ($out['type'] ?? '') === 'local') {
            $task->update(['done_title' => __('Disk připojen, ale web na něj nemůže zapisovat'),
                'body' => __('Složka nepatří uživateli webu. Disk odpojte a připojte znovu s volbou Předat soubory webu.')]);
        } elseif (($out['writable'] ?? null) === false) {
            $task->update(['done_title' => __('Disk připojen, ale účet na něj nesmí zapisovat'),
                'body' => __('Soubory na disku patří uživateli webu, zápis odmítl server SMB/FTP. Dejte účtu právo zápisu (u Windows sdílení „Změnit“ ve sdílení i v zabezpečení NTFS, u NAS čtení i zápis ke sdílené složce), pak disk připojte znovu. Nebo ho připojte jen pro čtení.')]);
        } elseif (($out['not_visible_to'] ?? []) !== []) {
            $task->update(['done_title' => __('Disk připojen, některé procesy ho ještě nevidí'),
                'body' => __('Běžely už před připojením: :units. Do disku zapíšou až po restartu (do té doby zápis selže, nic se neuloží jinam).', ['units' => implode(', ', $out['not_visible_to'])])]);
        } elseif (($out['host_keys'] ?? []) !== []) {
            $task->update(['body' => __('klíč serveru (ověřte u správce serveru): :keys', ['keys' => implode(', ', $out['host_keys'])])]);
        }
    }

    /**
     * @param  array<string, mixed>  $mount
     * @param  array<string, mixed>  $extra
     */
    private function change(Site $site, string $action, array $mount, ?string $password, string $title, string $done, array $extra = []): AgentTask
    {
        $params = ['domain' => $site->domain, 'action' => $action, 'mount' => $mount] + $extra;
        if ($password !== null) {
            $params['password'] = $password;
        }
        unset($this->listed[$site->domain]);
        $job = $this->agent->call('site.mount', $params);

        return AgentTasks::start($job, 'site.mount', ['title' => $title, 'done' => $done], self::class.'@changed', $site);
    }
}

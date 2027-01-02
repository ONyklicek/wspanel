<?php

namespace App\Actions\Server;

use App\Models\AgentTask;
use App\Models\Site;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Support\AgentMessages;
use App\Support\AgentTasks;
use App\Support\ServerTime;
use Illuminate\Support\Carbon;

/**
 * Copies of backups outside the system disk, in one or two places at once (a
 * disk of this server and one outside it, each with its own settings): S3-compatible storage, FTP, SMB
 * or another disk of the server. The agent keeps the
 * credentials (the secret never comes back to the panel) and uploads every
 * new backup of a site or a database.
 */
class ManageOffsite
{
    /** Common providers: endpoint template, region hint, path-style addressing. */
    public const PROVIDERS = [
        'aws' => ['label' => 'Amazon S3', 'endpoint' => 'https://s3.eu-central-1.amazonaws.com', 'region' => 'eu-central-1', 'path_style' => false],
        'r2' => ['label' => 'Cloudflare R2', 'endpoint' => 'https://<account-id>.r2.cloudflarestorage.com', 'region' => 'auto', 'path_style' => true],
        'b2' => ['label' => 'Backblaze B2', 'endpoint' => 'https://s3.eu-central-003.backblazeb2.com', 'region' => 'eu-central-003', 'path_style' => true],
        'wasabi' => ['label' => 'Wasabi', 'endpoint' => 'https://s3.eu-central-1.wasabisys.com', 'region' => 'eu-central-1', 'path_style' => true],
        'other' => ['label' => 'Jiné (MinIO, Hetzner, …)', 'endpoint' => 'https://', 'region' => 'us-east-1', 'path_style' => true],
    ];

    /** The provider an endpoint belongs to (for the form's preset). */
    public static function providerOf(string $endpoint): string
    {
        $host = (string) parse_url($endpoint, PHP_URL_HOST);

        return match (true) {
            str_ends_with($host, '.amazonaws.com') => 'aws',
            str_ends_with($host, '.r2.cloudflarestorage.com') => 'r2',
            str_ends_with($host, '.backblazeb2.com') => 'b2',
            str_ends_with($host, '.wasabisys.com') => 'wasabi',
            default => 'other',
        };
    }

    public function __construct(
        private readonly AgentClient $agent,
    ) {}

    public const MAIN = '';

    public const SECOND = 'second';

    /**
     * Both storages, as they are set.
     *
     * @return array<string, array{configured: bool, has_secret: bool, config: array<string, mixed>}> keyed MAIN, SECOND
     *
     * @throws AgentException
     */
    public function status(): array
    {
        $out = $this->agent->call('offsite.get');
        $one = fn (array $s): array => ['configured' => (bool) ($s['configured'] ?? false), 'has_secret' => (bool) ($s['has_secret'] ?? false), 'config' => (array) ($s['config'] ?? [])];

        return [self::MAIN => $one($out), self::SECOND => $one((array) ($out['second'] ?? []))];
    }

    /** Whether new backups are copied off-site (false when the agent cannot say). */
    public function enabled(): bool
    {
        try {
            return collect($this->status())->contains(fn (array $s) => (bool) ($s['config']['enabled'] ?? false));
        } catch (AgentException) {
            return false;
        }
    }

    public const TYPES = ['s3' => 'S3 (Amazon S3, Cloudflare R2, Backblaze B2, Wasabi, MinIO)', 'ftp' => 'FTP / FTPS', 'smb' => 'SMB (Windows / NAS sdílená složka)', 'local' => 'Místní disk (další disk tohoto serveru)'];

    public const FTP_TLS = ['explicit' => 'FTPS – explicitní TLS (port 21)', 'implicit' => 'FTPS – implicitní TLS (port 990)', 'none' => 'Bez šifrování (nedoporučeno)'];

    /**
     * Saves the storage; the agent tests it with an upload first. An empty
     * secret / password keeps the stored one.
     *
     * @param  array<string, mixed>  $data  form data (fields of the chosen type)
     *
     * @throws AgentException
     */
    public function save(array $data, string $store = self::MAIN): void
    {
        $type = (string) ($data['type'] ?? 's3');
        $params = [
            'enabled' => (bool) ($data['enabled'] ?? false),
            'type' => $type,
            'prefix' => trim((string) ($data['prefix'] ?? '')),
            'keep_days' => (int) ($data['keep_days'] ?? 30),
        ];
        if ($type === 's3') {
            $params += [
                'endpoint' => trim((string) ($data['endpoint'] ?? '')),
                'region' => trim((string) ($data['region'] ?? '')),
                'bucket' => trim((string) ($data['bucket'] ?? '')),
                'path_style' => (bool) ($data['path_style'] ?? true),
                'access_key' => trim((string) ($data['access_key'] ?? '')),
                'secret_key' => (string) ($data['secret_key'] ?? ''),
            ];
        } elseif ($type === 'local') {
            $params['prefix'] = '';
            $params['path'] = trim((string) ($data['path'] ?? ''));
        } else {
            $params += [
                'host' => trim((string) ($data['host'] ?? '')),
                'port' => (int) ($data['port'] ?? 0),
                'username' => trim((string) ($data['username'] ?? '')),
                'password' => (string) ($data['password'] ?? ''),
            ];
            $params += $type === 'ftp'
                ? ['ftp_tls' => (string) ($data['ftp_tls'] ?? 'explicit'), 'tls_pin' => trim((string) ($data['tls_pin'] ?? ''))]
                : ['share' => trim((string) ($data['share'] ?? '')), 'smb_domain' => trim((string) ($data['smb_domain'] ?? '')), 'smb_encrypt' => (bool) ($data['smb_encrypt'] ?? true)];
        }
        $this->agent->call('offsite.set', $params + ($store === self::MAIN ? [] : ['store' => $store]));
    }

    /**
     * Stops copying to a folder on a disk of this server. The folder stays in
     * the settings and the copies on the disk.
     *
     * @throws AgentException
     */
    public function stopLocal(): void
    {
        foreach ($this->status() as $store => ['config' => $config]) {
            if (($config['type'] ?? '') === 'local' && ($config['enabled'] ?? false)) {
                $this->save(['enabled' => false] + $config, $store);
            }
        }
    }

    /**
     * The server backups on this server, newest first.
     *
     * @return list<array{file: string, size: int, created: string}>
     *
     * @throws AgentException
     */
    public function serverBackups(): array
    {
        return $this->agent->call('server.backups')['backups'] ?? [];
    }

    /**
     * A server backup now (with the mail of every hosted domain), copied
     * off-site when storage is set up. Runs in the background; how it ends is kept (Vyžaduje pozornost).
     *
     * @throws AgentException
     */
    public function backupServer(): AgentTask
    {
        return AgentTasks::start($this->agent->call('server.backup'), 'server.backup', [
            'title' => __('Záloha serveru'), 'done' => __('Záloha serveru vytvořena'),
        ]);
    }

    /**
     * Copies of a site's backups.
     *
     * @return array{copies: array<string, array{size: int, modified: Carbon, stores: list<string>}>, storages: int, error: ?string} copies by file name; stores: the types of the storages that have it; error: one of two storages did not answer
     *
     * @throws AgentException
     */
    public function siteCopies(Site $site): array
    {
        $out = $this->agent->call('offsite.list', ['domain' => $site->domain]);
        $copies = [];
        foreach ($out['objects'] ?? [] as $o) {
            $copies[(string) $o['file']] = ['size' => (int) $o['size'], 'modified' => Carbon::parse($o['modified'])->timezone(ServerTime::zone()), 'stores' => array_values((array) ($o['stores'] ?? ['s3']))];
        }

        return ['copies' => $copies, 'storages' => (int) ($out['storages'] ?? 1), 'error' => filled($out['error'] ?? null) ? (string) AgentMessages::cs((string) $out['error']) : null];
    }

    /** @throws AgentException */
    public function uploadSiteBackup(Site $site, string $file): AgentTask
    {
        $job = $this->agent->call('offsite.upload', ['domain' => $site->domain, 'file' => $file]);

        return AgentTasks::start($job, 'offsite.upload', [
            'title' => __('Nahrávání zálohy :file do úložiště', ['file' => $file]),
            'done' => __('Záloha nahrána do úložiště'),
        ], subject: $site);
    }

    /** @throws AgentException */
    public function fetchSiteBackup(Site $site, string $file, bool $unverified = false): AgentTask
    {
        $job = $this->agent->call('offsite.fetch', array_filter(['domain' => $site->domain, 'file' => $file, 'unverified' => $unverified]));

        return AgentTasks::start($job, 'offsite.fetch', [
            'title' => __('Stahování zálohy :file na server', ['file' => $file]),
            'done' => __('Záloha je zpět na serveru'),
            'body' => __('Teď ji můžete obnovit.'),
        ], subject: $site);
    }
}

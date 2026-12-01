<?php

namespace App\Actions\Server;

use App\Actions\Sites\ChangeRuntime;
use App\Enums\SiteMode;
use App\Models\AgentTask;
use App\Models\Site;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Support\AgentTasks;
use App\Support\RuntimeLifecycle;
use Illuminate\Support\Facades\Cache;

/**
 * PHP versions on the server and their extensions (apt packages from
 * packages.sury.org), plus what FrankenPHP has built in.
 */
class ManagePhp
{
    public function __construct(private readonly AgentClient $agent) {}

    /**
     * @return array{versions: list<array{version: string, installed: bool, default: bool, extensions: list<string>, available: list<string>}>, installable: list<string>, frankenphp: array<string, mixed>}
     *
     * @throws AgentException
     */
    public function status(): array
    {
        return $this->agent->call('php.status');
    }

    /**
     * Installs or removes an extension (apt), in the background.
     *
     * @throws AgentException
     */
    public function extension(string $version, string $extension, string $action): AgentTask
    {
        $job = $this->agent->call('php.extension', ['version' => $version, 'extension' => $extension, 'action' => $action]);

        return AgentTasks::start($job, 'php.extension', [
            'title' => $action === 'install' ? __('PHP :version: instalace :extension', ['version' => $version, 'extension' => $extension])
                : __('PHP :version: odebrání :extension', ['version' => $version, 'extension' => $extension]),
            'done' => "PHP {$version}: {$extension} ".($action === 'install' ? __('nainstalováno') : __('odebráno')),
        ], key: 'php');
    }

    /**
     * Sets of extensions offered together (Server → PHP → Přidat rozšíření).
     *
     * @return array<string, array{label: string, extensions: list<string>}>
     */
    public static function presets(): array
    {
        return [
            'laravel' => ['label' => 'Laravel', 'extensions' => ['bcmath', 'curl', 'gd', 'intl', 'mbstring', 'xml', 'zip', 'redis', 'sqlite3']],
            'symfony' => ['label' => 'Symfony', 'extensions' => ['apcu', 'curl', 'intl', 'mbstring', 'xml', 'zip', 'sqlite3']],
            'wordpress' => ['label' => 'WordPress', 'extensions' => ['curl', 'gd', 'imagick', 'intl', 'mbstring', 'mysql', 'xml', 'zip']],
            'images' => ['label' => __('Obrázky'), 'extensions' => ['gd', 'imagick', 'vips']],
            'cache' => ['label' => __('Cache a serializace'), 'extensions' => ['apcu', 'igbinary', 'msgpack', 'redis', 'memcached']],
            'mssql' => ['label' => 'Microsoft SQL Server', 'extensions' => ['sqlsrv', 'pdo-sqlsrv']],
            'mongodb' => ['label' => 'MongoDB', 'extensions' => ['mongodb']],
            'rabbitmq' => ['label' => 'RabbitMQ (AMQP)', 'extensions' => ['amqp']],
            'debug' => ['label' => __('Ladění a pokrytí testy'), 'extensions' => ['xdebug', 'pcov']],
            'profiling' => ['label' => __('Průběžné profilování'), 'extensions' => ['excimer']],
            'tracing' => ['label' => __('Trasování'), 'extensions' => ['opentelemetry']],
        ];
    }

    /** Extensions that load only with Microsoft's ODBC driver (its licence must be accepted). */
    public const MSSQL_DRIVERS = ['sqlsrv', 'pdo-sqlsrv'];

    /**
     * Installs and removes extensions of several versions at once, in the
     * background (one apt run; what a version has or lacks is skipped).
     *
     * @param  list<string>  $versions
     * @param  list<string>  $install
     * @param  list<string>  $remove
     *
     * @throws AgentException
     */
    public function extensions(array $versions, array $install, array $remove = [], bool $acceptEula = false, bool $sitesOnly = false): AgentTask
    {
        $job = $this->agent->call('php.extensions', [
            'versions' => array_values($versions),
            'install' => array_values($install),
            'remove' => array_values($remove),
            'accept_eula' => $acceptEula,
        ] + ($sitesOnly ? ['sites_only' => true] : []));
        $list = implode(', ', [...$install, ...$remove]);
        $where = 'PHP '.implode(', ', $versions);

        return AgentTasks::start($job, 'php.extensions', [
            'title' => $install !== [] ? __(':where: instalace :list', ['where' => $where, 'list' => $list]) : __(':where: odebrání :list', ['where' => $where, 'list' => $list]),
            'done' => $install !== [] ? __(':where: rozšíření nainstalována', ['where' => $where]) : __(':where: rozšíření odebrána', ['where' => $where]),
        ], key: 'php');
    }

    /**
     * An installed extension on for every site of a version, or only for the
     * sites that turn it on for themselves.
     *
     * @throws AgentException
     */
    public function scope(string $version, string $extension, bool $global): AgentTask
    {
        $job = $this->agent->call('php.extension_scope', ['version' => $version, 'extension' => $extension, 'global' => $global]);

        return AgentTasks::start($job, 'php.extension_scope', [
            'title' => $global ? __('PHP :version: :extension pro všechny weby', ['version' => $version, 'extension' => $extension])
                : __('PHP :version: :extension jen pro vybrané weby', ['version' => $version, 'extension' => $extension]),
            'done' => __('PHP :version: rozsah :extension změněn', ['version' => $version, 'extension' => $extension]),
        ], key: 'php');
    }

    /**
     * What a site's code requires (composer ext-*) and its PHP version lacks.
     *
     * @return array{version: string, required: list<string>, plan: array{missing: list<string>, installable: list<string>, manual: list<string>, unavailable: list<string>}}
     *
     * @throws AgentException
     */
    public function siteExtensions(Site $site, ?string $version = null): array
    {
        return $this->agent->call('php.site_extensions', array_filter(['domain' => $site->domain, 'version' => $version]));
    }

    /**
     * Whether this server reaches a SQL Server and signs in to it.
     *
     * @param  array{host: string, port?: int|string|null, user: string, password: string, database?: ?string, encrypt: string, trust_certificate?: bool}  $data
     * @return array{ok: bool, version?: string, error?: string}
     *
     * @throws AgentException
     */
    public function testMssql(array $data): array
    {
        return $this->agent->call('mssql.test', [
            'host' => trim($data['host']),
            'port' => (int) ($data['port'] ?? 1433) ?: 1433,
            'user' => trim($data['user']),
            'password' => $data['password'],
            'database' => trim((string) ($data['database'] ?? '')),
            'encrypt' => $data['encrypt'],
            'trust_certificate' => (bool) ($data['trust_certificate'] ?? false),
        ]);
    }

    /** @throws AgentException */
    public function install(string $version): AgentTask
    {
        $job = $this->agent->call('php.install', ['version' => $version]);

        return AgentTasks::start($job, 'php.install', [
            'title' => __('Instalace PHP :version', ['version' => $version]),
            'done' => __('PHP :version nainstalováno', ['version' => $version]),
            'body' => __('Weby ho zvolí v Nastavení → Běh a PHP → Verze.'),
        ], self::class.'@versionsChanged', key: 'php');
    }

    /**
     * Takes a PHP version off the server (the agent refuses the panel's own
     * PHP and a version sites still run on).
     *
     * @throws AgentException
     */
    public function remove(string $version): AgentTask
    {
        $job = $this->agent->call('php.remove', ['version' => $version]);

        return AgentTasks::start($job, 'php.remove', [
            'title' => __('Odebrání PHP :version', ['version' => $version]),
            'done' => __('PHP :version odebráno', ['version' => $version]),
        ], self::class.'@versionsChanged', key: 'php');
    }

    /**
     * Moves every classic site on one PHP version to another, each in the
     * background as its own version change (a new FPM pool, checked before
     * the old one goes).
     *
     * @return list<string> the domains moved
     */
    public function moveSites(string $from, string $to): array
    {
        $moved = [];
        foreach (Site::acrossClients()->where('mode', SiteMode::Classic)->where('php_version', $from)->orderBy('domain')->get() as $site) {
            app(ChangeRuntime::class)->queueSetVersion($site, $to);
            $moved[] = $site->domain;
        }

        return $moved;
    }

    public function versionsChanged(AgentTask $task): void
    {
        Cache::forget('agent.sys.versions');
        RuntimeLifecycle::forgetInstalled();
    }
}

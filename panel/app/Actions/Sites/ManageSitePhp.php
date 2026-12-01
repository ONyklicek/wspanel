<?php

namespace App\Actions\Sites;

use App\Actions\Server\ManagePhp;
use App\Enums\SiteMode;
use App\Models\AgentTask;
use App\Models\Site;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Support\AgentTasks;
use Illuminate\Support\Facades\Gate;

/**
 * A classic site's own PHP, the way hosting panels' PHP selectors do it: the
 * extensions it turns on for itself (off for the version's other sites), and
 * isolation in a PHP-FPM of its own with the memory and CPU its client's
 * package gives.
 */
class ManageSitePhp
{
    /** On for every site of a version (the agent's phpBaseGlobal): never a site's own choice. */
    public const BASE = ['opcache', 'intl', 'bcmath', 'mbstring', 'xml', 'curl', 'zip', 'gd', 'sqlite3', 'redis', 'apcu', 'igbinary', 'msgpack', 'mysql', 'pgsql', 'readline'];

    /** Installed for a whole version by an administrator only (debuggers, request models, Zend extensions). */
    public const ADMIN_ONLY = ['xdebug', 'pcov', 'uopz', 'xhprof', 'phpdbg', 'swoole', 'openswoole', 'dev', 'opcache'];

    public function __construct(private readonly AgentClient $agent) {}

    /**
     * What a site may turn on for itself: its version's extensions that are
     * not on for everyone already. extension => installed on the server.
     *
     * @return array<string, bool>
     */
    public function offered(Site $site): array
    {
        $v = collect(rescue(fn () => app(ManagePhp::class)->status()['versions'] ?? [], [], report: false))->firstWhere('version', $site->php_version);
        if ($v === null) {
            return [];
        }
        $out = [];
        foreach ($v['available'] ?? [] as $ext) {
            if (! in_array($ext, self::BASE, true) && ! in_array($ext, self::ADMIN_ONLY, true) && ! in_array($ext, $v['global'] ?? [], true)) {
                $out[$ext] = in_array($ext, $v['extensions'] ?? [], true);
            }
        }
        foreach ($site->php_extensions ?? [] as $ext) { // what it has stays listed
            $out[$ext] ??= true;
        }
        ksort($out);

        return $out;
    }

    /**
     * @param  list<string>  $extensions
     *
     * @throws AgentException
     */
    public function extensions(Site $site, array $extensions, bool $acceptEula = false): AgentTask
    {
        $extensions = array_values(array_unique($extensions));
        sort($extensions);
        $job = $this->agent->call('site.php_extensions', ['domain' => $site->domain, 'extensions' => $extensions, 'accept_eula' => $acceptEula]);

        return AgentTasks::start($job, 'site.php_extensions', [
            'title' => __('Rozšíření PHP :domain', ['domain' => $site->domain]),
            'done' => __(':domain: rozšíření PHP nastavena', ['domain' => $site->domain]),
        ], self::class.'@extensionsSet', subject: $site, key: 'site.php_extensions');
    }

    /** The agent's answer is the truth: what the site loads now. */
    public function extensionsSet(AgentTask $task): void
    {
        $site = $task->subject;
        if ($site instanceof Site) {
            $site->update(['php_extensions' => $task->output['extensions'] ?? []]);
        }
    }

    /**
     * The limits of an isolated site's PHP-FPM from its client's package.
     *
     * @return array{memory_mb: int, cpu_percent: int}
     */
    public static function limits(Site $site): array
    {
        return [
            'memory_mb' => (int) ($site->client?->limit('php_memory_mb') ?? 0),
            'cpu_percent' => (int) ($site->client?->limit('php_cpu_percent') ?? 0),
        ];
    }

    /**
     * The client's package limits PHP memory or CPU: its sites must run
     * isolated, the only place those limits hold.
     */
    public static function required(Site $site): bool
    {
        $l = self::limits($site);

        return $site->mode === SiteMode::Classic && ($l['memory_mb'] > 0 || $l['cpu_percent'] > 0);
    }

    /** @throws AgentException */
    public function isolate(Site $site, bool $isolated): void
    {
        if ($site->mode !== SiteMode::Classic) {
            throw new AgentException('invalid_params', __('Izolovat jde jen web v režimu Classic (PHP-FPM).'), 'panel');
        }
        // Switching it off would leave the package's limits behind: an administrator's decision only.
        if (! $isolated && self::required($site) && ! Gate::allows('admin')) {
            throw new AgentException('forbidden', __('Balíček klienta omezuje paměť a procesor PHP: web musí běžet izolovaný. Vypnout to může jen správce.'), 'panel');
        }
        $this->agent->call('site.isolation', ['domain' => $site->domain, 'isolated' => $isolated] + self::limits($site));
        $site->update(['php_isolated' => $isolated]);
    }

    /** "do 512 MB paměti a 150 % jádra" for the isolation form. */
    public static function describeLimits(Site $site): string
    {
        $l = self::limits($site);
        $parts = array_filter([
            $l['memory_mb'] > 0 ? __('paměť nejvýš :mb MB', ['mb' => $l['memory_mb']]) : null,
            $l['cpu_percent'] > 0 ? __('procesor nejvýš :p % jádra', ['p' => $l['cpu_percent']]) : null,
        ]);

        return $parts === [] ? __('Balíček klienta limity PHP nedává: bez limitu paměti a procesoru.') : __('Limity z balíčku: :limits.', ['limits' => implode(', ', $parts)]);
    }

    /** A client's package changed: its isolated sites get the new limits. */
    public function reapplyLimits(Site $site): void
    {
        if ($site->php_isolated && $site->mode === SiteMode::Classic) {
            $this->agent->call('site.isolation', ['domain' => $site->domain, 'isolated' => true] + self::limits($site));

            return;
        }
        $this->enforce($site);
    }

    /** A site its package's PHP limits apply to, isolated if it is not yet. */
    public function enforce(Site $site): void
    {
        if (self::required($site) && ! $site->php_isolated) {
            $this->agent->call('site.isolation', ['domain' => $site->domain, 'isolated' => true] + self::limits($site));
            $site->update(['php_isolated' => true]);
        }
    }
}

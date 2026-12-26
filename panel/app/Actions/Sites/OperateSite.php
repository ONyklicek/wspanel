<?php

namespace App\Actions\Sites;

use App\Models\AgentTask;
use App\Models\Site;
use App\Services\Agent\AgentException;
use App\Support\AgentTasks;
use App\Support\RunningTasks;

/**
 * The everyday operations of a site as the panel's buttons and the mobile
 * API both start them: when each is possible, and as a background task that
 * says how it went.
 */
class OperateSite
{
    /** A tag, a branch or a commit. */
    public const REF_RULES = ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9][A-Za-z0-9._\/-]*$/', 'not_regex:/\.\./'];

    public function __construct(private readonly ManageDeploys $deploys) {}

    /** @throws AgentException */
    public function restart(Site $site, bool $workers): AgentTask
    {
        $this->assertServing($site);
        $this->assertIdle($site, 'site.restart');

        return AgentTasks::queue('site.restart', [
            'title' => __('Restart webu :domain', ['domain' => $site->domain]),
            'done' => __(':domain restartován', ['domain' => $site->domain]),
        ], ControlSite::class, 'restartQueued', [$site, $workers], $site, 'site-restart:'.$site->id);
    }

    /** @throws AgentException */
    public function enable(Site $site): AgentTask
    {
        $this->assertOperational($site);
        if ($site->enabled) {
            throw new AgentException('conflict', __('Web už je zapnutý.'), 'panel');
        }
        $this->assertIdle($site, 'site.enable');

        return AgentTasks::queue('site.enable', [
            'title' => __('Zapnutí webu :domain', ['domain' => $site->domain]),
            'done' => __(':domain je zapnutý', ['domain' => $site->domain]),
        ], ControlSite::class, 'enable', [$site], $site);
    }

    /** @throws AgentException */
    public function disable(Site $site): AgentTask
    {
        $this->assertServing($site);
        $this->assertIdle($site, 'site.disable');

        return AgentTasks::queue('site.disable', [
            'title' => __('Vypnutí webu :domain', ['domain' => $site->domain]),
            'done' => __(':domain je vypnutý', ['domain' => $site->domain]),
        ], ControlSite::class, 'disable', [$site], $site);
    }

    /**
     * Deploys the set branch, or $ref; the release it makes.
     *
     * @throws AgentException
     */
    public function deploy(Site $site, ?string $ref = null): ?string
    {
        $this->assertServing($site);

        return $this->deploys->start($site, array_filter(['ref' => $ref]));
    }

    /**
     * Back to a release still on the server.
     *
     * @throws AgentException
     */
    public function rollback(Site $site, string $release): AgentTask
    {
        $this->assertServing($site);
        $this->assertIdle($site, 'deploy.rollback');
        $history = $this->deploys->history($site);
        if ($history['running'] ?? false) {
            throw new AgentException('conflict', __('Právě běží deploy.'), 'panel');
        }
        if ($release === ($history['current'] ?? '') || ! in_array($release, $history['releases'] ?? [], true)) {
            throw new AgentException('invalid_params', __('Na tento release se vrátit nejde: na serveru není, nebo na něm web už běží.'), 'panel');
        }

        return AgentTasks::queue('deploy.rollback', [
            'title' => __('Rollback :domain na :release', ['domain' => $site->domain, 'release' => $release]),
            'done' => __('Rollback dokončen'),
        ], ManageDeploys::class, 'rollbackQueued', [$site, $release], $site);
    }

    private function assertOperational(Site $site): void
    {
        if (! $site->isOperational()) {
            throw new AgentException('conflict', __('Web na tomto serveru neběží.'), 'panel');
        }
    }

    private function assertServing(Site $site): void
    {
        $this->assertOperational($site);
        if (! $site->enabled) {
            throw new AgentException('conflict', __('Web je vypnutý.'), 'panel');
        }
    }

    private function assertIdle(Site $site, string $op): void
    {
        if (RunningTasks::has($op, $site)) {
            throw new AgentException('conflict', __('Tahle operace už běží.'), 'panel');
        }
    }
}

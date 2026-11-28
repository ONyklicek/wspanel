<?php

namespace App\Actions\Sites;

use App\Models\Site;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use Illuminate\Support\Facades\DB;

/**
 * Starts a deploy, or queues one when a deploy is already running: pushes
 * arriving during a deploy collapse into a single follow-up deploy, which
 * fetches the newest commit of the branch.
 */
class DeployTrigger
{
    public function __construct(private readonly AgentClient $agent) {}

    /**
     * @param  array<string, mixed>|null  $history  deploy.history output, if already fetched
     * @return 'deployed'|'queued'
     *
     * @throws AgentException
     */
    public function request(Site $site, ?array $history = null, ?string $ref = null): string
    {
        $history ??= $this->agent->call('deploy.history', ['domain' => $site->domain]);
        if ($history['running'] ?? false) {
            $site->update(['deploy_requested_at' => now(), 'deploy_requested_ref' => $ref]);

            return 'queued';
        }
        $this->agent->call('deploy.run', array_filter(['domain' => $site->domain, 'ref' => $ref]));
        $site->update(['deploy_requested_at' => null, 'deploy_requested_ref' => null]);

        return 'deployed';
    }

    /** Called every minute by panel:sync: starts queued deploys whose previous run finished. */
    public function runQueued(): int
    {
        DB::table('webhook_replays')->where('created_at', '<', now()->subDays(90))->delete();

        $started = 0;
        foreach (Site::query()->whereNotNull('deploy_requested_at')->where('webhook_enabled', true)->servedHere()->get() as $site) {
            try {
                if ($this->request($site, ref: $site->deploy_requested_ref) === 'deployed') {
                    $started++;
                }
            } catch (AgentException) {
                // stays queued; retried next minute
            }
        }

        return $started;
    }
}

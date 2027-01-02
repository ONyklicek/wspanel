<?php

namespace App\Actions\Transfer;

use App\Actions\Sites\ManageDeploys;
use App\Actions\Sites\ManageEdge;
use App\Actions\Sites\ManageEnvironment;
use App\Actions\Sites\ManageWorkers;
use App\Models\CronJob;
use App\Models\Database;
use App\Models\Service;
use App\Models\Site;
use App\Models\User;
use App\Support\CurrentClient;

/**
 * What a site is in the panel, for another WSPanel server taking it over
 * (Server → Přenos webů): its settings, its client (with the client's panel
 * logins) and package, its databases, cron jobs and workers. The other
 * server's panel sets the site up with its own actions from this; the data
 * (files, databases, keys) come through the transfer link.
 *
 * Read by the source's agent through panel:transfer-export and sent over the
 * link only to a paired server (mutual TLS).
 */
class SiteBlueprint
{
    public const FORMAT = 1;

    /** @return array<string, mixed> */
    public function export(Site $site): array
    {
        return CurrentClient::unrestricted(function () use ($site) {
            $client = $site->client;
            $package = $client?->package;

            return [
                'format' => self::FORMAT,
                'site' => [
                    'domain' => $site->domain,
                    'mode' => $site->mode->value,
                    'framework' => $site->framework->value,
                    'php_version' => $site->php_version,
                    'node_version' => $site->node_version,
                    'python_version' => $site->python_version,
                    'python_app' => $site->python_app,
                    'tls_mode' => $site->tls_mode,
                    'mail_mode' => $site->mail_mode,
                    'ssh_access' => $site->ssh_access?->value,
                    'ssh_keys' => $site->ssh_keys,
                    'ssh_password' => (bool) $site->ssh_password,
                    'php_settings' => $site->php_settings,
                    'edge' => ManageEdge::formData($site),
                    'web_rules' => $site->web_rules,
                    'php_extensions' => $site->php_extensions ?? [],
                    'php_isolated' => (bool) $site->php_isolated,
                    'fpm_children' => $site->fpm_children,
                    'valkey' => $site->valkey,
                    'rabbitmq' => (bool) $site->rabbitmq,
                    'meilisearch_mb' => $site->meilisearch_mb,
                    'typesense_mb' => $site->typesense_mb,
                    'opensearch' => (bool) $site->opensearch,
                    'rollback_on_regression' => (bool) $site->rollback_on_regression,
                    'profile_period' => $site->profile_period,
                    'trace_ratio' => $site->trace_ratio,
                    'trace_slow' => $site->trace_slow,
                    'enabled' => (bool) ($site->enabled ?? true),
                    'github_repo' => $site->github_repo,
                ],
                'deploy' => rescue(fn () => app(ManageDeploys::class)->history($site)['config'] ?? null, null, report: false),
                'client' => $client === null ? null : [
                    'name' => $client->name, 'company' => $client->company, 'email' => $client->email, 'phone' => $client->phone,
                    'notes' => $client->notes, 'overrides' => $client->overrides,
                    // The client's panel logins: the same password works on the new server.
                    'users' => User::query()->where('client_id', $client->id)->get()
                        ->map(fn (User $u) => ['name' => $u->name, 'email' => $u->email, 'password' => $u->getAuthPassword(), 'locale' => $u->locale])->values()->all(),
                ],
                'package' => $package === null ? null : collect($package->only($package->getFillable()))->all(),
                'databases' => $site->databases()->withoutGlobalScopes()->orderBy('id')->get()
                    ->map(fn (Database $d) => ['engine' => $d->engine->value, 'name' => $d->name, 'instance' => $d->instance, 'pgvector' => (bool) $d->pgvector])->values()->all(),
                'cron' => $site->cronJobs()->orderBy('id')->get()
                    ->map(fn (CronJob $c) => ['kind' => $c->kind, 'command' => implode(' ', $c->args ?? []), 'schedule' => $c->schedule])->values()->all(),
                // The values they are made of are the new server's: only the templates go.
                'env_refs' => rescue(fn () => app(ManageEnvironment::class)->references($site), [], report: false),
                // With those only the agent hides (what a former reference left there).
                'env_secrets' => rescue(fn () => array_keys(app(ManageEnvironment::class)->list($site)['secrets']), $site->env_secrets ?? [], report: false),
                // Queues, limits and the operator's own commands (custom_*).
                'worker_options' => rescue(fn () => app(ManageWorkers::class)->list($site), [], report: false),
                'workers' => $site->services()->whereNotNull('worker')->orderBy('id')->get()
                    ->map(fn (Service $s) => ['worker' => $s->worker, 'instance' => $s->instance])->unique('worker')->values()->all(),
            ];
        });
    }
}

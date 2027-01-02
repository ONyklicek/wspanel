<?php

namespace App\Actions\Sites;

use App\Models\Client;
use App\Models\Site;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Support\CurrentClient;

/**
 * Values shared by more sites (${{ shared.NAME }} in Prostředí). A client
 * manages its own for its own sites, the administrator those for any site.
 * They live with the agent, which also checks whose site reads them; a
 * secret one never comes back.
 */
class ManageSharedValues
{
    public const NAME_RULE = '/^[A-Za-z][A-Za-z0-9_]{0,63}$/D';

    public function __construct(private readonly AgentClient $agent) {}

    /**
     * Whose values the current user manages: '' = the administrator's. Never
     * taken from the request.
     *
     * @throws AgentException
     */
    private function owner(): string
    {
        $id = CurrentClient::id();
        if ($id === null) {
            return '';
        }
        $group = Client::query()->find($id)?->linux_group;
        // '' would be the administrator's.
        if (blank($group)) {
            throw new AgentException('forbidden', __('Společné hodnoty můžete přidat, až budete mít první web.'), 'env.shared_list');
        }

        return (string) $group;
    }

    /**
     * @return list<array{name: string, value: ?string, secret: bool, all: bool, sites: list<string>, used_by: list<string>}>
     *
     * @throws AgentException
     */
    public function list(): array
    {
        return array_values($this->agent->call('env.shared_list', ['owner' => $this->owner()])['values'] ?? []);
    }

    /**
     * @param  string|null  $value  null = stays as it is
     * @param  list<string>  $sites  domains, when not $all
     * @return array{sites: list<string>, problems: list<string>}
     *
     * @throws AgentException
     */
    public function set(string $name, ?string $value, bool $secret, bool $all, array $sites): array
    {
        $out = $this->agent->call('env.shared_set', ['owner' => $this->owner(), 'name' => $name]
            + ($value === null ? [] : ['value' => $value])
            // The scope of Site keeps a client to its own ones.
            + ['secret' => $secret, 'all' => $all, 'sites' => $all ? [] : Site::query()->whereIn('domain', $sites)->orderBy('domain')->pluck('domain')->all()]);

        return ['sites' => $out['sites'] ?? [], 'problems' => $out['problems'] ?? []];
    }

    /** @throws AgentException */
    public function remove(string $name): void
    {
        $this->agent->call('env.shared_remove', ['owner' => $this->owner(), 'name' => $name]);
    }
}

<?php

namespace App\Actions\Sites;

use App\Actions\Server\ManageMirror;
use App\Enums\DatabaseEngine;
use App\Models\Database;
use App\Models\Site;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;

/**
 * A site copied to the mirror, or left out of it (Nastavení webu → Zrcadlo).
 * A site left out belongs to the server it was left out on: its files and
 * databases are not copied, it runs only there, and while the other server
 * serves the sites it is unavailable (its data stay on its own server).
 */
class ManageSiteMirror
{
    public function __construct(
        private readonly AgentClient $agent,
        private readonly ManageMirror $mirror,
    ) {}

    /** The choice is offered on a mirror's serving primary. */
    public function available(): bool
    {
        return $this->mirror->role() === 'primary';
    }

    /**
     * Why the site cannot be left out of the mirror (null: it can).
     */
    public function refusal(Site $site): ?string
    {
        $other = $site->databases->first(fn (Database $d) => $d->engine !== DatabaseEngine::MariaDb || $d->instance !== null);
        if ($other !== null) {
            return __('Databáze :name (:engine) se kopíruje celá s celým serverem: web mimo zrcadlo může mít jen databáze ve sdílené MariaDB (nebo SQLite).', [
                'name' => $other->name, 'engine' => $other->engine->getLabel(),
            ]);
        }

        return null;
    }

    /** @throws AgentException */
    public function set(Site $site, bool $mirrored): Site
    {
        if (! $mirrored && ($why = $this->refusal($site)) !== null) {
            throw new AgentException('invalid_params', $why, 'panel');
        }
        $out = $this->agent->call('site.mirror', [
            'domain' => $site->domain,
            'mirrored' => $mirrored,
            'databases' => $site->databases->map(fn (Database $d) => $d->agentParams())->values()->all(),
        ]);
        $site->update(['mirror_node' => ($out['node'] ?? '') !== '' ? $out['node'] : null]);

        return $site;
    }

    /** Where the site runs, for its page. */
    public function describe(Site $site): string
    {
        return match (true) {
            ! $site->leftOutOfMirror() => __('kopíruje se na zrcadlo (při převzetí běží dál na druhém serveru)'),
            $site->runsElsewhere() => __('mimo zrcadlo, běží jen na serveru :node: tady je nedostupný, dokud weby neobsluhuje zase on', ['node' => $this->mirror->nodeName($site->mirror_node)]),
            default => __('mimo zrcadlo, běží jen na tomto serveru: při převzetí druhým serverem je nedostupný, data zůstanou tady'),
        };
    }
}

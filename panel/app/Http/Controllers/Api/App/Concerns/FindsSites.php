<?php

namespace App\Http\Controllers\Api\App\Concerns;

use App\Models\Site;
use App\Services\Agent\AgentException;
use App\Support\RunningTasks;

/** The site a request names, within the owner scope: another client's is a 404. */
trait FindsSites
{
    private function find(int $id): Site
    {
        return Site::query()->findOrFail($id);
    }

    /**
     * A site whose settings can be changed now: it runs on this server, and
     * the same change is not under way.
     *
     * @throws AgentException
     */
    private function operational(int $id, ?string $op = null): Site
    {
        $site = $this->find($id);
        if (! $site->isOperational()) {
            throw new AgentException('conflict', __('Web na tomto serveru neběží.'), 'panel');
        }
        if ($op !== null && RunningTasks::has($op, $site)) {
            throw new AgentException('conflict', __('Tahle operace už běží.'), 'panel');
        }

        return $site;
    }
}

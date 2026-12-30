<?php

namespace App\Http\Controllers\Api\App\Concerns;

use App\Services\Agent\AgentException;
use App\Support\RunningTasks;

/** An operation that must not be started while the same one runs. */
trait RunsOnce
{
    /** @throws AgentException while the same operation runs */
    private function idle(string $key): void
    {
        if (RunningTasks::has($key)) {
            throw new AgentException('conflict', __('Tahle operace už běží.'), 'panel');
        }
    }
}

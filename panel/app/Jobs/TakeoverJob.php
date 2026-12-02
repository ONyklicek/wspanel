<?php

namespace App\Jobs;

use App\Actions\Server\ManageTakeover;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * One step of taking over this server's sites (ManageTakeover::advance):
 * it runs again until the switch is through, never holding the worker
 * while the sites sync.
 */
class TakeoverJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function handle(ManageTakeover $takeover): void
    {
        $takeover->advance();
    }

    /** The worker died or timed out in the middle of a step: undo what stopped the sites. */
    public function failed(?Throwable $e): void
    {
        app(ManageTakeover::class)->recover($e ?? new \RuntimeException('the job failed'));
    }
}

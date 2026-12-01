<?php

namespace App\Jobs;

use App\Actions\Server\ManageTransfer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * One run of a site transfer's steps (ManageTransfer::advance): it goes on
 * until a step waits for the agent, then a later run checks on it. The
 * queue worker is never held for a whole copy.
 */
class TransferSiteJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public int $transferId) {}

    public function handle(ManageTransfer $transfer): void
    {
        $transfer->advance($this->transferId);
    }
}

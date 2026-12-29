<?php

namespace App\Console\Commands;

use App\Actions\Server\ManageMirror;
use App\Actions\Server\ManageOffsite;
use App\Services\Agent\AgentException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('panel:server-backup')]
#[Description('Back the server up (its state, configuration and mail) for wspanel-restore; copied off-site when set up')]
class BackupServer extends Command
{
    public function handle(ManageOffsite $offsite, ManageMirror $mirror): int
    {
        // The serving node's job: a standby's agent refuses it, and the scheduler told an error every night.
        if ($mirror->activePanelUrl() !== null) {
            $this->info('the mirror\'s serving server is the one backed up');

            return self::SUCCESS;
        }
        try {
            $this->info('job '.$offsite->backupServer()->job_id);
        } catch (AgentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}

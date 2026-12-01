<?php

namespace App\Console\Commands;

use App\Actions\Monitoring\DeployWatch;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('panel:deploy-watch')]
#[Description('Compare each site before and after its deploys; announce (and roll back) a deploy that made it worse')]
class WatchDeploys extends Command
{
    public function handle(DeployWatch $watch): int
    {
        $this->info($watch->checkAll().' deploys');

        return self::SUCCESS;
    }
}

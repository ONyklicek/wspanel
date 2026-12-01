<?php

namespace App\Console\Commands;

use App\Actions\Monitoring\SiteProfiles;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('panel:profiles')]
#[Description('Take in the sites\' sampled call stacks (continuous profiling)')]
class CollectProfiles extends Command
{
    public function handle(SiteProfiles $profiles): int
    {
        $this->info($profiles->collectAll().' sites');

        return self::SUCCESS;
    }
}

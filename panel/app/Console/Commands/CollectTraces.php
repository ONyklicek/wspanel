<?php

namespace App\Console\Commands;

use App\Actions\Monitoring\SiteTraces;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('panel:traces')]
#[Description('Take in the sites\' traced requests (SQL, HTTP, cache, views)')]
class CollectTraces extends Command
{
    public function handle(SiteTraces $traces): int
    {
        $this->info($traces->collectAll().' sites');

        return self::SUCCESS;
    }
}

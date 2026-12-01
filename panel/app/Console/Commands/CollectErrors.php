<?php

namespace App\Console\Commands;

use App\Actions\Monitoring\SiteErrors;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('panel:errors')]
#[Description('Take in the sites\' application errors from their logs and announce new ones')]
class CollectErrors extends Command
{
    public function handle(SiteErrors $errors): int
    {
        $this->info($errors->collectAll().' sites');

        return self::SUCCESS;
    }
}

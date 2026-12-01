<?php

namespace App\Console\Commands;

use App\Actions\Transfer\SiteBlueprint;
use App\Models\Site;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** A site's description for another WSPanel server (run by the agent for a paired transfer target). */
#[Signature('panel:transfer-export {domain}')]
#[Description('Print a site\'s settings, client, databases, cron jobs and workers as JSON for a transfer to another WSPanel server')]
class TransferExport extends Command
{
    public function handle(SiteBlueprint $blueprint): int
    {
        $site = Site::acrossClients()->where('domain', (string) $this->argument('domain'))->first();
        if ($site === null) {
            $this->error('No such site.');

            return self::FAILURE;
        }
        $this->line((string) json_encode($blueprint->export($site), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}

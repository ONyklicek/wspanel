<?php

namespace App\Console\Commands;

use App\Services\Notify\MonitoringExport;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('panel:monitor')]
#[Description('Report the services, sites and tasks of this server to the monitoring outside')]
class SendMonitoring extends Command
{
    public function handle(MonitoringExport $monitor): int
    {
        if (! MonitoringExport::enabled()) {
            $this->info('monitoring is not set');

            return self::SUCCESS;
        }
        $ok = $monitor->run();
        $last = MonitoringExport::last();
        $this->info($ok ? "sent, {$last['checks']} checks, {$last['failing']} failing" : 'not sent: '.($last['error'] ?? 'another process is sending'));

        return self::SUCCESS;
    }
}

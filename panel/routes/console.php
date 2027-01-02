<?php

use App\Actions\Firewall\ManageGeoblock;
use App\Actions\Security\ManageShield;
use App\Actions\Security\SshLogins;
use App\Actions\Sites\ManageXhprof;
use App\Actions\Sites\SiteDiagnostics;
use App\Actions\Sites\TestRestores;
use App\Actions\System\ManageVulnerabilities;
use App\Services\Agent\AgentException;
use App\Services\Notify\Heartbeat;
use App\Services\Notify\MonitoringExport;
use App\Support\AgentTasks;
use App\Support\Features;
use App\Support\PanelRelease;
use App\Support\RuntimeLifecycle;
use Illuminate\Support\Facades\Schedule;

// The DB mirrors of services and firewall rules are refreshed from the agent;
// the panel never assumes state it did not verify.
Schedule::command('panel:sync')->everyMinute()->withoutOverlapping();
Schedule::command('panel:metrics')->everyMinute()->withoutOverlapping();
// Long agent jobs end even with nobody on the page: their handlers run here.
Schedule::call(fn () => AgentTasks::settleAll())->name('agent-tasks')->everyMinute()->withoutOverlapping();
// Notifications: new and resolved problems, finished deploys (only changes).
Schedule::command('panel:alerts')->everyMinute()->withoutOverlapping();
// Who signed in to the server over SSH; an agent that is away is told by panel:alerts.
Schedule::call(fn () => rescue(fn () => app(SshLogins::class)->announce(), report: fn (Throwable $e) => ! $e instanceof AgentException))
    ->name('ssh-logins')->everyMinute()->withoutOverlapping(10);
Schedule::command('panel:mirror-dns')->everyMinute()->withoutOverlapping();
// Watching from outside (Healthchecks.io), when set: Notifikace → Hlídání zvenku.
Schedule::command('panel:heartbeat')->everyFiveMinutes()->withoutOverlapping()
    ->when(fn () => Heartbeat::url() !== null);
// The monitoring outside, when set; after panel:alerts, whose results it reports.
Schedule::command('panel:monitor')->everyMinute()->withoutOverlapping(10)
    ->when(fn () => MonitoringExport::enabled());
// Traffic stats from the edge's access logs (and pruning of old history).
Schedule::command('panel:traffic')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('panel:errors')->everyMinute()->withoutOverlapping();
Schedule::command('panel:deploy-watch')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('panel:profiles')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('panel:traces')->everyFiveMinutes()->withoutOverlapping();
// The server's own backup (state, configuration, mail) for wspanel-restore,
// nightly at a time of this server's own (between 01:00 and 04:59).
Schedule::command('panel:server-backup')
    ->dailyAt(sprintf('%02d:%02d', 1 + crc32((string) config('app.key')) % 4, crc32((string) config('app.url')) % 60))
    ->withoutOverlapping();
// Whether the sites could be restored: one after another through the night,
// each once a month (after the scheduled backups).
Schedule::call(fn () => rescue(fn () => app(TestRestores::class)->next(), report: fn (Throwable $e) => ! $e instanceof AgentException))->name('restore-tests')
    ->everyFiveMinutes()->between('3:30', '6:30')->withoutOverlapping(10);
// Game servers' data, nightly (between 04:00 and 04:59), off-site too when set up.
Schedule::command('panel:game-backups')
    ->dailyAt(sprintf('04:%02d', crc32((string) config('app.key')) % 60))
    ->when(fn () => Features::games())->withoutOverlapping();
// DMARC aggregate reports for the hosted mail domains (from Postfix's spool).
Schedule::command('panel:dmarc')->everyFiveMinutes()->withoutOverlapping();
// Profiling whose time is up switches off (it slows every measured request).
Schedule::call(fn () => app(ManageXhprof::class)->expire())->name('xhprof-expire')->everyFiveMinutes()->withoutOverlapping();
// Xdebug switched on for a while: off when its time is up.
Schedule::call(fn () => app(SiteDiagnostics::class)->expire())->name('xdebug-expire')->everyMinute()->withoutOverlapping();
// Blocking by country: the address ranges change, download them again weekly.
Schedule::call(fn () => app(ManageGeoblock::class)->refresh())->name('geoblock-refresh')->weekly()->withoutOverlapping();
// Protection of the sites: the agent has the setting of this panel (a new
// site, another domain, a server that took over).
Schedule::call(fn () => rescue(fn () => app(ManageShield::class)->sync(), report: fn (Throwable $e) => ! $e instanceof AgentException))
    ->name('shield-sync')->everyMinute()->withoutOverlapping(10);
// Packages with known holes: daily, at a time of this server's own.
Schedule::call(fn () => rescue(fn () => app(ManageVulnerabilities::class)->check(), report: fn (Throwable $e) => ! $e instanceof AgentException))->name('vulnerabilities-check')
    ->dailyAt(sprintf('%02d:%02d', (crc32((string) config('app.key')) + 6) % 24, intdiv(crc32((string) config('app.url')), 11) % 60))->withoutOverlapping();
// A newer WSPanel: asked every six hours, an hour after a check that failed,
// at a minute of this server's own so that not every installation asks GitHub
// in the same one.
Schedule::call(fn () => PanelRelease::check())->name('release-check')
    ->hourlyAt(intdiv(crc32((string) config('app.url').config('app.key')), 7) % 60)
    ->when(fn () => PanelRelease::due())->withoutOverlapping();

// Until when the runtimes on the server are supported, and which newer one is
// out (endoflife.date): daily, at a time of this server's own.
Schedule::call(fn () => RuntimeLifecycle::check())->name('runtimes-check')
    ->dailyAt(sprintf('%02d:%02d', (crc32((string) config('app.key')) + 12) % 24, intdiv(crc32((string) config('app.url')), 7) % 60))
    ->when(fn () => PanelRelease::checkable())->withoutOverlapping();

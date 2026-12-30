<?php

use App\Http\Controllers\Api\App\ClientsController;
use App\Http\Controllers\Api\App\DatabasesController;
use App\Http\Controllers\Api\App\DnsController;
use App\Http\Controllers\Api\App\GamesController;
use App\Http\Controllers\Api\App\MailController;
use App\Http\Controllers\Api\App\MirrorController;
use App\Http\Controllers\Api\App\OverviewController;
use App\Http\Controllers\Api\App\ServerController;
use App\Http\Controllers\Api\App\ServicesController;
use App\Http\Controllers\Api\App\SessionController;
use App\Http\Controllers\Api\App\SiteContentController;
use App\Http\Controllers\Api\App\SitesController;
use App\Http\Controllers\Api\App\SiteSettingsController;
use App\Http\Controllers\Api\App\StorageController;
use App\Http\Middleware\AuthenticateDevice;
use App\Http\Middleware\ConfirmedOnDevice;
use App\Http\Middleware\DescribeAppErrors;
use App\Http\Middleware\DeviceMay;
use App\Http\Middleware\SignAppResponse;
use Illuminate\Support\Facades\Route;

/*
 * The mobile app's API (docs/openapi-app.yaml): paired phones, no session, no
 * token. Every route but the pairing itself is signed by the phone
 * (AuthenticateDevice) and names what the phone needs (DeviceMay); a
 * dangerous one adds ConfirmedOnDevice, Face ID for the very request.
 */
Route::middleware([SignAppResponse::class, DescribeAppErrors::class, 'throttle:app-api'])->prefix('api/app/v1')->name('api.app.')->group(function () {
    Route::post('/pair', [SessionController::class, 'pair'])->middleware('throttle:app-pair')->name('pair');

    Route::get('/session', [SessionController::class, 'show'])
        ->middleware([AuthenticateDevice::class.':pending', DeviceMay::class.':read'])->name('session');

    Route::middleware([AuthenticateDevice::class, DeviceMay::class.':read'])->group(function () {
        Route::delete('/session', [SessionController::class, 'destroy'])->name('session.destroy');
        Route::post('/session/confirmation-check', [SessionController::class, 'confirmationCheck'])
            ->middleware(ConfirmedOnDevice::class)->name('session.confirmation-check');
        // The phone's own notifications: it changes nothing on the server.
        Route::put('/session/push', [SessionController::class, 'push'])->name('session.push');
        Route::delete('/session/push', [SessionController::class, 'pushOff'])->name('session.push.off');
        Route::post('/session/push/test', [SessionController::class, 'pushTest'])->middleware('throttle:5,1')->name('session.push.test');

        Route::get('/overview', [OverviewController::class, 'show'])->name('overview');
        Route::get('/metrics', [OverviewController::class, 'metrics'])->name('metrics');
        Route::get('/tasks', [OverviewController::class, 'tasks'])->name('tasks');
        Route::get('/tasks/{id}', [OverviewController::class, 'showTask'])->whereNumber('id')->name('tasks.show');
        Route::get('/sites', [SitesController::class, 'index'])->name('sites');
        Route::get('/sites/{site}', [SitesController::class, 'show'])->whereNumber('site')->name('sites.show');
        Route::get('/sites/{site}/logs', [SitesController::class, 'logs'])->whereNumber('site')->name('sites.logs');
        Route::get('/sites/{site}/errors', [SitesController::class, 'errors'])->whereNumber('site')->name('sites.errors');
        Route::get('/sites/{site}/deploys', [SitesController::class, 'deploys'])->whereNumber('site')->name('sites.deploys');
        Route::get('/sites/{site}/deploys/{release}/log', [SitesController::class, 'deployLog'])
            ->whereNumber('site')->where('release', '[A-Za-z0-9._-]{1,64}')->name('sites.deploys.log');
        Route::get('/sites/{site}/backups', [SitesController::class, 'backups'])->whereNumber('site')->name('sites.backups');
        Route::get('/databases', [DatabasesController::class, 'index'])->name('databases');
        Route::get('/databases/{database}/backups', [DatabasesController::class, 'backups'])->whereNumber('database')->name('databases.backups');
        Route::get('/services', [ServicesController::class, 'index'])->name('services');

        Route::get('/sites/options', [SiteSettingsController::class, 'options'])->name('sites.options');
        Route::get('/sites/{site}/settings', [SiteSettingsController::class, 'show'])->whereNumber('site')->name('sites.settings');
        Route::get('/sites/{site}/deploy-settings', [SiteSettingsController::class, 'deploySettings'])->whereNumber('site')->name('sites.deploy-settings');
        Route::get('/sites/{site}/dns', [SiteSettingsController::class, 'dns'])->whereNumber('site')->name('sites.dns');
        Route::get('/sites/{site}/processes', [SiteContentController::class, 'processes'])->whereNumber('site')->name('sites.processes');
        Route::get('/sites/{site}/cron', [SiteContentController::class, 'cron'])->whereNumber('site')->name('sites.cron');
        Route::get('/dns', [DnsController::class, 'index'])->name('dns');
        Route::get('/dns/{zone}/records', [DnsController::class, 'records'])->whereNumber('zone')->name('dns.records');
        Route::get('/mail', [MailController::class, 'index'])->name('mail');
        Route::get('/mail/{domain}', [MailController::class, 'show'])->whereNumber('domain')->name('mail.show');
        Route::middleware('can:games')->group(function () {
            Route::get('/games', [GamesController::class, 'index'])->name('games');
            Route::get('/games/options', [GamesController::class, 'options'])->name('games.options');
            Route::get('/games/{game}', [GamesController::class, 'show'])->whereNumber('game')->name('games.show');
            Route::get('/games/{game}/versions', [GamesController::class, 'versions'])->whereNumber('game')->name('games.versions');
            Route::get('/games/{game}/players', [GamesController::class, 'players'])->whereNumber('game')->name('games.players');
            Route::get('/games/{game}/backups', [GamesController::class, 'backups'])->whereNumber('game')->name('games.backups');
            Route::get('/games/{game}/settings', [GamesController::class, 'settings'])->whereNumber('game')->name('games.settings');
            Route::get('/games/{game}/ports', [GamesController::class, 'ports'])->whereNumber('game')->name('games.ports');
            Route::get('/games/{game}/addons', [GamesController::class, 'addons'])->whereNumber('game')->name('games.addons');
        });
        Route::middleware('can:admin')->group(function () {
            Route::get('/server', [ServerController::class, 'show'])->name('server');
            Route::get('/server/firewall', [ServerController::class, 'firewall'])->name('server.firewall');
            Route::get('/server/bans', [ServerController::class, 'bans'])->name('server.bans');
            Route::get('/server/certificates', [ServerController::class, 'certificates'])->name('server.certificates');
            Route::get('/server/certificates/{certificate}/check', [ServerController::class, 'checkCertificate'])->whereNumber('certificate')->name('server.certificates.check');
            Route::get('/server/updates', [ServerController::class, 'updates'])->name('server.updates');
            Route::get('/server/processes', [ServerController::class, 'processes'])->name('server.processes');
            Route::get('/server/ssh', [ServerController::class, 'ssh'])->name('server.ssh');
            Route::get('/server/mirror', [MirrorController::class, 'show'])->name('server.mirror');
            Route::get('/server/storage', [StorageController::class, 'show'])->name('server.storage');
        });
        Route::get('/clients', [ClientsController::class, 'index'])->middleware('can:clients')->name('clients');
    });

    // Everyday operation.
    Route::middleware([AuthenticateDevice::class, DeviceMay::class.':operate'])->group(function () {
        Route::post('/sites/{site}/restart', [SitesController::class, 'restart'])->whereNumber('site')->name('sites.restart');
        Route::post('/sites/{site}/enable', [SitesController::class, 'enable'])->whereNumber('site')->name('sites.enable');
        Route::post('/sites/{site}/deploys', [SitesController::class, 'deploy'])->whereNumber('site')->name('sites.deploy');
        Route::post('/sites/{site}/errors/resolve', [SitesController::class, 'resolveErrors'])->whereNumber('site')->name('sites.errors.resolve');
        Route::post('/sites/{site}/errors/{issue}', [SitesController::class, 'updateError'])->whereNumber(['site', 'issue'])->name('sites.errors.update');
        Route::post('/sites/{site}/backups', [SitesController::class, 'backup'])->whereNumber('site')->name('sites.backup');
        Route::post('/databases/{database}/backups', [DatabasesController::class, 'backup'])->whereNumber('database')->name('databases.backup');
        Route::post('/services/{service}/start', [ServicesController::class, 'control'])->defaults('action', 'start')->whereNumber('service')->name('services.start');
        Route::post('/services/{service}/reload', [ServicesController::class, 'control'])->defaults('action', 'reload')->whereNumber('service')->name('services.reload');
        Route::post('/services/{service}/reset', [ServicesController::class, 'control'])->defaults('action', 'reset')->whereNumber('service')->name('services.reset');

        Route::post('/sites/{site}/processes/start', [SiteContentController::class, 'controlProcess'])->defaults('action', 'start')->whereNumber('site')->name('sites.processes.start');
        Route::post('/sites/{site}/processes/restart', [SiteContentController::class, 'controlProcess'])->defaults('action', 'restart')->whereNumber('site')->name('sites.processes.restart');
        Route::post('/sites/{site}/processes/reset', [SiteContentController::class, 'controlProcess'])->defaults('action', 'reset')->whereNumber('site')->name('sites.processes.reset');
        Route::post('/server/updates/refresh', [ServerController::class, 'refreshUpdates'])->middleware('can:admin')->name('server.updates.refresh');
        Route::post('/server/mirror/sync', [MirrorController::class, 'sync'])->middleware('can:admin')->name('server.mirror.sync');
        Route::post('/server/storage/rescan', [StorageController::class, 'rescan'])->middleware('can:admin')->name('server.storage.rescan');

        Route::middleware('can:games')->group(function () {
            // Not confirmed on the phone, as agreed: the app asks before it sends the players away.
            Route::post('/games/{game}/start', [GamesController::class, 'control'])->defaults('action', 'start')->whereNumber('game')->name('games.start');
            Route::post('/games/{game}/stop', [GamesController::class, 'control'])->defaults('action', 'stop')->whereNumber('game')->name('games.stop');
            Route::post('/games/{game}/restart', [GamesController::class, 'control'])->defaults('action', 'restart')->whereNumber('game')->name('games.restart');
            Route::post('/games/{game}/players', [GamesController::class, 'playerAction'])->whereNumber('game')->name('games.players.action');
            Route::post('/games/{game}/backups', [GamesController::class, 'backup'])->whereNumber('game')->name('games.backup');
        });

        // What visitors would notice: with Face ID.
        Route::middleware(ConfirmedOnDevice::class)->group(function () {
            Route::post('/sites/{site}/disable', [SitesController::class, 'disable'])->whereNumber('site')->name('sites.disable');
            Route::post('/sites/{site}/rollback', [SitesController::class, 'rollback'])->whereNumber('site')->name('sites.rollback');
            Route::post('/services/{service}/restart', [ServicesController::class, 'control'])->defaults('action', 'restart')->whereNumber('service')->name('services.restart');
        });
    });

    // Management that takes nothing away and opens nothing.
    Route::middleware([AuthenticateDevice::class, DeviceMay::class.':manage'])->group(function () {
        Route::post('/sites', [SiteSettingsController::class, 'store'])->name('sites.store');
        Route::post('/sites/{site}/dns', [SiteSettingsController::class, 'fillDns'])->whereNumber('site')->name('sites.dns.fill');
        Route::post('/sites/{site}/deploy-key', [SiteSettingsController::class, 'deployKey'])->whereNumber('site')->name('sites.deploy-key');
        // Files and the environment may hold secrets (.env, keys): reading them is management too.
        Route::get('/sites/{site}/files', [SiteContentController::class, 'files'])->whereNumber('site')->name('sites.files');
        Route::get('/sites/{site}/files/content', [SiteContentController::class, 'readFile'])->whereNumber('site')->name('sites.files.read');
        Route::get('/sites/{site}/environment', [SiteContentController::class, 'environment'])->whereNumber('site')->name('sites.environment');
        Route::post('/dns/{zone}/recommended', [DnsController::class, 'recommended'])->whereNumber('zone')->name('dns.recommended');
        Route::middleware('can:games')->group(function () {
            // A command can do anything in the game (operators, the world): management, but Face ID for every line would make it useless.
            Route::get('/games/{game}/console', [GamesController::class, 'console'])->whereNumber('game')->name('games.console');
            Route::post('/games/{game}/console', [GamesController::class, 'command'])->whereNumber('game')->name('games.console.send');
            Route::get('/games/{game}/addons/search', [GamesController::class, 'searchAddons'])->whereNumber('game')->name('games.addons.search');
            Route::get('/games/{game}/modpacks', [GamesController::class, 'searchModpacks'])->whereNumber('game')->name('games.modpacks');
        });
    });

    // Every change of settings, what overwrites or removes data, or stops a service: full management, with Face ID.
    Route::middleware([AuthenticateDevice::class, DeviceMay::class.':manage', ConfirmedOnDevice::class])->group(function () {
        $file = '[A-Za-z0-9._-]{1,300}\\.tar\\.gz';
        Route::post('/sites/{site}/backups/{file}/restore', [SitesController::class, 'restoreBackup'])->whereNumber('site')->where('file', $file)->name('sites.backups.restore');
        Route::delete('/sites/{site}/backups/{file}', [SitesController::class, 'deleteBackup'])->whereNumber('site')->where('file', $file)->name('sites.backups.delete');
        Route::delete('/sites/{site}/errors', [SitesController::class, 'deleteErrors'])->whereNumber('site')->name('sites.errors.delete');
        Route::post('/databases/{database}/backups/{backup}/restore', [DatabasesController::class, 'restore'])->whereNumber(['database', 'backup'])->name('databases.backups.restore');
        Route::delete('/databases/{database}/backups/{backup}', [DatabasesController::class, 'deleteBackup'])->whereNumber(['database', 'backup'])->name('databases.backups.delete');
        Route::post('/services/{service}/stop', [ServicesController::class, 'control'])->defaults('action', 'stop')->whereNumber('service')->name('services.stop');

        Route::delete('/sites/{site}', [SiteSettingsController::class, 'destroy'])->whereNumber('site')->name('sites.destroy');
        Route::put('/sites/{site}/version', [SiteSettingsController::class, 'version'])->whereNumber('site')->name('sites.version');
        Route::put('/sites/{site}/mode', [SiteSettingsController::class, 'mode'])->whereNumber('site')->name('sites.mode');
        Route::put('/sites/{site}/tls', [SiteSettingsController::class, 'tls'])->whereNumber('site')->name('sites.tls');
        Route::put('/sites/{site}/ssh', [SiteSettingsController::class, 'ssh'])->whereNumber('site')->name('sites.ssh');
        Route::patch('/sites/{site}/edge', [SiteSettingsController::class, 'edge'])->whereNumber('site')->name('sites.edge');
        Route::put('/sites/{site}/php', [SiteSettingsController::class, 'php'])->whereNumber('site')->name('sites.php');
        Route::put('/sites/{site}/backup-schedule', [SiteSettingsController::class, 'backupSchedule'])->whereNumber('site')->name('sites.backup-schedule');
        Route::patch('/sites/{site}/deploy-settings', [SiteSettingsController::class, 'updateDeploySettings'])->whereNumber('site')->name('sites.deploy-settings.update');
        Route::put('/sites/{site}/client', [SiteSettingsController::class, 'assign'])->whereNumber('site')->middleware('can:clients')->name('sites.assign');
        Route::put('/sites/{site}/files/content', [SiteContentController::class, 'writeFile'])->whereNumber('site')->name('sites.files.write');
        Route::post('/sites/{site}/files', [SiteContentController::class, 'fileAction'])->whereNumber('site')->name('sites.files.action');
        Route::put('/sites/{site}/environment', [SiteContentController::class, 'setEnvironment'])->whereNumber('site')->name('sites.environment.set');
        Route::delete('/sites/{site}/environment/{key}', [SiteContentController::class, 'removeEnvironment'])->whereNumber('site')->where('key', '[A-Za-z_][A-Za-z0-9_]{0,127}')->name('sites.environment.remove');
        Route::post('/sites/{site}/processes/stop', [SiteContentController::class, 'controlProcess'])->defaults('action', 'stop')->whereNumber('site')->name('sites.processes.stop');
        Route::post('/sites/{site}/workers', [SiteContentController::class, 'addWorker'])->whereNumber('site')->name('sites.workers.add');
        Route::delete('/sites/{site}/workers/{worker}', [SiteContentController::class, 'removeWorker'])->whereNumber('site')->where('worker', '[a-z0-9_-]{1,64}')->name('sites.workers.remove');
        Route::post('/sites/{site}/cron', [SiteContentController::class, 'addCron'])->whereNumber('site')->name('sites.cron.add');
        Route::put('/sites/{site}/cron/{job}', [SiteContentController::class, 'updateCron'])->whereNumber(['site', 'job'])->name('sites.cron.update');
        Route::delete('/sites/{site}/cron/{job}', [SiteContentController::class, 'removeCron'])->whereNumber(['site', 'job'])->name('sites.cron.remove');
        Route::post('/databases', [DatabasesController::class, 'store'])->name('databases.store');
        Route::post('/databases/{database}/password', [DatabasesController::class, 'resetPassword'])->whereNumber('database')->name('databases.password');
        Route::put('/databases/{database}/schedule', [DatabasesController::class, 'schedule'])->whereNumber('database')->name('databases.schedule');
        Route::delete('/databases/{database}', [DatabasesController::class, 'destroy'])->whereNumber('database')->name('databases.destroy');
        Route::post('/dns', [DnsController::class, 'store'])->name('dns.store');
        Route::delete('/dns/{zone}', [DnsController::class, 'destroy'])->whereNumber('zone')->name('dns.destroy');
        Route::put('/dns/{zone}/records', [DnsController::class, 'setRecord'])->whereNumber('zone')->name('dns.records.set');
        Route::delete('/dns/{zone}/records', [DnsController::class, 'removeRecord'])->whereNumber('zone')->name('dns.records.remove');
        Route::post('/mail', [MailController::class, 'store'])->name('mail.store');
        Route::patch('/mail/{domain}', [MailController::class, 'update'])->whereNumber('domain')->name('mail.update');
        Route::delete('/mail/{domain}', [MailController::class, 'destroy'])->whereNumber('domain')->name('mail.destroy');
        Route::post('/mail/{domain}/mailboxes', [MailController::class, 'addMailbox'])->whereNumber('domain')->name('mail.mailboxes.add');
        Route::put('/mail/{domain}/aliases', [MailController::class, 'setAlias'])->whereNumber('domain')->name('mail.aliases.set');
        Route::delete('/mail/{domain}/aliases', [MailController::class, 'removeAlias'])->whereNumber('domain')->name('mail.aliases.remove');
        Route::patch('/mailboxes/{mailbox}', [MailController::class, 'updateMailbox'])->whereNumber('mailbox')->name('mailboxes.update');
        Route::delete('/mailboxes/{mailbox}', [MailController::class, 'removeMailbox'])->whereNumber('mailbox')->name('mailboxes.destroy');
        Route::middleware('can:games')->group(function () use ($file) {
            Route::post('/games', [GamesController::class, 'store'])->name('games.store');
            Route::patch('/games/{game}', [GamesController::class, 'update'])->whereNumber('game')->name('games.update');
            Route::delete('/games/{game}', [GamesController::class, 'destroy'])->whereNumber('game')->name('games.destroy');
            Route::post('/games/{game}/upgrade', [GamesController::class, 'upgrade'])->whereNumber('game')->name('games.upgrade');
            Route::put('/games/{game}/settings', [GamesController::class, 'saveSettings'])->whereNumber('game')->name('games.settings.save');
            Route::put('/games/{game}/ports', [GamesController::class, 'setPorts'])->whereNumber('game')->name('games.ports.set');
            Route::post('/games/{game}/operators', [GamesController::class, 'operator'])->whereNumber('game')->name('games.operators');
            Route::post('/games/{game}/addons', [GamesController::class, 'installAddon'])->whereNumber('game')->name('games.addons.install');
            Route::delete('/games/{game}/addons', [GamesController::class, 'removeAddon'])->whereNumber('game')->name('games.addons.remove');
            Route::post('/games/{game}/modpacks', [GamesController::class, 'installModpack'])->whereNumber('game')->name('games.modpacks.install');
            Route::post('/games/{game}/backups/{file}/restore', [GamesController::class, 'restore'])->whereNumber('game')->where('file', $file)->name('games.backups.restore');
        });
        Route::middleware('can:admin')->group(function () {
            Route::patch('/server', [ServerController::class, 'update'])->name('server.update');
            Route::post('/server/firewall', [ServerController::class, 'addRule'])->name('server.firewall.add');
            Route::delete('/server/firewall/{rule}', [ServerController::class, 'removeRule'])->whereNumber('rule')->name('server.firewall.remove');
            Route::put('/server/panel-access', [ServerController::class, 'panelAccess'])->name('server.panel-access');
            Route::put('/server/geoblock', [ServerController::class, 'geoblock'])->name('server.geoblock');
            Route::post('/server/unban', [ServerController::class, 'unban'])->name('server.unban');
            Route::post('/server/updates', [ServerController::class, 'installUpdates'])->name('server.updates.install');
            Route::patch('/server/updates', [ServerController::class, 'updateSettings'])->name('server.updates.settings');
            Route::post('/server/upgrade', [ServerController::class, 'upgradePanel'])->name('server.upgrade');
            Route::post('/server/reboot', [ServerController::class, 'reboot'])->name('server.reboot');
            Route::delete('/server/reboot', [ServerController::class, 'cancelReboot'])->name('server.reboot.cancel');
            Route::post('/server/processes/{pid}/kill', [ServerController::class, 'killProcess'])->whereNumber('pid')->name('server.processes.kill');
            Route::post('/server/ssh/{session}/end', [ServerController::class, 'endSsh'])->where('session', '[0-9a-z]{1,20}')->name('server.ssh.end');
            Route::post('/server/mirror/switchover', [MirrorController::class, 'switchover'])->name('server.mirror.switchover');
            Route::post('/server/mirror/promote', [MirrorController::class, 'promote'])->name('server.mirror.promote');
            Route::post('/server/mirror/rejoin', [MirrorController::class, 'rejoin'])->name('server.mirror.rejoin');
            Route::post('/server/mirror/unfence', [MirrorController::class, 'unfence'])->name('server.mirror.unfence');
            Route::post('/server/storage/move', [StorageController::class, 'move'])->name('server.storage.move');
            Route::post('/server/storage/grow', [StorageController::class, 'grow'])->name('server.storage.grow');
            Route::post('/server/storage/attach', [StorageController::class, 'attach'])->name('server.storage.attach');
            Route::post('/server/storage/prepare', [StorageController::class, 'prepare'])->name('server.storage.prepare');
        });
        Route::middleware('can:clients')->group(function () {
            Route::post('/clients', [ClientsController::class, 'store'])->name('clients.store');
            Route::put('/clients/{client}', [ClientsController::class, 'update'])->whereNumber('client')->name('clients.update');
            Route::post('/clients/{client}/suspend', [ClientsController::class, 'suspend'])->whereNumber('client')->name('clients.suspend');
            Route::post('/clients/{client}/resume', [ClientsController::class, 'resume'])->whereNumber('client')->name('clients.resume');
            Route::delete('/clients/{client}', [ClientsController::class, 'destroy'])->whereNumber('client')->name('clients.destroy');
        });
    });
});

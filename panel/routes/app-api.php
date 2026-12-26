<?php

use App\Http\Controllers\Api\App\DatabasesController;
use App\Http\Controllers\Api\App\OverviewController;
use App\Http\Controllers\Api\App\ServicesController;
use App\Http\Controllers\Api\App\SessionController;
use App\Http\Controllers\Api\App\SitesController;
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
    });

    // Everyday operation.
    Route::middleware([AuthenticateDevice::class, DeviceMay::class.':operate'])->group(function () {
        Route::post('/sites/{site}/restart', [SitesController::class, 'restart'])->whereNumber('site')->name('sites.restart');
        Route::post('/sites/{site}/enable', [SitesController::class, 'enable'])->whereNumber('site')->name('sites.enable');
        Route::post('/sites/{site}/deploys', [SitesController::class, 'deploy'])->whereNumber('site')->name('sites.deploy');
        Route::post('/sites/{site}/errors/{issue}', [SitesController::class, 'updateError'])->whereNumber(['site', 'issue'])->name('sites.errors.update');
        Route::post('/sites/{site}/backups', [SitesController::class, 'backup'])->whereNumber('site')->name('sites.backup');
        Route::post('/databases/{database}/backups', [DatabasesController::class, 'backup'])->whereNumber('database')->name('databases.backup');
        Route::post('/services/{service}/start', [ServicesController::class, 'control'])->defaults('action', 'start')->whereNumber('service')->name('services.start');
        Route::post('/services/{service}/reload', [ServicesController::class, 'control'])->defaults('action', 'reload')->whereNumber('service')->name('services.reload');
        Route::post('/services/{service}/reset', [ServicesController::class, 'control'])->defaults('action', 'reset')->whereNumber('service')->name('services.reset');

        // What visitors would notice: with Face ID.
        Route::middleware(ConfirmedOnDevice::class)->group(function () {
            Route::post('/sites/{site}/disable', [SitesController::class, 'disable'])->whereNumber('site')->name('sites.disable');
            Route::post('/sites/{site}/rollback', [SitesController::class, 'rollback'])->whereNumber('site')->name('sites.rollback');
            Route::post('/services/{service}/restart', [ServicesController::class, 'control'])->defaults('action', 'restart')->whereNumber('service')->name('services.restart');
        });
    });

    // What overwrites or removes data, or stops a service: full management, with Face ID.
    Route::middleware([AuthenticateDevice::class, DeviceMay::class.':manage', ConfirmedOnDevice::class])->group(function () {
        $file = '[A-Za-z0-9._-]{1,300}\\.tar\\.gz';
        Route::post('/sites/{site}/backups/{file}/restore', [SitesController::class, 'restoreBackup'])->whereNumber('site')->where('file', $file)->name('sites.backups.restore');
        Route::delete('/sites/{site}/backups/{file}', [SitesController::class, 'deleteBackup'])->whereNumber('site')->where('file', $file)->name('sites.backups.delete');
        Route::post('/databases/{database}/backups/{backup}/restore', [DatabasesController::class, 'restore'])->whereNumber(['database', 'backup'])->name('databases.backups.restore');
        Route::delete('/databases/{database}/backups/{backup}', [DatabasesController::class, 'deleteBackup'])->whereNumber(['database', 'backup'])->name('databases.backups.delete');
        Route::post('/services/{service}/stop', [ServicesController::class, 'control'])->defaults('action', 'stop')->whereNumber('service')->name('services.stop');
    });
});

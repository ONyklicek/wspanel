<?php

use App\Http\Controllers\Api\App\SessionController;
use App\Http\Middleware\AuthenticateDevice;
use App\Http\Middleware\ConfirmedOnDevice;
use App\Http\Middleware\DeviceMay;
use App\Http\Middleware\SignAppResponse;
use Illuminate\Support\Facades\Route;

/*
 * The mobile app's API (docs/openapi-app.yaml): paired phones, no session, no
 * token. Every route but the pairing itself is signed by the phone
 * (AuthenticateDevice) and names what the phone needs (DeviceMay); a
 * dangerous one adds ConfirmedOnDevice, Face ID for the very request.
 */
Route::middleware([SignAppResponse::class, 'throttle:app-api'])->prefix('api/app/v1')->name('api.app.')->group(function () {
    Route::post('/pair', [SessionController::class, 'pair'])->middleware('throttle:app-pair')->name('pair');

    Route::get('/session', [SessionController::class, 'show'])
        ->middleware([AuthenticateDevice::class.':pending', DeviceMay::class.':read'])->name('session');

    Route::middleware([AuthenticateDevice::class, DeviceMay::class.':read'])->group(function () {
        Route::delete('/session', [SessionController::class, 'destroy'])->name('session.destroy');
        Route::post('/session/confirmation-check', [SessionController::class, 'confirmationCheck'])
            ->middleware(ConfirmedOnDevice::class)->name('session.confirmation-check');
    });
});

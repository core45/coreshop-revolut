<?php

declare(strict_types=1);

use Core45\Revolut\Http\Controllers\RevolutPayController;
use Core45\Revolut\Http\Controllers\RevolutReturnController;
use Core45\Revolut\Http\Controllers\RevolutWebhookController;
use Core45\Revolut\RevolutServiceProvider;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Revolut routes
|--------------------------------------------------------------------------
|
| loadRoutesFrom() registers routes with NO middleware group at all. They are
| registered whether or not the gateway is switched on: a payment that was started
| must still be confirmed after REVOLUT_ENABLED is turned off.
|
*/

// Server-to-server and authenticated by its signature. Do not add the `web` group: it
// would demand a CSRF token Revolut has no way to send.
Route::post(RevolutServiceProvider::WEBHOOK_PATH, RevolutWebhookController::class)->name('revolut.webhook');

// Opened by the customer's browser: these need the session and the CSRF token.
Route::middleware('web')->group(function (): void {
    Route::get('payment/revolut/pay/{order}', [RevolutPayController::class, 'show'])
        ->middleware('throttle:30,1,revolut-pay')
        ->name('revolut.pay');
    Route::post('payment/revolut/pay/{order}/attempt', [RevolutPayController::class, 'attempt'])
        ->middleware('throttle:20,1,revolut-attempt')
        ->name('revolut.attempt');
    Route::middleware('throttle:30,1,revolut-return')->group(function (): void {
        Route::get('payment/revolut/success', [RevolutReturnController::class, 'success'])->name('revolut.return.success');
        Route::get('payment/revolut/failure', [RevolutReturnController::class, 'failure'])->name('revolut.return.failure');
    });
});

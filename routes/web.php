<?php

declare(strict_types=1);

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

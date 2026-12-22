<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Revolut Pay gateway
|--------------------------------------------------------------------------
|
| The secret and public API keys come from the Revolut Business panel (Merchant
| API settings; the sandbox has its own panel). The webhook secret is returned
| when the webhook is registered.
|
*/

return [
    // One env variable switches both registry flags.
    'active' => env('REVOLUT_ENABLED', false),
    'show_on_frontend' => env('REVOLUT_ENABLED', false),
    'sandbox' => env('REVOLUT_SANDBOX', true),
    'secret_key' => env('REVOLUT_SECRET_KEY'),
    'public_key' => env('REVOLUT_PUBLIC_KEY'),
    'webhook_secret' => env('REVOLUT_WEBHOOK_SECRET'),
    'webhook_url' => env('REVOLUT_WEBHOOK_URL'),            // null resolves to url(WEBHOOK_PATH)
    'webhook_tolerance' => 300,                             // seconds
    'api_version' => env('REVOLUT_API_VERSION', '2026-10-06'),
    'production_url' => 'https://merchant.revolut.com',
    'sandbox_url' => 'https://sandbox-merchant.revolut.com',
    'supported_currencies' => ['PLN', 'EUR', 'USD', 'GBP', 'CHF', 'CZK', 'DKK', 'HUF', 'NOK', 'RON', 'SEK'],
    'pending_expiry' => 'PT30M',                            // ISO 8601, between PT1M and PT720H
    'reconcile_hours' => 336,                               // 14 days
    'timeout' => env('REVOLUT_TIMEOUT', 10),
];

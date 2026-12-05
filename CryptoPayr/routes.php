<?php

use Illuminate\Support\Facades\Route;
use Paymenter\Extensions\Gateways\CryptoPayr\CryptoPayr;

// CryptoPayr posts here from its servers, so the CSRF check is skipped.
// The middleware was renamed in newer Laravel versions; skip whichever exists.
$cryptopayrCsrf = array_values(array_filter([
    'Illuminate\Foundation\Http\Middleware\PreventRequestForgery',
    'Illuminate\Foundation\Http\Middleware\VerifyCsrfToken',
    'App\Http\Middleware\VerifyCsrfToken',
], 'class_exists'));

Route::post('/extensions/gateways/cryptopayr/webhook', [CryptoPayr::class, 'webhook'])
    ->withoutMiddleware($cryptopayrCsrf)
    ->name('extensions.gateways.cryptopayr.webhook');

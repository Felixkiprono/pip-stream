<?php

use App\Http\Controllers\WebhookController;
use Illuminate\Support\Facades\Route;

// payment providers (BillingService): verified, stored once, applied only while BILLING_ENABLED=true
Route::post('billing/{provider}', [WebhookController::class, 'billing'])->where('provider', '[a-z]{2,20}')->middleware('throttle:120,1');
Route::post('paystack', [WebhookController::class, 'billing']);   // the address already given to Paystack
Route::post('telegram/{secret}', [WebhookController::class, 'telegramBot']);

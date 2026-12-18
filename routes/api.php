<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Payments\KCBMpesaExpressController;
// use App\Http\Controllers\Payments\PaystackController;
use App\Http\Controllers\Payments\DarajaSTKPushController;

Route::middleware('auth:sanctum')->get('user', function (Request $request) {
    return $request->user();
});

Route::post('payment/callback', [KCBMpesaExpressController::class, 'handleCallback'])->name('payments.kcb-callback');

// Route::get('/paystack/callback', [PaystackController::class, 'handleCallback'])->name('paystack.callback');
// Route::post('/paystack/webhook', [PaystackController::class, 'handleWebhook'])->name('paystack.webhook');

Route::post('/paypal/webhook', [App\Http\Controllers\Payments\PayPalController::class, 'handleWebhook'])->name('paypal.webhook');

Route::post('/daraja/callback', [DarajaSTKPushController::class, 'callback']);
// Polling endpoint for the waiting page
Route::get('/orders/{orderNumber}/status', [\App\Http\Controllers\Sales\SaleController::class, 'status']);

<?php

use App\Modules\Payments\Http\Controllers\PaymentReturnController;
use App\Modules\Payments\Http\Controllers\WebhookController;
use Illuminate\Support\Facades\Route;

Route::post('/payments/webhook', WebhookController::class)->name('payments.webhook');

Route::middleware('auth')->group(function () {
    Route::get('/payments/success', [PaymentReturnController::class, 'success'])->name('payments.success');
    Route::get('/payments/failed', [PaymentReturnController::class, 'failed'])->name('payments.failed');
});

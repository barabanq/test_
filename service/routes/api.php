<?php

use App\Http\Controllers\BillingController;
use App\Http\Controllers\SubscriptionController;
use App\Http\Controllers\WebhookController;
use Illuminate\Support\Facades\Route;

// F1 & F5
Route::post('/subscriptions/opt-in', [SubscriptionController::class, 'optIn']);
Route::get('/subscribers/{subscriberId}', [SubscriptionController::class, 'status'])
    ->where('subscriberId', '.*');

// F2 & F4
Route::post('/webhooks/subscription', [WebhookController::class, 'subscriptionNotification']);
Route::post('/webhooks/sms/mo', [WebhookController::class, 'moSms']);

// F3
Route::post('/admin/billing/run', [BillingController::class, 'run']);

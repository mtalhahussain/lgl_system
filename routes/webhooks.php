<?php

use App\Http\Controllers\WhatsAppWebhookController;
use Illuminate\Support\Facades\Route;

// Loaded without the web group: no session, cookies or CSRF. The Meta signature authenticates each call.
// (GET verification of the same URL stays in routes/web.php as whatsapp.webhook.verify.)
Route::post('/webhooks/whatsapp', [WhatsAppWebhookController::class, 'receive'])
    ->middleware('throttle:600,1')
    ->name('whatsapp.webhook.receive');

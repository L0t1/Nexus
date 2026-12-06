<?php

use App\Http\Controllers\Api\WebhookController;
use App\Http\Controllers\Api\WidgetController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Provider webhooks (no session; verified by signature or per-channel
| secret) and the public website-chat widget API.
|
*/

Route::prefix('webhooks')->middleware('throttle:webhooks')->group(function () {
    Route::get('/meta', [WebhookController::class, 'verify']);
    Route::post('/meta', [WebhookController::class, 'receive'])->name('webhooks.meta');
    // Older Meta apps were configured with a separate WhatsApp URL.
    Route::get('/whatsapp', [WebhookController::class, 'verify']);
    Route::post('/whatsapp', [WebhookController::class, 'receive']);

    Route::post('/telegram/{key}', [WebhookController::class, 'telegram'])->name('webhooks.telegram');
});

Route::prefix('widget/{key}')->middleware(['widget.cors', 'throttle:widget'])->group(function () {
    Route::get('/config', [WidgetController::class, 'config'])->name('widget.config');
    Route::post('/session', [WidgetController::class, 'session'])->name('widget.session');
    Route::get('/messages', [WidgetController::class, 'messages'])->name('widget.messages');
    Route::post('/messages', [WidgetController::class, 'send'])->middleware('throttle:widget-send')->name('widget.send');
    Route::post('/attachments', [WidgetController::class, 'attach'])->middleware(['throttle:widget-send', 'throttle:widget-upload'])->name('widget.attach');
    Route::get('/attachments/{message}', [WidgetController::class, 'attachment'])->middleware('signed')->whereNumber('message')->name('widget.attachment');
    Route::options('/{any?}', fn () => response()->noContent())->where('any', '.*');
});

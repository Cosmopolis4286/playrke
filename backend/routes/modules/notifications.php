<?php

/*
|--------------------------------------------------------------------------
| Notificaciones Routes
|--------------------------------------------------------------------------
| Rutas para gestión de notificaciones persistentes
*/

use App\Http\Controllers\EmailPreferenceController;
use App\Http\Controllers\ExportDownloadController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\Push\PushSubscriptionController;
use App\Http\Controllers\Telegram\TelegramLinkController;
use App\Http\Controllers\Telegram\TelegramWebhookController;
use Illuminate\Support\Facades\Route;

// Middleware de autenticación y verificación CSRF
Route::middleware(['auth', 'web', 'throttle:120,1'])->prefix('notifications')->group(function() {
    // Centro de notificaciones (página) y preferencias por tipo
    Route::get('center', [NotificationController::class, 'center'])->name('notifications.center');
    Route::get('preferences', [NotificationController::class, 'preferences'])->name('notifications.preferences');
    Route::put('preferences', [NotificationController::class, 'updatePreferences'])->middleware('throttle:30,1')->name('notifications.preferences.update');

    // Obtener todas las notificaciones del usuario
    Route::get('/', [NotificationController::class, 'index'])->name('notifications.index');

    // Obtener notificaciones no leídas
    Route::get('unread', [NotificationController::class, 'unread'])->name('notifications.unread');

    // Obtener contador de notificaciones no leídas
    Route::get('unread-count', [NotificationController::class, 'unreadCount'])->name('notifications.unread-count');

    // Marcar notificación como leída
    Route::post('{id}/mark-read', [NotificationController::class, 'markAsRead'])->name('notifications.mark-read');

    // Marcar todas las notificaciones como leídas
    Route::post('mark-all-read', [NotificationController::class, 'markAllAsRead'])->name('notifications.mark-all-read');

    // Eliminar todas las notificaciones del usuario
    Route::delete('/', [NotificationController::class, 'clearAll'])->name('notifications.clear-all');

    // Eliminar notificación
    Route::delete('{id}', [NotificationController::class, 'destroy'])->name('notifications.delete');
});

// Avisos por correo: el usuario los activa o desactiva (verificación y recuperación se envían siempre).
Route::middleware(['auth', 'web'])->prefix('email-notifications')->group(function() {
    Route::get('/', [EmailPreferenceController::class, 'show'])->name('notifications.email.show');
    Route::put('/', [EmailPreferenceController::class, 'update'])->middleware('throttle:20,1')->name('notifications.email.update');
});

// Web Push: un registro por navegador del usuario.
Route::middleware(['auth', 'web'])->prefix('push')->group(function() {
    Route::get('/', [PushSubscriptionController::class, 'status'])->name('notifications.push.status');
    Route::post('/', [PushSubscriptionController::class, 'store'])->middleware('throttle:20,1')->name('notifications.push.store');
    Route::delete('/', [PushSubscriptionController::class, 'destroy'])->middleware('throttle:20,1')->name('notifications.push.destroy');
});

// Telegram: el usuario conecta su chat para recibir avisos por el bot.
Route::middleware(['auth', 'web'])->prefix('telegram')->group(function() {
    Route::get('/', [TelegramLinkController::class, 'status'])->name('notifications.telegram.status');
    Route::post('link', [TelegramLinkController::class, 'link'])->middleware('throttle:10,1')->name('notifications.telegram.link');
    Route::put('/', [TelegramLinkController::class, 'toggle'])->name('notifications.telegram.toggle');
    Route::delete('/', [TelegramLinkController::class, 'destroy'])->name('notifications.telegram.destroy');
});

// Webhook del bot (Telegram no envía cookie ni CSRF; se valida el secreto de la cabecera).
Route::post('telegram/webhook', [TelegramWebhookController::class, 'handle'])->middleware('throttle:300,1')->name('telegram.webhook');

// Descarga de exports generados en cola (enlace firmado relativo, solo para quien los pidió).
Route::middleware(['auth', 'web', 'signed:relative', 'throttle:20,1'])->get('exports/{exportLog}/download', ExportDownloadController::class)->name('exports.download');

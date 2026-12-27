<?php

/*
|--------------------------------------------------------------------------
| Notificaciones Routes
|--------------------------------------------------------------------------
| Rutas para gestión de notificaciones persistentes
*/

use App\Http\Controllers\NotificationController;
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

// Telegram: el usuario conecta su chat para recibir avisos por el bot.
Route::middleware(['auth', 'web'])->prefix('telegram')->group(function() {
    Route::get('/', [TelegramLinkController::class, 'status'])->name('notifications.telegram.status');
    Route::post('link', [TelegramLinkController::class, 'link'])->middleware('throttle:10,1')->name('notifications.telegram.link');
    Route::put('/', [TelegramLinkController::class, 'toggle'])->name('notifications.telegram.toggle');
    Route::delete('/', [TelegramLinkController::class, 'destroy'])->name('notifications.telegram.destroy');
});

// Webhook del bot (Telegram no envía cookie ni CSRF; se valida el secreto de la cabecera).
Route::post('telegram/webhook', [TelegramWebhookController::class, 'handle'])->middleware('throttle:300,1')->name('telegram.webhook');

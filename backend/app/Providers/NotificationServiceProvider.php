<?php

namespace App\Providers;

use App\Services\NotificationService;
use Exception;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class NotificationServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap services.
     */
    public function boot() : void
    {
        // Inyecta en todas las vistas las últimas 25 notificaciones (leídas + no leídas)
        // y el unread_count. El navbar las renderiza inline sin API call al primer abrir.
        // El composer '*' corre por CADA vista que se renderiza (la página y todos sus componentes Blade). Se calcula una
        // sola vez por petición y se reutiliza: antes cada vista volvía a pedir las 25 notificaciones y el contador.
        View::composer('*', function($view) {
            $request = request();
            $shared = $request->attributes->get('nav_notifications');

            if ($shared === null) {
                $shared = ['navNotifications' => [], 'navUnreadCount' => 0];

                if (auth()->check()) {
                    try {
                        $notificationService = app(NotificationService::class);
                        $shared = [
                            'navNotifications' => $notificationService->formatNotifications($notificationService->getUserNotifications([], 25)),
                            'navUnreadCount' => $notificationService->getUnreadCount(),
                        ];
                    } catch (Exception $e) {
                        // el navbar se pinta vacío; no debe romper la página
                    }
                }

                $request->attributes->set('nav_notifications', $shared);
            }

            $view->with($shared);
        });
    }

    /**
     * Register services.
     */
    public function register() : void
    {
    }
}

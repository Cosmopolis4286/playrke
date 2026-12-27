<?php

namespace App\Http\Controllers;

use App\Models\Notification;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;

/**
 * Controlador para gestión de notificaciones de usuario
 */
final class NotificationController extends Controller
{
    public function __construct(
        private readonly NotificationService $notificationService,
    ) {
    }

    /** Centro de notificaciones (página completa con filtros, paginación y preferencias). */
    public function center() : \Inertia\Response
    {
        return \Inertia\Inertia::render('Notifications/Index', [
            'title' => 'Notificaciones',
            'types' => Notification::TYPES,
            'mutableTypes' => (array) config('notifications.mutable_types', []),
            'mutedTypes' => $this->notificationService->mutedTypes((string) Auth::id()),
        ]);
    }

    /**
     * Eliminar todas las notificaciones del usuario
     */
    public function clearAll() : JsonResponse
    {
        $deletedCount = $this->notificationService->clearAll();

        return response()->json([
            'message' => 'Notificaciones eliminadas',
            'deleted_count' => $deletedCount,
            'unread_count' => 0,
        ]);
    }

    /**
     * Eliminar una notificación
     */
    public function destroy(string $id) : JsonResponse
    {
        $success = $this->notificationService->delete($id);

        if (! $success) {
            return response()->json([
                'message' => 'Notificación no encontrada o no autorizada',
            ], 404);
        }

        return response()->json([
            'message' => 'Notificación eliminada',
            'unread_count' => $this->notificationService->getUnreadCount(),
        ]);
    }

    /**
     * Obtener notificaciones del usuario autenticado
     */
    public function index(Request $request) : JsonResponse
    {
        $filters = $request->validate([
            'type' => 'sometimes|nullable|string|max:50',
            'is_read' => 'sometimes|nullable|in:0,1,true,false',
            'page' => 'sometimes|integer|min:1|max:1000',
            'limit' => 'sometimes|integer|min:1|max:50',
        ]);
        $page = (int) ($filters['page'] ?? 1);
        $limit = (int) ($filters['limit'] ?? config('notifications.page_size', 20));

        $result = $this->notificationService->pageForUser(Arr::only($filters, ['type', 'is_read']), $page, $limit);

        return response()->json([
            'data' => $result['data'],
            'has_more' => $result['has_more'],
            'page' => $page,
            'unread_count' => $this->notificationService->getUnreadCount(),
        ]);
    }

    public function markAllAsRead() : JsonResponse
    {
        $markedCount = $this->notificationService->markAllAsRead();

        return response()->json([
            'message' => 'Todas las notificaciones marcadas como leídas',
            'marked_count' => $markedCount,
            'unread_count' => $this->notificationService->getUnreadCount(),
        ]);
    }

    /**
     * Marcar una notificación como leída
     */
    public function markAsRead(string $id) : JsonResponse
    {
        $success = $this->notificationService->markAsRead($id);

        if (! $success) {
            return response()->json([
                'message' => 'Notificación no encontrada o no autorizada',
            ], 404);
        }

        return response()->json([
            'message' => 'Notificación marcada como leída',
            'unread_count' => $this->notificationService->getUnreadCount(),
        ]);
    }

    /** GET notifications/preferences */
    public function preferences() : JsonResponse
    {
        return response()->json([
            'mutable_types' => (array) config('notifications.mutable_types', []),
            'muted_types' => $this->notificationService->mutedTypes((string) Auth::id()),
        ]);
    }

    /**
     * Obtener notificaciones no leídas
     */
    public function unread(Request $request) : JsonResponse
    {
        $limit = min($request->get('limit', 20), 50);

        $notifications = $this->notificationService->getUnreadNotifications($limit);
        $formatted = $this->notificationService->formatNotifications($notifications);

        return response()->json([
            'data' => $formatted,
            'unread_count' => $this->notificationService->getUnreadCount(),
        ]);
    }

    /**
     * Obtener contador de notificaciones no leídas
     */
    public function unreadCount() : JsonResponse
    {
        return response()->json([
            'unread_count' => $this->notificationService->getUnreadCount(),
        ]);
    }

    /** PUT notifications/preferences — {muted_types: string[]} reemplaza la lista (solo tipos silenciables). */
    public function updatePreferences(Request $request) : JsonResponse
    {
        $data = $request->validate(['muted_types' => 'present|array|max:20', 'muted_types.*' => 'string|max:50']);

        return response()->json([
            'muted_types' => $this->notificationService->setMutedTypes((string) Auth::id(), $data['muted_types']),
        ]);
    }
}

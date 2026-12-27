<?php

namespace App\Events\Notifications;

use App\Models\Notification;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Queue\SerializesModels;

/**
 * Emitido inmediatamente cuando se persiste una nueva notificación.
 * El frontend la recibe con todos sus datos (incluyendo el ID real de DB)
 * y la renderiza directamente sin necesidad de hacer un API call de recarga.
 */
class NotificationCreated implements ShouldBroadcast
{
    use SerializesModels;
    /** Se publica cuando la fila ya está confirmada en base de datos. */
    public bool $afterCommit = true;

    /** @var array<int, int> */
    public array $backoff = [1, 3];
    public int $timeout = 15;

    public int $tries = 3;

    public function __construct(
        public readonly Notification $notification,
    ) {
    }

    public function broadcastAs() : string
    {
        return 'notification.created';
    }

    public function broadcastOn() : PrivateChannel
    {
        return new PrivateChannel("App.Models.User.{$this->notification->user_id}");
    }

    public function broadcastQueue() : string
    {
        return (string) config('notifications.broadcast.queue', 'notifications');
    }

    public function broadcastWith() : array
    {
        $n = $this->notification;

        return [
            'id' => (string) $n->id,
            'type' => $n->type,
            'title' => $n->title,
            'message' => $n->message,
            'data' => $n->data ?? [],
            'is_read' => false,
            'created_at' => $n->created_at->toISOString(),
            'formatted_time' => $n->created_at->diffForHumans(),
            'type_color' => $n->getTypeColor(),
            'type_icon' => $n->getTypeIcon(),
        ];
    }

    /** NOTIFICATIONS_BROADCAST_QUEUED=false vuelve al envío síncrono sin tocar código. */
    public function shouldBroadcastNow() : bool
    {
        return ! config('notifications.broadcast.queued', true);
    }
}

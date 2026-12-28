<?php

namespace App\Jobs;

use App\Models\DeliveryLog;
use App\Models\Notification;
use App\Models\PushSubscription;
use App\Services\Push\WebPushGateway;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/** Envía una notificación interna por Web Push a todos los navegadores suscritos del usuario. */
class SendWebPushNotificationJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public function __construct(public string $notificationId)
    {
    }

    public function backoff() : array
    {
        return [30, 120];
    }

    public function failed(Throwable $e) : void
    {
        Notification::where('id', $this->notificationId)->update(['push_status' => 'failed']);
    }

    public function handle(WebPushGateway $gateway) : void
    {
        $notification = Notification::find($this->notificationId);
        if (! $notification || ! $gateway->configured()) {
            return;
        }

        $subscriptions = PushSubscription::where('user_id', $notification->user_id)->get();
        if ($subscriptions->isEmpty()) {
            return;
        }

        // Solo rutas internas (nunca una URL externa) y sin datos sensibles: título y mensaje de la notificación.
        $path = (string) ($notification->data['url'] ?? '');
        $payload = [
            'title' => mb_substr((string) $notification->title, 0, 100),
            'body' => mb_substr((string) $notification->message, 0, 200),
            'url' => str_starts_with($path, '/') && ! str_starts_with($path, '//') ? $path : '/',
            'tag' => (string) $notification->type,
        ];

        $results = $gateway->send($subscriptions, $payload);
        $max = (int) config('webpush.max_failures', 5);
        $sent = 0;

        foreach ($subscriptions as $sub) {
            $r = $results[(int) $sub->id] ?? ['ok' => false, 'expired' => false, 'reason' => 'sin respuesta'];
            if ($r['ok']) {
                $sent++;
                $sub->update(['failures' => 0, 'last_success_at' => now()]);
            } elseif ($r['expired'] || $sub->failures + 1 >= $max) {
                // 404/410 del servicio push: el navegador ya no existe; o demasiados fallos seguidos.
                $sub->delete();
                DeliveryLog::record(DeliveryLog::CHANNEL_PUSH, (string) $notification->type, DeliveryLog::STATUS_EXPIRED, null, $r['reason']);
            } else {
                $sub->update(['failures' => $sub->failures + 1]);
                DeliveryLog::record(DeliveryLog::CHANNEL_PUSH, (string) $notification->type, DeliveryLog::STATUS_FAILED, null, $r['reason']);
            }
        }

        if ($sent > 0) {
            DeliveryLog::record(DeliveryLog::CHANNEL_PUSH, (string) $notification->type, DeliveryLog::STATUS_SENT);
        }
        $notification->update(['push_status' => $sent > 0 ? 'sent' : 'failed', 'push_sent_at' => $sent > 0 ? now() : null]);
    }
}

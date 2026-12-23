<?php

namespace App\Jobs;

use App\Models\Notification;
use App\Models\TelegramLink;
use App\Services\Telegram\TelegramService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/** Reenvía por Telegram una notificación ya creada y deja el resultado en notifications.telegram_status. */
class SendTelegramNotificationJob implements ShouldQueue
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

    /** Se agotaron los reintentos: queda registrado como fallido. */
    public function failed(Throwable $e) : void
    {
        Notification::where('id', $this->notificationId)->update(['telegram_status' => 'failed']);
    }

    public function handle(TelegramService $telegram) : void
    {
        $notification = Notification::find($this->notificationId);
        $link = $notification ? TelegramLink::where('user_id', $notification->user_id)->first() : null;

        if (! $notification || ! $link || ! $link->canReceive() || ! $telegram->configured()) {
            return;
        }

        $url = null;
        $path = (string) ($notification->data['url'] ?? '');
        if ($path !== '' && str_starts_with($path, '/')) {
            $url = rtrim((string) config('app.url'), '/') . $path;
        }

        $text = '<b>' . e($notification->title) . "</b>\n" . e($notification->message);
        $result = $telegram->send($link->chat_id, $text, $url);

        if ($result === TelegramService::BLOCKED) {
            $link->update(['blocked_at' => now()]);
        }

        $notification->update(['telegram_status' => $result, 'telegram_sent_at' => $result === TelegramService::SENT ? now() : null]);
    }
}

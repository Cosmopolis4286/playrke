<?php

namespace App\Listeners\Delivery;

use App\Models\DeliveryLog;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Queue\Events\JobFailed;
use Throwable;

/** Registra en delivery_logs cada correo enviado y cada correo que agotó sus reintentos. */
class RecordMailDelivery
{
    /** @var array<string, string> notificaciones de Laravel → tipo corto */
    private const NOTIFICATION_TYPES = [
        'QueuedVerifyEmail' => 'verify_email',
        'QueuedResetPassword' => 'reset_password',
    ];

    public function handleFailed(JobFailed $event) : void
    {
        try {
            $name = $event->job->resolveName();
            if (! str_contains($name, 'SendQueuedMailable') && ! str_contains($name, 'SendQueuedNotifications')) {
                return;
            }

            DeliveryLog::record(DeliveryLog::CHANNEL_MAIL, $this->typeFromPayload($event), DeliveryLog::STATUS_FAILED, null, $event->exception->getMessage());
        } catch (Throwable) {
            // el registro nunca debe afectar a la cola
        }
    }

    public function handleSent(MessageSent $event) : void
    {
        try {
            $message = $event->message;
            $type = $message->getHeaders()->has('X-PlayRKE-Type')
                ? $message->getHeaders()->get('X-PlayRKE-Type')->getBodyAsString()
                : $this->notificationType($event->data['__laravel_notification'] ?? null);
            $to = $message->getTo()[0] ?? null;
            $domain = $to ? substr(strrchr($to->getAddress(), '@') ?: '', 1) : null;

            DeliveryLog::record(DeliveryLog::CHANNEL_MAIL, $type, DeliveryLog::STATUS_SENT, $domain ?: null);
        } catch (Throwable) {
            // el registro nunca debe afectar al envío
        }
    }

    private function notificationType(?string $class) : string
    {
        return $class ? (self::NOTIFICATION_TYPES[class_basename($class)] ?? class_basename($class)) : 'other';
    }

    private function typeFromPayload(JobFailed $event) : string
    {
        try {
            $command = unserialize($event->job->payload()['data']['command'] ?? '');
            if (isset($command->mailable) && is_object($command->mailable) && method_exists($command->mailable, 'deliveryType')) {
                return $command->mailable::deliveryType();
            }
            if (isset($command->notification) && is_object($command->notification)) {
                return $this->notificationType($command->notification::class);
            }
        } catch (Throwable) {
        }

        return 'unknown';
    }
}

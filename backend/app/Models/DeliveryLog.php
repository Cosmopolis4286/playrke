<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Una entrega de correo o push: tipo, estado y dominio del destinatario. Nunca guarda direcciones ni contenido. */
class DeliveryLog extends Model
{
    public const CHANNEL_MAIL = 'mail';
    public const CHANNEL_PUSH = 'push';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_FAILED = 'failed';
    public const STATUS_SENT = 'sent';

    public const UPDATED_AT = null;

    protected $fillable = ['channel', 'type', 'status', 'recipient_domain', 'error'];

    protected $table = 'delivery_logs';

    /** Registra sin romper nunca al llamador (el registro es secundario respecto al envío). */
    public static function record(string $channel, string $type, string $status, ?string $domain = null, ?string $error = null) : void
    {
        try {
            static::create([
                'channel' => $channel,
                'type' => mb_substr($type, 0, 60),
                'status' => $status,
                'recipient_domain' => $domain !== null ? mb_substr(mb_strtolower($domain), 0, 100) : null,
                'error' => $error !== null ? mb_substr($error, 0, 255) : null,
            ]);
        } catch (\Throwable) {
            // sin efecto: el envío ya ocurrió
        }
    }
}

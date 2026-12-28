<?php

namespace App\Mail\Concerns;

use Illuminate\Mail\Mailables\Headers;

/**
 * Valores por defecto de entrega para los correos en cola: tres intentos con espera creciente (antes un fallo
 * transitorio del SMTP dejaba el correo en failed_jobs sin reintento) y una cabecera con el tipo de correo, que
 * usa el registro de entregas (delivery_logs) para clasificarlo.
 */
trait DeliversReliably
{
    public int $tries = 3;

    public int $timeout = 60;

    /** @var array<int, int> */
    public array $backoff = [60, 300];

    /** Identificador corto del tipo de correo (p. ej. "wallet_summary"). */
    abstract public static function deliveryType() : string;

    public function headers() : Headers
    {
        return new Headers(text: ['X-PlayRKE-Type' => static::deliveryType()]);
    }
}

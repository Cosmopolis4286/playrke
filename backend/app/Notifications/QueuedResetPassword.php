<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Recuperación de contraseña desde la cola. Además de no bloquear la petición, la respuesta de «forgot-password»
 * ya no depende del resultado del SMTP: antes un SMTP caído daba 500 solo para correos que existían (una forma de
 * saber qué cuentas existen).
 */
class QueuedResetPassword extends ResetPassword implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function backoff() : array
    {
        return [60, 300];
    }
}

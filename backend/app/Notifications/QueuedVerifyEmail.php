<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Verificación de correo enviada desde la cola: el reenvío ya no espera al SMTP dentro de la petición (con el SMTP
 * caído el usuario veía un 500 o una espera larga) y se reintenta solo.
 */
class QueuedVerifyEmail extends VerifyEmail implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function backoff() : array
    {
        return [60, 300];
    }
}

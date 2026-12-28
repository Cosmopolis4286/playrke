<?php

namespace App\Mail;

use App\Mail\Concerns\DeliversReliably;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Alerta de pico de errores del sistema (logs:alert-threshold) para el correo de soporte. */
class ErrorAlertMail extends Mailable
{
    use DeliversReliably, Queueable, SerializesModels;

    public function __construct(public readonly string $body)
    {
    }

    public static function deliveryType() : string
    {
        return 'error_alert';
    }

    public function content() : Content
    {
        return new Content(text: 'emails.error-alert-text', with: ['body' => $this->body]);
    }

    public function envelope() : Envelope
    {
        return new Envelope(subject: '[PlayRKE] Alerta: pico de errores del sistema');
    }
}

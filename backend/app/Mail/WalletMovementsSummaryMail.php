<?php

namespace App\Mail;

use App\Mail\Concerns\DeliversReliably;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Resumen semanal de movimientos de billetera para admins con
 * wallet.movements.manage — el cuerpo trae solo agregados (aprobado,
 * rechazado, monto por moneda, top pendientes más antiguos); el detalle
 * completo del período va en el CSV adjunto, no en el cuerpo del correo.
 */
class WalletMovementsSummaryMail extends Mailable
{
    use DeliversReliably, Queueable, SerializesModels;

    public function __construct(
        public readonly array $summary,
        // Ruta del CSV en el disco local (se genera una sola vez por envío): antes el contenido completo viajaba en el
        // payload de cada correo en cola (1,3 MB por destinatario con 10 000 movimientos).
        public readonly string $csvPath,
    ) {
    }

    public static function deliveryType() : string
    {
        return 'wallet_summary';
    }

    public function attachments() : array
    {
        return [
            Attachment::fromStorageDisk('local', $this->csvPath)
                ->as('movimientos-billetera-' . now()->format('Y-m-d') . '.csv')
                ->withMime('text/csv'),
        ];
    }

    public function content() : Content
    {
        return new Content(
            markdown: 'emails.wallet-movements-summary',
            with: $this->summary,
        );
    }

    public function envelope() : Envelope
    {
        return new Envelope(
            subject: '📊 Resumen semanal de movimientos de billetera',
        );
    }
}

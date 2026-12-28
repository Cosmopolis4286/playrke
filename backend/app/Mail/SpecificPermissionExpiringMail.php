<?php

namespace App\Mail;

use App\Mail\Concerns\DeliversReliably;
use App\Models\User;
use App\Models\UserSpecificPermissionGrant;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Aviso al usuario de que un permiso individual suyo está por expirar (antes solo se avisaba a los superadmins). */
class SpecificPermissionExpiringMail extends Mailable
{
    use DeliversReliably, Queueable, SerializesModels;

    public function __construct(
        public readonly User $user,
        public readonly UserSpecificPermissionGrant $grant,
    ) {
    }

    public static function deliveryType() : string
    {
        return 'permission_expiring';
    }

    public function content() : Content
    {
        return new Content(
            markdown: 'emails.permissions.specific-permission-expiring',
            with: [
                'userName' => trim("{$this->user->first_name} {$this->user->last_name}") ?: $this->user->username,
                'permissionName' => $this->grant->permission_name,
                'expiresAt' => $this->grant->expires_at?->format('d/m/Y H:i'),
                'preferencesUrl' => url('/profile'),
            ],
        );
    }

    public function envelope() : Envelope
    {
        return new Envelope(subject: 'Un permiso de tu cuenta está por expirar');
    }
}

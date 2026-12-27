<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Models\UserSecurityEvent;
use App\Services\Security\SecurityEventRecorder;
use App\Services\Security\SessionRevoker;
use Illuminate\Console\Command;

/**
 * Salida de emergencia: un administrador que perdió el móvil y los códigos de recuperación (y no hay otro admin que
 * pueda restablecérselo desde el panel) lo desactiva desde el servidor.
 */
class ResetTwoFactorCommand extends Command
{
    protected $description = 'Desactiva la verificación en dos pasos de un usuario (por email o username) y cierra sus sesiones';
    protected $signature = 'auth:reset-two-factor {login : Email o username}';

    public function handle(SecurityEventRecorder $events, SessionRevoker $sessions) : int
    {
        $login = (string) $this->argument('login');
        $user = User::where(filter_var($login, FILTER_VALIDATE_EMAIL) ? 'email' : 'username', $login)->first();

        if (! $user) {
            $this->error('No existe un usuario con ese email/username.');

            return self::FAILURE;
        }

        $user->forceFill([
            'is_two_factor_enabled' => false,
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();
        $sessions->revoke($user->id);
        $events->record($user, UserSecurityEvent::TWO_FACTOR_RESET_BY_ADMIN, null, ['via' => 'cli']);

        $this->info("Verificación en dos pasos desactivada para {$user->username}; sus sesiones se cerraron.");

        return self::SUCCESS;
    }
}

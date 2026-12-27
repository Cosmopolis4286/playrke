<?php

namespace App\Models;

use App\Traits\SnowflakeId;
use Illuminate\Database\Eloquent\Model;

/**
 * Evento de acceso o de cambio de credenciales de un usuario. Solo lectura
 * después de creado (sin updated_at). Nunca contiene contraseñas, PIN ni tokens.
 */
final class UserSecurityEvent extends Model
{
    use SnowflakeId;

    public const BY_ADMIN_PASSWORD_RESET = 'password_reset_by_admin';
    public const IMPERSONATION_STARTED = 'impersonation_started';
    public const KYC_APPROVED = 'kyc_approved';
    public const KYC_REJECTED = 'kyc_rejected';

    /** Etiqueta legible de cada evento. */
    public const LABELS = [
        self::LOGIN_SUCCESS => 'Inicio de sesión',
        self::LOGIN_FAILED => 'Intento de acceso fallido',
        self::LOGOUT => 'Cierre de sesión',
        self::PASSWORD_CHANGED => 'Contraseña cambiada',
        self::PASSWORD_RESET => 'Contraseña restablecida por correo',
        self::BY_ADMIN_PASSWORD_RESET => 'Contraseña restablecida por un administrador',
        self::PIN_SET => 'PIN de retiro configurado',
        self::PIN_CHANGED => 'PIN de retiro cambiado',
        self::PIN_FAILED => 'PIN de retiro incorrecto',
        self::IMPERSONATION_STARTED => 'Un administrador accedió a la cuenta',
        self::REFERRAL_AWARD_REVOKED => 'Premio de referido revertido',
        self::KYC_APPROVED => 'Verificación de identidad aprobada',
        self::KYC_REJECTED => 'Verificación de identidad rechazada',
        self::TWO_FACTOR_ENABLED => 'Verificación en dos pasos activada',
        self::TWO_FACTOR_DISABLED => 'Verificación en dos pasos desactivada',
        self::TWO_FACTOR_FAILED => 'Código de verificación en dos pasos incorrecto',
        self::TWO_FACTOR_RECOVERY_USED => 'Se usó un código de recuperación',
        self::TWO_FACTOR_RESET_BY_ADMIN => 'Un administrador restableció tu verificación en dos pasos',
    ];
    public const LOGIN_FAILED = 'login_failed';
    public const LOGIN_SUCCESS = 'login_success';
    public const LOGOUT = 'logout';
    public const PASSWORD_CHANGED = 'password_changed';
    public const PASSWORD_RESET = 'password_reset';
    public const PIN_CHANGED = 'withdrawal_pin_changed';
    public const PIN_FAILED = 'withdrawal_pin_failed';
    public const PIN_SET = 'withdrawal_pin_set';
    public const REFERRAL_AWARD_REVOKED = 'referral_award_revoked';
    public const TWO_FACTOR_DISABLED = 'two_factor_disabled';
    public const TWO_FACTOR_ENABLED = 'two_factor_enabled';
    public const TWO_FACTOR_FAILED = 'two_factor_failed';
    public const TWO_FACTOR_RECOVERY_USED = 'two_factor_recovery_used';
    public const TWO_FACTOR_RESET_BY_ADMIN = 'two_factor_reset_by_admin';

    public $timestamps = false;

    protected $casts = [
        'is_new_ip' => 'boolean',
        'metadata' => 'array',
        'created_at' => 'datetime',
    ];

    protected $fillable = [
        'user_id', 'event', 'identifier', 'ip_address', 'user_agent', 'device',
        'is_new_ip', 'metadata', 'created_at',
    ];

    protected $table = 'user_security_events';
}

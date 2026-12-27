<?php

namespace App\Http\Controllers\Users;

use App\Http\Controllers\Controller;
use App\Models\UserSecurityEvent;
use App\Services\Security\SecurityEventRecorder;
use App\Services\Security\SessionRevoker;
use App\Services\Security\TwoFactorService;
use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Writer\PngWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Activación y gestión de la verificación en dos pasos (TOTP) desde el perfil.
 * Toda acción que la cambia pide la contraseña actual; desactivar o regenerar códigos pide además un código vigente.
 */
class TwoFactorController extends Controller
{
    public function __construct(
        private readonly TwoFactorService $twoFactor,
        private readonly SecurityEventRecorder $events,
        private readonly SessionRevoker $sessions,
    ) {
    }

    /** POST /profile/two-factor/setup — genera un secreto nuevo (aún sin activar) y su QR. */
    public function setup(Request $request) : JsonResponse
    {
        $request->validate(['current_password' => ['required', 'current_password']]);
        $user = $request->user();

        if ($user->is_two_factor_enabled) {
            return response()->json(['success' => false, 'message' => 'La verificación en dos pasos ya está activa.'], 422);
        }

        $secret = $this->twoFactor->generateSecret();
        $user->forceFill(['two_factor_secret' => $secret])->save();
        $uri = $this->twoFactor->otpauthUri($user, $secret);

        $png = (new Builder)->build(writer: new PngWriter, data: $uri, size: 240, margin: 8)->getString();

        return response()->json([
            'success' => true,
            'secret' => $secret,
            'otpauth_uri' => $uri,
            'qr' => 'data:image/png;base64,' . base64_encode($png),
        ]);
    }

    /** POST /profile/two-factor/confirm — verifica el primer código, activa 2FA y entrega los códigos de recuperación UNA vez. */
    public function confirm(Request $request) : JsonResponse
    {
        $request->validate(['code' => ['required', 'digits:6']]);
        $user = $request->user();

        if ($user->is_two_factor_enabled || ! $user->two_factor_secret) {
            return response()->json(['success' => false, 'message' => 'Primero inicia la configuración.'], 422);
        }

        if ($this->twoFactor->tooManyAttempts($user) || ! $this->twoFactor->verifyTotp($user, (string) $request->input('code'))) {
            return response()->json(['success' => false, 'message' => 'El código no es válido. Revisa la hora de tu móvil e inténtalo de nuevo.'], 422);
        }

        $codes = $this->twoFactor->generateRecoveryCodes();
        $user->forceFill([
            'is_two_factor_enabled' => true,
            'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes' => $codes,
        ])->save();

        // Al subir el nivel de protección se cierran las demás sesiones (la actual sigue).
        $this->sessions->revoke($user->id, $request->session()->getId());
        $this->events->record($user, UserSecurityEvent::TWO_FACTOR_ENABLED, $request);

        return response()->json(['success' => true, 'recovery_codes' => $codes]);
    }

    /** DELETE /profile/two-factor — contraseña + código vigente (TOTP o de recuperación). */
    public function disable(Request $request) : JsonResponse
    {
        $request->validate(['current_password' => ['required', 'current_password'], 'code' => ['required', 'string']]);
        $user = $request->user();

        if (! $user->is_two_factor_enabled) {
            return response()->json(['success' => true]);
        }

        if (! $this->twoFactor->verify($user, (string) $request->input('code'))) {
            return response()->json(['success' => false, 'message' => 'El código no es válido.'], 422);
        }

        $user->forceFill([
            'is_two_factor_enabled' => false,
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();
        $this->events->record($user, UserSecurityEvent::TWO_FACTOR_DISABLED, $request);

        return response()->json(['success' => true]);
    }

    /** POST /profile/two-factor/recovery-codes — genera un juego nuevo (invalida el anterior). */
    public function regenerateRecoveryCodes(Request $request) : JsonResponse
    {
        $request->validate(['current_password' => ['required', 'current_password'], 'code' => ['required', 'string']]);
        $user = $request->user();

        if (! $user->is_two_factor_enabled) {
            return response()->json(['success' => false, 'message' => 'La verificación en dos pasos no está activa.'], 422);
        }

        if (! $this->twoFactor->verify($user, (string) $request->input('code'))) {
            return response()->json(['success' => false, 'message' => 'El código no es válido.'], 422);
        }

        $codes = $this->twoFactor->generateRecoveryCodes();
        $user->forceFill(['two_factor_recovery_codes' => $codes])->save();

        return response()->json(['success' => true, 'recovery_codes' => $codes]);
    }

    /** GET /profile/two-factor */
    public function status(Request $request) : JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'success' => true,
            'enabled' => (bool) $user->is_two_factor_enabled,
            'confirmed_at' => $user->two_factor_confirmed_at?->toISOString(),
            'recovery_codes_left' => $user->is_two_factor_enabled ? count($user->two_factor_recovery_codes ?? []) : 0,
            'required' => $this->isRequiredFor($user),
        ]);
    }

    private function isRequiredFor($user) : bool
    {
        $prefixes = array_filter(array_map(fn ($p) => strtolower(trim($p)), explode(',', (string) config('auth.two_factor_required_prefixes', ''))));

        return $prefixes !== [] && $user->roles->pluck('prefix')->map(fn ($p) => strtolower((string) $p))->intersect($prefixes)->isNotEmpty();
    }
}

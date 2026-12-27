<?php

namespace App\Http\Controllers\Auth;

use App\Contracts\AppParameterRepositoryInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Services\Security\TwoFactorService;
use App\Services\User\LoginStreakService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class AuthenticatedSessionController extends Controller
{
    /**
     * Inyecta el repositorio en el constructor
     */
    public function __construct(
        protected AppParameterRepositoryInterface $settings,
        protected LoginStreakService $loginStreakService,
    ) {
    }

    /**
     * Página de inicio / login con estado de registro
     */
    public function create() : Response
    {
        $register = $this->settings->getParameterStatus('REGISTER');

        return Inertia::render('Auth/Login', ['register' => (bool) $register]);
    }

    /**
     * Destroy an authenticated session.
     * Retorna JSON para Nuxt frontend.
     */
    public function destroy(Request $request) : JsonResponse
    {
        app(\App\Services\Security\SecurityEventRecorder::class)->record($request->user(), \App\Models\UserSecurityEvent::LOGOUT, $request);

        Auth::guard('web')->logout();

        $request->session()->invalidate();

        $request->session()->regenerateToken();

        return response()->json([
            'success' => true,
            'message' => 'Sesión cerrada exitosamente',
        ]);
    }

    /**
     * Maneja el login del usuario y retorna JSON para Nuxt.
     *
     * @param \App\Http\Requests\LoginRequest $request
     */
    public function store(LoginRequest $request) : JsonResponse
    {
        // Autenticar al usuario. true = credenciales correctas pero falta el código de 2FA (aún sin sesión).
        if ($request->authenticate()) {
            return response()->json(['success' => false, 'two_factor_required' => true]);
        }

        return $this->completeLogin($request);
    }

    /**
     * POST /two-factor-challenge — segundo paso del login para cuentas con 2FA: código TOTP o de recuperación.
     * Solo vale si el paso 1 (usuario + contraseña) se completó en esta misma sesión hace menos de 5 minutos.
     */
    public function twoFactorChallenge(Request $request, TwoFactorService $twoFactor) : JsonResponse
    {
        $request->validate(['code' => ['required', 'string', 'max:32']]);

        $pending = $request->session()->get('two_factor.pending');
        $user = is_array($pending) && ($pending['expires_at'] ?? 0) >= time() ? \App\Models\User::find($pending['id']) : null;

        if (! $user || ! $user->hasTwoFactorEnabled()) {
            $request->session()->forget('two_factor.pending');

            return response()->json(['success' => false, 'message' => 'La verificación expiró. Inicia sesión de nuevo.', 'restart' => true], 422);
        }

        if ($twoFactor->tooManyAttempts($user)) {
            $request->session()->forget('two_factor.pending');

            return response()->json(['success' => false, 'message' => 'Demasiados intentos. Espera unos minutos e inicia sesión de nuevo.', 'restart' => true], 429);
        }

        if (! $twoFactor->verify($user, (string) $request->input('code'))) {
            return response()->json(['success' => false, 'message' => 'El código no es válido.'], 422);
        }

        $request->session()->forget('two_factor.pending');
        Auth::login($user, (bool) ($pending['remember'] ?? false));

        return $this->completeLogin($request);
    }

    /** Lo común a todo inicio de sesión ya autenticado (con o sin 2FA). */
    private function completeLogin(Request $request) : JsonResponse
    {
        // Regenerar la sesión para evitar ataques de fijación de sesión
        $request->session()->regenerate();

        $user = \App\Models\User::with('roles:id,prefix')->find(Auth::id());

        // Obtener el rol principal del usuario (primer rol asignado)
        $rolePrefix = $user->roles->first()?->prefix;

        // Crear las variables de sesión
        $request->session()->put('userRole', $rolePrefix);

        // Registrar login y actualizar racha de días consecutivos (falla contenida:
        // no debe impedir el login si algo sale mal aquí).
        try {
            $this->loginStreakService->registerLogin($user, $request->ip());
        } catch (Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Login: fallo al registrar racha de login.', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
        }

        app(\App\Services\Security\SecurityEventRecorder::class)->record($user, \App\Models\UserSecurityEvent::LOGIN_SUCCESS, $request);

        // Retornar JSON con datos del usuario para Nuxt
        return response()->json(['success' => true]);
    }
}

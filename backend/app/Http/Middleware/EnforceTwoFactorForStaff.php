<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Exige 2FA a los roles configurados (AUTH_TWO_FACTOR_REQUIRED_PREFIXES, p. ej. "superadmin,admin,treasurer").
 * Apagado por defecto (lista vacía). Quien aún no la activó solo puede abrir su perfil, activar 2FA y cerrar sesión.
 */
class EnforceTwoFactorForStaff
{
    public function handle(Request $request, Closure $next) : Response
    {
        $prefixes = array_filter(array_map(fn ($p) => strtolower(trim($p)), explode(',', (string) config('auth.two_factor_required_prefixes', ''))));
        $user = $prefixes === [] ? null : $request->user();

        if (! $user || $user->hasTwoFactorEnabled() || $user->roles->pluck('prefix')->map(fn ($p) => strtolower((string) $p))->intersect($prefixes)->isEmpty()) {
            return $next($request);
        }

        if ($request->is('profile', 'profile/*', 'logout', 'two-factor-challenge', 'notifications/*', 'broadcasting/auth')) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'success' => false,
                'two_factor_setup_required' => true,
                'message' => 'Tu rol exige verificación en dos pasos. Actívala en tu perfil → Seguridad.',
            ], 403);
        }

        return redirect('/profile?tab=security')->with('error', 'Tu rol exige verificación en dos pasos. Actívala para continuar.');
    }
}

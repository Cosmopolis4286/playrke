<?php

namespace App\Http\Requests\Auth;

use App\Models\User;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
    /**
     * Ensure the login request is not rate limited.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    /**
     * Contador por CUENTA (sin IP): el de login|IP no frena a quien rota IPs probando claves contra una misma cuenta.
     * Umbral alto (config auth.account_max_failures, 20 en 15 min) para que un tercero no pueda bloquear fácilmente a
     * la víctima; se limpia con un login correcto.
     */
    public function accountThrottleKey() : string
    {
        return 'login-account|' . Str::transliterate(Str::lower($this->string('login')));
    }

    /**
     * Attempt to authenticate the request's credentials.
     *
     * La contraseña se valida ANTES de revelar cualquier cosa sobre el
     * estado de la cuenta (existe/no existe, activa/suspendida/pendiente):
     * antes, un 'login' que coincidía con un email/username real recibía un
     * mensaje distinto a uno inexistente sin haber probado ninguna
     * contraseña — enumeración de cuentas explotable con solo una lista de
     * emails, sin necesidad de contraseñas válidas. Ahora Auth::attempt()
     * decide primero; el estado de la cuenta solo se expone al dueño real
     * (quien ya demostró conocer la contraseña correcta).
     *
     * Devuelve true si faltan el segundo factor (2FA) y aún NO se inició sesión.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function authenticate() : bool
    {
        $this->ensureIsNotRateLimited();

        $login = $this->input('login');
        $field = filter_var($login, FILTER_VALIDATE_EMAIL) ? 'email' : 'username';
        $credentials = [$field => $login, 'password' => $this->input('password')];

        // Se validan las credenciales SIN iniciar sesión todavía: si la cuenta tiene 2FA, la sesión solo se abre tras
        // el segundo factor (y así no se emite la cookie "recordarme" ni se rota el remember_token en vano).
        $provider = Auth::guard()->getProvider();
        $user = $provider->retrieveByCredentials($credentials);

        if (! $user || ! $provider->validateCredentials($user, $credentials)) {
            RateLimiter::hit($this->throttleKey());
            RateLimiter::hit($this->accountThrottleKey(), (int) config('auth.account_window_seconds', 900));

            // Trazabilidad: el usuario existe (contraseña mala) o no (identificador desconocido).
            $known = $user ?? User::where($field, $login)->first();
            app(\App\Services\Security\SecurityEventRecorder::class)->record($known, \App\Models\UserSecurityEvent::LOGIN_FAILED, $this, ['reason' => 'bad_credentials'], $known ? null : (string) $login);

            throw ValidationException::withMessages([
                'login' => trans('auth.failed'),
            ]);
        }

        /** @var User $user */
        if ($user->is_system_account || ! $user->isActive()) {
            RateLimiter::hit($this->throttleKey());
            RateLimiter::hit($this->accountThrottleKey(), (int) config('auth.account_window_seconds', 900));
            app(\App\Services\Security\SecurityEventRecorder::class)->record($user, \App\Models\UserSecurityEvent::LOGIN_FAILED, $this, ['reason' => $user->is_system_account ? 'system_account' : 'account_' . strtolower((string) $user->status)]);

            $message = match (true) {
                $user->is_system_account => 'Esta cuenta no puede iniciar sesión.',
                $user->status === 'INACTIVE' => trans('auth.inactive'),
                $user->status === 'SUSPENDED' => trans('auth.suspended'),
                $user->status === 'PENDING_VERIFICATION' => trans('auth.pending_verification'),
                default => trans('auth.account_disabled'),
            };

            throw ValidationException::withMessages([
                'login' => $message,
            ]);
        }

        RateLimiter::clear($this->throttleKey());
        RateLimiter::clear($this->accountThrottleKey());

        if ($user->hasTwoFactorEnabled()) {
            // Credenciales correctas pero falta el segundo factor: se deja el aviso en la sesión (5 min) y no se inicia sesión.
            $this->session()->put('two_factor.pending', [
                'id' => (string) $user->id,
                'remember' => $this->boolean('remember'),
                'expires_at' => now()->addMinutes(5)->getTimestamp(),
            ]);

            return true;
        }

        Auth::login($user, $this->boolean('remember'));

        return false;
    }

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize() : bool
    {
        return true;
    }

    public function ensureIsNotRateLimited() : void
    {
        $accountLimited = RateLimiter::tooManyAttempts($this->accountThrottleKey(), (int) config('auth.account_max_failures', 20));

        if (! $accountLimited && ! RateLimiter::tooManyAttempts($this->throttleKey(), 5)) {
            return;
        }

        if ($accountLimited) {
            event(new Lockout($this));
            $seconds = RateLimiter::availableIn($this->accountThrottleKey());

            throw ValidationException::withMessages([
                'login' => trans('auth.throttle', ['seconds' => $seconds, 'minutes' => ceil($seconds / 60)]),
            ]);
        }

        event(new Lockout($this));

        $seconds = RateLimiter::availableIn($this->throttleKey());

        throw ValidationException::withMessages([
            'login' => trans('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]),
        ]);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\Rule|array|string>
     */
    public function rules() : array
    {
        $rules = [
            'login' => ['required', 'string'],
            'password' => ['required', 'string'],
        ];

        // Turnstile solo entra en juego tras intentos fallidos previos (misma
        // key que el lockout de abajo) — no se exige en el primer login
        // legítimo, evita fricción para el caso común y solo protege contra
        // fuerza bruta sostenida / credential stuffing.
        if (RateLimiter::attempts($this->throttleKey()) >= 2) {
            // 'required' solo si hay secret key configurada — mismo criterio
            // que RegisterRequest (CloudflareTurnstile ya falla abierto sin
            // ella, pero 'required' bloqueaba el campo vacío igual).
            $rules['cf-turnstile-response'] = [
                config('services.turnstile.secret_key') ? 'required' : 'nullable',
                new \App\Rules\CloudflareTurnstile($this->ip()),
            ];
        }

        return $rules;
    }

    /**
     * Get the rate limiting throttle key for the request.
     */
    public function throttleKey() : string
    {
        return Str::transliterate(Str::lower($this->string('login')) . '|' . $this->ip());
    }
}

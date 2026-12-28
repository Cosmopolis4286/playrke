<?php

namespace App\Http\Controllers\Auth;

use App\Contracts\AppParameterRepositoryInterface;
use App\Contracts\CurrencyRepositoryInterface;
use App\Domains\Wallet\Models\Wallet;
use App\Events\Admin\UserRegistered as UserRegisteredBroadcast;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\RegisterRequest;
use App\Models\Roles\Player\External\ExternalPlayer;
use App\Models\User;
use App\Repositories\CountryRepository;
use App\Repositories\UserRepository;
use App\Services\User\UserLevelService;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class RegisteredUserController extends Controller
{
    /** Conversiones con XP por vendedor en 24 h (ver linkExternalPlayerHistory). */
    private const MAX_XP_CONVERSIONS_PER_SELLER_PER_DAY = 10;

    /**
     * Inyecta el repositorio en el constructor
     */
    public function __construct(
        protected AppParameterRepositoryInterface $settings,
        protected CurrencyRepositoryInterface $currencies,
    ) {
    }

    /**
     * Display the registration view.
     */
    public function create() : Response|RedirectResponse
    {
        // Obtener países activos con solo id y name
        $countries = app(CountryRepository::class)->getActive(['id', 'name', 'iso_code_2'])->all();
        $register = $this->settings->getParameterStatus('REGISTER');

        if (! $register) {
            return redirect()->route('login');
        }

        return Inertia::render('Auth/Register', [
            'inertiaOnly' => true,
            'countries' => $countries,
            'register' => (bool) $register,
        ]);
    }

    /**
     * Handle an incoming registration request.
     *
     * Responde JSON (no redirect) — el formulario real (Auth/Register.vue vía
     * useRegisterForm) hace un POST por axios y espera JSON, mismo patrón que
     * AuthenticatedSessionController::store() (login). Un RedirectResponse
     * aquí rompía el registro en silencio: axios seguía el redirect y
     * recibía HTML donde esperaba JSON — bug crítico bloqueante corregido
     * como parte de progreso/estrategia-producto-plan.md, Fase 5.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function store(RegisterRequest $request) : JsonResponse
    {
        $user = DB::transaction(function() use ($request) {
            $userRepository = app(UserRepository::class);

            // Código de referido: cookie 'referral' (seteada por
            // ReferralController::link() al visitar /referrals/r/{code}) o
            // campo 'referral_code' enviado directo en el form. Un código
            // inválido/inexistente no bloquea el registro — solo no vincula
            // referente.
            $referredByUserId = null;
            $referralCode = $request->cookie('referral') ?? $request->input('referral_code');
            if ($referralCode) {
                $referrer = $userRepository->findByReferralCode($referralCode, ['id', 'status']);
                // Un referente inactivo/suspendido/eliminado no vincula —
                // evita construir una cadena de referidos sobre una cuenta
                // que ya no debería operar en la plataforma.
                if ($referrer && $referrer->isActive()) {
                    $referredByUserId = $referrer->id;
                }
            }

            $user = User::create([
                'email' => $request->email,
                'username' => $request->username,
                'country_id' => $request->country,
                'phone_number' => $request->phone,
                'password' => Hash::make($request->password),
                'referral_code' => $userRepository->generateUniqueReferralCode(),
                'referred_by_user_id' => $referredByUserId,
                'registration_ip' => $request->ip(),
                'status' => 'ACTIVE',
            ]);

            $user->assignRole('player');

            app(\App\Services\Acquisition\SignupAttributionService::class)->recordSignup($user, $request);

            // Obtener el valor de la moneda para el país del usuario
            $currency = $this->currencies->getValueByCountry($user->country_id, 'id');

            // Crear un nuevo Wallet para el usuario
            Wallet::create([
                'user_id' => $user->id,
                'currency_id' => $currency,
                'balance' => 0.00,
                'status' => 'ACTIVE',
            ]);

            return $user;
        });

        // XP al referente: ya NO se otorga aquí — se movió a
        // AwardReferralXpOnVerifiedListener (dispara con el evento Verified,
        // más abajo) para exigir que el referido verifique su email antes de
        // contar como referido válido. Otorgarlo en el registro mismo
        // permitía "sybil farming": automatizar cuentas falsas con el propio
        // código de referido para acumular XP ilimitado.

        // Solo se vincula con prueba de posesión del enlace del jugador
        // externo (ver linkExternalPlayerHistory): el teléfono por sí solo
        // no basta, porque no se verifica en el registro.
        if ($request->filled('phone') && $request->filled('external_link')) {
            $this->linkExternalPlayerHistory($user, (string) $request->external_link, $request->phone, $request->country);
        }

        event(new Registered($user));

        broadcast(new UserRegisteredBroadcast(
            userId: (string) $user->id,
            username: $user->username,
            email: $user->email,
            roleName: 'player',
            createdAt: $user->created_at->toISOString(),
        ));

        Auth::login($user);

        // Regenerar la sesión tras autenticar — mismo criterio que
        // AuthenticatedSessionController::store() (login normal), evita que
        // un ID de sesión fijado antes del registro (ej. cookie de invitado
        // ya asignada) quede autenticado como el usuario recién creado.
        $request->session()->regenerate();

        return response()->json(['success' => true]);
    }

    /**
     * Vincula el historial de ExternalPlayer (comprador sin cuenta, captado
     * por un vendedor — ver App\Models\Roles\Player\External\ExternalPlayer)
     * al usuario recién registrado.
     *
     * Requiere DOS pruebas: (1) el enlace público del jugador externo desde
     * el que llegó al registro y (2) que el teléfono+país escritos coincidan
     * con ese jugador. Antes bastaba teléfono+país, que no se verifica en el
     * registro: cualquiera podía registrarse con el número de otra persona y
     * absorber sus cartones y premios. Con el enlace como prueba de posesión,
     * se vinculan todas las filas del mismo teléfono+país sin convertir (un
     * jugador tiene una fila por sala/vendedor), replicando
     * ExternalPlayerAdminService::convertToUser() pero iniciado por el propio
     * jugador. Sin enlace válido no se vincula nada (queda la conversión
     * manual por un admin), y sin generar contraseña temporal.
     */
    private function linkExternalPlayerHistory(User $user, string $link, string $phone, string $countryId) : void
    {
        try {
            $origin = ExternalPlayer::where('link', $link)
                ->where('status', 'ACTIVE')
                ->whereNull('converted_user_id')
                ->first();

            $digits = static fn (?string $value) : string => preg_replace('/\D/', '', (string) $value) ?? '';

            if (
                ! $origin
                || (string) $origin->country_id !== (string) $countryId
                || $digits($origin->phone) === ''
                || $digits($origin->phone) !== $digits($phone)
            ) {
                return;
            }

            $matches = ExternalPlayer::whereIn('phone', \App\Services\Roles\Player\External\ExternalPlayerPhone::lookupVariants($origin->phone))
                ->where('country_id', $origin->country_id)
                ->whereNull('converted_user_id')
                ->get();

            if ($matches->isEmpty()) {
                return;
            }

            foreach ($matches as $externalPlayer) {
                $externalPlayer->update(['converted_user_id' => $user->id]);
            }

            // Incentivo de conversión del funnel jugador externo → registrado
            // (progreso/estrategia-producto-plan.md, Fase 5): XP al propio
            // usuario nuevo, no dinero — evita afectar la economía real.
            // Tope por vendedor y día: sin él, quien fabrique compradores falsos
            // (teléfonos inventados) y se registre con cada enlace cobraría XP
            // sin límite. La vinculación del historial no se ve afectada.
            $recentConversions = ExternalPlayer::where('seller_user_id', $origin->seller_user_id)
                ->whereNotNull('converted_user_id')
                ->where('updated_at', '>=', now()->subDay())
                ->distinct()
                ->count('converted_user_id');

            if ($recentConversions <= self::MAX_XP_CONVERSIONS_PER_SELLER_PER_DAY) {
                $xp = app(UserLevelService::class)->calculateXpReward('external_player_conversion');
                app(UserLevelService::class)->addXpToUser($user, $xp, 'Historial de invitado vinculado al registrarte', \App\Models\XpTransaction::SOURCE_EXTERNAL);
            }

            Log::info('[RegisteredUserController] Historial de jugador externo vinculado al registrarse.', [
                'user_id' => (string) $user->id,
                'external_player_ids' => $matches->pluck('id')->map(fn ($id) => (string) $id)->all(),
            ]);
        } catch (Throwable $e) {
            Log::warning('[RegisteredUserController] No se pudo vincular historial de jugador externo: ' . $e->getMessage(), [
                'user_id' => (string) $user->id,
            ]);
        }
    }
}

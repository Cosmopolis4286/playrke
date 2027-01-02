<?php

namespace App\Providers;

use App\Domains\Common\Status\StatusChanger;
use App\Models\Games\Common\Utils\GameStatus;
use App\Observers\Games\Common\GameStatusObserver;
use App\Repositories\BaseRepository;
use App\Services\Route\RouteService;
use App\Support\Database\DateFilters;
use App\Support\EnvValidator;
use App\Support\Ops\Heartbeat;
use App\Support\Ops\QueryMonitor;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

/**
 * AppServiceProvider
 *
 * Proveedor principal de la aplicación.
 *
 * Funciones principales:
 *  - Registrar singletons y bindings necesarios
 *  - Forzar HTTPS en producción
 *  - Compartir datos globales con todas las vistas
 */
class AppServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap de la aplicación
     *
     * Este método se ejecuta después de que todos los servicios han sido
     * registrados. Aquí podemos:
     *  - Configurar URL seguras
     *  - Compartir variables globales con las vistas
     */
    public function boot() : void
    {
        // Aciertos y fallos de caché, muestreados (1 de cada N, sumando N) para no duplicar el tráfico a Redis.
        $countCache = static function(string $kind, string $key) : void {
            $sample = (int) config('performance.cache_sample_every', 0);
            if ($sample > 0 && ! str_starts_with($key, 'cache_stats:') && ! str_starts_with($key, 'search_stats:') && random_int(1, $sample) === 1) {
                \App\Support\Cache\CacheStats::hit($kind, $sample);
            }
        };
        Event::listen(\Illuminate\Cache\Events\CacheHit::class, fn ($e) => $countCache('hits', (string) $e->key));
        Event::listen(\Illuminate\Cache\Events\CacheMissed::class, fn ($e) => $countCache('misses', (string) $e->key));

        // Búsquedas lentas (consultas con LIKE por encima de search.slow_ms): solo un contador diario para Negocio › Búsquedas;
        // el detalle (SQL sin valores y origen) lo deja QueryMonitor cuando ops.slow_query_ms está activo.
        if (($slowMs = (float) config('search.slow_ms', 0)) > 0) {
            \Illuminate\Support\Facades\DB::listen(function(\Illuminate\Database\Events\QueryExecuted $query) use ($slowMs) {
                if ($query->time >= $slowMs && stripos($query->sql, ' like ') !== false) {
                    \App\Support\Search\SearchStats::hit('slow');
                }
            });
        }

        // Latido del worker para el healthcheck de Docker (solo en los contenedores de workers).
        if (config('ops.worker_health')) {
            $lastBeat = 0;
            // Looping se dispara en cada vuelta del ciclo (--sleep=3): se escribe como mucho cada 10 s.
            Event::listen(Looping::class, function() use (&$lastBeat) {
                if (time() - $lastBeat >= 10) {
                    $lastBeat = time();
                    Heartbeat::workerIdle();
                }
            });
            Event::listen(JobProcessing::class, fn () => Heartbeat::workerBusy());
            foreach ([JobProcessed::class, JobFailed::class, JobExceptionOccurred::class] as $event) {
                Event::listen($event, fn () => Heartbeat::workerIdle());
            }
        }

        // Registro de entregas de correo (tipo, estado, dominio; sin direcciones ni contenido).
        Event::listen(\Illuminate\Mail\Events\MessageSent::class, [\App\Listeners\Delivery\RecordMailDelivery::class, 'handleSent']);
        Event::listen(JobFailed::class, [\App\Listeners\Delivery\RecordMailDelivery::class, 'handleFailed']);

        DateFilters::register();

        // Instrumentación de BD (consultas lentas, exceso de consultas, N+1). Ver config/ops.php.
        $queryMonitor = QueryMonitor::fromConfig();
        $queryMonitor->register();
        $this->app->terminating(function() use ($queryMonitor) {
            if ($this->app->runningInConsole()) {
                $queryMonitor->reset();

                return;
            }
            $request = request();
            $queryMonitor->flush($request->method() . ' ' . ($request->route()?->uri() ?? $request->path()));
        });
        foreach ([JobProcessed::class, JobFailed::class] as $event) {
            Event::listen($event, fn () => $queryMonitor->reset());
        }

        // -------------------------------------------
        // Validar variables de entorno críticas al startup
        // -------------------------------------------
        // Falla rápido y claro si falta o es inválida alguna variable.
        // Solo se ejecuta fuera de tests para no interferir con phpunit.
        if (! $this->app->runningUnitTests()) {
            EnvValidator::validate();
        }

        GameStatus::observe(GameStatusObserver::class);

        // Política única de contraseñas (registro, restablecimiento, cambio desde el perfil y alta de administradores).
        // Antes Password::defaults() no estaba configurado y solo exigía 8 caracteres.
        Password::defaults(fn () => Password::min((int) config('auth.password_min_length', 8))->letters()->numbers());

        // Rate-limit: compra de cartones de jugador — 5 intentos por minuto por (usuario + sala).
        RateLimiter::for('bingo-player-buy', function(Request $request) {
            $key = ($request->user()?->id ?? 'guest') . '|' . $request->route('room');

            return Limit::perMinute(5)->by($key);
        });

        // Rate-limit: venta del punto de venta (generar cartones para un comprador externo) — 60 por minuto por
        // (vendedor + sala). Un vendedor atendiendo fila no se acerca; un script o un cliente desbocado sí.
        RateLimiter::for('bingo-pos-sale', function(Request $request) {
            $key = ($request->user()?->id ?? $request->ip()) . '|' . $request->route('room');

            return Limit::perMinute(60)->by($key);
        });

        // Rate-limit: verificación de bingo — 10 intentos por minuto por (usuario + sala).
        // Protege contra multi-tab o clics rápidos que salten el guard claimingBingo del cliente.
        // Lecturas de la partida (estado del sorteo, cartones, jugadores): las
        // pide el cliente por eventos y al resincronizar, nunca en bucle.
        // 120/min por jugador y sala no afecta un uso normal y corta el abuso.
        RateLimiter::for('bingo-game-read', function(Request $request) {
            $key = ($request->user()?->id ?? $request->ip()) . '|' . $request->route('room');

            return Limit::perMinute(120)->by($key);
        });

        // Trivia: una respuesta por pregunta y pocos power-ups por partida. Los
        // reintentos del cliente caben de sobra; el spam (y, a futuro, el de
        // habilidades de Battle) queda cortado por (jugador + partida).
        RateLimiter::for('trivia-answer', function(Request $request) {
            return Limit::perMinute(40)->by(($request->user()?->id ?? $request->ip()) . '|' . $request->route('gameId'));
        });

        // Stop: se guarda cada categoría mientras se escribe; 90/min por jugador y
        // ronda cubre escritura rápida con 8 categorías sin dejar pasar el spam.
        RateLimiter::for('stop-answer', function(Request $request) {
            return Limit::perMinute(90)->by(($request->user()?->id ?? $request->ip()) . '|' . $request->route('roundId'));
        });

        // Inscribirse en una sala cobra la entrada: 10 intentos por minuto por jugador y sala bastan para reintentos
        // reales (saldo insuficiente, red) y cortan el abuso o un cliente en bucle.
        RateLimiter::for('trivia-join', function(Request $request) {
            return Limit::perMinute(10)->by(($request->user()?->id ?? $request->ip()) . '|' . $request->route('id'));
        });

        // Invitaciones de Stop: frena el spam de avisos a otros usuarios.
        RateLimiter::for('stop-invite', function(Request $request) {
            return Limit::perMinute(10)->by($request->user()?->id ?? $request->ip());
        });

        // Entrar por código y crear salas: frena la adivinanza de códigos y el spam de salas.
        RateLimiter::for('stop-join', function(Request $request) {
            return Limit::perMinute(20)->by($request->user()?->id ?? $request->ip());
        });

        // Estado de la partida: sondeo de la sala de espera (4 s) y resincronización; holgura para varias pestañas.
        RateLimiter::for('stop-state', function(Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?? $request->ip());
        });

        // El lobby se consulta por sondeo (10-30 s por pestaña) y, con la búsqueda, al teclear (con espera de 300 ms en el
        // cliente): holgura para varias pestañas y para escribir, no para un bucle.
        RateLimiter::for('stop-lobby', function(Request $request) {
            return Limit::perMinute(90)->by($request->user()?->id ?? $request->ip());
        });

        // Resultado propio tras cada cierre: una consulta por pregunta (más un reintento); holgura para recargas.
        RateLimiter::for('trivia-result', function(Request $request) {
            return Limit::perMinute(30)->by(($request->user()?->id ?? $request->ip()) . '|' . $request->route('gameId'));
        });

        RateLimiter::for('trivia-daily', function(Request $request) {
            return Limit::perMinute(40)->by($request->user()?->id ?? $request->ip());
        });

        // Partida rápida PvP: la pantalla consulta el estado cada pocos segundos mientras busca.
        RateLimiter::for('trivia-pvp', function(Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?? $request->ip());
        });

        // Acciones de control de Trivia (pausar, reanudar, iniciar, límites de juego responsable): pocas y deliberadas.
        RateLimiter::for('trivia-control', function(Request $request) {
            return Limit::perMinute(30)->by($request->user()?->id ?? $request->ip());
        });

        RateLimiter::for('trivia-report', function(Request $request) {
            return Limit::perMinute(10)->by($request->user()?->id ?? $request->ip());
        });

        RateLimiter::for('trivia-power-up', function(Request $request) {
            return Limit::perMinute(20)->by(($request->user()?->id ?? $request->ip()) . '|' . $request->route('gameId'));
        });

        RateLimiter::for('bingo-check-bingo', function(Request $request) {
            $key = ($request->user()?->id ?? 'guest') . '|' . $request->route('room');

            return Limit::perMinute(10)->by($key);
        });

        // Rate-limit: verificación de acceso a sala privada — 10 intentos por minuto
        // por (usuario + sala). Mitiga fuerza bruta sobre código/contraseña.
        RateLimiter::for('bingo-verify-access', function(Request $request) {
            $key = ($request->user()?->id ?? 'guest') . '|' . $request->route('room');

            return Limit::perMinute(10)->by($key);
        });

        // Rate-limit: vista pública de juego de un ExternalPlayer (sin
        // sesión — ver ExternalPlayerGameController) — clave por `link`, el
        // token de 28 caracteres que actúa como credencial de acceso. Más
        // generoso que bingo-check-bingo porque agrupa TODAS las acciones
        // de esta pantalla (game, drawState, cards, checkBingo), no solo el
        // reclamo de bingo.
        RateLimiter::for('external-player-game', function(Request $request) {
            // Por enlace (un jugador no satura su propia vista) Y por IP: la clave
            // por enlace sola daba una cubeta nueva a cada enlace inventado, así
            // que un barrido de enlaces falsos desde una IP no tenía límite.
            return [
                Limit::perMinute(30)->by('link:' . ($request->route('link') ?? $request->ip())),
                Limit::perMinute(240)->by('ip:' . $request->ip()),
            ];
        });

        // Reclamar bingo / verificar el segundo factor: más estricto que la
        // lectura del juego.
        RateLimiter::for('external-player-claim', function(Request $request) {
            return [
                Limit::perMinute(10)->by('claim-link:' . ($request->route('link') ?? $request->ip())),
                Limit::perMinute(30)->by('claim-ip:' . $request->ip()),
            ];
        });

        // Rate-limit: unirse a sala privada por código ("Tengo un código") — 6
        // intentos por minuto por usuario. Más estricto que bingo-verify-access
        // porque ahí la clave incluye el room_id (los intentos se diluyen entre
        // salas distintas); aquí la sala es desconocida hasta resolver el
        // código, así que no hay esa dilución natural.
        RateLimiter::for('bingo-join-by-code', function(Request $request) {
            return Limit::perMinute(6)->by($request->user()?->id ?? $request->ip());
        });

        // Rate-limit: cambio de contraseña — 5 intentos por minuto por usuario.
        // Mitiga fuerza bruta sobre "current_password" desde una sesión ya autenticada.
        RateLimiter::for('profile-change-password', function(Request $request) {
            return Limit::perMinute(5)->by($request->user()?->id ?? $request->ip());
        });

        // Rate-limit: fijar/cambiar PIN de retiro — mismo criterio que
        // profile-change-password (mitiga fuerza bruta sobre current_password
        // en este endpoint). El lockout del PIN EN SÍ durante un retiro vive
        // en WalletFraudService::checkWithdrawalPinLockout(), no aquí — este
        // limita cuántas veces se puede intentar CAMBIAR el PIN, no probarlo.
        RateLimiter::for('profile-withdrawal-pin', function(Request $request) {
            return Limit::perMinute(5)->by($request->user()?->id ?? $request->ip());
        });

        // Rate-limit: actualización de perfil (incluye cambio de email) — 10 por minuto por usuario.
        RateLimiter::for('profile-update', function(Request $request) {
            return Limit::perMinute(10)->by($request->user()?->id ?? $request->ip());
        });

        // Rate-limit: lecturas de wallet (movimientos, directorios, límites,
        // operación pendiente) — antes sin ningún throttle de ruta, solo
        // detrás de auth+permission. 60/min por usuario es generoso para uso
        // normal (polling del frontend, paginación) pero cierra scraping/DoS
        // de bajo costo contra la BD desde una sesión autenticada válida.
        RateLimiter::for('wallet-read', function(Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?? $request->ip());
        });

        // Rate-limit: subida/eliminación de avatar — 10 por minuto por usuario.
        RateLimiter::for('profile-avatar', function(Request $request) {
            return Limit::perMinute(10)->by($request->user()?->id ?? $request->ip());
        });

        // Rate-limit: suma manual de XP — 10 por minuto por usuario.
        // El endpoint no verifica el origen del XP más allá de un "reason" libre;
        // limitar la tasa mitiga scripting hasta que exista un trigger real de juego.
        RateLimiter::for('profile-add-xp', function(Request $request) {
            return Limit::perMinute(10)->by($request->user()?->id ?? $request->ip());
        });

        // Rate-limit: re-evaluación manual de logros — 5 por minuto por usuario.
        // Es de respaldo (el flujo normal es automático vía GameCompletionService);
        // no debería necesitarse a alta frecuencia desde el cliente.
        RateLimiter::for('profile-achievements-check', function(Request $request) {
            return Limit::perMinute(5)->by($request->user()?->id ?? $request->ip());
        });

        // Rate-limit: otorgar XP a un usuario desde el panel admin — 20 por minuto
        // por admin (más alto que el self-service porque un admin puede operar
        // legítimamente sobre varios usuarios seguidos).
        RateLimiter::for('admin-grant-xp', function(Request $request) {
            return Limit::perMinute(20)->by($request->user()?->id ?? $request->ip());
        });

        // Rate-limit: guardado en batch de la matriz de permisos (solo
        // superadmin) — acción de alto impacto (puede tocar decenas de
        // asignaciones rol↔permiso a la vez) sin límite previo.
        RateLimiter::for('admin-permissions-matrix', function(Request $request) {
            return Limit::perMinute(10)->by($request->user()?->id ?? $request->ip());
        });

        // Rate-limit: acciones masivas destructivas sobre usuarios
        // (activar/desactivar, eliminar en lote) — antes sin límite pese a
        // ser irreversibles o de alto impacto sobre múltiples cuentas.
        RateLimiter::for('admin-users-bulk', function(Request $request) {
            return Limit::perMinute(10)->by($request->user()?->id ?? $request->ip());
        });

        // Rate-limit: aprobación/rechazo en lote de movimientos de billetera
        // — 5 requests por minuto por admin. Más restrictivo que
        // admin-users-bulk (10/min) porque cada request puede mover dinero
        // real hasta 100 veces (ver WalletMovementController::processBulk()),
        // a diferencia de un toggle de estado de usuario.
        RateLimiter::for('wallet-movements-bulk', function(Request $request) {
            return Limit::perMinute(5)->by($request->user()?->id ?? $request->ip());
        });

        // Rate-limit: registro de cuentas nuevas por IP — 20 por día. Ya
        // existe throttle:5,1 (por minuto) en routes/auth.php, pero un
        // ataque de sybil farming (crear muchas cuentas para acumular XP de
        // referido, ver AwardReferralXpOnVerifiedListener) se ejecuta
        // fácilmente por debajo de un límite por minuto con solo espaciar
        // los intentos. Un límite diario acota el volumen total sin afectar
        // el caso legítimo (una IP compartida — NAT, oficina, red móvil —
        // registrando un puñado de cuentas reales por día).
        //
        // NOTA: sin TrustProxies configurado en bootstrap/app.php,
        // $request->ip() puede no ser la IP real del cliente si el
        // despliegue queda detrás de un proxy/CDN — mismo caveat que ya
        // aplica a los demás limiters ->by($request->ip()) de este archivo.
        RateLimiter::for('register-by-ip', function(Request $request) {
            return Limit::perDay(20)->by($request->ip());
        });

        // -------------------------------------------
        // Forzar HTTPS en producción
        // -------------------------------------------
        if ($this->app->environment('production')) {
            URL::forceScheme('https');
        }

        // -------------------------------------------
        // Compartir prefijo del rol principal en todas las vistas
        // -------------------------------------------
        // DISABLED: Causing conflicts with Auth and View loading order
        // This can be enabled later if needed, but must be loaded after
        // all services are fully booted
        if ($this->app->has('view')) {
            // Datos del navbar (billetera activa del usuario)
            View::composer('components.template.navbar', \App\Http\View\NavbarComposer::class);

            View::composer('*', function($view) : void {
                $prefix = null;
                if (Auth::check()) {
                    $user = Auth::user();
                    $firstRole = $user->roles->first();
                    if ($firstRole !== null) {
                        $prefix = $firstRole->prefix;
                    }
                }
                $view->with('userRolePrefix', $prefix);
            });
        }
    }

    /**
     * Registrar servicios en el contenedor de Laravel
     *
     * Aquí registramos singletons y bindings que deben estar disponibles
     * durante toda la ejecución de la aplicación.
     */
    public function register() : void
    {
        // -------------------------------------------
        // Singletons de servicios de la aplicación
        // -------------------------------------------

        // Web Push: pasarela real (sustituible en las pruebas).
        $this->app->bind(\App\Services\Push\WebPushGateway::class, \App\Services\Push\MinishlinkWebPushGateway::class);

        // Resolver para inyectar StatusChanger en cualquier BaseRepository
        $this->app->resolving(BaseRepository::class, function($repo, $app) {
            if (method_exists($repo, 'setStatusChanger')) {
                $repo->setStatusChanger($app->make(StatusChanger::class));
            }
        });

        // Servicio para manejo de rutas o helpers globales de rutas
        $this->app->singleton(RouteService::class, fn ($app) => new RouteService);

        // -------------------------------------------
        // Binding obligatorio para 'files'
        // -------------------------------------------
        // Esto evita el error "Target class [files] does not exist"
        // que Laravel puede lanzar al usar Filesystem en algunos servicios.
        $this->app->singleton('files', function() {
            return new Filesystem;
        });

        // -------------------------------------------
        // Binding de middleware 'tos' en el contenedor
        // -------------------------------------------
        // Necesario para que Laravel pueda resolver el alias antes de que
        // el router haya registrado los aliases de middleware.
        $this->app->bind('tos', \App\Http\Middleware\RequireTosAcceptance::class);

        // -------------------------------------------
        // Detalle admin de eventos de ganancia
        // -------------------------------------------
        // Cada juego etiqueta su resolver con WinEventDetailResolver::TAG en
        // su propio ServiceProvider (Bingo, Trivia, …); aquí solo se inyecta
        // la colección, así un juego nuevo no toca este archivo.
        $this->app->when(\App\Domains\Platform\WinEvent\Services\WinEventDetailService::class)
            ->needs('$resolvers')
            ->giveTagged(\App\Domains\Platform\WinEvent\Contracts\WinEventDetailResolver::TAG);
    }
}

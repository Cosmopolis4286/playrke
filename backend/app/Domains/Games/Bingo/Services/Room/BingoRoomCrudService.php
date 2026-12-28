<?php

namespace App\Domains\Games\Bingo\Services\Room;

use App\Domains\Games\Bingo\DTOs\Room\BingoRoomCreateDTO;
use App\Domains\Games\Bingo\DTOs\Room\BingoRoomUpdateDTO;
use App\Domains\Games\Bingo\Events\BingoLobbyRoomChanged;
use App\Domains\Games\Bingo\Events\BingoRoomUpdated;
use App\Domains\Games\Bingo\Exceptions\Room\BingoRoomException;
use App\Domains\Games\Bingo\Jobs\BingoCardLotRefundJob;
use App\Domains\Games\Bingo\Jobs\StartBingoDrawJob;
use App\Domains\Games\Bingo\Models\Card\BingoCardLot;
use App\Domains\Games\Bingo\Models\Card\BingoLotRefundFailure;
use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Domains\Games\Bingo\Services\Room\Metrics\BingoRoomMetricsSynchronizer;
use App\Domains\Wallet\Services\WalletService;
use App\Http\Resources\Games\Bingo\Room\BingoRoomResource;
use App\Models\Games\Common\Utils\GameStatus;
use App\Services\ExchangeRate\ExchangeRateDomainService;
use App\Services\Utils\Snowflake\SnowflakeBatchService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Throwable;

/**
 * Servicio de aplicación para operaciones CRUD de salas de bingo.
 *
 * Responsabilidades:
 * - Resolver rol activo del usuario
 * - Resolver entidad asociada al rol
 * - Delegar operaciones a repositorios según rol
 *
 * NO maneja autenticación ni lógica HTTP.
 */
class BingoRoomCrudService
{
    /**
     * Clave de sesión donde se acumulan los IDs de salas privadas verificadas
     * por el usuario actual — compartida con la defensa en profundidad de
     * BingoCardGenerateService (buyFromGameRooms / playerBuyFromGameRooms).
     */
    public const SESSION_VERIFIED_ROOMS_KEY = 'bingo_verified_rooms';

    /**
     * Registra un evento de dominio delegando al BingoRoomAuditLogger centralizado.
     */
    /** Campos de la configuración que no se auditan (internos/derivados). */
    private readonly BingoRoomAuditRecorder $audit;

    private readonly BingoRoomEditGuard $guard;

    private readonly BingoRoomWriter $writer;

    public function __construct(
        private readonly \App\Domains\Games\Bingo\Contracts\Room\BingoRoomRepositoryInterface $bingoRooms,
        private readonly \App\Domains\Games\Bingo\Contracts\Card\CardPrice\BingoCardPriceRepositoryInterface $bingoCardPrices,
        private readonly ExchangeRateDomainService $exchangeRateService,
        private readonly WalletService $walletService,
        private readonly BingoRoomAuditLogger $auditLogger,
        private readonly SnowflakeBatchService $snowflakeService,
        ?BingoRoomAuditRecorder $audit = null,
        ?BingoRoomEditGuard $guard = null,
        ?BingoRoomWriter $writer = null,
    ) {
        // Opcionales al final: la subclase de generación automática construye el servicio con los seis primeros.
        $this->audit = $audit ?? new BingoRoomAuditRecorder($auditLogger);
        $this->guard = $guard ?? new BingoRoomEditGuard;
        $this->writer = $writer ?? new BingoRoomWriter($bingoRooms, $bingoCardPrices, $exchangeRateService, $snowflakeService, $this->audit, $this->guard);
    }

    /**
     * Activa manualmente el sorteo de una sala de bingo sin horario programado
     * (start_mode = MANUAL). Solo puede ejecutarla el creador de la sala o un
     * usuario con rol admin/superadmin. Registra el evento en bingo_room_audits.
     *
     * @return bool True si la activación fue despachada exitosamente
     *
     * @throws BingoRoomException Si la sala no admite activación manual, el usuario
     *                            no está autorizado, o la sala no está en un estado válido
     */
    public function activateNow(BingoRoom $room) : bool
    {
        return DB::transaction(function() use ($room) {
            $room = BingoRoom::whereKey($room->id)
                ->with(['config', 'status', 'players'])
                ->lockForUpdate()
                ->firstOrFail();

            if ($this->guard->hasStartedDraw($room)) {
                throw BingoRoomException::activationInvalidState();
            }

            // Solo aplica a salas configuradas como inicio manual
            if (($room->config?->start_mode ?? 'SCHEDULED') !== 'MANUAL') {
                throw BingoRoomException::activationNotAllowed();
            }

            $userId = Auth::id();
            $isCreator = $userId !== null && (string) $room->creator_user_id === (string) $userId;
            $isAdmin = $userId !== null && $this->audit->isUserAdmin((int) $userId);

            if (! $isCreator && ! $isAdmin) {
                throw BingoRoomException::activationForbidden();
            }

            // Solo se activa una sala disponible (ACTIVE) cuyo sorteo no haya iniciado
            if ($room->status?->code !== 'ACTIVE') {
                throw BingoRoomException::activationInvalidState();
            }

            $metrics = app(BingoRoomMetricsSynchronizer::class);
            $actualCards = $metrics->countCards($room);
            $actualPlayers = $metrics->countPlayers($room);

            $minCards = $room->config?->min_cards_to_start;
            if ($minCards !== null && $actualCards < $minCards) {
                throw BingoRoomException::minCardsNotReached($minCards, $actualCards);
            }

            $minPlayers = $room->config?->min_players;
            if ($minPlayers !== null && $actualPlayers < $minPlayers) {
                throw BingoRoomException::minPlayersNotReached($minPlayers, $actualPlayers);
            }

            $now = Carbon::now('UTC');

            $room->config?->update([
                'date' => $now->toDateString(),
                'time' => $now->format('H:i'),
                'unix_date' => $now->timestamp,
            ]);

            StartBingoDrawJob::dispatch((string) $room->id)->onQueue('bingo-draw');

            $this->audit->recordAudit(
                $room,
                BingoRoomAuditLogger::EVENT_MANUALLY_ACTIVATED,
                'Sala activada manualmente por ' . ($isCreator ? 'el anfitrión' : 'un administrador') . '.',
                [
                    'activated_at' => $now->toIso8601String(),
                    'players_count' => $room->total_players ?? 0,
                    'activated_role' => $isCreator ? 'creator' : 'admin',
                ],
            );

            return true;
        });
    }

    /**
     * @throws BingoRoomException si el usuario no puede acceder a la sala:
     *                            privada sin verificar → privateRoomNotVerified; VIP/DEMO → roomNotAccessible
     */
    public function assertPlayerCanAccessRoom(BingoRoom $room) : void
    {
        if ($this->canPlayerAccessRoom($room)) {
            return;
        }
        if (($room->config?->roomType?->code) === 'PRIVATE') {
            throw BingoRoomException::privateRoomNotVerified();
        }

        throw BingoRoomException::roomNotAccessible();
    }

    public function cancel(BingoRoom $room) : bool
    {
        // Todas las validaciones y el UPDATE dentro de una transacción con lockForUpdate
        // para eliminar la ventana TOCTOU entre la lectura del estado y la escritura.
        $changed = DB::transaction(function() use ($room) {
            // Releer la sala con bloqueo exclusivo para evitar que dos peticiones
            // simultáneas de cancelación ambas pasen la guardia.
            $locked = BingoRoom::where('id', $room->id)
                ->with(['status', 'config'])
                ->lockForUpdate()
                ->first();

            if (! $locked) {
                return false;
            }

            if ($locked->status?->code === 'DELETED') {
                throw BingoRoomException::invalidStatusChange();
            }

            if ($this->guard->hasStartedDraw($locked)) {
                throw BingoRoomException::roomNotEditableStatus();
            }

            if ($locked->status?->code !== 'ACTIVE') {
                throw new BingoRoomException('Solo se pueden cancelar salas con estado ACTIVE');
            }

            if (app(BingoRoomMetricsSynchronizer::class)->countPlayers($locked) === 0) {
                throw new BingoRoomException('Solo se pueden cancelar salas que tengan jugadores registrados');
            }

            // Propagate fresh data to $room so callers downstream see the latest state
            $room->setRelations($locked->getRelations());
            $room->fill($locked->getAttributes());

            return $this->bingoRooms->changeGameStatus($room->id, 'CANCELLED');
        });

        if (! $changed) {
            return false;
        }

        $this->broadcastLobbyStatusChange($room, false, true);

        $this->auditLogger->log(
            $room,
            BingoRoomAuditLogger::EVENT_CANCELLED,
            'admin',
            'Sala cancelada',
            ['cancelled_by' => Auth::id(), 'total_players' => $room->total_players ?? 0],
        );

        // Reembolsar cartones fuera de la transacción de estado.
        $this->auditLogger->log(
            $room,
            BingoRoomAuditLogger::EVENT_REFUND_INITIATED,
            'system',
            'Reembolso de cartones iniciado',
            ['total_players' => $room->total_players ?? 0],
        );

        $this->refundCardLotsForRoom($room);

        return true;
    }

    /**
     * ¿El usuario puede ver/comprar en esta sala desde los endpoints de jugador
     * (lobby, precio, compra)? Chequeo único para no depender de que una sala
     * "no aparezca en el listado": antes VIP y DEMO solo estaban ocultas del
     * listado y cualquiera con el enlace podía entrar y comprar con dinero real.
     *
     *  - Admin/superadmin y el creador de la sala: siempre.
     *  - PUBLIC: cualquier jugador.
     *  - PRIVATE: con código + contraseña verificados en la sesión.
     *  - VIP: solo invitados (lista de invitados — pendiente; hasta entonces, nadie más).
     *  - DEMO: salas de prueba sin dinero real — solo admin y creador.
     */
    public function canPlayerAccessRoom(BingoRoom $room) : bool
    {
        $room->loadMissing('config.roomType');
        // Si la config se cargó con un select parcial sin room_type_id, roomType
        // queda null: recargarla en vez de asumir PUBLIC (eso abriría la sala).
        if ($room->config && $room->config->roomType === null) {
            $room->load('config.roomType');
        }
        // Sin tipo resoluble → cerrado (nunca asumir pública).
        $code = $room->config?->roomType?->code;
        $userId = Auth::id();

        if ($userId !== null && (string) $room->creator_user_id === (string) $userId) {
            return true;
        }
        if (\App\Services\Auth\PermissionService::checkPrefix(['admin', 'superadmin'])) {
            return true;
        }

        return match ($code) {
            'PUBLIC' => true,
            'PRIVATE' => $this->isRoomAccessVerified($room),
            // VIP: jugadores de su lista de invitados, o que cumplen todos los
            // requisitos de acceso automático (nivel / gasto) que fijó el creador.
            'VIP' => ($inv = app(BingoRoomInvitationService::class))->isUserInvited($room->id, $userId)
                || $inv->meetsRequirements($room, $userId),
            default => false, // DEMO y cualquier tipo nuevo: cerrado por defecto
        };
    }

    /**
     * Copia una sala de bingo existente (status INACTIVE).
     * Replica configuración, precios de cartones y rondas.
     *
     * @param BingoRoom $room Sala a copiar
     *
     * @return bool True si la copia fue exitosa
     */
    public function copyRoom(BingoRoom $room) : bool
    {
        $room->load(['config', 'cardPrices', 'rounds.prizes', 'rounds.prizes.prize']);

        $config = $room->config;

        if (! $config) {
            throw BingoRoomException::notFound();
        }

        $cardPriceByCurrency = $room->cardPrices
            ->pluck('card_price', 'currency_id')
            ->map(fn ($price) => (float) $price)
            ->toArray();

        $roundsConfig = $this->guard->roundsConfigFromRoom($room);

        // La copia se crea sin fecha/hora para evitar que quede con unix_date en el
        // pasado (si la sala original ya expiró) y sea inmediatamente expirada por el cron.
        // start_mode = MANUAL permite al administrador activarla cuando lo desee.
        $dto = BingoRoomCreateDTO::fromArray([
            'date' => null,
            'time' => null,
            'startMode' => 'MANUAL',
            'roomType' => $config->room_type_id,
            'connectionType' => $config->connection_type_id,
            'gameMode' => $config->game_mode_id,
            'gameVariant' => $config->game_variant ?? 'BINGO_75',
            'drawPacing' => $config->draw_pacing ?? 'AUTO',
            'liveStreamUrl' => $config->live_stream_url,
            'prizePoolType' => $config->prize_pool_type_id,
            'allowedCurrencies' => $config->allowed_currencies ?? [],
            'amountAddedPrizePool' => $config->amount_added_prize_pool ? (float) $config->amount_added_prize_pool : null,
            'roomCommn' => (float) $config->room_commission,
            'useBaseUsd' => (bool) $config->use_base_usd,
            'cardPriceUsd' => $config->card_price_usd !== null ? (float) $config->card_price_usd : null,
            'usdExchangeRoundStep' => $config->usd_exchange_round_step !== null ? (float) $config->usd_exchange_round_step : null,
            'cardPriceByCurrency' => $cardPriceByCurrency,
            'jackpotPct' => $config->jackpot_pct ? (float) $config->jackpot_pct : null,
            'jackpotType' => $config->jackpot_type_id,
            'timeChip' => (int) $config->time_chip,
            'roundPauseSeconds' => $config->round_pause_seconds,
            'rounds' => (int) $config->rounds,
            'roundsPct' => $config->rounds_pct ? (float) $config->rounds_pct : null,
            'useSerials' => (bool) $config->use_serials,
            'serialsPct' => $config->serials_pct ? (float) $config->serials_pct : null,
            'numSerials' => $config->num_serials ? (int) $config->num_serials : null,
            'roundsConfig' => $roundsConfig,
            'activateRoom' => false,
            'allowCustomCard' => (bool) $config->allow_custom_card,
            'allowNetworkSales' => $config->allow_network_sales === null ? true : (bool) $config->allow_network_sales,
            'customCardPricePct' => $config->custom_card_price_pct !== null ? (float) $config->custom_card_price_pct : null,
            'customCardMode' => $config->custom_card_mode,
            'customCardEveryX' => $config->custom_card_every_x !== null ? (int) $config->custom_card_every_x : null,
            'moveFreeSpaceMode' => $config->move_free_space_mode,
            'moveFreeSpacePricePct' => $config->move_free_space_price_pct !== null ? (float) $config->move_free_space_price_pct : null,
            'allowSpecialCard' => (bool) $config->allow_special_card,
            'maxSpecialCards' => $config->max_special_cards !== null ? (int) $config->max_special_cards : null,
            // Código nuevo: el de la original sigue en uso (los códigos son únicos
            // entre salas privadas abiertas). La copia queda INACTIVE y no se puede
            // activar sin definir contraseña (assertHasCredentials).
            'accessCode' => $config->access_code !== null ? app(BingoPrivateRoomAccess::class)->generateUniqueCode() : null,
            'hostUserId' => $config->host_user_id,
            // roomPassword deliberadamente NO se copia: la sala copiada queda sin
            // contraseña hasta que el admin defina una nueva desde el formulario.
            'roomPassword' => null,
        ]);

        return $this->saveRoom($dto);
    }

    /**
     * Eliminación lógica (soft delete) de una sala de bingo.
     * También marca el usuario asociado como DELETED.
     *
     * @return bool True si la eliminación fue exitosa
     *
     * @throws BingoRoomException Si la sala de bingo ya está eliminada
     */
    public function delete(BingoRoom $room) : bool
    {
        // Guards y softDelete dentro de transacción con lockForUpdate para evitar
        // la ventana TOCTOU entre la lectura de status y la escritura del DELETE.
        return DB::transaction(function() use ($room) : bool {
            $locked = BingoRoom::where('id', $room->id)
                ->with('status')
                ->lockForUpdate()
                ->first();

            if (! $locked) {
                throw BingoRoomException::notFound();
            }

            if ($locked->status?->code === 'DELETED') {
                throw BingoRoomException::alreadyDeleted();
            }

            if ($this->guard->hasStartedDraw($locked)) {
                throw BingoRoomException::roomNotEditableStatus();
            }

            if (app(BingoRoomMetricsSynchronizer::class)->countPlayers($locked) > 0) {
                throw BingoRoomException::roomHasPlayers();
            }

            $statusId = GameStatus::codeToId('DELETED');

            return $this->bingoRooms->softDelete($locked, status: $statusId);
        });
    }

    /**
     * Eliminación física (hard delete) de una sala de bingo.
     *
     * A diferencia de delete() (soft-delete), esta operación es irreversible
     * y varias tablas relacionadas (bingo_card_prizes, bingo_card_payments,
     * bingo_card_prize_payments, bingo_creator_sales, bingo_card_refunds,
     * bingo_lot_refund_failures) tienen ON DELETE CASCADE — borrar una sala
     * con historial financiero destruiría esa evidencia sin posibilidad de
     * recuperación. Se bloquea si la sala tiene cualquier rastro de
     * actividad (jugadores, cartones vendidos o bote acumulado).
     *
     * @throws BingoRoomException Si la sala no existe o tiene historial financiero
     */
    public function destroy(BingoRoom $room) : bool
    {
        return DB::transaction(function() use ($room) : bool {
            $locked = BingoRoom::where('id', $room->id)
                ->with('status')
                ->lockForUpdate()
                ->first();

            if (! $locked) {
                throw BingoRoomException::notFound();
            }

            $hasFinancialTrace = $this->guard->hasStartedDraw($locked)
                || app(BingoRoomMetricsSynchronizer::class)->countPlayers($locked) > 0
                || BingoCardLot::query()->where('room_id', $locked->id)->exists()
                || ($locked->prize_pool ?? 0) > 0;

            if ($hasFinancialTrace) {
                throw BingoRoomException::destroyNotAllowed();
            }

            return $locked->forceDelete();
        });
    }

    /** ¿Es una sala restringida que debe responder como "no encontrada" si no hay acceso? */
    public function isRestrictedRoomType(BingoRoom $room) : bool
    {
        $room->loadMissing('config.roomType');

        return ! in_array($room->config?->roomType?->code, ['PUBLIC', 'PRIVATE'], true);
    }

    /**
     * ¿La sala PRIVATE ya fue verificada (código + contraseña) en esta sesión?
     * true si la sala no es privada. Usado por el lobby para decidir si mostrar
     * el prompt de acceso, y por canPlayerAccessRoom() (chequeo único de acceso).
     */
    public function isRoomAccessVerified(BingoRoom $room) : bool
    {
        $room->loadMissing('config.roomType');
        $config = $room->config;

        if (! $config || $config->roomType?->code !== 'PRIVATE') {
            return true;
        }

        $verifiedRooms = session(self::SESSION_VERIFIED_ROOMS_KEY, []);
        if (in_array((string) $room->id, $verifiedRooms, true)) {
            return true;
        }

        // Ya compró cartones: vuelve sin reingresar el código aunque cambie de
        // dispositivo o expire la sesión.
        $userId = Auth::id();

        return app(BingoPrivateRoomAccess::class)->hasPurchasedCards($room, $userId !== null ? (string) $userId : null);
    }

    /**
     * Resolver y verificar una sala privada a partir de su código de acceso,
     * sin conocer de antemano su ID — usado por el botón "Tengo un código" del
     * listado de salas de juego (a diferencia de verifyRoomAccess(), que ya
     * recibe la sala resuelta vía route model binding).
     *
     * access_code no tiene constraint de unicidad a nivel de BD, así que puede
     * haber más de una sala PRIVATE activa con el mismo código: se itera el
     * conjunto (naturalmente pequeño, acotado a PRIVATE+ACTIVE/IN_PROGRESS) y
     * se usa la contraseña para desambiguar — nunca se asume que la primera
     * coincidencia de código es la sala correcta.
     *
     * Deliberadamente no distingue "código no existe" vs "contraseña
     * incorrecta" en la respuesta, mismo principio que verifyRoomAccess():
     * evita un oráculo de enumeración de salas/códigos.
     *
     * @return array{verified: bool, room_route_key: ?string}
     */
    public function joinRoomByCode(string $accessCode, string $password) : array
    {
        if ($accessCode === '' || $password === '') {
            return ['verified' => false, 'room_route_key' => null];
        }

        $guard = app(BingoPrivateRoomAccess::class);
        $userId = Auth::id() !== null ? (string) Auth::id() : null;
        $guard->assertNotLocked($userId);

        $candidates = $this->bingoRooms->findActivePrivateRoomsByAccessCode(trim($accessCode));

        foreach ($candidates as $room) {
            $config = $room->config;
            if (! $config) {
                continue;
            }
            // Una sala bloqueada por fuerza bruta tampoco se prueba por aquí.
            $guard->assertNotLocked(null, $room);

            $codeMatches = $config->access_code !== null && hash_equals(mb_strtolower((string) $config->access_code), mb_strtolower(trim($accessCode)));
            $passwordMatches = $config->room_password !== null && Hash::check($password, $config->room_password);

            if ($codeMatches && $passwordMatches) {
                $guard->clearFailures($userId);
                $verifiedRooms = session(self::SESSION_VERIFIED_ROOMS_KEY, []);
                if (! in_array((string) $room->id, $verifiedRooms, true)) {
                    $verifiedRooms[] = (string) $room->id;
                    session([self::SESSION_VERIFIED_ROOMS_KEY => $verifiedRooms]);
                }

                return ['verified' => true, 'room_route_key' => $room->getRouteKey()];
            }
        }

        $guard->recordFailure($userId, $candidates);

        return ['verified' => false, 'room_route_key' => null];
    }

    /**
     * Guardar sala de bingo (create o update) con su configuración y precios de cartones.
     *
     * @param BingoRoomUpdateDTO|null $updateDto Solo requerido para update
     *
     * @throws BingoRoomException Si ocurre un error durante la operación
     */
    public function saveRoom(BingoRoom|BingoRoomCreateDTO $roomOrDto, ?BingoRoomUpdateDTO $updateDto = null) : bool
    {
        try {
            $payload = $this->writer->saveRoomTransact($roomOrDto, $updateDto);
        } catch (BingoRoomException $e) {
            throw $e; // Excepciones de dominio se propagan sin envolver
        } catch (Throwable $e) {
            // Preservar la excepción original como $previous para no perder el stack trace
            throw new BingoRoomException('Error al guardar la sala: ' . $e->getMessage(), 0, $e);
        }

        // Broadcasts FUERA de la transacción: el commit ya ocurrió
        ['room' => $room, 'statusCode' => $statusCode, 'wasActive' => $wasActive, 'freshRoom' => $freshRoom] = $payload;

        if ($freshRoom && $statusCode === 'ACTIVE') {
            broadcast(new BingoRoomUpdated(
                roomId: (string) $room->hashed_id,
                prizePool: (float) $room->prize_pool,
                totalPlayers: (int) $room->total_players,
                cardPriceUsd: (float) ($freshRoom->config?->card_price_usd ?? 0),
                numericRoomId: (string) $room->id,
            ));
        }

        $this->broadcastLobbyStatusChange($room, $statusCode === 'ACTIVE', $wasActive);

        return true;
    }

    /**
     * Guarda una sala, o si `roomsPerCurrency` está activo y hay 2+ monedas permitidas,
     * crea una sala independiente por cada moneda (cada una con `allowed_currencies = [moneda]`
     * y sus precios/premios filtrados a esa moneda).
     */
    public function saveRoomOrSplit(BingoRoomCreateDTO $dto) : bool
    {
        if (! $dto->roomsPerCurrency || count($dto->allowedCurrencies) <= 1) {
            return $this->saveRoom($dto);
        }

        // Outer transaction agrupa todas las salas por moneda.
        // saveRoom() emite broadcasts normalmente cuando se llama sola,
        // pero aquí suprimimos sus broadcasts individuales y los colectamos
        // para emitirlos TODOS después del commit outer — evita broadcasts
        // de salas que aún no existen si una iteración posterior falla y revierte.
        $broadcastQueue = DB::transaction(function() use ($dto) {
            $queue = [];
            foreach ($dto->allowedCurrencies as $currencyId) {
                $perCurrencyDto = $this->writer->sliceDtoForCurrency($dto, $currencyId);
                $queue[] = $this->writer->saveRoomReturningBroadcast($perCurrencyDto);
            }

            return $queue;
        });

        foreach (array_filter($broadcastQueue) as $b) {
            if ($b['statusCode'] === 'ACTIVE' && $b['freshRoom']) {
                broadcast(new BingoRoomUpdated(
                    roomId: (string) $b['room']->hashed_id,
                    prizePool: (float) $b['room']->prize_pool,
                    totalPlayers: (int) $b['room']->total_players,
                    cardPriceUsd: (float) ($b['freshRoom']->config?->card_price_usd ?? 0),
                    numericRoomId: (string) $b['room']->id,
                ));
            }
            $this->broadcastLobbyStatusChange($b['room'], $b['statusCode'] === 'ACTIVE', $b['wasActive']);
        }

        return true;
    }

    /**
     * Programa la fecha/hora de inicio de una sala sin horario (start_mode = MANUAL),
     * convirtiéndola en una sala programada (start_mode = SCHEDULED) que el comando
     * autónomo (bingo:start-pending-draws) recogerá cuando llegue su hora.
     *
     * Reutiliza la misma autorización y validaciones de estado que activateNow():
     * solo el creador de la sala o un admin/superadmin pueden programarla, y debe
     * estar ACTIVE sin sorteo iniciado.
     *
     * @param string $date Fecha en formato Y-m-d
     * @param string $time Hora en formato H:i
     *
     * @return bool True si la sala quedó programada exitosamente
     *
     * @throws BingoRoomException Si la sala no admite programación, el usuario no
     *                            está autorizado, el estado no es válido, o la
     *                            fecha/hora indicada no cumple el mínimo de 10 minutos
     */
    public function scheduleStart(BingoRoom $room, string $date, string $time) : bool
    {
        return DB::transaction(function() use ($room, $date, $time) {
            $room = BingoRoom::whereKey($room->id)
                ->with(['config', 'status', 'players'])
                ->lockForUpdate()
                ->firstOrFail();

            if ($this->guard->hasStartedDraw($room)) {
                throw BingoRoomException::activationInvalidState();
            }

            // Solo aplica a salas configuradas como inicio manual
            if (($room->config?->start_mode ?? 'SCHEDULED') !== 'MANUAL') {
                throw BingoRoomException::activationNotAllowed();
            }

            $userId = Auth::id();
            $isCreator = $userId !== null && (string) $room->creator_user_id === (string) $userId;
            $isAdmin = $userId !== null && $this->audit->isUserAdmin((int) $userId);

            if (! $isCreator && ! $isAdmin) {
                throw BingoRoomException::activationForbidden();
            }

            // Solo se programa una sala disponible (ACTIVE) cuyo sorteo no haya iniciado
            if ($room->status?->code !== 'ACTIVE') {
                throw BingoRoomException::activationInvalidState();
            }

            $creatorTz = $this->writer->resolveCreatorTimezone((int) $room->creator_user_id);
            $scheduled = Carbon::createFromFormat('Y-m-d H:i', "{$date} {$time}", $creatorTz);

            if ($scheduled->lt(Carbon::now($creatorTz)->addMinutes(10))) {
                throw BingoRoomException::scheduleStartInvalidDate();
            }

            $unixDate = $scheduled->timestamp;

            $room->config?->update([
                'date' => $date,
                'time' => $time,
                'unix_date' => $unixDate,
                'start_mode' => 'SCHEDULED',
            ]);

            $this->audit->recordAudit(
                $room,
                BingoRoomAuditLogger::EVENT_START_MODE_CHANGED,
                'Inicio programado para el ' . $scheduled->format('d/m/Y H:i') . ' por ' . ($isCreator ? 'el anfitrión' : 'un administrador') . ' — la sala pasó de inicio manual a horario programado.',
                [
                    'from' => 'MANUAL',
                    'to' => 'SCHEDULED',
                    'scheduled_for' => $scheduled->toIso8601String(),
                    'scheduled_role' => $isCreator ? 'creator' : 'admin',
                ],
            );

            return true;
        });
    }

    /**
     * Obtener sala de bingo para visualización.
     *
     *
     * @throws BingoRoomException
     */
    public function show(BingoRoom $room) : BingoRoomResource
    {
        if (! $room->exists) {
            throw BingoRoomException::notFound();
        }

        $room->refresh();
        $room->load([
            'config.hostUser:id,username', 'status', 'cardPrices',
            'rounds.prizes', 'rounds.prizes.prize',
            'cardPrizes.creatorUser', 'cardPrizes.winningCard', 'cardPrizes.round',
            'creator:id,username',
        ]);

        return new BingoRoomResource($room);
    }

    /**
     * Alternar estado de una sala de bingo (ACTIVE / INACTIVE).
     * También sincroniza el estado del usuario asociado.
     *
     * @return bool True si el cambio fue exitoso
     *
     * @throws BingoRoomException Si la sala de bingo está eliminada
     */
    public function toggleStatus(BingoRoom $room) : bool
    {
        // Validaciones y UPDATE dentro de una transacción con lockForUpdate para
        // eliminar la ventana TOCTOU entre la lectura del estado y la escritura.
        [$result, $wasActive, $newStatus] = DB::transaction(function() use ($room) {
            $locked = BingoRoom::where('id', $room->id)
                ->with(['status', 'config'])
                ->lockForUpdate()
                ->first();

            if (! $locked) {
                return [false, false, null];
            }

            if ($locked->status?->code === 'DELETED') {
                throw BingoRoomException::invalidStatusChange();
            }

            if ($this->guard->hasStartedDraw($locked)) {
                throw BingoRoomException::roomNotEditableStatus();
            }

            if (
                $locked->config
                && $locked->config->unix_date !== null
                && $locked->config->unix_date <= Carbon::now('UTC')->timestamp
            ) {
                throw BingoRoomException::expiredRoomStatusLocked();
            }

            $wasActive = $locked->status?->code === 'ACTIVE';
            $newStatus = $wasActive ? 'INACTIVE' : 'ACTIVE';
            if ($newStatus === 'ACTIVE') {
                app(BingoPrivateRoomAccess::class)->assertHasCredentials($locked);
            }

            $room->setRelations($locked->getRelations());
            $room->fill($locked->getAttributes());

            return [$this->bingoRooms->changeGameStatus($room->id, $newStatus), $wasActive, $newStatus];
        });

        if ($result) {
            $this->broadcastLobbyStatusChange($room, $newStatus === 'ACTIVE', $wasActive);
            $this->auditLogger->log(
                $room,
                BingoRoomAuditLogger::EVENT_STATUS_CHANGED,
                'admin',
                "Estado cambiado de {$room->status?->code} a {$newStatus}",
                ['previous_status' => $room->status?->code, 'new_status' => $newStatus],
                userId: Auth::id() ? (string) Auth::id() : null,
            );
        }

        return $result;
    }

    /**
     * Verificar código/contraseña de acceso a una sala privada.
     * Si la sala no es de tipo PRIVATE, retorna verificado sin más chequeos.
     * Comparación en tiempo constante para el código (evita side-channel de
     * duración) y Hash::check() para la contraseña.
     *
     * @return array{verified: bool}
     */
    public function verifyRoomAccess(BingoRoom $room, string $accessCode, string $password) : array
    {
        $room->loadMissing('config.roomType');
        $config = $room->config;

        if (! $config || $config->roomType?->code !== 'PRIVATE') {
            return ['verified' => true];
        }

        $guard = app(BingoPrivateRoomAccess::class);
        $userId = Auth::id() !== null ? (string) Auth::id() : null;
        $guard->assertNotLocked($userId, $room);

        // Desde la sala de espera la sala ya se conoce por su URL: basta la
        // contraseña (el código solo hace falta en "Tengo un código"). Si se
        // envía, igual se valida.
        $accessCode = trim($accessCode);
        $codeMatches = $accessCode === ''
            || ($config->access_code !== null && hash_equals(mb_strtolower((string) $config->access_code), mb_strtolower($accessCode)));
        $passwordMatches = $config->room_password !== null && Hash::check($password, $config->room_password);

        if (! $codeMatches || ! $passwordMatches) {
            $guard->recordFailure($userId, [$room]);

            return ['verified' => false];
        }
        $guard->clearFailures($userId);

        $verifiedRooms = session(self::SESSION_VERIFIED_ROOMS_KEY, []);
        if (! in_array((string) $room->id, $verifiedRooms, true)) {
            $verifiedRooms[] = (string) $room->id;
            session([self::SESSION_VERIFIED_ROOMS_KEY => $verifiedRooms]);
        }

        return ['verified' => true];
    }

    /**
     * Cancelar una sala de bingo (cambiar estado a CANCELLED).
     * Solo se puede cancelar si la sala está ACTIVE y tiene jugadores.
     *
     * @return bool True si la cancelación fue exitosa
     *
     * @throws BingoRoomException Si la sala no cumple las condiciones para cancelación
     */
    /**
     * Anula un sorteo ya iniciado que quedó trabado o corrupto: la sala pasa a
     * CANCELLED y se reembolsan todos los lotes, igual que una cancelación.
     * Solo sin premios registrados (si los hay, se resuelven uno a uno en
     * "Premios por resolver"). Si el sorteo sigue corriendo, el bucle de
     * BingoDrawService ve la sala CANCELLED antes de la próxima ficha y se
     * detiene, y claimCardWin() no registra ganadores en una sala cancelada.
     * Lo decide el controller: solo superadmin.
     */
    public function voidStartedDraw(BingoRoom $room, string $reason) : bool
    {
        DB::transaction(function() use ($room) {
            $locked = BingoRoom::where('id', $room->id)
                ->with(['status', 'config', 'rounds'])
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status?->code !== 'IN_PROGRESS' && ! $this->guard->hasStartedDraw($locked)) {
                throw BingoRoomException::voidDrawNotStarted();
            }
            if (in_array($locked->status?->code, ['FINISHED', 'CANCELLED', 'DELETED'], true)) {
                throw BingoRoomException::voidDrawNotStarted();
            }

            if (\App\Domains\Games\Bingo\Models\Card\CardPrize\BingoCardPrize::where('room_id', (string) $locked->id)->exists()) {
                throw BingoRoomException::voidDrawHasPrizes();
            }

            $this->bingoRooms->changeGameStatus((string) $locked->id, 'CANCELLED');
        });

        $room->refresh();
        $this->broadcastLobbyStatusChange($room, false, true);

        $this->auditLogger->log(
            $room,
            BingoRoomAuditLogger::EVENT_CANCELLED,
            'superadmin',
            'Sorteo anulado: ' . $reason,
            ['cancelled_by' => Auth::id(), 'reason' => $reason, 'voided_started_draw' => true],
        );
        $this->auditLogger->log(
            $room,
            BingoRoomAuditLogger::EVENT_REFUND_INITIATED,
            'system',
            'Reembolso de cartones iniciado (sorteo anulado)',
            [],
        );

        $this->refundCardLotsForRoom($room);

        return true;
    }

    protected function createBaseRoom(int $userId, BingoRoomCreateDTO $dto, int $statusId) : BingoRoom
    {
        return $this->writer->createBaseRoom($userId, $dto, $statusId);
    }

    protected function syncCardPrices(string $roomId, array $allowedCurrencies, float $defaultCardPrice, ?array $cardPriceByCurrency, string $creatorUserId) : void
    {
        $this->writer->syncCardPrices($roomId, $allowedCurrencies, $defaultCardPrice, $cardPriceByCurrency, $creatorUserId);
    }

    protected function syncRounds(string $roomId, string $roomConfigId, array $roundsConfig) : void
    {
        $this->writer->syncRounds($roomId, $roomConfigId, $roundsConfig);
    }

    /**
     * Emite el evento BingoLobbyRoomChanged (canal bingo.lobby) según la
     * transición de disponibilidad de la sala, para que la vista
     * /bingo/game-rooms la agregue, actualice o quite en tiempo real.
     *
     * @param BingoRoom $room      Sala (se recarga fresca con sus relaciones públicas)
     * @param bool      $isActive  Si la sala queda ACTIVE tras el cambio
     * @param bool      $wasActive Si la sala estaba ACTIVE antes del cambio
     */
    private function broadcastLobbyStatusChange(BingoRoom $room, bool $isActive, bool $wasActive) : void
    {
        $action = match (true) {
            $isActive && ! $wasActive => BingoLobbyRoomChanged::ACTION_ACTIVATED,
            ! $isActive && $wasActive => BingoLobbyRoomChanged::ACTION_DEACTIVATED,
            $isActive => BingoLobbyRoomChanged::ACTION_UPDATED,
            default => null,
        };

        if ($action === null) {
            return;
        }

        $freshRoom = $room->fresh(['config.roomType', 'config.connectionType', 'status']);
        if (! $freshRoom) {
            return;
        }

        // Notifica a los clientes en /bingo/game-rooms (lobby global)
        broadcast(new BingoLobbyRoomChanged($freshRoom, $action));

        // Notifica también a los clientes en el lobby individual de la sala
        // (bingo.room.{id}) para que actualicen el status_code en tiempo real.
        broadcast(new BingoRoomUpdated(
            roomId: (string) $freshRoom->hashed_id,
            prizePool: (float) $freshRoom->prize_pool,
            totalPlayers: (int) $freshRoom->total_players,
            cardPriceUsd: (float) ($freshRoom->config?->card_price_usd ?? 0),
            totalCards: (int) $freshRoom->total_cards,
            statusCode: $freshRoom->status?->code,
            numericRoomId: (string) $freshRoom->id,
        ));
    }

    private function createRefundFailure(BingoCardLot $lot, BingoRoom $room, float $amount, string $reason) : void
    {
        BingoLotRefundFailure::create([
            'room_id' => $room->id,
            'lot_id' => $lot->id,
            'user_id' => $lot->user_id,
            'currency_id' => $lot->currency_id,
            'amount' => $amount,
            'error_message' => $reason,
            'status' => 'PENDING',
        ]);
    }

    /**
     * Reembolsa los cartones comprados en una sala cancelada.
     * Itera todos los BingoCardLots activos, localiza la wallet del comprador
     * en la moneda correspondiente y acredita el sale_amount.
     */
    private function refundCardLotsForRoom(BingoRoom $room) : void
    {
        // chunkById evita cargar todos los IDs en memoria de una vez (salas con miles de lotes)
        // y no mantiene el PDO abierto — seguro despachar jobs dentro del callback.
        BingoCardLot::where('room_id', $room->id)
            ->where('status', 'ACTIVE')
            ->chunkById(200, function($lots) use ($room) {
                foreach ($lots as $lot) {
                    BingoCardLotRefundJob::dispatch((string) $lot->id, (string) $room->id)
                        ->onQueue('bingo-refunds');
                }
            });
    }
}

<?php

namespace App\Domains\Games\Bingo\Services\Room;

use App\Domains\Games\Bingo\DTOs\Room\BingoRoomCreateDTO;
use App\Domains\Games\Bingo\DTOs\Room\BingoRoomUpdateDTO;
use App\Domains\Games\Bingo\Exceptions\Room\BingoRoomException;
use App\Domains\Games\Bingo\Models\Card\BingoCardLot;
use App\Domains\Games\Bingo\Models\Creator\BingoCreator;
use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Domains\Games\Bingo\Models\Room\BingoRoomConfig;
use App\Domains\Games\Bingo\Models\Round\BingoRound;
use App\Domains\Games\Bingo\Models\Round\BingoRoundPrize;
use App\Domains\Games\Bingo\Services\Room\Metrics\BingoRoomMetricsSynchronizer;
use App\Models\Games\Common\PrizePool\PrizePoolType;
use App\Models\Games\Common\Utils\GameConfig;
use App\Models\Games\Common\Utils\GameStatus;
use App\Services\ExchangeRate\ExchangeRateDomainService;
use App\Services\Utils\Snowflake\SnowflakeBatchService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Escritura de una sala: crea o actualiza sala, configuración, precios por moneda y rondas dentro de la transacción,
 * con las reglas de edición y la auditoría. Extraído de BingoRoomCrudService, que conserva el ciclo de vida
 * (activar, cancelar, copiar, programar, eliminar) y el acceso.
 */
final class BingoRoomWriter
{
    public function __construct(
        private readonly \App\Domains\Games\Bingo\Contracts\Room\BingoRoomRepositoryInterface $bingoRooms,
        private readonly \App\Domains\Games\Bingo\Contracts\Card\CardPrice\BingoCardPriceRepositoryInterface $bingoCardPrices,
        private readonly ExchangeRateDomainService $exchangeRateService,
        private readonly SnowflakeBatchService $snowflakeService,
        private readonly BingoRoomAuditRecorder $audit,
        private readonly BingoRoomEditGuard $guard,
    ) {
    }

    /**
     * Construye el array de datos para la configuración de la sala
     *
     * @param BingoRoomCreateDTO|BingoRoomUpdateDTO $dto           DTO con los datos de entrada
     * @param int                                   $userId        ID del usuario para asignar como creador en caso de creación
     * @param float                                 $rkeCommission Comisión de RKE resuelta desde configuración
     * @param int                                   $unixDate      Fecha y hora del juego en formato timestamp
     * @param int                                   $roomId        ID de la sala de bingo (necesario para creación)
     * @param bool                                  $isCreate      Indica si es operación de creación o actualización
     *
     * @return array Array de datos para crear o actualizar BingoRoomConfig
     */
    public function buildConfigData($dto, int $userId, float $rkeCommission, ?int $unixDate, int $roomId, bool $isCreate) : array
    {
        $base = [
            'room_type_id' => $dto->roomType,
            'connection_type_id' => $dto->connectionType,
            'game_mode_id' => $dto->gameMode,
            'game_variant' => $dto->gameVariant ?? 'BINGO_75',
            // AUTO = el servidor canta al ritmo de time_chip; HOST = canta el presentador.
            'draw_pacing' => $dto->drawPacing ?? 'AUTO',
            // Solo enlaces reconocidos (YouTube/Twitch/Vimeo), en forma canónica.
            'live_stream_url' => \App\Domains\Games\Bingo\ValueObjects\BingoLiveStream::canonical($dto->liveStreamUrl),
            'date' => $dto->date,
            'time' => $dto->time,
            'unix_date' => $unixDate,
            'allowed_currencies' => $dto->allowedCurrencies,
            'rooms_per_currency_split' => $dto->isSplitRoom ?? false,
            'rke_commission' => $rkeCommission,
            'room_commission' => $dto->roomCommission,
            'use_base_usd' => $dto->useBaseUsd ?? false,
            'card_price_usd' => $dto->cardPriceUsd ?? null,
            'usd_exchange_round_step' => $dto->usdExchangeRoundStep ?? null,
            'prize_pool_type_id' => $dto->prizePoolType,
            'amount_added_prize_pool' => $dto->amountAddedPrizePool ?? null,
            'time_chip' => $dto->timeChip,
            // null = pausa global entre rondas (config bingo.round_pause_seconds).
            'round_pause_seconds' => $dto->roundPauseSeconds,
            'rounds' => $dto->rounds,
            'rounds_pct' => $dto->roundsPct ?? null,
            'use_serials' => $dto->useSerials ?? false,
            'serials_pct' => $dto->serialsPct ?? null,
            'num_serials' => $dto->numSerials ?? null,
            'jackpot_pct' => $dto->jackpotPct ?? null,
            'jackpot_type_id' => $dto->jackpotType ?? null,
            'allow_custom_card' => $dto->allowCustomCard ?? false,
            'allow_network_sales' => $dto->allowNetworkSales ?? true,
            'custom_card_price_pct' => $dto->customCardPricePct ?? null,
            'custom_card_mode' => $dto->customCardMode ?? null,
            'custom_card_every_x' => $dto->customCardEveryX ?? null,
            'move_free_space_mode' => $dto->moveFreeSpaceMode ?? null,
            'move_free_space_price_pct' => $dto->moveFreeSpacePricePct ?? null,
            'allow_special_card' => $dto->allowSpecialCard ?? false,
            'max_special_cards' => $dto->maxSpecialCards ?? null,
            'access_code' => $dto->accessCode ?? null,
            'host_user_id' => $dto->hostUserId ?? null,
        ];

        // room_password: solo se toca si el DTO trae un valor nuevo — en update,
        // null significa "no cambiar la contraseña existente" (el frontend nunca
        // recibe/reenvía el hash guardado, así que no hay forma de "confirmar" el
        // valor actual salvo omitiéndolo).
        if ($dto->roomPassword !== null) {
            $base['room_password'] = Hash::make($dto->roomPassword);
        }

        // start_mode: editable tanto en creación como en actualización — el anfitrión
        // puede alternar entre sala programada y sala manual mientras no tenga jugadores
        // (la UI bloquea la edición de salas con jugadores registrados). En creación el
        // DTO siempre trae un valor por defecto ('SCHEDULED'); en actualización puede
        // venir null si el formulario no lo envía, en cuyo caso se conserva el actual.
        if ($dto->startMode !== null) {
            $base['start_mode'] = $dto->startMode;
        }

        // min_cards_to_start: condición opcional para permitir el inicio del sorteo
        // (autónomo o manual). null = sin condición. Editable en creación y actualización.
        $base['min_cards_to_start'] = $dto->minCardsToStart;

        // max_players: cupo opcional de jugadores, aplicado por BingoRoomCapacityGuard
        // en BingoCardGenerationService al comprar cartones. null = sin límite.
        $base['max_players'] = $dto->maxPlayers;

        // max_cards_to_start: máximo de cartones permitido (informativo, no bloquea
        // compra — no existe guard de capacidad de cartones análogo a
        // BingoRoomCapacityGuard). min_players: condición opcional de jugadores
        // mínimos, análoga a min_cards_to_start, para permitir el inicio del sorteo.
        $base['max_cards_to_start'] = $dto->maxCardsToStart;
        $base['min_players'] = $dto->minPlayers;

        // En update, omitir allowed_currencies si no vino en el request (null = no modificar)
        if ($dto->allowedCurrencies === null && ! $isCreate) {
            unset($base['allowed_currencies']);
        }

        if ($isCreate) {
            $base['room_id'] = $roomId;
            $base['is_scheduled'] = 'N';
            $base['creator_user_id'] = $userId;
            $base['in_live'] = 'N';
            $base['from_house'] = $this->resolveFromHouse($userId);
        }

        return $base;
    }

    /**
     * Crear sala base para create
     * - Crea registro en BingoRoom con estado ACTIVE y prize_pool 0
     * - Crea registro en BingoCreator para asociar creador con sala
     * - Genera uuid_code único para la sala
     * - NO crea configuración ni precios de cartones, eso se maneja en saveRoom después de crear la sala base
     *
     * @param int                $userId   ID del usuario creador
     * @param BingoRoomCreateDTO $dto      DTO con datos de creación
     * @param int                $statusId Id del estado de la sala
     *
     * @return BingoRoom La sala creada con ID y UUID generado
     *
     * @throws BingoRoomException Si ocurre un error durante la creación de la sala base
     */
    public function createBaseRoom(int $userId, BingoRoomCreateDTO $dto, int $statusId) : BingoRoom
    {
        $room = null;
        $maxAttempts = 5;

        for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
            try {
                $uuidCode = strtoupper(Str::uuid()->toString());
                $room = BingoRoom::create([
                    'status_id' => $statusId,
                    'creator_user_id' => $userId,
                    'paid_prizes' => 'N',
                    'prize_pool' => 0,
                    'uuid_code' => $uuidCode,
                ]);

                break;
            } catch (\Illuminate\Database\QueryException $e) {
                // SQLSTATE 23000 = unique violation (MySQL); 23505 = unique violation (PostgreSQL)
                $sqlState = (string) ($e->errorInfo[0] ?? '');
                $isUnique = str_starts_with($sqlState, '23');
                if (! $isUnique || $attempt === $maxAttempts - 1) {
                    throw $e;
                }
            }
        }

        if ($room === null) {
            throw BingoRoomException::creationFailed();
        }

        BingoCreator::create([
            'room_id' => $room->id,
            'user_id' => $userId,
            'creator_commission' => $dto->roomCommission,
            'status' => 'ACTIVE',
        ]);

        return $room;
    }

    /**
     * Resuelve la timezone del creador a partir de su time_zone_id.
     * Si no tiene timezone asignada, retorna UTC como fallback.
     *
     * @param int $userId ID del usuario creador
     *
     * @return string Nombre de la timezone (ej: "America/Caracas")
     */
    public function resolveCreatorTimezone(int $userId) : string
    {
        $tzName = \App\Models\User::where('users.id', $userId)
            ->join('time_zones', 'users.time_zone_id', '=', 'time_zones.id')
            ->value('time_zones.name');

        return $tzName ?? 'UTC';
    }

    /**
     * Determina si la sala es "propia de la app" según el rol del creador.
     * admin / superadmin → 'Y'
     * commerce / customer / otros → 'N'
     */
    public function resolveFromHouse(int $userId) : string
    {
        return $this->audit->isUserAdmin($userId) ? 'Y' : 'N';
    }

    /**
     * Resuelve configuración del juego y prize pool
     * - Obtiene comisión de RKE desde configuración general del juego
     * - Valida tipo de prize pool y calcula prize pool inicial según tipo (acumulativo o no acumulativo)
     *
     * @param string|int $prizePoolTypeId      ID o valor del tipo de prize pool
     * @param float|null $amountAddedPrizePool Monto a agregar al prize pool (solo para no acumulativos)
     *
     * @return array ['rkeCommission' => float, 'prizePool' => float]
     *
     * @throws BingoRoomException Si el tipo de prize pool no es válido
     */
    public function resolveGameConfig(string|int $prizePoolTypeId, ?float $amountAddedPrizePool) : array
    {
        $config = GameConfig::whereHas('game', fn ($q) => $q->where('name', 'BINGO'))->pluck('value', 'param');
        $rkeCommission = $config['COMMISSION'] ?? 5;

        $type = PrizePoolType::find($prizePoolTypeId);
        if (! $type) {
            throw BingoRoomException::invalidPrizePoolType();
        }

        // Antes leía `$type->is_accumulative`, una columna que no existe (siempre
        // null) — así toda sala, incluso acumulativa, arrancaba con el monto extra.
        $prizePool = ! $type->isAccumulative() ? ($amountAddedPrizePool ?? 0) : 0;

        return compact('rkeCommission', 'prizePool');
    }

    /**
     * Variante interna de saveRoom() que devuelve el payload de broadcast
     * en lugar de emitirlo — permite que saveRoomOrSplit() controle cuándo
     * se emiten los eventos respecto al outer DB::transaction.
     */
    public function saveRoomReturningBroadcast(BingoRoomCreateDTO $dto) : ?array
    {
        $payload = $this->saveRoomTransact($dto);

        return [
            'room' => $payload['room'],
            'statusCode' => $payload['statusCode'],
            'wasActive' => $payload['wasActive'],
            'freshRoom' => $payload['freshRoom'],
        ];
    }

    /**
     * Ejecuta la transacción de saveRoom y devuelve el payload de broadcast.
     * Separado de saveRoom() para que saveRoomOrSplit() pueda controlar
     * cuándo se emiten los eventos (después del outer commit).
     */
    public function saveRoomTransact(BingoRoom|BingoRoomCreateDTO $roomOrDto, ?BingoRoomUpdateDTO $updateDto = null) : array
    {
        return DB::transaction(function() use ($roomOrDto, $updateDto) {
            $userId = Auth::id();
            $isCreate = $roomOrDto instanceof BingoRoomCreateDTO;
            $dto = $isCreate ? $roomOrDto : $updateDto;

            $room = $isCreate ? null : $this->lockEditableRoom($roomOrDto);

            // Con jugadores registrados se bloquea, del lado del servidor, el cambio de
            // estado (status_id) — la sala se activa/desactiva desde el botón dedicado
            // "Alternar Estado" (que sí valida jugadores), no desde el formulario de edición.
            $lockedByPlayers = ! $isCreate && app(BingoRoomMetricsSynchronizer::class)->countPlayers($room) > 0;

            // En cualquier update, no permitir quitar de "monedas permitidas" una moneda
            // que ya tenga cartones vendidos (ventas reales) — evita dejar huérfanas
            // compras existentes sin precio de cartón asociado tras syncCardPrices().
            if (! $isCreate && $dto->allowedCurrencies !== null) {
                $this->guard->guardAgainstRemovingSoldCurrencies($room->id, $dto->allowedCurrencies);
            }

            // Una sola query cacheada para todos los status IDs necesarios
            $statusMap = GameStatus::codesMap(['ACTIVE', 'INACTIVE', 'IN_PROGRESS', 'FINISHED', 'CANCELLED']);
            $statusCode = $lockedByPlayers ? ($room->status?->code ?? 'INACTIVE') : ($dto->activateRoom ? 'ACTIVE' : 'INACTIVE');
            $statusId = $statusMap[$statusCode] ?? null;
            $activeStatusId = $statusMap['ACTIVE'] ?? null;

            // Sala base (crear o usar existente)
            $room = $isCreate ? $this->createBaseRoom($userId, $dto, $statusId) : $room;

            // Resolver configuración y prize pool
            ['rkeCommission' => $rkeCommission, 'prizePool' => $prizePool] = $this->resolveGameConfig($dto->prizePoolType, $dto->amountAddedPrizePool);

            $previousStartMode = $room->loadMissing('config')->config?->start_mode ?? 'SCHEDULED';
            $startMode = $dto->startMode ?? $previousStartMode;
            $unixDate = $this->resolveUnixDate($dto, $startMode, $userId);

            $wasActive = ! $isCreate && (string) $room->status_id === (string) $activeStatusId;

            // prize_pool = monto inicial + aportes de cada venta (RoomMetricsService).
            // Antes se reescribía con el monto inicial en todo guardado, borrando lo
            // acumulado por las ventas de una sala ACTIVE (el chequeo de "estado
            // terminal" que había acá nunca aplicaba: esos estados ya no son
            // editables, ver roomNotEditableStatus() arriba).
            // - Sin ventas: se re-siembra con el monto inicial (no hay nada que perder).
            // - Con ventas: no se toca, y no se permite cambiar lo que el jugador
            //   compró (bote, rondas, seriales, variante, precio — ver guardSalesLockedFields).
            $hasSales = ! $isCreate && BingoCardLot::query()->where('room_id', $room->id)->where('status', 'ACTIVE')->exists();
            if ($hasSales) {
                $this->guard->guardSalesLockedFields($room, $dto);
            }
            $dataToUpdate = $hasSales ? [] : ['prize_pool' => $prizePool];

            // Solo si hubo cambio del estado de la sala
            if ($room->status_id != $statusId) {
                $dataToUpdate['status_id'] = $statusId;
            }

            // Auditoría de cambios: foto de la configuración (y del bote) antes de guardar.
            $configBefore = $isCreate ? null : $this->audit->configSnapshot($room, $room->config);

            // Actualizar sala
            $this->bingoRooms->update($room->id, $dataToUpdate);

            // Verificar que la sala se actualizó
            $room->refresh();

            $configData = $this->buildConfigData($dto, $userId, $rkeCommission, $unixDate, $room->id, $isCreate);

            // Configuración (create/update)
            $config = BingoRoomConfig::updateOrCreate(
                ['room_id' => $room->id],
                $configData,
            );

            $this->auditConfigChange($room, $config, $configBefore, $hasSales);

            // Sala privada activa sin código o contraseña: nadie podría entrar
            // (revierte toda la transacción).
            if ($statusCode === 'ACTIVE') {
                app(BingoPrivateRoomAccess::class)->assertHasCredentials($room->setRelation('config', $config->load('roomType')));
            }

            $this->auditStartMode($room, $isCreate, $configData, $startMode, $previousStartMode);

            // Actualizar comisión del creador y estado si es update
            if (! $isCreate) {
                BingoCreator::where('room_id', $room->id)
                    ->where('user_id', $room->creator_user_id)
                    ->update(['creator_commission' => $dto->roomCommission]);
            }

            // Solo sincronizar precios si la clave vino en el request
            if ($dto->allowedCurrencies !== null) {
                $this->syncCardPrices(
                    $room->id,
                    $dto->allowedCurrencies,
                    $dto->cardPriceUsd ?? 0,
                    $dto->cardPriceByCurrency ?? [],
                    $userId,
                );
            }

            // En updates parciales, roundsConfig=null significa "no modificar rondas".
            if ($isCreate || $dto->roundsConfig !== null) {
                $this->syncRounds($room->id, $config->id, $dto->roundsConfig ?? []);
            }

            return [
                'room' => $room,
                'statusCode' => $statusCode,
                'wasActive' => $wasActive,
                'freshRoom' => $room->fresh(['config']),
            ];
        });
    }

    /**
     * Construye un nuevo DTO a partir de `$dto`, limitando `allowedCurrencies`,
     * `cardPriceByCurrency` y `prizeValueByCurrency` (rondas FIXED) a una sola moneda.
     */
    public function sliceDtoForCurrency(BingoRoomCreateDTO $dto, string $currencyId) : BingoRoomCreateDTO
    {
        $cardPriceByCurrency = isset($dto->cardPriceByCurrency[$currencyId])
            ? [$currencyId => $dto->cardPriceByCurrency[$currencyId]]
            : [];

        $roundsConfig = array_map(function($round) use ($currencyId) {
            if (($round['prizeType'] ?? null) === 'fixed' && isset($round['prizeValueByCurrency'][$currencyId])) {
                $round['prizeValueByCurrency'] = [$currencyId => $round['prizeValueByCurrency'][$currencyId]];
            }

            return $round;
        }, $dto->roundsConfig ?? []);

        return BingoRoomCreateDTO::fromArray([
            'date' => $dto->date,
            'time' => $dto->time,
            'startMode' => $dto->startMode,
            'roomType' => $dto->roomType,
            'connectionType' => $dto->connectionType,
            'gameMode' => $dto->gameMode,
            'gameVariant' => $dto->gameVariant,
            'drawPacing' => $dto->drawPacing ?? 'AUTO',
            'liveStreamUrl' => $dto->liveStreamUrl,
            'prizePoolType' => $dto->prizePoolType,
            'allowedCurrencies' => [$currencyId],
            'amountAddedPrizePool' => $dto->amountAddedPrizePool,
            'roomCommn' => $dto->roomCommission,
            'jackpotPct' => $dto->jackpotPct,
            'jackpotType' => $dto->jackpotType,
            'timeChip' => $dto->timeChip,
            'roundPauseSeconds' => $dto->roundPauseSeconds,
            'rounds' => $dto->rounds,
            'roundsPct' => $dto->roundsPct,
            'useSerials' => $dto->useSerials,
            'serialsPct' => $dto->serialsPct,
            'numSerials' => $dto->numSerials,
            'roundsConfig' => $roundsConfig,
            'useBaseUsd' => $dto->useBaseUsd,
            'cardPriceUsd' => $dto->cardPriceUsd,
            'usdExchangeRoundStep' => $dto->usdExchangeRoundStep,
            'cardPriceByCurrency' => $cardPriceByCurrency,
            'activateRoom' => $dto->activateRoom,
            'roomsPerCurrency' => false,
            'isSplitRoom' => true,
            'allowCustomCard' => $dto->allowCustomCard,
            'allowNetworkSales' => $dto->allowNetworkSales,
            'allowSpecialCard' => $dto->allowSpecialCard,
            'customCardPricePct' => $dto->customCardPricePct,
            'customCardMode' => $dto->customCardMode,
            'customCardEveryX' => $dto->customCardEveryX,
            'moveFreeSpaceMode' => $dto->moveFreeSpaceMode,
            'moveFreeSpacePricePct' => $dto->moveFreeSpacePricePct,
            'maxSpecialCards' => $dto->maxSpecialCards,
            'minCardsToStart' => $dto->minCardsToStart,
            'maxCardsToStart' => $dto->maxCardsToStart,
            'maxPlayers' => $dto->maxPlayers,
            'minPlayers' => $dto->minPlayers,
            'accessCode' => $dto->accessCode,
            'roomPassword' => $dto->roomPassword,
            'hostUserId' => $dto->hostUserId,
        ]);
    }

    /**
     * Sincroniza los precios de cartones por monedas usando upsert
     * - Inserta o actualiza precios según monedas permitidas
     * - Elimina precios de monedas que ya no están permitidas
     * - Si no hay monedas permitidas, elimina todos los precios asociados a la sala
     * - Si el precio de una moneda es 0 o negativo, obtiene el precio desde el servicio de tipo de cambio
     *
     * @param int   $roomId              ID de la sala de bingo
     * @param array $allowedCurrencies   Array de IDs de monedas permitidas
     * @param array $cardPriceByCurrency Array asociativo [currency_id => card_price]
     * @param int   $userId              ID del usuario para obtener tipo de cambio si el precio es 0 o negativo
     * @param float $defaultPrice        Precio por defecto si no se proporciona un precio específico para una moneda
     */
    public function syncCardPrices(string $roomId, array $allowedCurrencies, float $defaultCardPrice, ?array $cardPriceByCurrency, string $creatorUserId) : void
    {
        if (empty($allowedCurrencies)) {
            // Si no hay monedas permitidas, eliminar todos los precios de la sala
            $this->bingoCardPrices->query()
                ->where('room_id', $roomId)
                ->delete();

            return;
        }

        // Generar IDs Snowflake en lote
        $ids = $this->snowflakeService->batch(count($allowedCurrencies));

        $pricesData = [];
        foreach ($allowedCurrencies as $index => $currencyId) {
            $cardPrice = $cardPriceByCurrency[$currencyId] ?? $defaultCardPrice ?? 0;

            // Si el precio es <= 0, obtener precio por exchange rate
            if ($cardPrice <= 0) {
                $cardPrice = $this->exchangeRateService->getExchangeRateByCurrency($currencyId, $creatorUserId);
            }

            $pricesData[] = [
                'id' => $ids[$index],               // ID único generado
                'room_id' => $roomId,
                'creator_user_id' => $creatorUserId,
                'currency_id' => $currencyId,
                'card_price' => $cardPrice,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        // Upsert masivo: crea o actualiza según room_id + currency_id
        $this->bingoCardPrices->query()->upsert(
            $pricesData,
            ['room_id', 'currency_id'],          // unique keys
            ['card_price', 'updated_at'],         // campos a actualizar si ya existe
        );

        // Eliminar monedas que ya no están permitidas
        $this->bingoCardPrices->query()
            ->where('room_id', $roomId)
            ->whereNotIn('currency_id', $allowedCurrencies)
            ->delete();
    }

    /**
     * Sincroniza las rondas de una sala en bingo_rounds.
     * Elimina las rondas previas y recrea según el roundsConfig del DTO.
     *
     * Mapeo prize_type (frontend → DB):
     *   percentage → PCT
     *   fixed      → FIXED
     *   prize      → OTHER
     *
     * @param array $roundsConfig [{prizeType, bingoPattern, prizeValue}]
     */
    public function syncRounds(string $roomId, string $roomConfigId, array $roundsConfig) : void
    {
        if (empty($roundsConfig)) {
            // Sin config de rondas: eliminar las existentes y salir
            BingoRound::where('room_id', $roomId)->delete();

            return;
        }

        // Eliminar rondas previas antes de recrear (y sus premios en cascada)
        BingoRound::where('room_id', $roomId)->delete();

        $prizeTypeMap = [
            'percentage' => 'PCT',
            'fixed' => 'FIXED',
            'prize' => 'OTHER',
        ];

        $ids = $this->snowflakeService->batch(count($roundsConfig));

        $rows = [];
        $prizeRows = []; // [round_id => [ [...entry], ... ]]

        foreach ($roundsConfig as $index => $config) {
            $prizeType = $prizeTypeMap[$config['prizeType'] ?? 'percentage'] ?? 'PCT';
            $roundId = $ids[$index];

            $rows[] = [
                'id' => $roundId,
                'room_id' => $roomId,
                'room_config_id' => $roomConfigId,
                'round' => $index + 1,
                'bingo_pattern_id' => $config['bingoPattern'] ?? null,
                'prize_type' => $prizeType,
                'status' => 'ACTIVE',
                'created_at' => now(),
                'updated_at' => now(),
            ];

            // PCT — porcentaje sin moneda
            if ($prizeType === 'PCT' && isset($config['prizeValue'])) {
                $prizeRows[$roundId][] = [
                    'currency_id' => null,
                    'prize_id' => null,
                    'prize_value' => (float) $config['prizeValue'],
                    'prize_description' => '',
                ];
            }

            // FIXED — un registro por moneda
            if ($prizeType === 'FIXED' && ! empty($config['prizeValueByCurrency'])) {
                foreach ($config['prizeValueByCurrency'] as $currencyId => $value) {
                    if ($value === null || $value === '' || (float) $value <= 0) {
                        continue;
                    }
                    $prizeRows[$roundId][] = [
                        'currency_id' => $currencyId,
                        'prize_id' => null,
                        'prize_value' => (float) $value,
                        'prize_description' => '',
                    ];
                }
            }

            // OTHER — premio físico, sin moneda ni valor numérico
            if ($prizeType === 'OTHER' && ! empty($config['prizeId'])) {
                $prizeRows[$roundId][] = [
                    'currency_id' => null,
                    'prize_id' => $config['prizeId'],
                    'prize_value' => null,
                    'prize_description' => $config['prizeName'] ?? '',
                ];
            }
        }

        BingoRound::insert($rows);

        // Insertar todos los premios en bingo_round_prizes
        if (! empty($prizeRows)) {
            $totalPrizes = array_sum(array_map('count', $prizeRows));
            $prizeIds = $this->snowflakeService->batch($totalPrizes);
            $prizeIdIndex = 0;
            $insertRows = [];

            foreach ($prizeRows as $roundId => $entries) {
                foreach ($entries as $entry) {
                    $insertRows[] = array_merge([
                        'id' => $prizeIds[$prizeIdIndex++],
                        'bingo_round_id' => $roundId,
                        'room_id' => $roomId,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ], $entry);
                }
            }

            BingoRoundPrize::insert($insertRows);
        }
    }

    /** Audita qué campos de la configuración cambiaron (solo en ediciones). */
    private function auditConfigChange(BingoRoom $room, BingoRoomConfig $config, ?array $configBefore, bool $hasSales) : void
    {
        if ($configBefore === null) {
            return;
        }

        $changes = $this->audit->diffSnapshots($configBefore, $this->audit->configSnapshot($room->fresh(), $config->fresh()));
        if ($changes !== []) {
            $this->audit->recordAudit(
                $room,
                BingoRoomAuditLogger::EVENT_CONFIG_CHANGED,
                'Configuración de la sala modificada: ' . implode(', ', array_keys($changes)),
                ['changes' => $changes, 'had_sales' => $hasSales],
            );
        }
    }

    /** Audita la creación de salas sin horario y el cambio de modo de inicio (Programado <-> Manual). */
    private function auditStartMode(BingoRoom $room, bool $isCreate, array $configData, string $startMode, string $previousStartMode) : void
    {
        if ($isCreate && ($configData['start_mode'] ?? 'SCHEDULED') === 'MANUAL') {
            $this->audit->recordAudit(
                $room,
                BingoRoomAuditLogger::EVENT_CREATED_UNSCHEDULED,
                'Sala creada sin horario de inicio — requiere activación manual del anfitrión o un administrador.',
            );
        }

        if (! $isCreate && $startMode !== $previousStartMode) {
            $description = $startMode === 'MANUAL'
                ? 'La sala pasó de horario programado a inicio manual — ahora requiere activación manual del anfitrión o un administrador.'
                : 'La sala pasó de inicio manual a horario programado — su sorteo se iniciará automáticamente según la fecha y hora configuradas.';

            $this->audit->recordAudit(
                $room,
                BingoRoomAuditLogger::EVENT_START_MODE_CHANGED,
                $description,
                ['from' => $previousStartMode, 'to' => $startMode],
            );
        }
    }

    /**
     * Bloquea la fila de la sala (mutex compartido con el worker al iniciar el sorteo, toggle y delete) y verifica que
     * siga editable: el estado IN_PROGRESS se persiste al comenzar la primera ronda y desde ahí queda congelada.
     */
    private function lockEditableRoom(BingoRoom $roomOrDto) : BingoRoom
    {
        $room = BingoRoom::whereKey($roomOrDto->getKey())
            ->with('status')
            ->lockForUpdate()
            ->firstOrFail();

        if (! in_array($room->status?->code, ['ACTIVE', 'INACTIVE', 'OFFLINE'], true)) {
            throw BingoRoomException::roomNotEditableStatus();
        }

        // Defensa adicional ante datos históricos/inconsistentes: aun si por
        // algún fallo no se actualizó status_id, una ronda iniciada impide editar.
        if ($this->guard->hasStartedDraw($room)) {
            throw BingoRoomException::roomNotEditableStatus();
        }

        return $room;
    }

    /** Hora de inicio (timestamp) en la zona del creador; null si la sala no es programada. */
    private function resolveUnixDate(BingoRoomCreateDTO|BingoRoomUpdateDTO $dto, string $startMode, int|string|null $userId) : ?int
    {
        if ($startMode !== 'SCHEDULED' || ! $dto->date || ! $dto->time) {
            return null;
        }

        $normalizedTime = substr($dto->time, 0, 5);
        $creatorTz = $this->resolveCreatorTimezone($userId);

        return Carbon::createFromFormat('Y-m-d H:i', "{$dto->date} {$normalizedTime}", $creatorTz)->timestamp;
    }
}

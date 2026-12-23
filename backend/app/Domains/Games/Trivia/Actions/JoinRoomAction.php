<?php

declare(strict_types=1);

namespace App\Domains\Games\Trivia\Actions;

use App\Domains\Games\Trivia\Contracts\RoomServiceInterface;
use App\Domains\Games\Trivia\DTOs\RoomDTO;
use App\Domains\Games\Trivia\Enums\TriviaPowerUpType;
use App\Domains\Games\Trivia\Exceptions\Room\TriviaRoomException;
use App\Domains\Games\Trivia\Models\TriviaRoom;
use App\Domains\Wallet\Models\WalletMovement;
use App\Domains\Wallet\Services\WalletService;
use App\Models\ExchangeRate;
use App\Models\Games\Trivia\TriviaParticipant;
use App\Models\User;
use App\Services\Games\ResponsibleGamingService;
use App\Services\NotificationService;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Action: Unirse a Sala.
 *
 * Caso de uso para que un jugador se una a una sala existente.
 */
class JoinRoomAction
{
    public function __construct(
        private readonly RoomServiceInterface $roomService,
        private readonly WalletService $walletService,
        private readonly NotificationService $notificationService,
    ) {
    }

    /**
     * Ejecutar la acción.
     *
     * @param string      $roomId     ID o código de la sala
     * @param string      $playerId   ID del jugador
     * @param string      $nickname   Nombre del jugador
     * @param array       $playerData Datos adicionales del jugador
     * @param string|null $teamId     ID del equipo (para modos teams/duel)
     */
    public function execute(
        string $roomId,
        string $playerId,
        string $nickname,
        array $playerData = [],
        ?string $teamId = null,
    ) : array {
        // Un solo gasto a la vez por jugador (candado compartido con Bingo): sin él, inscribirse en dos salas a la
        // vez pasaba la comprobación del límite de gasto en paralelo y juntas lo superaban.
        return app(ResponsibleGamingService::class)->withSpendingLock(
            $playerId,
            fn () => $this->enroll($roomId, $playerId, $nickname, $playerData, $teamId),
            fn () => TriviaRoomException::joinInProgress(),
        );
    }

    /**
     * Buscar sala por código.
     */
    public function findRoomByCode(string $code) : RoomDTO
    {
        // Implementar búsqueda por código
        // Por ahora, asumimos que el código es suficiente para encontrar la sala
        throw new RuntimeException('Método no implementado - usar ID de sala directamente');
    }

    /**
     * Respuesta estándar cuando el jugador ya está inscrito — usada tanto en
     * el chequeo rápido inicial como cuando la re-verificación dentro del
     * lock detecta que otra request concurrente ya lo inscribió primero.
     */
    private function alreadyJoinedResponse(string $roomId, string $playerId, string $nickname) : array
    {
        $room = $this->roomService->getRoom($roomId);
        $players = $this->roomService->listPlayers($roomId);

        return [
            'player' => [
                'id' => $playerId,
                'name' => $nickname,
                'roomId' => $roomId,
            ],
            'room' => $room,
            'players' => $players,
            'already_joined' => true,
            'message' => 'Ya estás registrado en esta sala',
        ];
    }

    /**
     * Juego responsable: límites de gasto y autoexclusión del jugador (los mismos de Bingo). Se valida ANTES de
     * cobrar; el gasto del periodo suma Bingo y Trivia.
     */
    private function assertWithinGamingLimits(string $playerId, float $amount, string $currencyId) : void
    {
        $amountUsd = $this->toUsd($amount, $currencyId);
        $violation = app(ResponsibleGamingService::class)->violation($playerId, $amountUsd);

        if ($violation === null) {
            return;
        }

        throw $violation['type'] === 'self_excluded'
            ? TriviaRoomException::selfExcluded($violation['until'], $amountUsd)
            : TriviaRoomException::spendingLimitExceeded($violation['period'], $violation['limit'], $violation['spent'], $amountUsd);
    }

    /**
     * Descuenta la tarifa de entrada de la wallet del jugador.
     * Soporta fee_by_currency (multidivisa) y entry_fee/entry_currency_id (legado).
     * Si no hay tarifa configurada, no cobra nada y devuelve [0.0, null].
     *
     * @return array{0: float, 1: ?string} Monto y moneda REALMENTE cobrados
     *                                     — deben persistirse tal cual en trivia_participants.paid_amount/
     *                                     paid_currency_id (antes se persistía siempre $room->entry_fee,
     *                                     que no coincide con lo cobrado cuando la sala usa
     *                                     fee_by_currency o conversión, desincronizando el monto a
     *                                     reembolsar en caso de cancelación).
     */
    private function chargeEntryFee(string $roomId, string $playerId, ?string &$entryKey = null) : array
    {
        $room = TriviaRoom::find($roomId);

        if (! $room) {
            return [0.0, null];
        }

        // Si una petición anterior cobró en MySQL pero falló al persistir el
        // participante en PostgreSQL, recuperar el importe y moneda originales.
        // No recalcular una tarifa/tasa que pudo cambiar desde el primer intento.
        $idempotencyKey = $this->currentEntryKey((string) $room->id, $playerId);
        $existingMovement = $this->walletService->findTriviaEntryMovement($idempotencyKey);

        if ($existingMovement) {
            $entryKey = $idempotencyKey;

            if ((string) $existingMovement->user_id !== $playerId || ! $existingMovement->wallet) {
                throw new RuntimeException('El cobro existente de Trivia no coincide con el jugador.');
            }

            return [(float) $existingMovement->amount, (string) $existingMovement->wallet->currency_id];
        }

        // ── Resolver monedas disponibles ────────────────────────────────────
        $feeByCurrency = $room->fee_by_currency; // array|null (cast en modelo)

        // Construir mapa currencyId => amount
        $feeMap = [];
        if (! empty($feeByCurrency) && is_array($feeByCurrency)) {
            foreach ($feeByCurrency as $cid => $amount) {
                if ((float) $amount > 0) {
                    $feeMap[(string) $cid] = (float) $amount;
                }
            }
        } elseif ($room->entry_currency_id && (float) ($room->entry_fee ?? 0) > 0) {
            $feeMap[(string) $room->entry_currency_id] = (float) $room->entry_fee;
        }

        if (empty($feeMap)) {
            // Sala sin moneda específica configurada: si tiene un costo base
            // (entry_fee / entry_fee_usd), se cobra aplicando conversión de
            // tasa de cambio sobre la wallet activa del jugador, igual que Bingo.
            $baseFee = (float) ($room->entry_fee_usd ?: $room->entry_fee ?? 0);

            if ($baseFee > 0) {
                return $this->chargeEntryFeeWithConversion($room, $playerId, $baseFee, $idempotencyKey, $entryKey);
            }

            return [0.0, null];
        }

        // ── Buscar la primera wallet del usuario que coincida con una moneda aceptada
        $user = User::findOrFail($playerId);
        $wallets = $user->wallets()
            ->whereIn('currency_id', array_keys($feeMap))
            ->where('status', 'ACTIVE')
            ->with('currency')
            ->get()
            ->keyBy(fn ($w) => (string) $w->currency_id);

        $chargeWallet = null;
        $chargeAmount = 0.0;
        $chargeCurrencyId = null;

        foreach ($feeMap as $cid => $amount) {
            if (isset($wallets[$cid])) {
                $chargeWallet = $wallets[$cid];
                $chargeAmount = $amount;
                // PHP convierte las claves numéricas de $feeMap (ids snowflake) a
                // int: sin el cast, registerParticipantInDatabase(?string) lanzaba
                // TypeError (strict_types) y nadie podía entrar a una sala paga.
                $chargeCurrencyId = (string) $cid;

                break;
            }
        }

        if (! $chargeWallet) {
            $symbols = collect($feeMap)->keys()
                ->map(fn ($cid) => DB::table('currencies')->where('id', $cid)->value('symbol') ?? $cid)
                ->implode(', ');

            throw TriviaRoomException::noWalletForRequiredCurrency($symbols);
        }

        $this->assertWithinGamingLimits($playerId, $chargeAmount, (string) $chargeCurrencyId);

        $this->walletService->recordTriviaEntry(
            wallet: $chargeWallet,
            amount: $chargeAmount,
            description: "Entrada sala Trivia: {$room->title} ({$room->code})",
            roomId: (string) $room->id,
            roomName: $room->title,
            idempotencyKey: $idempotencyKey,
        );
        $entryKey = $idempotencyKey;

        return [$chargeAmount, $chargeCurrencyId];
    }

    /**
     * Cobra la entrada cuando la sala no define una moneda específica:
     * convierte el costo base (USD) a la moneda de la wallet activa del
     * jugador usando la tasa de cambio global, igual que en Bingo.
     *
     * @return array{0: float, 1: ?string} monto y moneda realmente cobrados
     */
    private function chargeEntryFeeWithConversion(TriviaRoom $room, string $playerId, float $baseFeeUsd, string $idempotencyKey, ?string &$entryKey) : array
    {
        $user = User::findOrFail($playerId);
        $wallet = $user->wallets()
            ->where('status', 'ACTIVE')
            ->with('currency')
            ->orderByDesc('balance')
            ->first();

        if (! $wallet) {
            throw TriviaRoomException::noActiveWallet();
        }

        $exchangeRate = $this->getPlayerExchangeRate((string) $wallet->currency_id);
        $chargeAmount = round($baseFeeUsd * $exchangeRate, 2);

        $this->assertWithinGamingLimits($playerId, $chargeAmount, (string) $wallet->currency_id);

        $this->walletService->recordTriviaEntry(
            wallet: $wallet,
            amount: $chargeAmount,
            description: "Entrada sala Trivia: {$room->title} ({$room->code})",
            roomId: (string) $room->id,
            roomName: $room->title,
            idempotencyKey: $idempotencyKey,
        );
        $entryKey = $idempotencyKey;

        return [$chargeAmount, (string) $wallet->currency_id];
    }

    /**
     * Crea notificación de inscripción a trivia.
     */
    private function createTriviaNotification(string $roomId, string $playerId) : void
    {
        $room = TriviaRoom::find($roomId);
        if (! $room) {
            return;
        }

        $currency = null;
        if ($room->entry_currency_id) {
            $currency = DB::table('currencies')->where('id', $room->entry_currency_id)->first();
        }

        $this->notificationService->createTriviaRegistrationNotification(
            userId: $playerId,
            roomTitle: $room->title,
            roomCode: $room->code,
            entryFee: $room->entry_fee ? (float) $room->entry_fee : null,
            currencySymbol: $currency?->symbol,
        );
    }

    /**
     * Clave del cobro de entrada vigente. Si un intento anterior se cobró y luego se reembolsó por no
     * poder inscribirse, el nuevo intento usa una clave distinta: reutilizar la reembolsada dejaría
     * entrar al jugador sin pagar.
     */
    private function currentEntryKey(string $roomId, string $playerId) : string
    {
        $attempt = 0;

        while (true) {
            $key = "trivia_entry:{$roomId}:{$playerId}" . ($attempt > 0 ? ":r{$attempt}" : '');
            $entry = $this->walletService->findTriviaEntryMovement($key);

            if (! $entry || ! WalletMovement::where('idempotency_key', "trivia_join_refund:{$entry->id}")->exists()) {
                return $key;
            }

            $attempt++;
        }
    }

    private function enroll(
        string $roomId,
        string $playerId,
        string $nickname,
        array $playerData,
        ?string $teamId,
    ) : array {
        // Validar nickname
        $nickname = trim($nickname);
        if (strlen($nickname) < 2 || strlen($nickname) > 30) {
            throw TriviaRoomException::invalidNickname();
        }

        // Verificar si ya está registrado (chequeo rápido, sin lock — evita
        // pagar el costo de una transacción en el camino feliz de "ya unido").
        // La verificación que realmente importa contra condiciones de carrera
        // es la que se repite DENTRO del lock más abajo.
        if ($this->isPlayerAlreadyJoined($roomId, $playerId)) {
            return $this->alreadyJoinedResponse($roomId, $playerId, $nickname);
        }

        // lockForUpdate() sobre la sala serializa dos joins concurrentes del
        // mismo jugador (doble clic, reintento de red): sin el lock, ambas
        // requests podían leer isPlayerAlreadyJoined()=false, cobrar la
        // wallet dos veces, y solo una lograba insertar en
        // trivia_participants (protegido por unique(room_id,user_id)) — la
        // otra fallaba con una excepción de BD no capturada específicamente,
        // dejando al jugador cobrado de más sin inscripción ni reembolso.
        // Re-chequear isPlayerAlreadyJoined() DENTRO del lock (no solo antes)
        // es lo que realmente cierra la ventana de carrera.
        $alreadyJoinedInRace = false;
        $chargedEntryKey = null;

        try {
            $this->enrollInTransaction($roomId, $playerId, $nickname, $teamId, $alreadyJoinedInRace, $chargedEntryKey);
        } catch (Throwable $e) {
            // El cobro vive en MySQL y la inscripción en PostgreSQL: si el cobro se hizo y la inscripción
            // no quedó, se devuelve el dinero en el momento en vez de dejar al jugador cobrado sin plaza.
            $this->refundOrphanedCharge($roomId, $playerId, $chargedEntryKey);
            // Se anota fuera de la transacción (que ya hizo rollback): el intento frenado no debe perderse.
            $this->recordBlockedJoin($roomId, $playerId, $e);

            throw $e;
        }

        if ($alreadyJoinedInRace) {
            return $this->alreadyJoinedResponse($roomId, $playerId, $nickname);
        }

        // La inscripción ya quedó persistida. Redis/broadcast y notificaciones son
        // efectos secundarios: si fallan, no deben convertir un join confirmado en
        // un error de BD ni ocultar fallos de persistencia como si fueran éxito.
        $realtimeWarning = null;
        $playerData['nickname'] = $nickname;
        $playerData['team_id'] = $teamId;

        try {
            $player = $this->roomService->joinRoom($roomId, $playerId, $playerData);
            $room = $this->roomService->getRoom($roomId);
            $players = $this->roomService->listPlayers($roomId);
        } catch (Throwable $e) {
            \Illuminate\Support\Facades\Log::warning(
                '[Trivia JoinRoomAction] Participant persisted but realtime sync failed.',
                ['room_id' => $roomId, 'user_id' => $playerId, 'exception' => $e],
            );

            $player = ['id' => $playerId, 'name' => $nickname, 'roomId' => $roomId];
            $room = null;
            $players = [];
            $realtimeWarning = 'Te uniste a la sala, pero la sincronización en tiempo real está retrasada.';
        }

        try {
            $this->createTriviaNotification($roomId, $playerId);
        } catch (Throwable $e) {
            \Illuminate\Support\Facades\Log::warning(
                '[Trivia JoinRoomAction] Registration notification failed.',
                ['room_id' => $roomId, 'user_id' => $playerId, 'exception' => $e],
            );
        }

        return [
            'player' => $player,
            'room' => $room,
            'players' => $players,
            'already_joined' => false,
            'message' => 'Te has unido a la sala exitosamente',
            'warning' => $realtimeWarning,
            'team_id' => $teamId,
        ];
    }

    /**
     * Cobra e inscribe dentro del lock de la sala. $chargedEntryKey recibe la clave del cobro realizado
     * (null si no se cobró nada) para poder devolverlo si la inscripción no llega a confirmarse.
     */
    private function enrollInTransaction(
        string $roomId,
        string $playerId,
        string $nickname,
        ?string $teamId,
        bool &$alreadyJoinedInRace,
        ?string &$chargedEntryKey,
    ) : void {
        DB::connection('pgsql_trivia')->transaction(function() use ($roomId, $playerId, $nickname, $teamId, &$alreadyJoinedInRace, &$chargedEntryKey) {
            // Bloquear la fila de la sala antes de contar participantes. Todos
            // los joins de esta sala quedan serializados, de modo que dos
            // solicitudes no puedan consumir simultáneamente el último cupo.
            $room = DB::connection('pgsql_trivia')
                ->table('trivia_rooms')
                ->where('id', $roomId)
                ->lockForUpdate()
                ->first();

            if (! $room) {
                throw new RuntimeException('La sala de Trivia no existe.');
            }

            // Joining is only allowed before the game starts. Allowing a player to join
            // a playing room can charge the entry fee without including that player
            // in the game state snapshot created by GameEngineService.
            if ((string) $room->status !== 'waiting') {
                throw TriviaRoomException::notJoinable();
            }

            // El anfitrión organiza el concurso: no puede jugarlo (antes de cobrar nada).
            if ((string) $room->host_id === $playerId) {
                throw TriviaRoomException::hostCannotPlay();
            }

            if ($this->isPlayerAlreadyJoined($roomId, $playerId)) {
                $alreadyJoinedInRace = true;

                return;
            }

            // Contar desde PostgreSQL, no desde Redis ni current_players, que
            // puede estar desactualizado. El bloqueo de la sala protege esta
            // comprobación frente a otros joins que sigan este mismo flujo.
            $activeParticipants = DB::connection('pgsql_trivia')
                ->table('trivia_participants')
                ->where('room_id', $roomId)
                ->whereNull('deleted_at')
                ->whereNotIn('status', ['abandoned'])
                ->count();

            if ($activeParticipants >= (int) $room->max_players) {
                throw TriviaRoomException::roomFull();
            }

            // Validar equipo dentro de la misma sección crítica que registra
            // al participante. Fuera del lock, dos jugadores podían observar
            // el último cupo libre y exceder max_players.
            if ($teamId) {
                $this->validateTeamSelection($roomId, $teamId);
            }

            // Descontar tarifa de entrada — devuelve lo realmente cobrado
            // (monto + moneda), que puede diferir de entry_fee/entry_currency_id
            // (legado) cuando la sala usa fee_by_currency o conversión.
            [$chargeAmount, $chargeCurrencyId] = $this->chargeEntryFee($roomId, $playerId, $chargedEntryKey);

            // Insertar en trivia_participants con el monto/moneda REALES
            // cobrados — antes se persistía siempre $room->entry_fee, que
            // podía no coincidir con lo cobrado (multidivisa/conversión),
            // desincronizando el monto a reembolsar en caso de cancelación.
            $this->registerParticipantInDatabase($roomId, $playerId, $nickname, $teamId, $chargeAmount, $chargeCurrencyId);
        });
    }

    /**
     * Tasa de cambio activa más reciente para una moneda (USD → moneda local).
     * Si no existe tasa registrada, se asume 1:1 (la moneda es la base).
     */
    private function getPlayerExchangeRate(string $currencyId) : float
    {
        return (float) ExchangeRate::where('currency_id', $currencyId)
            ->where('status', 'ACTIVE')
            ->orderByDesc('created_at')
            ->value('amount')
            ?: 1.0;
    }

    /**
     * Verifica si el jugador ya está registrado en la sala.
     */
    private function isPlayerAlreadyJoined(string $roomId, string $playerId) : bool
    {
        return DB::connection('pgsql_trivia')
            ->table('trivia_participants')
            ->where('room_id', $roomId)
            ->where('user_id', $playerId)
            ->whereNull('deleted_at')
            ->whereNotIn('status', ['abandoned'])
            ->exists();
    }

    /** Anota una inscripción frenada por juego responsable (métrica de eficacia). Nunca lanza. */
    private function recordBlockedJoin(string $roomId, string $playerId, Throwable $e) : void
    {
        $gaming = $e instanceof TriviaRoomException ? ($e->replacements()['gaming'] ?? null) : null;
        if ($gaming === null) {
            return;
        }

        try {
            DB::connection('pgsql_trivia')->table('trivia_blocked_joins')->insert([
                'id' => TriviaParticipant::generateSnowflakeId(),
                'room_id' => $roomId,
                'user_id' => $playerId,
                'reason' => $gaming['reason'],
                'period' => $gaming['period'],
                'amount_usd' => $gaming['amount_usd'],
                'created_at' => now(),
            ]);
        } catch (Throwable $inner) {
            \Illuminate\Support\Facades\Log::warning('[Trivia JoinRoomAction] No se pudo anotar la inscripción frenada.', ['exception' => $inner]);
        }
    }

    /**
     * Devuelve un cobro de entrada cuyo participante no quedó inscrito. Idempotente (clave por movimiento)
     * y nunca lanza: si el reembolso también falla se registra para revisión manual.
     */
    private function refundOrphanedCharge(string $roomId, string $playerId, ?string $entryKey) : void
    {
        if ($entryKey === null) {
            return;
        }

        try {
            if ($this->isPlayerAlreadyJoined($roomId, $playerId)) {
                return;
            }

            $entry = $this->walletService->findTriviaEntryMovement($entryKey);
            if (! $entry || ! $entry->wallet) {
                return;
            }

            $this->walletService->recordRefund(
                wallet: $entry->wallet,
                amount: (float) $entry->amount,
                gameId: $roomId,
                description: 'Reembolso Trivia: no se pudo completar tu inscripción',
                bonusPortion: (float) ($entry->metadata['bonus_amount'] ?? 0),
                idempotencyKey: "trivia_join_refund:{$entry->id}",
            );
        } catch (Throwable $e) {
            \Illuminate\Support\Facades\Log::critical('[Trivia JoinRoomAction] Cobro sin inscripción y el reembolso automático falló: revisar a mano.', [
                'room_id' => $roomId,
                'user_id' => $playerId,
                'entry_key' => $entryKey,
                'exception' => $e,
            ]);
        }
    }

    /**
     * Registra al participante en la tabla trivia_participants.
     *
     * @param float       $paidAmount     monto REALMENTE cobrado (ver chargeEntryFee) —
     *                                    no $room->entry_fee, que puede no coincidir cuando la sala usa
     *                                    fee_by_currency o conversión
     * @param string|null $paidCurrencyId moneda REALMENTE cobrada
     */
    private function registerParticipantInDatabase(
        string $roomId,
        string $playerId,
        string $nickname,
        ?string $teamId,
        float $paidAmount,
        ?string $paidCurrencyId,
    ) : void {
        $room = TriviaRoom::find($roomId);
        $allowPowerups = (bool) (($room?->settings ?? [])['allow_powerups'] ?? false);

        $participants = DB::connection('pgsql_trivia')->table('trivia_participants');
        $existing = $participants
            ->where('room_id', $roomId)
            ->where('user_id', $playerId)
            ->whereNull('deleted_at')
            ->lockForUpdate()
            ->first();

        $participantData = [
            'team_id' => $teamId,
            'status' => 'confirmed',
            'registered_at' => now(),
            'confirmed_at' => now(),
            'paid_amount' => $paidAmount,
            // Lo pagado en USD con la tasa de hoy: base del gasto para los límites de juego responsable.
            'paid_amount_usd' => $paidAmount > 0 && $paidCurrencyId ? $this->toUsd($paidAmount, $paidCurrencyId) : 0,
            'paid_currency_id' => $paidCurrencyId,
            // 1 uso de cada tipo por partida — solo si la sala los habilita.
            'power_ups' => $allowPowerups
                ? json_encode(TriviaPowerUpType::defaultAllowance())
                : null,
            'metadata' => json_encode(['nickname' => $nickname]),
            'updated_at' => now(),
        ];

        if ($existing && $existing->status === 'abandoned') {
            // La fila tiene una restricción única (room_id, user_id): reactivar
            // la inscripción abandonada evita un INSERT duplicado y reutiliza
            // el movimiento de entrada idempotente, sin volver a cobrar.
            $participants
                ->where('id', $existing->id)
                ->update($participantData);

            if ($existing->team_id && (string) $existing->team_id !== (string) $teamId) {
                DB::connection('pgsql_trivia')
                    ->table('trivia_teams')
                    ->where('id', $existing->team_id)
                    ->where('current_players', '>', 0)
                    ->decrement('current_players');
            }

            if ($teamId && (string) $existing->team_id !== (string) $teamId) {
                DB::connection('pgsql_trivia')
                    ->table('trivia_teams')
                    ->where('id', $teamId)
                    ->increment('current_players');
            }

            return;
        }

        if ($existing) {
            // Protección adicional ante llamadas repetidas: el estado activo se
            // detecta normalmente antes de llegar aquí, dentro del lock de sala.
            return;
        }

        $participants->insert(array_merge($participantData, [
            'id' => TriviaParticipant::generateSnowflakeId(),
            'room_id' => $roomId,
            'user_id' => $playerId,
            'created_at' => now(),
        ]));

        // Incrementar contador de jugadores en el equipo solo para una fila nueva.
        if ($teamId) {
            DB::connection('pgsql_trivia')
                ->table('trivia_teams')
                ->where('id', $teamId)
                ->increment('current_players');
        }
    }

    /** Importe en la moneda del jugador convertido a USD con la tasa activa (1:1 si no hay tasa). */
    private function toUsd(float $amount, string $currencyId) : float
    {
        return round($amount / max($this->getPlayerExchangeRate($currencyId), 0.0001), 4);
    }

    /**
     * Validar que el equipo existe y tiene espacio.
     */
    private function validateTeamSelection(string $roomId, string $teamId) : void
    {
        $team = DB::connection('pgsql_trivia')
            ->table('trivia_teams')
            ->where('id', $teamId)
            ->where('room_id', $roomId)
            ->lockForUpdate()
            ->first();

        if (! $team) {
            throw TriviaRoomException::teamNotFound();
        }

        if ($team->current_players >= $team->max_players) {
            throw TriviaRoomException::teamFull();
        }
    }
}

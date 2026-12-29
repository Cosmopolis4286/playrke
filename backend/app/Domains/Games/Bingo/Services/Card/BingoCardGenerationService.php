<?php

namespace App\Domains\Games\Bingo\Services\Card;

use App\Domains\Games\Bingo\Exceptions\Card\BingoCardGenerateException;
use App\Domains\Games\Bingo\Models\Card\CardPayment\BingoCardPayment;
use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Domains\Games\Bingo\Services\Payment\CommissionCalculationService;
use App\Domains\Games\Bingo\Services\Room\BingoRoomCapacityGuard;
use App\Domains\Games\Bingo\Services\Room\BingoRoomCardCapacityGuard;
use App\Domains\Games\Bingo\Services\Room\Metrics\BingoRoomMetricsSynchronizer;
use App\Domains\Games\Bingo\Services\Room\Metrics\RoomMetricsService;
use App\Domains\Games\Bingo\Services\Room\User\RoomUserRegistrationService;
use App\Models\Games\Common\GameRoom\CurrencyGameRoom;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Servicio especializado en la generación de cartones de bingo.
 *
 * Encapsula la lógica de generación de cartones que estaba en BingoTrait,
 * proporcionando una interfaz limpia y desacoplada.
 *
 * @author Sistema PlayRKE
 *
 * @version 1.0
 */
final class BingoCardGenerationService
{
    private BingoCardManagementService $cardManagement;
    private CommissionCalculationService $commissionCalculation;
    private RoomMetricsService $roomMetrics;
    private RoomUserRegistrationService $roomUserRegistration;
    /** Comprobantes escritos en la venta en curso; se borran si la transacción se revierte. */
    private array $storedProofs = [];

    public function __construct(
        RoomUserRegistrationService $roomUserRegistration,
        CommissionCalculationService $commissionCalculation,
        RoomMetricsService $roomMetrics,
        BingoCardManagementService $cardManagement,
    ) {
        $this->roomUserRegistration = $roomUserRegistration;
        $this->commissionCalculation = $commissionCalculation;
        $this->roomMetrics = $roomMetrics;
        $this->cardManagement = $cardManagement;
    }

    /**
     * Genera cartones de bingo usando el flujo simplificado para jugadores.
     *
     * @param array $cardOrder Array con los datos necesarios para generar cartones
     *
     * @return array Resultado de la generación con room_user o error
     *
     * @throws DomainException Si hay errores en el proceso
     */
    public function generateCards(array $cardOrder) : array
    {
        // El lockForUpdate solo protege si existe una transacción activa.
        // Encerrar el flujo completo evita ventas/contadores parciales concurrentes.
        $this->storedProofs = [];

        try {
            return DB::transaction(function() use ($cardOrder) : array {
                // Un reintento por deadlock vuelve a guardar el comprobante: el
                // archivo del intento revertido ya no tiene fila que lo referencie.
                $this->purgeStoredProofs();

                return $this->generateCardsWithinTransaction($cardOrder);
            }, 3);
        } catch (Throwable $e) {
            // Rollback: el comprobante ya está en disco pero su fila no existe.
            $this->purgeStoredProofs();

            throw $e;
        }
    }

    /**
     * Genera cartones dentro de una transacción de base de datos.
     *
     * @param array $cardOrder Datos para generación
     *
     * @return array Resultado con room_user
     *
     * @throws DomainException
     */
    public function generateInTransaction(array $cardOrder) : array
    {
        return $this->generateCards($cardOrder);
    }

    /**
     * Crear registro de pago para cartones de jugadores externos.
     *
     * @param array $cardOrder  Datos de generación de cartones
     * @param int   $roomUserId ID del usuario en la sala
     * @param int   $lotID      ID del lote de cartones
     */
    private function createCardPayment(array $cardOrder, int $roomUserId, int $lotID) : void
    {
        $paymentProof = null;

        try {
            // Comprobante en disco PRIVADO (no servido por la web): antes iba
            // al disco 'public' con un nombre adivinable
            // (receipt_{roomUser}_{lot}_{time}) — cualquiera con la URL veía
            // datos bancarios del comprador. Se sirve solo vía
            // BingoCardPaymentReviewController::proof() con autorización.
            // Nombre aleatorio y extensión según el MIME real, no la del cliente.
            if (isset($cardOrder['receiptImage']) && $cardOrder['receiptImage'] instanceof \Illuminate\Http\UploadedFile) {
                $file = $cardOrder['receiptImage'];
                $paymentProof = $file->storeAs(
                    BingoCardPayment::PROOF_DIRECTORY . '/' . date('Y/m'),
                    \Illuminate\Support\Str::uuid() . '.' . ($file->extension() ?: 'jpg'),
                    BingoCardPayment::PROOF_DISK,
                );

                if (! $paymentProof) {
                    throw new RuntimeException('No se pudo almacenar el comprobante.');
                }

                $this->storedProofs[] = $paymentProof;
            }

            // El pago de un ExternalPlayer (comprador sin cuenta, vía vendedor)
            // nace PENDING: BingoGameService::getUserCartonsForExternalPlayer()
            // oculta sus cartones hasta que el comercio/admin lo apruebe (ver
            // BingoCardPaymentReviewService). Un pago interno con comprobante
            // nace APPROVED: es informativo, no gate de acceso.
            //
            // Columnas y estados alineados con el schema real de
            // bingo_card_payments (seller_user_id requerido; enum
            // PENDING/APPROVED/REJECTED/CANCELLED). Antes se escribían
            // creator_user_id (no existe), seller_id (no está en $fillable) y
            // estados COMPLETED/FAILED fuera del enum: el INSERT fallaba SIEMPRE,
            // el error se tragaba, y sin fila PENDING los cartones quedaban
            // jugables sin que nadie revisara el comprobante.
            $isExternalPlayerPayment = ! empty($cardOrder['externalPlayerId']);

            BingoCardPayment::create([
                // cash | mobile_payment | bank_transfer (elegido en el punto de
                // venta). Antes siempre 'seller_cash', aunque se exigiera comprobante.
                'payment_method' => $cardOrder['paymentMethod'] ?? 'cash',
                'description' => 'Venta de ' . $cardOrder['cardCount'] . ' cartón(es) por vendedor',
                'room_id' => $cardOrder['roomId'],
                'seller_user_id' => $cardOrder['seller_user_id'],
                'user_id' => $cardOrder['seller_user_id'] ?? null,
                'external_player_id' => $cardOrder['externalPlayerId'] ?? null,
                'currency_id' => $cardOrder['currency'],
                'card_lot_id' => $lotID,
                'payment_amount' => round($cardOrder['cardPrice'] * $cardOrder['cardCount'], 2),
                'payment_proof' => $paymentProof ?? '',
                'payment_status' => $isExternalPlayerPayment ? 'PENDING' : 'APPROVED',
                'processed_at' => $isExternalPlayerPayment ? null : now(),
                'transaction_reference' => $cardOrder['receiptNumber'] ?? null,
            ]);
        } catch (Throwable $e) {
            if ($paymentProof) {
                \Illuminate\Support\Facades\Storage::disk(BingoCardPayment::PROOF_DISK)->delete($paymentProof);
            }

            Log::error('Error creating card payment', [
                'error' => $e->getMessage(),
                'room_user_id' => $roomUserId,
                'lot_id' => $lotID,
            ]);

            // Sin registro de pago no hay revisión: la venta completa se revierte
            // (estamos dentro de la transacción de generateCards()).
            throw \App\Domains\Games\Bingo\Exceptions\Card\BingoCardGenerateException::paymentRecordFailed();
        }
    }

    /**
     * Cierra la venta una vez creado el lote: LTV del jugador, deuda del comercio (venta fuera del sistema), cartones,
     * comprobante de pago, participaciones de jugador externo, contadores desde los lotes y moneda de la sala.
     *
     * @param array<string, mixed> $saleBreakdown
     */
    private function finalizeLot(array $cardOrder, BingoRoom $room, int|string $lotID, int|string $roomUserId, ?array $saleBreakdown, float $saleAmountUsd) : void
    {
        $creator = $cardOrder['creator'];
        $currency = $cardOrder['currency'];
        $roomId = (string) $room->id;
        $gameModeId = $room->config?->connection_type_id;

        // Valor del jugador (LTV): solo compras con su billetera.
        if (($cardOrder['saleChannel'] ?? null) === 'wallet') {
            $this->recordPlayerPurchaseStats((string) $roomUserId, (string) $creator['id'], $saleAmountUsd);
        }

        // Venta fuera del sistema (el dinero lo tiene el comercio): lo que no
        // es comisión de la red ni del creador (RKE + jackpot + bote) queda
        // como deuda del comercio con la plataforma, que es quien paga los
        // premios y acumula el jackpot (ver PlatformReceivableService).
        if (is_array($saleBreakdown['receivable_local'] ?? null)) {
            app(\App\Services\Platform\PlatformReceivableService::class)->record(
                debtorUserId: (string) $creator['id'],
                currencyId: (string) $currency,
                parts: $saleBreakdown['receivable_local'],
                roomId: (string) $room->id,
                lotId: (string) $lotID,
                notes: "Venta – Sala #{$room->uuid_code}",
                // Venta cruzada: la parte 'creator' es del creador de la sala.
                creatorPayeeUserId: $saleBreakdown['room_creator_user_id'] ?? null,
            );
        }

        // Generar y almacenar los cartones de bingo (lanza excepción si falla)
        $cardIds = $this->cardManagement->generateAndStoreCards($cardOrder, $lotID);

        // Crear registro de pago para jugadores externos o internos con comprobante
        // (createCardPayment guarda el comprobante — antes además se guardaba
        // una segunda copia huérfana vía storeReceiptImage()).
        if (isset($cardOrder['externalPlayerId']) && $cardOrder['externalPlayerId']) {
            // Jugador externo
            $this->createCardPayment($cardOrder, $roomUserId, $lotID);
        } elseif (isset($cardOrder['receiptNumber']) && $cardOrder['receiptNumber'] && isset($cardOrder['receiptImage'])) {
            // Jugador interno con comprobante de pago
            $this->createCardPayment($cardOrder, $roomUserId, $lotID);
        }

        $this->linkExternalPlayerCards($cardOrder, $cardIds);

        // Los contadores de participantes/cartones se reconstruyen desde los lotes
        // y participaciones ya persistidos. Nunca se incrementan por deltas.
        // Reconstruir contadores y métricas financieras desde los lotes
        // ACTIVE, sin perder el historial financiero ya registrado.
        app(BingoRoomMetricsSynchronizer::class)->synchronize((string) $room->id);

        // El descuento de billetera para jugadores internos NO ocurre aquí: el único
        // caller que usa creator.type='player' (BingoCardGenerateService::playerBuyFromGameRooms)
        // siempre marca playerLink=true y descuenta vía WalletService::recordCardPurchase()
        // — que ya valida saldo y hace lockForUpdate() sobre la wallet dentro de su propia
        // transacción. La columna 'usdt'/'saldo' del esquema legacy ya no existe en la
        // tabla wallets actual (solo tiene 'balance'), así que ese descuento aquí nunca
        // se ejecuta en la práctica y se eliminó para no mantener una ruta muerta.

        // Registrar moneda en la sala si aún no existe
        if ($gameModeId && ! CurrencyGameRoom::existsCurrencyGameRoom($currency, $roomId, 'BINGO', $gameModeId)) {
            CurrencyGameRoom::createNewCurrencyInRoom(
                ['name' => 'BINGO', 'game_mode' => $gameModeId],
                $roomId,
                $currency,
            );
        }
    }

    private function generateCardsWithinTransaction(array $cardOrder) : array
    {
        $roomId = $cardOrder['roomId'];

        $room = $this->lockSellableRoom($roomId);

        // Sala DEMO (de prueba, sin dinero real): el cartón es gratis sin
        // importar el canal (jugador o POS). Con monto 0 no hay reparto de red,
        // y el canal 'demo' hace que RoomMetricsService solo cuente cartones
        // (sin RKE, jackpot, bote, venta del creador ni deuda del comercio).
        if ($room->isDemo()) {
            $cardOrder['cardPrice'] = 0;
            $cardOrder['saleAmountUsd'] = 0;
            $cardOrder['saleChannel'] = 'demo';
        }

        try {
            // Inicialización de variables
            $creator = $cardOrder['creator'];
            $seller = $cardOrder['seller'] ?? null;
            $currency = $cardOrder['currency'];
            $cardCount = $cardOrder['cardCount'];

            // Formatear Monto de Venta
            // Importe total cobrado cuando el caller lo calcula (compra del jugador con
            // recargos); si no, cantidad × precio unitario (POS).
            $saleAmount = isset($cardOrder['totalSaleAmount'])
                ? round((float) $cardOrder['totalSaleAmount'], 2)
                : round($cardCount * $cardOrder['cardPrice'], 2);
            // Sin tasa no se puede convertir a USD: asumir 1 registraría moneda local
            // como dólares. Ambos callers (billetera del jugador y POS) la envían.
            if (empty($cardOrder['exchangeRate']) || (float) $cardOrder['exchangeRate'] <= 0) {
                throw BingoCardGenerateException::exchangeRateMissing();
            }
            $exchangeRate = (float) $cardOrder['exchangeRate'];
            $saleAmountUsd = isset($cardOrder['saleAmountUsd'])
                ? round((float) $cardOrder['saleAmountUsd'], 3)
                : $this->toUsdAmount($saleAmount, $exchangeRate);

            $roomUserResult = $this->roomUserRegistration->registerOrUpdateRoomUser($cardOrder);

            if (! $roomUserResult) {
                throw new DomainException('Error al registrar usuario en la sala');
            }

            $roomUserId = $roomUserResult['id'];

            // Anexar atributo al array
            $cardOrder['roomUser'] = $roomUserId;

            // Obtener el connection_type_id real de la config de la sala (Snowflake ID)
            $gameModeId = $room->config?->connection_type_id;

            // Reparto en cascada de la red comercial (vendedor → agencia →
            // comercializadora), en moneda local — ver
            // CommissionCalculationService::networkSplit(). Sin vendedor no
            // hay comisión de red (compra directa de player o del propio commerce).
            $networkSplit = ($seller && $saleAmount > 0)
                ? $this->commissionCalculation->networkSplit($saleAmount, (string) $seller, $roomId)
                : null;
            $sellerSaleCommn = $networkSplit['seller_amount'] ?? 0;
            $cardOrder['networkCommission'] = [
                'subsidiary' => (float) ($networkSplit['subsidiary_amount'] ?? 0),
                'commerce' => (float) ($networkSplit['commerce_amount'] ?? 0),
            ];

            // Verificar el tope antes de registrar métricas financieras o crear
            // el lote. El guard usa los lotes ACTIVE bajo el lock de la sala.
            BingoRoomCardCapacityGuard::assertHasCapacityFor($room, $cardCount);

            // Actualizar acumulado y comisiones de la sala
            $saleBreakdown = null;
            $updateRoomMetrics = $this->roomMetrics->updateRoomMetricsWithCommissions($room, $cardOrder, $saleAmountUsd, $sellerSaleCommn ?? 0, $saleBreakdown);
            // Se guarda en el lote para poder revertir la venta si se reembolsa.
            $cardOrder['financialBreakdown'] = $saleBreakdown;

            if (! $updateRoomMetrics) {
                throw new DomainException('Error al actualizar los valores de la sala');
            }

            // Validar el cupo para cada compra: el coordinador deduplica a
            // jugadores existentes y distingue compradores POS del vendedor.
            BingoRoomCapacityGuard::assertHasCapacity(
                $room,
                empty($cardOrder['externalPlayerId']) ? (string) $creator['id'] : null,
                ! empty($cardOrder['externalPlayerId']) ? (string) $cardOrder['externalPlayerId'] : null,
            );

            // Validar que el usuario autenticado exista en la tabla users
            $authenticatedUserId = auth()->id();
            $sellerExists = \DB::table('users')->where('id', $authenticatedUserId)->exists();
            if (! $sellerExists) {
                throw new DomainException('El usuario autenticado no existe en el sistema');
            }

            // Usar el usuario autenticado como seller_user_id
            $cardOrder['seller_user_id'] = $authenticatedUserId;

            // Inyectar variante de juego desde la config de la sala
            $cardOrder['gameVariant'] = $room->config?->game_variant ?? \App\Domains\Games\Bingo\ValueObjects\BingoVariant::BINGO_75;

            // Comisión del vendedor de ESTA venta (moneda local) — se persiste en
            // el lote. Antes nunca se guardaba: bingo_card_lots.commission_amount
            // quedaba en NULL y todo lo que la lee (dashboard/ranking/reportes
            // del vendedor, ventas por vendedor del comercio/agencia) mostraba 0.
            $cardOrder['sellerCommissionAmount'] = $sellerSaleCommn ?? 0;
            // Porciones de agencia/comercializadora + snapshot de a quién
            // correspondían al vender (el vendedor puede reasignarse después).
            $cardOrder['subsidiaryCommissionAmount'] = $networkSplit['subsidiary_amount'] ?? 0;
            $cardOrder['commerceCommissionAmount'] = $networkSplit['commerce_amount'] ?? 0;
            $cardOrder['networkSubsidiaryId'] = $networkSplit['subsidiary_id'] ?? null;
            $cardOrder['networkCommerceId'] = $networkSplit['commerce_id'] ?? null;

            // Canal e IP de la compra: web/mobile según el navegador del jugador; pos
            // cuando la venta la registra un vendedor/comercio (fuera del sistema).
            $cardOrder['purchaseChannel'] = $this->resolvePurchaseChannel($cardOrder);
            $cardOrder['purchaseIp'] = $this->hasHttpRequest() ? request()->ip() : null;

            // Crear lote de cartones
            $lotID = $this->cardManagement->createCardLot($cardOrder, $saleAmount);

            $this->finalizeLot($cardOrder, $room, $lotID, $roomUserId, $saleBreakdown, $saleAmountUsd);

            return ['room_user_id' => $roomUserId, 'lot_id' => (string) $lotID];
        } catch (\App\Exceptions\Domain\DomainException $e) {
            // Errores de dominio con código propio (comprobante, capacidad,
            // etc.) se propagan intactos para que el usuario vea su mensaje
            // traducido — el catch genérico de abajo los ocultaba.
            throw $e;
        } catch (Throwable $e) {
            throw new DomainException('Error en generación de cartones: ' . $e->getMessage());
        }
    }

    /** Hay request HTTP (no jobs/comandos); en tests de feature siempre. */
    private function hasHttpRequest() : bool
    {
        return ! app()->runningInConsole() || app()->runningUnitTests();
    }

    /**
     * Vincula cada cartón recién creado a su ExternalPlayer específico: sin esto, todos los compradores externos de un
     * mismo vendedor comparten room_user_id y no se pueden separar los "mis cartones" de cada comprador.
     */
    private function linkExternalPlayerCards(array $cardOrder, array $cardIds) : void
    {
        // sin esto, todos los compradores externos de un mismo vendedor
        // comparten room_user_id y es imposible separar "mis cartones" de
        // los de otro comprador (ver App\Models\Roles\Player\External\
        // ExternalPlayerParticipation, patrón polimórfico manual como Audit,
        // pensado para reusarse en otros juegos además de Bingo).
        if (isset($cardOrder['externalPlayerId']) && $cardOrder['externalPlayerId']) {
            // Un solo INSERT para todo el lote (antes uno por cartón, con la
            // fila de la sala bloqueada durante toda la venta).
            $now = now();
            \App\Models\Roles\Player\External\ExternalPlayerParticipation::insert(array_map(
                fn ($cardId) => [
                    'id' => \App\Models\Roles\Player\External\ExternalPlayerParticipation::generateSnowflakeId(),
                    'external_player_id' => $cardOrder['externalPlayerId'],
                    'participable_type' => \App\Domains\Games\Bingo\Models\Card\BingoCard::class,
                    'participable_id' => json_encode($cardId),
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                $cardIds,
            ));
        }
    }

    /**
     * Carga la sala bloqueada desde el inicio: registro del participante, guardas de capacidad, venta y
     * sincronización se serializan bajo la misma fila (evita duplicados y overbooking concurrente). Exige estado
     * vendible y que la sala no haya iniciado.
     */
    private function lockSellableRoom(string $roomId) : BingoRoom
    {
        try {
            // Bloquear la sala desde el inicio: registro del participante,
            // guardas de capacidad, venta y sincronización deben serializarse
            // bajo la misma fila para evitar duplicados/overbooking concurrente.
            $room = BingoRoom::with(['status', 'config'])
                ->where('id', $roomId)
                ->lockForUpdate()
                ->first();
        } catch (Throwable $e) {
            throw new DomainException('Error al cargar sala: ' . $e->getMessage());
        }

        if (! $room) {
            throw new DomainException('Sala no encontrada con ID: ' . $roomId);
        }

        if (! in_array($room->status?->code, ['ACTIVE', 'IN_PROGRESS'])) {
            throw new DomainException('Estado inválido: "' . ($room->status?->code ?? 'NULL') . '" — status_id: ' . $room->status_id);
        }

        // Ninguna vía de compra (billetera del jugador, POS del vendedor) puede
        // generar cartones con la sala ya iniciada (IN_PROGRESS o unix_date
        // pasada): el cartón jugaría con fichas ya cantadas. Los callers ya lo
        // validan antes; esta es la verificación autoritativa dentro de la TX.
        if ($room->hasStarted()) {
            throw BingoCardGenerateException::salesClosedRoomStarted();
        }

        return $room;
    }

    private function purgeStoredProofs() : void
    {
        foreach ($this->storedProofs as $path) {
            try {
                \Illuminate\Support\Facades\Storage::disk(BingoCardPayment::PROOF_DISK)->delete($path);
            } catch (Throwable $e) {
                Log::warning('No se pudo borrar un comprobante huérfano', ['path' => $path, 'error' => $e->getMessage()]);
            }
        }

        $this->storedProofs = [];
    }

    /**
     * Acumula gasto y fechas de compra del jugador (sala y usuario). Atómico
     * por SQL; si falla no se pierde la venta (es solo métrica).
     */
    private function recordPlayerPurchaseStats(string $roomUserId, string $userId, float $amountUsd) : void
    {
        try {
            $now = now();
            \Illuminate\Support\Facades\DB::table('bingo_room_users')->where('id', $roomUserId)->update([
                'amount_spent_usd' => \Illuminate\Support\Facades\DB::raw('amount_spent_usd + ' . number_format($amountUsd, 3, '.', '')),
                'first_purchase_at' => \Illuminate\Support\Facades\DB::raw('COALESCE(first_purchase_at, ' . \Illuminate\Support\Facades\DB::getPdo()->quote($now->toDateTimeString()) . ')'),
                'last_purchase_at' => $now,
            ]);
            \Illuminate\Support\Facades\DB::table('users')->where('id', $userId)->whereNull('first_purchase_at')
                ->update(['first_purchase_at' => $now]);
        } catch (Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('No se pudieron actualizar las métricas del jugador', [
                'room_user_id' => $roomUserId, 'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Canal de la compra: 'pos' si la registró un vendedor/comercio; si no
     * ('wallet' o 'demo'), 'mobile' o 'web' según el User-Agent.
     */
    private function resolvePurchaseChannel(array $cardOrder) : ?string
    {
        // Sin saleChannel (POS) la venta se trata como 'offline', igual que en RoomMetricsService.
        if (($cardOrder['saleChannel'] ?? 'offline') === 'offline') {
            return 'pos';
        }

        if (! $this->hasHttpRequest()) {
            return null;
        }

        return preg_match('/Mobi|Android|iPhone|iPad/i', (string) request()->userAgent()) ? 'mobile' : 'web';
    }

    private function toUsdAmount(float $amount, float $exchangeRate) : float
    {
        if ($exchangeRate <= 0) {
            throw new DomainException('Tasa de cambio inválida para convertir el monto a USD.');
        }

        return round($amount / $exchangeRate, 3);
    }
}

<?php

namespace App\Domains\Games\Bingo\Services\Card\Generate;

use App\Domains\Games\Bingo\Contracts\CommissionCalculationInterface;
use App\Domains\Games\Bingo\DTOs\Card\Generate\BingoCardGenerateContexDTO;
use App\Domains\Games\Bingo\DTOs\Card\Generate\BingoCardGenerateDTO;
use App\Domains\Games\Bingo\Events\BingoCardSold;
use App\Domains\Games\Bingo\Exceptions\Card\BingoCardGenerateException;
use App\Domains\Games\Bingo\Models\Card\CardPayment\BingoCardPayment;
use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Domains\Games\Bingo\Services\Card\BingoCardGenerationService;
use App\Domains\Games\Bingo\Services\Card\BingoCardPriceCalculator;
use App\Domains\Games\Bingo\ValueObjects\BingoVariant;
use App\Domains\Wallet\Services\WalletService;
use App\Models\Game;
use App\Models\Roles\Commerce;
use App\Models\Roles\Player\External\ExternalPlayer;
use App\Models\Roles\Seller;
use App\Services\Roles\Player\External\ExternalPlayerLinkService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Servicio para la generación de cartones de Bingo.
 */
final class BingoCardGenerateService
{
    /**
     * Recargo máximo permitido para cartón personalizado: nunca más del 5% del
     * precio base del cartón, sin importar la modalidad ni la moneda.
     */
    public function __construct(
        private readonly BingoPlayerCardPurchaseService $playerPurchases,
        private readonly BingoSellerCatalogService $catalog,
        private readonly \App\Services\Security\UserContextService $userContext,
        private readonly \App\Services\Roles\RoleUserService $roleUserService,
        private readonly \App\Services\Roles\RoleEntityResolver $roleEntityResolver,
        private readonly \App\Contracts\CountryRepositoryInterface $countries,
        private readonly \App\Contracts\CurrencyRepositoryInterface $currencies,
        private readonly \App\Contracts\Roles\Commerce\CommerceRepositoryInterface $commerceRepository,
        private readonly \App\Contracts\Roles\Commerce\CommerceCurrencyRepositoryInterface $commerceCurrencyRepository,
        private readonly \App\Contracts\Roles\Seller\SellerRepositoryInterface $sellerRepository,
        private readonly \App\Contracts\Roles\Seller\SellerCurrencyRepositoryInterface $sellerCurrencyRepository,
        private readonly \App\Contracts\Games\Common\ConnectionType\ConnectionTypeRepositoryInterface $connectionTypes,
        private readonly \App\Contracts\Games\Common\Room\RoomTypeRepositoryInterface $roomTypes,
        private readonly \App\Contracts\Games\Common\PrizePool\PrizePoolTypeRepositoryInterface $prizePoolTypes,
        private readonly BingoCardPriceCalculator $priceCalculator,
        private readonly \App\Domains\Wallet\Contracts\WalletRepositoryInterface $walletRepository,
        private readonly WalletService $walletService,
        private readonly \App\Domains\Games\Bingo\Services\Card\BingoCardGenerationService $cardGenerationService,
        private readonly \App\Services\ExchangeRate\CurrencyExchangeRateService $currencyExchangeRate,
        private readonly \App\Services\ExchangeRate\ExchangeRateDomainService $exchangeRateDomain,
        private readonly \App\Domains\Games\Bingo\Services\Room\BingoRoomCrudService $bingoRoomCrud,
        private readonly ExternalPlayerLinkService $externalPlayerLink,
        private readonly \App\Contracts\Roles\Subsidiary\SubsidiaryRepositoryInterface $subsidiaryRepository,
        private readonly \App\Services\NotificationService $notificationService,
        private readonly CommissionCalculationInterface $commissionCalculation,
    ) {
    }

    /**
     * Genera cartones de bingo para un jugador, operado por un vendedor.
     *
     * @return array{type: string, message: string, playerLink: string}
     *
     * @throws BingoCardGenerateException
     */
    public function generate(BingoCardGenerateDTO $dto) : array
    {
        if ($dto->idempotencyKey === null) {
            return $this->generateSale($dto, null);
        }

        // Idempotencia en base de datos: con clave, un reintento (cliente que perdió la respuesta) devuelve la venta
        // ya hecha en vez de venderla de nuevo o rechazarla; la misma clave con otra venta se rechaza. Va ANTES de las
        // validaciones: una venta ya hecha no debe fallar por el tope de exposición que ella misma consumió.
        $idempotency = app(BingoSaleIdempotency::class);
        $begin = $idempotency->begin(
            (string) Auth::id(),
            $dto->idempotencyKey,
            hash('sha256', implode('|', [$dto->roomId, $dto->cardCount, preg_replace('/\D+/', '', $dto->playerPhone), $dto->paymentMethod, (string) $dto->expectedCardPrice, trim($dto->receiptNumber)])),
        );

        if ($begin['state'] === 'replay') {
            return $begin['response'];
        }

        try {
            return $this->generateSale($dto, $begin['id']);
        } catch (Throwable $e) {
            // La venta no se registró: se libera la clave para que el reintento pueda venderse.
            $idempotency->abandon($begin['id']);

            throw $e;
        }
    }

    /**
     * Un comprobante solo puede respaldar UNA venta vigente (pendiente o
     * aprobada) dentro de la red comercial. Uno rechazado/cancelado sí puede
     * reutilizarse (reenvío corregido de una venta anulada).
     *
     * @param string[] $networkUserIds
     */

    /**
     * Obtener países disponibles para el usuario según su rol y la sala de bingo.
     *
     * Lógica de intersección:
     * 1. Monedas activas de la entidad del usuario (commerce o seller).
     * 2. Si el usuario es seller, además intersecta con las monedas activas
     *    de su manager (commerce padre), ya que el seller opera dentro del
     *    catálogo del commerce que lo gestiona.
     * 3. Monedas permitidas en la sala (campo JSON `allowed_currencies`
     *    en `bingo_rooms_config`).
     *
     * El resultado son los países cuya moneda queda en la intersección final.
     *
     * @param string $roomId ID de la sala de bingo
     * @param string $userId ID del usuario autenticado (puede ser commerce o seller)
     *
     * @return array{countries: \Illuminate\Database\Eloquent\Collection} Países disponibles con id, name e iso_code_2
     *
     * @throws BingoCardGenerateException Si el rol no tiene soporte de monedas
     */
    public function getAvailableCountries(string $roomId, string $userId) : array
    {
        return $this->catalog->getAvailableCountries($roomId, $userId);
    }

    /**
     * Obtiene el precio de un cartón para una sala y país específicos.
     *
     * Lógica:
     * 1. Resuelve el rol y la entidad del usuario autenticado.
     * 2. Deriva el commerce responsable (propio si es commerce, del manager si es seller).
     * 3. Obtiene la moneda del país y la tasa de cambio del commerce.
     * 4. Busca precio personalizado en bingo_card_prices; si no existe, usa precio base USD × tasa.
     * 5. Retorna comisión de la entidad autenticada (commerce.commission o seller.commission).
     *
     * @param string $roomId    ID real de la sala de bingo (decodificado por route model binding)
     * @param string $userId    ID del usuario autenticado
     * @param string $countryId ID del país seleccionado (Snowflake como string)
     *
     * @return array{
     *     card_price: float,
     *     currency_symbol: string,
     *     exchange_rate: float,
     *     exchange_rate_source: string,
     *     is_custom_price: bool,
     *     seller_commission: float
     * }
     *
     * @throws BingoCardGenerateException si la moneda, el commerce o la tasa no se encuentran
     */
    public function getCardPrice(string $roomId, string $userId, string $countryId) : array
    {
        return $this->catalog->getCardPrice($roomId, $userId, $countryId);
    }

    /**
     * Obtener el precio del cartón para un jugador usando su billetera configurada.
     *
     * Para jugadores, usa la moneda de su billetera activa y obtiene
     * el precio según la lógica existente de precios personalizados y tasas de cambio.
     *
     * @param string $roomId ID de la sala
     * @param int    $userId ID del usuario
     */
    public function getPlayerCardPrice(string $roomId, int $userId, ?string $currencyId = null) : array
    {
        return $this->playerPurchases->getPlayerCardPrice($roomId, $userId, $currencyId);
    }

    /**
     * Igual que getPlayerCardPrice() pero para varias salas a la vez.
     *
     * La billetera/moneda del jugador es la misma para todas las salas, así
     * que se resuelve una sola vez; salas y precios personalizados se traen
     * en dos queries con whereIn en lugar de N queries por sala (usado por
     * el lobby, que resuelve el precio de cada sala activa en un mismo request).
     *
     * @param string[] $roomIds
     *
     * @return array<string, array> Precio por sala, indexado por room_id. Las
     *                              salas sin billetera/tasa resolvible simplemente no aparecen en el resultado.
     */
    public function getPlayerCardPricesForRooms(array $roomIds, int $userId) : array
    {
        return $this->playerPurchases->getPlayerCardPricesForRooms($roomIds, $userId);
    }

    public function listSellableRooms(string $date) : array
    {
        return $this->catalog->listSellableRooms($date);
    }

    /**
     * Resolver contexto la vista de generar cartones de bingo.
     *
     * @param int $userId ID del usuario
     */

    /**
     * Compra de cartones para jugadores (flujo simplificado).
     *
     * @param string     $roomId         ID de la sala
     * @param int        $cardCount      Número de cartones
     * @param array|null $customMatrices Array de matrices, una por cartón. Si se envía,
     *                                   count($customMatrices) debe ser === $cardCount. Cada elemento es el mismo shape
     *                                   que BingoVariant::generateCardMatrix. Se valida cada matriz individualmente.
     */
    public function playerBuyFromGameRooms(string $roomId, int $cardCount, ?array $customMatrices = null, ?string $currencyId = null, ?float $expectedCardPrice = null, int $specialCount = 0) : array
    {
        return $this->playerPurchases->playerBuyFromGameRooms($roomId, $cardCount, $customMatrices, $currencyId, $expectedCardPrice, $specialCount);
    }

    public function viewContext(int $userId) : BingoCardGenerateContexDTO
    {
        return $this->catalog->viewContext($userId);
    }

    /** Actividad en vivo de la venta (best-effort: ya está comprometida). */
    private function announceSale(BingoRoom $room, Seller $seller, BingoCardGenerateDTO $dto, array $cardOrder, $creatorUser) : void
    {
        // 9. Actividad en vivo para admin, el Commerce y — si el seller es de
        //    agencia — la Subsidiary. Antes solo buyFromGameRooms() emitía
        //    BingoCardSold, así que la venta principal del punto de venta
        //    (vendedor → jugador externo) nunca llegaba a los dashboards.
        //    Best-effort: la venta ya está comprometida, un fallo de
        //    broadcast no debe convertirse en error para el vendedor.
        try {
            $subsidiaryUserId = $seller->subsidiary_id
                ? \App\Models\Roles\Subsidiary::where('id', $seller->subsidiary_id)->value('user_id')
                : null;

            broadcast(new BingoCardSold(
                roomId: (string) $room->id,
                roomName: (string) $room->uuid_code,
                quantity: (int) $dto->cardCount,
                amountUsd: (float) $cardOrder['saleAmountUsd'],
                creatorUserId: (string) $creatorUser,
                subsidiaryUserId: $subsidiaryUserId ? (string) $subsidiaryUserId : null,
                sellerUserId: (string) Auth::id(),
            ));
        } catch (Throwable $e) {
            Log::warning('BingoCardSold: no se pudo emitir la venta del punto de venta', [
                'room_id' => (string) $room->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function assertReceiptNotUsed(string $receiptNumber, array $networkUserIds) : void
    {
        $used = BingoCardPayment::query()
            ->where('transaction_reference', $receiptNumber)
            ->whereIn('payment_status', ['PENDING', 'APPROVED'])
            ->whereIn('seller_user_id', $networkUserIds)
            ->exists();

        if ($used) {
            throw BingoCardGenerateException::duplicateReceipt();
        }
    }

    /**
     * El país (y con él la moneda) debe estar entre los habilitados para esta
     * sala y este usuario — misma intersección que ya arma el selector de
     * países (getAvailableCountries). Antes solo se validaba en el frontend.
     */
    /**
     * Tope de ventas sin confirmar por vendedor (bingo.seller_max_unreviewed_usd).
     * Cuenta lo ya vendido a compradores externos con pago PENDING más esta venta.
     */
    private function assertSellerExposure(string $sellerUserId, float $newSaleUsd) : void
    {
        $cap = (float) config('bingo.seller_max_unreviewed_usd', 0);

        if ($cap <= 0) {
            return;
        }

        $pendingUsd = (float) DB::table('bingo_card_payments as p')
            ->join('bingo_card_lots as l', 'l.id', '=', 'p.card_lot_id')
            ->where('p.seller_user_id', $sellerUserId)
            ->where('p.payment_status', 'PENDING')
            ->whereNull('p.deleted_at')
            ->where('l.status', 'ACTIVE')
            ->selectRaw('COALESCE(SUM(l.sale_amount / NULLIF(l.exchange_rate, 0)), 0) as usd')
            ->value('usd');

        if ($pendingUsd + $newSaleUsd > $cap) {
            throw BingoCardGenerateException::sellerExposureExceeded();
        }
    }

    /** Comprobante único por red comercial (o dedupe de efectivo) y transacción atómica de la venta. */
    private function executeSale(array $cardOrder, BingoRoom $room, BingoCardGenerateDTO $dto, ?string $receiptNumber, $commerceModel, $commerce, ?int $idempotencyId) : array
    {
        // 7. Comprobante único por red comercial + transacción atómica.
        //    El lock serializa dos envíos con el mismo comprobante (doble clic,
        //    reintento, dos vendedores a la vez) — sin él ambos podían pasar el
        //    chequeo de duplicado antes de que ninguno comiteara. Sin
        //    comprobante (efectivo) no hay nada que deduplicar.
        if ($receiptNumber === null) {
            // Efectivo: sin comprobante no hay dedupe natural, y un doble clic o
            // un reintento de red registraba (y cobraba comisión por) dos ventas.
            // Una venta idéntica dentro de la misma ventana se rechaza.
            $dedupeKey = 'bingo:pos-dedupe:' . sha1(implode('|', [
                Auth::id(), $room->id, preg_replace('/\D+/', '', (string) $dto->playerPhone), $dto->cardCount, $dto->paymentMethod,
            ]));

            if ($idempotencyId === null && ! Cache::add($dedupeKey, 1, 8)) {
                throw BingoCardGenerateException::duplicateSubmission();
            }

            try {
                $result = $this->runSaleUnderExposureLock($cardOrder);
            } catch (Throwable $e) {
                // La venta no se registró: el vendedor puede reintentar de inmediato.
                Cache::forget($dedupeKey);

                throw $e;
            }
        } else {
            $networkUserIds = $commerceModel->networkUserIds();
            $lock = Cache::lock('bingo:receipt:' . $commerce . ':' . sha1($receiptNumber), 30);

            if (! $lock->get()) {
                throw BingoCardGenerateException::duplicateReceipt();
            }

            try {
                $this->assertReceiptNotUsed($receiptNumber, $networkUserIds);

                $result = $this->runSaleUnderExposureLock($cardOrder);
            } finally {
                $lock->release();
            }
        }

        return $result;
    }

    private function generateSale(BingoCardGenerateDTO $dto, ?int $idempotencyId) : array
    {
        ['seller' => $seller, 'commerce' => $commerceModel] = $this->resolveActiveSeller();

        $creatorUser = $commerceModel->user_id;
        $commerce = $commerceModel->id;

        // 2. Sala vendible por este comercio (estado + propia o PUBLIC).
        $room = $this->catalog->findSellableRoom($dto->roomId, $creatorUser);

        // 2b. Sala VIP: solo a compradores cuyo teléfono está en la lista de
        // invitados (cubre el punto de venta y la compra con código).
        if ($room->isVip() && ! app(\App\Domains\Games\Bingo\Services\Room\BingoRoomInvitationService::class)->isPhoneInvited((string) $room->id, $dto->playerPhone)) {
            throw BingoCardGenerateException::vipBuyerNotInvited();
        }

        // 3. País/moneda habilitados para esta sala y este vendedor.
        $this->catalog->assertCountryAllowed((string) $room->id, (string) Auth::id(), $dto->countryId);

        $currency = $this->currencies->getValueByCountry($dto->countryId, 'id');

        if (! $currency) {
            throw BingoCardGenerateException::currencyNotAvailable();
        }

        // 4-5. Tasa y precio — MISMOS helpers que la vista previa (getCardPrice).
        $exchangeRate = $this->catalog->saleExchangeRate($currency, $creatorUser);
        $cardPrice = $this->catalog->resolveUnitCardPrice((string) $room->id, $currency, $creatorUser, $exchangeRate)['card_price'];

        // El vendedor cobró según el precio que vio: si cambió desde entonces
        // (tasa o precio personalizado actualizado), no se registra la venta a
        // un monto distinto — se le pide revisar el nuevo precio.
        if ($dto->expectedCardPrice !== null && abs($dto->expectedCardPrice - $cardPrice) > 0.005) {
            throw BingoCardGenerateException::priceChanged($dto->expectedCardPrice, $cardPrice);
        }

        $cardPriceUsd = $this->playerPurchases->toUsdAmount($cardPrice, $exchangeRate);

        $this->assertSellerExposure((string) Auth::id(), round($cardPriceUsd * $dto->cardCount, 3));

        // Efectivo no trae comprobante (null): no hay referencia que deduplicar.
        $receiptNumber = trim($dto->receiptNumber) !== ''
            ? $this->normalizeReceiptNumber($dto->receiptNumber)
            : null;

        // 6. Buscar jugador existente en la sala — solo de la red comercial
        //    del vendedor (mismo criterio que resolveOrCreatePlayer()): en una
        //    sala PUBLIC el mismo teléfono puede pertenecer a otro comercio y
        //    su room_user no debe recibir estos cartones.
        $existingRoomUser = ExternalPlayer::select('id', 'link')
            ->where('game_id', 1)
            ->where('room_id', $room->id)
            ->where('phone', $dto->playerPhone)
            ->whereIn('seller_user_id', $this->externalPlayerLink->actorNetworkUserIds(Auth::id()))
            ->value('room_user_id');

        // Definir ID del juego
        $gameId = Game::getValueByName('BINGO', 'id');

        $cardOrder = [
            'gameId' => $gameId,
            'roomId' => $room->id,
            'creator' => ['id' => $creatorUser, 'type' => 'user_id'],
            'seller' => $seller->id,
            'commerce' => $commerce,
            'currency' => $currency,
            'cardCount' => $dto->cardCount,
            'cardPrice' => $cardPrice,
            'cardPriceUsd' => $cardPriceUsd,
            'saleAmountUsd' => round($cardPriceUsd * $dto->cardCount, 3),
            'country' => $dto->countryId,
            'playerPhone' => $dto->playerPhone,
            'playerName' => $dto->playerName,
            'playerLastName' => $dto->playerLastName,
            'exchangeRate' => $exchangeRate,
            'receiptNumber' => $receiptNumber,
            'receiptImage' => $dto->receiptImage,
            'paymentMethod' => $dto->paymentMethod,
        ];

        if ($existingRoomUser) {
            $cardOrder['roomUser'] = $existingRoomUser;
        }

        if ($idempotencyId !== null) {
            $cardOrder['idempotencyId'] = $idempotencyId;
        }

        $result = $this->executeSale($cardOrder, $room, $dto, $receiptNumber, $commerceModel, $commerce, $idempotencyId);

        // 8. Emitir evento de actualización de sala via WebSocket (fuera de la transacción)
        //    Recarga los datos frescos después del commit para garantizar consistencia.
        $this->playerPurchases->broadcastRoomUpdated((string) $room->id);

        $this->announceSale($room, $seller, $dto, $cardOrder, $creatorUser);

        return $result;
    }

    /**
     * Normaliza un número de comprobante para comparar duplicados: sin
     * espacios y en mayúsculas ("ab 123" y "AB123" son el mismo pago).
     */
    private function normalizeReceiptNumber(string $receiptNumber) : string
    {
        return strtoupper((string) preg_replace('/\s+/', '', trim($receiptNumber)));
    }

    /**
     * @return array{seller: Seller, commerce: \Illuminate\Database\Eloquent\Model}
     */
    private function resolveActiveSeller() : array
    {
        // 1. Obtener seller autenticado
        // resolveCommerce() resuelve el Commerce real sin importar si el
        // seller reporta directo (manager_user_id) o vía una agencia
        // intermedia (subsidiary_id → Subsidiary → Commerce) — ver
        // Seller::resolveCommerce(). Antes se asumía siempre manager_user_id
        // → Commerce directo, lanzando 'Comercio asociado no encontrado'
        // para cualquier seller de una Subsidiary.
        $seller = Seller::select(['id', 'commission', 'manager_user_id', 'subsidiary_id', 'status'])
            ->where('user_id', Auth::id())
            ->first();

        if (! $seller) {
            throw BingoCardGenerateException::sellerNotFound();
        }

        $commerceModel = $seller->resolveCommerce();

        if (! $commerceModel) {
            throw BingoCardGenerateException::commerceNotFound();
        }

        // Bloquear/desactivar el Commerce o la Subsidiary padre no
        // desactivaba automáticamente a sus Sellers subordinados — sin esta
        // validación, un seller ACTIVE seguía vendiendo con normalidad
        // aunque su comercio/agencia estuviera BLOCKED/INACTIVE.
        if (! $seller->hasActiveHierarchy()) {
            throw BingoCardGenerateException::hierarchyNotActive();
        }

        return ['seller' => $seller, 'commerce' => $commerceModel];
    }

    private function runSaleTransaction(array $cardOrder) : array
    {
        return DB::transaction(function() use ($cardOrder) {
            // Resolver/crear el ExternalPlayer ANTES de generar los cartones —
            // external_players.room_user_id ahora es nullable/informativo
            // (ver create_external_players_table), así que no depende de que
            // el BingoRoomUser ya exista. Necesitamos su ID ya en este punto
            // para vincular cada cartón individual vía
            // ExternalPlayerParticipation (ver BingoCardGenerationService),
            // sin lo cual todos los compradores externos de este vendedor en
            // esta sala quedarían indistinguibles entre sí.
            $cardOrder = $this->externalPlayerLink->resolveOrCreatePlayer($cardOrder);

            $roomUser = $this->cardGenerationService->generateCards($cardOrder);

            if (! $roomUser) {
                throw BingoCardGenerateException::cardGenerationFailed();
            }

            $this->externalPlayerLink->updateRoomUser($cardOrder['externalPlayerId'], $roomUser['room_user_id']);

            $playerLink = $this->externalPlayerLink->resolveGameUrl($cardOrder['externalPlayerId']);

            // Venta a comprador externo: el pago nace PENDING y los cartones
            // no son jugables hasta que el comercio apruebe el comprobante —
            // el vendedor debe saberlo para avisarle al comprador.
            $response = [
                'type' => 'success',
                'message' => 'Cartones generados. El pago quedó en revisión: el comprador podrá jugar cuando el comercio apruebe el comprobante.',
                'playerLink' => $playerLink,
                'paymentStatus' => 'PENDING',
            ];

            // "Vendida" y "marcada como hecha" en la misma transacción: si la venta se revierte, la marca también.
            if (isset($cardOrder['idempotencyId'])) {
                app(BingoSaleIdempotency::class)->complete((int) $cardOrder['idempotencyId'], $response);
            }

            return $response;
        });
    }

    /**
     * @return array{type: string, message: string, playerLink: string|null, paymentStatus: string}
     */
    /**
     * Serializa las ventas de UN vendedor mientras haya tope de exposición.
     *
     * El chequeo previo (assertSellerExposure en la fase de validación) no
     * bastaba: dos ventas simultáneas del mismo vendedor leían el mismo
     * pendiente y ambas pasaban. Aquí se toma un lock por vendedor, se
     * re-evalúa el tope con el estado ya comprometido por la venta anterior y
     * se ejecuta la transacción; el lock se libera tras el commit. Sin tope
     * configurado no hay lock ni costo. Solo se serializan las ventas del mismo
     * vendedor (otros vendedores no se bloquean entre sí).
     */
    private function runSaleUnderExposureLock(array $cardOrder) : array
    {
        if ((float) config('bingo.seller_max_unreviewed_usd', 0) <= 0) {
            return $this->runSaleTransaction($cardOrder);
        }

        $sellerId = (string) Auth::id();
        $lock = Cache::lock('bingo:seller-exposure:' . $sellerId, 30);

        try {
            $lock->block(10);
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            throw BingoCardGenerateException::sellerBusy();
        }

        try {
            $this->assertSellerExposure($sellerId, (float) $cardOrder['saleAmountUsd']);

            return $this->runSaleTransaction($cardOrder);
        } finally {
            $lock->release();
        }
    }
}

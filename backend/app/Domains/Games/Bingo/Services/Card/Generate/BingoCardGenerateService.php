<?php

namespace App\Domains\Games\Bingo\Services\Card\Generate;

use App\Domains\Games\Bingo\Contracts\CommissionCalculationInterface;
use App\Domains\Games\Bingo\DTOs\Card\Generate\BingoCardGenerateContexDTO;
use App\Domains\Games\Bingo\DTOs\Card\Generate\BingoCardGenerateDTO;
use App\Domains\Games\Bingo\Events\BingoCardSold;
use App\Domains\Games\Bingo\Exceptions\Card\BingoCardGenerateException;
use App\Domains\Games\Bingo\Models\Card\BingoCard;
use App\Domains\Games\Bingo\Models\Card\CardPayment\BingoCardPayment;
use App\Domains\Games\Bingo\Models\Card\CardPrice\BingoCardPrice;
use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Domains\Games\Bingo\Models\Room\BingoRoomConfig;
use App\Domains\Games\Bingo\Services\Card\BingoCardGenerationService;
use App\Domains\Games\Bingo\Services\Card\BingoCardPriceCalculator;
use App\Domains\Games\Bingo\ValueObjects\BingoVariant;
use App\Domains\Wallet\Services\WalletService;
use App\Models\Game;
use App\Models\Roles\Commerce;
use App\Models\Roles\Player\External\ExternalPlayer;
use App\Models\Roles\Seller;
use App\Services\Roles\Player\External\ExternalPlayerLinkService;
use Illuminate\Support\Carbon;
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
    private const MAX_CUSTOM_CARD_SURCHARGE_PCT = 5.0;

    public function __construct(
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

    private function generateSale(BingoCardGenerateDTO $dto, ?int $idempotencyId) : array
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

        $creatorUser = $commerceModel->user_id;
        $commerce = $commerceModel->id;

        // 2. Sala vendible por este comercio (estado + propia o PUBLIC).
        $room = $this->findSellableRoom($dto->roomId, $creatorUser);

        // 2b. Sala VIP: solo a compradores cuyo teléfono está en la lista de
        // invitados (cubre el punto de venta y la compra con código).
        if ($room->isVip() && ! app(\App\Domains\Games\Bingo\Services\Room\BingoRoomInvitationService::class)->isPhoneInvited((string) $room->id, $dto->playerPhone)) {
            throw BingoCardGenerateException::vipBuyerNotInvited();
        }

        // 3. País/moneda habilitados para esta sala y este vendedor.
        $this->assertCountryAllowed((string) $room->id, (string) Auth::id(), $dto->countryId);

        $currency = $this->currencies->getValueByCountry($dto->countryId, 'id');

        if (! $currency) {
            throw BingoCardGenerateException::currencyNotAvailable();
        }

        // 4-5. Tasa y precio — MISMOS helpers que la vista previa (getCardPrice).
        $exchangeRate = $this->saleExchangeRate($currency, $creatorUser);
        $cardPrice = $this->resolveUnitCardPrice((string) $room->id, $currency, $creatorUser, $exchangeRate)['card_price'];

        // El vendedor cobró según el precio que vio: si cambió desde entonces
        // (tasa o precio personalizado actualizado), no se registra la venta a
        // un monto distinto — se le pide revisar el nuevo precio.
        if ($dto->expectedCardPrice !== null && abs($dto->expectedCardPrice - $cardPrice) > 0.005) {
            throw BingoCardGenerateException::priceChanged($dto->expectedCardPrice, $cardPrice);
        }

        $cardPriceUsd = $this->toUsdAmount($cardPrice, $exchangeRate);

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

        // 8. Emitir evento de actualización de sala via WebSocket (fuera de la transacción)
        //    Recarga los datos frescos después del commit para garantizar consistencia.
        $this->broadcastRoomUpdated((string) $room->id);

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

        return $result;
    }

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
        // Determinar el prefijo de rol activo del usuario (ej. 'commerce', 'seller')
        $role = $this->roleUserService->getActiveUserRolePrefix($userId);

        // Monedas explícitamente permitidas en la sala (JSON nullable → fallback a [])
        $allowedCurrenciesRoom = BingoRoomConfig::where('room_id', $roomId)->value('allowed_currencies') ?? [];
        $allowedCurrenciesRoom = array_map('strval', $allowedCurrenciesRoom);

        // superadmin / admin: ven todos los países de las monedas permitidas en la sala
        if (in_array($role, ['superadmin', 'admin'], true)) {
            $countriesIdsAvailable = $this->currencies->getCountriesByCurrencies($allowedCurrenciesRoom);
            $countries = $this->countries->getByIds($countriesIdsAvailable, ['id', 'name', 'iso_code_2']);

            return ['countries' => $countries];
        }

        // Obtener el ID de la entidad (commerce_id, seller_id, etc.) asociada al usuario
        $entityId = $this->roleEntityResolver->resolveEntityId($userId, $role);

        // Monedas activas habilitadas para esta entidad según su rol
        $entityCurrencies = $this->resolveEntityCurrencies($entityId, $role);

        // Para sellers: también se requiere la intersección con las monedas
        // del commerce que los gestiona (manager_user_id → commerce).
        // Esto evita que un seller ofrezca monedas que su commerce no opera.
        $managerCurrencies = null;
        if ($role === 'seller') {
            // manager_user_id es el user_id del commerce padre del seller
            $managerUserId = $this->resolveCreatorOrManagerUserId();
            $managerRole = $this->roleUserService->getActiveUserRolePrefix($managerUserId);
            $managerEntityId = $this->roleEntityResolver->resolveEntityId($managerUserId, $managerRole);

            // Monedas activas del commerce manager
            $managerCurrencies = $this->resolveEntityCurrencies($managerEntityId, $managerRole);
        }

        // Construir los conjuntos a intersectar (todos como strings para evitar
        // comparaciones fallidas por tipo int vs string en los IDs)
        $sets = [
            array_map('strval', $entityCurrencies),
            $allowedCurrenciesRoom,
        ];

        if ($managerCurrencies !== null) {
            $sets[] = array_map('strval', $managerCurrencies);
        }

        // Monedas que pasan los tres filtros: entidad + sala [+ manager si es seller]
        $currenciesAllowedInTheRoom = array_values(array_intersect(...$sets));

        // Obtener los country_id de cada moneda resultante
        $countriesIdsAvailable = $this->currencies->getCountriesByCurrencies($currenciesAllowedInTheRoom);

        // Hidratar los modelos de país con los campos mínimos necesarios para la vista
        $countries = $this->countries->getByIds($countriesIdsAvailable, ['id', 'name', 'iso_code_2']);

        return ['countries' => $countries];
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
        // 1. Rol y entidad del usuario autenticado
        $role = $this->roleUserService->getActiveUserRolePrefix($userId);

        // superadmin / admin: precio base de la sala en USD (sin entidad ni tasa)
        if (in_array($role, ['superadmin', 'admin'], true)) {
            $currencySymbol = $this->currencies->getValueByCountry($countryId, 'symbol');
            $room = BingoRoom::select('id')->with('config:id,room_id,card_price_usd')->find($roomId);
            $cardPrice = $room?->config?->card_price_usd ?? 0;

            return [
                'card_price' => (float) $cardPrice,
                'currency_symbol' => (string) ($currencySymbol ?? 'USD'),
                'exchange_rate' => 1.0,
                'exchange_rate_source' => 'usd',
                'is_custom_price' => false,
                'seller_commission' => 0.0,
            ];
        }

        // 2. Commerce responsable y user_id de su creador (para filtrar bingo_card_prices)
        [$commerceId, $creatorUserId] = $this->resolveCommerceContext($userId, $role);

        // 3. Sala vendible por este comercio y moneda habilitada — mismas
        //    validaciones que generate(), para que la vista previa nunca
        //    muestre un precio de algo que luego no se podrá vender.
        $this->findSellableRoom($roomId, $creatorUserId);
        $this->assertCountryAllowed($roomId, $userId, $countryId);

        $currencyId = $this->currencies->getValueByCountry($countryId, 'id');
        $currencySymbol = $this->currencies->getValueByCountry($countryId, 'symbol');

        if (! $currencyId) {
            throw BingoCardGenerateException::currencyNotAvailable();
        }

        // 4-5. Tasa y precio — MISMOS helpers que generate().
        $exchangeRate = $this->saleExchangeRate($currencyId, $creatorUserId);
        $price = $this->resolveUnitCardPrice($roomId, $currencyId, $creatorUserId, $exchangeRate);

        // 6. Comisión: para el vendedor, la tasa EFECTIVA que se aplicará en
        //    la venta (especial de la sala o base, + bono progresivo).
        $commission = $role === 'seller'
            ? $this->commissionCalculation->sellerCommissionRate(
                (string) $this->sellerRepository->getValueByUserId($userId, 'id'),
                $roomId,
            )
            : $this->resolveEntityCommission($userId, $role);

        return [
            'card_price' => $price['card_price'],
            'currency_symbol' => (string) ($currencySymbol ?? ''),
            'exchange_rate' => $exchangeRate,
            // De dónde sale la tasa: para que el punto de venta muestre
            // "1 USD = X (tasa propia / oficial)" — ver saleExchangeRateSource().
            'exchange_rate_source' => $this->saleExchangeRateSource($currencyId, $creatorUserId),
            'is_custom_price' => $price['is_custom_price'],
            'seller_commission' => $commission,
        ];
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
        // Eager-load config en la misma query — evita la segunda query lazy al acceder a card_price_usd.
        // room_type_id es necesario para el chequeo de acceso por tipo de sala.
        $room = BingoRoom::with('config:id,room_id,room_type_id,card_price_usd,game_variant,allowed_currencies,allow_custom_card,custom_card_price_pct,custom_card_mode,custom_card_every_x,move_free_space_mode,move_free_space_price_pct,allow_special_card,max_special_cards')
            ->find($roomId);

        if (! $room) {
            throw BingoCardGenerateException::roomNotAvailable();
        }

        // Sin acceso (VIP sin invitación, DEMO, privada sin verificar): no se
        // revela ni el precio.
        $this->bingoRoomCrud->assertPlayerCanAccessRoom($room);

        // Billetera con la que pagaría: la elegida por el jugador o, si no
        // eligió, una de las monedas que la sala acepta.
        ['wallet' => $playerWallet, 'options' => $walletOptions] = $this->resolvePlayerWallet($room, $userId, $currencyId);
        $currencyId = (string) $playerWallet->currency_id;

        // Obtener información de la moneda
        $currency = $this->currencies->find($currencyId, ['symbol']);
        $currencySymbol = $currency?->symbol ?? 'USD';

        // Obtener tasa de cambio para la moneda del jugador
        $exchangeRate = $this->currencyExchangeRate->getActiveRate($currencyId);

        // Buscar precio personalizado en bingo_card_prices (room + currency)
        // Para jugadores, no filtramos por creator_user_id para permitir precios globales
        $customPrice = BingoCardPrice::byRoom($roomId)
            ->byCurrency($currencyId)
            ->value('card_price');

        $isCustomPrice = $customPrice !== null;

        if ($isCustomPrice) {
            $cardPrice = $this->priceCalculator->calculate($customPrice, true, $exchangeRate);
        } else {
            // Usar precio base de la sala
            $roomCardPrice = $room?->config?->card_price_usd ?? 0.0;
            $cardPrice = $this->priceCalculator->calculate($roomCardPrice, false, $exchangeRate);
        }
        $cardPriceUsd = $this->toUsdAmount($cardPrice, $exchangeRate);

        // Sala DEMO: cartones gratis (sin dinero real). Con precio base 0 los
        // recargos por cartón personalizado / mover la libre también dan 0.
        if ($room->isDemo()) {
            $cardPrice = 0.0;
            $cardPriceUsd = 0.0;
        }

        $customCardMode = $room->config?->custom_card_mode;
        $customCardPricePct = match ($customCardMode) {
            'by_range' => $this->resolveSmartCustomCardPct($cardPriceUsd),
            default => $room->config?->custom_card_price_pct !== null ? (float) $room->config->custom_card_price_pct : null,
        };

        $isBingo75 = $room->config?->game_variant === BingoVariant::BINGO_75;
        $moveFreeSpaceMode = $isBingo75 ? $room->config?->move_free_space_mode : null;
        $moveFreeSpacePricePct = match ($moveFreeSpaceMode) {
            'by_range' => $this->resolveSmartCustomCardPct($cardPriceUsd),
            'paid' => $room->config?->move_free_space_price_pct !== null ? (float) $room->config->move_free_space_price_pct : null,
            default => null,
        };

        return [
            'card_price' => (float) $cardPrice,
            'card_price_usd' => (float) $cardPriceUsd,
            'currency_symbol' => (string) ($currencySymbol ?? 'USD'),
            'currency_id' => $currencyId,
            // Billeteras del jugador con las que se puede pagar en esta sala
            // (para que elija; el precio se pide de nuevo con ?currency_id=).
            'wallet_options' => $walletOptions,
            'exchange_rate' => $exchangeRate,
            'is_custom_price' => $isCustomPrice,
            'custom_card_mode' => $customCardMode,
            'custom_card_price_pct' => $customCardPricePct,
            'custom_card_every_x' => $room->config?->custom_card_every_x,
            'move_free_space_mode' => $moveFreeSpaceMode,
            'move_free_space_price_pct' => $moveFreeSpacePricePct,
            // Cartón especial (dorado): precio unitario = base + recargo de plataforma.
            'allow_special_card' => (bool) $room->config?->allow_special_card,
            'max_special_cards' => $room->config?->max_special_cards !== null ? (int) $room->config->max_special_cards : null,
            'special_card_price' => $this->specialCardUnitPrice((float) $cardPrice),
        ];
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
        if (empty($roomIds)) {
            return [];
        }

        $wallets = $this->walletRepository->getActiveWalletsByUser((string) $userId, ['id', 'currency_id', 'balance', 'bonus_balance']);

        if ($wallets->isEmpty()) {
            return [];
        }

        $rooms = BingoRoom::with('config:id,room_id,card_price_usd,game_variant,allowed_currencies')
            ->whereIn('id', $roomIds)
            ->get()
            ->keyBy('id');

        $walletCurrencyIds = $wallets->pluck('currency_id')->map(fn ($id) => (string) $id)->unique()->values()->all();
        $customPrices = BingoCardPrice::whereIn('room_id', $roomIds)
            ->whereIn('currency_id', $walletCurrencyIds)
            ->get(['room_id', 'currency_id', 'card_price'])
            ->keyBy(fn ($price) => $price->room_id . ':' . $price->currency_id);

        // Símbolo y tasa una vez por moneda (no por sala).
        $currencyInfo = [];
        $infoFor = function(string $currencyId) use (&$currencyInfo) : array {
            return $currencyInfo[$currencyId] ??= [
                'symbol' => $this->currencies->find($currencyId, ['symbol'])?->symbol ?? 'USD',
                'rate' => $this->currencyExchangeRate->getActiveRate($currencyId),
            ];
        };

        $results = [];

        foreach ($roomIds as $roomId) {
            $room = $rooms->get($roomId);

            if (! $room) {
                continue;
            }

            // Misma regla que resolvePlayerWallet(): la moneda que la sala acepta
            // con más saldo. Sin ninguna aceptada, la sala no muestra precio.
            $allowed = array_map('strval', (array) ($room->config?->allowed_currencies ?? []));
            $wallet = ($allowed === [] ? $wallets : $wallets->filter(fn ($w) => in_array((string) $w->currency_id, $allowed, true)))
                ->sortByDesc(fn ($w) => (float) $w->getPlayableBalance())
                ->first();

            if (! $wallet) {
                continue;
            }

            $currencyId = (string) $wallet->currency_id;
            ['symbol' => $currencySymbol, 'rate' => $exchangeRate] = $infoFor($currencyId);

            $customPrice = $customPrices->get($roomId . ':' . $currencyId)?->card_price;
            $isCustomPrice = $customPrice !== null;

            if ($isCustomPrice) {
                $cardPrice = $this->priceCalculator->calculate($customPrice, true, $exchangeRate);
            } else {
                $roomCardPrice = $room->config?->card_price_usd ?? 0.0;
                $cardPrice = $this->priceCalculator->calculate($roomCardPrice, false, $exchangeRate);
            }

            $results[$roomId] = [
                'card_price' => (float) $cardPrice,
                'card_price_usd' => (float) $this->toUsdAmount($cardPrice, $exchangeRate),
                'currency_symbol' => (string) $currencySymbol,
                'currency_id' => $currencyId,
                'exchange_rate' => $exchangeRate,
                'is_custom_price' => $isCustomPrice,
            ];
        }

        return $results;
    }

    public function listSellableRooms(string $date) : array
    {
        $creatorUserId = $this->resolveCreatorOrManagerUserId();
        $owners = $this->sellableRoomOwners($creatorUserId);
        $isToday = $date === now()->toDateString();

        return BingoRoom::query()
            ->active()
            ->sellableBy($owners)
            ->notDemo()
            ->join('bingo_rooms_config', 'bingo_rooms_config.room_id', '=', 'bingo_rooms.id')
            ->leftJoin('room_types', 'room_types.id', '=', 'bingo_rooms_config.room_type_id')
            ->where(function($q) use ($date, $isToday) {
                $q->whereOnDay('bingo_rooms_config.date', $date);

                if ($isToday) {
                    $q->orWhere(fn ($m) => $m
                        ->whereNull('bingo_rooms_config.date')
                        ->where('bingo_rooms_config.start_mode', 'MANUAL'));
                }
            })
            ->orderBy('bingo_rooms_config.time')
            ->get([
                'bingo_rooms.id',
                'bingo_rooms.uuid_code',
                'bingo_rooms.prize_pool',
                'bingo_rooms.total_players',
                'bingo_rooms.total_cards',
                'bingo_rooms.creator_user_id',
                'bingo_rooms_config.date',
                'bingo_rooms_config.time',
                'bingo_rooms_config.unix_date',
                'bingo_rooms_config.start_mode',
                'bingo_rooms_config.card_price_usd',
                'bingo_rooms_config.max_players',
                'bingo_rooms_config.room_type_id',
                'bingo_rooms_config.connection_type_id',
                'bingo_rooms_config.prize_pool_type_id',
                'room_types.code as room_type_code',
            ])
            ->map(function(BingoRoom $room) use ($owners) {
                $unixDate = $room->getAttribute('unix_date') !== null ? (int) $room->getAttribute('unix_date') : null;
                $closeAt = $this->sellerSalesCloseAt($unixDate);

                return $this->sellableRoomPayload($room, $owners) + [
                    // VIP: el vendedor solo puede venderle a teléfonos de la lista de invitados.
                    'is_vip' => $room->getAttribute('room_type_code') === 'VIP',
                    'is_manual' => $unixDate === null,
                    'starts_at' => $unixDate ? Carbon::createFromTimestamp($unixDate)->toISOString() : null,
                    'sales_close_at' => $closeAt ? Carbon::createFromTimestamp($closeAt)->toISOString() : null,
                    'sales_open' => $this->isOpenForSellerSales('ACTIVE', $unixDate),
                ];
            })
            ->values()
            ->all();
    }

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
        try {
            // Un solo gasto a la vez por jugador: la comprobación del límite y el cobro no se pueden intercalar
            // con otra compra suya (de esta u otra sala, o de Trivia).
            return app(\App\Services\Games\ResponsibleGamingService::class)->withSpendingLock(
                (string) $this->userContext->resolveUserId(),
                fn () => $this->executePlayerBuy($roomId, $cardCount, $customMatrices, $currencyId, $expectedCardPrice, $specialCount),
                fn () => BingoCardGenerateException::purchaseInProgress(),
            );
        } catch (BingoCardGenerateException $e) {
            $this->recordPurchaseAttempt($e, $roomId, $cardCount, $customMatrices, $specialCount);

            throw $e;
        }
    }

    /**
     * Resolver contexto la vista de generar cartones de bingo.
     *
     * @param int $userId ID del usuario
     */
    public function viewContext(int $userId) : BingoCardGenerateContexDTO
    {
        [$canSell, $blockedMessage] = $this->resolveSellAvailability($userId);

        return new BingoCardGenerateContexDTO(
            gameModes: $this->connectionTypes->getActiveConnectionTypes(),
            roomTypes: $this->roomTypes->getActiveTypes(),
            prizePoolTypes: $this->prizePoolTypes->getActiveTypes(),
            canSell: $canSell,
            blockedMessage: $blockedMessage,
        );
    }

    private function assertCountryAllowed(string $roomId, int|string $userId, string $countryId) : void
    {
        $allowed = collect($this->getAvailableCountries($roomId, (string) $userId)['countries'] ?? [])
            ->map(fn ($country) => (string) (is_array($country) ? $country['id'] : $country->id));

        if (! $allowed->contains($countryId)) {
            throw BingoCardGenerateException::currencyNotAvailable();
        }
    }

    /**
     * Un comprobante solo puede respaldar UNA venta vigente (pendiente o
     * aprobada) dentro de la red comercial. Uno rechazado/cancelado sí puede
     * reutilizarse (reenvío corregido de una venta anulada).
     *
     * @param string[] $networkUserIds
     */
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

    /**
     * Notifica al comprador (canal privado `bingo.player.{userId}`) su nuevo total de
     * cartones en la sala, junto con el precio/moneda vigentes, para que el frontend
     * actualice sin recargar la página.
     */
    private function broadcastPlayerCardsUpdated(string $roomId, int|string $userId, float $cardPrice, string $currencySymbol) : void
    {
        $totalCards = \App\Domains\Games\Bingo\Models\Room\User\BingoRoomUser::where('room_id', $roomId)
            ->where('user_id', $userId)
            ->value('cards_purchased');

        if ($totalCards === null) {
            return;
        }

        // El frontend usa hashed_id en rooms[].id — el payload debe usar el mismo valor
        // para que la búsqueda findIndex(r => r.id === payload.room_id) encuentre la sala.
        $room = \App\Domains\Games\Bingo\Models\Room\BingoRoom::select('id')->find($roomId);
        $hashedRoomId = $room?->hashed_id ?? $roomId;

        try {
            broadcast(new \App\Domains\Games\Bingo\Events\BingoPlayerRoomCardsUpdated(
                userId: (string) $userId,
                roomId: $hashedRoomId,
                cardCount: (int) $totalCards,
                cardPrice: $cardPrice,
                currencySymbol: $currencySymbol,
            ));
        } catch (Throwable $e) {
            Log::warning('BingoPlayerRoomCardsUpdated: no se pudo emitir tras la compra', ['room_id' => $roomId, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Recarga la sala con sus métricas frescas tras una compra de cartones y emite el
     * broadcast `BingoRoomUpdated` (canal público de la sala). Devuelve la sala fresca
     * para que el caller pueda usar su prize_pool actualizado en la respuesta HTTP.
     *
     * Se llama siempre fuera de la transacción de compra, para garantizar que el commit
     * ya ocurrió y los datos emitidos por WebSocket coinciden con lo persistido.
     */
    private function broadcastRoomUpdated(string $roomId, bool $toOthers = false) : ?BingoRoom
    {
        $fresh = BingoRoom::select('id', 'prize_pool', 'total_players', 'total_cards')
            ->with('config:id,room_id,card_price_usd')
            ->find($roomId);

        if (! $fresh) {
            Log::warning('BingoRoomUpdated: No se encontró la sala fresca tras la compra', ['room_id' => $roomId]);

            return null;
        }

        // hashed_id es el ID que el frontend usa en rooms[].id (listSellableRooms / game-rooms).
        // El canal y el payload deben usar el mismo valor para que patchRoom() encuentre la sala.
        $event = new \App\Domains\Games\Bingo\Events\BingoRoomUpdated(
            roomId: $fresh->hashed_id,
            prizePool: (float) $fresh->prize_pool,
            totalPlayers: (int) $fresh->total_players,
            cardPriceUsd: (float) ($fresh->config?->card_price_usd ?? 0),
            totalCards: (int) $fresh->total_cards,
            numericRoomId: (string) $fresh->id,
        );

        // Best-effort: la compra ya está cobrada y confirmada; si el tiempo real falla, el cliente igual recibe el
        // resultado por HTTP (antes el error se propagaba y el jugador veía un 500 tras haber pagado).
        try {
            $toOthers ? broadcast($event)->toOthers() : broadcast($event);
        } catch (Throwable $e) {
            Log::warning('BingoRoomUpdated: no se pudo emitir tras la compra', ['room_id' => $roomId, 'error' => $e->getMessage()]);
        }

        return $fresh;
    }

    /**
     * Cuenta cuántas de las `$matrices` (cartones personalizados) tienen su única
     * casilla libre en una posición distinta a la fija de la variante — es decir,
     * cuántas efectivamente movieron la libre (mover es opcional, aunque la sala
     * lo permita, el jugador puede dejarla en su sitio de siempre).
     *
     * @param array<int, array<string, array<int, int|null>>> $matrices
     */
    private function countMovedFreeSpaceCards(string $variant, array $matrices) : int
    {
        $columns = BingoVariant::columns($variant);
        $count = 0;

        foreach ($matrices as $matrix) {
            foreach ($columns as $col) {
                $freeRowInMatrix = array_search(null, $matrix[$col['label']] ?? [], true);
                if ($freeRowInMatrix === false) {
                    continue;
                }
                if ($col['freeRow'] !== $freeRowInMatrix) {
                    $count++;
                }

                break; // ya se encontró el único null del cartón
            }
        }

        return $count;
    }

    private function executePlayerBuy(string $roomId, int $cardCount, ?array $customMatrices, ?string $currencyId, ?float $expectedCardPrice, int $specialCount) : array
    {
        $userId = $this->userContext->resolveUserId();

        if (! $this->userContext->userHasRole('player')) {
            throw BingoCardGenerateException::unauthorized();
        }

        $room = BingoRoom::with('config')->findOrFail($roomId);

        // Acceso según el tipo de sala (privada verificada, VIP invitado, DEMO
        // cerrada…) — no alcanza con que la sala no aparezca en el listado.
        $this->bingoRoomCrud->assertPlayerCanAccessRoom($room);

        // Venta cerrada en cuanto la sala inicia (IN_PROGRESS o unix_date ya
        // pasada): un cartón comprado con el sorteo en curso jugaría con fichas
        // ya cantadas. Fail-fast antes de calcular precios; generateCards()
        // vuelve a verificarlo dentro de la transacción.
        if ($room->hasStarted()) {
            throw BingoCardGenerateException::salesClosedRoomStarted();
        }

        $variant = $room->config?->game_variant ?? BingoVariant::BINGO_75;

        $customCount = $customMatrices !== null ? count($customMatrices) : 0;
        $movedFreeSpaceCount = 0;

        if ($customCount > 0) {
            if (! $room->config?->allow_custom_card) {
                throw BingoCardGenerateException::customCardsNotAllowed();
            }

            if ($customCount > $cardCount) {
                throw BingoCardGenerateException::customCardsExceedCount();
            }

            if ($room->config->custom_card_mode === 'every_x') {
                $everyX = (int) ($room->config->custom_card_every_x ?? 0);
                $maxAllowed = $this->maxCustomCardsAllowed($everyX, $cardCount);
                if ($customCount > $maxAllowed) {
                    throw BingoCardGenerateException::customCardsExceedEveryXLimit($maxAllowed);
                }
            }

            $allowMoveFreeSpace = $room->config?->move_free_space_mode !== null
                && $variant === BingoVariant::BINGO_75;

            foreach ($customMatrices as $i => $matrix) {
                $error = BingoVariant::validateCustomMatrix($variant, $matrix, $allowMoveFreeSpace);
                if ($error !== null) {
                    throw BingoCardGenerateException::customCardMatrixInvalid($i + 1, $error);
                }
            }

            // Cuántos de los cartones personalizados efectivamente movieron la libre
            // (su único null está fuera de la posición fija de la variante). Solo estos
            // pagan el recargo de move_free_space_mode — mover la libre es opcional
            // incluso cuando la sala lo permite.
            if ($allowMoveFreeSpace) {
                $movedFreeSpaceCount = $this->countMovedFreeSpaceCards($variant, $customMatrices);
            }
        }

        if ($specialCount > 0) {
            if (! $room->config?->allow_special_card) {
                throw BingoCardGenerateException::specialCardsNotAllowed();
            }

            if ($specialCount > $cardCount) {
                throw BingoCardGenerateException::specialCardsExceedCount();
            }

            // Máximo por jugador en la sala (suma lo que ya compró).
            $maxSpecial = (int) ($room->config->max_special_cards ?? 0);
            $alreadySpecial = BingoCard::query()
                ->where('room_id', $roomId)
                ->where('creator_user_id', $userId)
                ->where('is_special', true)
                ->count();
            if ($maxSpecial > 0 && $alreadySpecial + $specialCount > $maxSpecial) {
                throw BingoCardGenerateException::specialCardsExceedLimit($maxSpecial);
            }
        }

        // Obtener precio para jugador, en la moneda con la que va a pagar
        $priceInfo = $this->getPlayerCardPrice($roomId, $userId, $currencyId);
        $basePrice = $priceInfo['card_price'];

        // Precio que el jugador vio al confirmar (opcional): si la tasa o el precio
        // cambiaron desde entonces no se le cobra un monto distinto sin avisarle.
        // Sin el dato (clientes antiguos) se cobra el precio vigente, como antes.
        if ($expectedCardPrice !== null && abs($expectedCardPrice - (float) $basePrice) > 0.005) {
            throw BingoCardGenerateException::priceChanged($expectedCardPrice, (float) $basePrice);
        }

        // Precio de cartones personalizados según la modalidad configurada en la sala
        // (custom_card_mode). Solo aplica a cartones con matrices enviadas (los sin
        // matriz se generan al azar → siempre precio base).
        $regularCount = $cardCount - $customCount;

        $customTotal = $customCount > 0
            ? $this->resolveCustomCardsTotal($room, $basePrice, $customCount, $movedFreeSpaceCount, $priceInfo['card_price_usd'])
            : 0.0;

        // Recargo del cartón especial: sobre el precio base de cada uno. Entra a
        // la venta (y por tanto a comisiones y pozo) como el resto del importe.
        $specialSurcharge = $specialCount > 0 && ! $room->isDemo()
            ? round(($this->specialCardUnitPrice((float) $basePrice) - $basePrice) * $specialCount, 4)
            : 0.0;

        $totalAmount = round($basePrice * $regularCount + $customTotal + $specialSurcharge, 4);

        // La misma billetera con la que se calculó el precio: antes se tomaba
        // la de mayor saldo nominal sin mirar la moneda, ni si la sala la
        // aceptaba.
        $playerWallet = $this->resolvePlayerWallet($room, $userId, $priceInfo['currency_id'])['wallet'];
        $currencyId = $playerWallet->currency_id;

        // Verificación optimista (fail-fast antes de generar cartones); la
        // verificación autoritativa ocurre dentro de recordCardPurchase() bajo
        // lockForUpdate(). Se considera bono + saldo real, ya que la compra
        // consume primero el bono.
        // Sala DEMO: no se toca la billetera (ni validación de saldo ni débito).
        $isDemo = $room->isDemo();

        if (! $isDemo && ! $playerWallet->hasSufficientPlayableBalance($totalAmount)) {
            $currentBalance = (float) $playerWallet->getPlayableBalance();

            throw BingoCardGenerateException::insufficientBalance($currentBalance, $totalAmount);
        }

        // Juego responsable: límites de gasto y autoexclusión del propio jugador.
        if (! $isDemo) {
            app(\App\Services\Games\ResponsibleGamingService::class)
                ->assertCanSpend((string) $userId, round($totalAmount / max($priceInfo['exchange_rate'], 0.0001), 3));
        }

        // Preparar array para cartonStore. El descuento de billetera no ocurre en
        // generateCards() — lo hace recordCardPurchase() abajo, con lock sobre la wallet.
        $cardOrder = [
            'roomId' => $roomId,
            'creator' => ['id' => $userId, 'type' => 'player'],
            'seller' => null,
            'seller_type' => 'USER',
            'currency' => $currencyId,
            'cardCount' => $cardCount,
            'cardPrice' => $basePrice,   // precio unitario base (el lote usa sale_amount para el total)
            'country' => null,
            'playerPhone' => '',
            'playerName' => '',
            'playerLastName' => '',
            'initials' => '',
            'cardPriceUsd' => $priceInfo['card_price_usd'],
            'saleAmountUsd' => round($totalAmount / max($priceInfo['exchange_rate'], 0.0001), 3),
            'exchangeRate' => $priceInfo['exchange_rate'],
            'playerUser' => null,
            'playerLink' => true,
            'gameVariant' => $room->config?->game_variant ?? BingoVariant::BINGO_75,
            'customCardNumbers' => $customMatrices,
            'specialCount' => $specialCount,
            // Detalle para métricas (se guarda en el lote): cantidades y recargos
            // en la moneda de la compra.
            'customCount' => $customCount,
            'movedFreeSpaceCount' => $movedFreeSpaceCount,
            'customSurchargeAmount' => $customCount > 0 ? round($customTotal - $basePrice * $customCount, 2) : 0.0,
            'specialSurchargeAmount' => round($specialSurcharge, 2),
            // Importe realmente cobrado: el lote lo guarda como sale_amount para que
            // un reembolso devuelva también recargos (personalizado/especial).
            'totalSaleAmount' => $totalAmount,
            // Pagado con la billetera del jugador (recordCardPurchase abajo): el
            // dinero está en el sistema, así que el RKE se acredita al vender y
            // la comisión del creador se le paga al cerrar la sala.
            'saleChannel' => $isDemo ? 'demo' : 'wallet',
        ];

        // Doble clic o reintento de red: la misma compra dentro de la ventana corta
        // se rechaza (cada una pasaría la validación de saldo y se cobraría dos
        // veces). Sala demo no cobra, no hace falta.
        $dedupeKey = null;
        if (! $isDemo) {
            $dedupeKey = 'bingo:player-dedupe:' . sha1(implode('|', [
                $userId, $roomId, $cardCount, $currencyId, json_encode($customMatrices), $specialCount,
            ]));

            if (! Cache::add($dedupeKey, 1, 5)) {
                throw BingoCardGenerateException::duplicatePurchase();
            }
        }

        // Generar cartones y debitar wallet en una sola transacción atómica.
        // Si recordCardPurchase falla, generateInTransaction se revierte y el jugador
        // no queda con cartones sin pago.
        $description = "Compra de {$cardCount} cartón(es) — Sala {$room->uuid_code}";
        $newBalance = null;

        try {
            DB::transaction(function() use ($cardOrder, $playerWallet, $totalAmount, $description, $isDemo, &$newBalance) {
                $generated = $this->cardGenerationService->generateInTransaction($cardOrder);
                if ($isDemo) {
                    $newBalance = (float) $playerWallet->getPlayableBalance();

                    return;
                }
                $purchase = $this->walletService->recordCardPurchase($playerWallet->id, $totalAmount, $description);
                $newBalance = (float) $purchase['wallet']->getPlayableBalance();

                // Propagar el desglose bono/real al lote recién creado para poder
                // reembolsar proporcionalmente si la sala se cancela (ver
                // WalletService::recordRefund() y BingoCardLotRefundJob). Se actualiza
                // POR ID del lote que devolvió la generación: buscar «el más reciente
                // del jugador» era ambiguo con dos compras en el mismo segundo.
                if ($purchase['bonus_spent'] > 0) {
                    \App\Domains\Games\Bingo\Models\Card\BingoCardLot::whereKey($generated['lot_id'])
                        ->update(['bonus_amount' => $purchase['bonus_spent']]);
                }
            });
        } catch (Throwable $e) {
            // La compra no se registró: el jugador puede reintentar de inmediato.
            if ($dedupeKey !== null) {
                Cache::forget($dedupeKey);
            }

            throw $e;
        }

        // Emitir evento de actualización de sala via WebSocket (fuera de la transacción)
        $fresh = $this->broadcastRoomUpdated($roomId, toOthers: true);

        // Notificar al jugador (canal privado) su nuevo total de cartones en esta sala,
        // junto con el precio y símbolo actualizados para que el frontend no requiera recarga.
        $this->broadcastPlayerCardsUpdated($roomId, $userId, (float) $priceInfo['card_price'], (string) $priceInfo['currency_symbol']);

        // Notificar la venta a dashboards de admin/superadmin y al dueño de la
        // sala (comercio o cliente API) — compra directa del jugador, sin vendedor.
        try {
            broadcast(new BingoCardSold(
                roomId: (string) $room->id,
                roomName: (string) $room->uuid_code,
                quantity: $cardCount,
                amountUsd: (float) $cardOrder['saleAmountUsd'],
                creatorUserId: $room->creator_user_id ? (string) $room->creator_user_id : null,
            ));
        } catch (Throwable $e) {
            Log::warning('BingoCardSold: no se pudo emitir la compra del jugador', ['room_id' => (string) $room->id, 'error' => $e->getMessage()]);
        }

        // Notificación persistente de la compra — no interrumpe la compra si
        // falla (misma política que el resto de side-effects post-transacción
        // en este método: broadcasts best-effort).
        try {
            $this->notificationService->createCardPurchaseNotification(
                userId: (string) $userId,
                roomUuidCode: (string) $room->uuid_code,
                cardCount: $cardCount,
                amount: $totalAmount,
                currencySymbol: (string) $priceInfo['currency_symbol'],
                roomId: (string) $room->id,
            );
        } catch (Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('No se pudo crear la notificación de compra de cartones', [
                'user_id' => $userId,
                'room_id' => $roomId,
                'error' => $e->getMessage(),
            ]);
        }

        return [
            'message' => 'Cartones generados exitosamente',
            'type' => 'success',
            'card_count' => $cardCount,
            'prize_pool' => $fresh?->prize_pool ?? $room->prize_pool,
            'currency' => $priceInfo['currency_symbol'],
            'exchange_rate' => $priceInfo['exchange_rate'],
            'wallet_balance' => $newBalance,
        ];
    }

    private function findSellableRoom(string $roomId, int|string $creatorUserId) : BingoRoom
    {
        $room = BingoRoom::select('id', 'uuid_code', 'status_id', 'prize_pool', 'creator_user_id')
            ->with(['status:id,code', 'config:id,room_id,unix_date'])
            ->whereKey($roomId)
            ->whereHas('status', fn ($q) => $q->whereIn('code', ['ACTIVE', 'IN_PROGRESS']))
            ->sellableBy($this->sellableRoomOwners($creatorUserId))
            // DEMO: solo creador/admin la juegan, nunca la red de venta.
            ->notDemo()
            ->first();

        if (! $room) {
            throw BingoCardGenerateException::roomNotAvailable();
        }

        $unixDate = $room->config?->unix_date;

        if (! $this->isOpenForSellerSales($room->status?->code, $unixDate !== null ? (int) $unixDate : null)) {
            throw BingoCardGenerateException::salesClosed($this->sellerSalesCutoffMinutes());
        }

        return $room;
    }

    private function isOpenForSellerSales(?string $statusCode, ?int $unixDate) : bool
    {
        if ($statusCode !== 'ACTIVE') {
            return false;
        }

        $closeAt = $this->sellerSalesCloseAt($unixDate);

        return $closeAt === null || now()->timestamp < $closeAt;
    }

    /**
     * Máximo de cartones personalizables permitidos en una compra de `$cardCount`
     * cartones cuando la sala usa custom_card_mode = 'every_x': por cada ciclo
     * de (X normales + 1 personalizable) solo el último cartón del ciclo puede
     * personalizarse. Ej. X=3 → de cada 4 cartones consecutivos, 1 personalizable
     * (posiciones 4, 8, 12...). La regla es por proceso de compra — no se basa
     * en el histórico acumulado del jugador en la sala.
     */
    private function maxCustomCardsAllowed(int $everyX, int $cardCount) : int
    {
        if ($everyX < 1) {
            return $cardCount;
        }

        return intdiv($cardCount, $everyX + 1);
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
     * Guarda la compra rechazada (venta perdida) con lo que se sepa del importe
     * y el saldo. Best-effort: nunca altera el error que ve el jugador.
     */
    private function recordPurchaseAttempt(BingoCardGenerateException $e, string $roomId, int $cardCount, ?array $customMatrices, int $specialCount) : void
    {
        try {
            $replacements = $e->replacements();
            \App\Domains\Games\Bingo\Models\Card\BingoPurchaseAttempt::create([
                'user_id' => $this->userContext->resolveUserId(),
                'room_id' => $roomId,
                'error_code' => substr($e->errorCode(), 0, 60),
                'card_count' => $cardCount,
                'custom_count' => $customMatrices !== null ? count($customMatrices) : 0,
                'special_count' => $specialCount,
                'required_amount' => $replacements['required'] ?? null,
                'wallet_balance' => $replacements['balance'] ?? null,
            ]);
        } catch (Throwable $inner) {
            \Illuminate\Support\Facades\Log::warning('No se pudo registrar el intento de compra', ['error' => $inner->getMessage()]);
        }
    }

    /**
     * Resuelve el commerce_id y el creator_user_id (user_id del commerce) según el rol.
     *
     * - commerce: el propio commerce; creator_user_id = $userId.
     * - seller:   el commerce real del vendedor, resuelto vía
     *   Seller::resolveCommerce() — directo (manager_user_id → Commerce) o a
     *   través de una agencia intermedia (subsidiary_id → Subsidiary →
     *   Commerce). creator_user_id = user_id del Commerce resuelto, NUNCA
     *   manager_user_id crudo: resolveCommerce() es la fuente de verdad de la
     *   jerarquía (subsidiary_id prevalece sobre manager_user_id).
     *
     * @param string $userId ID del usuario autenticado
     * @param string $role   rol activo ('commerce' | 'seller')
     *
     * @return array{0: string, 1: string} [commerce_id, creator_user_id]
     *
     * @throws BingoCardGenerateException si el commerce no existe
     */
    private function resolveCommerceContext(string $userId, string $role) : array
    {
        return match ($role) {
            'commerce' => (function() use ($userId) : array {
                $commerceModel = Commerce::where('user_id', $userId)->first(['id', 'user_id', 'status']);

                if (! $commerceModel) {
                    throw BingoCardGenerateException::commerceNotFound();
                }

                // Un commerce BLOCKED/INACTIVE no debe poder comprar/vender
                // para sí mismo — mismo criterio que la rama 'seller' aplica
                // vía Seller::hasActiveHierarchy() más abajo.
                if ($commerceModel->status !== 'ACTIVE') {
                    throw BingoCardGenerateException::hierarchyNotActive();
                }

                return [$commerceModel->id, $userId];
            })(),
            'seller' => (function() use ($userId) : array {
                $seller = Seller::where('user_id', $userId)->first(['id', 'manager_user_id', 'subsidiary_id', 'status']);

                if (! $seller || ! $seller->hasActiveHierarchy()) {
                    throw BingoCardGenerateException::hierarchyNotActive();
                }

                $commerce = $seller->resolveCommerce();

                if (! $commerce) {
                    throw BingoCardGenerateException::commerceNotFound();
                }

                return [$commerce->id, $commerce->user_id];
            })(),
            default => throw BingoCardGenerateException::unsupportedCommerceRole($role),
        };
    }

    /**
     * Resuelve el creator_user_id/manager_user_id según rol activo.
     */
    private function resolveCreatorOrManagerUserId() : int
    {
        $userId = $this->userContext->resolveUserId();
        $role = $this->roleUserService->getActiveUserRolePrefix($userId);

        return match ($role) {
            'commerce', 'customer' => $userId,
            // Commerce real vía resolveCommerce() (fuente de verdad de la
            // jerarquía, cubre sellers directos y de agencia).
            'seller' => (int) (Seller::where('user_id', $userId)
                ->first(['id', 'manager_user_id', 'subsidiary_id'])
                ?->resolveCommerce()
                ?->user_id
                ?? throw BingoCardGenerateException::commerceNotFound()),
            default => throw BingoCardGenerateException::invalidManagerRole(),
        };
    }

    /**
     * Calcula el monto total a cobrar por los `$customCount` cartones personalizados
     * de esta compra, según la modalidad configurada en la sala (custom_card_mode):
     *
     * - 'paid' (o sin modo, retrocompatibilidad): recargo custom_card_price_pct (%)
     *   sobre el precio base, aplicado a todos los cartones personalizados.
     * - 'by_range': recargo % calculado automáticamente según el precio base del
     *   cartón en USD (ver resolveSmartCustomCardPct), sin que el admin configure
     *   un valor manual.
     * - 'free' / 'every_x': sin recargo — precio base por cartón. En 'every_x' el
     *   límite de cuántos cartones pueden personalizarse ya se validó antes de
     *   llegar aquí (ver maxCustomCardsAllowed).
     *
     * Los `$movedFreeSpaceCount` cartones (subconjunto de los personalizados que
     * además movieron la casilla libre) pagan, adicionalmente, el recargo de
     * move_free_space_mode — independiente y sumado al recargo de personalización.
     *
     * En todos los casos con recargo, cada % efectivo se acota individualmente a
     * MAX_CUSTOM_CARD_SURCHARGE_PCT como salvaguarda dura, independiente de lo
     * que tenga guardado la configuración de la sala.
     */
    private function resolveCustomCardsTotal(
        BingoRoom $room,
        float $basePrice,
        int $customCount,
        int $movedFreeSpaceCount = 0,
        ?float $cardPriceUsd = null,
    ) : float {
        $mode = $room->config?->custom_card_mode;

        $customPct = match (true) {
            $mode === 'free' || $mode === 'every_x' => 0.0,
            $mode === 'by_range' => $this->resolveSmartCustomCardPct($cardPriceUsd ?? $basePrice),
            default => (float) ($room->config?->custom_card_price_pct ?? 0),
        };
        $customPct = min($customPct, self::MAX_CUSTOM_CARD_SURCHARGE_PCT);

        $moveFreeSpaceMode = $room->config?->move_free_space_mode;
        $moveFreeSpacePct = match ($moveFreeSpaceMode) {
            'by_range' => $this->resolveSmartCustomCardPct($cardPriceUsd ?? $basePrice),
            'paid' => (float) ($room->config?->move_free_space_price_pct ?? 0),
            default => 0.0, // 'free' o null: sin recargo adicional
        };
        $moveFreeSpacePct = min($moveFreeSpacePct, self::MAX_CUSTOM_CARD_SURCHARGE_PCT);

        $regularCustomCount = $customCount - $movedFreeSpaceCount;

        $regularCustomPrice = $customPct > 0 ? round($basePrice * (1 + $customPct / 100), 4) : $basePrice;
        $movedFreeSpacePrice = round($basePrice * (1 + ($customPct + $moveFreeSpacePct) / 100), 4);

        return round($regularCustomPrice * $regularCustomCount + $movedFreeSpacePrice * $movedFreeSpaceCount, 4);
    }

    /**
     * Resuelve la comisión de la entidad autenticada según su rol.
     *
     * Cada entidad (commerce, seller) almacena su propia comisión en la columna
     * `commission` de su tabla correspondiente.
     *
     * @param string $userId ID del usuario autenticado
     * @param string $role   rol activo ('commerce' | 'seller')
     *
     * @return float Porcentaje de comisión (ej: 5.00 = 5%).
     *
     * @throws BingoCardGenerateException si el rol no tiene soporte de comisión
     */
    private function resolveEntityCommission(string $userId, string $role) : float
    {
        $commission = match ($role) {
            'commerce' => $this->commerceRepository->getValueByUserId($userId, 'commission'),
            'seller' => $this->sellerRepository->getValueByUserId($userId, 'commission'),
            'superadmin', 'admin' => 0,
            default => throw BingoCardGenerateException::unsupportedCommissionRole($role),
        };

        return (float) ($commission ?? 0);
    }

    /**
     * Resuelve las monedas activas disponibles para una entidad según su rol.
     *
     * Centraliza el despacho a los repositorios correctos para no duplicar
     * el bloque match en `getAvailableCountries` (usado tanto para la entidad
     * propia como para el manager del seller).
     *
     * @param string $entityId ID de la entidad (commerce_id o seller_id)
     * @param string $role     Prefijo de rol ('commerce' | 'seller')
     *
     * @return array<int, string> Array de IDs de monedas activas
     *
     * @throws BingoCardGenerateException Si el rol no tiene soporte de monedas implementado
     */
    private function resolveEntityCurrencies(string $entityId, string $role) : array
    {
        return match ($role) {
            // getAvailableCurrenciesIds filtra por status = 'ACTIVE' internamente
            'commerce' => $this->commerceCurrencyRepository->getAvailableCurrenciesIds($entityId),
            // segundo parámetro true = solo relaciones activas (status = 1)
            'seller' => $this->sellerCurrencyRepository->getAvailableCurrencies($entityId, true),
            // Subsidiary no tiene tabla de monedas propia — opera con las
            // monedas de su Commerce padre (la agencia hereda el catálogo
            // de la comercializadora que la administra).
            'subsidiary' => $this->resolveSubsidiaryCurrencies($entityId),
            default => throw BingoCardGenerateException::unsupportedCurrencyRole($role),
        };
    }

    /**
     * Billetera con la que paga un jugador en una sala: la de la moneda
     * elegida ($currencyId) o, si no eligió, la de más saldo entre las que la
     * sala acepta (allowed_currencies; vacío = sin restricción, salas viejas).
     *
     * @return array{wallet: \App\Domains\Wallet\Models\Wallet, options: list<array{currency_id: string, iso_code: ?string, symbol: ?string, balance: float}>}
     *
     * @throws BingoCardGenerateException sin billetera activa, o ninguna en una moneda que la sala acepte
     */
    private function resolvePlayerWallet(BingoRoom $room, int|string $userId, ?string $currencyId = null) : array
    {
        $wallets = $this->walletRepository->getActiveWalletsByUser((string) $userId, ['id', 'currency_id', 'balance', 'bonus_balance']);
        if ($wallets->isEmpty()) {
            throw BingoCardGenerateException::noActiveWallet();
        }

        $allowed = array_map('strval', (array) ($room->config?->allowed_currencies ?? []));
        $eligible = $allowed === []
            ? $wallets
            : $wallets->filter(fn ($wallet) => in_array((string) $wallet->currency_id, $allowed, true))->values();

        if ($eligible->isEmpty()) {
            throw BingoCardGenerateException::currencyNotAllowedInRoom();
        }

        $wallet = $currencyId !== null && $currencyId !== ''
            ? $eligible->first(fn ($w) => (string) $w->currency_id === (string) $currencyId)
            : $eligible->sortByDesc(fn ($w) => (float) $w->getPlayableBalance())->first();

        if (! $wallet) {
            throw BingoCardGenerateException::currencyNotAllowedInRoom();
        }

        $options = $eligible->map(fn ($w) => [
            'currency_id' => (string) $w->currency_id,
            'iso_code' => $w->currency?->iso_code,
            'symbol' => $w->currency?->symbol,
            'balance' => (float) $w->getPlayableBalance(),
        ])->values()->all();

        return ['wallet' => $wallet, 'options' => $options];
    }

    /**
     * Determina si el usuario puede vender cartones desde esta vista.
     *
     * Equivale al `$status == 1` de la vista Blade legacy: se evalúa al cargar
     * la página para mostrar el aviso de inmediato, en lugar de que el vendedor
     * llene el formulario y solo reciba el 409 (hierarchyNotActive) al consultar
     * el precio o al generar. Mismo criterio que generate(): Seller ACTIVE +
     * agencia/comercio padre ACTIVE (Seller::hasActiveHierarchy()).
     *
     * @return array{0: bool, 1: string|null} [canSell, blockedMessage]
     */
    private function resolveSellAvailability(int $userId) : array
    {
        if ($this->roleUserService->getActiveUserRolePrefix($userId) !== 'seller') {
            // BingoCardGenerateRequest::authorize() solo admite 'seller'.
            return [false, 'Solo los vendedores pueden generar cartones.'];
        }

        $seller = Seller::where('user_id', $userId)->first(['id', 'manager_user_id', 'subsidiary_id', 'status']);

        if (! $seller || ! $seller->hasActiveHierarchy()) {
            return [false, '¡No puedes vender cartones, contacta a tu gestor!'];
        }

        return [true, null];
    }

    /**
     * Modalidad 'by_range': determina el % de recargo automáticamente según el
     * precio base del cartón en USD (referencia estable entre monedas). A menor
     * precio del cartón, mayor es el % relativo permitido (dentro del techo de
     * 5%) porque un monto fijo pequeño representaría un porcentaje irrisorio;
     * a mayor precio, el % baja para no encarecer demasiado el cartón.
     */
    private function resolveSmartCustomCardPct(float $cardPriceUsd) : float
    {
        return match (true) {
            $cardPriceUsd <= 10.0 => 2.0,
            $cardPriceUsd <= 50.0 => 1.5,
            default => 1.0,
        };
    }

    /**
     * Monedas activas del Commerce padre de una Subsidiary. Devuelve array
     * vacío (sin lanzar excepción) si la Subsidiary no tiene commerce_id —
     * el intersect() de arriba simplemente no dejará pasar ninguna moneda,
     * lo cual es el comportamiento correcto para una agencia mal configurada.
     */
    private function resolveSubsidiaryCurrencies(string $subsidiaryId) : array
    {
        $commerceId = $this->subsidiaryRepository->getValueById($subsidiaryId, 'commerce_id');

        if (! $commerceId) {
            return [];
        }

        return $this->commerceCurrencyRepository->getAvailableCurrenciesIds($commerceId);
    }

    private function resolveUnitCardPrice(string $roomId, int|string $currencyId, int|string $creatorUserId, float $exchangeRate) : array
    {
        $customPrice = BingoCardPrice::byRoom($roomId)
            ->byCurrency($currencyId)
            ->where('creator_user_id', $creatorUserId)
            ->value('card_price');

        if ($customPrice !== null) {
            return [
                'card_price' => (float) $this->priceCalculator->calculate($customPrice, true, $exchangeRate),
                'is_custom_price' => true,
            ];
        }

        $roomCardPrice = BingoRoomConfig::where('room_id', $roomId)->value('card_price_usd') ?? 0;

        return [
            'card_price' => (float) $this->priceCalculator->calculate($roomCardPrice, false, $exchangeRate),
            'is_custom_price' => false,
        ];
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

    private function saleExchangeRate(int|string $currencyId, int|string $rateOwnerUserId) : float
    {
        return round(
            $this->exchangeRateDomain->getExchangeRateByCurrency((int) $currencyId, (int) $rateOwnerUserId),
            2,
        );
    }

    /**
     * Tasa de cambio de una venta: la del COMERCIO dueño del negocio (su tasa
     * propia si la tiene, si no la oficial — ver ExchangeRateDomainService),
     * redondeada a 2 decimales.
     *
     * Única fuente de la tasa para vista previa y cobro. Antes la vista
     * previa del vendedor la resolvía con el user_id del VENDEDOR (que nunca
     * tiene tasa propia → siempre la oficial) y sin redondear, mientras
     * generate() usaba la del comercio redondeada: si el comercio tenía tasa
     * propia, el precio que veía el vendedor no era el que se registraba.
     */
    /**
     * 'usd' (moneda base, sin conversión), 'own' (tasa propia del dueño de la
     * sala) u 'official' (la de la plataforma) — mismo criterio que saleExchangeRate().
     */
    private function saleExchangeRateSource(int|string $currencyId, int|string $rateOwnerUserId) : string
    {
        if ((string) $currencyId === (string) \App\Models\Currency::usdId()) {
            return 'usd';
        }

        return $this->exchangeRateDomain->ownRate($currencyId, $rateOwnerUserId) !== null ? 'own' : 'official';
    }

    /**
     * Sala en la que este comercio (y su red) puede vender, propia del
     * comercio o PUBLIC. Una sala inexistente o ajena responde "no disponible"
     * (404) sin distinguir ambos casos, para no revelar salas de otros.
     *
     * Plazo de venta del vendedor: solo ACTIVE y hasta
     * sellerSalesCutoffMinutes() antes del inicio. Su pago nace PENDING y los
     * cartones no juegan hasta que el comercio aprueba el comprobante: vender
     * con el sorteo encima (o ya en curso, IN_PROGRESS) dejaba al comprador
     * pagando por una partida que no llegaba a jugar. La compra del jugador
     * con billetera (playerBuyFromGameRooms) no pasa por
     * aquí: su pago es inmediato, pero también cierra en cuanto la sala
     * inicia (BingoRoom::hasStarted()).
     */
    /**
     * Dueños cuyas salas (PRIVATE incluidas) puede vender el usuario
     * autenticado: su comercializadora y, si es vendedor de agencia, también
     * su agencia — las agencias no crean salas por defecto, pero una con
     * permiso individual games.bingo.manage sí, y sus vendedores deben poder
     * venderlas.
     *
     * @return string[]
     */
    private function sellableRoomOwners(int|string $commerceUserId) : array
    {
        $seller = Seller::where('user_id', Auth::id())->first(['id', 'manager_user_id', 'subsidiary_id']);

        return array_values(array_unique(array_merge([(string) $commerceUserId], $seller?->roomOwnerUserIds() ?? [])));
    }

    /**
     * @param string[] $owners dueños "propios" (comercializadora y, si aplica, agencia del vendedor)
     *
     * @return array<string, mixed>
     */
    private function sellableRoomPayload(BingoRoom $room, array $owners) : array
    {
        return [
            'id' => $room->hashed_id,
            'uuid_code' => $room->uuid_code,
            'prize_pool' => (float) $room->prize_pool,
            'total_players' => (int) $room->total_players,
            'total_cards' => (int) $room->total_cards,
            'is_own' => in_array((string) $room->creator_user_id, $owners, true),
            'date' => $room->getAttribute('date'),
            'time' => $room->getAttribute('time'),
            'card_price_usd' => (float) $room->getAttribute('card_price_usd'),
            'max_players' => $room->getAttribute('max_players') !== null ? (int) $room->getAttribute('max_players') : null,
            'room_type_id' => $room->getAttribute('room_type_id') !== null ? (string) $room->getAttribute('room_type_id') : null,
            'connection_type_id' => $room->getAttribute('connection_type_id') !== null ? (string) $room->getAttribute('connection_type_id') : null,
            'prize_pool_type_id' => $room->getAttribute('prize_pool_type_id') !== null ? (string) $room->getAttribute('prize_pool_type_id') : null,
        ];
    }

    /**
     * Momento (unix UTC) en que cierra la venta del vendedor; null en salas
     * de inicio manual (sin horario): se venden mientras sigan ACTIVE.
     */
    private function sellerSalesCloseAt(?int $unixDate) : ?int
    {
        return $unixDate ? $unixDate - $this->sellerSalesCutoffMinutes() * 60 : null;
    }

    /** Minutos antes del inicio en que cierra la venta del vendedor (parámetro de la app). */
    private function sellerSalesCutoffMinutes() : int
    {
        return max(0, (int) config('app.bingo_seller_sales_cutoff_minutes', 5));
    }

    /**
     * Precio unitario del cartón en moneda local: precio personalizado del
     * comercio (bingo_card_prices) o, si no hay, precio base USD de la sala ×
     * tasa. Usado por vista previa y cobro.
     *
     * @return array{card_price: float, is_custom_price: bool}
     */
    private function specialCardUnitPrice(float $basePrice) : float
    {
        $pct = max(0.0, (float) config('bingo.special_card_surcharge_pct', 25));

        return round($basePrice * (1 + $pct / 100), 4);
    }

    private function toUsdAmount(float $amount, float $exchangeRate) : float
    {
        if ($exchangeRate <= 0) {
            throw BingoCardGenerateException::invalidExchangeRate();
        }

        return round($amount / $exchangeRate, 3);
    }
}
